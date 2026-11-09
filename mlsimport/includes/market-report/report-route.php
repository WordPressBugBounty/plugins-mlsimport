<?php
/**
 * Report delivery, the visitor's request for a link, and signed block configuration.
 *
 * The browser sends only a configuration signed when WordPress rendered the
 * owner-configured block. This prevents visitors from turning the site's SaaS
 * credentials into an arbitrary MLS query service. Access (a logged-in user, or a
 * visitor who confirmed their email) and the signature are checked before the SaaS
 * client is called, and responses are never cached publicly. The existing SaaS
 * client retains token refresh responsibility.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/report-render.php';
require_once __DIR__ . '/report-lead.php';
require_once __DIR__ . '/report-lead-mail.php';
require_once __DIR__ . '/report-access.php';
require_once __DIR__ . '/report-lead-admin.php';

/** Sign the block's configuration; include no account or provider credentials. */
function mlsimport_market_report_sign( array $args ): string {
	$payload = base64_encode( wp_json_encode( $args ) );
	return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
}

/** Verify the exact configuration before decoding it. */
function mlsimport_market_report_verify( string $token ): ?array {
	if ( strlen( $token ) > 16000 ) {
		return null;
	}
	$parts = explode( '.', $token );
	if ( count( $parts ) !== 2 || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
		return null;
	}
	$args = json_decode( (string) base64_decode( $parts[0], true ), true );
	return is_array( $args ) ? $args : null;
}

/** Register the report route and the public route that asks for a link, in all theme modes. */
function mlsimport_market_report_register_route(): void {
	register_rest_route( 'mlsimport/v1', '/market-report', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() || Mlsimport_Report_Access::has_access() ? true : new WP_Error( 'report_access_required', __( 'Please confirm your email to view this report.', 'mlsimport' ), array( 'status' => 401 ) );
		},
		'callback' => 'mlsimport_market_report_request',
	) );
	register_rest_route( 'mlsimport/v1', '/market-report/access', array(
		'methods' => 'POST',
		'permission_callback' => '__return_true',
		'callback' => 'mlsimport_market_report_access_request',
	) );
}
add_action( 'rest_api_init', 'mlsimport_market_report_register_route' );

/** Fetch one build step and return state or rendered figures to an allowed visitor. */
function mlsimport_market_report_request( WP_REST_Request $request ) {
	$args = mlsimport_market_report_verify( (string) $request->get_param( 'config' ) );
	if ( ! $args ) {
		return new WP_Error( 'report_config_invalid', __( 'Please reload the report page.', 'mlsimport' ), array( 'status' => 400 ) );
	}
	$body = mlsimport_market_report_fetch( $args, (bool) $request->get_param( 'retry' ) );
	if ( 'ready' === $body['state'] ) {
		$body = array( 'state' => 'ready', 'html' => mlsimport_market_report_html( $body['report'], $args ) );
	}
	return new WP_REST_Response( $body, 200, array( 'Cache-Control' => 'private, no-store' ) );
}

/**
 * Handle a visitor's request for the link that opens a report.
 *
 * There is no nonce: this route acts for nobody signed in, and a nonce saved in a
 * cached page would expire and block real visitors. The signed configuration ties
 * the request to a real block, and the throttles bound how much mail it can send.
 *
 * Step by step:
 *   1. Refuse a configuration WordPress did not sign.
 *   2. Answer a filled honeypot as success, before it counts against anyone.
 *   3. Allow one link per email and five requests per address every ten minutes.
 *   4. Store the lead and mail the link. Only a sent mail starts the email's wait.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response|WP_Error
 */
function mlsimport_market_report_access_request( WP_REST_Request $request ) {
	// Step 1: the signature.
	$config = $request->get_param( 'config' );
	$args = is_string( $config ) ? mlsimport_market_report_verify( $config ) : null;
	if ( ! $args ) {
		return new WP_Error( 'report_config_invalid', __( 'Please reload the report page.', 'mlsimport' ), array( 'status' => 400 ) );
	}
	$input = $request->get_params();

	// Step 2: bots learn nothing.
	if ( ! empty( $input['mlsimport_hp'] ) ) {
		$result = Mlsimport_Report_Lead::request( $input, $args );
		return new WP_REST_Response( array( 'message' => $result['message'] ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	// Step 3: the throttles.
	$email = is_scalar( $input['mlsimport_email'] ?? null ) ? strtolower( trim( (string) $input['mlsimport_email'] ) ) : '';
	$email_key = 'mls_rpt_mail_' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
	$ip_key = 'mls_rpt_ip_' . hash_hmac( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), wp_salt( 'auth' ) );
	if ( (int) get_transient( $ip_key ) >= 5 || get_transient( $email_key ) ) {
		return new WP_Error( 'report_access_rate', __( 'Please check your email, or wait ten minutes before asking again.', 'mlsimport' ), array( 'status' => 429 ) );
	}
	set_transient( $ip_key, (int) get_transient( $ip_key ) + 1, 10 * MINUTE_IN_SECONDS );

	// Step 4: the lead and the mail.
	$result = Mlsimport_Report_Lead::request( $input, $args );
	if ( ! $result['ok'] ) {
		return new WP_Error( 'report_access_failed', $result['message'], array( 'status' => $result['status'] ) );
	}
	set_transient( $email_key, 1, 10 * MINUTE_IN_SECONDS );
	return new WP_REST_Response( array( 'message' => $result['message'] ), 200, array( 'Cache-Control' => 'no-store' ) );
}

/**
 * Fetch one monthly snapshot/build step for an already-authorized caller.
 * Website callers first verify the signed block; MCP requires an administrator.
 * Keep query encoding, token handling and state normalization identical for both.
 * Returns figures only when complete; preparing/failed never contain partial data.
 *
 * @param array $args Report scope: mls_id, area_type, area, property_types (comma-separated).
 * @param bool $retry Explicitly retry a failed build.
 * @return array State plus completed report or a user-facing message.
 */
function mlsimport_market_report_fetch( array $args, bool $retry = false ): array {
	$query = array_intersect_key( $args, array_flip( array( 'mls_id', 'area_type', 'area', 'property_types' ) ) );
	$query['property_types'] = wp_json_encode( array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $query['property_types'] ?? '' ) ) ) ) ) );
	if ( $retry ) {
		$query['retry'] = '1';
	}
	$result = ThemeImport::globalApiRequestSaas( 'market-report?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), array(), 'GET' );
	$body = array( 'state' => 'failed', 'message' => __( 'Report temporarily unavailable', 'mlsimport' ) );
	if ( is_array( $result ) && ! empty( $result['success'] ) ) {
		if ( 'preparing' === ( $result['state'] ?? '' ) ) {
			$body = array( 'state' => 'preparing', 'message' => __( 'Preparing your monthly report…', 'mlsimport' ) );
		} elseif ( 'ready' === ( $result['state'] ?? '' ) && is_array( $result['report'] ?? null ) ) {
			$body = array( 'state' => 'ready', 'report' => $result['report'] );
		}
	}
	return $body;
}
