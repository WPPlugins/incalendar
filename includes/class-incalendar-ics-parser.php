<?php
/**
 * Reads an iCal calendar (.ics) into import items: the events of a Google, Outlook
 * or Apple calendar, of The Events Calendar's export, or of anything else that
 * writes RFC 5545. Pure: it reads the text it is given and nothing else.
 *
 * @package InCalendar
 */

defined( 'ABSPATH' ) || exit;

class InCalendar_Ics_Parser {

	/**
	 * The most events a calendar is read for, and the most bytes of one of its lines.
	 * A calendar is written by someone else: whatever it holds, reading it ends.
	 */
	const MAX_EVENTS = 20000;
	const MAX_LINE   = 200000;

	/**
	 * Whether the calendar being read had more events than MAX_EVENTS.
	 *
	 * @var bool
	 */
	private static $truncated = false;

	// The Windows names Outlook and Exchange write in TZID, to the IANA zone each stands for.
	const WINDOWS_ZONES = array(
		'Dateline Standard Time'          => 'Etc/GMT+12',
		'UTC-11'                          => 'Etc/GMT+11',
		'Hawaiian Standard Time'          => 'Pacific/Honolulu',
		'Alaskan Standard Time'           => 'America/Anchorage',
		'Pacific Standard Time'           => 'America/Los_Angeles',
		'Pacific Standard Time (Mexico)'  => 'America/Tijuana',
		'US Mountain Standard Time'       => 'America/Phoenix',
		'Mountain Standard Time'          => 'America/Denver',
		'Mountain Standard Time (Mexico)' => 'America/Mazatlan',
		'Central America Standard Time'   => 'America/Guatemala',
		'Central Standard Time'           => 'America/Chicago',
		'Central Standard Time (Mexico)'  => 'America/Mexico_City',
		'Canada Central Standard Time'    => 'America/Regina',
		'SA Pacific Standard Time'        => 'America/Bogota',
		'Eastern Standard Time'           => 'America/New_York',
		'Eastern Standard Time (Mexico)'  => 'America/Cancun',
		'US Eastern Standard Time'        => 'America/Indianapolis',
		'Venezuela Standard Time'         => 'America/Caracas',
		'Atlantic Standard Time'          => 'America/Halifax',
		'SA Western Standard Time'        => 'America/La_Paz',
		'Pacific SA Standard Time'        => 'America/Santiago',
		'Paraguay Standard Time'          => 'America/Asuncion',
		'Newfoundland Standard Time'      => 'America/St_Johns',
		'E. South America Standard Time'  => 'America/Sao_Paulo',
		'Argentina Standard Time'         => 'America/Argentina/Buenos_Aires',
		'SA Eastern Standard Time'        => 'America/Cayenne',
		'Montevideo Standard Time'        => 'America/Montevideo',
		'Greenland Standard Time'         => 'America/Godthab',
		'UTC-02'                          => 'Etc/GMT+2',
		'Azores Standard Time'            => 'Atlantic/Azores',
		'Cape Verde Standard Time'        => 'Atlantic/Cape_Verde',
		'UTC'                             => 'UTC',
		'Coordinated Universal Time'      => 'UTC',
		'GMT Standard Time'               => 'Europe/London',
		'Greenwich Standard Time'         => 'Atlantic/Reykjavik',
		'Morocco Standard Time'           => 'Africa/Casablanca',
		'W. Europe Standard Time'         => 'Europe/Berlin',
		'Central Europe Standard Time'    => 'Europe/Budapest',
		'Romance Standard Time'           => 'Europe/Paris',
		'Central European Standard Time'  => 'Europe/Warsaw',
		'W. Central Africa Standard Time' => 'Africa/Lagos',
		'GTB Standard Time'               => 'Europe/Bucharest',
		'E. Europe Standard Time'         => 'Europe/Chisinau',
		'FLE Standard Time'               => 'Europe/Kiev',
		'Middle East Standard Time'       => 'Asia/Beirut',
		'Egypt Standard Time'             => 'Africa/Cairo',
		'Israel Standard Time'            => 'Asia/Jerusalem',
		'South Africa Standard Time'      => 'Africa/Johannesburg',
		'Turkey Standard Time'            => 'Europe/Istanbul',
		'Arab Standard Time'              => 'Asia/Riyadh',
		'Arabic Standard Time'            => 'Asia/Baghdad',
		'E. Africa Standard Time'         => 'Africa/Nairobi',
		'Russian Standard Time'           => 'Europe/Moscow',
		'Iran Standard Time'              => 'Asia/Tehran',
		'Arabian Standard Time'           => 'Asia/Dubai',
		'Afghanistan Standard Time'       => 'Asia/Kabul',
		'Pakistan Standard Time'          => 'Asia/Karachi',
		'West Asia Standard Time'         => 'Asia/Tashkent',
		'India Standard Time'             => 'Asia/Kolkata',
		'Sri Lanka Standard Time'         => 'Asia/Colombo',
		'Nepal Standard Time'             => 'Asia/Kathmandu',
		'Bangladesh Standard Time'        => 'Asia/Dhaka',
		'Myanmar Standard Time'           => 'Asia/Yangon',
		'SE Asia Standard Time'           => 'Asia/Bangkok',
		'China Standard Time'             => 'Asia/Shanghai',
		'Singapore Standard Time'         => 'Asia/Singapore',
		'Taipei Standard Time'            => 'Asia/Taipei',
		'W. Australia Standard Time'      => 'Australia/Perth',
		'Tokyo Standard Time'             => 'Asia/Tokyo',
		'Korea Standard Time'             => 'Asia/Seoul',
		'Cen. Australia Standard Time'    => 'Australia/Adelaide',
		'AUS Central Standard Time'       => 'Australia/Darwin',
		'E. Australia Standard Time'      => 'Australia/Brisbane',
		'AUS Eastern Standard Time'       => 'Australia/Sydney',
		'Tasmania Standard Time'          => 'Australia/Hobart',
		'West Pacific Standard Time'      => 'Pacific/Port_Moresby',
		'Central Pacific Standard Time'   => 'Pacific/Guadalcanal',
		'New Zealand Standard Time'       => 'Pacific/Auckland',
		'Fiji Standard Time'              => 'Pacific/Fiji',
		'Tonga Standard Time'             => 'Pacific/Tongatapu',
	);

	// iCal's weekday codes to ISO weekday numbers, as InCalendar_Recurrence keeps them.
	const WEEKDAYS = array(
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
		'SU' => 7,
	);

	/**
	 * Reads an iCal calendar into import items.
	 *
	 * An event changed for one of its dates (RECURRENCE-ID) is not an item of its
	 * own: a cancelled date leaves the series, another change is a note on it. An
	 * event that cannot be an item is an error line that names it.
	 *
	 * @param string $ics The calendar's text.
	 * @return array { items: array[] normalized items, errors: string[], meta: { name, timezone, events } }
	 */
	public static function parse( $ics ) {
		self::$truncated = false;
		$result          = array(
			'items'  => array(),
			'errors' => array(),
			'meta'   => array(
				'name'     => '',
				'timezone' => '',
				'events'   => 0,
			),
		);

		$ics = (string) $ics;
		if ( 0 === strpos( $ics, "\xEF\xBB\xBF" ) ) {
			$ics = substr( $ics, 3 );
		}
		if ( ! preg_match( '/^[ \t]*BEGIN:VCALENDAR[ \t]*\r*$/mi', $ics ) ) {
			$result['errors'][] = __( 'This is not an iCal calendar: it has no BEGIN:VCALENDAR.', 'incalendar' );
			return $result;
		}

		$tree = self::components( self::lines( $ics ) );
		if ( self::$truncated ) {
			$result['errors'][] = sprintf(
				/* translators: %s: the most events a calendar is read for */
				__( 'The calendar has more than %s events; the rest were not read.', 'incalendar' ),
				number_format_i18n( self::MAX_EVENTS )
			);
		}
		$result['meta']['name']     = self::text( self::value( $tree['calendar'], 'X-WR-CALNAME' ) );
		$result['meta']['timezone'] = trim( self::value( $tree['calendar'], 'X-WR-TIMEZONE' ) );
		$result['meta']['events']   = count( $tree['events'] );

		$context = array(
			'calendar_zone' => self::iana( $result['meta']['timezone'] ),
			'timezones'     => $tree['timezones'],
		);

		// The series and single events by UID, the changed dates apart.
		$masters   = array();
		$overrides = array();
		$numbered  = 0;
		foreach ( $tree['events'] as $props ) {
			++$numbered;
			$uid = trim( self::value( $props, 'UID' ) );
			if ( null !== self::first( $props, 'RECURRENCE-ID' ) && '' !== $uid ) {
				$overrides[] = $props;
				continue;
			}
			$key = '' === $uid ? '#' . $numbered : $uid;
			if ( isset( $masters[ $key ] ) && (int) self::value( $masters[ $key ], 'SEQUENCE' ) > (int) self::value( $props, 'SEQUENCE' ) ) {
				continue; // The same event twice: the later version (SEQUENCE) wins.
			}
			$masters[ $key ] = $props;
		}

		$items = array();
		foreach ( $masters as $key => $props ) {
			$built = self::event( $props, $context );
			if ( is_string( $built ) ) {
				$result['errors'][] = $built;
				continue;
			}
			$items[ $key ] = $built;
		}

		foreach ( $overrides as $props ) {
			$uid = trim( self::value( $props, 'UID' ) );
			if ( isset( $items[ $uid ] ) ) {
				$items[ $uid ] = self::apply_override( $items[ $uid ], $props, $context );
				continue;
			}
			if ( isset( $masters[ $uid ] ) || 'CANCELLED' === strtoupper( trim( self::value( $props, 'STATUS' ) ) ) ) {
				continue; // Its series could not be read, or a cancelled date of a series the feed does not carry.
			}
			// A changed date whose series is not in the feed: an event of its own.
			$built = self::event( $props, $context );
			if ( is_string( $built ) ) {
				$result['errors'][] = $built;
				continue;
			}
			$recurrence   = self::read_date( self::first( $props, 'RECURRENCE-ID' ), $context );
			$built['uid'] = $uid . ( $recurrence ? '/' . substr( self::site( $recurrence ), 0, 10 ) : '' );
			$items[]      = $built;
		}

		foreach ( $items as $item ) {
			$item = InCalendar_Import_Item::normalize( $item );
			if ( InCalendar_Import_Item::valid( $item ) ) {
				$result['items'][] = $item;
			} else {
				/* translators: %s: the event's identifier in the calendar */
				$result['errors'][] = sprintf( __( 'Event "%s": no title.', 'incalendar' ), $item['uid'] );
			}
		}

		return $result;
	}

	/**
	 * The calendar's content lines, unfolded: a line that starts with a space or a tab
	 * continues the one before it. CRLF, LF or CR.
	 *
	 * @param string $ics The calendar's text.
	 * @return string[]
	 */
	protected static function lines( $ics ) {
		$ics   = str_replace( array( "\r\n", "\r" ), "\n", $ics );
		$ics   = str_replace( array( "\n ", "\n\t" ), '', $ics );
		$lines = array();
		foreach ( explode( "\n", $ics ) as $line ) {
			if ( '' !== $line ) {
				// No line is read past MAX_LINE: a calendar, which someone else writes, cannot make one that takes minutes to read.
				$lines[] = InCalendar_Import_Item::clip( $line, self::MAX_LINE );
			}
		}
		return $lines;
	}

	/**
	 * One content line split into its name, its parameters and its value. Quoted
	 * parameter values may hold ':', ';' and ','.
	 *
	 * @param string $line The unfolded line.
	 * @return array|null { name: string upper case, params: array name => value, value: string }, or null for no line.
	 */
	protected static function property( $line ) {
		$length = strlen( $line );
		$name   = '';
		$i      = 0;
		while ( $i < $length && ';' !== $line[ $i ] && ':' !== $line[ $i ] ) {
			$name .= $line[ $i ];
			++$i;
		}
		if ( $i >= $length ) {
			return null;
		}
		$name = strtoupper( trim( $name ) );
		if ( false !== strpos( $name, '.' ) ) {
			$name = substr( $name, strrpos( $name, '.' ) + 1 ); // A group prefix: "item1.X-ABLABEL".
		}

		$params = array();
		while ( $i < $length && ';' === $line[ $i ] ) {
			++$i;
			$key = '';
			while ( $i < $length && '=' !== $line[ $i ] && ';' !== $line[ $i ] && ':' !== $line[ $i ] ) {
				$key .= $line[ $i ];
				++$i;
			}
			$value = '';
			if ( $i < $length && '=' === $line[ $i ] ) {
				++$i;
				$quoted = false;
				while ( $i < $length ) {
					$char = $line[ $i ];
					if ( '"' === $char ) {
						$quoted = ! $quoted;
					} elseif ( ! $quoted && ( ';' === $char || ':' === $char ) ) {
						break;
					} else {
						$value .= $char;
					}
					++$i;
				}
			}
			$params[ strtoupper( trim( $key ) ) ] = self::param_text( $value );
		}

		return array(
			'name'   => $name,
			'params' => $params,
			'value'  => $i < $length ? substr( $line, $i + 1 ) : '',
		);
	}

	/**
	 * The calendar's own properties, its events and its timezone definitions. What
	 * an alarm, a to-do or a timezone holds never mixes with the event around it.
	 *
	 * @param string[] $lines Unfolded lines.
	 * @return array { calendar: array[] properties, events: array[] each an event's properties, timezones: array TZID => definition }
	 */
	protected static function components( array $lines ) {
		$calendar  = array();
		$events    = array();
		$timezones = array();
		$stack     = array();
		$current   = array();
		$zone      = null;
		$part      = null;

		foreach ( $lines as $line ) {
			$prop = self::property( $line );
			if ( null === $prop ) {
				continue;
			}
			if ( 'BEGIN' === $prop['name'] ) {
				$type    = strtoupper( trim( $prop['value'] ) );
				$stack[] = $type;
				if ( 'VEVENT' === $type && 2 === count( $stack ) ) {
					$current = array();
				} elseif ( 'VTIMEZONE' === $type ) {
					$zone = array(
						'tzid'     => '',
						'location' => '',
						'parts'    => array(),
					);
				} elseif ( null !== $zone && ( 'STANDARD' === $type || 'DAYLIGHT' === $type ) ) {
					$part = array( 'type' => $type, 'props' => array() );
				}
				continue;
			}
			if ( 'END' === $prop['name'] ) {
				$type = array_pop( $stack );
				if ( 'VEVENT' === $type && 1 === count( $stack ) ) {
					if ( count( $events ) < self::MAX_EVENTS ) {
						$events[] = $current;
					} else {
						self::$truncated = true;
					}
					$current = array();
				} elseif ( 'VTIMEZONE' === $type && null !== $zone ) {
					if ( '' !== $zone['tzid'] ) {
						$timezones[ $zone['tzid'] ] = $zone;
					}
					$zone = null;
				} elseif ( null !== $part && ( 'STANDARD' === $type || 'DAYLIGHT' === $type ) ) {
					if ( null !== $zone ) {
						$zone['parts'][] = $part;
					}
					$part = null;
				}
				continue;
			}

			$top = end( $stack );
			if ( 'VCALENDAR' === $top && 1 === count( $stack ) ) {
				$calendar[] = $prop;
			} elseif ( 'VEVENT' === $top && 2 === count( $stack ) ) {
				$current[] = $prop;
			} elseif ( 'VTIMEZONE' === $top && null !== $zone ) {
				if ( 'TZID' === $prop['name'] ) {
					$zone['tzid'] = trim( $prop['value'] );
				} elseif ( 'X-LIC-LOCATION' === $prop['name'] ) {
					$zone['location'] = trim( $prop['value'] );
				}
			} elseif ( null !== $part && ( 'STANDARD' === $top || 'DAYLIGHT' === $top ) ) {
				$part['props'][] = $prop;
			}
		}

		return array(
			'calendar'  => $calendar,
			'events'    => $events,
			'timezones' => $timezones,
		);
	}

	/**
	 * One VEVENT as an import item, or the error line that says why it cannot be one.
	 *
	 * @param array $props   The event's properties.
	 * @param array $context The calendar's timezone and timezone definitions.
	 * @return array|string The item (not yet normalized), or an error line.
	 */
	protected static function event( array $props, array $context ) {
		$summary = self::text( self::value( $props, 'SUMMARY' ) );
		$uid     = trim( self::value( $props, 'UID' ) );
		$item    = InCalendar_Import_Item::defaults();
		$notes   = array();

		$start = self::read_date( self::first( $props, 'DTSTART' ), $context );
		if ( null === $start ) {
			$label = '' !== $summary ? $summary : ( '' !== $uid ? $uid : __( 'without a title', 'incalendar' ) );
			/* translators: %s: the event's title, or its identifier in the calendar */
			return sprintf( __( 'Event "%s": no start date.', 'incalendar' ), $label );
		}
		if ( ! $start['known'] ) {
			/* translators: %s: a timezone name as the source wrote it */
			$notes[] = sprintf( __( 'The source gives its times in a timezone inCalendar does not know (%s); they were read in the site\'s timezone.', 'incalendar' ), $start['tzid'] );
		}

		$site_start      = self::site( $start );
		$item['all_day'] = $start['all_day'];
		$item['start']   = $start['all_day'] ? $site_start . ' 00:00:00' : $site_start;
		$item['end']     = self::end( $props, $start, $context );
		$item['title']   = $summary;
		$item['uid']     = '' !== $uid ? $uid : sha1( $summary . '|' . $item['start'] );

		$item['timezone'] = $start['all_day'] ? '' : $start['zone_name'];

		// Repeats.
		$repeat                   = self::recurrence( $props, $start, $item['start'], $context );
		$item['recurrence']       = $repeat['rule'];
		$item['recurrence_lossy'] = $repeat['lossy'];
		$notes                    = array_merge( $notes, $repeat['notes'] );

		// Text.
		$item['description'] = self::text( self::value( $props, 'DESCRIPTION' ) );
		foreach ( self::all( $props, 'X-ALT-DESC' ) as $alt ) {
			if ( isset( $alt['params']['FMTTYPE'] ) && 'text/html' === strtolower( $alt['params']['FMTTYPE'] ) && '' !== trim( $alt['value'] ) ) {
				$item['description'] = self::html_body( self::text( $alt['value'] ) );
				break;
			}
		}

		$url = trim( self::text( self::value( $props, 'URL' ) ) );
		if ( preg_match( '#^https?://#i', $url ) ) {
			$item['url'] = $url;
		}

		if ( 'CANCELLED' === strtoupper( trim( self::value( $props, 'STATUS' ) ) ) ) {
			$item['status'] = 'canceled';
		}

		foreach ( self::all( $props, 'CATEGORIES' ) as $prop ) {
			foreach ( self::split_list( $prop['value'] ) as $name ) {
				$item['categories'][] = self::text( $name );
			}
		}

		$modified = self::value( $props, 'LAST-MODIFIED' );
		if ( '' === trim( $modified ) ) {
			$modified = self::value( $props, 'DTSTAMP' );
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})/', trim( $modified ), $m ) ) {
			$item['modified'] = "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
		}

		$item['image']     = self::image( $props );
		$item['organizer'] = self::organizer( $props );

		// Where.
		$place              = self::place( $props );
		$item['venue']      = $place['venue'];
		$item['attendance'] = $place['attendance'];
		$item['join_url']   = $place['join_url'];

		$item['notes'] = $notes;
		return $item;
	}

	/**
	 * The end of an event in site time: DTEND, else the start plus DURATION, else the
	 * start. An all-day DTEND is exclusive, so the last day is the day before it.
	 *
	 * @param array $props   The event's properties.
	 * @param array $start   The start, as read_date() reads it.
	 * @param array $context The calendar's timezones.
	 * @return string 'Y-m-d H:i:s' in site time.
	 */
	protected static function end( array $props, array $start, array $context ) {
		$end      = self::read_date( self::first( $props, 'DTEND' ), $context );
		$duration = self::duration( self::value( $props, 'DURATION' ) );

		if ( $start['all_day'] ) {
			$first = $start['local'];
			$days  = 0;
			if ( null !== $end ) {
				$days = self::days_between( $first, substr( $end['local'], 0, 10 ) ) - 1;
			} elseif ( null !== $duration ) {
				$days = (int) ceil( $duration / DAY_IN_SECONDS ) - 1;
			}
			$last = gmdate( 'Y-m-d', strtotime( $first . ' 00:00:00 UTC' ) + max( 0, $days ) * DAY_IN_SECONDS );
			return $last . ' 23:59:59';
		}

		if ( null !== $end ) {
			return $end['all_day'] ? $end['local'] . ' 00:00:00' : self::site( $end );
		}
		$site_start = self::site( $start );
		if ( null !== $duration ) {
			$moment = new DateTimeImmutable( $site_start, wp_timezone() );
			return $moment->setTimestamp( $moment->getTimestamp() + $duration )->format( 'Y-m-d H:i:s' );
		}
		return $site_start;
	}

	/**
	 * The event's repeats as an inCalendar rule: its RRULE, its EXDATEs as excluded
	 * dates and its RDATEs as extra ones. What inCalendar cannot follow exactly takes
	 * the closest rule and is reported lossy, with a note that quotes the source's rule.
	 *
	 * @param array  $props      The event's properties.
	 * @param array  $start      The start, as read_date() reads it.
	 * @param string $site_start The start in site time, 'Y-m-d H:i:s'.
	 * @param array  $context    The calendar's timezones.
	 * @return array { rule: array, lossy: bool, notes: string[] }
	 */
	protected static function recurrence( array $props, array $start, $site_start, array $context ) {
		$rule   = InCalendar_Recurrence::rule_defaults();
		$lossy  = false;
		$rrules = self::all( $props, 'RRULE' );

		// How many days the move to site time shifted the start: a weekday in the
		// source may be the next or the previous one on the site.
		$shift = self::days_between( substr( $start['local'], 0, 10 ), substr( $site_start, 0, 10 ) );

		if ( $rrules ) {
			$parts = self::rrule_parts( $rrules[0]['value'] );
			$freq  = isset( $parts['FREQ'] ) ? $parts['FREQ'] : '';
			$lossy = count( $rrules ) > 1 || null !== self::first( $props, 'EXRULE' );

			$map = array(
				'DAILY'    => 'daily',
				'WEEKLY'   => 'weekly',
				'MONTHLY'  => 'monthly',
				'YEARLY'   => 'yearly',
				'HOURLY'   => 'daily',
				'MINUTELY' => 'daily',
				'SECONDLY' => 'daily',
			);
			if ( isset( $map[ $freq ] ) ) {
				$rule['freq'] = $map[ $freq ];
				if ( ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
					$lossy = true;
				}
			} else {
				$lossy = true;
			}
			$rule['interval'] = isset( $parts['INTERVAL'] ) ? max( 1, (int) $parts['INTERVAL'] ) : 1;

			foreach ( array( 'BYWEEKNO', 'BYYEARDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND' ) as $unsupported ) {
				if ( isset( $parts[ $unsupported ] ) ) {
					$lossy = true;
				}
			}

			$byday    = isset( $parts['BYDAY'] ) ? self::byday( $parts['BYDAY'] ) : array();
			$monthday = isset( $parts['BYMONTHDAY'] ) ? array_map( 'intval', explode( ',', $parts['BYMONTHDAY'] ) ) : array();
			$months   = isset( $parts['BYMONTH'] ) ? array_map( 'intval', explode( ',', $parts['BYMONTH'] ) ) : array();
			$setpos   = isset( $parts['BYSETPOS'] ) ? array_map( 'intval', explode( ',', $parts['BYSETPOS'] ) ) : array();
			if ( null === $byday ) {
				$lossy = true;
				$byday = array();
			}
			$source_day   = (int) substr( $start['local'], 8, 2 );
			$source_month = (int) substr( $start['local'], 5, 2 );

			if ( 'DAILY' === $freq && $byday ) {
				// "Every weekday" is a weekly rule on those days.
				if ( 1 === $rule['interval'] && ! self::has_positions( $byday ) ) {
					$rule['freq']     = 'weekly';
					$rule['weekdays'] = self::shift_weekdays( $byday, $shift );
				} else {
					$lossy = true;
				}
			} elseif ( 'WEEKLY' === $freq && $byday ) {
				if ( self::has_positions( $byday ) ) {
					$lossy = true;
				}
				$rule['weekdays'] = self::shift_weekdays( $byday, $shift );
			} elseif ( 'MONTHLY' === $freq ) {
				if ( $byday ) {
					$week = $byday[0]['week'];
					if ( 0 === $week && 1 === count( $setpos ) ) {
						$week   = $setpos[0];
						$setpos = array();
					}
					if ( 1 === count( $byday ) && in_array( $week, array( 1, 2, 3, 4, -1 ), true ) && 0 === $shift && ! $monthday ) {
						$rule['monthday'] = 'position';
						$rule['position'] = array(
							'week' => $week,
							'day'  => $byday[0]['day'],
						);
					} else {
						$lossy = true;
					}
				} elseif ( $monthday && ( count( $monthday ) > 1 || $monthday[0] !== $source_day ) ) {
					$lossy = true;
				}
			} elseif ( 'YEARLY' === $freq ) {
				if ( $byday || ( $monthday && ( count( $monthday ) > 1 || $monthday[0] !== $source_day ) ) || ( $months && ( count( $months ) > 1 || $months[0] !== $source_month ) ) ) {
					$lossy = true;
				}
			} elseif ( $byday ) {
				$lossy = true;
			}
			if ( $setpos || ( $months && 'YEARLY' !== $freq ) || ( $monthday && ! in_array( $freq, array( 'MONTHLY', 'YEARLY' ), true ) ) ) {
				$lossy = true;
			}

			if ( 'none' !== $rule['freq'] ) {
				if ( isset( $parts['UNTIL'] ) ) {
					$until = self::read_date( array( 'name' => 'UNTIL', 'params' => $start['all_day'] || 8 === strlen( $parts['UNTIL'] ) ? array( 'VALUE' => 'DATE' ) : ( 'Z' === substr( $parts['UNTIL'], -1 ) || '' === $start['tzid'] ? array() : array( 'TZID' => $start['tzid'] ) ), 'value' => $parts['UNTIL'] ), $context );
					if ( null !== $until ) {
						$rule['until'] = substr( self::site( $until ), 0, 10 );
					}
				} elseif ( isset( $parts['COUNT'] ) && (int) $parts['COUNT'] > 0 ) {
					$rule['until'] = InCalendar_Recurrence::nth_date( $site_start, $rule, (int) $parts['COUNT'] );
				}
			}
		}

		// No more dates than an item keeps (InCalendar_Import_Item::MAX_DATES): the rest are not even read.
		foreach ( array( 'EXDATE' => 'exclude', 'RDATE' => 'dates' ) as $name => $key ) {
			$listed = array();
			foreach ( self::all( $props, $name ) as $prop ) {
				if ( count( $listed ) >= InCalendar_Import_Item::MAX_DATES ) {
					break;
				}
				foreach ( self::read_dates( $prop, $context ) as $date ) {
					$listed[ substr( self::site( $date ), 0, 10 ) ] = true;
					if ( count( $listed ) >= InCalendar_Import_Item::MAX_DATES ) {
						break;
					}
				}
			}
			$rule[ $key ] = array_keys( $listed );
		}

		$notes = array();
		if ( $lossy ) {
			$quoted = implode(
				' + ',
				array_map(
					function ( $prop ) {
						return trim( $prop['value'] );
					},
					array_merge( $rrules, self::all( $props, 'EXRULE' ) )
				)
			);
			/* translators: %s: the source's repeat rule, as iCal writes it (RRULE) */
			$notes[] = sprintf( __( 'The source repeats it by a rule inCalendar cannot follow exactly, so it repeats by the closest one; check its dates. The source\'s rule: %s', 'incalendar' ), $quoted );
		}

		return array(
			'rule'  => $rule,
			'lossy' => $lossy,
			'notes' => $notes,
		);
	}

	/**
	 * An RRULE's parts, by name in upper case.
	 *
	 * @param string $value The RRULE's value: "FREQ=WEEKLY;BYDAY=MO,WE".
	 * @return array
	 */
	protected static function rrule_parts( $value ) {
		$parts = array();
		foreach ( explode( ';', trim( $value ) ) as $piece ) {
			if ( false === strpos( $piece, '=' ) ) {
				continue;
			}
			list( $key, $part ) = explode( '=', $piece, 2 );
			$parts[ strtoupper( trim( $key ) ) ] = strtoupper( trim( $part ) );
		}
		return $parts;
	}

	/**
	 * The weekdays of a BYDAY, each with its position in the month ("3FR", "-1MO") or 0.
	 *
	 * @param string $value "MO,WE" or "3FR".
	 * @return array[]|null Each { week: int, day: ISO weekday }, or null when one cannot be read.
	 */
	protected static function byday( $value ) {
		$days = array();
		foreach ( explode( ',', $value ) as $piece ) {
			if ( ! preg_match( '/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim( $piece ), $m ) ) {
				return null;
			}
			$days[] = array(
				'week' => '' === $m[1] ? 0 : (int) $m[1],
				'day'  => self::WEEKDAYS[ $m[2] ],
			);
		}
		return $days;
	}

	/**
	 * Whether a BYDAY gives a position to any of its weekdays.
	 *
	 * @param array[] $byday What byday() read.
	 * @return bool
	 */
	protected static function has_positions( array $byday ) {
		foreach ( $byday as $day ) {
			if ( 0 !== $day['week'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The weekdays of a BYDAY, moved by the days site time moved the start, sorted.
	 *
	 * @param array[] $byday What byday() read.
	 * @param int     $shift Days, -1, 0 or 1.
	 * @return int[] ISO weekdays.
	 */
	protected static function shift_weekdays( array $byday, $shift ) {
		$days = array();
		foreach ( $byday as $day ) {
			$days[] = ( ( ( $day['day'] - 1 + $shift ) % 7 ) + 7 ) % 7 + 1;
		}
		$days = array_values( array_unique( $days ) );
		sort( $days );
		return $days;
	}

	/**
	 * A changed date of a series, applied to the series: cancelled, the date leaves
	 * it; otherwise a note says what changed, since inCalendar has no per-date changes.
	 *
	 * @param array $item    The series' item.
	 * @param array $props   The changed date's properties.
	 * @param array $context The calendar's timezones.
	 * @return array The series' item.
	 */
	protected static function apply_override( array $item, array $props, array $context ) {
		$recurrence = self::read_date( self::first( $props, 'RECURRENCE-ID' ), $context );
		if ( null === $recurrence ) {
			return $item;
		}
		$original = self::site( $recurrence );
		$date     = substr( $original, 0, 10 );

		if ( 'CANCELLED' === strtoupper( trim( self::value( $props, 'STATUS' ) ) ) ) {
			if ( count( $item['recurrence']['exclude'] ) < InCalendar_Import_Item::MAX_DATES && ! in_array( $date, $item['recurrence']['exclude'], true ) ) {
				$item['recurrence']['exclude'][] = $date;
			}
			return $item;
		}

		// No more notes than an item keeps: the changed dates past that are not told one by one.
		if ( count( $item['notes'] ) >= InCalendar_Import_Item::MAX_NOTES ) {
			return $item;
		}

		$changes = array();
		$start   = self::read_date( self::first( $props, 'DTSTART' ), $context );
		if ( null !== $start ) {
			$moved = self::site( $start );
			$was   = $recurrence['all_day'] ? $date : $original;
			if ( $start['all_day'] ? $moved !== $date : $moved !== $was ) {
				/* translators: %s: the new date and time */
				$changes[] = sprintf( __( 'it is now on %s', 'incalendar' ), $start['all_day'] ? $moved : substr( $moved, 0, 16 ) );
			}
		}
		$title = self::text( self::value( $props, 'SUMMARY' ) );
		if ( '' !== $title && $title !== $item['title'] ) {
			/* translators: %s: the title the source gave that date */
			$changes[] = sprintf( __( 'its title is "%s"', 'incalendar' ), $title );
		}
		$location = self::text( self::value( $props, 'LOCATION' ) );
		if ( '' !== $location && ( empty( $item['venue']['name'] ) || false === strpos( $location, $item['venue']['name'] ) ) ) {
			/* translators: %s: the place the source gave that date */
			$changes[] = sprintf( __( 'it takes place at %s', 'incalendar' ), $location );
		}
		if ( ! $changes ) {
			$changes[] = __( 'its details', 'incalendar' );
		}

		/* translators: 1: the date of the changed occurrence, 2: what changed, as a list */
		$item['notes'][] = sprintf( __( 'The occurrence of %1$s was changed in the source: %2$s.', 'incalendar' ), $recurrence['all_day'] ? $date : substr( $original, 0, 16 ), implode( '; ', $changes ) );
		return $item;
	}

	/**
	 * Reads a date property (DTSTART, DTEND, RECURRENCE-ID, one value of EXDATE).
	 *
	 * @param array|null $prop    The property, or null.
	 * @param array      $context The calendar's timezones.
	 * @return array|null { all_day: bool, local: 'Y-m-d' or 'Y-m-d H:i:s' as written, zone: DateTimeZone|string|'' (site),
	 *                    zone_name: string, tzid: string, known: bool }, or null when there is no date.
	 */
	protected static function read_date( $prop, array $context ) {
		if ( null === $prop ) {
			return null;
		}
		$value = strtoupper( trim( $prop['value'] ) );
		if ( false !== strpos( $value, '/' ) ) {
			$value = substr( $value, 0, strpos( $value, '/' ) ); // A PERIOD: its start.
		}
		$is_date = isset( $prop['params']['VALUE'] ) && 'DATE' === strtoupper( $prop['params']['VALUE'] );

		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) || ( $is_date && preg_match( '/^(\d{4})(\d{2})(\d{2})/', $value, $m ) ) ) {
			if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return null;
			}
			return array(
				'all_day'   => true,
				'local'     => "{$m[1]}-{$m[2]}-{$m[3]}",
				'zone'      => '',
				'zone_name' => '',
				'tzid'      => '',
				'known'     => true,
			);
		}
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$local = sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], isset( $m[6] ) && '' !== $m[6] ? $m[6] : '00' );

		$tzid = isset( $prop['params']['TZID'] ) ? trim( $prop['params']['TZID'] ) : '';
		if ( isset( $m[7] ) && 'Z' === $m[7] ) {
			$zone  = 'UTC';
			$name  = 'UTC';
			$known = true;
			$tzid  = '';
		} elseif ( '' !== $tzid ) {
			list( $zone, $name, $known ) = self::zone( $tzid, $local, $context );
		} else {
			// A floating time: the calendar's timezone, else the site's.
			$zone  = null !== $context['calendar_zone'] ? $context['calendar_zone'] : '';
			$name  = null !== $context['calendar_zone'] ? $context['calendar_zone'] : '';
			$known = true;
		}

		return array(
			'all_day'   => false,
			'local'     => $local,
			'zone'      => $zone,
			'zone_name' => $name,
			'tzid'      => $tzid,
			'known'     => $known,
		);
	}

	/**
	 * Every date a property lists (EXDATE and RDATE may list several, comma-separated).
	 *
	 * @param array $prop    The property.
	 * @param array $context The calendar's timezones.
	 * @return array[] As read_date() reads them.
	 */
	protected static function read_dates( array $prop, array $context ) {
		$dates = array();
		foreach ( explode( ',', $prop['value'] ) as $value ) {
			$date = self::read_date( array_merge( $prop, array( 'value' => $value ) ), $context );
			if ( null !== $date ) {
				$dates[] = $date;
			}
		}
		return $dates;
	}

	/**
	 * A date read by read_date() in site time: 'Y-m-d' for a day, never converted;
	 * 'Y-m-d H:i:s' for a time.
	 *
	 * @param array $date What read_date() read.
	 * @return string
	 */
	protected static function site( array $date ) {
		if ( $date['all_day'] ) {
			return $date['local'];
		}
		return InCalendar_Import_Item::to_site_time( $date['local'], $date['zone'] );
	}

	/**
	 * The timezone a TZID names: an IANA name, a Windows name (Outlook), a name that
	 * ends in an IANA one ("/mozilla.org/…/Europe/Madrid"), the X-LIC-LOCATION of its
	 * VTIMEZONE, or the offset its VTIMEZONE's rules give at that time. Unknown: the
	 * calendar's timezone, else the site's.
	 *
	 * @param string $tzid    The TZID.
	 * @param string $local   The time it is for, 'Y-m-d H:i:s'.
	 * @param array  $context The calendar's timezones.
	 * @return array { 0: DateTimeZone name|offset|'' , 1: name for the record, 2: bool known }
	 */
	protected static function zone( $tzid, $local, array $context ) {
		$iana = self::iana( $tzid );
		if ( null !== $iana ) {
			return array( $iana, $iana, true );
		}
		if ( isset( self::WINDOWS_ZONES[ $tzid ] ) ) {
			return array( self::WINDOWS_ZONES[ $tzid ], self::WINDOWS_ZONES[ $tzid ], true );
		}
		if ( preg_match( '#([A-Za-z_]+/[A-Za-z_\-]+(?:/[A-Za-z_\-]+)?)$#', $tzid, $m ) && null !== self::iana( $m[1] ) ) {
			return array( $m[1], $m[1], true );
		}
		if ( isset( $context['timezones'][ $tzid ] ) ) {
			$definition = $context['timezones'][ $tzid ];
			if ( null !== self::iana( $definition['location'] ) ) {
				return array( $definition['location'], $definition['location'], true );
			}
			$offset = self::vtimezone_offset( $definition, $local );
			if ( '' !== $offset ) {
				return array( $offset, $tzid, true );
			}
		}
		$fallback = null !== $context['calendar_zone'] ? $context['calendar_zone'] : '';
		return array( $fallback, $fallback, false );
	}

	/**
	 * A timezone name PHP knows, or null.
	 *
	 * @param string $name A name.
	 * @return string|null
	 */
	protected static function iana( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name || ! preg_match( '#^(?:UTC|GMT|[A-Za-z]+(?:/[A-Za-z0-9_+\-]+)+)$#', $name ) ) {
			return null;
		}
		try {
			new DateTimeZone( $name );
		} catch ( Exception $e ) {
			return null;
		}
		return $name;
	}

	/**
	 * The UTC offset a VTIMEZONE gives at a local time: the TZOFFSETTO of its last
	 * STANDARD or DAYLIGHT change at or before that time, the yearly rules
	 * ("BYMONTH=3;BYDAY=2SU") worked out for that year and the one before.
	 *
	 * @param array  $definition The VTIMEZONE, as components() keeps it.
	 * @param string $local      'Y-m-d H:i:s'.
	 * @return string '+HH:MM', or '' when it gives none.
	 */
	protected static function vtimezone_offset( array $definition, $local ) {
		$year   = (int) substr( $local, 0, 4 );
		$latest = '';
		$offset = '';
		$first  = '';
		foreach ( $definition['parts'] as $part ) {
			$to = trim( self::value( $part['props'], 'TZOFFSETTO' ) );
			if ( ! preg_match( '/^([+-])(\d{2})(\d{2})/', $to, $o ) ) {
				continue;
			}
			$to = "{$o[1]}{$o[2]}:{$o[3]}";
			if ( '' === $first || 'STANDARD' === $part['type'] ) {
				$first = $to; // With no change before the time: the standard offset.
			}
			$begins = self::value( $part['props'], 'DTSTART' );
			if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})/', trim( $begins ), $b ) ) {
				continue;
			}
			$since  = "{$b[1]}-{$b[2]}-{$b[3]} {$b[4]}:{$b[5]}:{$b[6]}";
			$clock  = "{$b[4]}:{$b[5]}:{$b[6]}";
			$rule   = self::rrule_parts( self::value( $part['props'], 'RRULE' ) );
			$change = array( $since );
			if ( isset( $rule['FREQ'] ) && 'YEARLY' === $rule['FREQ'] && isset( $rule['BYMONTH'], $rule['BYDAY'] ) ) {
				$days = self::byday( $rule['BYDAY'] );
				if ( $days && 0 !== $days[0]['week'] ) {
					foreach ( array( $year - 1, $year ) as $y ) {
						$day = self::nth_weekday( $y, (int) $rule['BYMONTH'], $days[0]['week'], $days[0]['day'] );
						if ( '' !== $day && $day . ' ' . $clock >= $since ) {
							$change[] = $day . ' ' . $clock;
						}
					}
				}
			}
			foreach ( $change as $moment ) {
				if ( $moment <= $local && $moment >= $latest ) {
					$latest = $moment;
					$offset = $to;
				}
			}
		}
		return '' !== $offset ? $offset : $first;
	}

	/**
	 * The date of the Nth (or, negative, the Nth from last) weekday of a month.
	 *
	 * @param int $year  Year.
	 * @param int $month Month 1..12.
	 * @param int $week  1..5 or -1..-5.
	 * @param int $day   ISO weekday.
	 * @return string 'Y-m-d', or '' when the month has no such day.
	 */
	protected static function nth_weekday( $year, $month, $week, $day ) {
		if ( $month < 1 || $month > 12 ) {
			return '';
		}
		$first = gmmktime( 0, 0, 0, $month, 1, $year );
		$days  = (int) gmdate( 't', $first );
		$found = array();
		for ( $d = 1; $d <= $days; $d++ ) {
			if ( (int) gmdate( 'N', $first + ( $d - 1 ) * DAY_IN_SECONDS ) === $day ) {
				$found[] = $d;
			}
		}
		$index = $week > 0 ? $week - 1 : count( $found ) + $week;
		return isset( $found[ $index ] ) ? sprintf( '%04d-%02d-%02d', $year, $month, $found[ $index ] ) : '';
	}

	/**
	 * A DURATION in seconds ("PT1H30M", "P2D", "P1W").
	 *
	 * @param string $value The DURATION.
	 * @return int|null Seconds, or null for none or a negative one.
	 */
	protected static function duration( $value ) {
		if ( ! preg_match( '/^(\+|-)?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', strtoupper( trim( $value ) ), $m ) || 'P' === strtoupper( trim( $value ) ) ) {
			return null;
		}
		if ( '-' === $m[1] ) {
			return null;
		}
		$m = array_pad( $m, 7, '' );
		return (int) $m[2] * WEEK_IN_SECONDS + (int) $m[3] * DAY_IN_SECONDS + (int) $m[4] * HOUR_IN_SECONDS + (int) $m[5] * MINUTE_IN_SECONDS + (int) $m[6];
	}

	/**
	 * The days from one date to another.
	 *
	 * @param string $from 'Y-m-d'.
	 * @param string $to   'Y-m-d'.
	 * @return int
	 */
	protected static function days_between( $from, $to ) {
		return (int) round( ( strtotime( $to . ' 00:00:00 UTC' ) - strtotime( $from . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );
	}

	/**
	 * The first ATTACH that is an image (by its FMTTYPE or its extension) at an http(s) address.
	 *
	 * @param array $props The event's properties.
	 * @return string The address, or ''.
	 */
	protected static function image( array $props ) {
		foreach ( self::all( $props, 'ATTACH' ) as $prop ) {
			$url = trim( $prop['value'] );
			if ( ! preg_match( '#^https?://#i', $url ) ) {
				continue;
			}
			$type = isset( $prop['params']['FMTTYPE'] ) ? strtolower( $prop['params']['FMTTYPE'] ) : '';
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( 0 === strpos( $type, 'image/' ) || preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $path ) ) {
				return $url;
			}
		}
		return '';
	}

	/**
	 * The ORGANIZER: its CN as the name, its mailto: as the email. An organizer
	 * named only by an address (Google writes the calendar's own) is none.
	 *
	 * @param array $props The event's properties.
	 * @return array The organizer's fields, or array().
	 */
	protected static function organizer( array $props ) {
		$prop = self::first( $props, 'ORGANIZER' );
		if ( null === $prop ) {
			return array();
		}
		$name  = isset( $prop['params']['CN'] ) ? trim( $prop['params']['CN'] ) : '';
		$email = preg_match( '/^mailto:(.+)$/i', trim( $prop['value'] ), $m ) ? trim( $m[1] ) : '';
		if ( '' === $name || false !== strpos( $name, '@' ) ) {
			return array();
		}
		return array(
			'name'  => $name,
			'email' => $email,
		);
	}

	/**
	 * Where the event takes place: X-APPLE-STRUCTURED-LOCATION when there, else
	 * LOCATION as "Name, address", with GEO's coordinates. A LOCATION that is an
	 * http(s) address makes it online with that join link; a meeting link of
	 * Google or Teams makes it online, or mixed when it also has a venue.
	 *
	 * @param array $props The event's properties.
	 * @return array { venue: array, attendance: string, join_url: string }
	 */
	protected static function place( array $props ) {
		$out = array(
			'venue'      => array(),
			'attendance' => 'in_person',
			'join_url'   => '',
		);

		$location = trim( self::text( self::value( $props, 'LOCATION' ) ) );
		if ( preg_match( '#^https?://\S+$#i', $location ) ) {
			$out['attendance'] = 'online';
			$out['join_url']   = $location;
			$location          = '';
		}

		$venue = array();
		$apple = self::first( $props, 'X-APPLE-STRUCTURED-LOCATION' );
		if ( null !== $apple && isset( $apple['params']['X-TITLE'] ) && '' !== trim( $apple['params']['X-TITLE'] ) ) {
			$address = isset( $apple['params']['X-ADDRESS'] ) ? $apple['params']['X-ADDRESS'] : '';
			$address = preg_replace( '/\s*(?:\\\\n|\n)\s*/i', ', ', self::text( $address ) );
			$venue   = array(
				'name'    => trim( self::text( $apple['params']['X-TITLE'] ) ),
				'address' => trim( $address, ", \t" ),
			);
			if ( preg_match( '/^geo:\s*(-?[\d.]+)\s*,\s*(-?[\d.]+)/i', trim( $apple['value'] ), $g ) ) {
				$venue['lat'] = $g[1];
				$venue['lng'] = $g[2];
			}
		} elseif ( '' !== $location ) {
			// Possessive, so a location that is mostly spaces cannot exhaust the pattern; and never false.
			$pieces = preg_split( '/\s*+(?:,|\n)\s*+/', $location, 2 );
			$pieces = is_array( $pieces ) ? $pieces : array( $location );
			if ( 2 === count( $pieces ) && '' !== $pieces[0] && ! preg_match( '/^\d/', $pieces[0] ) ) {
				$venue = array(
					'name'    => $pieces[0],
					'address' => preg_replace( '/\s*\n\s*/', ', ', $pieces[1] ),
				);
			} else {
				// One piece, or a street address with no name: the whole of it is both.
				$whole = preg_replace( '/\s*\n\s*/', ', ', $location );
				$venue = array(
					'name'    => $whole,
					'address' => 2 === count( $pieces ) ? $whole : '',
				);
			}
		}

		if ( $venue && ! isset( $venue['lat'] ) && preg_match( '/^\s*(-?[\d.]+)\s*[;,]\s*(-?[\d.]+)\s*$/', self::value( $props, 'GEO' ), $g ) ) {
			$venue['lat'] = $g[1];
			$venue['lng'] = $g[2];
		}
		$out['venue'] = $venue;

		if ( '' === $out['join_url'] ) {
			foreach ( array( 'X-GOOGLE-CONFERENCE', 'X-MICROSOFT-SKYPETEAMSMEETINGURL', 'X-MICROSOFT-ONLINEMEETINGCONFLINK' ) as $name ) {
				$link = trim( self::text( self::value( $props, $name ) ) );
				if ( preg_match( '#^https?://\S+$#i', $link ) ) {
					$out['join_url']   = $link;
					$out['attendance'] = $venue ? 'mixed' : 'online';
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * The inside of an HTML document's body (Outlook's X-ALT-DESC is a whole
	 * document), without its comments; a fragment as it is.
	 *
	 * @param string $html The HTML.
	 * @return string
	 */
	protected static function html_body( $html ) {
		if ( preg_match( '#<body[^>]*>(.*)</body>#is', $html, $m ) ) {
			$html = $m[1];
		}
		// A description the pattern gives up on keeps its comments: the importer's HTML filter has them next.
		$clean = preg_replace( '#<!--.*?-->#s', '', $html );
		return trim( null === $clean ? $html : $clean );
	}

	/**
	 * The items of a list value (CATEGORIES) split on the commas that are not escaped.
	 *
	 * @param string $value The raw value.
	 * @return string[] Still escaped; text() each.
	 */
	protected static function split_list( $value ) {
		$out = array();
		foreach ( preg_split( '/(?<!\\\\),/', (string) $value ) as $piece ) {
			if ( '' !== trim( $piece ) ) {
				$out[] = trim( $piece );
			}
		}
		return $out;
	}

	/**
	 * A TEXT value unescaped: "\n" a line break, "\," "\;" and "\\" the character.
	 *
	 * @param string $value The raw value.
	 * @return string
	 */
	protected static function text( $value ) {
		$text = preg_replace_callback(
			'/\\\\([\\\\,;nN])/',
			function ( $m ) {
				return 'n' === $m[1] || 'N' === $m[1] ? "\n" : $m[1];
			},
			(string) $value
		);
		return trim( $text );
	}

	/**
	 * A parameter value with RFC 6868's escapes undone: ^n a line break, ^' a quote, ^^ a caret.
	 *
	 * @param string $value The raw parameter value.
	 * @return string
	 */
	protected static function param_text( $value ) {
		return strtr(
			$value,
			array(
				'^n' => "\n",
				'^N' => "\n",
				"^'" => '"',
				'^^' => '^',
			)
		);
	}

	/**
	 * The first property of a name.
	 *
	 * @param array  $props Properties.
	 * @param string $name  The name, upper case.
	 * @return array|null
	 */
	protected static function first( array $props, $name ) {
		foreach ( $props as $prop ) {
			if ( $name === $prop['name'] ) {
				return $prop;
			}
		}
		return null;
	}

	/**
	 * Every property of a name.
	 *
	 * @param array  $props Properties.
	 * @param string $name  The name, upper case.
	 * @return array[]
	 */
	protected static function all( array $props, $name ) {
		$out = array();
		foreach ( $props as $prop ) {
			if ( $name === $prop['name'] ) {
				$out[] = $prop;
			}
		}
		return $out;
	}

	/**
	 * The raw value of the first property of a name, or ''.
	 *
	 * @param array  $props Properties.
	 * @param string $name  The name, upper case.
	 * @return string
	 */
	protected static function value( array $props, $name ) {
		$prop = self::first( $props, $name );
		return null === $prop ? '' : (string) $prop['value'];
	}
}
