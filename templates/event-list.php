<?php
/**
 * Titled list of event occurrences (used on venue/organizer pages and the
 * category archive).
 *
 * To customize, copy this file to {your-theme}/incalendar/event-list.php.
 *
 * @var array $args {
 *     @type string $title Section heading ('' to omit).
 *     @type array  $rows  Occurrence rows {event_id, start_dt, end_dt, all_day}.
 * }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_rows = isset( $args['rows'] ) ? (array) $args['rows'] : array();
if ( ! $incalendar_rows ) {
	return;
}
?>
<div class="incalendar-wrap incalendar-events-section">
	<?php if ( ! empty( $args['title'] ) ) : ?>
		<h2 class="incalendar-events-heading"><?php echo esc_html( $args['title'] ); ?></h2>
	<?php endif; ?>
	<?php echo InCalendar_Views::render_rows( $incalendar_rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in InCalendar_Views::list_item(). ?>
</div>
