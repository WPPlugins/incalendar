<?php
/**
 * Registrations in WordPress's privacy tools, and their daily cleanup.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The personal data of registrations: an exporter and an eraser for Tools →
 * Export Personal Data and Erase Personal Data, which find a person by email,
 * and the daily cleanup (InCalendar_Install::CLEANUP_HOOK) that removes a
 * registration's IP address and browser details after 30 days and, when
 * Events → Settings → Registration says so, anonymizes the registrations of
 * events that ended that many months ago.
 *
 * Erasing and anonymizing keep every row and every seat taken: an event's
 * counts stay right, and only what identifies a person goes. The outbox loses
 * the address and the error of the emails written to them, and the emails
 * not sent yet.
 *
 * What an add-on keeps of those registrations is its own to export, and to tell
 * WordPress about when they are erased (filter incalendar_privacy_erase).
 */
class InCalendar_Registration_Privacy {

	/** The key of the exporter and the eraser. */
	const KEY = 'incalendar-registrations';

	/** How many rows a page of the export, or a pass of the eraser, reads of each table. */
	const PER_PAGE = 100;

	/** How many registrations one cleanup anonymizes at most. */
	const ANONYMIZE_BATCH = 200;

	/** Days a registration keeps the IP address and browser details it was sent with. */
	const KEEP_IP_DAYS = 30;

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( InCalendar_Install::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Offers the registrations to Tools → Export Personal Data. Filter
	 * wp_privacy_personal_data_exporters.
	 *
	 * @param array $exporters The exporters, by key.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters              = (array) $exporters;
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'inCalendar registrations', 'incalendar' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Offers the registrations to Tools → Erase Personal Data. Filter
	 * wp_privacy_personal_data_erasers.
	 *
	 * @param array $erasers The erasers, by key.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers              = (array) $erasers;
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'inCalendar registrations', 'incalendar' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * The registrations made with an email address and the seats that carry it, a page
	 * of each at a time: what WordPress puts in the person's export file.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  The page, from 1.
	 * @return array 'data' (the items) and 'done' (whether this was the last page).
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$email = trim( (string) $email );
		if ( '' === $email || ! InCalendar_Install::registrations_ready() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$offset = ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table; personal data is read fresh.
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_registrations WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, self::PER_PAGE, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table; personal data is read fresh.
		$seats = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}incalendar_attendees WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, self::PER_PAGE, $offset ) );
		$found = is_array( $found ) ? $found : array();
		$seats = is_array( $seats ) ? $seats : array();

		$data = array();
		foreach ( $found as $registration ) {
			$data[] = array(
				'group_id'          => 'incalendar-registrations',
				'group_label'       => __( 'Event registrations', 'incalendar' ),
				'group_description' => __( 'Registrations for events made with your email address.', 'incalendar' ),
				'item_id'           => 'incalendar-registration-' . (int) $registration->id,
				'data'              => array(
					self::field( __( 'Event', 'incalendar' ), get_the_title( (int) $registration->event_id ) ),
					self::field( __( 'Date', 'incalendar' ), self::date_text( $registration ) ),
					self::field( __( 'Name', 'incalendar' ), (string) $registration->name ),
					self::field( __( 'Email', 'incalendar' ), (string) $registration->email ),
					self::field( __( 'Seats', 'incalendar' ), (string) (int) $registration->seats ),
					self::field( __( 'Status', 'incalendar' ), self::status_text( $registration->status ) ),
					self::field( __( 'Registered', 'incalendar' ), $registration->created_at . ' UTC' ),
					self::field( __( 'IP address', 'incalendar' ), (string) $registration->ip ),
					self::field( __( 'User agent', 'incalendar' ), (string) $registration->user_agent ),
				),
			);
		}
		foreach ( $seats as $attendee ) {
			$checked = empty( $attendee->checked_in_at ) ? __( 'No', 'incalendar' ) : $attendee->checked_in_at . ' UTC';
			$data[]  = array(
				'group_id'          => 'incalendar-attendees',
				'group_label'       => __( 'Event seats', 'incalendar' ),
				'group_description' => __( 'Seats of event registrations that carry your email address.', 'incalendar' ),
				'item_id'           => 'incalendar-attendee-' . (int) $attendee->id,
				'data'              => array(
					self::field( __( 'Event', 'incalendar' ), get_the_title( (int) $attendee->event_id ) ),
					self::field( __( 'Date', 'incalendar' ), self::date_text( $attendee ) ),
					self::field( __( 'Name', 'incalendar' ), (string) $attendee->name ),
					self::field( __( 'Email', 'incalendar' ), (string) $attendee->email ),
					self::field( __( 'Status', 'incalendar' ), self::status_text( $attendee->status ) ),
					self::field( __( 'Checked in', 'incalendar' ), $checked ),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $found ) < self::PER_PAGE && count( $seats ) < self::PER_PAGE,
		);
	}

	/**
	 * Erases a person's data from the registrations, a batch at a time: each
	 * registration made with the email loses it, its IP address, browser details
	 * and link, and its name and its seats without an email read "Deleted"; each
	 * seat with the email loses it and reads "Deleted"; the outbox forgets the
	 * address and the errors of those registrations and of that address, and
	 * drops the emails not sent yet. The seats stay taken. Erased rows no longer
	 * match, so every pass reads the first batch left.
	 *
	 * What an add-on keeps of those registrations, it tells WordPress about through
	 * the filter incalendar_privacy_erase, whose answer is the result when it has the
	 * result's shape.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  The pass, from 1; unused.
	 * @return array 'items_removed', 'items_retained', 'messages' and 'done', as WordPress reads them.
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$email  = trim( (string) $email );
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( '' === $email || ! InCalendar_Install::registrations_ready() ) {
			return $result;
		}
		$deleted = self::erased_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table; personal data is read fresh.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}incalendar_registrations WHERE email = %s ORDER BY id ASC LIMIT %d", $email, self::PER_PAGE ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table; personal data is read fresh.
		$seat_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}incalendar_attendees WHERE email = %s ORDER BY id ASC LIMIT %d", $email, self::PER_PAGE ) ) );

		if ( $ids ) {
			$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $in holds one placeholder per ID.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET name = %s, email = '', ip = '', user_agent = '', token_hash = '' WHERE id IN ({$in})", array_merge( array( $deleted ), $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $in holds one placeholder per ID.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET name = %s WHERE registration_id IN ({$in}) AND email = ''", array_merge( array( $deleted ), $ids ) ) );
		}
		if ( $seat_ids ) {
			$in = implode( ', ', array_fill( 0, count( $seat_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $in holds one placeholder per ID.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET name = %s, email = '' WHERE id IN ({$in})", array_merge( array( $deleted ), $seat_ids ) ) );
		}

		// The outbox: the emails of those registrations, and to that address.
		if ( $ids ) {
			$where  = 'registration_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') OR recipient = %s';
			$params = array_merge( $ids, array( $email ) );
		} else {
			$where  = 'recipient = %s';
			$params = array( $email );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only.
		$unsent = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_email_outbox WHERE status IN ( 'queued', 'sending', 'failed' ) AND ( {$where} )", $params ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only.
		$sent = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET recipient = '', last_error = '' WHERE {$where}", $params ) );

		$result['items_removed'] = $ids || $seat_ids || (int) $unsent > 0 || (int) $sent > 0;
		$result['done']          = count( $ids ) < self::PER_PAGE && count( $seat_ids ) < self::PER_PAGE;

		/**
		 * Filters what the eraser tells WordPress of a pass: an add-on says what it keeps of
		 * the registrations just erased, and why.
		 *
		 * @param array  $result           'items_removed', 'items_retained', 'messages' and 'done'.
		 * @param int[]  $registration_ids The registrations this pass erased.
		 * @param string $email            The person's email address.
		 */
		$answer = apply_filters( 'incalendar_privacy_erase', $result, $ids, $email );
		if (
			is_array( $answer )
			&& isset( $answer['items_removed'], $answer['items_retained'], $answer['messages'], $answer['done'] )
			&& is_bool( $answer['items_removed'] )
			&& is_bool( $answer['items_retained'] )
			&& is_array( $answer['messages'] )
			&& is_bool( $answer['done'] )
		) {
			$result = $answer;
		}

		return $result;
	}

	/**
	 * The daily cleanup (InCalendar_Install::CLEANUP_HOOK): the IP address and browser
	 * details of registrations made more than 30 days ago go, and, with "Anonymize
	 * registrations" set to a number of months, the registrations whose date (or
	 * the last date of their series) ended that long ago are anonymized, a batch
	 * a run. The candidates are read by their key, the date's start in site time;
	 * each one's end is then checked in PHP, as a date may last days. A series
	 * with no dates left (an event in the trash) is no candidate: when it ends is
	 * not known, and its rows, read and passed over every day, would take the
	 * batch from the others.
	 */
	public static function cleanup() {
		global $wpdb;
		if ( ! InCalendar_Install::registrations_ready() ) {
			return;
		}
		$now = InCalendar_Registration_Dates::now();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET ip = '', user_agent = '' WHERE created_at < %s AND ( ip <> '' OR user_agent <> '' )", gmdate( 'Y-m-d H:i:s', $now - self::KEEP_IP_DAYS * DAY_IN_SECONDS ) ) );

		$months = (int) incalendar_get_setting( 'registration_anonymize_months' );
		if ( $months <= 0 ) {
			return;
		}
		$cutoff  = ( new DateTimeImmutable( '@' . $now ) )->modify( '-' . $months . ' months' )->getTimestamp();
		$site    = InCalendar_Registration_Dates::to_site( $cutoff );
		$deleted = self::erased_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own tables.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id, r.event_id, r.occurrence_key FROM {$wpdb->prefix}incalendar_registrations r WHERE ( r.email <> '' OR r.name <> %s OR EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_attendees a WHERE a.registration_id = r.id AND ( a.email <> '' OR a.name <> %s ) ) ) AND ( ( r.occurrence_key <> '' AND r.occurrence_key < %s ) OR ( r.occurrence_key = '' AND EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_occurrences d WHERE d.event_id = r.event_id ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_occurrences o WHERE o.event_id = r.event_id AND o.end_dt >= %s ) ) ) ORDER BY r.id ASC LIMIT %d", $deleted, $deleted, $site, $site, self::ANONYMIZE_BATCH ) );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$ends = InCalendar_Registration_Dates::ends_at( (int) $row->event_id, (string) $row->occurrence_key );
			if ( $ends > 0 && $ends < $cutoff ) {
				self::anonymize( (int) $row->id );
			}
		}
	}

	/**
	 * Anonymizes a registration, as erasing does for every one of its seats: the
	 * names read "Deleted", the emails, the IP address, the browser details and
	 * the link go, the outbox forgets them and drops what it had not sent. The
	 * seats stay taken.
	 *
	 * @param int $registration_id The registration.
	 * @return bool False when the database refused the registration's change.
	 */
	public static function anonymize( $registration_id ) {
		global $wpdb;
		$registration_id = (int) $registration_id;
		$deleted         = self::erased_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own tables.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_registrations SET name = %s, email = '', ip = '', user_agent = '', token_hash = '' WHERE id = %d", $deleted, $registration_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_attendees SET name = %s, email = '' WHERE registration_id = %d", $deleted, $registration_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}incalendar_email_outbox WHERE registration_id = %d AND status IN ( 'queued', 'sending', 'failed' )", $registration_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}incalendar_email_outbox SET recipient = '', last_error = '' WHERE registration_id = %d", $registration_id ) );
		// phpcs:enable

		return false !== $done;
	}

	/**
	 * What an erased or anonymized name reads.
	 *
	 * @return string
	 */
	public static function erased_name() {
		return __( 'Deleted', 'incalendar' );
	}

	/**
	 * A field of an exported item.
	 *
	 * @param string $name  The field's name.
	 * @param string $value Its value.
	 * @return array
	 */
	private static function field( $name, $value ) {
		return array(
			'name'  => $name,
			'value' => (string) $value,
		);
	}

	/**
	 * The date a registration or a seat is for, as the site writes it: the date and
	 * time, or the dates of the whole series.
	 *
	 * @param object $row A registration or an attendee, with event_id and occurrence_key.
	 * @return string
	 */
	private static function date_text( $row ) {
		$key = (string) $row->occurrence_key;

		return '' === $key ? InCalendar_Registration_Dates::series_label( (int) $row->event_id ) : InCalendar_Registration_Dates::label( $key );
	}

	/**
	 * A status in words.
	 *
	 * @param string $status 'confirmed', 'canceled', 'spam', 'pending_payment' or 'unpaid'.
	 * @return string
	 */
	private static function status_text( $status ) {
		$labels = array(
			'confirmed'       => __( 'Confirmed', 'incalendar' ),
			'canceled'        => __( 'Canceled', 'incalendar' ),
			'spam'            => __( 'Spam', 'incalendar' ),
			'pending_payment' => __( 'Waiting for payment', 'incalendar' ),
			'unpaid'          => __( 'Not paid', 'incalendar' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}
}
