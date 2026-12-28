<?php
/**
 * The submission of a registration: one handler for the REST route and for the form without its script.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes a registration from the form: through POST incalendar/v1/events/{id}/registrations
 * with the form's script, or through admin-post.php (action incalendar_register) without it,
 * both by handle(), which checks in this order, each failure answering at once:
 *
 * 1. the event is published, 2. its password was given if it has one, 3. it is
 * neither canceled nor postponed, 4. it takes registrations, 5. the date is open,
 * 6. the seats (the named rows, never the number posted) are between 1 and the
 * event's maximum and no more than are left, 7. the names and emails are valid,
 * and no more addresses than a network may email (InCalendar_Spam::RECIPIENT_LIMIT),
 * 8. the network is under the limit, of registrations and of the addresses they
 * email (InCalendar_Spam::over_limit()), 9. the trap is empty (else the bot is told
 * it registered and nothing is stored), 10. spam is held for review, 11. the seats,
 * the registration, its attendees and its emails' outbox rows are written in one
 * transaction, 12. after it commits, the emails go.
 *
 * An event that sells tickets (InCalendar_Registration_Meta::sells_tickets()) takes its
 * step 11 from the add-on that sells them, through the filter incalendar_registration_place:
 * its answer is the route's, and an HTTPS page it names ('redirect') is where the
 * visitor goes (a URL in the JSON with the script, a 303 redirect without it). With
 * nobody answering, the submission is refused ('tickets_off') and nothing is written.
 *
 * No nonce is asked, on purpose: page caches serve the form for hours, and a
 * visitor without a session has nothing a forged request could act on. The
 * trap, the limit and the spam provider stop abuse.
 */
class InCalendar_Registration_Submit {

	/**
	 * The admin-post.php action of the form without its script.
	 */
	const ACTION = 'incalendar_register';

	/**
	 * The most characters of a name.
	 */
	const NAME_LENGTH = 100;

	/**
	 * The most characters of an email.
	 */
	const EMAIL_LENGTH = 254;

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'admin_post' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'admin_post' ) );
	}

	/**
	 * Registers the registrations route.
	 */
	public static function register_routes() {
		register_rest_route(
			InCalendar_Registration::REST_NAMESPACE,
			'/events/(?P<id>\d+)/registrations',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_register' ),
				// Anyone may register: the checks are handle()'s, in order, and no nonce is asked,
				// as a cached page serves the form for hours.
				'permission_callback' => '__return_true',
				'args'                => self::route_args(),
			)
		);
	}

	/**
	 * The arguments of the registrations route: the free form's, and what the filter
	 * incalendar_registration_route_args adds, such as the tickets of an event that sells them.
	 *
	 * @return array
	 */
	private static function route_args() {
		$args = array(
			'id'                      => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
			'date'                    => array(
				'type'    => 'string',
				'default' => '',
			),
			'name'                    => array(
				'type'    => 'string',
				'default' => '',
			),
			'email'                   => array(
				'type'    => 'string',
				'default' => '',
			),
			'attendees'               => array(
				'type'    => 'array',
				'default' => array(),
			),
			InCalendar_Spam::TRAP_FIELD => array(
				'type'    => 'string',
				'default' => '',
			),
		);

		/**
		 * Filters the arguments of the registrations route.
		 *
		 * @param array $args The free route's arguments, by name.
		 */
		$filtered = apply_filters( 'incalendar_registration_route_args', $args );

		return is_array( $filtered ) ? $filtered : $args;
	}

	/**
	 * What the form without its script posted that the route declares (route_args(), the
	 * fields an add-on adds through incalendar_registration_route_args included), other than
	 * the event's id: each field is read from $_POST by its own name, unslashed once and
	 * sanitized as it is read (sanitize_text_field(), at any depth); the trap is read as a mark,
	 * filled or not. Nothing else of $_POST is read, and handle() cleans the names of nested
	 * fields too (clean_params()).
	 *
	 * @return array The declared fields posted, by name, in the route's order.
	 */
	public static function posted_fields() {
		$fields = array();
		foreach ( array_keys( self::route_args() ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the public form has no nonce, on purpose (see the class); handle() checks what was posted.
			if ( 'id' === $name || ! isset( $_POST[ $name ] ) ) {
				continue;
			}
			if ( InCalendar_Spam::TRAP_FIELD === $name ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- no nonce, as above; the trap's words are never kept, only whether it was filled.
				$fields[ $name ] = InCalendar_Spam::trapped( array( $name => wp_unslash( $_POST[ $name ] ) ) ) ? '1' : '';
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- no nonce, as above.
			$fields[ $name ] = map_deep( wp_unslash( $_POST[ $name ] ), 'sanitize_text_field' );
		}

		return $fields;
	}

	/**
	 * What was posted, cleaned before anything reads it: text through sanitize_text_field() at
	 * any depth, the names of nested fields too; a number, a boolean and null as they came;
	 * anything else, nothing. The trap is kept as a mark, '1' when it was filled and '' when
	 * not, never as its words: the mark is all the checks need (InCalendar_Spam::trapped()).
	 * handle() runs it over every submission, so the spam check and an add-on that places a
	 * registration are never handed a value as it came.
	 *
	 * @param array $params What was posted, unslashed.
	 * @return array The same fields, cleaned.
	 */
	public static function clean_params( array $params ) {
		$trapped = InCalendar_Spam::trapped( $params );
		$clean   = array();
		foreach ( $params as $name => $value ) {
			$clean[ is_int( $name ) ? $name : sanitize_text_field( (string) $name ) ] = self::clean_value( $value );
		}
		if ( array_key_exists( InCalendar_Spam::TRAP_FIELD, $params ) ) {
			$clean[ InCalendar_Spam::TRAP_FIELD ] = $trapped ? '1' : '';
		}

		return $clean;
	}

	/**
	 * A posted value, cleaned: see clean_params().
	 *
	 * @param mixed $value The value, unslashed.
	 * @return mixed
	 */
	private static function clean_value( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $name => $item ) {
				$clean[ is_int( $name ) ? $name : sanitize_text_field( (string) $name ) ] = self::clean_value( $item );
			}

			return $clean;
		}
		if ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		}

		return ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) ? $value : '';
	}

	/**
	 * The registrations route: handle()'s answer as JSON, with its HTTP status.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function rest_register( WP_REST_Request $request ) {
		$result = self::handle( absint( $request['id'] ), (array) $request->get_params(), self::env() );

		return new WP_REST_Response( $result, $result['status'] );
	}

	/**
	 * The form without its script: handles what it posted, then sends the visitor back to
	 * the event, with the result in the address (never an email), or to the HTTPS page an
	 * answer names (the processor's page to pay), with a 303 so the browser asks for it with GET.
	 */
	public static function admin_post() {
		$params = self::posted_fields();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the public form has no nonce, on purpose (see the class); handle() checks what was posted.
		$event_id = isset( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
		$result = self::handle( $event_id, $params, self::env() );
		$url    = self::redirect_url( $event_id, $result );

		if ( isset( $result['redirect'] ) && '' !== (string) $result['redirect'] && $url === $result['redirect'] ) {
			// The processor's page is on its own host: that host is allowed for this one redirect, and
			// for nothing after it. redirect_url() gave the page only as an HTTPS address the answer named.
			$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
			$allow = static function ( $hosts ) use ( $host ) {
				$hosts   = (array) $hosts;
				$hosts[] = $host;

				return $hosts;
			};
			add_filter( 'allowed_redirect_hosts', $allow );
			try {
				wp_safe_redirect( $url, 303 );
			} finally {
				remove_filter( 'allowed_redirect_hosts', $allow );
			}
			exit;
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The visitor, as the spam checks and the registration's row read them.
	 *
	 * @return array 'ip' (InCalendar_Spam::client_ip()), 'user_agent' (sanitized, 255 characters
	 *               at most, as its column holds) and 'referrer'.
	 */
	public static function env() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- isset() checked inline.
		$agent    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotValidated

		return array(
			'ip'         => InCalendar_Spam::client_ip(),
			'user_agent' => (string) mb_substr( $agent, 0, 255 ),
			'referrer'   => (string) $referrer,
		);
	}

	/**
	 * A name as it is stored: sanitize_text_field() of a scalar, measured in characters,
	 * refused rather than cut when it is too long.
	 *
	 * @param mixed $value  What was posted.
	 * @param int   $length The most characters.
	 * @return string|null '' for nothing; null for what is not text or is too long.
	 */
	public static function clean_text( $value, $length ) {
		if ( ! is_scalar( $value ) && null !== $value ) {
			return null;
		}
		$text = sanitize_text_field( (string) $value );

		return mb_strlen( $text, 'UTF-8' ) > (int) $length ? null : $text;
	}

	/**
	 * An email as it is stored: one address that is_email() accepts, 254 characters at most.
	 *
	 * @param mixed $value    What was posted.
	 * @param bool  $required Whether an empty one is refused.
	 * @return string|null The address; '' for none when not required; null when refused.
	 */
	public static function clean_email( $value, $required ) {
		if ( ! is_scalar( $value ) && null !== $value ) {
			return null;
		}
		$email = trim( (string) $value );
		if ( '' === $email ) {
			return $required ? null : '';
		}

		return strlen( $email ) <= self::EMAIL_LENGTH && is_email( $email ) ? $email : null;
	}

	/**
	 * The seats of a submission: its named rows, each a name and an optional email. A row
	 * with neither is dropped, which is how the form without its script takes "the named
	 * ones count".
	 *
	 * @param mixed $rows What was posted as attendees.
	 * @return array|string The seats, each array( 'name', 'email' ); or the error's code:
	 *                      'attendee' (a row with an email and no name, or a name that is
	 *                      not text or too long) or 'attendee_email'.
	 */
	public static function attendees_from( $rows ) {
		$attendees = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$raw_name  = isset( $row['name'] ) ? $row['name'] : '';
			$raw_email = isset( $row['email'] ) ? $row['email'] : '';
			$name      = self::clean_text( $raw_name, self::NAME_LENGTH );
			if ( null === $name ) {
				return 'attendee';
			}
			if ( '' === $name ) {
				if ( ! is_scalar( $raw_email ) || '' !== trim( (string) $raw_email ) ) {
					return 'attendee';
				}
				continue;
			}
			$email = self::clean_email( $raw_email, false );
			if ( null === $email ) {
				return 'attendee_email';
			}
			$attendees[] = array(
				'name'  => $name,
				'email' => $email,
			);
		}

		return $attendees;
	}

	/**
	 * How many addresses a registration emails: the registrant's and each seat's own, once
	 * each whatever their case, as InCalendar_Registration_Outbox::people() writes to them.
	 *
	 * @param string  $email     The registrant's email.
	 * @param array[] $attendees The seats, as attendees_from() returns them.
	 * @return int
	 */
	public static function addresses( $email, array $attendees ) {
		$addresses = array( strtolower( (string) $email ) => true );
		foreach ( $attendees as $attendee ) {
			if ( isset( $attendee['email'] ) && '' !== (string) $attendee['email'] ) {
				$addresses[ strtolower( (string) $attendee['email'] ) ] = true;
			}
		}

		return count( $addresses );
	}

	/**
	 * Handles a submission, checking it in the spec's order, each failure answering at once.
	 *
	 * @param int   $event_id The event.
	 * @param array $params   What was posted: 'date', 'name', 'email', 'attendees' (rows of
	 *                        'name' and 'email'), the trap, and anything a challenge or the
	 *                        ticket form adds.
	 * @param array $env      The visitor (env()).
	 * @return array 'code', 'status' (HTTP), 'message', 'registration_id' (0 on an error and
	 *               after the trap) and 'data' ('seats', 'date', 'email' masked; array() on
	 *               an error); and 'redirect', the page an answer of incalendar_registration_place
	 *               names, when it names one.
	 */
	public static function handle( $event_id, array $params, array $env ) {
		$event_id = (int) $event_id;
		// Cleaned once, before any check reads it and before a filter is handed it.
		$params = self::clean_params( $params );
		$env      = array_merge(
			array(
				'ip'         => '',
				'user_agent' => '',
				'referrer'   => '',
			),
			$env
		);

		// 1-2. A published event, its password given if it has one.
		$post = $event_id ? get_post( $event_id ) : null;
		if ( ! $post || InCalendar_Post_Types::EVENT !== $post->post_type || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return self::result( 'unavailable' );
		}
		// 3. Neither canceled nor postponed.
		$status = InCalendar_Event_Flags::status( $event_id );
		if ( 'scheduled' !== $status ) {
			return self::result( $status );
		}
		// 4. It takes registrations.
		if ( ! InCalendar_Registration_Meta::takes_registrations( $event_id ) ) {
			return self::result( 'unavailable' );
		}
		// 5. The date is open: a series takes the whole series, whatever date was posted.
		$series = 'series' === InCalendar_Registration_Meta::scope( $event_id );
		$key    = ( ! $series && isset( $params['date'] ) && is_string( $params['date'] ) ) ? trim( $params['date'] ) : '';
		$open   = InCalendar_Registration::is_open( $event_id, $key );
		if ( '' !== $open ) {
			return self::result( $open );
		}
		// 6. The seats: the rows with a name, never the number posted.
		$rows  = isset( $params['attendees'] ) && is_array( $params['attendees'] ) ? $params['attendees'] : array();
		$seats = 0;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['name'] ) && is_scalar( $row['name'] ) && '' !== trim( (string) $row['name'] ) ) {
				++$seats;
			}
		}
		$max = InCalendar_Registration_Meta::max_seats( $event_id );
		if ( $seats < 1 || $seats > $max ) {
			return self::result( 'seats', $max );
		}
		$left = InCalendar_Registration::seats_left( $event_id, $key );
		if ( null !== $left && $seats > $left ) {
			if ( 0 === $left ) {
				return self::result( $series ? 'full' : 'date_full' );
			}
			return self::result( 'few', $left );
		}
		// 7. The names and emails.
		$name = self::clean_text( isset( $params['name'] ) ? $params['name'] : '', self::NAME_LENGTH );
		if ( null === $name || '' === $name ) {
			return self::result( 'name' );
		}
		$email = self::clean_email( isset( $params['email'] ) ? $params['email'] : '', true );
		if ( null === $email ) {
			return self::result( 'email' );
		}
		$attendees = self::attendees_from( $rows );
		if ( ! is_array( $attendees ) ) {
			return self::result( $attendees );
		}
		if ( ! $attendees ) {
			return self::result( 'seats', $max );
		}
		// A registration that emails more addresses than a network may in the window never passes:
		// it is told how to fit, not to try again later.
		$addresses = self::addresses( $email, $attendees );
		if ( $addresses > InCalendar_Spam::RECIPIENT_LIMIT ) {
			return self::result( 'addresses', InCalendar_Spam::RECIPIENT_LIMIT );
		}
		// 8. The limit per network: of registrations, and of the addresses they email.
		if ( InCalendar_Spam::over_limit( (string) $env['ip'], $addresses ) ) {
			return self::result( 'rate_limited' );
		}

		$data = array(
			'seats' => count( $attendees ),
			'date'  => self::date_text( $event_id, $key ),
			'email' => InCalendar_Registration::mask_email( $email ),
		);
		// 9. The trap: the bot is told it registered; nothing is stored and no email goes.
		if ( InCalendar_Spam::trapped( $params ) ) {
			return self::result( 'registered', 0, 0, $data );
		}
		// 10. Spam is stored for review, without seats or emails.
		$is_spam = InCalendar_Spam::is_spam(
			array(
				'name'       => $name,
				'email'      => $email,
				'attendees'  => $attendees,
				'ip'         => (string) $env['ip'],
				'user_agent' => (string) $env['user_agent'],
				'referrer'   => (string) $env['referrer'],
				'params'     => $params,
			),
			$event_id
		);

		// 11. An event that sells tickets is placed by the add-on that sells them: with nobody
		// answering, it is refused, and nothing is written.
		if ( InCalendar_Registration_Meta::sells_tickets( $event_id ) ) {
			/**
			 * Filters the placing of a submission to an event that sells tickets, which passed every
			 * check before step 11. The answer is the route's.
			 *
			 * @param null  $placed     Null: refused, as 'tickets_off'.
			 * @param array $submission 'event_id', 'key' (the date's start; '' for the series),
			 *                          'registrant' ('name', 'email'), 'attendees' (each 'name',
			 *                          'email'), 'params' (what was posted), 'env' (the visitor)
			 *                          and 'is_spam'.
			 */
			$submission = array(
				'event_id'   => $event_id,
				'key'        => $key,
				'registrant' => array(
					'name'  => $name,
					'email' => $email,
				),
				'attendees'  => $attendees,
				'params'     => $params,
				'env'        => $env,
				'is_spam'    => $is_spam,
			);
			$placed     = apply_filters( 'incalendar_registration_place', null, $submission );
			if ( ! is_array( $placed ) || ! isset( $placed['code'] ) || ! is_string( $placed['code'] ) || '' === $placed['code'] ) {
				return self::result( 'tickets_off' );
			}
			$code    = $placed['code'];
			$success = isset( $placed['success'] ) && is_bool( $placed['success'] ) ? $placed['success'] : in_array( $code, array( 'registered', 'held' ), true );

			return self::result(
				$code,
				isset( $placed['count'] ) ? (int) $placed['count'] : 0,
				isset( $placed['registration_id'] ) ? (int) $placed['registration_id'] : 0,
				$success ? $data : array(),
				isset( $placed['message'] ) && is_string( $placed['message'] ) ? $placed['message'] : '',
				isset( $placed['redirect'] ) && is_string( $placed['redirect'] ) ? $placed['redirect'] : '',
				isset( $placed['status'] ) ? (int) $placed['status'] : 0
			);
		}

		// 11. The seats, the rows and the emails' rows, in one transaction.
		$created = InCalendar_Registration_Store::create(
			array(
				'event_id'       => $event_id,
				'occurrence_key' => $key,
				'status'         => $is_spam ? 'spam' : 'confirmed',
				'name'           => $name,
				'email'          => $email,
				'source'         => 'form',
				'ip'             => (string) $env['ip'],
				'user_agent'     => (string) $env['user_agent'],
				'user_id'        => 0,
				'capacity'       => InCalendar_Registration_Meta::capacity( $event_id ),
			),
			$attendees,
			array(
				'in_transaction' => function ( $registration_id ) {
					return false !== InCalendar_Registration_Outbox::queue_registration( $registration_id );
				},
			)
		);
		if ( 'full' === $created['error'] ) {
			return self::result( $series ? 'full' : 'date_full' );
		}
		if ( '' !== $created['error'] || empty( $created['registration_id'] ) ) {
			return self::result( 'failed' );
		}
		$registration_id = (int) $created['registration_id'];
		if ( $is_spam ) {
			return self::result( 'held', 0, $registration_id, $data );
		}

		// 12. After the commit, the emails.
		InCalendar_Registration_Mail::send_registration( $registration_id );
		$registration = InCalendar_Registration_Store::get_registration( $registration_id );

		return self::result( 'registered', 0, $registration_id, $data, $registration ? InCalendar_Registration::registered_text( $registration ) : '' );
	}

	/**
	 * Where the form without its script sends the visitor: the event's page, with
	 * incalendar_registered={id}.{signature} or incalendar_register_error={code}, at the form; for an
	 * answer that names a page to go to ('redirect'), that page when it is an HTTPS address, else
	 * the event's page with the error 'payment' (the page could not be started).
	 *
	 * @param int   $event_id The event.
	 * @param array $result   handle()'s answer.
	 * @return string Never holds an email; the home page for an ID that is not an event.
	 */
	public static function redirect_url( $event_id, array $result ) {
		$event_id = (int) $event_id;
		if ( ! $event_id || InCalendar_Post_Types::EVENT !== get_post_type( $event_id ) ) {
			return home_url( '/' );
		}
		$code     = isset( $result['code'] ) ? sanitize_key( (string) $result['code'] ) : 'failed';
		$redirect = isset( $result['redirect'] ) ? (string) $result['redirect'] : '';
		if ( '' !== $redirect ) {
			if ( 'https' === wp_parse_url( $redirect, PHP_URL_SCHEME ) ) {
				return $redirect;
			}
			$code = 'payment';
		}
		if ( in_array( $code, array( 'registered', 'held' ), true ) ) {
			$id   = isset( $result['registration_id'] ) ? (int) $result['registration_id'] : 0;
			$args = array( 'incalendar_registered' => $id . '.' . InCalendar_Registration::signature( $id ) );
		} else {
			$args = array( 'incalendar_register_error' => $code );
		}

		return add_query_arg( $args, get_permalink( $event_id ) ) . '#incalendar-registration-' . $event_id;
	}

	/**
	 * The date a registration is for, as its answer says it.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start; '' for the series.
	 * @return string
	 */
	private static function date_text( $event_id, $key ) {
		$date = '' === $key ? null : InCalendar_Registration_Dates::occurrence( $event_id, $key );

		return InCalendar_Registration_Meta::date_label( $event_id, $key, $date ? (bool) $date->all_day : false );
	}

	/**
	 * An answer of handle().
	 *
	 * @param string $code            A code of InCalendar_Registration::messages().
	 * @param int    $count           The count of 'few', 'seats' and 'addresses'.
	 * @param int    $registration_id The registration written, or 0.
	 * @param array  $data            'seats', 'date' and 'email' of a registration.
	 * @param string $message         The message, when it is not the code's.
	 * @param string $redirect        The page to go to, of an answer that names one.
	 * @param int    $status          The HTTP status, when it is not the code's (an answer of
	 *                                incalendar_registration_place); 0 for the code's.
	 * @return array 'code', 'status', 'message', 'registration_id' and 'data'; with
	 *               'redirect' as well only when there is a page to go to.
	 */
	private static function result( $code, $count = 0, $registration_id = 0, array $data = array(), $message = '', $redirect = '', $status = 0 ) {
		$statuses = array(
			'registered'     => 201,
			'held'           => 202,
			'unavailable'    => 404,
			'canceled'       => 409,
			'postponed'      => 409,
			'closed'         => 409,
			'full'           => 409,
			'date_full'      => 409,
			'few'            => 409,
			'date'           => 400,
			'seats'          => 400,
			'name'           => 400,
			'email'          => 400,
			'attendee'       => 400,
			'attendee_email' => 400,
			'addresses'      => 400,
			'rate_limited'   => 429,
			'tickets_off'    => 409,
			'type'           => 400,
			'type_few'       => 409,
			'gateway'        => 400,
			'failed'         => 500,
		);
		if ( $status < 100 || $status > 599 ) {
			$status = isset( $statuses[ $code ] ) ? $statuses[ $code ] : 500;
		}

		$result = array(
			'code'            => $code,
			'status'          => (int) $status,
			'message'         => '' !== $message ? $message : InCalendar_Registration::message( $code, $count ),
			'registration_id' => (int) $registration_id,
			'data'            => $data,
		);
		if ( '' !== (string) $redirect ) {
			$result['redirect'] = (string) $redirect;
		}

		return $result;
	}
}
