<?php
/**
 * "Your registration": what a registration's own link shows on its event's
 * page, in place of the event's content (InCalendar_Registration_Page). The date,
 * who registered and the name of each seat; an online event's join link and
 * instructions while the registration is confirmed; and "Cancel
 * registration", confirmed in place, which posts the registration and its key
 * to admin-post.php with a nonce for that registration. The sections an add-on
 * adds come before the cancel; a registration that cannot be canceled here says,
 * in place of the cancel, "To cancel, write to the organizer".
 *
 * To customize, copy this file to {your-theme}/incalendar/registration.php.
 *
 * @var array $args {
 *     @type string      $state           'valid', 'invalid' (a wrong key, another event's registration, no link) or 'ended'.
 *     @type int         $event_id        The event.
 *     @type object|null $registration    The registration, when valid.
 *     @type string      $date_label      Its date ("October 20, 7:00 PM"), or its series ("For all 8 dates, October 20 to December 8").
 *     @type object[]    $attendees       Its seats: the confirmed ones, or every one of a registration no longer confirmed.
 *     @type array|null  $join            'url' and 'notes' of an online event, for a confirmed registration; null otherwise.
 *     @type bool        $cancel          Whether it can be canceled here.
 *     @type string      $action_url      admin-post.php.
 *     @type string      $nonce_action    The cancel form's nonce action.
 *     @type string      $key             The key of the link, which authorizes the cancel.
 *     @type bool        $write_organizer Whether to say "To cancel, write to the organizer": one that cannot be canceled here, before the date starts.
 *     @type string      $organizer_email The organizer's public email; '' when there is none.
 *     @type string      $sections        HTML an add-on adds before the cancel; '' for none. Filtered here, where it is printed.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_registration = isset( $args['registration'] ) ? $args['registration'] : null;
$incalendar_state        = isset( $args['state'] ) ? (string) $args['state'] : 'invalid';
?>
<section class="incalendar-wrap incalendar-my-registration" id="incalendar-my-registration" aria-labelledby="incalendar-my-registration-title">
	<h2 class="incalendar-my-registration__title" id="incalendar-my-registration-title"><?php esc_html_e( 'Your registration', 'incalendar' ); ?></h2>

	<?php if ( 'invalid' === $incalendar_state || ! $incalendar_registration ) : ?>
		<?php if ( 'ended' === $incalendar_state ) : ?>
			<p class="incalendar-my-registration__message"><?php esc_html_e( 'This registration has ended.', 'incalendar' ); ?></p>
		<?php else : ?>
			<p class="incalendar-my-registration__message"><?php esc_html_e( 'This link is not valid. Use the link in your latest email.', 'incalendar' ); ?></p>
		<?php endif; ?>
	<?php else : ?>
		<?php if ( 'canceled' === $incalendar_registration->status ) : ?>
			<p class="incalendar-my-registration__message incalendar-my-registration__message--canceled"><?php esc_html_e( 'This registration is canceled.', 'incalendar' ); ?></p>
		<?php elseif ( 'spam' === $incalendar_registration->status ) : ?>
			<p class="incalendar-my-registration__message"><?php esc_html_e( 'Your registration is waiting for review.', 'incalendar' ); ?></p>
		<?php endif; ?>

		<dl class="incalendar-my-registration__details">
			<div>
				<dt><?php esc_html_e( 'Date', 'incalendar' ); ?></dt>
				<dd><?php echo esc_html( $args['date_label'] ); ?></dd>
			</div>
			<div>
				<dt><?php esc_html_e( 'Registered by', 'incalendar' ); ?></dt>
				<dd><?php echo esc_html( $incalendar_registration->name ); ?></dd>
			</div>
			<?php if ( $args['attendees'] ) : ?>
				<div>
					<dt><?php esc_html_e( 'Seats', 'incalendar' ); ?></dt>
					<dd>
						<ul class="incalendar-my-registration__attendees">
							<?php foreach ( $args['attendees'] as $incalendar_attendee ) : ?>
								<li><?php echo esc_html( $incalendar_attendee->name ); ?></li>
							<?php endforeach; ?>
						</ul>
					</dd>
				</div>
			<?php endif; ?>
		</dl>

		<?php if ( ! empty( $args['join'] ) ) : ?>
			<div class="incalendar-my-registration__join">
				<a class="incalendar-my-registration__join-link" href="<?php echo esc_url( $args['join']['url'] ); ?>" rel="noopener noreferrer" target="_blank"><?php esc_html_e( 'Join the event', 'incalendar' ); ?> <?php echo InCalendar_Views::icon( 'external' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup. ?><span class="incalendar-sr"> <?php esc_html_e( '(opens in a new tab)', 'incalendar' ); ?></span></a>
				<?php if ( '' !== (string) $args['join']['notes'] ) : ?>
					<p class="incalendar-my-registration__notes"><?php echo wp_kses( nl2br( esc_html( $args['join']['notes'] ) ), array( 'br' => array() ) ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( isset( $args['sections'] ) && '' !== (string) $args['sections'] ) : ?>
			<?php echo wp_kses( (string) $args['sections'], InCalendar_Templates::allowed_html( 'sections' ) ); ?>
		<?php endif; ?>

		<?php if ( ! empty( $args['write_organizer'] ) ) : ?>
			<?php if ( '' !== (string) $args['organizer_email'] ) : ?>
				<p class="incalendar-my-registration__write"><?php esc_html_e( 'To cancel, write to the organizer:', 'incalendar' ); ?> <a href="<?php echo esc_url( 'mailto:' . $args['organizer_email'] ); ?>"><?php echo esc_html( $args['organizer_email'] ); ?></a></p>
			<?php else : ?>
				<p class="incalendar-my-registration__write"><?php esc_html_e( 'To cancel, write to the organizer.', 'incalendar' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( ! empty( $args['cancel'] ) ) : ?>
			<details class="incalendar-my-registration__cancel">
				<summary class="incalendar-my-registration__toggle"><?php esc_html_e( 'Cancel registration', 'incalendar' ); ?></summary>
				<form class="incalendar-my-registration__confirm" action="<?php echo esc_url( $args['action_url'] ); ?>" method="post">
					<p><?php esc_html_e( 'Every seat of this registration is given back, and an email confirms it.', 'incalendar' ); ?></p>
					<input type="hidden" name="action" value="<?php echo esc_attr( InCalendar_Registration_Page::CANCEL_ACTION ); ?>">
					<input type="hidden" name="registration" value="<?php echo esc_attr( (int) $incalendar_registration->id ); ?>">
					<input type="hidden" name="key" value="<?php echo esc_attr( $args['key'] ); ?>">
					<?php wp_nonce_field( $args['nonce_action'], '_wpnonce', false ); ?>
					<button type="submit" class="incalendar-my-registration__button"><?php esc_html_e( 'Cancel my registration', 'incalendar' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
	<?php endif; ?>
</section>
