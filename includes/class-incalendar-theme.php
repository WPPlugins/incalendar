<?php
/**
 * The front-end pages of events, venues, organizers and categories.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end pages for events, venues, organizers and event categories.
 *
 * Single events and the events archive get inCalendar's own templates: on classic
 * themes through template_include, on block themes through the block templates
 * registered with WordPress 6.7 and later. That keeps the theme's blog chrome
 * (sharing, related posts, the publish date) off event pages, while the theme's
 * header and footer stay. A theme overrides them with a copy in its incalendar/
 * folder, or with its own single-incalendar_event.php or archive-incalendar_event.php.
 *
 * When Events → Settings names a page of the site as the calendar, the archive
 * is turned off and its address redirects to that page.
 *
 * The page of a venue or an organizer shows its name, its image, its details and
 * its description, then the calendar limited to it, without the theme's post meta:
 * on classic themes through templates/single-venue.php and single-organizer.php,
 * on block themes through a block template each, registered with WordPress 6.7 and
 * later, whatever incalendar_use_templates says. A theme's own template for the post type
 * wins, and then the content brings the details and the upcoming events, as before.
 * The page of a term of the event categories or of a taxonomy an add-on registers
 * shows the term's name, description and child terms above the calendar limited to
 * the term: on classic themes through templates/taxonomy-event-category.php, on
 * block themes through a block template per taxonomy, registered with WordPress
 * 6.7 and later.
 */
class InCalendar_Theme {

	/**
	 * Query variable set by the rewrite rule of the old archive address while the calendar lives on a page.
	 */
	const REDIRECT_VAR = 'incalendar_calendar';

	/**
	 * Option that lists the addresses the calendar had before, newest last, so they keep answering.
	 */
	const SLUG_HISTORY = 'incalendar_slug_history';

	/**
	 * Whether inCalendar's classic template of a venue or an organizer, or a theme's copy
	 * of it, serves the page: it shows the details and the calendar itself (template()).
	 *
	 * @var bool
	 */
	private static $place_template = false;

	/**
	 * The template template() chose for a venue or an organizer, inCalendar's or a
	 * theme's copy: template_served() checks it is the one WordPress includes.
	 *
	 * @var string
	 */
	private static $place_template_file = '';

	/**
	 * Adds the hooks: the content of venues and organizers, the classic templates of
	 * events, terms, venues and organizers, the old addresses' redirects, the listings'
	 * queries, the block templates, and the calendar page changed or deleted.
	 */
	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'venue_content' ) );
		add_filter( 'the_content', array( __CLASS__, 'organizer_content' ) );
		add_filter( 'template_include', array( __CLASS__, 'template' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_served' ), PHP_INT_MAX );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'request', array( __CLASS__, 'legacy_venue_request' ) );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_archive' ) );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old_slugs' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'trim_archive_query' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'listed_main_query' ) );
		add_filter( 'posts_where', array( __CLASS__, 'listed_where' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'register_block_templates' ) );
		add_action( 'init', array( __CLASS__, 'register_term_templates' ) );
		add_action( 'init', array( __CLASS__, 'register_place_templates' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'calendar_page_changed' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'calendar_page_deleted' ) );
	}

	/**
	 * The chosen calendar page was published, unpublished or trashed: the archive
	 * comes or goes with it, so the rewrite rules are built again on wp_loaded of
	 * the next request, whichever it is (InCalendar_Install::maybe_flush_rewrites()).
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public static function calendar_page_changed( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || ! $post || 'page' !== $post->post_type ) {
			return;
		}
		if ( (int) $post->ID === (int) incalendar_get_setting( 'calendar_page' ) ) {
			delete_option( 'incalendar_rewrite_version' );
		}
	}

	/**
	 * The chosen calendar page was deleted for good: same as above.
	 *
	 * @param int $post_id Deleted post ID.
	 */
	public static function calendar_page_deleted( $post_id ) {
		if ( (int) $post_id === (int) incalendar_get_setting( 'calendar_page' ) ) {
			delete_option( 'incalendar_rewrite_version' );
		}
	}

	/**
	 * Whether inCalendar serves its own templates for single events and the archive.
	 *
	 * @return bool
	 */
	public static function uses_templates() {
		/**
		 * Filters whether inCalendar serves its own single event and archive templates.
		 *
		 * Return false to leave both pages to the theme.
		 *
		 * @param bool $use Default true.
		 */
		return (bool) apply_filters( 'incalendar_use_templates', true );
	}

	/**
	 * Serves inCalendar's templates on classic themes: the single event, the events
	 * archive, the event-category archive, and the page of a venue and of an
	 * organizer. A template the theme named for the post type itself
	 * (single-incalendar_event.php, archive-incalendar_event.php, single-incalendar_venue.php,
	 * single-incalendar_organizer.php) wins; so does a copy in the theme's incalendar/
	 * folder, through InCalendar_Templates::locate(). The venue's and the organizer's
	 * templates, like the terms', do not depend on incalendar_use_templates.
	 *
	 * @param string $template Resolved template path.
	 * @return string
	 */
	public static function template( $template ) {
		if ( wp_is_block_theme() ) {
			return $template;
		}

		// The event categories and the taxonomies an add-on registers; the tags are shared with posts and stay the theme's.
		$taxonomies = array_diff( array_keys( InCalendar_Post_Types::event_taxonomies() ), array( InCalendar_Post_Types::TAG ) );
		if ( is_tax( $taxonomies ) ) {
			return self::own_template( 'taxonomy-event-category', $template );
		}

		foreach ( array( InCalendar_Post_Types::VENUE => 'single-venue', InCalendar_Post_Types::ORGANIZER => 'single-organizer' ) as $post_type => $name ) {
			if ( ! is_singular( $post_type ) ) {
				continue;
			}
			if ( false !== strpos( basename( (string) $template ), $post_type ) ) {
				return $template; // The theme's own, single-incalendar_venue.php: the content brings the details and the events.
			}
			$file                      = self::own_template( $name, $template );
			self::$place_template      = $file !== $template;
			self::$place_template_file = $file;

			return $file;
		}

		if ( ! self::uses_templates() || false !== strpos( basename( (string) $template ), InCalendar_Post_Types::EVENT ) ) {
			return $template;
		}

		if ( is_singular( InCalendar_Post_Types::EVENT ) ) {
			return self::own_template( 'single-event', $template );
		}

		if ( is_post_type_archive( InCalendar_Post_Types::EVENT ) ) {
			return self::own_template( 'archive-event', $template );
		}

		return $template;
	}

	/**
	 * Kept for code that hooked the 1.13 name.
	 *
	 * @param string $template Resolved template path.
	 * @return string
	 */
	public static function category_template( $template ) {
		return self::template( $template );
	}

	/**
	 * The plugin's (or the theme's copy of the plugin's) template, if it exists.
	 *
	 * @param string $name     Template name without extension.
	 * @param string $fallback The template WordPress resolved.
	 * @return string
	 */
	private static function own_template( $name, $fallback ) {
		$file = InCalendar_Templates::locate( $name );

		return ( $file && file_exists( $file ) ) ? $file : $fallback;
	}

	/**
	 * Registers the single event and archive templates for block themes, where
	 * WordPress 6.7 and later resolve plugin templates in the template hierarchy.
	 * The site editor can customize them; a theme's own templates win.
	 */
	public static function register_block_templates() {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() || ! self::uses_templates() ) {
			return;
		}

		register_block_template(
			'incalendar//single-' . InCalendar_Post_Types::EVENT,
			array(
				'title'       => __( 'Single event', 'incalendar' ),
				'description' => __( 'An event: its title, image and content with the event details, between the site header and footer.', 'incalendar' ),
				'post_types'  => array( InCalendar_Post_Types::EVENT ),
				'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
					. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">'
					. '<!-- wp:post-title {"level":1} /-->'
					. '<!-- wp:post-featured-image /-->'
					. '<!-- wp:post-content /-->'
					. '</main><!-- /wp:group -->'
					. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
			)
		);

		register_block_template(
			'incalendar//archive-' . InCalendar_Post_Types::EVENT,
			array(
				'title'       => __( 'Events archive', 'incalendar' ),
				'description' => __( 'The events calendar in its default view, between the site header and footer.', 'incalendar' ),
				// The calendar opens in the default view of Events → Settings, as on classic themes: the block's own default is the list.
				'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
					. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">'
					. '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . esc_html__( 'Events', 'incalendar' ) . '</h1><!-- /wp:heading -->'
					. '<!-- wp:incalendar/calendar ' . wp_json_encode( array( 'view' => InCalendar_Views::sanitize_view( incalendar_get_setting( 'default_view' ) ) ) ) . ' /-->'
					. '</main><!-- /wp:group -->'
					. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
			)
		);
	}

	/**
	 * Registers the page of the terms of the event categories and of the taxonomies an
	 * add-on registers for block themes, one template per taxonomy, where WordPress
	 * 6.7 and later resolve plugin templates in the template hierarchy: the term's
	 * name, description and child terms, then the calendar limited to the term, in
	 * the default view of Events → Settings. As templates/taxonomy-event-category.php
	 * on classic themes, they do not depend on incalendar_use_templates. The tags are shared
	 * with posts and stay the theme's. A theme's template for the taxonomy or for one
	 * term wins, and so does a copy saved in the site editor.
	 */
	public static function register_term_templates() {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return;
		}

		$info     = InCalendar_Post_Types::event_taxonomies();
		$calendar = wp_json_encode(
			array(
				'view'     => InCalendar_Views::sanitize_view( incalendar_get_setting( 'default_view' ) ),
				'pageTerm' => true,
			)
		);
		foreach ( InCalendar_Post_Types::term_page_taxonomies() as $taxonomy ) {
			if ( sanitize_key( $taxonomy ) !== $taxonomy ) {
				continue; // A name WordPress refuses for a template, from a slug with encoded characters (a name with accents): the theme's template serves its pages.
			}
			register_block_template(
				'incalendar//taxonomy-' . $taxonomy,
				array(
					/* translators: %s: the singular name of a taxonomy, for example "Event Category". */
					'title'       => sprintf( __( '%s archive', 'incalendar' ), $info[ $taxonomy ]['singular'] ),
					'description' => __( 'The page of one term: its name, description and child terms, then the calendar of its events, between the site header and footer.', 'incalendar' ),
					'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
						. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">'
						. '<!-- wp:query-title {"type":"archive","showPrefix":false} /-->'
						. '<!-- wp:term-description /-->'
						. '<!-- wp:incalendar/term-children /-->'
						. '<!-- wp:incalendar/calendar ' . $calendar . ' /-->'
						. '</main><!-- /wp:group -->'
						. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
				)
			);
		}
	}

	/**
	 * Registers the page of a venue and of an organizer for block themes, where
	 * WordPress 6.7 and later resolve plugin templates in the template hierarchy:
	 * the name, the featured image, the details (incalendar/place-details), the
	 * description, then the calendar limited to the venue or the organizer, in the
	 * default view of Events → Settings. Without the theme's post meta (author, date,
	 * categories). As the classic templates, they do not depend on incalendar_use_templates.
	 * A theme's own single-incalendar_venue (or single-incalendar_organizer) template wins, and so
	 * does a copy saved in the site editor.
	 */
	public static function register_place_templates() {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return;
		}

		$calendar  = wp_json_encode(
			array(
				'view'      => InCalendar_Views::sanitize_view( incalendar_get_setting( 'default_view' ) ),
				'pagePlace' => true,
			)
		);
		$templates = array(
			InCalendar_Post_Types::VENUE     => array(
				__( 'Single venue', 'incalendar' ),
				__( 'A venue: its name, image, address and map, and its description, then the calendar of its events, between the site header and footer.', 'incalendar' ),
			),
			InCalendar_Post_Types::ORGANIZER => array(
				__( 'Single organizer', 'incalendar' ),
				__( 'An organizer: its name, image, contact details and description, then the calendar of its events, between the site header and footer.', 'incalendar' ),
			),
		);
		foreach ( $templates as $post_type => $texts ) {
			register_block_template(
				'incalendar//single-' . $post_type,
				array(
					'title'       => $texts[0],
					'description' => $texts[1],
					'post_types'  => array( $post_type ),
					'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
						. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">'
						. '<!-- wp:post-title {"level":1} /-->'
						. '<!-- wp:post-featured-image /-->'
						. '<!-- wp:incalendar/place-details /-->'
						. '<!-- wp:post-content /-->'
						. '<!-- wp:incalendar/calendar ' . $calendar . ' /-->'
						. '</main><!-- /wp:group -->'
						. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
				)
			);
		}
	}

	/**
	 * Checks, after every plugin and the theme had their say on template_include, that
	 * the template template() chose for a venue or an organizer is the one WordPress
	 * includes. A theme builder on a classic theme (Elementor Pro, Divi, Beaver Themer)
	 * replaces it later with a template of its own, which prints the content: the
	 * content then brings the details and the upcoming events, as a theme's own
	 * template gets them.
	 *
	 * @param string $template The template WordPress will include.
	 * @return string The same.
	 */
	public static function template_served( $template ) {
		if ( self::$place_template && (string) $template !== self::$place_template_file ) {
			self::$place_template = false;
		}

		return $template;
	}

	/**
	 * Whether the page's template shows a part of a venue's or an organizer's page
	 * itself, so the content leaves it out: inCalendar's classic template, or a copy of
	 * it in the theme, shows both; a block template, the parts it has blocks for, in
	 * the template WordPress resolved (its own content, not its parts): the details
	 * block, and a calendar block that follows the page's venue or organizer.
	 *
	 * @param string $part 'details' or 'calendar'.
	 * @return bool
	 */
	public static function template_shows( $part ) {
		if ( self::$place_template ) {
			return true;
		}
		$content = isset( $GLOBALS['_wp_current_template_content'] ) ? (string) $GLOBALS['_wp_current_template_content'] : '';
		if ( 'calendar' === $part ) {
			return 1 === preg_match( '#<!-- wp:incalendar/calendar \{[^}]*"pagePlace":true#', $content );
		}

		return '' !== $content && has_block( 'incalendar/place-details', $content );
	}

	/**
	 * The query variable of the archive's redirect rule.
	 *
	 * @param string[] $vars Public query variables.
	 * @return string[]
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::REDIRECT_VAR;

		return $vars;
	}

	/**
	 * While the calendar lives on a page of the site, the archive's old address
	 * sends visitors and search engines there.
	 */
	public static function redirect_archive() {
		if ( ! get_query_var( self::REDIRECT_VAR ) ) {
			return;
		}

		$page = InCalendar_Views::calendar_page();
		if ( ! $page ) {
			return;
		}

		wp_safe_redirect( get_permalink( $page ), 301 );
		exit;
	}

	/**
	 * Notes that the calendar moved from one address to another, so the old one
	 * keeps answering. The new address is no longer "old", should it come back.
	 *
	 * @param string $old The slug the calendar had.
	 * @param string $new The slug it has now.
	 */
	public static function remember_slug( $old, $new ) {
		$history = array_values( array_filter( (array) get_option( self::SLUG_HISTORY, array() ), 'is_string' ) );
		$history = array_diff( $history, array( $new, $old ) );
		$history[] = $old;

		// The ten most recent are plenty: the list only grows while an address keeps changing.
		update_option( self::SLUG_HISTORY, array_slice( array_values( $history ), -10 ), false );
	}

	/**
	 * A request for the calendar, an event or a category at an address the
	 * calendar had before is sent to the same thing at the current address.
	 * Only a request nothing else answered is looked at. Where the address is under
	 * a venues' or organizers' base in use now, as long as the old address or longer,
	 * that base keeps it (InCalendar_Post_Types::longest_current_base()): the two redirects
	 * would otherwise send a name neither has back and forth, for good. An event that
	 * still has the name goes to its page, which answers; the calendar itself always
	 * goes to the calendar.
	 */
	public static function redirect_old_slugs() {
		if ( ! is_404() ) {
			return;
		}

		$history = array_values( array_filter( (array) get_option( self::SLUG_HISTORY, array() ), 'is_string' ) );
		if ( ! $history ) {
			return;
		}

		$request = InCalendar_Post_Types::request_uri();
		$path    = (string) wp_parse_url( $request, PHP_URL_PATH );
		$query   = (string) wp_parse_url( $request, PHP_URL_QUERY );

		// The path relative to the site, in case WordPress lives in a folder.
		$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = trim( $path, '/' );

		$current = InCalendar_Post_Types::slug();
		$longest = InCalendar_Post_Types::longest_current_base( $path );
		foreach ( $history as $old ) {
			if ( $old === $current || ( $path !== $old && 0 !== strpos( $path, $old . '/' ) ) ) {
				continue;
			}

			$rest = trim( substr( $path, strlen( $old ) ), '/' );
			if ( '' !== $rest && strlen( $old ) + 1 <= $longest && ! InCalendar_Post_Types::answers( InCalendar_Post_Types::EVENT, $rest ) ) {
				continue;
			}
			$target = home_url( '/' . $current . '/' . ( '' !== $rest ? $rest . '/' : '' ) );

			// The calendar itself may live on a page now.
			if ( '' === $rest ) {
				$target = InCalendar_Views::calendar_url();
			}
			if ( '' !== $query ) {
				$target .= '?' . $query;
			}

			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	/**
	 * A calendar address with the venue filter's earlier parameter is sent to
	 * the same calendar with the new one, before WordPress queries anything: the old
	 * name is the venue post type's query variable, so WordPress would look for a
	 * venue with that name. A venue's own address keeps answering: the one a rewrite
	 * rule matched, and ?incalendar_venue={slug} with plain permalinks.
	 *
	 * @param array $query_vars The request's query variables.
	 * @return array Unchanged, when the request is not redirected.
	 */
	public static function legacy_venue_request( $query_vars ) {
		$old = InCalendar_Views::LEGACY_VENUE_PARAM;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: an old address is sent to its new form.
		if ( is_admin() || isset( $query_vars['rest_route'] ) || ! isset( $_GET[ $old ] ) ) {
			return $query_vars;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return $query_vars;
		}
		$matched = ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->matched_query ) ) ? (string) $GLOBALS['wp']->matched_query : '';
		if ( false !== strpos( $matched, $old . '=' ) ) {
			return $query_vars; // The rewrite rule of a venue's own address.
		}

		$raw = map_deep( wp_unslash( $_GET[ $old ] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: only ids are kept, by legacy_venue_ids().
		$ids = self::legacy_venue_ids( $raw );
		if ( null === $ids ) {
			return $query_vars; // A slug: a venue's address with plain permalinks.
		}
		if ( is_string( $raw ) && get_page_by_path( trim( $raw ), OBJECT, array( InCalendar_Post_Types::VENUE ) ) ) {
			return $query_vars; // A venue whose slug is a number.
		}

		$uri = InCalendar_Post_Types::request_uri();
		wp_safe_redirect( self::legacy_venue_target( '' !== $uri ? $uri : '/', $ids ), 301 );
		exit;
	}

	/**
	 * The venue ids an old venue filter named: an array of ids, as the form posted
	 * them, or ids separated by commas, as the script and the links wrote them.
	 *
	 * @param mixed $raw The parameter's value, unslashed.
	 * @return int[]|null The ids above 0; null for anything else, such as a venue's slug.
	 */
	public static function legacy_venue_ids( $raw ) {
		if ( is_array( $raw ) ) {
			$ids = array_map( 'absint', array_filter( $raw, 'is_scalar' ) );
		} elseif ( is_string( $raw ) && preg_match( '/^\s*\d+(\s*,\s*\d+)*\s*$/', $raw ) ) {
			$ids = array_map( 'absint', explode( ',', $raw ) );
		} else {
			return null;
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Where an old venue filter address goes: the same address without the old
	 * parameter, in either form (PHP reads incalendar_venue[] under the same name), and
	 * with the new one, unless the address already has it.
	 *
	 * @param string $uri The request's address, as REQUEST_URI holds it, so a site in a folder keeps its path.
	 * @param int[]  $ids The venue ids.
	 * @return string
	 */
	public static function legacy_venue_target( $uri, array $ids ) {
		$target = remove_query_arg( InCalendar_Views::LEGACY_VENUE_PARAM, (string) $uri );
		$query  = array();
		wp_parse_str( (string) wp_parse_url( $target, PHP_URL_QUERY ), $query );
		if ( $ids && empty( $query[ InCalendar_Views::VENUE_PARAM ] ) ) {
			$target = add_query_arg( InCalendar_Views::VENUE_PARAM, implode( ',', array_map( 'absint', $ids ) ), $target );
		}

		return $target;
	}

	/**
	 * The archive page shows the calendar, which reads the occurrences table itself,
	 * so the archive's own posts query is kept to the minimum WordPress needs. Only
	 * while inCalendar's own archive template serves the page: a theme's archive and a
	 * feed list the posts of this query.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function trim_archive_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_post_type_archive( InCalendar_Post_Types::EVENT ) || ! self::uses_templates() ) {
			return;
		}
		if ( $query->is_feed() || ! self::serves_own_archive() ) {
			return;
		}

		$query->set( 'posts_per_page', 1 );
		$query->set( 'no_found_rows', true );
		$query->set( 'update_post_meta_cache', false );
		$query->set( 'update_post_term_cache', false );
	}

	/**
	 * Whether inCalendar's own archive template serves the events archive, as WordPress
	 * will choose it: on a classic theme, a theme's archive-incalendar_event.php wins over
	 * inCalendar's file (template()); on a block theme, the archive template WordPress
	 * resolves is inCalendar's while its source is 'plugin', which WordPress 6.7 and
	 * later give a registered template. A theme's own file says 'theme', and a copy
	 * saved in the site editor 'custom': either may loop over the posts.
	 *
	 * @return bool
	 */
	protected static function serves_own_archive() {
		$env = array(
			'templates'   => self::uses_templates(),
			'block_theme' => wp_is_block_theme(),
		);
		if ( $env['block_theme'] ) {
			$env['block_templates'] = function_exists( 'register_block_template' );
			$template               = $env['block_templates'] ? get_block_template( get_stylesheet() . '//archive-' . InCalendar_Post_Types::EVENT ) : null;
			$env['block_source']    = ( $template && isset( $template->source ) ) ? (string) $template->source : '';
		} else {
			$own               = (string) InCalendar_Templates::locate( 'archive-event' );
			$env['theme_file'] = (string) locate_template( array( 'archive-' . InCalendar_Post_Types::EVENT . '.php' ) );
			$env['own_file']   = '' !== $own && file_exists( $own );
		}

		return self::archive_is_own( $env );
	}

	/**
	 * What serves_own_archive() decides, from what it found, so it is tested apart
	 * from WordPress.
	 *
	 * @param array $env 'templates' (uses_templates()) and 'block_theme'; on a classic theme
	 *                   'theme_file' (the theme's archive-incalendar_event.php, or '') and 'own_file'
	 *                   (whether inCalendar's template exists); on a block theme 'block_templates'
	 *                   (whether WordPress registers plugin templates) and 'block_source' (the
	 *                   source of the archive template WordPress resolves, or '').
	 * @return bool
	 */
	public static function archive_is_own( array $env ) {
		$env = wp_parse_args(
			$env,
			array(
				'templates'       => false,
				'block_theme'     => false,
				'theme_file'      => '',
				'own_file'        => false,
				'block_templates' => false,
				'block_source'    => '',
			)
		);
		if ( ! $env['templates'] ) {
			return false;
		}
		if ( $env['block_theme'] ) {
			return $env['block_templates'] && 'plugin' === $env['block_source'];
		}

		return '' === $env['theme_file'] && $env['own_file'];
	}

	/**
	 * The main query of the events archive, of an event taxonomy's archive (the tags
	 * are the theme's) and of their feeds leaves out the events hidden from listings.
	 * Core search keeps them, as The Events Calendar does.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function listed_main_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || $query->is_search() ) {
			return;
		}
		$taxonomies = array_diff( array_keys( InCalendar_Post_Types::event_taxonomies() ), array( InCalendar_Post_Types::TAG ) );
		if ( $query->is_post_type_archive( InCalendar_Post_Types::EVENT ) || $query->is_tax( $taxonomies ) ) {
			$query->set( 'incalendar_listed', true );
		}
	}

	/**
	 * Adds the hidden-from-listings condition to a query listed_main_query() marked.
	 *
	 * @param string   $where The WHERE clause.
	 * @param WP_Query $query The query.
	 * @return string
	 */
	public static function listed_where( $where, $query ) {
		global $wpdb;
		if ( ! $query->get( 'incalendar_listed' ) ) {
			return $where;
		}

		return $where . ' AND ' . InCalendar_Query::listed_condition( $wpdb->posts . '.ID' );
	}

	/**
	 * Venue page: details box before the description, events list after it, unless the
	 * page's template shows them (template_shows()), as inCalendar's own do.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function venue_content( $content ) {
		if ( ! is_singular( InCalendar_Post_Types::VENUE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		// A password-protected venue shows its password form, which is its content here, and nothing else.
		if ( post_password_required( get_the_ID() ) ) {
			return $content;
		}

		$venue_id = get_the_ID();
		$details  = self::template_shows( 'details' ) ? '' : self::venue_details( $venue_id );
		$events   = self::template_shows( 'calendar' ) ? '' : self::events_section( InCalendar_Query::by_venue( $venue_id ), InCalendar_Query::by_venue( $venue_id, false, 10 ) );

		return $details . $content . $events;
	}

	/**
	 * The details box of a venue or an organizer, as its page shows it: a venue's
	 * address, phone, website and map; an organizer's phone, email and website. Nothing
	 * for any other post, or for one the visitor may not see (InCalendar_Views::place()):
	 * private, or waiting for its password.
	 *
	 * @param int $post_id The venue or the organizer.
	 * @return string
	 */
	public static function place_details( $post_id ) {
		$post_id = (int) $post_id;
		$place   = InCalendar_Views::place( $post_id );
		if ( ! $place || ! $place['open'] ) {
			return '';
		}

		return InCalendar_Post_Types::VENUE === get_post_type( $post_id ) ? self::venue_details( $post_id ) : self::organizer_details( $post_id );
	}

	/**
	 * A venue's details box, through the venue-details template: its address with a
	 * link to the map, its phone and website, and its map.
	 *
	 * @param int $venue_id The venue.
	 * @return string
	 */
	private static function venue_details( $venue_id ) {
		$rows = array();

		$address_parts = array_filter(
			array(
				get_post_meta( $venue_id, '_incalendar_venue_address', true ),
				get_post_meta( $venue_id, '_incalendar_venue_city', true ),
				get_post_meta( $venue_id, '_incalendar_venue_state', true ),
				get_post_meta( $venue_id, '_incalendar_venue_zip', true ),
				get_post_meta( $venue_id, '_incalendar_venue_country', true ),
			)
		);
		if ( $address_parts ) {
			$maps_url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( get_the_title( $venue_id ) . ', ' . implode( ', ', $address_parts ) );
			$rows['address'] = array(
				'label' => __( 'Address', 'incalendar' ),
				'value' => esc_html( implode( ', ', $address_parts ) )
					. ' <a class="incalendar-detail-map" href="' . esc_url( $maps_url ) . '" rel="noopener noreferrer" target="_blank">' . esc_html__( 'Map', 'incalendar' ) . ' ' . InCalendar_Views::icon( 'external' ) . '</a>',
			);
		}
		$phone = get_post_meta( $venue_id, '_incalendar_venue_phone', true );
		if ( $phone ) {
			$rows['phone'] = array(
				'label' => __( 'Phone', 'incalendar' ),
				'value' => '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>',
			);
		}
		$website = get_post_meta( $venue_id, '_incalendar_venue_website', true );
		if ( $website ) {
			$rows['website'] = array(
				'label' => __( 'Website', 'incalendar' ),
				'value' => '<a href="' . esc_url( $website ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( wp_parse_url( $website, PHP_URL_HOST ) ? wp_parse_url( $website, PHP_URL_HOST ) : $website ) . ' ' . InCalendar_Views::icon( 'external' ) . '</a>',
			);
		}

		return InCalendar_Templates::render(
			'venue-details',
			array(
				'venue_id' => $venue_id,
				'rows'     => $rows,
				'map'      => InCalendar_Views::map_html( $venue_id ),
			)
		);
	}

	/**
	 * Organizer page: contact box before the bio, events list after it, unless the
	 * page's template shows them (template_shows()), as inCalendar's own do.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function organizer_content( $content ) {
		if ( ! is_singular( InCalendar_Post_Types::ORGANIZER ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		// A password-protected organizer shows its password form, which is its content here, and nothing else.
		if ( post_password_required( get_the_ID() ) ) {
			return $content;
		}

		$org_id  = get_the_ID();
		$details = self::template_shows( 'details' ) ? '' : self::organizer_details( $org_id );
		$events  = self::template_shows( 'calendar' ) ? '' : self::events_section( InCalendar_Query::by_organizer( $org_id ), InCalendar_Query::by_organizer( $org_id, false, 10 ) );

		return $details . $content . $events;
	}

	/**
	 * An organizer's details box, through the organizer-details template: its phone,
	 * email and website.
	 *
	 * @param int $org_id The organizer.
	 * @return string
	 */
	private static function organizer_details( $org_id ) {
		$rows = array();

		$phone = get_post_meta( $org_id, '_incalendar_organizer_phone', true );
		if ( $phone ) {
			$rows['phone'] = array(
				'label' => __( 'Phone', 'incalendar' ),
				'value' => '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>',
			);
		}
		$email = get_post_meta( $org_id, '_incalendar_organizer_email', true );
		if ( $email && is_email( $email ) ) {
			$rows['email'] = array(
				'label' => __( 'Email', 'incalendar' ),
				'value' => '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>',
			);
		}
		$website = get_post_meta( $org_id, '_incalendar_organizer_website', true );
		if ( $website ) {
			$rows['website'] = array(
				'label' => __( 'Website', 'incalendar' ),
				'value' => '<a href="' . esc_url( $website ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( wp_parse_url( $website, PHP_URL_HOST ) ? wp_parse_url( $website, PHP_URL_HOST ) : $website ) . ' ' . InCalendar_Views::icon( 'external' ) . '</a>',
			);
		}

		return InCalendar_Templates::render(
			'organizer-details',
			array(
				'organizer_id' => $org_id,
				'rows'         => $rows,
			)
		);
	}

	/**
	 * "Upcoming events" list, falling back to recent past events so pages
	 * on archive-heavy sites are never empty.
	 *
	 * @param array $upcoming Upcoming occurrence rows.
	 * @param array $past     Recent past occurrence rows (fallback).
	 * @return string
	 */
	protected static function events_section( $upcoming, $past ) {
		if ( $upcoming ) {
			return InCalendar_Templates::render(
				'event-list',
				array(
					'title' => __( 'Upcoming events', 'incalendar' ),
					'rows'  => $upcoming,
				)
			);
		}
		if ( $past ) {
			return InCalendar_Templates::render(
				'event-list',
				array(
					'title' => __( 'Past events', 'incalendar' ),
					'rows'  => $past,
				)
			);
		}
		return '';
	}
}
