<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Data is only removed if the user opted in via Events → Settings.
 *
 * @package InCalendar
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The geocoding queue's WP-Cron event goes whether or not the data stays.
wp_unschedule_hook( 'incalendar_geocode_queue' );

// So do the registrations' email and cleanup events, on each site of a network.
$incalendar_site_ids = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
foreach ( $incalendar_site_ids as $incalendar_site_id ) {
	if ( $incalendar_site_id ) {
		switch_to_blog( $incalendar_site_id );
	}
	wp_unschedule_hook( 'incalendar_registration_mail' );
	wp_unschedule_hook( 'incalendar_registration_cleanup' );
	if ( $incalendar_site_id ) {
		restore_current_blog();
	}
}

$incalendar_settings = get_option( 'incalendar_settings', array() );
if ( empty( $incalendar_settings['delete_data'] ) ) {
	return; // Deleting a plugin to debug should never nuke years of events.
}

/**
 * Removes everything inCalendar stored on the current site: the posts, with their links
 * to the categories and the tags, the terms of the event categories (the terms of a
 * taxonomy an add-on registered are that add-on's to delete), the occurrences table,
 * the registrations' tables (capacity,
 * registrations, attendees and the email outbox), the options (the imports' history
 * and their staged jobs among them) and the transients, and the geocoding queue's
 * cron event. The events an import brought go with the other posts. What an add-on
 * stored is its own uninstaller's.
 */
function incalendar_uninstall_site() {
	global $wpdb;

	// The plugin is not loaded while its uninstaller runs, so its taxonomy is not registered: WordPress would delete
	// none of its terms, and a deleted event would keep its links to the categories (they go only for the taxonomies
	// registered for the post's type). Registered here first, with the least WordPress needs.
	if ( ! taxonomy_exists( 'incalendar_category' ) ) {
		register_taxonomy( 'incalendar_category', 'incalendar_event' );
	}

	// Custom posts (events, venues, organizers) and their meta. The tags are WordPress's own: only their links to the
	// posts go, by name, since WordPress attaches no taxonomy to a post type that is not registered.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's posts, listed once as it is deleted, then deleted through WordPress.
	$incalendar_post_ids = $wpdb->get_col(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('incalendar_event','incalendar_venue','incalendar_organizer')"
	);
	foreach ( $incalendar_post_ids as $incalendar_post_id ) {
		wp_delete_object_term_relationships( (int) $incalendar_post_id, array( 'post_tag' ) );
		wp_delete_post( (int) $incalendar_post_id, true );
	}

	// Taxonomy terms: the event categories. The terms of a taxonomy an add-on registered are that add-on's to delete.
	$incalendar_taxonomies = array( 'incalendar_category' );
	foreach ( $incalendar_taxonomies as $incalendar_taxonomy ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's terms, listed once as it is deleted, then deleted through WordPress.
		$incalendar_terms = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.taxonomy = %s",
				$incalendar_taxonomy
			)
		);
		foreach ( $incalendar_terms as $incalendar_term_id ) {
			wp_delete_term( (int) $incalendar_term_id, $incalendar_taxonomy );
		}
	}

	// Custom table, options, transients.
	// One statement a table, each name written out: inCalendar's own five, dropped only here, when the owner asked
	// for the data to go with the plugin.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, dropped once, as it is deleted.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}incalendar_occurrences" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}incalendar_capacity" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}incalendar_registrations" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}incalendar_attendees" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}incalendar_email_outbox" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	delete_option( 'incalendar_settings' );
	delete_option( 'incalendar_db_version' );
	delete_option( 'incalendar_rewrite_version' );
	delete_option( 'incalendar_migration_state' );
	delete_option( 'incalendar_migration_notice_hidden' );
	delete_option( 'incalendar_colors' );
	delete_option( 'incalendar_slug_history' );
	delete_option( 'incalendar_place_slug_history' );
	delete_option( 'incalendar_without_front' );
	delete_option( 'incalendar_log' );
	delete_option( 'incalendar_geo_lock' );
	delete_option( 'incalendar_geo_paused_until' );
	delete_option( 'incalendar_geo_last_run' );
	delete_transient( 'incalendar_akismet_unanswered' );
	delete_transient( 'incalendar_registration_no_address' );
	// The imports' history and the jobs staged and not removed yet, with their items.
	delete_option( 'incalendar_import_history' );
	delete_option( 'incalendar_import_jobs' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the import jobs' options, by their prefix: no function deletes options by prefix, and this runs once.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'incalendar_import_job_' ) . '%' ) );

	// The geocoding queue's WP-Cron event; the queue itself was the venues' meta.
	wp_unschedule_hook( 'incalendar_geocode_queue' );
	// The series' window; the dates it built went with the occurrences table.
	wp_unschedule_hook( 'incalendar_recurrence_refresh' );
}

incalendar_uninstall_site();
wp_clear_scheduled_hook( 'incalendar_migrate_cron_batch' );

// Multisite: repeat per site.
if ( is_multisite() ) {
	$incalendar_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $incalendar_site_ids as $incalendar_site_id ) {
		switch_to_blog( $incalendar_site_id );
		incalendar_uninstall_site();
		restore_current_blog();
	}
}
