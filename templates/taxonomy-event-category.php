<?php
/**
 * The page of a term of an event taxonomy: an event category, or a term of one
 * of the taxonomies an add-on registers (classic themes; block themes use the block
 * templates inCalendar registers on WordPress 6.7 and later, or their own). The
 * term's name, description and child terms, then the calendar limited to the
 * term and the terms under it.
 *
 * To customize, copy this file to {your-theme}/incalendar/taxonomy-event-category.php.
 * An older copy keeps working as it did: InCalendar_Query::by_term() and
 * InCalendar_Views::render_rows() still list a term's events.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

$incalendar_term = get_queried_object();
?>
<main class="incalendar-archive incalendar-archive-term incalendar-wrap">
	<header class="incalendar-archive-header">
		<h1><?php echo esc_html( $incalendar_term->name ); ?></h1>
		<?php if ( ! empty( $incalendar_term->description ) ) : ?>
			<div class="incalendar-term-description"><?php echo wp_kses_post( wpautop( $incalendar_term->description ) ); ?></div>
		<?php endif; ?>
		<?php echo InCalendar_Views::term_children( $incalendar_term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>
	</header>

	<?php echo InCalendar_Views::calendar( array(), $incalendar_term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?>
</main>
<?php
get_footer();
