<?php
/**
 * Homeowner submission and background report delivery.
 * Validate the subject and resolve its address before enqueueing. Action
 * Scheduler performs MLS paging and delivery separately from imports. All
 * failures remain distinct from successful reports with no matching listings.
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/address.php';
require_once __DIR__ . '/email.php';

/** Validate a homeowner request, resolve its address and queue one report. */
function mlsimport_home_comparison_submit( array $input, int $mls_id ) {
    $clean = array();
    foreach ( array( 'name', 'email', 'street_number', 'street_name', 'unit', 'city', 'state', 'postal_code', 'property_type', 'phone', 'message' ) as $field ) {
        $clean[ $field ] = isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ? sanitize_text_field( (string) $input[ $field ] ) : '';
        if ( strlen( $clean[ $field ] ) > 500 ) { return new WP_Error( 'comparison_input', __( 'Please shorten the form values.', 'mlsimport' ) ); }
    }
    foreach ( array( 'name', 'email', 'street_number', 'street_name', 'city', 'state', 'postal_code' ) as $field ) {
        if ( '' === $clean[ $field ] ) { return new WP_Error( 'comparison_input', __( 'Please complete the required fields.', 'mlsimport' ) ); }
    }
    if ( ! is_email( $clean['email'] ) || empty( $input['consent'] ) || ! is_numeric( $input['bedrooms'] ?? null ) || ! is_numeric( $input['living_area'] ?? null ) || $input['bedrooms'] < 0 || $input['bedrooms'] > 100 || floor( (float) $input['bedrooms'] ) !== (float) $input['bedrooms'] || $input['living_area'] <= 0 || $input['living_area'] > 1000000 ) {
        return new WP_Error( 'comparison_input', __( 'Please enter a valid email, bedrooms and living area, and accept the privacy policy.', 'mlsimport' ) );
    }
    $connection = Mlsimport_Connections::get( $mls_id );
    if ( ! $connection || 'not_entitled' === $connection['status'] || ! mlsimport_live_entitled() || empty( $connection['live_config']['api_import_url'] ) || ! Mlsimport_Provider_Family::adapter( $connection['provider_type'], $mls_id )->supports_home_comparisons() ) { return new WP_Error( 'comparison_connection', __( 'This MLS connection cannot provide comparison reports.', 'mlsimport' ) ); }
    // The choice must be one this MLS offers; an MLS that offers none compares without a type.
    $types = mlsimport_home_comparison_types( $mls_id );
    if ( $types ? ! array_key_exists( $clean['property_type'], $types ) : '' !== $clean['property_type'] ) { return new WP_Error( 'comparison_type', __( 'Please select a property type.', 'mlsimport' ) ); }
    $clean['bedrooms'] = (int) $input['bedrooms'];
    $clean['living_area'] = (float) $input['living_area'];
    $errors = (array) apply_filters( 'mlsimport_property_lead_validation', array(), $input, 0 );
    if ( $errors ) { return new WP_Error( 'comparison_input', (string) reset( $errors ) ); }
    // A home compared by postal area needs no coordinates, so it skips the address lookup.
    $clean['location'] = Mlsimport_Home_Comparison::location_for( $clean['postal_code'] );
    if ( 'postal' !== $clean['location'] ) {
        $point = mlsimport_home_comparison_locate( $clean );
        if ( is_wp_error( $point ) ) { return $point; }
        $clean = array_merge( $clean, $point );
    }
    // Who asked: the report is built later in a background job, and the VOW
    // gate (#423) keeps sold homes out of a report for a visitor who may not see them.
    $clean['user_id'] = get_current_user_id();
    $id = as_enqueue_async_action( 'mlsimport_home_comparison_send', array( $clean, $mls_id ), 'mlsimport-home-comparison' );
    if ( ! $id ) { return new WP_Error( 'comparison_queue', __( 'We could not queue your report. Please try again.', 'mlsimport' ) ); }
    do_action( 'mlsimport_property_lead_submitted', $clean + array( 'lead_type' => 'home_comparison' ), 0 );
    return array( 'queued' => true, 'message' => __( 'Your report is being prepared and will be emailed to you.', 'mlsimport' ) );
}

/**
 * Deliver the report to homeowner and agent; record delivery failures in the job.
 *
 * The homeowner's mail is sent like the Saved Search alert: From name is the
 * company (else the site) name, Reply-To the company email when set, and the
 * subject names the site. A failed report still sends the same branded email,
 * with the failure line in place of the listings.
 *
 * @param array $subject The validated, geocoded homeowner request.
 * @param int   $mls_id  MLS connection to compare against.
 * @return void
 * @throws RuntimeException When either email could not be sent (the job retries).
 */
function mlsimport_home_comparison_send( array $subject, int $mls_id ): void {
    $report = mlsimport_home_comparison_generate( $subject, $mls_id );
    $body = is_wp_error( $report )
        ? mlsimport_home_comparison_email( $subject, array(), $mls_id, __( 'We could not complete your MLS comparison report. Your request has been sent to the agent for follow-up.', 'mlsimport' ) )
        : mlsimport_home_comparison_email( $subject, $report, $mls_id );
    $headers = array( 'Content-Type: text/html; charset=UTF-8' );
    /* translators: %s: site name. */
    $title = sprintf( __( 'Your home comparison on %s', 'mlsimport' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
    $sent = Mlsimport_Saved_Search_Mailer::send( $subject['email'], $title, $body, array_merge( $headers, Mlsimport_Saved_Search_Mailer::reply_to() ) );
    $agent_body = '<h2>' . esc_html__( 'Home comparison request', 'mlsimport' ) . '</h2>';
    // The agent reads the plain label, not the stored choice key.
    $readable = array_merge( $subject, array( 'property_type' => mlsimport_home_comparison_type_labels()[ $subject['property_type'] ?? '' ] ?? '' ) );
    foreach ( array( 'name', 'email', 'phone', 'message', 'street_number', 'street_name', 'unit', 'city', 'state', 'postal_code', 'property_type', 'bedrooms', 'living_area' ) as $field ) {
        $agent_body .= '<p>' . esc_html( ucwords( str_replace( '_', ' ', $field ) ) . ': ' . ( $readable[ $field ] ?? '' ) ) . '</p>';
    }
    if ( is_wp_error( $report ) ) { $agent_body .= '<p>' . esc_html( $report->get_error_message() ) . '</p>'; }
    if ( ! $sent ) { $agent_body .= '<p>' . esc_html__( 'The homeowner email could not be sent.', 'mlsimport' ) . '</p>'; }
    $agent_sent = wp_mail( Mlsimport_Property_Lead::recipient( 0 ), __( 'New home comparison request', 'mlsimport' ), $agent_body . $body, array_merge( $headers, array( 'Reply-To: ' . sanitize_email( $subject['email'] ) ) ) );
    /** Observe report delivery without adding work to import paths. */
    do_action( 'mlsimport_home_comparison_sent', $sent, $agent_sent, $subject, $report );
    if ( ! $sent || ! $agent_sent ) { throw new RuntimeException( 'Home comparison email delivery failed.' ); }
}
add_action( 'mlsimport_home_comparison_send', 'mlsimport_home_comparison_send', 10, 2 );
