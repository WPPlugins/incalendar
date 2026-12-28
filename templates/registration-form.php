<?php
/**
 * The registration form of an event, or what it says instead: the event is canceled or
 * postponed, or registration is closed or full.
 *
 * To customize, copy this file to {your-theme}/incalendar/registration-form.php and edit the
 * copy. Keep the data-incalendar-* attributes and the fields' names, which the form's script and
 * the server read, and keep the field named $args['trap'] hidden from people: it is a trap
 * for bots, and whoever fills it in is told they registered and stored nowhere. The
 * classes incalendar-input and incalendar-select give the fields inCalendar's look, which takes the
 * theme's font and text color; the --incalendar-field-* properties adjust it. Keep the span
 * incalendar-select-wrap around each menu: it draws the menu's chevron.
 *
 * @var array $args {
 *     @type int    $event_id         The event.
 *     @type array  $state            InCalendar_Registration::state(): 'status', 'message', 'series',
 *                                    'dates' (each 'key', 'label', 'left', 'full', 'note'),
 *                                    'max', 'threshold' and 'online'.
 *     @type string $notice           The result of a registration sent without the script, HTML, or ''.
 *     @type int    $max_rows         How many seats the form offers.
 *     @type string $trap             The name of the trap field.
 *     @type string $challenge        HTML a plugin adds before the button (incalendar_registration_form_fields).
 *     @type string $privacy_url      The site's privacy policy, or ''.
 *     @type string $availability_url The availability route.
 *     @type string $submit_url       The registrations route.
 *     @type string $action_url       admin-post.php, for the form without the script.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_state  = $args['state'];
$incalendar_id     = 'incalendar-registration-' . (int) $args['event_id'];
$incalendar_open   = 'open' === $incalendar_state['status'];
$incalendar_rows   = max( 1, (int) $args['max_rows'] );
$incalendar_series = ! empty( $incalendar_state['series'] );
$incalendar_first  = $incalendar_state['dates'] ? $incalendar_state['dates'][0] : null;
?>
<section class="incalendar-wrap incalendar-registration" id="<?php echo esc_attr( $incalendar_id ); ?>" aria-labelledby="<?php echo esc_attr( $incalendar_id . '-title' ); ?>" data-incalendar-registration data-incalendar-availability="<?php echo esc_url( $args['availability_url'] ); ?>" data-incalendar-submit="<?php echo esc_url( $args['submit_url'] ); ?>" data-incalendar-failed="<?php echo esc_attr( InCalendar_Registration::message( 'failed' ) ); ?>">
	<h2 class="incalendar-registration__title" id="<?php echo esc_attr( $incalendar_id . '-title' ); ?>"><?php esc_html_e( 'Register', 'incalendar' ); ?></h2>
	<div class="incalendar-registration__live" data-incalendar-registration-live aria-live="polite"><?php echo wp_kses_post( $args['notice'] ); ?></div>
	<p class="incalendar-registration__status" data-incalendar-registration-status<?php echo $incalendar_open ? ' hidden' : ''; ?>><?php echo esc_html( $incalendar_state['message'] ); ?></p>
	<form class="incalendar-registration__form" method="post" action="<?php echo esc_url( $args['action_url'] ); ?>" data-incalendar-registration-form<?php echo $incalendar_open ? '' : ' hidden'; ?>>
		<input type="hidden" name="action" value="incalendar_register">
		<input type="hidden" name="event_id" value="<?php echo esc_attr( (int) $args['event_id'] ); ?>">
		<?php if ( $incalendar_series ) : ?>
			<input type="hidden" name="date" value="">
			<p class="incalendar-registration__field incalendar-registration__series" data-incalendar-registration-series data-incalendar-left="<?php echo esc_attr( $incalendar_first && null !== $incalendar_first['left'] ? (string) $incalendar_first['left'] : '' ); ?>"><?php echo esc_html( $incalendar_first ? $incalendar_first['label'] . ( '' !== $incalendar_first['note'] ? ' — ' . $incalendar_first['note'] : '' ) : '' ); ?></p>
		<?php else : ?>
			<p class="incalendar-registration__field">
				<label for="<?php echo esc_attr( $incalendar_id . '-date' ); ?>"><?php esc_html_e( 'Date', 'incalendar' ); ?></label>
				<span class="incalendar-select-wrap">
					<select class="incalendar-select" id="<?php echo esc_attr( $incalendar_id . '-date' ); ?>" name="date" required data-incalendar-registration-date>
						<?php foreach ( $incalendar_state['dates'] as $incalendar_date ) : ?>
							<option value="<?php echo esc_attr( $incalendar_date['key'] ); ?>" data-incalendar-left="<?php echo esc_attr( null === $incalendar_date['left'] ? '' : (string) $incalendar_date['left'] ); ?>"<?php echo $incalendar_date['full'] ? ' disabled' : ''; ?>><?php echo esc_html( '' !== $incalendar_date['note'] ? $incalendar_date['label'] . ' — ' . $incalendar_date['note'] : $incalendar_date['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</span>
			</p>
		<?php endif; ?>
		<p class="incalendar-registration__field" data-incalendar-registration-seats-field hidden>
			<label for="<?php echo esc_attr( $incalendar_id . '-seats' ); ?>"><?php esc_html_e( 'Seats', 'incalendar' ); ?></label>
			<span class="incalendar-select-wrap">
				<select class="incalendar-select" id="<?php echo esc_attr( $incalendar_id . '-seats' ); ?>" name="seats" data-incalendar-registration-seats>
					<?php for ( $incalendar_i = 1; $incalendar_i <= $incalendar_rows; $incalendar_i++ ) : ?>
						<option value="<?php echo esc_attr( $incalendar_i ); ?>"><?php echo esc_html( number_format_i18n( $incalendar_i ) ); ?></option>
					<?php endfor; ?>
				</select>
			</span>
		</p>
		<p class="incalendar-registration__field">
			<label for="<?php echo esc_attr( $incalendar_id . '-name' ); ?>"><?php esc_html_e( 'Your name', 'incalendar' ); ?></label>
			<input class="incalendar-input" type="text" id="<?php echo esc_attr( $incalendar_id . '-name' ); ?>" name="name" maxlength="100" autocomplete="name" required>
		</p>
		<p class="incalendar-registration__field">
			<label for="<?php echo esc_attr( $incalendar_id . '-email' ); ?>"><?php esc_html_e( 'Your email', 'incalendar' ); ?></label>
			<input class="incalendar-input" type="email" id="<?php echo esc_attr( $incalendar_id . '-email' ); ?>" name="email" maxlength="254" autocomplete="email" required aria-describedby="<?php echo esc_attr( $incalendar_id . '-email-note' ); ?>">
			<span class="incalendar-registration__note" id="<?php echo esc_attr( $incalendar_id . '-email-note' ); ?>"><?php esc_html_e( 'Your confirmation goes here.', 'incalendar' ); ?></span>
		</p>
		<p class="incalendar-registration__note" data-incalendar-registration-nojs><?php esc_html_e( 'Name each seat, yours too. The seats left without a name are not taken.', 'incalendar' ); ?></p>
		<?php for ( $incalendar_i = 1; $incalendar_i <= $incalendar_rows; $incalendar_i++ ) : ?>
			<?php $incalendar_seat = $incalendar_id . '-seat-' . $incalendar_i; ?>
			<fieldset class="incalendar-registration__seat" data-incalendar-registration-seat="<?php echo esc_attr( $incalendar_i ); ?>">
				<legend>
					<?php
					/* translators: %d: the seat's number. */
					echo esc_html( sprintf( __( 'Seat %d', 'incalendar' ), $incalendar_i ) );
					?>
				</legend>
				<p class="incalendar-registration__field">
					<label for="<?php echo esc_attr( $incalendar_seat . '-name' ); ?>"><?php esc_html_e( 'Name', 'incalendar' ); ?></label>
					<input class="incalendar-input" type="text" id="<?php echo esc_attr( $incalendar_seat . '-name' ); ?>" name="<?php echo esc_attr( 'attendees[' . $incalendar_i . '][name]' ); ?>" maxlength="100" autocomplete="off"<?php echo 1 === $incalendar_i ? ' required' : ''; ?>>
				</p>
				<p class="incalendar-registration__field">
					<label for="<?php echo esc_attr( $incalendar_seat . '-email' ); ?>"><?php esc_html_e( 'Email (optional)', 'incalendar' ); ?></label>
					<input class="incalendar-input" type="email" id="<?php echo esc_attr( $incalendar_seat . '-email' ); ?>" name="<?php echo esc_attr( 'attendees[' . $incalendar_i . '][email]' ); ?>" maxlength="254" autocomplete="off">
				</p>
			</fieldset>
		<?php endfor; ?>
		<p class="incalendar-registration__trap" aria-hidden="true">
			<label for="<?php echo esc_attr( $incalendar_id . '-trap' ); ?>"><?php esc_html_e( 'Leave this field empty', 'incalendar' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $incalendar_id . '-trap' ); ?>" name="<?php echo esc_attr( $args['trap'] ); ?>" value="" tabindex="-1" autocomplete="off">
		</p>
		<?php echo wp_kses( (string) $args['challenge'], InCalendar_Templates::allowed_html( 'form_fields' ) ); // A challenge's HTML, which a plugin adds through incalendar_registration_form_fields. ?>
		<p class="incalendar-registration__privacy">
			<?php esc_html_e( 'The names and emails you give are used for this registration and its emails.', 'incalendar' ); ?>
			<?php if ( '' !== (string) $args['privacy_url'] ) : ?>
				<a href="<?php echo esc_url( $args['privacy_url'] ); ?>"><?php esc_html_e( 'Privacy policy', 'incalendar' ); ?></a>
			<?php endif; ?>
		</p>
		<p class="incalendar-registration__actions">
			<button type="submit" class="incalendar-registration__submit" data-incalendar-busy="<?php esc_attr_e( 'Registering…', 'incalendar' ); ?>"><?php esc_html_e( 'Register', 'incalendar' ); ?></button>
		</p>
	</form>
</section>
