<?php
/**
 * Single event details box: date-badge hero, detail grid, calendar button.
 *
 * To customize, copy this file to {your-theme}/incalendar/event-details.php
 * and edit the copy — the theme version always wins and survives plugin
 * updates. The same template renders the incalendar/event-details block and
 * the automatic details box on classic-editor events.
 *
 * @var array $args {
 *     @type int    $event_id Event post ID.
 *     @type array  $rows     key => ['label' => …, 'value' => escaped HTML],
 *                            built by InCalendar_Views::event_detail_rows().
 *     @type array  $badge         ['month' => 'Jul', 'day' => '15'] or empty.
 *     @type string $ical_url      .ics feed URL, '' when disabled.
 *     @type string $calendar_menu "Add to calendar" dropdown HTML, '' when disabled.
 *     @type string $map           Venue map HTML, '' when unavailable.
 * }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_rows  = isset( $args['rows'] ) ? (array) $args['rows'] : array();
$incalendar_badge = isset( $args['badge'] ) ? (array) $args['badge'] : array();
$incalendar_ical  = isset( $args['ical_url'] ) ? $args['ical_url'] : '';

if ( ! $incalendar_rows && ! $incalendar_ical ) {
	return;
}

// Normalize plain label => value pairs (older incalendar_event_detail_rows filters).
foreach ( $incalendar_rows as $incalendar_key => $incalendar_row ) {
	if ( ! is_array( $incalendar_row ) ) {
		$incalendar_rows[ $incalendar_key ] = array( 'label' => $incalendar_key, 'value' => $incalendar_row );
	}
}

$incalendar_when = isset( $incalendar_rows['when'] ) ? $incalendar_rows['when'] : null;
unset( $incalendar_rows['when'] );
?>
<div class="incalendar-wrap incalendar-single-details">
	<?php if ( $incalendar_when ) : ?>
		<div class="incalendar-detail-hero">
			<?php if ( $incalendar_badge ) : ?>
				<span class="incalendar-date-badge" aria-hidden="true">
					<span class="incalendar-date-badge-month"><?php echo esc_html( $incalendar_badge['month'] ); ?></span>
					<span class="incalendar-date-badge-day"><?php echo esc_html( $incalendar_badge['day'] ); ?></span>
				</span>
			<?php endif; ?>
			<div class="incalendar-detail-hero-text">
				<span class="incalendar-detail-label"><?php echo esc_html( $incalendar_when['label'] ); ?></span>
				<span class="incalendar-detail-hero-when"><?php echo $incalendar_when['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Views::event_detail_rows(). ?></span>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $incalendar_rows ) : ?>
		<div class="incalendar-detail-grid">
			<?php foreach ( $incalendar_rows as $incalendar_key => $incalendar_row ) : ?>
				<div class="incalendar-detail incalendar-detail--<?php echo esc_attr( sanitize_html_class( $incalendar_key ) ); ?>">
					<span class="incalendar-detail-label">
						<?php echo InCalendar_Views::detail_icon( $incalendar_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?>
						<?php echo esc_html( $incalendar_row['label'] ); ?>
					</span>
					<span class="incalendar-detail-value"><?php echo $incalendar_row['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Views::event_detail_rows(). ?></span>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $args['map'] ) ) : ?>
		<?php echo $args['map']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in InCalendar_Views::map_html(). ?>
	<?php endif; ?>

	<?php if ( ! empty( $args['calendar_menu'] ) ) : ?>
		<div class="incalendar-detail-actions">
			<?php echo $args['calendar_menu']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in InCalendar_Ical::dropdown(). ?>
		</div>
	<?php elseif ( $incalendar_ical ) : ?>
		<div class="incalendar-detail-actions">
			<a class="incalendar-ical-btn" href="<?php echo esc_url( $incalendar_ical ); ?>">
				<?php echo InCalendar_Views::detail_icon( 'when' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?>
				<?php esc_html_e( 'Add to calendar', 'incalendar' ); ?>
			</a>
		</div>
	<?php endif; ?>
</div>
