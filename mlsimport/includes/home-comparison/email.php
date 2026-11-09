<?php
/**
 * Home Comparison report email: the homeowner's report, also appended to the
 * agent's copy.
 *
 * The body is the theme-overridable template templates/emails/home-comparison-report.php
 * (copy it to yourtheme/mlsimport/emails/ to restyle), laid out like the Saved
 * Search alert. This file prepares what the template prints:
 *   - mlsimport_home_comparison_email()   renders the template.
 *   - mlsimport_home_comparison_card()    one MLS record as card text (price,
 *                                         address, specs, sold date, photo, link).
 *   - mlsimport_home_comparison_size()    a listing's size in words, exact or a range.
 *   - mlsimport_home_comparison_link()    where a card links to.
 *   - mlsimport_home_comparison_address() a one-line address without stray spaces.
 *
 * MLS and visitor strings are escaped by the template at output. Sold and asking
 * prices are labelled separately; no estimated home value is ever shown.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Render the report email.
 *
 * @param array    $subject The homeowner's request (name, address parts, bedrooms, living_area).
 * @param array    $report  'sold' and 'active' MLS records; empty when $error is set.
 * @param int      $mls_id  The MLS connection the records came from (for card links).
 * @param string   $error   A failure message to show instead of listings, or ''.
 * @return string HTML body.
 */
function mlsimport_home_comparison_email( array $subject, array $report, int $mls_id, string $error = '' ): string {
    // Each section becomes a list of ready-to-print cards; the template only prints.
    $sections = array();
    foreach ( array( 'sold' => __( 'Sold listings', 'mlsimport' ), 'active' => __( 'Active listings', 'mlsimport' ) ) as $section => $label ) {
        if ( ! empty( $report[ $section ] ) ) {
            $sections[ $label ] = array_map( static function ( $row ) use ( $section, $mls_id ) { return mlsimport_home_comparison_card( $row, $section, $mls_id ); }, $report[ $section ] );
        }
    }
    // The one grey line under the greeting: what was compared.
    $compared = array(
        mlsimport_home_comparison_address( array( $subject['street_number'] . ' ' . $subject['street_name'] . ' ' . ( $subject['unit'] ?? '' ), $subject['city'], $subject['state'] . ' ' . $subject['postal_code'] ) ),
        /* translators: %d: number of bedrooms. */
        sprintf( _n( '%d bedroom', '%d bedrooms', (int) $subject['bedrooms'], 'mlsimport' ), (int) $subject['bedrooms'] ),
        /* translators: %s: living area in square feet. */
        sprintf( __( '%s sq ft', 'mlsimport' ), number_format_i18n( (float) $subject['living_area'] ) ),
    );
    // How the homes were chosen: a theme's older copy of the template keeps its own sentence.
    $method = 'postal' === ( $subject['location'] ?? '' )
        ? __( 'Comparable MLS listings in the same postal area as your home. This report compares listing prices; it does not estimate your home value.', 'mlsimport' )
        : __( 'Comparable MLS listings within 1 mile, expanded to 3 miles when fewer than 3 matches were available. This report compares listing prices; it does not estimate your home value.', 'mlsimport' );
    // Only a home compared by distance went through OpenStreetMap, so only that report credits it.
    $vars = array( 'name' => (string) $subject['name'], 'compared' => implode( ' · ', $compared ), 'method' => $method, 'sections' => $sections, 'error' => $error, 'address_lookup' => 'postal' !== ( $subject['location'] ?? '' ) );

    // Same loader as every other standalone template, so a theme copy wins.
    ob_start();
    ( static function ( $mli_vars ) {
        // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- keys are fixed above.
        extract( $mli_vars, EXTR_SKIP );
        include Mlsimport_Standalone_Template::locate( 'emails/home-comparison-report.php' );
    } )( $vars );
    return (string) ob_get_clean();
}

/**
 * One MLS record as card text, the way the alert's cards read.
 *
 * @param array  $row     MLS record, with the report's distance and area_limits added.
 * @param string $section 'sold' or 'active'.
 * @param int    $mls_id  Source MLS connection.
 * @return array price, address, specs, sold (date or ''), office, photo, link.
 */
function mlsimport_home_comparison_card( array $row, string $section, int $mls_id ): array {
    // Prices as US realtors write them: "$650,974", no space after "$".
    $price = 'sold' === $section ? ( $row['ClosePrice'] ?? 0 ) : ( $row['ListPrice'] ?? 0 );
    $label = 'sold' === $section ? __( 'Sale price', 'mlsimport' ) : __( 'Asking price', 'mlsimport' );
    // The feed's one-line address when it has one, else the street parts + city.
    $street  = trim( implode( ' ', array_filter( array( $row['StreetNumber'] ?? '', $row['StreetDirPrefix'] ?? '', $row['StreetName'] ?? '', $row['StreetSuffix'] ?? '', $row['StreetDirSuffix'] ?? '', $row['UnitNumber'] ?? '' ) ) ) );
    $address = ! empty( $row['UnparsedAddress'] ) ? (string) $row['UnparsedAddress'] : $street . ', ' . ( $row['City'] ?? '' );
    // A readable sold date ("May 13, 2026") from the feed's ISO date.
    $closed = 'sold' === $section ? strtotime( substr( (string) ( $row['CloseDate'] ?? '' ), 0, 10 ) ) : false;
    $photos = mlsimport_live_media_urls( $row );
    // Feeds can lack a size or coordinates: say so instead of printing a zero.
    $size = mlsimport_home_comparison_size( $row['area_limits'] ?? null );
    /* translators: %s: distance in miles. */
    $where = isset( $row['distance'] ) ? sprintf( __( '%s miles away', 'mlsimport' ), number_format_i18n( (float) $row['distance'], 2 ) ) : __( 'Same postal area', 'mlsimport' );
    return array(
        'price'   => $label . ': $' . number_format( (float) $price ),
        'address' => mlsimport_home_comparison_address( array( $address ) ),
        /* translators: 1: bedrooms, 2: living area or "Size not listed", 3: distance or "Same postal area". */
        'specs'   => sprintf( __( '%1$s bedrooms · %2$s · %3$s', 'mlsimport' ), $row['BedroomsTotal'] ?? '', $size, $where ),
        'sold'    => $closed ? date_i18n( 'F j, Y', $closed ) : '',
        'office'  => trim( (string) ( $row['ListOfficeName'] ?? '' ) ),
        'photo'   => $photos ? (string) $photos[0] : '',
        'link'    => mlsimport_home_comparison_link( (string) ( $row['ListingKey'] ?? '' ), $mls_id ),
    );
}

/**
 * A listing's size in words, exactly as precise as the feed was.
 *
 * Step by step:
 *   1. No limits: the feed gave no size.
 *   2. Only a high limit ("< 700"): "Under 700 sq ft".
 *   3. Only a low limit ("5000 +"): "5,000+ sq ft".
 *   4. Two different limits: "800–899 sq ft".
 *   5. Two equal limits: an exact size, "1,458 sq ft".
 *
 * @param array|null $limits array( low, high ) in sq ft from the report; either can be null.
 * @return string
 */
function mlsimport_home_comparison_size( ?array $limits ): string {
    // Step 1.
    if ( ! $limits ) { return __( 'Size not listed', 'mlsimport' ); }
    list( $low, $high ) = $limits;
    // Step 2.
    /* translators: %s: largest possible living area in sq ft. */
    if ( null === $low ) { return sprintf( __( 'Under %s sq ft', 'mlsimport' ), number_format_i18n( (float) $high ) ); }
    // Step 3.
    /* translators: %s: smallest possible living area in sq ft. */
    if ( null === $high ) { return sprintf( __( '%s+ sq ft', 'mlsimport' ), number_format_i18n( (float) $low ) ); }
    // Step 4.
    /* translators: 1: smallest living area, 2: largest living area, in sq ft. */
    if ( $low !== $high ) { return sprintf( __( '%1$s–%2$s sq ft', 'mlsimport' ), number_format_i18n( (float) $low ), number_format_i18n( (float) $high ) ); }
    // Step 5.
    /* translators: %s: living area in sq ft. */
    return sprintf( __( '%s sq ft', 'mlsimport' ), number_format_i18n( (float) $low ) );
}

/**
 * Where a card links to: the site's imported copy of the listing (same MLS and
 * ListingKey), else its live page when Live MLS mode serves one, else nowhere.
 *
 * @param string $listing_key RESO ListingKey.
 * @param int    $mls_id      Source MLS connection.
 * @return string URL, or '' for no link.
 */
function mlsimport_home_comparison_link( string $listing_key, int $mls_id ): string {
    if ( '' === $listing_key ) { return ''; }
    // Identity is (mls_id, ListingKey): the same key from another MLS is a different home.
    $ids = get_posts( array( 'post_type' => 'any', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true,
        'meta_query' => array( array( 'key' => '_mlsimport_listing_key', 'value' => $listing_key ), array( 'key' => 'mlsimport_mls_id', 'value' => (string) $mls_id ) ) ) );
    if ( $ids ) { return (string) get_permalink( (int) $ids[0] ); }
    // The live single page exists only while Live MLS mode is on.
    return mlsimport_live_mode_active() ? mlsimport_live_url( $listing_key ) : '';
}

/**
 * Join address parts into one line: empty parts dropped, single spaces, and no
 * space before a comma ("Blvd , Tampa" reads "Blvd, Tampa").
 *
 * @param string[] $parts Address parts, joined with ", ".
 * @return string
 */
function mlsimport_home_comparison_address( array $parts ): string {
    $line = implode( ', ', array_filter( array_map( 'trim', $parts ), 'strlen' ) );
    return trim( preg_replace( array( '/\s+/', '/\s+,/' ), array( ' ', ',' ), $line ) );
}
