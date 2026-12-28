<?php
/**
 * Email: the team's notice of a registration or a cancellation, to the event's
 * organizer (else the site's admin email) and the extra address of Settings. It never
 * carries the join link or a person's link to their registration. An add-on may give
 * the amount paid and a link to the order, and add sections of its own.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/notice.php. The
 * plain-text part is emails/notice-text.php; the frame is emails/layout.php.
 *
 * @var array $args {
 *     @type string   $subject       The email's subject.
 *     @type string   $title         The event's title, plain text.
 *     @type string   $date_label    The date, or the series' dates.
 *     @type string   $registrant    The registrant's name.
 *     @type int      $seats         The seats registered, or canceled.
 *     @type string[] $names         The seats' names.
 *     @type string   $attendees_url Events → Attendees for the event and date.
 *     @type bool     $canceled      True for a cancellation.
 *     @type string   $amount        What the registration paid, as an add-on gives it; '' otherwise.
 *     @type string   $order_url     Where an add-on shows what was paid; '' for none.
 *     @type string   $sections      HTML an add-on adds before the link to the attendees; '' for none.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_names    = isset( $args['names'] ) ? (array) $args['names'] : array();
$incalendar_canceled = ! empty( $args['canceled'] );
$incalendar_amount   = isset( $args['amount'] ) ? (string) $args['amount'] : '';
$incalendar_order    = isset( $args['order_url'] ) ? (string) $args['order_url'] : '';
$incalendar_sections = isset( $args['sections'] ) ? (string) $args['sections'] : '';
$incalendar_th       = 'padding:0 16px 8px 0;font-size:14px;color:#646970;vertical-align:top;text-align:left;white-space:nowrap;';
$incalendar_td       = 'padding:0 0 8px;vertical-align:top;text-align:left;';
?>
<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;"><?php echo esc_html( $incalendar_canceled ? __( 'Registration canceled', 'incalendar' ) : __( 'New registration', 'incalendar' ) ); ?></h1>
<p style="margin:0 0 16px;"><strong><?php echo esc_html( $args['title'] ); ?></strong><br><?php echo esc_html( $args['date_label'] ); ?></p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;">
	<tr>
		<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php esc_html_e( 'Registrant', 'incalendar' ); ?></th>
		<td style="<?php echo esc_attr( $incalendar_td ); ?>"><?php echo esc_html( $args['registrant'] ); ?></td>
	</tr>
	<tr>
		<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php echo esc_html( $incalendar_canceled ? __( 'Seats canceled', 'incalendar' ) : __( 'Seats', 'incalendar' ) ); ?></th>
		<td style="<?php echo esc_attr( $incalendar_td ); ?>">
			<?php echo esc_html( number_format_i18n( (int) $args['seats'] ) ); ?>
			<?php if ( $incalendar_names ) : ?>
				<br><?php echo esc_html( implode( ', ', $incalendar_names ) ); ?>
			<?php endif; ?>
		</td>
	</tr>
	<?php if ( '' !== $incalendar_amount ) : ?>
		<tr>
			<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php esc_html_e( 'Amount paid', 'incalendar' ); ?></th>
			<td style="<?php echo esc_attr( $incalendar_td ); ?>"><?php echo esc_html( $incalendar_amount ); ?></td>
		</tr>
	<?php endif; ?>
</table>
<?php if ( '' !== $incalendar_order ) : ?>
	<p style="margin:0 0 8px;"><a href="<?php echo esc_url( $incalendar_order ); ?>" style="color:#2271b1;font-weight:600;"><?php esc_html_e( 'View the order', 'incalendar' ); ?></a></p>
<?php endif; ?>
<?php if ( '' !== $incalendar_sections ) : ?>
	<?php
	echo wp_kses( $incalendar_sections, InCalendar_Templates::allowed_html( 'sections' ) );
	?>
<?php endif; ?>
<p style="margin:0;"><a href="<?php echo esc_url( $args['attendees_url'] ); ?>" style="color:#2271b1;font-weight:600;"><?php esc_html_e( 'View attendees', 'incalendar' ); ?></a></p>
