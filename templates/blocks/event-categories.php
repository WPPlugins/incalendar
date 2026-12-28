<?php
/**
 * Block incalendar/event-categories: the event's terms in every event taxonomy, as
 * chips: the event categories, the taxonomies an add-on registers, the tags.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-categories.php.
 * To replace the whole block, register a block named {your-theme}/event-categories.
 *
 * @var array $args {
 *     @type int        $event_id   The event.
 *     @type array      $taxonomies By row key ('categories', 'tax-{slug}', 'tags'): ['label' => …, 'value' => linked terms].
 *     @type array|null $categories The categories row, or null (kept for older copies of this file).
 *     @type array|null $tags       The tags row, or null (same).
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_taxonomies = isset( $args['taxonomies'] ) ? (array) $args['taxonomies'] : array();
if ( ! $incalendar_taxonomies ) {
	return;
}

foreach ( $incalendar_taxonomies as $incalendar_key => $incalendar_row ) {
	echo InCalendar_Blocks::detail_html( $incalendar_key, (array) $incalendar_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by get_the_term_list().
}
