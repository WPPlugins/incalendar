<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation, table creation, and version-gated upgrade routine.
 */
class InCalendar_Install {

	/**
	 * Bump whenever registered URLs change (new taxonomy slugs, archive
	 * routes, …). Plugin updates never fire the activation hook, so without
	 * this, sites that receive new routes via an update keep serving stale
	 * rewrite rules and the new URLs 404.
	 */
	const REWRITE_VERSION = 3; // 3: inCalendar's addresses without the permalinks' front.

	// The registrations' WP-Cron events: the outbox's emails, sent every five minutes on a schedule of
	// their own, and the daily cleanup. Their tables exist from database version 1, the first install, on.
	const MAIL_HOOK             = 'incalendar_registration_mail';
	const CLEANUP_HOOK          = 'incalendar_registration_cleanup';
	const MAIL_SCHEDULE         = 'incalendar_five_minutes';
	const REGISTRATIONS_VERSION = 1;

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		// Late, on wp_loaded: every post type is registered by then, and a request that owes nothing costs one get_option() each.
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_flush_rewrites' ), 20 );
		// The five-minute schedule, and the registrations' WP-Cron events put back when one went missing.
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'init', array( __CLASS__, 'ensure_events' ) );
	}

	/**
	 * Whether the registrations' tables exist: install() made them with every other table and
	 * recorded database version 1. Before that, on a site whose version is missing or 0, the
	 * form, the routes, the admin-post actions and the cron events do nothing.
	 *
	 * @return bool
	 */
	public static function registrations_ready() {
		return (int) get_option( 'incalendar_db_version', 0 ) >= self::REGISTRATIONS_VERSION;
	}

	/**
	 * Has the rewrite rules rebuilt on the next wp_loaded (maybe_flush_rewrites()),
	 * once every post type and taxonomy is registered: for a change of what answers
	 * at an address, inCalendar's own or an add-on's.
	 */
	public static function rewrite_soon() {
		delete_option( 'incalendar_rewrite_version' );
	}

	/**
	 * One-time rewrite flush after updates that change routes. Runs on
	 * wp_loaded, safely after init has registered all post types.
	 */
	public static function maybe_flush_rewrites() {
		if ( (int) get_option( 'incalendar_rewrite_version', 0 ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules();
			update_option( 'incalendar_rewrite_version', self::REWRITE_VERSION );
			InCalendar_Logger::info( 'Rewrite rules flushed', array( 'version' => self::REWRITE_VERSION ) );
		}
	}

	public static function activate( $network_wide = false ) {
		// Network-wide, each site is decided on its own: the network admin's request loads only the
		// network's and the main site's plugins, so it cannot tell where the earlier EventKit is active.
		// A site where it is, read from that site's options and the network's, is left untouched; every
		// other site is installed, without rebuilding its rewrite rules from this request's post types.
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( $site_id );
				if ( ! InCalendar_Legacy::on_site() ) {
					self::install_switched();
				}
				restore_current_blog();
			}
			return;
		}

		// On one site, this request has loaded that site's plugins: beside the earlier EventKit, this
		// plugin stands down and sets nothing up.
		if ( InCalendar_Legacy::active() ) {
			return;
		}
		self::install();
	}

	/**
	 * Stops the plugin's WP-Cron events, on every site when the plugin is deactivated for the
	 * whole network, as activate() scheduled them on every site, and flushes the rewrite rules.
	 * WordPress passes whether the deactivation is the network's (deactivate_{$plugin}), which
	 * is read with func_get_args(), so the hook's callback keeps its signature.
	 */
	public static function deactivate() {
		$network_wide = func_num_args() > 0 && (bool) func_get_arg( 0 );
		$site_ids     = ( is_multisite() && $network_wide ) ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
		foreach ( $site_ids as $site_id ) {
			if ( $site_id ) {
				switch_to_blog( $site_id );
			}
			wp_clear_scheduled_hook( 'incalendar_migrate_cron_batch' );
			// The venues keep their place in the geocoding queue: activation schedules it again.
			wp_unschedule_hook( InCalendar_Geo::QUEUE_HOOK );
			// The registrations' emails and cleanup stop with the plugin; activation schedules them again.
			wp_unschedule_hook( self::MAIL_HOOK );
			wp_unschedule_hook( self::CLEANUP_HOOK );
			// And the series' window: activation schedules it again, and its first run catches up.
			wp_unschedule_hook( InCalendar_Recurrence::REFRESH_HOOK );
			if ( $site_id ) {
				restore_current_blog();
			}
		}
		flush_rewrite_rules();
	}

	/**
	 * The first install, which makes every table at once and is database version 1, and
	 * every activation after it — idempotent by design.
	 */
	public static function install() {
		self::create_tables();
		add_option( 'incalendar_settings', array() );
		// Only a first install sets the version: a site that had inCalendar keeps its own, so the steps it missed run (maybe_upgrade()).
		add_option( 'incalendar_db_version', INCALENDAR_DB_VERSION );

		// CPTs must exist before flushing so their rules are included; a site that installs or
		// activates inCalendar now takes the addresses without the permalinks' front at once.
		update_option( InCalendar_Post_Types::FRONT_OPTION, 1 );
		InCalendar_Post_Types::register();
		flush_rewrite_rules();
		update_option( 'incalendar_rewrite_version', self::REWRITE_VERSION );

		// Venues left in the geocoding queue at deactivation are located again.
		InCalendar_Geo::resume();

		// The registrations' emails and their daily cleanup, and the series' window.
		self::schedule_events();
	}

	/**
	 * install(), for a site the request switched to (a network activation): the same steps, kept
	 * in step with install()'s, but for the rewrite rules. WordPress does not set the rewrite rules up
	 * again on switch_to_blog(), so a flush here would save that site's rules from this request's
	 * post types and plugins, not its own. Its rules and its rewrite version are deleted instead:
	 * its next request rebuilds the rules with its own plugins loaded, and its first wp-admin
	 * request flushes them (maybe_flush_rewrites()). Nothing after reads the post types.
	 */
	private static function install_switched() {
		self::create_tables();
		add_option( 'incalendar_settings', array() );
		add_option( 'incalendar_db_version', INCALENDAR_DB_VERSION );
		update_option( InCalendar_Post_Types::FRONT_OPTION, 1 );
		delete_option( 'rewrite_rules' );
		delete_option( 'incalendar_rewrite_version' );
		InCalendar_Geo::resume();
		self::schedule_events();
	}

	/**
	 * Adds the registrations' schedule to WP-Cron's: every five minutes. Filter cron_schedules.
	 *
	 * @param array $schedules The schedules WP-Cron knows, by name.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( ! isset( $schedules[ self::MAIL_SCHEDULE ] ) ) {
			$schedules[ self::MAIL_SCHEDULE ] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every five minutes', 'incalendar' ),
			);
		}

		return $schedules;
	}

	/**
	 * Schedules the registrations' two WP-Cron events, each unless it is scheduled already: the
	 * outbox every five minutes, the cleanup daily. With them, the series' window daily.
	 */
	public static function schedule_events() {
		// Activation runs before plugins_loaded has hooked init(): WP-Cron must know the schedule first.
		if ( false === has_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		}
		if ( ! wp_next_scheduled( self::MAIL_HOOK ) ) {
			wp_schedule_event( time(), self::MAIL_SCHEDULE, self::MAIL_HOOK );
		}
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP_HOOK );
		}
		if ( ! wp_next_scheduled( InCalendar_Recurrence::REFRESH_HOOK ) ) {
			wp_schedule_event( time(), 'daily', InCalendar_Recurrence::REFRESH_HOOK );
		}
	}

	/**
	 * Puts back a registrations' event that went missing (a cron option rebuilt,
	 * another plugin clearing it). Action init; nothing before the registrations' tables exist.
	 * The series' window needs no table: it is put back before.
	 */
	public static function ensure_events() {
		if ( ! wp_next_scheduled( InCalendar_Recurrence::REFRESH_HOOK ) ) {
			wp_schedule_event( time(), 'daily', InCalendar_Recurrence::REFRESH_HOOK );
		}
		if ( ! self::registrations_ready() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::MAIL_HOOK ) || ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			self::schedule_events();
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = $wpdb->prefix . 'incalendar_occurrences';
		$charset_collate = $wpdb->get_charset_collate();

		// Occurrences table: one row per calendar instance of an event
		// (recurring events expand into many rows). All calendar queries
		// hit this table, never postmeta date strings. The start_event index
		// orders the previous and next events (InCalendar_Query::adjacent()).
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			start_dt datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			end_dt datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			all_day tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			KEY start_dt (start_dt),
			KEY start_event (start_dt,event_id)
		) {$charset_collate};";

		dbDelta( $sql );

		// The registrations' four tables (InCalendar_Registration_Store): InnoDB, so a seat is taken in one transaction.
		foreach ( self::registration_tables( $wpdb->prefix, $charset_collate ) as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * The statements of the registrations' tables, as dbDelta() reads them: a column a line,
	 * two spaces after PRIMARY KEY. Times are UTC but for occurrence_key, a date's start in
	 * site time as the occurrences table stores it, or '' for the whole series.
	 *
	 * - incalendar_capacity: the seats taken of each date or series, the seats held while someone pays,
	 *   and its capacity (NULL: no limit).
	 * - incalendar_registrations: one per submission, by the registrant.
	 * - incalendar_attendees: one per seat, with its name and optional email, and its ticket type and
	 *   order line when it was bought (0 for a registration without ticket types).
	 * - incalendar_email_outbox: the emails to send, each once (idempotency_key).
	 *
	 * @param string $prefix          The tables' prefix.
	 * @param string $charset_collate The tables' character set and collation.
	 * @return string[] By table: 'capacity', 'registrations', 'attendees', 'outbox'.
	 */
	public static function registration_tables( $prefix, $charset_collate ) {
		$tables = array(
			'capacity'      => array(
				'incalendar_capacity',
				array(
					'event_id bigint(20) unsigned NOT NULL DEFAULT 0',
					"occurrence_key varchar(19) NOT NULL DEFAULT ''",
					'capacity int(10) unsigned DEFAULT NULL',
					'taken int(10) unsigned NOT NULL DEFAULT 0',
					'held int(10) unsigned NOT NULL DEFAULT 0',
					'PRIMARY KEY  (event_id,occurrence_key)',
				),
			),
			'registrations' => array(
				'incalendar_registrations',
				array(
					'id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'event_id bigint(20) unsigned NOT NULL DEFAULT 0',
					"occurrence_key varchar(19) NOT NULL DEFAULT ''",
					"status varchar(20) NOT NULL DEFAULT 'confirmed'",
					'seats smallint(5) unsigned NOT NULL DEFAULT 0',
					"name varchar(100) NOT NULL DEFAULT ''",
					"email varchar(254) NOT NULL DEFAULT ''",
					"source varchar(20) NOT NULL DEFAULT 'form'",
					"token_hash char(64) NOT NULL DEFAULT ''",
					"ip varchar(45) NOT NULL DEFAULT ''",
					"user_agent varchar(255) NOT NULL DEFAULT ''",
					"created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00'",
					'created_by bigint(20) unsigned NOT NULL DEFAULT 0',
					"changed_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00'",
					'changed_by bigint(20) unsigned NOT NULL DEFAULT 0',
					'canceled_at datetime DEFAULT NULL',
					'canceled_by bigint(20) unsigned NOT NULL DEFAULT 0',
					'PRIMARY KEY  (id)',
					'KEY event_date (event_id,occurrence_key,status)',
					'KEY email (email(191))',
					'KEY created_at (created_at)',
				),
			),
			'attendees'     => array(
				'incalendar_attendees',
				array(
					'id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'registration_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'event_id bigint(20) unsigned NOT NULL DEFAULT 0',
					"occurrence_key varchar(19) NOT NULL DEFAULT ''",
					"name varchar(100) NOT NULL DEFAULT ''",
					"email varchar(254) NOT NULL DEFAULT ''",
					"status varchar(20) NOT NULL DEFAULT 'confirmed'",
					'checked_in_at datetime DEFAULT NULL',
					'checked_in_by bigint(20) unsigned NOT NULL DEFAULT 0',
					'canceled_at datetime DEFAULT NULL',
					'canceled_by bigint(20) unsigned NOT NULL DEFAULT 0',
					'ticket_type_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'order_item_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'PRIMARY KEY  (id)',
					'KEY registration_id (registration_id)',
					'KEY event_date (event_id,occurrence_key,status)',
					'KEY email (email(191))',
					'KEY ticket_type (ticket_type_id,occurrence_key,status)',
					'KEY order_item_id (order_item_id)',
				),
			),
			'outbox'        => array(
				'incalendar_email_outbox',
				array(
					'id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					"type varchar(32) NOT NULL DEFAULT ''",
					'registration_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'attendee_id bigint(20) unsigned NOT NULL DEFAULT 0',
					"occurrence_key varchar(19) NOT NULL DEFAULT ''",
					"recipient varchar(254) NOT NULL DEFAULT ''",
					"idempotency_key varchar(191) NOT NULL DEFAULT ''",
					"status varchar(20) NOT NULL DEFAULT 'queued'",
					'attempts tinyint(3) unsigned NOT NULL DEFAULT 0',
					"last_error varchar(255) NOT NULL DEFAULT ''",
					"due_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00'",
					'sent_at datetime DEFAULT NULL',
					'PRIMARY KEY  (id)',
					'UNIQUE KEY idempotency_key (idempotency_key)',
					'KEY status_due (status,due_at)',
					'KEY registration_id (registration_id)',
					'KEY type_date (type,occurrence_key)',
				),
			),
		);

		$statements = array();
		foreach ( $tables as $key => $table ) {
			$statements[ $key ] = "CREATE TABLE {$prefix}{$table[0]} (\n\t" . implode( ",\n\t", $table[1] ) . "\n) ENGINE=InnoDB {$charset_collate};";
		}

		return $statements;
	}

	/**
	 * Plugin updates never fire the activation hook, so schema changes
	 * are applied here, gated by a stored DB version. Runs on wp_loaded, which
	 * admin-ajax.php fires for visitors as well (the calendar's months): no visitor's
	 * AJAX request waits for an upgrade, which the next request runs, or an
	 * administrator's AJAX request.
	 *
	 * Version 1 is the first install, which install() makes whole: no step exists
	 * yet. A later version adds its step as upgrade_to_{version}(), which runs once
	 * on each site below it; a version without one only records the number.
	 * A site with no stored version at all gets the first install (install()), as
	 * activation would give it, and no incalendar_upgraded action.
	 */
	public static function maybe_upgrade() {
		$stored = get_option( 'incalendar_db_version', false );
		if ( false !== $stored && (int) $stored >= (int) INCALENDAR_DB_VERSION ) {
			return;
		}

		if ( wp_doing_ajax() && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The first install, on a site that never had it: no stored version, or a version of 0 or ''.
		if ( false === $stored || (int) $stored < 1 ) {
			// install() adds the version, which would leave a stored 0 or '' as it was.
			if ( false !== $stored ) {
				delete_option( 'incalendar_db_version' );
			}
			self::install();
			return;
		}

		$installed = (int) $stored;
		$target    = (int) INCALENDAR_DB_VERSION;

		if ( get_transient( 'incalendar_upgrading' ) ) {
			return; // Another request is already on it.
		}
		set_transient( 'incalendar_upgrading', 1, 5 * MINUTE_IN_SECONDS );

		for ( $v = $installed + 1; $v <= $target; $v++ ) {
			$method = 'upgrade_to_' . $v;
			if ( method_exists( __CLASS__, $method ) ) {
				call_user_func( array( __CLASS__, $method ) );
			}
			update_option( 'incalendar_db_version', $v );
		}

		delete_transient( 'incalendar_upgrading' );
		if ( class_exists( 'InCalendar_Logger' ) ) {
			InCalendar_Logger::info( 'Database upgraded', array( 'from' => $installed, 'to' => $target ) );
		}
		do_action( 'incalendar_upgraded', $installed, $target );
	}
}
