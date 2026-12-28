<?php
/**
 * Plugin Name:       inCalendar
 * Plugin URI:        https://wordpress.org/plugins/incalendar/
 * Description:       Events, venues, organizers, recurring events, registration, calendar views, iCalendar (.ics) export — with one-click migration from The Events Calendar.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Elevation team
 * Author URI:        https://profiles.wordpress.org/elevation1support/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       incalendar
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'INCALENDAR_VERSION', '1.0.2' );
define( 'INCALENDAR_DB_VERSION', '1' );
define( 'INCALENDAR_FILE', __FILE__ );
define( 'INCALENDAR_DIR', plugin_dir_path( __FILE__ ) );
define( 'INCALENDAR_URL', plugin_dir_url( __FILE__ ) );

require_once INCALENDAR_DIR . 'includes/class-incalendar-legacy.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-brand.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-logger.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-install.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-post-types.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-meta.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-event-flags.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-recurrence.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-query.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-templates.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-views.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-theme.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-geo.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-ical.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-schema.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-settings.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-support.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-customizer.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-migrator.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-import-item.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-ics-parser.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-csv-parser.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-importer.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-import-admin.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-blocks.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-layout.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-admin-list.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-store.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-dates.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-meta.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-spam.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-outbox.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-mail.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-submit.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-page.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-attendees-rest.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-attendees-admin.php';
require_once INCALENDAR_DIR . 'includes/class-incalendar-registration-privacy.php';

register_activation_hook( INCALENDAR_FILE, array( 'InCalendar_Install', 'activate' ) );
register_deactivation_hook( INCALENDAR_FILE, array( 'InCalendar_Install', 'deactivate' ) );

add_action( 'plugins_loaded', 'incalendar_bootstrap' );
/**
 * Wire everything up once all plugins are loaded. The classes of registration
 * start after the events list; its store, spam checks and outbox add no hooks.
 * An add-on that sells tickets attaches to the points the registration fires
 * (docs/extension-points.md), once incalendar_loaded says inCalendar is up.
 */
function incalendar_bootstrap() {
	// The earlier EventKit is active: the two would register their events at the same addresses (/events/, /venue/,
	// /organizer/ by default), so nothing here runs (InCalendar_Legacy says more).
	if ( InCalendar_Legacy::active() ) {
		InCalendar_Legacy::stand_down();
		return;
	}

	InCalendar_Logger::init();       // First, so later components can log.
	InCalendar_Install::init();      // Version-gated upgrade routine.
	InCalendar_Post_Types::init();
	InCalendar_Meta::init();
	InCalendar_Event_Flags::init();
	InCalendar_Recurrence::init();
	InCalendar_Views::init();
	InCalendar_Theme::init();
	InCalendar_Geo::init();
	InCalendar_Ical::init();
	InCalendar_Schema::init();
	InCalendar_Blocks::init();
	InCalendar_Layout::init();
	InCalendar_Admin_List::init();
	InCalendar_Registration_Dates::init();
	InCalendar_Registration_Meta::init();
	InCalendar_Registration_Mail::init();
	InCalendar_Registration::init();
	InCalendar_Registration_Submit::init();
	InCalendar_Registration_Page::init();
	InCalendar_Attendees_Rest::init();
	InCalendar_Attendees_Admin::init();
	InCalendar_Registration_Privacy::init();
	InCalendar_Settings::init();
	InCalendar_Customizer::init();
	InCalendar_Import_Admin::init(); // Events → Import, which also holds the migration's panel.
	InCalendar_Migrator::init();     // Its panel on Events → Import, only when The Events Calendar data is detected.
	InCalendar_Importer::init();     // Marks an imported event someone edits by hand.

	// inCalendar is up: an add-on attaches here (docs/extension-points.md). Never fired when the plugin stood down above.
	do_action( 'incalendar_loaded' );
}

/**
 * Get a plugin setting with defaults applied.
 *
 * @param string $key Setting key.
 * @return mixed
 */
function incalendar_get_setting( $key ) {
	$defaults = apply_filters(
		'incalendar_settings_defaults',
		array(
			'default_view'   => 'list',
			'per_page'       => 10,
			'delete_data'    => 0,
			'enable_ical'    => 1,
			// "Show maps", under Events → Settings → Maps: off until the site's owner turns it on, since maps send
			// venue addresses and visitors' IP addresses to OpenStreetMap. Off, inCalendar sends nothing there (InCalendar_Geo::on()).
			'maps'           => 0,
			// The address of the calendar; the categories and each event live under it. The
			// default is what inCalendar always used, so updating changes no URL.
			'archive_slug'   => 'events',
			// A page of the site that holds the calendar; 0 for inCalendar's own archive page.
			'calendar_page'  => 0,
			// Where each venue and each organizer answers: /venue/{name}/ and /organizer/{name}/, as always.
			'venue_slug'     => 'venue',
			'organizer_slug' => 'organizer',
			// The taxonomies the calendar's filter bar offers, by taxonomy name.
			'filter_taxonomies' => array( 'incalendar_category' ),
			// Whether the filter bar offers the venues too.
			'filter_venues'  => 0,
			// The currency of the prices in the events' cost, for search engines (ISO 4217).
			'currency'       => 'USD',
			// Registration, under Events → Settings → Registration: "N seats left" at or below this
			// number (0 never), a notice of each registration and cancellation and its extra address,
			// the spam protection, and the months after an event its registrations are anonymized
			// (0 keeps them).
			'registration_seats_left'       => 5,
			'registration_notice'           => 1,
			'registration_notice_to'        => '',
			'registration_spam'             => 'akismet',
			'registration_anonymize_months' => 0,
		)
	);
	$opts = wp_parse_args( (array) get_option( 'incalendar_settings', array() ), $defaults );
	return isset( $opts[ $key ] ) ? $opts[ $key ] : null;
}
