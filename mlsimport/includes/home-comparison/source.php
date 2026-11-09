<?php
/**
 * Connection-scoped MLS reads for homeowner reports.
 * Uses provider adapters without changing the site's selected connection or
 * touching imports. Pages the candidate set completely; a failure is never
 * represented as an empty report or a partially ranked result.
 *
 * Feeds differ, so each adapter's home_comparison_rules() says what it needs: which
 * field holds the property type, and whether the MLS can filter at all. No line here
 * is specific to one MLS. Sold homes are always asked for and never required: a feed
 * with no sale data refuses the query, which simply means no sold section. Photos are
 * asked for only when a selected home arrived without any.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/report.php';

/**
 * Retrieve MLS candidates and produce the agreed comparison report.
 *
 * Step by step:
 *   1. Check the connection and log in.
 *   2. Tell the matcher how this feed is compared.
 *   3. Fetch within 3 miles. A busy city can have more than the page limit, so
 *      a location search that is too large is repeated once at 1 mile, which is
 *      what the report prefers anyway.
 *   4. Rank the report, then add photos for the selected homes only.
 *
 * @param array $subject Validated homeowner request.
 * @param int   $mls_id  MLS connection id.
 * @return array|WP_Error Report with 'sold' and 'active', or why it failed.
 */
function mlsimport_home_comparison_generate( array $subject, int $mls_id ) {
    // 1. Connection and login.
    $connection = Mlsimport_Connections::get( $mls_id );
    if ( ! $connection || 'not_entitled' === $connection['status'] || ! mlsimport_live_entitled() ) {
        return new WP_Error( 'comparison_connection', __( 'This MLS connection is unavailable.', 'mlsimport' ) );
    }
    $provider = Mlsimport_Provider_Family::adapter( $connection['provider_type'], $mls_id );
    $config = $connection['live_config'];
    $config['mls_id'] = $mls_id;
    $config['type'] = $connection['provider_type'];
    if ( ! $provider->supports_home_comparisons() || empty( $config['api_import_url'] ) ) {
        return new WP_Error( 'comparison_provider', __( 'This connection does not support MLS comparison reports.', 'mlsimport' ) );
    }
    $plan = $provider->home_comparison_auth_plan( mlsimport_connections_credential_options( $connection, $provider->credential_fields() ), $config );
    if ( empty( $plan['success'] ) ) { return new WP_Error( 'comparison_login', __( 'The MLS connection needs attention.', 'mlsimport' ) ); }
    // Scope expiring tokens by connection and authentication request, never provider alone.
    $token = 'stored_token' === $plan['mode'] ? $plan['token'] : mlsimport_live_execute_token_request( 'comparison_' . $mls_id . '_' . substr( hash( 'sha256', wp_json_encode( $plan['request'] ) ), 0, 16 ), $plan['request'] );
    if ( ! $token ) { return new WP_Error( 'comparison_login', __( 'The MLS connection needs attention.', 'mlsimport' ) ); }
    $headers = array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' );

    // 2. How the matcher reads this feed.
    $rules = $provider->home_comparison_rules();
    $subject['location'] = Mlsimport_Home_Comparison::location_for( (string) ( $subject['postal_code'] ?? '' ) );
    $subject['type_field'] = $rules['type_field'];

    // 3. Fetch; only a location box can be tightened when there are too many.
    $candidates = mlsimport_home_comparison_candidates( $provider, $subject, $rules, $config, $headers, 3 );
    if ( is_wp_error( $candidates ) && 'comparison_limit' === $candidates->get_error_code() && 'box' === $subject['location'] ) {
        $candidates = mlsimport_home_comparison_candidates( $provider, $subject, $rules, $config, $headers, 1 );
    }
    if ( is_wp_error( $candidates ) ) { return $candidates; }

    // 4. Rank, then photos for the selected homes: a provider's own media step first, then any still missing.
    $report = Mlsimport_Home_Comparison::report( $subject, array_values( $candidates ), new DateTimeImmutable( 'today', wp_timezone() ) );
    foreach ( $report as $section => $rows ) {
        if ( ! $rows ) { continue; }
        $media = $provider->enrich_direct_media( array( 'success' => true, 'records' => $rows, 'total' => count( $rows ) ), $config, $headers );
        $report[ $section ] = mlsimport_home_comparison_add_media( $provider, $media['records'], $config, $headers );
    }
    /** Filter a completed report, retaining sold and active sections. */
    return apply_filters( 'mlsimport_home_comparison_report', $report, $subject, $mls_id );
}

/**
 * What to ask the MLS, for one search radius.
 *
 * Step by step:
 *   1. A feed that cannot filter on these fields is downloaded whole and matched
 *      in PHP, so it sends no narrowing filters.
 *   2. Otherwise send the bedroom range and the MLS values of the chosen type.
 *   3. Narrow by postal area, or by a coordinate box around the home.
 *
 * @param array $subject Homeowner's home.
 * @param array $rules   The adapter's home_comparison_rules().
 * @param int   $mls_id  MLS connection id.
 * @param float $radius  Box half-width in miles.
 * @return array Query params, without status and page.
 */
function mlsimport_home_comparison_params( array $subject, array $rules, int $mls_id, float $radius ): array {
    // 1. Whole feed.
    $params = array( 'limit' => 200 );
    if ( $rules['whole_feed'] ) { return $params; }

    // 2. Bedrooms and type. Provider-side filters only shrink the download; the report re-checks.
    $params['beds_min'] = max( 0, $subject['bedrooms'] - 1 );
    $params['beds_max'] = $subject['bedrooms'] + 1;
    $values = mlsimport_home_comparison_type_values( $mls_id )[ $subject['property_type'] ?? '' ] ?? array();
    if ( $values ) { $params[ 'StructureType' === $rules['type_field'] ? 'structure_type' : 'property_type' ] = $values; }

    // 3. Location.
    if ( 'postal' === $subject['location'] ) {
        $params['postal_prefix'] = Mlsimport_Home_Comparison::postal_prefix( (string) $subject['postal_code'] );
        return $params;
    }
    $lat_delta = rad2deg( $radius / 3958.7613 );
    $lng_delta = $lat_delta / max( .01, cos( deg2rad( $subject['latitude'] ) ) );
    return $params + array( 'lat_min' => $subject['latitude'] - $lat_delta, 'lat_max' => $subject['latitude'] + $lat_delta, 'lng_min' => $subject['longitude'] - $lng_delta, 'lng_max' => $subject['longitude'] + $lng_delta );
}

/**
 * All candidates for one radius: active listings, then sold homes when the feed
 * has them. An active failure stops the report. A refused sold query does not, since
 * it only means this feed holds no sale data.
 *
 * @param ResoBase $provider MLS adapter.
 * @param array    $subject  Homeowner's home.
 * @param array    $rules    The adapter's home_comparison_rules().
 * @param array    $config   Per-MLS configuration.
 * @param array    $headers  Authorization headers.
 * @param float    $radius   Box half-width in miles.
 * @return array|WP_Error Records keyed by ListingKey, or why they could not be read.
 */
function mlsimport_home_comparison_candidates( $provider, array $subject, array $rules, array $config, array $headers, float $radius ) {
    $params = mlsimport_home_comparison_params( $subject, $rules, (int) $config['mls_id'], $radius );
    $candidates = array();
    foreach ( array( 'Active', 'Closed' ) as $status ) {
        $params['status'] = array( $status );
        // Sold history is bounded at the provider; active inventory is not.
        if ( 'Closed' === $status ) { $params['close_date_min'] = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-6 months' )->format( 'Y-m-d' ); }
        $records = mlsimport_home_comparison_fetch( $provider, $params, $config, $headers );
        if ( is_wp_error( $records ) ) {
            if ( 'Closed' === $status && 'comparison_rejected' === $records->get_error_code() ) { continue; }
            return $records;
        }
        $candidates += $records;
    }
    return $candidates;
}

/**
 * Page through one query until the MLS confirms every record was read.
 *
 * Stops at the first page when the total can never fit in 25 pages, so a search
 * that is too large costs one request rather than twenty-five.
 *
 * @param ResoBase $provider MLS adapter.
 * @param array    $params   Query params, without page.
 * @param array    $config   Per-MLS configuration.
 * @param array    $headers  Authorization headers.
 * @return array|WP_Error Records keyed by ListingKey, or why they could not be read.
 */
function mlsimport_home_comparison_fetch( $provider, array $params, array $config, array $headers ) {
    $records = array();
    $too_many = new WP_Error( 'comparison_limit', __( 'There are too many MLS results to complete this report. Please contact the agent.', 'mlsimport' ) );
    for ( $page = 1; $page <= 25; $page++ ) {
        $params['page'] = $page;
        $query = $provider->home_comparison_query( $params, $config );
        parse_str( ltrim( $query, '?&' ), $query_args );
        $page_size = (int) ( $query_args['$top'] ?? $query_args['limit'] ?? 200 );
        $base = $provider->direct_endpoint( $config );
        $url = $base . ( false === strpos( $base, '?' ) ? $query : '&' . ltrim( $query, '?&' ) );
        $response = wp_remote_get( str_replace( array( ' ', "'" ), array( '%20', '%27' ), $url ), array( 'timeout' => 20, 'headers' => $headers ) );
        if ( is_wp_error( $response ) ) { return new WP_Error( 'comparison_mls', __( 'The MLS is temporarily unavailable. Please try again.', 'mlsimport' ) ); }
        $outcome = $provider->read_direct_response( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
        if ( empty( $outcome['success'] ) ) {
            // A refused query is told apart from an outage: the caller may expect it.
            return new WP_Error( 'rejected_query' === ( $outcome['error']['code'] ?? '' ) ? 'comparison_rejected' : 'comparison_mls', __( 'The MLS could not complete this report. Please try again.', 'mlsimport' ) );
        }
        $envelope = json_decode( wp_remote_retrieve_body( $response ), true );
        $total = $envelope['total'] ?? $envelope['@odata.count'] ?? null;
        if ( ! is_numeric( $total ) || $total < 0 ) { return new WP_Error( 'comparison_incomplete', __( 'The MLS did not confirm a complete result set. Please contact the agent.', 'mlsimport' ) ); }
        if ( $total > 25 * $page_size ) { return $too_many; }
        $before = count( $records );
        foreach ( $outcome['records'] as $row ) {
            // Restore canonical names for the matcher when a provider aliases fields.
            foreach ( array( 'ListingKey', 'StandardStatus', 'PropertySubType', 'BedroomsTotal', 'LivingArea', 'LivingAreaUnits', 'Latitude', 'Longitude', 'ClosePrice', 'CloseDate', 'ListPrice' ) as $field ) {
                $alias = mlsimport_live_field_alias( $field, $config );
                if ( isset( $row[ $alias ] ) ) { $row[ $field ] = $row[ $alias ]; }
            }
            $key = (string) ( $row['ListingKey'] ?? '' );
            if ( '' !== $key ) { $records[ $key ] = $row; }
        }
        if ( count( $records ) >= (int) $total ) { return $records; }
        if ( count( $outcome['records'] ) < $page_size || count( $records ) === $before ) {
            return new WP_Error( 'comparison_incomplete', __( 'The MLS returned incomplete results. Please try again.', 'mlsimport' ) );
        }
    }
    return $too_many;
}

/**
 * Add photos to the selected homes on feeds that only send them on request.
 *
 * Some feeds send photos inline; others (Trestle, PropTx, Centris) only when asked.
 * Asking for every candidate would be very large (a PropTx listing can carry
 * hundreds), so this asks for the report's few homes by ListingKey, and only when
 * one came without photos. A failure leaves the report without photos rather than
 * failing a finished report.
 *
 * @param ResoBase $provider MLS adapter.
 * @param array    $rows     The report's records for one section.
 * @param array    $config   Per-MLS configuration.
 * @param array    $headers  Authorization headers.
 * @return array The rows, with Media where the MLS returned it.
 */
function mlsimport_home_comparison_add_media( $provider, array $rows, array $config, array $headers ): array {
    $missing = array_filter( $rows, static function ( $row ) { return ! mlsimport_live_media_urls( $row ); } );
    if ( ! $missing ) { return $rows; }
    $config['expand'] = 'Media';
    $query = $provider->home_comparison_query( array( 'keys' => array_column( $missing, 'ListingKey' ), 'limit' => count( $missing ) ), $config );
    $response = wp_remote_get( str_replace( array( ' ', "'" ), array( '%20', '%27' ), $provider->direct_endpoint( $config ) . $query ), array( 'timeout' => 20, 'headers' => $headers ) );
    if ( is_wp_error( $response ) ) { return $rows; }
    $outcome = $provider->read_direct_response( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
    $media = empty( $outcome['success'] ) ? array() : array_column( $outcome['records'], 'Media', 'ListingKey' );
    foreach ( $rows as $index => $row ) {
        if ( ! empty( $media[ $row['ListingKey'] ] ) ) { $rows[ $index ]['Media'] = $media[ $row['ListingKey'] ]; }
    }
    return $rows;
}
