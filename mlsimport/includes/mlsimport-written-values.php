<?php
/**
 * Clear the listing values the MLS no longer sends.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * A listing update only writes the values that arrive, and the SaaS leaves an
 * empty value out of the listing. So when an agent removed an open house, a
 * virtual tour link or a feature at the MLS, nothing arrived for it and the
 * old value stayed on the site with no end date.
 *
 * THE RULE
 * --------
 * Each write records the names (post meta keys, taxonomies) it wrote on the
 * listing. The next write clears every name that was written last time and is
 * not written this time. Only names the import itself wrote are ever cleared:
 * a value typed by hand, or written by the theme, is never in the record.
 *
 * A listing has two writers, and each records its own names:
 *   - 'core'  the shared write (Mlsimport_Stored_Listing_WordPress_Environment):
 *             the SaaS theme meta block, the mapped custom meta keys and the
 *             taxonomies;
 *   - 'theme' the theme adapter (enviroment/*Class.php): its custom fields.
 * A name one writer dropped is not cleared while the other writer still
 * writes it.
 *
 * The record starts with the first write after this code is installed, so a
 * value is cleared only when it was written at least once since then.
 *
 * Public interface:
 *   mlsimport_written_values_dropped( $id, $kind, $writer, $names )  record + return the dropped names
 *   mlsimport_clear_dropped_meta( $id, $writer, $keys )              delete the dropped meta keys
 *   mlsimport_clear_dropped_terms( $id, $writer, $taxonomies )       empty the dropped taxonomies
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Record the names one writer wrote on a listing and return the ones it dropped.
 *
 * The record is one protected post meta row:
 *   _mlsimport_written_values = array( kind => array( writer => names ) )
 *
 * Step by step:
 * 1. Read the record and this writer's names from the previous write.
 * 2. Replace them with the names of this write and save the record.
 * 3. Return the previous names that no writer of this kind holds any more.
 *    Meta keys are compared without case, like WordPress stores them.
 *
 * @param int      $listing_id Listing post id.
 * @param string   $kind       'meta' (post meta keys) or 'tax' (taxonomies).
 * @param string   $writer     'core' or 'theme'.
 * @param string[] $names      The names written by this write.
 * @return string[] Names written last time and not written now.
 */
function mlsimport_written_values_dropped( int $listing_id, string $kind, string $writer, array $names ): array {
	// Step 1: the record, and what this writer wrote last time.
	$record   = get_post_meta( $listing_id, '_mlsimport_written_values', true );
	$record   = is_array( $record ) ? $record : array();
	$previous = (array) ( $record[ $kind ][ $writer ] ?? array() );

	// Step 2: this write's names replace them.
	$record[ $kind ][ $writer ] = array_values( array_unique( array_map( 'strval', $names ) ) );
	update_post_meta( $listing_id, '_mlsimport_written_values', $record );

	// Step 3: previous names nobody holds now (the other writer's names count).
	$held = array_merge( ...array_values( array_map( 'array_values', (array) $record[ $kind ] ) ) );
	return array_values( array_udiff( array_map( 'strval', $previous ), $held, 'strcasecmp' ) );
}

/**
 * Delete the post meta keys a writer wrote last time and does not write now.
 *
 * @param int      $listing_id Listing post id.
 * @param string   $writer     'core' or 'theme'.
 * @param string[] $keys       The meta keys written by this write.
 * @return void
 */
function mlsimport_clear_dropped_meta( int $listing_id, string $writer, array $keys ): void {
	foreach ( mlsimport_written_values_dropped( $listing_id, 'meta', $writer, $keys ) as $key ) {
		delete_post_meta( $listing_id, $key );
	}
}

/**
 * Empty the taxonomies a writer filled last time and does not fill now.
 *
 * @param int      $listing_id Listing post id.
 * @param string   $writer     'core' or 'theme'.
 * @param string[] $taxonomies The taxonomies written by this write.
 * @return void
 */
function mlsimport_clear_dropped_terms( int $listing_id, string $writer, array $taxonomies ): void {
	foreach ( mlsimport_written_values_dropped( $listing_id, 'tax', $writer, $taxonomies ) as $taxonomy ) {
		// A taxonomy that is no longer registered has nothing to empty.
		if ( taxonomy_exists( $taxonomy ) ) {
			wp_set_object_terms( $listing_id, array(), $taxonomy, false );
		}
	}
}
