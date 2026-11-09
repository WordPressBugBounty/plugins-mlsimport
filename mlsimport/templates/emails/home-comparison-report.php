<?php
/**
 * Email: the Home Comparison report sent to the homeowner (and appended to the
 * agent's copy).
 *
 * Table-based HTML with inline styles only (mail clients strip <style> and
 * ignore flex/grid), laid out like the Saved Search alert. Override by copying
 * this file to yourtheme/mlsimport/emails/home-comparison-report.php.
 *
 * Layout, top to bottom: logo or company name -> greeting -> what was compared
 * -> how the report was built -> sold cards -> active cards (or a "no matches" /
 * failure line) -> footer (company details, MLS logo, email disclaimer, why the
 * email was sent, and the OpenStreetMap attribution when the address was looked up).
 *
 * Variables:
 *   $name     string  The homeowner's name.
 *   $compared string  "Address · N bedrooms · N sq ft".
 *   $method   string  How the homes were chosen.
 *   $sections array   Section label => cards; each card has price, address,
 *                     specs, sold, office, photo, link (mlsimport_home_comparison_card()).
 *   $error    string  A failure message shown instead of listings, or ''.
 *   $address_lookup bool  Whether OpenStreetMap located this home, so it must be credited.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Branding, exactly as the alert: logo, else company name, else site name.
$mli_company = (string) mlsimport_standalone_option( 'company_name', '' );
$mli_company = '' !== $mli_company ? $mli_company : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
$mli_phone   = (string) mlsimport_standalone_option( 'company_phone', '' );
$mli_logo_id = (int) get_theme_mod( 'custom_logo' );
$mli_logo    = $mli_logo_id ? (string) wp_get_attachment_image_url( $mli_logo_id, 'medium' ) : '';
$mli_mls     = mlsimport_standalone_mls_logo_url();
?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 0;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;">

	<tr><td style="padding:24px 24px 8px;">
		<?php if ( '' !== $mli_logo ) : ?>
			<img src="<?php echo esc_url( $mli_logo ); ?>" alt="<?php echo esc_attr( $mli_company ); ?>" style="max-height:48px;max-width:240px;border:0;">
		<?php else : ?>
			<span style="font-size:20px;font-weight:bold;"><?php echo esc_html( $mli_company ); ?></span>
		<?php endif; ?>
	</td></tr>

	<tr><td style="padding:8px 24px;font-size:16px;line-height:1.5;">
		<?php
		/* translators: %s: homeowner name. */
		echo esc_html( sprintf( __( 'Hi %s, here is the comparison report for your home.', 'mlsimport' ), $name ) );
		?>
	</td></tr>

	<tr><td style="padding:0 24px 16px;font-size:13px;line-height:1.5;color:#6b7280;"><?php echo esc_html( $compared ); ?></td></tr>

	<?php if ( '' !== $error || ! $sections ) : ?>
		<tr><td style="padding:0 24px 24px;font-size:15px;line-height:1.5;">
			<?php echo esc_html( '' !== $error ? $error : __( 'No matching properties found. Your request has been sent to the agent for follow-up.', 'mlsimport' ) ); ?>
		</td></tr>
	<?php else : ?>
		<tr><td style="padding:0 24px 16px;font-size:13px;line-height:1.5;color:#6b7280;">
			<?php echo esc_html( $method ); ?>
		</td></tr>
		<?php foreach ( $sections as $mli_label => $mli_cards ) : ?>
			<tr><td style="padding:8px 24px 12px;font-size:18px;font-weight:bold;"><?php echo esc_html( $mli_label ); ?></td></tr>
			<?php foreach ( $mli_cards as $mli ) : ?>
				<tr><td style="padding:0 24px 16px;">
					<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:8px;">
						<?php
						// Photo: linked when the card has a listing page to open.
						if ( '' !== $mli['photo'] ) :
							$mli_img = '<img src="' . esc_url( $mli['photo'] ) . '" alt="' . esc_attr( $mli['address'] ) . '" width="550" style="width:100%;height:auto;display:block;border:0;border-radius:8px 8px 0 0;">';
							?>
							<tr><td><?php echo '' !== $mli['link'] ? '<a href="' . esc_url( $mli['link'] ) . '">' . $mli_img . '</a>' : $mli_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above. ?></td></tr>
						<?php endif; ?>
						<tr><td style="padding:12px 16px;">
							<div style="font-size:20px;font-weight:bold;"><?php echo esc_html( $mli['price'] ); ?></div>
							<div style="font-size:15px;padding:4px 0;">
								<?php if ( '' !== $mli['link'] ) : ?>
									<a href="<?php echo esc_url( $mli['link'] ); ?>" style="color:#1f2937;text-decoration:none;"><?php echo esc_html( $mli['address'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $mli['address'] ); ?>
								<?php endif; ?>
							</div>
							<div style="font-size:13px;color:#6b7280;"><?php echo esc_html( $mli['specs'] ); ?></div>
							<?php if ( '' !== $mli['sold'] ) : ?>
								<div style="font-size:13px;color:#6b7280;padding-top:4px;">
									<?php
									/* translators: %s: sold date, e.g. May 13, 2026. */
									echo esc_html( sprintf( __( 'Sold on %s', 'mlsimport' ), $mli['sold'] ) );
									?>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $mli['office'] ) : ?>
								<div style="font-size:12px;color:#9ca3af;padding-top:6px;">
									<?php
									/* translators: %s: listing office name. */
									echo esc_html( sprintf( __( 'Listing courtesy of %s', 'mlsimport' ), $mli['office'] ) );
									?>
								</div>
							<?php endif; ?>
						</td></tr>
					</table>
				</td></tr>
			<?php endforeach; ?>
		<?php endforeach; ?>
	<?php endif; ?>

	<tr><td style="padding:16px 24px 24px;border-top:1px solid #e5e7eb;font-size:12px;line-height:1.5;color:#6b7280;">
		<div><?php echo esc_html( trim( $mli_company . ( '' !== $mli_phone ? ' · ' . $mli_phone : '' ) ) ); ?></div>
		<?php if ( '' !== $mli_mls ) : ?>
			<div style="padding-top:8px;"><img src="<?php echo esc_url( $mli_mls ); ?>" alt="" style="max-height:32px;border:0;"></div>
		<?php endif; ?>
		<?php
		// The Saved Search tab's "Email disclaimer", reused: it is written for
		// emails that list many MLS listings, as this one does.
		$mli_disclaimer = strtr(
			(string) mlsimport_standalone_option( 'saved_search_email_disclaimer', '' ),
			array(
				'{year}'      => date_i18n( 'Y' ),
				'{site_name}' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);
		if ( '' !== trim( $mli_disclaimer ) ) {
			echo wp_kses_post( wpautop( $mli_disclaimer ) );
		}
		?>
		<div style="padding-top:8px;"><?php esc_html_e( 'You receive this email because you requested a home comparison report on our site.', 'mlsimport' ); ?></div>
		<?php if ( $address_lookup ) : ?>
			<div style="padding-top:8px;"><?php esc_html_e( 'Address lookup: ', 'mlsimport' ); ?><a href="https://www.openstreetmap.org/copyright" style="color:#6b7280;">© OpenStreetMap contributors</a></div>
		<?php endif; ?>
	</td></tr>

</table>
</td></tr>
</table>
