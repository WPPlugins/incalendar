<?php
/**
 * Email, plain text: the confirmation of a registration and each seat's copy, the twin
 * of emails/confirmation.php for email programs that show no HTML. It ends with the
 * sections an add-on adds, as plain text ('sections_text').
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/confirmation-text.php.
 *
 * @var array $args The arguments of emails/confirmation.php, and 'sections_text': the
 *                   plain text an add-on adds at the end; '' for none.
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
$incalendar_sections = isset( $args['sections_text'] ) ? (string) $args['sections_text'] : '';

$incalendar_lines = array();
/* translators: %s: the name of the person the email is to. */
$incalendar_lines[] = '' !== $incalendar_name ? sprintf( esc_html__( 'Hello %s,', 'incalendar' ), $incalendar_name ) : esc_html__( 'Hello,', 'incalendar' );
$incalendar_lines[] = '';
/* translators: %s: the event's title. */
$incalendar_lines[] = sprintf( esc_html__( 'You\'re registered for %s.', 'incalendar' ), $args['title'] );
$incalendar_lines[] = $args['event_url'];
$incalendar_lines[] = '';
/* translators: %s: the date and time, or the dates of a series. */
$incalendar_lines[] = sprintf( esc_html__( 'When: %s', 'incalendar' ), $args['date_label'] );
if ( '' !== (string) $args['place'] ) {
	/* translators: %s: the venue's name, or "Online". */
	$incalendar_lines[] = sprintf( esc_html__( 'Where: %s', 'incalendar' ), $args['place'] );
}
/* translators: %d: number of seats. */
$incalendar_lines[] = sprintf( esc_html( _n( 'Seats: %d', 'Seats: %d', (int) $args['seats'], 'incalendar' ) ), (int) $args['seats'] );
if ( $incalendar_names ) {
	$incalendar_lines[] = implode( ', ', $incalendar_names );
}
if ( $incalendar_join ) {
	$incalendar_lines[] = '';
	$incalendar_lines[] = esc_html__( 'Join the event:', 'incalendar' );
	$incalendar_lines[] = $incalendar_join['url'];
	if ( ! empty( $incalendar_join['notes'] ) ) {
		$incalendar_lines[] = $incalendar_join['notes'];
	}
}
if ( '' !== $incalendar_link ) {
	$incalendar_lines[] = '';
	$incalendar_lines[] = ! $incalendar_cancel ? esc_html__( 'To see your registration, open its page. The link is yours alone: keep this email to yourself.', 'incalendar' ) : esc_html__( 'To see your registration or cancel it, open its page. The link is yours alone: keep this email to yourself.', 'incalendar' );
	$incalendar_lines[] = $incalendar_link;
}
if ( '' !== $incalendar_sections ) {
	$incalendar_lines[] = '';
	$incalendar_lines[] = rtrim( $incalendar_sections, "\n" );
}

// Escaped as every template's output is; InCalendar_Registration_Mail::render() reads it back as plain text.
echo esc_html( implode( "\n", $incalendar_lines ) ) . "\n";
