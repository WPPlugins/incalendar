<?php
/**
 * Stands down beside the earlier EventKit plugin.
 *
 * The earlier plugin registers the shortcode [eventkit], the blocks eventkit/… and the
 * REST namespace eventkit/v1; inCalendar registers [incalendar], incalendar/… and
 * incalendar/v1, so those no longer clash. What the two still share are the events'
 * addresses: each registers its own post types at /events/, /venue/ and /organizer/
 * by default, with rewrite rules of its own for the same addresses. Which plugin an
 * address would then answer for has not been tried, so the standing down is kept as
 * it was before the rename: when the earlier plugin is active, inCalendar sets
 * nothing up and says so in an admin notice.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects the earlier EventKit and explains why inCalendar is not running.
 */
class InCalendar_Legacy {

	/**
	 * Whether the earlier plugin is there, from what each check found.
	 *
	 * @param bool $has_constant Whether the earlier plugin's version constant is defined.
	 * @param bool $has_class    Whether the earlier plugin's post types class is loaded.
	 * @return bool
	 */
	public static function detected( $has_constant, $has_class ) {
		return (bool) $has_constant || (bool) $has_class;
	}

	/**
	 * The guard's answer, from what was detected and what the filter said: a filter can make
	 * inCalendar stand down, never run beside the earlier plugin.
	 *
	 * @param bool  $detected Whether the earlier plugin was detected.
	 * @param mixed $filtered What the incalendar_legacy_active filter returned, which starts false.
	 * @return bool
	 */
	public static function resolve( $detected, $filtered ) {
		return (bool) $detected || (bool) $filtered;
	}

	/**
	 * Whether the earlier EventKit is active on this request. Read on plugins_loaded, once
	 * every active plugin has loaded, so that the answer is the same in either order:
	 * WordPress loads plugins in the order of their basenames, the earlier plugin's
	 * folder, eventkit/, before incalendar/, but a renamed folder of it may come after.
	 * The filter only adds to what was detected (it starts false), and the tests use it
	 * to stand in for the earlier plugin.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::resolve(
			self::detected( defined( 'EVK_VERSION' ), class_exists( 'EVK_Post_Types', false ) ),
			apply_filters( 'incalendar_legacy_active', false )
		);
	}

	/**
	 * Whether a list of plugin basenames holds the earlier plugin's main file: eventkit.php, alone or
	 * in any folder (eventkit/eventkit.php, or a renamed folder such as eventkit-old/eventkit.php).
	 *
	 * @param array $basenames Plugin basenames, as active_plugins stores them.
	 * @return bool
	 */
	public static function listed( array $basenames ) {
		foreach ( $basenames as $basename ) {
			$basename = (string) $basename;
			if ( 'eventkit.php' === $basename || '/eventkit.php' === substr( $basename, -13 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the earlier EventKit is active on the current site, read from the database rather
	 * than from what this request loaded: the site's active plugins and, on a network, the
	 * network's. Meant for a site the request switched to (switch_to_blog()), whose plugins this
	 * request did not load.
	 *
	 * @return bool
	 */
	public static function on_site() {
		if ( self::listed( (array) get_option( 'active_plugins', array() ) ) ) {
			return true;
		}
		return is_multisite() && self::listed( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	/**
	 * What inCalendar does instead of running: it hooks the notice, and forgets that the site's
	 * rewrite rules are its own. The earlier plugin flushes them with its post type at the same
	 * addresses, so when it is deactivated the first wp-admin request rebuilds them for inCalendar
	 * (InCalendar_Install::maybe_flush_rewrites()); otherwise the events' addresses would lead to
	 * the home page until the permalinks were saved.
	 */
	public static function stand_down() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'notice' ) );
		if ( false !== get_option( 'incalendar_rewrite_version', false ) ) {
			delete_option( 'incalendar_rewrite_version' );
		}
	}

	/**
	 * Prints the notice, for users who can manage plugins. Hooked to admin_notices and network_admin_notices.
	 */
	public static function notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'inCalendar is not running, because an earlier EventKit plugin is active on this site and the two cannot run together. Deactivate one of them on the Plugins screen.', 'incalendar' );
		echo '</p></div>';
	}
}
