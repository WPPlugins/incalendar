<?php
/**
 * Block incalendar/add-to-calendar: the "Add to calendar" menu, or the .ics link.
 *
 * Shows nothing while iCal is turned off in Events → Settings.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/add-to-calendar.php.
 * To replace the whole block, register a block named {your-theme}/add-to-calendar.
 *
 * @var array $args {
 *     @type int    $event_id      The event.
 *     @type string $calendar_menu The dropdown's HTML, built by InCalendar_Ical::dropdown(), or ''.
 *     @type string $ical_url      The .ics address, or ''.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! empty( $args['calendar_menu'] ) ) :
	?>
	<div class="incalendar-detail-actions">
		<?php echo $args['calendar_menu']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in InCalendar_Ical::dropdown(). ?>
	</div>
	<?php
elseif ( ! empty( $args['ical_url'] ) ) :
	?>
	<div class="incalendar-detail-actions">
		<a class="incalendar-ical-btn" href="<?php echo esc_url( $args['ical_url'] ); ?>">
			<?php echo InCalendar_Views::detail_icon( 'when' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?>
			<?php esc_html_e( 'Add to calendar', 'incalendar' ); ?>
		</a>
	</div>
	<?php
endif;
