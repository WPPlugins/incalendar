<?php
/**
 * Email, plain text: the team's notice of a registration or a cancellation, the twin
 * of emails/notice.php.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/notice-text.php.
 *
 * @var array $args The arguments of emails/notice.php, and 'sections_text': the plain
 *                   text an add-on adds before the link to the attendees; '' for none.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_names   = isset( $args['names'] ) ? (array) $args['names'] : array();
$incalendar_amount  = isset( $args['amount'] ) ? (string) $args['amount'] : '';
$incalendar_order   = isset( $args['order_url'] ) ? (string) $args['order_url'] : '';
$incalendar_section = isset( $args['sections_text'] ) ? (string) $args['sections_text'] : '';
$incalendar_lines   = array();
$incalendar_lines[] = ! empty( $args['canceled'] ) ? esc_html__( 'Registration canceled', 'incalendar' ) : esc_html__( 'New registration', 'incalendar' );
$incalendar_lines[] = '';
$incalendar_lines[] = $args['title'];
$incalendar_lines[] = $args['date_label'];
$incalendar_lines[] = '';
/* translators: %s: the registrant's name. */
$incalendar_lines[] = sprintf( esc_html__( 'Registrant: %s', 'incalendar' ), $args['registrant'] );
/* translators: %d: number of seats. */
$incalendar_lines[] = sprintf( esc_html( _n( 'Seats: %d', 'Seats: %d', (int) $args['seats'], 'incalendar' ) ), (int) $args['seats'] );
if ( $incalendar_names ) {
	$incalendar_lines[] = implode( ', ', $incalendar_names );
}
if ( '' !== $incalendar_amount ) {
	/* translators: %s: what the registration's order cost. */
	$incalendar_lines[] = sprintf( esc_html__( 'Amount paid: %s', 'incalendar' ), $incalendar_amount );
}
if ( '' !== $incalendar_order ) {
	$incalendar_lines[] = '';
	$incalendar_lines[] = esc_html__( 'View the order', 'incalendar' );
	$incalendar_lines[] = $incalendar_order;
}
if ( '' !== $incalendar_section ) {
	$incalendar_lines[] = '';
	$incalendar_lines[] = rtrim( $incalendar_section, "\n" );
}
$incalendar_lines[] = '';
$incalendar_lines[] = esc_html__( 'View attendees', 'incalendar' );
$incalendar_lines[] = $args['attendees_url'];

// Escaped as every template's output is; InCalendar_Registration_Mail::render() reads it back as plain text.
echo esc_html( implode( "\n", $incalendar_lines ) ) . "\n";
