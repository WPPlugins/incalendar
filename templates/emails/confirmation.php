<?php
/**
 * Email: the confirmation of a registration, to the registrant, and the copy each
 * other seat's address gets, which has no link to the registration. It ends with the
 * sections an add-on adds, filtered where they are printed; the link offers the cancel only when the
 * registration can be canceled there.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/confirmation.php. The
 * plain-text part is emails/confirmation-text.php; the frame is emails/layout.php.
 *
 * @var array $args {
 *     @type string     $subject        The email's subject.
 *     @type string     $title          The event's title, plain text.
 *     @type string     $event_url      The event's page.
 *     @type string     $date_label     The date ("October 20, 7:00 PM"), or the series' dates.
 *     @type string     $place          The venue's name, "Online", "{venue} and online", or ''.
 *     @type int        $seats          The seats registered.
 *     @type string[]   $names          The seats' names.
 *     @type array|null $join           An online event's 'url' and 'notes', or null.
 *     @type string     $link           The "Your registration" page; '' in a seat's copy.
 *     @type string     $recipient_name The name of the person the email is to.
 *     @type bool       $cancelable     Whether the registrant can cancel on that page.
 *     @type string     $sections       HTML an add-on adds at the end; '' for none.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_names    = isset( $args['names'] ) ? (array) $args['names'] : array();
$incalendar_join     = ( isset( $args['join'] ) && is_array( $args['join'] ) && ! empty( $args['join']['url'] ) ) ? $args['join'] : null;
$incalendar_link     = isset( $args['link'] ) ? (string) $args['link'] : '';
$incalendar_name     = isset( $args['recipient_name'] ) ? (string) $args['recipient_name'] : '';
$incalendar_cancel   = ! isset( $args['cancelable'] ) || ! empty( $args['cancelable'] );
$incalendar_sections = isset( $args['sections'] ) ? (string) $args['sections'] : '';
$incalendar_th       = 'padding:0 16px 8px 0;font-size:14px;color:#646970;vertical-align:top;text-align:left;white-space:nowrap;';
$incalendar_td       = 'padding:0 0 8px;vertical-align:top;text-align:left;';
?>
<p style="margin:0 0 16px;">
	<?php
	/* translators: %s: the name of the person the email is to. */
	echo esc_html( '' !== $incalendar_name ? sprintf( __( 'Hello %s,', 'incalendar' ), $incalendar_name ) : __( 'Hello,', 'incalendar' ) );
	?>
</p>
<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;"><?php esc_html_e( 'You\'re registered', 'incalendar' ); ?></h1>
<p style="margin:0 0 16px;"><a href="<?php echo esc_url( $args['event_url'] ); ?>" style="color:#2271b1;font-weight:600;"><?php echo esc_html( $args['title'] ); ?></a></p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;">
	<tr>
		<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php esc_html_e( 'When', 'incalendar' ); ?></th>
		<td style="<?php echo esc_attr( $incalendar_td ); ?>"><?php echo esc_html( $args['date_label'] ); ?></td>
	</tr>
	<?php if ( '' !== (string) $args['place'] ) : ?>
		<tr>
			<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php esc_html_e( 'Where', 'incalendar' ); ?></th>
			<td style="<?php echo esc_attr( $incalendar_td ); ?>"><?php echo esc_html( $args['place'] ); ?></td>
		</tr>
	<?php endif; ?>
	<tr>
		<th scope="row" style="<?php echo esc_attr( $incalendar_th ); ?>"><?php esc_html_e( 'Seats', 'incalendar' ); ?></th>
		<td style="<?php echo esc_attr( $incalendar_td ); ?>">
			<?php echo esc_html( number_format_i18n( (int) $args['seats'] ) ); ?>
			<?php if ( $incalendar_names ) : ?>
				<br><?php echo esc_html( implode( ', ', $incalendar_names ) ); ?>
			<?php endif; ?>
		</td>
	</tr>
</table>
<?php if ( $incalendar_join ) : ?>
	<p style="margin:0 0 8px;"><a href="<?php echo esc_url( $incalendar_join['url'] ); ?>" style="display:inline-block;padding:10px 18px;border-radius:4px;background-color:#2271b1;color:#ffffff;font-weight:600;text-decoration:none;"><?php esc_html_e( 'Join the event', 'incalendar' ); ?></a></p>
	<p style="margin:0 0 16px;font-size:14px;color:#646970;word-break:break-all;"><?php echo esc_html( $incalendar_join['url'] ); ?></p>
	<?php if ( ! empty( $incalendar_join['notes'] ) ) : ?>
		<p style="margin:0 0 16px;"><?php echo wp_kses( nl2br( esc_html( $incalendar_join['notes'] ) ), array( 'br' => array() ) ); ?></p>
	<?php endif; ?>
<?php endif; ?>
<?php if ( '' !== $incalendar_link ) : ?>
	<p style="margin:0 0 8px;"><?php echo esc_html( ! $incalendar_cancel ? __( 'To see your registration, open its page. The link is yours alone: keep this email to yourself.', 'incalendar' ) : __( 'To see your registration or cancel it, open its page. The link is yours alone: keep this email to yourself.', 'incalendar' ) ); ?></p>
	<p style="margin:0;"><a href="<?php echo esc_url( $incalendar_link ); ?>" style="color:#2271b1;font-weight:600;"><?php esc_html_e( 'Your registration', 'incalendar' ); ?></a></p>
<?php endif; ?>
<?php if ( '' !== $incalendar_sections ) : ?>
	<?php
	echo wp_kses( $incalendar_sections, InCalendar_Templates::allowed_html( 'sections' ) );
	?>
<?php endif; ?>
