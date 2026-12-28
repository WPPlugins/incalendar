<?php
/**
 * The Support tab of Events → Settings: where to ask for help, above the support log.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Support tab: a paragraph and a button that opens inCalendar's support forum
 * on wordpress.org (InCalendar_Brand::SUPPORT_URL) in a new tab, then the support
 * log (InCalendar_Logger::render()), which holds what support needs to know about
 * the site. InCalendar_Settings::render() shows it to users who can manage options,
 * after the settings form, so the Clear log form is never nested in it.
 */
class InCalendar_Support {

	/**
	 * The Support panel: where to ask for help, then the support log to share.
	 */
	public static function render() {
		?>
		<section class="incalendar-panel incalendar-support" aria-labelledby="incalendar-support-title">
			<h3 class="incalendar-panel__title" id="incalendar-support-title"><?php esc_html_e( 'Get help', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'If the calendar or an event page does not behave as expected, and the support log below does not explain it, ask in inCalendar\'s support forum on WordPress.org: say what is happening and on which page, and paste the parts of the log that bear on it.', 'incalendar' ); ?></p>
			<p class="incalendar-support__actions">
				<a class="incalendar-button incalendar-button--primary" href="<?php echo esc_url( InCalendar_Brand::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the support forum', 'incalendar' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'incalendar' ); ?></span></a>
			</p>
		</section>
		<?php
		InCalendar_Logger::render();
	}
}
