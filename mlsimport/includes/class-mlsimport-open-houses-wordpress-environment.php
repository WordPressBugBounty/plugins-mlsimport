<?php
/**
 * The WordPress side of Mlsimport_Open_Houses (issue #404): post meta, the
 * label terms, the active mode, and the expiry job's listing query.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site operations for Mlsimport_Open_Houses, backed by WordPress.
 */
class Mlsimport_Open_Houses_WordPress_Environment implements Mlsimport_Open_Houses_Environment {

	/**
	 * {@inheritDoc}
	 */
	public function get_meta( int $listing_id, string $key ) {
		return get_post_meta( $listing_id, $key, true );
	}

	/**
	 * {@inheritDoc}
	 */
	public function update_meta( int $listing_id, string $key, $value ): void {
		update_post_meta( $listing_id, $key, $value );
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete_meta( int $listing_id, string $key ): void {
		delete_post_meta( $listing_id, $key );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Any post type: the meta key only exists on imported listings. Ids only,
	 * so a large site does not load full posts.
	 */
	public function due_listings( int $now ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'any',
					'fields'           => 'ids',
					'numberposts'      => -1,
					'suppress_filters' => true,
					'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => Mlsimport_Open_Houses::META_NEXT_END,
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
				)
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function theme_id(): int {
		return (int) mlsimport_resolve_theme_id();
	}

	/**
	 * {@inheritDoc}
	 *
	 * Append mode (last argument true) keeps the listing's other terms.
	 */
	public function add_term( int $listing_id, string $taxonomy, string $name ): void {
		if ( taxonomy_exists( $taxonomy ) ) {
			wp_set_object_terms( $listing_id, array( $name ), $taxonomy, true );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * A term that does not exist yet (no listing has had an open house) has
	 * nothing to remove, and asking WordPress 7.2 to remove it by name raises
	 * a PHP warning (issue #441).
	 */
	public function remove_term( int $listing_id, string $taxonomy, string $name ): void {
		if ( taxonomy_exists( $taxonomy ) && term_exists( $name, $taxonomy ) ) {
			wp_remove_object_terms( $listing_id, array( $name ), $taxonomy );
		}
	}
}
