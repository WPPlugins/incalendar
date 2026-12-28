<?php
/**
 * An event's registration and attendance settings.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings an event keeps for registration and attendance, as post meta,
 * absent while they say nothing:
 *
 * - _incalendar_registration: '1' while the event takes registrations.
 * - _incalendar_registration_scope: 'series' when a repeating event takes one
 *   registration for all its dates ('date', each date, is the default). The
 *   first registration fixes it: another scope would leave it without a date.
 * - _incalendar_registration_capacity: the seats of each date or of the series, as
 *   digits; absent for no limit. Kept as text, so the editor's empty field
 *   stays "no limit" and never becomes 0.
 * - _incalendar_registration_max: the most seats one registration takes, 1 to 50 (10).
 * - _incalendar_registration_close_hours: how long before each date's start it
 *   closes, 0 to 720 hours (0).
 * - _incalendar_attendance: 'online' or 'mixed' ('in_person' is the default);
 *   "online" below means either.
 * - _incalendar_join_url, _incalendar_join_notes: how to join an online event. REST gives
 *   them only to a user who can edit the event (InCalendar_Blocks::protect_rest_meta()).
 * - _incalendar_join_visibility: 'registered' or 'everyone'; absent, the people
 *   registered while the event's own "Take registrations" is on or it has
 *   registrations, else everyone. Neither editor stores that default: a menu
 *   left as it showed it stores nothing, so it follows the toggle.
 *
 * The classic Event Details box edits them in a table after the flags', the
 * editor in its sixth panel, "Registration"; both save through write(). The
 * registration fields belong to the Registration part: a site that turns it
 * off sees none of them and keeps what they hold. The attendance fields stay.
 */
class InCalendar_Registration_Meta {

	const ENABLED          = '_incalendar_registration';
	const SCOPE            = '_incalendar_registration_scope';
	const CAPACITY         = '_incalendar_registration_capacity';
	const MAX              = '_incalendar_registration_max';
	const CLOSE_HOURS      = '_incalendar_registration_close_hours';
	const ATTENDANCE       = '_incalendar_attendance';
	const JOIN_URL         = '_incalendar_join_url';
	const JOIN_NOTES       = '_incalendar_join_notes';
	const JOIN_VISIBILITY  = '_incalendar_join_visibility';
	const JOIN_KEYS        = array( self::JOIN_URL, self::JOIN_NOTES );
	const DEFAULT_MAX      = 10;
	const MOST_SEATS       = 50;
	const MOST_CLOSE_HOURS = 720;
	const PART             = 'event-registration';
	// Whether the event sells tickets: '1' written by the add-on that sells them whenever its ticket
	// types are saved, removed with the last active one. Not in the REST API.
	const SELLS_META       = '_incalendar_sells_tickets';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
		add_action( 'admin_notices', array( __CLASS__, 'removed_notice' ) );
	}

	/**
	 * How the keys are registered for REST. InCalendar_Blocks::register_meta() adds 'single',
	 * 'show_in_rest' and its auth callback. No enum in any schema: the editor's empty values
	 * are cleaned by the sanitizers, never refused.
	 *
	 * @return array Arguments of register_post_meta() by key.
	 */
	public static function rest_meta() {
		return array(
			self::ENABLED         => array(
				'type'    => 'boolean',
				'default' => false,
			),
			self::SCOPE           => array(
				'type'              => 'string',
				'default'           => 'date',
				'sanitize_callback' => array( __CLASS__, 'sanitize_scope' ),
			),
			self::CAPACITY        => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_capacity' ),
			),
			self::MAX             => array(
				'type'              => 'integer',
				'default'           => self::DEFAULT_MAX,
				'sanitize_callback' => array( __CLASS__, 'sanitize_max' ),
			),
			self::CLOSE_HOURS     => array(
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => array( __CLASS__, 'sanitize_close_hours' ),
			),
			self::ATTENDANCE      => array(
				'type'              => 'string',
				'default'           => 'in_person',
				'sanitize_callback' => array( __CLASS__, 'sanitize_attendance' ),
			),
			self::JOIN_URL        => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_join_url' ),
			),
			self::JOIN_NOTES      => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_join_notes' ),
			),
			self::JOIN_VISIBILITY => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_join_visibility' ),
			),
		);
	}

	/**
	 * "Take registrations" as stored.
	 *
	 * @param mixed $value Raw value.
	 * @return string '1' for a true value, else ''.
	 */
	public static function sanitize_enabled( $value ) {
		return ( is_scalar( $value ) && (bool) $value ) ? '1' : '';
	}

	/**
	 * "Registrations are for" as stored.
	 *
	 * @param mixed $value Raw value.
	 * @return string 'series' or 'date'.
	 */
	public static function sanitize_scope( $value ) {
		return 'series' === $value ? 'series' : 'date';
	}

	/**
	 * The capacity as stored: digits, or '' for no limit. An empty field, or anything that is
	 * not a number of seats, is no limit, never 0, which would close every date.
	 *
	 * @param mixed $value Raw value.
	 * @return string '' for no limit; '0' takes no seats.
	 */
	public static function sanitize_capacity( $value ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( is_bool( $value ) || ! is_numeric( $value ) || (float) $value < 0 ) {
			return '';
		}

		return (string) absint( $value );
	}

	/**
	 * The most seats one registration takes.
	 *
	 * @param mixed $value Raw value.
	 * @return int 1 to 50; 10 for 0, empty or anything that is not a number.
	 */
	public static function sanitize_max( $value ) {
		$max = is_numeric( $value ) ? (int) $value : 0;

		return $max < 1 ? self::DEFAULT_MAX : min( self::MOST_SEATS, $max );
	}

	/**
	 * How many hours before each start registration closes.
	 *
	 * @param mixed $value Raw value.
	 * @return int 0 to 720.
	 */
	public static function sanitize_close_hours( $value ) {
		return is_numeric( $value ) ? max( 0, min( self::MOST_CLOSE_HOURS, (int) $value ) ) : 0;
	}

	/**
	 * How people attend.
	 *
	 * @param mixed $value Raw value.
	 * @return string 'in_person', 'online' or 'mixed'.
	 */
	public static function sanitize_attendance( $value ) {
		return in_array( $value, array( 'online', 'mixed' ), true ) ? $value : 'in_person';
	}

	/**
	 * The join link: a web address.
	 *
	 * @param mixed $value Raw value.
	 * @return string '' for anything but an http or https address.
	 */
	public static function sanitize_join_url( $value ) {
		return is_string( $value ) ? esc_url_raw( trim( $value ), array( 'http', 'https' ) ) : '';
	}

	/**
	 * The join instructions: plain text with its line breaks, 1,000 characters at most.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_join_notes( $value ) {
		return is_scalar( $value ) ? mb_substr( sanitize_textarea_field( (string) $value ), 0, 1000 ) : '';
	}

	/**
	 * Who sees the join link, as stored.
	 *
	 * @param mixed $value Raw value.
	 * @return string 'registered', 'everyone', or '' when it was not chosen.
	 */
	public static function sanitize_join_visibility( $value ) {
		return in_array( $value, array( 'registered', 'everyone' ), true ) ? $value : '';
	}

	/**
	 * Whether the event's "Take registrations" is on.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function is_enabled( $event_id ) {
		return '1' === (string) get_post_meta( $event_id, self::ENABLED, true );
	}

	/**
	 * Whether the event takes registrations now: the tables exist, it is on, and the site has
	 * not turned the Registration part off.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function takes_registrations( $event_id ) {
		return InCalendar_Install::registrations_ready() && self::is_enabled( $event_id ) && ! InCalendar_Blocks::is_off( self::PART );
	}

	/**
	 * Whether the event sells tickets: its marker (SELLS_META), which the add-on that sells them
	 * keeps, and which the filter incalendar_event_sells_tickets may answer instead. An event that
	 * sells tickets takes no plain registration: with nobody selling them, it is closed.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function sells_tickets( $event_id ) {
		/**
		 * Filters whether an event sells tickets.
		 *
		 * @param bool $sells    Whether its marker says so.
		 * @param int  $event_id The event.
		 */
		$marked = '1' === (string) get_post_meta( $event_id, self::SELLS_META, true );
		$sells  = apply_filters( 'incalendar_event_sells_tickets', $marked, (int) $event_id );

		// Only a yes or a no counts: any other answer is the marker's.
		return is_bool( $sells ) ? $sells : $marked;
	}

	/**
	 * Whether the event has more than one date: its rule repeats, or adds dates.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function is_repeating( $event_id ) {
		$rule = wp_parse_args( (array) get_post_meta( $event_id, '_incalendar_recurrence', true ), InCalendar_Recurrence::rule_defaults() );

		return 'none' !== $rule['freq'] || ! empty( $rule['dates'] );
	}

	/**
	 * What the event's registrations are for: the scope its registrations fixed; each date for
	 * an event with one; else the one chosen.
	 *
	 * @param int         $event_id The event.
	 * @param string|null $locked   The scope its registrations fixed, when read already
	 *                              (InCalendar_Registration_Store::locked_scope()); null to read it.
	 * @return string 'date' or 'series'.
	 */
	public static function scope( $event_id, $locked = null ) {
		if ( InCalendar_Install::registrations_ready() ) {
			$locked = null === $locked ? InCalendar_Registration_Store::locked_scope( $event_id ) : (string) $locked;
			if ( '' !== $locked ) {
				return $locked;
			}
		}
		if ( ! self::is_repeating( $event_id ) ) {
			return 'date';
		}

		return self::sanitize_scope( get_post_meta( $event_id, self::SCOPE, true ) );
	}

	/**
	 * The seats of each date, or of the series.
	 *
	 * @param int $event_id The event.
	 * @return int|null Null for no limit.
	 */
	public static function capacity( $event_id ) {
		$capacity = self::sanitize_capacity( get_post_meta( $event_id, self::CAPACITY, true ) );

		return '' === $capacity ? null : (int) $capacity;
	}

	/**
	 * The most seats one registration takes.
	 *
	 * @param int $event_id The event.
	 * @return int
	 */
	public static function max_seats( $event_id ) {
		return self::sanitize_max( get_post_meta( $event_id, self::MAX, true ) );
	}

	/**
	 * How many hours before each start registration closes.
	 *
	 * @param int $event_id The event.
	 * @return int
	 */
	public static function close_hours( $event_id ) {
		return self::sanitize_close_hours( get_post_meta( $event_id, self::CLOSE_HOURS, true ) );
	}

	/**
	 * How people attend the event.
	 *
	 * @param int $event_id The event.
	 * @return string 'in_person', 'online' or 'mixed'.
	 */
	public static function attendance( $event_id ) {
		return self::sanitize_attendance( get_post_meta( $event_id, self::ATTENDANCE, true ) );
	}

	/**
	 * Whether people attend online: an online event, or one in person and online.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function is_online( $event_id ) {
		return 'in_person' !== self::attendance( $event_id );
	}

	/**
	 * The address that opens the online event.
	 *
	 * @param int $event_id The event.
	 * @return string
	 */
	public static function join_url( $event_id ) {
		return self::sanitize_join_url( get_post_meta( $event_id, self::JOIN_URL, true ) );
	}

	/**
	 * How to join the online event, as plain text.
	 *
	 * @param int $event_id The event.
	 * @return string
	 */
	public static function join_notes( $event_id ) {
		return (string) get_post_meta( $event_id, self::JOIN_NOTES, true );
	}

	/**
	 * Who sees the join link: the one chosen, else the people registered while the event's own
	 * "Take registrations" is on or it has registrations, and everyone only for an event that
	 * never took any. Neither the site's switches (the Registration part turned off, the tables
	 * not made yet) nor "Take registrations" turned off to close registration publish a link
	 * the people registered were sent for themselves.
	 *
	 * @param int $event_id The event.
	 * @return string 'registered' or 'everyone'.
	 */
	public static function join_visibility( $event_id ) {
		$visibility = self::sanitize_join_visibility( get_post_meta( $event_id, self::JOIN_VISIBILITY, true ) );
		if ( '' !== $visibility ) {
			return $visibility;
		}
		if ( self::is_enabled( $event_id ) || ( InCalendar_Install::registrations_ready() && InCalendar_Registration_Store::has_registrations( $event_id ) ) ) {
			return 'registered';
		}

		return 'everyone';
	}

	/**
	 * Whether the event's page shows the join link: an online event with one, for everyone.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function join_is_public( $event_id ) {
		return self::is_online( $event_id ) && '' !== self::join_url( $event_id ) && 'everyone' === self::join_visibility( $event_id );
	}

	/**
	 * The labels of the attendance menu.
	 *
	 * @return array Label by value.
	 */
	public static function attendance_options() {
		return array(
			'in_person' => __( 'In person', 'incalendar' ),
			'online'    => __( 'Online', 'incalendar' ),
			'mixed'     => __( 'In person and online', 'incalendar' ),
		);
	}

	/**
	 * The site's time zone at a time, as an online event shows it beside its times.
	 *
	 * @param string $site_datetime 'Y-m-d H:i:s' in site time.
	 * @return string 'EDT', 'CEST', or an offset such as '+02:00'; '' for a value that is no time.
	 */
	public static function zone( $site_datetime ) {
		try {
			$date = new DateTimeImmutable( (string) $site_datetime, wp_timezone() );
		} catch ( Exception $e ) {
			return '';
		}

		return self::zone_name( $date->format( 'T' ), $date->getOffset() );
	}

	/**
	 * How a zone is written beside a time: its abbreviation, or, for a zone without one (a
	 * "UTC+2" setting, or one such as São Paulo's), its offset, "+02:00", where PHP would write
	 * "GMT+0200" or "-03".
	 *
	 * @param string $abbreviation The zone's abbreviation, as PHP gives it.
	 * @param int    $offset       Its offset from UTC, in seconds.
	 * @return string
	 */
	private static function zone_name( $abbreviation, $offset ) {
		if ( preg_match( '/^[A-Za-z]+$/', (string) $abbreviation ) ) {
			return (string) $abbreviation;
		}
		$offset = (int) $offset;

		return sprintf( '%s%02d:%02d', $offset < 0 ? '-' : '+', intdiv( abs( $offset ), HOUR_IN_SECONDS ), intdiv( abs( $offset ) % HOUR_IN_SECONDS, MINUTE_IN_SECONDS ) );
	}

	/**
	 * The site's time zone from a year ago to five years ahead, for the editor's previews of an
	 * online event's times: each change of its offset, and how zone() writes it from then on.
	 *
	 * @return array[] Each 'from' (UTC timestamp), 'offset' (seconds) and 'zone' ('EDT', or
	 *                 '+02:00'), in order; one from 0 for a zone that never changes.
	 */
	public static function zones() {
		$now         = InCalendar_Registration_Dates::now();
		$timezone    = wp_timezone();
		$transitions = $timezone->getTransitions( $now - YEAR_IN_SECONDS, $now + 5 * YEAR_IN_SECONDS );
		if ( ! is_array( $transitions ) || ! $transitions ) {
			// A fixed offset ("UTC+2") has no transitions: it is the same at every time.
			$date = new DateTimeImmutable( '@' . $now );
			$date = $date->setTimezone( $timezone );

			return array(
				array(
					'from'   => 0,
					'offset' => $date->getOffset(),
					'zone'   => self::zone_name( $date->format( 'T' ), $date->getOffset() ),
				),
			);
		}
		$zones = array();
		foreach ( $transitions as $transition ) {
			$zones[] = array(
				'from'   => (int) $transition['ts'],
				'offset' => (int) $transition['offset'],
				'zone'   => self::zone_name( $transition['abbr'], $transition['offset'] ),
			);
		}

		return $zones;
	}

	/**
	 * What a registration is for: "October 20, 7:00 PM", with the time zone for an online
	 * event ("October 20, 7:00 PM EDT"), or the series ("For all 8 dates, October 20 to December 8").
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start, '' for the series.
	 * @param bool   $all_day  Whether the date has no time.
	 * @return string
	 */
	public static function date_label( $event_id, $key, $all_day = false ) {
		if ( '' === (string) $key ) {
			return InCalendar_Registration_Dates::series_label( $event_id );
		}
		$label = InCalendar_Registration_Dates::label( $key, $all_day );
		if ( ! $all_day && '' !== $label && self::is_online( $event_id ) ) {
			$label .= ' ' . self::zone( $key );
		}

		return $label;
	}

	/**
	 * An event's date and time as its page shows them, with the time zone for an online event,
	 * whose people may be anywhere.
	 *
	 * @param int    $event_id The event.
	 * @param string $start_dt Start, 'Y-m-d H:i:s' in site time.
	 * @param string $end_dt   End, 'Y-m-d H:i:s' in site time.
	 * @param bool   $all_day  Whether it lasts whole days.
	 * @return string
	 */
	public static function when( $event_id, $start_dt, $end_dt, $all_day ) {
		$when = InCalendar_Query::format_range( $start_dt, $end_dt, $all_day );
		if ( ! $all_day && self::is_online( $event_id ) ) {
			$when .= ' ' . self::zone( $start_dt );
		}

		return $when;
	}

	/**
	 * Writes the values given, and only those, through their sanitizers, leaving no meta that
	 * says nothing. A scope the event's registrations fixed is written as fixed.
	 *
	 * @param int   $event_id The event.
	 * @param array $values   Any of 'registration', 'scope', 'capacity', 'max', 'close_hours',
	 *                        'attendance', 'join_url', 'join_notes', 'join_visibility'.
	 */
	public static function write( $event_id, array $values ) {
		if ( array_key_exists( 'scope', $values ) && InCalendar_Install::registrations_ready() ) {
			$locked = InCalendar_Registration_Store::locked_scope( $event_id );
			if ( '' !== $locked ) {
				$values['scope'] = $locked;
			}
		}

		// The key, the sanitizer and the value that says nothing, of each field.
		$fields = array(
			'registration'    => array( self::ENABLED, 'sanitize_enabled', '' ),
			'scope'           => array( self::SCOPE, 'sanitize_scope', 'date' ),
			'capacity'        => array( self::CAPACITY, 'sanitize_capacity', '' ),
			'max'             => array( self::MAX, 'sanitize_max', self::DEFAULT_MAX ),
			'close_hours'     => array( self::CLOSE_HOURS, 'sanitize_close_hours', 0 ),
			'attendance'      => array( self::ATTENDANCE, 'sanitize_attendance', 'in_person' ),
			'join_url'        => array( self::JOIN_URL, 'sanitize_join_url', '' ),
			'join_notes'      => array( self::JOIN_NOTES, 'sanitize_join_notes', '' ),
			'join_visibility' => array( self::JOIN_VISIBILITY, 'sanitize_join_visibility', '' ),
		);
		foreach ( $fields as $name => $field ) {
			if ( ! array_key_exists( $name, $values ) ) {
				continue;
			}
			$value = call_user_func( array( __CLASS__, $field[1] ), $values[ $name ] );
			if ( $field[2] === $value ) {
				delete_post_meta( $event_id, $field[0] );
			} else {
				update_post_meta( $event_id, $field[0], $value );
			}
		}
	}

	/**
	 * Saves the classic box's fields. InCalendar_Meta::save_event() checked the nonce and the
	 * capability, and calls this before the occurrences are built.
	 *
	 * @param int $event_id The event.
	 */
	public static function save_posted( $event_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- save_event() verified the nonce.
		$values = array(
			'attendance'      => isset( $_POST['incalendar_attendance'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_attendance'] ) ) : '',
			'join_url'        => isset( $_POST['incalendar_join_url'] ) ? esc_url_raw( wp_unslash( $_POST['incalendar_join_url'] ), array( 'http', 'https' ) ) : '',
			'join_notes'      => isset( $_POST['incalendar_join_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['incalendar_join_notes'] ) ) : '',
			'join_visibility' => isset( $_POST['incalendar_join_visibility'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_join_visibility'] ) ) : '',
		);
		// A menu left as it showed the default stores nothing, so the default goes on following
		// "Take registrations" (join_visibility()), as in the editor.
		$shown = isset( $_POST['incalendar_join_visibility_shown'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_join_visibility_shown'] ) ) : '';
		if ( '' !== $shown && $shown === $values['join_visibility'] && '' === self::sanitize_join_visibility( get_post_meta( $event_id, self::JOIN_VISIBILITY, true ) ) ) {
			$values['join_visibility'] = '';
		}
		// The registration fields were not shown while the part is off: what they hold is kept.
		if ( ! InCalendar_Blocks::is_off( self::PART ) ) {
			$values['registration'] = ! empty( $_POST['incalendar_registration'] );
			$values['scope']        = isset( $_POST['incalendar_registration_scope'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_registration_scope'] ) ) : 'date';
			$values['capacity']     = isset( $_POST['incalendar_registration_capacity'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_registration_capacity'] ) ) : '';
			$values['max']          = isset( $_POST['incalendar_registration_max'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_registration_max'] ) ) : '';
			$values['close_hours']  = isset( $_POST['incalendar_registration_close_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_registration_close_hours'] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::write( $event_id, $values );

		// The capacity goes to the dates' rows: one lowered below the seats taken closes registration.
		if ( InCalendar_Install::registrations_ready() ) {
			InCalendar_Registration_Store::sync_capacity( $event_id, self::capacity( $event_id ) );
		}
	}

	/**
	 * After a REST save: writes the stored values again, which clears the empty ones the editor
	 * sends and puts back a scope the registrations fixed, then gives the dates' rows the capacity.
	 *
	 * @param int $event_id The event.
	 */
	public static function normalize( $event_id ) {
		$keys = array(
			'registration'    => self::ENABLED,
			'scope'           => self::SCOPE,
			'capacity'        => self::CAPACITY,
			'max'             => self::MAX,
			'close_hours'     => self::CLOSE_HOURS,
			'attendance'      => self::ATTENDANCE,
			'join_url'        => self::JOIN_URL,
			'join_notes'      => self::JOIN_NOTES,
			'join_visibility' => self::JOIN_VISIBILITY,
		);
		$values = array();
		foreach ( $keys as $name => $key ) {
			$values[ $name ] = get_post_meta( $event_id, $key, true );
		}
		self::write( $event_id, $values );

		if ( InCalendar_Install::registrations_ready() ) {
			InCalendar_Registration_Store::sync_capacity( $event_id, self::capacity( $event_id ) );
		}
	}

	/**
	 * How full the event is, for the team: the next date (or the series), its seats taken and
	 * its capacity.
	 *
	 * @param int   $event_id The event.
	 * @param array $known    What a list read already for many events at once, so it is not
	 *                        read again: 'locked' (the scope its registrations fixed, ''
	 *                        without any), 'next' (the next date, else the last; null without
	 *                        dates) and 'rows' (its capacity rows read, by key). Each is read
	 *                        here when left out.
	 * @return array 'key' ('' for the series, the next date's start, null without dates),
	 *               'label', 'taken' (int; 0 before the tables exist, without a query),
	 *               'capacity' (int or null), 'overbooked' (the seats taken beyond the capacity).
	 */
	public static function summary( $event_id, array $known = array() ) {
		$key   = null;
		$label = '';
		if ( 'series' === self::scope( $event_id, array_key_exists( 'locked', $known ) ? $known['locked'] : null ) ) {
			$key   = '';
			$label = __( 'All dates', 'incalendar' );
		} else {
			$next = array_key_exists( 'next', $known ) ? $known['next'] : InCalendar_Query::next_occurrence( $event_id );
			if ( $next ) {
				$key   = (string) $next->start_dt;
				$label = self::date_label( $event_id, $key, (bool) $next->all_day );
			}
		}

		$taken = 0;
		if ( null !== $key && InCalendar_Install::registrations_ready() ) {
			if ( isset( $known['rows'] ) ) {
				$row = isset( $known['rows'][ $key ] ) ? $known['rows'][ $key ] : null;
			} else {
				$row = InCalendar_Registration_Store::capacity_row( $event_id, $key );
			}
			$taken = $row ? (int) $row->taken : 0;
		}
		$capacity = self::capacity( $event_id );

		return array(
			'key'        => $key,
			'label'      => $label,
			'taken'      => $taken,
			'capacity'   => $capacity,
			'overbooked' => ( null !== $capacity && $taken > $capacity ) ? $taken - $capacity : 0,
		);
	}

	/**
	 * The seats taken, as the team reads them: "12 of 40 taken", or "12 taken" without a limit.
	 *
	 * @param int      $taken    Seats taken.
	 * @param int|null $capacity Capacity, null for no limit.
	 * @return string
	 */
	public static function taken_text( $taken, $capacity ) {
		if ( null === $capacity ) {
			/* translators: %d: seats taken. */
			return sprintf( _n( '%d taken', '%d taken', (int) $taken, 'incalendar' ), (int) $taken );
		}

		/* translators: 1: seats taken, 2: the capacity. */
		return sprintf( _n( '%1$d of %2$d taken', '%1$d of %2$d taken', (int) $taken, 'incalendar' ), (int) $taken, (int) $capacity );
	}

	/**
	 * The seats taken beyond the capacity, as the team reads them: "Overbooked by 2".
	 *
	 * @param int $seats Seats taken beyond the capacity.
	 * @return string
	 */
	public static function overbooked_text( $seats ) {
		/* translators: %d: seats taken beyond the capacity. */
		return sprintf( _n( 'Overbooked by %d', 'Overbooked by %d', (int) $seats, 'incalendar' ), (int) $seats );
	}

	/**
	 * The attendees screen of an event, at one of its dates.
	 *
	 * @param int         $event_id The event.
	 * @param string|null $key      A date's key; '' or null for the screen's own choice.
	 * @return string
	 */
	public static function attendees_url( $event_id, $key = null ) {
		$url = admin_url( 'edit.php?post_type=incalendar_event&page=incalendar-attendees&event=' . (int) $event_id );
		if ( is_string( $key ) && '' !== $key ) {
			$url .= '&incalendar_date=' . rawurlencode( $key );
		}

		return $url;
	}

	/**
	 * The warning of a date removed while people are registered for it.
	 *
	 * @param int    $people How many.
	 * @param string $key    The date's start.
	 * @return string "3 people are registered for October 20, a date this event no longer has."
	 */
	public static function removed_text( $people, $key ) {
		return sprintf(
			/* translators: 1: number of people, 2: a date, as "October 20". */
			_n( '%1$d person is registered for %2$s, a date this event no longer has.', '%1$d people are registered for %2$s, a date this event no longer has.', (int) $people, 'incalendar' ),
			(int) $people,
			InCalendar_Registration_Dates::label( $key, true )
		);
	}

	/**
	 * The classic Event Details box's registration and attendance fields, in a table of their
	 * own after the flags' rows. The registration rows show while the Registration part is on;
	 * the attendance rows always. The count of seats taken shows once the tables exist; before,
	 * nothing here reads them. An event that sells tickets says, above the table, why its
	 * registration is closed while the add-on that sells them is not active.
	 *
	 * @param int $event_id The event.
	 */
	public static function render_box( $event_id ) {
		$event_id   = (int) $event_id;
		$part_on    = ! InCalendar_Blocks::is_off( self::PART );
		$ready      = InCalendar_Install::registrations_ready();
		$locked     = $ready ? InCalendar_Registration_Store::locked_scope( $event_id ) : '';
		$taking     = self::is_enabled( $event_id );
		$scope      = '' !== $locked ? $locked : self::sanitize_scope( get_post_meta( $event_id, self::SCOPE, true ) );
		$attendance = self::attendance( $event_id );
		$summary    = ( $ready && $part_on ) ? self::summary( $event_id ) : null;
		$visibility = self::join_visibility( $event_id );
		$chosen     = '' !== self::sanitize_join_visibility( get_post_meta( $event_id, self::JOIN_VISIBILITY, true ) );
		?>
		<h3 class="incalendar-registration-title"><?php esc_html_e( 'Registration and attendance', 'incalendar' ); ?></h3>
		<?php if ( ! InCalendar_Registration_Store::tickets_active() && self::sells_tickets( $event_id ) ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html( InCalendar_Attendees_Rest::frozen_text() ); ?></p></div>
		<?php endif; ?>
		<table class="form-table incalendar-meta-table incalendar-registration-table" role="presentation">
			<?php if ( $part_on ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Registration', 'incalendar' ); ?></th>
				<td>
					<label><input type="checkbox" id="incalendar_registration" name="incalendar_registration" value="1" <?php checked( $taking ); ?>> <?php esc_html_e( 'Take registrations', 'incalendar' ); ?></label>
				</td>
			</tr>
			<tr class="incalendar-registration-row incalendar-registration-scope-row"<?php echo ( $taking && self::is_repeating( $event_id ) ) ? '' : ' hidden'; ?>>
				<th scope="row"><label for="incalendar_registration_scope"><?php esc_html_e( 'Registrations are for', 'incalendar' ); ?></label></th>
				<td>
					<select id="incalendar_registration_scope" name="incalendar_registration_scope"<?php echo '' !== $locked ? ' disabled aria-describedby="incalendar_registration_scope-description"' : ''; ?>>
						<option value="date" <?php selected( $scope, 'date' ); ?>><?php esc_html_e( 'Each date', 'incalendar' ); ?></option>
						<option value="series" <?php selected( $scope, 'series' ); ?>><?php esc_html_e( 'The whole series', 'incalendar' ); ?></option>
					</select>
					<?php if ( '' !== $locked ) : ?>
					<p class="description" id="incalendar_registration_scope-description"><?php esc_html_e( 'This event has registrations, which keep this choice.', 'incalendar' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr class="incalendar-registration-row"<?php echo $taking ? '' : ' hidden'; ?>>
				<th scope="row"><label for="incalendar_registration_capacity"><?php esc_html_e( 'Capacity', 'incalendar' ); ?></label></th>
				<td>
					<input type="number" id="incalendar_registration_capacity" name="incalendar_registration_capacity" min="0" step="1" value="<?php echo esc_attr( self::sanitize_capacity( get_post_meta( $event_id, self::CAPACITY, true ) ) ); ?>" class="small-text" placeholder="<?php esc_attr_e( 'No limit', 'incalendar' ); ?>" aria-describedby="incalendar_registration_capacity-description">
					<p class="description" id="incalendar_registration_capacity-description"><?php esc_html_e( 'Seats for each date, or for the whole series. Leave it empty for no limit.', 'incalendar' ); ?></p>
				</td>
			</tr>
			<tr class="incalendar-registration-row"<?php echo $taking ? '' : ' hidden'; ?>>
				<th scope="row"><label for="incalendar_registration_max"><?php esc_html_e( 'Most seats per registration', 'incalendar' ); ?></label></th>
				<td>
					<input type="number" id="incalendar_registration_max" name="incalendar_registration_max" min="1" max="<?php echo esc_attr( self::MOST_SEATS ); ?>" step="1" value="<?php echo esc_attr( self::max_seats( $event_id ) ); ?>" class="small-text">
				</td>
			</tr>
			<tr class="incalendar-registration-row"<?php echo $taking ? '' : ' hidden'; ?>>
				<th scope="row"><label for="incalendar_registration_close_hours"><?php esc_html_e( 'Close registration', 'incalendar' ); ?></label></th>
				<td>
					<input type="number" id="incalendar_registration_close_hours" name="incalendar_registration_close_hours" min="0" max="<?php echo esc_attr( self::MOST_CLOSE_HOURS ); ?>" step="1" value="<?php echo esc_attr( self::close_hours( $event_id ) ); ?>" class="small-text" aria-describedby="incalendar_registration_close_hours-description">
					<?php esc_html_e( 'hours before the start', 'incalendar' ); ?>
					<p class="description" id="incalendar_registration_close_hours-description"><?php esc_html_e( 'Each date closes on its own; a series closes before its first date.', 'incalendar' ); ?></p>
				</td>
			</tr>
			<?php if ( $summary && ( $taking || $summary['taken'] > 0 ) ) : ?>
			<tr class="incalendar-registration-summary">
				<th scope="row"><?php esc_html_e( 'Registered', 'incalendar' ); ?></th>
				<td>
					<?php if ( '' !== $summary['label'] ) : ?>
					<span class="incalendar-registration-summary__date"><?php echo esc_html( $summary['label'] ); ?></span>
					<?php endif; ?>
					<?php echo esc_html( self::taken_text( $summary['taken'], $summary['capacity'] ) ); ?>
					· <a href="<?php echo esc_url( self::attendees_url( $event_id, $summary['key'] ) ); ?>"><?php esc_html_e( 'View attendees', 'incalendar' ); ?></a>
					<?php if ( $summary['overbooked'] > 0 ) : ?>
					<p class="incalendar-registration-overbooked"><?php echo esc_html( self::overbooked_text( $summary['overbooked'] ) ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<?php endif; ?>
			<?php endif; ?>
			<tr>
				<th scope="row"><label for="incalendar_attendance"><?php esc_html_e( 'Attendance', 'incalendar' ); ?></label></th>
				<td>
					<select id="incalendar_attendance" name="incalendar_attendance">
						<?php foreach ( self::attendance_options() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $attendance, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr class="incalendar-join-row"<?php echo 'in_person' === $attendance ? ' hidden' : ''; ?>>
				<th scope="row"><label for="incalendar_join_url"><?php esc_html_e( 'Join link', 'incalendar' ); ?></label></th>
				<td><input type="url" id="incalendar_join_url" name="incalendar_join_url" value="<?php echo esc_attr( self::join_url( $event_id ) ); ?>" class="regular-text" placeholder="https://"></td>
			</tr>
			<tr class="incalendar-join-row"<?php echo 'in_person' === $attendance ? ' hidden' : ''; ?>>
				<th scope="row"><label for="incalendar_join_notes"><?php esc_html_e( 'Join instructions', 'incalendar' ); ?></label></th>
				<td><textarea id="incalendar_join_notes" name="incalendar_join_notes" rows="3" maxlength="1000" class="large-text"><?php echo esc_textarea( self::join_notes( $event_id ) ); ?></textarea></td>
			</tr>
			<tr class="incalendar-join-row"<?php echo 'in_person' === $attendance ? ' hidden' : ''; ?>>
				<th scope="row"><label for="incalendar_join_visibility"><?php esc_html_e( 'Who sees the join link', 'incalendar' ); ?></label></th>
				<td>
					<select id="incalendar_join_visibility" name="incalendar_join_visibility" aria-describedby="incalendar_join_visibility-description">
						<option value="registered" <?php selected( $visibility, 'registered' ); ?>><?php esc_html_e( 'People registered', 'incalendar' ); ?></option>
						<option value="everyone" <?php selected( $visibility, 'everyone' ); ?>><?php esc_html_e( 'Everyone, on the event\'s page', 'incalendar' ); ?></option>
					</select>
					<?php if ( ! $chosen ) : ?>
					<input type="hidden" id="incalendar_join_visibility_shown" name="incalendar_join_visibility_shown" value="<?php echo esc_attr( $visibility ); ?>"<?php echo '' !== $locked ? ' data-incalendar-has-registrations' : ''; ?>>
					<?php endif; ?>
					<p class="description" id="incalendar_join_visibility-description"><?php esc_html_e( 'The people registered get the link in their confirmation. Search engines and the calendar feeds never get it.', 'incalendar' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * What the editor's Registration panel shows beside the fields.
	 *
	 * @param int $event_id The event.
	 * @return array 'ready' (bool), 'partOff' (bool), 'scopeLocked' ('', 'date' or 'series'),
	 *               'summary' (summary() without its key), 'attendeesUrl', 'removed' (a list of
	 *               array( 'label', 'people' ) for the dates removed while people are registered),
	 *               'sellsTickets' (sells_tickets()), 'ticketsActive' (whether the add-on that sells
	 *               them is active) and 'zones' (zones(), for the previews of an online event's times).
	 */
	public static function editor_values( $event_id ) {
		$ready   = InCalendar_Install::registrations_ready();
		$summary = self::summary( $event_id );
		$removed = array();
		if ( $ready ) {
			foreach ( InCalendar_Registration_Dates::removed( $event_id ) as $key => $people ) {
				$removed[] = array(
					'label'  => InCalendar_Registration_Dates::label( $key, true ),
					'people' => (int) $people,
				);
			}
		}
		$url = self::attendees_url( $event_id, $summary['key'] );
		unset( $summary['key'] );

		return array(
			'ready'         => $ready,
			'partOff'       => InCalendar_Blocks::is_off( self::PART ),
			'scopeLocked'   => $ready ? InCalendar_Registration_Store::locked_scope( $event_id ) : '',
			'summary'       => $summary,
			'attendeesUrl'  => $url,
			'removed'       => $removed,
			'sellsTickets'  => self::sells_tickets( $event_id ),
			'ticketsActive' => InCalendar_Registration_Store::tickets_active(),
			'zones'         => self::zones(),
		);
	}

	/**
	 * Prints the Registration panel's values beside the editor's script, as window.incalendarRegistration.
	 * Action enqueue_block_editor_assets; event screens only.
	 */
	public static function editor_data() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || InCalendar_Post_Types::EVENT !== $screen->post_type ) {
			return;
		}
		wp_add_inline_script( 'incalendar-blocks', 'window.incalendarRegistration = ' . wp_json_encode( self::editor_values( (int) get_the_ID() ) ) . ';', 'before' );
	}

	/**
	 * On an event's classic edit screen, a warning for each date removed while people are
	 * registered for it, with a link to them. Action admin_notices.
	 */
	public static function removed_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || InCalendar_Post_Types::EVENT !== $screen->post_type || ! InCalendar_Install::registrations_ready() ) {
			return;
		}
		// The block editor hides the admin notices: its Registration panel shows the warning instead.
		if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}
		$event_id = (int) get_the_ID();
		if ( ! $event_id ) {
			return;
		}
		foreach ( InCalendar_Registration_Dates::removed( $event_id ) as $key => $people ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html( self::removed_text( $people, $key ) ),
				esc_url( self::attendees_url( $event_id, (string) $key ) ),
				esc_html__( 'View attendees', 'incalendar' )
			);
		}
	}
}
