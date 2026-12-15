<?php
/**
 * Open Houses section on the property page (issue #404), the same on every
 * mode (standalone, WpResidence, Houzez, Real Homes).
 *
 * mlsimport_open_houses_html() prints, for one listing:
 * - one card per upcoming Open House: the short date ("Sat, Nov 28"), the
 *   time range ("12:00 PM - 2:00 PM" or "All day"), an In person / Virtual
 *   tag, the remarks, a "Join virtual tour" button when the feed has a link,
 *   and an "Add to calendar" menu (Google, Outlook, .ics). No timezone note;
 * - the listing agent from the feed (name, office, initials instead of a
 *   photo). No phone or email: the site's own agent stays the contact.
 * Nothing is printed when the listing has no upcoming Open House. Ended ones
 * are hidden here at once; the hourly job removes them from storage later.
 *
 * The shortcode [mlsimport_open_houses id="123"] prints the same (id defaults
 * to the current post) for page builders.
 *
 * Extension hooks:
 * - filter `mlsimport_open_houses_list` ( array $open_houses, int $listing_id )
 * - filter `mlsimport_open_houses_html` ( string $html, int $listing_id )
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mlsimport-open-houses-calendar.php';

/**
 * The listing's upcoming Open Houses, ended ones dropped.
 *
 * @param int $listing_id Listing post id.
 * @return array[] Entries stored by Mlsimport_Open_Houses, soonest first.
 */
function mlsimport_open_houses_upcoming( $listing_id ) {
	$stored = get_post_meta( $listing_id, Mlsimport_Open_Houses::META_LIST, true );
	$now    = time();
	$list   = array();
	foreach ( is_array( $stored ) ? $stored : array() as $open_house ) {
		if ( (int) ( $open_house['ends_at'] ?? 0 ) > $now ) {
			$list[] = $open_house;
		}
	}
	return (array) apply_filters( 'mlsimport_open_houses_list', $list, (int) $listing_id );
}

/**
 * The Open Houses section HTML for one listing.
 *
 * Step by step:
 * 1. Read the upcoming Open Houses; none -> ''.
 * 2. Print one row per Open House.
 * 3. Print the listing agent box from the saved listing details, when the
 *    feed sent an agent name.
 *
 * @param int  $listing_id Listing post id.
 * @param bool $with_title Print the "Open Houses" heading; false when the
 *                         theme wraps the section in its own titled box.
 * @return string HTML, '' when there is nothing to show.
 */
function mlsimport_open_houses_html( $listing_id, $with_title = true ) {
	$listing_id = (int) $listing_id;

	// Step 1: upcoming only.
	$open_houses = mlsimport_open_houses_upcoming( $listing_id );
	if ( empty( $open_houses ) ) {
		return '';
	}
	wp_enqueue_style( 'mlsimport-open-houses', MLSIMPORT_PLUGIN_URL . 'public/css/mlsimport-open-houses.css', array(), MLSIMPORT_VERSION );

	// Step 2: the rows.
	// Untitled = the theme draws the title (and its rule) around the section.
	$html = '<section class="mlsimport-open-houses' . ( $with_title ? '' : ' mlsimport-open-houses--untitled' ) . '">';
	if ( $with_title ) {
		$html .= '<h3 class="mlsimport-open-houses__title">' . esc_html__( 'Open house', 'mlsimport' ) . '</h3>';
	}
	foreach ( $open_houses as $open_house ) {
		$html .= mlsimport_open_house_row_html( $open_house, $listing_id );
	}
	// Step 3: the listing agent from the feed.
	$html .= mlsimport_open_houses_agent_html( $listing_id );
	$html .= '</section>';

	return (string) apply_filters( 'mlsimport_open_houses_html', $html, $listing_id );
}

/**
 * One Open House card (Zillow style): short date, time range, an In person /
 * Virtual tag, the remarks, the "Join virtual tour" button when the feed sent a
 * link, and an "Add to calendar" menu (Google, Outlook, Apple .ics).
 *
 * Step by step:
 * 1. The short date ("Sat, Nov 28") in the site language.
 * 2. The time range in a fixed "12:00 PM - 2:00 PM" form, or "All day".
 *    No timezone label is printed.
 * 3. Tag, remarks, join button.
 * 4. The calendar menu: a <details> element, so it needs no script.
 *
 * @param array $open_house Stored entry (date, start, end, all_day, virtual, link, remarks).
 * @param int   $listing_id Listing post id (names the calendar event).
 * @return string HTML.
 */
function mlsimport_open_house_row_html( $open_house, $listing_id = 0 ) {
	// Step 1: short date.
	$day  = strtotime( (string) $open_house['date'] . ' 12:00' );
	$time = static function ( $hm ) {
		return date_i18n( 'g:i A', strtotime( '2000-01-01 ' . $hm ) );
	};
	// Step 2: time range. Older entries format their stored strings.
	$when = ! empty( $open_house['all_day'] )
		? __( 'All day', 'mlsimport' )
		: $time( $open_house['start'] ) . ( '' !== (string) $open_house['end'] ? ' - ' . $time( $open_house['end'] ) : '' );
	$date_text = esc_html( date_i18n( 'D, M j', $day ) );
	// A timed entry with stored instants is formatted from them in the CURRENT site
	// timezone, exactly like the calendar export, so card and calendar link agree
	// even after the site timezone changes. (wp_date uses the site timezone.)
	if ( empty( $open_house['all_day'] ) && ! empty( $open_house['starts_at'] ) ) {
		$date_text = esc_html( wp_date( 'D, M j', (int) $open_house['starts_at'] ) );
		$when      = wp_date( 'g:i A', (int) $open_house['starts_at'] );
		if ( '' !== (string) $open_house['end'] && ! empty( $open_house['ends_at'] ) ) {
			$when .= ' - ' . wp_date( 'g:i A', (int) $open_house['ends_at'] );
		}
	}

	// Step 3: the card body.
	$html  = '<div class="mlsimport-open-house__card">';
	$html .= '<div class="mlsimport-open-house__head">';
	$html .= '<span class="mlsimport-open-house__date">' . $date_text . '</span>';
	$html .= '<span class="mlsimport-open-house__time">' . esc_html( $when ) . '</span>';
	$html .= '<span class="mlsimport-open-house__tag">' . esc_html( ! empty( $open_house['virtual'] ) ? __( 'Virtual', 'mlsimport' ) : __( 'In person', 'mlsimport' ) ) . '</span>';
	$html .= '</div>';
	if ( '' !== (string) ( $open_house['remarks'] ?? '' ) ) {
		$html .= '<p class="mlsimport-open-house__remarks">' . esc_html( $open_house['remarks'] ) . '</p>';
	}
	if ( '' !== (string) ( $open_house['link'] ?? '' ) ) {
		$html .= '<a class="mlsimport-open-house__join" href="' . esc_url( $open_house['link'] ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Join virtual tour', 'mlsimport' ) . '</a>';
	}

	// Step 4: Add to calendar.
	$links = mlsimport_open_house_calendar_links( (array) $open_house, (int) $listing_id );
	$html .= '<details class="mlsimport-open-house__cal"><summary>' . esc_html__( 'Add to calendar', 'mlsimport' ) . '</summary><div class="mlsimport-open-house__cal-menu">'
		. '<a href="' . esc_url( $links['google'] ?? '' ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Google Calendar', 'mlsimport' ) . '</a>'
		. '<a href="' . esc_url( $links['outlook'] ?? '', array( 'https' ) ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Outlook', 'mlsimport' ) . '</a>'
		. '<a href="' . esc_url( $links['ics'] ?? '', array( 'data' ) ) . '" download="open-house.ics">' . esc_html__( 'Apple Calendar (.ics)', 'mlsimport' ) . '</a>'
		. '</div></details>';
	$html .= '</div>';

	return $html;
}

/**
 * The listing agent box: name, office and initials from the feed.
 *
 * Read from the listing details saved on every import
 * (Mlsimport_Listing_Event_Facts), so it does not depend on the task's field
 * selection.
 *
 * @param int $listing_id Listing post id.
 * @return string HTML, '' when the feed sent no agent name.
 */
function mlsimport_open_houses_agent_html( $listing_id ) {
	$facts = get_post_meta( $listing_id, Mlsimport_Listing_Event_Facts::META_KEY, true );
	$name  = is_array( $facts ) ? trim( (string) ( $facts['agent_name'] ?? '' ) ) : '';
	if ( '' === $name ) {
		return '';
	}
	$office = trim( (string) ( $facts['office_name'] ?? '' ) );

	// Initials: first letter of the first and last word.
	$words    = preg_split( '/\s+/', $name );
	$initials = strtoupper( substr( $words[0], 0, 1 ) . ( count( $words ) > 1 ? substr( end( $words ), 0, 1 ) : '' ) );

	return '<div class="mlsimport-open-houses__agent">'
		. '<span class="mlsimport-open-houses__agent-label">' . esc_html__( 'Listing agent', 'mlsimport' ) . '</span>'
		. '<span class="mlsimport-open-houses__initials">' . esc_html( $initials ) . '</span>'
		. '<span class="mlsimport-open-houses__agent-name">' . esc_html( $name ) . '</span>'
		. ( '' !== $office ? '<span class="mlsimport-open-houses__agent-office">' . esc_html( $office ) . '</span>' : '' )
		. '</div>';
}

/**
 * Standalone property page section render fn ( int $id, array $args ) => string,
 * registered as 'open_houses' in the property section registry.
 *
 * @param int   $id   Property post id (0 = current post).
 * @param array $args Section args (unused).
 * @return string HTML.
 */
function mlsimport_property_open_houses( int $id = 0, array $args = array() ): string {
	unset( $args );
	$id = $id ? $id : (int) get_the_ID();

	// Untitled body (the section card draws the title); '' = no upcoming Open House.
	$body = mlsimport_open_houses_html( $id, false );
	if ( '' === $body ) {
		return '';
	}

	// Same card, icon chip and title markup as every other standalone section.
	$html  = mlsimport_property_section_open( 'open-houses', __( 'Open house', 'mlsimport' ), 'calendar' );
	$html .= $body;
	$html .= mlsimport_property_section_close();
	return $html;
}

/**
 * Shortcode [mlsimport_open_houses id="123"]; id defaults to the current post.
 *
 * @param array|string $atts Shortcode attributes.
 * @return string HTML.
 */
function mlsimport_open_houses_shortcode( $atts ) {
	$atts = shortcode_atts( array( 'id' => get_the_ID() ), $atts, 'mlsimport_open_houses' );
	return mlsimport_open_houses_html( (int) $atts['id'] );
}
add_shortcode( 'mlsimport_open_houses', 'mlsimport_open_houses_shortcode' );
