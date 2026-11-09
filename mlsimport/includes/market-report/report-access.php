<?php
/**
 * Market Report access: the emailed link and the browser's 30-day cookie (#397).
 *
 * The link confirms the lead, then gives that browser a signed cookie. The report
 * route calls has_access() on each request. Access always depends on the lead, so
 * deleting a lead in wp-admin ends it, and the cookie opens every report on the site.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the emailed link and checks the cookie it sets.
 */
class Mlsimport_Report_Access {

	const COOKIE = 'mlsimport_report_access';
	const DAYS   = 30;

	/**
	 * Handle the emailed link on template_redirect.
	 *
	 * Step by step:
	 *   1. Leave every other request alone.
	 *   2. Show a plain message for a dead link.
	 *   3. Give this browser access and open the report page. The token never
	 *      reaches the report page's address.
	 *
	 * @return void
	 */
	public static function handle_link(): void {
		// Step 1: only our link. The emailed token is the credential, not a nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'confirm' !== ( $_GET['mlsimport_report'] ?? '' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = is_string( $_GET['token'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$lead  = Mlsimport_Report_Lead::confirm( $token );

		// Step 2: a dead link, for example after the owner deleted the lead.
		if ( ! $lead ) {
			wp_die( esc_html__( 'This link is not valid any more.', 'mlsimport' ), '', array( 'response' => 404 ) );
		}

		// Step 3: the cookie, then the report.
		$expires = time() + self::DAYS * DAY_IN_SECONDS;
		setcookie(
			self::COOKIE,
			self::cookie_value( $lead['id'], $expires ),
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH,
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		nocache_headers();
		wp_safe_redirect( '' !== $lead['page_url'] ? $lead['page_url'] : home_url( '/' ) );
		exit;
	}

	/**
	 * Whether this request's browser holds access from a confirmed lead.
	 *
	 * Step by step:
	 *   1. The cookie must have three parts and match its signature exactly.
	 *   2. Its date must not have passed.
	 *   3. Its lead must still exist and be confirmed.
	 *
	 * @return bool
	 */
	public static function has_access(): bool {
		// Step 1: the signature.
		$parts = explode( '.', (string) ( $_COOKIE[ self::COOKIE ] ?? '' ) );
		if ( 3 !== count( $parts ) || ! hash_equals( self::cookie_value( (int) $parts[0], (int) $parts[1] ), implode( '.', $parts ) ) ) {
			return false;
		}

		// Step 2: the date.
		if ( (int) $parts[1] < time() ) {
			return false;
		}

		// Step 3: the lead.
		$lead = Mlsimport_Report_Lead::get( (int) $parts[0] );
		return $lead && 'confirmed' === $lead['status'];
	}

	/**
	 * The signed cookie value: lead id, expiry and their signature.
	 *
	 * @param int $id      Lead post ID.
	 * @param int $expires Unix time the access ends.
	 * @return string
	 */
	public static function cookie_value( int $id, int $expires ): string {
		$payload = $id . '.' . $expires;
		return $payload . '.' . hash_hmac( 'sha256', 'report-access:' . $payload, wp_salt( 'auth' ) );
	}
}

add_action( 'template_redirect', array( 'Mlsimport_Report_Access', 'handle_link' ) );
