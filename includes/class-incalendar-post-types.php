<?php
/**
 * The post types and taxonomies.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers events, venues, organizers, and event taxonomies.
 *
 * The address of the calendar comes from Events → Settings (slug(), with the
 * default inCalendar always had); the categories and each event live under it.
 * Venues and organizers answer under addresses of their own, also from the
 * settings (place_slug()), venue and organizer by default.
 * While the calendar lives on a page of the site, the events archive is not
 * registered, and a rewrite rule sends its old address to that page
 * (InCalendar_Theme::redirect_archive()). Addresses the calendar had before keep
 * answering with a redirect (InCalendar_Theme::redirect_old_slugs()), and so do the
 * bases venues and organizers had (redirect_old_place_slugs()).
 *
 * None of these addresses takes the permalinks' front (news/ in /news/%postname%/),
 * as The Events Calendar's do not: the calendar answers at /events/ whatever the
 * blog's address. Sites that had the earlier plugin had them under the front;
 * they leave it on the first wp-admin request after the update, with the rewrite
 * rules rebuilt in the same request (without_front()), and the addresses with the
 * front redirect to the same ones without it (redirect_from_front()).
 *
 * Besides Event Categories and the tags, events may have taxonomies an add-on
 * registers: it registers them on incalendar_register_taxonomies, with their archives
 * under the calendar's address, and lists them through incalendar_event_taxonomies
 * (event_taxonomies()), so they show wherever the categories do and can be offered
 * in the calendar's filter bar (filter_taxonomies()).
 */
class InCalendar_Post_Types {

	const EVENT     = 'incalendar_event';
	const VENUE     = 'incalendar_venue';
	const ORGANIZER = 'incalendar_organizer';
	const CATEGORY  = 'incalendar_category';
	const TAG       = 'post_tag'; // Reuse core tags on events, like most event plugins do.

	const DEFAULT_SLUG = 'events';

	/**
	 * Where each venue and each organizer answers by default: /venue/{name}/ and
	 * /organizer/{name}/.
	 */
	const DEFAULT_VENUE_SLUG     = 'venue';
	const DEFAULT_ORGANIZER_SLUG = 'organizer';

	/**
	 * What the first segment of a venue's or an organizer's address may not be:
	 * WordPress's own folders and the words of its own addresses, whose rules come
	 * before inCalendar's or which the server answers itself.
	 */
	const RESERVED_BASES = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'page', 'comments', 'search', 'author', 'embed', 'attachment', 'trackback', 'category', 'tag', 'type' );

	/**
	 * The name in the address a rule is checked with, when no venue or organizer is
	 * at hand: rules take any name (address_taken_by()).
	 */
	const SAMPLE_NAME = 'incalendar-sample';

	/**
	 * Option that lists the addresses venues and organizers had before, newest last, by
	 * post type, so they keep answering (redirect_old_place_slugs()).
	 */
	const PLACE_SLUG_HISTORY = 'incalendar_place_slug_history';

	/**
	 * Option set once inCalendar's addresses leave the permalinks' front out (without_front()).
	 */
	const FRONT_OPTION = 'incalendar_without_front';

	/**
	 * What the slug of a new taxonomy of events an add-on registers may not be: as
	 * incalendar_{slug} it would be the query variable of one of the calendar's parameters
	 * (InCalendar_Views, InCalendar_Ical, InCalendar_Theme::REDIRECT_VAR) or of registration's
	 * (InCalendar_Registration and InCalendar_Registration_Page), and WordPress would read that
	 * parameter as the taxonomy.
	 */
	const PARAMETER_SLUGS = array( 'base', 'calendar', 'count', 'day', 'default_view', 'ical', 'ical_event', 'month', 'page', 'place', 'q', 'register_error', 'registered', 'registration', 'scope', 'term', 'view' );

	/**
	 * Adds the hooks: the switch away from the permalinks' front, the registration, and
	 * the redirects from the addresses with the front and from the bases venues and
	 * organizers had before.
	 */
	public static function init() {
		// Before the registration, so the addresses and the rules rebuilt on wp_loaded agree.
		add_action( 'init', array( __CLASS__, 'leave_front' ), 1 );
		add_action( 'init', array( __CLASS__, 'register' ) );
		// Before redirect_canonical() (10) guesses a page for the old address of an event.
		add_action( 'template_redirect', array( __CLASS__, 'redirect_from_front' ), 9 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old_place_slugs' ) );
	}

	/**
	 * Admin menu icon as an SVG data URI, with a dashicon fallback if the
	 * asset ever goes missing.
	 *
	 * @return string
	 */
	protected static function menu_icon() {
		$svg = file_get_contents( INCALENDAR_DIR . 'assets/icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local plugin file.
		return $svg ? 'data:image/svg+xml;base64,' . base64_encode( $svg ) : 'dashicons-calendar-alt'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the menu icon's data URI, the form add_menu_page() asks for.
	}

	/**
	 * A URL slug as the settings store it: lowercase letters, digits and hyphens,
	 * in one or more segments. Anything else falls back to the default.
	 *
	 * @param mixed  $slug    Value to clean.
	 * @param string $default Slug to use when nothing valid is left.
	 * @return string
	 */
	public static function sanitize_slug( $slug, $default ) {
		$segments = array();
		foreach ( explode( '/', strtolower( trim( (string) $slug ) ) ) as $segment ) {
			$segment = sanitize_title_with_dashes( $segment );
			if ( '' !== $segment ) {
				$segments[] = $segment;
			}
		}

		return $segments ? implode( '/', $segments ) : $default;
	}

	/**
	 * The slug the addresses are built from: the calendar at /{slug}/, its categories
	 * at /{slug}/category/… and each event at /{slug}/{name}/.
	 *
	 * @return string
	 */
	public static function slug() {
		return self::sanitize_slug( incalendar_get_setting( 'archive_slug' ), self::DEFAULT_SLUG );
	}

	/**
	 * The base of a venue's or an organizer's address, as the settings store it:
	 * /{base}/{name}/.
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER.
	 * @return string
	 */
	public static function place_slug( $post_type ) {
		if ( self::ORGANIZER === $post_type ) {
			return self::sanitize_slug( incalendar_get_setting( 'organizer_slug' ), self::DEFAULT_ORGANIZER_SLUG );
		}

		return self::sanitize_slug( incalendar_get_setting( 'venue_slug' ), self::DEFAULT_VENUE_SLUG );
	}

	/**
	 * Whether inCalendar's addresses leave the permalinks' front out: always on a site that
	 * installs inCalendar new; on a site that had the earlier plugin, from the first wp-admin
	 * request after the update on (leave_front()). Until then the site keeps the addresses
	 * it had, which its rewrite rules answer.
	 *
	 * @return bool
	 */
	public static function without_front() {
		return (bool) get_option( self::FRONT_OPTION );
	}

	/**
	 * Leaves the permalinks' front out of inCalendar's addresses, once, on a wp-admin request:
	 * the same request goes on to wp_loaded, where the rewrite rules are rebuilt for the new
	 * addresses (InCalendar_Install::maybe_flush_rewrites(), which runs there on any request, its
	 * version raised for it), so the links and the rules change together and no visitor meets
	 * an address the rules do not answer. Action init, before the registration.
	 */
	public static function leave_front() {
		if ( is_admin() && ! self::without_front() ) {
			update_option( self::FRONT_OPTION, 1 );
		}
	}

	/**
	 * WordPress's own root of every address, when the permalinks go through index.php
	 * (/index.php/%postname%/): index.php/; '' otherwise.
	 *
	 * @return string
	 */
	public static function root() {
		global $wp_rewrite;
		$root = ( is_object( $wp_rewrite ) && isset( $wp_rewrite->root ) ) ? trim( (string) $wp_rewrite->root, '/' ) : '';

		return '' !== $root ? $root . '/' : '';
	}

	/**
	 * The permalinks' front, the part of the posts' addresses before their tags: news in
	 * /news/%postname%/, '' in /%postname%/ or /%year%/%postname%/, and without the root.
	 *
	 * @return string
	 */
	public static function site_front() {
		global $wp_rewrite;
		$front = ( is_object( $wp_rewrite ) && isset( $wp_rewrite->front ) ) ? trim( (string) $wp_rewrite->front, '/' ) : '';
		$root  = trim( self::root(), '/' );
		if ( '' !== $root && ( $front === $root || 0 === strpos( $front . '/', $root . '/' ) ) ) {
			$front = trim( substr( $front, strlen( $root ) ), '/' );
		}

		return $front;
	}

	/**
	 * The path an address base takes, relative to the site, as WordPress builds the
	 * permalinks of a post type registered with it: after the root, or after the
	 * permalinks' front while the site keeps it (without_front()).
	 *
	 * @param string $base A base, as sanitize_slug() returns it.
	 * @return string For example events, index.php/events, or news/events on a site that keeps the front.
	 */
	public static function base_path( $base ) {
		global $wp_rewrite;
		$lead = '';
		if ( is_object( $wp_rewrite ) ) {
			$key  = self::without_front() ? 'root' : 'front';
			$lead = isset( $wp_rewrite->$key ) ? trim( (string) $wp_rewrite->$key, '/' ) : '';
		}

		return ( '' !== $lead ? $lead . '/' : '' ) . $base;
	}

	/**
	 * The path of a venue's or an organizer's page, relative to the site, as its rewrite
	 * rules match it: the base (base_path()), then the name.
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER; with a base,
	 *                          also InCalendar_Post_Types::EVENT.
	 * @param string $name      The name, or what stands for it.
	 * @param string $base      The base; empty for the one of the settings.
	 * @return string For example venue/town-hall.
	 */
	public static function place_path( $post_type, $name, $base = '' ) {
		$base = '' !== $base ? $base : self::place_slug( $post_type );

		return self::base_path( $base ) . '/' . $name;
	}

	/**
	 * Whether two address bases would share addresses: the same, or one a segment
	 * prefix of the other (events and events/venue), as their rules would then take
	 * each other's.
	 *
	 * @param string $one A base, as sanitize_slug() returns it.
	 * @param string $two Another.
	 * @return bool
	 */
	public static function slugs_overlap( $one, $two ) {
		$one = trim( (string) $one, '/' ) . '/';
		$two = trim( (string) $two, '/' ) . '/';

		return 0 === strpos( $one, $two ) || 0 === strpos( $two, $one );
	}

	/**
	 * Whether another rewrite rule answers the addresses of inCalendar's venues or
	 * organizers before inCalendar's own: the first rule, in the order WordPress tries
	 * them, that matches /{base}/{name}/ and does not ask for inCalendar's post type. A
	 * page's rule is skipped, as WordPress skips it when no page has the address. Plain
	 * permalinks have no rules, and nothing takes the address.
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER.
	 * @return string The query the rule asks for, for example index.php?tribe_venue=$matches[1];
	 *                '' when inCalendar's own rule answers, or no rule matches.
	 */
	public static function address_taken_by( $post_type ) {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules ) {
			return '';
		}

		// The path WordPress matches against the rules, as WP::parse_request() does, with the same delimiter.
		$path = self::place_path( $post_type, self::SAMPLE_NAME );
		foreach ( $rules as $match => $query ) {
			if ( 1 !== preg_match( '#^' . $match . '#', $path ) ) {
				continue;
			}
			$query = (string) $query;
			if ( false !== strpos( $query, 'pagename=' ) ) {
				continue;
			}

			return 1 === preg_match( '/[?&]' . preg_quote( $post_type, '/' ) . '=/', $query ) ? '' : $query;
		}

		return '';
	}

	/**
	 * Notes that the venues or the organizers moved from one address base to another,
	 * so the old addresses keep answering. The new base is no longer "old", should it
	 * come back.
	 *
	 * @param string $post_type InCalendar_Post_Types::VENUE or InCalendar_Post_Types::ORGANIZER.
	 * @param string $old       The base they had.
	 * @param string $new       The base they have now.
	 */
	public static function remember_place_slug( $post_type, $old, $new ) {
		$all     = (array) get_option( self::PLACE_SLUG_HISTORY, array() );
		$history = isset( $all[ $post_type ] ) ? array_values( array_filter( (array) $all[ $post_type ], 'is_string' ) ) : array();
		$history = array_diff( $history, array( $new, $old ) );
		$history[] = $old;

		// The ten most recent are plenty, as for the calendar's address.
		$all[ $post_type ] = array_slice( array_values( $history ), -10 );
		update_option( self::PLACE_SLUG_HISTORY, $all, false );
	}

	/**
	 * The length of the longest address base in use now that a path is under: the
	 * calendar's, the venues' or the organizers', as place_path() builds them; 0 when
	 * the path is under none. The redirects from the
	 * old bases, this class's and the calendar's (InCalendar_Theme::redirect_old_slugs()),
	 * leave such a path alone: the base in use keeps the address from any old base as
	 * long or shorter, whichever post type had that one, since a name it lacks sent on
	 * could be sent back, and on and on. The one exception is a name the post type that
	 * had the old base still answers (answers()): its page is where the visitor goes.
	 *
	 * @param string $path The request's path relative to the site, without the slashes around it.
	 * @return int
	 */
	public static function longest_current_base( $path ) {
		$longest = 0;
		foreach ( array( self::EVENT => self::slug(), self::VENUE => self::place_slug( self::VENUE ), self::ORGANIZER => self::place_slug( self::ORGANIZER ) ) as $post_type => $slug ) {
			$prefix = self::place_path( $post_type, '', $slug );
			if ( 0 === strpos( $path . '/', $prefix ) ) {
				$longest = max( $longest, strlen( $prefix ) );
			}
		}

		return $longest;
	}

	/**
	 * Whether a post type answers a name at its current base: a published post of
	 * the type with that name, whose page its rewrite rule serves, so a redirect there
	 * ends in a page and never comes back. One name only: a page number after it, or
	 * anything else, is left to the rule of the longest base.
	 *
	 * @param string $post_type InCalendar_Post_Types::EVENT, VENUE or ORGANIZER.
	 * @param string $rest      What follows the base in the address, for example town-hall.
	 * @return bool
	 */
	public static function answers( $post_type, $rest ) {
		if ( '' === $rest || false !== strpos( $rest, '/' ) ) {
			return false;
		}
		// The post type alone: with one type, WordPress looks among the attachments too.
		$post = get_page_by_path( $rest, OBJECT, array( $post_type ) );

		return $post && 'publish' === get_post_status( $post );
	}

	/**
	 * The request's address, as the server gives it (REQUEST_URI: the path and the query), unslashed
	 * and sanitized as a URL before anything parses it, redirects with it or writes it back. The one
	 * place inCalendar reads it.
	 *
	 * @return string '' when the server gives none, or when it is no URL.
	 */
	public static function request_uri() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		return esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	}

	/**
	 * A request for a venue or an organizer at an address base it had before is sent to
	 * the same name at the current base. Only a request nothing else answered is looked
	 * at, so an old base another plugin answers, as The Events Calendar Pro answers
	 * /venue/, keeps its pages, and the ones it does not have come here. Where a request
	 * is under several bases, the longest decides: one in use now, the calendar's
	 * included, as long or longer, leaves it alone, whichever post type had it before
	 * (longest_current_base()), unless that post type still has the name: the venues
	 * and the organizers may trade bases, and /venue/town-hall/ then goes to the venue.
	 */
	public static function redirect_old_place_slugs() {
		if ( ! is_404() ) {
			return;
		}

		$all = (array) get_option( self::PLACE_SLUG_HISTORY, array() );
		if ( ! $all ) {
			return;
		}

		$request = self::request_uri();
		$path    = (string) wp_parse_url( $request, PHP_URL_PATH );
		$query   = (string) wp_parse_url( $request, PHP_URL_QUERY );

		// The path relative to the site, in case WordPress lives in a folder.
		$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = trim( $path, '/' );

		// The longest old base, longer than any in use now that the address is under, sends the
		// visitor on: moved from places to places/halls, then to halls, /places/halls/town-hall/
		// goes to /halls/town-hall/. A name the post type still has goes to its page whatever
		// base is in use: that page answers, so the visitor never comes back here.
		$longest = self::longest_current_base( $path );
		$target  = '';
		foreach ( array( self::VENUE, self::ORGANIZER ) as $post_type ) {
			$history = isset( $all[ $post_type ] ) ? array_filter( (array) $all[ $post_type ], 'is_string' ) : array();
			foreach ( $history as $old ) {
				// The old addresses are matched as the current ones are built; one with the
				// permalinks' front left behind comes here without it (redirect_from_front()).
				$prefix = self::place_path( $post_type, '', $old );
				if ( '' === $old || 0 !== strpos( $path, $prefix ) ) {
					continue;
				}
				$rest = trim( substr( $path, strlen( $prefix ) ), '/' );
				if ( '' === $rest || ( strlen( $prefix ) <= $longest && ! self::answers( $post_type, $rest ) ) ) {
					continue;
				}
				$longest = strlen( $prefix );
				$target  = self::place_path( $post_type, $rest );
			}
		}

		if ( '' !== $target ) {
			wp_safe_redirect( home_url( '/' . $target . '/' ) . ( '' !== $query ? '?' . $query : '' ), 301 );
			exit;
		}
	}

	/**
	 * A request that no rule answered, at an address with the permalinks' front, is sent
	 * to the same address without it, where inCalendar answers now (front_redirect_target()):
	 * /news/events/gala/ goes to /events/gala/, with the query string. Only once the site
	 * has left the front (without_front()).
	 */
	public static function redirect_from_front() {
		if ( ! is_404() || ! self::without_front() || '' === self::site_front() ) {
			return;
		}

		$request = self::request_uri();
		$path    = (string) wp_parse_url( $request, PHP_URL_PATH );
		$query   = (string) wp_parse_url( $request, PHP_URL_QUERY );

		// The path relative to the site, in case WordPress lives in a folder, and after its root.
		$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = trim( $path, '/' );
		$root = trim( self::root(), '/' );
		if ( '' !== $root && ( $path === $root || 0 === strpos( $path, $root . '/' ) ) ) {
			$path = trim( substr( $path, strlen( $root ) ), '/' );
		}

		$target = self::front_redirect_target( $path );
		if ( '' !== $target ) {
			wp_safe_redirect( $target . ( '' !== $query ? ( false === strpos( $target, '?' ) ? '?' : '&' ) . $query : '' ), 301 );
			exit;
		}
	}

	/**
	 * Where an address with the permalinks' front goes, once inCalendar's addresses leave it
	 * out: the same address without the front, when inCalendar answers there. The longest
	 * base the rest is under decides, among the calendar's, the venues' and the organizers'
	 * in use: the calendar itself, an event, a venue or an organizer published with the
	 * name, a page of the calendar, or a term of the event categories or of a taxonomy an
	 * add-on registers that exists. Under a base one of them had before, it goes on without the
	 * front, and the redirect from that base takes it from there. Anything else under the
	 * front, the blog's own addresses among them, is left alone. Each redirect drops a part
	 * of the path, so none comes back.
	 *
	 * Public so the tests reach it.
	 *
	 * @param string $path The request's path relative to the site, after the root, without the slashes around it.
	 * @return string The address to send the visitor to, or '' for none.
	 */
	public static function front_redirect_target( $path ) {
		$front = self::site_front();
		if ( '' === $front || ! self::without_front() || 0 !== strpos( $path . '/', $front . '/' ) ) {
			return '';
		}
		$rest = trim( substr( $path, strlen( $front ) ), '/' );
		if ( '' === $rest ) {
			return '';
		}

		$bases = array(
			array( self::EVENT, self::slug(), true ),
			array( self::VENUE, self::place_slug( self::VENUE ), true ),
			array( self::ORGANIZER, self::place_slug( self::ORGANIZER ), true ),
		);
		foreach ( (array) get_option( InCalendar_Theme::SLUG_HISTORY, array() ) as $old ) {
			if ( is_string( $old ) && '' !== $old ) {
				$bases[] = array( self::EVENT, $old, false );
			}
		}
		foreach ( (array) get_option( self::PLACE_SLUG_HISTORY, array() ) as $post_type => $olds ) {
			foreach ( (array) $olds as $old ) {
				if ( is_string( $old ) && '' !== $old ) {
					$bases[] = array( (string) $post_type, $old, false );
				}
			}
		}
		$match = null;
		foreach ( $bases as $candidate ) {
			$under = $rest === $candidate[1] || 0 === strpos( $rest, $candidate[1] . '/' );
			if ( $under && ( ! $match || strlen( $candidate[1] ) > strlen( $match[1] ) || ( strlen( $candidate[1] ) === strlen( $match[1] ) && $candidate[2] && ! $match[2] ) ) ) {
				$match = $candidate;
			}
		}
		if ( ! $match ) {
			return '';
		}

		list( $post_type, $base, $current ) = $match;
		$url = home_url( '/' . self::root() . $rest . '/' );
		if ( ! $current ) {
			return $url;
		}

		$tail     = trim( substr( $rest, strlen( $base ) ), '/' );
		$segments = '' === $tail ? array() : explode( '/', $tail );
		if ( self::EVENT === $post_type ) {
			if ( ! $segments ) {
				return InCalendar_Views::calendar_url();
			}
			if ( 'page' === $segments[0] ) {
				return InCalendar_Views::calendar_page() ? InCalendar_Views::calendar_url() : $url;
			}
			$taxonomies = array( 'category' => self::CATEGORY );
			foreach ( self::event_taxonomies() as $taxonomy => $info ) {
				if ( ! $info['builtin'] && ! isset( $taxonomies[ $info['slug'] ] ) ) {
					$taxonomies[ $info['slug'] ] = $taxonomy;
				}
			}
			if ( isset( $taxonomies[ $segments[0] ] ) && count( $segments ) > 1 ) {
				// The term is the last segment before a page number or a feed: events/category/arts/kids/page/2.
				$terms = array_slice( $segments, 1 );
				foreach ( array( 'page', 'feed' ) as $stop ) {
					$at = array_search( $stop, $terms, true );
					if ( false !== $at ) {
						$terms = array_slice( $terms, 0, $at );
					}
				}
				$term = $terms ? get_term_by( 'slug', (string) end( $terms ), $taxonomies[ $segments[0] ] ) : false;

				return $term ? $url : '';
			}
		}

		return $segments && self::answers( $post_type, $segments[0] ) ? $url : '';
	}

	/* ----------------------------------------------------------- taxonomies */

	/**
	 * Whether a taxonomy slug would turn one of the calendar's parameters into a
	 * taxonomy's query variable: one of PARAMETER_SLUGS, or any slug starting with
	 * tax_, the family of the filter bar's parameters (incalendar_tax_{taxonomy},
	 * incalendar_tax_venue).
	 *
	 * @param string $slug A taxonomy's slug: lowercase letters, digits and hyphens.
	 * @return bool
	 */
	public static function is_parameter_slug( $slug ) {
		$slug = (string) $slug;

		return in_array( $slug, self::PARAMETER_SLUGS, true ) || 0 === strpos( $slug, 'tax_' );
	}

	/**
	 * Every taxonomy events carry: the categories first, then those an add-on lists
	 * (incalendar_event_taxonomies), then the tags.
	 *
	 * @return array By taxonomy name: 'taxonomy', 'singular', 'plural', 'hierarchical' (bool), 'builtin' (bool), 'slug'.
	 */
	public static function event_taxonomies() {
		$builtin = array(
			self::CATEGORY => array(
				'taxonomy'     => self::CATEGORY,
				'slug'         => 'category',
				'singular'     => __( 'Event Category', 'incalendar' ),
				'plural'       => __( 'Event Categories', 'incalendar' ),
				'hierarchical' => true,
			),
			self::TAG      => array(
				'taxonomy'     => self::TAG,
				'slug'         => 'tag',
				'singular'     => __( 'Tag', 'incalendar' ),
				'plural'       => __( 'Tags', 'incalendar' ),
				'hierarchical' => false,
			),
		);

		/**
		 * Filters the taxonomies events have: an add-on adds those it registers.
		 *
		 * @param array $taxonomies By taxonomy name, each 'taxonomy', 'slug', 'singular', 'plural' and
		 *                          'hierarchical'. The category and the tag.
		 */
		$answer = apply_filters( 'incalendar_event_taxonomies', $builtin );

		$all = array( self::CATEGORY => $builtin[ self::CATEGORY ] + array( 'builtin' => true ) );
		foreach ( is_array( $answer ) ? $answer : array() as $name => $info ) {
			if ( self::CATEGORY === $name || self::TAG === $name || ! self::valid_taxonomy( $name, $info ) ) {
				continue;
			}
			$all[ $name ] = array(
				'taxonomy'     => $name,
				'slug'         => $info['slug'],
				'singular'     => $info['singular'],
				'plural'       => $info['plural'],
				'hierarchical' => $info['hierarchical'],
				'builtin'      => false,
			);
		}
		$all[ self::TAG ] = $builtin[ self::TAG ] + array( 'builtin' => true );

		return $all;
	}

	/**
	 * Whether an entry of incalendar_event_taxonomies is one events can have: its key is its taxonomy's
	 * name, which starts incalendar_, is 32 characters at most and is left as it is by sanitize_key(); its
	 * slug and its two names are non-empty strings, its kind a bool; and WordPress has the taxonomy.
	 *
	 * @param mixed $name The entry's key.
	 * @param mixed $info The entry.
	 * @return bool
	 */
	private static function valid_taxonomy( $name, $info ) {
		if ( ! is_string( $name ) || 0 !== strpos( $name, 'incalendar_' ) || strlen( $name ) > 32 || sanitize_key( $name ) !== $name ) {
			return false;
		}
		if ( ! is_array( $info ) || ! isset( $info['taxonomy'], $info['hierarchical'] ) || $name !== $info['taxonomy'] || ! is_bool( $info['hierarchical'] ) ) {
			return false;
		}
		foreach ( array( 'slug', 'singular', 'plural' ) as $key ) {
			if ( ! isset( $info[ $key ] ) || ! is_string( $info[ $key ] ) || '' === $info[ $key ] ) {
				return false;
			}
		}

		return taxonomy_exists( $name );
	}

	/**
	 * The taxonomies whose terms have inCalendar's page, the calendar limited to the
	 * term: the event categories and the taxonomies an add-on registers. The tags are
	 * shared with posts, and their pages stay the theme's.
	 *
	 * @return string[] Taxonomy names, in the order of event_taxonomies().
	 */
	public static function term_page_taxonomies() {
		return array_values( array_diff( array_keys( self::event_taxonomies() ), array( self::TAG ) ) );
	}

	/**
	 * The taxonomies the calendar's filter bar offers, in the order of event_taxonomies().
	 *
	 * @return string[] Taxonomy names.
	 */
	public static function filter_taxonomies() {
		$chosen = array_map( 'strval', (array) incalendar_get_setting( 'filter_taxonomies' ) );

		return array_values( array_intersect( array_keys( self::event_taxonomies() ), $chosen ) );
	}

	/**
	 * Registers the event taxonomies, then the post types: events under the calendar's
	 * address, venues and organizers under bases of their own (place_slug()).
	 */
	public static function register() {
		$slug = self::slug();
		$page = InCalendar_Views::calendar_page();
		// None of inCalendar's addresses takes the permalinks' front (/news/ in /news/%postname%/),
		// once the site has left it (without_front()).
		$with_front = ! self::without_front();

		// The taxonomies' slugs (events/category, events/{an add-on's}) nest under the
		// post type's slug (events); WordPress requires the taxonomies to be
		// registered FIRST so their rewrite rules outrank the post type's,
		// otherwise /events/category/{term} can 404.
		register_taxonomy(
			self::CATEGORY,
			self::EVENT,
			array(
				'labels'       => array(
					'name'          => __( 'Event Categories', 'incalendar' ),
					'singular_name' => __( 'Event Category', 'incalendar' ),
				),
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => $slug . '/category', 'with_front' => $with_front ),
				'show_in_rest' => true,
			)
		);

		/**
		 * Fires when the event taxonomies are registered, after the event categories and before the
		 * event post type: where an add-on registers its own taxonomies of events, so their rewrite
		 * rules come before the post type's.
		 *
		 * @param string $base       The calendar's address (slug()), under which their archives go.
		 * @param bool   $with_front Whether inCalendar's addresses still take the permalinks' front.
		 */
		do_action( 'incalendar_register_taxonomies', $slug, $with_front );

		register_post_type(
			self::EVENT,
			array(
				'labels'       => array(
					'name'          => __( 'Events', 'incalendar' ),
					'singular_name' => __( 'Event', 'incalendar' ),
					'add_new_item'  => __( 'Add New Event', 'incalendar' ),
					'edit_item'     => __( 'Edit Event', 'incalendar' ),
					'not_found'     => __( 'No events found.', 'incalendar' ),
				),
				'public'       => true,
				'menu_icon'    => self::menu_icon(),
				'menu_position'=> 25,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields', 'revisions' ),
				// The archive is inCalendar's own calendar page, unless a page of the site is the calendar.
				'has_archive'  => $page ? false : $slug,
				'rewrite'      => array( 'slug' => $slug, 'with_front' => $with_front ),
				'show_in_rest' => true,
				'taxonomies'   => array( self::TAG ),
				// New events open with the details box built from its parts, each a block
				// that shows meta the Event panel of the sidebar edits.
				'template'     => InCalendar_Blocks::layout(),
			)
		);

		if ( $page ) {
			// The old archive address keeps answering: it redirects to the chosen page.
			add_rewrite_rule( '^' . preg_quote( $slug, '#' ) . '/?$', 'index.php?' . InCalendar_Theme::REDIRECT_VAR . '=1', 'top' );
		}

		register_post_type(
			self::VENUE,
			array(
				'labels'       => array(
					'name'          => __( 'Venues', 'incalendar' ),
					'singular_name' => __( 'Venue', 'incalendar' ),
				),
				'public'       => true,
				'show_in_menu' => 'edit.php?post_type=' . self::EVENT,
				'supports'     => array( 'title', 'editor', 'thumbnail', 'custom-fields' ),
				'rewrite'      => array( 'slug' => self::place_slug( self::VENUE ), 'with_front' => $with_front ),
				'show_in_rest' => true,
			)
		);

		register_post_type(
			self::ORGANIZER,
			array(
				'labels'       => array(
					'name'          => __( 'Organizers', 'incalendar' ),
					'singular_name' => __( 'Organizer', 'incalendar' ),
				),
				'public'       => true,
				'show_in_menu' => 'edit.php?post_type=' . self::EVENT,
				'supports'     => array( 'title', 'editor', 'thumbnail', 'custom-fields' ),
				'rewrite'      => array( 'slug' => self::place_slug( self::ORGANIZER ), 'with_front' => $with_front ),
				'show_in_rest' => true,
			)
		);

		register_taxonomy_for_object_type( self::TAG, self::EVENT );
	}
}
