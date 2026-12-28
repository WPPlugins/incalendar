<?php
/**
 * Block incalendar/event-registration: the event's registration form while it takes
 * registrations, or what it says instead (canceled, postponed, closed, full).
 *
 * Shows nothing on a page that is not the event's own, for an event that takes no
 * registrations, or once the form printed in this request.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-registration.php.
 * The form itself is templates/registration-form.php ({your-theme}/incalendar/registration-form.php).
 * To replace the whole block, register a block named {your-theme}/event-registration.
 *
 * @var array $args {
 *     @type int   $event_id   The event.
 *     @type array $rows       Every detail row of the event.
 *     @type array $attributes The block's attributes.
 *     @type null  $row        No row: the form is not a detail.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo InCalendar_Registration::form( (int) $args['event_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the form's template escapes what it prints.
