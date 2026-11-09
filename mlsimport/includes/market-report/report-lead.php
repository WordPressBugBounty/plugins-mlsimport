<?php
/**
 * Market Report leads: the visitors who opened a report with an email link (#397).
 *
 * A logged-out visitor gives a name, an email and consent. This file stores them
 * as a pending lead and asks for the confirm mail. The link marks the lead confirmed
 * and tells the site owner once. The link and cookie live in report-access.php, the
 * mails in report-lead-mail.php.
 *
 * It works in every supported theme mode, so it does not depend on Saved Search,
 * which is standalone only. It reuses the Saved Search mailer and the site's lead
 * recipient.
 *
 * Extension points: mlsimport_property_lead_validation (reject a request) and
 * mlsimport_property_lead_submitted (fires when a visitor confirms, with
 * lead_type market_report).
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores report leads and moves them from pending to confirmed.
 */
class Mlsimport_Report_Lead {

	const POST_TYPE = 'mlsimport_rep_lead'; // WordPress caps post type names at 20 characters.

	/**
	 * Register the list-only post type under the MLS Import menu.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Report Leads', 'mlsimport' ),
					'singular_name' => __( 'Report Lead', 'mlsimport' ),
					'not_found'     => __( 'No report leads yet.', 'mlsimport' ),
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => 'mlsimport_plugin_options',
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Store a visitor's request and mail the confirm link.
	 *
	 * Step by step:
	 *   1. A filled honeypot is a bot: answer success, store nothing.
	 *   2. Require a name, a valid email and consent.
	 *   3. Let extensions reject the request (reCAPTCHA, blocklists).
	 *   4. Reuse this visitor's lead for this report, or store a new pending one.
	 *   5. Mail the link. A failed mail keeps the lead so the visitor can try again.
	 *
	 * @param array $input Raw request fields.
	 * @param array $args  Verified block settings: area and page_url are read.
	 * @return array{ok:bool,status:int,message:string}
	 */
	public static function request( array $input, array $args ): array {
		$check_email = __( 'Check your email for the link that opens this report.', 'mlsimport' );

		// Step 1: the honeypot.
		if ( ! empty( $input['mlsimport_hp'] ) ) {
			return self::answer( true, 200, $check_email );
		}

		// Step 2: the fields. The browser's `required` is only a courtesy.
		$name  = is_scalar( $input['mlsimport_name'] ?? null ) ? substr( sanitize_text_field( (string) $input['mlsimport_name'] ), 0, 200 ) : '';
		$email = is_scalar( $input['mlsimport_email'] ?? null ) ? sanitize_email( (string) $input['mlsimport_email'] ) : '';
		if ( '' === $name || ! is_email( $email ) ) {
			return self::answer( false, 400, __( 'Please provide your name and a valid email.', 'mlsimport' ) );
		}
		if ( empty( $input['mlsimport_consent'] ) ) {
			return self::answer( false, 400, __( 'Please accept the privacy policy to get the report.', 'mlsimport' ) );
		}

		// Step 3: the same extension point every other lead form uses.
		/** This filter is documented in includes/standalone/class-mlsimport-property-lead.php */
		$errors = (array) apply_filters( 'mlsimport_property_lead_validation', array(), $input, 0 );
		if ( ! empty( $errors ) ) {
			return self::answer( false, 400, (string) reset( $errors ) );
		}

		// Step 4: one lead per visitor and report.
		$page_url = esc_url_raw( (string) ( $args['page_url'] ?? '' ) );
		$lead     = self::find( $email, $page_url );
		$id       = $lead ? $lead['id'] : self::insert( $name, $email, (string) ( $args['area_name'] ?? $args['area'] ?? '' ), $page_url );
		if ( ! $id ) {
			return self::answer( false, 500, __( 'Sorry, the email could not be sent. Please try again.', 'mlsimport' ) );
		}

		// Step 5: the mail.
		if ( ! Mlsimport_Report_Lead_Mail::send_confirmation( self::get( $id ) ) ) {
			return self::answer( false, 500, __( 'Sorry, the email could not be sent. Please try again.', 'mlsimport' ) );
		}
		return self::answer( true, 200, $check_email );
	}

	/**
	 * Confirm a lead from its emailed link. Only the first click notifies anyone.
	 *
	 * Step by step:
	 *   1. Find the lead. An unknown token changes nothing.
	 *   2. A confirmed lead is returned as it is, so the link keeps working.
	 *   3. Mark a pending lead confirmed, fire the lead hook and tell the owner.
	 *
	 * @param string $token Token from the link.
	 * @return array|null The confirmed lead, or null for an unknown token.
	 */
	public static function confirm( string $token ) {
		// Step 1: the lead.
		$lead = self::get( self::id_for_token( $token ) );
		if ( ! $lead ) {
			return null;
		}

		// Step 2: a second click.
		if ( 'confirmed' === $lead['status'] ) {
			return $lead;
		}

		// Step 3: the first click.
		update_post_meta( $lead['id'], 'mlsimport_rl_status', 'confirmed' );
		$lead['status'] = 'confirmed';
		/** This action is documented in includes/standalone/class-mlsimport-property-lead.php */
		do_action(
			'mlsimport_property_lead_submitted',
			array(
				'name'      => $lead['name'],
				'email'     => $lead['email'],
				'area'      => $lead['area'],
				'page_url'  => $lead['page_url'],
				'lead_type' => 'market_report',
			),
			0
		);
		Mlsimport_Report_Lead_Mail::send_owner_notice( $lead );
		return $lead;
	}

	/**
	 * Read one lead as a plain array.
	 *
	 * @param int $id Lead post ID.
	 * @return array{id:int,name:string,email:string,area:string,page_url:string,status:string,token:string,created:string}|null
	 */
	public static function get( int $id ) {
		if ( ! $id || self::POST_TYPE !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
			return null;
		}
		return array(
			'id'       => $id,
			'name'     => (string) get_post_meta( $id, 'mlsimport_rl_name', true ),
			'email'    => (string) get_post_meta( $id, 'mlsimport_rl_email', true ),
			'area'     => (string) get_post_meta( $id, 'mlsimport_rl_area', true ),
			'page_url' => (string) get_post_meta( $id, 'mlsimport_rl_page_url', true ),
			'status'   => (string) get_post_meta( $id, 'mlsimport_rl_status', true ),
			'token'    => (string) get_post_meta( $id, 'mlsimport_rl_token', true ),
			'created'  => (string) get_post_field( 'post_date', $id ),
		);
	}

	/**
	 * Find a visitor's lead for one report page.
	 *
	 * @param string $email    Visitor email.
	 * @param string $page_url Report page address.
	 * @return array|null
	 */
	public static function find( string $email, string $page_url ) {
		foreach ( self::ids_for_email( $email ) as $id ) {
			$lead = self::get( $id );
			if ( $lead && $lead['page_url'] === $page_url ) {
				return $lead;
			}
		}
		return null;
	}

	/**
	 * Every lead id stored for one email, for the lookup and the privacy tools.
	 *
	 * @param string $email Visitor email.
	 * @return int[]
	 */
	public static function ids_for_email( string $email ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => 'mlsimport_rl_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			)
		);
	}

	/**
	 * Store a new pending lead.
	 *
	 * @param string $name     Visitor name.
	 * @param string $email    Visitor email.
	 * @param string $area     Report area, as the block saved it.
	 * @param string $page_url Report page address.
	 * @return int Post ID, or 0 when it could not be stored.
	 */
	private static function insert( string $name, string $email, string $area, string $page_url ): int {
		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $name . ' <' . $email . '>',
			)
		);
		if ( ! $id || is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, 'mlsimport_rl_name', wp_slash( $name ) );
		update_post_meta( $id, 'mlsimport_rl_email', $email );
		update_post_meta( $id, 'mlsimport_rl_area', wp_slash( sanitize_text_field( $area ) ) );
		update_post_meta( $id, 'mlsimport_rl_page_url', $page_url );
		update_post_meta( $id, 'mlsimport_rl_status', 'pending' );
		update_post_meta( $id, 'mlsimport_rl_token', wp_generate_password( 32, false ) );
		return (int) $id;
	}

	/**
	 * Find the lead a link token belongs to.
	 *
	 * @param string $token Token from an emailed link.
	 * @return int Post ID, or 0 when the token matches nothing.
	 */
	private static function id_for_token( string $token ): int {
		// Tokens are 32 alphanumerics; refuse anything else before touching the DB.
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => 'mlsimport_rl_token', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Shape the answer request() returns.
	 *
	 * @param bool   $ok      Whether the request succeeded.
	 * @param int    $status  HTTP status for the route.
	 * @param string $message Visitor-facing message.
	 * @return array{ok:bool,status:int,message:string}
	 */
	private static function answer( bool $ok, int $status, string $message ): array {
		return array(
			'ok'      => $ok,
			'status'  => $status,
			'message' => $message,
		);
	}
}

add_action( 'init', array( 'Mlsimport_Report_Lead', 'register' ) );
