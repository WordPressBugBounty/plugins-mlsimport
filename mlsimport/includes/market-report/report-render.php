<?php
/**
 * Market Report HTML: the same dated figures on screen and paper.
 *
 * All feed strings are escaped here. Charts are plain CSS bars with text
 * labels; missing statistics remain explicitly unavailable. Price groups
 * retain currency and rental period, so unrelated prices never share a tile.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once dirname( __DIR__ ) . '/standalone/property-print.php';

/** Area name for display: an MLS value in capitals (TAMPA) reads as Tampa. */
function mlsimport_report_area_label( string $area ): string {
	return strtoupper( $area ) === $area ? ucwords( strtolower( $area ) ) : $area;
}

/** Format a YYYY-MM-DD or YYYY-MM value in the site's language; unknown input stays as is. */
function mlsimport_report_date( string $value, string $format ): string {
	$time = strtotime( 7 === strlen( $value ) ? $value . '-01' : $value );
	return false === $time ? $value : date_i18n( $format, $time );
}

/** Format a supplied metric without turning missing data into zero. */
function mlsimport_report_number( $value, int $decimals = 0 ): string {
	return is_numeric( $value ) ? number_format_i18n( (float) $value, $decimals ) : __( 'Data not provided by this MLS', 'mlsimport' );
}

/** Render one headline statistic, keeping labels attached in the print layout. */
function mlsimport_report_tile( string $label, $value, int $decimals = 0 ): string {
	return '<div class="mlsimport-report-tile"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( mlsimport_report_number( $value, $decimals ) ) . '</dd></div>';
}

/** A price with its currency: the MLS's currency when sent, else the same format as the property page. */
function mlsimport_report_price( $value, array $group ): string {
	if ( ! is_numeric( $value ) ) {
		return mlsimport_report_number( $value );
	}
	return empty( $group['currency'] ) ? mlsimport_format_price( $value ) : mlsimport_report_number( $value ) . ' ' . $group['currency'];
}

/** Render one price statistic as a headline tile. */
function mlsimport_report_price_tile( string $label, $value, array $group ): string {
	return '<div class="mlsimport-report-tile"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( mlsimport_report_price( $value, $group ) ) . '</dd></div>';
}

/** Render count bars; no chart library, scripts, or external resources are needed. */
function mlsimport_report_chart( string $title, array $bars ): string {
	if ( ! $bars ) {
		return '<p>' . esc_html__( 'Data not provided by this MLS', 'mlsimport' ) . '</p>';
	}
	$maximum = max( 1, max( array_map( static function ( $bar ) { return (int) $bar['count']; }, $bars ) ) );
	$out = '<div class="mlsimport-report-chart"><h4>' . esc_html( $title ) . '</h4>';
	foreach ( $bars as $bar ) {
		$width = max( 0, min( 100, (float) $bar['count'] / $maximum * 100 ) );
		$out .= '<div class="mlsimport-report-bar"><span>' . esc_html( $bar['label'] ) . '</span>'
			. '<span class="mlsimport-report-bar__track" aria-hidden="true"><span class="mlsimport-report-bar__fill" style="width:' . esc_attr( (string) $width ) . '%"></span></span>'
			. '<strong>' . esc_html( mlsimport_report_number( $bar['count'] ) ) . '</strong></div>';
	}
	return $out . '</div>';
}

/** Heading for one price group: the MLS's currency and rental period when sent. */
function mlsimport_report_price_label( array $group ): string {
	return implode( ' / ', array_filter( array( $group['currency'] ?? '', $group['period'] ?? '' ) ) );
}

/** Render price averages and counts for each property type or bedroom count. */
function mlsimport_report_breakdown( string $title, array $rows ): string {
	if ( ! $rows ) { return ''; }
	$out = '<div class="mlsimport-report-breakdown"><h4>' . esc_html( $title ) . '</h4><table><thead><tr><th>' . esc_html( $title ) . '</th><th>'
		. esc_html__( 'Listings', 'mlsimport' ) . '</th><th>' . esc_html__( 'Average asking price', 'mlsimport' ) . '</th></tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$prices = array();
		foreach ( $row['prices'] ?? array() as $group ) {
			$prices[] = trim( mlsimport_report_price( $group['average'], $group ) . ' ' . ( $group['period'] ?? '' ) );
		}
		$out .= '<tr><th scope="row">' . esc_html( $row['label'] ) . '</th><td>' . esc_html( mlsimport_report_number( $row['count'] ) )
			. '</td><td>' . esc_html( $prices ? implode( '; ', $prices ) : __( 'Data not provided by this MLS', 'mlsimport' ) ) . '</td></tr>';
	}
	return $out . '</tbody></table></div>';
}

/** Draw one sales/rental section; every chart uses its own comparable population. */
function mlsimport_report_section( string $title, array $data ): string {
	$out = '<section class="mlsimport-report-section"><h3>' . esc_html( $title ) . '</h3>';
	if ( empty( $data['count'] ) ) {
		return $out . '<p>' . esc_html__( 'No active listings in this area.', 'mlsimport' ) . '</p></section>';
	}
	$out .= '<dl class="mlsimport-report-tiles">' . mlsimport_report_tile( __( 'Active listings', 'mlsimport' ), $data['count'] )
		. mlsimport_report_tile( __( 'Listed in the last 7 days', 'mlsimport' ), $data['new_listings'] ?? null )
		. mlsimport_report_tile( __( 'Average days on market', 'mlsimport' ), $data['average_dom'] ?? null, 1 ) . '</dl>';
	if ( empty( $data['prices'] ) ) {
		$out .= '<p>' . esc_html__( 'Price statistics: Data not provided by this MLS', 'mlsimport' ) . '</p>';
	}
	foreach ( $data['prices'] ?? array() as $group ) {
		$price_label = mlsimport_report_price_label( $group );
		$out .= ( '' === $price_label ? '' : '<h4>' . esc_html( $price_label ) . '</h4>' ) . '<dl class="mlsimport-report-tiles">'
			. mlsimport_report_price_tile( __( 'Average asking price', 'mlsimport' ), $group['average'], $group )
			. mlsimport_report_price_tile( __( 'Median asking price', 'mlsimport' ), $group['median'] ?? null, $group )
			. mlsimport_report_price_tile( __( 'Average asking price / sq ft', 'mlsimport' ), $group['per_sqft'] ?? null, $group )
			. mlsimport_report_price_tile( __( 'Average asking price / m²', 'mlsimport' ), $group['per_sqm'] ?? null, $group ) . '</dl>';
		$out .= '<p class="mlsimport-report-note">' . esc_html( sprintf( _n( 'Price sample: %s listing.', 'Price sample: %s listings.', (int) ( $group['sample_size'] ?? 0 ), 'mlsimport' ), mlsimport_report_number( $group['sample_size'] ?? null ) ) ) . '</p>';
		$bars = array();
		foreach ( $group['bands'] ?? array() as $band ) {
			$bars[] = array( 'label' => mlsimport_report_price( $band['min'], $group ) . ' – < ' . mlsimport_report_price( $band['max'], $group ), 'count' => $band['count'] );
		}
		$out .= mlsimport_report_chart( __( 'Listings by asking price', 'mlsimport' ), $bars );
	}
	if ( ! empty( $data['unpriced'] ) ) {
		$out .= '<p>' . esc_html( sprintf( __( '%s listings lack a usable price or rental period and are excluded from price statistics.', 'mlsimport' ), $data['unpriced'] ) ) . '</p>';
	}
	$bars = array();
	foreach ( $data['dom'] ?? array() as $label => $count ) { $bars[] = array( 'label' => $label, 'count' => $count ); }
	$out .= mlsimport_report_chart( __( 'Days on market', 'mlsimport' ), $bars );
	$out .= mlsimport_report_breakdown( __( 'Property type', 'mlsimport' ), $data['property_types'] ?? array() );
	// The feed sends bedrooms as text labels: put them in number order, Unknown last.
	$beds = $data['beds'] ?? array();
	usort( $beds, static function ( $a, $b ) {
		$a_is_number = is_numeric( $a['label'] );
		$b_is_number = is_numeric( $b['label'] );
		return $a_is_number && $b_is_number ? (float) $a['label'] <=> (float) $b['label'] : $b_is_number <=> $a_is_number;
	} );
	$out .= mlsimport_report_breakdown( __( 'Bedrooms', 'mlsimport' ), $beds );
	return $out . '</section>';
}

/** Compose the dated report, printable branding, and on-screen actions. */
function mlsimport_market_report_html( array $report, array $args ): string {
	$url = $args['page_url'] ?? home_url( '/' );
	$as_of = mlsimport_report_date( (string) ( $report['as_of'] ?? '' ), (string) get_option( 'date_format' ) );
	$area  = mlsimport_report_area_label( (string) ( $args['area_name'] ?? $args['area'] ) );
	$out = '<article class="mlsimport-report-document"><header class="mlsimport-report-masthead">'
		. mlsimport_property_print_logo_html() . '<div><h2>' . esc_html( $args['heading'] ?: $area . ' ' . __( 'market report', 'mlsimport' ) ) . '</h2>'
		. '<p>' . esc_html( $area . ' · ' . sprintf( __( 'Data from %s', 'mlsimport' ), $as_of ) ) . '</p></div></header>';
	$out .= '<p class="mlsimport-report-note">' . esc_html__( 'Active inventory on the data date. This is not a summary of sales completed during the month.', 'mlsimport' ) . '</p>';
	$out .= mlsimport_report_section( __( 'Sales', 'mlsimport' ), $report['sales'] ?? array() );
	$out .= mlsimport_report_section( __( 'Rentals', 'mlsimport' ), $report['rentals'] ?? array() );
	if ( ! empty( $report['unclassified'] ) ) {
		$out .= '<p>' . esc_html( sprintf( __( '%s active listings could not be classified as sales or rentals.', 'mlsimport' ), $report['unclassified'] ) ) . '</p>';
	}
	$out .= '<footer class="mlsimport-report-footer">' . mlsimport_property_print_qr_html( $url ) . '<p><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p></footer>';
	/** Add required board attribution to both screen and printed report. */
	$out .= wp_kses_post( apply_filters( 'mlsimport_market_report_attribution', '', $report, $args ) );
	$out .= '</article><div class="mlsimport-report-actions"><button type="button" class="mlsimport-contact-form__submit" data-report-print>' . esc_html__( 'Print / Save as PDF', 'mlsimport' ) . '</button></div>';
	$browse = $args['results_url'] ?? '';
	if ( ! $browse ) {
		$page = (int) mlsimport_standalone_option( 'results_page' );
		$browse = $page ? get_permalink( $page ) : '';
	}
	/** Themes can supply their search results URL without changing the report. */
	$browse = apply_filters( 'mlsimport_market_report_browse_url', $browse, $args );
	if ( $browse ) {
		$out .= '<p><a href="' . esc_url( $browse ) . '">' . esc_html__( 'Browse listings on this site', 'mlsimport' ) . '</a> '
			. esc_html__( 'The site may display fewer listings than this report.', 'mlsimport' ) . '</p>';
	}
	$form = mlsimport_page_block_contact_form( array( 'title' => __( 'Contact the agent about this area', 'mlsimport' ), 'show_consent' => true ) );
	// The existing lead processor includes custom mlsimport_* fields in enquiries.
	$context = '<input type="hidden" name="mlsimport_report_area" value="' . esc_attr( $args['area_name'] ?? $args['area'] ) . '" />'
		. '<input type="hidden" name="mlsimport_report_page" value="' . esc_url( $url ) . '" />';
	$out .= str_replace( '</form>', $context . '</form>', $form );
	return $out;
}
