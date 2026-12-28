<?php
/**
 * The settings page under Events, and the admin components every inCalendar page is built from.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings page (Events → Settings): the option incalendar_settings through the Settings API, and the
 * branded, tabbed page it is shown on.
 *
 * The components (header, tabs, cards, pills, tiles, alerts, buttons) are inCalendar's admin
 * design system, and the tabs group the settings by purpose: Customization holds what changes
 * how the calendar looks, and Support where to ask for help, with the support log
 * (InCalendar_Support, InCalendar_Logger). The Migrate page is built
 * from the same parts through the public helpers of this class.
 *
 * The page works without JavaScript: every tab is a plain section under its heading, and
 * every form submits. The script turns the sections into tabs and adds the busy state, the
 * unsaved-changes note and the Copy buttons. Forms are never nested: the settings form wraps
 * only the panels that hold settings; the other panels hold forms of their own.
 */
class InCalendar_Settings {

	const OPTION = 'incalendar_settings';
	const GROUP  = 'incalendar_settings_group';
	const PAGE   = 'incalendar-settings';

	/**
	 * Hook suffix of the settings page, as add_submenu_page() returned it.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( INCALENDAR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Suggests text for the site's privacy policy (Settings → Privacy →
	 * Policy Guide): that the site takes registrations; what a visitor's
	 * browser contacts on an event page, the map's service being
	 * OpenStreetMap's tile servers unless another engine draws the maps and
	 * says so (incalendar_privacy_map_paragraph), and what the site sends to
	 * OpenStreetMap to place a venue on the map, as the readme's
	 * External services tells site owners; where the contact details of venues
	 * and organizers are published, search engines included; what a
	 * registration stores, for how long, and who is emailed; and what Akismet
	 * receives when it checks a registration for spam. The filter
	 * incalendar_privacy_policy_paragraphs may add paragraphs of its own, as the
	 * add-on that sells tickets does for what a payment processor receives.
	 * With "Show maps" off (InCalendar_Geo::on()), the text names neither the tile
	 * servers nor Nominatim, and keeps the sentence about the links alone.
	 */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$paragraphs = array( __( 'This site lists its events, venues and organizers with inCalendar, and can take registrations for its events. What it stores, and what it sends to whom, is set out here.', 'incalendar' ) );
		$map = __( 'A page with a venue\'s map loads the map tiles from OpenStreetMap (tile.openstreetmap.org), which receives your IP address and browser details under its own privacy policy. The "Add to calendar" and map links take you to Google Calendar, Outlook, Yahoo Calendar or Google Maps only when you click them.', 'incalendar' );
		if ( ! InCalendar_Geo::on() ) {
			// Maps off: nothing goes to OpenStreetMap, so neither the tile servers nor Nominatim are named, and
			// the map's paragraph is not offered to another engine. The links stay: the second half of $map.
			$links = __( 'The "Add to calendar" and map links take you to Google Calendar, Outlook, Yahoo Calendar or Google Maps only when you click them.', 'incalendar' );
			self::add_privacy_text( array_merge( $paragraphs, array( $links ), self::privacy_paragraphs_after_maps() ) );
			return;
		}
		/**
		 * Filters the paragraph of the privacy text about the map's service, the second: another engine
		 * that draws the maps says what it receives. An answer that is not a non-empty string is the default.
		 * Not applied while maps are off (Events → Settings → Maps).
		 *
		 * @param string $paragraph Plain text: OpenStreetMap's tile servers, and the links; escaped where it is printed.
		 */
		$answer       = apply_filters( 'incalendar_privacy_map_paragraph', $map );
		$paragraphs[] = is_string( $answer ) && '' !== $answer ? $answer : $map;
		$paragraphs[] = __( 'To place a venue on the map, this site looks the venue\'s address up on OpenStreetMap\'s Nominatim service, in the background, until it is found or matches nothing: the address of the venue is sent, and nothing about you.', 'incalendar' );

		self::add_privacy_text( array_merge( $paragraphs, self::privacy_paragraphs_after_maps() ) );
	}

	/**
	 * The paragraphs of the privacy text after the maps', whether maps are on or off.
	 *
	 * @return string[]
	 */
	private static function privacy_paragraphs_after_maps() {
		$paragraphs   = array();
		$paragraphs[] = __( 'The contact details entered for an event\'s organizer (name, phone, email and website) and a venue\'s address, phone and website are published with the event: on its page, in the structured data that describes the event to search engines, and through the site\'s REST API. They are kept until someone removes them. Ask the site\'s owner to change or remove details about you.', 'incalendar' );
		$paragraphs[] = __( 'When you register for an event, this site stores the name and email you give, the name and email given for each seat, the date you register for, and your IP address and browser details. The IP address and browser details are removed after 30 days; the rest is kept until the site\'s owner removes or anonymizes it. A confirmation and any cancellation are emailed to you and to each seat given an email, and a notice with the names and seats goes to the event\'s organizer and the site\'s team. You can cancel through the link in your confirmation, and ask the site\'s owner for a copy of these details or for their erasure.', 'incalendar' );
		$paragraphs[] = __( 'To stop spam, a registration may be checked by Akismet, a service of Automattic, when this site uses it: the names and emails given, your IP address, browser details, the page you came from and the event\'s address are sent to Akismet, under Automattic\'s privacy policy (https://automattic.com/privacy/).', 'incalendar' );

		return $paragraphs;
	}

	/**
	 * Suggests the privacy text: the paragraphs, filtered (incalendar_privacy_policy_paragraphs), each
	 * escaped as it is printed.
	 *
	 * @param string[] $paragraphs Plain text, one paragraph each.
	 */
	private static function add_privacy_text( array $paragraphs ) {
		/**
		 * Filters the paragraphs of the text suggested for the site's privacy policy.
		 *
		 * @param string[] $paragraphs Plain text, one paragraph each; each is escaped where it is printed.
		 */
		$paragraphs = self::strings( apply_filters( 'incalendar_privacy_policy_paragraphs', $paragraphs ), $paragraphs );
		$text       = '';
		foreach ( $paragraphs as $paragraph ) {
			$text .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		wp_add_privacy_policy_content( 'inCalendar', wp_kses_post( $text ) );
	}

	/**
	 * URL of the settings page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'edit.php?post_type=' . InCalendar_Post_Types::EVENT . '&page=' . self::PAGE );
	}

	/**
	 * Adds the page under Events. The hook suffix is kept rather than written out: under a
	 * post type it reads {post_type}_page_{slug}.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . InCalendar_Post_Types::EVENT,
			__( 'inCalendar Settings', 'incalendar' ),
			__( 'Settings', 'incalendar' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * Adds a "Settings" link first in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$links = (array) $links;
		array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::page_url() ), esc_html__( 'Settings', 'incalendar' ) ) );

		return $links;
	}

	/**
	 * Query arguments that carry the result of an action, those of an added tab included. WordPress
	 * drops them from the address bar once the page is shown, so a reload does not repeat the notice.
	 *
	 * @param string[] $args Removable query arguments.
	 * @return string[]
	 */
	public static function removable_args( $args ) {
		return array_merge( (array) $args, self::result_args() );
	}

	/**
	 * The query arguments of the settings page that carry the result of an action.
	 *
	 * @return string[]
	 */
	private static function result_args() {
		$args = array( 'incalendar-geo-located', 'incalendar-geo-failed', 'incalendar-geo-left' );

		/**
		 * Filters the query arguments of the settings page that carry the result of an action: WordPress
		 * drops them from the address once the page is shown, and the page from the referer its forms carry.
		 *
		 * @param string[] $args The arguments' names.
		 */
		return self::strings( apply_filters( 'incalendar_settings_removable_args', $args ), $args );
	}

	/**
	 * A filter's answer that should be a list of strings: its strings, in order, or the default
	 * when it is not a list.
	 *
	 * @param mixed    $answer  The answer.
	 * @param string[] $default What the filter was given.
	 * @return string[]
	 */
	private static function strings( $answer, array $default ) {
		if ( ! is_array( $answer ) ) {
			return $default;
		}

		return array_values( array_filter( $answer, 'is_string' ) );
	}

	/**
	 * Before the page renders: the result arguments are kept out of the referer that the
	 * settings form carries, so the next save does not show the old notice again.
	 */
	public static function on_load() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Sanitized as a URL before it is written back (InCalendar_Post_Types::request_uri()); an address that
		// is none is written back as nothing.
		$uri                    = InCalendar_Post_Types::request_uri();
		$_SERVER['REQUEST_URI'] = '' !== $uri ? remove_query_arg( self::result_args(), $uri ) : '';
	}

	/**
	 * Registers the option with the Settings API.
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);

		// The calendar colors, saved by the same form. The Customizer section edits the same option.
		register_setting(
			self::GROUP,
			InCalendar_Customizer::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_colors' ),
			)
		);
	}

	/**
	 * Sanitizes the calendar colors: a hex color each, with or without its #, or '' to inherit the theme's.
	 *
	 * @param mixed $input Posted colors.
	 * @return array
	 */
	public static function sanitize_colors( $input ) {
		$input = (array) $input;
		$clean = array();

		foreach ( array_keys( InCalendar_Customizer::fields() ) as $key ) {
			$value = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			if ( '' !== $value && '#' !== $value[0] ) {
				$value = '#' . $value;
			}
			$hex           = sanitize_hex_color( $value );
			$clean[ $key ] = $hex ? strtolower( $hex ) : '';
		}

		return $clean;
	}

	/**
	 * The colors the theme defines (theme.json, or the classic editor palette), for the
	 * colors of the Customization tab: shown as a reference, and offered by the color pickers.
	 *
	 * @return array Each with keys 'name', 'slug' and 'color' (a hex value).
	 */
	public static function site_palette() {
		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return array();
		}

		$palette = wp_get_global_settings( array( 'color', 'palette' ) );
		$colors  = array();
		// Only what the theme or the site set; WordPress's own default palette says nothing about this site.
		foreach ( array( 'theme', 'custom' ) as $origin ) {
			if ( empty( $palette[ $origin ] ) || ! is_array( $palette[ $origin ] ) ) {
				continue;
			}
			foreach ( $palette[ $origin ] as $color ) {
				$hex = isset( $color['color'] ) ? sanitize_hex_color( (string) $color['color'] ) : '';
				if ( ! $hex ) {
					continue;
				}
				$colors[ strtolower( $hex ) ] = array(
					'name'  => isset( $color['name'] ) ? self::short_color_name( (string) $color['name'], $hex ) : $hex,
					'slug'  => isset( $color['slug'] ) ? (string) $color['slug'] : '',
					'color' => strtolower( $hex ),
				);
			}
		}

		return array_slice( array_values( $colors ), 0, 24 );
	}

	/**
	 * A palette color's name without the notes a theme may carry in it: a theme.json
	 * name like "Primary — brand CTA (TODO: from mockups)" is shown as "Primary".
	 *
	 * @param string $name The name from the theme.
	 * @param string $hex  The color, shown when nothing of the name is left.
	 * @return string
	 */
	public static function short_color_name( $name, $hex ) {
		$short = preg_split( '/\s+[—–-]\s+|\s*[(\[:]/u', trim( $name ), 2 );
		$short = is_array( $short ) ? trim( (string) $short[0] ) : '';

		return '' !== $short ? $short : $hex;
	}

	/**
	 * Loads the page's stylesheet and script. Nothing is loaded on any other admin page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function admin_assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}

		self::enqueue_design();

		/**
		 * Fires on the settings screen, after inCalendar's own styles and scripts: where an add-on enqueues its own.
		 */
		do_action( 'incalendar_settings_assets' );
	}

	/**
	 * Enqueues the admin design system's stylesheet and script. The Migrate page calls it on
	 * its own hook suffix.
	 */
	public static function enqueue_design() {
		wp_enqueue_style( 'incalendar-admin', INCALENDAR_URL . 'assets/incalendar-admin.css', array(), INCALENDAR_VERSION );
		// The array form asks WordPress 6.3 and later to defer the script in the head. Earlier
		// versions read it as "in the footer", where it runs just as well.
		wp_enqueue_script(
			'incalendar-admin',
			INCALENDAR_URL . 'assets/incalendar-admin.js',
			array(),
			INCALENDAR_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => false,
			)
		);
	}

	/**
	 * Sanitizes the settings before they are saved.
	 *
	 * @param mixed $input Posted settings.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = (array) $input;
		$clean = array();

		// One of the views the calendar renders on this site (InCalendar_Views::views()): a view an add-on added
		// while it is active, and the list otherwise. The stored view the calendar does not offer now (an
		// add-on's, while it is off or maps are off) is kept when the form posts it back, as its select does.
		$unoffered             = self::unoffered_default_view();
		$clean['default_view'] = isset( $input['default_view'] ) && ( in_array( $input['default_view'], InCalendar_Views::views(), true ) || ( '' !== $unoffered && $unoffered === $input['default_view'] ) )
			? $input['default_view']
			: 'list';
		$clean['per_page']     = isset( $input['per_page'] ) ? max( InCalendar_Views::COUNT_MIN, min( InCalendar_Views::COUNT_MAX, absint( $input['per_page'] ) ) ) : 10;
		$clean['enable_ical']  = empty( $input['enable_ical'] ) ? 0 : 1;
		$clean['delete_data']  = empty( $input['delete_data'] ) ? 0 : 1;

		// The address. A page is kept only if it exists and is published; it is checked again when used.
		$clean['archive_slug']  = InCalendar_Post_Types::sanitize_slug( isset( $input['archive_slug'] ) ? $input['archive_slug'] : '', InCalendar_Post_Types::DEFAULT_SLUG );
		$page_id                = isset( $input['calendar_page'] ) ? absint( $input['calendar_page'] ) : 0;
		$page                   = $page_id ? get_post( $page_id ) : null;
		$clean['calendar_page'] = ( $page && 'page' === $page->post_type && 'publish' === $page->post_status ) ? $page_id : 0;

		// Where each venue and each organizer answers: a base of the calendar's form, none of WordPress's
		// own words and no taxonomy's (sanitize_place_slug()); then none of the three bases, the
		// calendar's included, may share addresses with another (separate_bases()).
		$stored                  = (array) get_option( self::OPTION, array() );
		$clean['venue_slug']     = self::sanitize_place_slug( InCalendar_Post_Types::VENUE, $input, $stored );
		$clean['organizer_slug'] = self::sanitize_place_slug( InCalendar_Post_Types::ORGANIZER, $input, $stored );
		$clean                   = self::separate_bases( $clean, $stored );

		// A changed address needs the rewrite rules built again, once the post types are
		// registered with it: InCalendar_Install flushes them on wp_loaded of the next request, whichever it is.
		foreach ( array( 'archive_slug', 'calendar_page' ) as $key ) {
			$was = isset( $stored[ $key ] ) ? $stored[ $key ] : incalendar_get_setting( $key );
			if ( (string) $was !== (string) $clean[ $key ] ) {
				InCalendar_Install::rewrite_soon();
			}
		}

		// The address the calendar had keeps answering: InCalendar_Theme redirects it, and every
		// event and category under it, to the new one.
		$previous = isset( $stored['archive_slug'] ) ? InCalendar_Post_Types::sanitize_slug( $stored['archive_slug'], InCalendar_Post_Types::DEFAULT_SLUG ) : InCalendar_Post_Types::DEFAULT_SLUG;
		if ( $previous !== $clean['archive_slug'] ) {
			InCalendar_Theme::remember_slug( $previous, $clean['archive_slug'] );
		}

		// A changed base of the venues or the organizers rebuilds the rewrite rules too, and the old one
		// keeps answering (InCalendar_Post_Types::redirect_old_place_slugs()).
		foreach ( array( InCalendar_Post_Types::VENUE => 'venue_slug', InCalendar_Post_Types::ORGANIZER => 'organizer_slug' ) as $post_type => $key ) {
			$was = self::stored_place_slug( $post_type, $stored );
			if ( $was !== $clean[ $key ] ) {
				InCalendar_Install::rewrite_soon();
				InCalendar_Post_Types::remember_place_slug( $post_type, $was, $clean[ $key ] );
			}
		}

		// The currency of the events' prices, for search engines: three letters, else the stored code stays.
		$posted_currency   = isset( $input['currency'] ) && is_scalar( $input['currency'] ) ? (string) $input['currency'] : '';
		$clean['currency'] = self::sanitize_currency( $posted_currency, isset( $stored['currency'] ) ? $stored['currency'] : incalendar_get_setting( 'currency' ) );
		if ( '' !== trim( $posted_currency ) && strtoupper( trim( $posted_currency ) ) !== $clean['currency'] ) {
			add_settings_error( self::OPTION, 'incalendar_currency', __( 'The currency code was not changed: it takes three letters, like USD or EUR.', 'incalendar' ) );
		}

		// Which taxonomies the filter bar offers: those of the events chosen, then the names stored of
		// taxonomies the events do not have now, such as an add-on's while it is off, kept for when they come back.
		$clean['filter_taxonomies'] = self::sanitize_filter_taxonomies( $input, $stored );
		$clean['filter_venues']     = empty( $input['filter_venues'] ) ? 0 : 1;

		// "Show maps": the Maps card always posts the key, a hidden 0 before its box. A save without the key,
		// such as code that writes older settings back, keeps what is stored, and the default when nothing is.
		if ( array_key_exists( 'maps', $input ) ) {
			$clean['maps'] = empty( $input['maps'] ) ? 0 : 1;
		} else {
			$clean['maps'] = InCalendar_Geo::on() ? 1 : 0;
		}

		// The Registration tab: the seats-left threshold, the notices, the spam protection and anonymization.
		$clean = array_merge( $clean, self::sanitize_registration( $input, $stored ) );

		return $clean;
	}

	/**
	 * The default view stored that the calendar does not offer now, such as an add-on's view while the
	 * add-on or the maps are off: a clean key (sanitize_key() leaves it as it is) that is none of
	 * InCalendar_Views::views(). The calendar shows the list meanwhile; the Calendar card keeps it selected
	 * and sanitize() keeps it, so it comes back with the view.
	 *
	 * @return string The view's slug, or '' when the stored view is offered, or not a clean key.
	 */
	private static function unoffered_default_view() {
		$stored = (array) get_option( self::OPTION, array() );
		$view   = isset( $stored['default_view'] ) && is_string( $stored['default_view'] ) ? $stored['default_view'] : '';
		if ( '' === $view || sanitize_key( $view ) !== $view || in_array( $view, InCalendar_Views::views(), true ) ) {
			return '';
		}

		return $view;
	}

	/**
	 * Sanitizes the address base of the venues or of the organizers: lowercase letters,
	 * digits and hyphens, in segments, as the calendar's address (sanitize_slug()). A
	 * changed base that starts with a word WordPress uses in its own addresses, or that
	 * would share addresses with another taxonomy's terms, is not saved: the stored one
	 * stays, and the page says why. A form without the field keeps the stored one.
	 * Whether it shares addresses with the calendar's or the other base is checked
	 * after, with all three (separate_bases()).
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER.
	 * @param array  $input     The posted settings.
	 * @param array  $stored    The settings stored before this save.
	 * @return string
	 */
	public static function sanitize_place_slug( $post_type, array $input, array $stored ) {
		$venue = InCalendar_Post_Types::VENUE === $post_type;
		$key   = $venue ? 'venue_slug' : 'organizer_slug';
		$was   = self::stored_place_slug( $post_type, $stored );
		if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) ) {
			return $was;
		}

		$slug = InCalendar_Post_Types::sanitize_slug( $input[ $key ], $venue ? InCalendar_Post_Types::DEFAULT_VENUE_SLUG : InCalendar_Post_Types::DEFAULT_ORGANIZER_SLUG );
		if ( $slug === $was ) {
			return $was;
		}
		$segments = explode( '/', $slug );
		if ( in_array( $segments[0], InCalendar_Post_Types::RESERVED_BASES, true ) ) {
			$message = $venue
				/* translators: %s: the first word of the address the site owner typed, for example "feed". */
				? __( 'The venues\' address was not changed: “%s” is a word of WordPress\'s own addresses.', 'incalendar' )
				/* translators: %s: the first word of the address the site owner typed, for example "feed". */
				: __( 'The organizers\' address was not changed: “%s” is a word of WordPress\'s own addresses.', 'incalendar' );
			add_settings_error( self::OPTION, 'incalendar_' . $key, sprintf( $message, $segments[0] ) );

			return $was;
		}

		// Another taxonomy's terms, such as WordPress's categories and tags under the bases the
		// permalink settings give them. inCalendar's own live under the calendar's address and move
		// with it; the tags events carry are WordPress's, under their own base.
		$own = array_flip( InCalendar_Post_Types::term_page_taxonomies() );
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( ! is_object( $taxonomy ) || isset( $own[ $taxonomy->name ] ) || empty( $taxonomy->rewrite ) || ! is_array( $taxonomy->rewrite ) || empty( $taxonomy->rewrite['slug'] ) ) {
				continue;
			}
			if ( InCalendar_Post_Types::slugs_overlap( $slug, InCalendar_Post_Types::sanitize_slug( $taxonomy->rewrite['slug'], '' ) ) ) {
				$message = $venue
					/* translators: %s: the name of a taxonomy, for example "Categories". */
					? __( 'The venues\' address was not changed: it would share its addresses with the %s.', 'incalendar' )
					/* translators: %s: the name of a taxonomy, for example "Categories". */
					: __( 'The organizers\' address was not changed: it would share its addresses with the %s.', 'incalendar' );
				add_settings_error( self::OPTION, 'incalendar_' . $key, sprintf( $message, esc_html( isset( $taxonomy->label ) ? $taxonomy->label : $taxonomy->name ) ) );

				return $was;
			}
		}

		return $slug;
	}

	/**
	 * Keeps the calendar's address and the bases of the venues and the organizers from
	 * sharing addresses: a changed one that would share them with another, as that one
	 * stands after this save, goes back to its stored value, and the page says why. The
	 * organizers' gives way first, then the venues', then the calendar's. A base kept as
	 * it was, unchanged or refused, never gives way: the stored ones share nothing.
	 *
	 * @param array $clean  The settings as sanitize() has them, with 'archive_slug', 'venue_slug' and 'organizer_slug'.
	 * @param array $stored The settings stored before this save.
	 * @return array $clean, a base that would share addresses back to its stored value.
	 */
	private static function separate_bases( array $clean, array $stored ) {
		$was      = array(
			'organizer_slug' => self::stored_place_slug( InCalendar_Post_Types::ORGANIZER, $stored ),
			'venue_slug'     => self::stored_place_slug( InCalendar_Post_Types::VENUE, $stored ),
			'archive_slug'   => InCalendar_Post_Types::sanitize_slug( isset( $stored['archive_slug'] ) ? $stored['archive_slug'] : '', InCalendar_Post_Types::DEFAULT_SLUG ),
		);
		$messages = array(
			'organizer_slug' => __( 'The organizers\' address was not changed: it would share its addresses with the calendar\'s or the venues\'.', 'incalendar' ),
			'venue_slug'     => __( 'The venues\' address was not changed: it would share its addresses with the calendar\'s or the organizers\'.', 'incalendar' ),
			'archive_slug'   => __( 'The calendar\'s address was not changed: it would share its addresses with the venues\' or the organizers\'.', 'incalendar' ),
		);

		// A change given up can make room for another, or take it: look again until none shares.
		do {
			$given_up = false;
			foreach ( $messages as $key => $message ) {
				if ( $clean[ $key ] === $was[ $key ] ) {
					continue;
				}
				foreach ( array_diff( array_keys( $messages ), array( $key ) ) as $other ) {
					if ( InCalendar_Post_Types::slugs_overlap( $clean[ $key ], $clean[ $other ] ) ) {
						add_settings_error( self::OPTION, 'incalendar_' . $key, $message );
						$clean[ $key ] = $was[ $key ];
						$given_up      = true;
						break 2;
					}
				}
			}
		} while ( $given_up );

		return $clean;
	}

	/**
	 * The address base of the venues or of the organizers as stored before a save, or the
	 * default.
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER.
	 * @param array  $stored    The settings stored before this save.
	 * @return string
	 */
	private static function stored_place_slug( $post_type, array $stored ) {
		$venue = InCalendar_Post_Types::VENUE === $post_type;
		$key   = $venue ? 'venue_slug' : 'organizer_slug';

		return InCalendar_Post_Types::sanitize_slug( isset( $stored[ $key ] ) ? $stored[ $key ] : '', $venue ? InCalendar_Post_Types::DEFAULT_VENUE_SLUG : InCalendar_Post_Types::DEFAULT_ORGANIZER_SLUG );
	}

	/**
	 * Sanitizes which taxonomies the filter bar offers: the names posted that are taxonomies of the events
	 * (InCalendar_Post_Types::event_taxonomies()), in their order; then the names stored that are not
	 * taxonomies of the events now, start incalendar_, are a key of 32 characters at most (as a taxonomy's
	 * name is) and are not the categories', as they were: the
	 * taxonomies of an add-on that is off keep their place in the bar for when it is back.
	 *
	 * @param array $input  The posted settings.
	 * @param array $stored The settings stored before this save.
	 * @return string[] Taxonomy names.
	 */
	private static function sanitize_filter_taxonomies( array $input, array $stored ) {
		$known  = array_keys( InCalendar_Post_Types::event_taxonomies() );
		$chosen = isset( $input['filter_taxonomies'] ) ? array_map( 'sanitize_key', (array) $input['filter_taxonomies'] ) : array();
		$clean  = array_values( array_intersect( $known, $chosen ) );
		foreach ( isset( $stored['filter_taxonomies'] ) ? (array) $stored['filter_taxonomies'] : array() as $name ) {
			if ( is_string( $name ) && 0 === strpos( $name, 'incalendar_' ) && sanitize_key( $name ) === $name && strlen( $name ) <= 32 && InCalendar_Post_Types::CATEGORY !== $name && ! in_array( $name, $known, true ) && ! in_array( $name, $clean, true ) ) {
				$clean[] = $name;
			}
		}

		return $clean;
	}

	/**
	 * Sanitizes the currency of the events' prices, which the structured data of each
	 * event page gives search engines: three letters (ISO 4217), in capitals. Anything
	 * else keeps the stored code, or USD when that is not one either.
	 *
	 * @param mixed $posted The code posted.
	 * @param mixed $stored The code stored.
	 * @return string
	 */
	public static function sanitize_currency( $posted, $stored ) {
		$code = strtoupper( trim( is_scalar( $posted ) ? (string) $posted : '' ) );
		if ( 1 === preg_match( '/^[A-Z]{3}$/', $code ) ) {
			return $code;
		}
		$stored = strtoupper( trim( is_scalar( $stored ) ? (string) $stored : '' ) );

		return 1 === preg_match( '/^[A-Z]{3}$/', $stored ) ? $stored : 'USD';
	}

	/**
	 * Sanitizes the settings of the Registration tab: the number of seats left at
	 * or below which the form says how many (0 never), the notice of each
	 * registration and cancellation and its extra address, the spam protection,
	 * and the months after an event its registrations are anonymized (0 keeps
	 * them). A number the form did
	 * not send, or that is not a number, keeps the stored one; an extra address
	 * that is not an email is not saved, and the page says so.
	 *
	 * @param array $input  The posted settings.
	 * @param array $stored The settings stored before this save.
	 * @return array The five keys, each sanitized.
	 */
	public static function sanitize_registration( array $input, array $stored ) {
		$clean = array();

		// Whole numbers in their ranges: seats left 0-999, anonymization 0-120 months.
		$ranges = array(
			'registration_seats_left'       => 999,
			'registration_anonymize_months' => 120,
		);
		foreach ( $ranges as $key => $most ) {
			$value = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			if ( ! is_numeric( $value ) ) {
				$value = isset( $stored[ $key ] ) && is_numeric( $stored[ $key ] ) ? $stored[ $key ] : incalendar_get_setting( $key );
			}
			$clean[ $key ] = max( 0, min( $most, (int) $value ) );
		}

		// A checkbox: the form leaves it out when it is unticked.
		$clean['registration_notice'] = empty( $input['registration_notice'] ) ? 0 : 1;

		// One more address for the notices, or none.
		$typed = isset( $input['registration_notice_to'] ) && is_scalar( $input['registration_notice_to'] ) ? trim( (string) $input['registration_notice_to'] ) : '';
		$email = sanitize_email( $typed );

		$clean['registration_notice_to'] = ( '' !== $email && is_email( $email ) ) ? $email : '';
		if ( '' !== $typed && '' === $clean['registration_notice_to'] ) {
			add_settings_error( self::OPTION, 'incalendar_registration_notice_to', __( 'The extra address for the notices was not saved: it is not a valid email address.', 'incalendar' ) );
		}

		// A provider inCalendar or another plugin offers; Akismet otherwise. A form without the menu keeps the stored one.
		$provider = isset( $input['registration_spam'] ) && is_scalar( $input['registration_spam'] ) ? sanitize_key( $input['registration_spam'] ) : '';
		if ( '' === $provider && isset( $stored['registration_spam'] ) && is_scalar( $stored['registration_spam'] ) ) {
			$provider = sanitize_key( $stored['registration_spam'] );
		}
		$clean['registration_spam'] = array_key_exists( $provider, InCalendar_Spam::providers() ) ? $provider : 'akismet';

		return $clean;
	}

	/* ----------------------------------------------------------- components */

	/**
	 * A small interface icon. Decorative: the text next to it carries the meaning.
	 *
	 * @param string $name Icon name.
	 * @return string SVG markup, or '' for an unknown name.
	 */
	public static function ui_icon( $name ) {
		$disc   = 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z';
		$ring   = $disc . 'm0 2a8 8 0 1 1 0 16 8 8 0 0 1 0-16z';
		$alert  = $disc . 'm-1 5h2v7h-2zm0 9h2v2h-2z';
		$shapes = array(
			'connected'  => $disc . 'm-1.25 14.4L6.6 12.25l1.4-1.4 2.75 2.74 5.25-5.24 1.4 1.4z',
			'attention'  => $alert,
			'incomplete' => $disc . 'm0 2a8 8 0 0 1 0 16z',
			'none'       => $ring . 'M8 11h8v2H8z',
			'clock'      => $ring . 'm-1 3h2v4.6l3.4 2-1 1.75L11 12.75z',
			'calendar'   => 'M7 2h2v2h6V2h2v2h4v18H3V4h4zM5 10v10h14V10z',
			'external'   => 'M14 4h6v6h-2V7.41l-7.29 7.3-1.42-1.42L16.59 6H14zM4 6h6v2H6v10h10v-4h2v6H4z',
		);

		if ( ! isset( $shapes[ $name ] ) ) {
			return '';
		}

		return '<svg class="incalendar-ui-icon" viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false"><path fill-rule="evenodd" d="' . esc_attr( $shapes[ $name ] ) . '"/></svg>';
	}

	/**
	 * A brand notice: an icon and a message.
	 *
	 * @param string $type    'success', 'error' or 'warning'.
	 * @param string $message Message HTML, already escaped by the caller.
	 * @param bool   $live    Whether to announce it (role status or alert); boxes that describe a state are not announced.
	 */
	public static function alert( $type, $message, $live = true ) {
		$icons = array(
			'success' => 'connected',
			'error'   => 'attention',
			'warning' => 'attention',
		);
		$type  = isset( $icons[ $type ] ) ? $type : 'warning';
		$role  = 'error' === $type ? 'alert' : 'status';
		?>
		<div class="incalendar-alert incalendar-alert--<?php echo esc_attr( $type ); ?>"<?php echo $live ? ' role="' . esc_attr( $role ) . '"' : ''; ?>>
			<?php echo self::ui_icon( $icons[ $type ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?>
			<div class="incalendar-alert__body"><?php echo wp_kses_post( $message ); ?></div>
		</div>
		<?php
	}

	/**
	 * The page header, a dark band: the mark (drawn by the stylesheet), the page title, a tagline, a status line
	 * and at most one action.
	 *
	 * @param string      $tagline What the page is for.
	 * @param array|null  $status  Keys 'icon' (a ui_icon() name) and 'text'; null for no status line.
	 * @param string      $action  Markup of the header's single action, a link or button already escaped; '' for none.
	 */
	public static function render_header( $tagline, $status = null, $action = '' ) {
		?>
		<header class="incalendar-admin__header">
			<div class="incalendar-admin__brand">
				<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
				<p class="incalendar-admin__tagline"><?php echo esc_html( $tagline ); ?></p>
			</div>
			<?php if ( $status || '' !== $action ) : ?>
				<div class="incalendar-admin__meta">
					<?php if ( $status ) : ?>
						<p class="incalendar-admin__status">
							<?php echo self::ui_icon( isset( $status['icon'] ) ? $status['icon'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?>
							<span><?php echo esc_html( isset( $status['text'] ) ? $status['text'] : '' ); ?></span>
						</p>
					<?php endif; ?>
					<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?>
				</div>
			<?php endif; ?>
		</header>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * A status pill: always an icon and a word, never color alone.
	 *
	 * @param string $status 'connected', 'attention', 'incomplete' or 'none'.
	 * @param string $label  The word.
	 */
	public static function render_pill( $status, $label ) {
		$status = in_array( $status, array( 'connected', 'attention', 'incomplete', 'none' ), true ) ? $status : 'none';
		?>
		<p class="incalendar-pill incalendar-pill--<?php echo esc_attr( $status ); ?>">
			<?php echo self::ui_icon( $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?>
			<span><?php echo esc_html( $label ); ?></span>
		</p>
		<?php
	}

	/**
	 * A row of tiles: a label and a value each.
	 *
	 * @param array $tiles Each an array of label, value, and the words a screen reader says in place of the value (null: the value itself).
	 */
	public static function render_tiles( array $tiles ) {
		?>
		<dl class="incalendar-tiles">
			<?php foreach ( $tiles as $tile ) : ?>
				<div class="incalendar-tile">
					<dt><?php echo esc_html( $tile[0] ); ?></dt>
					<?php if ( ! isset( $tile[2] ) || null === $tile[2] ) : ?>
						<dd><?php echo esc_html( $tile[1] ); ?></dd>
					<?php else : ?>
						<?php // A masked value would be read aloud character by character. ?>
						<dd><span aria-hidden="true"><?php echo esc_html( $tile[1] ); ?></span><span class="screen-reader-text"><?php echo esc_html( $tile[2] ); ?></span></dd>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php
	}

	/* -------------------------------------------------------------- notices */

	/**
	 * Feedback after an action, and the Settings API's errors and confirmation.
	 */
	private static function render_notices() {
		// The result of "Locate venues now", which reports its counts.
		if ( isset( $_GET['incalendar-geo-located'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only result.
			$counts = array();
			foreach ( array( 'incalendar-geo-located', 'incalendar-geo-failed', 'incalendar-geo-left' ) as $arg ) {
				$counts[ $arg ] = isset( $_GET[ $arg ] ) ? absint( wp_unslash( $_GET[ $arg ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			$located = $counts['incalendar-geo-located'];
			$failed  = $counts['incalendar-geo-failed'];
			$left    = $counts['incalendar-geo-left'];
			$message = sprintf(
				/* translators: 1: located count, 2: failed count, 3: remaining count */
				__( 'Located %1$d venues, %2$d could not be found, %3$d still to process.', 'incalendar' ),
				$located,
				$failed,
				$left
			);
			self::alert( $failed > 0 ? 'warning' : 'success', '<p>' . esc_html( $message ) . '</p>' );
		}

		// WordPress prints these by itself only on pages under Settings. Messages are HTML: ours are escaped when added.
		foreach ( get_settings_errors() as $error ) {
			$type = isset( $error['type'] ) ? $error['type'] : 'error';
			if ( 'updated' === $type ) {
				$type = 'success';
			}
			self::alert( $type, '<p>' . ( isset( $error['message'] ) ? (string) $error['message'] : '' ) . '</p>' );
		}
	}

	/* ----------------------------------------------------------------- tabs */

	/**
	 * The page's tabs, in order.
	 *
	 * @return array Label by slug. The slug is the URL hash that selects the tab.
	 */
	public static function tabs() {
		$tabs = array(
			'display'       => __( 'Display', 'incalendar' ),
			'customization' => __( 'Customization', 'incalendar' ),
			'taxonomies'    => __( 'Taxonomies', 'incalendar' ),
			'venues'        => __( 'Maps', 'incalendar' ),
			'registration'  => __( 'Registration', 'incalendar' ),
			'add-to-a-page' => __( 'Add to a page', 'incalendar' ),
			'support'       => __( 'Support', 'incalendar' ),
		);

		/**
		 * Filters the tabs of the settings page.
		 *
		 * @param array $tabs Label by slug, in tab order.
		 */
		$filtered = (array) apply_filters( 'incalendar_settings_tabs', $tabs );

		// inCalendar's own tabs stay: render() prints their panels whatever the list says, and each panel needs
		// its tab and its label. One a filter dropped is put back, at the end, with its own label; a filter
		// can add, relabel and reorder.
		foreach ( $tabs as $slug => $label ) {
			if ( ! isset( $filtered[ $slug ] ) || ! is_scalar( $filtered[ $slug ] ) ) {
				$filtered[ $slug ] = $label;
			}
		}

		return $filtered;
	}

	/**
	 * The tabs whose panels sit inside the settings form: what they hold is saved with it, and the Save bar stays.
	 *
	 * @return string[] Slugs.
	 */
	public static function form_tabs() {
		/**
		 * Filters the tabs whose panels sit inside the settings form.
		 *
		 * @param string[] $slugs Slugs of the tabs.
		 */
		return array_values( (array) apply_filters( 'incalendar_settings_form_tabs', array( 'display', 'customization', 'taxonomies', 'venues', 'registration' ) ) );
	}

	/**
	 * Prints the panels of the tabs a filter added, the ones inside the form or the ones after it.
	 *
	 * @param bool $in_form True for the tabs that are form tabs, false for the others.
	 */
	private static function render_added_panels( $in_form ) {
		$own = array( 'display', 'customization', 'taxonomies', 'venues', 'registration', 'add-to-a-page', 'support' );
		foreach ( array_diff( array_keys( self::tabs() ), $own ) as $slug ) {
			if ( in_array( $slug, self::form_tabs(), true ) !== $in_form ) {
				continue;
			}
			self::open_tabpanel( $slug );
			self::panel_end( $slug );
			echo '</section>';
		}
	}

	/**
	 * The last thing inside a panel.
	 *
	 * @param string $slug The panel's tab.
	 */
	private static function panel_end( $slug ) {
		/**
		 * Fires last inside every panel of the settings page, inCalendar's own and added ones.
		 *
		 * @param string $slug The tab's slug.
		 */
		do_action( 'incalendar_settings_panel', $slug );
	}

	/**
	 * The tab bar. Rendered hidden: the script reveals it and turns the sections into tab
	 * panels, so without the script every section stays visible.
	 */
	private static function render_tablist() {
		$first = true;
		?>
		<div class="incalendar-tabs" role="tablist" aria-label="<?php esc_attr_e( 'inCalendar settings', 'incalendar' ); ?>" hidden>
			<?php foreach ( self::tabs() as $slug => $label ) : ?>
				<button type="button" class="incalendar-tab" role="tab" id="<?php echo esc_attr( 'incalendar-tab-' . $slug ); ?>" aria-controls="<?php echo esc_attr( 'incalendar-panel-' . $slug ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" tabindex="<?php echo $first ? '0' : '-1'; ?>" data-incalendar-tab="<?php echo esc_attr( $slug ); ?>" data-incalendar-label="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $label ); ?></button>
				<?php $first = false; ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Opens a section that becomes a tab panel, with the heading it shows without the script.
	 *
	 * @param string $slug Key of tabs().
	 */
	private static function open_tabpanel( $slug ) {
		$tabs = self::tabs();
		// The Display, Customization, Taxonomies, Maps and Registration panels sit inside the settings form; the Save bar hides with the others.
		$no_save = ! in_array( $slug, self::form_tabs(), true );
		?>
		<section class="incalendar-tabpanel" id="<?php echo esc_attr( 'incalendar-panel-' . $slug ); ?>" aria-labelledby="<?php echo esc_attr( 'incalendar-panel-title-' . $slug ); ?>" data-incalendar-tabpanel="<?php echo esc_attr( $slug ); ?>"<?php echo $no_save ? ' data-incalendar-no-save' : ''; ?>>
			<h2 class="incalendar-tabpanel__title" id="<?php echo esc_attr( 'incalendar-panel-title-' . $slug ); ?>"><?php echo esc_html( $tabs[ $slug ] ); ?></h2>
		<?php
	}

	/* ---------------------------------------------------------------- cards */

	/**
	 * The Calendar card: the view, the list length and the iCal links.
	 */
	private static function render_calendar_card() {
		$views     = InCalendar_Views::view_labels();
		$unoffered = self::unoffered_default_view();
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-calendar-title">
			<h3 class="incalendar-panel__title" id="incalendar-calendar-title"><?php esc_html_e( 'Calendar', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'How the calendar opens when a page does not say otherwise. A shortcode or block attribute overrides these for that one calendar.', 'incalendar' ); ?></p>
			<div class="incalendar-fields incalendar-fields--columns">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_default_view"><?php esc_html_e( 'Default view', 'incalendar' ); ?></label>
					<select class="incalendar-input" id="incalendar_default_view" name="<?php echo esc_attr( self::OPTION . '[default_view]' ); ?>" aria-describedby="incalendar_default_view-hint">
						<?php if ( '' !== $unoffered ) : ?>
							<?php // The stored view the calendar does not offer now, kept by a save until another is chosen. ?>
							<?php /* translators: %s: the stored view's slug, with a capital first letter */ ?>
							<option value="<?php echo esc_attr( $unoffered ); ?>" selected='selected'><?php echo esc_html( sprintf( __( '%s (not available now: the calendar shows the list)', 'incalendar' ), ucfirst( $unoffered ) ) ); ?></option>
						<?php endif; ?>
						<?php foreach ( $views as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( incalendar_get_setting( 'default_view' ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="incalendar-field__hint" id="incalendar_default_view-hint"><?php esc_html_e( 'The view a visitor sees first. They can switch to the others from the calendar.', 'incalendar' ); ?></p>
				</div>
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_per_page"><?php esc_html_e( 'Events per page', 'incalendar' ); ?></label>
					<input type="number" class="incalendar-input incalendar-input--short" id="incalendar_per_page" name="<?php echo esc_attr( self::OPTION . '[per_page]' ); ?>" value="<?php echo esc_attr( (int) incalendar_get_setting( 'per_page' ) ); ?>" min="<?php echo esc_attr( InCalendar_Views::COUNT_MIN ); ?>" max="<?php echo esc_attr( InCalendar_Views::COUNT_MAX ); ?>" step="1" inputmode="numeric" aria-describedby="incalendar_per_page-hint">
					<p class="incalendar-field__hint" id="incalendar_per_page-hint"><?php esc_html_e( 'In the list view, from 1 to 50. More events are reached through the pagination.', 'incalendar' ); ?></p>
				</div>
			</div>
			<fieldset class="incalendar-fieldset">
				<legend class="incalendar-field__label"><?php esc_html_e( 'iCal', 'incalendar' ); ?></legend>
				<label class="incalendar-check" for="incalendar_enable_ical">
					<input type="checkbox" id="incalendar_enable_ical" name="<?php echo esc_attr( self::OPTION . '[enable_ical]' ); ?>" value="1" <?php checked( (bool) incalendar_get_setting( 'enable_ical' ) ); ?> aria-describedby="incalendar_enable_ical-hint">
					<span><?php esc_html_e( 'Offer "Subscribe (iCal)" and "Add to calendar" links', 'incalendar' ); ?></span>
				</label>
				<p class="incalendar-field__hint" id="incalendar_enable_ical-hint"><?php esc_html_e( 'The calendar offers a live subscription, and each event a download for Google, Apple, Outlook and Yahoo calendars.', 'incalendar' ); ?></p>
			</fieldset>
		</section>
		<?php
	}

	/**
	 * The Search engines card: the currency the structured data of each event page gives its price in,
	 * which an add-on that sells tickets may read too.
	 */
	private static function render_search_card() {
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-search-engines-title">
			<h3 class="incalendar-panel__title" id="incalendar-search-engines-title"><?php esc_html_e( 'Search engines', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Each event page tells search engines about the event as structured data: its dates, place, organizer, price and status.', 'incalendar' ); ?></p>
			<div class="incalendar-fields">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_currency"><?php esc_html_e( 'Currency code', 'incalendar' ); ?></label>
					<input type="text" class="incalendar-input incalendar-input--short" id="incalendar_currency" name="<?php echo esc_attr( self::OPTION . '[currency]' ); ?>" value="<?php echo esc_attr( incalendar_get_setting( 'currency' ) ); ?>" maxlength="3" pattern="[A-Za-z]{3}" autocomplete="off" spellcheck="false" aria-describedby="incalendar_currency-hint">
					<p class="incalendar-field__hint" id="incalendar_currency-hint"><?php esc_html_e( 'The currency of the prices in your events\' cost, as three letters (ISO 4217), like USD or EUR. Search engines read it with the price.', 'incalendar' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * The Colors card: the site's palette as the base, and one color field per token of the
	 * front end, each a text field with a swatch that opens the browser's color picker.
	 */
	private static function render_colors_card() {
		$colors  = InCalendar_Customizer::get();
		$fields  = InCalendar_Customizer::fields();
		$palette = self::site_palette();
		?>
		<section class="incalendar-panel incalendar-colors" aria-labelledby="incalendar-colors-title" data-incalendar-colors>
			<div class="incalendar-panel__headrow">
				<h3 class="incalendar-panel__title" id="incalendar-colors-title"><?php esc_html_e( 'Calendar colors', 'incalendar' ); ?></h3>
				<?php // Empties every field; shown by the script, which is what makes it work. ?>
				<button type="button" class="incalendar-button incalendar-button--quiet" data-incalendar-colors-reset hidden><?php esc_html_e( 'Use the theme\'s colors', 'incalendar' ); ?></button>
			</div>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'By default the calendar, the event pages and their buttons take the site\'s own colors: the theme\'s primary color, or its link color, as the accent, and shades of it for the rest. Set a color here to change it everywhere inCalendar draws; leave it empty to keep the theme\'s. Fonts and text sizes always come from the theme.', 'incalendar' ); ?></p>

			<?php if ( $palette ) : ?>
				<h4 class="incalendar-panel__group"><?php esc_html_e( 'The site\'s palette', 'incalendar' ); ?></h4>
				<p class="incalendar-field__hint"><?php esc_html_e( 'The colors your theme defines. The color pickers below offer them too.', 'incalendar' ); ?></p>
				<ul class="incalendar-palette" role="list">
					<?php foreach ( $palette as $color ) : ?>
						<li class="incalendar-palette__item">
							<span class="incalendar-palette__swatch" style="background-color: <?php echo esc_attr( $color['color'] ); ?>;" aria-hidden="true"></span>
							<span class="incalendar-palette__name"><?php echo esc_html( $color['name'] ); ?></span>
							<code><?php echo esc_html( $color['color'] ); ?></code>
						</li>
					<?php endforeach; ?>
				</ul>
				<datalist id="incalendar-palette-list">
					<?php foreach ( $palette as $color ) : ?>
						<option value="<?php echo esc_attr( $color['color'] ); ?>"><?php echo esc_html( $color['name'] ); ?></option>
					<?php endforeach; ?>
				</datalist>
			<?php endif; ?>

			<div class="incalendar-fields incalendar-fields--columns">
				<?php foreach ( $fields as $key => $field ) : ?>
					<?php $id = 'incalendar-color-' . $key; ?>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field[1] ); ?></label>
						<div class="incalendar-color">
							<input type="text" class="incalendar-input incalendar-input--code" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( InCalendar_Customizer::OPTION . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $colors[ $key ] ); ?>" placeholder="#" pattern="#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?" autocomplete="off" spellcheck="false" aria-describedby="<?php echo esc_attr( $id . '-hint' ); ?>" data-incalendar-color-text>
							<?php // The swatch shows the color; the browser's picker lies invisible over it. Hidden until the script runs. ?>
							<span class="incalendar-color__swatch" data-incalendar-color-swatch hidden>
								<?php /* translators: %s: the color's label, for example "Accent color". */ ?>
								<input type="color" aria-label="<?php echo esc_attr( sprintf( __( 'Pick: %s', 'incalendar' ), $field[1] ) ); ?>"<?php echo $palette ? ' list="incalendar-palette-list"' : ''; ?> data-incalendar-color-picker>
							</span>
						</div>
						<p class="incalendar-field__hint" id="<?php echo esc_attr( $id . '-hint' ); ?>"><?php echo esc_html( $field[2] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<?php // The script says here what the reset did; empty, the line takes no space. ?>
			<p class="incalendar-colors__status" data-incalendar-colors-status="<?php esc_attr_e( 'Back to the theme\'s colors. Save changes to apply.', 'incalendar' ); ?>"></p>
			<p class="screen-reader-text" role="status" data-incalendar-colors-live></p>
		</section>
		<?php
	}

	/**
	 * The Filter bar card: which taxonomies the calendar's toolbar offers as menus.
	 */
	private static function render_filter_bar_card() {
		$taxonomies = InCalendar_Post_Types::event_taxonomies();
		$chosen     = InCalendar_Post_Types::filter_taxonomies();
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-filter-bar-title">
			<h3 class="incalendar-panel__title" id="incalendar-filter-bar-title"><?php esc_html_e( 'Filter bar', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'The calendar\'s toolbar offers a menu per taxonomy chosen here, so visitors narrow the list, the month and the day to a category, a tag, or a term of the other taxonomies events have. A taxonomy without terms in use shows no menu.', 'incalendar' ); ?></p>
			<fieldset class="incalendar-fieldset">
				<legend class="incalendar-field__label"><?php esc_html_e( 'Offer in the filter bar', 'incalendar' ); ?></legend>
				<div class="incalendar-checklist incalendar-checklist--box">
					<?php foreach ( $taxonomies as $taxonomy => $info ) : ?>
						<?php $id = 'incalendar-filter-' . sanitize_html_class( $taxonomy ); ?>
						<label class="incalendar-check" for="<?php echo esc_attr( $id ); ?>">
							<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::OPTION . '[filter_taxonomies][]' ); ?>" value="<?php echo esc_attr( $taxonomy ); ?>" <?php checked( in_array( $taxonomy, $chosen, true ) ); ?>>
							<span><?php echo esc_html( $info['plural'] ); ?></span>
						</label>
					<?php endforeach; ?>
					<label class="incalendar-check" for="incalendar-filter-venues">
						<input type="checkbox" id="incalendar-filter-venues" name="<?php echo esc_attr( self::OPTION . '[filter_venues]' ); ?>" value="1" <?php checked( (bool) incalendar_get_setting( 'filter_venues' ) ); ?>>
						<span><?php esc_html_e( 'Venues', 'incalendar' ); ?></span>
					</label>
				</div>
			</fieldset>
			<p class="incalendar-fields__note"><?php esc_html_e( 'Each menu lists its options with checkboxes, so visitors pick several at once. What they picked shows as chips they can drop one by one, with a Clear link.', 'incalendar' ); ?></p>
		</section>
		<?php
	}

	/**
	 * The URLs card: where the calendar lives, the addresses of the calendar and of each
	 * event, and those of the venues and the organizers, with a warning when another
	 * plugin's rule answers the latter first.
	 */
	private static function render_urls_card() {
		$slug    = InCalendar_Post_Types::slug();
		$page_id = (int) incalendar_get_setting( 'calendar_page' );
		$pages   = get_pages( array( 'post_status' => 'publish' ) );
		$home    = trailingslashit( home_url( '/' ) );
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-urls-title">
			<h3 class="incalendar-panel__title" id="incalendar-urls-title"><?php esc_html_e( 'Where the calendar lives', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'inCalendar shows the calendar on a page of its own, between your theme\'s header and footer. Choose a page of the site instead to design around it: put the inCalendar block, or the shortcode, on that page with whatever else you want, and inCalendar sends its own address there.', 'incalendar' ); ?></p>
			<div class="incalendar-fields">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_calendar_page"><?php esc_html_e( 'Calendar page', 'incalendar' ); ?></label>
					<select class="incalendar-input" id="incalendar_calendar_page" name="<?php echo esc_attr( self::OPTION . '[calendar_page]' ); ?>" aria-describedby="incalendar_calendar_page-hint">
						<option value="0" <?php selected( 0, $page_id ); ?>>
							<?php
							/* translators: %s: the calendar's address, for example /events/. */
							echo esc_html( sprintf( __( 'inCalendar\'s own page at /%s/', 'incalendar' ), $slug ) );
							?>
						</option>
						<?php foreach ( $pages as $page ) : ?>
							<option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( $page->ID, $page_id ); ?>><?php echo esc_html( get_the_title( $page ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="incalendar-field__hint" id="incalendar_calendar_page-hint"><?php esc_html_e( 'With a page chosen, every "All events" link, the search and the month and day navigation go to it, and the address below redirects there. If the page is unpublished or deleted, inCalendar\'s own page comes back by itself.', 'incalendar' ); ?></p>
				</div>
			</div>
			<div class="incalendar-fields">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_archive_slug"><?php esc_html_e( 'Calendar address', 'incalendar' ); ?></label>
					<input type="text" class="incalendar-input incalendar-input--code" id="incalendar_archive_slug" name="<?php echo esc_attr( self::OPTION . '[archive_slug]' ); ?>" value="<?php echo esc_attr( $slug ); ?>" autocomplete="off" spellcheck="false" pattern="[a-z0-9\-\/]+" aria-describedby="incalendar_archive_slug-hint">
					<p class="incalendar-field__hint" id="incalendar_archive_slug-hint">
						<?php
						$calendar = $home . InCalendar_Post_Types::base_path( $slug );
						/* translators: 1: the calendar's address, 2: the address of an event, 3: the address of event categories. */
						echo esc_html( sprintf( __( 'Lowercase letters, digits and hyphens. The calendar answers at %1$s, each event at %2$s and the categories at %3$s. If you change it, the old addresses keep working: they redirect to the new ones.', 'incalendar' ), $calendar . '/', $calendar . '/name/', $calendar . '/category/…' ) );
						?>
					</p>
				</div>
			</div>
			<div class="incalendar-fields incalendar-fields--columns">
				<?php foreach ( self::place_fields() as $post_type => $field ) : ?>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="<?php echo esc_attr( $field['id'] ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
						<input type="text" class="incalendar-input incalendar-input--code" id="<?php echo esc_attr( $field['id'] ); ?>" name="<?php echo esc_attr( self::OPTION . '[' . $field['key'] . ']' ); ?>" value="<?php echo esc_attr( InCalendar_Post_Types::place_slug( $post_type ) ); ?>" autocomplete="off" spellcheck="false" pattern="[a-z0-9\-\/]+" aria-describedby="<?php echo esc_attr( $field['id'] . '-hint' ); ?>">
						<p class="incalendar-field__hint" id="<?php echo esc_attr( $field['id'] . '-hint' ); ?>"><?php echo esc_html( sprintf( $field['hint'], $home . InCalendar_Post_Types::place_path( $post_type, 'name' ) . '/' ) ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
			<?php
			// A venue's or an organizer's address another plugin answers first: its pages show "Page not found".
			foreach ( self::place_fields() as $post_type => $field ) {
				$rule = InCalendar_Post_Types::address_taken_by( $post_type );
				if ( '' !== $rule ) {
					self::alert(
						'warning',
						'<p>' . sprintf(
							esc_html( $field['taken'] ),
							'<code>' . esc_html( $home . InCalendar_Post_Types::place_path( $post_type, '…' ) . '/' ) . '</code>',
							'<code>' . esc_html( $rule ) . '</code>'
						) . '</p>',
						false
					);
				}
			}

			// A page with the base's address, with pages under it: the base's rule answers their addresses first.
			foreach ( self::place_fields() as $post_type => $field ) {
				$parent = self::page_hiding_under( InCalendar_Post_Types::place_slug( $post_type ) );
				if ( $parent ) {
					self::alert(
						'warning',
						'<p>' . esc_html( sprintf( $field['hides'], get_the_title( $parent ), $home . InCalendar_Post_Types::place_path( $post_type, '…' ) . '/' ) ) . '</p>',
						false
					);
				}
			}

			// What would go wrong with these values, said next to the fields they are about.
			if ( $page_id && ! InCalendar_Views::calendar_page() ) {
				self::alert( 'warning', '<p>' . esc_html__( 'The chosen page is no longer published, so inCalendar shows the calendar on its own page until another page is chosen.', 'incalendar' ) . '</p>', false );
			} elseif ( $page_id && ! InCalendar_Views::page_has_calendar( $page_id ) ) {
				self::alert( 'warning', '<p>' . esc_html__( 'The chosen page has neither the inCalendar block nor the [incalendar] shortcode, so it shows no calendar yet. Add one of them to the page.', 'incalendar' ) . '</p>', false );
			} elseif ( ! $page_id ) {
				$taken = get_page_by_path( $slug );
				if ( $taken && 'publish' === $taken->post_status ) {
					self::alert(
						'warning',
						'<p>' . esc_html(
							sprintf(
								/* translators: 1: page title, 2: the calendar's address. */
								__( 'The page "%1$s" has the same address as the calendar, %2$s, and the calendar takes precedence over it: that page cannot be reached. Choose it as the calendar page above, or change one of the two addresses.', 'incalendar' ),
								get_the_title( $taken ),
								$home . InCalendar_Post_Types::base_path( $slug ) . '/'
							)
						) . '</p>',
						false
					);
				}
			}
			?>
		</section>
		<?php
	}

	/**
	 * The two address fields of the URLs card, the venues' and the organizers', with
	 * their words.
	 *
	 * @return array By post type: 'key' (the setting), 'id', 'label', 'hint' (one %s, an
	 *               address) and 'taken' (the warning, %1$s the address, %2$s the rule).
	 */
	private static function place_fields() {
		return array(
			InCalendar_Post_Types::VENUE     => array(
				'key'   => 'venue_slug',
				'id'    => 'incalendar_venue_slug',
				'label' => __( 'Venue address', 'incalendar' ),
				/* translators: %s: the address of a venue, for example https://example.org/venue/name/. */
				'hint'  => __( 'Each venue answers at %s. If you change it, the old addresses keep working: they redirect to the new ones.', 'incalendar' ),
				/* translators: 1: the address of inCalendar's venues, 2: the rewrite rule that answers it first. */
				'taken' => __( 'Another plugin answers %1$s before inCalendar, so inCalendar\'s venue pages show its page or “Page not found”. Choose another venue address, for example “venues”. The rule that answers first: %2$s', 'incalendar' ),
				/* translators: 1: a page's title, 2: the address of inCalendar's venues. */
				'hides' => __( 'The pages under the page "%1$s" cannot be reached: the venues\' address, %2$s, answers theirs first. Choose another venue address, or move those pages.', 'incalendar' ),
			),
			InCalendar_Post_Types::ORGANIZER => array(
				'key'   => 'organizer_slug',
				'id'    => 'incalendar_organizer_slug',
				'label' => __( 'Organizer address', 'incalendar' ),
				/* translators: %s: the address of an organizer, for example https://example.org/organizer/name/. */
				'hint'  => __( 'Each organizer answers at %s. If you change it, the old addresses keep working: they redirect to the new ones.', 'incalendar' ),
				/* translators: 1: the address of inCalendar's organizers, 2: the rewrite rule that answers it first. */
				'taken' => __( 'Another plugin answers %1$s before inCalendar, so inCalendar\'s organizer pages show its page or “Page not found”. Choose another organizer address, for example “organizers”. The rule that answers first: %2$s', 'incalendar' ),
				/* translators: 1: a page's title, 2: the address of inCalendar's organizers. */
				'hides' => __( 'The pages under the page "%1$s" cannot be reached: the organizers\' address, %2$s, answers theirs first. Choose another organizer address, or move those pages.', 'incalendar' ),
			),
		);
	}

	/**
	 * The published page whose address is a base of the venues or the organizers, when
	 * published pages sit under it: the base's rewrite rule answers their addresses
	 * before the pages' own, so they show "Page not found". The page itself still
	 * answers, as nothing of inCalendar's has the base alone.
	 *
	 * @param string $slug The base, as the settings store it.
	 * @return WP_Post|null The page, or null when no page is hidden.
	 */
	private static function page_hiding_under( $slug ) {
		$page = get_page_by_path( $slug );
		if ( ! $page || 'publish' !== $page->post_status ) {
			return null;
		}
		$under = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_parent'    => $page->ID,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		return $under ? $page : null;
	}

	/**
	 * The Data card: what happens to the stored events and registrations when the plugin is
	 * deleted. The hint lists what uninstall.php removes, and nothing else.
	 */
	private static function render_data_card() {
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-data-title">
			<h3 class="incalendar-panel__title" id="incalendar-data-title"><?php esc_html_e( 'Data', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Deactivating the plugin never removes anything. This applies only when inCalendar is deleted from the Plugins screen.', 'incalendar' ); ?></p>
			<fieldset class="incalendar-fieldset">
				<legend class="incalendar-field__label"><?php esc_html_e( 'On uninstall', 'incalendar' ); ?></legend>
				<label class="incalendar-check" for="incalendar_delete_data">
					<input type="checkbox" id="incalendar_delete_data" name="<?php echo esc_attr( self::OPTION . '[delete_data]' ); ?>" value="1" <?php checked( (bool) incalendar_get_setting( 'delete_data' ) ); ?> aria-describedby="incalendar_delete_data-hint">
					<span><?php esc_html_e( 'Delete all inCalendar data when the plugin is deleted', 'incalendar' ); ?></span>
				</label>
				<p class="incalendar-field__hint" id="incalendar_delete_data-hint"><?php esc_html_e( 'Events, venues, organizers, the terms of the categories, the occurrences table, the registrations with their seat counts, attendees and emails, the imports\' history, and inCalendar\'s settings. Leave it unchecked to keep them if you remove the plugin temporarily.', 'incalendar' ); ?></p>
			</fieldset>
		</section>
		<?php
	}

	/**
	 * The Maps card, first on the Maps tab: "Show maps", the switch for everything inCalendar sends to
	 * OpenStreetMap (InCalendar_Geo::on()). A hidden 0 comes before the box, so the form always posts
	 * the key and an unticked box saves 0; sanitize() keeps what is stored for a save without it.
	 */
	private static function render_maps_card() {
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-maps-switch-title">
			<h3 class="incalendar-panel__title" id="incalendar-maps-switch-title"><?php esc_html_e( 'Maps', 'incalendar' ); ?></h3>
			<fieldset class="incalendar-fieldset">
				<legend class="incalendar-field__label"><?php esc_html_e( 'Maps', 'incalendar' ); ?></legend>
				<input type="hidden" name="<?php echo esc_attr( self::OPTION . '[maps]' ); ?>" value="0">
				<label class="incalendar-check" for="incalendar_maps">
					<input type="checkbox" id="incalendar_maps" name="<?php echo esc_attr( self::OPTION . '[maps]' ); ?>" value="1" <?php checked( InCalendar_Geo::on() ); ?> aria-describedby="incalendar_maps-hint">
					<span><?php esc_html_e( 'Show maps', 'incalendar' ); ?></span>
				</label>
				<p class="incalendar-field__hint" id="incalendar_maps-hint"><?php esc_html_e( 'Off until you turn it on. With maps on, event and venue pages show a map from OpenStreetMap, which receives each visitor\'s IP address, and your site sends each venue\'s address to OpenStreetMap to place it. With maps off, inCalendar contacts neither: no map is shown and no address is looked up.', 'incalendar' ); ?></p>
			</fieldset>
		</section>
		<?php
	}

	/**
	 * The Map coordinates card of the Maps tab: how many venues lack map coordinates, and the
	 * button that looks them up. The card sits in the settings form, so the
	 * button submits a form of its own, printed after the settings form (render()), as
	 * the Clear log button does: forms are never nested. With maps off, a line says no
	 * address is looked up, in place of the count, the button and the pill.
	 */
	private static function render_venues_card() {
		$on      = InCalendar_Geo::on();
		$missing = $on ? count( InCalendar_Geo::venues_missing_coords() ) : 0;
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-venues-title">
			<div class="incalendar-panel__head">
				<div class="incalendar-panel__name">
					<h3 class="incalendar-panel__title" id="incalendar-venues-title"><?php esc_html_e( 'Map coordinates', 'incalendar' ); ?></h3>
				</div>
				<?php
				// No pill with maps off: nothing about the coordinates needs attention then.
				if ( $on && $missing ) {
					self::render_pill( 'attention', __( 'Needs attention', 'incalendar' ) );
				} elseif ( $on ) {
					self::render_pill( 'connected', __( 'Complete', 'incalendar' ) );
				}
				?>
			</div>
			<?php if ( $on ) : ?>
				<?php // With maps off no page shows a map: the card says only that no address is looked up. ?>
				<p class="incalendar-panel__intro"><?php esc_html_e( 'Event and venue pages show a map when the venue has coordinates. Locating looks up each venue\'s address on OpenStreetMap and saves the coordinates the maps use, and the map draws them; a venue without an address shows no map until you add one or type its coordinates.', 'incalendar' ); ?></p>
			<?php endif; ?>
			<?php if ( ! $on ) : ?>
				<p class="incalendar-panel__state"><?php esc_html_e( 'Maps are off: no address is looked up.', 'incalendar' ); ?></p>
			<?php elseif ( $missing ) : ?>
				<p class="incalendar-panel__state">
					<?php
					printf(
						/* translators: %d: number of venues without coordinates */
						esc_html( _n( '%d venue has no map coordinates yet.', '%d venues have no map coordinates yet.', $missing, 'incalendar' ) ),
						absint( $missing )
					);
					?>
				</p>
				<div class="incalendar-fields">
					<div class="incalendar-fields__actions">
						<button type="submit" form="incalendar-form-geocode" class="incalendar-button incalendar-button--primary" data-incalendar-busy="<?php esc_attr_e( 'Locating…', 'incalendar' ); ?>" aria-describedby="incalendar-venues-hint"><?php esc_html_e( 'Locate venues now', 'incalendar' ); ?></button>
					</div>
					<p class="incalendar-fields__note" id="incalendar-venues-hint"><?php esc_html_e( 'Venues are located in the background a few minutes after they are saved, at most four a minute. This button looks up the rest now, one per second, for up to 20 seconds, and leaves what is left to the background. Venues that cannot be located are named in the support log, under Events → Settings → Support; enter their latitude and longitude on the venue by hand.', 'incalendar' ); ?></p>
				</div>
			<?php else : ?>
				<p class="incalendar-panel__state"><?php esc_html_e( 'All venues have map coordinates.', 'incalendar' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The Registration card: when the form says how many seats are left, the notice of
	 * each registration and its extra address, the spam protection, and when
	 * registrations are anonymized. Saved with the settings form: it holds no form.
	 */
	private static function render_registration_card() {
		$providers  = InCalendar_Spam::providers();
		$provider   = InCalendar_Spam::provider();
		$no_akismet = 'akismet' === $provider && ! InCalendar_Spam::akismet_available();
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-registration-title">
			<h3 class="incalendar-panel__title" id="incalendar-registration-title"><?php esc_html_e( 'Registrations', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'For every event that takes registrations. Each event sets its own capacity, seats per registration and closing time in its Registration panel.', 'incalendar' ); ?></p>

			<h4 class="incalendar-panel__group"><?php esc_html_e( 'The form', 'incalendar' ); ?></h4>
			<div class="incalendar-fields">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_registration_seats_left"><?php esc_html_e( 'Show “N seats left” at or below', 'incalendar' ); ?></label>
					<input type="number" class="incalendar-input incalendar-input--short" id="incalendar_registration_seats_left" name="<?php echo esc_attr( self::OPTION . '[registration_seats_left]' ); ?>" value="<?php echo esc_attr( (int) incalendar_get_setting( 'registration_seats_left' ) ); ?>" min="0" max="999" step="1" inputmode="numeric" aria-describedby="incalendar_registration_seats_left-hint">
					<p class="incalendar-field__hint" id="incalendar_registration_seats_left-hint"><?php esc_html_e( 'A date with this many seats left, or fewer, says how many next to it. 0 never says it.', 'incalendar' ); ?></p>
				</div>
			</div>

			<h4 class="incalendar-panel__group"><?php esc_html_e( 'Emails', 'incalendar' ); ?></h4>
			<fieldset class="incalendar-fieldset">
				<legend class="incalendar-field__label"><?php esc_html_e( 'Notices', 'incalendar' ); ?></legend>
				<label class="incalendar-check" for="incalendar_registration_notice">
					<input type="checkbox" id="incalendar_registration_notice" name="<?php echo esc_attr( self::OPTION . '[registration_notice]' ); ?>" value="1" <?php checked( (bool) incalendar_get_setting( 'registration_notice' ) ); ?> aria-describedby="incalendar_registration_notice-hint">
					<span><?php esc_html_e( 'Email a notice of each registration', 'incalendar' ); ?></span>
				</label>
				<p class="incalendar-field__hint" id="incalendar_registration_notice-hint">
					<?php
					printf(
						/* translators: %s: the site's admin email address. */
						esc_html__( 'And of each cancellation, with the names, the seats and a link to the attendees. It goes to the event\'s organizer when the organizer is published with an email, else to the site\'s admin email, %s.', 'incalendar' ),
						esc_html( (string) get_option( 'admin_email', '' ) )
					);
					?>
				</p>
			</fieldset>
			<div class="incalendar-fields incalendar-fields--columns">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_registration_notice_to"><?php esc_html_e( 'Also send the notices to', 'incalendar' ); ?></label>
					<input type="email" class="incalendar-input" id="incalendar_registration_notice_to" name="<?php echo esc_attr( self::OPTION . '[registration_notice_to]' ); ?>" value="<?php echo esc_attr( (string) incalendar_get_setting( 'registration_notice_to' ) ); ?>" autocomplete="email" spellcheck="false" aria-describedby="incalendar_registration_notice_to-hint">
					<p class="incalendar-field__hint" id="incalendar_registration_notice_to-hint"><?php esc_html_e( 'One more address, for example the person at the door. Leave it empty for none.', 'incalendar' ); ?></p>
				</div>
			</div>

			<h4 class="incalendar-panel__group"><?php esc_html_e( 'Spam and privacy', 'incalendar' ); ?></h4>
			<div class="incalendar-fields incalendar-fields--columns">
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_registration_spam"><?php esc_html_e( 'Spam protection', 'incalendar' ); ?></label>
					<select class="incalendar-input" id="incalendar_registration_spam" name="<?php echo esc_attr( self::OPTION . '[registration_spam]' ); ?>" aria-describedby="<?php echo esc_attr( 'incalendar_registration_spam-hint' . ( $no_akismet ? ' incalendar_registration_spam-note' : '' ) ); ?>">
						<?php foreach ( $providers as $key => $info ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>><?php echo esc_html( isset( $info['label'] ) ? $info['label'] : $key ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="incalendar-field__hint" id="incalendar_registration_spam-hint"><?php esc_html_e( 'Every registration also meets a field hidden from people and a limit of five per network in ten minutes. A registration held as spam takes no seat and waits under Events → Attendees, in the Spam view.', 'incalendar' ); ?></p>
					<?php if ( $no_akismet ) : ?>
						<p class="incalendar-field__hint" id="incalendar_registration_spam-note"><?php esc_html_e( 'Akismet is not active with a key on this site, so registrations get the built-in protection only.', 'incalendar' ); ?></p>
					<?php endif; ?>
				</div>
				<div class="incalendar-field">
					<label class="incalendar-field__label" for="incalendar_registration_anonymize_months"><?php esc_html_e( 'Anonymize registrations this many months after the event', 'incalendar' ); ?></label>
					<input type="number" class="incalendar-input incalendar-input--short" id="incalendar_registration_anonymize_months" name="<?php echo esc_attr( self::OPTION . '[registration_anonymize_months]' ); ?>" value="<?php echo esc_attr( (int) incalendar_get_setting( 'registration_anonymize_months' ) ); ?>" min="0" max="120" step="1" inputmode="numeric" aria-describedby="incalendar_registration_anonymize_months-hint">
					<p class="incalendar-field__hint" id="incalendar_registration_anonymize_months-hint"><?php esc_html_e( '0 keeps them. An anonymized registration keeps its seats and its date; its names read "Deleted" and its emails are removed. A registration\'s IP address and browser details are removed after 30 days whatever this says.', 'incalendar' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * The Shortcodes card: ready-made shortcodes with Copy buttons.
	 */
	private static function render_shortcodes_card() {
		$rows = array(
			'default' => array( __( 'Calendar in the default view', 'incalendar' ), '[incalendar]' ),
			'month'   => array( __( 'Month view', 'incalendar' ), '[incalendar view="month"]' ),
			'day'     => array( __( 'Day view', 'incalendar' ), '[incalendar view="day"]' ),
			'list'    => array( __( 'List of 20 events', 'incalendar' ), '[incalendar view="list" count="20"]' ),
		);

		/**
		 * Filters the rows of the "Add to a page" card.
		 *
		 * @param array $rows Row by key: array( label, shortcode ).
		 */
		$rows = (array) apply_filters( 'incalendar_shortcode_rows', $rows );
		// A row of another shape (not an array, or without a label and a shortcode that are plain values) is skipped.
		$rows = array_filter(
			$rows,
			function ( $row ) {
				return is_array( $row ) && isset( $row[0], $row[1] ) && is_scalar( $row[0] ) && is_scalar( $row[1] );
			}
		);
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-shortcodes-title">
			<h3 class="incalendar-panel__title" id="incalendar-shortcodes-title"><?php esc_html_e( 'Shortcodes', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Copy one into any page or post. The view can be list, month or day, and count sets how many events the list shows; the Shortcode reference below lists every attribute. In the block editor, use the inCalendar block instead; the Event details block shows one event\'s date, venue and organizer.', 'incalendar' ); ?></p>
			<div class="incalendar-fields">
				<?php foreach ( $rows as $key => $row ) : ?>
					<?php $input_id = 'incalendar-shortcode-' . $key; ?>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $row[0] ); ?></label>
						<div class="incalendar-code-row">
							<input type="text" class="incalendar-input incalendar-input--code" id="<?php echo esc_attr( $input_id ); ?>" value="<?php echo esc_attr( $row[1] ); ?>" readonly spellcheck="false" data-incalendar-select>
							<?php /* translators: %s: name of the shortcode, for example "Month view". */ ?>
							<button type="button" class="incalendar-button incalendar-button--secondary" data-incalendar-copy="<?php echo esc_attr( $input_id ); ?>" data-incalendar-done="<?php esc_attr_e( 'Copied', 'incalendar' ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Copy shortcode: %s', 'incalendar' ), $row[0] ) ); ?>" hidden><?php esc_html_e( 'Copy', 'incalendar' ); ?></button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="screen-reader-text" role="status" data-incalendar-copy-status="<?php esc_attr_e( 'Shortcode copied.', 'incalendar' ); ?>"></p>
			<p class="incalendar-fields__note">
				<?php
				printf(
					/* translators: %s: the calendar's address, for example https://example.org/events/ */
					esc_html__( 'The calendar also answers at %s, as set under Display.', 'incalendar' ),
					'<a href="' . esc_url( InCalendar_Views::calendar_url() ) . '">' . esc_html( InCalendar_Views::calendar_url() ) . '</a>'
				);
				?>
			</p>
		</section>
		<?php
	}

	/**
	 * Values as they stand in the reference table: each in a code element, separated by commas.
	 *
	 * @param array $values Plain values.
	 * @return string Escaped HTML.
	 */
	private static function reference_codes( array $values ) {
		return implode(
			', ',
			array_map(
				static function ( $value ) {
					return '<code>' . esc_html( (string) $value ) . '</code>';
				},
				$values
			)
		);
	}

	/**
	 * A range of whole numbers as it stands in the reference table.
	 *
	 * @param int $low  Smallest.
	 * @param int $high Largest.
	 * @return string Escaped HTML.
	 */
	private static function reference_range( $low, $high ) {
		/* translators: 1: smallest number, 2: largest number, both already in code elements. */
		return sprintf( esc_html__( 'Whole numbers, %1$s to %2$s', 'incalendar' ), '<code>' . (int) $low . '</code>', '<code>' . (int) $high . '</code>' );
	}

	/**
	 * A default that comes from the Calendar card of the Display tab, with the value saved there now.
	 *
	 * @param string $setting The setting, as the Calendar card names it.
	 * @param mixed  $value   The saved value.
	 * @return string Escaped HTML.
	 */
	private static function reference_site_default( $setting, $value ) {
		/* translators: 1: the setting's name on the Display tab, for example "Default view"; 2: the value saved there now, in a code element. */
		return sprintf( esc_html__( 'The site\'s %1$s, now %2$s', 'incalendar' ), esc_html( $setting ), '<code>' . esc_html( (string) $value ) . '</code>' );
	}

	/**
	 * Every attribute of the [incalendar] shortcode, in one table: its values, its default,
	 * what it does and where the inCalendar block offers it. The values come from
	 * what the shortcode checks against (InCalendar_Views::views() and the count's bounds) and the
	 * defaults from the settings it reads, so the table says what it really accepts.
	 */
	private static function render_shortcode_reference() {
		$rows     = array(
			'view'  => array(
				self::reference_codes( InCalendar_Views::views() ),
				self::reference_site_default( __( 'Default view', 'incalendar' ), InCalendar_Views::sanitize_view( incalendar_get_setting( 'default_view' ) ) ),
				__( 'The view the calendar opens in: a list of the upcoming events, a month grid or one day. Visitors switch to the others from the calendar.', 'incalendar' ),
				__( 'Calendar: View. A block always sets its view, and a new block opens the list whatever the site\'s default.', 'incalendar' ),
			),
			'count' => array(
				self::reference_range( InCalendar_Views::COUNT_MIN, InCalendar_Views::COUNT_MAX ),
				self::reference_site_default( __( 'Events per page', 'incalendar' ), (int) incalendar_get_setting( 'per_page' ) ),
				__( 'How many events a page of the list shows; more are reached through the pagination. A number outside the range is brought into it, and anything else counts as the smallest. The month and the day views show every event.', 'incalendar' ),
				__( 'Not offered: a block lists the site\'s Events per page.', 'incalendar' ),
			),
		);
		$title_id = 'incalendar-reference-calendar';
		?>
		<section class="incalendar-panel incalendar-reference" aria-labelledby="incalendar-reference-title">
			<h3 class="incalendar-panel__title" id="incalendar-reference-title"><?php esc_html_e( 'Shortcode reference', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Every attribute the shortcode takes, the values it accepts and its default. A value it does not know is ignored and the default is used. The block editor\'s inCalendar block offers the same options, where the last column says. A calendar of one category, venue or organizer is the page\'s own and the block\'s "Only the events of the page\'s term" and "Only the events of the page\'s venue or organizer" options, not a shortcode attribute.', 'incalendar' ); ?></p>
			<?php /* translators: %s: the shortcode, in a code element. */ ?>
			<h4 class="incalendar-reference__title" id="<?php echo esc_attr( $title_id ); ?>"><?php printf( esc_html__( 'The calendar: %s', 'incalendar' ), '<code>[incalendar]</code>' ); ?></h4>
			<?php // A focusable region, so a keyboard can scroll the table sideways when the screen is narrow. ?>
			<div class="incalendar-table-wrap" role="region" aria-labelledby="<?php echo esc_attr( $title_id ); ?>" tabindex="0">
				<table class="incalendar-table" aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Attribute', 'incalendar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Values', 'incalendar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Default', 'incalendar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What it does', 'incalendar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'In the block', 'incalendar' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $attribute => $row ) : ?>
							<tr>
								<th scope="row"><code><?php echo esc_html( $attribute ); ?></code></th>
								<td><?php echo $row[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?></td>
								<td><?php echo $row[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?></td>
								<td><?php echo esc_html( $row[2] ); ?></td>
								<td><?php echo esc_html( $row[3] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/* ----------------------------------------------------------------- page */

	/**
	 * The settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$add_event = '';
		if ( current_user_can( 'edit_posts' ) ) {
			$add_event = sprintf(
				'<a class="incalendar-button incalendar-button--accent" href="%1$s">%2$s</a>',
				esc_url( admin_url( 'post-new.php?post_type=' . InCalendar_Post_Types::EVENT ) ),
				esc_html__( 'Add event', 'incalendar' )
			);
		}
		?>
		<div class="wrap incalendar-admin">
			<?php
			/* translators: %s: the plugin's author. */
			self::render_header( sprintf( __( 'Events, venues and calendars for your site · by %s', 'incalendar' ), InCalendar_Brand::AUTHOR ), null, $add_event );
			?>

			<div class="incalendar-admin__body">
				<?php
				self::render_notices();
				self::render_tablist();
				?>
				<?php // The script announces here that a request is on its way. ?>
				<p class="screen-reader-text" role="status" data-incalendar-busy-status></p>

				<?php // One settings form wraps the panels with settings; the other panels hold their own forms. ?>
				<form class="incalendar-settings" action="options.php" method="post">
					<?php settings_fields( self::GROUP ); ?>

					<?php self::open_tabpanel( 'display' ); ?>
						<div class="incalendar-grid">
							<?php
							self::render_calendar_card();
							self::render_search_card();
							self::render_urls_card();
							self::render_data_card();
							?>
						</div>
					<?php self::panel_end( 'display' ); ?>
					</section>

					<?php self::open_tabpanel( 'customization' ); ?>
						<?php self::render_colors_card(); ?>
					<?php self::panel_end( 'customization' ); ?>
					</section>

					<?php self::open_tabpanel( 'taxonomies' ); ?>
						<?php self::render_filter_bar_card(); ?>
					<?php self::panel_end( 'taxonomies' ); ?>
					</section>

					<?php self::open_tabpanel( 'venues' ); ?>
						<?php self::render_maps_card(); ?>
						<?php self::render_venues_card(); ?>
					<?php self::panel_end( 'venues' ); ?>
					</section>

					<?php self::open_tabpanel( 'registration' ); ?>
						<?php self::render_registration_card(); ?>
					<?php self::panel_end( 'registration' ); ?>
					</section>

					<?php self::render_added_panels( true ); ?>

					<div class="incalendar-settings__footer">
						<button type="submit" id="incalendar-save" class="incalendar-button incalendar-button--primary" data-incalendar-busy="<?php esc_attr_e( 'Saving…', 'incalendar' ); ?>"><?php esc_html_e( 'Save changes', 'incalendar' ); ?></button>
						<?php // The script says here when a field differs from what is saved, and asks before an action would discard it. ?>
						<p class="incalendar-settings__dirty" role="status" data-incalendar-dirty="<?php esc_attr_e( 'Unsaved changes', 'incalendar' ); ?>" data-incalendar-leave="<?php esc_attr_e( 'You have unsaved changes. Continue without saving them?', 'incalendar' ); ?>"></p>
					</div>
				</form>

				<?php // The panels of added tabs that are not form tabs: after the form, before inCalendar's panels that are not either. ?>
				<?php self::render_added_panels( false ); ?>

				<?php // "Locate venues now", in the Maps panel of the settings form, submits this form: no form is nested. ?>
				<form id="incalendar-form-geocode" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
					<input type="hidden" name="action" value="incalendar_geocode_venues">
					<?php wp_nonce_field( 'incalendar_geocode_venues' ); ?>
				</form>

				<?php self::open_tabpanel( 'add-to-a-page' ); ?>
					<?php self::render_shortcodes_card(); ?>
					<?php self::render_shortcode_reference(); ?>
				<?php self::panel_end( 'add-to-a-page' ); ?>
				</section>

				<?php self::open_tabpanel( 'support' ); ?>
					<?php InCalendar_Support::render(); ?>
				<?php self::panel_end( 'support' ); ?>
				</section>

				<?php
				/**
				 * Fires at the end of the settings page, after the tab panels.
				 *
				 * Kept for code that added content to the page this way. What it prints is
				 * shown below the tabs on every tab.
				 */
				do_action( 'incalendar_settings_after' );
				?>
			</div>
		</div>
		<?php
	}
}
