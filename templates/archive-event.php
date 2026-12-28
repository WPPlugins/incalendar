<?php
/**
 * The events archive (classic themes; block themes use the block template
 * inCalendar registers, or their own site editor template).
 *
 * The theme's header and footer wrap the calendar, which opens in the
 * default view of Events → Settings. This template is served only while
 * the calendar lives on inCalendar's own page; when a page of the site is
 * chosen instead, the archive redirects there.
 *
 * To customize, copy this file to {your-theme}/incalendar/archive-event.php.
 * A theme file named archive-incalendar_event.php also takes precedence, as usual.
 * The page's main query holds one event, since this template does not loop
 * over posts. A copy that does should be named archive-incalendar_event.php instead.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

$incalendar_type = get_post_type_object( InCalendar_Post_Types::EVENT );
?>
<main class="incalendar-archive incalendar-archive-events incalendar-wrap">
	<header class="incalendar-archive-header">
		<h1><?php echo esc_html( $incalendar_type ? $incalendar_type->labels->name : __( 'Events', 'incalendar' ) ); ?></h1>
	</header>

	<?php echo InCalendar_Views::shortcode( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>
</main>
<?php
get_footer();
