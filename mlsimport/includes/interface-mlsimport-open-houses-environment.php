<?php
/**
 * The WordPress side of Mlsimport_Open_Houses (issue #404).
 *
 * Mlsimport_Open_Houses decides what a listing's Open Houses are; this
 * interface is everything it needs from the site to save that. The real
 * implementation wraps post meta; the dev tests use an in-memory one.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site operations used by Mlsimport_Open_Houses.
 */
interface Mlsimport_Open_Houses_Environment {

	/**
	 * Read one listing meta value.
	 *
	 * @param int    $listing_id Listing post id.
	 * @param string $key        Meta key.
	 * @return mixed Stored value, '' when missing.
	 */
	public function get_meta( int $listing_id, string $key );

	/**
	 * Write one listing meta value.
	 *
	 * @param int    $listing_id Listing post id.
	 * @param string $key        Meta key.
	 * @param mixed  $value      Value to store.
	 * @return void
	 */
	public function update_meta( int $listing_id, string $key, $value ): void;

	/**
	 * Remove one listing meta value.
	 *
	 * @param int    $listing_id Listing post id.
	 * @param string $key        Meta key.
	 * @return void
	 */
	public function delete_meta( int $listing_id, string $key ): void;

	/**
	 * Listings whose stored next Open House has ended by $now
	 * (meta mlsimport_open_house_next_end <= $now).
	 *
	 * @param int $now Current Unix timestamp.
	 * @return int[] Listing post ids.
	 */
	public function due_listings( int $now ): array;

	/**
	 * The active mode id: 990 standalone, 991 WpResidence, 992 Houzez,
	 * 993 Real Homes, 994 WpEstate.
	 *
	 * @return int
	 */
	public function theme_id(): int;

	/**
	 * Add one term to a listing, keeping its other terms in that taxonomy.
	 *
	 * @param int    $listing_id Listing post id.
	 * @param string $taxonomy   Taxonomy.
	 * @param string $name       Term name.
	 * @return void
	 */
	public function add_term( int $listing_id, string $taxonomy, string $name ): void;

	/**
	 * Remove one term from a listing, keeping its other terms.
	 *
	 * @param int    $listing_id Listing post id.
	 * @param string $taxonomy   Taxonomy.
	 * @param string $name       Term name.
	 * @return void
	 */
	public function remove_term( int $listing_id, string $taxonomy, string $name ): void;
}
