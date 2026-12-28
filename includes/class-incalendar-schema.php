<?php
/**
 * Structured data of an event's page, for search engines.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * schema.org Event data for search engines, as JSON-LD in the head of each
 * event's own page: dates, place, organizer, price and status. The
 * incalendar_json_ld filter changes or turns it off.
 */
class InCalendar_Schema {

	/**
	 * What marks a decimal number while the data is encoded (json()).
	 */
	const DECIMAL_MARK = 'incalendar-decimal:';

	/**
	 * The events whose structured data was printed in this request.
	 *
	 * @var bool[] By event ID.
	 */
	private static $printed = array();

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_json_ld' ) );
	}

	/**
	 * Prints the structured data of the event whose page this is, once per event per
	 * request. Only for a published event without a password: what search engines read
	 * is what every visitor sees. Action wp_head.
	 */
	public static function print_json_ld() {
		if ( ! is_singular( InCalendar_Post_Types::EVENT ) ) {
			return;
		}
		$event_id = (int) get_queried_object_id();
		$post     = get_post( $event_id );
		if (
			! $post
			|| InCalendar_Post_Types::EVENT !== $post->post_type
			|| 'publish' !== $post->post_status
			|| '' !== (string) $post->post_password
			|| isset( self::$printed[ $event_id ] )
		) {
			return;
		}
		self::$printed[ $event_id ] = true;

		/**
		 * Filters the structured data of an event's page (schema.org Event, as JSON-LD).
		 *
		 * @param array|false $data     The data. False prints nothing; another array is printed instead.
		 * @param int         $event_id The event.
		 */
		$data = apply_filters( 'incalendar_json_ld', self::event_data( $event_id ), $event_id );

		$json = self::json( $data );
		if ( '' !== $json ) {
			wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
		}
	}

	/**
	 * The structured data of an event.
	 *
	 * @param int $event_id The event.
	 * @return array A schema.org Event; empty when the event has no date.
	 */
	public static function event_data( $event_id ) {
		return self::build( self::facts( $event_id ) );
	}

	/**
	 * A script element holding data as JSON-LD, as WordPress writes an inline script
	 * (wp_get_inline_script_tag()).
	 *
	 * @param mixed $data The data.
	 * @return string '' unless the data is an array, not empty, that JSON can hold.
	 */
	public static function script( $data ) {
		$json = self::json( $data );

		return '' !== $json ? wp_get_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) ) : '';
	}

	/**
	 * Data as the JSON of a JSON-LD script. JSON_HEX_TAG writes "<" and ">" as \u003C and
	 * \u003E, so neither "</script>" nor "<!--" can appear inside the script; a JSON reader
	 * decodes them back. Numbers are written as short as they read (40.8145, not
	 * 40.814500000000002) whatever serialize_precision the host's php.ini sets, and without
	 * changing it: each decimal number is written by number_format(), to seven decimals.
	 *
	 * @param mixed $data The data.
	 * @return string '' unless the data is an array, not empty, that JSON can hold.
	 */
	private static function json( $data ) {
		if ( ! is_array( $data ) || ! $data ) {
			return '';
		}
		$json = wp_json_encode( self::mark_decimals( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		if ( false === $json ) {
			return '';
		}

		return (string) preg_replace( '/"' . preg_quote( self::DECIMAL_MARK, '/' ) . '(-?[0-9]+(?:\.[0-9]+)?)"/', '$1', $json );
	}

	/**
	 * Data with each decimal number as a marked text of its digits, which json() writes back as
	 * a number. A number JSON cannot hold (INF, NAN) is left, so the encoding refuses it.
	 *
	 * @param mixed $value The data, or a value in it.
	 * @return mixed
	 */
	private static function mark_decimals( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $name => $item ) {
				$value[ $name ] = self::mark_decimals( $item );
			}

			return $value;
		}
		if ( ! is_float( $value ) || ! is_finite( $value ) ) {
			return $value;
		}
		$digits = number_format( $value, 7, '.', '' );
		$digits = false !== strpos( $digits, '.' ) ? rtrim( rtrim( $digits, '0' ), '.' ) : $digits;

		return self::DECIMAL_MARK . ( '-0' === $digits ? '0' : $digits );
	}

	/**
	 * What the structured data says of an event, read from the event, the occurrence
	 * its page shows (the next one, else the last), its venue and its organizer. Every
	 * text is plain (text()). No content filter runs: rendering the content here would
	 * use up the status notice and recurse into the event's blocks.
	 *
	 * @param int $event_id The event.
	 * @return array Keys 'name', 'description', 'url', 'image', 'start' and 'end' (site
	 *               time, '' without an occurrence), 'all_day', 'timezone' (the site's),
	 *               'status', 'attendance' ('in_person', 'online' or 'mixed'), 'venue'
	 *               (venue_facts()), 'organizer' (organizer_facts()), 'cost', 'currency' and
	 *               'website'. Never the join link of an online event, which goes to the people
	 *               registered.
	 */
	public static function facts( $event_id ) {
		$occ       = InCalendar_Query::next_occurrence( $event_id );
		$thumbnail = get_the_post_thumbnail_url( $event_id, 'full' );

		return array(
			'name'        => self::text( get_the_title( $event_id ) ),
			'description' => self::text( InCalendar_Views::plain_excerpt( $event_id, 55, '…' ) ),
			'url'         => (string) get_permalink( $event_id ),
			'image'       => $thumbnail ? (string) $thumbnail : '',
			'start'       => $occ ? (string) $occ->start_dt : '',
			'end'         => $occ ? (string) $occ->end_dt : '',
			'all_day'     => $occ ? (bool) $occ->all_day : false,
			'timezone'    => wp_timezone(),
			'status'      => InCalendar_Event_Flags::status( $event_id ),
			'attendance'  => InCalendar_Registration_Meta::attendance( $event_id ),
			'venue'       => self::venue_facts( (int) get_post_meta( $event_id, '_incalendar_venue_id', true ) ),
			'organizer'   => self::organizer_facts( (int) get_post_meta( $event_id, '_incalendar_organizer_id', true ) ),
			'cost'        => (string) get_post_meta( $event_id, '_incalendar_cost', true ),
			'currency'    => (string) incalendar_get_setting( 'currency' ),
			'website'     => (string) get_post_meta( $event_id, '_incalendar_url', true ),
		);
	}

	/**
	 * Whether a venue or organizer is public: published, without a password.
	 *
	 * @param int $post_id The venue or organizer.
	 * @return bool
	 */
	private static function is_public( $post_id ) {
		return 'publish' === get_post_status( $post_id ) && '' === (string) get_post_field( 'post_password', $post_id );
	}

	/**
	 * What the structured data says of a venue. One that is not public gives its name
	 * only: the event's page shows no more of a private or protected venue, and its
	 * address and phone must not reach search engines through the event.
	 *
	 * @param int $venue_id The venue.
	 * @return array|null Keys 'name', and for a public venue 'address' (keys 'street',
	 *                    'locality', 'region', 'postal' and 'country'), 'lat' and 'lng' (as
	 *                    stored), 'phone' and 'url' (its website, else its page); null
	 *                    without a venue.
	 */
	private static function venue_facts( $venue_id ) {
		$place = InCalendar_Views::place( $venue_id );
		if ( ! $place || InCalendar_Post_Types::VENUE !== get_post_type( $venue_id ) ) {
			return null;
		}
		$facts = array( 'name' => self::text( $place['name'] ) );
		if ( ! self::is_public( $venue_id ) ) {
			return $facts;
		}
		$website = (string) get_post_meta( $venue_id, '_incalendar_venue_website', true );

		return array_merge(
			$facts,
			array(
				'address' => array(
					'street'   => self::text( get_post_meta( $venue_id, '_incalendar_venue_address', true ) ),
					'locality' => self::text( get_post_meta( $venue_id, '_incalendar_venue_city', true ) ),
					'region'   => self::text( get_post_meta( $venue_id, '_incalendar_venue_state', true ) ),
					'postal'   => self::text( get_post_meta( $venue_id, '_incalendar_venue_zip', true ) ),
					'country'  => self::text( get_post_meta( $venue_id, '_incalendar_venue_country', true ) ),
				),
				'lat'     => (string) get_post_meta( $venue_id, '_incalendar_venue_lat', true ),
				'lng'     => (string) get_post_meta( $venue_id, '_incalendar_venue_lng', true ),
				'phone'   => self::text( get_post_meta( $venue_id, '_incalendar_venue_phone', true ) ),
				'url'     => '' !== $website ? $website : (string) get_permalink( $venue_id ),
			)
		);
	}

	/**
	 * What the structured data says of an organizer. One that is not public gives its
	 * name only, as a venue does (venue_facts()).
	 *
	 * @param int $organizer_id The organizer.
	 * @return array|null Keys 'name', and for a public organizer 'url' (its website, else
	 *                    its page), 'phone' and 'email' ('' unless valid); null without an
	 *                    organizer.
	 */
	private static function organizer_facts( $organizer_id ) {
		$place = InCalendar_Views::place( $organizer_id );
		if ( ! $place || InCalendar_Post_Types::ORGANIZER !== get_post_type( $organizer_id ) ) {
			return null;
		}
		$facts = array( 'name' => self::text( $place['name'] ) );
		if ( ! self::is_public( $organizer_id ) ) {
			return $facts;
		}
		$website = (string) get_post_meta( $organizer_id, '_incalendar_organizer_website', true );
		$email   = (string) get_post_meta( $organizer_id, '_incalendar_organizer_email', true );

		return array_merge(
			$facts,
			array(
				'url'   => '' !== $website ? $website : (string) get_permalink( $organizer_id ),
				'phone' => self::text( get_post_meta( $organizer_id, '_incalendar_organizer_phone', true ) ),
				'email' => is_email( $email ) ? $email : '',
			)
		);
	}

	/**
	 * The schema.org Event of an event's facts. What is not known is left out: a
	 * description, an image, an end, a place, an organizer, a price, and any empty part
	 * of them. The attendance mode is said with a place: the venue for an event in
	 * person, the event's page (a VirtualPlace) for one online, both for one in
	 * person and online.
	 *
	 * @param array $facts As facts() gives them; a key left out counts as empty.
	 * @return array Empty without a start date.
	 */
	public static function build( array $facts ) {
		$facts    = array_merge(
			array(
				'name'        => '',
				'description' => '',
				'url'         => '',
				'image'       => '',
				'start'       => '',
				'end'         => '',
				'all_day'     => false,
				'timezone'    => null,
				'status'      => 'scheduled',
				'attendance'  => 'in_person',
				'venue'       => null,
				'organizer'   => null,
				'cost'        => '',
				'currency'    => '',
				'website'     => '',
			),
			$facts
		);
		$timezone = $facts['timezone'] instanceof DateTimeZone ? $facts['timezone'] : wp_timezone();
		$start    = self::iso_date( $facts['start'], $facts['all_day'], $timezone );
		if ( '' === $start ) {
			return array();
		}
		$statuses = array(
			'scheduled' => 'https://schema.org/EventScheduled',
			'canceled'  => 'https://schema.org/EventCancelled',
			'postponed' => 'https://schema.org/EventPostponed',
		);

		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Event',
			'name'     => (string) $facts['name'],
		);
		if ( '' !== (string) $facts['description'] ) {
			$data['description'] = (string) $facts['description'];
		}
		$data['url'] = (string) $facts['url'];
		if ( '' !== (string) $facts['image'] ) {
			$data['image'] = (string) $facts['image'];
		}
		$data['startDate'] = $start;
		$end               = self::iso_date( $facts['end'], $facts['all_day'], $timezone );
		if ( '' !== $end ) {
			$data['endDate'] = $end;
		}
		$data['eventStatus'] = isset( $statuses[ $facts['status'] ] ) ? $statuses[ $facts['status'] ] : $statuses['scheduled'];

		// How to attend: at the venue, online at the event's page (a VirtualPlace), or both.
		$virtual = array(
			'@type' => 'VirtualPlace',
			'url'   => (string) $facts['url'],
		);
		if ( 'online' === $facts['attendance'] ) {
			$data['eventAttendanceMode'] = 'https://schema.org/OnlineEventAttendanceMode';
			$data['location']            = $virtual;
		} elseif ( 'mixed' === $facts['attendance'] ) {
			$data['eventAttendanceMode'] = 'https://schema.org/MixedEventAttendanceMode';
			$data['location']            = is_array( $facts['venue'] ) ? array( self::location( $facts['venue'] ), $virtual ) : $virtual;
		} elseif ( is_array( $facts['venue'] ) ) {
			$data['eventAttendanceMode'] = 'https://schema.org/OfflineEventAttendanceMode';
			$data['location']            = self::location( $facts['venue'] );
		}
		if ( is_array( $facts['organizer'] ) ) {
			$data['organizer'] = self::organization( $facts['organizer'] );
		}
		$price = self::price( $facts['cost'] );
		if ( null !== $price ) {
			// The offer links to the event's own website, else to its page.
			$data['offers'] = self::filled(
				array(
					'@type'         => 'Offer',
					'price'         => $price,
					'priceCurrency' => (string) $facts['currency'],
					'url'           => '' !== (string) $facts['website'] ? (string) $facts['website'] : (string) $facts['url'],
				)
			);
		}

		return $data;
	}

	/**
	 * A venue as a schema.org Place: its address only with a part of it, its
	 * coordinates only when both are numbers.
	 *
	 * @param array $venue As venue_facts() gives it.
	 * @return array
	 */
	private static function location( array $venue ) {
		$venue   = array_merge(
			array(
				'name'    => '',
				'address' => array(),
				'lat'     => '',
				'lng'     => '',
				'phone'   => '',
				'url'     => '',
			),
			$venue
		);
		$address = array_merge(
			array(
				'street'   => '',
				'locality' => '',
				'region'   => '',
				'postal'   => '',
				'country'  => '',
			),
			(array) $venue['address']
		);

		$place = self::filled(
			array(
				'@type' => 'Place',
				'name'  => (string) $venue['name'],
			)
		);
		$parts = self::filled(
			array(
				'streetAddress'   => (string) $address['street'],
				'addressLocality' => (string) $address['locality'],
				'addressRegion'   => (string) $address['region'],
				'postalCode'      => (string) $address['postal'],
				'addressCountry'  => (string) $address['country'],
			)
		);
		if ( $parts ) {
			$place['address'] = array_merge( array( '@type' => 'PostalAddress' ), $parts );
		}
		if ( is_numeric( $venue['lat'] ) && is_numeric( $venue['lng'] ) ) {
			$place['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $venue['lat'],
				'longitude' => (float) $venue['lng'],
			);
		}

		return array_merge(
			$place,
			self::filled(
				array(
					'telephone' => (string) $venue['phone'],
					'url'       => (string) $venue['url'],
				)
			)
		);
	}

	/**
	 * An organizer as a schema.org Organization, without the parts that are empty.
	 *
	 * @param array $organizer As organizer_facts() gives it.
	 * @return array
	 */
	private static function organization( array $organizer ) {
		$organizer = array_merge(
			array(
				'name'  => '',
				'url'   => '',
				'phone' => '',
				'email' => '',
			),
			$organizer
		);

		return self::filled(
			array(
				'@type'     => 'Organization',
				'name'      => (string) $organizer['name'],
				'url'       => (string) $organizer['url'],
				'telephone' => (string) $organizer['phone'],
				'email'     => (string) $organizer['email'],
			)
		);
	}

	/**
	 * Values without the empty ones: schema.org data leaves out what is not known.
	 *
	 * @param array $values Values by key.
	 * @return array The same, without '' and null.
	 */
	private static function filled( array $values ) {
		return array_filter(
			$values,
			function ( $value ) {
				return '' !== $value && null !== $value;
			}
		);
	}

	/**
	 * A date of an occurrence as schema.org reads it: an all-day one as the date alone
	 * (Google advises against a midnight that stands for the whole day), any other with
	 * the time and the site's offset from UTC.
	 *
	 * @param string       $datetime Site time, 'Y-m-d H:i:s'.
	 * @param bool         $all_day  Whether the occurrence lasts the whole day.
	 * @param DateTimeZone $timezone The site's timezone.
	 * @return string ISO 8601; '' unless the value starts with a date.
	 */
	public static function iso_date( $datetime, $all_day, DateTimeZone $timezone ) {
		$datetime = (string) $datetime;
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', $datetime ) ) {
			return '';
		}
		if ( $all_day ) {
			return substr( $datetime, 0, 10 );
		}

		try {
			return ( new DateTimeImmutable( $datetime, $timezone ) )->format( 'c' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * The price search engines read in an event's cost: 0 when the cost says it is free,
	 * else the lowest number in it, as Google asks for the lowest price. "10–25 €" is 10,
	 * "$1,250.00" and "1.250,00 €" are 1250, "10,50 €" is 10.5.
	 *
	 * @param string $cost The cost, as entered.
	 * @return int|float|null An integer when whole, else rounded to two decimals; null for
	 *                        a cost without a number, such as "Donation".
	 */
	public static function price( $cost ) {
		$cost = trim( (string) $cost );
		if ( '' === $cost ) {
			return null;
		}

		// "Free" as a whole word, in English or translated: "Freedom Fest $5" is not free.
		foreach ( array_unique( array( 'free', _x( 'Free', 'cost of an event', 'incalendar' ) ) ) as $word ) {
			if ( 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/iu', $cost ) ) {
				return 0;
			}
		}

		if ( ! preg_match_all( '/\d[\d.,]*/', $cost, $matches ) ) {
			return null;
		}
		$numbers = array();
		foreach ( $matches[0] as $written ) {
			$numbers[] = self::number( $written );
		}
		$lowest = round( min( $numbers ), 2 );

		return floor( $lowest ) === $lowest ? (int) $lowest : $lowest;
	}

	/**
	 * A number as a cost writes it, with its thousands separators and its decimal point.
	 * With both a dot and a comma, the last one is the decimal point. With one kind, a
	 * lone separator before exactly three digits, or several of them, group thousands
	 * ("1,250", "1.250.000"); a lone one before other counts is the decimal point ("10,50").
	 *
	 * @param string $written Digits, dots and commas, starting with a digit.
	 * @return float
	 */
	private static function number( $written ) {
		$written = rtrim( $written, '.,' );
		$dot     = strrpos( $written, '.' );
		$comma   = strrpos( $written, ',' );
		if ( false !== $dot && false !== $comma ) {
			$point = max( $dot, $comma );
		} elseif ( false !== $dot || false !== $comma ) {
			$point = false !== $dot ? $dot : $comma;
			if ( 1 !== substr_count( $written, $written[ $point ] ) || 3 === strlen( $written ) - $point - 1 ) {
				$point = false;
			}
		} else {
			$point = false;
		}

		if ( false === $point ) {
			return (float) str_replace( array( '.', ',' ), '', $written );
		}

		return (float) ( str_replace( array( '.', ',' ), '', substr( $written, 0, $point ) ) . '.' . substr( $written, $point + 1 ) );
	}

	/**
	 * Plain text for the structured data: no tags, entities decoded (the curly quotes and
	 * dashes WordPress puts in titles among them), and every run of spaces, non-breaking
	 * ones included, made one space.
	 *
	 * @param string $html Text that may hold tags and entities.
	 * @return string
	 */
	public static function text( $html ) {
		$text  = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );

		return trim( null === $clean ? $text : $clean );
	}
}
