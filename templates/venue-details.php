<?php
/**
 * Venue details box (address, phone, website) shown above the venue
 * description on single venue pages.
 *
 * To customize, copy this file to {your-theme}/incalendar/venue-details.php.
 *
 * @var array $args {
 *     @type int    $venue_id Venue post ID.
 *     @type array  $rows     key => ['label' => …, 'value' => escaped HTML].
 *     @type string $map      Venue map HTML, '' when unavailable.
 * }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_rows = isset( $args['rows'] ) ? (array) $args['rows'] : array();
$incalendar_map  = isset( $args['map'] ) ? $args['map'] : '';
if ( ! $incalendar_rows && ! $incalendar_map ) {
	return;
}
?>
<div class="incalendar-wrap incalendar-single-details">
	<div class="incalendar-detail-grid">
		<?php foreach ( $incalendar_rows as $incalendar_key => $incalendar_row ) : ?>
			<?php if ( ! is_array( $incalendar_row ) ) { $incalendar_row = array( 'label' => $incalendar_key, 'value' => $incalendar_row ); } ?>
			<div class="incalendar-detail incalendar-detail--<?php echo esc_attr( sanitize_html_class( $incalendar_key ) ); ?>">
				<span class="incalendar-detail-label">
					<?php echo InCalendar_Views::detail_icon( $incalendar_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?>
					<?php echo esc_html( $incalendar_row['label'] ); ?>
				</span>
				<span class="incalendar-detail-value"><?php echo $incalendar_row['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Theme::venue_content(). ?></span>
			</div>
		<?php endforeach; ?>
	</div>
	<?php if ( $incalendar_map ) : ?>
		<?php echo $incalendar_map; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in InCalendar_Views::map_html(). ?>
	<?php endif; ?>
</div>
