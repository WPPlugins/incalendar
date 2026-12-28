<?php
/**
 * Block incalendar/event-organizer: the "Organizer" row of the event's details.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-organizer.php.
 * To replace the whole block, register a block named {your-theme}/event-organizer.
 *
 * @var array $args {
 *     @type int        $event_id The event.
 *     @type string     $key      The row's key, for the icon and the CSS class.
 *     @type array|null $row      ['label' => …, 'value' => escaped HTML], or null when the event has none.
 *     @type array      $rows     Every detail row of the event.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $args['row'] ) ) {
	return;
}

echo InCalendar_Blocks::detail_html( $args['key'], (array) $args['row'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Views::event_detail_rows().
