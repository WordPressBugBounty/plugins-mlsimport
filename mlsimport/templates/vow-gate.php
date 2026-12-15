<?php
/**
 * VOW gate page: shown instead of a listing a visitor may not see yet.
 *
 * Theme-overridable: copy to your theme's mlsimport/vow-gate.php to change the
 * markup. Receives $mli_vow, the view model from Mlsimport_Vow_Gate_Page::view():
 * logged_in, title, message, login_url, register_url ('' when the site does not
 * allow registration), terms (HTML), accept_url, action, listing_id, live_key, nonce.
 *
 * Prints no listing data on purpose.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

mlsimport_get_header();
?>
<main class="mlsimport-vow-gate">
	<div class="mlsimport-vow-gate__box">
		<h1 class="mlsimport-vow-gate__title"><?php echo esc_html( $mli_vow['title'] ); ?></h1>
		<p class="mlsimport-vow-gate__message"><?php echo esc_html( $mli_vow['message'] ); ?></p>

		<?php if ( ! $mli_vow['logged_in'] ) : ?>
			<?php // Not logged in: Log in (returns to the listing) and Register. ?>
			<p class="mlsimport-vow-gate__actions">
				<a class="mlsimport-vow-gate__btn mlsimport-vow-gate__login" href="<?php echo esc_url( $mli_vow['login_url'] ); ?>"><?php esc_html_e( 'Log in', 'mlsimport' ); ?></a>
				<?php if ( '' !== $mli_vow['register_url'] ) : ?>
					<a class="mlsimport-vow-gate__btn mlsimport-vow-gate__btn--secondary mlsimport-vow-gate__register" href="<?php echo esc_url( $mli_vow['register_url'] ); ?>"><?php esc_html_e( 'Register', 'mlsimport' ); ?></a>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<?php // Logged in, terms not accepted yet: the terms and an Accept button. ?>
			<div class="mlsimport-vow-gate__terms"><?php echo wp_kses_post( wpautop( $mli_vow['terms'] ) ); ?></div>
			<form class="mlsimport-vow-gate__accept" method="post" action="<?php echo esc_url( $mli_vow['accept_url'] ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $mli_vow['action'] ); ?>">
				<input type="hidden" name="listing" value="<?php echo esc_attr( (string) $mli_vow['listing_id'] ); ?>">
				<input type="hidden" name="key" value="<?php echo esc_attr( (string) $mli_vow['live_key'] ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $mli_vow['nonce'] ); ?>">
				<button type="submit" class="mlsimport-vow-gate__btn"><?php esc_html_e( 'I accept the Terms of Use', 'mlsimport' ); ?></button>
			</form>
		<?php endif; ?>
	</div>
</main>
<?php
mlsimport_get_footer();
