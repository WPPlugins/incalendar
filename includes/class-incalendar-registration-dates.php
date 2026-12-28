<?php
/**
 * The dates registrations are for: their keys, labels and times, and what happens to
 * registrations when an event's dates change or the event is deleted.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The registration tables are inCalendar's own, read and written directly; a statement writes its
// table's name out after the site's prefix, and a statement held in a variable was prepared before
// it runs.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * A registration is for one date of an event, keyed by the date's start in
 * site time as the occurrences table stores it ("2026-10-20 19:00:00"), or for
 * the whole series (key ''). The key survives InCalendar_Recurrence::rebuild_occurrences(),
 * which replaces every occurrence row, and so its ID, on each save.
 *
 * When the dates change, a date that is gone takes its registrations to the new
 * date on the same day (a corrected time: an event has at most one start a
 * day), unless that date has registrations of its own; otherwise they stay,
 * and removed() lists them for the edit screen and the attendees screen. No
 * email goes. The add-on that sells tickets moves what it holds of a date along,
 * inside the same transaction (filter incalendar_registration_date_move); an event
 * that sells tickets keeps its registrations where they are while nobody sells
 * them. An event deleted for good takes its registration rows with it.
 *
 * Times: UTC now is current_time( 'timestamp', true ); site time comes from it
 * through wp_timezone(), so a site whose time zone is not UTC closes and
 * ends at the right moment, across a daylight-saving change too.
 */
class InCalendar_Registration_Dates {

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'incalendar_occurrences_rebuilt', array( __CLASS__, 'occurrences_rebuilt' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_event' ) );
	}

	/**
	 * Now, as a UTC timestamp.
	 *
	 * @return int
	 */
	public static function now() {
		return (int) current_time( 'timestamp', true ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.RequestedUTC -- the registrations' one clock, which the tests set.
	}

	/**
	 * The UTC timestamp of a time in the site's time zone.
	 *
	 * @param string $site_datetime 'Y-m-d H:i:s' in site time, as a key or start_dt.
	 * @return int 0 when the value is not such a time.
	 */
	public static function to_utc( $site_datetime ) {
		if ( ! is_string( $site_datetime ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $site_datetime, $parts ) ) {
			return 0;
		}
		if ( ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) {
			return 0;
		}

		return ( new DateTimeImmutable( $site_datetime, wp_timezone() ) )->getTimestamp();
	}

	/**
	 * A UTC timestamp as a time in the site's time zone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string 'Y-m-d H:i:s'.
	 */
	public static function to_site( $timestamp ) {
		return ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether a value is a registration's key: a date's start, or '' for the series.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	public static function is_key( $value ) {
		return is_string( $value ) && ( '' === $value || 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) );
	}

	/**
	 * An event's dates.
	 *
	 * @param int $event_id The event.
	 * @return object[] Rows {event_id, start_dt, end_dt, all_day}, by start.
	 */
	public static function dates( $event_id ) {
		return InCalendar_Query::occurrences( $event_id );
	}

	/**
	 * The date of an event a key stands for.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start.
	 * @return object|null Null for '' or a date the event no longer has.
	 */
	public static function occurrence( $event_id, $key ) {
		if ( '' === (string) $key ) {
			return null;
		}
		foreach ( self::dates( $event_id ) as $date ) {
			if ( (string) $key === (string) $date->start_dt ) {
				return $date;
			}
		}

		return null;
	}

	/**
	 * An event's dates that have not started.
	 *
	 * @param int $event_id The event.
	 * @return object[]
	 */
	public static function upcoming( $event_id ) {
		$now = self::now();

		return array_values(
			array_filter(
				self::dates( $event_id ),
				function ( $date ) use ( $now ) {
					return self::to_utc( (string) $date->start_dt ) > $now;
				}
			)
		);
	}

	/**
	 * A date as registrations show it: "October 20, 7:00 PM", with its year when it is not
	 * this year's.
	 *
	 * @param string $key     The date's start, in site time.
	 * @param bool   $all_day Whether to leave the time out.
	 * @return string '' for ''.
	 */
	public static function label( $key, $all_day = false ) {
		if ( ! self::is_key( $key ) || '' === $key ) {
			return '';
		}
		// The key is site time: read as UTC, date_i18n() writes it as it is.
		$timestamp = strtotime( $key . ' UTC' );
		$this_year = substr( self::to_site( self::now() ), 0, 4 ) === substr( $key, 0, 4 );
		$format    = $this_year ? _x( 'F j', 'a date in registrations, this year', 'incalendar' ) : _x( 'F j, Y', 'a date in registrations, another year', 'incalendar' );
		$label     = date_i18n( $format, $timestamp );
		if ( ! $all_day ) {
			$label = sprintf(
				/* translators: 1: a date, as "October 20", 2: its time, as "7:00 PM". */
				_x( '%1$s, %2$s', 'a date and its time in registrations', 'incalendar' ),
				$label,
				date_i18n( (string) get_option( 'time_format', 'g:i a' ), $timestamp )
			);
		}

		return $label;
	}

	/**
	 * A series' first and last dates: "October 20 to December 8".
	 *
	 * @param int $event_id The event.
	 * @return string The one date of an event with one; '' without dates.
	 */
	public static function series_range( $event_id ) {
		$dates = self::dates( $event_id );
		if ( ! $dates ) {
			return '';
		}
		$first = self::label( (string) $dates[0]->start_dt, true );
		if ( 1 === count( $dates ) ) {
			return $first;
		}

		/* translators: 1: first date, 2: last date. */
		return sprintf( __( '%1$s to %2$s', 'incalendar' ), $first, self::label( (string) end( $dates )->start_dt, true ) );
	}

	/**
	 * What a registration for the whole series is for: "For all 8 dates, October 20 to December 8".
	 *
	 * @param int $event_id The event.
	 * @return string The one date's label for an event with one; '' without dates.
	 */
	public static function series_label( $event_id ) {
		$dates = self::dates( $event_id );
		if ( ! $dates ) {
			return '';
		}
		if ( 1 === count( $dates ) ) {
			return self::label( (string) $dates[0]->start_dt, (bool) $dates[0]->all_day );
		}

		return sprintf(
			/* translators: 1: number of dates, 2: the first and last dates. */
			_n( 'For all %1$d date, %2$s', 'For all %1$d dates, %2$s', count( $dates ), 'incalendar' ),
			count( $dates ),
			self::series_range( $event_id )
		);
	}

	/**
	 * When what a registration is for starts, in UTC: its date's start, which its key is, even
	 * for a date the event no longer has; the first date's start for the series, as a series
	 * closes to registration then.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return int 0 when nothing is known.
	 */
	public static function starts_at( $event_id, $key ) {
		if ( '' === (string) $key ) {
			$dates = self::dates( $event_id );
			return $dates ? self::to_utc( (string) $dates[0]->start_dt ) : 0;
		}

		return self::to_utc( (string) $key );
	}

	/**
	 * When what a registration is for ends, in UTC: its date's end; the last date's end for
	 * the series; the start of a date the event no longer has.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return int 0 when nothing is known.
	 */
	public static function ends_at( $event_id, $key ) {
		if ( '' === (string) $key ) {
			$dates = self::dates( $event_id );
			return $dates ? self::to_utc( (string) end( $dates )->end_dt ) : 0;
		}
		$date = self::occurrence( $event_id, $key );

		return $date ? self::to_utc( (string) $date->end_dt ) : self::to_utc( (string) $key );
	}

	/**
	 * The dates an event no longer has that people are registered for.
	 *
	 * @param int $event_id The event.
	 * @return int[] People (confirmed attendees of confirmed registrations), by key, in order.
	 */
	public static function removed( $event_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.occurrence_key, COUNT(*) AS people FROM {$wpdb->prefix}incalendar_attendees a INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = a.registration_id WHERE a.event_id = %d AND a.occurrence_key <> '' AND a.status = 'confirmed' AND r.status = 'confirmed' GROUP BY a.occurrence_key",
				$event_id
			)
		);

		$dates = array();
		foreach ( self::dates( $event_id ) as $date ) {
			$dates[ (string) $date->start_dt ] = true;
		}
		$removed = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $dates[ (string) $row->occurrence_key ] ) ) {
				$removed[ (string) $row->occurrence_key ] = (int) $row->people;
			}
		}
		ksort( $removed );

		return $removed;
	}

	/**
	 * After an event's dates are built again: each date that is gone takes its capacity row,
	 * registrations and attendees to the new date on the same day, unless that date has
	 * registrations of its own; otherwise they stay where they are. No email goes. Action
	 * incalendar_occurrences_rebuilt.
	 *
	 * @param int $event_id The event.
	 * @param int $count    How many dates it has now.
	 */
	public static function occurrences_rebuilt( $event_id, $count = 0 ) {
		global $wpdb;
		if ( ! InCalendar_Install::registrations_ready() ) {
			return;
		}
		$event_id = (int) $event_id;

		$starts = array();
		foreach ( self::dates( $event_id ) as $date ) {
			$starts[ substr( (string) $date->start_dt, 0, 10 ) ] = (string) $date->start_dt;
		}

		$keys = array_merge(
			array_keys( InCalendar_Registration_Store::capacity_rows( $event_id ) ),
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT occurrence_key FROM {$wpdb->prefix}incalendar_registrations WHERE event_id = %d", $event_id ) )
		);
		foreach ( array_unique( array_map( 'strval', $keys ) ) as $key ) {
			if ( '' === $key || in_array( $key, $starts, true ) ) {
				continue;
			}
			$day = substr( $key, 0, 10 );
			if ( isset( $starts[ $day ] ) && ! InCalendar_Registration_Store::has_registrations( $event_id, $starts[ $day ] ) ) {
				self::move( $event_id, $key, $starts[ $day ] );
			}
		}
	}

	/**
	 * Before an event is deleted for good: its outbox rows, attendees, registrations and
	 * capacity rows go too. What the add-on that sells tickets holds of the event is its own
	 * to delete, on the same action. Action before_delete_post.
	 *
	 * @param int $post_id The post being deleted.
	 */
	public static function delete_event( $post_id ) {
		global $wpdb;
		if ( InCalendar_Post_Types::EVENT !== get_post_type( $post_id ) || ! InCalendar_Install::registrations_ready() ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE o FROM {$wpdb->prefix}incalendar_email_outbox o INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = o.registration_id WHERE r.event_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_attendees WHERE event_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_registrations WHERE event_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_capacity WHERE event_id = %d", $post_id ) );
	}

	/**
	 * Moves a date's capacity row, registrations and attendees to another key, in one
	 * transaction. The add-on that sells tickets moves what it holds of the date first,
	 * inside the transaction (filter incalendar_registration_date_move): anything but its true
	 * rolls the move back. While nobody sells tickets (InCalendar_Registration_Store::tickets_active()),
	 * an event that sells them, or a date holding a seat of a ticket type, moves nothing. A capacity row the new date has with no
	 * seat taken or held (left by an attempt that rolled back) goes first.
	 *
	 * @param int    $event_id The event.
	 * @param string $from     The key that is gone.
	 * @param string $to       The new date's key.
	 * @return bool False when nothing moved.
	 */
	private static function move( $event_id, $from, $to ) {
		global $wpdb;
		// While nobody sells tickets, a date whose seats the add-on holds stays put: an event that
		// sells tickets, or one holding a seat of a ticket type whatever its marker says.
		if ( ! InCalendar_Registration_Store::tickets_active() && ( InCalendar_Registration_Meta::sells_tickets( $event_id ) || InCalendar_Registration_Store::date_has_typed_seats( $event_id, $from ) ) ) {
			return false;
		}
		if ( ! InCalendar_Registration_Store::begin() ) {
			return false;
		}
		/**
		 * Filters whether a date's move goes on, inside its transaction and before its
		 * registrations move: the add-on that sells tickets moves its own rows of the date and
		 * answers true. Anything but true rolls the move back.
		 *
		 * @param bool   $ok       True.
		 * @param int    $event_id The event.
		 * @param string $from     The key that is gone.
		 * @param string $to       The new date's key.
		 */
		if ( true !== apply_filters( 'incalendar_registration_date_move', true, (int) $event_id, (string) $from, (string) $to ) ) {
			InCalendar_Registration_Store::rollback();
			return false;
		}
		// One statement a table, each with its name written out: the date's empty row goes, then the three tables follow.
		$statements = array(
			$wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_capacity WHERE event_id = %d AND occurrence_key = %s AND taken = 0 AND held = 0", $event_id, $to ),
			$wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET occurrence_key = %s WHERE event_id = %d AND occurrence_key = %s", $to, $event_id, $from ),
			$wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET occurrence_key = %s WHERE event_id = %d AND occurrence_key = %s", $to, $event_id, $from ),
			$wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET occurrence_key = %s WHERE event_id = %d AND occurrence_key = %s", $to, $event_id, $from ),
		);
		foreach ( $statements as $statement ) {
			if ( false === $wpdb->query( $statement ) ) {
				InCalendar_Registration_Store::rollback();
				return false;
			}
		}

		return InCalendar_Registration_Store::commit();
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
