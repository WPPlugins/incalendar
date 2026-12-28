<?php
/**
 * Block incalendar/more-events: the events related to this one (sharing a category,
 * else the next upcoming), this one left out, as cards in a grid. The section
 * carries .incalendar-wrap, so it keeps inCalendar's look wherever a theme places it.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/more-events.php.
 * To replace the whole block, register a block named {your-theme}/more-events.
 *
 * @var array $args {
 *     @type int    $event_id The event.
 *     @type string $title    The heading.
 *     @type int    $count    How many events were asked for.
 *     @type array  $more     Occurrence rows {event_id, start_dt, end_dt, all_day}.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $args['more'] ) ) {
	return;
}
?>
<section class="incalendar-wrap incalendar-events-section incalendar-single-more">
	<h2 class="incalendar-events-heading"><?php echo esc_html( $args['title'] ); ?></h2>
	<?php echo InCalendar_Views::render_cards( $args['more'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in InCalendar_Views::card_item(). ?>
	<p class="incalendar-single-all"><a href="<?php echo esc_url( InCalendar_Views::calendar_url() ); ?>"><?php esc_html_e( 'See the full calendar', 'incalendar' ); ?> <?php echo InCalendar_Views::icon( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?></a></p>
</section>
