<?php
/**
 * Home Comparison Report selection from MLS records.
 * Keeps sale outcomes separate from asking prices. No import hooks or storage
 * writes are involved: the report is computed only for a homeowner request.
 *
 * Works on every feed by reading what each record really has:
 *   - Size: LivingArea, else the middle of a minimum/maximum or a range such as
 *     "700-1100". The real limits stay on the record as area_limits, so the email
 *     prints the range. A listing whose size is unknown stays in and ranks last.
 *   - Location: the distance from the home, or, for a Canadian home, the same
 *     first three postal characters (see location_for()). Such a record has a null
 *     distance, which the email shows as the postal area.
 *   - Rentals: a lease is never a sale comparison, whichever field says so.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/types.php';

/** Public report boundary shared by email delivery and integrations. */
class Mlsimport_Home_Comparison {
    /**
     * Partition eligible MLS records into recent sales and active listings.
     *
     * Step by step, per record:
     *   1. Drop rentals and the homeowner's own home.
     *   2. Drop records missing bedrooms; compare bedrooms and property type.
     *   3. Measure the size; compare it only when the record has one.
     *   4. Compare the location, by distance or by postal area.
     *   5. File it under sold (recent, with a sale price) or active (with a price).
     * Then each section keeps its nearest six, inside 1 mile when 3 or more are there.
     *
     * @param array             $subject Homeowner's home: bedrooms, living_area, property_type (a choice from
     *                                   types.php, '' for any), type_field, location, and its coordinates or postal_code.
     * @param array             $records MLS records.
     * @param DateTimeImmutable $today   Today, for the six month sold window.
     * @return array{sold:array,active:array}
     */
    public static function report( array $subject, array $records, DateTimeImmutable $today ): array {
        $report = array( 'sold' => array(), 'active' => array() );
        $by_postal = 'postal' === ( $subject['location'] ?? '' );
        foreach ( $records as $record ) {
            // 1. A sale comparison cannot be the subject itself or a rental asking price.
            if ( self::is_rental( $record ) || self::is_subject( $subject, $record ) ) { continue; }
            // 2. Bedrooms are required; the type is compared only when one was chosen.
            if ( ! is_numeric( $record['BedroomsTotal'] ?? null ) || abs( $record['BedroomsTotal'] - $subject['bedrooms'] ) > 1 || ! self::is_type( $subject, $record ) ) { continue; }
            // 3. Size: a known size must be within 25%; an unknown one stays in.
            // A range is compared by its middle; its real limits go on to the email.
            $limits = self::area_limits( $record );
            $area = $limits ? array_sum( $limits ) / count( array_filter( $limits, 'is_numeric' ) ) : null;
            if ( null !== $area && ( $area < $subject['living_area'] * .75 || $area > $subject['living_area'] * 1.25 ) ) { continue; }
            $record['area_sqft'] = $area;
            $record['area_limits'] = $limits;
            // 4. Location: a null distance means "same postal area".
            if ( $by_postal ) {
                if ( self::postal_prefix( (string) ( $record['PostalCode'] ?? '' ) ) !== self::postal_prefix( (string) ( $subject['postal_code'] ?? '' ) ) ) { continue; }
                $record['distance'] = null;
            } else {
                if ( ! is_numeric( $record['Latitude'] ?? null ) || ! is_numeric( $record['Longitude'] ?? null ) ) { continue; }
                $record['distance'] = self::distance_miles( $subject, $record );
                if ( $record['distance'] > 3 ) { continue; }
            }
            // 5. Sold needs a recent date and a sale price; active needs an asking price.
            $status = $record['StandardStatus'] ?? '';
            if ( 'Closed' === $status ) {
                $date = substr( (string) ( $record['CloseDate'] ?? '' ), 0, 10 );
                $parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
                if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date || $date < $today->modify( '-6 months' )->format( 'Y-m-d' ) || $date > $today->format( 'Y-m-d' ) || (float) ( $record['ClosePrice'] ?? 0 ) <= 0 ) { continue; }
                $report['sold'][] = $record;
            } elseif ( 'Active' === $status && (float) ( $record['ListPrice'] ?? 0 ) > 0 ) {
                $report['active'][] = $record;
            }
        }
        foreach ( $report as $section => $matches ) {
            // Each section expands independently, then keeps the nearest six. Postal
            // records have no distance, so all of them count as near.
            $near = array_values( array_filter( $matches, static function ( $row ) { return null === $row['distance'] || $row['distance'] <= 1; } ) );
            $matches = count( $near ) >= 3 ? $near : $matches;
            usort( $matches, static function ( $a, $b ) use ( $subject ) {
                return ( $a['distance'] <=> $b['distance'] ) ?: ( self::size_gap( $a, $subject ) <=> self::size_gap( $b, $subject ) );
            } );
            $report[ $section ] = array_slice( $matches, 0, 6 );
        }
        return $report;
    }

    /**
     * How a home is compared, decided by its own postal code.
     *
     * Canadian homes use the postal area: OpenStreetMap cannot place most Canadian
     * addresses (live test: 3 of 9 from Calgary, Toronto and Halifax), PropTx has no
     * coordinates at all, and the postal area names a small district. Everything else
     * uses a distance from the located address.
     *
     * @param string $postal_code The home's postal code.
     * @return string 'postal' or 'box'.
     */
    public static function location_for( string $postal_code ): string {
        return preg_match( '/^[A-Z]\d[A-Z]/', self::postal_prefix( $postal_code ) ) ? 'postal' : 'box';
    }

    /**
     * The first three postal characters, upper case and without spaces: the area
     * a Canadian postal code names ("M5V 3L9" => "M5V").
     *
     * @param string $code Postal code.
     * @return string Prefix, possibly empty.
     */
    public static function postal_prefix( string $code ): string {
        return substr( strtoupper( preg_replace( '/[^a-z0-9]/i', '', $code ) ), 0, 3 );
    }

    /**
     * Whether a record is a rental. PropTx says so in TransactionType and also
     * fills ListPrice on leases, so rents would otherwise read as asking prices.
     *
     * @param array $record MLS record.
     * @return bool
     */
    private static function is_rental( array $record ): bool {
        foreach ( array( 'PropertyType', 'TransactionType' ) as $field ) {
            $value = (string) ( $record[ $field ] ?? '' );
            if ( false !== stripos( $value, 'lease' ) || false !== stripos( $value, 'rental' ) ) { return true; }
        }
        return false;
    }

    /**
     * Whether a record is the chosen property type. The MLS field can hold one
     * value or, on REALTOR.ca's StructureType, a list where any value may match.
     *
     * @param array $subject Homeowner's home.
     * @param array $record  MLS record.
     * @return bool True when it matches or when no type was chosen.
     */
    private static function is_type( array $subject, array $record ): bool {
        $chosen = (string) ( $subject['property_type'] ?? '' );
        if ( '' === $chosen ) { return true; }
        foreach ( (array) ( $record[ $subject['type_field'] ?? 'PropertySubType' ] ?? array() ) as $value ) {
            if ( mlsimport_home_comparison_classify( (string) $value ) === $chosen ) { return true; }
        }
        return false;
    }

    /**
     * The lowest and highest living area a record states, in square feet.
     *
     * Step by step:
     *   1. LivingArea when the feed filled it: both limits are that one size.
     *   2. Else LivingAreaMinimum / LivingAreaMaximum (REALTOR.ca).
     *   3. Else the numbers in LivingAreaRange (PropTx): "700-1100" has both limits,
     *      "< 700" has only a high one and "5000 +" only a low one.
     *   4. Convert square metres; feeds write the unit in different capitals.
     *
     * @param array $record MLS record.
     * @return array|null array( low, high ), where one limit can be null; null when the record has no size.
     */
    private static function area_limits( array $record ): ?array {
        $low = null;
        $high = null;
        if ( is_numeric( $record['LivingArea'] ?? null ) ) {
            // Step 1.
            $low = (float) $record['LivingArea'];
            $high = $low;
        } elseif ( is_numeric( $record['LivingAreaMinimum'] ?? null ) && is_numeric( $record['LivingAreaMaximum'] ?? null ) ) {
            // Step 2.
            $low = (float) $record['LivingAreaMinimum'];
            $high = (float) $record['LivingAreaMaximum'];
        } elseif ( preg_match_all( '/\d+/', (string) ( $record['LivingAreaRange'] ?? '' ), $numbers ) ) {
            // Step 3.
            $range = (string) $record['LivingAreaRange'];
            $low = false !== strpos( $range, '<' ) ? null : (float) $numbers[0][0];
            $high = false !== strpos( $range, '+' ) ? null : (float) end( $numbers[0] );
        }
        if ( max( $low, $high ) <= 0 ) { return null; }
        // Step 4.
        $factor = false !== stripos( (string) ( $record['LivingAreaUnits'] ?? '' ), 'met' ) ? 10.7639104167 : 1;
        return array( null === $low ? null : $low * $factor, null === $high ? null : $high * $factor );
    }

    /** How far a record's size is from the home's, with an unknown size last. */
    private static function size_gap( array $row, array $subject ): float {
        return null === $row['area_sqft'] ? PHP_FLOAT_MAX : abs( $row['area_sqft'] - $subject['living_area'] );
    }

    /** Great-circle miles between the home and a record. */
    private static function distance_miles( array $subject, array $record ): float {
        $lat = deg2rad( (float) $record['Latitude'] - $subject['latitude'] );
        $lng = deg2rad( (float) $record['Longitude'] - $subject['longitude'] );
        $a = sin( $lat / 2 ) ** 2 + cos( deg2rad( $subject['latitude'] ) ) * cos( deg2rad( (float) $record['Latitude'] ) ) * sin( $lng / 2 ) ** 2;
        return 3958.7613 * 2 * asin( sqrt( min( 1, $a ) ) );
    }

    /** Compare structured addresses without depending on an imported subject post. */
    private static function is_subject( array $subject, array $record ): bool {
        if ( empty( $subject['street_number'] ) || empty( $record['StreetNumber'] ) || empty( $record['StreetName'] ) ) { return false; }
        $normalize = static function ( $value ) {
            $value = strtolower( trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', (string) $value ) ) );
            return preg_replace( array( '/\bst\b/', '/\brd\b/', '/\bave\b/', '/\bblvd\b/', '/\bln\b/', '/\bdr\b/' ), array( 'street', 'road', 'avenue', 'boulevard', 'lane', 'drive' ), $value );
        };
        $street = implode( ' ', array_filter( array( $record['StreetDirPrefix'] ?? '', $record['StreetName'], $record['StreetSuffix'] ?? '', $record['StreetDirSuffix'] ?? '' ) ) );
        return $normalize( $subject['street_number'] ) === $normalize( $record['StreetNumber'] )
            && $normalize( $subject['street_name'] ) === $normalize( $street )
            && $normalize( $subject['unit'] ?? '' ) === $normalize( $record['UnitNumber'] ?? '' )
            && $normalize( $subject['city'] ?? '' ) === $normalize( $record['City'] ?? '' );
    }
}
