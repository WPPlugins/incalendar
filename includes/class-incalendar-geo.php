<?php
/**
 * Venue coordinates for the maps, located in the background.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Venue coordinates for maps. Coordinates entered on the venue always win. A
 * venue without them is located from its address through
 * OpenStreetMap's Nominatim, never while a visitor waits: it joins a queue kept
 * in its own meta (_incalendar_geo_due, _incalendar_geo_tries), which one WP-Cron event,
 * incalendar_geocode_queue, works through a few venues at a time, one request a second
 * at most and four a minute over a run. An address that finds nothing is marked
 * (_incalendar_geo_tried) and not looked up again until it changes; a temporary failure
 * is tried again later. "Show maps" is off until the site's owner turns it on (on()), and off,
 * nothing is looked up or queued: the venues in the queue keep their place, and the queue
 * resumes when maps are on again.
 */
class InCalendar_Geo {

	/** The WP-Cron event that works through the queue. */
	const QUEUE_HOOK = 'incalendar_geocode_queue';

	/** Lookups per cron run; runs are at least a minute apart, so four a minute, Nominatim's limit for long jobs. */
	const QUEUE_BATCH = 4;

	/** Temporary failures after which an address counts as tried. */
	const MAX_TRIES = 10;

	/** Seconds a lookup may take. */
	const TIMEOUT = 4;

	/** Seconds between two lookups: Nominatim allows one a second. */
	const GAP = 1.1;

	/** Option holding when a run took the queue, so two never run at once. */
	const LOCK = 'incalendar_geo_lock';

	/** Seconds after which a run's lock counts as left behind: no run lasts that long. */
	const LOCK_TTL = 120;

	/** Option holding until when the queue waits, after Nominatim refused the site. */
	const PAUSED_UNTIL = 'incalendar_geo_paused_until';

	/** Option holding when the last run took the queue, then when its last lookup ended: the next one starts a minute later at the soonest. */
	const LAST_RUN = 'incalendar_geo_last_run';

	/**
	 * Adds the hooks: "Locate venues now", the queue's cron event, the venues
	 * saved through REST, and the settings saved, for "Show maps" turned on.
	 */
	public static function init() {
		add_action( 'admin_post_incalendar_geocode_venues', array( __CLASS__, 'handle_bulk' ) );
		add_action( self::QUEUE_HOOK, array( __CLASS__, 'run_cron' ) );
		// Fired after REST wrote the venue's meta, so the queue reads its new address.
		add_action( 'rest_after_insert_' . InCalendar_Post_Types::VENUE, array( __CLASS__, 'queue_after_rest' ) );
		add_action( 'update_option_' . InCalendar_Settings::OPTION, array( __CLASS__, 'settings_saved' ), 10, 2 );
	}

	/**
	 * Whether maps are on ("Show maps", under Events → Settings → Maps): off until the site's
	 * owner turns them on, since a map sends each venue's address, and each visitor's IP address,
	 * to OpenStreetMap; settings stored without the key count as off. Off, inCalendar contacts
	 * OpenStreetMap for nothing: no map is shown and no address is looked up. An add-on reads the
	 * switch here.
	 *
	 * @return bool
	 */
	public static function on() {
		return (bool) incalendar_get_setting( 'maps' );
	}

	/**
	 * Resumes the queue when the settings saved turn maps on again. Action
	 * update_option_incalendar_settings.
	 *
	 * @param mixed $old The settings before.
	 * @param mixed $new The settings saved.
	 */
	public static function settings_saved( $old, $new ) {
		if ( ! self::maps_in( $old ) && self::maps_in( $new ) ) {
			self::resume();
		}
	}

	/**
	 * Whether a value of the settings has maps on: off without a maps key, as on() reads it.
	 *
	 * @param mixed $settings The settings.
	 * @return bool
	 */
	private static function maps_in( $settings ) {
		return is_array( $settings ) && ! empty( $settings['maps'] );
	}

	/**
	 * Venue IDs with no stored coordinates.
	 *
	 * @return int[]
	 */
	public static function venues_missing_coords() {
		return get_posts(
			array(
				'post_type'      => InCalendar_Post_Types::VENUE,
				'post_status'    => 'any',
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded admin utility.
					'relation' => 'OR',
					array(
						'key'     => '_incalendar_venue_lat',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_incalendar_venue_lat',
						'value'   => '',
						'compare' => '=',
					),
				),
			)
		);
	}

	/**
	 * "Locate venues now", from the settings page: an explicit retry. A pause after
	 * a refusal ends, every venue without coordinates is queued, due now, with its
	 * failures forgotten, and the queue is worked through for up to 20 seconds;
	 * the background does the rest. Reports located, failed and left (still queued).
	 */
	public static function handle_bulk() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to run venue geocoding.', 'incalendar' ) );
		}
		check_admin_referer( 'incalendar_geocode_venues' );

		// Maps off: nothing is looked up, and nothing changes; back to the Maps tab, which says so.
		if ( ! self::on() ) {
			wp_safe_redirect( wp_get_referer() ?: InCalendar_Settings::page_url() . '#venues' );
			exit;
		}

		// The button is an explicit retry: a pause after a refusal ends, and venues tried before are tried again.
		delete_option( self::PAUSED_UNTIL );
		foreach ( self::venues_missing_coords() as $venue_id ) {
			delete_post_meta( $venue_id, '_incalendar_geo_tried' );
			self::queue( $venue_id, true );
		}
		$result = self::run_queue( self::bulk_budget( (int) ini_get( 'max_execution_time' ) ), PHP_INT_MAX );

		$redirect = add_query_arg(
			array(
				'incalendar-geo-located' => $result['located'],
				'incalendar-geo-failed'  => $result['failed'],
				'incalendar-geo-left'    => $result['left'],
			),
			wp_get_referer() ?: InCalendar_Settings::page_url() . '#venues'
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Coordinates for a venue: the ones stored on it. A venue without them joins the
	 * queue, and has none until the queue located it.
	 *
	 * @param int $venue_id Venue post ID.
	 * @return array|null ['lat' => float, 'lng' => float] or null.
	 */
	public static function coords( $venue_id ) {
		$lat = get_post_meta( $venue_id, '_incalendar_venue_lat', true );
		$lng = get_post_meta( $venue_id, '_incalendar_venue_lng', true );
		if ( is_numeric( $lat ) && is_numeric( $lng ) ) {
			return array( 'lat' => (float) $lat, 'lng' => (float) $lng );
		}

		// Never looked up while a visitor waits: the venue joins the queue, and its map shows once the queue located it.
		self::queue( $venue_id );

		return null;
	}

	/**
	 * The venue's address as one geocodable line ('' when unset).
	 *
	 * @param int $venue_id Venue post ID.
	 * @return string
	 */
	public static function address( $venue_id ) {
		$parts = array_filter(
			array(
				get_post_meta( $venue_id, '_incalendar_venue_address', true ),
				get_post_meta( $venue_id, '_incalendar_venue_city', true ),
				get_post_meta( $venue_id, '_incalendar_venue_state', true ),
				get_post_meta( $venue_id, '_incalendar_venue_zip', true ),
				get_post_meta( $venue_id, '_incalendar_venue_country', true ),
			)
		);
		return implode( ', ', $parts );
	}

	/**
	 * What a venue is looked up by: its address. A venue without one is not looked
	 * up by its name: a name such as "Fellowship Room" finds a place of that name
	 * anywhere in the world, and a wrong map is worse than none.
	 *
	 * @param int $venue_id Venue post ID.
	 * @return string '' when the venue has no address.
	 */
	public static function query( $venue_id ) {
		return self::address( $venue_id );
	}

	/**
	 * Puts a venue in the queue, due now unless it waits there already, and makes
	 * sure the queue's cron event is scheduled. A venue with coordinates, with
	 * nothing to look up, or whose address found nothing before is not queued, and
	 * leaves the queue if it was in it.
	 *
	 * @param int  $venue_id Venue post ID.
	 * @param bool $now      Due now even when queued already, with its temporary failures
	 *                       forgotten ("Locate venues now").
	 * @return bool Whether the venue is in the queue; false with maps off, when nothing is written.
	 */
	public static function queue( $venue_id, $now = false ) {
		$venue_id = (int) $venue_id;
		// Maps off: no venue joins the queue, and those in it keep their place.
		if ( ! self::on() || ! $venue_id || InCalendar_Post_Types::VENUE !== get_post_type( $venue_id ) || in_array( get_post_status( $venue_id ), array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}

		$query = self::query( $venue_id );
		if ( self::located( $venue_id ) || '' === $query || md5( $query ) === get_post_meta( $venue_id, '_incalendar_geo_tried', true ) ) {
			// A venue located by hand, or with nothing left to look up, takes its queue meta with it.
			if ( '' !== (string) get_post_meta( $venue_id, '_incalendar_geo_due', true ) ) {
				self::dequeue( $venue_id );
			}
			return false;
		}

		// A queued venue keeps its due time, which a temporary failure put off.
		if ( $now || '' === (string) get_post_meta( $venue_id, '_incalendar_geo_due', true ) ) {
			update_post_meta( $venue_id, '_incalendar_geo_due', time() );
		}
		if ( $now ) {
			delete_post_meta( $venue_id, '_incalendar_geo_tries' );
		}
		// The event comes when this venue is due, ten seconds from now at the soonest: a venue
		// a failure put off does not call it earlier, whatever page shows its map.
		self::schedule( max( 10, (int) get_post_meta( $venue_id, '_incalendar_geo_due', true ) - time() ) );

		return true;
	}

	/**
	 * Queues a venue created or updated through REST, once its meta is written.
	 * Action rest_after_insert_incalendar_venue.
	 *
	 * @param WP_Post $post The venue.
	 */
	public static function queue_after_rest( $post ) {
		self::queue( $post->ID );
	}

	/**
	 * Makes sure the queue's cron event comes in $delay seconds at the latest: an
	 * event due sooner stays, and one due later, as a pause or another venue's
	 * backoff left it, is brought forward. Never before a pause ends, nor within a
	 * minute of the last run, so runs stay a minute apart. WP-Cron unschedules an
	 * event before running it, so a run can schedule the next one.
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function schedule( $delay ) {
		$at   = max(
			time() + max( 0, (int) $delay ),
			(int) get_option( self::PAUSED_UNTIL, 0 ),
			(int) get_option( self::LAST_RUN, 0 ) + MINUTE_IN_SECONDS
		);
		$next = wp_next_scheduled( self::QUEUE_HOOK );
		if ( $next && $next <= $at ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::QUEUE_HOOK );
		}
		wp_schedule_single_event( $at, self::QUEUE_HOOK );
	}

	/**
	 * Schedules the queue again when venues wait in it: deactivation unschedules its
	 * event, and the venues keep their place. InCalendar_Install::install() calls it, and
	 * so does "Show maps" turned on again (settings_saved()). Never while maps are off.
	 */
	public static function resume() {
		if ( self::on() && self::queued_ids() ) {
			self::schedule( 60 );
		}
	}

	/**
	 * The queue's cron event: a few lookups, within 20 seconds.
	 */
	public static function run_cron() {
		self::run_queue( 20, self::QUEUE_BATCH );
	}

	/**
	 * Looks up the venues that are due, the first due first: $max at most, one every
	 * GAP seconds, and none that could end after $budget seconds. A temporary
	 * failure ends the run, and a refusal pauses the queue for a day. Then the cron
	 * event is scheduled for the venues left. With maps off, nothing is looked up: the
	 * venues keep their place and the event goes, until maps are on again (resume()).
	 *
	 * @param int $budget Seconds the lookups may take.
	 * @param int $max    Lookups at most.
	 * @return array 'located', 'failed' (found nothing, or kept failing) and 'left' (still queued).
	 */
	public static function run_queue( $budget, $max ) {
		$counts = array(
			'located' => 0,
			'failed'  => 0,
			'left'    => 0,
		);
		if ( ! self::on() ) {
			wp_unschedule_hook( self::QUEUE_HOOK );
			$counts['left'] = count( self::queued_ids() );

			return $counts;
		}
		if ( (int) get_option( self::PAUSED_UNTIL, 0 ) > time() || ! self::lock() ) {
			return self::finish( $counts );
		}
		// The next run a minute after this one at the soonest, and one even if this run is
		// stopped before its end (a time limit, a fatal error): once its lock is left behind.
		update_option( self::LAST_RUN, time(), false );
		self::schedule( self::LOCK_TTL + MINUTE_IN_SECONDS );

		$due     = get_posts(
			array(
				'post_type'      => InCalendar_Post_Types::VENUE,
				'post_status'    => 'any',
				'posts_per_page' => min( (int) $max, 500 ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The queue: a few venues, by due time.
					'incalendar_due' => array(
						'key'     => '_incalendar_geo_due',
						'value'   => time(),
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
				'orderby'        => array(
					'incalendar_due' => 'ASC',
					'ID'      => 'ASC',
				),
			)
		);
		$started = microtime( true );
		$last    = 0;
		$done    = 0;
		foreach ( $due as $venue_id ) {
			if ( $done >= $max ) {
				break;
			}
			$venue_id = (int) $venue_id;
			$query    = self::query( $venue_id );
			if ( self::located( $venue_id ) || '' === $query || md5( $query ) === get_post_meta( $venue_id, '_incalendar_geo_tried', true ) ) {
				// Located by hand, or nothing to look up any more, since it was queued.
				self::dequeue( $venue_id );
				continue;
			}

			// One request a second, and no lookup that could pass the budget.
			$wait = $last ? max( 0, $last + self::GAP - microtime( true ) ) : 0;
			if ( microtime( true ) - $started + $wait + self::TIMEOUT > $budget ) {
				break;
			}
			if ( $wait > 0 ) {
				usleep( (int) ceil( $wait * 1000000 ) );
			}
			$result = self::classify( self::lookup( $query ) );
			$last   = microtime( true );
			++$done;

			if ( 'found' === $result['outcome'] ) {
				update_post_meta( $venue_id, '_incalendar_venue_lat', $result['coords']['lat'] );
				update_post_meta( $venue_id, '_incalendar_venue_lng', $result['coords']['lng'] );
				self::dequeue( $venue_id );
				InCalendar_Logger::info(
					'Geocoded venue',
					array(
						'venue_id' => $venue_id,
						'query'    => $query,
						'coords'   => $result['coords'],
					)
				);
				++$counts['located'];
				continue;
			}

			if ( 'none' === $result['outcome'] ) {
				// Nothing at that address: not looked up again until it changes.
				update_post_meta( $venue_id, '_incalendar_geo_tried', md5( $query ) );
				self::dequeue( $venue_id );
				InCalendar_Logger::warning(
					'Geocoding found no match for venue — enter Latitude/Longitude on the venue to place its map',
					array(
						'venue_id' => $venue_id,
						'query'    => $query,
					)
				);
				++$counts['failed'];
				continue;
			}

			if ( 'blocked' === $result['outcome'] ) {
				// How Nominatim refuses a site: the whole queue waits a day, and no venue counts a try.
				update_option( self::PAUSED_UNTIL, time() + DAY_IN_SECONDS, false );
				InCalendar_Logger::warning( 'OpenStreetMap refused the geocoding requests (403); venues will be located again in a day', array( 'status' => $result['status'] ) );
				break;
			}

			// A temporary failure: tried again later, five minutes after the first, doubling up to a day.
			$tries = (int) get_post_meta( $venue_id, '_incalendar_geo_tries', true ) + 1;
			if ( $tries >= self::MAX_TRIES ) {
				// Failing for too long: the address counts as tried, and the venue leaves the queue.
				update_post_meta( $venue_id, '_incalendar_geo_tried', md5( $query ) );
				self::dequeue( $venue_id );
				InCalendar_Logger::warning(
					'Geocoding kept failing for venue; it is tried again when its address changes, or with Locate venues now',
					array(
						'venue_id' => $venue_id,
						'query'    => $query,
						'status'   => $result['status'],
					)
				);
				++$counts['failed'];
			} else {
				update_post_meta( $venue_id, '_incalendar_geo_tries', $tries );
				update_post_meta( $venue_id, '_incalendar_geo_due', time() + self::backoff( $tries ) );
				InCalendar_Logger::warning(
					'Geocoding is unavailable; the venue will be tried again',
					array(
						'venue_id' => $venue_id,
						'status'   => $result['status'],
						'tries'    => $tries,
					)
				);
			}
			// The next lookups would most likely fail the same way: the run ends.
			break;
		}
		if ( $done ) {
			// The minute before the next run counts from this run's last lookup, not from its
			// start, so no minute sees more than four lookups, however long these took.
			update_option( self::LAST_RUN, time(), false );
		}
		self::unlock();

		return self::finish( $counts );
	}

	/**
	 * What a Nominatim answer means for the venue looked up.
	 *
	 * @param array|WP_Error $response The answer, as wp_remote_get() gives it.
	 * @return array 'outcome': 'found'; 'none', nothing at that address (a 200 without a
	 *               result, or a 4xx but 403, 408 and 429); 'blocked', Nominatim refusing
	 *               the site (403); 'retry', anything that may pass. 'status': the HTTP
	 *               status, 0 without an answer. 'coords': array( 'lat', 'lng' ) as floats
	 *               when found, else null.
	 */
	public static function classify( $response ) {
		$result = array(
			'outcome' => 'retry',
			'status'  => 0,
			'coords'  => null,
		);
		if ( is_wp_error( $response ) ) {
			return $result;
		}

		$status           = (int) wp_remote_retrieve_response_code( $response );
		$result['status'] = $status;
		if ( 200 === $status ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) ) {
				// Not JSON: a page of a proxy, or an answer cut short.
				return $result;
			}
			if ( isset( $data[0]['lat'], $data[0]['lon'] ) && is_numeric( $data[0]['lat'] ) && is_numeric( $data[0]['lon'] ) ) {
				$result['outcome'] = 'found';
				$result['coords']  = array(
					'lat' => (float) $data[0]['lat'],
					'lng' => (float) $data[0]['lon'],
				);
			} else {
				$result['outcome'] = 'none';
			}
			return $result;
		}

		if ( 403 === $status ) {
			$result['outcome'] = 'blocked';
		} elseif ( $status >= 400 && $status < 500 && 408 !== $status && 429 !== $status ) {
			// The request itself is wrong for this address: asking again gives the same answer.
			$result['outcome'] = 'none';
		}

		return $result;
	}

	/**
	 * How long a venue waits after a temporary failure: five minutes after the first,
	 * doubling with each one, a day at most.
	 *
	 * @param int $tries Temporary failures so far, from 1.
	 * @return int Seconds.
	 */
	public static function backoff( $tries ) {
		return (int) min( DAY_IN_SECONDS, 300 * pow( 2, max( 0, (int) $tries - 1 ) ) );
	}

	/**
	 * Seconds "Locate venues now" may spend on lookups: 20, or the PHP time limit
	 * minus 5 when that is less, never under 6 (one lookup with its timeout).
	 *
	 * @param int $limit The PHP time limit (max_execution_time), in seconds; 0 for none.
	 * @return int
	 */
	public static function bulk_budget( $limit ) {
		$limit = (int) $limit;

		return $limit <= 0 ? 20 : max( 6, min( 20, $limit - 5 ) );
	}

	/**
	 * Whether a venue has both coordinates.
	 *
	 * @param int $venue_id Venue post ID.
	 * @return bool
	 */
	private static function located( $venue_id ) {
		return is_numeric( get_post_meta( $venue_id, '_incalendar_venue_lat', true ) ) && is_numeric( get_post_meta( $venue_id, '_incalendar_venue_lng', true ) );
	}

	/**
	 * Counts the venues still queued, and schedules the cron event for the first one
	 * due: a minute from now at the soonest, and not before a pause ends. The event
	 * the run left in case it was stopped goes, and so does one an empty queue no
	 * longer needs.
	 *
	 * @param array $counts 'located' and 'failed'.
	 * @return array The counts, with 'left'.
	 */
	private static function finish( array $counts ) {
		// Unscheduled before the queue is read: a venue queued meanwhile schedules its own event again.
		wp_unschedule_hook( self::QUEUE_HOOK );
		$queued         = self::queued_ids();
		$counts['left'] = count( $queued );
		if ( $queued ) {
			self::schedule( max( 60, (int) get_option( self::PAUSED_UNTIL, 0 ) - time(), (int) get_post_meta( $queued[0], '_incalendar_geo_due', true ) - time() ) );
		}

		return $counts;
	}

	/**
	 * The venues in the queue, the first due first. A trashed venue is not counted
	 * ('any' leaves the trash out), and is queued again if restored; a deleted one
	 * takes its queue meta with it.
	 *
	 * @return int[]
	 */
	private static function queued_ids() {
		return get_posts(
			array(
				'post_type'      => InCalendar_Post_Types::VENUE,
				'post_status'    => 'any',
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The queue: a few venues, by due time.
					'incalendar_due' => array(
						'key'     => '_incalendar_geo_due',
						'compare' => 'EXISTS',
						'type'    => 'NUMERIC',
					),
				),
				'orderby'        => array(
					'incalendar_due' => 'ASC',
					'ID'      => 'ASC',
				),
			)
		);
	}

	/**
	 * Takes a venue out of the queue.
	 *
	 * @param int $venue_id Venue post ID.
	 */
	private static function dequeue( $venue_id ) {
		delete_post_meta( $venue_id, '_incalendar_geo_due' );
		delete_post_meta( $venue_id, '_incalendar_geo_tries' );
	}

	/**
	 * Takes the queue for this run, so two runs never look up at once. The lock is an
	 * option inserted only where none exists, in one statement, so two runs cannot
	 * both take it. Its autoload is 'no' rather than 'off', which WordPress before
	 * 6.6 does not know.
	 *
	 * @return bool Whether this run holds the lock.
	 */
	private static function lock() {
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic lock, taken as WP_Upgrader::create_lock() takes one.
		$taken = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK, (string) $now ) );
		if ( ! $taken ) {
			// A lock older than LOCK_TTL was left by a run that died. Only one run can take it over:
			// the DELETE leaves a fresh lock alone, and INSERT IGNORE lets one row in.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", self::LOCK, $now - self::LOCK_TTL ) );
			$taken = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK, (string) $now ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_delete( self::LOCK, 'options' );

		return 1 === $taken;
	}

	/**
	 * Releases the queue at the end of a run.
	 */
	private static function unlock() {
		delete_option( self::LOCK );
		wp_cache_delete( self::LOCK, 'options' );
	}

	/**
	 * One Nominatim lookup. Requires a descriptive User-Agent per their
	 * usage policy.
	 *
	 * @param string $query The venue's address.
	 * @return array|WP_Error The answer, as wp_remote_get() gives it.
	 */
	protected static function lookup( $query ) {
		return wp_remote_get(
			'https://nominatim.openstreetmap.org/search?format=json&limit=1&q=' . rawurlencode( $query ),
			array(
				'timeout'    => self::TIMEOUT,
				'user-agent' => 'inCalendar WordPress plugin (' . home_url() . ')',
			)
		);
	}
}
