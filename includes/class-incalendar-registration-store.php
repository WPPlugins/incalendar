<?php
/**
 * The registrations' storage: seats, registrations, attendees, tokens and the email outbox.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The registration tables are inCalendar's own: WP_Query cannot read them, and a count of seats must be
// read as it is now, so they are queried directly and never cached. A statement writes its table's
// name out after the site's prefix, what it interpolates is a list of placeholders, and a statement
// held in a variable was prepared before it runs.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * The SQL of event registration, in the four tables InCalendar_Install makes:
 *
 * - incalendar_capacity: one row per date (its start in site time, the occurrence key)
 *   or per series (key ''), with the capacity (NULL: no limit), the seats taken
 *   and the seats held while someone pays for tickets.
 * - incalendar_registrations: one per submission, confirmed, canceled or spam; one
 *   with tickets to pay is pending_payment until it is paid, and unpaid when
 *   the payment never came.
 * - incalendar_attendees: one per seat, confirmed or canceled (or as its registration
 *   waits for its payment), with its ticket type when it has one.
 * - incalendar_email_outbox: the emails to send, each under a key no other row has.
 *
 * Seats are taken by one conditional UPDATE of the capacity row inside a
 * transaction with the registration's rows, so two people can never take the
 * last seat both. The capacity row is made before the transaction: an INSERT
 * IGNORE inside it would hold a shared lock, and two people taking the last
 * seat would deadlock instead of one being told the date is full. Every status
 * change is one UPDATE from the expected status, and seats move only when it
 * changed a row, so a second cancel changes nothing; they move on the date the
 * registration has once that UPDATE locked it, so a date moved meanwhile
 * (InCalendar_Registration_Dates::move()) gets them, never the key it left.
 *
 * Tickets are sold by an add-on (docs/extension-points.md), which says so through the filter
 * incalendar_tickets_active (tickets_active()). A seat of a ticket type goes back to its type's
 * row through the filter incalendar_registration_release_typed_seats, which only the add-on
 * answers; a registration that becomes canceled asks incalendar_registration_canceled, inside
 * the transaction. While nobody sells tickets, a registration with a seat of a ticket type is
 * frozen (frozen()): neither it nor its seats are canceled, and no row changes.
 */
class InCalendar_Registration_Store {

	const STATUSES   = array( 'confirmed', 'canceled', 'spam', 'pending_payment', 'unpaid' );
	const SOURCES    = array( 'form', 'admin' );
	const LINK_PARAM = 'incalendar_registration';
	const KEY_PARAM  = 'key';

	/**
	 * A registration table's name, with the site's prefix: for insert(), update() and delete(), and
	 * for an add-on. A statement in this plugin writes the name out instead, so that it can be read
	 * where it is used (Plugin Check reads no further than the statement).
	 *
	 * @param string $name 'capacity', 'registrations', 'attendees' or 'outbox'.
	 * @return string '' for any other name.
	 */
	public static function table( $name ) {
		global $wpdb;
		$tables = array(
			'capacity'      => 'incalendar_capacity',
			'registrations' => 'incalendar_registrations',
			'attendees'     => 'incalendar_attendees',
			'outbox'        => 'incalendar_email_outbox',
		);

		return isset( $tables[ $name ] ) ? $wpdb->prefix . $tables[ $name ] : '';
	}

	/**
	 * Now, in UTC, as the registration tables store times.
	 *
	 * @return string 'Y-m-d H:i:s'.
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.RequestedUTC -- the registrations' one clock, which the tests set.
	}

	/**
	 * Starts a transaction.
	 *
	 * @return bool False when the database refused it.
	 */
	public static function begin() {
		global $wpdb;

		return false !== $wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Commits the transaction.
	 *
	 * @return bool False when the database refused it.
	 */
	public static function commit() {
		global $wpdb;

		return false !== $wpdb->query( 'COMMIT' );
	}

	/**
	 * Undoes the transaction.
	 */
	public static function rollback() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}

	/**
	 * Makes the capacity row of a date or a series when it is missing; one that exists is left
	 * as it is. Run before the transaction that takes seats from it (see the class).
	 *
	 * @param int      $event_id The event.
	 * @param string   $key      The date's start in site time, '' for the whole series.
	 * @param int|null $capacity The event's capacity, null for no limit.
	 * @return bool False only on a database error.
	 */
	public static function ensure_capacity_row( $event_id, $key, $capacity ) {
		global $wpdb;
		if ( null === $capacity ) {
			$sql = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}incalendar_capacity ( event_id, occurrence_key, capacity, taken ) VALUES ( %d, %s, NULL, 0 )", $event_id, $key );
		} else {
			$sql = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}incalendar_capacity ( event_id, occurrence_key, capacity, taken ) VALUES ( %d, %s, %d, 0 )", $event_id, $key, $capacity );
		}

		return false !== $wpdb->query( $sql );
	}

	/**
	 * Whether paid tickets are sold: the add-on that sells them says so through the filter
	 * incalendar_tickets_active.
	 *
	 * @return bool Only an answer of true counts.
	 */
	public static function tickets_active() {
		/**
		 * Filters whether the add-on that sells tickets is active.
		 *
		 * @param bool $active False.
		 */
		return true === apply_filters( 'incalendar_tickets_active', false );
	}

	/**
	 * Takes seats from a capacity row, only while they fit, with the seats held while someone
	 * pays counted as gone.
	 *
	 * @param int    $event_id      The event.
	 * @param string $key           The date's key, '' for the series.
	 * @param int    $seats         How many.
	 * @param bool   $over_capacity Whether the team takes them beyond the capacity.
	 * @return bool True when the row changed: the seats are taken.
	 */
	public static function take_seats( $event_id, $key, $seats, $over_capacity = false ) {
		global $wpdb;
		if ( $over_capacity ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET taken = taken + %d WHERE event_id = %d AND occurrence_key = %s", $seats, $event_id, $key );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET taken = taken + %d WHERE event_id = %d AND occurrence_key = %s AND ( capacity IS NULL OR taken + held + %d <= capacity )", $seats, $event_id, $key, $seats );
		}

		return 1 === (int) $wpdb->query( $sql );
	}

	/**
	 * Gives seats back to a capacity row, never below 0.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @param int    $seats    How many.
	 * @return bool True when the row changed.
	 */
	public static function release_seats( $event_id, $key, $seats ) {
		global $wpdb;

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET taken = taken - %d WHERE event_id = %d AND occurrence_key = %s AND taken >= %d", $seats, $event_id, $key, $seats ) );
	}

	/**
	 * The capacity and seats taken and held of a date or a series.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return object|null Row {capacity, taken, held}; null when none was made yet.
	 */
	public static function capacity_row( $event_id, $key ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT capacity, taken, held FROM {$wpdb->prefix}incalendar_capacity WHERE event_id = %d AND occurrence_key = %s", $event_id, $key ) );
		if ( ! $row ) {
			return null;
		}
		if ( ! isset( $row->held ) ) {
			$row->held = 0;
		}

		return $row;
	}

	/**
	 * Every capacity row of an event.
	 *
	 * @param int $event_id The event.
	 * @return object[] Rows {occurrence_key, capacity, taken, held}, by occurrence key.
	 */
	public static function capacity_rows( $event_id ) {
		global $wpdb;
		$sql  = $wpdb->prepare( "SELECT occurrence_key, capacity, taken, held FROM {$wpdb->prefix}incalendar_capacity WHERE event_id = %d", $event_id );
		$rows = array();
		foreach ( (array) $wpdb->get_results( $sql ) as $row ) {
			if ( ! isset( $row->held ) ) {
				$row->held = 0;
			}
			$rows[ (string) $row->occurrence_key ] = $row;
		}

		return $rows;
	}

	/**
	 * Writes an event's capacity to all its capacity rows, as a save sets it. A capacity
	 * lowered below the seats taken closes registration; the team sees it overbooked.
	 *
	 * @param int      $event_id The event.
	 * @param int|null $capacity The capacity, null for no limit.
	 */
	public static function sync_capacity( $event_id, $capacity ) {
		global $wpdb;
		if ( null === $capacity ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET capacity = NULL WHERE event_id = %d", $event_id ) );
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_capacity SET capacity = %d WHERE event_id = %d", $capacity, $event_id ) );
		}
	}

	/**
	 * Writes a registration and its attendees, taking its seats when it is confirmed, all in
	 * one transaction, with whatever $options['in_transaction'] writes (the outbox's rows).
	 * Nothing is sent from here: the caller sends the emails after the commit.
	 *
	 * @param array $registration 'event_id' (int), 'occurrence_key' (string), 'status' ('confirmed'
	 *                            or 'spam'), 'name', 'email', 'source' ('form' or 'admin'), 'ip',
	 *                            'user_agent', 'user_id' (0 for the person), 'capacity' (int or
	 *                            null: written to a missing capacity row).
	 * @param array $attendees    One per seat: array( 'name' => string, 'email' => string ), and
	 *                            'ticket_type_id' for a seat of a ticket type; at least one. A
	 *                            confirmed registration of ticket types is written by the add-on
	 *                            that sells them, which takes the types' seats too: it is refused
	 *                            here. Spam keeps its types.
	 * @param array $options      'over_capacity' (bool, false); 'in_transaction' (callable or null),
	 *                            called as ( int $registration_id, int[] $attendee_ids ) before the
	 *                            commit: false rolls everything back.
	 * @return array 'error' ('', 'full' or 'failed'), 'registration_id' (0 on an error),
	 *               'attendee_ids' (array() on an error).
	 */
	public static function create( array $registration, array $attendees, array $options = array() ) {
		global $wpdb;
		$fail = function ( $error ) {
			return array(
				'error'           => $error,
				'registration_id' => 0,
				'attendee_ids'    => array(),
			);
		};

		$registration = array_merge(
			array(
				'event_id'       => 0,
				'occurrence_key' => '',
				'status'         => 'confirmed',
				'name'           => '',
				'email'          => '',
				'source'         => 'form',
				'ip'             => '',
				'user_agent'     => '',
				'user_id'        => 0,
				'capacity'       => null,
			),
			$registration
		);

		$event_id = (int) $registration['event_id'];
		$key      = (string) $registration['occurrence_key'];
		$status   = (string) $registration['status'];
		$user_id  = (int) $registration['user_id'];
		$seats    = count( $attendees );
		if ( ! in_array( $status, array( 'confirmed', 'spam' ), true ) || ! $seats ) {
			return $fail( 'failed' );
		}
		if ( 'confirmed' === $status ) {
			foreach ( $attendees as $attendee ) {
				if ( ! empty( $attendee['ticket_type_id'] ) ) {
					return $fail( 'failed' );
				}
			}
		}

		// A confirmed registration takes seats: its capacity row is made first, outside the transaction.
		$confirmed = 'confirmed' === $status;
		if ( $confirmed && ! self::ensure_capacity_row( $event_id, $key, $registration['capacity'] ) ) {
			return $fail( 'failed' );
		}
		if ( ! self::begin() ) {
			return $fail( 'failed' );
		}
		if ( $confirmed && ! self::take_seats( $event_id, $key, $seats, ! empty( $options['over_capacity'] ) ) ) {
			self::rollback();
			return $fail( 'full' );
		}

		$now      = self::now();
		$inserted = $wpdb->insert(
			self::table( 'registrations' ),
			array(
				'event_id'       => $event_id,
				'occurrence_key' => $key,
				'status'         => $status,
				'seats'          => $seats,
				'name'           => (string) $registration['name'],
				'email'          => (string) $registration['email'],
				'source'         => in_array( $registration['source'], self::SOURCES, true ) ? $registration['source'] : 'form',
				'token_hash'     => '',
				'ip'             => (string) $registration['ip'],
				'user_agent'     => (string) $registration['user_agent'],
				'created_at'     => $now,
				'created_by'     => $user_id,
				'changed_at'     => $now,
				'changed_by'     => $user_id,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		if ( false === $inserted ) {
			self::rollback();
			return $fail( 'failed' );
		}
		$registration_id = (int) $wpdb->insert_id;

		$attendee_ids = array();
		foreach ( $attendees as $attendee ) {
			$row    = array(
				'registration_id' => $registration_id,
				'event_id'        => $event_id,
				'occurrence_key'  => $key,
				'name'            => isset( $attendee['name'] ) ? (string) $attendee['name'] : '',
				'email'           => isset( $attendee['email'] ) ? (string) $attendee['email'] : '',
				'status'          => 'confirmed',
			);
			$format = array( '%d', '%d', '%s', '%s', '%s', '%s' );
			if ( isset( $attendee['ticket_type_id'] ) ) {
				$row['ticket_type_id'] = (int) $attendee['ticket_type_id'];
				$format[]              = '%d';
			}
			$inserted = $wpdb->insert( self::table( 'attendees' ), $row, $format );
			if ( false === $inserted ) {
				self::rollback();
				return $fail( 'failed' );
			}
			$attendee_ids[] = (int) $wpdb->insert_id;
		}

		if ( ! empty( $options['in_transaction'] ) && false === call_user_func( $options['in_transaction'], $registration_id, $attendee_ids ) ) {
			self::rollback();
			return $fail( 'failed' );
		}
		if ( ! self::commit() ) {
			self::rollback();
			return $fail( 'failed' );
		}

		return array(
			'error'           => '',
			'registration_id' => $registration_id,
			'attendee_ids'    => $attendee_ids,
		);
	}

	/**
	 * Changes a registration's status from the one expected, moving its seats: a confirmed
	 * one gives them back, to their ticket types' rows too (incalendar_registration_release_typed_seats),
	 * one confirmed takes them. Canceling cancels its attendees too, and asks
	 * incalendar_registration_canceled inside the transaction. Spam with seats of ticket types is
	 * never confirmed: they are paid for through an order. A frozen registration (frozen())
	 * changes in no way.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $from            The status it must have: 'confirmed' or 'spam'.
	 * @param string $to              'canceled', 'spam' or 'confirmed'.
	 * @param array  $options         'user_id' (int, 0 for the person); 'over_capacity' (bool, false);
	 *                                'capacity' (int or null: the event's capacity, written to a
	 *                                missing capacity row when confirming; without it no row is made,
	 *                                and a date without one takes no seat); 'in_transaction'
	 *                                (callable or null) called as ( int $registration_id ) before
	 *                                the commit: false rolls back.
	 * @return string '' when it changed; 'invalid' (no such registration, not one of the four
	 *                changes, or spam with seats of ticket types to confirm), 'frozen' (it has a
	 *                seat of a ticket type while nobody sells tickets: nothing changed),
	 *                'unchanged' (it was not in $from: someone changed it first, and no seat
	 *                moved), 'full' or 'failed'.
	 */
	public static function transition( $registration_id, $from, $to, array $options = array() ) {
		global $wpdb;
		if ( ! in_array( $from . '>' . $to, array( 'confirmed>canceled', 'confirmed>spam', 'spam>confirmed', 'spam>canceled' ), true ) ) {
			return 'invalid';
		}
		$registration = self::get_registration( $registration_id );
		if ( ! $registration ) {
			return 'invalid';
		}
		if ( self::frozen( $registration_id ) ) {
			return 'frozen';
		}
		if ( 'confirmed' === $to && self::typed_seats( $registration_id, '' ) ) {
			return 'invalid';
		}
		$event_id = (int) $registration->event_id;
		$key      = (string) $registration->occurrence_key;
		$user_id  = isset( $options['user_id'] ) ? (int) $options['user_id'] : 0;

		if ( 'confirmed' === $to && array_key_exists( 'capacity', $options ) && ! self::ensure_capacity_row( $event_id, $key, $options['capacity'] ) ) {
			return 'failed';
		}
		if ( ! self::begin() ) {
			return 'failed';
		}

		$now = self::now();
		if ( 'canceled' === $to ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET status = %s, changed_at = %s, changed_by = %d, canceled_at = %s, canceled_by = %d WHERE id = %d AND status = %s", $to, $now, $user_id, $now, $user_id, $registration_id, $from );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET status = %s, changed_at = %s, changed_by = %d WHERE id = %d AND status = %s", $to, $now, $user_id, $registration_id, $from );
		}
		$changed = $wpdb->query( $sql );
		if ( false === $changed ) {
			self::rollback();
			return 'failed';
		}
		if ( 1 !== (int) $changed ) {
			self::rollback();
			return 'unchanged';
		}

		// The seats and the date as they are now: the row is locked by the UPDATE, a seat canceled
		// meanwhile counts, and a date moved meanwhile takes the seats where it went.
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT seats, occurrence_key FROM {$wpdb->prefix}incalendar_registrations WHERE id = %d", $registration_id ) );
		$seats   = $current ? (int) $current->seats : 0;
		$key     = $current ? (string) $current->occurrence_key : $key;
		$typed   = 'confirmed' === $from && $seats > 0 ? self::typed_seats( $registration_id, 'confirmed' ) : array();
		if ( $typed ) {
			// Seats of ticket types go back to their types' rows, then to the date's: only the add-on
			// that sells them knows the rows, and anything but its true rolls the change back.
			$typed[0] = max( 0, $seats - array_sum( $typed ) );
			if ( ! self::typed_seats_released( $event_id, $key, $typed, (int) $registration_id ) ) {
				self::rollback();
				return 'failed';
			}
		} elseif ( 'confirmed' === $from && $seats > 0 && ! self::release_seats( $event_id, $key, $seats ) ) {
			// The count was lower already: the cancellation goes on, and the log says so.
			InCalendar_Logger::warning(
				'Registration seats out of step',
				array(
					'event' => $event_id,
					'date'  => $key,
				)
			);
		}
		if ( 'confirmed' === $to && $seats > 0 && ! self::take_seats( $event_id, $key, $seats, ! empty( $options['over_capacity'] ) ) ) {
			self::rollback();
			return 'full';
		}
		if ( 'canceled' === $to ) {
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET status = 'canceled', canceled_at = %s, canceled_by = %d WHERE registration_id = %d AND status = 'confirmed'", $now, $user_id, $registration_id ) ) ) {
				self::rollback();
				return 'failed';
			}
			if ( ! self::canceled_ok( (int) $registration_id, $user_id ) ) {
				self::rollback();
				return 'failed';
			}
		}

		if ( ! empty( $options['in_transaction'] ) && false === call_user_func( $options['in_transaction'], (int) $registration_id ) ) {
			self::rollback();
			return 'failed';
		}
		if ( ! self::commit() ) {
			self::rollback();
			return 'failed';
		}

		return '';
	}

	/**
	 * Cancels one attendee: its seat is given back, to its ticket type's row too
	 * (incalendar_registration_release_typed_seats), and the registration whose last seat it was is
	 * canceled too, asking incalendar_registration_canceled. A seat of a frozen registration
	 * (frozen()) is not canceled.
	 *
	 * @param int   $attendee_id The attendee.
	 * @param array $options     'user_id' (int); 'in_transaction' (callable or null) called as
	 *                           ( int $registration_id, bool $registration_canceled ) before the
	 *                           commit: false rolls back.
	 * @return array 'error' ('', 'invalid', 'frozen', 'unchanged' or 'failed'), 'registration_id'
	 *               (int), 'registration_canceled' (bool).
	 */
	public static function cancel_attendee( $attendee_id, array $options = array() ) {
		global $wpdb;
		$result   = array(
			'error'                 => '',
			'registration_id'       => 0,
			'registration_canceled' => false,
		);
		$attendee = self::get_attendee( $attendee_id );
		$parent   = $attendee ? self::get_registration( $attendee->registration_id ) : null;
		if ( ! $parent ) {
			$result['error'] = 'invalid';
			return $result;
		}
		$registration_id           = (int) $parent->id;
		$result['registration_id'] = $registration_id;
		if ( self::frozen( $registration_id ) ) {
			$result['error'] = 'frozen';
			return $result;
		}
		$user_id = isset( $options['user_id'] ) ? (int) $options['user_id'] : 0;
		$now     = self::now();
		$undo    = function ( $error ) use ( $result ) {
			self::rollback();
			$result['error'] = $error;
			return $result;
		};

		if ( ! self::begin() ) {
			$result['error'] = 'failed';
			return $result;
		}
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET status = 'canceled', canceled_at = %s, canceled_by = %d WHERE id = %d AND status = 'confirmed'", $now, $user_id, $attendee_id ) );
		if ( false === $changed ) {
			return $undo( 'failed' );
		}
		if ( 1 !== (int) $changed ) {
			return $undo( 'unchanged' );
		}
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET seats = seats - 1, changed_at = %s, changed_by = %d WHERE id = %d AND seats > 0", $now, $user_id, $registration_id ) ) ) {
			return $undo( 'failed' );
		}

		// The status and the date as they are now, the row locked by the UPDATE: a registration marked
		// spam meanwhile gave all its seats back already, and one whose date moved meanwhile gives
		// the seat back where it went.
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT status, occurrence_key FROM {$wpdb->prefix}incalendar_registrations WHERE id = %d", $registration_id ) );
		$status  = $current ? (string) $current->status : '';
		$key     = $current ? (string) $current->occurrence_key : (string) $parent->occurrence_key;
		$type_id = isset( $attendee->ticket_type_id ) ? (int) $attendee->ticket_type_id : 0;
		if ( 'confirmed' === $status ) {
			if ( $type_id > 0 ) {
				// A seat of a ticket type goes back to its type's row, then to the date's. Its type never changes.
				if ( ! self::typed_seats_released( (int) $parent->event_id, $key, array( $type_id => 1 ), $registration_id ) ) {
					return $undo( 'failed' );
				}
			} elseif ( ! self::release_seats( (int) $parent->event_id, $key, 1 ) ) {
				InCalendar_Logger::warning(
					'Registration seats out of step',
					array(
						'event' => (int) $parent->event_id,
						'date'  => $key,
					)
				);
			}
			$closed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET status = 'canceled', canceled_at = %s, canceled_by = %d WHERE id = %d AND status = 'confirmed' AND seats = 0", $now, $user_id, $registration_id ) );
			if ( false === $closed ) {
				return $undo( 'failed' );
			}
			$result['registration_canceled'] = 1 === (int) $closed;
			if ( $result['registration_canceled'] && ! self::canceled_ok( $registration_id, $user_id ) ) {
				return $undo( 'failed' );
			}
		}

		if ( ! empty( $options['in_transaction'] ) && false === call_user_func( $options['in_transaction'], $registration_id, $result['registration_canceled'] ) ) {
			return $undo( 'failed' );
		}
		if ( ! self::commit() ) {
			return $undo( 'failed' );
		}

		return $result;
	}

	/**
	 * Gives seats of ticket types back through the add-on that sells them, inside the caller's
	 * transaction.
	 *
	 * @param int    $event_id        The event.
	 * @param string $key             The date's key, '' for the series.
	 * @param int[]  $typed           Seats by type ID; 0 for the seats without one.
	 * @param int    $registration_id The registration.
	 * @return bool Whether the add-on gave them back: only its true counts.
	 */
	private static function typed_seats_released( $event_id, $key, array $typed, $registration_id ) {
		/**
		 * Filters whether the seats of ticket types of a registration went back to their rows: the
		 * add-on that sells tickets moves them, and answers true. Anything else rolls the change back.
		 *
		 * @param null   $done            Null.
		 * @param int    $event_id        The event.
		 * @param string $key             The date's key, '' for the series.
		 * @param array  $typed           Seats by type ID, 0 for the seats without one.
		 * @param int    $registration_id The registration.
		 */
		return true === apply_filters( 'incalendar_registration_release_typed_seats', null, (int) $event_id, (string) $key, $typed, (int) $registration_id );
	}

	/**
	 * Asks whether a registration that became canceled may stay so, inside the transaction.
	 *
	 * @param int $registration_id The registration.
	 * @param int $user_id         Who canceled it; 0 for the person.
	 * @return bool False when a callback refused: the caller rolls back.
	 */
	private static function canceled_ok( $registration_id, $user_id ) {
		/**
		 * Filters whether a registration that became canceled stays so. Fired inside the
		 * transaction, after its seats went back: false rolls everything back.
		 *
		 * @param bool $ok              True.
		 * @param int  $registration_id The registration.
		 * @param int  $user_id         Who canceled it; 0 for the person.
		 */
		return false !== apply_filters( 'incalendar_registration_canceled', true, (int) $registration_id, (int) $user_id );
	}

	/**
	 * Whether a registration is frozen: it has a seat of a ticket type, and nobody sells tickets
	 * (tickets_active()). Neither it nor its seats can be canceled then.
	 *
	 * @param int $registration_id The registration.
	 * @return bool
	 */
	public static function frozen( $registration_id ) {
		return ! self::tickets_active() && array() !== self::typed_seats( $registration_id, '' );
	}

	/**
	 * Whether a date of an event holds a seat of a ticket type, whatever its status: such a
	 * seat's rows of the add-on that sells tickets stay on that date, so only the add-on may
	 * move it.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return bool
	 */
	public static function date_has_typed_seats( $event_id, $key ) {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}incalendar_attendees WHERE event_id = %d AND occurrence_key = %s AND ticket_type_id > 0 LIMIT 1", $event_id, $key ) );
	}

	/**
	 * A registration's seats of ticket types, by type.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $status          Its attendees' status; '' for any.
	 * @return int[] Type ID ⇒ seats.
	 */
	public static function typed_seats( $registration_id, $status ) {
		global $wpdb;
		if ( '' === $status ) {
			$sql = $wpdb->prepare( "SELECT ticket_type_id, COUNT(*) AS seats FROM {$wpdb->prefix}incalendar_attendees WHERE registration_id = %d AND ticket_type_id > 0 GROUP BY ticket_type_id", $registration_id );
		} else {
			$sql = $wpdb->prepare( "SELECT ticket_type_id, COUNT(*) AS seats FROM {$wpdb->prefix}incalendar_attendees WHERE registration_id = %d AND status = %s AND ticket_type_id > 0 GROUP BY ticket_type_id", $registration_id, $status );
		}
		$seats = array();
		foreach ( (array) $wpdb->get_results( $sql ) as $row ) {
			$seats[ (int) $row->ticket_type_id ] = (int) $row->seats;
		}

		return $seats;
	}

	/**
	 * A new key for a registration's own link: 32 random bytes, never stored.
	 *
	 * @return string 64 hexadecimal characters.
	 */
	public static function token() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * What is stored of a key: its SHA-256.
	 *
	 * @param string $token The key.
	 * @return string 64 hexadecimal characters.
	 */
	public static function hash_token( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * Stores the hash of a registration's new key, which voids the link before it.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $hash            hash_token() of the key; '' voids every link.
	 * @return bool False on a database error.
	 */
	public static function set_token_hash( $registration_id, $hash ) {
		global $wpdb;

		return false !== $wpdb->update( self::table( 'registrations' ), array( 'token_hash' => (string) $hash ), array( 'id' => (int) $registration_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Puts back the hash of a registration's key that an email which never arrived replaced,
	 * so the link of the last email that did opens the page again. Only while the hash is still
	 * the one that email stored: a later email's link is never undone.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $previous        The hash before the email ('' voids every link).
	 * @param string $replaced        The hash the email stored.
	 * @return bool True when the hash was put back.
	 */
	public static function restore_token_hash( $registration_id, $previous, $replaced ) {
		global $wpdb;

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET token_hash = %s WHERE id = %d AND token_hash = %s", (string) $previous, (int) $registration_id, (string) $replaced ) );
	}

	/**
	 * Whether a key opens a registration's link, compared in constant time.
	 *
	 * @param object|null $registration The registration.
	 * @param mixed       $key          The key given.
	 * @return bool
	 */
	public static function token_matches( $registration, $key ) {
		return is_object( $registration )
			&& ! empty( $registration->token_hash )
			&& is_string( $key )
			&& '' !== $key
			&& hash_equals( (string) $registration->token_hash, self::hash_token( $key ) );
	}

	/**
	 * A registration's own link: "Your registration" on the event's page.
	 *
	 * @param int    $event_id        The event.
	 * @param int    $registration_id The registration.
	 * @param string $token           Its key.
	 * @return string
	 */
	public static function link_url( $event_id, $registration_id, $token ) {
		return add_query_arg(
			array(
				self::LINK_PARAM => (int) $registration_id,
				self::KEY_PARAM  => $token,
			),
			get_permalink( $event_id )
		);
	}

	/**
	 * A registration.
	 *
	 * @param int $registration_id The registration.
	 * @return object|null
	 */
	public static function get_registration( $registration_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_registrations WHERE id = %d", $registration_id ) );

		return $row ? $row : null;
	}

	/**
	 * An attendee.
	 *
	 * @param int $attendee_id The attendee.
	 * @return object|null
	 */
	public static function get_attendee( $attendee_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_attendees WHERE id = %d", $attendee_id ) );

		return $row ? $row : null;
	}

	/**
	 * A registration's attendees, in the order they were given.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $status          'confirmed' or 'canceled'; '' for all.
	 * @return object[]
	 */
	public static function attendees_of( $registration_id, $status = '' ) {
		global $wpdb;
		if ( '' === $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_attendees WHERE registration_id = %d ORDER BY id ASC", $registration_id ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_attendees WHERE registration_id = %d AND status = %s ORDER BY id ASC", $registration_id, $status ) );
		}

		return $rows ? $rows : array();
	}

	/**
	 * The scope an event's registrations fix: another would leave them without a date.
	 *
	 * @param int $event_id The event.
	 * @return string '' without registrations, 'series' or 'date'.
	 */
	public static function locked_scope( $event_id ) {
		global $wpdb;
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_key FROM {$wpdb->prefix}incalendar_registrations WHERE event_id = %d LIMIT 1", $event_id ) );
		if ( null === $key ) {
			return '';
		}

		return '' === (string) $key ? 'series' : 'date';
	}

	/**
	 * Whether an event, or one of its dates, has registrations, whatever their status.
	 *
	 * @param int         $event_id The event.
	 * @param string|null $key      A date's key, '' for the series; null for any.
	 * @return bool
	 */
	public static function has_registrations( $event_id, $key = null ) {
		global $wpdb;
		if ( null === $key ) {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}incalendar_registrations WHERE event_id = %d", $event_id ) );
		} else {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}incalendar_registrations WHERE event_id = %d AND occurrence_key = %s", $event_id, $key ) );
		}

		return (int) $count > 0;
	}

	/**
	 * Queues an email, once: a row whose idempotency key exists already is not written again.
	 *
	 * @param array $row 'type', 'registration_id', 'attendee_id', 'occurrence_key', 'recipient',
	 *                   'idempotency_key', 'due_at' (UTC; now when left out).
	 * @return int|false 1 written, 0 when the key exists, false on a database error.
	 */
	public static function queue_email( array $row ) {
		global $wpdb;
		$row = array_merge(
			array(
				'type'            => '',
				'registration_id' => 0,
				'attendee_id'     => 0,
				'occurrence_key'  => '',
				'recipient'       => '',
				'idempotency_key' => '',
				'due_at'          => self::now(),
			),
			$row
		);
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}incalendar_email_outbox ( type, registration_id, attendee_id, occurrence_key, recipient, idempotency_key, status, attempts, last_error, due_at ) VALUES ( %s, %d, %d, %s, %s, %s, 'queued', 0, '', %s )",
				(string) $row['type'],
				(int) $row['registration_id'],
				(int) $row['attendee_id'],
				(string) $row['occurrence_key'],
				(string) $row['recipient'],
				(string) $row['idempotency_key'],
				(string) $row['due_at']
			)
		);

		return false === $result ? false : (int) $result;
	}

	/**
	 * Queues again, due now, the emails of these keys that the outbox canceled unsent for a
	 * reason that no longer holds, as fresh rows: no attempt made, no error.
	 *
	 * @param string[] $keys   Idempotency keys.
	 * @param string   $reason The reason they were canceled for (InCalendar_Registration_Mail::unwanted()).
	 * @return int|false Rows queued again; false on a database error.
	 */
	public static function queue_again( array $keys, $reason ) {
		global $wpdb;
		$keys = array_values( array_filter( array_map( 'strval', $keys ), 'strlen' ) );
		if ( ! $keys ) {
			return 0;
		}
		$places = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET status = 'queued', attempts = 0, last_error = '', due_at = %s WHERE idempotency_key IN ( {$places} ) AND status = 'canceled' AND last_error = %s", array_merge( array( self::now() ), $keys, array( (string) $reason ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one array of replacements; $places holds one %s per key.

		return false === $result ? false : (int) $result;
	}

	/**
	 * The emails due: queued ones, and ones left sending whose claim has ended (a send that
	 * stopped half-way), oldest first, of the kinds registered (InCalendar_Registration_Outbox::kinds()).
	 *
	 * @param string $now             UTC now.
	 * @param int    $limit           How many at most.
	 * @param int    $registration_id One registration's only; 0 for any.
	 * @return object[]
	 */
	public static function due_emails( $now, $limit, $registration_id = 0 ) {
		global $wpdb;
		// Only the kinds registered: a row of a kind nobody registers now waits, untouched, and
		// takes no place in the batch.
		$kinds = array_keys( InCalendar_Registration_Outbox::kinds() );
		if ( ! $kinds ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $kinds ), '%s' ) );
		if ( $registration_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_email_outbox WHERE status IN ( 'queued', 'sending' ) AND due_at <= %s AND type IN ( {$in} ) AND registration_id = %d ORDER BY due_at ASC, id ASC LIMIT %d", array_merge( array( $now ), $kinds, array( $registration_id, $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one array of replacements; $in holds one placeholder per kind.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_email_outbox WHERE status IN ( 'queued', 'sending' ) AND due_at <= %s AND type IN ( {$in} ) ORDER BY due_at ASC, id ASC LIMIT %d", array_merge( array( $now ), $kinds, array( $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one array of replacements; $in holds one placeholder per kind.
		}

		return $rows ? $rows : array();
	}

	/**
	 * Claims an email before it is sent: one UPDATE from the status and attempts read, so of
	 * two senders only one changes the row, and only that one sends it.
	 *
	 * @param object $row      The outbox row, as due_emails() read it.
	 * @param string $retry_at UTC time the claim ends, when a send that stopped is due again.
	 * @return bool True when this sender has it.
	 */
	public static function claim_email( $row, $retry_at ) {
		global $wpdb;

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET status = 'sending', attempts = attempts + 1, due_at = %s WHERE id = %d AND status = %s AND attempts = %d", $retry_at, $row->id, $row->status, $row->attempts ) );
	}

	/**
	 * Records how a claimed email ended.
	 *
	 * @param int    $email_id The outbox row.
	 * @param string $status   'sent', 'queued' (a retry), 'failed' or 'canceled'.
	 * @param string $error    Why it failed or was canceled, cut to 255 characters.
	 * @param string $due_at   UTC time of a retry; '' leaves due_at as it is. Not for 'sent'.
	 * @return bool True when the row changed.
	 */
	public static function finish_email( $email_id, $status, $error = '', $due_at = '' ) {
		global $wpdb;
		if ( ! in_array( $status, array( 'sent', 'queued', 'failed', 'canceled' ), true ) ) {
			return false;
		}
		$error = mb_substr( (string) $error, 0, 255 );
		if ( 'sent' === $status ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET status = %s, last_error = %s, sent_at = %s WHERE id = %d AND status = 'sending'", $status, $error, self::now(), $email_id );
		} elseif ( '' !== $due_at ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET status = %s, last_error = %s, sent_at = NULL, due_at = %s WHERE id = %d AND status = 'sending'", $status, $error, $due_at, $email_id );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET status = %s, last_error = %s, sent_at = NULL WHERE id = %d AND status = 'sending'", $status, $error, $email_id );
		}

		return 1 === (int) $wpdb->query( $sql );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
