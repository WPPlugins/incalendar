<?php
/**
 * Events → Attendees: the people registered for an event's dates.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Events → Attendees, in the admin design system: an event and a date menu
 * (the dates a registration lost under "Date removed"), the Registered,
 * Capacity and Spam counts, the Confirmed, Canceled and Spam views, a search
 * by name or email, a row per attendee with its actions, bulk cancel and "Add
 * registration". At phone width each row is a card.
 *
 * The menu needs edit_posts and lists the events the user can edit. The list is
 * read here; every action goes through InCalendar_Attendees_Rest, from
 * assets/attendees.js, with the wp_rest nonce and incalendar_manage_attendees on the
 * row's own event. Without the script the page is the list.
 *
 * What tickets add to the screen comes from the add-on that sells them, through
 * the points incalendar_attendees_* (docs/extension-points.md): more views and their
 * counts, a view of its own, the date an address opens on, filter fields and the
 * search's label, the rows, columns and cells, the rows' attributes and actions,
 * tiles, the fields of "Add registration", and its own script and stylesheet
 * (incalendar_attendees_assets). Another add-on adds its own the same way: the state
 * column of Confirmed and its cells, a tile, what heads the list
 * (incalendar_attendees_list_top), bulk actions (incalendar_attendees_bulk_actions) and
 * "Export CSV", to the address it answers (incalendar_attendees_export_url), whose
 * lines csv_line() writes safe from formulas. With nobody answering, an event that
 * sells tickets says why its registrations cannot be changed, a seat of a ticket type
 * shows "Ticket", and a registration that carries one is frozen: its confirmation
 * is sent again, nothing more.
 */
class InCalendar_Attendees_Admin {

	const PAGE     = 'incalendar-attendees';
	const PER_PAGE = 50;
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Hook suffix of the page, as add_submenu_page() returned it.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Adds Attendees under Events, for whoever can edit posts: the page then lists
	 * the events the user can edit. The hook suffix is kept rather than written out.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . InCalendar_Post_Types::EVENT,
			__( 'Attendees', 'incalendar' ),
			__( 'Attendees', 'incalendar' ),
			'edit_posts',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Loads the admin design system, the page's styles and its script, on the page
	 * only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}
		InCalendar_Settings::enqueue_design();
		wp_enqueue_style( 'incalendar-attendees', INCALENDAR_URL . 'assets/attendees.css', array( 'incalendar-admin' ), INCALENDAR_VERSION );
		wp_enqueue_script( 'incalendar-attendees', INCALENDAR_URL . 'assets/attendees.js', array( 'wp-hooks' ), INCALENDAR_VERSION, true );

		/**
		 * Fires on Events → Attendees only, after its own script and stylesheet: another
		 * script or stylesheet of the screen is enqueued here.
		 */
		do_action( 'incalendar_attendees_assets' );
	}

	/* ------------------------------------------------------------ The data */

	/**
	 * The events the page offers: those that take registrations or have some, that
	 * the user can edit, not trashed, by title; 500 of each at most, which an event
	 * asked for by its link joins when it is beyond them (current()).
	 *
	 * @return WP_Post[]
	 */
	public static function events() {
		global $wpdb;
		if ( ! InCalendar_Install::registrations_ready() ) {
			return array();
		}
		$args = array(
			'post_type'      => InCalendar_Post_Types::EVENT,
			'post_status'    => self::STATUSES,
			'perm'           => 'editable',
			'posts_per_page' => 500,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);

		// The events that take registrations, and those with registrations made while they did.
		$posts = get_posts(
			array_merge(
				$args,
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin screen, 500 events at most.
					'meta_query' => array(
						array(
							'key'   => InCalendar_Registration_Meta::ENABLED,
							'value' => '1',
						),
					),
				)
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own table, no input.
		$ids = array_filter( array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT event_id FROM {$wpdb->prefix}incalendar_registrations" ) ) );
		if ( $ids ) {
			$posts = array_merge( $posts, get_posts( array_merge( $args, array( 'post__in' => array_values( $ids ) ) ) ) );
		}

		$events = array();
		foreach ( $posts as $post ) {
			if ( isset( $events[ (int) $post->ID ] ) || ! InCalendar_Attendees_Rest::can_manage( (int) $post->ID ) ) {
				continue;
			}
			$events[ (int) $post->ID ] = $post;
		}

		return self::by_title( $events );
	}

	/**
	 * Events in the order the page lists them: by title, then by ID.
	 *
	 * @param WP_Post[] $events The events.
	 * @return WP_Post[]
	 */
	private static function by_title( array $events ) {
		usort(
			$events,
			function ( $a, $b ) {
				$order = strcasecmp( (string) $a->post_title, (string) $b->post_title );
				return 0 !== $order ? $order : (int) $a->ID - (int) $b->ID;
			}
		);

		return $events;
	}

	/**
	 * Whether the page may open an event its menu does not list, asked for by its link (the
	 * editor's "View attendees", a notice email) beyond the 500 events() reads: an event, in a
	 * status the page offers, that the user can edit and that takes registrations or has some.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	private static function reachable( $event_id ) {
		$post = $event_id > 0 ? get_post( $event_id ) : null;

		return $post
			&& InCalendar_Post_Types::EVENT === $post->post_type
			&& in_array( $post->post_status, self::STATUSES, true )
			&& InCalendar_Attendees_Rest::can_manage( (int) $event_id )
			&& ( InCalendar_Registration_Meta::is_enabled( (int) $event_id ) || InCalendar_Registration_Store::has_registrations( (int) $event_id ) );
	}

	/**
	 * The event the page's address asks for.
	 *
	 * @return int Its ID; 0 for none.
	 */
	private static function asked() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the screen's filters only read.
		return isset( $_GET['event'] ) && is_scalar( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0;
	}

	/**
	 * Whether the address asked for an event the page does not show: one the user cannot
	 * edit, in the trash, or that never took registrations. current() then shows the first
	 * event, which the page says.
	 *
	 * @param array $current What current() returns.
	 * @return bool
	 */
	private static function refused( array $current ) {
		$asked = self::asked();

		return $asked > 0 && (int) $current['event_id'] !== $asked;
	}

	/**
	 * What the page shows, read from its address and checked: the event (one of
	 * events(), or one beyond them the user may open; else the first), the view (one
	 * of views(); else the first), the date (one of the event's or a removed one, as
	 * incalendar_attendees_date may name it; the next upcoming by default, else the
	 * last; '' for a series), the search and the page.
	 *
	 * @return array 'event_id', 'key', 'view', 'search', 'paged'.
	 */
	public static function current() {
		$ids   = array_map( 'intval', wp_list_pluck( self::events(), 'ID' ) );
		$asked = self::asked();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the screen's filters only read.
		$date   = isset( $_GET['incalendar_date'] ) && is_string( $_GET['incalendar_date'] ) ? sanitize_text_field( wp_unslash( $_GET['incalendar_date'] ) ) : null;
		$view   = isset( $_GET['incalendar_view'] ) && is_string( $_GET['incalendar_view'] ) ? sanitize_key( wp_unslash( $_GET['incalendar_view'] ) ) : '';
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? intval( wp_unslash( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$event_id = ( in_array( $asked, $ids, true ) || ( $ids && self::reachable( $asked ) ) ) ? $asked : ( $ids ? $ids[0] : 0 );
		if ( ! in_array( $view, array( 'confirmed', 'canceled', 'spam' ), true ) ) {
			// No view, or one incalendar_attendees_views does not list: the first it lists. The
			// page's own three are always listed (views()).
			$views = array_keys( self::views( $event_id ) );
			$view  = in_array( $view, $views, true ) ? $view : $views[0];
		}

		/**
		 * Filters the date the page opens on, before it is checked against the event's.
		 *
		 * @param string|null $date     The incalendar_date parameter; null when absent.
		 * @param int         $event_id The event.
		 * @param string      $view     The view, checked.
		 */
		$asked_date = apply_filters( 'incalendar_attendees_date', $date, $event_id, $view );
		// Only a date or null counts: any other answer is the parameter's.
		$date = null === $asked_date || is_string( $asked_date ) ? $asked_date : $date;

		return array(
			'event_id' => $event_id,
			'key'      => $event_id ? self::date_key( $event_id, $date ) : '',
			'view'     => $view,
			'search'   => mb_substr( $search, 0, 100 ),
			'paged'    => max( 1, $paged ),
		);
	}

	/**
	 * The views of an event's page, in order: Confirmed, Canceled and Spam, and those
	 * incalendar_attendees_views adds. The page's own three are never taken away: one missing
	 * from an answer is put back, at the end.
	 *
	 * @param int $event_id The event; 0 for none.
	 * @return array Label by slug.
	 */
	private static function views( $event_id ) {
		$labels = array(
			'confirmed' => __( 'Confirmed', 'incalendar' ),
			'canceled'  => __( 'Canceled', 'incalendar' ),
			'spam'      => __( 'Spam', 'incalendar' ),
		);

		/**
		 * Filters the views of the page: label by slug, in order. A view listed here is the
		 * one an address may ask for; the first is the one it opens on.
		 *
		 * @param array $labels   Label by slug.
		 * @param int   $event_id The event.
		 */
		$filtered = apply_filters( 'incalendar_attendees_views', $labels, (int) $event_id );

		if ( ! self::is_labels( $filtered ) ) {
			return $labels;
		}

		return array_merge( $filtered, array_diff_key( $labels, $filtered ) );
	}

	/**
	 * Whether a filter's answer is labels by slug: each key a slug (lowercase letters,
	 * digits, - and _), each label a string.
	 *
	 * @param mixed $labels The answer.
	 * @return bool
	 */
	private static function is_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return false;
		}
		foreach ( $labels as $slug => $label ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9_-]+$/', $slug ) || ! is_string( $label ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The attendees the page lists: the event's seats on the date, joined to their
	 * registrations, in the view (Confirmed: both confirmed; Canceled: the seat
	 * canceled; Spam: the registration held as spam; Pending payment: the seat
	 * waiting for its payment), matching the search in the seat's and the
	 * registrant's names and emails, by name, as incalendar_attendees_rows may add to
	 * them.
	 *
	 * @param array $current What current() returns.
	 * @param int   $limit   How many, 0 for all.
	 * @param int   $offset  From which.
	 * @return object[] id, registration_id, name, email, status, checked_in_at, registrant, registrant_email, registration_status, source, created_at,
	 *                  ticket_type_id and order_item_id (0 for a seat without them).
	 */
	public static function rows( array $current, $limit = 0, $offset = 0 ) {
		global $wpdb;
		list( $where, $params ) = self::where( $current );

		$sql = "SELECT a.id, a.registration_id, a.name, a.email, a.status, a.checked_in_at, r.name AS registrant, r.email AS registrant_email, r.status AS registration_status, r.source, r.created_at, a.ticket_type_id, a.order_item_id FROM {$wpdb->prefix}incalendar_attendees a INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = a.registration_id WHERE {$where} ORDER BY a.name ASC, a.id ASC";
		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = (int) $limit;
			$params[] = max( 0, (int) $offset );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds placeholders only; inCalendar's own tables.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		$rows = is_array( $rows ) ? $rows : array();

		/**
		 * Filters the rows the page lists, such as with what each seat's ticket was.
		 *
		 * @param object[] $rows    The rows, in order.
		 * @param array    $current What current() returns.
		 */
		$filtered = apply_filters( 'incalendar_attendees_rows', $rows, $current );
		if ( ! is_array( $filtered ) ) {
			return $rows;
		}
		foreach ( $filtered as $row ) {
			if ( ! is_object( $row ) ) {
				return $rows;
			}
		}

		return $filtered;
	}

	/**
	 * How many attendees the view lists, the search included.
	 *
	 * @param array $current What current() returns.
	 * @return int
	 */
	public static function total( array $current ) {
		global $wpdb;
		list( $where, $params ) = self::where( $current );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; inCalendar's own tables.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}incalendar_attendees a INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = a.registration_id WHERE {$where}", $params ) );
	}

	/**
	 * How many attendees each view lists for a date, without the search.
	 *
	 * @param int    $event_id The event.
	 * @param string $key      The date's key, '' for the series.
	 * @return array 'confirmed', 'canceled' and 'spam', ints.
	 */
	public static function view_counts( $event_id, $key ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- inCalendar's own tables.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM( CASE WHEN a.status = 'confirmed' AND r.status = 'confirmed' THEN 1 ELSE 0 END ) AS confirmed, SUM( CASE WHEN a.status = 'canceled' THEN 1 ELSE 0 END ) AS canceled, SUM( CASE WHEN a.status = 'confirmed' AND r.status = 'spam' THEN 1 ELSE 0 END ) AS spam FROM {$wpdb->prefix}incalendar_attendees a INNER JOIN {$wpdb->prefix}incalendar_registrations r ON r.id = a.registration_id WHERE a.event_id = %d AND a.occurrence_key = %s", (int) $event_id, (string) $key ) );

		return array(
			'confirmed' => $row ? (int) $row->confirmed : 0,
			'canceled'  => $row ? (int) $row->canceled : 0,
			'spam'      => $row ? (int) $row->spam : 0,
		);
	}

	/* ---------------------------------------------------------------- Page */

	/**
	 * Events → Attendees.
	 */
	public static function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$ready   = InCalendar_Install::registrations_ready();
		$events  = $ready ? self::events() : array();
		$current = $events ? self::current() : null;
		// An event opened by its link beyond the ones the menu lists joins the menu.
		if ( $current && ! in_array( (int) $current['event_id'], array_map( 'intval', wp_list_pluck( $events, 'ID' ) ), true ) ) {
			$events = self::by_title( array_merge( $events, array( get_post( (int) $current['event_id'] ) ) ) );
		}
		$export = '';
		if ( $current ) {
			/**
			 * Filters the address of "Export CSV", the CSV of the attendees shown, which an add-on
			 * gives: the page exports nothing of its own.
			 *
			 * @param string $url     '': no button.
			 * @param array  $current What current() returns.
			 */
			$url = apply_filters( 'incalendar_attendees_export_url', '', $current );
			if ( is_string( $url ) && '' !== $url ) {
				$export = sprintf(
					'<a class="incalendar-button incalendar-button--accent" href="%1$s">%2$s</a>',
					esc_url( $url ),
					esc_html__( 'Export CSV', 'incalendar' )
				);
			}
		}
		?>
		<div class="wrap incalendar-admin incalendar-attendees" data-incalendar-attendees data-incalendar-rest="<?php echo esc_url( rest_url( InCalendar_Registration::REST_NAMESPACE . '/' ) ); ?>" data-incalendar-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-incalendar-i18n="<?php echo esc_attr( (string) wp_json_encode( self::script_text() ) ); ?>">
			<?php
			/* translators: %s: the plugin's author. */
			InCalendar_Settings::render_header( sprintf( __( 'The people registered for your events · by %s', 'incalendar' ), InCalendar_Brand::AUTHOR ), null, $export );
			?>

			<div class="incalendar-admin__body">
				<?php
				if ( ! $ready ) {
					InCalendar_Settings::alert( 'warning', '<p>' . esc_html__( 'inCalendar is finishing its update. Reload this page in a minute.', 'incalendar' ) . '</p>' );
				} elseif ( ! $current ) {
					self::render_empty();
				} else {
					if ( self::refused( $current ) ) {
						// Never another event in silence, in place of the one the link named.
						InCalendar_Settings::alert( 'warning', '<p>' . esc_html__( 'The attendees of the event in the link are not shown here: it takes no registrations, it is in the trash, or you cannot edit it. This is the first event of the list.', 'incalendar' ) . '</p>', false );
					}
					self::render_screen( $current, $events );
				}
				?>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ CSV */

	/**
	 * A cell of the CSV, led by ' when it starts with =, +, -, @, a tab or a return,
	 * so a spreadsheet shows it as text and never runs it as a formula.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}

		return $value;
	}

	/**
	 * A line of the CSV (RFC 4180): each cell through csv_cell(), quoted when it holds
	 * a quote, a comma, a return or a new line, its quotes doubled; the cells joined by
	 * commas, the line ended by CRLF.
	 *
	 * @param array $cells The cells.
	 * @return string
	 */
	public static function csv_line( array $cells ) {
		$out = array();
		foreach ( $cells as $cell ) {
			$cell  = self::csv_cell( $cell );
			$out[] = 1 === preg_match( '/[",\r\n]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
		}

		return implode( ',', $out ) . "\r\n";
	}

	/* -------------------------------------------------------------- Helpers */

	/**
	 * The SQL condition of a view, with its parameters: the event's seats on the date,
	 * the view's statuses, and the search.
	 *
	 * @param array $current What current() returns.
	 * @return array The condition, with placeholders, and its parameters.
	 */
	private static function where( array $current ) {
		global $wpdb;
		$views  = array(
			'confirmed' => "a.status = 'confirmed' AND r.status = 'confirmed'",
			'canceled'  => "a.status = 'canceled'",
			'spam'      => "a.status = 'confirmed' AND r.status = 'spam'",
			'pending'   => "a.status = 'pending_payment'",
		);
		$view   = isset( $views[ $current['view'] ] ) ? $current['view'] : 'confirmed';
		$where  = 'a.event_id = %d AND a.occurrence_key = %s AND ' . $views[ $view ];
		$params = array( (int) $current['event_id'], (string) $current['key'] );
		if ( '' !== (string) $current['search'] ) {
			$like   = '%' . $wpdb->esc_like( (string) $current['search'] ) . '%';
			$where .= ' AND ( a.name LIKE %s OR a.email LIKE %s OR r.name LIKE %s OR r.email LIKE %s )';
			$params = array_merge( $params, array( $like, $like, $like, $like ) );
		}

		return array( $where, $params );
	}

	/**
	 * The date the page shows: the one asked for when the event has it (or once had it,
	 * for a removed date); else the next upcoming date, else the last one. A series has
	 * one list, under ''.
	 *
	 * @param int         $event_id The event.
	 * @param string|null $asked    The incalendar_date parameter, null when absent.
	 * @return string
	 */
	private static function date_key( $event_id, $asked ) {
		if ( 'series' === InCalendar_Registration_Meta::scope( $event_id ) ) {
			return '';
		}
		$dates = InCalendar_Registration_Dates::dates( $event_id );
		$keys  = array_merge( array_map( 'strval', array_values( wp_list_pluck( $dates, 'start_dt' ) ) ), array_map( 'strval', array_keys( InCalendar_Registration_Dates::removed( $event_id ) ) ) );
		if ( null !== $asked && in_array( $asked, $keys, true ) ) {
			return $asked;
		}
		$upcoming = InCalendar_Registration_Dates::upcoming( $event_id );
		if ( $upcoming ) {
			return (string) $upcoming[0]->start_dt;
		}
		if ( $dates ) {
			$last = end( $dates );
			return (string) $last->start_dt;
		}

		return $keys ? $keys[0] : '';
	}

	/**
	 * The address of the page with the filters shown, changed as asked.
	 *
	 * @param array $current What current() returns.
	 * @param array $changes Parameters that replace the current ones.
	 * @return string
	 */
	private static function page_url( array $current, array $changes = array() ) {
		$args = array_merge(
			array(
				'event'    => (int) $current['event_id'],
				'incalendar_date' => (string) $current['key'],
				'incalendar_view' => (string) $current['view'],
				's'        => (string) $current['search'],
			),
			$changes
		);
		$args = array_filter(
			$args,
			function ( $value ) {
				return '' !== (string) $value;
			}
		);

		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), admin_url( 'edit.php?post_type=' . InCalendar_Post_Types::EVENT . '&page=' . self::PAGE ) );
	}

	/**
	 * The words the script says, translated here.
	 *
	 * @return array Text by key.
	 */
	private static function script_text() {
		return array(
			/* translators: %s: an attendee's name. */
			'canceled'   => __( 'The seat of %s is canceled.', 'incalendar' ),
			'resent'     => __( 'The confirmation was sent again, with a new link.', 'incalendar' ),
			'markedSpam' => __( 'The registration was marked as spam: its seats are free again.', 'incalendar' ),
			'notSpam'    => __( 'The registration is confirmed, and its emails are on their way.', 'incalendar' ),
			/* translators: 1: how many attendees the action changed, 2: how many it left as they were. */
			'bulkDone'   => __( 'Done: %1$d. Left as they were: %2$d.', 'incalendar' ),
			'pickFirst'  => __( 'Select the attendees first.', 'incalendar' ),
			'noLimit'    => __( 'No limit', 'incalendar' ),
			/* translators: %d: the seat's number in the registration. */
			'seat'       => __( 'Seat %d', 'incalendar' ),
			'removeSeat' => __( 'Remove this seat', 'incalendar' ),
			'mostSeats'  => __( 'A registration takes at most 50 seats.', 'incalendar' ),
			'failed'     => __( 'That did not work. Check the connection and try again.', 'incalendar' ),
		);
	}

	/**
	 * When a registration was made, in the site's time and formats.
	 *
	 * @param string $created_at UTC 'Y-m-d H:i:s'.
	 * @return string
	 */
	private static function registered_text( $created_at ) {
		$time = strtotime( (string) $created_at . ' UTC' );
		if ( false === $time ) {
			return '';
		}

		return date_i18n( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), strtotime( InCalendar_Registration_Dates::to_site( $time ) ) );
	}

	/**
	 * The page without an event to show: how to take registrations.
	 */
	private static function render_empty() {
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-attendees-empty-title">
			<h2 class="incalendar-panel__title" id="incalendar-attendees-empty-title"><?php esc_html_e( 'No event takes registrations yet', 'incalendar' ); ?></h2>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Turn on "Take registrations" in an event\'s Registration panel, or in the classic Event Details box. The people who register are listed here, date by date, for the events you can edit.', 'incalendar' ); ?></p>
		</section>
		<?php
	}

	/**
	 * The success notice after "Add registration", which the script asks for with
	 * incalendar_added in the address.
	 */
	private static function render_added() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$seats = isset( $_GET['incalendar_added'] ) && is_scalar( $_GET['incalendar_added'] ) ? absint( wp_unslash( $_GET['incalendar_added'] ) ) : 0;
		if ( $seats > 0 ) {
			/* translators: %d: number of seats. */
			InCalendar_Settings::alert( 'success', '<p>' . esc_html( sprintf( _n( 'Registration added: %d seat.', 'Registration added: %d seats.', $seats, 'incalendar' ), $seats ) ) . '</p>' );
		}
	}

	/**
	 * The options of a date menu: the event's dates, then the dates a registration
	 * lost, under "Date removed".
	 *
	 * @param object[] $dates    The event's dates.
	 * @param string[] $removed  The keys of removed dates with people.
	 * @param string   $selected The key shown.
	 */
	private static function date_options( array $dates, array $removed, $selected ) {
		foreach ( $dates as $date ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $date->start_dt ),
				selected( (string) $selected, (string) $date->start_dt, false ),
				esc_html( InCalendar_Registration_Dates::label( (string) $date->start_dt, ! empty( $date->all_day ) ) )
			);
		}
		if ( ! $removed ) {
			return;
		}
		?>
		<optgroup label="<?php esc_attr_e( 'Date removed', 'incalendar' ); ?>">
			<?php foreach ( $removed as $removed_key ) : ?>
				<option value="<?php echo esc_attr( (string) $removed_key ); ?>"<?php selected( (string) $selected, (string) $removed_key ); ?>><?php echo esc_html( InCalendar_Registration_Dates::label( (string) $removed_key ) ); ?></option>
			<?php endforeach; ?>
		</optgroup>
		<?php
	}

	/**
	 * The page for one event and date: the filters and the counts, the views and the
	 * list, and "Add registration".
	 *
	 * @param array     $current What current() returns.
	 * @param WP_Post[] $events  The events offered.
	 */
	private static function render_screen( array $current, array $events ) {
		$event_id = (int) $current['event_id'];
		$key      = (string) $current['key'];
		$series   = 'series' === InCalendar_Registration_Meta::scope( $event_id );

		/**
		 * Fires as the page of an event's date begins, before anything of it is read.
		 *
		 * @param int    $event_id The event.
		 * @param string $key      The date's key, '' for the series.
		 * @param array  $current  What current() returns.
		 */
		do_action( 'incalendar_attendees_screen', $event_id, $key, $current );

		// The views whose rows this page lists itself; another view is printed by incalendar_attendees_render_view.
		$listed   = in_array( $current['view'], array( 'confirmed', 'canceled', 'spam', 'pending' ), true );
		$counts   = InCalendar_Attendees_Rest::counts( $event_id, $key );
		$views    = self::view_counts( $event_id, $key );

		/**
		 * Filters how many attendees each view lists, without the search.
		 *
		 * @param array  $views    Count by view: 'confirmed', 'canceled' and 'spam'.
		 * @param int    $event_id The event.
		 * @param string $key      The date's key, '' for the series.
		 */
		$filtered = apply_filters( 'incalendar_attendees_view_counts', $views, $event_id, $key );
		$views    = self::is_counts( $filtered ) ? $filtered : $views;
		$pages    = $listed ? max( 1, (int) ceil( self::total( $current ) / self::PER_PAGE ) ) : 1;
		$paged    = min( (int) $current['paged'], $pages );
		$rows     = $listed ? self::rows( $current, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) : array();
		$dates    = $series ? array() : InCalendar_Registration_Dates::dates( $event_id );
		$removed  = $series ? array() : array_map( 'strval', array_keys( InCalendar_Registration_Dates::removed( $event_id ) ) );
		$title    = $series ? InCalendar_Registration_Dates::series_label( $event_id ) : InCalendar_Registration_Dates::label( $key );
		$labels   = self::views( $event_id );
		// An event that sells tickets, with nobody selling them: its registrations cannot be changed, nor added to.
		$stopped  = ! InCalendar_Registration_Store::tickets_active() && InCalendar_Registration_Meta::sells_tickets( $event_id );
		$frozen   = array();
		if ( ! InCalendar_Registration_Store::tickets_active() ) {
			foreach ( $rows as $row ) {
				$registration_id = (int) $row->registration_id;
				if ( ! isset( $frozen[ $registration_id ] ) ) {
					$frozen[ $registration_id ] = InCalendar_Registration_Store::frozen( $registration_id );
				}
			}
			$frozen = array_filter( $frozen );
		}

		/**
		 * Filters the columns added after Name: header by slug. Each cell is printed by the
		 * action incalendar_attendees_cell.
		 *
		 * @param array  $columns  Header by slug; none.
		 * @param int    $event_id The event.
		 * @param string $view     The view shown.
		 */
		$columns  = apply_filters( 'incalendar_attendees_columns', array(), $event_id, $current['view'] );
		$columns  = self::is_labels( $columns ) ? $columns : array();
		$state    = self::state_label( $current['view'] );
		$context  = array(
			'event_id' => $event_id,
			'columns'  => $columns,
			'frozen'   => $frozen,
			// Nobody says what a seat's ticket is: the seats that have one say so.
			'ticket'   => ( $stopped || $frozen ) && ! isset( $columns['ticket'] ),
			// A view whose state label is '' has no state column.
			'state'    => '' !== $state,
		);

		/**
		 * Filters the label of the search field.
		 *
		 * @param string $label   "Search by name or email".
		 * @param array  $current What current() returns.
		 */
		$search   = apply_filters( 'incalendar_attendees_search_label', __( 'Search by name or email', 'incalendar' ), $current );
		$counted  = array(
			'registered' => number_format_i18n( $counts['registered'] ),
			'capacity'   => null === $counts['capacity'] ? __( 'No limit', 'incalendar' ) : number_format_i18n( $counts['capacity'] ),
			'spam'       => number_format_i18n( $counts['spam'] ),
		);

		self::render_added();
		if ( $stopped ) {
			InCalendar_Settings::alert( 'warning', '<p>' . esc_html( InCalendar_Attendees_Rest::frozen_text() ) . '</p>', false );
		}
		?>
		<noscript>
			<?php InCalendar_Settings::alert( 'warning', '<p>' . esc_html__( 'Canceling, adding and the other actions of this page need JavaScript. The list works without it.', 'incalendar' ) . '</p>', false ); ?>
		</noscript>

		<section class="incalendar-panel" aria-labelledby="incalendar-attendees-event-title">
			<h2 class="incalendar-panel__title" id="incalendar-attendees-event-title"><?php echo esc_html( get_the_title( $event_id ) ); ?></h2>
			<form class="incalendar-attendees__filters" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( InCalendar_Post_Types::EVENT ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="hidden" name="incalendar_view" value="<?php echo esc_attr( $current['view'] ); ?>">
				<div class="incalendar-fields incalendar-fields--columns">
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="incalendar-attendees-event"><?php esc_html_e( 'Event', 'incalendar' ); ?></label>
						<select class="incalendar-input" id="incalendar-attendees-event" name="event">
							<?php foreach ( $events as $event ) : ?>
								<option value="<?php echo esc_attr( (int) $event->ID ); ?>" <?php selected( $event_id, (int) $event->ID ); ?>><?php echo esc_html( get_the_title( $event ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="incalendar-field">
						<?php if ( $series ) : ?>
							<p class="incalendar-field__label"><?php esc_html_e( 'Dates', 'incalendar' ); ?></p>
							<p class="incalendar-attendees__dates"><?php echo esc_html( InCalendar_Registration_Dates::series_label( $event_id ) ); ?></p>
						<?php else : ?>
							<label class="incalendar-field__label" for="incalendar-attendees-date"><?php esc_html_e( 'Date', 'incalendar' ); ?></label>
							<select class="incalendar-input" id="incalendar-attendees-date" name="incalendar_date">
								<?php self::date_options( $dates, $removed, $key ); ?>
							</select>
						<?php endif; ?>
					</div>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="incalendar-attendees-search"><?php echo esc_html( is_string( $search ) ? $search : __( 'Search by name or email', 'incalendar' ) ); ?></label>
						<input type="search" class="incalendar-input" id="incalendar-attendees-search" name="s" value="<?php echo esc_attr( $current['search'] ); ?>" maxlength="100" spellcheck="false">
					</div>
					<?php
					/**
					 * Fires inside the filter form, after the search: fields of its own, printed
					 * escaped, which the form sends with the others.
					 *
					 * @param array $current What current() returns.
					 */
					do_action( 'incalendar_attendees_filter_fields', $current );
					?>
				</div>
				<div class="incalendar-fields__actions">
					<button type="submit" class="incalendar-button incalendar-button--secondary"><?php esc_html_e( 'Show', 'incalendar' ); ?></button>
				</div>
			</form>

			<dl class="incalendar-tiles">
				<div class="incalendar-tile">
					<dt><?php esc_html_e( 'Registered', 'incalendar' ); ?></dt>
					<dd data-incalendar-count="registered"><?php echo esc_html( $counted['registered'] ); ?></dd>
				</div>
				<div class="incalendar-tile">
					<dt><?php esc_html_e( 'Capacity', 'incalendar' ); ?></dt>
					<dd data-incalendar-count="capacity"><?php echo esc_html( $counted['capacity'] ); ?></dd>
				</div>
				<div class="incalendar-tile">
					<dt><?php esc_html_e( 'Spam', 'incalendar' ); ?></dt>
					<dd data-incalendar-count="spam"><?php echo esc_html( $counted['spam'] ); ?></dd>
				</div>
				<?php
				/**
				 * Fires after the Spam tile: tiles of its own, printed escaped.
				 *
				 * @param array  $counts   InCalendar_Attendees_Rest::counts().
				 * @param int    $event_id The event.
				 * @param string $key      The date's key, '' for the series.
				 */
				do_action( 'incalendar_attendees_tiles', $counts, $event_id, $key );
				?>
			</dl>
			<p class="incalendar-attendees__overbooked" data-incalendar-overbooked<?php echo $counts['overbooked'] > 0 ? '' : ' hidden'; ?>><?php echo esc_html( $counts['overbooked_text'] ); ?></p>
		</section>

		<section class="incalendar-panel" aria-labelledby="incalendar-attendees-list-title">
			<h2 class="incalendar-panel__title" id="incalendar-attendees-list-title"><?php echo esc_html( '' !== $title ? $title : __( 'Attendees', 'incalendar' ) ); ?></h2>
			<?php
			/**
			 * Fires in the list's panel right after its heading, before the views: what heads the
			 * list in every view, printed escaped.
			 *
			 * @param array  $counts   InCalendar_Attendees_Rest::counts().
			 * @param int    $event_id The event.
			 * @param string $key      The date's key, '' for the series.
			 */
			do_action( 'incalendar_attendees_list_top', $counts, $event_id, $key );
			?>
			<nav aria-label="<?php esc_attr_e( 'Views', 'incalendar' ); ?>">
				<ul class="incalendar-attendees__views" role="list">
					<?php foreach ( $labels as $view => $label ) : ?>
						<li><a href="<?php echo esc_url( self::page_url( $current, array( 'incalendar_view' => $view ) ) ); ?>"<?php echo $view === $current['view'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="count">(<span data-incalendar-view-count="<?php echo esc_attr( $view ); ?>"><?php echo esc_html( number_format_i18n( isset( $views[ $view ] ) ? $views[ $view ] : 0 ) ); ?></span>)</span></a></li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<?php
			if ( ! $listed ) {
				/**
				 * Fires in place of the list, for a view that is not one of the page's own
				 * (Confirmed, Canceled, Spam and Pending payment): the view, printed escaped.
				 *
				 * @param string $view    The view shown.
				 * @param array  $current What current() returns.
				 */
				do_action( 'incalendar_attendees_render_view', $current['view'], $current );
			}
			?>

			<?php if ( 'confirmed' === $current['view'] && $rows ) : ?>
				<form class="incalendar-attendees__bulk" data-incalendar-bulk data-incalendar-script-only>
					<label class="screen-reader-text" for="incalendar-attendees-bulk-action"><?php esc_html_e( 'Action for the attendees selected', 'incalendar' ); ?></label>
					<select class="incalendar-input" id="incalendar-attendees-bulk-action" name="bulk_action">
						<?php foreach ( self::bulk_actions( $event_id ) as $bulk_action => $bulk_label ) : ?>
							<option value="<?php echo esc_attr( $bulk_action ); ?>"><?php echo esc_html( $bulk_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="incalendar-button incalendar-button--secondary"><?php esc_html_e( 'Apply to selected', 'incalendar' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( ! $listed ) : ?>
				<?php // The view printed itself above. ?>
			<?php elseif ( ! $rows ) : ?>
				<div class="incalendar-empty">
					<p>
						<?php
						if ( '' !== $current['search'] ) {
							/* translators: %s: what was searched for. */
							echo esc_html( sprintf( __( 'No attendee matches “%s”.', 'incalendar' ), $current['search'] ) );
						} elseif ( 'canceled' === $current['view'] ) {
							esc_html_e( 'No seat was canceled.', 'incalendar' );
						} elseif ( 'spam' === $current['view'] ) {
							esc_html_e( 'No registration is held as spam.', 'incalendar' );
						} elseif ( 'pending' === $current['view'] ) {
							esc_html_e( 'No seat is waiting for its payment.', 'incalendar' );
						} else {
							esc_html_e( 'Nobody is registered yet.', 'incalendar' );
						}
						?>
					</p>
				</div>
			<?php else : ?>
				<div class="incalendar-table-wrap" tabindex="0" role="region" aria-labelledby="incalendar-attendees-list-title">
					<table class="incalendar-table incalendar-attendees__table">
						<thead>
							<tr>
								<?php if ( 'confirmed' === $current['view'] ) : ?>
									<td class="incalendar-attendees__pick" data-incalendar-script-only><input type="checkbox" data-incalendar-pick-all aria-label="<?php esc_attr_e( 'Select every attendee shown', 'incalendar' ); ?>"></td>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Name', 'incalendar' ); ?></th>
								<?php foreach ( $columns as $column => $header ) : ?>
									<th scope="col"><?php echo esc_html( $header ); ?></th>
								<?php endforeach; ?>
								<?php if ( $context['ticket'] ) : ?>
									<th scope="col"><?php esc_html_e( 'Ticket', 'incalendar' ); ?></th>
								<?php endif; ?>
								<?php if ( $context['state'] ) : ?>
									<th scope="col"><?php echo esc_html( $state ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Registered by', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Registered', 'incalendar' ); ?></th>
								<th scope="col" data-incalendar-script-only><?php esc_html_e( 'Actions', 'incalendar' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $rows as $row ) {
								self::render_row( $row, $current['view'], $context );
							}
							?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php if ( $pages > 1 ) : ?>
				<nav class="incalendar-attendees__pages" aria-label="<?php esc_attr_e( 'Pages of attendees', 'incalendar' ); ?>">
					<?php if ( $paged > 1 ) : ?>
						<a class="incalendar-button incalendar-button--quiet" href="<?php echo esc_url( self::page_url( $current, array( 'paged' => $paged - 1 ) ) ); ?>"><?php esc_html_e( 'Previous page', 'incalendar' ); ?></a>
					<?php endif; ?>
					<?php /* translators: 1: this page's number, 2: how many pages there are. */ ?>
					<span><?php echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'incalendar' ), $paged, $pages ) ); ?></span>
					<?php if ( $paged < $pages ) : ?>
						<a class="incalendar-button incalendar-button--quiet" href="<?php echo esc_url( self::page_url( $current, array( 'paged' => $paged + 1 ) ) ); ?>"><?php esc_html_e( 'Next page', 'incalendar' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
			<p class="screen-reader-text" role="status" data-incalendar-attendees-live></p>
		</section>

		<section class="incalendar-panel" aria-labelledby="incalendar-attendees-add-title" data-incalendar-script-only>
			<h2 class="incalendar-panel__title" id="incalendar-attendees-add-title"><?php esc_html_e( 'Add registration', 'incalendar' ); ?></h2>
			<?php if ( $stopped ) : ?>
				<p class="incalendar-panel__intro"><?php echo esc_html( InCalendar_Attendees_Rest::frozen_text() ); ?></p>
			<?php elseif ( 'publish' !== get_post_status( $event_id ) ) : ?>
				<p class="incalendar-panel__intro"><?php esc_html_e( 'Registrations are added to published events only.', 'incalendar' ); ?></p>
			<?php else : ?>
				<?php
				$intro = __( 'For someone who registered by phone or at the door: any date of the event, past or upcoming, with a name for each seat.', 'incalendar' );

				/**
				 * Filters the words above "Add registration".
				 *
				 * @param string $text     What the form is for.
				 * @param int    $event_id The event.
				 */
				$asked = apply_filters( 'incalendar_attendees_add_intro', $intro, $event_id );
				?>
				<p class="incalendar-panel__intro"><?php echo esc_html( is_string( $asked ) ? $asked : $intro ); ?></p>
				<form class="incalendar-attendees__add" data-incalendar-add>
					<input type="hidden" name="event" value="<?php echo esc_attr( $event_id ); ?>">
					<div class="incalendar-fields incalendar-fields--columns">
						<?php if ( $series ) : ?>
							<input type="hidden" name="date" value="">
						<?php else : ?>
							<div class="incalendar-field">
								<label class="incalendar-field__label" for="incalendar-add-date"><?php esc_html_e( 'Date', 'incalendar' ); ?></label>
								<select class="incalendar-input" id="incalendar-add-date" name="date" required>
									<?php self::date_options( $dates, array(), $key ); ?>
								</select>
							</div>
						<?php endif; ?>
						<div class="incalendar-field">
							<label class="incalendar-field__label" for="incalendar-add-name"><?php esc_html_e( 'Name of the person registering', 'incalendar' ); ?></label>
							<input type="text" class="incalendar-input" id="incalendar-add-name" name="name" maxlength="100" autocomplete="off" required>
						</div>
						<div class="incalendar-field">
							<label class="incalendar-field__label" for="incalendar-add-email"><?php esc_html_e( 'Their email', 'incalendar' ); ?></label>
							<input type="email" class="incalendar-input" id="incalendar-add-email" name="email" maxlength="254" autocomplete="off" required>
						</div>
					</div>
					<div class="incalendar-attendees__seats" data-incalendar-seats data-incalendar-most="<?php echo esc_attr( InCalendar_Registration_Meta::MOST_SEATS ); ?>">
						<fieldset class="incalendar-fieldset incalendar-attendees__seat" data-incalendar-seat>
							<?php /* translators: %d: the seat's number in the registration. */ ?>
							<legend class="incalendar-field__label"><?php echo esc_html( sprintf( __( 'Seat %d', 'incalendar' ), 1 ) ); ?></legend>
							<div class="incalendar-fields incalendar-fields--columns">
								<div class="incalendar-field">
									<label class="incalendar-field__label" for="incalendar-add-seat-1-name"><?php esc_html_e( 'Name', 'incalendar' ); ?></label>
									<input type="text" class="incalendar-input" id="incalendar-add-seat-1-name" maxlength="100" autocomplete="off" required data-incalendar-seat-name>
								</div>
								<div class="incalendar-field">
									<label class="incalendar-field__label" for="incalendar-add-seat-1-email"><?php esc_html_e( 'Email (optional)', 'incalendar' ); ?></label>
									<input type="email" class="incalendar-input" id="incalendar-add-seat-1-email" maxlength="254" autocomplete="off" data-incalendar-seat-email>
								</div>
								<?php
								/**
								 * Fires at the end of the first seat's fields, which "Add a seat" copies:
								 * fields of its own, printed escaped, named for the first seat
								 * (incalendar-add-seat-1-…).
								 *
								 * @param int $event_id The event.
								 */
								do_action( 'incalendar_attendees_add_seat_fields', $event_id );
								?>
							</div>
						</fieldset>
					</div>
					<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-add-seat><?php esc_html_e( 'Add a seat', 'incalendar' ); ?></button>
					<?php
					/**
					 * Fires after "Add a seat": fields of its own, printed escaped, which the form sends
					 * through the script point incalendar.attendees.addBody.
					 *
					 * @param int $event_id The event.
					 */
					do_action( 'incalendar_attendees_add_fields', $event_id );
					?>
					<div class="incalendar-checklist">
						<label class="incalendar-check" for="incalendar-add-over">
							<input type="checkbox" id="incalendar-add-over" name="over_capacity" value="1">
							<span><?php esc_html_e( 'Allow over capacity', 'incalendar' ); ?></span>
						</label>
						<label class="incalendar-check" for="incalendar-add-send">
							<input type="checkbox" id="incalendar-add-send" name="send_email" value="1" checked>
							<span><?php esc_html_e( 'Email a confirmation', 'incalendar' ); ?></span>
						</label>
					</div>
					<p class="incalendar-attendees__add-status" role="alert" data-incalendar-add-status></p>
					<div class="incalendar-fields__actions">
						<button type="submit" class="incalendar-button incalendar-button--primary"><?php esc_html_e( 'Add registration', 'incalendar' ); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * A row of the list: the attendee and their email, the columns
	 * incalendar_attendees_columns adds (or "Ticket", for a seat of one while nobody says
	 * which), the state when the view has a state column: the status (Canceled, Spam)
	 * or what incalendar_attendees_cell prints (Confirmed, another view), who registered
	 * them and when, and the row's actions (incalendar_attendees_row_actions). A frozen
	 * registration's seat is sent its confirmation again, nothing more.
	 *
	 * @param object $row     A row of rows().
	 * @param string $view    The view shown.
	 * @param array  $context 'event_id', 'columns' (header by slug), 'frozen' (the registrations
	 *                        frozen, by ID), 'ticket' (bool: the page says which seats have a
	 *                        ticket) and 'state' (bool: the view has a state column).
	 */
	private static function render_row( $row, $view, array $context = array() ) {
		$id       = (int) $row->id;
		$name     = '' !== (string) $row->name ? (string) $row->name : __( '(no name)', 'incalendar' );
		$name_id  = 'incalendar-attendee-' . $id;
		$event_id = isset( $context['event_id'] ) ? (int) $context['event_id'] : 0;
		$frozen   = ! empty( $context['frozen'][ (int) $row->registration_id ] );
		$owner    = self::row_owner( $row, $view );
		?>
		<tr class="incalendar-attendees__row"<?php echo self::row_attributes( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in row_attributes(). ?>>
			<?php if ( 'confirmed' === $view ) : ?>
				<td class="incalendar-attendees__pick" data-incalendar-script-only>
					<?php /* translators: %s: an attendee's name. */ ?>
					<input type="checkbox" value="<?php echo esc_attr( $id ); ?>" data-incalendar-pick aria-label="<?php echo esc_attr( sprintf( __( 'Select %s', 'incalendar' ), $name ) ); ?>">
				</td>
			<?php endif; ?>
			<th scope="row" class="incalendar-attendees__name" id="<?php echo esc_attr( $name_id ); ?>">
				<span data-incalendar-name><?php echo esc_html( $name ); ?></span>
				<?php if ( '' !== (string) $row->email ) : ?>
					<span class="incalendar-attendees__email"><?php echo esc_html( (string) $row->email ); ?></span>
				<?php endif; ?>
			</th>
			<?php foreach ( array_keys( isset( $context['columns'] ) ? $context['columns'] : array() ) as $column ) : ?>
				<td class="incalendar-attendees__<?php echo esc_attr( $column ); ?>">
					<?php
					/**
					 * Fires in a cell of a column added by incalendar_attendees_columns, and in the
					 * state cell ('state') of a view that has one and is not Canceled or Spam:
					 * what it holds, printed escaped.
					 *
					 * @param string $column   The column's slug, or 'state'.
					 * @param object $row      A row of rows().
					 * @param string $view     The view shown.
					 * @param int    $event_id The event.
					 */
					do_action( 'incalendar_attendees_cell', $column, $row, $view, $event_id );
					?>
				</td>
			<?php endforeach; ?>
			<?php if ( ! empty( $context['ticket'] ) ) : ?>
				<td class="incalendar-attendees__ticket"><?php echo $frozen && ! empty( $row->ticket_type_id ) ? esc_html__( 'Ticket', 'incalendar' ) : ''; ?></td>
			<?php endif; ?>
			<?php if ( ! empty( $context['state'] ) ) : ?>
				<td class="incalendar-attendees__state">
					<?php if ( in_array( $view, array( 'canceled', 'spam' ), true ) ) : ?>
						<?php echo esc_html( 'spam' === $view ? __( 'Spam', 'incalendar' ) : __( 'Canceled', 'incalendar' ) ); ?>
					<?php else : ?>
						<?php
						// incalendar_attendees_cell, documented above.
						do_action( 'incalendar_attendees_cell', 'state', $row, $view, $event_id );
						?>
					<?php endif; ?>
				</td>
			<?php endif; ?>
			<td class="incalendar-attendees__registrant">
				<?php echo esc_html( (string) $row->registrant ); ?>
				<span class="incalendar-attendees__email"><?php echo esc_html( (string) $row->registrant_email ); ?></span>
			</td>
			<td class="incalendar-attendees__when">
				<?php echo esc_html( self::registered_text( $row->created_at ) ); ?>
				<?php if ( 'admin' === $row->source ) : ?>
					<span class="incalendar-attendees__source"><?php esc_html_e( 'Added by the team', 'incalendar' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="incalendar-attendees__actions" data-incalendar-script-only>
				<?php if ( '' !== $owner ) : ?>
					<?php
					/**
					 * Fires in the actions of a row whose actions incalendar_attendees_row_actions gave to
					 * another: its own, printed escaped, before "Resend confirmation".
					 *
					 * @param object $row  A row of rows().
					 * @param string $view The view shown.
					 */
					do_action( 'incalendar_attendees_row_actions_print', $row, $view );
					?>
					<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-resend aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Resend confirmation', 'incalendar' ); ?></button>
				<?php elseif ( $frozen && in_array( $view, array( 'confirmed', 'spam' ), true ) ) : ?>
					<?php if ( 'confirmed' === $view ) : ?>
						<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-resend aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Resend confirmation', 'incalendar' ); ?></button>
					<?php endif; ?>
					<span class="incalendar-attendees__frozen"><?php esc_html_e( 'Ticket: cannot be changed now', 'incalendar' ); ?></span>
				<?php elseif ( 'confirmed' === $view ) : ?>
					<details class="incalendar-danger">
						<summary aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Cancel', 'incalendar' ); ?></summary>
						<div class="incalendar-danger__body">
							<label class="incalendar-check">
								<input type="checkbox" data-incalendar-email-registrant>
								<span><?php esc_html_e( 'Email the registrant', 'incalendar' ); ?></span>
							</label>
							<button type="button" class="incalendar-button incalendar-button--danger" data-incalendar-cancel aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Cancel this seat', 'incalendar' ); ?></button>
						</div>
					</details>
					<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-resend aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Resend confirmation', 'incalendar' ); ?></button>
					<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-spam="1" aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Mark as spam', 'incalendar' ); ?></button>
				<?php elseif ( 'spam' === $view ) : ?>
					<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-spam="0" aria-describedby="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Not spam', 'incalendar' ); ?></button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * The attributes of a row's <tr>, as incalendar_attendees_row_attributes may add to them: only
	 * names that start with data- or aria- (then lowercase letters, digits and hyphens); any other
	 * name is dropped. The three the script reads are always there.
	 *
	 * @param object $row A row of rows().
	 * @return string Each attribute after a space, escaped; one whose value is '' by its name alone.
	 */
	private static function row_attributes( $row ) {
		$attributes = array(
			'data-incalendar-row'          => '',
			'data-incalendar-attendee'     => (string) (int) $row->id,
			'data-incalendar-registration' => (string) (int) $row->registration_id,
		);

		/**
		 * Filters the attributes of a row: value by name, '' for a name alone.
		 *
		 * @param array  $attributes The three the script reads.
		 * @param object $row        A row of rows().
		 */
		$filtered = apply_filters( 'incalendar_attendees_row_attributes', $attributes, $row );
		$printed  = $attributes;
		if ( is_array( $filtered ) ) {
			$allowed = array();
			foreach ( $filtered as $name => $value ) {
				if ( ! is_string( $name ) || ! is_string( $value ) ) {
					$allowed = array();
					break;
				}
				// Never an event handler, a style or a class: data- and aria- names only.
				if ( 1 === preg_match( '/^(data|aria)-[a-z0-9-]+$/D', $name ) ) {
					$allowed[ $name ] = $value;
				}
			}
			$printed = array_merge( $attributes, $allowed );
		}
		$out = '';
		foreach ( $printed as $name => $value ) {
			$out .= '' === $value ? ' ' . $name : ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		return $out;
	}

	/**
	 * Who prints a row's actions: '' for this page, else whom incalendar_attendees_row_actions
	 * names.
	 *
	 * @param object $row  A row of rows().
	 * @param string $view The view shown.
	 * @return string
	 */
	private static function row_owner( $row, $view ) {
		/**
		 * Filters who prints a row's actions. Any answer but '' prints "Resend confirmation"
		 * alone, after the action incalendar_attendees_row_actions_print.
		 *
		 * @param string $owner ''.
		 * @param object $row   A row of rows().
		 * @param string $view  The view shown.
		 */
		$owner = apply_filters( 'incalendar_attendees_row_actions', '', $row, $view );

		return is_string( $owner ) ? $owner : '';
	}

	/**
	 * The header of the state column; '' for a view without one.
	 *
	 * @param string $view The view shown.
	 * @return string
	 */
	private static function state_label( $view ) {
		$label = 'confirmed' === $view ? '' : __( 'Status', 'incalendar' );

		/**
		 * Filters the header of the state column; '' leaves the view without one.
		 *
		 * @param string $label '' in Confirmed, else "Status".
		 * @param string $view  The view shown.
		 */
		$filtered = apply_filters( 'incalendar_attendees_state_label', $label, $view );

		return is_string( $filtered ) ? $filtered : $label;
	}

	/**
	 * The actions of the bulk menu, in order: Cancel, and those incalendar_attendees_bulk_actions
	 * adds, which InCalendar_Attendees_Rest::bulk() hands to incalendar_attendees_bulk. An entry
	 * whose slug is not lowercase letters and hyphens, a letter first, or whose label is not a
	 * text, is dropped; Cancel, dropped, is put back, last.
	 *
	 * @param int $event_id The event.
	 * @return array Label by slug.
	 */
	private static function bulk_actions( $event_id ) {
		$actions = array( 'cancel' => __( 'Cancel', 'incalendar' ) );

		/**
		 * Filters the actions of the bulk menu: label by slug, in order.
		 *
		 * @param array $actions  Cancel alone.
		 * @param int   $event_id The event.
		 */
		$filtered = apply_filters( 'incalendar_attendees_bulk_actions', $actions, (int) $event_id );
		if ( ! is_array( $filtered ) ) {
			return $actions;
		}
		$kept = array();
		foreach ( $filtered as $slug => $label ) {
			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z][a-z-]*$/D', $slug ) && is_string( $label ) && '' !== $label ) {
				$kept[ $slug ] = $label;
			}
		}

		return isset( $kept['cancel'] ) ? $kept : array_merge( $kept, $actions );
	}

	/**
	 * Whether a filter's answer is counts by view: each key a string, each count an integer.
	 *
	 * @param mixed $counts The answer.
	 * @return bool
	 */
	private static function is_counts( $counts ) {
		if ( ! is_array( $counts ) ) {
			return false;
		}
		foreach ( $counts as $view => $count ) {
			if ( ! is_string( $view ) || ! is_int( $count ) ) {
				return false;
			}
		}

		return true;
	}
}
