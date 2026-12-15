<?php
/**
 * VOW gate hooks: where WordPress itself would show a hidden listing.
 *
 * The rule lives in Mlsimport_Vow_Gate (class-mlsimport-vow-gate.php). This file
 * only connects it to the paths that do not go through the plugin's own
 * listings search:
 * - every WP_Query for listing posts (cards and map pins by ID, REST route,
 *   RSS feed, site search, WordPress's own sitemap, agent listing counts);
 * - the Home Comparison report's sold section;
 * - Rank Math's sitemap.
 *
 * The plugin's search (Mlsimport_Standalone_Listings_Query), the Featured
 * Property card, the listing page redirect (Mlsimport_Vow_Gate_Page), saved
 * search alerts and live mode ask the rule directly.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress hooks of the VOW gate.
 */
class Mlsimport_Vow_Gate_Hooks {

	/**
	 * Hook the gate into WordPress. Called on init.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'posts_clauses', array( __CLASS__, 'posts_clauses' ), 10, 2 );
		add_filter( 'mlsimport_home_comparison_report', array( __CLASS__, 'home_comparison_report' ), 10, 2 );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'rank_math_sitemap_entry' ), 10, 3 );
	}

	/**
	 * Leave hidden listings out of Rank Math's sitemap (it builds its own
	 * queries, so the posts_clauses rule does not reach it).
	 *
	 * Decided as a guest, whoever happens to trigger the build: Rank Math caches
	 * the sitemap, and an administrator's visit must not cache hidden listings
	 * for search engines.
	 *
	 * @param array|false $url    Sitemap entry, or false when already dropped.
	 * @param string      $type   Entry type ('post', 'term', ...).
	 * @param mixed       $object The post (or term) behind the entry.
	 * @return array|false
	 */
	public static function rank_math_sitemap_entry( $url, $type, $object ) {
		if ( $object instanceof WP_Post && 'mlsimport_property' === $object->post_type && Mlsimport_Vow_Gate::hides_post( (int) $object->ID, 0 ) ) {
			return false;
		}
		return $url;
	}

	/**
	 * Drop the Home Comparison report's sold section for someone who may not see
	 * Closed listings.
	 *
	 * The report is built in a background job, so the visitor who asked for it
	 * is read from the request ('user_id', stored at submit; a request without
	 * one counts as a guest).
	 *
	 * @param array $report  Report with 'sold' and 'active'.
	 * @param array $subject The homeowner request.
	 * @return array
	 */
	public static function home_comparison_report( $report, $subject ) {
		$user_id = (int) ( $subject['user_id'] ?? 0 );
		if ( is_array( $report ) && Mlsimport_Vow_Gate::hides_status( 'Closed', $user_id ) ) {
			$report['sold'] = array();
		}
		return $report;
	}

	/**
	 * Leave hidden listings out of every WordPress query for listing posts.
	 *
	 * Covers the paths that load listings as posts instead of searching the
	 * listings table: cards and map pins asked for by ID, the REST route, the
	 * RSS feed, site search and WordPress's own sitemap.
	 *
	 * Step by step:
	 * 1. Only queries for the listing post type.
	 * 2. The main query of a single listing page is left alone: that page
	 *    redirects to the gate page instead of a 404 (Mlsimport_Vow_Gate_Page).
	 * 3. Nothing hidden for this visitor: the query is unchanged.
	 * 4. Otherwise: AND NOT EXISTS (a listings-table row in a hidden status).
	 *
	 * @param array    $clauses WP_Query SQL clauses.
	 * @param WP_Query $query   The query.
	 * @return array
	 */
	public static function posts_clauses( $clauses, $query ) {
		global $wpdb;

		// Step 1: listing queries only.
		$types = (array) $query->get( 'post_type' );
		if ( ! in_array( 'mlsimport_property', $types, true ) ) {
			return $clauses;
		}
		// Step 2: the single listing page itself.
		if ( $query->is_main_query() && $query->is_singular() ) {
			return $clauses;
		}
		// Step 3: nothing to hide.
		$hidden = Mlsimport_Vow_Gate::hidden_for();
		if ( empty( $hidden ) ) {
			return $clauses;
		}
		// Step 4: exclude posts whose row IS in a hidden status. The values bind
		// through prepare(); the table names are fixed.
		$table = $wpdb->prefix . 'mlsimport_listings';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names; values are placeholders.
		$clauses['where'] .= $wpdb->prepare( " AND NOT EXISTS (SELECT 1 FROM {$table} VG WHERE VG.post_id = {$wpdb->posts}.ID AND " . Mlsimport_Vow_Gate::status_in_sql( 'VG', count( $hidden ) ) . ')', $hidden );
		return $clauses;
	}
}
