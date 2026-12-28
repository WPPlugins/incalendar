<?php
/**
 * Block incalendar/event-map: the venue's map, when the venue has coordinates.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-map.php.
 * To replace the whole block, register a block named {your-theme}/event-map.
 *
 * @var array $args {
 *     @type int    $event_id The event.
 *     @type string $map      The map's HTML, built by InCalendar_Views::map_html(), or ''.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $args['map'] ) ) {
	return;
}

echo $args['map']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in InCalendar_Views::map_html().
