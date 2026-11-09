<?php
/**
 * Monthly Market Report page block, shared by shortcode and both page builders.
 *
 * This surface is available in every supported theme. Every visitor gets the same
 * markup: the hidden email form and the report area. The browser then asks the
 * report route, which answers with the report for a logged-in user or a confirmed
 * visitor, and refuses anyone else, who then sees the form. Keeping the decision on
 * the route means a page served from a page cache still works after a visitor
 * confirms. The MLSImport account stays exclusively on the server, and no report
 * figures are embedded in the public page or editor preview.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/report-route.php';

/**
 * The pick-lists one connection's metadata gather saved.
 *
 * @param int $mls_id Connection id.
 * @return array RESO field => ( value => label ); empty when nothing was gathered.
 */
function mlsimport_market_report_enums( int $mls_id ): array {
	$enums = mlsimport_get_connection_option( 'mlsimport_mls_metadata_mls_enums', '', $mls_id );
	$enums = is_string( $enums ) ? json_decode( $enums, true ) : $enums;
	return (array) ( $enums['global_array']['PropertyEnums'] ?? array() );
}

/**
 * One saved pick-list as dropdown choices.
 *
 * The value stays the list's key, which is what the report request filters on. The
 * label comes from the same helper the Import Task screen uses, because feeds store
 * a name, a code or nothing as the list's value.
 *
 * @param array  $enums Result of mlsimport_market_report_enums().
 * @param string $field RESO field name.
 * @return array Value => label.
 */
function mlsimport_market_report_choices( array $enums, string $field ): array {
	$list = is_array( $enums[ $field ] ?? null ) ? $enums[ $field ] : array();
	$choices = array();
	foreach ( array_keys( $list ) as $value ) {
		$choices[ $value ] = mlsimport_enum_option_label( $value, $list );
	}
	return $choices;
}

/**
 * Define the report inputs once for every page builder.
 *
 * City, county, neighborhood and property type choices depend on the selected MLS, so
 * each carries its lists per connection (options_by). They are built only in wp-admin:
 * visitors' pages read the saved value and never need the lists. Not every MLS lists
 * neighborhoods, so that input is hidden for an MLS without a list (hide_empty).
 *
 * @return array Arg schema.
 */
function mlsimport_market_report_args(): array {
	$connections = array( '' => __( 'Select MLS', 'mlsimport' ) );
	$cities = array();
	$counties = array();
	$subdivisions = array();
	$property_types = array();
	foreach ( Mlsimport_Connections::all() as $id => $connection ) {
		$connections[ (string) $id ] = $connection['mls_name'];
		if ( is_admin() ) {
			$enums = mlsimport_market_report_enums( (int) $id );
			$cities[ $id ] = mlsimport_market_report_choices( $enums, 'City' );
			$counties[ $id ] = mlsimport_market_report_choices( $enums, 'CountyOrParish' );
			$subdivisions[ $id ] = mlsimport_market_report_choices( $enums, 'SubdivisionName' );
			$property_types[ $id ] = mlsimport_market_report_choices( $enums, 'PropertyType' );
		}
	}
	return array(
		'mls_id' => array( 'type' => 'select', 'label' => __( 'MLS', 'mlsimport' ), 'default' => '', 'options' => $connections ),
		'city' => array( 'type' => 'combobox', 'label' => __( 'City', 'mlsimport' ), 'default' => '',
			'options' => array(), 'options_key' => 'mls_id', 'options_by' => $cities ),
		'county' => array( 'type' => 'combobox', 'label' => __( 'County', 'mlsimport' ), 'default' => '',
			'options' => array(), 'options_key' => 'mls_id', 'options_by' => $counties ),
		'subdivision' => array( 'type' => 'combobox', 'label' => __( 'Neighborhood/Subdivision', 'mlsimport' ), 'default' => '',
			'options' => array(), 'options_key' => 'mls_id', 'options_by' => $subdivisions, 'hide_empty' => true ),
		'zip' => array( 'type' => 'text', 'label' => __( 'Zip code', 'mlsimport' ), 'default' => '' ),
		'property_types' => array( 'type' => 'multiselect', 'label' => __( 'Property types', 'mlsimport' ), 'default' => '',
			'options' => array(), 'options_key' => 'mls_id', 'options_by' => $property_types ),
		'heading' => array( 'type' => 'text', 'label' => __( 'Heading', 'mlsimport' ), 'default' => '' ),
		'introduction' => array( 'type' => 'textarea', 'label' => __( 'Introduction', 'mlsimport' ), 'default' => '' ),
		'results_url' => array( 'type' => 'text', 'label' => __( 'Listings page URL', 'mlsimport' ), 'default' => '' ),
	);
}

/**
 * The one area a report covers. The report service takes a single area, so the most
 * specific input the owner filled wins: neighborhood, zip code, city, then county.
 *
 * @param array $args Block settings.
 * @return array area_type and area for the report request, area_name for people.
 */
function mlsimport_market_report_scope( array $args ): array {
	$fields = array( 'subdivision' => 'SubdivisionName', 'zip' => '', 'city' => 'City', 'county' => 'CountyOrParish' );
	foreach ( $fields as $type => $field ) {
		$area = trim( (string) ( $args[ $type ] ?? '' ) );
		if ( '' === $area ) {
			continue;
		}
		// A feed can store a code as the value (Centris: 839 => Montreal); people read the name.
		$list = '' === $field ? array() : ( mlsimport_market_report_enums( (int) ( $args['mls_id'] ?? 0 ) )[ $field ] ?? array() );
		return array( 'area_type' => $type, 'area' => $area, 'area_name' => mlsimport_enum_option_label( $area, $list ) );
	}
	return array( 'area_type' => 'city', 'area' => '', 'area_name' => '' );
}

/**
 * The area types a connection can report on, for the AI tool's check. The block's own
 * inputs are fixed; the tool also accepts a subdivision when the MLS lists them.
 *
 * @param int $mls_id Connection id.
 * @return string[] Area types; empty for an unknown connection.
 */
function mlsimport_market_report_area_types( int $mls_id ): array {
	if ( ! isset( Mlsimport_Connections::all()[ $mls_id ] ) ) {
		return array();
	}
	$types = array( 'city', 'county', 'zip' );
	if ( ! empty( mlsimport_market_report_enums( $mls_id )['SubdivisionName'] ) ) {
		$types[] = 'subdivision';
	}
	return $types;
}

/** Load Elementor's per-MLS choices only in its editor. */
function mlsimport_market_report_editor_assets(): void {
	wp_enqueue_script( 'mlsimport-report-editor', MLSIMPORT_PLUGIN_URL . 'admin/js/mlsimport-report-editor.js', array( 'jquery' ), MLSIMPORT_VERSION, true );
	$args = mlsimport_market_report_args();
	wp_localize_script( 'mlsimport-report-editor', 'MLSImportReportChoices', array(
		'city' => $args['city']['options_by'],
		'county' => $args['county']['options_by'],
		'subdivision' => $args['subdivision']['options_by'],
		'property_types' => $args['property_types']['options_by'],
	) );
}
add_action( 'elementor/editor/after_enqueue_scripts', 'mlsimport_market_report_editor_assets' );

/**
 * The form that opens the report, hidden until the route refuses the visitor.
 *
 * Step by step:
 *   1. Name and email: the visitor the confirm link is mailed to.
 *   2. A honeypot field people never see and bots fill in.
 *   3. The site's privacy consent, the same one every lead form uses.
 *   4. A status line the script fills with the answer.
 *
 * @return string Form HTML.
 */
function mlsimport_market_report_gate_form(): string {
	$html  = '<form class="mlsimport-report-gate" data-report-gate hidden>';
	$html .= '<p>' . esc_html__( 'Enter your name and email. We will send you a link that opens this report.', 'mlsimport' ) . '</p>';
	$html .= '<input type="text" name="mlsimport_name" required placeholder="' . esc_attr__( 'Name', 'mlsimport' ) . '" aria-label="' . esc_attr__( 'Name', 'mlsimport' ) . '" />';
	$html .= '<input type="email" name="mlsimport_email" required placeholder="' . esc_attr__( 'Email', 'mlsimport' ) . '" aria-label="' . esc_attr__( 'Email', 'mlsimport' ) . '" />';
	$html .= '<input type="text" name="mlsimport_hp" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true" />';
	$html .= mlsimport_property_lead_consent_field();
	$html .= '<button type="submit">' . esc_html__( 'Send me the report link', 'mlsimport' ) . '</button>';
	$html .= '<p class="mlsimport-report-gate__message" role="status" aria-live="polite"></p>';
	return $html . '</form>';
}

/**
 * Render the public introduction, the email form and the report area.
 *
 * Step by step:
 *   1. Turn the owner's inputs into the one area this report covers. Elementor's
 *      multi-select hands back an array, the other surfaces a comma list.
 *   2. Load the report's style and script. The REST nonce is added only for a
 *      logged-in user: WordPress needs it to see that user, and a nonce saved in a
 *      cached page would make the route refuse a logged-out visitor.
 *   3. Print the heading, the introduction and the hidden form.
 *   4. Print the report area with its signed configuration. It holds the owner's
 *      block settings only, never figures or credentials.
 *
 * @param array $args Block settings.
 * @return string Block HTML.
 */
function mlsimport_page_block_market_report( array $args ): string {
	// Step 1: the area and the property types.
	$args = array_merge( $args, mlsimport_market_report_scope( $args ) );
	$args['property_types'] = implode( ',', (array) $args['property_types'] );

	// Step 2: assets.
	wp_enqueue_style( 'mlsimport-market-report', MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-market-report.css', array(), MLSIMPORT_VERSION );
	wp_enqueue_script( 'mlsimport-market-report', MLSIMPORT_PLUGIN_URL . 'public/js/mlsimport-market-report.js', array(), MLSIMPORT_VERSION, true );
	wp_localize_script( 'mlsimport-market-report', 'MLSImportReport', array(
		'url' => rest_url( 'mlsimport/v1/market-report' ), 'accessUrl' => rest_url( 'mlsimport/v1/market-report/access' ),
		'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
		'css' => MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-market-report.css',
		'failed' => __( 'Report temporarily unavailable', 'mlsimport' ), 'retry' => __( 'Retry', 'mlsimport' ),
		'preparing' => __( 'Preparing your monthly report…', 'mlsimport' ),
		'sendFailed' => __( 'Sorry, the email could not be sent. Please try again.', 'mlsimport' ),
	) );
	Mlsimport_Property_Section_Assets::enqueue( array( 'mlsimport-property-lead' ) );

	// Step 3: the public part.
	$title = $args['heading'] ?: sprintf( __( '%s market report', 'mlsimport' ), mlsimport_report_area_label( $args['area_name'] ) );
	$html = '<section class="mlsimport-market-report"><h2>' . esc_html( $title ) . '</h2>';
	$html .= '<p>' . esc_html( $args['introduction'] ) . '</p>';
	$html .= mlsimport_market_report_gate_form();

	// Step 4: the report area the script fills.
	$args['page_url'] = get_permalink() ?: home_url( '/' );
	$html .= '<div class="mlsimport-market-report__body" data-report-config="' . esc_attr( mlsimport_market_report_sign( $args ) ) . '" role="status">'
		. esc_html__( 'Preparing your monthly report…', 'mlsimport' ) . '</div>';
	return $html . '</section>';
}
