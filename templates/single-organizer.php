<?php
/**
 * The page of an organizer (classic themes; block themes use the block
 * template inCalendar registers on WordPress 6.7 and later, or their own): its
 * name, its image, its details (phone, email and website) and its
 * description, then the calendar limited to the organizer, with the List,
 * Month and Day views. The theme's header and footer wrap it; its post meta
 * (author, date) is left out.
 *
 * To customize, copy this file to {your-theme}/incalendar/single-organizer.php.
 * A theme file named single-incalendar_organizer.php also takes precedence, as usual:
 * the organizer's content then brings its details and its upcoming events.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main class="incalendar-archive incalendar-single-place incalendar-single-organizer incalendar-wrap">
	<?php while ( have_posts() ) : ?>
		<?php the_post(); ?>
		<article id="post-<?php the_ID(); ?>" <?php post_class( 'incalendar-place' ); ?>>
			<header class="incalendar-single-header">
				<h1 class="incalendar-single-title"><?php the_title(); ?></h1>
			</header>

			<?php if ( has_post_thumbnail() ) : ?>
				<figure class="incalendar-single-media">
					<?php the_post_thumbnail( 'large' ); ?>
				</figure>
			<?php endif; ?>

			<?php // Nothing for an organizer waiting for its password: its content shows the password form. ?>
			<?php echo InCalendar_Theme::place_details( get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>

			<div class="incalendar-single-content">
				<?php the_content(); ?>
			</div>

			<?php echo InCalendar_Views::place_calendar( get_post() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>
		</article>
	<?php endwhile; ?>
</main>
<?php
get_footer();
