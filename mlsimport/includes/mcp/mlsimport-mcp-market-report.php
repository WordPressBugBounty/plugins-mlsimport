<?php
/**
 * MCP access to monthly market report figures through the website's shared fetch.
 * The adapter validates an administrator's scope, then performs one build step.
 * It does not calculate statistics, poll, render HTML or send report emails.
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once dirname( __DIR__ ) . '/market-report/report-route.php';

/** Describe the monthly snapshot request and its asynchronous states. */
function mlsimport_mcp_market_report_actions(): array {
	return array( 'get-market-report' => array(
		'label' => 'Monthly market report figures',
		'description' => 'Gets monthly MLS market report figures using the same service as the Market Report block. Choose mls_id with mls-read (action list-mls-connections); use MLS area and PropertyType values from import-read (action list-filter-values). Returns state ready with report, preparing, or failed. Preparing contains no figures: call again later with the same scope to advance the build. Use retry=true only to retry a failed build. May generate/cache a monthly snapshot; does not email, edit pages or change imports. Requires the market-report backend to be deployed.',
		'input' => array(
			'mls_id' => array( 'type' => 'integer', 'minimum' => 1 ),
			'area_type' => array( 'type' => 'string', 'enum' => array( 'city', 'county', 'zip', 'subdivision' ) ),
			'area' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ),
			'property_types' => array( 'type' => 'string', 'description' => 'Optional comma-separated MLS PropertyType values, as in the block; omitted means all.' ),
			'retry' => array( 'type' => 'boolean', 'default' => false ),
		),
		'required' => array( 'mls_id', 'area_type', 'area' ),
		'callback' => 'mlsimport_mcp_get_market_report',
		'changes' => true,
	) );
}

/** Validate local connection/area before handing one request to the shared core. */
function mlsimport_mcp_get_market_report( array $input ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'report_forbidden', __( 'Administrator access is required.', 'mlsimport' ) );
	}
	$id = absint( $input['mls_id'] ?? 0 );
	$area = trim( (string) ( $input['area'] ?? '' ) );
	if ( ! in_array( $input['area_type'] ?? '', mlsimport_market_report_area_types( $id ), true ) || '' === $area || strlen( $area ) > 200 ) {
		return new WP_Error( 'report_scope_invalid', __( 'Select a connected MLS, a supported area type and an area name. See mls-read (action list-mls-connections) and import-read (action list-filter-values).', 'mlsimport' ) );
	}
	$input['mls_id'] = $id;
	$input['area'] = $area;
	return mlsimport_market_report_fetch( $input, ! empty( $input['retry'] ) );
}
