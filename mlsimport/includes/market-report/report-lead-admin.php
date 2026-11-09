<?php
/**
 * Report Leads in wp-admin: the owner's list and the privacy tools (#397).
 *
 *   - A list under the MLS Import menu with name, email, report, status and date.
 *     Its only row action is Delete, which also ends that visitor's report access.
 *   - WordPress privacy tools (Tools -> Export / Erase Personal Data), keyed by email.
 *
 * Extension point: mlsimport_report_lead_admin_columns.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The wp-admin list screen and the privacy exporter and eraser.
 */
class Mlsimport_Report_Lead_Admin {

	/**
	 * Hook the list screen and the privacy registries.
	 *
	 * @return void
	 */
	public static function register(): void {
		$type = Mlsimport_Report_Lead::POST_TYPE;
		add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( "bulk_actions-edit-{$type}", '__return_empty_array' );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Give the list the plugin's admin colours. mlsimport-admin.css matches any body
	 * class containing "_page_mlsimport", which a post type list does not get.
	 *
	 * @param string $classes Space-separated admin body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || Mlsimport_Report_Lead::POST_TYPE !== $screen->post_type ) {
			return $classes;
		}
		return $classes . ' mlsimport_page_mlsimport_report_leads';
	}

	/**
	 * The list's columns. The core Title column is dropped: a lead has nothing to edit.
	 *
	 * @return array<string,string>
	 */
	public static function columns(): array {
		$columns = array(
			'rl_name'    => __( 'Name', 'mlsimport' ),
			'rl_email'   => __( 'Email', 'mlsimport' ),
			'rl_report'  => __( 'Report', 'mlsimport' ),
			'rl_status'  => __( 'Status', 'mlsimport' ),
			'rl_created' => __( 'Created', 'mlsimport' ),
		);
		/** Filter the Report Leads list columns. @since 7.2.7 */
		return (array) apply_filters( 'mlsimport_report_lead_admin_columns', $columns );
	}

	/**
	 * Print one cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Lead post ID.
	 * @return void
	 */
	public static function column( $column, $post_id ): void {
		$lead = Mlsimport_Report_Lead::get( (int) $post_id );
		if ( null === $lead ) {
			return;
		}
		switch ( $column ) {
			case 'rl_name':
				echo '<strong>' . esc_html( $lead['name'] ) . '</strong>';
				break;
			case 'rl_email':
				echo '<a href="' . esc_url( 'mailto:' . $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>';
				break;
			case 'rl_report':
				echo '<a href="' . esc_url( $lead['page_url'] ) . '" target="_blank" rel="noopener">' . esc_html( mlsimport_report_area_label( $lead['area'] ) ) . '</a>';
				break;
			case 'rl_status':
				echo esc_html( 'confirmed' === $lead['status'] ? __( 'Confirmed', 'mlsimport' ) : __( 'Pending confirmation', 'mlsimport' ) );
				break;
			case 'rl_created':
				echo esc_html( mysql2date( get_option( 'date_format' ), $lead['created'] ) );
				break;
		}
	}

	/**
	 * Row actions: Delete only, permanently. A trashed lead would keep personal data
	 * for 30 days for no benefit.
	 *
	 * @param array   $actions Core row actions.
	 * @param WP_Post $post    Row post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( Mlsimport_Report_Lead::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		return array(
			'delete' => '<a class="submitdelete" href="' . esc_url( (string) get_delete_post_link( $post->ID, '', true ) ) . '">' . esc_html__( 'Delete', 'mlsimport' ) . '</a>',
		);
	}

	/**
	 * Register the personal-data exporter with WordPress.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['mlsimport-report-lead'] = array(
			'exporter_friendly_name' => __( 'MLSImport market report leads', 'mlsimport' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal-data eraser with WordPress.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['mlsimport-report-lead'] = array(
			'eraser_friendly_name' => __( 'MLSImport market report leads', 'mlsimport' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export every lead for one email. The token is a credential, so it stays out.
	 *
	 * @param string $email Email address being exported.
	 * @return array{data:array,done:bool}
	 */
	public static function export( $email ): array {
		$data = array();
		foreach ( Mlsimport_Report_Lead::ids_for_email( (string) $email ) as $id ) {
			$lead = Mlsimport_Report_Lead::get( $id );
			if ( ! $lead ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'mlsimport-report-leads',
				'group_label' => __( 'Market report leads', 'mlsimport' ),
				'item_id'     => 'mlsimport-report-lead-' . $id,
				'data'        => array(
					array( 'name' => __( 'Name', 'mlsimport' ), 'value' => $lead['name'] ),
					array( 'name' => __( 'Email', 'mlsimport' ), 'value' => $lead['email'] ),
					array( 'name' => __( 'Report', 'mlsimport' ), 'value' => mlsimport_report_area_label( $lead['area'] ) ),
					array( 'name' => __( 'Status', 'mlsimport' ), 'value' => $lead['status'] ),
					array( 'name' => __( 'Created', 'mlsimport' ), 'value' => $lead['created'] ),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Permanently delete every lead for one email.
	 *
	 * @param string $email Email address being erased.
	 * @return array{items_removed:int,items_retained:bool,messages:array,done:bool}
	 */
	public static function erase( $email ): array {
		$removed = 0;
		foreach ( Mlsimport_Report_Lead::ids_for_email( (string) $email ) as $id ) {
			if ( wp_delete_post( $id, true ) ) {
				++$removed;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}

add_action( 'init', array( 'Mlsimport_Report_Lead_Admin', 'register' ) );
