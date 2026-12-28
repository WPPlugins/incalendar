<?php
/**
 * Block incalendar/event-nav: links to the events just before and after this one
 * in the calendar, by date.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-nav.php.
 * To replace the whole block, register a block named {your-theme}/event-nav.
 *
 * @var array $args {
 *     @type int        $event_id The event.
 *     @type array|null $previous The event before: 'id', 'url' and 'title', raw (escaped here), or null.
 *     @type array|null $next     The event after, the same way, or null.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_previous = ! empty( $args['previous'] ) ? (array) $args['previous'] : array();
$incalendar_next     = ! empty( $args['next'] ) ? (array) $args['next'] : array();

if ( ! $incalendar_previous && ! $incalendar_next ) {
	return;
}
?>
<nav class="incalendar-wrap incalendar-event-nav" aria-label="<?php esc_attr_e( 'Event navigation', 'incalendar' ); ?>">
	<?php if ( $incalendar_previous ) : ?>
		<a class="incalendar-event-nav__link incalendar-event-nav__link--prev" href="<?php echo esc_url( $incalendar_previous['url'] ); ?>" rel="prev"><?php echo InCalendar_Views::icon( 'arrow-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?> <span class="incalendar-sr"><?php esc_html_e( 'Previous event:', 'incalendar' ); ?></span> <?php echo esc_html( $incalendar_previous['title'] ); ?></a>
	<?php endif; ?>
	<?php if ( $incalendar_next ) : ?>
		<a class="incalendar-event-nav__link incalendar-event-nav__link--next" href="<?php echo esc_url( $incalendar_next['url'] ); ?>" rel="next"><span class="incalendar-sr"><?php esc_html_e( 'Next event:', 'incalendar' ); ?></span> <?php echo esc_html( $incalendar_next['title'] ); ?> <?php echo InCalendar_Views::icon( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?></a>
	<?php endif; ?>
</nav>
