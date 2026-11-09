<?php
/**
 * OpenStreetMap Nominatim lookup, only on homeowner submission.
 * Cache repeated queries, identify the website, and serialize requests behind
 * a database lease with at least one second between starts. No autocomplete,
 * import hooks or periodic geocoding. Names, emails and units are never sent.
 * Policy: https://operations.osmfoundation.org/policies/nominatim/
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Resolve a structured address to one house-level result, or request correction. */
function mlsimport_home_comparison_locate( array $input ) {
    global $wpdb;
    $endpoint = (string) mlsimport_standalone_option( 'home_comparison_geocoder_url', 'https://nominatim.openstreetmap.org/search' );
    $query = array( 'street' => $input['street_number'] . ' ' . $input['street_name'], 'city' => $input['city'],
        'state' => $input['state'], 'postalcode' => $input['postal_code'], 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => 2 );
    $key = 'mls_cmp_geo_' . hash_hmac( 'sha256', $endpoint . wp_json_encode( $query ), wp_salt( 'auth' ) );
    $correction = new WP_Error( 'comparison_address', __( 'We could not locate your address accurately. Please check the street, city and postal code.', 'mlsimport' ) );
    $cached = get_transient( $key );
    if ( is_array( $cached ) ) { return empty( $cached['error'] ) ? $cached : $correction; }

    // Atomic lease shared by PHP workers: no concurrent burst at OSM. Expiry
    // also releases a request interrupted by a crashed PHP worker.
    $lock = 'mlsimport_home_geocode_lock';
    $started = microtime( true );
    $lease = sprintf( '%.6F', $started + 30 );
    $acquired = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $lock, $lease ) );
    if ( ! $acquired ) {
        $acquired = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS DECIMAL(20,6)) < %f", $lease, $lock, $started ) );
    }
    if ( ! $acquired ) { return new WP_Error( 'comparison_geocoder_busy', __( 'Address lookup is busy. Please wait a moment and try again.', 'mlsimport' ) ); }
    try {
        $response = wp_safe_remote_get( add_query_arg( $query, $endpoint ), array( 'timeout' => 15,
            'user-agent' => 'MLSImport/' . MLSIMPORT_VERSION . ' (' . home_url( '/' ) . ')',
            'headers' => array( 'Referer' => home_url( '/' ), 'Accept' => 'application/json' ) ) );
    } finally {
        $release = sprintf( '%.6F', max( $started + 1.05, microtime( true ) ) );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $release, $lock, $lease ) );
    }
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        return new WP_Error( 'comparison_geocoder', __( 'Address lookup is temporarily unavailable. Please try again.', 'mlsimport' ) );
    }
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ! is_array( $body ) || isset( $body['error'] ) ) { return new WP_Error( 'comparison_geocoder', __( 'Address lookup is temporarily unavailable. Please try again.', 'mlsimport' ) ); }
    $normalize = static function ( $value ) {
        $value = strtolower( trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', (string) $value ) ) );
        return preg_replace( array( '/\bst\b/', '/\brd\b/', '/\bave\b/', '/\bblvd\b/', '/\bln\b/', '/\bdr\b/', '/\bn\b/', '/\bs\b/', '/\be\b/', '/\bw\b/' ), array( 'street', 'road', 'avenue', 'boulevard', 'lane', 'drive', 'north', 'south', 'east', 'west' ), $value );
    };
    $matches = array();
    foreach ( $body as $feature ) {
        $address = $feature['address'] ?? array();
        if ( (int) ( $feature['place_rank'] ?? 0 ) < 28 || $normalize( $address['house_number'] ?? '' ) !== $normalize( $input['street_number'] ) || $normalize( $address['road'] ?? '' ) !== $normalize( $input['street_name'] ) ) { continue; }
        $postal = strtoupper( preg_replace( '/[^a-z0-9]/i', '', $input['postal_code'] ) );
        $found_postal = strtoupper( preg_replace( '/[^a-z0-9]/i', '', $address['postcode'] ?? '' ) );
        if ( $postal !== $found_postal && ! ( preg_match( '/^\d{5}$/', $postal ) && preg_match( '/^\d{9}$/', $found_postal ) && substr( $found_postal, 0, 5 ) === $postal ) ) { continue; }
        if ( ! is_numeric( $feature['lat'] ?? null ) || ! is_numeric( $feature['lon'] ?? null ) || abs( $feature['lat'] ) > 90 || abs( $feature['lon'] ) > 180 ) { continue; }
        $matches[] = array( 'latitude' => (float) $feature['lat'], 'longitude' => (float) $feature['lon'] );
    }
    if ( 1 !== count( $matches ) ) { set_transient( $key, array( 'error' => true ), 10 * MINUTE_IN_SECONDS ); return $correction; }
    set_transient( $key, $matches[0], DAY_IN_SECONDS );
    return $matches[0];
}
