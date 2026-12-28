<?php
/**
 * Email, plain text: a registration canceled, the twin of emails/cancellation.php.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/cancellation-text.php.
 *
 * @var array $args The arguments of emails/cancellation.php.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_names = isset( $args['names'] ) ? (array) $args['names'] : array();
$incalendar_lines = array();
if ( ! empty( $args['whole'] ) ) {
	/* translators: 1: the event's title, 2: the date. */
	$incalendar_lines[] = sprintf( esc_html__( 'Your registration for %1$s, %2$s, is canceled.', 'incalendar' ), $args['title'], $args['date_label'] );
	if ( $incalendar_names ) {
		$incalendar_lines[] = implode( ', ', $incalendar_names );
	}
} else {
	/* translators: 1: the names of the seats canceled, 2: the event's title, 3: the date. */
	$incalendar_lines[] = sprintf( esc_html( _n( 'The seat of %1$s for %2$s, %3$s, is canceled.', 'The seats of %1$s for %2$s, %3$s, are canceled.', max( 1, count( $incalendar_names ) ), 'incalendar' ) ), implode( ', ', $incalendar_names ), $args['title'], $args['date_label'] );
}
$incalendar_lines[] = '';
$incalendar_lines[] = $args['event_url'];

// Escaped as every template's output is; InCalendar_Registration_Mail::render() reads it back as plain text.
echo esc_html( implode( "\n", $incalendar_lines ) ) . "\n";
