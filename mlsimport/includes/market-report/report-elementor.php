<?php
/**
 * Elementor registration for the shared Market Report renderer.
 *
 * Content controls come from the page-block registry. Appearance controls read
 * the same style table as Gutenberg, avoiding independent sets of CSS targets.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Mlsimport_Elementor_Market_Report_Widget extends Mlsimport_Elementor_Page_Block_Widget {
    /** Keep identity available when Elementor reconstructs saved widgets. */
    protected function get_block_slug(): string { return 'market_report'; }

    /** Expose the report's shared appearance options as native color controls. */
    protected function register_style_controls(): void {
        $this->start_controls_section( 'report_look', array( 'label' => __( 'Report', 'mlsimport' ), 'tab' => \Elementor\Controls_Manager::TAB_STYLE ) );
        foreach ( mlsimport_page_block_style_table( 'market_report' ) as $row ) {
            $this->add_control( $row['elementor'], array(
                'label' => $row['label'], 'type' => \Elementor\Controls_Manager::COLOR,
                'selectors' => array( '{{WRAPPER}} ' . $row['selector'] => str_replace( '%s', '{{VALUE}}', $row['css'] ) ),
            ) );
        }
        $this->end_controls_section();
    }
}
