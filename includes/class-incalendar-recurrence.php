<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Expands an event's recurrence rule into rows in the occurrences table.
 * Single events get exactly one row, so ALL queries go through one path.
 */
class InCalendar_Recurrence {

	// The window a series is expanded within, around now (window()), and a cap so a
	// bad rule can't flood the table: a daily series fills four years with 1,461 rows.
	const MAX_OCCURRENCES  = 2000;
	const MAX_YEARS_AHEAD  = 2;
	const MAX_YEARS_BEHIND = 2;

	// The daily WP-Cron event that moves the window along (refresh()), how many events
	// one run looks at, and the meta that records when an event's dates were last built.
	const REFRESH_HOOK  = 'incalendar_recurrence_refresh';
	const REFRESH_BATCH = 100;
	const BUILT_META    = '_incalendar_occurrences_built';

	public static function init() {
		add_action( self::REFRESH_HOOK, array( __CLASS__, 'refresh' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_occurrences' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'delete_occurrences' ) );
		add_action( 'untrash_post', array( __CLASS__, 'maybe_rebuild_on_untrash' ), 10, 1 );
	}

	public static function maybe_rebuild_on_untrash( $post_id ) {
		if ( get_post_type( $post_id ) === InCalendar_Post_Types::EVENT ) {
			self::rebuild_occurrences( $post_id );
		}
	}

	public static function delete_occurrences( $post_id ) {
		if ( get_post_type( $post_id ) !== InCalendar_Post_Types::EVENT ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- inCalendar's own table of dates: no WordPress API reaches it.
		$wpdb->delete( $wpdb->prefix . 'incalendar_occurrences', array( 'event_id' => $post_id ), array( '%d' ) );
	}

	/**
	 * Canonical shape of a recurrence rule. Rules stored by older versions
	 * only carry the first three keys; parsing against these defaults keeps
	 * them behaving identically.
	 *
	 * - weekdays: weekly only. ISO weekday numbers (1 Mon … 7 Sun) the event
	 *   repeats on; empty = the start date's weekday.
	 * - monthday: monthly only. 'date' repeats on the start's calendar day,
	 *   'position' repeats on the Nth weekday (see position).
	 * - position: ['week' => 1..4 or -1 for last, 'day' => 1..7].
	 * - dates:   extra specific dates ('Y-m-d') added to the series.
	 * - exclude: dates ('Y-m-d') removed from the series.
	 *
	 * @return array
	 */
	public static function rule_defaults() {
		return array(
			'freq'     => 'none',
			'interval' => 1,
			'until'    => '',
			'weekdays' => array(),
			'monthday' => 'date',
			'position' => array(),
			'dates'    => array(),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
			'exclude'  => array(),
		);
	}

	/**
	 * Human-readable one-line summary of a rule, e.g.
	 * "Weekly on Mon, Wed until Aug 3, 2026 · 1 date skipped".
	 * Returns '' for a plain non-repeating event.
	 *
	 * @param mixed $rule Stored rule value.
	 * @return string
	 */
	public static function describe( $rule ) {
		global $wp_locale;
		$rule     = wp_parse_args( (array) $rule, self::rule_defaults() );
		$interval = max( 1, (int) $rule['interval'] );

		$weekday_name = function ( $iso ) use ( $wp_locale ) {
			// ISO 1 Mon … 7 Sun → wp_locale 0 Sun … 6 Sat.
			return $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $iso % 7 ) );
		};

		$label = '';
		switch ( $rule['freq'] ) {
			case 'daily':
				/* translators: %d: interval in days */
				$label = 1 === $interval ? __( 'Daily', 'incalendar' ) : sprintf( __( 'Every %d days', 'incalendar' ), $interval );
				break;
			case 'weekly':
				/* translators: %d: interval in weeks */
				$label = 1 === $interval ? __( 'Weekly', 'incalendar' ) : sprintf( __( 'Every %d weeks', 'incalendar' ), $interval );
				$days  = array_filter( array_map( 'intval', (array) $rule['weekdays'] ) );
				if ( $days ) {
					/* translators: %s: comma-separated weekday names */
					$label .= ' ' . sprintf( __( 'on %s', 'incalendar' ), implode( ', ', array_map( $weekday_name, $days ) ) );
				}
				break;
			case 'monthly':
				/* translators: %d: interval in months */
				$label = 1 === $interval ? __( 'Monthly', 'incalendar' ) : sprintf( __( 'Every %d months', 'incalendar' ), $interval );
				if ( 'position' === $rule['monthday'] && ! empty( $rule['position']['day'] ) ) {
					$ordinals = array(
						1  => __( 'first', 'incalendar' ),
						2  => __( 'second', 'incalendar' ),
						3  => __( 'third', 'incalendar' ),
						4  => __( 'fourth', 'incalendar' ),
						-1 => __( 'last', 'incalendar' ),
					);
					$week = (int) $rule['position']['week'];
					if ( isset( $ordinals[ $week ] ) ) {
						/* translators: 1: ordinal (first/second/…/last), 2: weekday name */
						$label .= ' ' . sprintf( __( 'on the %1$s %2$s', 'incalendar' ), $ordinals[ $week ], $weekday_name( (int) $rule['position']['day'] ) );
					}
				}
				break;
			case 'yearly':
				/* translators: %d: interval in years */
				$label = 1 === $interval ? __( 'Yearly', 'incalendar' ) : sprintf( __( 'Every %d years', 'incalendar' ), $interval );
				break;
		}

		if ( $label && $rule['until'] ) {
			/* translators: %s: formatted date */
			$label .= ' ' . sprintf( __( 'until %s', 'incalendar' ), date_i18n( get_option( 'date_format' ), strtotime( $rule['until'] ) ) );
		}

		$parts = $label ? array( $label ) : array();
		$extra = count( array_filter( (array) $rule['dates'] ) );
		if ( $extra ) {
			/* translators: %d: number of extra dates */
			$parts[] = sprintf( _n( '+%d extra date', '+%d extra dates', $extra, 'incalendar' ), $extra );
		}
		$skips = count( array_filter( (array) $rule['exclude'] ) );
		if ( $skips ) {
			/* translators: %d: number of skipped dates */
			$parts[] = sprintf( _n( '%d date skipped', '%d dates skipped', $skips, 'incalendar' ), $skips );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Delete + regenerate all occurrence rows for one event. Idempotent.
	 */
	public static function rebuild_occurrences( $event_id ) {
		global $wpdb;

		$start = get_post_meta( $event_id, '_incalendar_start', true );
		$end   = get_post_meta( $event_id, '_incalendar_end', true );
		if ( ! $start ) {
			return;
		}
		if ( ! $end ) {
			$end = $start;
		}

		$all_day    = (int) (bool) get_post_meta( $event_id, '_incalendar_all_day', true );
		$recurrence = wp_parse_args(
			(array) get_post_meta( $event_id, '_incalendar_recurrence', true ),
			self::rule_defaults()
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- inCalendar's own table of dates: no WordPress API reaches it.
		$wpdb->delete( $wpdb->prefix . 'incalendar_occurrences', array( 'event_id' => $event_id ), array( '%d' ) );

		$rows = self::expand( $start, $end, $recurrence );

		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- inCalendar's own table of dates: no WordPress API reaches it.
			$wpdb->insert(
				$wpdb->prefix . 'incalendar_occurrences',
				array(
					'event_id' => $event_id,
					'start_dt' => $row[0],
					'end_dt'   => $row[1],
					'all_day'  => $all_day,
				),
				array( '%d', '%s', '%s', '%d' )
			);
		}
		// When they were built: refresh() builds them again once this is a month old.
		update_post_meta( $event_id, self::BUILT_META, current_time( 'Y-m-d' ) );

		do_action( 'incalendar_occurrences_rebuilt', $event_id, count( $rows ) );
	}

	/**
	 * The window the dates of a series are kept for: from MAX_YEARS_BEHIND years before
	 * now to MAX_YEARS_AHEAD years after, in site time. A series is expanded within it
	 * whenever it started, so one that began years ago keeps its coming dates, as it
	 * does in The Events Calendar; refresh() moves the window along as time passes.
	 *
	 * @return DateTimeImmutable[] The floor and the ceiling.
	 */
	public static function window() {
		$now = new DateTimeImmutable( current_time( 'mysql' ), wp_timezone() );
		return array(
			$now->sub( new DateInterval( 'P' . self::MAX_YEARS_BEHIND . 'Y' ) ),
			$now->add( new DateInterval( 'P' . self::MAX_YEARS_AHEAD . 'Y' ) ),
		);
	}

	/**
	 * Moves the window along. Once a day (REFRESH_HOOK) the events whose dates were
	 * built a month ago or more, or never since this exists, get them built again, a
	 * batch at a time; a full batch schedules the next one five minutes later. An event
	 * that does not repeat, or a series that has ended, keeps its dates as they are and
	 * only takes the marker, so it is looked at again a month later and never sooner.
	 *
	 * @return int How many series were expanded again.
	 */
	public static function refresh() {
		global $wpdb;

		$cutoff = ( new DateTimeImmutable( current_time( 'mysql' ), wp_timezone() ) )->sub( new DateInterval( 'P1M' ) )->format( 'Y-m-d' );
		$today  = current_time( 'Y-m-d' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the events by when their dates were built; no API lists meta that is missing.
		$event_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' )
				 AND ( b.meta_value IS NULL OR b.meta_value < %s )
				 ORDER BY b.meta_value ASC, p.ID ASC LIMIT %d",
				self::BUILT_META,
				InCalendar_Post_Types::EVENT,
				$cutoff,
				self::REFRESH_BATCH
			)
		);
		// phpcs:enable

		$refreshed = 0;
		foreach ( (array) $event_ids as $event_id ) {
			$event_id = (int) $event_id;
			$rule     = wp_parse_args( (array) get_post_meta( $event_id, '_incalendar_recurrence', true ), self::rule_defaults() );
			$until    = ! empty( $rule['until'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rule['until'] ) ? $rule['until'] : '';
			if ( 'none' === $rule['freq'] || ( '' !== $until && $until < $today ) ) {
				update_post_meta( $event_id, self::BUILT_META, $today );
				continue;
			}
			self::rebuild_occurrences( $event_id );
			++$refreshed;
		}

		if ( count( (array) $event_ids ) >= self::REFRESH_BATCH ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::REFRESH_HOOK );
		}
		if ( $refreshed ) {
			InCalendar_Logger::info( 'Recurrence: expanded series again as the window moved', array( 'count' => $refreshed ) );
		}
		return $refreshed;
	}

	/**
	 * The date of the Nth time a rule happens, the start counting as the first: what
	 * "after N occurrences" of The Events Calendar ends on. The rule alone, without
	 * its hand-picked or excluded dates, and without the window: the Nth time may lie
	 * years back or ahead.
	 *
	 * @param string $start Series start 'Y-m-d H:i:s', site time.
	 * @param array  $rule  The rule.
	 * @param int    $n     1 or more, MAX_OCCURRENCES at most.
	 * @return string 'Y-m-d', or '' when the start is not a date.
	 */
	public static function nth_date( $start, array $rule, $n ) {
		$n    = min( max( 1, (int) $n ), self::MAX_OCCURRENCES );
		// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
		$rule = array_merge( wp_parse_args( $rule, self::rule_defaults() ), array( 'dates' => array(), 'exclude' => array(), 'until' => '' ) );
		try {
			$start_dt = new DateTimeImmutable( $start, wp_timezone() );
		} catch ( Exception $e ) {
			return '';
		}
		$rows = self::expand( $start, $start, $rule, array( $start_dt, $start_dt->add( new DateInterval( 'P100Y' ) ) ) );
		return isset( $rows[ $n - 1 ] ) ? substr( $rows[ $n - 1 ][0], 0, 10 ) : '';
	}

	/**
	 * Turn a rule into an array of [start, end] datetime pairs.
	 *
	 * @param string     $start  Series start.
	 * @param string     $end    End of the first occurrence.
	 * @param array      $rule   The rule.
	 * @param array|null $bounds The floor and the ceiling to use instead of the window.
	 * @return array[]
	 */
	protected static function expand( $start, $end, $rule, $bounds = null ) {
		$tz   = wp_timezone();
		$rule = wp_parse_args( (array) $rule, self::rule_defaults() );

		try {
			$start_dt = new DateTimeImmutable( $start, $tz );
			$end_dt   = new DateTimeImmutable( $end, $tz );
		} catch ( Exception $e ) {
			InCalendar_Logger::error(
				'Recurrence: invalid event dates, no occurrences generated',
				array( 'start' => $start, 'end' => $end, 'error' => $e->getMessage() )
			);
			return array();
		}

		$duration = $end_dt->getTimestamp() - $start_dt->getTimestamp();
		$interval = max( 1, (int) $rule['interval'] );

		// The series is expanded within the window around now, not from its start, so a
		// series that began years ago keeps its coming dates. A series keeps two years
		// from its start too, as it always had, so none loses a date it had. "until"
		// lowers the ceiling.
		list( $floor, $ceiling ) = $bounds ? $bounds : self::window();
		$from_start = $start_dt->add( new DateInterval( 'P' . self::MAX_YEARS_AHEAD . 'Y' ) );
		if ( ! $bounds && $from_start > $ceiling ) {
			$ceiling = $from_start;
		}
		if ( ! empty( $rule['until'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rule['until'] ) ) {
			$until = new DateTimeImmutable( $rule['until'] . ' 23:59:59', $tz );
			if ( $until < $ceiling ) {
				$ceiling = $until;
			}
		}

		// The event always occurs on its own start date, whenever that was; series rules add to it.
		$starts = array( $start_dt );

		switch ( $rule['freq'] ) {
			case 'daily':
				$starts = array_merge( $starts, self::step_from( $start_dt, new DateInterval( sprintf( 'P%dD', $interval ) ), $floor, $ceiling ) );
				break;

			case 'yearly':
				$starts = array_merge( $starts, self::step_by_months( $start_dt, 12 * $interval, $floor, $ceiling ) );
				break;

			case 'weekly':
				$starts = array_merge( $starts, self::expand_weekly( $start_dt, $floor, $ceiling, $interval, $rule['weekdays'] ) );
				break;

			case 'monthly':
				if ( 'position' === $rule['monthday'] && ! empty( $rule['position']['day'] ) ) {
					$starts = array_merge( $starts, self::expand_monthly_position( $start_dt, $floor, $ceiling, $interval, $rule['position'] ) );
				} else {
					$starts = array_merge( $starts, self::step_by_months( $start_dt, $interval, $floor, $ceiling ) );
				}
				break;
		}

		// Specific extra dates (at the event's start time), e.g. hand-picked
		// date lists migrated from The Events Calendar.
		// No more of them than a series can have: a rule that lists more is not followed past that.
		foreach ( array_slice( (array) $rule['dates'], 0, self::MAX_OCCURRENCES ) as $date ) {
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
				$starts[] = new DateTimeImmutable( $date . ' ' . $start_dt->format( 'H:i:s' ), $tz );
			}
		}

		// Dedupe + drop excluded dates, then sort and cap.
		$exclude = array_flip( array_filter( array_map( 'strval', (array) $rule['exclude'] ) ) );
		$unique  = array();
		foreach ( $starts as $occ ) {
			if ( isset( $exclude[ $occ->format( 'Y-m-d' ) ] ) ) {
				continue;
			}
			$unique[ $occ->format( 'Y-m-d H:i:s' ) ] = $occ;
		}
		ksort( $unique );
		$unique = array_slice( $unique, 0, self::MAX_OCCURRENCES, true );

		$rows = array();
		foreach ( $unique as $key => $occ ) {
			$occurrence_end = $occ->setTimestamp( $occ->getTimestamp() + $duration );
			$rows[]         = array( $key, $occurrence_end->format( 'Y-m-d H:i:s' ) );
		}

		return $rows;
	}

	/**
	 * The dates a fixed step of days from the start reaches inside the window. The days
	 * before the window are stepped over in one go; none of them is kept. Months and
	 * years are not steps (see step_by_months()).
	 *
	 * @param DateTimeImmutable $start_dt Series start (carries time of day).
	 * @param DateInterval      $step     Every N days.
	 * @param DateTimeImmutable $floor    First allowed datetime.
	 * @param DateTimeImmutable $ceiling  Last allowed datetime.
	 * @return DateTimeImmutable[]
	 */
	protected static function step_from( $start_dt, $step, $floor, $ceiling ) {
		$cursor = $start_dt;
		if ( $step->d > 0 && 0 === $step->m && 0 === $step->y && $cursor < $floor ) {
			// One step short of the floor, whatever a clock change did to the hours between.
			$steps = (int) floor( ( $floor->getTimestamp() - $cursor->getTimestamp() ) / ( DAY_IN_SECONDS * $step->d ) ) - 1;
			if ( $steps > 0 ) {
				$cursor = $cursor->add( new DateInterval( sprintf( 'P%dD', $steps * $step->d ) ) );
			}
		}

		$out = array();
		while ( count( $out ) < self::MAX_OCCURRENCES ) {
			$cursor = $cursor->add( $step );
			if ( $cursor > $ceiling ) {
				break;
			}
			if ( $cursor >= $floor ) {
				$out[] = $cursor;
			}
		}
		return $out;
	}

	/**
	 * The dates a series reaches on its start's day of the month, every N months (a
	 * yearly series is one of every 12), inside the window. Each is counted from the
	 * start, never from the date before it: adding a month to January 31 gives March 3,
	 * and a series built that way stayed on the 3rd for good. A month without the day
	 * (the 31st in April, February 29 out of a leap year) has no date, as in iCalendar
	 * and the calendars that follow it; the series is back on its day the month after.
	 *
	 * @param DateTimeImmutable $start_dt Series start (carries time of day).
	 * @param int               $months   Every N months.
	 * @param DateTimeImmutable $floor    First allowed datetime.
	 * @param DateTimeImmutable $ceiling  Last allowed datetime.
	 * @return DateTimeImmutable[]
	 */
	protected static function step_by_months( $start_dt, $months, $floor, $ceiling ) {
		$months = max( 1, (int) $months );
		$year   = (int) $start_dt->format( 'Y' );
		$month  = (int) $start_dt->format( 'n' );
		$day    = (int) $start_dt->format( 'j' );

		$out = array();
		$k   = 0;
		while ( count( $out ) < self::MAX_OCCURRENCES ) {
			++$k;
			$index = ( $month - 1 ) + $k * $months;
			$y     = $year + intdiv( $index, 12 );
			$m     = $index % 12 + 1;
			// The month's first day past the ceiling: every later date is too.
			if ( $start_dt->setDate( $y, $m, 1 )->setTime( 0, 0, 0 ) > $ceiling ) {
				break;
			}
			if ( ! checkdate( $m, $day, $y ) ) {
				continue;
			}
			$occ = $start_dt->setDate( $y, $m, $day );
			if ( $occ > $ceiling ) {
				break;
			}
			if ( $occ >= $floor ) {
				$out[] = $occ;
			}
		}
		return $out;
	}

	/**
	 * Weekly expansion, optionally on several weekdays ("Mon and Wed").
	 * With no weekdays selected, repeats on the start date's weekday —
	 * identical to the old behavior. The weeks before the window are
	 * skipped in one go, the interval kept.
	 *
	 * @param DateTimeImmutable $start_dt Series start (carries time of day).
	 * @param DateTimeImmutable $floor    First allowed datetime.
	 * @param DateTimeImmutable $ceiling  Last allowed datetime.
	 * @param int               $interval Every N weeks.
	 * @param array             $weekdays ISO weekday numbers 1..7.
	 * @return DateTimeImmutable[]
	 */
	protected static function expand_weekly( $start_dt, $floor, $ceiling, $interval, $weekdays ) {
		$weekdays = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $weekdays ),
					function ( $d ) {
						return $d >= 1 && $d <= 7;
					}
				)
			)
		);
		if ( ! $weekdays ) {
			$weekdays = array( (int) $start_dt->format( 'N' ) );
		}
		sort( $weekdays );

		// Anchor on the Monday of the start week (time of day preserved).
		$week_anchor = $start_dt->sub( new DateInterval( 'P' . ( (int) $start_dt->format( 'N' ) - 1 ) . 'D' ) );
		$week_step   = new DateInterval( sprintf( 'P%dW', $interval ) );
		if ( $week_anchor < $floor ) {
			// One interval short of the floor's week, whatever a clock change did to the hours between.
			$weeks = (int) floor( ( $floor->getTimestamp() - $week_anchor->getTimestamp() ) / ( WEEK_IN_SECONDS * $interval ) ) - 1;
			if ( $weeks > 0 ) {
				$week_anchor = $week_anchor->add( new DateInterval( sprintf( 'P%dW', $weeks * $interval ) ) );
			}
		}

		$out = array();
		while ( count( $out ) < self::MAX_OCCURRENCES ) {
			$advanced = false;
			foreach ( $weekdays as $day ) {
				$occ = $week_anchor->add( new DateInterval( 'P' . ( $day - 1 ) . 'D' ) );
				if ( $occ <= $start_dt || $occ < $floor ) {
					continue; // The start occurrence itself is added by the caller; the window starts at the floor.
				}
				if ( $occ > $ceiling ) {
					return $out;
				}
				$out[]    = $occ;
				$advanced = true;
			}
			$week_anchor = $week_anchor->add( $week_step );
			if ( ! $advanced && $week_anchor > $ceiling ) {
				return $out;
			}
		}
		return $out;
	}

	/**
	 * Monthly-by-position expansion ("the third Friday", "the last Monday").
	 * Months where the position does not exist (a fifth Friday) are skipped.
	 *
	 * @param DateTimeImmutable $start_dt Series start (carries time of day).
	 * @param DateTimeImmutable $floor    First allowed datetime.
	 * @param DateTimeImmutable $ceiling  Last allowed datetime.
	 * @param int               $interval Every N months.
	 * @param array             $position ['week' => 1..4|-1, 'day' => 1..7].
	 * @return DateTimeImmutable[]
	 */
	protected static function expand_monthly_position( $start_dt, $floor, $ceiling, $interval, $position ) {
		$week = isset( $position['week'] ) ? (int) $position['week'] : 1;
		$day  = isset( $position['day'] ) ? (int) $position['day'] : 1;
		if ( $day < 1 || $day > 7 || $week < -1 || 0 === $week || $week > 4 ) {
			return array();
		}

		// Step an always-valid first-of-month anchor so month lengths never overflow.
		$month_anchor = $start_dt->setDate( (int) $start_dt->format( 'Y' ), (int) $start_dt->format( 'n' ), 1 );
		$month_step   = new DateInterval( sprintf( 'P%dM', $interval ) );

		// As many months as lie between the start and the ceiling, and no more.
		$months = ( (int) $ceiling->format( 'Y' ) - (int) $start_dt->format( 'Y' ) ) * 12 + (int) $ceiling->format( 'n' ) - (int) $start_dt->format( 'n' );
		$safety = (int) ceil( max( 0, $months ) / $interval ) + 2;

		$out = array();
		for ( $i = 0; $i < $safety && count( $out ) < self::MAX_OCCURRENCES; $i++ ) {
			$occ = self::nth_weekday_of_month( $month_anchor, $week, $day );
			if ( $occ && $occ > $start_dt ) {
				if ( $occ > $ceiling ) {
					break;
				}
				if ( $occ >= $floor ) {
					$out[] = $occ;
				}
			}
			$month_anchor = $month_anchor->add( $month_step );
		}
		return $out;
	}

	/**
	 * The Nth (or last) weekday of the month containing $month_ref.
	 *
	 * @param DateTimeImmutable $month_ref First of the target month, carrying the time of day.
	 * @param int               $week      1..4, or -1 for last.
	 * @param int               $day       ISO weekday 1..7.
	 * @return DateTimeImmutable|null Null when the month has no Nth such weekday.
	 */
	protected static function nth_weekday_of_month( $month_ref, $week, $day ) {
		$year          = (int) $month_ref->format( 'Y' );
		$month         = (int) $month_ref->format( 'n' );
		$days_in_month = (int) $month_ref->format( 't' );

		if ( -1 === $week ) {
			$last   = $month_ref->setDate( $year, $month, $days_in_month );
			$offset = ( (int) $last->format( 'N' ) - $day + 7 ) % 7;
			return $last->sub( new DateInterval( 'P' . $offset . 'D' ) );
		}

		$first  = $month_ref->setDate( $year, $month, 1 );
		$offset = ( $day - (int) $first->format( 'N' ) + 7 ) % 7;
		$date   = 1 + $offset + ( $week - 1 ) * 7;
		if ( $date > $days_in_month ) {
			return null;
		}
		return $first->setDate( $year, $month, $date );
	}
}
