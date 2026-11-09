<?php
/**
 * Elementor widget: Home Comparison Report (the home_comparison page block).
 *
 * The Content tab comes from the block's option schema through the base widget
 * (MLS connection, heading). This class adds the Style tab. The form renders
 * with the Contact Form block's classes (includes/home-comparison/block.php), so
 * these controls mirror the Contact Form widget's and write to the same parts:
 *
 *   Form                — the gaps of the 12-column field grid.
 *   Title               — heading color and typography (only when a heading is set).
 *   Labels              — label color, typography, space between label and field.
 *   Fields              — inputs, dropdown and message box together.
 *   Consent             — the consent row, NOT the address lookup line beside it.
 *   Consent checkbox    — the tick box size and color.
 *   Address lookup line — the OpenStreetMap attribution.
 *   Button              — normal and hover colors, typography, border, corners, padding.
 *
 * Every selector is scoped through .mlsimport-home-comparison-form so a Contact
 * Form on the same page is never restyled by this widget.
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/standalone/elementor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Typography;
use Elementor\Core\Kits\Documents\Tabs\Global_Typography;

/**
 * Home Comparison Report.
 */
class Mlsimport_Elementor_Home_Comparison_Widget extends Mlsimport_Elementor_Page_Block_Widget {

	/** The form itself (the 12-column grid). */
	const FORM = '{{WRAPPER}} .mlsimport-home-comparison-form';

	/** Every text input, the property type dropdown and the message box. */
	const FIELDS = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field input,
		{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field select,
		{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field .mlsimport-interest__trigger,
		{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field textarea';

	/** The consent row only; the address lookup line shares its class. */
	const CONSENT = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__consent:not(.mlsimport-home-comparison-attribution)';

	/** The OpenStreetMap attribution line. */
	const LOOKUP = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-home-comparison-attribution';

	/** The submit button. */
	const BUTTON = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__submit';

	/**
	 * The block this widget renders.
	 *
	 * @return string
	 */
	protected function get_block_slug(): string {
		return 'home_comparison';
	}

	/**
	 * Style tab, top to bottom in the order the form reads.
	 *
	 * Steps: each section opens, adds its controls through the small helpers
	 * below (one helper per control kind), then closes. The base class calls
	 * this at the end of register_controls().
	 *
	 * @return void
	 */
	protected function register_style_controls(): void {
		// Form: the grid gaps, set separately (the stylesheet's `gap` sets both).
		$this->open( 'form', __( 'Form', 'mlsimport' ) );
		$this->slider( 'column_gap', __( 'Space between columns', 'mlsimport' ), self::FORM, 'column-gap', 60 );
		$this->slider( 'row_gap', __( 'Space between rows', 'mlsimport' ), self::FORM, 'row-gap', 60 );
		$this->end_controls_section();

		// Title: hidden with the heading, which only renders when it is filled in.
		$this->open( 'title', __( 'Title', 'mlsimport' ), array( 'heading!' => '' ) );
		$this->color( 'title_color', __( 'Color', 'mlsimport' ), '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__title', 'color' );
		$this->typography( 'title_typography', '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__title', Global_Typography::TYPOGRAPHY_ACCENT );
		$this->end_controls_section();

		// Labels: the field wrapper is a flex column, so its gap is the label spacing.
		$label = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field > span';
		$this->open( 'labels', __( 'Labels', 'mlsimport' ) );
		$this->color( 'label_color', __( 'Color', 'mlsimport' ), $label, 'color' );
		$this->typography( 'label_typography', $label, Global_Typography::TYPOGRAPHY_TEXT );
		$this->slider( 'label_spacing', __( 'Space between label and field', 'mlsimport' ), '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-contact-form__field', 'gap', 40 );
		$this->end_controls_section();

		// Fields: inputs, dropdown and textarea styled as one set.
		$this->open( 'fields', __( 'Fields', 'mlsimport' ) );
		$this->color( 'field_color', __( 'Text Color', 'mlsimport' ), self::FIELDS, 'color' );
		$this->color( 'field_background', __( 'Background', 'mlsimport' ), self::FIELDS, 'background-color' );
		$this->color( 'placeholder_color', __( 'Placeholder Color', 'mlsimport' ), str_replace( array( 'input', 'textarea' ), array( 'input::placeholder', 'textarea::placeholder' ), self::FIELDS ), 'color' );
		$this->typography( 'field_typography', self::FIELDS, Global_Typography::TYPOGRAPHY_TEXT );
		$this->box( 'field_padding', __( 'Padding', 'mlsimport' ), self::FIELDS, 'padding' );
		$this->color( 'field_border_color', __( 'Border Color', 'mlsimport' ), self::FIELDS, 'border-color' );
		$this->box( 'field_border_width', __( 'Border Width', 'mlsimport' ), self::FIELDS, 'border-style: solid; border-width' );
		$this->box( 'field_radius', __( 'Corner Radius', 'mlsimport' ), self::FIELDS, 'border-radius' );
		$this->end_controls_section();

		// Consent: the wording and its privacy link.
		$this->open( 'consent', __( 'Consent', 'mlsimport' ) );
		$this->color( 'consent_color', __( 'Text Color', 'mlsimport' ), self::CONSENT, 'color' );
		$this->color( 'consent_link_color', __( 'Link Color', 'mlsimport' ), self::CONSENT . ' a', 'color' );
		$this->typography( 'consent_typography', self::CONSENT, Global_Typography::TYPOGRAPHY_TEXT );
		$this->end_controls_section();

		// Consent checkbox: accent-color tints the native tick box in every browser.
		$box = '{{WRAPPER}} .mlsimport-home-comparison-form .mlsimport-property-lead-form__consent input[type="checkbox"]';
		$this->open( 'checkbox', __( 'Consent checkbox', 'mlsimport' ) );
		$this->add_responsive_control(
			'mlsimport_home_comparison_checkbox_size',
			array(
				'label'      => esc_html__( 'Size', 'mlsimport' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array( 'px' => array( 'min' => 10, 'max' => 32 ) ),
				'selectors'  => array( $box => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}}' ),
			)
		);
		$this->color( 'checkbox_color', __( 'Color', 'mlsimport' ), $box, 'accent-color' );
		$this->end_controls_section();

		// Address lookup line: the OpenStreetMap attribution.
		$this->open( 'lookup', __( 'Address lookup line', 'mlsimport' ) );
		$this->color( 'lookup_color', __( 'Text Color', 'mlsimport' ), self::LOOKUP, 'color' );
		$this->color( 'lookup_link_color', __( 'Link Color', 'mlsimport' ), self::LOOKUP . ' a', 'color' );
		$this->typography( 'lookup_typography', self::LOOKUP, Global_Typography::TYPOGRAPHY_TEXT );
		$this->end_controls_section();

		$this->register_button_controls();
	}

	/**
	 * Button: Normal / Hover tabs for the colors, then the state-independent parts.
	 *
	 * @return void
	 */
	private function register_button_controls(): void {
		$this->open( 'button', __( 'Button', 'mlsimport' ) );
		$this->start_controls_tabs( 'mlsimport_home_comparison_button_states' );

		$this->start_controls_tab( 'mlsimport_home_comparison_button_normal', array( 'label' => esc_html__( 'Normal', 'mlsimport' ) ) );
		$this->color( 'button_background', __( 'Background', 'mlsimport' ), self::BUTTON, 'background-color' );
		$this->color( 'button_color', __( 'Text Color', 'mlsimport' ), self::BUTTON, 'color' );
		$this->end_controls_tab();

		// :hover repeats the button selector, as the stylesheet does, so a theme's
		// button:hover reset cannot repaint it.
		$this->start_controls_tab( 'mlsimport_home_comparison_button_hover', array( 'label' => esc_html__( 'Hover', 'mlsimport' ) ) );
		$this->color( 'button_background_hover', __( 'Background', 'mlsimport' ), self::BUTTON . ':hover', 'background-color' );
		$this->color( 'button_color_hover', __( 'Text Color', 'mlsimport' ), self::BUTTON . ':hover', 'color' );
		$this->color( 'button_border_color_hover', __( 'Border Color', 'mlsimport' ), self::BUTTON . ':hover', 'border-color' );
		$this->end_controls_tab();
		$this->end_controls_tabs();

		$this->typography( 'button_typography', self::BUTTON, Global_Typography::TYPOGRAPHY_ACCENT );
		$this->add_group_control( Group_Control_Border::get_type(), array( 'name' => 'mlsimport_home_comparison_button_border', 'selector' => self::BUTTON ) );
		$this->box( 'button_radius', __( 'Corner Radius', 'mlsimport' ), self::BUTTON, 'border-radius' );
		$this->box( 'button_padding', __( 'Padding', 'mlsimport' ), self::BUTTON, 'padding' );
		$this->end_controls_section();
	}

	/**
	 * Open a Style tab section.
	 *
	 * @param string $id        Short section id (prefixed here).
	 * @param string $label     Panel label.
	 * @param array  $condition Elementor condition, when the section depends on a setting.
	 * @return void
	 */
	private function open( string $id, string $label, array $condition = array() ): void {
		$args = array(
			'label' => esc_html( $label ),
			'tab'   => Controls_Manager::TAB_STYLE,
		);
		if ( $condition ) {
			$args['condition'] = $condition;
		}
		$this->start_controls_section( 'mlsimport_home_comparison_' . $id, $args );
	}

	/**
	 * A color picker that writes one CSS property.
	 *
	 * @param string $id       Short control id.
	 * @param string $label    Panel label.
	 * @param string $selector CSS selector.
	 * @param string $property CSS property.
	 * @return void
	 */
	private function color( string $id, string $label, string $selector, string $property ): void {
		$this->add_control(
			'mlsimport_home_comparison_' . $id,
			array(
				'label'     => esc_html( $label ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( $selector => $property . ': {{VALUE}}' ),
			)
		);
	}

	/**
	 * A px slider that writes one CSS property.
	 *
	 * @param string $id       Short control id.
	 * @param string $label    Panel label.
	 * @param string $selector CSS selector.
	 * @param string $property CSS property.
	 * @param int    $max      Slider maximum, in px.
	 * @return void
	 */
	private function slider( string $id, string $label, string $selector, string $property, int $max ): void {
		$this->add_responsive_control(
			'mlsimport_home_comparison_' . $id,
			array(
				'label'      => esc_html( $label ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array( 'px' => array( 'min' => 0, 'max' => $max ) ),
				'selectors'  => array( $selector => $property . ': {{SIZE}}{{UNIT}}' ),
			)
		);
	}

	/**
	 * A four-side box control (padding, border width, corner radius).
	 *
	 * @param string $id       Short control id.
	 * @param string $label    Panel label.
	 * @param string $selector CSS selector.
	 * @param string $property CSS property the four values fill (may carry a prefix rule).
	 * @return void
	 */
	private function box( string $id, string $label, string $selector, string $property ): void {
		$this->add_responsive_control(
			'mlsimport_home_comparison_' . $id,
			array(
				'label'      => esc_html( $label ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', '%' ),
				'selectors'  => array( $selector => $property . ': {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ),
			)
		);
	}

	/**
	 * A typography group, defaulting to one of the site kit's global styles.
	 *
	 * @param string $id       Short control id.
	 * @param string $selector CSS selector.
	 * @param string $global   Global typography id.
	 * @return void
	 */
	private function typography( string $id, string $selector, string $global ): void {
		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'mlsimport_home_comparison_' . $id,
				'selector' => $selector,
				'global'   => array( 'default' => $global ),
			)
		);
	}
}
