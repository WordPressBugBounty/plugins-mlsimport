<?php
/**
 * Market Report lead mails: the confirm link and the owner's notice (#397).
 *
 * Both go through the Saved Search mailer, so the From name and Reply-To match the
 * site's other mails. The visitor's mail is the overridable template
 * templates/emails/market-report-confirm.php.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and sends the two Market Report lead mails.
 */
class Mlsimport_Report_Lead_Mail {

	/**
	 * Mail the confirm link to the visitor.
	 *
	 * Step by step:
	 *   1. Build the tokenized link on the home page.
	 *   2. Render the template.
	 *   3. Send it with the site's Reply-To.
	 *
	 * @param array $lead The lead (Mlsimport_Report_Lead::get()).
	 * @return bool Whether wp_mail accepted it.
	 */
	public static function send_confirmation( array $lead ): bool {
		// Step 1: the link.
		$url = add_query_arg(
			array(
				'mlsimport_report' => 'confirm',
				'token'            => $lead['token'],
			),
			home_url( '/' )
		);

		// Step 2: the body.
		$body = Mlsimport_Saved_Search_Mailer::render(
			'emails/market-report-confirm.php',
			array(
				'lead'        => $lead,
				'area_label'  => mlsimport_report_area_label( $lead['area'] ),
				'confirm_url' => $url,
			)
		);

		// Step 3: the send.
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Open your market report on %s', 'mlsimport' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$headers = array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), Mlsimport_Saved_Search_Mailer::reply_to() );
		return Mlsimport_Saved_Search_Mailer::send( $lead['email'], $subject, $body, $headers );
	}

	/**
	 * Tell the site owner a visitor confirmed. A reply goes to the visitor.
	 *
	 * @param array $lead The lead.
	 * @return void
	 */
	public static function send_owner_notice( array $lead ): void {
		/* translators: %s: visitor name. */
		$subject = sprintf( __( 'New market report lead: %s', 'mlsimport' ), $lead['name'] );
		$body    = '<p>' . esc_html__( 'A visitor confirmed their email and opened a market report.', 'mlsimport' ) . '</p>'
			. '<p>' . esc_html( __( 'Name:', 'mlsimport' ) . ' ' . $lead['name'] ) . '<br>'
			. esc_html( __( 'Email:', 'mlsimport' ) . ' ' . $lead['email'] ) . '<br>'
			. esc_html( __( 'Report:', 'mlsimport' ) . ' ' . mlsimport_report_area_label( $lead['area'] ) ) . '</p>';
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . $lead['name'] . ' <' . $lead['email'] . '>' );
		Mlsimport_Saved_Search_Mailer::send( Mlsimport_Property_Lead::recipient( 0 ), $subject, $body, $headers );
	}
}
