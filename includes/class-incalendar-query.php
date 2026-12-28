<?php
/**
 * Reads of the occurrences table.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The occurrences table is inCalendar's own: WP_Query cannot read it, and what it answers
// depends on the current time, so the rows are read directly and are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * All event queries go through the occurrences table, so recurring
 * and single events are handled identically and date sorting is indexed.
 *
 * Every query is one prepared statement: the optional search goes in as
 * placeholders that match everything when the term is empty, and the
 * optional taxonomy filters as joins whose term ids are placeholders too.
 * The search reads a password-protected event's title only, as WordPress's
 * own search does for visitors: its content is what the password keeps.
 */
class InCalendar_Query {

	/**
	 * Upcoming occurrences from now.
	 *
	 * @param int    $limit   Max rows.
	 * @param int    $offset  Offset for pagination.
	 * @param string $search  Optional title/content search term.
	 * @param array  $filters Optional taxonomy filters: term ids by taxonomy name (see filter_joins()).
	 * @return array Rows of {event_id, start_dt, end_dt, all_day}.
	 */
	public static function upcoming( $limit = 10, $offset = 0, $search = '', $filters = array() ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$like   = self::search_like( $search );
		$params = array();
		$joins  = self::filter_joins( $filters, $params );
		$listed = self::listed_condition( 'o.event_id' );

		$sql = "SELECT DISTINCT o.event_id, o.start_dt, o.end_dt, o.all_day
			 FROM {$wpdb->prefix}incalendar_occurrences o
			 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
			 {$joins}
			 WHERE o.end_dt >= %s
			 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
			 AND {$listed}
			 ORDER BY o.start_dt ASC
			 LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds literals, table names and placeholders only; filter_joins() adds nothing but placeholders, listed_condition() literals only, and every value is passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $now, $like, $like, $like, $limit, $offset ) ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * The upcoming events, each once, at its next occurrence, soonest first, with the
	 * venue it names: what an add-on's map of the upcoming events draws. A weekly event is one row, not one per
	 * week. The same events as upcoming(): published, listed, matching the search and
	 * the filters.
	 *
	 * @param string $search  Optional title/content search term.
	 * @param array  $filters Optional taxonomy filters: term ids by taxonomy name (see filter_joins()).
	 * @param int    $limit   Max events.
	 * @return array Rows of {event_id, start_dt, end_dt, all_day, venue_id}; venue_id is null or '0' without a venue.
	 */
	public static function upcoming_events( $search = '', $filters = array(), $limit = 500 ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$like   = self::search_like( $search );
		$params = array();
		$joins  = self::filter_joins( $filters, $params );
		$listed = self::listed_condition( 'o.event_id' );

		$sql = "SELECT n.event_id, n.start_dt, MIN( e.end_dt ) AS end_dt, MAX( e.all_day ) AS all_day, MAX( v.meta_value ) AS venue_id
			 FROM (
				 SELECT o.event_id, MIN( o.start_dt ) AS start_dt
				 FROM {$wpdb->prefix}incalendar_occurrences o
				 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
				 {$joins}
				 WHERE o.end_dt >= %s
				 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
				 AND {$listed}
				 GROUP BY o.event_id
			 ) n
			 INNER JOIN {$wpdb->prefix}incalendar_occurrences e ON e.event_id = n.event_id AND e.start_dt = n.start_dt
			 LEFT JOIN {$wpdb->postmeta} v ON v.post_id = n.event_id AND v.meta_key = '_incalendar_venue_id'
			 GROUP BY n.event_id, n.start_dt
			 ORDER BY n.start_dt ASC, n.event_id ASC
			 LIMIT %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds literals, table names and placeholders only; filter_joins() adds nothing but placeholders, listed_condition() literals only, and every value is passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $now, $like, $like, $like, max( 1, (int) $limit ) ) ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * Past occurrences, most recent first.
	 *
	 * @param int    $limit   Max rows.
	 * @param int    $offset  Offset for pagination.
	 * @param string $search  Optional title/content search term.
	 * @param array  $filters Optional taxonomy filters: term ids by taxonomy name.
	 * @return array Rows of {event_id, start_dt, end_dt, all_day}.
	 */
	public static function past( $limit = 10, $offset = 0, $search = '', $filters = array() ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$like   = self::search_like( $search );
		$params = array();
		$joins  = self::filter_joins( $filters, $params );
		$listed = self::listed_condition( 'o.event_id' );

		$sql = "SELECT DISTINCT o.event_id, o.start_dt, o.end_dt, o.all_day
			 FROM {$wpdb->prefix}incalendar_occurrences o
			 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
			 {$joins}
			 WHERE o.end_dt < %s
			 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
			 AND {$listed}
			 ORDER BY o.start_dt DESC
			 LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds literals, table names and placeholders only; filter_joins() adds nothing but placeholders, listed_condition() literals only, and every value is passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $now, $like, $like, $like, $limit, $offset ) ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * The LIKE pattern of a search term, or '' with no search. An empty pattern makes the
	 * search condition of a query true for every row, so one prepared statement serves both.
	 *
	 * @param string $search Raw search term.
	 * @return string
	 */
	protected static function search_like( $search ) {
		global $wpdb;
		$search = trim( (string) $search );
		if ( '' === $search ) {
			return '';
		}
		return '%' . $wpdb->esc_like( $search ) . '%';
	}

	/**
	 * The SQL condition that leaves out the events hidden from listings: true for an
	 * event without _incalendar_hide_from_listings = '1'. Literals only, so it adds no
	 * placeholder to the statement around it.
	 *
	 * @param string $column The column with the event's ID: 'o.event_id', or the posts table's ID.
	 * @return string SQL; '1 = 0', which matches nothing, for any other column.
	 */
	public static function listed_condition( $column ) {
		global $wpdb;
		if ( ! in_array( $column, array( 'o.event_id', $wpdb->posts . '.ID' ), true ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'The column must be o.event_id or the ID of the posts table.', 'incalendar' ), '1.0.0' );
			return '1 = 0';
		}

		return "NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} incalendar_hidden WHERE incalendar_hidden.post_id = {$column} AND incalendar_hidden.meta_key = '_incalendar_hide_from_listings' AND incalendar_hidden.meta_value = '1' )";
	}

	/**
	 * The joins that keep only the events in given terms: one per taxonomy, each
	 * matching any of its term ids. The SQL holds placeholders only; the values go
	 * into $params, in order, for prepare().
	 *
	 * A taxonomy whose term list is empty keeps nothing: the filter asked for a term
	 * that does not exist. The caller passes the children of a term along with it.
	 *
	 * @param array $filters Term ids by taxonomy name, for example array( 'incalendar_category' => array( 3, 7 ) );
	 *                       under '_venue', venue ids, matched through the event's venue meta, and under
	 *                       '_organizer', organizer ids, through its organizer meta (one per event).
	 * @param array $params  Receives the taxonomy names and ids, in the order of the placeholders.
	 * @return string
	 */
	protected static function filter_joins( $filters, array &$params ) {
		global $wpdb;
		$sql = '';
		$i   = 0;

		foreach ( (array) $filters as $taxonomy => $ids ) {
			$taxonomy = sanitize_key( (string) $taxonomy );
			if ( '' === $taxonomy ) {
				continue;
			}
			$i++;
			$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
			if ( ! $ids ) {
				$ids = array( 0 ); // No such term: nothing matches.
			}
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

			if ( '_venue' === $taxonomy || '_organizer' === $taxonomy ) {
				$key  = '_venue' === $taxonomy ? '_incalendar_venue_id' : '_incalendar_organizer_id';
				$sql .= " INNER JOIN {$wpdb->postmeta} vm{$i} ON vm{$i}.post_id = o.event_id AND vm{$i}.meta_key = '{$key}' AND vm{$i}.meta_value IN ({$placeholders})";
				foreach ( $ids as $id ) {
					$params[] = (string) $id;
				}
				continue;
			}

			$sql .= " INNER JOIN {$wpdb->term_relationships} tr{$i} ON tr{$i}.object_id = o.event_id"
				. " INNER JOIN {$wpdb->term_taxonomy} tt{$i} ON tt{$i}.term_taxonomy_id = tr{$i}.term_taxonomy_id AND tt{$i}.taxonomy = %s AND tt{$i}.term_id IN ({$placeholders})";
			$params[]     = $taxonomy;
			foreach ( $ids as $id ) {
				$params[] = $id;
			}
		}

		return $sql;
	}

	/**
	 * Occurrences of events at one venue. Upcoming (soonest first) or past
	 * (most recent first) — venue pages fall back to past events so a site
	 * full of archive material never shows an empty page.
	 *
	 * @param int  $venue_id Venue post ID.
	 * @param bool $upcoming Upcoming (true) or past (false).
	 * @param int  $limit    Max rows.
	 * @return array
	 */
	public static function by_venue( $venue_id, $upcoming = true, $limit = 50 ) {
		return self::by_meta( '_incalendar_venue_id', $venue_id, $upcoming, $limit );
	}

	/**
	 * Occurrences of events by one organizer (see by_venue for semantics).
	 *
	 * @param int  $organizer_id Organizer post ID.
	 * @param bool $upcoming     Upcoming (true) or past (false).
	 * @param int  $limit        Max rows.
	 * @return array
	 */
	public static function by_organizer( $organizer_id, $upcoming = true, $limit = 50 ) {
		return self::by_meta( '_incalendar_organizer_id', $organizer_id, $upcoming, $limit );
	}

	/**
	 * Occurrences of events that carry a post meta value (a venue or an organizer id).
	 *
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Meta value: the linked post's id.
	 * @param bool   $upcoming Upcoming (true) or past (false).
	 * @param int    $limit    Max rows.
	 * @return array
	 */
	protected static function by_meta( $meta_key, $post_id, $upcoming, $limit ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$listed = self::listed_condition( 'o.event_id' );

		// Upcoming and past differ only in the comparison and the order, which are fixed strings.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listed_condition() returns literals only.
		if ( $upcoming ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = o.event_id AND pm.meta_key = %s AND pm.meta_value = %s
					 WHERE o.end_dt >= %s
					 AND {$listed}
					 ORDER BY o.start_dt ASC
					 LIMIT %d",
					$meta_key,
					(string) (int) $post_id,
					$now,
					$limit
				)
			);
		} else {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = o.event_id AND pm.meta_key = %s AND pm.meta_value = %s
					 WHERE o.end_dt < %s
					 AND {$listed}
					 ORDER BY o.start_dt DESC
					 LIMIT %d",
					$meta_key,
					(string) (int) $post_id,
					$now,
					$limit
				)
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows ? $rows : array();
	}

	/**
	 * Occurrences of events in one term of an event taxonomy (see by_venue for semantics).
	 *
	 * @param int    $term_id  Term ID.
	 * @param bool   $upcoming Upcoming (true) or past (false).
	 * @param int    $limit    Max rows.
	 * @param string $taxonomy Taxonomy name; the event categories by default.
	 * @return array
	 */
	public static function by_term( $term_id, $upcoming = true, $limit = 100, $taxonomy = InCalendar_Post_Types::CATEGORY ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$listed = self::listed_condition( 'o.event_id' );

		// Upcoming and past differ only in the comparison and the order, which are fixed strings.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listed_condition() returns literals only.
		if ( $upcoming ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
					 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = o.event_id
					 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.term_id = %d AND tt.taxonomy = %s
					 WHERE o.end_dt >= %s
					 AND {$listed}
					 ORDER BY o.start_dt ASC
					 LIMIT %d",
					$term_id,
					$taxonomy,
					$now,
					$limit
				)
			);
		} else {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
					 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = o.event_id
					 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.term_id = %d AND tt.taxonomy = %s
					 WHERE o.end_dt < %s
					 AND {$listed}
					 ORDER BY o.start_dt DESC
					 LIMIT %d",
					$term_id,
					$taxonomy,
					$now,
					$limit
				)
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows ? $rows : array();
	}

	/**
	 * Occurrences inside a date range (inclusive), for month/day views.
	 *
	 * @param string $from    'Y-m-d' start of range.
	 * @param string $to      'Y-m-d' end of range.
	 * @param string $search  Optional title/content search term.
	 * @param array  $filters Optional taxonomy filters: term ids by taxonomy name.
	 * @return array
	 */
	public static function in_range( $from, $to, $search = '', $filters = array() ) {
		global $wpdb;
		$like   = self::search_like( $search );
		$params = array();
		$joins  = self::filter_joins( $filters, $params );
		$listed = self::listed_condition( 'o.event_id' );

		$sql = "SELECT DISTINCT o.event_id, o.start_dt, o.end_dt, o.all_day
			 FROM {$wpdb->prefix}incalendar_occurrences o
			 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
			 {$joins}
			 WHERE o.start_dt <= %s AND o.end_dt >= %s
			 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
			 AND {$listed}
			 ORDER BY o.start_dt ASC
			 LIMIT 500";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds literals, table names and placeholders only; filter_joins() adds nothing but placeholders, listed_condition() literals only, and every value is passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $to . ' 23:59:59', $from . ' 00:00:00', $like, $like, $like ) ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * The nearest day before or after one that has an event the calendar shows:
	 * published, listed, and matching the search and the filters, as in_range()
	 * reads a day. After: the day the first occurrence that starts after the day
	 * starts. Before: the day the last occurrence that starts before the day starts.
	 * One row, read in the order of the start_dt index.
	 *
	 * @param string $day       The day, 'Y-m-d'.
	 * @param string $direction 'previous', else the next.
	 * @param string $search    Optional title/content search term.
	 * @param array  $filters   Optional taxonomy filters: term ids by taxonomy name.
	 * @return string The day, 'Y-m-d'; '' when there is none.
	 */
	public static function nearest_day( $day, $direction, $search = '', $filters = array() ) {
		global $wpdb;
		$like   = self::search_like( $search );
		$params = array();
		$joins  = self::filter_joins( $filters, $params );
		$listed = self::listed_condition( 'o.event_id' );

		// The two directions differ only in the comparison and the order, which are fixed strings.
		if ( 'previous' === $direction ) {
			$bound = $day . ' 00:00:00';
			$sql   = "SELECT o.start_dt
				 FROM {$wpdb->prefix}incalendar_occurrences o
				 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
				 {$joins}
				 WHERE o.start_dt < %s
				 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
				 AND {$listed}
				 ORDER BY o.start_dt DESC
				 LIMIT 1";
		} else {
			$bound = gmdate( 'Y-m-d', strtotime( $day . ' +1 day' ) ) . ' 00:00:00';
			$sql   = "SELECT o.start_dt
				 FROM {$wpdb->prefix}incalendar_occurrences o
				 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish'
				 {$joins}
				 WHERE o.start_dt >= %s
				 AND ( %s = '' OR p.post_title LIKE %s OR ( p.post_password = '' AND p.post_content LIKE %s ) )
				 AND {$listed}
				 ORDER BY o.start_dt ASC
				 LIMIT 1";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds literals, table names and placeholders only; filter_joins() adds nothing but placeholders, listed_condition() literals only, and every value is passed to prepare().
		$start = $wpdb->get_var( $wpdb->prepare( $sql, array_merge( $params, array( $bound, $like, $like, $like ) ) ) );

		return $start ? substr( (string) $start, 0, 10 ) : '';
	}

	/**
	 * Next occurrence row for a single event (used on single event pages).
	 *
	 * @param int $event_id Event post ID.
	 * @return object|null
	 */
	public static function next_occurrence( $event_id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT start_dt, end_dt, all_day FROM {$wpdb->prefix}incalendar_occurrences
				 WHERE event_id = %d AND end_dt >= %s
				 ORDER BY start_dt ASC LIMIT 1",
				$event_id,
				current_time( 'mysql' )
			)
		);

		if ( ! $row ) {
			// Past event: show its (last) occurrence rather than nothing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT start_dt, end_dt, all_day FROM {$wpdb->prefix}incalendar_occurrences
					 WHERE event_id = %d ORDER BY start_dt DESC LIMIT 1",
					$event_id
				)
			);
		}

		return $row;
	}

	/**
	 * Every occurrence row of one event, oldest first (used by the
	 * single-event iCal export so recurring series import completely).
	 *
	 * @param int $event_id Event post ID.
	 * @return array
	 */
	public static function occurrences( $event_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event_id, start_dt, end_dt, all_day FROM {$wpdb->prefix}incalendar_occurrences
				 WHERE event_id = %d ORDER BY start_dt ASC",
				$event_id
			)
		);
		return $rows ? $rows : array();
	}

	/**
	 * The occurrence just before or just after an event, site-wide: the previous and
	 * next events on its page. The event stands at the occurrence its page shows
	 * (next_occurrence()); occurrences are ordered by start, and those that start
	 * together by event ID, so every event has one place in the order. The event's
	 * other dates are left out, and so are the events hidden from listings,
	 * unpublished or protected by a password.
	 *
	 * @param int    $event_id  The event.
	 * @param string $direction 'previous', else the next.
	 * @return object|null Row {event_id, start_dt, end_dt, all_day}, or null when there is none.
	 */
	public static function adjacent( $event_id, $direction ) {
		global $wpdb;
		$event_id   = (int) $event_id;
		$occurrence = self::next_occurrence( $event_id );
		if ( ! $occurrence ) {
			return null;
		}
		$ref    = $occurrence->start_dt;
		$listed = self::listed_condition( 'o.event_id' );

		// The two directions differ only in the comparisons and the order, which are fixed strings.
		// The WHERE is a range on start_dt, so the start_event index gives the order and LIMIT 1
		// stops at the first row.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listed_condition() returns literals only.
		if ( 'previous' === $direction ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish' AND p.post_password = ''
					 WHERE o.event_id <> %d AND o.start_dt <= %s AND ( o.start_dt < %s OR o.event_id < %d )
					 AND {$listed}
					 ORDER BY o.start_dt DESC, o.event_id DESC
					 LIMIT 1",
					$event_id,
					$ref,
					$ref,
					$event_id
				)
			);
		} else {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $listed is listed_condition()'s text: literals and one of two fixed column names.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT o.event_id, o.start_dt, o.end_dt, o.all_day
					 FROM {$wpdb->prefix}incalendar_occurrences o
					 INNER JOIN {$wpdb->posts} p ON p.ID = o.event_id AND p.post_status = 'publish' AND p.post_password = ''
					 WHERE o.event_id <> %d AND o.start_dt >= %s AND ( o.start_dt > %s OR o.event_id > %d )
					 AND {$listed}
					 ORDER BY o.start_dt ASC, o.event_id ASC
					 LIMIT 1",
					$event_id,
					$ref,
					$ref,
					$event_id
				)
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/**
	 * Human-readable date range for an occurrence, honoring site formats.
	 *
	 * @param string $start_dt Start, 'Y-m-d H:i:s'.
	 * @param string $end_dt   End, 'Y-m-d H:i:s'.
	 * @param bool   $all_day  Whether the occurrence lasts whole days.
	 * @return string
	 */
	public static function format_range( $start_dt, $end_dt, $all_day ) {
		$date_format = get_option( 'date_format', 'F j, Y' );
		$time_format = get_option( 'time_format', 'g:i a' );

		$start_ts = strtotime( $start_dt );
		$end_ts   = strtotime( $end_dt );
		$same_day = gmdate( 'Y-m-d', $start_ts ) === gmdate( 'Y-m-d', $end_ts );

		if ( $all_day ) {
			return $same_day
				? date_i18n( $date_format, $start_ts )
				: date_i18n( $date_format, $start_ts ) . ' – ' . date_i18n( $date_format, $end_ts );
		}

		if ( $same_day ) {
			return date_i18n( $date_format, $start_ts ) . ', ' . date_i18n( $time_format, $start_ts ) . ' – ' . date_i18n( $time_format, $end_ts );
		}

		return date_i18n( $date_format . ' ' . $time_format, $start_ts ) . ' – ' . date_i18n( $date_format . ' ' . $time_format, $end_ts );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
