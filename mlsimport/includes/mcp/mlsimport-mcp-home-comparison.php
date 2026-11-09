<?php
/**
 * MCP adapter for the shared homeowner comparison submission.
 * Administrators can request the same emailed report as the public form.
 * The ability is marked as changing state because it queues homeowner/agent
 * emails. It never duplicates matching, geocoding or delivery logic.
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Describe the report request and its required homeowner permission. */
function mlsimport_mcp_home_comparison_actions(): array {
    $text = array( 'type' => 'string' );
    $input = array_fill_keys( array( 'name', 'email', 'street_number', 'street_name', 'unit', 'city', 'state', 'postal_code', 'phone', 'message' ), $text );
    $input['mls_id'] = array( 'type' => 'integer', 'description' => 'MLS connection id from mls-read (action list-mls-connections).' );
    $input['property_type'] = array( 'type' => 'string', 'description' => 'One of house, condo, townhouse, multi_family, manufactured. Refused when this MLS has no such homes; leave empty when it offers no property types at all.' );
    $input['bedrooms'] = array( 'type' => 'integer', 'minimum' => 0 );
    $input['living_area'] = array( 'type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Interior living area in square feet.' );
    $input['consent'] = array( 'type' => 'boolean', 'description' => 'True only when the homeowner has agreed to receive this emailed report and share the request with the agent.' );
    return array( 'request-home-comparison' => array(
        'label' => 'Request a home comparison report',
        'description' => 'Queues the same report as the Home Comparison block and emails it to the homeowner and site agent. Requires homeowner consent. Uses the selected MLS, not imported website listings: up to 6 sold and 6 active comparisons, or active only. Uses free OpenStreetMap address lookup; no estimated value. A queued response is not confirmation of email delivery. Some MLS providers cannot support the required queries. For page placement use the home_comparison block with design-change (action create-page or action add-page-blocks) instead.',
        'input' => $input,
        'required' => array( 'mls_id', 'name', 'email', 'street_number', 'street_name', 'city', 'state', 'postal_code', 'bedrooms', 'living_area', 'consent' ),
        'callback' => 'mlsimport_mcp_request_home_comparison', 'changes' => true,
    ) );
}

/** Check administrator access and MLS type before calling the shared submission. */
function mlsimport_mcp_request_home_comparison( array $input ) {
    if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'comparison_forbidden', __( 'Administrator access is required.', 'mlsimport' ) ); }
    return mlsimport_home_comparison_submit( $input, absint( $input['mls_id'] ?? 0 ) );
}
