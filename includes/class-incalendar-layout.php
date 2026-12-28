<?php
/**
 * Where inCalendar adds the registration form to an event whose content does not place the
 * Registration block: after the last top-level block that holds something the Event
 * layout settings put before the form, as if the block were there.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The form's place in an event's content.
 */
class InCalendar_Layout {

	/** The parts the automatic details box and the details block show. */
	const DETAIL_PARTS = array( 'event-date', 'event-venue', 'event-organizer', 'event-cost', 'event-website', 'event-categories', 'event-map', 'add-to-calendar' );

	/** The order of a new install: what the filter incalendar_layout_order answers when nothing listens. */
	const DEFAULT_ORDER = array( 'event-date', 'event-venue', 'event-organizer', 'event-cost', 'event-website', 'event-categories', 'event-map', 'add-to-calendar', 'event-registration', 'description' );

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		// Before do_blocks() at 9, so the form's block renders as if the event placed it.
		add_filter( 'the_content', array( __CLASS__, 'place_form' ), 8 );
	}

	/**
	 * The order the form's place follows: "In every new event" when it holds the
	 * Registration block, else the default order, where the form follows Add to calendar.
	 *
	 * @return string[] Parts and 'description'.
	 */
	public static function reference_order() {
		$active = InCalendar_Blocks::active_parts();

		return in_array( 'event-registration', $active, true ) ? $active : self::DEFAULT_ORDER;
	}

	/**
	 * What the reference order puts before the Registration block.
	 *
	 * @return string[] Parts and 'description'.
	 */
	public static function before_form() {
		$order = self::reference_order();

		return array_slice( $order, 0, (int) array_search( 'event-registration', $order, true ) );
	}

	/**
	 * Whether the description comes before the form.
	 *
	 * @return bool
	 */
	public static function description_first() {
		return in_array( 'description', self::before_form(), true );
	}

	/**
	 * The parts a block is or contains, at any depth. The details block is every detail part.
	 *
	 * @param array $block A block, as parse_blocks() reads it.
	 * @return string[]
	 */
	public static function parts_in( array $block ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( 'incalendar/event-details' === $name ) {
			return self::DETAIL_PARTS;
		}
		if ( 0 === strpos( $name, 'incalendar/' ) && in_array( substr( $name, strlen( 'incalendar/' ) ), InCalendar_Blocks::PARTS, true ) ) {
			return array( substr( $name, strlen( 'incalendar/' ) ) );
		}
		$parts = array();
		foreach ( isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array() as $inner ) {
			$parts = array_merge( $parts, self::parts_in( (array) $inner ) );
		}

		return array_values( array_unique( $parts ) );
	}

	/**
	 * What a top-level block holds: its parts, else the description. The whitespace between
	 * blocks and a spacer hold nothing, so neither ever anchors the form.
	 *
	 * @param array $block A block, as parse_blocks() reads it.
	 * @return string[] Parts, or 'description'.
	 */
	public static function holds( array $block ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : null;
		if ( null === $name ) {
			return '' === trim( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' ) ? array() : array( 'description' );
		}
		if ( 'core/spacer' === $name ) {
			return array();
		}
		$parts = self::parts_in( $block );

		return $parts ? $parts : array( 'description' );
	}

	/**
	 * Where the form goes among the top-level blocks: after the last one that holds
	 * something the reference order puts before the form; first when none does.
	 *
	 * @param array $blocks The content's top-level blocks.
	 * @return int The index to insert at.
	 */
	public static function form_index( array $blocks ) {
		$before = self::before_form();
		$index  = 0;
		foreach ( array_values( $blocks ) as $i => $block ) {
			if ( array_intersect( self::holds( (array) $block ), $before ) ) {
				$index = $i + 1;
			}
		}

		return $index;
	}

	/**
	 * The content with a Registration block at the form's place, written back as WordPress
	 * 6.8 writes post content with hooked blocks.
	 *
	 * @param string $content Content with blocks.
	 * @return string
	 */
	public static function insert_form( $content ) {
		$blocks = parse_blocks( (string) $content );
		array_splice(
			$blocks,
			self::form_index( $blocks ),
			0,
			array(
				array(
					'blockName'    => 'incalendar/event-registration',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			)
		);

		return serialize_blocks( $blocks );
	}

	/**
	 * Whether inCalendar adds the form to the content being filtered: the event's own page, in
	 * the loop of the main query, without the theme's own event template, for an event that
	 * takes registrations and whose content does not place the Registration block.
	 *
	 * @return bool
	 */
	public static function adds_form() {
		$event_id = (int) get_the_ID();

		return is_singular( InCalendar_Post_Types::EVENT )
			&& in_the_loop()
			&& is_main_query()
			&& (int) get_queried_object_id() === $event_id
			&& ! InCalendar_Blocks::custom_single()
			&& ! has_block( 'incalendar/event-registration', $event_id )
			&& InCalendar_Registration::available( $event_id );
	}

	/**
	 * Puts the Registration block at the form's place in content with blocks. Content
	 * without blocks is left alone, since a block in it would turn wpautop off:
	 * InCalendar_Views::single_event_details() adds the form to it. Filter the_content, priority 8.
	 *
	 * @param string $content The content, before its blocks render.
	 * @return string
	 */
	public static function place_form( $content ) {
		if ( ! has_blocks( (string) $content ) || ! self::adds_form() ) {
			return $content;
		}

		return self::insert_form( (string) $content );
	}
}
