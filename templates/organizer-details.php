<?php
/**
 * Organizer contact box (phone, email, website) shown above the organizer
 * bio on single organizer pages.
 *
 * To customize, copy this file to {your-theme}/incalendar/organizer-details.php.
 *
 * @var array $args {
 *     @type int   $organizer_id Organizer post ID.
 *     @type array $rows         key => ['label' => …, 'value' => escaped HTML].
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
<div class="incalendar-wrap incalendar-single-details">
	<div class="incalendar-detail-grid">
		<?php foreach ( $incalendar_rows as $incalendar_key => $incalendar_row ) : ?>
			<?php if ( ! is_array( $incalendar_row ) ) { $incalendar_row = array( 'label' => $incalendar_key, 'value' => $incalendar_row ); } ?>
			<div class="incalendar-detail incalendar-detail--<?php echo esc_attr( sanitize_html_class( $incalendar_key ) ); ?>">
				<span class="incalendar-detail-label">
					<?php echo InCalendar_Views::detail_icon( $incalendar_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?>
					<?php echo esc_html( $incalendar_row['label'] ); ?>
				</span>
				<span class="incalendar-detail-value"><?php echo $incalendar_row['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream in InCalendar_Theme::organizer_content(). ?></span>
			</div>
		<?php endforeach; ?>
	</div>
</div>
