<?php
/**
 * VOW gate page: what a visitor who may not see a listing gets instead of it.
 *
 * A hidden listing's own URL (and its print view) redirects to a neutral gate
 * page on the home URL (?mlsimport_vow=gate&listing=ID). The gate page carries no
 * listing data at all, so nothing leaks through the page head either (SEO
 * plugins print the post's title, description and photo there on the listing's
 * own URL).
 *
 * The gate page shows, step by step:
 * - not logged in: "Log in" (back to the listing after login) and "Register"
 *   when the site allows registration;
 * - logged in, terms not accepted: the Terms of Use and an "Accept" button,
 *   posted to admin-post.php (nonce'd), which records the acceptance and goes
 *   back to the listing;
 * - allowed: straight back to the listing.
 *
 * The rule itself lives in Mlsimport_Vow_Gate. Template: templates/vow-gate.php
 * (theme-overridable like every standalone template).
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redirect, gate page and terms acceptance for the VOW gate.
 */
class Mlsimport_Vow_Gate_Page {

	/** Query arg that marks the gate page. */
	const QUERY_ARG = 'mlsimport_vow';

	/** admin-post action of the Accept form. */
	const ACCEPT_ACTION = 'mlsimport_vow_accept';

	/**
	 * Hook the redirect, the gate page and the Accept handler. Called on init.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Early, before the print view and the single template are chosen.
		add_action( 'template_redirect', array( __CLASS__, 'guard_single' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_gate' ), 1 );
		add_action( 'admin_post_' . self::ACCEPT_ACTION, array( __CLASS__, 'handle_accept' ) );
		// WordPress registration (wp-login.php?action=register): the terms + a tick.
		add_action( 'register_form', array( __CLASS__, 'register_form_terms' ) );
		add_filter( 'registration_errors', array( __CLASS__, 'registration_errors' ) );
		add_action( 'user_register', array( __CLASS__, 'record_registration_terms' ) );
	}

	/** Name of the registration form's terms checkbox. */
	const TERMS_FIELD = 'mlsimport_vow_terms';

	/**
	 * Whether registration must ask for the terms: only while the gate hides
	 * something from visitors (gate on, at least one status ticked).
	 *
	 * @return bool
	 */
	private static function asks_terms(): bool {
		return ! empty( Mlsimport_Vow_Gate::restricted_statuses() );
	}

	/**
	 * Print the Terms of Use and the required checkbox on the registration form.
	 *
	 * @return void
	 */
	public static function register_form_terms(): void {
		if ( ! self::asks_terms() ) {
			return;
		}
		$terms = (string) mlsimport_standalone_option( 'vow_terms', '' );
		echo '<div class="mlsimport-vow-register">';
		if ( '' !== $terms ) {
			echo '<div class="mlsimport-vow-register__terms" style="max-height:12em;overflow:auto;margin-bottom:8px">' . wp_kses_post( wpautop( $terms ) ) . '</div>';
		}
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::TERMS_FIELD ) . '" value="1"> '
			. esc_html__( 'I accept the Terms of Use', 'mlsimport' ) . '</label></p></div>';
	}

	/**
	 * Refuse a registration whose terms checkbox is not ticked.
	 *
	 * @param WP_Error $errors Registration errors so far.
	 * @return WP_Error
	 */
	public static function registration_errors( $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's registration form has no nonce; this only adds an error.
		if ( self::asks_terms() && empty( $_POST[ self::TERMS_FIELD ] ) ) {
			$errors->add( self::TERMS_FIELD, __( '<strong>Error:</strong> Please accept the Terms of Use.', 'mlsimport' ) );
		}
		return $errors;
	}

	/**
	 * Record the acceptance for a user who registered with the box ticked.
	 *
	 * @param int $user_id New user.
	 * @return void
	 */
	public static function record_registration_terms( $user_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see registration_errors().
		if ( self::asks_terms() && ! empty( $_POST[ self::TERMS_FIELD ] ) ) {
			Mlsimport_Vow_Gate::accept_terms( (int) $user_id );
		}
	}

	/**
	 * The gate page URL for one listing: a stored listing by post ID, or a
	 * live-mode listing by ListingKey.
	 *
	 * @param int    $listing_id Listing post ID (0 for a live listing).
	 * @param string $live_key   Live listing's ListingKey ('' for a stored one).
	 * @return string
	 */
	public static function gate_url( int $listing_id, string $live_key = '' ): string {
		$args = array( self::QUERY_ARG => 'gate', 'listing' => $listing_id );
		if ( '' !== $live_key ) {
			$args['key'] = rawurlencode( $live_key );
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Send a visitor who may not see this listing to the gate page.
	 *
	 * Runs for the single listing page and its print view (same URL plus
	 * ?mlsimport_print). No-cache headers keep a page cache from serving the
	 * redirect to someone who later logs in.
	 *
	 * @return void
	 */
	public static function guard_single(): void {
		if ( ! is_singular( 'mlsimport_property' ) ) {
			return;
		}
		$listing_id = (int) get_queried_object_id();
		if ( ! Mlsimport_Vow_Gate::hides_post( $listing_id ) ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( self::gate_url( $listing_id ), 302 );
		exit;
	}

	/**
	 * Render the gate page when its query arg is present.
	 *
	 * Step by step:
	 * 1. Not the gate page: nothing to do.
	 * 2. Nothing hidden from this visitor: back to the listing.
	 * 3. Otherwise print the gate template (no-cache, noindex) and stop.
	 *
	 * @return void
	 */
	public static function maybe_render_gate(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page selector.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page selector.
		$listing_id = isset( $_GET['listing'] ) ? absint( $_GET['listing'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page selector.
		$live_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		// Step 2: this visitor sees everything (gate off, or allowed).
		if ( empty( Mlsimport_Vow_Gate::hidden_for() ) ) {
			wp_safe_redirect( self::listing_url( $listing_id, $live_key ) );
			exit;
		}

		// Step 3: the gate template.
		nocache_headers();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		status_header( 200 );
		$mli_vow = self::view( $listing_id, $live_key );
		include Mlsimport_Standalone_Template::locate( 'vow-gate.php' );
		exit;
	}

	/**
	 * The gate page stylesheet, with the "Main Color" setting as --mli-accent.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		wp_enqueue_style( 'mlsimport-vow-gate', MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-vow-gate.css', array(), MLSIMPORT_VERSION );
		if ( function_exists( 'mlsimport_standalone_attach_brand_color' ) ) {
			mlsimport_standalone_attach_brand_color( 'mlsimport-vow-gate' );
		}
	}

	/**
	 * Everything the gate template prints, as one view model.
	 *
	 * @param int    $listing_id Listing post ID (0 for a live listing).
	 * @param string $live_key   Live listing's ListingKey ('' for a stored one).
	 * @return array<string,mixed>
	 */
	public static function view( int $listing_id, string $live_key = '' ): array {
		$back      = self::listing_url( $listing_id, $live_key );
		$logged_in = is_user_logged_in();
		$view      = array(
			'logged_in'    => $logged_in,
			'title'        => __( 'This listing is available to registered visitors', 'mlsimport' ),
			'message'      => $logged_in
				? __( 'Please read and accept the Terms of Use to see this listing.', 'mlsimport' )
				: __( 'Log in or create a free account to see this listing.', 'mlsimport' ),
			'login_url'    => wp_login_url( $back ),
			'register_url' => get_option( 'users_can_register' ) ? wp_registration_url() : '',
			'terms'        => (string) mlsimport_standalone_option( 'vow_terms', '' ),
			'accept_url'   => admin_url( 'admin-post.php' ),
			'action'       => self::ACCEPT_ACTION,
			'listing_id'   => $listing_id,
			'live_key'     => $live_key,
			'nonce'        => wp_create_nonce( self::ACCEPT_ACTION ),
		);
		/** Filter the VOW gate page view model. @since 7.3 */
		return (array) apply_filters( 'mlsimport_vow_gate_view', $view, $listing_id );
	}

	/**
	 * Record the logged-in visitor's acceptance and return to the listing.
	 *
	 * @return void
	 */
	public static function handle_accept(): void {
		check_admin_referer( self::ACCEPT_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$listing_id = isset( $_POST['listing'] ) ? absint( $_POST['listing'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$live_key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		Mlsimport_Vow_Gate::accept_terms( get_current_user_id() );
		wp_safe_redirect( self::listing_url( $listing_id, $live_key ) );
		exit;
	}

	/**
	 * The gate page's browser title: never the listing's.
	 *
	 * @return string
	 */
	public static function document_title(): string {
		return __( 'Registered visitors only', 'mlsimport' );
	}

	/**
	 * Where the visitor goes back to: the live listing page, a published
	 * listing's URL, else the home page.
	 *
	 * @param int    $listing_id Listing post ID.
	 * @param string $live_key   Live listing's ListingKey ('' for a stored one).
	 * @return string
	 */
	private static function listing_url( int $listing_id, string $live_key = '' ): string {
		if ( '' !== $live_key && function_exists( 'mlsimport_live_url' ) ) {
			return mlsimport_live_url( $live_key );
		}
		if ( $listing_id > 0 && 'mlsimport_property' === get_post_type( $listing_id ) && 'publish' === get_post_status( $listing_id ) ) {
			return (string) get_permalink( $listing_id );
		}
		return home_url( '/' );
	}
}
