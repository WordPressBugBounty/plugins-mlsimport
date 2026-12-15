<?php
/**
 * VOW gate: listings in chosen statuses (Closed by default) for registered
 * visitors only. Standalone mode (990).
 *
 * Why: a VOW data feed (TRREB/PropTx, NAR VOW policy) lets a site show sold
 * listings only to visitors who registered and accepted Terms of Use. With the
 * "vow_gate" setting on, a visitor who is not allowed (see viewer_allowed())
 * never gets a listing in one of the "vow_statuses": not in a search, a card,
 * a map pin, a feed or a sitemap. Off by default, so no site changes until the
 * owner turns it on.
 *
 * This file is the ONE rule. Every surface asks it; none decides by itself.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The VOW gate rule and the SQL fragment that applies it.
 */
class Mlsimport_Vow_Gate {

	/**
	 * The statuses the owner can choose from, as normalized key => label.
	 *
	 * The keys are mlsimport_normalize_status_enum() forms ("activeundercontract"),
	 * which is how a stored status is compared, whatever spacing the feed used.
	 * The list is the RESO StandardStatus list every feed maps to.
	 *
	 * @return array<string,string>
	 */
	public static function status_catalog(): array {
		return array(
			'active'              => __( 'Active', 'mlsimport' ),
			'activeundercontract' => __( 'Active Under Contract', 'mlsimport' ),
			'comingsoon'          => __( 'Coming Soon', 'mlsimport' ),
			'pending'             => __( 'Pending', 'mlsimport' ),
			'closed'              => __( 'Closed (sold)', 'mlsimport' ),
			'expired'             => __( 'Expired', 'mlsimport' ),
			'withdrawn'           => __( 'Withdrawn', 'mlsimport' ),
			'canceled'            => __( 'Canceled', 'mlsimport' ),
			'hold'                => __( 'Hold', 'mlsimport' ),
		);
	}

	/**
	 * Default for the status list: Closed on, every other status off.
	 *
	 * Shaped like every other on/off list setting ({ active, inactive }).
	 *
	 * @return array{active:string[],inactive:string[]}
	 */
	public static function status_default(): array {
		$all = array_keys( self::status_catalog() );
		return array(
			'active'   => array( 'closed' ),
			'inactive' => array_values( array_diff( $all, array( 'closed' ) ) ),
		);
	}

	/**
	 * The statuses hidden from visitors who are not allowed.
	 *
	 * Step by step:
	 * 1. Gate switched off (or not standalone settings): nothing is hidden.
	 * 2. Otherwise the statuses ticked in the "vow_statuses" setting.
	 *
	 * @return string[] Normalized status keys; empty when the gate is off.
	 */
	public static function restricted_statuses(): array {
		// Step 1: the switch, which exists in standalone mode only.
		if ( ( function_exists( 'mlsimport_is_standalone_mode' ) && ! mlsimport_is_standalone_mode() )
			|| 'yes' !== mlsimport_standalone_option( 'vow_gate', 'no' ) ) {
			return array();
		}
		// Step 2: the ticked statuses (the "active" half of the on/off list).
		$value    = mlsimport_standalone_option( 'vow_statuses' );
		$statuses = is_array( $value ) && isset( $value['active'] ) ? (array) $value['active'] : array();
		/** Filter the statuses only allowed visitors see. @since 7.3 */
		return array_values( (array) apply_filters( 'mlsimport_vow_restricted_statuses', $statuses ) );
	}

	/**
	 * User meta key holding the date (UTC, MySQL format) the user accepted the
	 * Terms of Use. Kept as the registration record a VOW agreement asks for.
	 */
	const TERMS_META = 'mlsimport_vow_terms_accepted';

	/**
	 * Record that a user accepted the Terms of Use (now).
	 *
	 * @param int $user_id User who accepted.
	 * @return void
	 */
	public static function accept_terms( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		update_user_meta( $user_id, self::TERMS_META, current_time( 'mysql', true ) );
		/** Fires after a user accepted the VOW Terms of Use. @since 7.3 */
		do_action( 'mlsimport_vow_terms_accepted', $user_id );
	}

	/**
	 * Whether a user has accepted the Terms of Use.
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public static function terms_accepted( int $user_id ): bool {
		return $user_id > 0 && '' !== (string) get_user_meta( $user_id, self::TERMS_META, true );
	}

	/**
	 * Whether a visitor may see restricted listings.
	 *
	 * Step by step:
	 * 1. Not logged in: no.
	 * 2. Can edit listings (administrators, the only role that can since 7.2.11): yes, never asked for terms.
	 * 3. Otherwise: only after accepting the Terms of Use.
	 *
	 * @param int|null $user_id User to check; null = the current visitor.
	 * @return bool
	 */
	public static function viewer_allowed( ?int $user_id = null ): bool {
		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		if ( $user_id <= 0 ) {
			// Step 1.
			$allowed = false;
		} elseif ( user_can( $user_id, 'edit_mlsimport_properties' ) ) {
			// Step 2.
			$allowed = true;
		} else {
			// Step 3.
			$allowed = self::terms_accepted( $user_id );
		}
		/** Filter whether this user may see restricted listings. @since 7.3 */
		return (bool) apply_filters( 'mlsimport_vow_viewer_allowed', $allowed, $user_id );
	}

	/**
	 * The statuses hidden from this visitor: empty when they may see everything.
	 *
	 * @param int|null $user_id User to check; null = the current visitor.
	 * @return string[]
	 */
	public static function hidden_for( ?int $user_id = null ): array {
		$statuses = self::restricted_statuses();
		if ( empty( $statuses ) || self::viewer_allowed( $user_id ) ) {
			return array();
		}
		return $statuses;
	}

	/**
	 * Whether a listing in this status is hidden from the visitor.
	 *
	 * For paths that already hold one listing's status (the Featured Property
	 * card reads its row).
	 *
	 * @param string   $status  Status as stored or sent by the feed ("Closed").
	 * @param int|null $user_id User to check; null = the current visitor.
	 * @return bool
	 */
	public static function hides_status( string $status, ?int $user_id = null ): bool {
		$hidden = self::hidden_for( $user_id );
		return ! empty( $hidden ) && in_array( mlsimport_normalize_status_enum( $status ), $hidden, true );
	}

	/**
	 * A status list without the statuses hidden from the visitor.
	 *
	 * Live mode: a visitor's status filter must never ask the MLS for a hidden
	 * status. An emptied list falls back to the live search's own Active baseline.
	 *
	 * @param string[] $statuses Statuses as the search sends them ("Closed").
	 * @return string[]
	 */
	public static function visible_statuses( array $statuses ): array {
		return array_values(
			array_filter(
				$statuses,
				static function ( $status ) {
					return ! self::hides_status( (string) $status );
				}
			)
		);
	}

	/**
	 * Live MLS records without the ones hidden from the visitor.
	 *
	 * Live answers are cached and shared by every visitor, so this runs on the
	 * visitor's own request, after the cache.
	 *
	 * @param array[] $records Raw RESO records (StandardStatus as the feed sends it).
	 * @return array[]
	 */
	public static function filter_records( array $records ): array {
		if ( empty( self::hidden_for() ) ) {
			return $records;
		}
		return array_values(
			array_filter(
				$records,
				static function ( $record ) {
					return ! ( is_array( $record ) && self::hides_status( (string) ( $record['StandardStatus'] ?? '' ) ) );
				}
			)
		);
	}

	/**
	 * Whether this listing post is hidden from the visitor, read from its
	 * listings-table row. A listing with no row is not hidden (nothing known).
	 *
	 * @param int      $post_id Listing post ID.
	 * @param int|null $user_id User to check; null = the current visitor.
	 * @return bool
	 */
	public static function hides_post( int $post_id, ?int $user_id = null ): bool {
		global $wpdb;
		if ( empty( self::hidden_for( $user_id ) ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'mlsimport_listings';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE post_id = %d", $post_id ) );
		return null !== $status && self::hides_status( (string) $status, $user_id );
	}

	/**
	 * The WHERE fragment that leaves hidden listings out of a listings-table query.
	 *
	 * The table keeps the feed's own status text ("Closed", "Active Under
	 * Contract"), so the column is compared in normalized form: lowercased,
	 * spaces removed, exactly like mlsimport_normalize_status_enum().
	 *
	 * @param string   $alias   Alias of the listings table in the query.
	 * @param int|null $user_id User to check; null = the current visitor.
	 * @return array{where:string,args:array} Fragment starting with " AND ", or '' when nothing is hidden.
	 */
	public static function where_fragment( string $alias = 'L', ?int $user_id = null ): array {
		$hidden = self::hidden_for( $user_id );
		if ( empty( $hidden ) ) {
			return array( 'where' => '', 'args' => array() );
		}
		return array(
			'where' => ' AND NOT ' . self::status_in_sql( $alias, count( $hidden ) ),
			'args'  => $hidden,
		);
	}

	/**
	 * "The row's status is one of N statuses", in normalized form, with N %s
	 * placeholders for the normalized keys.
	 *
	 * @param string $alias Listings table alias.
	 * @param int    $count Number of statuses.
	 * @return string SQL condition in parentheses.
	 */
	public static function status_in_sql( string $alias, int $count ): string {
		$placeholders = implode( ', ', array_fill( 0, $count, '%s' ) );
		return "(REPLACE(LOWER({$alias}.status), ' ', '') IN ({$placeholders}))";
	}
}
