<?php
/**
 * Where the Open Houses section goes on each theme's property page (issue #404).
 *
 * Each theme gets the section through its own template hooks; these hooks
 * only fire inside that theme's templates, so no theme check is needed.
 *
 * - Houzez (3.4.9.1): no section hook exists, so the section is printed just
 *   above Description, from WordPress's `get_template_part_{slug}` action for
 *   `property-details/description`. Pages built with Elementor use the
 *   [mlsimport_open_houses] shortcode instead.
 * - Real Homes (4.3.9): a `mlsimport-open-houses` section is added after
 *   `content` through `realhomes_property_default_sections` (so it can be
 *   reordered like the theme's own sections), and printed from the
 *   `get_template_part_…/single/mlsimport-open-houses` action. The theme has
 *   no file for it; WordPress fires the action before it looks for one.
 * - WpResidence (7.0.2+): the theme's Arrange Sections lists pass through
 *   `wpresidence_property_page_sections`, and its property page templates
 *   call `wpresidence_property_page_section` (accordion / below tabs) and
 *   `wpresidence_property_page_tab_section` (tabs) for any section key they
 *   do not know. "Open Houses" is added after Description; sites that saved
 *   their layout before find it under Disabled and drag it in. Older
 *   WpResidence versions use the shortcode.
 * - Standalone: its own section in the property section registry.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Echo the section for the current post.
 *
 * @return void
 */
function mlsimport_open_houses_echo_current() {
	echo mlsimport_open_houses_html( (int) get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
}

/**
 * Houzez: print the section just above Description, in the theme's own
 * section box (property-section-wrap / block-wrap / block-title-wrap), so it
 * looks like the sections around it.
 *
 * @return void
 */
function mlsimport_open_houses_houzez() {
	$body = mlsimport_open_houses_html( (int) get_the_ID(), false );
	if ( '' === $body ) {
		return;
	}
	echo '<div class="property-open-houses-wrap property-section-wrap" id="property-open-houses-wrap"><div class="block-wrap">'
		. '<div class="block-title-wrap"><h2>' . esc_html__( 'Open Houses', 'mlsimport' ) . '</h2></div>'
		. '<div class="block-content-wrap">' . $body . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		. '</div></div>';
}
add_action( 'get_template_part_property-details/description', 'mlsimport_open_houses_houzez' );

/**
 * Real Homes: add the Open Houses section right after `content`, on.
 *
 * @param array $sections Section slug => 'true' / 'false', in page order.
 * @return array
 */
function mlsimport_open_houses_realhomes_sections( $sections ) {
	$out = array();
	foreach ( (array) $sections as $slug => $on ) {
		$out[ $slug ] = $on;
		if ( 'content' === $slug ) {
			$out['mlsimport-open-houses'] = 'true';
		}
	}
	if ( ! isset( $out['mlsimport-open-houses'] ) ) {
		$out['mlsimport-open-houses'] = 'true';
	}
	return $out;
}
add_filter( 'realhomes_property_default_sections', 'mlsimport_open_houses_realhomes_sections' );
add_action( 'get_template_part_assets/modern/partials/property/single/mlsimport-open-houses', 'mlsimport_open_houses_echo_current' );

/**
 * WpResidence: add "Open Houses" after Description in an Arrange Sections list.
 *
 * @param array  $options   Sorter groups ('enabled', 'disabled', ...) of key => label.
 * @param string $option_id The theme option id (accordion, tabs, layouts 6/7).
 * @return array
 */
function mlsimport_open_houses_wpresidence_sections( $options, $option_id = '' ) {
	unset( $option_id );
	if ( ! isset( $options['enabled'] ) || ! is_array( $options['enabled'] ) ) {
		return $options;
	}
	$enabled = array();
	foreach ( $options['enabled'] as $key => $label ) {
		$enabled[ $key ] = $label;
		if ( 'description' === $key ) {
			$enabled['open_houses'] = __( 'Open Houses', 'mlsimport' );
		}
	}
	if ( ! isset( $enabled['open_houses'] ) ) {
		$enabled['open_houses'] = __( 'Open Houses', 'mlsimport' );
	}
	$options['enabled'] = $enabled;
	return $options;
}
add_filter( 'wpresidence_property_page_sections', 'mlsimport_open_houses_wpresidence_sections', 10, 2 );

/**
 * WpResidence accordion layouts: print the section as a theme accordion item.
 *
 * @param string $key     Section key from the theme's layout.
 * @param int    $post_id Property post id.
 * @return void
 */
function mlsimport_open_houses_wpresidence_section( $key, $post_id ) {
	if ( 'open_houses' !== $key || ! function_exists( 'wpestate_property_page_create_acc' ) ) {
		return;
	}
	$body = mlsimport_open_houses_html( (int) $post_id, false );
	if ( '' === $body ) {
		return;
	}
	echo wpestate_property_page_create_acc( $body, __( 'Open Houses', 'mlsimport' ), 'mlsimport_open_houses', 'mlsimport_open_houses_collapse' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- theme markup around escaped parts.
}
add_action( 'wpresidence_property_page_section', 'mlsimport_open_houses_wpresidence_section', 10, 2 );

/**
 * WpResidence tab layout: return the section as a theme tab.
 *
 * @param array  $tab          Tab data so far ('list', 'tab_panel'), empty by default.
 * @param string $key          Section key from the theme's layout.
 * @param int    $post_id      Property post id.
 * @param string $active_class The theme's active-tab class for this position.
 * @return array
 */
function mlsimport_open_houses_wpresidence_tab( $tab, $key, $post_id, $active_class = '' ) {
	if ( 'open_houses' !== $key || ! function_exists( 'wpestate_property_page_create_tab_item' ) ) {
		return $tab;
	}
	$body = mlsimport_open_houses_html( (int) $post_id, false );
	if ( '' === $body ) {
		return $tab;
	}
	return wpestate_property_page_create_tab_item( $body, __( 'Open Houses', 'mlsimport' ), 'mlsimport_open_houses_tab', $active_class );
}
add_filter( 'wpresidence_property_page_tab_section', 'mlsimport_open_houses_wpresidence_tab', 10, 4 );
