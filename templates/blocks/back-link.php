<?php
/**
 * Block incalendar/back-link: a link back to the calendar.
 *
 * The calendar is inCalendar's own page, or the page chosen under Events →
 * Settings → Display, "Where the calendar lives".
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/back-link.php.
 * To replace the whole block, register a block named {your-theme}/back-link.
 *
 * @var array $args {
 *     @type int    $event_id The event.
 *     @type string $url      The calendar's address.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $args['url'] ) ) {
	return;
}
?>
<p class="incalendar-single-back"><a href="<?php echo esc_url( $args['url'] ); ?>"><?php echo InCalendar_Views::icon( 'arrow-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?> <?php esc_html_e( 'All events', 'incalendar' ); ?></a></p>
