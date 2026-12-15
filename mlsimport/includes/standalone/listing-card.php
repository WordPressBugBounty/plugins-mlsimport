<?php
/**
 * Standalone (theme_id 990) listing-card view model + hook surface.
 *
 * Every property grid renders through Mlsimport_Standalone_Render::render_cards(),
 * which picks the card template (v1/v2/v3) via mlsimport_standalone_card_template().
 * Each card template builds its data once from this one helper, so the three
 * designs stay consistent and a new card design is a thin template, not a new data
 * pass. The card action slots below are the WooCommerce-style extension points
 * fired inside every card template.
 *
 * Card action slots (each fired with ( WP_Post $post, object|null $row )):
 *   action mlsimport_card_before      — just after <article> opens (ribbons)
 *   action mlsimport_card_badges      — inside the badge row over the photo, after the
 *                                       status badge. The plugin's own "Featured" flag
 *                                       hooks here (mlsimport_card_featured_flag(), 10).
 *   action mlsimport_card_after_media — direct child of <article>, after the media/link
 *                                       (favorite heart, gallery count); positioned over
 *                                       the photo via CSS, so it sits OUTSIDE the card's
 *                                       <a> link and fires on thumbnail-less cards too
 *   action mlsimport_card_body_start  — top of the card body
 *   action mlsimport_card_body_end    — bottom of the card body (CTA buttons)
 *   action mlsimport_card_after       — just before </article> closes
 * Filter:
 *   filter mlsimport_card_view        ( array $view, WP_Post $post, object|null $row )
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build one listing card's view model from the post + its listings row. Pulls the
 * clean RESO address, formatted price, spec line, status and agency, so the card
 * templates only lay out — they don't re-derive.
 *
 * @param WP_Post     $post The listing post.
 * @param object|null $row  The mlsimport_listings row (searchable scalars).
 * @return array
 */
function mlsimport_card_view( $post, $row ): array {
	// Cast the post ID once for the meta/permalink/thumbnail lookups below.
	$pid = (int) $post->ID;

	// Address: the clean RESO UnparsedAddress is the heading; the raw post title
	// (often an importer concatenation) is only the fallback.
	$address = trim( (string) get_post_meta( $pid, 'mlsimport_UnparsedAddress', true ) );
	if ( '' === $address ) {
		$address = get_the_title( $pid );
	}

	// Price: keep null when the row has none; otherwise format as "$ 1,234,567".
	$price     = ( isset( $row->price ) && null !== $row->price && '' !== $row->price ) ? (float) $row->price : null;
	$price_fmt = null !== $price ? '$ ' . number_format( $price ) : '';

	// Spec line: only the parts present.
	$specs = array();
	// Beds — pluralized; drop the decimal for whole numbers.
	if ( isset( $row->bedrooms ) && null !== $row->bedrooms && '' !== $row->bedrooms ) {
		$b       = (float) $row->bedrooms;
		$specs[] = sprintf( _n( '%s bed', '%s beds', (int) ceil( $b ), 'mlsimport' ), number_format_i18n( $b, ( $b === (float) (int) $b ) ? 0 : 1 ) );
	}
	// Baths — pluralized; drop the decimal for whole numbers.
	if ( isset( $row->bathrooms ) && null !== $row->bathrooms && '' !== $row->bathrooms ) {
		$ba      = (float) $row->bathrooms;
		$specs[] = sprintf( _n( '%s bath', '%s baths', (int) ceil( $ba ), 'mlsimport' ), number_format_i18n( $ba, ( $ba === (float) (int) $ba ) ? 0 : 1 ) );
	}
	// Living area — formatted number plus the ft² unit.
	if ( isset( $row->living_area ) && null !== $row->living_area && '' !== $row->living_area ) {
		$specs[] = number_format_i18n( (float) $row->living_area ) . ' ' . __( 'ft²', 'mlsimport' );
	}

	// Assemble the view model the card templates lay out (no further deriving).
	$view = array(
		'id'        => $pid,
		'permalink' => (string) get_permalink( $pid ),
		'address'   => $address,
		'price'     => $price,
		'price_fmt' => $price_fmt,
		'status'    => isset( $row->status ) ? trim( (string) $row->status ) : '',
		// The badge over the photo: the status, or the Listing Type term (#355).
		'badge'     => mlsimport_listing_badge( $pid, isset( $row->status ) ? trim( (string) $row->status ) : '' ),
		'specs'     => $specs,
		'office'    => trim( (string) get_post_meta( $pid, 'mlsimport_ListOfficeName', true ) ),
		'logo'      => function_exists( 'mlsimport_standalone_mls_logo_url' ) ? mlsimport_standalone_mls_logo_url() : '',
		'has_thumb' => has_post_thumbnail( $pid ),
		// Photo URL for the card media — rendered as a CSS background-image (never an
		// <img>), the same convention as the map/featured cards.
		'thumb'     => has_post_thumbnail( $pid ) ? (string) get_the_post_thumbnail_url( $pid, 'large' ) : '',
	);

	/** Filter one card's view model before the template lays it out. @since 6.4 */
	return (array) apply_filters( 'mlsimport_card_view', $view, $post, $row );
}

/**
 * The text of the badge over a listing's photo, on the card and on the
 * property page (issue #355).
 *
 * Step by step:
 * 1. The design setting card_badge says what the badge shows. "status" (the
 *    default) is the MLS status as sent, the value the row already holds.
 * 2. "listing_type" is the listing's Listing Type term, by its current name:
 *    the owner may have renamed "Residential" to "For Sale", and that is the
 *    word the visitor should read. WordPress caches the post's terms, and a
 *    grid primes them for the page's posts in one query.
 * 3. A listing with no Listing Type term falls back to the status, so the
 *    badge never goes blank because of the setting.
 *
 * @param int    $post_id The listing post.
 * @param string $status  The MLS status of the listing (the row's status column).
 * @return string The badge text, '' when there is nothing to show.
 */
function mlsimport_listing_badge( int $post_id, string $status ): string {
	// Step 1: the default badge is the MLS status.
	if ( 'listing_type' !== (string) mlsimport_standalone_option( 'card_badge', 'status' ) ) {
		return $status;
	}
	// Step 2: the Listing Type term, under the name the owner gave it.
	$terms = get_the_terms( $post_id, 'mlsimport_listing_type' );
	if ( is_array( $terms ) && ! empty( $terms ) ) {
		return (string) reset( $terms )->name;
	}
	// Step 3: no term, the status stands in.
	return $status;
}

/**
 * Print the "Featured" flag on a featured listing's card (issue #288).
 *
 * Hooked on mlsimport_card_badges, which all three card templates fire in the
 * badge row over the photo, so the flag sits inline after the status badge. The flag is read from the listings row ($row->featured, copied
 * from the "Featured listing" checkbox by Mlsimport_Standalone_Row::upsert()),
 * which costs no extra query. A card with no row (live passthrough mode) or an
 * unfeatured listing prints nothing.
 *
 * @param WP_Post     $post The property post.
 * @param object|null $row  The mlsimport_listings row, or null.
 * @return void
 */
function mlsimport_card_featured_flag( $post, $row ): void {
	// Step 1: only a featured listing gets the flag.
	if ( empty( $row->featured ) ) {
		return;
	}

	// Step 2: same look as the Featured Property block's flag, plus a card-specific
	// class that styles it like the status badge beside it (mlsimport-listings.css).
	$html = '<span class="mlsimport-featured__flag mlsimport-listing-card__featured">' . esc_html__( 'Featured', 'mlsimport' ) . '</span>';

	/** Filter the card's "Featured" flag markup ('' hides it). @since 7.2.2 */
	echo wp_kses_post( (string) apply_filters( 'mlsimport_card_featured_flag', $html, $post, $row ) );
}
add_action( 'mlsimport_card_badges', 'mlsimport_card_featured_flag', 10, 2 );

/**
 * Print the "Open House" badge on a listing's card while its next Open House
 * has not ended (issue #404). Read from the listings row ($row->open_house_end),
 * so it costs no extra query and disappears the moment the time passes, before
 * the hourly expiry job runs.
 *
 * @param WP_Post     $post The property post.
 * @param object|null $row  The mlsimport_listings row, or null.
 * @return void
 */
function mlsimport_card_open_house_badge( $post, $row ): void {
	if ( empty( $row->open_house_end ) || (int) $row->open_house_end <= time() ) {
		return;
	}
	$html = '<span class="mlsimport-featured__flag mlsimport-listing-card__featured mlsimport-listing-card__open-house">' . esc_html__( 'Open House', 'mlsimport' ) . '</span>';

	/** Filter the card's "Open House" badge markup ('' hides it). @since 7.3.0 */
	echo wp_kses_post( (string) apply_filters( 'mlsimport_card_open_house_badge', $html, $post, $row ) );
}
add_action( 'mlsimport_card_badges', 'mlsimport_card_open_house_badge', 11, 2 );
