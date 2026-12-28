<?php
/**
 * The registration form on an event's page, and what it says instead.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The registration form of an event: where it prints, what it offers, and the
 * messages of its result.
 *
 * The form is the Registration part of the event's layout
 * (incalendar/event-registration), the place InCalendar_Layout gives it by the Event
 * layout settings when the content lacks that part, or what a custom template
 * does: the end of the details box with the theme's own event template, or
 * what it echoes with InCalendar_Registration::form( get_the_ID() ). It prints on
 * the event's own page only, once a request, and never while wp_head or
 * get_the_excerpt runs, where an SEO or social plugin rendering the content
 * would use it up. It offers the event's open dates (or the whole series),
 * marks the full ones and, at or below the threshold of Settings, the seats
 * left; when there is nothing to offer it says why: canceled, postponed,
 * closed or full.
 *
 * A cached page must never offer seats that are gone: the form's script asks
 * the availability route (GET incalendar/v1/events/{id}/availability, never
 * cached) on load and redraws the form from its answer. The submission goes to
 * InCalendar_Registration_Submit; without the script it comes back to the event's
 * page with incalendar_registered or incalendar_register_error, which result_notice() reads.
 *
 * An event that sells tickets (InCalendar_Registration_Meta::sells_tickets()) is the
 * business of the add-on that sells them, through the points of
 * docs/extension-points.md: its state (incalendar_registration_ticket_state), its
 * form (incalendar_registration_form_html), what shows in the form's place
 * (incalendar_registration_form_replace) and above it (incalendar_registration_form_notice).
 * With nobody answering, it is closed, and says registration is not open.
 */
class InCalendar_Registration {

	/**
	 * The handle of the form's script.
	 */
	const SCRIPT = 'incalendar-registration';

	/**
	 * The namespace of inCalendar's REST routes.
	 */
	const REST_NAMESPACE = 'incalendar/v1';

	/**
	 * The events whose form printed in this request.
	 *
	 * @var bool[] By event ID.
	 */
	private static $printed = array();

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Registers the form's script, which form() enqueues where a form prints.
	 */
	public static function register_assets() {
		wp_register_script( self::SCRIPT, INCALENDAR_URL . 'assets/registration.js', array( 'wp-hooks' ), INCALENDAR_VERSION, true );
	}

	/**
	 * Registers the availability route: what an event offers now.
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/events/(?P<id>\d+)/availability',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_availability' ),
				// A public read: an event that takes no registrations answers 404 from the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * What an event offers now, for the form's script: its state, or 404 where the form
	 * shows nothing. Never cached, so a page cache never offers seats that are gone.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function rest_availability( WP_REST_Request $request ) {
		$event_id = absint( $request['id'] );
		if ( self::available( $event_id ) ) {
			$response = new WP_REST_Response( self::state( $event_id ), 200 );
		} else {
			$response = new WP_REST_Response(
				array(
					'code'    => 'incalendar_not_available',
					'message' => self::message( 'unavailable' ),
				),
				404
			);
		}
		foreach ( wp_get_nocache_headers() as $name => $value ) {
			// WordPress lists Last-Modified as false, to be removed rather than sent.
			if ( false !== $value ) {
				$response->header( $name, $value );
			}
		}

		return $response;
	}

	/**
	 * Whether an event's form shows: a published event, its password given if it has one,
	 * that takes registrations (registrations ready, turned on, the part not turned off).
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function available( $event_id ) {
		$post = get_post( (int) $event_id );

		return $post
			&& InCalendar_Post_Types::EVENT === $post->post_type
			&& 'publish' === $post->post_status
			&& ! post_password_required( $post )
			&& InCalendar_Registration_Meta::takes_registrations( (int) $post->ID );
	}

	/**
	 * The dates an event offers now: for registrations per date, its upcoming dates whose
	 * start less the closing hours is still ahead; for a series, the series, while its
	 * first date's start less the closing hours is ahead.
	 *
	 * @param int $event_id The event.
	 * @return array[] Each 'key' (the date's start, site time; '' for the series), 'label',
	 *                 'left' (seats left: neither taken nor held while someone pays; null
	 *                 without a limit), 'full' (bool) and 'note' ("N seats left" at or below
	 *                 the threshold, "Full", or '').
	 */
	public static function open_dates( $event_id ) {
		$event_id  = (int) $event_id;
		$close     = InCalendar_Registration_Meta::close_hours( $event_id ) * HOUR_IN_SECONDS;
		$now       = InCalendar_Registration_Dates::now();
		$capacity  = InCalendar_Registration_Meta::capacity( $event_id );
		$threshold = (int) incalendar_get_setting( 'registration_seats_left' );
		$taken     = array();
		if ( null !== $capacity ) {
			foreach ( InCalendar_Registration_Store::capacity_rows( $event_id ) as $row ) {
				$taken[ (string) $row->occurrence_key ] = (int) $row->taken + (int) $row->held;
			}
		}
		$open = array();

		if ( 'series' === InCalendar_Registration_Meta::scope( $event_id ) ) {
			$dates = InCalendar_Registration_Dates::dates( $event_id );
			$first = $dates ? InCalendar_Registration_Dates::to_utc( (string) $dates[0]->start_dt ) : 0;
			if ( $first && $first - $close > $now ) {
				$open[] = self::entry( '', InCalendar_Registration_Meta::date_label( $event_id, '' ), self::left_of( $capacity, $taken, '' ), $threshold );
			}

			return $open;
		}
		foreach ( InCalendar_Registration_Dates::upcoming( $event_id ) as $date ) {
			$key = (string) $date->start_dt;
			if ( InCalendar_Registration_Dates::to_utc( $key ) - $close <= $now ) {
				continue;
			}
			$open[] = self::entry( $key, InCalendar_Registration_Meta::date_label( $event_id, $key, (bool) $date->all_day ), self::left_of( $capacity, $taken, $key ), $threshold );
		}

		return $open;
	}

	/**
	 * The seats a date (or the series) has left: neither taken nor held while someone pays.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start, site time; '' for the series.
	 * @return int|null Null without a limit; never below 0.
	 */
	public static function seats_left( $event_id, $key ) {
		$capacity = InCalendar_Registration_Meta::capacity( $event_id );
		if ( null === $capacity ) {
			return null;
		}
		$row = InCalendar_Registration_Store::capacity_row( $event_id, (string) $key );

		return max( 0, (int) $capacity - ( $row ? (int) $row->taken + (int) $row->held : 0 ) );
	}

	/**
	 * What an event's form shows: the dates it offers, or why it offers none.
	 *
	 * An event that sells tickets (InCalendar_Registration_Meta::sells_tickets()) takes the state the
	 * filter incalendar_registration_ticket_state answers: an array whose 'types' is an array of what
	 * its ticket form offers (empty when nothing is on offer, the state then saying why), whose
	 * 'status' and 'message' are strings and whose 'dates' is an array, with whatever else that
	 * form needs. Any other answer, or none, leaves it closed, with the message
	 * 'tickets_off'. Whatever the state, nobody printing its form leaves the form closed.
	 *
	 * @param int $event_id The event.
	 * @return array 'status' ('open', 'full', 'closed', 'canceled' or 'postponed', or the ticket
	 *               state's own), 'message' ('' when open), 'series' (bool), 'dates'
	 *               (open_dates()), 'max' (the most seats one registration may take), 'threshold'
	 *               (of "N seats left") and 'online' (bool); and the ticket state's keys.
	 */
	public static function state( $event_id ) {
		$sells = null;

		return self::state_of( $event_id, $sells );
	}

	/**
	 * state(), and whether the event sells tickets, as it was read for it.
	 *
	 * @param int       $event_id The event.
	 * @param bool|null $sells    Set to whether the event sells tickets; left null when the state
	 *                            was known before it was asked (canceled, postponed, no date open).
	 * @return array
	 */
	private static function state_of( $event_id, &$sells ) {
		$event_id = (int) $event_id;
		$series   = 'series' === InCalendar_Registration_Meta::scope( $event_id );
		$state    = array(
			'status'    => 'open',
			'message'   => '',
			'series'    => $series,
			'dates'     => array(),
			'max'       => InCalendar_Registration_Meta::max_seats( $event_id ),
			'threshold' => (int) incalendar_get_setting( 'registration_seats_left' ),
			'online'    => InCalendar_Registration_Meta::is_online( $event_id ),
		);
		$status   = InCalendar_Event_Flags::status( $event_id );
		if ( 'scheduled' !== $status ) {
			$state['status']  = $status;
			$state['message'] = self::message( $status );

			return $state;
		}
		$state['dates'] = self::open_dates( $event_id );
		if ( ! $state['dates'] ) {
			$state['status']  = 'closed';
			$state['message'] = self::message( 'closed' );

			return $state;
		}
		$sells = InCalendar_Registration_Meta::sells_tickets( $event_id );
		if ( $sells ) {
			/**
			 * Filters the state of an event that sells tickets: what its ticket form offers. Only
			 * an array whose 'types' is an array (an empty one too: nothing on offer, sold out or
			 * being paid for, with its own status and message), whose 'status' and 'message' are
			 * strings and whose 'dates' is an array is taken.
			 *
			 * @param null  $state    Null.
			 * @param int   $event_id The event.
			 * @param array $open     The state so far: open, with its dates.
			 */
			$ticket = apply_filters( 'incalendar_registration_ticket_state', null, $event_id, $state );
			if ( is_array( $ticket )
				&& isset( $ticket['types'], $ticket['status'], $ticket['message'], $ticket['dates'] )
				&& is_array( $ticket['types'] )
				&& is_string( $ticket['status'] )
				&& is_string( $ticket['message'] )
				&& is_array( $ticket['dates'] )
			) {
				return $ticket;
			}
			// Nobody sells its tickets: closed, and never a plain registration.
			$state['status']  = 'closed';
			$state['message'] = self::message( 'tickets_off' );
			$state['dates']   = array();

			return $state;
		}
		foreach ( $state['dates'] as $date ) {
			if ( ! $date['full'] ) {
				return $state;
			}
		}
		// Nothing left: "This date is full" of an event that offers one date, else "Registration is full".
		$state['status']  = 'full';
		$state['message'] = self::message( ! $series && 1 === count( $state['dates'] ) ? 'date_full' : 'full' );

		return $state;
	}

	/**
	 * Whether a date of an event takes a registration now.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start, site time; '' for the series.
	 * @return string '' when it does; 'date' (not a date of the event, a date for a series,
	 *                or the series for an event registered per date), 'closed', 'date_full'
	 *                or 'full' (the series).
	 */
	public static function is_open( $event_id, $key ) {
		$event_id = (int) $event_id;
		$key      = is_string( $key ) ? $key : '';
		$series   = 'series' === InCalendar_Registration_Meta::scope( $event_id );
		if ( $series ? '' !== $key : ( '' === $key || ! InCalendar_Registration_Dates::is_key( $key ) ) ) {
			return 'date';
		}
		if ( $series ) {
			$dates = InCalendar_Registration_Dates::dates( $event_id );
			$start = $dates ? InCalendar_Registration_Dates::to_utc( (string) $dates[0]->start_dt ) : 0;
		} else {
			$date  = InCalendar_Registration_Dates::occurrence( $event_id, $key );
			$start = $date ? InCalendar_Registration_Dates::to_utc( (string) $date->start_dt ) : -1;
			if ( -1 === $start ) {
				return 'date';
			}
		}
		if ( ! $start || $start - InCalendar_Registration_Meta::close_hours( $event_id ) * HOUR_IN_SECONDS <= InCalendar_Registration_Dates::now() ) {
			return 'closed';
		}
		if ( 0 === self::seats_left( $event_id, $key ) ) {
			return $series ? 'full' : 'date_full';
		}

		return '';
	}

	/**
	 * The messages of the form and of a submission, by code: the free ones, 'tickets_off' (an event
	 * that sells tickets while nobody sells them), and those the filter incalendar_registration_messages
	 * adds.
	 *
	 * @return array Code ⇒ text; 'few' and 'seats' hold a %d (message() fills it in).
	 */
	public static function messages() {
		$messages = array(
			'unavailable'    => __( 'Registration is not available for this event.', 'incalendar' ),
			'canceled'       => __( 'This event is canceled.', 'incalendar' ),
			'postponed'      => __( 'This event is postponed.', 'incalendar' ),
			'closed'         => __( 'Registration is closed.', 'incalendar' ),
			'full'           => __( 'Registration is full.', 'incalendar' ),
			'date_full'      => __( 'This date is full.', 'incalendar' ),
			'date'           => __( 'Choose one of the dates offered.', 'incalendar' ),
			/* translators: %d: number of seats left. */
			'few'            => __( 'Only %d seats are left.', 'incalendar' ),
			/* translators: %d: the most seats one registration may take. */
			'seats'          => __( 'Choose between 1 and %d seats.', 'incalendar' ),
			'name'           => __( 'Enter your name, up to 100 characters.', 'incalendar' ),
			'email'          => __( 'Enter a valid email address.', 'incalendar' ),
			'attendee'       => __( 'Enter a name, up to 100 characters, for each seat.', 'incalendar' ),
			'attendee_email' => __( 'Check the email of each seat: it is optional, and must be valid when given.', 'incalendar' ),
			/* translators: %d: the most addresses one registration emails. */
			'addresses'      => __( 'One registration emails at most %d addresses, yours included: leave the email of some seats empty.', 'incalendar' ),
			'rate_limited'   => __( 'Too many registrations from your network. Try again in a few minutes.', 'incalendar' ),
			'failed'         => __( 'Your registration could not be saved. Please try again.', 'incalendar' ),
			'held'           => __( 'Your registration is waiting for review.', 'incalendar' ),
			'registered'     => __( 'You\'re registered.', 'incalendar' ),
			'tickets_off'    => __( 'Registration for this event is not open right now.', 'incalendar' ),
		);

		/**
		 * Filters the messages of the form and of a submission.
		 *
		 * @param array $messages Text by code.
		 */
		$filtered = apply_filters( 'incalendar_registration_messages', $messages );

		return is_array( $filtered ) ? $filtered : $messages;
	}

	/**
	 * One message, its count filled in.
	 *
	 * @param string $code  A key of messages().
	 * @param int    $count The seats left ('few') or the most seats ('seats').
	 * @return string '' for an unknown code.
	 */
	public static function message( $code, $count = 0 ) {
		$count = (int) $count;
		if ( 'few' === $code ) {
			/* translators: %d: number of seats left. */
			return sprintf( _n( 'Only %d seat is left.', 'Only %d seats are left.', $count, 'incalendar' ), $count );
		}
		if ( 'seats' === $code ) {
			/* translators: %d: the most seats one registration may take. */
			return sprintf( _n( 'Choose %d seat.', 'Choose between 1 and %d seats.', $count, 'incalendar' ), $count );
		}
		if ( 'addresses' === $code ) {
			/* translators: %d: the most addresses one registration emails. */
			return sprintf( _n( 'One registration emails at most %d address, yours included: leave the email of some seats empty.', 'One registration emails at most %d addresses, yours included: leave the email of some seats empty.', $count, 'incalendar' ), $count );
		}
		$messages = self::messages();

		return isset( $messages[ $code ] ) ? $messages[ $code ] : '';
	}

	/**
	 * The signature of a registration's ID in the address the form without the script
	 * comes back to, so nobody can read another registration by changing the number.
	 *
	 * @param int $registration_id The registration, or 0 after the trap.
	 * @return string
	 */
	public static function signature( $registration_id ) {
		return wp_hash( (string) (int) $registration_id );
	}

	/**
	 * The registration a signed value names.
	 *
	 * @param mixed $value "{id}.{signature}".
	 * @return int The ID; 0 for the signed 0 of the trap; -1 for anything else.
	 */
	public static function verify( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{1,20})\.([a-f0-9]{32,128})$/', $value, $match ) ) {
			return -1;
		}

		return hash_equals( self::signature( (int) $match[1] ), $match[2] ) ? (int) $match[1] : -1;
	}

	/**
	 * An email as the page may show it: "j•••@example.com".
	 *
	 * @param string $email The email.
	 * @return string '' when it is not an email.
	 */
	public static function mask_email( $email ) {
		$email = trim( (string) $email );
		if ( ! is_email( $email ) ) {
			return '';
		}

		return substr( $email, 0, 1 ) . '•••' . substr( $email, (int) strrpos( $email, '@' ) );
	}

	/**
	 * What a confirmed registration's person is told: the seats, the date or the series,
	 * and where the confirmation went.
	 *
	 * @param object $registration The registration.
	 * @return string
	 */
	public static function registered_text( $registration ) {
		$event_id = (int) $registration->event_id;
		$seats    = (int) $registration->seats;
		/* translators: %d: number of seats. */
		$seats_text = sprintf( _n( '%d seat', '%d seats', $seats, 'incalendar' ), $seats );
		$email      = self::mask_email( $registration->email );
		$key        = (string) $registration->occurrence_key;
		if ( '' === $key ) {
			$dates = count( InCalendar_Registration_Dates::dates( $event_id ) );
			return sprintf(
				/* translators: 1: number of seats, as "3 seats", 2: number of dates, 3: the first and last dates, 4: the email, masked. */
				_n( 'You\'re registered: %1$s for all %2$d date, %3$s. We sent a confirmation to %4$s.', 'You\'re registered: %1$s for all %2$d dates, %3$s. We sent a confirmation to %4$s.', $dates, 'incalendar' ),
				$seats_text,
				$dates,
				InCalendar_Registration_Dates::series_range( $event_id ),
				$email
			);
		}
		$date = InCalendar_Registration_Dates::occurrence( $event_id, $key );

		return sprintf(
			/* translators: 1: number of seats, as "3 seats", 2: the date, 3: the email, masked. */
			__( 'You\'re registered: %1$s for %2$s. We sent a confirmation to %3$s.', 'incalendar' ),
			$seats_text,
			InCalendar_Registration_Meta::date_label( $event_id, $key, $date ? (bool) $date->all_day : false ),
			$email
		);
	}

	/**
	 * The result of a registration sent without the script, read from the address it
	 * came back to: incalendar_registered (a signed registration of this event, or the signed 0
	 * of the trap) or incalendar_register_error (a code of messages()).
	 *
	 * @param int $event_id The event whose page this is.
	 * @return string The notice, HTML; '' when there is none.
	 */
	public static function result_notice( $event_id ) {
		$event_id = (int) $event_id;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only messages; a registration's ID is signed.
		$registered = isset( $_GET['incalendar_registered'] ) && is_string( $_GET['incalendar_registered'] ) ? sanitize_text_field( wp_unslash( $_GET['incalendar_registered'] ) ) : '';
		$error      = isset( $_GET['incalendar_register_error'] ) && is_string( $_GET['incalendar_register_error'] ) ? sanitize_key( wp_unslash( $_GET['incalendar_register_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $registered ) {
			$id = self::verify( $registered );
			if ( 0 === $id ) {
				return self::notice_html( self::message( 'registered' ), false );
			}
			$registration = $id > 0 ? InCalendar_Registration_Store::get_registration( $id ) : null;
			if ( ! $registration || $event_id !== (int) $registration->event_id ) {
				return '';
			}
			if ( 'confirmed' === $registration->status ) {
				return self::notice_html( self::registered_text( $registration ), false );
			}

			return 'spam' === $registration->status ? self::notice_html( self::message( 'held' ), false ) : '';
		}

		if ( '' === $error || in_array( $error, array( 'registered', 'held' ), true ) || ! array_key_exists( $error, self::messages() ) ) {
			return '';
		}
		$count = 0;
		if ( 'seats' === $error ) {
			$count = InCalendar_Registration_Meta::max_seats( $event_id );
		} elseif ( 'addresses' === $error ) {
			$count = InCalendar_Spam::RECIPIENT_LIMIT;
		} elseif ( 'few' === $error ) {
			foreach ( self::open_dates( $event_id ) as $date ) {
				$count = null === $date['left'] ? $count : max( $count, (int) $date['left'] );
			}
			$error = $count > 0 ? 'few' : 'full';
		}

		return self::notice_html( self::message( $error, $count ), true );
	}

	/**
	 * The registration form of an event, or what it says instead: printed on the event's
	 * own page only, once a request, never inside get_the_excerpt or wp_head (where a
	 * plugin rendering the content for a description would use it up), nor where "Your
	 * registration" replaces the content. Enqueues the form's script.
	 *
	 * What the filter incalendar_registration_form_replace answers takes the form's place, and what
	 * incalendar_registration_form_notice answers shows above it in place of result_notice(). The
	 * form is what incalendar_registration_form_html answers, else the template registration-form;
	 * never for an event that sells tickets, which says registration is not open instead.
	 *
	 * @param int $event_id The event.
	 * @return string The form's HTML; '' where it does not print.
	 */
	public static function form( $event_id ) {
		$event_id = (int) $event_id;
		if (
			isset( self::$printed[ $event_id ] )
			|| ! is_singular( InCalendar_Post_Types::EVENT )
			|| (int) get_queried_object_id() !== $event_id
			|| doing_filter( 'get_the_excerpt' )
			|| doing_action( 'wp_head' )
			|| isset( $_GET[ InCalendar_Registration_Store::LINK_PARAM ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only whether "Your registration" is asked for.
			|| ! self::available( $event_id )
		) {
			return '';
		}
		self::$printed[ $event_id ] = true;

		/**
		 * Filters what shows in place of the registration form, such as the result of a payment.
		 *
		 * @param string $html     '': the form prints.
		 * @param int    $event_id The event.
		 */
		$replace = apply_filters( 'incalendar_registration_form_replace', '', $event_id );
		if ( is_string( $replace ) && '' !== $replace ) {
			return $replace;
		}

		/**
		 * Filters HTML printed in the registration form before its button: a challenge,
		 * such as Turnstile or hCaptcha, whose answer the incalendar_registration_is_spam filter
		 * checks. Printed as given.
		 *
		 * @param string $html     ''.
		 * @param int    $event_id The event.
		 */
		$challenge = (string) apply_filters( 'incalendar_registration_form_fields', '', $event_id );

		$sells = null;
		$state = self::state_of( $event_id, $sells );
		/**
		 * Filters the notice the form shows above itself, HTML.
		 *
		 * @param string $html     '': the result of a registration sent without the script (result_notice()).
		 * @param int    $event_id The event.
		 */
		$notice = apply_filters( 'incalendar_registration_form_notice', '', $event_id );
		$notice = is_string( $notice ) && '' !== $notice ? $notice : self::result_notice( $event_id );
		// A closed form's status line already says what the error would repeat, as "This date is full.".
		if ( 'open' !== $state['status'] && '' !== $notice && trim( wp_strip_all_tags( $notice ) ) === $state['message'] ) {
			$notice = '';
		}
		$args = array(
			'event_id'         => $event_id,
			'state'            => $state,
			'notice'           => $notice,
			'max_rows'         => InCalendar_Registration_Meta::max_seats( $event_id ),
			'trap'             => InCalendar_Spam::TRAP_FIELD,
			'challenge'        => $challenge,
			'privacy_url'      => (string) get_privacy_policy_url(),
			'availability_url' => rest_url( self::REST_NAMESPACE . '/events/' . $event_id . '/availability' ),
			'submit_url'       => rest_url( self::REST_NAMESPACE . '/events/' . $event_id . '/registrations' ),
			'action_url'       => admin_url( 'admin-post.php' ),
		);

		/**
		 * Filters the registration form, such as the ticket form of an event that sells tickets.
		 *
		 * @param string $html  '': the template registration-form.
		 * @param array  $args  What the template is given.
		 * @param array  $state state() of the event.
		 */
		$html = apply_filters( 'incalendar_registration_form_html', '', $args, $state );
		if ( ! is_string( $html ) || '' === $html ) {
			if ( null === $sells ) {
				$sells = InCalendar_Registration_Meta::sells_tickets( $event_id );
			}
			if ( $sells ) {
				// Never the plain form for an event that sells tickets: a seat of it is never free.
				return self::closed_html( $event_id, '' !== $state['message'] ? $state['message'] : self::message( 'tickets_off' ), $notice );
			}
			$html = InCalendar_Templates::render( 'registration-form', $args );
		}
		wp_enqueue_script( self::SCRIPT, INCALENDAR_URL . 'assets/registration.js', array( 'wp-hooks' ), INCALENDAR_VERSION, true );

		return $html;
	}

	/**
	 * What an event that sells tickets says when no form of its tickets prints: the section's
	 * title and why registration is not open, with no form to post and nothing for the script.
	 *
	 * @param int    $event_id The event.
	 * @param string $message  Why, plain text.
	 * @param string $notice   A result to show above it, HTML, or ''.
	 * @return string
	 */
	private static function closed_html( $event_id, $message, $notice ) {
		$id = 'incalendar-registration-' . (int) $event_id;

		return '<section class="incalendar-wrap incalendar-registration" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '">'
			. '<h2 class="incalendar-registration__title" id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Register', 'incalendar' ) . '</h2>'
			. ( '' !== $notice ? '<div class="incalendar-registration__live" aria-live="polite">' . wp_kses_post( $notice ) . '</div>' : '' )
			. '<p class="incalendar-registration__status">' . esc_html( $message ) . '</p>'
			. '</section>';
	}

	/**
	 * One date as the form offers it.
	 *
	 * @param string   $key       The date's start, site time; '' for the series.
	 * @param string   $label     The date as the form shows it.
	 * @param int|null $left      Seats left; null without a limit.
	 * @param int      $threshold "N seats left" at or below it; 0 never.
	 * @return array 'key', 'label', 'left', 'full' and 'note'.
	 */
	private static function entry( $key, $label, $left, $threshold ) {
		$note = '';
		if ( 0 === $left ) {
			$note = __( 'Full', 'incalendar' );
		} elseif ( null !== $left && $threshold > 0 && $left <= $threshold ) {
			/* translators: %d: number of seats left. */
			$note = sprintf( _n( '%d seat left', '%d seats left', $left, 'incalendar' ), $left );
		}

		return array(
			'key'   => $key,
			'label' => $label,
			'left'  => $left,
			'full'  => 0 === $left,
			'note'  => $note,
		);
	}

	/**
	 * The seats a date has left, from the event's capacity rows.
	 *
	 * @param int|null $capacity The event's capacity; null without a limit.
	 * @param int[]    $taken    Seats taken and held by date key, their sum.
	 * @param string   $key      The date's start; '' for the series.
	 * @return int|null
	 */
	private static function left_of( $capacity, array $taken, $key ) {
		if ( null === $capacity ) {
			return null;
		}

		return max( 0, (int) $capacity - ( isset( $taken[ $key ] ) ? $taken[ $key ] : 0 ) );
	}

	/**
	 * A result as the form shows it.
	 *
	 * @param string $text  The message, plain text.
	 * @param bool   $error Whether it is an error.
	 * @return string
	 */
	private static function notice_html( $text, $error ) {
		return '<p class="incalendar-registration__message incalendar-registration__message--' . ( $error ? 'error' : 'success' ) . '" role="' . ( $error ? 'alert' : 'status' ) . '">' . esc_html( $text ) . '</p>';
	}
}
