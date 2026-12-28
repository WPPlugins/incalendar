<?php
/**
 * The shape every import source hands to the importer: one event, whatever it
 * came from (a CSV row, a VEVENT of an iCal feed, an event of another inCalendar
 * site). The parsers build items, InCalendar_Importer writes them; neither knows the other.
 *
 * @package InCalendar
 */

defined( 'ABSPATH' ) || exit;

class InCalendar_Import_Item {

	/**
	 * The most dates a rule lists (added or excluded), notes an item carries and
	 * characters a note or a short field holds. A source is written by someone else:
	 * whatever it sends, an item stays small enough to store and to expand.
	 */
	const MAX_DATES  = 1000;
	const MAX_NOTES  = 25;
	const MAX_TEXT   = 2000;
	const MAX_CONTENT = 200000;

	/**
	 * An item with nothing in it.
	 *
	 * - uid:        the event's identifier in its source, stable between runs. Never empty.
	 * - start, end: 'Y-m-d H:i:s' in SITE time (see to_site_time()). An all-day event
	 *               runs from 00:00:00 of its first day to 23:59:59 of its last.
	 * - timezone:   the timezone the source gave, for the record only.
	 * - recurrence: a rule as InCalendar_Recurrence::rule_defaults() describes it.
	 * - recurrence_lossy: the source's rule was approximated; the event is flagged for review.
	 * - notes:      what the source had that inCalendar has no place for, one line each.
	 * - status:     'scheduled', 'canceled' or 'postponed'.
	 * - attendance: 'in_person', 'online' or 'mixed'.
	 * - venue:      array() for none, else name, address, city, state, zip, country,
	 *               phone, website, lat, lng (all strings; name required).
	 * - organizer:  array() for none, else name, phone, email, website.
	 * - categories, tags: names.
	 * - image:      an http(s) address, or ''.
	 * - post_status: 'publish' or 'draft' when the source says so, '' to leave it to the import's setting.
	 * - modified:   'Y-m-d H:i:s' in UTC, or ''.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'uid'              => '',
			'title'            => '',
			'description'      => '',
			'excerpt'          => '',
			'slug'             => '',
			'start'            => '',
			'end'              => '',
			'all_day'          => false,
			'timezone'         => '',
			'recurrence'       => InCalendar_Recurrence::rule_defaults(),
			'recurrence_lossy' => false,
			'notes'            => array(),
			'status'           => 'scheduled',
			'status_reason'    => '',
			'featured'         => false,
			'cost'             => '',
			'url'              => '',
			'attendance'       => 'in_person',
			'join_url'         => '',
			'venue'            => array(),
			'organizer'        => array(),
			'categories'       => array(),
			'tags'             => array(),
			'image'            => '',
			'post_status'      => '',
			'modified'         => '',
		);
	}

	/**
	 * The fields of a venue.
	 *
	 * @return array
	 */
	public static function venue_defaults() {
		return array(
			'name'    => '',
			'address' => '',
			'city'    => '',
			'state'   => '',
			'zip'     => '',
			'country' => '',
			'phone'   => '',
			'website' => '',
			'lat'     => '',
			'lng'     => '',
		);
	}

	/**
	 * The fields of an organizer.
	 *
	 * @return array
	 */
	public static function organizer_defaults() {
		return array(
			'name'    => '',
			'phone'   => '',
			'email'   => '',
			'website' => '',
		);
	}

	/**
	 * An item with every key, of the right type, and nothing else. Does not
	 * sanitize for output: InCalendar_Importer does that where it writes.
	 *
	 * @param array $item Whatever a source built.
	 * @return array
	 */
	public static function normalize( array $item ) {
		$out = array_merge( self::defaults(), array_intersect_key( $item, self::defaults() ) );

		foreach ( array( 'uid', 'title', 'description', 'excerpt', 'slug', 'start', 'end', 'timezone', 'status', 'status_reason', 'cost', 'url', 'attendance', 'join_url', 'image', 'post_status', 'modified' ) as $key ) {
			$out[ $key ] = is_scalar( $out[ $key ] ) ? trim( (string) $out[ $key ] ) : '';
		}
		foreach ( array( 'all_day', 'recurrence_lossy', 'featured' ) as $key ) {
			$out[ $key ] = (bool) $out[ $key ];
		}
		foreach ( array( 'notes', 'categories', 'tags' ) as $key ) {
			$list = array();
			foreach ( (array) $out[ $key ] as $entry ) {
				if ( is_scalar( $entry ) && '' !== trim( (string) $entry ) ) {
					$list[] = trim( (string) $entry );
				}
			}
			$out[ $key ] = array_slice( array_values( array_unique( $list ) ), 0, self::MAX_NOTES );
			foreach ( $out[ $key ] as $n => $entry ) {
				$out[ $key ][ $n ] = self::clip( $entry, self::MAX_TEXT );
			}
		}
		foreach ( array( 'uid', 'title', 'slug', 'timezone', 'status_reason', 'cost', 'url', 'join_url', 'image' ) as $key ) {
			$out[ $key ] = self::clip( $out[ $key ], self::MAX_TEXT );
		}
		foreach ( array( 'description', 'excerpt' ) as $key ) {
			$out[ $key ] = self::clip( $out[ $key ], self::MAX_CONTENT );
		}

		$out['recurrence'] = array_merge( InCalendar_Recurrence::rule_defaults(), array_intersect_key( (array) $out['recurrence'], InCalendar_Recurrence::rule_defaults() ) );
		foreach ( array( 'dates', 'exclude' ) as $key ) {
			$list = array();
			foreach ( array_slice( (array) $out['recurrence'][ $key ], 0, self::MAX_DATES * 2 ) as $date ) {
				if ( is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					$list[ $date ] = true;
				}
			}
			$out['recurrence'][ $key ] = array_slice( array_keys( $list ), 0, self::MAX_DATES );
		}
		$out['venue']      = self::part( $out['venue'], self::venue_defaults() );
		$out['organizer']  = self::part( $out['organizer'], self::organizer_defaults() );

		if ( ! in_array( $out['status'], array( 'canceled', 'postponed' ), true ) ) {
			$out['status'] = 'scheduled';
		}
		if ( ! in_array( $out['attendance'], array( 'online', 'mixed' ), true ) ) {
			$out['attendance'] = 'in_person';
		}
		if ( ! in_array( $out['post_status'], array( 'publish', 'draft' ), true ) ) {
			$out['post_status'] = '';
		}
		if ( '' === $out['end'] || $out['end'] < $out['start'] ) {
			$out['end'] = $out['start'];
		}

		return $out;
	}

	/**
	 * A venue or an organizer with every field as a string, or array() when it has no name.
	 *
	 * @param mixed $value    What the source built.
	 * @param array $defaults Its fields.
	 * @return array
	 */
	protected static function part( $value, array $defaults ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array_merge( $defaults, array_intersect_key( $value, $defaults ) );
		foreach ( $out as $key => $field ) {
			$out[ $key ] = is_scalar( $field ) ? self::clip( trim( (string) $field ), self::MAX_TEXT ) : '';
		}
		return '' === $out['name'] ? array() : $out;
	}

	/**
	 * A text no longer than a number of bytes, never cut inside a character: a UTF-8
	 * character left in half would make WordPress drop the whole text.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most bytes.
	 * @return string
	 */
	public static function clip( $text, $max ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		$text = substr( $text, 0, $max );
		// The last character, if it has several bytes, may be missing some: it goes whole.
		$whole = preg_replace( '/[\xC0-\xFF][\x80-\xBF]*\z/', '', $text );
		return null === $whole ? $text : $whole;
	}

	/**
	 * Whether an item can become an event: it has an identifier, a title and a start.
	 *
	 * @param array $item A normalized item.
	 * @return bool
	 */
	public static function valid( array $item ) {
		return '' !== $item['uid'] && '' !== $item['title'] && (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item['start'] );
	}

	/**
	 * A date and time of another timezone in site time, as inCalendar stores them.
	 *
	 * @param string              $value 'Y-m-d H:i:s' (or anything DateTime reads) in $zone.
	 * @param DateTimeZone|string $zone  The value's timezone: an object, a name ('America/Chicago',
	 *                                   'UTC') or an offset ('+02:00'). Empty or unknown: site time already.
	 * @return string 'Y-m-d H:i:s' in site time, or '' when the value is no date.
	 */
	public static function to_site_time( $value, $zone = '' ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$site = wp_timezone();
		if ( ! $zone instanceof DateTimeZone ) {
			try {
				$zone = '' === (string) $zone ? $site : new DateTimeZone( (string) $zone );
			} catch ( Exception $e ) {
				$zone = $site;
			}
		}
		try {
			$date = new DateTimeImmutable( $value, $zone );
		} catch ( Exception $e ) {
			return '';
		}
		return $date->setTimezone( $site )->format( 'Y-m-d H:i:s' );
	}
}
