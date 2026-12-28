<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * iCalendar (.ics) export: whole-calendar feed or a single event file.
 */
class InCalendar_Ical {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ) );
	}

	public static function feed_url( $event_id = 0 ) {
		$args = array( 'incalendar_ical' => 1 );
		if ( $event_id ) {
			// NOT 'incalendar_event': the public post type claims that query var, so
			// WordPress would route ?incalendar_event=123 to a (404) post query and
			// the canonical redirect could eat the request before we serve.
			$args['incalendar_ical_event'] = (int) $event_id;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * "Add this event" links for the popular calendar services, plus the
	 * plain .ics download.
	 *
	 * @param int $event_id Event post ID.
	 * @return array[] Rows of ['label' => …, 'url' => …, 'external' => bool].
	 */
	public static function single_links( $event_id ) {
		$occ = InCalendar_Query::next_occurrence( $event_id );
		if ( ! $occ ) {
			return array();
		}

		$tz      = wp_timezone();
		$all_day = ! empty( $occ->all_day );

		try {
			$start = new DateTimeImmutable( $occ->start_dt, $tz );
			$end   = new DateTimeImmutable( $occ->end_dt, $tz );
		} catch ( Exception $e ) {
			return array();
		}

		if ( $all_day ) {
			// All-day ranges use date-only stamps; the end date is exclusive.
			$g_dates = $start->format( 'Ymd' ) . '/' . $end->modify( '+1 day' )->format( 'Ymd' );
			$o_start = $start->format( 'Y-m-d' );
			$o_end   = $end->modify( '+1 day' )->format( 'Y-m-d' );
		} else {
			$utc     = new DateTimeZone( 'UTC' );
			$g_dates = $start->setTimezone( $utc )->format( 'Ymd\THis\Z' ) . '/' . $end->setTimezone( $utc )->format( 'Ymd\THis\Z' );
			$o_start = $start->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
			$o_end   = $end->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
		}

		$title    = self::summary( get_the_title( $event_id ), InCalendar_Event_Flags::status( $event_id ) );
		// A password-protected event's excerpt is what the password guards: its address says the rest.
		$details  = post_password_required( $event_id ) ? '' : wp_strip_all_tags( get_post_field( 'post_excerpt', $event_id ) );
		$details  = $details ? $details : get_permalink( $event_id );
		$venue_id = (int) get_post_meta( $event_id, '_incalendar_venue_id', true );
		$venue    = InCalendar_Views::place( $venue_id );
		// A venue the visitor may not see gives its name only.
		$location = $venue ? trim( $venue['name'] . ( $venue['open'] ? ', ' . InCalendar_Geo::address( $venue_id ) : '' ), ', ' ) : '';

		$outlook = array(
			'path'     => '/calendar/action/compose',
			'rru'      => 'addevent',
			'subject'  => $title,
			'startdt'  => $o_start,
			'enddt'    => $o_end,
			'body'     => $details,
			'location' => $location,
			'allday'   => $all_day ? 'true' : 'false',
		);

		return array(
			array(
				'label'    => __( 'Google Calendar', 'incalendar' ),
				'url'      => add_query_arg(
					array_map(
						'rawurlencode',
						array(
							'action'   => 'TEMPLATE',
							'text'     => $title,
							'dates'    => $g_dates,
							'details'  => $details,
							'location' => $location,
						)
					),
					'https://calendar.google.com/calendar/render'
				),
				'external' => true,
			),
			array(
				'label'    => __( 'Apple Calendar / iCal (.ics)', 'incalendar' ),
				'url'      => self::feed_url( $event_id ),
				'external' => false,
			),
			array(
				'label'    => __( 'Outlook 365', 'incalendar' ),
				'url'      => add_query_arg( array_map( 'rawurlencode', $outlook ), 'https://outlook.office.com/calendar/0/deeplink/compose' ),
				'external' => true,
			),
			array(
				'label'    => __( 'Outlook Live', 'incalendar' ),
				'url'      => add_query_arg( array_map( 'rawurlencode', $outlook ), 'https://outlook.live.com/calendar/0/deeplink/compose' ),
				'external' => true,
			),
			array(
				'label'    => __( 'Yahoo Calendar', 'incalendar' ),
				'url'      => add_query_arg(
					array_map(
						'rawurlencode',
						array(
							'v'      => '60',
							'title'  => $title,
							'st'     => $all_day ? $start->format( 'Ymd' ) : $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ),
							'et'     => $all_day ? $end->modify( '+1 day' )->format( 'Ymd' ) : $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ),
							'desc'   => $details,
							'in_loc' => $location,
						)
					),
					'https://calendar.yahoo.com/'
				),
				'external' => true,
			),
		);
	}

	/**
	 * "Subscribe to this calendar" links — a live webcal subscription for
	 * services that support it, plus the .ics download.
	 *
	 * @return array[]
	 */
	public static function subscribe_links() {
		$feed   = self::feed_url();
		$webcal = preg_replace( '#^https?#', 'webcal', $feed );
		$name   = get_bloginfo( 'name' ) . ' ' . __( 'Events', 'incalendar' );

		return array(
			array(
				'label'    => __( 'Google Calendar', 'incalendar' ),
				'url'      => 'https://calendar.google.com/calendar/r?cid=' . rawurlencode( $webcal ),
				'external' => true,
			),
			array(
				'label'    => __( 'Apple Calendar', 'incalendar' ),
				'url'      => $webcal,
				'external' => false,
			),
			array(
				'label'    => __( 'Outlook 365', 'incalendar' ),
				'url'      => 'https://outlook.office.com/calendar/0/addfromweb?url=' . rawurlencode( $webcal ) . '&name=' . rawurlencode( $name ),
				'external' => true,
			),
			array(
				'label'    => __( 'Outlook Live', 'incalendar' ),
				'url'      => 'https://outlook.live.com/calendar/0/addfromweb?url=' . rawurlencode( $webcal ) . '&name=' . rawurlencode( $name ),
				'external' => true,
			),
			array(
				'label'    => __( 'Download .ics file', 'incalendar' ),
				'url'      => $feed,
				'external' => false,
			),
		);
	}

	/**
	 * Dropdown of calendar links. details/summary, so it opens and closes
	 * with no JavaScript at all; frontend.js only adds close-on-outside-click.
	 *
	 * @param array  $links Rows from single_links()/subscribe_links().
	 * @param string $label Button label.
	 * @return string
	 */
	public static function dropdown( $links, $label ) {
		if ( ! $links ) {
			return '';
		}
		$html  = '<details class="incalendar-cal-menu">';
		$html .= '<summary class="incalendar-ical-btn">'
			. '<svg class="incalendar-detail-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>'
			. esc_html( $label ) . ' <span class="incalendar-cal-caret" aria-hidden="true">&#9662;</span></summary>';
		$html .= '<ul class="incalendar-cal-options">';
		foreach ( $links as $link ) {
			$target = ! empty( $link['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : '';
			$html  .= '<li><a href="' . esc_url( $link['url'] ) . '"' . $target . '>' . esc_html( $link['label'] ) . '</a></li>';
		}
		$html .= '</ul></details>';
		return $html;
	}

	/**
	 * An event's title as calendars show it: plain text, and for a canceled or
	 * postponed event prefixed with its status, so a calendar that ignores STATUS says it too.
	 *
	 * @param string $title  The title, as get_the_title() gives it.
	 * @param string $status 'scheduled', 'canceled' or 'postponed'.
	 * @return string
	 */
	public static function summary( $title, $status ) {
		$title = trim( html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( 'canceled' === $status ) {
			/* translators: %s: event title. */
			return sprintf( __( 'Canceled: %s', 'incalendar' ), $title );
		}
		if ( 'postponed' === $status ) {
			/* translators: %s: event title. */
			return sprintf( __( 'Postponed: %s', 'incalendar' ), $title );
		}

		return $title;
	}

	/**
	 * The STATUS line of an event: CANCELLED for a canceled one. RFC 5545 has no
	 * postponed status, so a postponed event has none.
	 *
	 * @param string $status 'scheduled', 'canceled' or 'postponed'.
	 * @return string '' when there is no line.
	 */
	public static function status_line( $status ) {
		return 'canceled' === $status ? 'STATUS:CANCELLED' : '';
	}

	/**
	 * Serves the iCal feed (?incalendar_ical=1) or one event's .ics file (&incalendar_ical_event={id})
	 * while iCal is on in Events → Settings, and stops the request. Action
	 * template_redirect. Neither ever holds an online event's join link.
	 */
	public static function maybe_serve() {
		if ( empty( $_GET['incalendar_ical'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only feed.
			return;
		}
		if ( ! incalendar_get_setting( 'enable_ical' ) ) {
			return;
		}

		$event_id = isset( $_GET['incalendar_ical_event'] ) ? absint( wp_unslash( $_GET['incalendar_ical_event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $event_id ) {
			$post = get_post( $event_id );
			if ( ! $post || InCalendar_Post_Types::EVENT !== $post->post_type || 'publish' !== $post->post_status ) {
				return; // Never leak drafts/private events through the feed.
			}
			// Every occurrence, so recurring series import completely.
			$rows = InCalendar_Query::occurrences( $event_id );
		} else {
			$rows = InCalendar_Query::upcoming( 100 );
		}

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="events.ics"' );
		echo self::calendar( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput -- plain-text calendar body, values escaped via self::text().
		exit;
	}

	/**
	 * A calendar (RFC 5545) of occurrences: the feed's, one event's file, and the .ics a
	 * registration's confirmation attaches. Only that confirmation passes $join, the join
	 * link and instructions of an online event, which then go in the event's description
	 * and, for an event without a venue, its location.
	 *
	 * @param object[] $rows Occurrences: event_id, start_dt, end_dt (site time) and all_day.
	 * @param array    $join Join link and instructions by event ID, each 'url' and 'notes'.
	 * @return string The calendar, its lines folded and joined by CRLF.
	 */
	public static function calendar( array $rows, array $join = array() ) {
		$tz    = wp_timezone();
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//inCalendar//EN',
			'CALSCALE:GREGORIAN',
			'X-WR-CALNAME:' . self::text( get_bloginfo( 'name' ) . ' ' . __( 'Events', 'incalendar' ) ),
		);

		foreach ( $rows as $row ) {
			$eid   = (int) $row->event_id;
			$start = new DateTime( $row->start_dt, $tz );
			$end   = new DateTime( $row->end_dt, $tz );
			$start->setTimezone( new DateTimeZone( 'UTC' ) );
			$end->setTimezone( new DateTimeZone( 'UTC' ) );

			$status = InCalendar_Event_Flags::status( $eid );

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:incalendar-' . $eid . '-' . md5( $row->start_dt ) . '@' . wp_parse_url( home_url(), PHP_URL_HOST );
			$lines[] = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' );
			if ( ! empty( $row->all_day ) ) {
				$lines[] = 'DTSTART;VALUE=DATE:' . substr( str_replace( '-', '', $row->start_dt ), 0, 8 );
				$lines[] = 'DTEND;VALUE=DATE:' . gmdate( 'Ymd', strtotime( substr( $row->end_dt, 0, 10 ) . ' +1 day' ) );
			} else {
				$lines[] = 'DTSTART:' . $start->format( 'Ymd\THis\Z' );
				$lines[] = 'DTEND:' . $end->format( 'Ymd\THis\Z' );
			}
			if ( '' !== self::status_line( $status ) ) {
				$lines[] = self::status_line( $status );
			}
			$lines[] = 'SUMMARY:' . self::text( self::summary( get_the_title( $eid ), $status ) );
			$description = wp_strip_all_tags( get_the_excerpt( $eid ) );
			if ( ! empty( $join[ $eid ]['url'] ) ) {
				/* translators: %s: the address that opens an online event. */
				$description = trim( $description . "\n\n" . sprintf( __( 'Join: %s', 'incalendar' ), $join[ $eid ]['url'] ) . ( empty( $join[ $eid ]['notes'] ) ? '' : "\n" . $join[ $eid ]['notes'] ) );
			}
			$lines[] = 'DESCRIPTION:' . self::text( $description );
			$lines[] = 'URL:' . esc_url_raw( get_permalink( $eid ) );

			$venue_id = (int) get_post_meta( $eid, '_incalendar_venue_id', true );
			$venue    = InCalendar_Views::place( $venue_id );
			if ( $venue ) {
				// A venue the visitor may not see gives its name only.
				$location = $venue['open'] ? array_filter(
					array(
						$venue['name'],
						get_post_meta( $venue_id, '_incalendar_venue_address', true ),
						get_post_meta( $venue_id, '_incalendar_venue_city', true ),
						get_post_meta( $venue_id, '_incalendar_venue_state', true ),
					)
				) : array( $venue['name'] );
				$lines[] = 'LOCATION:' . self::text( implode( ', ', $location ) );
			}
			if ( ! $venue && ! empty( $join[ $eid ]['url'] ) ) {
				$lines[] = 'LOCATION:' . self::text( $join[ $eid ]['url'] );
			}
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", array_map( array( __CLASS__, 'fold' ), $lines ) );
	}

	/** Escape text per RFC 5545. */
	protected static function text( $value ) {
		return str_replace(
			array( '\\', ';', ',', "\r\n", "\n" ),
			array( '\\\\', '\;', '\,', '\n', '\n' ),
			(string) $value
		);
	}

	/** Fold lines longer than 75 octets per RFC 5545. */
	protected static function fold( $line ) {
		$out = '';
		while ( strlen( $line ) > 73 ) {
			$out .= substr( $line, 0, 73 ) . "\r\n ";
			$line = substr( $line, 73 );
		}
		return $out . $line;
	}
}
