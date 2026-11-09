<?php
/**
 * Email: the link that opens a Market Report.
 *
 * Sent to a visitor right after they ask for a report. Override by copying this
 * file to yourtheme/mlsimport/emails/market-report-confirm.php.
 *
 * Variables:
 *   $lead        array  The report lead (name, email, ...).
 *   $area_label  string The report's area, ready to read.
 *   $confirm_url string The tokenized confirm link.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Button colour follows the site's Main Color setting, with a neutral fallback.
$mli_brand = sanitize_hex_color( (string) mlsimport_standalone_option( 'brand_color', '' ) );
$mli_brand = $mli_brand ? $mli_brand : '#2563eb';
?>
<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2937;max-width:600px;margin:0 auto;padding:24px;">
	<p>
		<?php
		/* translators: %s: visitor name. */
		echo esc_html( sprintf( __( 'Hi %s,', 'mlsimport' ), $lead['name'] ) );
		?>
	</p>
	<p>
		<?php
		/* translators: %s: report area. */
		echo esc_html( sprintf( __( 'Please confirm your email to open the %s market report.', 'mlsimport' ), $area_label ) );
		?>
	</p>
	<p style="margin:24px 0;">
		<a href="<?php echo esc_url( $confirm_url ); ?>" style="background:<?php echo esc_attr( $mli_brand ); ?>;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"><?php esc_html_e( 'Confirm and open the report', 'mlsimport' ); ?></a>
	</p>
	<p style="font-size:13px;color:#6b7280;"><?php esc_html_e( 'If you did not ask for this, ignore this email.', 'mlsimport' ); ?></p>
</div>
