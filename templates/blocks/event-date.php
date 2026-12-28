<?php
/**
 * Block incalendar/event-date: the date badge and when the event takes place.
 *
 * To customize, copy this file to {your-theme}/incalendar/blocks/event-date.php.
 * To replace the whole block, register a block named {your-theme}/event-date.
 *
 * @var array $args {
 *     @type int        $event_id The event.
 *     @type array|null $row      ['label' => 'When', 'value' => escaped HTML], or null without a date.
 *     @type array      $badge    ['month' => 'Jul', 'day' => '15'], or empty.
 *     @type array      $rows     Every detail row of the event.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_row   = isset( $args['row'] ) ? $args['row'] : null;
$incalendar_badge = isset( $args['badge'] ) ? (array) $args['badge'] : array();

if ( ! $incalendar_row ) {
	return;
}
?>
<div class="incalendar-detail-hero">
	<?php if ( $incalendar_badge ) : ?>
		<span class="incalendar-date-badge" aria-hidden="true">
			<span class="incalendar-date-badge-month"><?php echo esc_html( $incalendar_badge['month'] ); ?></span>
			<span class="incalendar-date-badge-day"><?php echo esc_html( $incalendar_badge['day'] ); ?></span>
		</span>
	<?php endif; ?>
	<div class="incalendar-detail-hero-text">
		<span class="incalendar-detail-label"><?php echo esc_html( $incalendar_row['label'] ); ?></span>
		<span class="incalendar-detail-hero-when"><?php echo $incalendar_row['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Views::event_detail_rows(). ?></span>
	</div>
</div>
