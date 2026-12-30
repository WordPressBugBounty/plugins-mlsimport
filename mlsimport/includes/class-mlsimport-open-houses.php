<?php
/**
 * Open Houses for MLS listings (issue #404).
 *
 * The listings API sends each listing's raw RESO OpenHouse records, dated
 * today or later, in `open_houses`. This class decides which of them are Open
 * Houses (see CONTEXT.md) and turns them into the shape the site shows:
 * date, start and end in the site's timezone.
 *
 * Feed times are UTC ISO strings, e.g. "2026-11-29T18:00:00.000Z". REALTOR.ca
 * (issue #441) sends local hours with no date instead, e.g. "14:00:00.00";
 * they belong to the record's OpenHouseDate, in the site's timezone.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Open House rule and the stored shape of an Open House.
 */
class Mlsimport_Open_Houses {

	/**
	 * Meta key holding the listing's upcoming Open Houses (list of entries).
	 */
	const META_LIST = 'mlsimport_open_houses';

	/**
	 * The four fixed fields describing the next Open House.
	 */
	const META_DATE  = 'mlsimport_open_house_date';
	const META_START = 'mlsimport_open_house_start';
	const META_END   = 'mlsimport_open_house_end';
	const META_LINK  = 'mlsimport_open_house_link';

	/**
	 * Unix time the next Open House ends (expiry job + standalone badge).
	 */
	const META_NEXT_END = 'mlsimport_open_house_next_end';

	/**
	 * The label term name shown on theme cards and pages.
	 */
	const LABEL = 'Open House';

	/**
	 * REALTOR.ca (CREA DDF) event types that are not public Open Houses
	 * (issue #441). Its public ones are "Open House" and "Live Stream Open
	 * House".
	 */
	const NOT_PUBLIC_TYPES = array( 'tour', 'showing', 'conference', 'meeting', 'seminar', 'training' );

	/**
	 * Site operations (post meta).
	 *
	 * @var Mlsimport_Open_Houses_Environment
	 */
	private $environment;

	/**
	 * Current Unix timestamp.
	 *
	 * @var int
	 */
	private $now;

	/**
	 * The site's timezone.
	 *
	 * @var DateTimeZone
	 */
	private $tz;

	/**
	 * Build the module for one run.
	 *
	 * @param Mlsimport_Open_Houses_Environment $environment Site operations.
	 * @param int                               $now         Current Unix timestamp.
	 * @param DateTimeZone                      $tz          The site's timezone.
	 */
	public function __construct( Mlsimport_Open_Houses_Environment $environment, int $now, DateTimeZone $tz ) {
		$this->environment = $environment;
		$this->now         = $now;
		$this->tz          = $tz;
	}

	/**
	 * Save what the feed sent about one listing's Open Houses.
	 *
	 * Step by step:
	 * 1. Null means unknown (the API's Open House request failed, or sent no
	 *    key): keep what is stored. A failure never wipes a listing's Open
	 *    Houses. The label is put back while a stored one is still upcoming,
	 *    because the write just before replaced the listing's status terms.
	 * 2. Apply the Open House rule to the raw records (upcoming()).
	 * 3. Save the result (save()): an empty result clears the listing.
	 *
	 * @param int        $listing_id Listing post id.
	 * @param array|null $records    Raw feed records for this listing, or null.
	 * @return void
	 */
	public function store( int $listing_id, $records ): void {
		// Step 1: unknown keeps, the label included.
		if ( ! is_array( $records ) ) {
			if ( ! empty( $this->still_upcoming( $listing_id ) ) ) {
				$this->set_label( $listing_id, true );
			}
			return;
		}

		// Steps 2 and 3: the Open House rule, then save.
		$this->save( $listing_id, self::upcoming( $records, $this->now, $this->tz ) );
	}

	/**
	 * The hourly expiry job: drop ended Open Houses from listings. No MLS call.
	 *
	 * Step by step:
	 * 1. Ask the site for listings whose stored next Open House has ended.
	 * 2. For each, keep only the stored Open Houses still upcoming.
	 * 3. Save that (save()): the next one moves up, or the listing is cleared
	 *    and loses its label when none are left.
	 *
	 * @return void
	 */
	public function expire_due(): void {
		foreach ( $this->environment->due_listings( $this->now ) as $listing_id ) {
			$this->save( $listing_id, $this->still_upcoming( $listing_id ) );
		}
	}

	/**
	 * A listing's stored Open Houses that have not ended.
	 *
	 * @param int $listing_id Listing post id.
	 * @return array[] Entries from upcoming(), soonest first; empty when none.
	 */
	private function still_upcoming( int $listing_id ): array {
		$stored = $this->environment->get_meta( $listing_id, self::META_LIST );
		$left   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $open_house ) {
			if ( (int) ( $open_house['ends_at'] ?? 0 ) > $this->now ) {
				$left[] = $open_house;
			}
		}
		return $left;
	}

	/**
	 * Write a listing's upcoming Open Houses (already filtered and sorted).
	 *
	 * Step by step:
	 * 1. None: remove the list, the four next-Open-House fields and the next
	 *    end time, and remove the theme label.
	 * 2. Otherwise store the list, copy the soonest one into the four fields,
	 *    store its end time (read by the expiry job and the standalone badge),
	 *    and add the theme label. The label is added on every write, because
	 *    the import's taxonomy step replaces the terms and drops it.
	 *
	 * @param int     $listing_id  Listing post id.
	 * @param array[] $open_houses Entries from upcoming(), soonest first.
	 * @return void
	 */
	private function save( int $listing_id, array $open_houses ): void {
		// Step 1: none clears.
		if ( empty( $open_houses ) ) {
			foreach ( array( self::META_LIST, self::META_DATE, self::META_START, self::META_END, self::META_LINK, self::META_NEXT_END ) as $key ) {
				$this->environment->delete_meta( $listing_id, $key );
			}
			$this->set_label( $listing_id, false );
			return;
		}

		// Step 2: the list, the next one, its end time, the label.
		$this->environment->update_meta( $listing_id, self::META_LIST, $open_houses );

		$next = $open_houses[0];
		$this->environment->update_meta( $listing_id, self::META_DATE, $next['date'] );
		$this->environment->update_meta( $listing_id, self::META_START, $next['start'] );
		$this->environment->update_meta( $listing_id, self::META_END, $next['end'] );
		$this->environment->update_meta( $listing_id, self::META_LINK, $next['link'] );
		$this->environment->update_meta( $listing_id, self::META_NEXT_END, $next['ends_at'] );
		$this->set_label( $listing_id, true );
	}

	/**
	 * Add or remove the theme's "Open House" label term on a listing.
	 *
	 * Only our own term is touched; the listing's other terms (the MLS status)
	 * stay. Modes without a label taxonomy do nothing.
	 *
	 * @param int  $listing_id Listing post id.
	 * @param bool $on         True to add, false to remove.
	 * @return void
	 */
	private function set_label( int $listing_id, bool $on ): void {
		$taxonomy = self::label_taxonomy( $this->environment->theme_id() );
		if ( '' === $taxonomy ) {
			return;
		}
		if ( $on ) {
			$this->environment->add_term( $listing_id, $taxonomy, self::LABEL );
		} else {
			$this->environment->remove_term( $listing_id, $taxonomy, self::LABEL );
		}
	}

	/**
	 * The taxonomy that carries the "Open House" label in a mode.
	 *
	 * WpResidence shows property_status terms as card labels, Houzez shows
	 * property_label terms. Real Homes has one label slot and it holds the MLS
	 * status, and standalone has its own badge, so neither gets a term.
	 *
	 * @param int $theme_id Active mode id.
	 * @return string Taxonomy, or '' when the mode gets no label term.
	 */
	public static function label_taxonomy( int $theme_id ): string {
		$map = array(
			991 => 'property_status',
			992 => 'property_label',
		);
		return $map[ $theme_id ] ?? '';
	}

	/**
	 * Turn raw feed records into the listing's upcoming Open Houses.
	 *
	 * Step by step:
	 * 1. Keep only Open Houses: status Active or blank, a public type
	 *    (is_open_house()).
	 * 2. Turn the record's start and end into site time (local_time()).
	 * 3. Drop it once its end has passed. With no end time it lasts until the
	 *    end of its date in the site's timezone; with no start time it is all day.
	 * 4. Sort soonest first.
	 *
	 * @param array        $records Raw RESO OpenHouse records for one listing.
	 * @param int          $now     Current Unix timestamp.
	 * @param DateTimeZone $tz      The site's timezone.
	 * @return array[] Entries: key, date (Y-m-d), start/end (H:i, '' when
	 *                 missing), all_day, ends_at (Unix), virtual, link, remarks.
	 */
	public static function upcoming( array $records, int $now, DateTimeZone $tz ): array {
		$open_houses = array();

		foreach ( $records as $record ) {
			if ( ! self::is_open_house( $record ) ) {
				continue;
			}

			$start = self::local_time( $record['OpenHouseStartTime'] ?? '', (string) ( $record['OpenHouseDate'] ?? '' ), $tz );
			$end   = self::local_time( $record['OpenHouseEndTime'] ?? '', (string) ( $record['OpenHouseDate'] ?? '' ), $tz );

			// Past open houses are not upcoming: drop any whose end has passed.
			// With no end time it lasts until the end of its date, site time.
			// A timed event's day is the site-local day of its start (the feed date can
			// be the previous day), so the fallback expiry, the stored next date and the
			// card all name the same day. An all-day event keeps the feed date.
			$date    = $start ? $start->format( 'Y-m-d' ) : (string) $record['OpenHouseDate'];
			$ends_at = $end
				? $end->getTimestamp()
				: ( new DateTimeImmutable( $date . ' 23:59:59', $tz ) )->getTimestamp() + 1;
			if ( $ends_at <= $now ) {
				continue;
			}

			$open_houses[] = array(
				'key'   => (string) ( $record['OpenHouseKey'] ?? '' ),
				'date'=> $date,
				'start' => $start ? $start->format( 'H:i' ) : '',
				'end'   => $end ? $end->format( 'H:i' ) : '',
				'all_day' => null === $start,
				'ends_at' => $ends_at,
				// Absolute start instant (Unix) of a timed event; 0 for all-day. The
				// date + start pair cannot say which day or which 01:30 the feed meant.
				'starts_at' => $start ? $start->getTimestamp() : 0,
				// "Virtual" (Bridge) or "Live Stream Open House" (REALTOR.ca).
				'virtual' => 1 === preg_match( '/virtual|live stream/i', (string) ( $record['OpenHouseType'] ?? '' ) ),
				'link'    => (string) ( $record['VirtualOpenHouseURL'] ?? $record['LivestreamOpenHouseURL'] ?? '' ),
				'remarks' => (string) ( $record['OpenHouseRemarks'] ?? '' ),
			);
		}

		// Soonest first: by the real start instant. An all-day entry starts at the
		// midnight of its date in the site timezone.
		$instant = static function ( $entry ) use ( $tz ) {
			return $entry['starts_at'] ? $entry['starts_at'] : ( new DateTimeImmutable( $entry['date'] . ' 00:00', $tz ) )->getTimestamp();
		};
		usort(
			$open_houses,
			static function ( $a, $b ) use ( $instant ) {
				return $instant( $a ) <=> $instant( $b );
			}
		);

		return $open_houses;
	}

	/**
	 * Whether a feed record is an Open House the public may attend.
	 *
	 * Broker-only visits ("Broker", "Broker Open", ...) are for agents and are
	 * never shown to visitors, and neither are NOT_PUBLIC_TYPES. Only an "Active" or status-less record counts;
	 * a feed that marks cancelled or ended visits keeps them out.
	 *
	 * @param array $record Raw RESO OpenHouse record.
	 * @return bool
	 */
	private static function is_open_house( array $record ): bool {
		$status = (string) ( $record['OpenHouseStatus'] ?? '' );
		if ( '' !== $status && 'active' !== strtolower( $status ) ) {
			return false;
		}
		$type = strtolower( (string) ( $record['OpenHouseType'] ?? '' ) );
		return false === strpos( $type, 'broker' ) && ! in_array( $type, self::NOT_PUBLIC_TYPES, true );
	}

	/**
	 * Turn a feed time into a moment in the site's timezone.
	 *
	 * Step by step:
	 * 1. No time sent: null.
	 * 2. Hours with no date (REALTOR.ca, "14:00:00.00") are already local:
	 *    join them with the open house's date, in the site's timezone. Read
	 *    alone they would land on today's date, in UTC.
	 * 3. A full UTC time (Bridge) is converted to the site's timezone.
	 *
	 * @param string       $time Feed time string, or '' / null when missing.
	 * @param string       $date The record's OpenHouseDate (Y-m-d).
	 * @param DateTimeZone $tz   The site's timezone.
	 * @return DateTimeImmutable|null Null when the feed sent no time.
	 */
	private static function local_time( $time, string $date, DateTimeZone $tz ) {
		// Step 1: nothing sent.
		if ( empty( $time ) ) {
			return null;
		}

		// Step 2: local hours belong to the open house's own date.
		if ( preg_match( '/^\d{1,2}:\d{2}/', (string) $time ) ) {
			return new DateTimeImmutable( $date . ' ' . $time, $tz );
		}

		// Step 3: a full UTC time.
		return ( new DateTimeImmutable( (string) $time ) )->setTimezone( $tz );
	}
}
