<?php
/**
 * Standalone AI tools for administrator-created client searches (issue #380).
 * The registered ability supplies administrator authorization; the shared
 * management operations enforce it again and own validation, duplicate reuse,
 * confirmation invitations and editing. Responses never expose link tokens.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Describe the client-search tools and their public inputs.
 * Criteria use the existing results-page vocabulary, including custom rows.
 *
 * @return array Tool definitions for the standalone ability registry.
 */
function mlsimport_mcp_saved_search_actions(): array {
	$criteria = array(
		'type' => 'object', 'additionalProperties' => true,
		'description' => 'Search filters using results-page keys: city, state, zip, area, county, high_school_district, features, label, status, property_type, listing_type (arrays or comma lists); price_min/max, beds, baths, sqft_min/max, lot_min/max, year_min/max, garage_min, stories, hoa_max, dom_max, list_date_min, subdivision, listing_id (public MLS number), location, keywords, agent, polygon. custom_parameters is an array of {field, compare, value}; compare is equals, not_equals, greater_than, less_than or contains. At least one filter is required. All filters are supported even if hidden on the public form.',
	);
	return array(
		'create-saved-search' => array(
			'label' => 'Create a client saved search',
			'description' => 'Creates a pending client search and sends a confirmation invitation. Alerts start only when the recipient confirms. Requires a configured published Search results page. An identical pending or active search for this email is returned without another email. An unsubscribed search is not reactivated. A mail failure leaves the new search pending and returns ok=false with its id.',
			'input' => array( 'name' => array( 'type' => 'string' ), 'email' => array( 'type' => 'string' ), 'criteria' => $criteria ),
			'required' => array( 'name', 'email', 'criteria' ),
			'callback' => 'mlsimport_mcp_create_saved_search', 'changes' => true,
		),
		'update-saved-search' => array(
			'label' => 'Edit a client saved search',
			'description' => 'Edits the name and/or replaces the complete criteria of a search from people-read (action list-saved-searches). Omit criteria to keep them. Email is fixed: create a new search for a different address. Status, confirmation and unsubscribe state are preserved; editing sends no email and never reactivates a search.',
			'input' => array( 'search_id' => array( 'type' => 'integer' ), 'name' => array( 'type' => 'string' ), 'criteria' => $criteria ),
			'required' => array( 'search_id' ),
			'callback' => 'mlsimport_mcp_update_saved_search', 'changes' => true,
		),
	);
}

/**
 * Create through the shared administrator operation, then return safe read-back.
 *
 * @param array $input Name, email and search criteria.
 * @return array Outcome and saved search without its confirmation credential.
 */
function mlsimport_mcp_create_saved_search( array $input ): array {
	$result = Mlsimport_Saved_Search_Management::create( $input );
	if ( $result['id'] ) {
		$search = Mlsimport_Saved_Search::get( $result['id'] );
		unset( $search['token'] );
		$result['search'] = $search;
	}
	return $result;
}

/**
 * Edit through the same operation as wp-admin and return its safe read-back.
 *
 * @param array $input Search id and changed fields.
 * @return array Outcome and saved search without its link token.
 */
function mlsimport_mcp_update_saved_search( array $input ): array {
	$result = Mlsimport_Saved_Search_Management::update( (int) $input['search_id'], $input );
	// Do not disclose a search after a rejected request (including permissions).
	if ( $result['ok'] ) {
		$search = Mlsimport_Saved_Search::get( $result['id'] );
		unset( $search['token'] );
		$result['search'] = $search;
	}
	return $result;
}
