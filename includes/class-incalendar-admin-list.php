<?php
/**
 * The events list in wp-admin.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Events → All Events: the columns Title, Categories, Start, End, Repeats,
 * Registrations and Date (the event categories' column in place of the tags';
 * Start and End sortable), a category and a venue filter, Upcoming and Past
 * views, and the event's status, featured and hidden flags as post states next
 * to its title.
 *
 * The category filter is WordPress's own query variable of the event
 * categories (?incalendar_category={slug}), the one term links use too. The venue
 * filter is the calendar's venue parameter (InCalendar_Views::VENUE_PARAM), and the
 * views the calendar's scope parameter (WHEN_PARAM): no taxonomy inCalendar
 * registers can take either name (InCalendar_Post_Types::is_parameter_slug()), while
 * incalendar_venue is the venue post type's own query variable. The default order
 * stays WordPress's until a column is sorted.
 */
class InCalendar_Admin_List {

	/**
	 * The parameter of the Upcoming and Past views: the calendar's scope parameter,
	 * here 'upcoming' or 'past'.
	 */
	const WHEN_PARAM = 'incalendar_scope';

	/**
	 * What the Registrations column read of the events of the list's page, all at once
	 * (registrations_known()), by event ID.
	 *
	 * @var array
	 */
	private static $known = array();

	/**
	 * The query whose events $known holds, by its object hash; '' before the first.
	 *
	 * @var string
	 */
	private static $known_for = '';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_filter( 'manage_taxonomies_for_' . InCalendar_Post_Types::EVENT . '_columns', array( __CLASS__, 'taxonomy_columns' ) );
		add_filter( 'manage_' . InCalendar_Post_Types::EVENT . '_posts_columns', array( __CLASS__, 'columns' ), 20 );
		add_action( 'manage_' . InCalendar_Post_Types::EVENT . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'manage_edit-' . InCalendar_Post_Types::EVENT . '_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filters' ), 10, 2 );
		add_filter( 'views_edit-' . InCalendar_Post_Types::EVENT, array( __CLASS__, 'views' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'query' ) );
		add_filter( 'posts_where', array( __CLASS__, 'where' ), 10, 2 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );
	}

	/* -------------------------------------------------------------- Columns */

	/**
	 * The taxonomies the events list draws a column for, as WordPress draws them: the
	 * event categories first, each term a link that filters the list by
	 * ?incalendar_category={slug}, then the taxonomies an add-on registers. No Tags column: tags
	 * are shared with posts, and stay editable on the event. Filter
	 * manage_taxonomies_for_incalendar_event_columns.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 * @return string[]
	 */
	public static function taxonomy_columns( $taxonomies ) {
		$others = array_diff( (array) $taxonomies, array( InCalendar_Post_Types::CATEGORY, InCalendar_Post_Types::TAG ) );

		return array_merge( array( InCalendar_Post_Types::CATEGORY ), array_values( $others ) );
	}

	/**
	 * Adds the Start and End columns before Repeats (InCalendar_Meta::event_columns() adds it
	 * first), else before Date, else at the end; then Registrations after Repeats, else
	 * before Date, else at the end; and names the event categories' column "Categories":
	 * every row is an event. Filter manage_incalendar_event_posts_columns.
	 *
	 * @param array $columns Column key => label.
	 * @return array
	 */
	public static function columns( $columns ) {
		$dates  = array(
			'incalendar_start' => __( 'Start', 'incalendar' ),
			'incalendar_end'   => __( 'End', 'incalendar' ),
		);
		$before = '';
		foreach ( array( 'incalendar_recurrence', 'date' ) as $key ) {
			if ( isset( $columns[ $key ] ) ) {
				$before = $key;
				break;
			}
		}

		$new = array();
		foreach ( (array) $columns as $key => $label ) {
			if ( $key === $before ) {
				$new = array_merge( $new, $dates );
			}
			$new[ $key ] = $label;
		}
		if ( '' === $before ) {
			$new = array_merge( $new, $dates );
		}

		// Registrations after Repeats, else before Date, else at the end.
		$counts = array( 'incalendar_registrations' => __( 'Registrations', 'incalendar' ) );
		$placed = array();
		foreach ( $new as $key => $label ) {
			if ( 'date' === $key && ! isset( $new['incalendar_recurrence'] ) ) {
				$placed = array_merge( $placed, $counts );
			}
			$placed[ $key ] = $label;
			if ( 'incalendar_recurrence' === $key ) {
				$placed = array_merge( $placed, $counts );
			}
		}
		$new = isset( $placed['incalendar_registrations'] ) ? $placed : array_merge( $placed, $counts );

		$category = 'taxonomy-' . InCalendar_Post_Types::CATEGORY;
		if ( isset( $new[ $category ] ) ) {
			$new[ $category ] = __( 'Categories', 'incalendar' );
		}

		return $new;
	}

	/**
	 * Prints an event's cell of the Registrations column, or its first start or end in
	 * the Start and End columns: a recurring event's first date, and its time on a line
	 * of its own, as WordPress's Date column puts the date under the status; the date
	 * alone when the event lasts all day. Action manage_incalendar_event_posts_custom_column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id The event.
	 */
	public static function column_content( $column, $post_id ) {
		if ( 'incalendar_registrations' === $column ) {
			echo self::registrations_cell( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in registrations_cell().
			return;
		}
		if ( 'incalendar_start' !== $column && 'incalendar_end' !== $column ) {
			return;
		}
		$value = (string) get_post_meta( $post_id, 'incalendar_start' === $column ? '_incalendar_start' : '_incalendar_end', true );
		$time  = '' === $value ? false : strtotime( $value );
		if ( false === $time ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No date', 'incalendar' ) . '</span>';
			return;
		}
		echo esc_html( date_i18n( (string) get_option( 'date_format', 'F j, Y' ), $time ) );
		if ( ! get_post_meta( $post_id, '_incalendar_all_day', true ) ) {
			echo '<br />' . esc_html( date_i18n( (string) get_option( 'time_format', 'g:i a' ), $time ) );
		}
	}

	/**
	 * An event's cell of the Registrations column: the seats taken of the next upcoming
	 * date, or of the series, out of its capacity ("12/40"), or alone without a limit
	 * ("12"), linked to its attendees; a dash for an event that neither takes
	 * registrations nor has any. Nothing is asked of the registration tables before
	 * they exist. On the events list what the cells show is read once for the whole
	 * page (registrations_known()), never a row at a time.
	 *
	 * @param int $post_id The event.
	 * @return string HTML, escaped.
	 */
	public static function registrations_cell( $post_id ) {
		$post_id = (int) $post_id;
		$known   = self::registrations_known( $post_id );
		$has     = InCalendar_Registration_Meta::is_enabled( $post_id ) || ( InCalendar_Install::registrations_ready() && ( null !== $known ? $known['has'] : InCalendar_Registration_Store::has_registrations( $post_id ) ) );
		if ( ! $has ) {
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No registrations', 'incalendar' ) . '</span>';
		}
		$summary = InCalendar_Registration_Meta::summary( $post_id, null !== $known ? $known : array() );
		$taken   = (int) $summary['taken'];
		$said    = InCalendar_Registration_Meta::taken_text( $taken, $summary['capacity'] );
		if ( null === $summary['capacity'] ) {
			$shown = number_format_i18n( $taken );
		} else {
			$shown = number_format_i18n( $taken ) . '/' . number_format_i18n( (int) $summary['capacity'] );
		}

		return '<a href="' . esc_url( InCalendar_Registration_Meta::attendees_url( $post_id, $summary['key'] ) ) . '"><span aria-hidden="true">' . esc_html( $shown ) . '</span><span class="screen-reader-text">' . esc_html( $said ) . '</span></a>';
	}

	/**
	 * What an event's cell of the Registrations column needs, read for all the events of the
	 * list's page (the main query's) in four queries the first time a cell asks: whether each
	 * has registrations and the scope they fixed, its next date (else its last), and the
	 * capacity rows of those dates.
	 *
	 * @param int $post_id The event.
	 * @return array|null 'has', 'locked', 'next' and 'rows', as InCalendar_Registration_Meta::summary()
	 *                    takes them; null for an event outside the page, or before the tables exist.
	 */
	private static function registrations_known( $post_id ) {
		global $wp_query;
		if ( ! InCalendar_Install::registrations_ready() || ! is_object( $wp_query ) || ! isset( $wp_query->posts ) || ! is_array( $wp_query->posts ) ) {
			return null;
		}
		$query = spl_object_hash( $wp_query );
		if ( $query !== self::$known_for ) {
			self::$known_for = $query;
			self::$known     = self::read_registrations( $wp_query->posts );
		}

		return isset( self::$known[ $post_id ] ) ? self::$known[ $post_id ] : null;
	}

	/**
	 * Reads what the Registrations column shows of a page of events, in four queries.
	 *
	 * @param array $posts The page's posts, or their IDs.
	 * @return array By event ID: 'has' (bool), 'locked' ('', 'date' or 'series'), 'next' (object
	 *               {start_dt, all_day} or null) and 'rows' (capacity rows {capacity, taken} by key).
	 */
	private static function read_registrations( array $posts ) {
		global $wpdb;
		$known = array();
		foreach ( $posts as $post ) {
			$id = (int) ( is_object( $post ) ? $post->ID : $post );
			if ( $id > 0 ) {
				$known[ $id ] = array(
					'has'    => false,
					'locked' => '',
					'next'   => null,
					'rows'   => array(),
				);
			}
		}
		if ( ! $known ) {
			return $known;
		}
		$ids = array_keys( $known );
		$in  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own tables, placeholders for every value; counts read as they are now.
		// The registrations: any, and the scope they fixed, which a key '' (the series) or a date's start tells.
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds one %d per event.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, MIN( occurrence_key ) AS occurrence_key FROM {$wpdb->prefix}incalendar_registrations WHERE event_id IN ( {$in} ) GROUP BY event_id", $ids ) ) as $row ) {
			if ( isset( $known[ (int) $row->event_id ] ) ) {
				$known[ (int) $row->event_id ]['has']    = true;
				$known[ (int) $row->event_id ]['locked'] = '' === (string) $row->occurrence_key ? 'series' : 'date';
			}
		}
		// The next date, as InCalendar_Query::next_occurrence() reads it (all of an event's dates are all day or none), else the last.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, MIN( start_dt ) AS start_dt, MAX( all_day ) AS all_day FROM {$wpdb->prefix}incalendar_occurrences WHERE event_id IN ( {$in} ) AND end_dt >= %s GROUP BY event_id", array_merge( $ids, array( current_time( 'mysql' ) ) ) ) ) as $row ) {
			if ( isset( $known[ (int) $row->event_id ] ) ) {
				$known[ (int) $row->event_id ]['next'] = $row;
			}
		}
		$past = array();
		foreach ( $known as $id => $values ) {
			if ( null === $values['next'] ) {
				$past[] = $id;
			}
		}
		if ( $past ) {
			$in_past = implode( ', ', array_fill( 0, count( $past ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in_past holds one %d per past event.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, MAX( start_dt ) AS start_dt, MAX( all_day ) AS all_day FROM {$wpdb->prefix}incalendar_occurrences WHERE event_id IN ( {$in_past} ) GROUP BY event_id", $past ) ) as $row ) {
				if ( isset( $known[ (int) $row->event_id ] ) ) {
					$known[ (int) $row->event_id ]['next'] = $row;
				}
			}
		}
		// The capacity rows of the series and of each next date.
		$where  = array();
		$values = array();
		foreach ( $known as $id => $event ) {
			$where[]  = '( event_id = %d AND occurrence_key IN ( %s, %s ) )';
			$values[] = $id;
			$values[] = '';
			$values[] = $event['next'] ? (string) $event['next']->start_dt : '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- each part of $where holds a %d and two %s.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, occurrence_key, capacity, taken FROM {$wpdb->prefix}incalendar_capacity WHERE " . implode( ' OR ', $where ), $values ) ) as $row ) {
			if ( isset( $known[ (int) $row->event_id ] ) ) {
				$known[ (int) $row->event_id ]['rows'][ (string) $row->occurrence_key ] = $row;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

		return $known;
	}

	/**
	 * Makes Start and End sortable; query() sorts by them. Filter
	 * manage_edit-incalendar_event_sortable_columns.
	 *
	 * @param array $columns Column key => orderby value.
	 * @return array
	 */
	public static function sortable_columns( $columns ) {
		$columns['incalendar_start'] = 'incalendar_start';
		$columns['incalendar_end']   = 'incalendar_end';

		return $columns;
	}

	/* ---------------------------------------------------- Filters and views */

	/**
	 * Prints the category and venue menus above the events list, and keeps the view
	 * shown (Upcoming or Past) when the list is filtered. Action restrict_manage_posts.
	 *
	 * The menus only read: like WordPress's own filters of the list, they carry no
	 * nonce, and edit.php itself asks for the right to edit events.
	 *
	 * @param string $post_type The list's post type.
	 * @param string $which     'top' or 'bottom': the menus go above the list only.
	 */
	public static function filters( $post_type, $which = 'top' ) {
		if ( InCalendar_Post_Types::EVENT !== $post_type || 'top' !== $which ) {
			return;
		}

		// The event categories' own query variable, by slug, as the column's term links have it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters of the list.
		$category = isset( $_GET[ InCalendar_Post_Types::CATEGORY ] ) && is_string( $_GET[ InCalendar_Post_Types::CATEGORY ] ) ? sanitize_title( wp_unslash( $_GET[ InCalendar_Post_Types::CATEGORY ] ) ) : '';
		$menu     = wp_dropdown_categories(
			array(
				'taxonomy'        => InCalendar_Post_Types::CATEGORY,
				'name'            => InCalendar_Post_Types::CATEGORY,
				'id'              => 'incalendar-category-filter',
				'value_field'     => 'slug',
				'show_option_all' => __( 'All event categories', 'incalendar' ),
				'hierarchical'    => true,
				'hide_empty'      => false,
				'hide_if_empty'   => true,
				'orderby'         => 'name',
				'selected'        => $category,
				'echo'            => 0,
			)
		);
		if ( $menu ) {
			?>
			<label class="screen-reader-text" for="incalendar-category-filter"><?php esc_html_e( 'Filter by event category', 'incalendar' ); ?></label>
			<?php
			echo $menu; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_categories() escapes its menu.
		}

		// Every venue the user can read, whatever its status, by title.
		$venues = get_posts(
			array(
				'post_type'      => InCalendar_Post_Types::VENUE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'perm'           => 'readable',
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		if ( $venues ) {
			$venue = self::current_venue();
			?>
			<label class="screen-reader-text" for="incalendar-venue-filter"><?php esc_html_e( 'Filter by venue', 'incalendar' ); ?></label>
			<select name="<?php echo esc_attr( InCalendar_Views::VENUE_PARAM ); ?>" id="incalendar-venue-filter">
				<option value="0"><?php esc_html_e( 'All venues', 'incalendar' ); ?></option>
				<?php foreach ( $venues as $item ) : ?>
					<option value="<?php echo (int) $item->ID; ?>"<?php selected( $venue, (int) $item->ID ); ?>><?php echo esc_html( get_the_title( $item ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php
		}

		// The filter form sends only what it holds: the view shown goes with it.
		$when = self::current_when();
		if ( '' !== $when ) {
			?>
			<input type="hidden" name="<?php echo esc_attr( self::WHEN_PARAM ); ?>" value="<?php echo esc_attr( $when ); ?>">
			<?php
		}
	}

	/**
	 * Adds the Upcoming and Past views right after "All", drawn as WordPress draws its
	 * own: a view without events is left out unless it is the one shown. Filter
	 * views_edit-incalendar_event.
	 *
	 * @param string[] $views The views' links, by key.
	 * @return string[]
	 */
	public static function views( $views ) {
		$current = self::current_when();
		$added   = array();
		foreach ( array( 'upcoming', 'past' ) as $when ) {
			$count = self::count_events( $when );
			if ( 0 === $count && $current !== $when ) {
				continue;
			}
			if ( 'upcoming' === $when ) {
				/* translators: %s: number of events. */
				$label = _n( 'Upcoming <span class="count">(%s)</span>', 'Upcoming <span class="count">(%s)</span>', $count, 'incalendar' );
			} else {
				/* translators: %s: number of events. */
				$label = _n( 'Past <span class="count">(%s)</span>', 'Past <span class="count">(%s)</span>', $count, 'incalendar' );
			}
			$added[ 'incalendar_' . $when ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url(
					add_query_arg(
						array(
							'post_type'      => InCalendar_Post_Types::EVENT,
							self::WHEN_PARAM => $when,
						),
						'edit.php'
					)
				),
				$current === $when ? ' class="current" aria-current="page"' : '',
				wp_kses( sprintf( $label, number_format_i18n( $count ) ), array( 'span' => array( 'class' => true ) ) )
			);
		}

		if ( ! isset( $views['all'] ) ) {
			return array_merge( $added, (array) $views );
		}
		$merged = array();
		foreach ( $views as $key => $link ) {
			$merged[ $key ] = $link;
			if ( 'all' === $key ) {
				$merged = array_merge( $merged, $added );
			}
		}

		return $merged;
	}

	/**
	 * How many events the Upcoming or Past view lists: those in the statuses "All"
	 * counts, and another author's private events only for a user who can read them,
	 * as wp_count_posts( $type, 'readable' ) counts.
	 *
	 * @param string $when 'upcoming' or 'past'.
	 * @return int
	 */
	public static function count_events( $when ) {
		global $wpdb;
		$statuses = array_values( get_post_stati( array( 'show_in_admin_all_list' => true ) ) );
		if ( ! $statuses ) {
			return 0;
		}
		$params  = array_merge( array( InCalendar_Post_Types::EVENT ), $statuses );
		$private = '';
		$type    = get_post_type_object( InCalendar_Post_Types::EVENT );
		// As wp_count_posts( $type, 'readable' ): another author's private events count only for who can read them.
		if ( ! $type || ! current_user_can( $type->cap->read_private_posts ) ) {
			$private  = " AND ( {$wpdb->posts}.post_status <> 'private' OR {$wpdb->posts}.post_author = %d )";
			$params[] = get_current_user_id();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$wpdb->posts}.post_type = %s AND {$wpdb->posts}.post_status IN ({$placeholders}){$private}";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds placeholders only; when_condition() returns a prepared fragment; counts change with the time.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) . ' AND ' . self::when_condition( $when, $wpdb->posts . '.ID' ) );
	}

	/**
	 * The view the list shows.
	 *
	 * @return string 'upcoming', 'past', or '' for WordPress's own views.
	 */
	public static function current_when() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters of the list.
		$when = isset( $_GET[ self::WHEN_PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::WHEN_PARAM ] ) ) : '';

		return in_array( $when, array( 'upcoming', 'past' ), true ) ? $when : '';
	}

	/**
	 * The venue the list is filtered by: one venue here, the first of the
	 * comma-separated IDs the calendar's venue parameter may hold.
	 *
	 * @return int The venue's ID, or 0.
	 */
	public static function current_venue() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters of the list.
		return isset( $_GET[ InCalendar_Views::VENUE_PARAM ] ) && is_string( $_GET[ InCalendar_Views::VENUE_PARAM ] ) ? absint( wp_unslash( $_GET[ InCalendar_Views::VENUE_PARAM ] ) ) : 0;
	}

	/**
	 * The SQL condition of a view, on the occurrences: Upcoming, an occurrence that has
	 * not ended; Past, occurrences and none upcoming. An event without a date is in
	 * neither.
	 *
	 * @param string $when   'upcoming' or 'past'.
	 * @param string $column The column with the event's ID: the posts table's ID.
	 * @return string SQL, prepared; '1 = 0', which matches nothing, for anything else.
	 */
	public static function when_condition( $when, $column ) {
		global $wpdb;
		if ( ! in_array( $when, array( 'upcoming', 'past' ), true ) || $wpdb->posts . '.ID' !== $column ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Use upcoming or past, on the ID of the posts table.', 'incalendar' ), '1.0.0' );
			return '1 = 0';
		}
		$now = current_time( 'mysql' );

		if ( 'upcoming' === $when ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table and the column are the code's own.
			return $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_occurrences incalendar_o WHERE incalendar_o.event_id = {$column} AND incalendar_o.end_dt >= %s )", $now );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table and the column are the code's own.
		return $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_occurrences incalendar_o WHERE incalendar_o.event_id = {$column} ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}incalendar_occurrences incalendar_n WHERE incalendar_n.event_id = {$column} AND incalendar_n.end_dt >= %s )", $now );
	}

	/* ---------------------------------------------------------------- Query */

	/**
	 * Sorts and filters the events list: Start and End by the event's first start and
	 * end, the venue menu by the event's venue, and the view shown, which where()
	 * reads. Action pre_get_posts.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function query( $query ) {
		if (
			! is_admin()
			|| ! $query->is_main_query()
			|| ! isset( $GLOBALS['pagenow'] )
			|| 'edit.php' !== $GLOBALS['pagenow']
			|| InCalendar_Post_Types::EVENT !== $query->get( 'post_type' )
		) {
			return;
		}
		$meta_query = is_array( $query->get( 'meta_query' ) ) ? $query->get( 'meta_query' ) : array();

		// Sorted by a named clause. The NOT EXISTS keeps an event without a date in the
		// list, and the ID breaks ties. Without orderby, WordPress's own order stays.
		$orderby = $query->get( 'orderby' );
		if ( 'incalendar_start' === $orderby || 'incalendar_end' === $orderby ) {
			$key                    = 'incalendar_start' === $orderby ? '_incalendar_start' : '_incalendar_end';
			$order                  = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
			$meta_query['incalendar_sort'] = array(
				'relation'       => 'OR',
				'incalendar_sort_value' => array(
					'key'     => $key,
					'compare' => 'EXISTS',
				),
				array(
					'key'     => $key,
					'compare' => 'NOT EXISTS',
				),
			);
			$query->set(
				'orderby',
				array(
					'incalendar_sort_value' => $order,
					'ID'             => $order,
				)
			);
		}

		$venue = self::current_venue();
		if ( $venue > 0 ) {
			$meta_query['incalendar_venue_filter'] = array(
				'key'   => '_incalendar_venue_id',
				'value' => (string) $venue,
			);
		}

		if ( $meta_query ) {
			$query->set( 'meta_query', $meta_query ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Sorting and filtering the admin list.
		}

		// Not a public query variable: no address sets it.
		$when = self::current_when();
		if ( '' !== $when ) {
			$query->set( 'incalendar_admin_when', $when );
		}
	}

	/**
	 * Adds the condition of the view shown to the events list's query. Filter
	 * posts_where.
	 *
	 * @param string   $where The WHERE clause.
	 * @param WP_Query $query The query.
	 * @return string
	 */
	public static function where( $where, $query ) {
		global $wpdb;
		$when = (string) $query->get( 'incalendar_admin_when' );
		if ( ! is_admin() || ! $query->is_main_query() || '' === $when ) {
			return $where;
		}

		return $where . ' AND ' . self::when_condition( $when, $wpdb->posts . '.ID' );
	}

	/* ---------------------------------------------------------- Post states */

	/**
	 * The event's flags as post states after its title: its status unless it is
	 * scheduled, Featured, and Hidden from listings, which tells an editor why the
	 * event is missing from the calendar. WordPress prints them as they are, so they
	 * are escaped here. Filter display_post_states.
	 *
	 * @param string[] $states The post's states, by key.
	 * @param WP_Post  $post   The post.
	 * @return string[]
	 */
	public static function post_states( $states, $post ) {
		if ( ! $post || InCalendar_Post_Types::EVENT !== $post->post_type ) {
			return $states;
		}
		$status = InCalendar_Event_Flags::status( $post->ID );
		if ( 'scheduled' !== $status ) {
			$labels               = InCalendar_Event_Flags::statuses();
			$states['incalendar_status'] = esc_html( $labels[ $status ] );
		}
		if ( InCalendar_Event_Flags::is_featured( $post->ID ) ) {
			$states['incalendar_featured'] = esc_html__( 'Featured', 'incalendar' );
		}
		if ( InCalendar_Event_Flags::is_hidden( $post->ID ) ) {
			$states['incalendar_hidden'] = esc_html__( 'Hidden from listings', 'incalendar' );
		}

		return $states;
	}
}
