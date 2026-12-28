<?php
/**
 * The outbox of registration emails: who is written to, under which key, and when.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the registrations' own tables.

/**
 * Decides who gets which registration email and writes each as a row of the
 * outbox ({prefix}incalendar_email_outbox), where InCalendar_Registration_Mail sends it.
 *
 * A registration's rows are written in the same transaction as the
 * registration (InCalendar_Registration_Store's in_transaction callback), so an email
 * exists exactly when what it tells happened. Each row has an idempotency key
 * that names its type, the registration and the recipient's role (registrant,
 * a{attendee}, team, extra), never an address, and the outbox holds each key
 * once: writing a row twice writes nothing the second time, which is how a
 * registration confirmed again after "Not spam", a resent page or a cron run
 * that overlaps another never sends anyone the same email twice. A confirmation
 * or a copy the outbox canceled unsent, because its registration was marked as
 * spam before it went, is queued again when the registration is confirmed again.
 *
 * The people of a registration are the registrant and each seat's address,
 * once per address and never the registrant's again; the team is the event's
 * organizer, while public, else the site's admin email, and the extra address
 * of Events → Settings → Registration.
 *
 * The kinds of email are a registry (kinds(), filter incalendar_email_kinds): the six
 * inCalendar builds, and any an add-on registers, each saying what it is built as, whether
 * it counts as a confirmation the registration's people got, whether it needs its
 * registration still confirmed and whether it replies to the registrant. An add-on queues rows of its own
 * kinds with row() and write(), and may give the registrant another confirming kind
 * (incalendar_email_registrant_kind). A row of a kind nobody registers waits in the
 * outbox, untouched, until its kind is registered again.
 */
class InCalendar_Registration_Outbox {

	/**
	 * The emails inCalendar builds, by kind: six. Each is built as itself ('as' ''), and says
	 * whether a row of its kind counts as the person having been told of the registration
	 * ('confirms': inCalendar reads it nowhere itself and carries it for add-ons), whether
	 * its registration, and its seat, must still be confirmed when it is sent
	 * ('needs_confirmed') and whether it replies to the registrant ('reply_to_registrant').
	 */
	const KINDS = array(
		'confirmation'          => array(
			'as'                  => '',
			'confirms'            => true,
			'needs_confirmed'     => true,
			'reply_to_registrant' => false,
		),
		'attendee'              => array(
			'as'                  => '',
			'confirms'            => true,
			'needs_confirmed'     => true,
			'reply_to_registrant' => false,
		),
		'cancellation'          => array(
			'as'                  => '',
			'confirms'            => false,
			'needs_confirmed'     => false,
			'reply_to_registrant' => false,
		),
		'attendee_cancellation' => array(
			'as'                  => '',
			'confirms'            => false,
			'needs_confirmed'     => false,
			'reply_to_registrant' => false,
		),
		'notice'                => array(
			'as'                  => '',
			'confirms'            => false,
			'needs_confirmed'     => false,
			'reply_to_registrant' => true,
		),
		'notice_cancellation'   => array(
			'as'                  => '',
			'confirms'            => false,
			'needs_confirmed'     => false,
			'reply_to_registrant' => true,
		),
	);

	/**
	 * The kinds of email registered: KINDS, and those an add-on adds (filter
	 * incalendar_email_kinds). An answer that is not an array is KINDS; an entry is kept only
	 * when its kind is a short key (lowercase letters, digits and underscores, up to 32) and
	 * it is an array with the four keys: 'as' '' or one of KINDS, and a bool for each of the
	 * three others. Only the four keys are kept.
	 *
	 * @return array[] By kind: 'as', 'confirms', 'needs_confirmed', 'reply_to_registrant'.
	 */
	public static function kinds() {
		/**
		 * Filters the kinds of registration email: by kind, what it is built as ('' for
		 * itself, or one of the six inCalendar builds), and whether it confirms, needs a
		 * confirmed registration and replies to the registrant.
		 *
		 * @param array $kinds The six inCalendar builds.
		 */
		$answer = apply_filters( 'incalendar_email_kinds', self::KINDS );
		if ( ! is_array( $answer ) ) {
			return self::KINDS;
		}
		$kinds = array();
		foreach ( $answer as $kind => $entry ) {
			if (
				! is_string( $kind )
				|| 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $kind )
				|| ! is_array( $entry )
				|| ! isset( $entry['as'], $entry['confirms'], $entry['needs_confirmed'], $entry['reply_to_registrant'] )
				|| ! is_string( $entry['as'] )
				|| ( '' !== $entry['as'] && ! isset( self::KINDS[ $entry['as'] ] ) )
				|| ! is_bool( $entry['confirms'] )
				|| ! is_bool( $entry['needs_confirmed'] )
				|| ! is_bool( $entry['reply_to_registrant'] )
			) {
				continue;
			}
			$kinds[ $kind ] = array(
				'as'                  => $entry['as'],
				'confirms'            => $entry['confirms'],
				'needs_confirmed'     => $entry['needs_confirmed'],
				'reply_to_registrant' => $entry['reply_to_registrant'],
			);
		}

		return $kinds;
	}

	/**
	 * The idempotency key of an email.
	 *
	 * @param string $type            One of kinds().
	 * @param int    $registration_id The registration.
	 * @param string $role            'registrant', 'a{attendee ID}', 'team' or 'extra'.
	 * @param string $suffix          What sets the email apart from others of its kind: a
	 *                                seat, a resend's number, or what an add-on's kind needs.
	 * @return string
	 */
	public static function key( $type, $registration_id, $role, $suffix = '' ) {
		$key = $type . ':' . (int) $registration_id . ':' . $role;

		return '' === (string) $suffix ? $key : $key . ':' . $suffix;
	}

	/**
	 * The email of an event's organizer, when the organizer is public (published, without
	 * a password) and the email is valid: the address the team's notices go to and the
	 * people's emails reply to.
	 *
	 * @param int $event_id The event.
	 * @return string '' when there is none to use.
	 */
	public static function organizer_email( $event_id ) {
		$organizer_id = (int) get_post_meta( $event_id, '_incalendar_organizer_id', true );
		$organizer    = $organizer_id ? get_post( $organizer_id ) : null;
		if (
			! $organizer
			|| InCalendar_Post_Types::ORGANIZER !== $organizer->post_type
			|| 'publish' !== $organizer->post_status
			|| '' !== (string) $organizer->post_password
		) {
			return '';
		}
		$email = trim( (string) get_post_meta( $organizer_id, '_incalendar_organizer_email', true ) );

		return is_email( $email ) ? $email : '';
	}

	/**
	 * Who gets the team's notices of an event's registrations and cancellations, and the
	 * emails that ask the team to act.
	 *
	 * @param int  $event_id The event.
	 * @param bool $always   True for an email that asks the team to act, which goes whether or
	 *                       not the notices are on.
	 * @return array Role ⇒ address: 'team' (the organizer's email, else the site's admin
	 *               email) and 'extra' (the address of Settings, when it is another); empty
	 *               while the notices are turned off, unless $always.
	 */
	public static function team( $event_id, $always = false ) {
		if ( ! $always && ! (int) incalendar_get_setting( 'registration_notice' ) ) {
			return array();
		}
		$team      = array();
		$organizer = self::organizer_email( $event_id );
		$address   = '' !== $organizer ? $organizer : trim( (string) get_option( 'admin_email' ) );
		if ( is_email( $address ) ) {
			$team['team'] = $address;
		}
		$extra = trim( (string) incalendar_get_setting( 'registration_notice_to' ) );
		if ( is_email( $extra ) && ( ! isset( $team['team'] ) || strtolower( $extra ) !== strtolower( $team['team'] ) ) ) {
			$team['extra'] = $extra;
		}

		return $team;
	}

	/**
	 * The people a registration writes to: the registrant, then each seat's address, once
	 * per address (compared in lowercase), never the registrant's again. A seat without an
	 * email gets nothing.
	 *
	 * @param object   $registration The registration.
	 * @param object[] $attendees    Its seats.
	 * @return array Role ⇒ address: 'registrant', then 'a{attendee ID}'.
	 */
	public static function people( $registration, array $attendees ) {
		$people = array();
		$seen   = array();
		$email  = trim( (string) $registration->email );
		if ( is_email( $email ) ) {
			$people['registrant']         = $email;
			$seen[ strtolower( $email ) ] = true;
		}
		foreach ( $attendees as $attendee ) {
			$address = trim( (string) $attendee->email );
			if ( '' === $address || ! is_email( $address ) || isset( $seen[ strtolower( $address ) ] ) ) {
				continue;
			}
			$seen[ strtolower( $address ) ]      = true;
			$people[ 'a' . (int) $attendee->id ] = $address;
		}

		return $people;
	}

	/**
	 * Writes the emails of a confirmed registration: the confirmation to the registrant (or
	 * the kind incalendar_email_registrant_kind answers), a copy to each other address and a
	 * notice to the team, all due now. A spam registration writes none. Called inside the
	 * registration's transaction, so what the registration became reads as such here. A
	 * row of the same key the outbox canceled unsent because the registration was no longer
	 * confirmed ("Mark as spam" before it went, then "Not spam") is queued again, so the
	 * person gets it after all; a row that was sent never goes twice.
	 *
	 * @param int  $registration_id The registration.
	 * @param bool $to_people       False when the team added it without emailing the people.
	 * @return int|false Rows written or queued again; false on a database error, so the caller rolls back.
	 */
	public static function queue_registration( $registration_id, $to_people = true ) {
		$registration = InCalendar_Registration_Store::get_registration( $registration_id );
		if ( ! $registration || 'confirmed' !== $registration->status ) {
			return 0;
		}
		$id   = (int) $registration->id;
		$rows = array();
		if ( $to_people ) {
			$first = self::registrant_kind( $id );
			foreach ( self::people( $registration, InCalendar_Registration_Store::attendees_of( $id, 'confirmed' ) ) as $role => $address ) {
				$type   = 'registrant' === $role ? $first : 'attendee';
				$rows[] = self::row( $type, $registration, self::seat_of( $role ), $address, self::key( $type, $id, $role ) );
			}
		}
		foreach ( self::team( (int) $registration->event_id ) as $role => $address ) {
			$rows[] = self::row( 'notice', $registration, 0, $address, self::key( 'notice', $id, $role ) );
		}
		$written = self::write( $rows );
		if ( false === $written || ! $rows ) {
			return $written;
		}
		$queued = InCalendar_Registration_Store::queue_again( wp_list_pluck( $rows, 'idempotency_key' ), 'status' );

		return false === $queued ? false : $written + $queued;
	}

	/**
	 * Writes the emails of a cancellation. A whole registration ($attendee_id 0): the
	 * cancellation to the registrant, a copy to each other address and a notice to the
	 * team. One seat: a copy to that seat's address (when it has one that is not the
	 * registrant's), the cancellation to the registrant and a notice to the team, each
	 * keyed by the seat. A seat that was told already is not told again, whole or not.
	 *
	 * @param int  $registration_id The registration.
	 * @param int  $attendee_id     The seat canceled, or 0 for the whole registration.
	 * @param bool $to_registrant   False when the team cancels without emailing the registrant.
	 * @return int|false Rows written; false on a database error, so the caller rolls back.
	 */
	public static function queue_cancellation( $registration_id, $attendee_id = 0, $to_registrant = true ) {
		$registration = InCalendar_Registration_Store::get_registration( $registration_id );
		if ( ! $registration || 'spam' === $registration->status ) {
			return 0;
		}
		$id          = (int) $registration->id;
		$attendee_id = (int) $attendee_id;
		$team        = self::team( (int) $registration->event_id );
		$rows        = array();

		if ( 0 === $attendee_id ) {
			foreach ( self::people( $registration, InCalendar_Registration_Store::attendees_of( $id ) ) as $role => $address ) {
				if ( 'registrant' !== $role ) {
					$rows[] = self::row( 'attendee_cancellation', $registration, self::seat_of( $role ), $address, self::key( 'attendee_cancellation', $id, $role ) );
				} elseif ( $to_registrant ) {
					$rows[] = self::row( 'cancellation', $registration, 0, $address, self::key( 'cancellation', $id, 'registrant' ) );
				}
			}
			foreach ( $team as $role => $address ) {
				$rows[] = self::row( 'notice_cancellation', $registration, 0, $address, self::key( 'notice_cancellation', $id, $role ) );
			}

			return self::write( $rows );
		}

		$attendee = InCalendar_Registration_Store::get_attendee( $attendee_id );
		if ( ! $attendee || (int) $attendee->registration_id !== $id ) {
			return 0;
		}
		$seat   = 'a' . $attendee_id;
		$people = self::people( $registration, array( $attendee ) );
		if ( isset( $people[ $seat ] ) ) {
			$rows[] = self::row( 'attendee_cancellation', $registration, $attendee_id, $people[ $seat ], self::key( 'attendee_cancellation', $id, $seat ) );
		}
		if ( $to_registrant && isset( $people['registrant'] ) ) {
			$rows[] = self::row( 'cancellation', $registration, $attendee_id, $people['registrant'], self::key( 'cancellation', $id, 'registrant', $seat ) );
		}
		foreach ( $team as $role => $address ) {
			$rows[] = self::row( 'notice_cancellation', $registration, $attendee_id, $address, self::key( 'notice_cancellation', $id, $role, $seat ) );
		}

		return self::write( $rows );
	}

	/**
	 * Writes the confirmation again for "Resend confirmation", under a numbered key: 1 +
	 * the resends already in the outbox. It carries a new link to "Your registration". The
	 * registrant's confirming kind (incalendar_email_registrant_kind) is resent, numbered among
	 * the resends of that kind.
	 *
	 * @param int $registration_id The registration.
	 * @return int|false 1 written, 0 for a registration that is not confirmed (or two
	 *                   resends at once, the second), false on a database error.
	 */
	public static function queue_resend( $registration_id ) {
		global $wpdb;

		$registration = InCalendar_Registration_Store::get_registration( $registration_id );
		if ( ! $registration || 'confirmed' !== $registration->status || ! is_email( $registration->email ) ) {
			return 0;
		}
		$id     = (int) $registration->id;
		$type   = self::registrant_kind( $id );
		$prefix = self::key( $type, $id, 'registrant', 'resend' );
		$sent   = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}incalendar_email_outbox WHERE registration_id = %d AND idempotency_key LIKE %s",
				$id,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		return self::write( array( self::row( $type, $registration, 0, (string) $registration->email, $prefix . ( $sent + 1 ) ) ) );
	}

	/**
	 * The kind of the registrant's confirming email: 'confirmation', or another kind
	 * registered (kinds()) that incalendar_email_registrant_kind answers.
	 *
	 * @param int $registration_id The registration.
	 * @return string
	 */
	private static function registrant_kind( $registration_id ) {
		/**
		 * Filters the kind of email that confirms a registration to its registrant.
		 *
		 * @param string $kind            'confirmation'.
		 * @param int    $registration_id The registration.
		 */
		$kind = apply_filters( 'incalendar_email_registrant_kind', 'confirmation', (int) $registration_id );

		return is_string( $kind ) && isset( self::kinds()[ $kind ] ) ? $kind : 'confirmation';
	}

	/**
	 * The attendee a role stands for.
	 *
	 * @param string $role 'a{attendee ID}', or another role.
	 * @return int The attendee ID, 0 for any other role.
	 */
	private static function seat_of( $role ) {
		return 0 === strpos( (string) $role, 'a' ) ? (int) substr( (string) $role, 1 ) : 0;
	}

	/**
	 * One row of the outbox, as InCalendar_Registration_Store::queue_email() takes it. Public: an
	 * add-on queues the rows of its own kinds with it and write().
	 *
	 * @param string      $type         One of kinds().
	 * @param object      $registration The registration.
	 * @param int         $attendee_id  The seat the email is about, or 0.
	 * @param string      $address      The recipient.
	 * @param string      $key          Its idempotency key.
	 * @param string|null $date         The date the email is for; null for the registration's.
	 * @param string      $due          UTC 'Y-m-d H:i:s'; '' for now.
	 * @return array
	 */
	public static function row( $type, $registration, $attendee_id, $address, $key, $date = null, $due = '' ) {
		return array(
			'type'            => $type,
			'registration_id' => (int) $registration->id,
			'attendee_id'     => (int) $attendee_id,
			'occurrence_key'  => null === $date ? (string) $registration->occurrence_key : (string) $date,
			'recipient'       => (string) $address,
			'idempotency_key' => $key,
			'due_at'          => '' === $due ? InCalendar_Registration_Store::now() : $due,
		);
	}

	/**
	 * Writes rows to the outbox, stopping at the first database error. Public, with row().
	 *
	 * @param array[] $rows Rows, as row() builds them.
	 * @return int|false Rows written (a key that exists writes none); false on an error.
	 */
	public static function write( array $rows ) {
		$written = 0;
		foreach ( $rows as $row ) {
			$result = InCalendar_Registration_Store::queue_email( $row );
			if ( false === $result ) {
				return false;
			}
			$written += (int) $result;
		}

		return $written;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
