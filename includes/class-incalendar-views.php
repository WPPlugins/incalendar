<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end rendering: the [incalendar] shortcode (list / month / day views),
 * the event details on single event pages, and the one address of the
 * calendar (calendar_url()), which is inCalendar's own archive page or the
 * page of the site chosen in Events → Settings.
 */
class InCalendar_Views {

	/**
	 * The query parameter that filters the calendar by venue: in the incalendar_tax_
	 * family of the taxonomy filters, which frontend.js forwards, and a name no
	 * query variable can take (InCalendar_Post_Types::is_parameter_slug()).
	 */
	const VENUE_PARAM = 'incalendar_tax_venue';

	/**
	 * The venue filter's earlier parameter. It is the query variable of the
	 * venue post type, so WordPress read it as a venue's address: a page request
	 * that carries it is redirected (InCalendar_Theme::legacy_venue_request()), and an
	 * AJAX request still reads it (venue_values()).
	 */
	const LEGACY_VENUE_PARAM = 'incalendar_venue';

	/**
	 * What an AJAX request of the calendar carries besides the page's address. It
	 * never goes into a form, so it never lands in the address. incalendar_term is the id
	 * of the term a term's calendar is limited to, incalendar_place the id of the venue or
	 * the organizer a place's calendar is limited to (calendar()).
	 */
	const TRANSPORT_PARAMS = array( 'incalendar_base', 'incalendar_count', 'incalendar_default_view', 'incalendar_term', 'incalendar_place' );

	/**
	 * The views the calendar renders on its own. Another plugin may add its own (view_labels()); a request names
	 * one of views(), or none.
	 */
	const VIEWS = array( 'list', 'month', 'day' );

	/**
	 * The version of the Leaflet bundled in assets/leaflet/: its handles are registered with it, and the
	 * addresses a map element carries for a script that loads Leaflet itself end with it.
	 */
	const LEAFLET_VERSION = '1.9.4';

	/**
	 * The fewest and the most events a page of the list shows: the shortcode's count,
	 * the "Events per page" setting and an AJAX request's count are brought into this range.
	 */
	const COUNT_MIN = 1;
	const COUNT_MAX = 50;

	public static function init() {
		add_shortcode( 'incalendar', array( __CLASS__, 'shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'single_event_details' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_incalendar_calendar', array( __CLASS__, 'ajax_calendar' ) );
		add_action( 'wp_ajax_nopriv_incalendar_calendar', array( __CLASS__, 'ajax_calendar' ) );
	}

	/* ------------------------------------------------------------- Calendar */

	/**
	 * The page of the site chosen as the calendar in Events → Settings, if it is
	 * published. 0 while the calendar lives on inCalendar's own archive page.
	 *
	 * @return int Page ID or 0.
	 */
	public static function calendar_page() {
		$page_id = (int) incalendar_get_setting( 'calendar_page' );
		if ( $page_id <= 0 ) {
			return 0;
		}

		$page = get_post( $page_id );

		return ( $page && 'page' === $page->post_type && 'publish' === $page->post_status ) ? $page_id : 0;
	}

	/**
	 * The one address of the calendar: the chosen page, or the events archive.
	 * Every link back to the calendar goes through here.
	 *
	 * @return string
	 */
	public static function calendar_url() {
		$page = self::calendar_page();
		$url  = $page ? get_permalink( $page ) : get_post_type_archive_link( InCalendar_Post_Types::EVENT );

		/**
		 * Filters the address of the calendar.
		 *
		 * @param string $url  The chosen page's permalink, or the events archive.
		 * @param int    $page The chosen page's ID, or 0.
		 */
		return (string) apply_filters( 'incalendar_calendar_url', $url ? $url : home_url( '/' ), $page );
	}

	/**
	 * Whether a page holds the calendar: the inCalendar block or the shortcode.
	 *
	 * @param int $page_id Page ID.
	 * @return bool
	 */
	public static function page_has_calendar( $page_id ) {
		$page = get_post( $page_id );
		if ( ! $page ) {
			return false;
		}

		return has_block( 'incalendar/calendar', $page ) || has_shortcode( (string) $page->post_content, 'incalendar' );
	}

	/**
	 * The next upcoming occurrences, leaving one event out, narrowed to given
	 * terms when any: what the single event page lists under the event.
	 *
	 * @param int   $exclude_id Event to leave out.
	 * @param int   $limit      Rows wanted.
	 * @param array $filters    Term ids by taxonomy, as InCalendar_Query takes them; empty for every event.
	 * @return array Occurrence rows.
	 */
	public static function more_events( $exclude_id, $limit = 5, $filters = array() ) {
		$rows = array();
		// One occurrence per event: a recurring event would otherwise fill the list by itself.
		$seen = array( (int) $exclude_id => true );
		foreach ( InCalendar_Query::upcoming( ( $limit + 1 ) * 3, 0, '', $filters ) as $row ) {
			if ( isset( $seen[ (int) $row->event_id ] ) ) {
				continue;
			}
			$seen[ (int) $row->event_id ] = true;
			$rows[]                       = $row;
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Events related to one: the upcoming events that share one of its categories,
	 * and the next upcoming events when it has none or they are not enough.
	 *
	 * @param int $event_id The event.
	 * @param int $limit    Rows wanted.
	 * @return array Occurrence rows.
	 */
	public static function related_events( $event_id, $limit = 5 ) {
		$terms = wp_get_object_terms( $event_id, InCalendar_Post_Types::CATEGORY, array( 'fields' => 'ids' ) );
		$rows  = array();
		if ( is_array( $terms ) && $terms ) {
			$rows = self::more_events( $event_id, $limit, array( InCalendar_Post_Types::CATEGORY => array_map( 'intval', $terms ) ) );
		}
		if ( count( $rows ) < $limit ) {
			$seen = array();
			foreach ( $rows as $row ) {
				$seen[ (int) $row->event_id ] = true;
			}
			foreach ( self::more_events( $event_id, $limit ) as $row ) {
				if ( count( $rows ) >= $limit ) {
					break;
				}
				if ( ! isset( $seen[ (int) $row->event_id ] ) ) {
					$seen[ (int) $row->event_id ] = true;
					$rows[]                       = $row;
				}
			}
		}

		/**
		 * Filters the events related to one, as shown at the end of its page.
		 *
		 * @param array $rows     Occurrence rows {event_id, start_dt, end_dt, all_day}.
		 * @param int   $event_id The event.
		 * @param int   $limit    Rows wanted.
		 */
		return apply_filters( 'incalendar_related_events', $rows, $event_id, $limit );
	}

	/**
	 * The events just before and after one, by occurrence start, site-wide.
	 *
	 * @param int $event_id The event.
	 * @return array Keys 'previous' and 'next', each null or array( 'id', 'url', 'title' ) (raw, escaped where printed).
	 */
	public static function adjacent_events( $event_id ) {
		$links = array();
		foreach ( array( 'previous', 'next' ) as $direction ) {
			$row                 = InCalendar_Query::adjacent( $event_id, $direction );
			$links[ $direction ] = $row ? array(
				'id'    => (int) $row->event_id,
				'url'   => get_permalink( (int) $row->event_id ),
				'title' => get_the_title( (int) $row->event_id ),
			) : null;
		}

		/**
		 * Filters the events linked before and after one on its page.
		 *
		 * @param array $links    Keys 'previous' and 'next', each null or array( 'id', 'url', 'title' ).
		 * @param int   $event_id The event.
		 */
		return apply_filters( 'incalendar_adjacent_events', $links, $event_id );
	}

	public static function assets() {
		// The front-end style and script are registered on every front-end page, so whatever prints
		// inCalendar's markup later (an add-on's form in a widget, say) can enqueue them by handle, or
		// depend on them; registered and not enqueued, they print nothing.
		wp_register_style( 'incalendar-frontend', INCALENDAR_URL . 'assets/frontend.css', array(), INCALENDAR_VERSION );
		// wp-hooks: the script tells another script when a calendar's content was swapped (incalendar.calendar.updated).
		wp_register_script( 'incalendar-frontend', INCALENDAR_URL . 'assets/frontend.js', array( 'wp-hooks' ), INCALENDAR_VERSION, true );
		// The script's own text, translated: the link in an event's tip. Attached to the registered handle,
		// so the script carries it however it is enqueued.
		wp_localize_script( 'incalendar-frontend', 'incalendarFrontend', array( 'viewEvent' => __( 'View event', 'incalendar' ) ) );

		// Only load where the feature actually renders.
		$post   = get_post();
		$needed = is_singular( array( InCalendar_Post_Types::EVENT, InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ) )
			|| is_post_type_archive( InCalendar_Post_Types::EVENT )
			|| is_tax( InCalendar_Post_Types::term_page_taxonomies() )
			|| ( $post && ( has_shortcode( $post->post_content, 'incalendar' ) || has_block( 'incalendar/calendar', $post ) ) );

		/**
		 * Filters whether the page gets the front-end style and script.
		 *
		 * @param bool         $needed Whether inCalendar's own content is on the page.
		 * @param WP_Post|null $post   The page's post, when it has one.
		 */
		if ( apply_filters( 'incalendar_frontend_assets_needed', $needed, $post ? $post : null ) ) {
			self::enqueue_frontend();
		}
	}

	protected static function enqueue_frontend() {
		// Registered by assets(), before its gate.
		wp_enqueue_style( 'incalendar-frontend' );
		wp_enqueue_script( 'incalendar-frontend' );
		// Leaflet is registered here but only enqueued when a map renders.
		wp_register_style( 'incalendar-leaflet', INCALENDAR_URL . 'assets/leaflet/leaflet.css', array(), self::LEAFLET_VERSION );
		wp_register_script( 'incalendar-leaflet', INCALENDAR_URL . 'assets/leaflet/leaflet.js', array(), self::LEAFLET_VERSION, true );

		$overrides = InCalendar_Customizer::inline_css();
		if ( $overrides ) {
			wp_add_inline_style( 'incalendar-frontend', $overrides );
		}

		/**
		 * Fires on a page that gets the front end's style and script, once they are enqueued and Leaflet's
		 * style and script are registered: where an add-on registers its own, which may depend on them.
		 */
		do_action( 'incalendar_frontend_assets' );
	}

	/**
	 * The addresses of Leaflet's stylesheet and script, with the version their handles are registered
	 * with: what a map element carries for a script that loads Leaflet itself, when the page did not
	 * bring it.
	 *
	 * @return array Keys 'css' and 'js'.
	 */
	public static function leaflet_urls() {
		return array(
			'css' => INCALENDAR_URL . 'assets/leaflet/leaflet.css?ver=' . self::LEAFLET_VERSION,
			'js'  => INCALENDAR_URL . 'assets/leaflet/leaflet.js?ver=' . self::LEAFLET_VERSION,
		);
	}

	/**
	 * A view the calendar renders: the value when it is one of views(), else the
	 * fallback when that is one, else the list.
	 *
	 * @param mixed  $value    A view, as a request, a block or a shortcode names it.
	 * @param string $fallback The view to use otherwise.
	 * @return string
	 */
	public static function sanitize_view( $value, $fallback = 'list' ) {
		$views = self::views();
		$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		if ( in_array( $value, $views, true ) ) {
			return $value;
		}

		return in_array( $fallback, $views, true ) ? $fallback : 'list';
	}

	/**
	 * The labels of the calendar's own views, by slug, in their order.
	 *
	 * @return array
	 */
	private static function free_labels() {
		return array(
			'list'  => __( 'List', 'incalendar' ),
			'month' => __( 'Month', 'incalendar' ),
			'day'   => __( 'Day', 'incalendar' ),
		);
	}

	/**
	 * A list of labels by view as a filter answered it, cleaned: an entry is kept when its slug is a
	 * non-empty string sanitize_key() leaves as it is and its label a non-empty string, and only for a
	 * slug $allowed holds, when it is given; a view of the calendar's own that is missing is put back,
	 * in front, in their order. An answer that is not an array is $default.
	 *
	 * @param mixed      $answer  The filter's answer.
	 * @param array      $default The labels the filter was given.
	 * @param array|null $allowed The slugs an entry may have; null for any.
	 * @return array
	 */
	private static function clean_labels( $answer, array $default, $allowed = null ) {
		if ( ! is_array( $answer ) ) {
			return $default;
		}
		$kept = array();
		foreach ( $answer as $slug => $label ) {
			if ( ! is_string( $slug ) || '' === $slug || sanitize_key( $slug ) !== $slug || ! is_string( $label ) || '' === $label ) {
				continue;
			}
			if ( null !== $allowed && ! in_array( $slug, $allowed, true ) ) {
				continue;
			}
			$kept[ $slug ] = $label;
		}

		return array_diff_key( self::free_labels(), $kept ) + $kept;
	}

	/**
	 * The views the calendar renders on this site, label by slug, in their order: list, month and day,
	 * and the views another plugin adds (incalendar_calendar_views), which it renders itself
	 * (incalendar_calendar_view_html). The Default view setting offers them, and the calendar block.
	 *
	 * @return array
	 */
	public static function view_labels() {
		/**
		 * Filters the views the calendar renders, label by slug, in their order. A view added is rendered by a
		 * callback of incalendar_calendar_view_html, and offered in the switcher by one of incalendar_view_switcher.
		 * An answer that is not an array is the default; an entry is kept when its slug is a non-empty string
		 * sanitize_key() leaves as it is and its label a non-empty string; a view of inCalendar's own missing
		 * from the answer is put back, in front, in its order.
		 *
		 * @param array $labels Label by slug: list, month and day.
		 */
		return self::clean_labels( apply_filters( 'incalendar_calendar_views', self::free_labels() ), self::free_labels() );
	}

	/**
	 * The views the calendar renders on this site (view_labels()). A calendar asked for any
	 * other, by its address, its block, its shortcode or the default view, shows the list.
	 *
	 * @return string[]
	 */
	public static function views() {
		return array_keys( self::view_labels() );
	}

	/**
	 * The [incalendar] shortcode: the calendar, with every event.
	 *
	 * @param array|string $atts 'view' and 'count'.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		return self::calendar( $atts );
	}

	/**
	 * The calendar, as the shortcode, the block and the templates print it: the
	 * wrapper, whose data attributes drive the AJAX navigation in frontend.js,
	 * around the toolbar and the view. Given a term, it shows only the events of
	 * that term and, in a hierarchical taxonomy, of the terms under it: the
	 * wrapper names the term (data-term), every AJAX request carries it, and the
	 * filter bar does not offer the term's taxonomy. Given a venue or an organizer,
	 * it shows only the events at that venue or by that organizer, the same way
	 * (data-place); a venue's calendar offers no menu of venues.
	 *
	 * The limit, a term or a place, rides the $term argument down to every view, as
	 * calendar_limit() resolves it.
	 *
	 * @param array|string             $atts 'view' and 'count', as the shortcode takes them.
	 * @param WP_Term|WP_Post|int|null $term The term a term's page shows, or its id (calendar_term()); the
	 *                                       venue or organizer a place's page shows (calendar_place());
	 *                                       null for every event.
	 * @return string
	 */
	public static function calendar( $atts = array(), $term = null ) {
		$atts = shortcode_atts(
			array(
				'view'  => incalendar_get_setting( 'default_view' ),
				'count' => incalendar_get_setting( 'per_page' ),
			),
			$atts,
			'incalendar'
		);

		// The view this calendar was given, which its AJAX requests keep (data-default-view).
		$default = self::sanitize_view( $atts['view'] );
		$limit   = self::calendar_limit( $term );
		$term    = $limit instanceof WP_Term ? $limit : null;
		$place   = $limit && ! $term ? $limit : null;

		// View switching via URL, so users can navigate without page builders.
		$view = self::sanitize_view( isset( $_GET['incalendar_view'] ) ? sanitize_key( wp_unslash( $_GET['incalendar_view'] ) ) : '', $default ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; sanitize_view() keeps a view or nothing.

		// The data attributes drive AJAX navigation in frontend.js; without
		// JS every control degrades to a normal page load.
		$html = '<div class="incalendar-wrap incalendar-view-' . esc_attr( $view ) . '" data-incalendar-calendar'
			. ' data-count="' . absint( $atts['count'] ) . '"'
			. ' data-default-view="' . esc_attr( $default ) . '"'
			. ( $term ? ' data-term="' . absint( $term->term_id ) . '"' : '' )
			. ( $place ? ' data-place="' . absint( $place->ID ) . '"' : '' )
			. ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( 'incalendar_calendar' ) ) . '">';

		return $html . self::calendar_inner( $view, absint( $atts['count'] ), $limit ) . '</div>';
	}

	/**
	 * The calendar of a venue or an organizer, as its page prints it, or nothing when
	 * the visitor may not see the place (calendar_place()): a calendar of every event
	 * would stand in for it otherwise.
	 *
	 * @param WP_Post|int  $place The venue or the organizer, or its id.
	 * @param array|string $atts  'view' and 'count', as the shortcode takes them.
	 * @return string
	 */
	public static function place_calendar( $place, $atts = array() ) {
		$place = self::calendar_place( $place );

		return $place ? self::calendar( $atts, $place ) : '';
	}

	/**
	 * A term a calendar may be limited to: a term of the event categories or of one
	 * of the taxonomies an add-on registers (InCalendar_Post_Types::term_page_taxonomies()).
	 *
	 * @param WP_Term|int|null $term The term, or its id.
	 * @return WP_Term|null The term; null for a term that does not exist, a term of any
	 *                      other taxonomy (the tags included), or anything else.
	 */
	public static function calendar_term( $term ) {
		if ( is_int( $term ) ) {
			$term = $term > 0 ? get_term( $term ) : null;
		}
		if ( ! $term instanceof WP_Term ) {
			return null;
		}

		return in_array( $term->taxonomy, InCalendar_Post_Types::term_page_taxonomies(), true ) ? $term : null;
	}

	/**
	 * A venue or an organizer a calendar may be limited to: one the visitor may see,
	 * as its page shows it. Published, or another status the visitor may read (a
	 * private one, or a draft in a preview), not in the trash, and not waiting for
	 * its password.
	 *
	 * @param WP_Post|int|null $place The venue or the organizer, or its id.
	 * @return WP_Post|null The post; null for anything else, a post that does not exist included.
	 */
	public static function calendar_place( $place ) {
		if ( is_int( $place ) ) {
			$place = $place > 0 ? get_post( $place ) : null;
		}
		if ( ! is_object( $place ) || $place instanceof WP_Term || ! isset( $place->ID, $place->post_type, $place->post_status ) ) {
			return null;
		}
		if ( ! in_array( $place->post_type, array( InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ), true ) || 'trash' === $place->post_status ) {
			return null;
		}
		if ( 'publish' !== $place->post_status && ! current_user_can( 'read_post', (int) $place->ID ) ) {
			return null;
		}

		return post_password_required( $place ) ? null : $place;
	}

	/**
	 * What a calendar may be limited to: a term (calendar_term()), or a venue or an
	 * organizer (calendar_place()). An id is a term's, as calendar() has always taken
	 * it; a venue or an organizer comes as its post.
	 *
	 * @param WP_Term|WP_Post|int|null $limit The term or its id, or the venue or the organizer.
	 * @return WP_Term|WP_Post|null
	 */
	public static function calendar_limit( $limit ) {
		$term = self::calendar_term( $limit );
		if ( $term ) {
			return $term;
		}

		return is_object( $limit ) ? self::calendar_place( $limit ) : null;
	}

	/**
	 * The venue or the organizer whose page is being shown, when the visitor may see it.
	 *
	 * @return WP_Post|null Null on any other page, in an AJAX request and in the editor.
	 */
	public static function page_place() {
		if ( ! is_singular( array( InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ) ) ) {
			return null;
		}

		return self::calendar_place( get_queried_object() );
	}

	/**
	 * The term whose page is being shown, when a calendar may be limited to it.
	 *
	 * @return WP_Term|null Null on any other page, in an AJAX request and in the editor.
	 */
	public static function page_term() {
		if ( ! is_tax( InCalendar_Post_Types::term_page_taxonomies() ) ) {
			return null;
		}

		return self::calendar_term( get_queried_object() );
	}

	/**
	 * The terms right under one, as links to their pages: on a term's page they lead
	 * to the narrower terms, as the filter bar does not offer the page's taxonomy.
	 * Only terms that events use, by name, as in the filter bar. They sit outside the
	 * calendar's wrapper, so the script never takes them for its navigation.
	 *
	 * @param WP_Term|int|null $term The page's term (calendar_term()).
	 * @return string '' when it has none.
	 */
	public static function term_children( $term ) {
		$term = self::calendar_term( $term );
		if ( ! $term || ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
			return '';
		}
		$children = get_terms(
			array(
				'taxonomy'   => $term->taxonomy,
				'parent'     => (int) $term->term_id,
				'hide_empty' => true,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $children ) ) {
			return '';
		}

		$links = '';
		foreach ( $children as $child ) {
			$url = get_term_link( $child );
			if ( is_wp_error( $url ) ) {
				continue;
			}
			$links .= '<li><a class="incalendar-term-child" href="' . esc_url( $url ) . '">' . esc_html( $child->name ) . '</a></li>';
		}
		if ( '' === $links ) {
			return '';
		}

		$info = InCalendar_Post_Types::event_taxonomies();
		/* translators: 1: the plural name of a taxonomy, for example "Event Categories", 2: a term's name, for example "Music". */
		$label = sprintf( __( '%1$s in %2$s', 'incalendar' ), $info[ $term->taxonomy ]['plural'], $term->name );

		return '<nav class="incalendar-wrap incalendar-term-children" aria-label="' . esc_attr( $label ) . '"><ul class="incalendar-term-children__list" role="list">' . $links . '</ul></nav>';
	}

	/**
	 * Toolbar + active view + iCal link — everything inside the calendar
	 * wrapper. AJAX responses return exactly this, so a swap of the
	 * wrapper's children re-renders the whole calendar.
	 *
	 * @param string               $view  Active view: list, month, day, or one another plugin added (views()).
	 * @param int                  $count List-view page size.
	 * @param WP_Term|WP_Post|null $term  What the calendar is limited to (calendar_limit()): a term, a
	 *                                    venue or an organizer; null for every event.
	 * @return string
	 */
	protected static function calendar_inner( $view, $count, $term = null ) {
		$html  = '<div class="incalendar-toolbar">';
		$html .= self::view_switcher( $view, $term );
		$html .= self::search_form();
		$html .= self::filter_form( $term );
		$html .= '</div>';
		$html .= self::render_selections( $term );

		// The view, in a box frontend.css measures: a narrow calendar, on a phone or in a
		// narrow column, lays out its bar and its month for touch (a container query).
		$html .= '<div class="incalendar-calendar-body">';
		switch ( $view ) {
			case 'month':
				$html .= self::render_month( $term );
				break;
			case 'day':
				$html .= self::render_day( $term );
				break;
			case 'list':
				$html .= self::render_list( $count, $term );
				break;
			default:
				$html .= self::render_added_view( $view, $count, $term );
		}
		$html .= '</div>';

		if ( incalendar_get_setting( 'enable_ical' ) ) {
			$html .= '<div class="incalendar-subscribe">' . InCalendar_Ical::dropdown( InCalendar_Ical::subscribe_links(), __( 'Subscribe to calendar', 'incalendar' ) ) . '</div>';
		}

		return $html;
	}

	/**
	 * A view another plugin added (view_labels()), as its callback renders it; the list when nobody does.
	 *
	 * @param string               $view  The view.
	 * @param int                  $count List-view page size.
	 * @param WP_Term|WP_Post|null $term  What the calendar is limited to (calendar_limit()); null for every event.
	 * @return string
	 */
	protected static function render_added_view( $view, $count, $term = null ) {
		/**
		 * Filters the markup of a view of the calendar that is not the list, the month or the day: one a
		 * callback of incalendar_calendar_views added. An answer that is not a non-empty string is the list.
		 *
		 * @param string $html    '': the list.
		 * @param string $view    The view, one of InCalendar_Views::views().
		 * @param array  $context 'count' (int, the list's page size), 'limit' (the term, venue or organizer
		 *                        the calendar is limited to, or null), 'search' (the search, '' when none) and
		 *                        'filters' (what InCalendar_Views::current_filters() answers for the limit).
		 */
		$context = array(
			'count'   => (int) $count,
			'limit'   => $term,
			'search'  => self::current_search(),
			'filters' => self::current_filters( $term ),
		);
		$html    = apply_filters( 'incalendar_calendar_view_html', '', $view, $context );

		return is_string( $html ) && '' !== $html ? $html : self::render_list( $count, $term );
	}

	/**
	 * A venue or organizer as an event shows it: its name, and whether the visitor
	 * may see its details and its page. A private one the visitor cannot read, and
	 * a password-protected one whose password the visitor has not given, show by
	 * name only. The name is the title without the "Private:" or "Protected:" that
	 * get_the_title() puts before it on the front end but not in AJAX answers.
	 *
	 * @param int $post_id Venue or organizer ID.
	 * @return array|null Keys 'name' (string) and 'open' (bool); null when there is no
	 *                    such venue or organizer, or it is in the trash.
	 */
	public static function place( $post_id ) {
		$post = $post_id ? get_post( (int) $post_id ) : null;
		if ( ! $post || ! in_array( $post->post_type, array( InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ), true ) || 'trash' === $post->post_status ) {
			return null;
		}
		$readable = 'private' !== $post->post_status || current_user_can( 'read_post', $post->ID );

		return array(
			'name' => (string) apply_filters( 'the_title', $post->post_title, $post->ID ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied as get_the_title() applies it.
			'open' => $readable && ! post_password_required( $post ),
		);
	}

	/**
	 * The map of a venue ('' until it has coordinates, which the geocoding queue
	 * looks up in the background, or when the visitor may not see the venue, which
	 * is then never queued): a .incalendar-map with the coordinates and the venue's name,
	 * which frontend.js draws with Leaflet on OpenStreetMap, with Leaflet's style and
	 * script enqueued. Another engine may print the map instead
	 * (incalendar_map_html), and enqueues what it needs. Enqueues the map assets only
	 * when actually used. With "Show maps" off (InCalendar_Geo::on()), '' before anything
	 * else: no map, no filter, nothing enqueued.
	 *
	 * @param int $venue_id Venue post ID.
	 * @return string
	 */
	public static function map_html( $venue_id ) {
		if ( ! InCalendar_Geo::on() ) {
			return '';
		}
		$venue = self::place( $venue_id );
		if ( ! $venue || ! $venue['open'] ) {
			return '';
		}
		$coords = InCalendar_Geo::coords( $venue_id );
		if ( ! $coords ) {
			return '';
		}

		/**
		 * Filters the markup of a venue's map, once the venue may be seen and has coordinates. A string
		 * answered is the map, as it is, and inCalendar enqueues nothing for it; any other answer is the
		 * OpenStreetMap element, with Leaflet enqueued.
		 *
		 * @param null   $html     Null: inCalendar's own map.
		 * @param int    $venue_id The venue.
		 * @param array  $coords   Its coordinates, 'lat' and 'lng'.
		 * @param string $label    Its name, as text: escape it where it is printed.
		 */
		$html = apply_filters( 'incalendar_map_html', null, (int) $venue_id, $coords, $venue['name'] );
		if ( is_string( $html ) ) {
			return $html;
		}

		wp_enqueue_style( 'incalendar-leaflet' );
		wp_enqueue_script( 'incalendar-leaflet' );

		return '<div class="incalendar-map" data-lat="' . esc_attr( $coords['lat'] ) . '" data-lng="' . esc_attr( $coords['lng'] ) . '"'
			. ' data-label="' . esc_attr( $venue['name'] ) . '"></div>';
	}

	/**
	 * The current search term from the URL ('' when not searching).
	 *
	 * @return string
	 */
	protected static function current_search() {
		return isset( $_GET['incalendar_q'] ) ? sanitize_text_field( wp_unslash( $_GET['incalendar_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
	}

	/**
	 * Search form. Plain GET form so it works without JS; frontend.js
	 * upgrades it to live AJAX filtering.
	 *
	 * @return string
	 */
	protected static function search_form() {
		$q    = self::current_search();
		$html = '<form class="incalendar-search" method="get" action="" role="search">';

		// Preserve navigation state (and any theme/plugin params) on non-JS submits.
		$html .= self::hidden_state_fields( array( 'incalendar_q', 'incalendar_page' ) );

		$html .= '<input type="search" class="incalendar-input incalendar-search-input" name="incalendar_q" value="' . esc_attr( $q ) . '"'
			. ' placeholder="' . esc_attr__( 'Search events…', 'incalendar' ) . '"'
			. ' aria-label="' . esc_attr__( 'Search events', 'incalendar' ) . '">';
		$html .= '<button type="submit" class="incalendar-search-btn" aria-label="' . esc_attr__( 'Search', 'incalendar' ) . '">'
			. '<svg class="incalendar-detail-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>'
			. '</button>';
		$html .= '</form>';

		return $html;
	}

	/**
	 * The navigation state (the view, the month, the search, the filters) as hidden
	 * fields, so a GET form submitted without JavaScript keeps it. A filter whose
	 * terms came as an array is flattened to its comma-separated form; the venues'
	 * parameter is one of the incalendar_tax_ family. What an AJAX request carries besides
	 * the address (TRANSPORT_PARAMS, and its action and nonce) is left out.
	 *
	 * @param string[] $skip Parameters the form sets itself.
	 * @return string
	 */
	protected static function hidden_state_fields( array $skip ) {
		$skip = array_merge( $skip, self::TRANSPORT_PARAMS );
		if ( wp_doing_ajax() ) {
			$skip = array_merge( $skip, array( 'action', 'nonce' ) );
		}
		$html = '';
		// A form sent with GET drops the query its address had, so each parameter the page came with (a
		// plain permalink's page_id, another plugin's language) is carried as a hidden field: the calendar
		// cannot know their names, so the query is walked, every value sanitized as it is read.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state.
		foreach ( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || in_array( $key, $skip, true ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				if ( 0 !== strpos( $key, 'incalendar_tax_' ) ) {
					continue;
				}
				$value = implode( ',', array_map( 'sanitize_text_field', array_filter( $value, 'is_scalar' ) ) );
			}
			// The name was cleaned above; it is cleaned where it is printed too, so the line says so itself.
			$html .= '<input type="hidden" name="' . esc_attr( sanitize_key( $key ) ) . '" value="' . esc_attr( sanitize_text_field( (string) $value ) ) . '">';
		}

		return $html;
	}

	/**
	 * The values of a filter parameter: several terms come as an array from the
	 * form, or comma-separated from a link.
	 *
	 * @param string $param Parameter name.
	 * @return string[] Slugs or ids, cleaned.
	 */
	protected static function filter_values( $param ) {
		if ( ! isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
			return array();
		}
		$raw    = map_deep( wp_unslash( $_GET[ $param ] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		$raw    = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$values = array();
		foreach ( $raw as $value ) {
			$value = sanitize_title( (string) $value );
			if ( '' !== $value ) {
				$values[] = $value;
			}
		}

		return array_values( array_unique( $values ) );
	}

	/**
	 * The venues the calendar is filtered by: VENUE_PARAM, or in an AJAX request
	 * the earlier parameter, which a history entry pushed before the update
	 * still holds. A page request with the old parameter never gets here: it is
	 * redirected first.
	 *
	 * @return string[] Venue ids, as text.
	 */
	protected static function venue_values() {
		$values = self::filter_values( self::VENUE_PARAM );
		if ( ! $values && wp_doing_ajax() ) {
			$values = self::filter_values( self::LEGACY_VENUE_PARAM );
		}

		return $values;
	}

	/**
	 * What is chosen in the filter bar, as chips with a way to drop each, and the
	 * search term, with a link that clears everything. Nothing when nothing is chosen.
	 * The term of a term's calendar is no choice: it never shows as a chip, nor does
	 * a venue in a venue's calendar. Nor are the past events alone: the list's
	 * Upcoming | Past control leads back from them, and "Clear" drops them only with
	 * a chip.
	 *
	 * @param WP_Term|WP_Post|null $term What the calendar is limited to; null for every event.
	 * @return string
	 */
	protected static function render_selections( $term = null ) {
		$chips       = array();
		$info        = InCalendar_Post_Types::event_taxonomies();
		$fixed_venue = self::limits_to_venue( $term );
		$term        = $term instanceof WP_Term ? $term : null; // From here on, the term of a term's calendar only.

		foreach ( InCalendar_Post_Types::filter_taxonomies() as $taxonomy ) {
			if ( $term && $term->taxonomy === $taxonomy ) {
				continue; // The page's taxonomy: its term is fixed, and the address cannot change it.
			}
			$param = self::filter_param( $taxonomy );
			$slugs = self::filter_values( $param );
			foreach ( $slugs as $slug ) {
				$found = get_term_by( 'slug', $slug, $taxonomy );
				$rest  = array_values( array_diff( $slugs, array( $slug ) ) );
				$chips[] = array(
					'label' => ( $found && ! is_wp_error( $found ) ) ? $found->name : $slug,
					'group' => isset( $info[ $taxonomy ] ) ? $info[ $taxonomy ]['singular'] : $taxonomy,
					'url'   => add_query_arg( array( $param => $rest ? implode( ',', $rest ) : false, 'incalendar_page' => false ) ),
				);
			}
		}

		if ( incalendar_get_setting( 'filter_venues' ) && ! $fixed_venue ) {
			$ids = self::venue_values();
			foreach ( $ids as $id ) {
				$venue = get_post( (int) $id );
				$rest  = array_values( array_diff( $ids, array( $id ) ) );
				$chips[] = array(
					'label' => ( $venue && InCalendar_Post_Types::VENUE === $venue->post_type ) ? get_the_title( $venue ) : $id,
					'group' => __( 'Venue', 'incalendar' ),
					'url'   => add_query_arg( array( self::VENUE_PARAM => $rest ? implode( ',', $rest ) : false, self::LEGACY_VENUE_PARAM => false, 'incalendar_page' => false ) ),
				);
			}
		}

		$q = self::current_search();
		if ( '' !== $q ) {
			$chips[] = array(
				'label' => '“' . $q . '”',
				'group' => __( 'Search', 'incalendar' ),
				'url'   => add_query_arg( array( 'incalendar_q' => false, 'incalendar_page' => false ) ),
			);
		}

		// The past events alone bring no "Clear": the list's Upcoming leads back from them.
		if ( ! $chips ) {
			return '';
		}

		$clear_args = array(
			'incalendar_q'                  => false,
			'incalendar_scope'              => false,
			'incalendar_page'               => false,
			self::VENUE_PARAM        => false,
			self::LEGACY_VENUE_PARAM => false,
		);
		if ( $fixed_venue ) {
			// With plain permalinks a venue's own address is ?incalendar_venue={name}: "Clear" keeps it.
			unset( $clear_args[ self::LEGACY_VENUE_PARAM ] );
		}
		foreach ( InCalendar_Post_Types::filter_taxonomies() as $taxonomy ) {
			$clear_args[ self::filter_param( $taxonomy ) ] = false;
		}

		$html  = '<div class="incalendar-selections">';
		$html .= '<span class="incalendar-selections__label">' . esc_html__( 'Your selections:', 'incalendar' ) . '</span>';
		$html .= '<ul class="incalendar-selections__list" role="list">';
		foreach ( $chips as $chip ) {
			/* translators: 1: what is filtered, for example "Category", 2: the chosen value. */
			$name  = sprintf( __( 'Remove %1$s: %2$s', 'incalendar' ), $chip['group'], $chip['label'] );
			$html .= '<li><a class="incalendar-selection" href="' . esc_url( $chip['url'] ) . '" aria-label="' . esc_attr( $name ) . '">' . esc_html( $chip['label'] ) . '<span class="incalendar-selection__x" aria-hidden="true">&#10005;</span></a></li>';
		}
		$html .= '</ul>';
		$html .= '<a class="incalendar-search-clear" href="' . esc_url( add_query_arg( $clear_args ) ) . '">' . esc_html__( 'Clear', 'incalendar' ) . '</a>';

		return $html . '</div>';
	}

	/**
	 * The row key of a taxonomy in the details box: 'categories' and 'tags' for the
	 * built-in two, as always, and 'tax-{slug}' for the taxonomies an add-on registers.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public static function taxonomy_row_key( $taxonomy ) {
		if ( InCalendar_Post_Types::CATEGORY === $taxonomy ) {
			return 'categories';
		}
		if ( InCalendar_Post_Types::TAG === $taxonomy ) {
			return 'tags';
		}
		return 'tax-' . substr( $taxonomy, strlen( 'incalendar_' ) );
	}

	/**
	 * The query parameter that filters the calendar by a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public static function filter_param( $taxonomy ) {
		return 'incalendar_tax_' . $taxonomy;
	}

	/**
	 * The filters in the URL, resolved to ids: for each taxonomy, the terms named
	 * by its parameter (several, comma-separated or as an array) and, in a
	 * hierarchical taxonomy, their descendants; under '_venue', the published
	 * venues named by the venue parameter (venue_values()). A parameter that names
	 * nothing that exists resolves to an empty list, which matches nothing.
	 *
	 * A term's calendar starts from its term and the terms under it, whether or not
	 * the filter bar offers its taxonomy; that taxonomy's parameter is not read. A
	 * venue's calendar starts from the venue under '_venue', whatever the venue filter
	 * says, and an organizer's from the organizer under '_organizer'.
	 *
	 * @param WP_Term|WP_Post|int|null $term What the calendar is limited to (calendar_limit()): a term or its
	 *                                       id, a venue or an organizer; null for every event.
	 * @return array Ids by taxonomy name, plus '_venue' and '_organizer'; empty when nothing is filtered.
	 */
	public static function current_filters( $term = null ) {
		$limit   = self::calendar_limit( $term );
		$term    = $limit instanceof WP_Term ? $limit : null;
		$filters = $term ? array( $term->taxonomy => self::term_and_children( $term ) ) : array();
		if ( $limit && ! $term ) {
			$filters[ InCalendar_Post_Types::VENUE === $limit->post_type ? '_venue' : '_organizer' ] = array( (int) $limit->ID );
		}
		foreach ( InCalendar_Post_Types::filter_taxonomies() as $taxonomy ) {
			if ( isset( $filters[ $taxonomy ] ) ) {
				continue; // The page's taxonomy: its term is fixed, whatever the address says.
			}
			$slugs = self::filter_values( self::filter_param( $taxonomy ) );
			if ( ! $slugs ) {
				continue;
			}
			$ids = array();
			foreach ( $slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, $taxonomy );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$ids[] = (int) $term->term_id;
				if ( is_taxonomy_hierarchical( $taxonomy ) ) {
					$children = get_term_children( (int) $term->term_id, $taxonomy );
					if ( is_array( $children ) ) {
						$ids = array_merge( $ids, array_map( 'intval', $children ) );
					}
				}
			}
			$filters[ $taxonomy ] = array_values( array_unique( $ids ) );
		}

		if ( incalendar_get_setting( 'filter_venues' ) && ! isset( $filters['_venue'] ) ) {
			$venues = self::venue_values();
			if ( $venues ) {
				$ids = array();
				foreach ( $venues as $id ) {
					$venue = get_post( (int) $id );
					if ( $venue && InCalendar_Post_Types::VENUE === $venue->post_type && 'publish' === $venue->post_status ) {
						$ids[] = (int) $id;
					}
				}
				$filters['_venue'] = $ids;
			}
		}

		return $filters;
	}

	/**
	 * A term's id and, in a hierarchical taxonomy, the ids of every term under it,
	 * as current_filters() resolves a term the filter bar names.
	 *
	 * @param WP_Term $term The term.
	 * @return int[]
	 */
	private static function term_and_children( $term ) {
		$ids = array( (int) $term->term_id );
		if ( is_taxonomy_hierarchical( $term->taxonomy ) ) {
			$children = get_term_children( (int) $term->term_id, $term->taxonomy );
			if ( is_array( $children ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $children ) );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The filter bar: one menu per taxonomy chosen in Events → Settings that has
	 * terms in use, and one of venues when chosen, each a list of checkboxes under
	 * a button, so several terms can be picked. A plain GET form, so it works
	 * without JS; frontend.js applies a choice as soon as it is made and hides
	 * the button. A term's calendar offers no menu of the term's taxonomy, and a
	 * venue's calendar no menu of venues.
	 *
	 * @param WP_Term|WP_Post|null $term What the calendar is limited to; null for every event.
	 * @return string '' when nothing has anything to offer.
	 */
	protected static function filter_form( $term = null ) {
		$menus = '';
		$info  = InCalendar_Post_Types::event_taxonomies();
		$venue = self::limits_to_venue( $term );
		$term  = $term instanceof WP_Term ? $term : null; // From here on, the term of a term's calendar only.
		// The venue filter's earlier parameter is dropped, but not on a venue's page, whose own address
		// it is with plain permalinks (?incalendar_venue={name}).
		$skip = $venue ? array( 'incalendar_page', self::VENUE_PARAM ) : array( 'incalendar_page', self::VENUE_PARAM, self::LEGACY_VENUE_PARAM );

		foreach ( InCalendar_Post_Types::filter_taxonomies() as $taxonomy ) {
			$param  = self::filter_param( $taxonomy );
			$skip[] = $param;
			if ( $term && $term->taxonomy === $taxonomy ) {
				continue; // The page's taxonomy: no menu, and the form drops a value the address holds for it.
			}
			$options = array();
			foreach ( self::term_options( $taxonomy ) as $option ) {
				$options[] = array( $option['slug'], str_repeat( '— ', $option['depth'] ) . $option['name'] );
			}
			$menus .= self::filter_menu( $param, isset( $info[ $taxonomy ] ) ? $info[ $taxonomy ]['plural'] : $taxonomy, $options );
		}

		if ( incalendar_get_setting( 'filter_venues' ) && ! $venue ) {
			$options = array();
			foreach ( self::venue_options() as $option ) {
				$options[] = array( (string) $option->ID, get_the_title( $option ) );
			}
			$menus .= self::filter_menu( self::VENUE_PARAM, __( 'Venues', 'incalendar' ), $options );
		}

		if ( '' === $menus ) {
			return '';
		}

		$html = '<form class="incalendar-filters" method="get" action="" aria-label="' . esc_attr__( 'Filter events', 'incalendar' ) . '">';
		// Preserve navigation state (the view, the month, the search) on non-JS submits; a new filter restarts pagination.
		$html .= self::hidden_state_fields( $skip );
		$html .= '<span class="incalendar-filters__label">' . esc_html__( 'Filters:', 'incalendar' ) . '</span>';
		$html .= $menus;
		$html .= '<button type="submit" class="incalendar-filter-go">' . esc_html__( 'Filter', 'incalendar' ) . '</button>';

		return $html . '</form>';
	}

	/**
	 * Whether a calendar is a venue's: its venue is fixed, so its filter bar offers no
	 * venues and shows no venue as a choice.
	 *
	 * @param WP_Term|WP_Post|null $limit What the calendar is limited to.
	 * @return bool
	 */
	private static function limits_to_venue( $limit ) {
		return is_object( $limit ) && ! $limit instanceof WP_Term && isset( $limit->post_type ) && InCalendar_Post_Types::VENUE === $limit->post_type;
	}

	/**
	 * One menu of the filter bar: a disclosure whose summary names the group and
	 * how many are chosen, with a checkbox per option inside.
	 *
	 * @param string $param   The parameter the checkboxes post, as {param}[].
	 * @param string $label   The group's name.
	 * @param array  $options Each an array of value and label.
	 * @return string '' without options.
	 */
	protected static function filter_menu( $param, $label, array $options ) {
		if ( ! $options ) {
			return '';
		}
		$chosen = self::VENUE_PARAM === $param ? self::venue_values() : self::filter_values( $param );
		$id     = 'incalendar-filter-' . sanitize_html_class( $param );

		$html  = '<details class="incalendar-filter" data-incalendar-filter data-incalendar-param="' . esc_attr( $param ) . '">';
		$html .= '<summary class="incalendar-filter__summary">' . esc_html( $label );
		if ( $chosen ) {
			$html .= ' <span class="incalendar-filter__count">' . esc_html( count( $chosen ) ) . '</span>';
		}
		$html .= '</summary>';
		$html .= '<div class="incalendar-filter__menu"><ul class="incalendar-filter__options" role="list" aria-label="' . esc_attr( $label ) . '">';
		foreach ( $options as $index => $option ) {
			$option_id = $id . '-' . $index;
			$html     .= '<li><label class="incalendar-filter__option" for="' . esc_attr( $option_id ) . '">'
				. '<input type="checkbox" id="' . esc_attr( $option_id ) . '" name="' . esc_attr( $param ) . '[]" value="' . esc_attr( $option[0] ) . '"' . checked( in_array( (string) $option[0], $chosen, true ), true, false ) . ' class="incalendar-checkbox">'
				. '<span>' . esc_html( $option[1] ) . '</span></label></li>';
		}
		$html .= '</ul></div></details>';

		return $html;
	}

	/**
	 * The published venues, for the filter bar.
	 *
	 * @return WP_Post[]
	 */
	protected static function venue_options() {
		return get_posts(
			array(
				'post_type'      => InCalendar_Post_Types::VENUE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * The terms of a taxonomy that events use, as menu options, children under their parents.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $parent   Parent term id; 0 for the top level.
	 * @param int    $depth    Nesting depth of the options returned.
	 * @return array Each with keys 'slug', 'name' and 'depth'.
	 */
	protected static function term_options( $taxonomy, $parent = 0, $depth = 0 ) {
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => true,
			'orderby'    => 'name',
		);
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$args['parent'] = $parent;
		}
		$terms = get_terms( $args );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$options = array();
		foreach ( $terms as $term ) {
			$options[] = array(
				'slug'  => $term->slug,
				'name'  => $term->name,
				'depth' => $depth,
			);
			if ( is_taxonomy_hierarchical( $taxonomy ) && $depth < 3 ) {
				$options = array_merge( $options, self::term_options( $taxonomy, (int) $term->term_id, $depth + 1 ) );
			}
		}

		return $options;
	}

	/**
	 * AJAX navigation endpoint: returns the calendar's inner HTML for the
	 * requested state (view, month, day, page, search), limited to the term a
	 * term's calendar names (incalendar_term), or to the venue or the organizer a place's
	 * calendar names (incalendar_place). A term or a place no calendar may be limited to,
	 * or both at once, gets a 400, and the script loads the page itself.
	 */
	public static function ajax_calendar() {
		check_ajax_referer( 'incalendar_calendar', 'nonce' );

		$term = null;
		if ( isset( $_GET['incalendar_term'] ) ) {
			$raw  = map_deep( wp_unslash( $_GET['incalendar_term'] ), 'sanitize_text_field' ); // Only an id is kept, by absint() and calendar_term().
			$term = is_scalar( $raw ) ? self::calendar_term( absint( $raw ) ) : null;
			if ( ! $term ) {
				wp_send_json_error( null, 400 );
			}
		}
		if ( isset( $_GET['incalendar_place'] ) ) {
			$raw   = map_deep( wp_unslash( $_GET['incalendar_place'] ), 'sanitize_text_field' ); // Only an id is kept, by absint() and calendar_place().
			$place = ( ! $term && is_scalar( $raw ) ) ? self::calendar_place( absint( $raw ) ) : null;
			if ( ! $place ) {
				wp_send_json_error( null, 400 );
			}
			$term = $place; // The calendar's limit rides $term, as calendar_inner() takes it.
		}

		// Nav links inside the response are built with add_query_arg(),
		// which reads REQUEST_URI — point it at the page the calendar
		// lives on (sent by JS) instead of admin-ajax.php.
		if ( isset( $_GET['incalendar_base'] ) ) {
			$base  = esc_url_raw( wp_unslash( $_GET['incalendar_base'] ) );
			$parts = wp_parse_url( $base );
			if ( ! empty( $parts['path'] ) && 0 === strpos( $parts['path'], '/' ) ) {
				$_SERVER['REQUEST_URI'] = $parts['path'] . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			}
		}

		// The view the address names; else the one the block or shortcode was given, which
		// frontend.js sends; else the setting. Each only when the calendar renders it.
		$fallback = self::sanitize_view( incalendar_get_setting( 'default_view' ) );
		$fallback = self::sanitize_view( isset( $_GET['incalendar_default_view'] ) ? sanitize_key( wp_unslash( $_GET['incalendar_default_view'] ) ) : '', $fallback );
		$view     = self::sanitize_view( isset( $_GET['incalendar_view'] ) ? sanitize_key( wp_unslash( $_GET['incalendar_view'] ) ) : '', $fallback );
		$count    = isset( $_GET['incalendar_count'] ) ? absint( wp_unslash( $_GET['incalendar_count'] ) ) : (int) incalendar_get_setting( 'per_page' );

		wp_send_json_success(
			array(
				'html' => self::calendar_inner( $view, $count, $term ),
				'view' => $view,
			)
		);
	}

	/**
	 * The views a visitor switches between: list, month and day, and those another plugin offers
	 * (incalendar_view_switcher). The view being shown is always there.
	 *
	 * @param string               $current The view shown.
	 * @param WP_Term|WP_Post|null $limit   What the calendar is limited to (calendar_limit()).
	 * @return string
	 */
	protected static function view_switcher( $current, $limit = null ) {
		/**
		 * Filters the views the switcher links to, label by slug, in their order. An answer that is not an
		 * array is the default; only views of InCalendar_Views::views() with a non-empty string label are kept,
		 * a view of inCalendar's own missing is put back, in front, and the view shown is added, with its label,
		 * when it is missing.
		 *
		 * @param array                $labels  Label by slug: list, month and day.
		 * @param string               $current The view shown.
		 * @param WP_Term|WP_Post|null $limit   What the calendar is limited to: a term, a venue or an organizer; null for every event.
		 */
		$labels = self::view_labels();
		$views  = self::clean_labels( apply_filters( 'incalendar_view_switcher', self::free_labels(), $current, $limit ), self::free_labels(), array_keys( $labels ) );
		if ( ! isset( $views[ $current ] ) && isset( $labels[ $current ] ) ) {
			$views[ $current ] = $labels[ $current ];
		}
		$html = '<nav class="incalendar-switcher" aria-label="' . esc_attr__( 'Calendar views', 'incalendar' ) . '">';
		foreach ( $views as $key => $label ) {
			// Drop state that belongs to other views (a stale incalendar_day would
			// otherwise follow the visitor into month view, and so on).
			// The search term intentionally survives view switches.
			$url = add_query_arg(
				array(
					'incalendar_view'  => $key,
					'incalendar_month' => false,
					'incalendar_day'   => false,
					'incalendar_page'  => false,
					'incalendar_scope' => false,
				)
			);
			$class = $key === $current ? 'incalendar-switcher-item is-active' : 'incalendar-switcher-item';
			$html .= sprintf( '<a class="%s" href="%s">%s</a>', esc_attr( $class ), esc_url( $url ), esc_html( $label ) );
		}
		return $html . '</nav>';
	}

	/* ----------------------------------------------------------------- List */

	/**
	 * The list view: upcoming events, or past ones, a page at a time. The Upcoming |
	 * Past control comes first, above the events or the empty state, and the pages'
	 * links last; calendar_inner() puts the subscribe menu after them.
	 *
	 * @param int                  $count List page size.
	 * @param WP_Term|WP_Post|null $term  What the calendar is limited to (calendar_limit()); null for every event.
	 * @return string
	 */
	protected static function render_list( $count, $term = null ) {
		$paged  = isset( $_GET['incalendar_page'] ) ? max( 1, absint( wp_unslash( $_GET['incalendar_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$count  = max( self::COUNT_MIN, min( self::COUNT_MAX, $count ) );
		$search = self::current_search();

		// Searching spans both time directions in one response, so it has no Upcoming | Past control.
		if ( $search ) {
			return self::render_search_results( $count, $search, $term );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$past = isset( $_GET['incalendar_scope'] ) && 'past' === sanitize_key( wp_unslash( $_GET['incalendar_scope'] ) );

		$filters = self::current_filters( $term );
		$rows    = $past
			? InCalendar_Query::past( $count + 1, ( $paged - 1 ) * $count, '', $filters )
			: InCalendar_Query::upcoming( $count + 1, ( $paged - 1 ) * $count, '', $filters );
		$more = count( $rows ) > $count;
		$rows = array_slice( $rows, 0, $count );

		// Which events these are, right above them: with Past current, the past events need no heading.
		$html = self::scope_nav( $past );

		if ( ! $rows ) {
			$empty = $past
				? esc_html__( 'There are no past events.', 'incalendar' )
				: esc_html__( 'There are no upcoming events.', 'incalendar' );
			return $html . '<p class="incalendar-empty">' . $empty . '</p>';
		}

		return $html . self::render_rows( $rows ) . self::list_pagination( $paged, $more );
	}

	/**
	 * Prev/next pagination for the list view, in one row: Previous at its start and
	 * Next at its end, where frontend.css keeps it when it is alone. The arrows are
	 * icons, drawn and not read. Links preserve the current scope/search automatically
	 * (add_query_arg keeps existing params).
	 *
	 * @param int  $paged Current page.
	 * @param bool $more  Whether a next page exists.
	 * @return string
	 */
	protected static function list_pagination( $paged, $more ) {
		if ( $paged <= 1 && ! $more ) {
			return '';
		}
		$html = '<div class="incalendar-pagination">';
		if ( $paged > 1 ) {
			$html .= '<a class="incalendar-pagination__link incalendar-pagination__link--prev" href="' . esc_url( add_query_arg( 'incalendar_page', $paged - 1 ) ) . '">' . self::icon( 'arrow-left' ) . ' ' . esc_html__( 'Previous', 'incalendar' ) . '</a>';
		}
		if ( $more ) {
			$html .= '<a class="incalendar-pagination__link incalendar-pagination__link--next" href="' . esc_url( add_query_arg( 'incalendar_page', $paged + 1 ) ) . '">' . esc_html__( 'Next', 'incalendar' ) . ' ' . self::icon( 'arrow-right' ) . '</a>';
		}
		return $html . '</div>';
	}

	/**
	 * Upcoming | Past: which events the list view shows, as a small segmented control
	 * drawn as the view switcher, right above the events. A group named for screen
	 * readers; the current choice is marked (aria-current) and stays a link, to its
	 * first page. Each link drops the page and keeps the rest of the address: the
	 * view, the filters and, on a term's page, the page itself (with plain permalinks,
	 * its query variable). frontend.js loads both in place by the group's class, as
	 * Upcoming may carry no incalendar_ parameter.
	 *
	 * @param bool $viewing_past Whether the past scope is active.
	 * @return string
	 */
	protected static function scope_nav( $viewing_past ) {
		$scopes = array(
			/* translators: A choice of the calendar's list view, beside "Past": the events still to come. */
			'upcoming' => __( 'Upcoming', 'incalendar' ),
			/* translators: A choice of the calendar's list view, beside "Upcoming": the events that have ended. */
			'past'     => __( 'Past', 'incalendar' ),
		);
		$current = $viewing_past ? 'past' : 'upcoming';

		$html = '<div class="incalendar-scope-nav" role="group" aria-label="' . esc_attr__( 'Upcoming or past events', 'incalendar' ) . '">';
		foreach ( $scopes as $key => $label ) {
			$url = add_query_arg(
				array(
					'incalendar_scope' => 'past' === $key ? 'past' : false,
					'incalendar_page'  => false,
				)
			);
			$html .= sprintf(
				'<a class="%s" href="%s"%s>%s</a>',
				esc_attr( $key === $current ? 'incalendar-scope-item is-active' : 'incalendar-scope-item' ),
				esc_url( $url ),
				$key === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		return $html . '</div>';
	}

	/**
	 * Search results across both time directions: upcoming matches first,
	 * past matches in their own section. No pagination — search narrows.
	 *
	 * @param int                  $count  List page size (used as the per-section cap).
	 * @param string               $search Search term.
	 * @param WP_Term|WP_Post|null $term   What the calendar is limited to (calendar_limit()); null for every event.
	 * @return string
	 */
	protected static function render_search_results( $count, $search, $term = null ) {
		$limit    = max( $count, 10 );
		$filters  = self::current_filters( $term );
		$upcoming = InCalendar_Query::upcoming( $limit, 0, $search, $filters );
		$past     = InCalendar_Query::past( $limit, 0, $search, $filters );

		if ( ! $upcoming && ! $past ) {
			/* translators: %s: search term */
			return '<p class="incalendar-empty">' . esc_html( sprintf( __( 'No events found for “%s”.', 'incalendar' ), $search ) ) . '</p>';
		}

		$html = '';
		if ( $upcoming ) {
			$html .= '<h2 class="incalendar-events-heading">' . esc_html__( 'Upcoming events', 'incalendar' ) . '</h2>';
			$html .= self::render_rows( $upcoming );
		}
		if ( $past ) {
			$html .= '<h2 class="incalendar-events-heading">' . esc_html__( 'Past events', 'incalendar' ) . '</h2>';
			$html .= self::render_rows( $past );
		}
		return $html;
	}

	/**
	 * Render occurrence rows as the standard event list (used by the list
	 * view, venue/organizer pages, and the category archive template).
	 *
	 * @param array $rows Occurrence rows {event_id, start_dt, end_dt, all_day}.
	 * @return string
	 */
	public static function render_rows( $rows ) {
		self::prime( $rows );
		$html = '<ul class="incalendar-list">';
		foreach ( (array) $rows as $row ) {
			$html .= self::list_item( $row );
		}
		return $html . '</ul>';
	}

	/**
	 * Loads the posts of occurrence rows and all their meta in two queries, before a
	 * listing reads them one row at a time.
	 *
	 * @param array $rows Occurrence rows {event_id, …}.
	 */
	private static function prime( $rows ) {
		$ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( (array) $rows, 'event_id' ) ) ) );
		if ( ! $ids || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}
		_prime_post_caches( $ids, false, true );

		// Then, from the meta just loaded, the venues and the featured images the items show
		// (list_item()), with their meta: one more read for all, rather than one each.
		$extra = array();
		foreach ( $ids as $id ) {
			$extra[] = (int) get_post_meta( $id, '_thumbnail_id', true );
			$extra[] = (int) get_post_meta( $id, '_incalendar_venue_id', true );
		}
		$extra = array_values( array_unique( array_filter( $extra ) ) );
		if ( $extra ) {
			_prime_post_caches( $extra, false, true );
		}
	}

	protected static function list_item( $row ) {
		$event_id = (int) $row->event_id;
		$venue    = self::place( (int) get_post_meta( $event_id, '_incalendar_venue_id', true ) );
		$cost     = get_post_meta( $event_id, '_incalendar_cost', true );
		$ts       = strtotime( $row->start_dt );

		// Featured image when the event has one, date badge tile otherwise —
		// the left column always exists so rows align.
		$html  = '<li class="' . esc_attr( 'incalendar-list-item' . InCalendar_Event_Flags::modifiers( $event_id, 'incalendar-list-item--' ) ) . '">';
		$html .= '<a class="incalendar-list-media" href="' . esc_url( get_permalink( $event_id ) ) . '" aria-hidden="true" tabindex="-1">';
		if ( has_post_thumbnail( $event_id ) ) {
			$html .= get_the_post_thumbnail( $event_id, 'thumbnail', array( 'alt' => '' ) );
		} else {
			$html .= '<span class="incalendar-date-badge"><span class="incalendar-date-badge-month">' . esc_html( date_i18n( 'M', $ts ) ) . '</span><span class="incalendar-date-badge-day">' . esc_html( date_i18n( 'j', $ts ) ) . '</span></span>';
		}
		$html .= '</a>';

		$html .= '<div class="incalendar-list-body">';
		$html .= '<span class="incalendar-date">' . esc_html( InCalendar_Query::format_range( $row->start_dt, $row->end_dt, (bool) $row->all_day ) ) . '</span>';

		$title_link = '<a class="incalendar-title" href="' . esc_url( get_permalink( $event_id ) ) . '">' . esc_html( get_the_title( $event_id ) ) . '</a>';
		$flags      = InCalendar_Event_Flags::featured_mark_html( $event_id ) . InCalendar_Event_Flags::label_html( $event_id );
		// A featured, canceled or postponed event shows its star and its status before the title, on one line.
		$html .= '' === $flags ? $title_link : '<span class="incalendar-title-row">' . $flags . $title_link . '</span>';
		if ( $venue || $cost ) {
			$html .= '<span class="incalendar-list-meta">';
			if ( $venue ) {
				$html .= '<span class="incalendar-venue">' . self::detail_icon( 'where' ) . esc_html( $venue['name'] ) . '</span>';
			}
			if ( $cost ) {
				$html .= '<span class="incalendar-cost">' . self::detail_icon( 'cost' ) . esc_html( $cost ) . '</span>';
			}
			$html .= '</span>';
		}
		$html .= '</div>';

		return $html . '</li>';
	}

	/**
	 * Occurrence rows as cards in a grid, the Related events block's look: each card
	 * holds the event's image, else its date as a tile, then its date, title and venue,
	 * and its title's link stretches over the card, as on a list card.
	 *
	 * @param array $rows Occurrence rows {event_id, start_dt, end_dt, all_day}.
	 * @return string
	 */
	public static function render_cards( $rows ) {
		self::prime( $rows );
		$html = '<ul class="incalendar-cards">';
		foreach ( (array) $rows as $row ) {
			$html .= self::card_item( $row );
		}
		return $html . '</ul>';
	}

	/**
	 * One card of render_cards().
	 *
	 * @param object $row Occurrence row {event_id, start_dt, end_dt, all_day}.
	 * @return string
	 */
	protected static function card_item( $row ) {
		$event_id = (int) $row->event_id;
		$venue    = self::place( (int) get_post_meta( $event_id, '_incalendar_venue_id', true ) );
		$ts       = strtotime( $row->start_dt );

		// The image, else the date as a tile: the title names the event, so this is decoration.
		// Its sizes say how wide a card is drawn, a phone's width or about 300px (a third of
		// the content column), so a browser does not fetch the 768px file WordPress assumes.
		$html  = '<li class="' . esc_attr( 'incalendar-card' . InCalendar_Event_Flags::modifiers( $event_id, 'incalendar-card--' ) ) . '">';
		$html .= '<div class="incalendar-card-media" aria-hidden="true">';
		if ( has_post_thumbnail( $event_id ) ) {
			$html .= get_the_post_thumbnail(
				$event_id,
				'medium_large',
				array(
					'alt'   => '',
					'sizes' => '(max-width: 640px) 100vw, 300px',
				)
			);
		} else {
			$html .= '<span class="incalendar-card-date"><span class="incalendar-date-badge-month">' . esc_html( date_i18n( 'M', $ts ) ) . '</span><span class="incalendar-date-badge-day">' . esc_html( date_i18n( 'j', $ts ) ) . '</span></span>';
		}
		$html .= '</div>';

		$html      .= '<div class="incalendar-card-body">';
		$html      .= '<span class="incalendar-date">' . esc_html( InCalendar_Query::format_range( $row->start_dt, $row->end_dt, (bool) $row->all_day ) ) . '</span>';
		$title_link = '<a class="incalendar-title" href="' . esc_url( get_permalink( $event_id ) ) . '">' . esc_html( get_the_title( $event_id ) ) . '</a>';
		$flags      = InCalendar_Event_Flags::featured_mark_html( $event_id ) . InCalendar_Event_Flags::label_html( $event_id );
		$html      .= '' === $flags ? $title_link : '<span class="incalendar-title-row">' . $flags . $title_link . '</span>';
		if ( $venue ) {
			$html .= '<span class="incalendar-list-meta"><span class="incalendar-venue">' . self::detail_icon( 'where' ) . esc_html( $venue['name'] ) . '</span></span>';
		}
		$html .= '</div>';

		return $html . '</li>';
	}

	/* ---------------------------------------------------------------- Month */

	/**
	 * The month view: a grid of the month's days, with each day's events as chips.
	 * A narrow calendar (frontend.css) shows each day with events as a dot per event
	 * instead, a link to the day's view that frontend.js turns into a button, and lists
	 * the chosen day's events under the grid: today's when today is in the month and
	 * has events, else the month's first day with events. Each day's list waits in a
	 * template, which the script swaps in without a request.
	 *
	 * @param WP_Term|WP_Post|null $term What the calendar is limited to (calendar_limit()); null for every event.
	 * @return string
	 */
	protected static function render_month( $term = null ) {
		$month = isset( $_GET['incalendar_month'] ) ? sanitize_text_field( wp_unslash( $_GET['incalendar_month'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			$month = current_time( 'Y-m' );
		}

		$first      = $month . '-01';
		$first_ts   = strtotime( $first );
		$days_total = (int) gmdate( 't', $first_ts );
		$last       = $month . '-' . str_pad( (string) $days_total, 2, '0', STR_PAD_LEFT );

		// Bucket occurrences by day for O(1) cell rendering; remember whether
		// a given day is the event's first day or a multi-day continuation.
		$by_day = array();
		$rows   = InCalendar_Query::in_range( $first, $last, self::current_search(), self::current_filters( $term ) );
		self::prime( $rows );
		foreach ( $rows as $row ) {
			$start_day = strtotime( substr( $row->start_dt, 0, 10 ) );
			$day_from  = max( $start_day, strtotime( $first ) );
			$day_to    = min( strtotime( substr( $row->end_dt, 0, 10 ) ), strtotime( $last ) );
			for ( $d = $day_from; $d <= $day_to; $d += DAY_IN_SECONDS ) {
				$by_day[ gmdate( 'j', $d ) ][] = array(
					'row'  => $row,
					'cont' => $d > $start_day,
				);
			}
		}

		$prev = gmdate( 'Y-m', strtotime( $first . ' -1 month' ) );
		$next = gmdate( 'Y-m', strtotime( $first . ' +1 month' ) );

		$nav_prev = array( 'incalendar_view' => 'month', 'incalendar_month' => $prev, 'incalendar_day' => false, 'incalendar_page' => false );
		$nav_next = array( 'incalendar_view' => 'month', 'incalendar_month' => $next, 'incalendar_day' => false, 'incalendar_page' => false );

		$center = self::month_picker( $month );
		if ( $month !== current_time( 'Y-m' ) ) {
			$center .= '<a class="incalendar-nav-today" href="' . esc_url( add_query_arg( array( 'incalendar_view' => 'month', 'incalendar_month' => current_time( 'Y-m' ), 'incalendar_day' => false, 'incalendar_page' => false ) ) ) . '">' . esc_html__( 'This month', 'incalendar' ) . '</a>';
		}
		$html = self::nav_row( add_query_arg( $nav_prev ), __( 'Previous month', 'incalendar' ), $center, add_query_arg( $nav_next ), __( 'Next month', 'incalendar' ) );

		$week_starts = (int) get_option( 'start_of_week', 1 );
		global $wp_locale;

		$html .= '<table class="incalendar-month"><thead><tr>';
		for ( $i = 0; $i < 7; $i++ ) {
			$html .= '<th scope="col">' . esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( ( $week_starts + $i ) % 7 ) ) ) . '</th>';
		}
		$html .= '</tr></thead><tbody><tr>';

		$first_dow = (int) gmdate( 'w', $first_ts );
		$lead      = ( $first_dow - $week_starts + 7 ) % 7;
		$cell      = 0;

		for ( $i = 0; $i < $lead; $i++, $cell++ ) {
			$html .= '<td class="incalendar-pad"></td>';
		}

		$today       = current_time( 'Y-m-d' );
		$chosen      = self::month_first_day( $month, $days_total, $by_day, $today );
		$max_visible = 3;
		$lists       = '';
		$chosen_list = '';
		$cards       = array();
		for ( $day = 1; $day <= $days_total; $day++, $cell++ ) {
			if ( $cell && 0 === $cell % 7 ) {
				$html .= '</tr><tr>';
			}
			$date_str  = $month . '-' . str_pad( (string) $day, 2, '0', STR_PAD_LEFT );
			$day_items = isset( $by_day[ (string) $day ] ) ? $by_day[ (string) $day ] : array();
			$classes   = 'incalendar-day' . ( $date_str === $today ? ' incalendar-today' : '' ) . ( $day_items ? ' incalendar-has-events' : '' ) . ( $date_str === $chosen ? ' incalendar-day--chosen' : '' );
			$html     .= '<td class="' . esc_attr( $classes ) . '"><span class="incalendar-daynum">' . (int) $day . '</span>';
			if ( $day_items ) {
				$html  = $html . '<ul class="incalendar-day-events">';
				$seen  = array();
				$shown = 0;
				foreach ( $day_items as $item ) {
					$row = $item['row'];
					if ( isset( $seen[ $row->event_id ] ) ) {
						continue;
					}
					$seen[ $row->event_id ] = $item; // Each event once, for the chips, the dots and the count in the day's name.
					if ( $shown >= $max_visible ) {
						continue; // Keep counting uniques for the "+N more" link.
					}
					$shown++;
					$chip_class = 'incalendar-chip' . ( $item['cont'] ? ' incalendar-chip-cont' : '' ) . InCalendar_Event_Flags::modifiers( (int) $row->event_id, 'incalendar-chip--' );
					$time_label = $row->all_day ? __( 'All day', 'incalendar' ) : date_i18n( get_option( 'time_format', 'g:i a' ), strtotime( $row->start_dt ) );
					// The status label gets a line of its own, above the title: on the title's line it left a narrow cell no room for the title.
					$html      .= '<li><a class="' . esc_attr( $chip_class ) . '" href="' . esc_url( get_permalink( (int) $row->event_id ) ) . '"'
						. self::chip_tip_attrs( $row ) . '>'
						. ( $item['cont'] ? '' : '<span class="incalendar-chip-time">' . esc_html( $time_label ) . '</span>' )
						. InCalendar_Event_Flags::label_html( (int) $row->event_id )
						. '<span class="incalendar-chip-title">' . InCalendar_Event_Flags::featured_mark_html( (int) $row->event_id ) . esc_html( get_the_title( (int) $row->event_id ) ) . '</span></a></li>';
				}
				$hidden = count( $seen ) - $shown;
				if ( $hidden > 0 ) {
					$day_url = add_query_arg( array( 'incalendar_view' => 'day', 'incalendar_day' => $date_str ) );
					/* translators: %d: number of additional events */
					$html .= '<li><a class="incalendar-more" href="' . esc_url( $day_url ) . '">' . esc_html( sprintf( __( '+%d more', 'incalendar' ), $hidden ) ) . '</a></li>';
				}
				$html .= '</ul>';
				$html .= self::day_pick( $date_str, $seen, $date_str === $chosen );

				// The day's list, every occurrence of the day as the day view lists them: its template
				// holds a slot per card, and each card is printed once for the month, in a template of
				// its own, whatever the days it spans (chooseDay() fills the slots). The day listed
				// first gets its list whole, for a visitor without the script.
				foreach ( $day_items as $item ) {
					$key = self::card_key( $item['row'] );
					if ( ! isset( $cards[ $key ] ) ) {
						$cards[ $key ] = true;
						$lists        .= '<template data-incalendar-card="' . esc_attr( $key ) . '">' . self::list_item( $item['row'] ) . '</template>';
					}
				}
				$list   = self::day_slots( $date_str, $day_items );
				$lists .= '<template data-incalendar-day-list="' . esc_attr( $date_str ) . '">' . $list . '</template>';
				if ( $date_str === $chosen ) {
					$chosen_list = self::day_list( $date_str, $day_items );
				}
			}
			$html .= '</td>';
		}

		while ( $cell % 7 ) {
			$html .= '<td class="incalendar-pad"></td>';
			$cell++;
		}

		$html .= '</tr></tbody></table>';

		// The chosen day's events, which a narrow calendar shows under the grid: a polite live
		// region, so the list the script swaps in is read out. Nothing for a month without events.
		if ( '' !== $chosen ) {
			$html .= '<div class="incalendar-month-agenda" data-incalendar-agenda aria-live="polite">' . $chosen_list . '</div>' . $lists;
		}

		return $html;
	}

	/**
	 * The day a narrow month lists first: today, when it is in the month and has an
	 * event, else the month's first day with one.
	 *
	 * @param string $month      The month, 'Y-m'.
	 * @param int    $days_total Its number of days.
	 * @param array  $by_day     Its events by day of the month, as render_month() buckets them.
	 * @param string $today      Today, 'Y-m-d'.
	 * @return string The day, 'Y-m-d'; '' for a month without events.
	 */
	protected static function month_first_day( $month, $days_total, array $by_day, $today ) {
		if ( 0 === strpos( $today, $month . '-' ) && ! empty( $by_day[ (string) (int) substr( $today, 8, 2 ) ] ) ) {
			return $today;
		}
		for ( $day = 1; $day <= $days_total; $day++ ) {
			if ( ! empty( $by_day[ (string) $day ] ) ) {
				return $month . '-' . str_pad( (string) $day, 2, '0', STR_PAD_LEFT );
			}
		}

		return '';
	}

	/**
	 * A day with events as a narrow month shows it: its number and a dot per event,
	 * three at most, then how many more, in a link to the day's view named for the
	 * day and its count, for example "Thursday, November 5, 2 events". The day listed
	 * under the grid is marked (aria-current). frontend.js makes it a button that
	 * lists the day there instead; without the script it opens the day's view.
	 *
	 * @param string $date   The day, 'Y-m-d'.
	 * @param array  $items  Its events, once each: render_month()'s items, with 'row'.
	 * @param bool   $chosen Whether the grid lists it now.
	 * @return string
	 */
	protected static function day_pick( $date, array $items, $chosen ) {
		$count = count( $items );
		$shown = 0;
		$dots  = '';
		foreach ( $items as $item ) {
			if ( $shown >= 3 ) {
				break;
			}
			$dots .= '<span class="' . esc_attr( 'incalendar-dot' . InCalendar_Event_Flags::modifiers( (int) $item['row']->event_id, 'incalendar-dot--' ) ) . '"></span>';
			$shown++;
		}
		if ( $count > $shown ) {
			/* translators: %s: how many more events a day has than its dots show, for example 2. */
			$dots .= '<span class="incalendar-dot-more">' . esc_html( sprintf( _x( '+%s', 'more events than a day\'s dots show', 'incalendar' ), number_format_i18n( $count - $shown ) ) ) . '</span>';
		}

		/* translators: %s: how many events, for example 2. */
		$events = sprintf( _n( '%s event', '%s events', $count, 'incalendar' ), number_format_i18n( $count ) );
		/* translators: 1: a day, as "Thursday, November 5", 2: how many events it has, as "2 events". */
		$label = sprintf( _x( '%1$s, %2$s', 'a day of the month and how many events it has', 'incalendar' ), self::day_name( $date ), $events );
		$url   = add_query_arg(
			array(
				'incalendar_view'  => 'day',
				'incalendar_day'   => $date,
				'incalendar_month' => false,
				'incalendar_page'  => false,
			)
		);

		return '<a class="incalendar-day-pick" href="' . esc_url( $url ) . '" data-incalendar-day="' . esc_attr( $date ) . '" aria-label="' . esc_attr( $label ) . '"' . ( $chosen ? ' aria-current="true"' : '' ) . '>'
			. '<span class="incalendar-day-pick__num" aria-hidden="true">' . (int) substr( $date, 8, 2 ) . '</span>'
			. '<span class="incalendar-day-dots" aria-hidden="true">' . $dots . '</span></a>';
	}

	/**
	 * A day's events as a narrow month lists them under the grid: the day as a
	 * heading, then its events as the day view shows them, every occurrence of the
	 * day, an event's second session and a continuation included. The rows were
	 * loaded with the month (prime()), so nothing is read again.
	 *
	 * @param string $date  The day, 'Y-m-d'.
	 * @param array  $items Its occurrences: render_month()'s items, with 'row'.
	 * @return string
	 */
	protected static function day_list( $date, array $items ) {
		$html = '<h2 class="incalendar-month-agenda__title">' . esc_html( self::day_name( $date ) ) . '</h2><ul class="incalendar-list">';
		foreach ( self::day_cards( $items ) as $key => $row ) {
			$html .= self::list_item( $row );
		}

		return $html . '</ul>';
	}

	/**
	 * A day's list as its template holds it: the heading, then a slot per card, each
	 * naming the card's template (data-incalendar-card), which the script fills in. The weight
	 * of the month is one card per occurrence, whatever the days it spans, and a slot
	 * per occurrence and day.
	 *
	 * @param string $date  The day, 'Y-m-d'.
	 * @param array  $items Its occurrences: render_month()'s items, with 'row'.
	 * @return string
	 */
	protected static function day_slots( $date, array $items ) {
		$html = '<h2 class="incalendar-month-agenda__title">' . esc_html( self::day_name( $date ) ) . '</h2><ul class="incalendar-list">';
		foreach ( self::day_cards( $items ) as $key => $row ) {
			$html .= '<li data-incalendar-card="' . esc_attr( $key ) . '"></li>';
		}

		return $html . '</ul>';
	}

	/**
	 * The cards a day lists, by key (card_key()), in the rows' order: the occurrences
	 * of the day, as the day view lists them, one card each.
	 *
	 * @param array $items render_month()'s items of the day, with 'row'.
	 * @return object[] The rows, by key.
	 */
	protected static function day_cards( array $items ) {
		$rows = array();
		foreach ( $items as $item ) {
			$key = self::card_key( $item['row'] );
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = $item['row'];
			}
		}

		return $rows;
	}

	/**
	 * What names an occurrence's card in the month's templates: the event and the
	 * start, as the occurrences are told apart, for example 7-20261112183000.
	 *
	 * @param object $row An occurrence row {event_id, start_dt, …}.
	 * @return string
	 */
	protected static function card_key( $row ) {
		return (int) $row->event_id . '-' . preg_replace( '/\D/', '', (string) $row->start_dt );
	}

	/**
	 * A day's name in a narrow month, for example "Thursday, November 5": its
	 * button's name and its list's heading.
	 *
	 * @param string $date The day, 'Y-m-d'.
	 * @return string
	 */
	protected static function day_name( $date ) {
		return date_i18n( _x( 'l, F j', 'a day of the month view, as a narrow calendar names it', 'incalendar' ), strtotime( $date ) );
	}

	/**
	 * The row above the month and the day: the arrows at its two ends, and between
	 * them what the view shows, the month's menu or the day's date, with the link
	 * back to this month or today. That link drops to a line of its own when the
	 * row is too narrow for it, under the menu, and the arrows keep to the ends of
	 * the first line (frontend.css). Each arrow is an icon, centered in its button,
	 * and named by its label.
	 *
	 * @param string $prev_url   The previous month or day.
	 * @param string $prev_label Its arrow's name, for example "Previous month".
	 * @param string $center     The menu or the date, and the link back, as HTML.
	 * @param string $next_url   The next month or day.
	 * @param string $next_label Its arrow's name.
	 * @return string
	 */
	protected static function nav_row( $prev_url, $prev_label, $center, $next_url, $next_label ) {
		return '<div class="incalendar-month-nav">'
			. '<a class="incalendar-nav-arrow incalendar-nav-arrow--prev" href="' . esc_url( $prev_url ) . '" aria-label="' . esc_attr( $prev_label ) . '">' . self::icon( 'arrow-left' ) . '</a>'
			. '<div class="incalendar-month-nav__center">' . $center . '</div>'
			. '<a class="incalendar-nav-arrow incalendar-nav-arrow--next" href="' . esc_url( $next_url ) . '" aria-label="' . esc_attr( $next_label ) . '">' . self::icon( 'arrow-right' ) . '</a>'
			. '</div>';
	}

	/**
	 * A GET form with a month <select>, in the span that draws its chevron: JS
	 * submits on change, and a small "Go" button (hidden when JS runs) keeps it
	 * working without JS.
	 * Existing query args are preserved as hidden fields since a GET form
	 * replaces the entire query string on submit.
	 */
	protected static function month_picker( $selected_month ) {
		$html = '<form class="incalendar-month-picker" method="get" action="">';

		$html .= self::hidden_state_fields( array( 'incalendar_month', 'incalendar_view', 'incalendar_day', 'incalendar_page' ) );
		$html .= '<input type="hidden" name="incalendar_view" value="month">';

		$html .= '<label class="incalendar-sr" for="incalendar-month-select">' . esc_html__( 'Jump to month', 'incalendar' ) . '</label>';
		$html .= '<span class="incalendar-select-wrap"><select class="incalendar-select" id="incalendar-month-select" name="incalendar_month">';

		// 12 months back, 18 forward, anchored to the real current month —
		// plus the selected month itself if it falls outside that window.
		$now_month = current_time( 'Y-m' );
		$options   = array();
		for ( $i = -12; $i <= 18; $i++ ) {
			$options[] = gmdate( 'Y-m', strtotime( $now_month . '-01 ' . $i . ' month' ) );
		}
		if ( ! in_array( $selected_month, $options, true ) ) {
			$options[] = $selected_month;
			sort( $options );
		}
		foreach ( $options as $option ) {
			$html .= '<option value="' . esc_attr( $option ) . '" ' . selected( $selected_month, $option, false ) . '>'
				. esc_html( date_i18n( 'F Y', strtotime( $option . '-01' ) ) ) . '</option>';
		}
		$html .= '</select></span>';
		$html .= '<button type="submit" class="incalendar-month-go">' . esc_html__( 'Go', 'incalendar' ) . '</button>';

		return $html . '</form>';
	}

	/* ------------------------------------------------------------------ Day */

	/**
	 * The day view: one day's events, with the days before and after.
	 *
	 * @param WP_Term|WP_Post|null $term What the calendar is limited to (calendar_limit()); null for every event.
	 * @return string
	 */
	protected static function render_day( $term = null ) {
		$day = isset( $_GET['incalendar_day'] ) ? sanitize_text_field( wp_unslash( $_GET['incalendar_day'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// A day of the calendar, else today: never one PHP would roll over, as 2026-02-30 into March.
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || gmdate( 'Y-m-d', strtotime( $day ) ) !== $day ) {
			$day = current_time( 'Y-m-d' );
		}

		$prev = gmdate( 'Y-m-d', strtotime( $day . ' -1 day' ) );
		$next = gmdate( 'Y-m-d', strtotime( $day . ' +1 day' ) );

		$nav_prev = array( 'incalendar_view' => 'day', 'incalendar_day' => $prev, 'incalendar_month' => false, 'incalendar_page' => false );
		$nav_next = array( 'incalendar_view' => 'day', 'incalendar_day' => $next, 'incalendar_month' => false, 'incalendar_page' => false );

		$center = '<strong>' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $day ) ) ) . '</strong>';
		if ( $day !== current_time( 'Y-m-d' ) ) {
			$center .= '<a class="incalendar-nav-today" href="' . esc_url( add_query_arg( array( 'incalendar_view' => 'day', 'incalendar_day' => current_time( 'Y-m-d' ), 'incalendar_month' => false, 'incalendar_page' => false ) ) ) . '">' . esc_html__( 'Today', 'incalendar' ) . '</a>';
		}
		$html = self::nav_row( add_query_arg( $nav_prev ), __( 'Previous day', 'incalendar' ), $center, add_query_arg( $nav_next ), __( 'Next day', 'incalendar' ) );

		$search  = self::current_search();
		$filters = self::current_filters( $term );
		$rows    = InCalendar_Query::in_range( $day, $day, $search, $filters );
		if ( ! $rows ) {
			return $html . self::empty_day( $day, $search, $filters );
		}

		self::prime( $rows );
		$html .= '<ul class="incalendar-list">';
		foreach ( $rows as $row ) {
			$html .= self::list_item( $row );
		}
		return $html . '</ul>';
	}

	/**
	 * What a day without events says: that it has none, and a link to the next day
	 * that has an event the calendar shows, read with the day's search and filters,
	 * what the calendar is limited to included. With no later event it says so, and
	 * links to the last earlier day with one, if any, so a visitor past the last
	 * event is not left stranded.
	 *
	 * @param string $day     The day shown, 'Y-m-d'.
	 * @param string $search  The search, as the day was read with it.
	 * @param array  $filters The filters, as the day was read with them.
	 * @return string
	 */
	protected static function empty_day( $day, $search, array $filters ) {
		$next = InCalendar_Query::nearest_day( $day, 'next', $search, $filters );
		if ( '' !== $next ) {
			return '<div class="incalendar-empty incalendar-day-empty"><p class="incalendar-empty__text">' . esc_html__( 'No events on this day.', 'incalendar' ) . '</p>'
				. self::day_jump( $day, $next, 'next' ) . '</div>';
		}

		$previous = InCalendar_Query::nearest_day( $day, 'previous', $search, $filters );

		return '<div class="incalendar-empty incalendar-day-empty"><p class="incalendar-empty__text">' . esc_html__( 'No events on this day or after it.', 'incalendar' ) . '</p>'
			. ( '' !== $previous ? self::day_jump( $day, $previous, 'previous' ) : '' ) . '</div>';
	}

	/**
	 * A link from an empty day to the day view of the nearest day with an event, for
	 * example "Next event: Thu, Nov 5" and an arrow, the year added when it is another
	 * year's. The arrow is an icon, drawn and not read, and stays beside the date,
	 * which never breaks: the space between them is a no-break space, and the two
	 * keep to one line (frontend.css), as a line may break before an icon even after
	 * a no-break space. The rest of the address (the search, the filters) is kept, so
	 * frontend.js loads it in place.
	 *
	 * @param string $from      The day shown, 'Y-m-d'.
	 * @param string $to        The day to go to, 'Y-m-d'.
	 * @param string $direction 'previous' or 'next'.
	 * @return string
	 */
	protected static function day_jump( $from, $to, $direction ) {
		$format = substr( $to, 0, 4 ) === substr( $from, 0, 4 ) ? _x( 'D, M j', 'the date of the next or previous event, the same year', 'incalendar' ) : _x( 'D, M j, Y', 'the date of the next or previous event, another year', 'incalendar' );
		$date   = '<time datetime="' . esc_attr( $to ) . '">' . esc_html( date_i18n( $format, strtotime( $to ) ) ) . '</time>';
		$url    = add_query_arg(
			array(
				'incalendar_view'  => 'day',
				'incalendar_day'   => $to,
				'incalendar_month' => false,
				'incalendar_page'  => false,
			)
		);

		if ( 'previous' === $direction ) {
			/* translators: %s: the date of the previous event, for example "Mon, Oct 12". */
			$label = sprintf( esc_html__( 'Previous event: %s', 'incalendar' ), $date );

			return '<a class="incalendar-day-jump incalendar-day-jump--previous" href="' . esc_url( $url ) . '"><span class="incalendar-day-jump__arrow">' . self::icon( 'arrow-left' ) . '&nbsp;</span>' . $label . '</a>';
		}

		/* translators: %s: the date of the next event, for example "Thu, Nov 5". */
		$label = sprintf( esc_html__( 'Next event: %s', 'incalendar' ), $date );

		return '<a class="incalendar-day-jump incalendar-day-jump--next" href="' . esc_url( $url ) . '">' . $label . '<span class="incalendar-day-jump__arrow">&nbsp;' . self::icon( 'arrow-right' ) . '</span></a>';
	}

	/* --------------------------------------------------------------- Single */

	/**
	 * The content of an event's own page: the details box before the text when the
	 * content does not place the event's blocks, the registration form of content
	 * without blocks where the filter incalendar_layout_order puts it (InCalendar_Layout places it in
	 * content with blocks), and the notice of a canceled or postponed event when nothing
	 * printed it. Filter the_content.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function single_event_details( $content ) {
		if ( ! is_singular( InCalendar_Post_Types::EVENT ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		// A password-protected event shows its password form, which is its content here, and nothing else.
		if ( post_password_required( get_the_ID() ) ) {
			return $content;
		}
		// Content with blocks got the form's block from InCalendar_Layout::place_form() already. Content
		// without blocks gets the form here, where the filter incalendar_layout_order puts it: after its
		// text when the description comes first, else before it, right after the box prepended
		// below. The post is read, not $content: do_blocks() has rendered the blocks by now.
		if ( ! has_blocks( get_the_ID() ) && InCalendar_Layout::adds_form() ) {
			$form    = InCalendar_Registration::form( get_the_ID() );
			$content = InCalendar_Layout::description_first() ? $content . $form : $form . $content;
		}

		// When the content places the details itself, with the details block or
		// any of its parts, the content decides — auto-prepending would render
		// the box twice. With a custom event template, the theme places them.
		if ( ! InCalendar_Blocks::has_layout() && ! InCalendar_Blocks::custom_single() ) {
			$content = self::render_event_details( get_the_ID() ) . $content;
		}

		// The link back to the calendar, the related events and the previous and next
		// events are blocks of the event, placed by the filter incalendar_layout_order or by hand.
		// Only the notice of a canceled or postponed event is added here, when no block
		// or details box printed it (InCalendar_Event_Flags::notice()).
		$content = InCalendar_Event_Flags::notice( get_the_ID() ) . $content;

		return $content;
	}

	/**
	 * Render the details box for one event through the theme-overridable
	 * template. Used by the classic-content auto-prepend above and by the
	 * incalendar/event-details block.
	 *
	 * @param int $event_id Event post ID.
	 * @return string
	 */
	public static function render_event_details( $event_id ) {
		$occ   = InCalendar_Query::next_occurrence( $event_id );
		$badge = array();
		if ( $occ ) {
			$ts    = strtotime( $occ->start_dt );
			$badge = array(
				'month' => date_i18n( 'M', $ts ),
				'day'   => date_i18n( 'j', $ts ),
			);
		}

		$venue_id = (int) get_post_meta( $event_id, '_incalendar_venue_id', true );
		$ical_on  = (bool) incalendar_get_setting( 'enable_ical' ) && ! InCalendar_Blocks::is_off( 'add-to-calendar' );

		// The box shows the same parts the filter incalendar_layout_off leaves on.
		$html = InCalendar_Templates::render(
			'event-details',
			array(
				'event_id'      => $event_id,
				'rows'          => InCalendar_Blocks::filter_rows( self::event_detail_rows( $event_id ) ),
				'badge'         => $badge,
				'ical_url'      => $ical_on ? InCalendar_Ical::feed_url( $event_id ) : '',
				'calendar_menu' => $ical_on ? InCalendar_Ical::dropdown( InCalendar_Ical::single_links( $event_id ), __( 'Add to calendar', 'incalendar' ) ) : '',
				'map'           => ( $venue_id && ! InCalendar_Blocks::is_off( 'event-map' ) ) ? self::map_html( $venue_id ) : '',
			)
		);

		/**
		 * Filter the details box HTML so themes can restyle or replace it.
		 *
		 * @param string $html     Rendered details box.
		 * @param int    $event_id Event post ID.
		 */
		$html = apply_filters( 'incalendar_single_details_html', $html, $event_id );

		// With the theme's own event template, the details block ends with the form, as before;
		// otherwise InCalendar_Layout and single_event_details() put it where the filter incalendar_layout_order says.
		if ( InCalendar_Blocks::custom_single() ) {
			$html .= InCalendar_Registration::form( $event_id );
		}

		// The notice of a canceled or postponed event goes before the box, unless the box printed it.
		return InCalendar_Event_Flags::notice( $event_id ) . $html;
	}

	/**
	 * Build the label => value-HTML rows for an event's details box.
	 * Values are escaped here; templates print them as-is.
	 *
	 * @param int $event_id Event post ID.
	 * @return array
	 */
	public static function event_detail_rows( $event_id ) {
		$occ      = InCalendar_Query::next_occurrence( $event_id );
		$venue_id = (int) get_post_meta( $event_id, '_incalendar_venue_id', true );
		$org_id   = (int) get_post_meta( $event_id, '_incalendar_organizer_id', true );
		$venue    = self::place( $venue_id );
		$org      = self::place( $org_id );
		$cost     = get_post_meta( $event_id, '_incalendar_cost', true );
		$url      = get_post_meta( $event_id, '_incalendar_url', true );

		// Keyed rows of label + value-HTML, skipping anything empty. The key
		// is stable across locales, so templates can attach icons and
		// per-row styling to it.
		$rows = array();
		if ( $occ ) {
			$rows['when'] = array(
				'label' => __( 'When', 'incalendar' ),
				'value' => esc_html( InCalendar_Registration_Meta::when( $event_id, $occ->start_dt, $occ->end_dt, (bool) $occ->all_day ) ),
			);
		}
		if ( $venue && ! $venue['open'] ) {
			// A venue the visitor may not see: its name, without its page, its address or a map.
			$rows['where'] = array(
				'label' => __( 'Where', 'incalendar' ),
				'value' => esc_html( $venue['name'] ),
			);
		} elseif ( $venue ) {
			$parts = array_filter(
				array(
					$venue['name'],
					get_post_meta( $venue_id, '_incalendar_venue_address', true ),
					get_post_meta( $venue_id, '_incalendar_venue_city', true ),
					get_post_meta( $venue_id, '_incalendar_venue_state', true ),
					get_post_meta( $venue_id, '_incalendar_venue_country', true ),
				)
			);
			$where   = '<a href="' . esc_url( get_permalink( $venue_id ) ) . '">' . esc_html( $venue['name'] ) . '</a>';
			$address = trim( implode( ', ', array_slice( $parts, 1 ) ) );
			if ( $address ) {
				// The map looks the venue up by its name and address: a name alone could be anywhere in the world.
				$maps_url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( implode( ', ', $parts ) );
				$where   .= '<span class="incalendar-detail-sub">' . esc_html( $address ) . '</span>';
				$where   .= '<a class="incalendar-detail-map" href="' . esc_url( $maps_url ) . '" rel="noopener noreferrer" target="_blank">' . esc_html__( 'Map', 'incalendar' ) . ' ' . self::icon( 'external' ) . '</a>';
			}
			$rows['where'] = array(
				'label' => __( 'Where', 'incalendar' ),
				'value' => $where,
			);
		}
		// An online event takes place "Online", under its venue when it is mixed; the join link and
		// instructions follow only when the event shows them to everyone, the instructions on a
		// line of their own under "Online".
		if ( InCalendar_Registration_Meta::is_online( $event_id ) ) {
			$online       = esc_html__( 'Online', 'incalendar' );
			$instructions = '';
			if ( InCalendar_Registration_Meta::join_is_public( $event_id ) ) {
				$online .= ' <a class="incalendar-detail-join" href="' . esc_url( InCalendar_Registration_Meta::join_url( $event_id ) ) . '" rel="noopener noreferrer" target="_blank">' . esc_html__( 'Join the event', 'incalendar' ) . ' ' . self::icon( 'external' ) . '<span class="incalendar-sr"> ' . esc_html__( '(opens in a new tab)', 'incalendar' ) . '</span></a>';
				$notes   = InCalendar_Registration_Meta::join_notes( $event_id );
				if ( '' !== $notes ) {
					$instructions = '<span class="incalendar-detail-sub">' . nl2br( esc_html( $notes ) ) . '</span>';
				}
			}
			$rows['where'] = array(
				'label' => __( 'Where', 'incalendar' ),
				'value' => ( 'mixed' === InCalendar_Registration_Meta::attendance( $event_id ) && isset( $rows['where'] ) ) ? $rows['where']['value'] . '<span class="incalendar-detail-sub">' . $online . '</span>' . $instructions : $online . $instructions,
			);
		}
		if ( $org ) {
			// An organizer the visitor may not see: its name, without a link to its page.
			$rows['organizer'] = array(
				'label' => __( 'Organizer', 'incalendar' ),
				'value' => $org['open'] ? '<a href="' . esc_url( get_permalink( $org_id ) ) . '">' . esc_html( $org['name'] ) . '</a>' : esc_html( $org['name'] ),
			);
		}
		if ( $cost ) {
			$rows['cost'] = array(
				'label' => __( 'Cost', 'incalendar' ),
				'value' => esc_html( $cost ),
			);
		}
		if ( $url ) {
			$rows['website'] = array(
				'label' => __( 'Website', 'incalendar' ),
				'value' => '<a href="' . esc_url( $url ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( wp_parse_url( $url, PHP_URL_HOST ) ? wp_parse_url( $url, PHP_URL_HOST ) : $url ) . ' ' . self::icon( 'external' ) . '</a>',
			);
		}

		// Linked term lists of every event taxonomy, those an add-on registers included; get_the_term_list() escapes names and URLs.
		foreach ( InCalendar_Post_Types::event_taxonomies() as $taxonomy => $info ) {
			$terms = get_the_term_list( $event_id, $taxonomy, '', ' ' );
			if ( $terms && ! is_wp_error( $terms ) ) {
				$rows[ self::taxonomy_row_key( $taxonomy ) ] = array(
					'label' => $info['plural'],
					'value' => $terms,
				);
			}
		}

		/**
		 * Filter the details rows before rendering (add, remove, reorder).
		 *
		 * @param array $rows     key => ['label' => …, 'value' => escaped HTML].
		 *                        Plain label => value string pairs are also
		 *                        accepted and normalized in the template.
		 * @param int   $event_id Event post ID.
		 */
		return apply_filters( 'incalendar_event_detail_rows', $rows, $event_id );
	}

	/**
	 * Hover-card data attributes for a month-view chip. frontend.js reads
	 * these to build the popup — no extra requests, and everything is
	 * inserted with textContent so the attributes stay inert.
	 *
	 * @param object $row Occurrence row.
	 * @return string Escaped attribute string (leading space included).
	 */
	protected static function chip_tip_attrs( $row ) {
		$event_id  = (int) $row->event_id;
		$protected = post_password_required( $event_id );

		// The excerpt in plain words (plain_excerpt() runs no content filter, which would
		// recurse into the event-details block for every chip). A password-protected
		// event's text is what the password guards: none.
		$excerpt = $protected ? '' : self::plain_excerpt( $event_id, 24 );

		$attrs = ' data-tip-title="' . esc_attr( get_the_title( $event_id ) ) . '"'
			. ' data-tip-date="' . esc_attr( InCalendar_Query::format_range( $row->start_dt, $row->end_dt, (bool) $row->all_day ) ) . '"';

		// The status, which the hover card shows before the title.
		$status = InCalendar_Event_Flags::status( $event_id );
		if ( 'scheduled' !== $status ) {
			$labels = InCalendar_Event_Flags::statuses();
			$attrs .= ' data-tip-status="' . esc_attr( $labels[ $status ] ) . '" data-tip-status-key="' . esc_attr( $status ) . '"';
		}
		if ( $excerpt ) {
			$attrs .= ' data-tip-desc="' . esc_attr( $excerpt ) . '"';
		}
		$thumb = get_the_post_thumbnail_url( $event_id, 'medium' );
		if ( $thumb ) {
			$attrs .= ' data-tip-img="' . esc_url( $thumb ) . '"';
		}
		return $attrs;
	}

	/**
	 * An event's text in plain words, without running the content filters: its excerpt,
	 * or else its content without blocks and shortcodes, trimmed. Rendering the content
	 * here would recurse into the event's own blocks.
	 *
	 * @param int         $event_id The event.
	 * @param int         $words    Words kept.
	 * @param string|null $more     What ends a trimmed text; null for WordPress's ellipsis entity.
	 * @return string
	 */
	public static function plain_excerpt( $event_id, $words, $more = null ) {
		$excerpt = (string) get_post_field( 'post_excerpt', $event_id );
		if ( ! $excerpt ) {
			$content = (string) get_post_field( 'post_content', $event_id );
			$content = function_exists( 'excerpt_remove_blocks' ) ? excerpt_remove_blocks( $content ) : $content;
			$excerpt = wp_strip_all_tags( strip_shortcodes( $content ) );
		}

		return wp_trim_words( $excerpt, $words, $more );
	}

	/**
	 * Inline SVG icon for a detail-row key ('' for unknown keys). Icons are
	 * decorative (aria-hidden) and inherit their color from the label.
	 *
	 * @param string $key Row key (when, where, organizer, …).
	 * @return string
	 */
	public static function detail_icon( $key ) {
		$paths = array(
			'when'      => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
			'where'     => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
			'address'   => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
			'organizer' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
			'cost'      => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
			'website'   => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
			'categories'=> '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
			'tags'      => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.83z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
			'phone'     => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/>',
			'email'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 6l-10 7L2 6"/>',
			'status'    => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
			'featured'  => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
		);
		if ( ! isset( $paths[ $key ] ) && 0 === strpos( (string) $key, 'tax-' ) ) {
			$key = 'categories'; // The taxonomies an add-on registers draw the categories' folder.
		}
		if ( ! isset( $paths[ $key ] ) ) {
			return '';
		}
		return '<svg class="incalendar-detail-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $paths[ $key ] . '</svg>';
	}

	/**
	 * Inline SVG icon for an arrow of the calendar's navigation and links ('' for
	 * unknown names). A character as an arrow sits where the theme's font puts it;
	 * the icon is the text's size (1em) and color (currentColor), and frontend.css
	 * centers it whatever the font, and mirrors the arrows in right-to-left
	 * languages. Decorative: hidden from screen readers and from the tab order,
	 * as the link's words or its label name it.
	 *
	 * @param string $name 'arrow-left', 'arrow-right' or 'external' (a link that opens another site).
	 * @return string
	 */
	public static function icon( $name ) {
		$shapes = array(
			'arrow-left'  => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
			'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
			'external'    => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
		);
		if ( ! is_string( $name ) || ! isset( $shapes[ $name ] ) ) {
			return '';
		}
		return '<svg class="incalendar-icon incalendar-icon--' . esc_attr( $name ) . '" aria-hidden="true" focusable="false" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $shapes[ $name ] . '</svg>';
	}
}
