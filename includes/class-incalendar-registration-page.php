<?php
/**
 * "Your registration": the page a registration's own link opens.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Your registration": ?incalendar_registration={id}&key={token} on the event's page,
 * the link of the confirmation, shows the registration in place of the event's
 * content: its date, who registered, the name of each seat, an online event's
 * join link and instructions, and "Cancel registration". The key authorizes:
 * it is compared with the stored hash (InCalendar_Registration_Store::token_matches()),
 * and only the latest email's link opens the page, until 30 days after the date
 * (after the last date, for a series). The page is never cached nor indexed.
 *
 * The cancel posts the registration and the key to admin-post.php with a nonce
 * for that registration: visitors without a session share their nonces, so the
 * key is what authorizes. It cancels a confirmed registration whose link has not
 * ended, once, with its emails queued in the transaction and sent after it.
 *
 * A registration with a seat of a ticket type cannot be canceled through its link
 * unless the add-on that sells tickets says it can (cancelable(), filter
 * incalendar_registration_cancelable): in place of "Cancel registration" the page says
 * "To cancel, write to the organizer", and a cancel posted for it cancels nothing. An
 * add-on adds sections of its own to the page (filter incalendar_registration_page_args).
 */
class InCalendar_Registration_Page {

	/** The admin-post action of the cancel, and the start of its nonce's action. */
	const CANCEL_ACTION = 'incalendar_cancel_registration';

	/** Days after the date (the last date of a series) the link keeps working. */
	const EXPIRY_DAYS = 30;

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'headers' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_action( 'admin_post_nopriv_' . self::CANCEL_ACTION, array( __CLASS__, 'cancel' ) );
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( __CLASS__, 'cancel' ) );
	}

	/**
	 * The registration a request's link names: a positive ID and a key of 64
	 * hexadecimal characters (a mail program may have written it in capitals).
	 *
	 * @return array|null 'id' and 'key'; null without such a link.
	 */
	public static function requested() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the key authorizes, and is checked by find().
		$id  = isset( $_GET[ InCalendar_Registration_Store::LINK_PARAM ] ) && is_string( $_GET[ InCalendar_Registration_Store::LINK_PARAM ] ) ? intval( wp_unslash( $_GET[ InCalendar_Registration_Store::LINK_PARAM ] ) ) : 0;
		$key = isset( $_GET[ InCalendar_Registration_Store::KEY_PARAM ] ) && is_string( $_GET[ InCalendar_Registration_Store::KEY_PARAM ] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_GET[ InCalendar_Registration_Store::KEY_PARAM ] ) ) ) ) : '';
		// phpcs:enable
		if ( $id <= 0 || 1 !== preg_match( '/^[0-9a-f]{64}$/', $key ) ) {
			return null;
		}

		return array(
			'id'  => $id,
			'key' => $key,
		);
	}

	/**
	 * The registration a key opens.
	 *
	 * @param int    $registration_id The registration.
	 * @param string $key             The key of its link.
	 * @return object|null Null for no such registration, or a key that does not match its hash.
	 */
	public static function find( $registration_id, $key ) {
		$registration = InCalendar_Registration_Store::get_registration( (int) $registration_id );

		return ( $registration && InCalendar_Registration_Store::token_matches( $registration, $key ) ) ? $registration : null;
	}

	/**
	 * Whether a registration's link has ended: 30 days after its date ends, or after
	 * the last date of its series. A registration whose date is not known has ended.
	 *
	 * @param object $registration The registration.
	 * @return bool
	 */
	public static function is_ended( $registration ) {
		$end = InCalendar_Registration_Dates::ends_at( (int) $registration->event_id, (string) $registration->occurrence_key );

		return $end <= 0 || InCalendar_Registration_Dates::now() > $end + self::EXPIRY_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Whether a registration can be canceled through its link: a confirmed one, until its date
	 * starts (a series, until its first date starts), when cancelable() says so. Afterwards its
	 * people may have come, and the seats of a date that has begun help no one.
	 *
	 * @param object $registration The registration.
	 * @return bool
	 */
	public static function can_cancel( $registration ) {
		return self::is_open( $registration ) && self::cancelable( $registration );
	}

	/**
	 * Whether its registrant may cancel a registration through its link, whatever its status
	 * and date: by default when no seat of it has a ticket type, since only the add-on that
	 * sells tickets knows what canceling one means. An answer that is not a bool is the default.
	 *
	 * @param object $registration The registration.
	 * @return bool
	 */
	public static function cancelable( $registration ) {
		$default = array() === InCalendar_Registration_Store::typed_seats( (int) $registration->id, '' );
		/**
		 * Filters whether a registration can be canceled by its registrant through its link.
		 *
		 * @param bool   $cancelable   Whether no seat of it has a ticket type.
		 * @param object $registration The registration.
		 */
		$answer = apply_filters( 'incalendar_registration_cancelable', $default, $registration );

		return is_bool( $answer ) ? $answer : $default;
	}

	/**
	 * Whether a registration is confirmed and its date has not started (a series, its first
	 * date): while it is, a free registration can be canceled through its link.
	 *
	 * @param object $registration The registration.
	 * @return bool
	 */
	private static function is_open( $registration ) {
		return 'confirmed' === $registration->status
			&& InCalendar_Registration_Dates::starts_at( (int) $registration->event_id, (string) $registration->occurrence_key ) > InCalendar_Registration_Dates::now();
	}

	/**
	 * Keeps a registration's page out of every cache, the browser's and a page cache
	 * plugin's, and its address out of the Referer header of every request it makes,
	 * since the address holds the key. Action template_redirect.
	 */
	public static function headers() {
		if ( null === self::requested() || ! is_singular( InCalendar_Post_Types::EVENT ) ) {
			return;
		}
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read, named by them.
		}
	}

	/**
	 * Keeps a registration's page out of search engines. Filter wp_robots.
	 *
	 * @param array $robots The robots directives.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( null === self::requested() || ! is_singular( InCalendar_Post_Types::EVENT ) ) {
			return $robots;
		}
		$robots             = (array) $robots;
		$robots['noindex']  = true;
		$robots['nofollow'] = true;

		return $robots;
	}

	/**
	 * Shows the registration of a link in place of the event's content, in the main
	 * loop of the event's own page: after single_event_details() (priority 10), so it
	 * replaces the details and the text whatever the layout. Nothing changes inside
	 * get_the_excerpt or wp_head (a plugin rendering the content for a description
	 * would copy a person's names into the page's head), for a protected event whose
	 * password was not given, or before the registration tables exist. Filter
	 * the_content.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function content( $content ) {
		$requested = self::requested();
		if (
			null === $requested
			|| ! is_singular( InCalendar_Post_Types::EVENT )
			|| ! in_the_loop()
			|| ! is_main_query()
			|| (int) get_the_ID() !== (int) get_queried_object_id()
			|| doing_filter( 'get_the_excerpt' )
			|| doing_action( 'wp_head' )
			|| post_password_required( get_the_ID() )
			|| ! InCalendar_Install::registrations_ready()
		) {
			return $content;
		}

		return self::render( (int) get_the_ID(), self::find( $requested['id'], $requested['key'] ), $requested['key'] );
	}

	/**
	 * The page of a registration on an event: "not valid" for no registration or
	 * another event's, "ended" 30 days after its date, else its details, the join link
	 * of a confirmed online registration, and the cancel of a confirmed one until its
	 * date starts (can_cancel()). One that cannot be canceled there (cancelable()) says, until
	 * its date starts, to write to the organizer in place of the cancel. An add-on adds
	 * sections of its own (filter incalendar_registration_page_args).
	 *
	 * @param int         $event_id     The event whose page is shown.
	 * @param object|null $registration The registration the key opened, or null.
	 * @param string      $key          The key of the link, for the cancel form.
	 * @return string HTML.
	 */
	public static function render( $event_id, $registration, $key ) {
		$event_id = (int) $event_id;
		$state    = 'valid';
		if ( ! $registration || (int) $registration->event_id !== $event_id ) {
			$state = 'invalid';
		} elseif ( self::is_ended( $registration ) ) {
			$state = 'ended';
		}
		$args = array(
			'state'           => $state,
			'event_id'        => $event_id,
			'registration'    => null,
			'date_label'      => '',
			'attendees'       => array(),
			'join'            => null,
			'cancel'          => false,
			'action_url'      => admin_url( 'admin-post.php' ),
			'nonce_action'    => '',
			'key'             => '',
			'write_organizer' => false,
			'organizer_email' => '',
			'sections'        => '',
		);
		if ( 'valid' === $state ) {
			$date      = (string) $registration->occurrence_key;
			$occurs    = '' === $date ? null : InCalendar_Registration_Dates::occurrence( $event_id, $date );
			$confirmed = 'confirmed' === $registration->status;
			$url       = InCalendar_Registration_Meta::join_url( $event_id );
			$open      = self::is_open( $registration );
			$cancel    = self::cancelable( $registration );

			$args['registration'] = $registration;
			$args['date_label']   = InCalendar_Registration_Meta::date_label( $event_id, $date, $occurs ? (bool) $occurs->all_day : false );
			$args['attendees']    = InCalendar_Registration_Store::attendees_of( (int) $registration->id, $confirmed ? 'confirmed' : '' );
			$args['cancel']       = $open && $cancel;
			$args['nonce_action'] = self::CANCEL_ACTION . '_' . (int) $registration->id;
			$args['key']          = (string) $key;
			if ( $confirmed && '' !== $url && InCalendar_Registration_Meta::is_online( $event_id ) ) {
				$args['join'] = array(
					'url'   => $url,
					'notes' => InCalendar_Registration_Meta::join_notes( $event_id ),
				);
			}
			if ( ! $cancel ) {
				$args['write_organizer'] = $open;
				$args['organizer_email'] = InCalendar_Registration_Outbox::organizer_email( $event_id );
			}
			/**
			 * Filters the arguments of "Your registration" for a valid link: an add-on adds its
			 * own HTML, escaped, to 'sections'. An answer without every argument, or whose
			 * 'sections' is not a string, is the arguments as built.
			 *
			 * @param array  $args         The template's arguments, 'sections' ''.
			 * @param object $registration The registration.
			 * @param int    $event_id     The event.
			 */
			$answer = apply_filters( 'incalendar_registration_page_args', $args, $registration, $event_id );
			if ( is_array( $answer ) && ! array_diff_key( $args, $answer ) && is_string( $answer['sections'] ) ) {
				$args = $answer;
			}
		}

		$html = InCalendar_Templates::render( 'registration', $args );
		// A theme's copy that prints no sections: they are added after the copy's.
		if ( '' !== (string) $args['sections'] && InCalendar_Templates::copy_without( 'registration', "'sections'" ) ) {
			$html .= wp_kses( (string) $args['sections'], InCalendar_Templates::allowed_html( 'sections' ) );
		}

		return $html;
	}

	/**
	 * Cancels a registration through its own link. Action
	 * admin_post_(nopriv_)incalendar_cancel_registration. The key must open the registration
	 * (else the visitor goes home, told nothing about it); then, with the nonce of that
	 * registration, a confirmed registration whose date has not started (can_cancel())
	 * is canceled once, its emails queued in the transaction and sent after it. Whatever
	 * happened, the visitor returns to the link, which shows the registration as it now is.
	 */
	public static function cancel() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the key authorizes; the nonce is checked below, once the key opened the registration.
		$id    = isset( $_POST['registration'] ) && is_scalar( $_POST['registration'] ) ? absint( wp_unslash( $_POST['registration'] ) ) : 0;
		$key   = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) ) : '';
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable

		$registration = null;
		if ( $id > 0 && 1 === preg_match( '/^[0-9a-f]{64}$/', $key ) && InCalendar_Install::registrations_ready() ) {
			$registration = self::find( $id, $key );
		}
		if ( ! $registration ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		if ( wp_verify_nonce( $nonce, self::CANCEL_ACTION . '_' . $id ) && self::can_cancel( $registration ) ) {
			$result = InCalendar_Registration_Store::transition(
				$id,
				'confirmed',
				'canceled',
				array(
					'user_id'        => get_current_user_id(),
					'in_transaction' => function ( $registration_id ) {
						return false !== InCalendar_Registration_Outbox::queue_cancellation( $registration_id, 0, true );
					},
				)
			);
			if ( '' === $result ) {
				InCalendar_Registration_Mail::send_registration( $id );
			}
		}

		wp_safe_redirect( InCalendar_Registration_Store::link_url( (int) $registration->event_id, $id, $key ) );
		exit;
	}
}
