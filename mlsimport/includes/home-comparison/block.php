<?php
/**
 * One home comparison form for Gutenberg, Elementor and the shared shortcode.
 * The registry supplies editor controls. Signed connection configuration binds
 * the public form to the administrator's MLS choice without exposing credentials.
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/route.php';

/** Supply the same administrator controls to both builder adapters. */
function mlsimport_home_comparison_args(): array {
    $choices = array( '' => __( 'Select MLS', 'mlsimport' ) );
    foreach ( Mlsimport_Connections::all() as $id => $connection ) { $choices[ (string) $id ] = $connection['mls_name']; }
    return array(
        'mls_id' => array( 'type' => 'select', 'label' => __( 'MLS connection', 'mlsimport' ), 'default' => '', 'options' => $choices ),
        'heading' => array( 'type' => 'text', 'label' => __( 'Heading', 'mlsimport' ), 'default' => __( 'Compare homes near yours', 'mlsimport' ) ),
    );
}

/**
 * Render the shared form with explicit address parts and required consent.
 *
 * The form reuses the Contact Form block's markup (mlsimport-contact-form and
 * its __field / __title / __consent / __submit / __message parts), so it gets
 * the same field look, 12-column grid, Main Color button and consent row from
 * mlsimport-listings.css, and the Elementor Style controls can target the same
 * classes. mlsimport-home-comparison-form stays on the form as the JS hook.
 *
 * Steps:
 *   1. Resolve the MLS connection; admins see a hint when it cannot compare.
 *   2. Enqueue the shared Contact Form sheet (with the Main Color override),
 *      the form's own small sheet, and the submit script.
 *   3. Print the optional heading, the hidden config/nonces, then the fields in
 *      order: contact, address, property type + size, optional fields last.
 *   4. Print the honeypot, the consent row, the OpenStreetMap attribution
 *      (styled as a second consent row), the button and the status line.
 *
 * @param array $args Block args: mls_id, heading.
 * @return string Form HTML, or '' / an admin hint when the MLS cannot compare.
 */
function mlsimport_page_block_home_comparison( array $args ): string {
    // 1. A single connection is picked automatically; otherwise use the chosen one.
    $connections = Mlsimport_Connections::all();
    $id = absint( $args['mls_id'] ?? 0 );
    if ( ! $id && 1 === count( $connections ) ) { $id = (int) key( $connections ); }
    $connection = $connections[ $id ] ?? null;
    $types = $connection ? mlsimport_home_comparison_types( $id ) : array();
    if ( ! $connection || 'not_entitled' === $connection['status'] || empty( $connection['live_config']['api_import_url'] ) || ! Mlsimport_Provider_Family::adapter( $connection['provider_type'], $id )->supports_home_comparisons() ) {
        return current_user_can( 'manage_options' ) ? '<p>' . esc_html__( 'Home Comparison: select an MLS connection that supports comparison reports.', 'mlsimport' ) . '</p>' : '';
    }

    // 2. Same handle and URL as the standalone front-end assets, so it is never
    // loaded twice; enqueuing it here covers theme modes that do not load it.
    wp_enqueue_style( 'mlsimport-listings', MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-listings.css', array(), MLSIMPORT_VERSION );
    mlsimport_standalone_attach_brand_color( 'mlsimport-listings' );
    wp_enqueue_style( 'mlsimport-home-comparison', MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-home-comparison.css', array( 'mlsimport-listings' ), MLSIMPORT_VERSION );
    wp_enqueue_script( 'mlsimport-home-comparison', MLSIMPORT_PLUGIN_URL . 'public/js/mlsimport-home-comparison.js', array(), MLSIMPORT_VERSION, true );
    wp_enqueue_script( 'mlsimport-property-interest', MLSIMPORT_PLUGIN_URL . 'public/js/mlsimport-property-interest.js', array(), MLSIMPORT_VERSION, true );
    wp_localize_script( 'mlsimport-home-comparison', 'MLSImportHomeComparison', array( 'url' => rest_url( 'mlsimport/v1/home-comparison' ), 'failed' => __( 'Could not submit your request. Please try again.', 'mlsimport' ), 'working' => __( 'Checking your address…', 'mlsimport' ) ) );

    // 3. Heading only when one is set: an empty <h2> still takes up space.
    $config = $id . '.' . hash_hmac( 'sha256', 'home-comparison:' . $id, wp_salt( 'auth' ) );
    $heading = trim( (string) ( $args['heading'] ?? '' ) );
    $html = '<form class="mlsimport-contact-form mlsimport-contact-form--btn-start mlsimport-home-comparison-form">';
    $html .= '' !== $heading ? '<h2 class="mlsimport-contact-form__title">' . esc_html( $heading ) . '</h2>' : '';
    // Preserve cookie authentication for logged-in submitters at the REST boundary.
    $html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '">';
    $html .= '<input type="hidden" name="config" value="' . esc_attr( $config ) . '"><input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'mlsimport_home_comparison' ) ) . '">';
    // Property type sits with bedrooms and living area (what is compared); the
    // optional phone and message come last. Message is the only full-width row.
    $fields = array( 'name' => __( 'Name', 'mlsimport' ), 'email' => __( 'Email', 'mlsimport' ), 'street_number' => __( 'Street number', 'mlsimport' ), 'street_name' => __( 'Street name (including direction and suffix)', 'mlsimport' ), 'unit' => __( 'Apartment / unit, if applicable', 'mlsimport' ), 'city' => __( 'City', 'mlsimport' ), 'state' => __( 'State / province', 'mlsimport' ), 'postal_code' => __( 'Postal code', 'mlsimport' ), 'property_type' => __( 'Property type', 'mlsimport' ), 'bedrooms' => __( 'Bedrooms', 'mlsimport' ), 'living_area' => __( 'Living area (sq ft)', 'mlsimport' ), 'phone' => __( 'Phone (optional)', 'mlsimport' ), 'message' => __( 'Message (optional)', 'mlsimport' ) );
    foreach ( $fields as $key => $label ) {
        // An MLS with no recognizable home types compares on the other fields.
        if ( 'property_type' === $key && ! $types ) { continue; }
        $width = 'message' === $key ? '' : ' mlsimport-contact-form__field--half';
        $html .= '<label class="mlsimport-contact-form__field' . $width . '"><span>' . esc_html( $label ) . '</span>' . mlsimport_home_comparison_control( $key, $types ) . '</label>';
    }

    // 4. Honeypot, consent, attribution, button and the live status line.
    $html .= '<div hidden aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>';
    $html .= '<div class="mlsimport-contact-form__consent">' . mlsimport_property_lead_consent_field() . '</div>';
    $html .= '<p class="mlsimport-contact-form__consent mlsimport-home-comparison-attribution">' . esc_html__( 'Address lookup: ', 'mlsimport' ) . '<a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors</a></p>';
    $html .= '<button type="submit" class="mlsimport-contact-form__submit">' . esc_html__( 'Email my comparison report', 'mlsimport' ) . '</button>';
    return $html . '<p class="mlsimport-contact-form__message" role="status" aria-live="polite"></p></form>';
}

/**
 * One form control: the property type dropdown, the message textarea, a number
 * input for bedrooms / living area, or a text / email input.
 *
 * @param string $key   Field name.
 * @param array  $types Property type choices for this MLS (choice => label).
 * @return string Control HTML.
 */
function mlsimport_home_comparison_control( string $key, array $types ): string {
    if ( 'property_type' === $key ) {
        // The .mlsimport-interest wrapper gets the same styled single-choice
        // dropdown as the results Sort and "I'm interested in" (#388).
        $html = '<span class="mlsimport-interest mlsimport-home-comparison__type"><select name="property_type" required><option value="">' . esc_html__( 'Select property type', 'mlsimport' ) . '</option>';
        foreach ( $types as $value => $label ) { $html .= '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $label ) . '</option>'; }
        return $html . '</select></span>';
    }
    if ( 'message' === $key ) { return '<textarea name="message" rows="4" maxlength="500"></textarea>'; }
    $type = 'email' === $key ? 'email' : ( in_array( $key, array( 'bedrooms', 'living_area' ), true ) ? 'number' : 'text' );
    $required = ! in_array( $key, array( 'unit', 'phone' ), true );
    $extra = 'number' === $type ? ' min="' . ( 'bedrooms' === $key ? '0' : '1' ) . '" step="' . ( 'bedrooms' === $key ? '1' : 'any' ) . '"' : ' maxlength="500"';
    return '<input name="' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '"' . $extra . ( $required ? ' required' : '' ) . '>';
}
