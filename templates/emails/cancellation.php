<?php
/**
 * Email: a registration canceled, whole or one seat, to the registrant, and to a
 * canceled seat's own address.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/cancellation.php. The
 * plain-text part is emails/cancellation-text.php; the frame is emails/layout.php.
 *
 * @var array $args {
 *     @type string   $subject    The email's subject.
 *     @type string   $title      The event's title, plain text.
 *     @type string   $event_url  The event's page.
 *     @type string   $date_label The date, or the series' dates.
 *     @type string[] $names      The names of the seats canceled.
 *     @type bool     $whole      True when the whole registration was canceled.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_names = isset( $args['names'] ) ? (array) $args['names'] : array();
$incalendar_whole = ! empty( $args['whole'] );
?>
<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;"><?php esc_html_e( 'Registration canceled', 'incalendar' ); ?></h1>
<p style="margin:0 0 16px;">
	<?php
	if ( $incalendar_whole ) {
		/* translators: 1: the event's title, 2: the date. */
		echo esc_html( sprintf( __( 'Your registration for %1$s, %2$s, is canceled.', 'incalendar' ), $args['title'], $args['date_label'] ) );
	} else {
		/* translators: 1: the names of the seats canceled, 2: the event's title, 3: the date. */
		echo esc_html( sprintf( _n( 'The seat of %1$s for %2$s, %3$s, is canceled.', 'The seats of %1$s for %2$s, %3$s, are canceled.', max( 1, count( $incalendar_names ) ), 'incalendar' ), implode( ', ', $incalendar_names ), $args['title'], $args['date_label'] ) );
	}
	?>
</p>
<?php if ( $incalendar_whole && $incalendar_names ) : ?>
	<p style="margin:0 0 16px;font-size:14px;color:#646970;"><?php echo esc_html( implode( ', ', $incalendar_names ) ); ?></p>
<?php endif; ?>
<p style="margin:0;"><a href="<?php echo esc_url( $args['event_url'] ); ?>" style="color:#2271b1;font-weight:600;"><?php esc_html_e( 'See the event', 'incalendar' ); ?></a></p>
