<?php
/**
 * "Add to calendar" links for one Open House (issue #431).
 *
 * Pure helpers used by the shared Open Houses renderer, so every mode
 * (standalone, WpResidence, Houzez, Real Homes) offers the same three choices:
 * Google Calendar, Outlook and Apple Calendar (an .ics file).
 *
 * Nothing is stored and no endpoint is added: the .ics is a `data:` URI built
 * from the stored entry, and the two web links are plain URLs. Every value that
 * reaches a URL or the .ics text is escaped for that format.
 *
 * Extension hook:
 * - filter `mlsimport_open_house_calendar_links` ( array $links, array $open_house, int $listing_id )
 *   links keyed google / outlook / ics, each a URL string.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The start and end of one Open House as UTC moments.
 *
 * Step by step:
 * 1. Stored date/start/end are site-local wall-clock values; read them in the
 *    site's timezone.
 *    A timed entry with a stored `starts_at` uses that absolute instant instead.
 * 2. An all-day entry (no start time) spans the whole local day.
 * 3. A timed entry with no end time lasts one hour.
 * 4. A timed entry with an end time ends at the entry's absolute `ends_at`
 *    instant, so an overnight event (23:30 to 00:15) ends the NEXT day instead
 *    of before it starts.
 *
 * @param array $open_house Stored entry (date, start, end, all_day).
 * @return array { start: DateTimeImmutable, end: DateTimeImmutable, all_day: bool } in the site timezone.
 */
function mlsimport_open_house_window( array $open_house ): array {
	$tz     = wp_timezone();
	$date   = (string) ( $open_house['date'] ?? '' );
	$all    = ! empty( $open_house['all_day'] ) || '' === (string) ( $open_house['start'] ?? '' );
	if ( ! $all && ! empty( $open_house['starts_at'] ) ) {
		// The stored absolute start: correct across a UTC date rollover and
		// across the daylight-saving change. Older entries have none (fallback below).
		$start = ( new DateTimeImmutable( '@' . (int) $open_house['starts_at'] ) )->setTimezone( $tz );
	} else {
		$start = new DateTimeImmutable( $date . ' ' . ( $all ? '00:00' : $open_house['start'] ), $tz );
	}
	if ( $all ) {
		$end = $start->modify( '+1 day' );
	} elseif ( '' !== (string) ( $open_house['end'] ?? '' ) ) {
		// The normalized entry stores the real end instant (Unix); it is correct
		// across midnight, where "date + end time" would land before the start.
		$end = ! empty( $open_house['ends_at'] )
			? ( new DateTimeImmutable( '@' . (int) $open_house['ends_at'] ) )->setTimezone( $tz )
			: new DateTimeImmutable( $date . ' ' . $open_house['end'], $tz );
	} else {
		// No feed end: default to exactly one hour of ELAPSED time. Wall-clock
		// modify( '+1 hour' ) would give two hours in the repeated fall-back hour.
		$end = $start->setTimestamp( $start->getTimestamp() + 3600 );
	}
	return array(
		'start'   => $start,
		'end'     => $end,
		'all_day' => $all,
	);
}

/**
 * Google, Outlook and .ics links for one Open House.
 *
 * Step by step:
 * 1. Title = "Open house: <listing title>", location = the listing's address
 *    when the feed sent one.
 * 2. Google: dates as UTC stamps (all-day: plain dates, end exclusive).
 * 3. Outlook: ISO start/end (all-day flag set for whole days).
 * 4. .ics: a small VEVENT as a base64 `data:` URI the browser downloads. Base64
 *    (not percent-encoding) so esc_url() cannot strip the CR/LF line breaks.
 *
 * @param array $open_house Stored entry.
 * @param int   $listing_id Listing post id.
 * @return array<string,string> google, outlook, ics URLs (unescaped; escape on output).
 */
function mlsimport_open_house_calendar_links( array $open_house, int $listing_id ): array {
	$when     = mlsimport_open_house_window( $open_house );
	$utc      = new DateTimeZone( 'UTC' );
	$start    = $when['start']->setTimezone( $utc );
	$end      = $when['end']->setTimezone( $utc );
	$title    = sprintf(
		/* translators: %s: the listing title. */
		__( 'Open house: %s', 'mlsimport' ),
		// get_the_title() returns HTML entities (e.g. &#8211;); calendars want plain text.
		html_entity_decode( wp_strip_all_tags( get_the_title( $listing_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
	);
	// Address: the feed's UnparsedAddress, else the address of the shared listing
	// facts (saved on every import from the SaaS `adr_title`).
	$location = trim( (string) get_post_meta( $listing_id, 'mlsimport_UnparsedAddress', true ) );
	if ( '' === $location ) {
		$facts    = get_post_meta( $listing_id, Mlsimport_Listing_Event_Facts::META_KEY, true );
		$location = is_array( $facts ) ? trim( (string) ( $facts['address'] ?? '' ) ) : '';
	}
	$details  = get_permalink( $listing_id ) ? (string) get_permalink( $listing_id ) : '';

	// Step 2: Google Calendar.
	$g_dates = $when['all_day']
		? $when['start']->format( 'Ymd' ) . '/' . $when['end']->format( 'Ymd' )
		: $start->format( 'Ymd\THis\Z' ) . '/' . $end->format( 'Ymd\THis\Z' );
	$google  = add_query_arg(
		array(
			'action'   => 'TEMPLATE',
			'text'     => rawurlencode( $title ),
			'dates'    => $g_dates,
			'location' => rawurlencode( $location ),
			'details'  => rawurlencode( $details ),
		),
		'https://calendar.google.com/calendar/render'
	);

	// Step 3: Outlook.
	$outlook = add_query_arg(
		array(
			'path'     => '/calendar/action/compose',
			'rru'      => 'addevent',
			'subject'  => rawurlencode( $title ),
			'startdt'  => rawurlencode( $start->format( 'Y-m-d\TH:i:s\Z' ) ),
			'enddt'    => rawurlencode( $end->format( 'Y-m-d\TH:i:s\Z' ) ),
			'allday'   => $when['all_day'] ? 'true' : 'false',
			'location' => rawurlencode( $location ),
			'body'     => rawurlencode( $details ),
		),
		'https://outlook.live.com/calendar/0/deeplink/compose'
	);

	// Step 4: the .ics. Text values escape backslash, semicolon, comma, newline.
	$esc  = static function ( $text ) {
		return str_replace( array( '\\', ';', ',', "\r", "\n" ), array( '\\\\', '\;', '\,', '', '\n' ), (string) $text );
	};
	$uid  = md5( $listing_id . '|' . ( $open_house['key'] ?? '' ) . '|' . ( $open_house['date'] ?? '' ) . '|' . ( $open_house['start'] ?? '' ) ) . '@mlsimport';
	$dt   = $when['all_day']
		? 'DTSTART;VALUE=DATE:' . $when['start']->format( 'Ymd' ) . "\r\nDTEND;VALUE=DATE:" . $when['end']->format( 'Ymd' )
		: 'DTSTART:' . $start->format( 'Ymd\THis\Z' ) . "\r\nDTEND:" . $end->format( 'Ymd\THis\Z' );
	$ics  = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MLSImport//Open house//EN\r\nBEGIN:VEVENT\r\n"
		. 'UID:' . $uid . "\r\nDTSTAMP:" . gmdate( 'Ymd\THis\Z' ) . "\r\n"
		. $dt . "\r\n"
		. 'SUMMARY:' . $esc( $title ) . "\r\n"
		. ( '' !== $location ? 'LOCATION:' . $esc( $location ) . "\r\n" : '' )
		. ( '' !== $details ? 'URL:' . $esc( $details ) . "\r\n" : '' )
		. "END:VEVENT\r\nEND:VCALENDAR\r\n";

	$links = array(
		'google'  => $google,
		'outlook' => $outlook,
		'ics'     => 'data:text/calendar;charset=utf-8;base64,' . base64_encode( $ics ),
	);

	/** Filter the Add-to-calendar links of one Open House. @since 7.3 */
	return (array) apply_filters( 'mlsimport_open_house_calendar_links', $links, $open_house, $listing_id );
}
