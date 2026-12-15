<?php
/**
 * Where a listing's MLS status is stored, and how to read it.
 *
 *   mlsimport_status_taxonomy()      pure: which taxonomy holds the status.
 *   mlsimport_read_property_status() reads the stored status of one property
 *                                    (taxonomy term, Real Homes meta, or the
 *                                    saved listing details when the theme has
 *                                    no status taxonomy, as on WpEstate).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return the taxonomy that holds a listing's MLS status.
 *
 * Honors the user's StandardStatus field mapping (the global
 * mls-fields-map-taxonomy array) and falls back to the theme default when
 * StandardStatus is not mapped.
 *
 * @param mixed  $taxonomy_map     The mls-fields-map-taxonomy array (anything else is treated as unmapped).
 * @param string $default_taxonomy The theme's default status taxonomy.
 * @return string
 */
function mlsimport_status_taxonomy( $taxonomy_map, $default_taxonomy ) {
	// Honor an explicit StandardStatus remap when the map array supplies one.
	if ( is_array( $taxonomy_map ) && isset( $taxonomy_map['StandardStatus'] ) ) {
		$mapped = trim( (string) $taxonomy_map['StandardStatus'] );
		// A non-empty mapping wins over the theme default.
		if ( '' !== $mapped ) {
			return $mapped;
		}
	}

	// Unmapped (or blank) -> fall back to the theme's default status taxonomy.
	return $default_taxonomy;
}

/**
 * Read the MLS status stored on a property, normalized for comparison.
 *
 * Each mode keeps status somewhere else, so the property's OWN post type picks
 * the source — not whichever theme happens to be active. Standalone (990)
 * listings are `mlsimport_property` and carry their status in the
 * mlsimport_status taxonomy (see class-mlsimport-standalone-reso-map.php, which
 * writes StandardStatus to `tax:mlsimport_status`); reading them through the
 * active theme's taxonomy returns '' and makes reconciliation delete every
 * listing it looks at.
 *
 * Step by step:
 * 1. Pick the status taxonomy from the property's post type (a StandardStatus
 *    remap in the field mapping wins). Real Homes reads its meta and returns.
 * 2. Return the first status term, normalized.
 * 3. No term and the taxonomy is not registered on the site (WpEstate):
 *    return the status saved with the listing details on the last write.
 * 4. Otherwise the property carries no status: return ''.
 *
 * @param int   $property_id  The property post.
 * @param mixed $taxonomy_map The mls-fields-map-taxonomy array (user remap of StandardStatus).
 * @return string Normalized status, or '' when the property carries none.
 */
function mlsimport_read_property_status( $property_id, $taxonomy_map = array() ) {
	if ( 'mlsimport_property' === get_post_type( $property_id ) ) {
		// Standalone (990).
		$taxonomy = mlsimport_status_taxonomy( $taxonomy_map, 'mlsimport_status' );
	} elseif ( post_type_exists( 'estate_property' ) ) {
		// WPResidence / WpEstate.
		$taxonomy = mlsimport_status_taxonomy( $taxonomy_map, 'property_status' );
	} elseif ( post_type_exists( 'property' ) && taxonomy_exists( 'property_label' ) ) {
		// Houzez.
		$taxonomy = mlsimport_status_taxonomy( $taxonomy_map, 'property_label' );
	} else {
		// Real Homes keeps status in post meta, not a taxonomy.
		return mlsimport_normalize_status_enum( get_post_meta( $property_id, 'inspiry_property_label', true ) );
	}

	// Read the status term(s) attached to the property in the resolved taxonomy.
	$terms = get_the_terms( $property_id, $taxonomy );
	if ( empty( $terms ) || ! is_array( $terms ) ) {
		// WpEstate does not register property_status, so the status term is
		// never stored there and reconciliation could not tell a protected
		// listing from an unprotected one (it kept every vanished listing).
		// When the taxonomy does not exist on the site, use the status the
		// plugin saved with the listing details on its last write
		// (already normalized; key Mlsimport_Listing_Event_Facts::META_KEY).
		if ( ! taxonomy_exists( $taxonomy ) ) {
			$facts = get_post_meta( $property_id, '_mlsimport_listing_facts', true );
			return is_array( $facts ) ? (string) ( $facts['status'] ?? '' ) : '';
		}
		// The taxonomy exists and the property has no term -> no status.
		return '';
	}

	// Use the first term's name as the status, normalized for comparison.
	// Skip the plugin's own "Open House" label (Mlsimport_Open_Houses::LABEL):
	// it shares this taxonomy with the MLS status on WpResidence and Houzez but
	// is not a status. Terms come sorted by name, so on a Pending listing it
	// would otherwise be read first. Compared normalized: a site may already
	// have the term spelled "open house", and WordPress reuses it for our label.
	foreach ( $terms as $term ) {
		$status = mlsimport_normalize_status_enum( $term->name );
		if ( 'openhouse' !== $status ) {
			return $status;
		}
	}
	return '';
}
