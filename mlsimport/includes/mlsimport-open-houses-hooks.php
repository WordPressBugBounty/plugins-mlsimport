<?php
/**
 * Open Houses wiring (issue #404): when they are saved and when they expire.
 *
 * 1. After every committed listing write (the Stored Listing Write success and
 *    warning events), the listing's `open_houses` from the listings API is
 *    saved by Mlsimport_Open_Houses::store(). REALTOR.ca's come under
 *    `open_houses_local` (issue #441): their times are local hours, which
 *    7.2.11 and older would show on the wrong date, so they never see them.
 *    The key is null when the API's Open House request failed and missing when
 *    the provider is not supported yet: then nothing changes.
 * 2. The hourly `mlsimport_open_house_expiry` job removes ended Open Houses
 *    and the label, without calling the MLS.
 *
 * Extension hooks:
 * - filter `mlsimport_open_houses_records` ( array|null $records, int $listing_id, array $property )
 *   lets a site change the raw records before they are saved.
 * - action `mlsimport_open_houses_saved` ( int $listing_id ) after a save.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Open Houses module for this request, on the site clock.
 *
 * @return Mlsimport_Open_Houses
 */
function mlsimport_open_houses() {
	return new Mlsimport_Open_Houses( new Mlsimport_Open_Houses_WordPress_Environment(), time(), wp_timezone() );
}

/**
 * Save a listing's Open Houses after its write was committed.
 *
 * Step by step:
 * 1. Only a write that left a listing in place counts (created, updated,
 *    unchanged, saved with warnings); skipped and deleted ones do not.
 * 2. Read `open_houses` from the incoming listing, or `open_houses_local`
 *    (REALTOR.ca) when it is missing: a list, or null when there is none.
 * 3. Store it.
 *
 * @param array $result   Stored Listing Write result (outcome, listing_id).
 * @param array $property Incoming listing from the listings API.
 * @return void
 */
function mlsimport_open_houses_after_write( $result, $property ) {
	// Step 1: only listings that are still there.
	$listing_id = (int) ( $result['listing_id'] ?? 0 );
	$outcome    = (string) ( $result['outcome'] ?? '' );
	if ( $listing_id <= 0 || ! in_array( $outcome, array( 'created', 'updated', 'unchanged', 'saved-with-warnings' ), true ) ) {
		return;
	}

	// Step 2: list or unknown.
	$records = is_array( $property ) ? ( $property['open_houses'] ?? $property['open_houses_local'] ?? null ) : null;
	$records = is_array( $records ) ? $records : null;
	$records = apply_filters( 'mlsimport_open_houses_records', $records, $listing_id, $property );

	// Step 3: store.
	mlsimport_open_houses()->store( $listing_id, $records );
	do_action( 'mlsimport_open_houses_saved', $listing_id );
}
add_action( 'mlsimport_stored_listing_write_success', 'mlsimport_open_houses_after_write', 10, 2 );
add_action( 'mlsimport_stored_listing_write_warning', 'mlsimport_open_houses_after_write', 10, 2 );

/**
 * The hourly expiry job.
 *
 * @return void
 */
function mlsimport_open_houses_expiry() {
	mlsimport_open_houses()->expire_due();
}
add_action( 'mlsimport_open_house_expiry', 'mlsimport_open_houses_expiry' );

/**
 * Standalone: copy the next Open House end time into the listings fast table
 * whenever its meta changes (save after a write, expiry job, removal), so the
 * card badge and the "Open house" search filter follow it at once.
 *
 * @param int|int[] $meta_id    Meta row id(s) (unused).
 * @param int       $post_id    Listing post id.
 * @param string    $meta_key   Meta key.
 * @param mixed     $meta_value New value (ignored on delete).
 * @return void
 */
function mlsimport_open_houses_sync_table( $meta_id, $post_id, $meta_key, $meta_value = 0 ) {
	if ( Mlsimport_Open_Houses::META_NEXT_END !== $meta_key || 990 !== mlsimport_resolve_theme_id() || ! class_exists( 'Mlsimport_Standalone_Table' ) ) {
		return;
	}
	global $wpdb;
	$value = 'deleted_post_meta' === current_filter() ? 0 : (int) $meta_value;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->update( Mlsimport_Standalone_Table::table_name(), array( 'open_house_end' => $value ), array( 'post_id' => (int) $post_id ) );
}
add_action( 'added_post_meta', 'mlsimport_open_houses_sync_table', 10, 4 );
add_action( 'updated_post_meta', 'mlsimport_open_houses_sync_table', 10, 4 );
add_action( 'deleted_post_meta', 'mlsimport_open_houses_sync_table', 10, 4 );

if ( ! wp_next_scheduled( 'mlsimport_open_house_expiry' ) ) {
	wp_schedule_event( time(), 'hourly', 'mlsimport_open_house_expiry' );
}
