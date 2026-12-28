<?php
/**
 * Spam protection of the registration form: the trap, the limit per network and the providers.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Spam protection of the registration form.
 *
 * Every submission meets two checks of inCalendar's own: a field hidden from
 * people that only a bot fills in (the trap), and at most LIMIT registrations
 * per network in WINDOW seconds, which email at most RECIPIENT_LIMIT addresses
 * between them, counted by REMOTE_ADDR as Akismet reads it and an IPv6
 * address by its /64. Then the provider chosen under Events →
 * Settings → Registration decides: Akismet, while the Akismet plugin is active
 * with a key (its own or Jetpack's), the built-in protection alone, or one
 * another plugin adds through the incalendar_spam_providers filter. The
 * incalendar_registration_is_spam filter has the last word.
 *
 * Spam is held for review, never refused, and a provider that does not answer
 * lets the registration through: a spam missed costs less than a person
 * turned away. When the team marks a registration as spam or not spam, the
 * provider is told, so it learns. On a local, development or staging site, or
 * with Akismet's own test mode on, Akismet is told each request is a test, so
 * it learns nothing from it.
 */
class InCalendar_Spam {

	/**
	 * The trap: a field hidden from people, named like one a bot fills in.
	 */
	const TRAP_FIELD = 'website';

	/**
	 * How many registrations one network may make in WINDOW seconds.
	 */
	const LIMIT = 5;

	/**
	 * How many addresses the registrations of one network may email in WINDOW seconds: each
	 * registrant's and each seat's own, once a registration. The form takes no nonce, so a
	 * registration could otherwise send its emails to as many strangers as it has seats.
	 */
	const RECIPIENT_LIMIT = 20;

	/**
	 * The window of the limit, in seconds.
	 */
	const WINDOW = 600;

	/**
	 * How long a registration waits for another of its network to be counted, in seconds.
	 */
	const LOCK_SECONDS = 3;

	/**
	 * Set for an hour after Akismet did not answer, so the log says so once an hour at most.
	 */
	const LOG_TRANSIENT = 'incalendar_akismet_unanswered';

	/**
	 * Set for a day after a registration came without the visitor's address, so the log says
	 * so once a day at most.
	 */
	const NO_ADDRESS_TRANSIENT = 'incalendar_registration_no_address';

	/**
	 * The spam providers a site can choose under Events → Settings → Registration.
	 *
	 * @return array By key: 'label' (string), 'check' (callable or null) and 'report' (callable or null).
	 */
	public static function providers() {
		$built_in = array(
			'akismet' => array(
				'label'  => __( 'Akismet (when available)', 'incalendar' ),
				'check'  => array( __CLASS__, 'akismet_check' ),
				'report' => array( __CLASS__, 'akismet_report' ),
			),
			'none'    => array(
				'label'  => __( 'Built-in protection only', 'incalendar' ),
				'check'  => null,
				'report' => null,
			),
		);

		/**
		 * Filters the spam providers offered under Events → Settings → Registration.
		 *
		 * A provider's check is called with the submission (an array: 'name', 'email',
		 * 'attendees', 'ip', 'user_agent', 'referrer' and 'params', what was posted) and
		 * the event ID, and answers true for spam, false for a person, or null when it
		 * cannot tell, which lets the registration through. Its report is called with
		 * the stored registration and true when the team marked it as spam, false when
		 * the team marked it as not spam.
		 *
		 * @param array $providers By key: 'label' (string), 'check' (callable or null)
		 *                         and 'report' (callable or null).
		 */
		$providers = apply_filters( 'incalendar_spam_providers', $built_in );

		// What a plugin added is cleaned: a provider without a label is named by its key,
		// and a check or report that cannot be called counts as none.
		$clean = array();
		foreach ( (array) $providers as $key => $provider ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $provider ) ) {
				continue;
			}
			$clean[ $key ] = array(
				'label'  => isset( $provider['label'] ) && is_scalar( $provider['label'] ) && '' !== (string) $provider['label'] ? (string) $provider['label'] : $key,
				'check'  => isset( $provider['check'] ) && is_callable( $provider['check'] ) ? $provider['check'] : null,
				'report' => isset( $provider['report'] ) && is_callable( $provider['report'] ) ? $provider['report'] : null,
			);
		}

		return $clean;
	}

	/**
	 * The provider chosen in Settings, while a plugin still offers it; else Akismet.
	 *
	 * @return string A key of providers(), or 'akismet'.
	 */
	public static function provider() {
		$chosen = (string) incalendar_get_setting( 'registration_spam' );

		return array_key_exists( $chosen, self::providers() ) ? $chosen : 'akismet';
	}

	/**
	 * Whether a submission filled in the trap, which people never see.
	 *
	 * @param array $params What was posted.
	 * @return bool True when the field holds anything but whitespace.
	 */
	public static function trapped( array $params ) {
		if ( ! isset( $params[ self::TRAP_FIELD ] ) ) {
			return false;
		}
		$value = $params[ self::TRAP_FIELD ];

		return is_scalar( $value ) ? '' !== trim( (string) $value ) : ! empty( $value );
	}

	/**
	 * The visitor's IP address, as the server saw the connection and as Akismet reads it.
	 * A header a visitor can write (X-Forwarded-For) is never read.
	 *
	 * @return string '' when REMOTE_ADDR is not one address.
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * The network an address belongs to, as the limit counts it: an IPv4 address on its
	 * own, an IPv6 address by its first 64 bits (one home or phone gets a whole /64), in
	 * hex, so every spelling of one /64 is one network, and an IPv4-mapped IPv6 address
	 * (::ffff:192.0.2.1) as its IPv4 address.
	 *
	 * @param string $ip An IP address.
	 * @return string '' when it is not one.
	 */
	public static function network( $ip ) {
		$ip = trim( (string) $ip );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $ip;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return '';
		}
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return '';
		}
		if ( "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr( $packed, 0, 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		return bin2hex( substr( $packed, 0, 8 ) );
	}

	/**
	 * Records a registration attempt from an address and says whether its network is
	 * over the limit: LIMIT attempts in WINDOW seconds pass, the next do not, and an
	 * attempt whose emails would take the network past RECIPIENT_LIMIT addresses does
	 * not either. Every attempt counts, those refused too, so a network that keeps
	 * trying stays refused until it stops for a whole window; the addresses of an
	 * attempt count once it passes. The attempts of one network are counted one after
	 * another, under a named lock of the database, so a burst sent at once never
	 * passes together. Without the visitor's address there is no network to count:
	 * every such visitor would share one count, which anyone could use up to turn the
	 * others away, so the limit is left out and the log says so, once a day.
	 *
	 * @param string $ip        The visitor's IP address (client_ip()).
	 * @param int    $addresses The addresses the registration emails: the registrant's and
	 *                          each seat's own, once each.
	 * @return bool True for the sixth attempt in the window and after it, and for one whose
	 *              addresses go past the limit.
	 */
	public static function over_limit( $ip, $addresses = 0 ) {
		global $wpdb;
		$network = self::network( $ip );
		if ( '' === $network ) {
			self::no_address();
			return false;
		}
		$now  = InCalendar_Registration_Dates::now();
		$name = 'incalendar_rl_' . md5( $network );
		$sent = 'incalendar_rr_' . md5( $network );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock, no table: one attempt of the network is counted at a time.
		$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::LOCK_SECONDS ) );

		$recent   = self::recent( get_transient( $name ), $now );
		$recent[] = $now;
		set_transient( $name, $recent, self::WINDOW );
		$over = count( $recent ) > self::LIMIT;
		if ( ! $over && $addresses > 0 ) {
			$emailed = self::recent( get_transient( $sent ), $now );
			if ( count( $emailed ) + (int) $addresses > self::RECIPIENT_LIMIT ) {
				$over = true;
			} else {
				set_transient( $sent, array_merge( $emailed, array_fill( 0, (int) $addresses, $now ) ), self::WINDOW );
			}
		}

		if ( $locked ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the named lock taken above.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}

		return $over;
	}

	/**
	 * The times of a count that fall within the window.
	 *
	 * @param mixed $times What the count's transient holds.
	 * @param int   $now   UTC timestamp.
	 * @return int[]
	 */
	private static function recent( $times, $now ) {
		$recent = array();
		foreach ( is_array( $times ) ? $times : array() as $time ) {
			if ( (int) $time > $now - self::WINDOW ) {
				$recent[] = (int) $time;
			}
		}

		return $recent;
	}

	/**
	 * Whether a submission is spam: the chosen provider's check, then the
	 * incalendar_registration_is_spam filter. A provider that cannot tell lets it through.
	 *
	 * @param array $submission The submission (see providers()).
	 * @param int   $event_id   The event.
	 * @return bool
	 */
	public static function is_spam( array $submission, $event_id ) {
		$providers = self::providers();
		$provider  = self::provider();
		$is_spam   = false;
		if ( isset( $providers[ $provider ] ) && null !== $providers[ $provider ]['check'] ) {
			$is_spam = (bool) call_user_func( $providers[ $provider ]['check'], $submission, (int) $event_id );
		}

		/**
		 * Filters whether a registration is spam. Spam is stored for review: it takes no
		 * seat and sends no email until the team marks it as not spam.
		 *
		 * @param bool  $is_spam    What the chosen provider answered.
		 * @param array $submission The submission: 'name', 'email', 'attendees' (each 'name'
		 *                          and 'email'), 'ip', 'user_agent', 'referrer' and 'params'.
		 * @param int   $event_id   The event.
		 */
		return (bool) apply_filters( 'incalendar_registration_is_spam', $is_spam, $submission, (int) $event_id );
	}

	/**
	 * Whether Akismet can be asked: its plugin is active and has a key, its own or the
	 * one Jetpack gives it.
	 *
	 * @return bool
	 */
	public static function akismet_available() {
		return class_exists( 'Akismet' )
			&& is_callable( array( 'Akismet', 'get_api_key' ) )
			&& is_callable( array( 'Akismet', 'http_post' ) )
			&& '' !== (string) Akismet::get_api_key();
	}

	/**
	 * Asks Akismet whether a submission is spam, as a contact form. Akismet answers
	 * "true" or "false"; anything else (a key it refuses, no answer) is no answer, and
	 * the log says so, once an hour at most.
	 *
	 * @param array $submission The submission (see providers()).
	 * @param int   $event_id   The event.
	 * @return bool|null True for spam, false for a person, null without an answer.
	 */
	public static function akismet_check( array $submission, $event_id ) {
		if ( ! self::akismet_available() ) {
			return null;
		}
		$response = Akismet::http_post( http_build_query( self::akismet_params( $submission, $event_id ), '', '&' ), 'comment-check' );
		$body     = is_array( $response ) && isset( $response[1] ) ? trim( (string) $response[1] ) : '';
		if ( 'true' === $body ) {
			return true;
		}
		if ( 'false' === $body ) {
			return false;
		}
		self::unanswered();

		return null;
	}

	/**
	 * Tells Akismet what the team decided of a registration, so it learns: submit-spam
	 * for "Mark as spam", submit-ham for "Not spam". Only while the registration keeps
	 * its IP address, which the daily cleanup removes after 30 days.
	 *
	 * @param object $registration The registration, as InCalendar_Registration_Store reads it.
	 * @param bool   $as_spam      True when it was marked as spam.
	 */
	public static function akismet_report( $registration, $as_spam ) {
		if ( ! is_object( $registration ) || empty( $registration->ip ) || ! self::akismet_available() ) {
			return;
		}
		$attendees = array();
		foreach ( InCalendar_Registration_Store::attendees_of( (int) $registration->id ) as $attendee ) {
			$attendees[] = array(
				'name'  => (string) $attendee->name,
				'email' => (string) $attendee->email,
			);
		}
		$submission = array(
			'name'       => (string) $registration->name,
			'email'      => (string) $registration->email,
			'attendees'  => $attendees,
			'ip'         => (string) $registration->ip,
			'user_agent' => (string) $registration->user_agent,
			'referrer'   => '',
		);

		Akismet::http_post( http_build_query( self::akismet_params( $submission, (int) $registration->event_id ), '', '&' ), $as_spam ? 'submit-spam' : 'submit-ham' );
	}

	/**
	 * Tells the chosen provider what the team decided of a registration.
	 *
	 * @param object $registration The registration, as InCalendar_Registration_Store reads it.
	 * @param bool   $as_spam      True when it was marked as spam, false when marked not spam.
	 */
	public static function report( $registration, $as_spam ) {
		$providers = self::providers();
		$provider  = self::provider();
		if ( is_object( $registration ) && isset( $providers[ $provider ] ) && null !== $providers[ $provider ]['report'] ) {
			call_user_func( $providers[ $provider ]['report'], $registration, (bool) $as_spam );
		}
	}

	/**
	 * What Akismet is told of a submission, the same for a check and for a report: the
	 * registrant as the author, a contact form's type, and the seats as the content,
	 * one line each ("Name <email>", or the name alone). On a site that is not
	 * production (wp_get_environment_type(): local, development or staging), or with
	 * Akismet's own test mode on, it is also told the request is a test (is_test), so
	 * tests do not teach it.
	 *
	 * @param array $submission The submission (see providers()).
	 * @param int   $event_id   The event.
	 * @return array Akismet's parameters.
	 */
	private static function akismet_params( array $submission, $event_id ) {
		$submission = array_merge(
			array(
				'name'       => '',
				'email'      => '',
				'attendees'  => array(),
				'ip'         => '',
				'user_agent' => '',
				'referrer'   => '',
			),
			$submission
		);
		$lines      = array();
		foreach ( (array) $submission['attendees'] as $attendee ) {
			$name    = isset( $attendee['name'] ) ? (string) $attendee['name'] : '';
			$email   = isset( $attendee['email'] ) ? (string) $attendee['email'] : '';
			$lines[] = '' === $email ? $name : $name . ' <' . $email . '>';
		}

		$params = array(
			'blog'                 => home_url( '/' ),
			'user_ip'              => (string) $submission['ip'],
			'user_agent'           => (string) $submission['user_agent'],
			'referrer'             => (string) $submission['referrer'],
			// An event proposed by a visitor has no page yet: the page its form is on.
			'permalink'            => $event_id ? (string) get_permalink( (int) $event_id ) : (string) $submission['referrer'],
			'comment_type'         => 'contact-form',
			'comment_author'       => (string) $submission['name'],
			'comment_author_email' => (string) $submission['email'],
			// What a submission itself says ('content'), when it has more to say than its seats' names.
			'comment_content'      => isset( $submission['content'] ) && is_scalar( $submission['content'] ) ? (string) $submission['content'] : implode( "\n", $lines ),
			'blog_lang'            => get_locale(),
			'blog_charset'         => get_bloginfo( 'charset' ),
		);
		// Akismet's test mode is asked about only where its plugin can answer.
		if ( 'production' !== wp_get_environment_type() || ( is_callable( array( 'Akismet', 'is_test_mode' ) ) && Akismet::is_test_mode() ) ) {
			$params['is_test'] = '1';
		}

		return $params;
	}

	/**
	 * Logs that a registration came without the visitor's address (a proxy in front of the
	 * site that does not pass it on), so the limit per network was left out, once a day at
	 * most.
	 */
	private static function no_address() {
		if ( false !== get_transient( self::NO_ADDRESS_TRANSIENT ) ) {
			return;
		}
		set_transient( self::NO_ADDRESS_TRANSIENT, 1, DAY_IN_SECONDS );
		InCalendar_Logger::warning( 'A registration came without the visitor IP address: the limit per network was left out' );
	}

	/**
	 * Logs that Akismet did not answer, once an hour at most. The entry holds nothing of
	 * the submission: no name, email, IP address or key.
	 */
	private static function unanswered() {
		if ( false !== get_transient( self::LOG_TRANSIENT ) ) {
			return;
		}
		set_transient( self::LOG_TRANSIENT, 1, HOUR_IN_SECONDS );
		InCalendar_Logger::warning( 'Akismet did not answer: registrations were accepted unchecked' );
	}
}
