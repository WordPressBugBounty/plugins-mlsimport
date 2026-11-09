<?php
/**
 * Tells administrators on an unsupported PHP version to update it (#395).
 *
 * WordPress refuses a new install, activation or update of a plugin whose
 * "Requires PHP" is above the server's version. A site can still end up running
 * the plugin on older PHP, for example when the host moves it to an older version.
 * This notice gives that site's administrator the fix without a support ticket.
 *
 * This file loads on every supported and unsupported PHP version, so it must only
 * use syntax PHP 7.4 can parse.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build the notice for one PHP version on one admin screen.
 *
 * Step by step:
 *   1. Return nothing when the PHP version meets the requirement.
 *   2. Return nothing outside MLSImport's own screens. All of their screen ids
 *      contain "mlsimport": settings pages, Import Tasks and standalone listings.
 *   3. Return the error notice with the sentence and the version the site runs.
 *
 * @param string $php_version PHP version the site runs.
 * @param string $screen_id   Id of the current admin screen.
 * @return string Notice HTML, or '' when no notice is needed.
 */
function mlsimport_php_requirement_notice_html( $php_version, $screen_id ) {
	// Step 1: a supported version needs no notice.
	if ( version_compare( $php_version, MLSIMPORT_REQUIRED_PHP, '>=' ) ) {
		return '';
	}

	// Step 2: MLSImport screens only.
	if ( false === strpos( $screen_id, 'mlsimport' ) ) {
		return '';
	}

	// Step 3: the sentence the wizard also shows, plus this site's version.
	$message = sprintf(
		/* translators: %s: required PHP version number. */
		__( 'MLSImport requires PHP %s or higher. Please ask your hosting company to update PHP.', 'mlsimport' ),
		MLSIMPORT_REQUIRED_PHP
	);
	$current = sprintf(
		/* translators: %s: PHP version number the site runs. */
		__( 'This site runs PHP %s.', 'mlsimport' ),
		$php_version
	);

	return '<div class="notice notice-error"><p>' . esc_html( $message . ' ' . $current ) . '</p></div>';
}

/**
 * Print the notice for administrators, on the admin_notices hook.
 *
 * Step by step:
 *   1. Stop for users who cannot manage the site, or when no screen is set.
 *   2. Print what mlsimport_php_requirement_notice_html() builds for this request.
 *
 * @return void
 */
function mlsimport_php_requirement_notice() {
	// Step 1: only an administrator can act on this.
	$screen = get_current_screen();
	if ( ! current_user_can( 'manage_options' ) || ! $screen ) {
		return;
	}

	// Step 2: the builder escapes the text it returns.
	echo mlsimport_php_requirement_notice_html( PHP_VERSION, $screen->id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the builder.
}
add_action( 'admin_notices', 'mlsimport_php_requirement_notice' );
