<?php
/**
 * Public form endpoint: verify signed MLS selection and nonce before work.
 * Honeypot and short IP/email throttles bound anonymous lookup and email usage.
 * No provider credentials or MLS records are returned to the browser.
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/submission.php';

/** Register the visitor submission route shared by both builders. */
function mlsimport_home_comparison_register_route(): void {
    register_rest_route( 'mlsimport/v1', '/home-comparison', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'mlsimport_home_comparison_request' ) );
}
add_action( 'rest_api_init', 'mlsimport_home_comparison_register_route' );

/** Reject tampering, bots and repeat requests before address lookup or queueing. */
function mlsimport_home_comparison_request( WP_REST_Request $request ) {
    $input = $request->get_params();
    $config = is_string( $input['config'] ?? null ) ? explode( '.', $input['config'] ) : array();
    $id = absint( $config[0] ?? 0 );
    if ( 2 !== count( $config ) || ! $id || ! hash_equals( hash_hmac( 'sha256', 'home-comparison:' . $id, wp_salt( 'auth' ) ), $config[1] ) || ! is_string( $input['nonce'] ?? null ) || ! wp_verify_nonce( $input['nonce'], 'mlsimport_home_comparison' ) ) {
        return new WP_Error( 'comparison_form', __( 'Please reload this page and try again.', 'mlsimport' ), array( 'status' => 403 ) );
    }
    if ( ! empty( $input['website'] ) ) { return array( 'queued' => true, 'message' => __( 'Thank you.', 'mlsimport' ) ); }
    $email = is_string( $input['email'] ?? null ) ? strtolower( trim( $input['email'] ) ) : '';
    $ip_key = 'mls_cmp_ip_' . hash_hmac( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), wp_salt( 'auth' ) );
    $email_key = 'mls_cmp_mail_' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
    if ( (int) get_transient( $ip_key ) >= 3 || get_transient( $email_key ) ) { return new WP_Error( 'comparison_rate', __( 'Please wait ten minutes before requesting another report.', 'mlsimport' ), array( 'status' => 429 ) ); }
    set_transient( $ip_key, (int) get_transient( $ip_key ) + 1, 10 * MINUTE_IN_SECONDS );
    $input['consent'] = $input['mlsimport_consent'] ?? '';
    $result = mlsimport_home_comparison_submit( $input, $id );
    if ( is_wp_error( $result ) ) { $result->add_data( array( 'status' => 400 ) ); return $result; }
    set_transient( $email_key, 1, 10 * MINUTE_IN_SECONDS );
    return new WP_REST_Response( $result, 200, array( 'Cache-Control' => 'no-store' ) );
}
