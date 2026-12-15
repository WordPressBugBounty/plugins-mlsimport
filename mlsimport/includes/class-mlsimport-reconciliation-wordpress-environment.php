<?php
/**
 * WordPress infrastructure adapter for the deep reconciliation module.
 *
 * The policy and run sequence live in Mlsimport_Reconciliation. This adapter
 * contains the system-boundary work that policy needs: the singleton option
 * lock (with a six-hour age limit, so a killed run cannot block later runs),
 * import/sync activity detection (the import slot, not task meta), SaaS snapshot callback, batched SQL
 * reads of Managed Listings, raw-SQL deletion cleanup, activity recording, and
 * deduplicated WordPress retry scheduling.
 *
 * Keeping these operations behind the module's environment contract lets tests
 * exercise the one public reconciliation seam while production retains the raw
 * SQL performance required for large listing inventories.
 *
 * Multi-MLS (issue #279): constructed with a positive mls_id, this environment
 * is CONNECTION-SCOPED — its inventory is limited in SQL to posts stamped
 * 'mlsimport_mls_id' = mls_id (#278), so another connection's, orphaned, and
 * unstamped listings can structurally never enter a sub-run's plan; its lock
 * methods are no-ops because the per-connection loop owns the one global lock
 * spanning all sub-runs. With mls_id 0 (default) behavior is the unchanged
 * legacy single-connection run.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-mlsimport-reconciliation.php';

/**
 * Connects the reconciliation policy to WordPress and MLSImport infrastructure.
 */
final class Mlsimport_Reconciliation_WordPress_Environment implements Mlsimport_Reconciliation_Environment {
	private const LOCK_OPTION = 'mlsimport_reconciliation_running';

	/**
	 * Seconds after which a lock is treated as left behind by a killed run.
	 * A real run finishes within one PHP request, far below six hours.
	 */
	private const LOCK_MAX_AGE = 21600;
	private const RETRY_HOOK  = 'mlsimport_reconciliation_retry_event';
	private const READ_BATCH  = 1000;

	/**
	 * ListingKeys sent in one SaaS key check (#420). AWS accepts up to 500,
	 * but a live Bright answer for 300 keys took 15.6s and API Gateway stops
	 * a request at 29s, so 200 keys keep each request well inside it.
	 */
	private const CHECK_BATCH = 200;

	/**
	 * Callback that performs the external SaaS request.
	 *
	 * @var callable
	 */
	private $snapshot_fetcher;

	/**
	 * Unique token owned by this environment after a successful lock claim.
	 *
	 * @var string
	 */
	private $lock_token = '';

	/**
	 * Connection scope: 0 = legacy unscoped run, >0 = only this connection's
	 * stamped listings (and a loop-owned lock).
	 *
	 * @var int
	 */
	private $mls_id = 0;

	/**
	 * Receive the SaaS fetch at the external API boundary.
	 *
	 * @param callable $snapshot_fetcher Returns the raw reconciliation response.
	 * @param int      $mls_id           Connection scope (#279); 0 = unscoped legacy run.
	 */
	public function __construct( callable $snapshot_fetcher, int $mls_id = 0 ) {
		$this->snapshot_fetcher = $snapshot_fetcher;
		$this->mls_id           = $mls_id;
	}

	/**
	 * Atomically claim the singleton run lock.
	 *
	 * The lock is one option row holding array( 'token', 'claimed_at' ).
	 *
	 * Step by step:
	 * 1. Try to create the row. The unique key on option_name lets exactly one
	 *    request succeed.
	 * 2. The row already exists: read it. A lock claimed less than
	 *    LOCK_MAX_AGE ago belongs to a run that may still be working, so this
	 *    request is refused.
	 * 3. Anything else is a lock left behind by a run that was killed (a PHP
	 *    fatal or a host timeout skips the release). That includes a lock in
	 *    the old format, a plain token with no time. Remove it and try to
	 *    create the row once more; when two requests do this together, the
	 *    unique key still lets only one of them win.
	 *
	 * Before this rule the lock had no age: one killed run made every later
	 * run answer "already running" until the plugin was deactivated.
	 *
	 * @return bool True only for the process that created the row.
	 */
	public function acquire_lock(): bool {
		// Connection-scoped sub-run (#279): the per-connection loop already
		// holds the one global lock spanning every sub-run — claim nothing.
		if ( $this->mls_id > 0 ) {
			return true;
		}

		// Step 1: the normal case, the lock is free.
		$this->lock_token = wp_generate_uuid4();
		if ( $this->insert_lock() ) {
			return true;
		}

		// Step 2: a recent lock is respected.
		$current    = $this->read_lock();
		$claimed_at = is_array( $current ) ? (int) ( $current['claimed_at'] ?? 0 ) : 0;
		if ( $claimed_at > time() - self::LOCK_MAX_AGE ) {
			$this->lock_token = '';
			return false;
		}

		// Step 3: take over the abandoned lock.
		$this->delete_lock();
		if ( $this->insert_lock() ) {
			return true;
		}

		$this->lock_token = '';
		return false;
	}

	/**
	 * Release only the lock token owned by this environment instance.
	 *
	 * @return void
	 */
	public function release_lock(): void {
		// Connection-scoped sub-run (#279): the loop owns the global lock and
		// releases it once after the last sub-run — nothing to release here.
		if ( $this->mls_id > 0 ) {
			return;
		}

		$current = $this->read_lock();
		if ( '' !== $this->lock_token && is_array( $current ) && ( $current['token'] ?? '' ) === $this->lock_token ) {
			$this->delete_lock();
		}
		$this->lock_token = '';
	}

	/**
	 * Create the lock row for this instance's token, if no row exists.
	 *
	 * The row is written and read straight in the database, like the import
	 * slot: on a site with a persistent object cache, get_option() and
	 * add_option() can answer from a stale "missing options" list.
	 *
	 * @return bool Whether this request created the row.
	 */
	private function insert_lock(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				self::LOCK_OPTION,
				maybe_serialize(
					array(
						'token'      => $this->lock_token,
						'claimed_at' => time(),
					)
				)
			)
		);
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		return 1 === $inserted;
	}

	/**
	 * Read the stored lock value straight from the database.
	 *
	 * @return mixed The stored value (an array for a current-format lock, a
	 *               string for an old-format one), or null when no lock exists.
	 */
	private function read_lock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::LOCK_OPTION )
		);
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Remove the lock row and its cached copy.
	 *
	 * @return void
	 */
	private function delete_lock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION ), array( '%s' ) );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}

	/**
	 * Detect an hourly sync or an Import Run that is running right now.
	 *
	 * Step by step:
	 * 1. The hourly sync marks its own loop with a 15-minute transient.
	 * 2. Every Import Run, manual or automatic, holds the one site-wide import
	 *    slot from its start until it completes, fails or is stopped. The
	 *    hourly watchdog fails a run whose worker died, which frees the slot.
	 *
	 * The task meta mlsimport_spawn_status is NOT read here. It stays 'started'
	 * forever on a task whose first manual import was stopped or failed, so one
	 * abandoned task used to postpone reconciliation for the whole site, every
	 * hour, and sold listings were never removed.
	 *
	 * @return bool True when reconciliation must postpone.
	 */
	public function import_or_sync_is_active(): bool {
		// Step 1: the hourly sync loop is running.
		if ( get_transient( 'mlsimport_cron_running' ) ) {
			return true;
		}

		// Step 2: an Import Run holds the import slot (read straight from the
		// database, the only reliable read of that row).
		return array() !== Mlsimport_Import_Task_Execution_WordPress_Environment::read_lock();
	}

	/**
	 * Fetch the raw response from the configured SaaS boundary.
	 *
	 * @return array<string, mixed> Raw snapshot response.
	 * @throws RuntimeException When the boundary does not return an array.
	 */
	public function fetch_snapshot(): array {
		$result = call_user_func( $this->snapshot_fetcher );
		if ( ! is_array( $result ) ) {
			throw new RuntimeException( 'Reconciliation snapshot response was not an array.' );
		}
		return $result;
	}

	/**
	 * Ask the MLS, live, which of the keys planned for deletion it still has (#420).
	 *
	 * Step by step:
	 * 1. Resolve the connection: this environment's mls_id, or the current
	 *    connection for the legacy unscoped run.
	 * 2. Send the keys in requests of at most CHECK_BATCH (see the constant).
	 * 3. Trust an answer only when it says success, echoes this mls_id and
	 *    carries a "found" list. Anything else (an error, a transport
	 *    failure, an answer for another MLS) throws, and the module deletes
	 *    nothing in this run.
	 * 4. Return the asked-about keys the MLS reported, in key order.
	 *
	 * @param array<int, string> $listing_keys Keys planned for deletion.
	 * @return array<int, string> The keys the MLS still has.
	 * @throws RuntimeException When the MLS could not be asked.
	 */
	public function check_listings( array $listing_keys ): array {
		global $mlsimport;

		// Step 1: the connection the keys belong to.
		$mls_id = $this->mls_id > 0 ? $this->mls_id : mlsimport_current_mls_id();
		if ( $mls_id <= 0 ) {
			throw new RuntimeException( 'listing_check_no_connection' );
		}

		$live = array();
		// Step 2: one request per batch.
		foreach ( array_chunk( array_values( $listing_keys ), self::CHECK_BATCH ) as $batch ) {
			$answer = $mlsimport->admin->mlsimport_saas_check_listings( $mls_id, $batch );

			// Step 3: only a successful answer for this connection counts.
			if (
				! is_array( $answer )
				|| true !== ( $answer['success'] ?? false )
				|| ! mlsimport_mls_scoped_echo_ok( $answer, $mls_id )
				|| ! isset( $answer['found'] )
				|| ! is_array( $answer['found'] )
			) {
				throw new RuntimeException( 'listing_check_unusable_answer' );
			}
			foreach ( $answer['found'] as $key ) {
				if ( is_string( $key ) ) {
					$live[ $key ] = true;
				}
			}
		}

		// Step 4: keep only keys that were asked about.
		return array_values(
			array_filter(
				$listing_keys,
				static function ( $key ) use ( $live ) {
					return isset( $live[ (string) $key ] );
				}
			)
		);
	}

	/**
	 * Read all active Managed Listings in stable primary-key batches.
	 *
	 * Ownership requires the creating `MLSimport_item_inserted` marker. Draft and
	 * trash posts are excluded in SQL. The creating task and its Protected
	 * Statuses are joined into each row; status is read only when protection
	 * exists because unprotected absence needs no status lookup.
	 *
	 * Connection scope (#279): with a positive mls_id an extra INNER JOIN keeps
	 * only posts whose 'mlsimport_mls_id' provenance stamp (#278) equals this
	 * connection — posts stamped for another connection, orphan-stamped posts,
	 * and unstamped pre-migration posts never enter the inventory at all.
	 *
	 * @return array<int, array<string, mixed>> Complete Managed Listing inventory.
	 * @throws RuntimeException When a database batch cannot be read completely.
	 */
	public function read_managed_listings(): array {
		global $wpdb;

		$listings = array();
		$last_id  = 0;
		// Status reads use the field configuration of THIS connection (#275);
		// mls_id 0 resolves to the current connection, the legacy behavior.
		$fields   = mlsimport_active_field_configuration( false, $this->mls_id );
		$tax_map  = isset( $fields['mls-fields-map-taxonomy'] ) ? $fields['mls-fields-map-taxonomy'] : array();

		// Scoped runs add the provenance join (and its two placeholders) so the
		// connection boundary is enforced by the database, not by later PHP.
		$provenance_join = '';
		$provenance_args = array();
		if ( $this->mls_id > 0 ) {
			$provenance_join = "INNER JOIN {$wpdb->postmeta} provenance
				    ON posts.ID = provenance.post_id AND provenance.meta_key = %s AND provenance.meta_value = %s";
			$provenance_args = array( 'mlsimport_mls_id', (string) $this->mls_id );
		}

		do {
			$wpdb->last_error = '';
			// Intentional batched raw read; ADR-0010 keeps this path SQL-first.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT posts.ID,
					        posts.post_date_gmt,
					        listing_key.meta_value AS listing_key,
					        owner.meta_value AS import_task_id,
					        task.ID AS readable_task_id,
					        MAX(protection.meta_value) AS protected_statuses
					 FROM {$wpdb->posts} posts
					 INNER JOIN {$wpdb->postmeta} listing_key
					    ON posts.ID = listing_key.post_id AND listing_key.meta_key = %s
					 INNER JOIN {$wpdb->postmeta} owner
					    ON posts.ID = owner.post_id AND owner.meta_key = %s AND owner.meta_value != ''
					 {$provenance_join}
					 LEFT JOIN {$wpdb->posts} task
					    ON task.ID = CAST(owner.meta_value AS UNSIGNED)
					   AND task.post_type = 'mlsimport_item' AND task.post_status != 'trash'
					 LEFT JOIN {$wpdb->postmeta} protection
					    ON protection.post_id = task.ID AND protection.meta_key = %s
					 WHERE posts.ID > %d
					   AND posts.post_status NOT IN ('draft', 'trash')
					 GROUP BY posts.ID, posts.post_date_gmt, listing_key.meta_value, owner.meta_value, task.ID
					 ORDER BY posts.ID ASC
					 LIMIT %d",
					array_merge(
						array( '_mlsimport_listing_key', 'MLSimport_item_inserted' ),
						$provenance_args,
						array(
							'mlsimport_item_standardstatusprotect',
							$last_id,
							self::READ_BATCH,
						)
					)
				),
				ARRAY_A
			);

			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new RuntimeException( 'Unable to read the complete Managed Listing inventory.' );
			}

			foreach ( $rows as $row ) {
				$last_id   = (int) $row['ID'];
				$protected = maybe_unserialize( $row['protected_statuses'] );
				$protected = is_array( $protected ) ? $protected : ( '' === (string) $protected ? array() : array( $protected ) );
				$protected = array_values( array_filter( array_map( 'mlsimport_normalize_status_enum', $protected ) ) );

				$status = '';
				if ( ! empty( $protected ) ) {
					$status = mlsimport_read_property_status( $last_id, $tax_map );
				}

				$listings[] = array(
					'id'                 => $last_id,
					'listing_key'        => (string) $row['listing_key'],
					'import_task_id'     => (int) $row['import_task_id'],
					'import_task_exists' => ! empty( $row['readable_task_id'] ),
					'protected_statuses' => $protected,
					'status_readable'    => empty( $protected ) || '' !== $status,
					'status'             => $status,
					// When the import created this post, Unix time UTC (#414).
					// The decision module keeps a listing created after the
					// snapshot was made. An unset date ('0000-00-00') gives
					// 0, which reads as "imported long ago".
					'created_at'         => max( 0, (int) strtotime( $row['post_date_gmt'] . ' UTC' ) ),
				);
			}
			$row_count = count( $rows );
		} while ( self::READ_BATCH === $row_count );

		return $listings;
	}

	/**
	 * Delete one validated Managed Listing with the intentional raw-SQL path.
	 *
	 * Attachments and term relationships use WordPress cleanup APIs. Plugin-owned
	 * standalone rows, comments, postmeta, child posts, and the property post are
	 * then removed before a successful Import History row is recorded.
	 *
	 * @param int    $listing_id  Property post ID.
	 * @param string $listing_key Expected ListingKey from the completed plan.
	 * @param string $reason      Stable successful-deletion reason code.
	 * @return bool True only when the property post was removed.
	 */
	public function delete_managed_listing( int $listing_id, string $listing_key, string $reason ): bool {
		global $mlsimport, $wpdb;

		$post_type = get_post_type( $listing_id );
		$owner_id  = (int) get_post_meta( $listing_id, 'MLSimport_item_inserted', true );
		$live_key  = (string) get_post_meta( $listing_id, '_mlsimport_listing_key', true );
		// Dedupe (issue #282): this raw-SQL path bypasses the WP delete hooks,
		// so the doomed listing's address group is captured here (its meta is
		// gone after the raw delete below) and re-evaluated after success —
		// deleting a flagged winner promotes its hidden loser, and deleting a
		// loser leaves no dangling flag behind.
		$address_key = (string) get_post_meta( $listing_id, 'mlsimport_address_key', true );
		// Telemetry (#283): the deletion counts against the listing's OWN
		// connection — read the provenance stamp (#278) before the raw delete
		// wipes its meta. Covers both scoped and legacy unscoped runs.
		$provenance_mls = (int) get_post_meta( $listing_id, 'mlsimport_mls_id', true );
		if ( ! $post_type || $owner_id <= 0 || '' === $live_key || $live_key !== $listing_key ) {
			return false;
		}
		// Listing Change Events (#222): the last known status is read BEFORE the
		// raw delete wipes the term relationships; it becomes the Removal's old
		// value once the deletion is durable and recorded.
		$status_fields = mlsimport_active_field_configuration( false, $this->mls_id );
		$last_status   = (string) mlsimport_read_property_status(
			$listing_id,
			isset( $status_fields['mls-fields-map-taxonomy'] ) ? $status_fields['mls-fields-map-taxonomy'] : array()
		);
		// Email notifications: the listing details saved by the last write are
		// read here too — the raw delete below wipes them with the post meta.
		$facts = get_post_meta( $listing_id, Mlsimport_Listing_Event_Facts::META_KEY, true );
		$facts = is_array( $facts ) ? $facts : array();

		$allowed_types = array( 'estate_property', 'property', 'mlsimport_property' );
		if ( isset( $mlsimport->admin->env_data ) && method_exists( $mlsimport->admin->env_data, 'get_property_post_type' ) ) {
			$allowed_types[] = $mlsimport->admin->env_data->get_property_post_type();
		}
		if ( ! in_array( $post_type, array_unique( $allowed_types ), true ) ) {
			return false;
		}

		// GitHub issue #287: capture the attachment IDs BEFORE any deletion —
		// they are found by post_parent, which is gone once the post row is —
		// but do NOT delete them yet. File deletion is the only irreversible
		// step, so it must come last: after the post row is confirmed gone.
		$attachments = get_posts(
			array(
				'numberposts' => -1,
				'post_type'   => 'attachment',
				'post_parent' => $listing_id,
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		);

		if ( class_exists( 'Mlsimport_Standalone_Row' ) ) {
			Mlsimport_Standalone_Row::purge_post_relations( $listing_id );
		}
		wp_delete_object_term_relationships( $listing_id, get_object_taxonomies( $post_type ) );

		// Intentional raw cleanup sequence required by ADR-0008. The child-row
		// deletes exclude attachments: their rows and meta must survive this
		// step so wp_delete_attachment() below can still remove their files.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$comments_deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE commentmeta FROM {$wpdb->commentmeta} commentmeta
				 INNER JOIN {$wpdb->comments} comments ON commentmeta.comment_id = comments.comment_ID
				 WHERE comments.comment_post_ID = %d",
				$listing_id
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$comments = $wpdb->delete( $wpdb->comments, array( 'comment_post_ID' => $listing_id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$meta = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d OR post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type != 'attachment')", $listing_id, $listing_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$posts = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE (post_parent = %d AND post_type != 'attachment') OR ID = %d", $listing_id, $listing_id ) );

		if ( false === $comments_deleted || false === $comments || false === $meta || false === $posts || $posts < 1 ) {
			// Nothing irreversible has happened: the listing (and every
			// attachment file) is fully intact and the next run retries it.
			return false;
		}

		// The post row is durably gone; deleting the now-orphaned attachments
		// (rows, meta, and files) can no longer strand a visible listing. A
		// failure here leaves only an invisible orphaned attachment.
		foreach ( $attachments as $attachment_id ) {
			wp_delete_attachment( (int) $attachment_id, true );
		}

		clean_post_cache( $listing_id );
		// Dedupe (issue #282): the post row is durably gone — settle the
		// surviving copies of its address group (promote a hidden loser).
		if ( '' !== $address_key && function_exists( 'mlsimport_dedupe_evaluate' ) ) {
			mlsimport_dedupe_evaluate( $address_key, (string) $post_type );
		}
		mlsimport_record_activity( 'deleted', $listing_id, $listing_key, $owner_id, 'reconciliation', '', '', $reason );
		mlsimport_telemetry_bump( 'deleted', 1, $provenance_mls );
		// A Removal (#222): the listing vanished from the MLS snapshot, so there
		// is no incoming status — new_value stays ''.
		Mlsimport_Listing_Events::record(
			array(
				'mls_id'      => $provenance_mls,
				'listing_key' => $listing_key,
				'post_id'     => $listing_id,
				'task_id'     => $owner_id,
				'facts'       => $facts,
			),
			array(
				array(
					'type' => 'removed',
					'old'  => $last_status,
					'new'  => '',
				),
			)
		);
		return true;
	}

	/**
	 * Schedule one deduplicated single retry after the requested delay.
	 *
	 * @param int $delay_seconds Delay from current time.
	 * @return void
	 */
	public function schedule_retry( int $delay_seconds ): void {
		if ( false === wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + $delay_seconds, self::RETRY_HOOK );
		}
	}
}
