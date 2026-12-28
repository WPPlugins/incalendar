<?php
/**
 * Sends the registration emails from the outbox.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends the rows of the registrations' outbox (InCalendar_Registration_Outbox), right
 * after a registration commits (send_registration()) and every five minutes
 * from WP-Cron (run(), whose start an add-on hears: incalendar_email_run).
 *
 * A row is claimed before it is sent: one UPDATE that must change it, so two
 * senders (a request and a cron run, two cron runs) never send it twice; a
 * claim lasts CLAIM_SECONDS, after which a row a dead process left "sending"
 * comes back. Each email is rendered when it is sent, from the registration's
 * IDs, so it says what is true then; one no longer wanted (a confirmation of a
 * registration canceled since, or what an add-on says is no longer wanted:
 * incalendar_email_unwanted) is canceled in the outbox with its reason. A failure is retried after
 * 5, 15 and 60 minutes, then marked failed and logged, by the row's ID only;
 * the link to "Your registration" a failed email carried, which never
 * arrived, gives way to the one before it, so the last email that did arrive
 * still opens the page.
 *
 * Every email goes from WordPress's address with the site's name, as HTML in
 * the theme-overridable templates of templates/emails/ with a plain-text twin,
 * and replies go to the event's organizer while its email is public. The
 * confirmation carries a new link to "Your registration" each time it is sent,
 * which voids the last; it and each seat's copy carry the .ics and an online
 * event's join link, which no notice or cancellation ever holds.
 *
 * The kinds of email are those registered (InCalendar_Registration_Outbox::kinds()). A
 * kind an add-on registers is built as one of the six, with its arguments
 * (incalendar_email_args) and its body (incalendar_email_body) completed by the add-on,
 * or from the add-on's own answer (incalendar_email_message). A row of a kind nobody
 * registers is never claimed: it waits in the outbox as it is.
 */
class InCalendar_Registration_Mail {

	/**
	 * How many times a row is tried before it is marked failed.
	 */
	const MAX_ATTEMPTS = 4;

	/**
	 * How many rows one read of the outbox takes: a batch of a cron run, or one
	 * registration's send.
	 */
	const BATCH = 20;

	/**
	 * How long one cron run goes on sending, in seconds: well within the 30 seconds a
	 * request is often allowed, so a run is never stopped in the middle of an email.
	 */
	const RUN_SECONDS = 20;

	/**
	 * How long a claim holds a row, in seconds.
	 */
	const CLAIM_SECONDS = 600;

	/**
	 * Minutes before the next try, by the number of tries made.
	 */
	const RETRY_MINUTES = array(
		1 => 5,
		2 => 15,
		3 => 60,
	);

	/**
	 * The message being sent, which alt_body() completes; null between sends.
	 *
	 * @var array|null
	 */
	private static $sending = null;

	/**
	 * What wp_mail() reported of the send that failed.
	 *
	 * @var string
	 */
	private static $error = '';

	/**
	 * The hash of the link to "Your registration" the email being rendered carries, stored by
	 * new_link(); '' for an email without one.
	 *
	 * @var string
	 */
	private static $link_hash = '';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( InCalendar_Install::MAIL_HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * The cron run, every five minutes: tells an add-on it starts (incalendar_email_run), so
	 * what it queues goes in the same run, then sends the rows that are due, retries and
	 * rows a dead process left included. It reads a batch after another while a full one
	 * came back and sent something, for RUN_SECONDS at most, so many rows due at once all
	 * go however many people registered.
	 */
	public static function run() {
		if ( ! InCalendar_Install::registrations_ready() ) {
			return;
		}
		/**
		 * Fires as the email run starts, once the registrations' tables are ready and before
		 * the first batch is read: what a callback queues now is sent in this run.
		 *
		 * @param int $now The UTC timestamp of the run.
		 */
		do_action( 'incalendar_email_run', InCalendar_Registration_Dates::now() );
		$until = microtime( true ) + self::RUN_SECONDS;
		do {
			$rows = InCalendar_Registration_Store::due_emails( InCalendar_Registration_Store::now(), self::BATCH );
			$sent = 0;
			foreach ( $rows as $row ) {
				// Out of time: the rows left are still queued, for the next run.
				if ( microtime( true ) >= $until ) {
					return;
				}
				if ( self::send_row( $row ) ) {
					++$sent;
				}
			}
			// A short batch was the last. A full one that sent nothing (the mail failing,
			// another sender holding the rows, or rows no longer wanted) ends the run
			// rather than read the outbox again; the next run goes on.
		} while ( self::BATCH === count( $rows ) && $sent > 0 );
	}

	/**
	 * Sends a registration's due rows now, after its transaction committed, so the
	 * confirmation does not wait for a quiet site's cron.
	 *
	 * @param int $registration_id The registration.
	 * @return int Emails sent.
	 */
	public static function send_registration( $registration_id ) {
		$registration_id = (int) $registration_id;
		if ( $registration_id <= 0 ) {
			return 0;
		}
		$sent = 0;
		foreach ( InCalendar_Registration_Store::due_emails( InCalendar_Registration_Store::now(), self::BATCH, $registration_id ) as $row ) {
			if ( self::send_row( $row ) ) {
				++$sent;
			}
		}

		return $sent;
	}

	/**
	 * Claims one outbox row and sends it, or cancels it when it is no longer wanted, or
	 * queues it again after a failure.
	 *
	 * @param object $row An outbox row, as InCalendar_Registration_Store::due_emails() reads it.
	 * @return bool True when the email went.
	 */
	public static function send_row( $row ) {
		// A kind nobody registers now waits, untouched, until its kind is registered again.
		if ( ! isset( InCalendar_Registration_Outbox::kinds()[ (string) $row->type ] ) ) {
			return false;
		}
		$now = InCalendar_Registration_Dates::now();
		if ( ! InCalendar_Registration_Store::claim_email( $row, gmdate( 'Y-m-d H:i:s', $now + self::CLAIM_SECONDS ) ) ) {
			return false;
		}
		$id           = (int) $row->id;
		$attempt      = (int) $row->attempts + 1;
		$registration = InCalendar_Registration_Store::get_registration( (int) $row->registration_id );
		$reason       = self::unwanted( $row, $registration );
		if ( '' !== $reason ) {
			InCalendar_Registration_Store::finish_email( $id, 'canceled', $reason );
			return false;
		}
		self::$link_hash = '';
		$message         = self::message( $row, $registration );
		if ( null === $message ) {
			InCalendar_Registration_Store::finish_email( $id, 'canceled', 'event' );
			return false;
		}

		// The site's name, the plain text and the .ics, and the error, for this email only.
		self::$sending = $message;
		self::$error   = '';
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
		add_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
		try {
			$sent = wp_mail( $message['to'], $message['subject'], $message['html'], $message['headers'] );
		} finally {
			remove_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
			remove_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
			remove_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
			self::$sending = null;
		}

		if ( $sent ) {
			InCalendar_Registration_Store::finish_email( $id, 'sent' );
			return true;
		}
		// The new link never arrived: the link of the last email that did opens the page again,
		// unless another email replaced it meanwhile.
		if ( '' !== self::$link_hash ) {
			InCalendar_Registration_Store::restore_token_hash( (int) $registration->id, (string) $registration->token_hash, self::$link_hash );
		}
		$error = '' !== self::$error ? self::$error : 'wp_mail() could not send the email';
		if ( $attempt < self::MAX_ATTEMPTS && isset( self::RETRY_MINUTES[ $attempt ] ) ) {
			InCalendar_Registration_Store::finish_email( $id, 'queued', $error, gmdate( 'Y-m-d H:i:s', $now + self::RETRY_MINUTES[ $attempt ] * MINUTE_IN_SECONDS ) );
			return false;
		}
		InCalendar_Registration_Store::finish_email( $id, 'failed', $error );
		// The row's ID, type and tries only: never its address.
		InCalendar_Logger::warning(
			'Registration email not sent',
			array(
				'email'    => $id,
				'type'     => (string) $row->type,
				'attempts' => $attempt,
			)
		);

		return false;
	}

	/**
	 * Keeps what wp_mail() reported of a send that failed, for the row's last_error.
	 * Action wp_mail_failed, during a send.
	 *
	 * @param WP_Error $error The error.
	 */
	public static function failed( $error ) {
		if ( is_wp_error( $error ) ) {
			self::$error = (string) $error->get_error_message();
		}
	}

	/**
	 * Why an outbox row should no longer be sent.
	 *
	 * @param object      $row          The outbox row.
	 * @param object|null $registration Its registration, or null when it is gone.
	 * @return string '' to send it; 'registration' (gone), 'status' (a kind registered as
	 *                needing it confirmed, such as a confirmation or a copy, of a registration
	 *                or seat no longer confirmed), or the short key incalendar_email_unwanted
	 *                answers when these found none. A kind that needs no confirmed
	 *                registration goes whatever its status.
	 */
	public static function unwanted( $row, $registration ) {
		if ( ! is_object( $registration ) ) {
			return 'registration';
		}
		$kinds = InCalendar_Registration_Outbox::kinds();
		$kind  = isset( $kinds[ (string) $row->type ] ) ? $kinds[ (string) $row->type ] : null;
		if ( $kind && $kind['needs_confirmed'] ) {
			if ( 'confirmed' !== $registration->status ) {
				return 'status';
			}
			if ( (int) $row->attendee_id > 0 ) {
				$attendee = InCalendar_Registration_Store::get_attendee( (int) $row->attendee_id );
				if ( ! $attendee || 'confirmed' !== $attendee->status ) {
					return 'status';
				}
			}
		}

		/**
		 * Filters why a row inCalendar's own checks would send should no longer be sent: an
		 * add-on's kind no longer wanted. Asked only when those checks found no reason.
		 *
		 * @param string $reason       ''.
		 * @param object $row          The outbox row.
		 * @param object $registration Its registration.
		 */
		$answer = apply_filters( 'incalendar_email_unwanted', '', $row, $registration );

		return is_string( $answer ) && 1 === preg_match( '/^[a-z_]{1,32}$/D', $answer ) ? $answer : '';
	}

	/**
	 * The email of an outbox row, rendered now from the registration's IDs. A kind built as
	 * one of the six gets its arguments here, which incalendar_email_args completes; any
	 * other kind registered is what incalendar_email_message answers.
	 *
	 * @param object $row          The outbox row.
	 * @param object $registration Its registration.
	 * @return array|null 'to', 'subject', 'html', 'text', 'headers' and 'ics' ('' but for a
	 *                    confirmation and a seat's copy, or what an add-on's answer holds);
	 *                    null when the event is gone, the kind is not registered, or nobody
	 *                    answered for a kind of an add-on's.
	 */
	public static function message( $row, $registration ) {
		$event_id = (int) $registration->event_id;
		$event    = get_post( $event_id );
		if ( ! $event || InCalendar_Post_Types::EVENT !== $event->post_type ) {
			return null;
		}
		$kinds = InCalendar_Registration_Outbox::kinds();
		$type  = (string) $row->type;
		if ( ! isset( $kinds[ $type ] ) ) {
			return null;
		}
		$build   = '' !== $kinds[ $type ]['as'] ? $kinds[ $type ]['as'] : $type;
		$id      = (int) $registration->id;
		$key     = (string) $registration->occurrence_key;
		$seat    = (int) $row->attendee_id > 0 ? InCalendar_Registration_Store::get_attendee( (int) $row->attendee_id ) : null;
		$title   = self::title( $event_id );
		$base    = array(
			'title'     => $title,
			'event_url' => (string) get_permalink( $event_id ),
		);
		$ics     = '';
		$own     = false;

		switch ( $build ) {
			case 'confirmation':
			case 'attendee':
				$registrant = 'attendee' !== $build;
				$template   = 'confirmation';
				$args       = array(
					'date_label'     => self::date_label( $event_id, $key ),
					'place'          => self::place( $event_id ),
					'seats'          => (int) $registration->seats,
					'names'          => self::names( InCalendar_Registration_Store::attendees_of( $id, 'confirmed' ) ),
					'join'           => self::join( $event_id ),
					'link'           => $registrant ? self::new_link( $registration ) : '',
					'recipient_name' => $registrant ? (string) $registration->name : ( $seat ? (string) $seat->name : '' ),
					'cancelable'     => $registrant && InCalendar_Registration_Page::cancelable( $registration ),
					'sections'       => '',
					'sections_text'  => '',
				);
				$ics        = self::ics( $registration );
				break;

			case 'cancellation':
			case 'attendee_cancellation':
				$template = 'cancellation';
				$whole    = 'cancellation' === $build && ! $seat;
				$args     = array(
					'date_label' => self::date_label( $event_id, $key ),
					'names'      => $whole ? self::names( InCalendar_Registration_Store::attendees_of( $id, 'canceled' ) ) : ( $seat ? array( (string) $seat->name ) : array() ),
					'whole'      => $whole,
				);
				break;

			case 'notice':
			case 'notice_cancellation':
				$template = 'notice';
				$canceled = 'notice_cancellation' === $build;
				if ( $seat ) {
					$names = array( (string) $seat->name );
				} else {
					$names = self::names( InCalendar_Registration_Store::attendees_of( $id, $canceled ? 'canceled' : 'confirmed' ) );
				}
				$args = array(
					'date_label'    => self::date_label( $event_id, $key ),
					'registrant'    => (string) $registration->name,
					'seats'         => $canceled ? count( $names ) : (int) $registration->seats,
					'names'         => $names,
					'attendees_url' => InCalendar_Registration_Meta::attendees_url( $event_id, $key ),
					'canceled'      => $canceled,
					'amount'        => '',
					'order_url'     => '',
					'sections'      => '',
					'sections_text' => '',
				);
				break;

			default:
				/**
				 * Filters the email of a kind an add-on registered: its answer is an array with
				 * 'template' (of templates/emails/, with its '-text' twin), 'args', 'subject'
				 * and 'ics'. Null, or an answer without a template, cancels the row.
				 *
				 * @param null   $parts        Null.
				 * @param string $kind         The row's kind.
				 * @param object $row          The outbox row.
				 * @param object $registration Its registration.
				 * @param array  $base         'title', 'event_url' and 'date_label' of the email.
				 */
				$parts = apply_filters( 'incalendar_email_message', null, $type, $row, $registration, array_merge( $base, array( 'date_label' => self::date_label( $event_id, $key ) ) ) );
				if ( ! is_array( $parts ) || ! isset( $parts['template'] ) || ! is_string( $parts['template'] ) || 1 !== preg_match( '/^[a-z0-9_-]+$/', $parts['template'] ) ) {
					return null;
				}
				$own      = true;
				$template = $parts['template'];
				$args     = isset( $parts['args'] ) && is_array( $parts['args'] ) ? $parts['args'] : array();
				$subject  = isset( $parts['subject'] ) && is_string( $parts['subject'] ) ? trim( preg_replace( '/[\r\n\t]+/', ' ', $parts['subject'] ) ) : self::subject( $type, $title );
				$ics      = isset( $parts['ics'] ) && is_string( $parts['ics'] ) ? $parts['ics'] : '';
		}

		if ( ! $own ) {
			/**
			 * Filters the arguments of an email inCalendar builds, by kind: an add-on completes
			 * them, as 'sections' and 'sections_text' where the template prints them. An
			 * answer without every argument, or whose 'sections', 'sections_text' or
			 * 'cancelable' is not of its type (string, string, bool), is the arguments as built.
			 *
			 * @param array  $args         The template's arguments.
			 * @param string $kind         The row's kind.
			 * @param object $row          The outbox row.
			 * @param object $registration Its registration.
			 */
			$answer = apply_filters( 'incalendar_email_args', $args, $type, $row, $registration );
			if (
				is_array( $answer )
				&& ! array_diff_key( $args, $answer )
				&& ( ! isset( $args['sections'] ) || is_string( $answer['sections'] ) )
				&& ( ! isset( $args['sections_text'] ) || is_string( $answer['sections_text'] ) )
				&& ( ! isset( $args['cancelable'] ) || is_bool( $answer['cancelable'] ) )
			) {
				$args = $answer;
			}
			$subject = self::subject( $type, $title );
		}
		$base['subject'] = $subject;
		$body            = self::render( $template, array_merge( $base, $args ) );

		return array(
			'to'      => (string) $row->recipient,
			'subject' => $base['subject'],
			'html'    => $body['html'],
			'text'    => $body['text'],
			// The team's notices reply to the person who registered; every other email, to the organizer.
			'headers' => self::headers( $event_id, $kinds[ $type ]['reply_to_registrant'] ? (string) $registration->email : '' ),
			'ics'     => $ics,
		);
	}

	/**
	 * The subject of an email, plain text on one line whatever the title holds: of the kind
	 * the row's kind is built as; the title alone for a kind not built as one of the six.
	 *
	 * @param string $type  A kind of InCalendar_Registration_Outbox::kinds().
	 * @param string $title The event's title, plain text.
	 * @return string
	 */
	public static function subject( $type, $title ) {
		$title = trim( preg_replace( '/[\r\n\t]+/', ' ', (string) $title ) );
		$kinds = InCalendar_Registration_Outbox::kinds();
		if ( isset( $kinds[ $type ] ) && '' !== $kinds[ $type ]['as'] ) {
			$type = $kinds[ $type ]['as'];
		}
		switch ( $type ) {
			case 'confirmation':
			case 'attendee':
				/* translators: %s: the event's title. */
				$subject = sprintf( __( 'You\'re registered: %s', 'incalendar' ), $title );
				break;
			case 'cancellation':
			case 'attendee_cancellation':
				/* translators: %s: the event's title. */
				$subject = sprintf( __( 'Registration canceled: %s', 'incalendar' ), $title );
				break;
			case 'notice':
				/* translators: %s: the event's title. */
				$subject = sprintf( __( 'New registration: %s', 'incalendar' ), $title );
				break;
			case 'notice_cancellation':
				/* translators: %s: the event's title. */
				$subject = sprintf( __( 'Canceled registration: %s', 'incalendar' ), $title );
				break;
			default:
				$subject = $title;
		}

		return trim( str_replace( array( "\r", "\n" ), ' ', $subject ) );
	}

	/**
	 * The headers of an event's emails: HTML, and replies to the address given, as the
	 * registrant's on the team's notices, or else to the organizer while its email is
	 * public. Only one valid address ever goes in a header.
	 *
	 * @param int    $event_id The event.
	 * @param string $reply_to Where replies go instead of the organizer; '' for the organizer.
	 * @return string[]
	 */
	public static function headers( $event_id, $reply_to = '' ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply   = self::header_address( $reply_to );
		if ( '' === $reply ) {
			$reply = self::header_address( InCalendar_Registration_Outbox::organizer_email( $event_id ) );
		}
		if ( '' !== $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		return $headers;
	}

	/**
	 * An address a header may carry: one valid address, with nothing that could add a
	 * header or a second address.
	 *
	 * @param string $address The address.
	 * @return string The address; '' when it may not go in a header.
	 */
	private static function header_address( $address ) {
		$address = (string) $address;

		return '' !== $address && is_email( $address ) && ! preg_match( '/[\r\n,;<>]/', $address ) ? $address : '';
	}

	/**
	 * The .ics a confirmation attaches: the registration's date, or every date of a
	 * series, with an online event's join link and instructions, whatever the iCal
	 * setting says.
	 *
	 * @param object $registration The registration.
	 * @return string '' when the date is gone.
	 */
	public static function ics( $registration ) {
		$event_id = (int) $registration->event_id;
		$key      = (string) $registration->occurrence_key;
		if ( '' === $key ) {
			$rows = InCalendar_Registration_Dates::dates( $event_id );
		} else {
			$date = InCalendar_Registration_Dates::occurrence( $event_id, $key );
			$rows = $date ? array( $date ) : array();
		}
		if ( ! $rows ) {
			return '';
		}
		$link = self::join( $event_id );
		$join = $link ? array( $event_id => $link ) : array();

		return InCalendar_Ical::calendar( $rows, $join );
	}

	/**
	 * An email's HTML, in the layout, and its plain text.
	 *
	 * @param string $name The template, of templates/emails/: 'confirmation', 'cancellation',
	 *                     'notice', or one an add-on's answer names.
	 * @param array  $args The template's arguments, 'subject' among them.
	 * @return array 'html' and 'text'.
	 */
	public static function render( $name, array $args ) {
		$body = array(
			'html' => InCalendar_Templates::render( 'emails/' . $name, $args ),
			// The text template escapes what it prints, as every template does; an email's plain text is
			// read as text, so the entities are turned back into the characters people typed.
			'text' => wp_specialchars_decode( InCalendar_Templates::render( 'emails/' . $name . '-text', $args ), ENT_QUOTES ),
		);
		/**
		 * Filters an email's two renders before the layout: an add-on completes what a
		 * theme's copy of the template does not print. An answer that is not an array of the
		 * two strings is the renders as they are.
		 *
		 * @param array  $body     'html' and 'text'.
		 * @param string $template The template.
		 * @param array  $args     Its arguments.
		 */
		$answer = apply_filters( 'incalendar_email_body', $body, (string) $name, $args );
		if ( is_array( $answer ) && isset( $answer['html'], $answer['text'] ) && is_string( $answer['html'] ) && is_string( $answer['text'] ) ) {
			$body = $answer;
		}
		$text = $body['text'];
		$body = $body['html'];

		return array(
			'html' => InCalendar_Templates::render(
				'emails/layout',
				array(
					'subject'   => isset( $args['subject'] ) ? (string) $args['subject'] : '',
					'body'      => $body,
					'site_name' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					'site_url'  => home_url( '/' ),
				)
			),
			'text' => $text,
		);
	}

	/**
	 * A new link to "Your registration": a new token, whose hash replaces the last, so the
	 * link of an earlier email stops working.
	 *
	 * @param object $registration The registration.
	 * @return string '' when the token could not be stored.
	 */
	public static function new_link( $registration ) {
		$token = InCalendar_Registration_Store::token();
		$hash  = InCalendar_Registration_Store::hash_token( $token );
		if ( ! InCalendar_Registration_Store::set_token_hash( (int) $registration->id, $hash ) ) {
			return '';
		}
		self::$link_hash = $hash;

		return InCalendar_Registration_Store::link_url( (int) $registration->event_id, (int) $registration->id, $token );
	}

	/**
	 * The sender's name of a registration email: the site's. Filter wp_mail_from_name,
	 * during a send.
	 *
	 * @param string $name The name WordPress would use.
	 * @return string
	 */
	public static function from_name( $name ) {
		$site = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );

		return '' !== $site ? $site : $name;
	}

	/**
	 * Adds the plain text beside the HTML, and the .ics, to the email being sent. Action
	 * phpmailer_init, during a send.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer The mailer.
	 */
	public static function alt_body( $phpmailer ) {
		if ( ! is_array( self::$sending ) || ! is_object( $phpmailer ) ) {
			return;
		}
		$phpmailer->AltBody = (string) self::$sending['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
		if ( '' !== (string) self::$sending['ics'] ) {
			try {
				$phpmailer->addStringAttachment( self::$sending['ics'], 'event.ics', 'base64', 'text/calendar; charset=utf-8; method=PUBLISH' );
			} catch ( Exception $e ) {
				// The email goes without its calendar file.
				unset( $e );
			}
		}
	}

	/**
	 * An event's title as plain text.
	 *
	 * @param int $event_id The event.
	 * @return string
	 */
	private static function title( $event_id ) {
		return self::plain( get_the_title( $event_id ) );
	}

	/**
	 * A title as plain text: without tags, and without the entities WordPress's title
	 * filters write ("&#8217;", "&#038;"), which a plain-text email would show as they are.
	 *
	 * @param string $text A title, as WordPress gives it.
	 * @return string
	 */
	private static function plain( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Where an event takes place, as its emails say it: the venue's name, "Online", or
	 * "{venue} and online". Public: an add-on's email says it the same way.
	 *
	 * @param int $event_id The event.
	 * @return string Plain text; '' for an event in person without a venue.
	 */
	public static function place( $event_id ) {
		$venue_id   = (int) get_post_meta( $event_id, '_incalendar_venue_id', true );
		$venue      = InCalendar_Post_Types::VENUE === get_post_type( $venue_id ) ? InCalendar_Views::place( $venue_id ) : null;
		$name       = $venue ? self::plain( $venue['name'] ) : '';
		$attendance = InCalendar_Registration_Meta::attendance( $event_id );
		if ( 'online' === $attendance || ( 'mixed' === $attendance && '' === $name ) ) {
			return __( 'Online', 'incalendar' );
		}
		if ( 'mixed' === $attendance ) {
			/* translators: %s: the venue's name. */
			return sprintf( __( '%s and online', 'incalendar' ), $name );
		}

		return $name;
	}

	/**
	 * An online event's join link and instructions, for the people registered. Public: an
	 * add-on's email to them carries it the same way.
	 *
	 * @param int $event_id The event.
	 * @return array|null 'url' and 'notes'; null for an event in person or without a link.
	 */
	public static function join( $event_id ) {
		$url = InCalendar_Registration_Meta::join_url( $event_id );
		if ( ! InCalendar_Registration_Meta::is_online( $event_id ) || '' === $url ) {
			return null;
		}

		return array(
			'url'   => $url,
			'notes' => InCalendar_Registration_Meta::join_notes( $event_id ),
		);
	}

	/**
	 * A date as the emails show it, with an online event's time zone.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's start, site time; '' for the whole series.
	 * @return string
	 */
	private static function date_label( $event_id, $key ) {
		$date = '' === $key ? null : InCalendar_Registration_Dates::occurrence( $event_id, $key );

		return InCalendar_Registration_Meta::date_label( $event_id, $key, $date ? (bool) $date->all_day : false );
	}

	/**
	 * The names of seats.
	 *
	 * @param object[] $attendees The seats.
	 * @return string[]
	 */
	private static function names( array $attendees ) {
		$names = array();
		foreach ( $attendees as $attendee ) {
			if ( '' !== (string) $attendee->name ) {
				$names[] = (string) $attendee->name;
			}
		}

		return $names;
	}
}
