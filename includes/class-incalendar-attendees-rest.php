<?php
/**
 * The team's actions on attendees, through inCalendar's REST API.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The routes of incalendar/v1/attendees, which Events → Attendees calls: add a
 * registration, cancel a seat, act on several at once, resend a confirmation,
 * and mark a registration as spam or not. A bulk action other than cancel is an
 * add-on's (incalendar_attendees_bulk).
 *
 * Who may: a user who can edit the event a row belongs to. The capability
 * incalendar_manage_attendees, asked with the event's ID, is mapped to edit_post of
 * that event (map_meta_cap()), and every permission callback reads its rows
 * first and asks for each row's own event, so a user who edits one event acts
 * on no other's attendees. The REST API's cookie authentication needs the
 * wp_rest nonce (X-WP-Nonce): without it the user is nobody, and is refused
 * before any row is read.
 *
 * Every answer carries the counts of the row's date (counts()), which the
 * screen shows as they change.
 *
 * An event that sells tickets takes the team's registrations from the add-on that
 * sells them (incalendar_attendees_add), which may also refuse a change to a seat
 * (incalendar_attendees_refusal). With nobody answering, nobody is added to such an
 * event, and a registration that carries a ticket is frozen: it is not canceled nor
 * marked as spam, and none is confirmed from spam; its confirmation is still sent
 * again.
 */
class InCalendar_Attendees_Rest {

	/** The capability of managing an event's attendees, asked with the event's ID. */
	const CAPABILITY = 'incalendar_manage_attendees';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * Maps incalendar_manage_attendees to edit_post of the event it is asked for: those who
	 * edit an event manage its attendees, with no new role. Without an event, or for
	 * a post that is not one, nobody may. Filter map_meta_cap.
	 *
	 * @param string[] $caps    The primitive capabilities asked for.
	 * @param string   $cap     The capability checked.
	 * @param int      $user_id The user.
	 * @param array    $args    What the capability was asked with: the event's ID first.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::CAPABILITY !== $cap ) {
			return $caps;
		}
		$event_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		if ( $event_id <= 0 || InCalendar_Post_Types::EVENT !== get_post_type( $event_id ) ) {
			return array( 'do_not_allow' );
		}

		return map_meta_cap( 'edit_post', $user_id, $event_id );
	}

	/**
	 * Whether the current user manages an event's attendees.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function can_manage( $event_id ) {
		return current_user_can( self::CAPABILITY, (int) $event_id );
	}

	/**
	 * Registers the team's routes. Action rest_api_init.
	 */
	public static function register_routes() {
		$namespace = InCalendar_Registration::REST_NAMESPACE;
		$id        = array(
			'type'              => 'integer',
			'required'          => true,
			'sanitize_callback' => 'absint',
		);

		register_rest_route(
			$namespace,
			'/attendees',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'add' ),
				'permission_callback' => array( __CLASS__, 'permission_event' ),
				'args'                => array(
					'event'         => $id,
					'date'          => array(
						'type'    => 'string',
						'default' => '',
					),
					'name'          => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'         => array(
						'type'     => 'string',
						'required' => true,
					),
					'attendees'     => array(
						'type'     => 'array',
						'required' => true,
					),
					'over_capacity' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'send_email'    => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/attendees/(?P<id>\d+)/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cancel' ),
				'permission_callback' => array( __CLASS__, 'permission_attendee' ),
				'args'                => array(
					'id'               => $id,
					'email_registrant' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/attendees/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'bulk' ),
				'permission_callback' => array( __CLASS__, 'permission_bulk' ),
				'args'                => array(
					// No list of actions: bulk() takes cancel, and asks incalendar_attendees_bulk for the others.
					'action' => array(
						'type'     => 'string',
						'required' => true,
					),
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'minItems' => 1,
						'maxItems' => 200,
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/attendees/registrations/(?P<id>\d+)/resend',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'resend' ),
				'permission_callback' => array( __CLASS__, 'permission_registration' ),
				'args'                => array( 'id' => $id ),
			)
		);
		register_rest_route(
			$namespace,
			'/attendees/registrations/(?P<id>\d+)/spam',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'spam' ),
				'permission_callback' => array( __CLASS__, 'permission_registration' ),
				'args'                => array(
					'id'   => $id,
					'spam' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
	}

	/* ---------------------------------------------------------- Permissions */

	/**
	 * Whoever may add a registration to the event named in the request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public static function permission_event( WP_REST_Request $request ) {
		$refused = self::refused();
		if ( $refused ) {
			return $refused;
		}

		return self::can_manage( absint( $request->get_param( 'event' ) ) ) ? true : self::forbidden();
	}

	/**
	 * Whoever may act on the attendee in the route: an editor of its own event.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public static function permission_attendee( WP_REST_Request $request ) {
		$refused = self::refused();
		if ( $refused ) {
			return $refused;
		}
		$attendee = InCalendar_Registration_Store::get_attendee( absint( $request->get_param( 'id' ) ) );
		if ( ! $attendee ) {
			return self::error( 'incalendar_not_found', __( 'This attendee no longer exists. Reload the page.', 'incalendar' ), 404 );
		}

		return self::can_manage( (int) $attendee->event_id ) ? true : self::forbidden();
	}

	/**
	 * Whoever may act on the registration in the route: an editor of its own event.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public static function permission_registration( WP_REST_Request $request ) {
		$refused = self::refused();
		if ( $refused ) {
			return $refused;
		}
		$registration = InCalendar_Registration_Store::get_registration( absint( $request->get_param( 'id' ) ) );
		if ( ! $registration ) {
			return self::error( 'incalendar_not_found', __( 'This registration no longer exists. Reload the page.', 'incalendar' ), 404 );
		}

		return self::can_manage( (int) $registration->event_id ) ? true : self::forbidden();
	}

	/**
	 * Whoever may act on every attendee of a bulk action: an editor of each row's own
	 * event. One row refused refuses the whole request; rows that no longer exist are
	 * left to bulk(), which says so.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public static function permission_bulk( WP_REST_Request $request ) {
		$refused = self::refused();
		if ( $refused ) {
			return $refused;
		}
		$events = array();
		foreach ( self::ids( $request->get_param( 'ids' ) ) as $attendee_id ) {
			$attendee = InCalendar_Registration_Store::get_attendee( $attendee_id );
			if ( $attendee ) {
				$events[ (int) $attendee->event_id ] = true;
			}
		}
		if ( ! $events ) {
			return self::error( 'incalendar_not_found', __( 'These attendees no longer exist. Reload the page.', 'incalendar' ), 404 );
		}
		foreach ( array_keys( $events ) as $event_id ) {
			if ( ! self::can_manage( $event_id ) ) {
				return self::forbidden();
			}
		}

		return true;
	}

	/* -------------------------------------------------------------- Actions */

	/**
	 * Adds a registration for the team: to a published event, for one of its dates,
	 * past or upcoming (or its whole series), with the names and emails checked as
	 * the form checks them, within the capacity unless "Allow over capacity" says
	 * otherwise, and with a confirmation unless "Email a confirmation" is unticked.
	 * The team's notice is queued either way. The add-on that sells tickets adds to an
	 * event that sells them (incalendar_attendees_add); with nobody answering, nobody is.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error 201 with the counts, the registration and its seats.
	 */
	public static function add( WP_REST_Request $request ) {
		$event_id = absint( $request->get_param( 'event' ) );
		$event    = get_post( $event_id );
		if ( ! $event || InCalendar_Post_Types::EVENT !== $event->post_type || 'publish' !== $event->post_status ) {
			return self::error( 'incalendar_invalid', __( 'Registrations are added to published events only.', 'incalendar' ), 400 );
		}

		$key = '';
		if ( 'series' !== InCalendar_Registration_Meta::scope( $event_id ) ) {
			$key = is_string( $request->get_param( 'date' ) ) ? sanitize_text_field( $request->get_param( 'date' ) ) : '';
			if ( '' === $key || ! InCalendar_Registration_Dates::is_key( $key ) || null === InCalendar_Registration_Dates::occurrence( $event_id, $key ) ) {
				return self::error( 'incalendar_invalid', InCalendar_Registration::message( 'date' ), 400 );
			}
		}

		$name = InCalendar_Registration_Submit::clean_text( $request->get_param( 'name' ), InCalendar_Registration_Submit::NAME_LENGTH );
		if ( null === $name || '' === $name ) {
			return self::error( 'incalendar_invalid', InCalendar_Registration::message( 'name' ), 400 );
		}
		$email = InCalendar_Registration_Submit::clean_email( $request->get_param( 'email' ), true );
		if ( null === $email ) {
			return self::error( 'incalendar_invalid', InCalendar_Registration::message( 'email' ), 400 );
		}

		/**
		 * Filters the team's registration before inCalendar adds it: an answer is the route's.
		 *
		 * @param null            $answer     Null: inCalendar adds it.
		 * @param WP_REST_Request $request    The request.
		 * @param int             $event_id   The event, published.
		 * @param string          $key        The date's key, checked; '' for the series.
		 * @param array           $registrant 'name' and 'email', checked.
		 */
		$registrant = array(
			'name'  => $name,
			'email' => $email,
		);
		$answer     = apply_filters( 'incalendar_attendees_add', null, $request, $event_id, $key, $registrant );
		if ( $answer instanceof WP_REST_Response || is_wp_error( $answer ) ) {
			return $answer;
		}
		// Nobody adds a plain registration to an event that sells tickets.
		if ( InCalendar_Registration_Meta::sells_tickets( $event_id ) ) {
			return self::error( 'incalendar_frozen', self::frozen_text(), 409 );
		}
		$rows      = $request->get_param( 'attendees' );
		$attendees = InCalendar_Registration_Submit::attendees_from( is_array( $rows ) ? $rows : array() );
		if ( is_string( $attendees ) ) {
			return self::error( 'incalendar_invalid', InCalendar_Registration::message( $attendees ), 400 );
		}
		if ( ! $attendees || count( $attendees ) > InCalendar_Registration_Meta::MOST_SEATS ) {
			return self::error( 'incalendar_invalid', InCalendar_Registration::message( 'seats', InCalendar_Registration_Meta::MOST_SEATS ), 400 );
		}

		$send   = self::flag( $request->get_param( 'send_email' ), true );
		$result = InCalendar_Registration_Store::create(
			array(
				'event_id'       => $event_id,
				'occurrence_key' => $key,
				'status'         => 'confirmed',
				'name'           => $name,
				'email'          => $email,
				'source'         => 'admin',
				'ip'             => '',
				'user_agent'     => '',
				'user_id'        => get_current_user_id(),
				'capacity'       => InCalendar_Registration_Meta::capacity( $event_id ),
			),
			$attendees,
			array(
				'over_capacity'  => self::flag( $request->get_param( 'over_capacity' ), false ),
				'in_transaction' => function ( $registration_id ) use ( $send ) {
					return false !== InCalendar_Registration_Outbox::queue_registration( $registration_id, $send );
				},
			)
		);
		if ( 'full' === $result['error'] ) {
			return self::error( 'incalendar_full', InCalendar_Registration::message( '' === $key ? 'full' : 'date_full' ), 409 );
		}
		if ( '' !== $result['error'] ) {
			return self::error( 'incalendar_failed', InCalendar_Registration::message( 'failed' ), 500 );
		}

		// The emails go after the commit.
		InCalendar_Registration_Mail::send_registration( $result['registration_id'] );

		$seats = array();
		foreach ( $result['attendee_ids'] as $attendee_id ) {
			$seats[] = self::attendee_data( $attendee_id );
		}

		return new WP_REST_Response(
			array(
				'counts'          => self::counts( $event_id, $key ),
				'registration_id' => (int) $result['registration_id'],
				'attendees'       => $seats,
			),
			201
		);
	}

	/**
	 * Cancels one seat: it is given back, and with the registration's last seat the
	 * registration is canceled. The team is told; the registrant only with "Email the
	 * registrant". A refusal (refusal()) cancels nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error 200 with the counts, the attendee and whether the registration was canceled.
	 */
	public static function cancel( WP_REST_Request $request ) {
		$attendee_id = absint( $request->get_param( 'id' ) );
		$attendee    = InCalendar_Registration_Store::get_attendee( $attendee_id );
		if ( ! $attendee ) {
			return self::error( 'incalendar_not_found', __( 'This attendee no longer exists. Reload the page.', 'incalendar' ), 404 );
		}
		$refusal = self::refusal( 'cancel', $attendee );
		if ( $refusal ) {
			return $refusal;
		}
		$result = self::cancel_seat( $attendee_id, self::flag( $request->get_param( 'email_registrant' ), false ) );
		if ( 'frozen' === $result['error'] ) {
			return self::error( 'incalendar_frozen', self::frozen_text(), 409 );
		}
		if ( 'unchanged' === $result['error'] ) {
			return self::error( 'incalendar_unchanged', __( 'This seat was canceled already.', 'incalendar' ), 409 );
		}
		if ( 'invalid' === $result['error'] ) {
			return self::error( 'incalendar_not_found', __( 'This attendee no longer exists. Reload the page.', 'incalendar' ), 404 );
		}
		if ( '' !== $result['error'] ) {
			return self::error( 'incalendar_failed', InCalendar_Registration::message( 'failed' ), 500 );
		}

		return new WP_REST_Response(
			array(
				'counts'                => self::counts( (int) $attendee->event_id, (string) $attendee->occurrence_key ),
				'attendee'              => self::attendee_data( $attendee_id ),
				'registration_canceled' => (bool) $result['registration_canceled'],
			),
			200
		);
	}

	/**
	 * Cancels several attendees, each in turn. A bulk cancel emails no registrant, and
	 * cancels nothing when one of the seats is refused (refusal()). Another action is an
	 * add-on's: incalendar_attendees_bulk answers it, and with nobody answering it is not
	 * available.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error 200 with the counts of the first row's date, the IDs done and those left as they were.
	 */
	public static function bulk( WP_REST_Request $request ) {
		$action = is_string( $request->get_param( 'action' ) ) ? sanitize_key( $request->get_param( 'action' ) ) : '';
		$ids    = self::ids( $request->get_param( 'ids' ) );
		if ( 'cancel' !== $action ) {
			/**
			 * Filters a bulk action that is not a cancel, once the permission is checked: an answer
			 * is the route's.
			 *
			 * @param null            $answer  Null: the action is not available.
			 * @param string          $action  The action asked for.
			 * @param int[]           $ids     The attendees, each once, 200 at most.
			 * @param WP_REST_Request $request The request.
			 */
			$answer = apply_filters( 'incalendar_attendees_bulk', null, $action, $ids, $request );
			if ( $answer instanceof WP_REST_Response || is_wp_error( $answer ) ) {
				return $answer;
			}

			return self::error( 'incalendar_invalid', __( 'That action is not available here.', 'incalendar' ), 400 );
		}
		foreach ( $ids as $attendee_id ) {
			$attendee = InCalendar_Registration_Store::get_attendee( $attendee_id );
			$refusal  = $attendee ? self::refusal( 'cancel', $attendee ) : null;
			if ( $refusal ) {
				return $refusal;
			}
		}
		$done      = array();
		$unchanged = array();
		$first     = null;
		foreach ( $ids as $attendee_id ) {
			$attendee = InCalendar_Registration_Store::get_attendee( $attendee_id );
			if ( ! $attendee ) {
				$unchanged[] = $attendee_id;
				continue;
			}
			if ( null === $first ) {
				$first = $attendee;
			}
			$result = self::cancel_seat( $attendee_id, false );
			if ( 'frozen' === $result['error'] ) {
				return self::error( 'incalendar_frozen', self::frozen_text(), 409 );
			}
			if ( '' === $result['error'] ) {
				$done[] = $attendee_id;
			} else {
				$unchanged[] = $attendee_id;
			}
		}

		return new WP_REST_Response(
			array(
				'counts'    => $first ? self::counts( (int) $first->event_id, (string) $first->occurrence_key ) : array(),
				'done'      => $done,
				'unchanged' => $unchanged,
			),
			200
		);
	}

	/**
	 * Sends a confirmed registration's confirmation again, at once, with a new link to
	 * "Your registration": the last link stops working.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error 200 with the counts.
	 */
	public static function resend( WP_REST_Request $request ) {
		$registration_id = absint( $request->get_param( 'id' ) );
		$registration    = InCalendar_Registration_Store::get_registration( $registration_id );
		if ( ! $registration ) {
			return self::error( 'incalendar_not_found', __( 'This registration no longer exists. Reload the page.', 'incalendar' ), 404 );
		}
		if ( 'confirmed' !== $registration->status ) {
			return self::error( 'incalendar_unchanged', __( 'Only a confirmed registration has a confirmation to send again.', 'incalendar' ), 409 );
		}
		if ( false === InCalendar_Registration_Outbox::queue_resend( $registration_id ) ) {
			return self::error( 'incalendar_failed', InCalendar_Registration::message( 'failed' ), 500 );
		}
		InCalendar_Registration_Mail::send_registration( $registration_id );

		return new WP_REST_Response(
			array(
				'counts'          => self::counts( (int) $registration->event_id, (string) $registration->occurrence_key ),
				'registration_id' => $registration_id,
			),
			200
		);
	}

	/**
	 * Marks a registration as spam, which gives its seats back, or as not spam, which
	 * confirms it while seats remain and sends its emails (with the keys they had, so
	 * nobody gets one twice). Either way the spam provider is told. A refusal (refusal())
	 * changes nothing: one with seats of ticket types is never confirmed from spam, the
	 * team adds the person with their tickets.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error 200 with the counts and the registration's new status.
	 */
	public static function spam( WP_REST_Request $request ) {
		$registration_id = absint( $request->get_param( 'id' ) );
		$registration    = InCalendar_Registration_Store::get_registration( $registration_id );
		if ( ! $registration ) {
			return self::error( 'incalendar_not_found', __( 'This registration no longer exists. Reload the page.', 'incalendar' ), 404 );
		}
		$as_spam = self::flag( $request->get_param( 'spam' ), true );
		$refusal = self::refusal( $as_spam ? 'spam' : 'not_spam', $registration );
		if ( $refusal ) {
			return $refusal;
		}
		if ( $as_spam ) {
			$result = InCalendar_Registration_Store::transition( $registration_id, 'confirmed', 'spam', array( 'user_id' => get_current_user_id() ) );
		} else {
			// A registration held as spam took no seat, and its date may have no row yet:
			// the store makes it with the event's capacity.
			$result = InCalendar_Registration_Store::transition(
				$registration_id,
				'spam',
				'confirmed',
				array(
					'user_id'        => get_current_user_id(),
					'capacity'       => InCalendar_Registration_Meta::capacity( (int) $registration->event_id ),
					'in_transaction' => function ( $id ) {
						return false !== InCalendar_Registration_Outbox::queue_registration( $id );
					},
				)
			);
		}
		if ( 'full' === $result ) {
			return self::error( 'incalendar_full', InCalendar_Registration::message( '' === (string) $registration->occurrence_key ? 'full' : 'date_full' ), 409 );
		}
		if ( 'unchanged' === $result ) {
			return self::error( 'incalendar_unchanged', __( 'Someone changed this registration first. Reload the page.', 'incalendar' ), 409 );
		}
		if ( 'frozen' === $result ) {
			return self::error( 'incalendar_frozen', self::frozen_text(), 409 );
		}
		if ( 'invalid' === $result ) {
			return self::error( 'incalendar_invalid', __( 'This registration cannot be changed so.', 'incalendar' ), 400 );
		}
		if ( '' !== $result ) {
			return self::error( 'incalendar_failed', InCalendar_Registration::message( 'failed' ), 500 );
		}
		if ( ! $as_spam ) {
			InCalendar_Registration_Mail::send_registration( $registration_id );
		}
		InCalendar_Spam::report( $registration, $as_spam );

		return new WP_REST_Response(
			array(
				'counts'          => self::counts( (int) $registration->event_id, (string) $registration->occurrence_key ),
				'registration_id' => $registration_id,
				'status'          => $as_spam ? 'spam' : 'confirmed',
			),
			200
		);
	}

	/* --------------------------------------------------------------- Counts */

	/**
	 * The counts of a date (or of a series, with ''): the people registered (confirmed
	 * seats of confirmed registrations), the capacity (null for no limit; the event's
	 * own until the date has its row), those checked in (as stored; an add-on shows
	 * them), the seats of registrations held as spam, and by how many the date is overbooked when its capacity was
	 * lowered below the seats taken.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return array 'registered', 'capacity', 'checked_in', 'spam', 'overbooked', 'overbooked_text',
	 *               and what incalendar_attendees_counts adds.
	 */
	public static function counts( $event_id, $key ) {
		global $wpdb;
		$event_id = (int) $event_id;
		$key      = (string) $key;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own tables; counts change with every action.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM( CASE WHEN a.status = 'confirmed' AND r.status = 'confirmed' THEN 1 ELSE 0 END ) AS registered, SUM( CASE WHEN a.status = 'confirmed' AND r.status = 'confirmed' AND a.checked_in_at IS NOT NULL THEN 1 ELSE 0 END ) AS checked_in, SUM( CASE WHEN a.status = 'confirmed' AND r.status = 'spam' THEN 1 ELSE 0 END ) AS spam FROM {$wpdb->prefix}incalendar_attendees a INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = a.registration_id WHERE a.event_id = %d AND a.occurrence_key = %s", $event_id, $key ) );

		$seats      = InCalendar_Registration_Store::capacity_row( $event_id, $key );
		$capacity   = $seats ? ( null === $seats->capacity ? null : (int) $seats->capacity ) : InCalendar_Registration_Meta::capacity( $event_id );
		$taken      = $seats ? (int) $seats->taken : 0;
		$overbooked = ( null !== $capacity && $taken > $capacity ) ? $taken - $capacity : 0;

		$counts = array(
			'registered'      => $row ? (int) $row->registered : 0,
			'capacity'        => $capacity,
			'checked_in'      => $row ? (int) $row->checked_in : 0,
			'spam'            => $row ? (int) $row->spam : 0,
			'overbooked'      => $overbooked,
			// Its words, which the screen's script shows as they are: the number decides them.
			'overbooked_text' => $overbooked > 0 ? InCalendar_Registration_Meta::overbooked_text( $overbooked ) : '',
		);

		/**
		 * Filters the counts of a date, which every answer carries and the screen shows: counts
		 * of its own are added beside inCalendar's.
		 *
		 * @param array  $counts   inCalendar's six.
		 * @param int    $event_id The event.
		 * @param string $key      The date's key, '' for the series.
		 */
		$filtered = apply_filters( 'incalendar_attendees_counts', $counts, $event_id, $key );

		return self::is_counts( $filtered, $counts ) ? $filtered : $counts;
	}

	/**
	 * Whether a filter's answer keeps the counts: each of inCalendar's of its type (an integer,
	 * the capacity also null, the overbooked line a string), and each added one a scalar.
	 *
	 * @param mixed $filtered The answer.
	 * @param array $counts   inCalendar's counts.
	 * @return bool
	 */
	private static function is_counts( $filtered, array $counts ) {
		if ( ! is_array( $filtered ) ) {
			return false;
		}
		foreach ( $counts as $name => $count ) {
			if ( ! array_key_exists( $name, $filtered ) || gettype( $filtered[ $name ] ) !== gettype( $count ) && ! ( 'capacity' === $name && ( null === $filtered[ $name ] || is_int( $filtered[ $name ] ) ) ) ) {
				return false;
			}
		}
		foreach ( $filtered as $name => $count ) {
			if ( ! is_string( $name ) || ! ( is_scalar( $count ) || null === $count ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An attendee as the screen shows it.
	 *
	 * @param int $attendee_id The attendee.
	 * @return array|null 'id', 'name', 'email', 'status', 'checked_in', 'registration_id', 'registration_status'; null for no such attendee.
	 */
	public static function attendee_data( $attendee_id ) {
		$attendee = InCalendar_Registration_Store::get_attendee( (int) $attendee_id );
		if ( ! $attendee ) {
			return null;
		}
		$registration = InCalendar_Registration_Store::get_registration( (int) $attendee->registration_id );

		return array(
			'id'                  => (int) $attendee->id,
			'name'                => (string) $attendee->name,
			'email'               => (string) $attendee->email,
			'status'              => (string) $attendee->status,
			'checked_in'          => ! empty( $attendee->checked_in_at ),
			'registration_id'     => (int) $attendee->registration_id,
			'registration_status' => $registration ? (string) $registration->status : '',
		);
	}

	/* -------------------------------------------------------------- Helpers */

	/**
	 * What the team reads of an event that sells tickets while the add-on that sells them
	 * is not active.
	 *
	 * @return string
	 */
	public static function frozen_text() {
		return __( 'This event sells tickets, and the add-on that sells them is not active. Registration stays closed, and its registrations cannot be changed, until it is active again.', 'incalendar' );
	}

	/**
	 * Why a change to a seat or a registration is refused, before the store is asked:
	 * incalendar_attendees_refusal's answer; then, with none, a registration with seats of
	 * ticket types confirmed from spam (incalendar_typed), or a frozen one
	 * (InCalendar_Registration_Store::frozen(), incalendar_frozen).
	 *
	 * @param string $change  'cancel', 'spam' or 'not_spam'.
	 * @param object $subject The attendee ('cancel') or the registration.
	 * @return WP_Error|WP_REST_Response|null Null: the change goes on.
	 */
	private static function refusal( $change, $subject ) {
		$attendee     = 'cancel' === $change ? $subject : null;
		$registration = $attendee ? InCalendar_Registration_Store::get_registration( (int) $attendee->registration_id ) : $subject;
		if ( ! $registration ) {
			// The store says so.
			return null;
		}

		/**
		 * Filters whether a change is refused, before the store is asked.
		 *
		 * @param null        $refusal      Null: inCalendar decides.
		 * @param string      $change       'cancel' (a seat), 'spam' or 'not_spam' (a registration).
		 * @param object      $registration The registration.
		 * @param object|null $attendee     The seat, for 'cancel'.
		 */
		$answer = apply_filters( 'incalendar_attendees_refusal', null, $change, $registration, $attendee );
		if ( $answer instanceof WP_REST_Response || is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( 'not_spam' === $change && array() !== InCalendar_Registration_Store::typed_seats( (int) $registration->id, '' ) ) {
			// The store confirms no spam with seats of ticket types: they are paid for through an order.
			return self::error( 'incalendar_typed', __( 'Add this person with Add registration, choosing their tickets.', 'incalendar' ), 409 );
		}
		if ( InCalendar_Registration_Store::frozen( (int) $registration->id ) ) {
			return self::error( 'incalendar_frozen', self::frozen_text(), 409 );
		}

		return null;
	}

	/**
	 * Cancels one seat in the store, with its emails queued in the transaction, and
	 * sends them after the commit.
	 *
	 * @param int  $attendee_id      The seat.
	 * @param bool $email_registrant Whether the registrant is emailed.
	 * @return array What InCalendar_Registration_Store::cancel_attendee() returned.
	 */
	private static function cancel_seat( $attendee_id, $email_registrant ) {
		$result = InCalendar_Registration_Store::cancel_attendee(
			$attendee_id,
			array(
				'user_id'        => get_current_user_id(),
				'in_transaction' => function ( $registration_id ) use ( $attendee_id, $email_registrant ) {
					return false !== InCalendar_Registration_Outbox::queue_cancellation( $registration_id, $attendee_id, $email_registrant );
				},
			)
		);
		if ( '' === $result['error'] ) {
			InCalendar_Registration_Mail::send_registration( $result['registration_id'] );
		}

		return $result;
	}

	/**
	 * Why a request is refused before any row is read: nobody logged in, somebody who edits
	 * nothing (the Attendees screen itself needs edit_posts), or the registration tables not
	 * made yet. Refused here, such a user gets the same answer for a row that exists and for
	 * one that does not, so the answer never tells which IDs are taken.
	 *
	 * @return WP_Error|null
	 */
	private static function refused() {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		if ( ! InCalendar_Install::registrations_ready() ) {
			return self::error( 'incalendar_not_found', __( 'Registrations are not ready yet. Reload the page in a minute.', 'incalendar' ), 404 );
		}

		return null;
	}

	/**
	 * The error of a user who may not manage these attendees: 401 when nobody is
	 * logged in, else 403.
	 *
	 * @return WP_Error
	 */
	private static function forbidden() {
		return self::error( 'incalendar_forbidden', __( 'You cannot manage the attendees of this event.', 'incalendar' ), rest_authorization_required_code() );
	}

	/**
	 * An error with its HTTP status.
	 *
	 * @param string $code    The error's code.
	 * @param string $message What the screen says.
	 * @param int    $status  The HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	/**
	 * A boolean parameter, as JSON or a form sends it.
	 *
	 * @param mixed $value   The parameter; null when it was not sent.
	 * @param bool  $default What a missing parameter means.
	 * @return bool
	 */
	private static function flag( $value, $default ) {
		return null === $value ? (bool) $default : (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Attendee IDs as positive integers, each once, 200 at most.
	 *
	 * @param mixed $value The parameter.
	 * @return int[]
	 */
	private static function ids( $value ) {
		$ids = array_filter( array_map( 'absint', is_array( $value ) ? $value : array() ) );

		return array_slice( array_values( array_unique( $ids ) ), 0, 200 );
	}
}
