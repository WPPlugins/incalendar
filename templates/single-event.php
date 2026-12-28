<?php
/**
 * Single event page (classic themes; block themes use the block template
 * inCalendar registers, or their own site editor template).
 *
 * The theme's header and footer wrap the event: the title, the featured
 * image, and the content, where the event details box renders, and where
 * the link back to the calendar and the related events, placed in the
 * order the filter incalendar_layout_order gives (and left out when the filter
 * incalendar_layout_off turns them off), render too, so they show on block
 * themes as well. Nothing of the theme's blog post layout
 * (sharing, related posts) is used.
 *
 * To customize, copy this file to {your-theme}/incalendar/single-event.php.
 * A theme file named single-incalendar_event.php also takes precedence, as usual.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main class="incalendar-archive incalendar-single-event incalendar-wrap">
	<?php while ( have_posts() ) : ?>
		<?php the_post(); ?>
		<article id="post-<?php the_ID(); ?>" <?php post_class( 'incalendar-single' ); ?>>
			<header class="incalendar-single-header">
				<h1 class="incalendar-single-title"><?php the_title(); ?></h1>
			</header>

			<?php // An "All events" link that opens the content shows here, above the image, instead. ?>
			<?php echo InCalendar_Blocks::take_lead_back_link( get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>

			<?php if ( has_post_thumbnail() ) : ?>
				<figure class="incalendar-single-media">
					<?php the_post_thumbnail( 'large' ); ?>
				</figure>
			<?php endif; ?>

			<?php // The event details box, the link back and the related events are part of the content: InCalendar_Views::single_event_details(). ?>
			<div class="incalendar-single-content">
				<?php the_content(); ?>
			</div>
		</article>
	<?php endwhile; ?>
</main>
<?php
get_footer();
