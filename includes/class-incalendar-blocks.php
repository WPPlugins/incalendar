<?php
/**
 * Block editor support: event meta in the REST API, the blocks, and the layout new events open with.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gutenberg support: event meta in the REST API, the blocks, the layout new
 * events open with, and occurrence rebuilds after block-editor saves.
 *
 * The event's data (date, venue, organizer, cost, website, recurrence) lives
 * in post meta and is edited in one place, the "Event" panel of the editor
 * sidebar, which the classic meta box mirrors. The blocks only show it:
 *
 * - incalendar/event-details: the whole details box in one block, as events
 *   created before the parts have it.
 * - The parts (parts()): one block per piece of the box, which a new event
 *   opens with, arranged as LAYOUT. They can be moved, removed, and replaced.
 *
 * Every block is dynamic: PHP renders it through the theme-overridable
 * templates (templates/blocks/), so the markup stays correct on posts saved
 * long ago. A theme can also replace a part with a block of its own: a block
 * named {theme}/event-date, or one named through the incalendar_block_replacements
 * filter, renders wherever incalendar/event-date would (replacement()).
 */
class InCalendar_Blocks {

	/**
	 * The parts of the details box, each a block incalendar/{part} rendered by templates/blocks/{part}.php.
	 */
	const PARTS = array( 'back-link', 'event-date', 'event-venue', 'event-organizer', 'event-cost', 'event-website', 'event-categories', 'event-map', 'add-to-calendar', 'event-registration', 'more-events', 'event-nav' );

	/**
	 * The parts being rendered right now, so a theme's replacement block that
	 * prints inCalendar's own part inside it does not loop.
	 *
	 * @var string[]
	 */
	private static $rendering = array();

	/**
	 * The events whose leading "All events" link was already printed above the
	 * featured image, so the block in the content prints nothing more.
	 *
	 * @var array
	 */
	private static $back_link_moved = array();

	/**
	 * What each part is, for the filters incalendar_layout_order and incalendar_layout_off and the layout itself.
	 *
	 * @return array By part: 'title', 'description', 'kind' ('hero', 'row', 'wide' or 'after' the
	 *               description), 'required' (cannot be turned off), 'rows' (the detail rows it
	 *               shows; 'taxonomies' for every taxonomy row), 'meta' (the meta key it shows).
	 */
	public static function part_info() {
		return array(
			'back-link'        => array(
				'title'       => __( 'All events link', 'incalendar' ),
				'description' => __( 'A link back to the calendar: inCalendar\'s page, or the page chosen under Display.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '',
			),
			'event-date'       => array(
				'title'       => __( 'Event date', 'incalendar' ),
				'description' => __( 'The date badge and when the event takes place.', 'incalendar' ),
				'kind'        => 'hero',
				'required'    => true,
				'rows'        => array( 'when' ),
				'meta'        => '',
			),
			'event-venue'      => array(
				'title'       => __( 'Venue', 'incalendar' ),
				'description' => __( 'Where it takes place, with the address and a map link.', 'incalendar' ),
				'kind'        => 'row',
				'required'    => false,
				'rows'        => array( 'where' ),
				'meta'        => '_incalendar_venue_id',
			),
			'event-organizer'  => array(
				'title'       => __( 'Organizer', 'incalendar' ),
				'description' => __( 'Who organizes it, linked to their page.', 'incalendar' ),
				'kind'        => 'row',
				'required'    => false,
				'rows'        => array( 'organizer' ),
				'meta'        => '_incalendar_organizer_id',
			),
			'event-cost'       => array(
				'title'       => __( 'Cost', 'incalendar' ),
				'description' => __( 'What it costs, as written.', 'incalendar' ),
				'kind'        => 'row',
				'required'    => false,
				'rows'        => array( 'cost' ),
				'meta'        => '_incalendar_cost',
			),
			'event-website'    => array(
				'title'       => __( 'Website', 'incalendar' ),
				'description' => __( 'A link to the event\'s own website.', 'incalendar' ),
				'kind'        => 'row',
				'required'    => false,
				'rows'        => array( 'website' ),
				'meta'        => '_incalendar_url',
			),
			'event-categories' => array(
				'title'       => __( 'Categories', 'incalendar' ),
				'description' => __( 'Its categories, tags and the other taxonomies events have, as chips.', 'incalendar' ),
				'kind'        => 'row',
				'required'    => false,
				'rows'        => array( 'taxonomies' ),
				'meta'        => '',
			),
			'event-map'        => array(
				'title'       => __( 'Map', 'incalendar' ),
				'description' => __( 'The venue\'s map, when it has coordinates.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '',
			),
			'add-to-calendar'  => array(
				'title'       => __( 'Add to calendar', 'incalendar' ),
				'description' => __( 'The menu for Google, Apple, Outlook and Yahoo calendars.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '',
			),
			'event-registration' => array(
				'title'       => __( 'Registration', 'incalendar' ),
				'description' => __( 'The form that takes registrations, while the event takes them, with the seats left.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '_incalendar_registration',
			),
			'more-events'      => array(
				'title'       => __( 'Related events', 'incalendar' ),
				'description' => __( 'Upcoming events sharing a category, with a link to the calendar.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '',
			),
			'event-nav'        => array(
				'title'       => __( 'Previous and next events', 'incalendar' ),
				'description' => __( 'Links to the events just before and after this one in the calendar.', 'incalendar' ),
				'kind'        => 'wide',
				'required'    => false,
				'rows'        => array(),
				'meta'        => '',
			),
			// Not a block: the event's own text. On the board, so the blocks go above or below it.
			'description'      => array(
				'title'       => __( 'Description', 'incalendar' ),
				'description' => __( 'The event\'s own text. Blocks above it show before it, blocks below it after.', 'incalendar' ),
				'kind'        => 'content',
				'required'    => true,
				'rows'        => array(),
				'meta'        => '',
			),
		);
	}

	/**
	 * The views the calendar renders on this site (InCalendar_Views::view_labels()), as the calendar block's View
	 * lists them.
	 *
	 * @return array Each 'value' (the view) and 'label'.
	 */
	private static function editor_views() {
		$views = array();
		foreach ( InCalendar_Views::view_labels() as $value => $label ) {
			$views[] = array(
				'value' => $value,
				'label' => $label,
			);
		}

		return $views;
	}

	/**
	 * How many related events the Related events block lists by default: three, unless an
	 * add-on answers otherwise (filter incalendar_related_count), kept between 1 and 12.
	 *
	 * @return int
	 */
	public static function related_count() {
		/**
		 * Filters how many related events the Related events block lists by default.
		 *
		 * @param int $count The default, 3.
		 */
		return max( 1, min( 12, (int) apply_filters( 'incalendar_related_count', 3 ) ) );
	}

	/**
	 * Whether an event's content opens with the "All events" link block, which then
	 * belongs above the event rather than inside its content.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function leads_with_back_link( $event_id ) {
		$post = get_post( $event_id );
		if ( ! $post || ! has_block( 'incalendar/back-link', $post ) ) {
			return false;
		}
		foreach ( parse_blocks( $post->post_content ) as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue; // Whitespace between blocks.
			}
			return 'incalendar/back-link' === $block['blockName'];
		}

		return false;
	}

	/**
	 * The leading "All events" link, printed where the template puts it (under the
	 * title, above the featured image); the block in the content then prints nothing.
	 *
	 * @param int $event_id The event.
	 * @return string '' when the event does not lead with the link, or it is off.
	 */
	public static function take_lead_back_link( $event_id ) {
		if ( ! self::leads_with_back_link( $event_id ) || self::is_off( 'back-link' ) || isset( self::$back_link_moved[ $event_id ] ) ) {
			return '';
		}
		$html = self::render_part( 'back-link', array(), null, $event_id );
		if ( '' === $html ) {
			return '';
		}
		self::$back_link_moved[ $event_id ] = true;

		return str_replace( 'class="incalendar-single-back"', 'class="incalendar-single-back incalendar-single-back-lead"', $html );
	}

	/**
	 * On a block theme the featured image block renders before the content: the
	 * leading "All events" link of a single event is printed just before it.
	 *
	 * @param string $html  The featured image block's HTML.
	 * @param array  $block The parsed block.
	 * @return string
	 */
	public static function lead_back_link_before_image( $html, $block ) {
		if ( ! is_singular( InCalendar_Post_Types::EVENT ) || ! is_main_query() || is_admin() ) {
			return $html;
		}
		$event_id = (int) get_the_ID();
		if ( ! $event_id || get_post_type( $event_id ) !== InCalendar_Post_Types::EVENT ) {
			return $html;
		}

		return self::take_lead_back_link( $event_id ) . $html;
	}

	/**
	 * What the Event layout board lists: the parts and the description.
	 *
	 * @return string[]
	 */
	public static function board_items() {
		return array_merge( self::PARTS, array( 'description' ) );
	}

	/**
	 * Whether the theme has an event template of its own that places inCalendar's
	 * blocks: then a new event opens with its description only, nothing is added
	 * to the content, and only the blocks turned off matter. Never, unless an add-on
	 * says so (filter incalendar_layout_custom_template).
	 *
	 * @return bool
	 */
	public static function custom_single() {
		/**
		 * Filters whether the theme has an event template of its own that places inCalendar's blocks.
		 *
		 * @param bool $custom The default, false.
		 */
		return (bool) apply_filters( 'incalendar_layout_custom_template', false );
	}

	/**
	 * A list of parts as an add-on hands it over: known parts, once each, in order; an entry
	 * that is not a scalar is skipped. Public so an add-on cleans a list of parts it stores
	 * exactly as inCalendar reads it.
	 *
	 * @param mixed $list The list.
	 * @return string[]
	 */
	public static function clean_parts( $list ) {
		$parts = array();
		foreach ( (array) $list as $part ) {
			if ( ! is_scalar( $part ) ) {
				continue;
			}
			$part = sanitize_key( (string) $part );
			if ( in_array( $part, self::board_items(), true ) && ! in_array( $part, $parts, true ) ) {
				$parts[] = $part;
			}
		}

		return $parts;
	}

	/**
	 * The parts turned off on this site (none, unless an add-on turns some off: filter
	 * incalendar_layout_off): not offered in the editor, their fields hidden, nothing shown
	 * on the site. What was saved for them stays, and comes back when they are turned on
	 * again. The date can never be turned off: the calendar needs it.
	 *
	 * @return string[]
	 */
	public static function off_parts() {
		/**
		 * Filters the parts turned off on the site.
		 *
		 * @param string[] $parts The default, none.
		 */
		$off = apply_filters( 'incalendar_layout_off', array() );

		return array_values( array_diff( self::clean_parts( is_array( $off ) ? $off : array() ), array( 'event-date', 'description' ) ) );
	}

	/**
	 * Whether a part is turned off on this site.
	 *
	 * @param string $part Key of PARTS.
	 * @return bool
	 */
	public static function is_off( $part ) {
		return in_array( $part, self::off_parts(), true );
	}

	/**
	 * What a new event opens with, in order: the parts in "every new event" (the default
	 * order, unless an add-on sets another: filter incalendar_layout_order), less what is
	 * turned off, and the description among them. With a custom event template, the
	 * description alone.
	 *
	 * @return string[] Parts and 'description'.
	 */
	public static function active_parts() {
		if ( self::custom_single() ) {
			return array( 'description' );
		}
		/**
		 * Filters the order of the parts a new event opens with.
		 *
		 * @param string[] $parts The default, InCalendar_Layout::DEFAULT_ORDER.
		 */
		$order = apply_filters( 'incalendar_layout_order', InCalendar_Layout::DEFAULT_ORDER );
		$parts = array_values( array_diff( self::clean_parts( is_array( $order ) ? $order : InCalendar_Layout::DEFAULT_ORDER ), self::off_parts() ) );
		if ( ! in_array( 'description', $parts, true ) ) {
			$parts[] = 'description';
		}

		return $parts;
	}

	/**
	 * The detail rows a part shows, as keys of InCalendar_Views::event_detail_rows().
	 *
	 * @param string $part Key of PARTS.
	 * @return string[] Row keys; 'taxonomies' stands for every taxonomy row.
	 */
	private static function part_rows( $part ) {
		$info = self::part_info();

		return isset( $info[ $part ] ) ? $info[ $part ]['rows'] : array();
	}

	/**
	 * The detail rows without those of the parts turned off, for the details box.
	 *
	 * @param array $rows Rows by key, as InCalendar_Views::event_detail_rows() builds them.
	 * @return array
	 */
	public static function filter_rows( array $rows ) {
		foreach ( self::off_parts() as $part ) {
			foreach ( self::part_rows( $part ) as $key ) {
				if ( 'taxonomies' === $key ) {
					foreach ( array_keys( $rows ) as $row_key ) {
						if ( in_array( $row_key, array( 'categories', 'tags' ), true ) || 0 === strpos( $row_key, 'tax-' ) ) {
							unset( $rows[ $row_key ] );
						}
					}
				} else {
					unset( $rows[ $key ] );
				}
			}
		}

		return $rows;
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'init', array( __CLASS__, 'register_place_meta' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'coordinates_cleared' ), 10, 4 );
		}
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'init', array( __CLASS__, 'register_pattern' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
		// On a block theme, the "All events" link that opens the content moves above the featured image.
		add_filter( 'render_block_core/post-featured-image', array( __CLASS__, 'lead_back_link_before_image' ), 10, 2 );
		// Fires after a block-editor save has written post + meta; the classic
		// path rebuilds in InCalendar_Meta::save_event instead.
		add_action( 'rest_after_insert_' . InCalendar_Post_Types::EVENT, array( __CLASS__, 'after_rest_save' ) );
		// A password-protected event, venue or organizer gives its meta only with its password.
		foreach ( array( InCalendar_Post_Types::EVENT, InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ) as $post_type ) {
			add_filter( 'rest_prepare_' . $post_type, array( __CLASS__, 'protect_rest_meta' ), 10, 3 );
		}
	}

	/* ------------------------------------------------------------- REST meta */

	/**
	 * Expose event meta to the block editor. Keys are protected (leading
	 * underscore), so each needs an auth callback; without one REST rejects
	 * every write.
	 */
	public static function register_meta() {
		$auth = function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		};

		$strings = array(
			'_incalendar_start' => array( __CLASS__, 'sanitize_datetime' ),
			'_incalendar_end'   => array( __CLASS__, 'sanitize_datetime' ),
			'_incalendar_cost'  => 'sanitize_text_field',
			'_incalendar_url'   => 'esc_url_raw',
		);
		foreach ( $strings as $key => $sanitize ) {
			register_post_meta(
				InCalendar_Post_Types::EVENT,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => true,
					'sanitize_callback' => $sanitize,
					'auth_callback'     => $auth,
				)
			);
		}

		register_post_meta(
			InCalendar_Post_Types::EVENT,
			'_incalendar_all_day',
			array(
				'type'          => 'boolean',
				'single'        => true,
				'default'       => false,
				'show_in_rest'  => true,
				'auth_callback' => $auth,
			)
		);

		// The event's status, its reason, featured and hidden (InCalendar_Event_Flags::rest_meta()).
		foreach ( InCalendar_Event_Flags::rest_meta() as $key => $args ) {
			register_post_meta(
				InCalendar_Post_Types::EVENT,
				$key,
				array_merge(
					$args,
					array(
						'single'        => true,
						'show_in_rest'  => true,
						'auth_callback' => $auth,
					)
				)
			);
		}

		// Registration and attendance (InCalendar_Registration_Meta::rest_meta()).
		foreach ( InCalendar_Registration_Meta::rest_meta() as $key => $args ) {
			register_post_meta(
				InCalendar_Post_Types::EVENT,
				$key,
				array_merge(
					$args,
					array(
						'single'        => true,
						'show_in_rest'  => true,
						'auth_callback' => $auth,
					)
				)
			);
		}

		foreach ( array( '_incalendar_venue_id', '_incalendar_organizer_id' ) as $key ) {
			register_post_meta(
				InCalendar_Post_Types::EVENT,
				$key,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => true,
					'sanitize_callback' => 'absint',
					'auth_callback'     => $auth,
				)
			);
		}

		register_post_meta(
			InCalendar_Post_Types::EVENT,
			'_incalendar_recurrence',
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => InCalendar_Recurrence::rule_defaults(),
				'show_in_rest'      => array(
					'schema' => array(
						'type'       => 'object',
						'properties' => array(
							'freq'     => array(
								'type' => 'string',
								'enum' => array( 'none', 'daily', 'weekly', 'monthly', 'yearly' ),
							),
							'interval' => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 99,
							),
							'until'    => array( 'type' => 'string' ),
							'weekdays' => array(
								'type'  => 'array',
								'items' => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => 7,
								),
							),
							'monthday' => array(
								'type' => 'string',
								'enum' => array( 'date', 'position' ),
							),
							'position' => array(
								'type'       => 'object',
								'properties' => array(
									'week' => array( 'type' => 'integer' ),
									'day'  => array( 'type' => 'integer' ),
								),
							),
							'dates'    => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
							'exclude'  => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize_recurrence' ),
				'auth_callback'     => $auth,
			)
		);
	}

	/**
	 * Expose the venue's and the organizer's details to REST, so a script can
	 * create or seed them whole, as it can an event. The classic meta boxes
	 * keep saving the same keys; registering them adds the sanitizing to every
	 * path and the auth callback the protected keys need.
	 */
	public static function register_place_meta() {
		$auth = function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		};

		$keys = array(
			InCalendar_Post_Types::VENUE     => array(
				'_incalendar_venue_address' => 'sanitize_text_field',
				'_incalendar_venue_city'    => 'sanitize_text_field',
				'_incalendar_venue_state'   => 'sanitize_text_field',
				'_incalendar_venue_zip'     => 'sanitize_text_field',
				'_incalendar_venue_country' => 'sanitize_text_field',
				'_incalendar_venue_phone'   => 'sanitize_text_field',
				'_incalendar_venue_website' => 'esc_url_raw',
				'_incalendar_venue_lat'     => array( __CLASS__, 'sanitize_coordinate' ),
				'_incalendar_venue_lng'     => array( __CLASS__, 'sanitize_coordinate' ),
			),
			InCalendar_Post_Types::ORGANIZER => array(
				'_incalendar_organizer_phone'   => 'sanitize_text_field',
				'_incalendar_organizer_email'   => 'sanitize_email',
				'_incalendar_organizer_website' => 'esc_url_raw',
			),
		);
		foreach ( $keys as $post_type => $metas ) {
			foreach ( $metas as $key => $sanitize ) {
				register_post_meta(
					$post_type,
					$key,
					array(
						'type'              => 'string',
						'single'            => true,
						'default'           => '',
						'show_in_rest'      => true,
						'sanitize_callback' => $sanitize,
						'auth_callback'     => $auth,
					)
				);
			}
		}
	}

	/**
	 * A coordinate, or '' when what was sent is not a number. Kept as text,
	 * as the classic venue box always kept it.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_coordinate( $value ) {
		$value = is_string( $value ) ? trim( $value ) : $value;
		return is_numeric( $value ) ? (string) (float) $value : '';
	}

	/**
	 * Coordinates cleared or removed, through REST or anywhere else, mean
	 * "locate the venue again from its address", as they do in the classic
	 * venue box: the marker of a failed lookup goes, so the queue looks it up again.
	 *
	 * @param int|int[] $ignored  Meta ID(s).
	 * @param int       $post_id  Venue ID.
	 * @param string    $meta_key Key written or deleted.
	 * @param mixed     $value    Value written, or the value deleted.
	 */
	public static function coordinates_cleared( $ignored, $post_id, $meta_key, $value ) {
		if ( '_incalendar_venue_lat' !== $meta_key ) {
			return;
		}
		if ( 'deleted_post_meta' === current_action() || '' === (string) $value ) {
			delete_post_meta( $post_id, '_incalendar_geo_tried' );
		}
	}

	/**
	 * A password-protected event, venue or organizer gives its title through REST
	 * and nothing more, as WordPress already does with its content and excerpt: its
	 * meta goes only to a user who can edit it, or to a request that carries the
	 * password (the password parameter, or the cookie the password form sets). An
	 * event's join link and instructions (_incalendar_join_url, _incalendar_join_notes) go only to
	 * a user who can edit it, whoever the event shows them to: the page prints them
	 * itself when they are everyone's, and the emails carry them to the people
	 * registered.
	 *
	 * @param WP_REST_Response $response The post's response.
	 * @param WP_Post          $post     The post.
	 * @param WP_REST_Request  $request  The request.
	 * @return WP_REST_Response
	 */
	public static function protect_rest_meta( $response, $post, $request = null ) {
		if ( ! ( $response instanceof WP_REST_Response ) || ! is_object( $post ) ) {
			return $response;
		}
		// An event's join link and instructions go only to a user who can edit it, whatever the event shows.
		if ( InCalendar_Post_Types::EVENT === $post->post_type && ! current_user_can( 'edit_post', $post->ID ) ) {
			$data = $response->get_data();
			if ( is_array( $data ) && isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
				foreach ( InCalendar_Registration_Meta::JOIN_KEYS as $key ) {
					unset( $data['meta'][ $key ] );
				}
				$response->set_data( $data );
			}
		}
		if ( '' === (string) $post->post_password || current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$given = ( null !== $request && isset( $request['password'] ) ) ? (string) $request['password'] : '';
		if ( ( '' !== $given && hash_equals( (string) $post->post_password, $given ) ) || ! post_password_required( $post ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && array_key_exists( 'meta', $data ) ) {
			unset( $data['meta'] );
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Accept 'Y-m-d H:i[:s]' or the datetime-local 'Y-m-dTH:i'; normalize to
	 * 'Y-m-d H:i:s'. Anything else becomes empty rather than corrupt.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function sanitize_datetime( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?$/', $value, $m ) ) {
			return '';
		}
		return $m[1] . ' ' . $m[2] . ( isset( $m[3] ) && $m[3] ? $m[3] : ':00' );
	}

	/**
	 * @param array $value Raw recurrence array.
	 * @return array
	 */
	public static function sanitize_recurrence( $value ) {
		$value = (array) $value;
		$freq  = isset( $value['freq'] ) ? sanitize_key( $value['freq'] ) : 'none';
		$freq  = in_array( $freq, array( 'none', 'daily', 'weekly', 'monthly', 'yearly' ), true ) ? $freq : 'none';
		$until = isset( $value['until'] ) ? sanitize_text_field( $value['until'] ) : '';

		$weekdays = isset( $value['weekdays'] ) ? array_map( 'absint', (array) $value['weekdays'] ) : array();
		$weekdays = array_values( array_unique( array_filter( $weekdays, function ( $d ) {
			return $d >= 1 && $d <= 7;
		} ) ) );

		$monthday = isset( $value['monthday'] ) && 'position' === $value['monthday'] ? 'position' : 'date';
		$position = array();
		if ( 'monthly' === $freq && 'position' === $monthday && isset( $value['position'] ) ) {
			$week     = isset( $value['position']['week'] ) ? (int) $value['position']['week'] : 1;
			$day      = isset( $value['position']['day'] ) ? (int) $value['position']['day'] : 1;
			$position = array(
				'week' => in_array( $week, array( 1, 2, 3, 4, -1 ), true ) ? $week : 1,
				'day'  => min( 7, max( 1, $day ) ),
			);
		}

		$clean_dates = function ( $list ) {
			$out = array();
			foreach ( (array) $list as $date ) {
				$date = sanitize_text_field( (string) $date );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					$out[] = $date;
				}
			}
			// No more than a series can have dates: a longer list is never stored.
			return array_slice( array_values( array_unique( $out ) ), 0, InCalendar_Recurrence::MAX_OCCURRENCES );
		};

		return array(
			'freq'     => $freq,
			'interval' => isset( $value['interval'] ) ? min( 99, max( 1, absint( $value['interval'] ) ) ) : 1,
			'until'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ? $until : '',
			'weekdays' => 'weekly' === $freq ? $weekdays : array(),
			'monthday' => 'monthly' === $freq ? $monthday : 'date',
			'position' => $position,
			'dates'    => $clean_dates( isset( $value['dates'] ) ? $value['dates'] : array() ),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
			'exclude'  => $clean_dates( isset( $value['exclude'] ) ? $value['exclude'] : array() ),
		);
	}

	/**
	 * Block-editor saves write meta via REST, bypassing the classic save
	 * handler — mirror its cleanup here.
	 *
	 * @param WP_Post $post Saved post.
	 */
	public static function after_rest_save( $post ) {
		$start = get_post_meta( $post->ID, '_incalendar_start', true );
		$end   = get_post_meta( $post->ID, '_incalendar_end', true );
		if ( $start && $end && $end < $start ) {
			update_post_meta( $post->ID, '_incalendar_end', $start ); // Ends-before-starts is a data-entry mistake; fix quietly.
		}
		// A human just saved the schedule — the migration review flag and its notes are done.
		delete_post_meta( $post->ID, '_incalendar_needs_recurrence_review' );
		delete_post_meta( $post->ID, InCalendar_Migrator::NOTES_META );
		// A REST false and a Scheduled status are stored as '': no meta is kept for them.
		InCalendar_Event_Flags::normalize_flags( $post->ID );
		// Registration and attendance: defaults left absent, a locked scope kept, the capacity on the dates' rows.
		InCalendar_Registration_Meta::normalize( $post->ID );
		InCalendar_Recurrence::rebuild_occurrences( $post->ID );
	}

	/* ---------------------------------------------------------------- Blocks */

	/**
	 * The stylesheet of the event's panels and the inspector, which sit outside the
	 * editor canvas (an editor_style would land inside its iframe). Event screens only.
	 */
	public static function editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || InCalendar_Post_Types::EVENT !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style( 'incalendar-editor', INCALENDAR_URL . 'assets/editor.css', array( 'wp-components' ), INCALENDAR_VERSION );
	}

	/**
	 * The layout a new event opens with, in the order the filter incalendar_layout_order
	 * gives, without the parts incalendar_layout_off turns off: the parts above the description in a details box before the
	 * text, the parts below it in a details box after the text. In a box, the date
	 * and the wide parts sit on their own and consecutive rows share a grid. The
	 * same layout is the block pattern "Event layout", for events created before
	 * it existed. With a custom event template, the paragraph alone.
	 *
	 * @return array A block template, as register_post_type() takes it.
	 */
	public static function layout() {
		$info   = self::part_info();
		$layout = array();
		$box    = array();
		$grid   = array();

		// A details box gets a spacer above and below, so it never touches the image or the footer; both are
		// ordinary WordPress spacers, adjusted or removed in the editor like any block.
		$spacer    = array( 'core/spacer', array( 'height' => '24px' ) );
		$close_box = function () use ( &$layout, &$box, &$grid, $spacer ) {
			if ( $grid ) {
				$box[] = array( 'core/group', array( 'className' => 'incalendar-detail-grid' ), $grid );
				$grid  = array();
			}
			if ( $box ) {
				$layout[] = $spacer;
				$layout[] = array( 'core/group', array( 'className' => 'incalendar-wrap incalendar-single-details' ), $box );
				$layout[] = $spacer;
				$box      = array();
			}
		};

		foreach ( self::active_parts() as $index => $part ) {
			$kind = isset( $info[ $part ] ) ? $info[ $part ]['kind'] : 'row';
			// The "All events" link first of all stands above the event, not in the details box.
			if ( 'back-link' === $part && 0 === $index ) {
				$layout[] = array( 'incalendar/back-link' );
				continue;
			}
			if ( 'content' === $kind ) {
				$close_box();
				$layout[] = array( 'core/paragraph', array( 'placeholder' => __( 'Describe the event…', 'incalendar' ) ) );
				continue;
			}
			if ( 'row' === $kind ) {
				$grid[] = array( 'incalendar/' . $part );
				continue;
			}
			if ( $grid ) {
				$box[] = array( 'core/group', array( 'className' => 'incalendar-detail-grid' ), $grid );
				$grid  = array();
			}
			$box[] = 'more-events' === $part ? array( 'incalendar/' . $part, array( 'count' => self::related_count() ) ) : array( 'incalendar/' . $part );
		}
		$close_box();

		return $layout;
	}

	/**
	 * The layout as block markup, for the pattern.
	 *
	 * @param array $blocks A block template.
	 * @return string
	 */
	private static function layout_markup( array $blocks ) {
		$out = '';
		foreach ( $blocks as $block ) {
			$name  = $block[0];
			$attrs = isset( $block[1] ) && $block[1] ? ' ' . wp_json_encode( $block[1] ) : '';
			$inner = isset( $block[2] ) ? $block[2] : array();

			if ( 'core/group' === $name ) {
				$class = isset( $block[1]['className'] ) ? $block[1]['className'] : '';
				$out  .= '<!-- wp:group' . $attrs . ' --><div class="wp-block-group' . ( $class ? ' ' . esc_attr( $class ) : '' ) . '">' . self::layout_markup( $inner ) . '</div><!-- /wp:group -->';
			} elseif ( 'core/spacer' === $name ) {
				$height = isset( $block[1]['height'] ) ? $block[1]['height'] : '24px';
				$out   .= '<!-- wp:spacer' . $attrs . ' --><div style="height:' . esc_attr( $height ) . '" aria-hidden="true" class="wp-block-spacer"></div><!-- /wp:spacer -->';
			} elseif ( 'core/paragraph' === $name ) {
				$out .= '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->';
			} else {
				$out .= '<!-- wp:' . $name . $attrs . ' /-->';
			}
		}

		return $out;
	}

	/**
	 * Registers the editor script, the details block, the parts, the calendar block,
	 * the child terms block and the venue or organizer details block.
	 */
	public static function register_blocks() {
		wp_register_script(
			'incalendar-blocks',
			INCALENDAR_URL . 'assets/blocks.js',
			// wp-hooks: the Registration panel takes what another script adds through its points (docs/extension-points.md).
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-core-data', 'wp-i18n', 'wp-server-side-render', 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-api-fetch', 'wp-a11y', 'wp-hooks' ),
			INCALENDAR_VERSION,
			true
		);
		// The editor's strings, translated like the PHP ones (WordPress 5.0 and later).
		wp_set_script_translations( 'incalendar-blocks', 'incalendar' );
		// Same handle the frontend uses, so the editor canvas and the site
		// resolve identical styles (including Customizer color overrides).
		wp_register_style( 'incalendar-frontend', INCALENDAR_URL . 'assets/frontend.css', array(), INCALENDAR_VERSION );

		// What the filter incalendar_layout_off turned off, and the filter incalendar_related_count's count: the editor hides those blocks and their fields.
		// And the views the calendar renders on this site, which the calendar block's View lists.
		wp_add_inline_script(
			'incalendar-blocks',
			'window.incalendarEditor = ' . wp_json_encode(
				array(
					'off'          => self::off_parts(),
					'relatedCount' => self::related_count(),
					'views'        => self::editor_views(),
				)
			) . ';',
			'before'
		);

		register_block_type(
			'incalendar/event-details',
			array(
				'api_version'     => 2,
				'editor_script'   => 'incalendar-blocks',
				'style'           => 'incalendar-frontend',
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_event_details' ),
			)
		);

		foreach ( self::PARTS as $part ) {
			$attributes = array();
			if ( 'more-events' === $part ) {
				$attributes = array(
					'count' => array(
						'type'    => 'integer',
						'default' => self::related_count(),
					),
					'title' => array(
						'type'    => 'string',
						'default' => '',
					),
				);
			}

			register_block_type(
				'incalendar/' . $part,
				array(
					'api_version'     => 2,
					'editor_script'   => 'incalendar-blocks',
					'style'           => 'incalendar-frontend',
					'attributes'      => $attributes,
					// A part turned off stays registered, so saved content keeps its block, but is not offered.
					'supports'        => self::is_off( $part ) ? array( 'inserter' => false ) : array(),
					'uses_context'    => array( 'postId', 'postType' ),
					'render_callback' => function ( $attributes, $content, $block ) use ( $part ) {
						return InCalendar_Blocks::render_part( $part, (array) $attributes, $block );
					},
				)
			);
		}

		register_block_type(
			'incalendar/calendar',
			array(
				'api_version'     => 2,
				'editor_script'   => 'incalendar-blocks',
				'style'           => 'incalendar-frontend',
				'attributes'      => array(
					'view'      => array(
						'type'    => 'string',
						'default' => 'list',
					),
					// On a term's page, the calendar shows that term's events: inCalendar's term templates set it.
					'pageTerm'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// On a venue's or an organizer's page, its events: inCalendar's templates of those pages set it.
					'pagePlace' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'render_callback' => array( __CLASS__, 'render_calendar' ),
			)
		);

		register_block_type(
			'incalendar/term-children',
			array(
				'api_version'     => 2,
				'editor_script'   => 'incalendar-blocks',
				'style'           => 'incalendar-frontend',
				'render_callback' => array( __CLASS__, 'render_term_children' ),
			)
		);

		register_block_type(
			'incalendar/place-details',
			array(
				'api_version'     => 2,
				'editor_script'   => 'incalendar-blocks',
				'style'           => 'incalendar-frontend',
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_place_details' ),
			)
		);
	}

	/**
	 * The "Event layout" pattern: the layout of layout(), for events that were
	 * created with the details block or without any.
	 */
	public static function register_pattern() {
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}

		// With a custom event template the layout is a paragraph: nothing worth a pattern.
		if ( self::custom_single() ) {
			return;
		}

		if ( function_exists( 'register_block_pattern_category' ) ) {
			register_block_pattern_category( 'incalendar', array( 'label' => __( 'inCalendar', 'incalendar' ) ) );
		}

		register_block_pattern(
			'incalendar/event-layout',
			array(
				'title'       => __( 'Event layout', 'incalendar' ),
				'description' => __( 'The date, venue, organizer, cost, website, categories, map and "Add to calendar" of the event, each a block you can move, remove or replace, then the description.', 'incalendar' ),
				'categories'  => array( 'incalendar' ),
				'postTypes'   => array( InCalendar_Post_Types::EVENT ),
				'content'     => self::layout_markup( self::layout() ),
			)
		);
	}

	/**
	 * Whether the content places the event's details itself, with the details
	 * block or any of its parts, so nothing is prepended to it.
	 *
	 * @param WP_Post|string|null $post The post, its content, or null for the current post.
	 * @return bool
	 */
	public static function has_layout( $post = null ) {
		if ( has_block( 'incalendar/event-details', $post ) ) {
			return true;
		}
		foreach ( self::PARTS as $part ) {
			// The related events, the previous and next links and the registration form are not the
			// event's details: an event given only them keeps its automatic box.
			if ( 'event-nav' !== $part && 'event-registration' !== $part && 'more-events' !== $part && has_block( 'incalendar/' . $part, $post ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The block a theme registered to render in place of one of inCalendar's parts.
	 *
	 * A theme declares it in one of three ways, tried in this order:
	 *
	 * 1. The incalendar_block_replacements filter, for any block name.
	 * 2. The block's name: {theme}/{part}, where {theme} is the child theme's
	 *    folder, the parent theme's, or the theme's text domain.
	 * 3. An attribute incalendarReplaces in the block's block.json whose default names the
	 *    part: "incalendarReplaces": { "type": "string", "default": "event-date" }.
	 *
	 * The replacement gets the same attributes and context (postId, postType) as
	 * inCalendar's block, and the content keeps inCalendar's block: nothing is kept
	 * twice, and events saved before the theme block existed take it too. Its
	 * render callback can call InCalendar_Blocks::part_args() for the same data.
	 *
	 * @param string $name A block name, for example 'incalendar/event-date'.
	 * @return string The replacement's name, or '' when there is none.
	 */
	public static function replacement( $name ) {
		static $found = array();

		if ( isset( $found[ $name ] ) ) {
			return $found[ $name ];
		}

		$registry = WP_Block_Type_Registry::get_instance();

		/**
		 * Filters which block renders in place of each of inCalendar's blocks.
		 *
		 * @param array $map Replacement block name by inCalendar block name, for example
		 *                   array( 'incalendar/event-date' => 'mytheme/event-date' ).
		 */
		$map = (array) apply_filters( 'incalendar_block_replacements', array() );

		$candidates = array();
		if ( isset( $map[ $name ] ) && is_string( $map[ $name ] ) ) {
			$candidates[] = $map[ $name ];
		}
		$part       = (string) substr( $name, strlen( 'incalendar/' ) );
		$namespaces = array_unique( array_filter( array( get_stylesheet(), get_template(), (string) wp_get_theme()->get( 'TextDomain' ) ) ) );
		foreach ( $namespaces as $namespace ) {
			$candidates[] = strtolower( $namespace ) . '/' . $part;
		}
		$declared = self::declared_replacements();
		if ( isset( $declared[ $part ] ) ) {
			$candidates[] = $declared[ $part ];
		}

		$found[ $name ] = '';
		foreach ( $candidates as $candidate ) {
			if ( $candidate !== $name && $registry->is_registered( $candidate ) ) {
				$found[ $name ] = $candidate;
				break;
			}
		}

		return $found[ $name ];
	}

	/**
	 * The blocks that declare, with an incalendarReplaces attribute, which of inCalendar's
	 * parts they render in place of. Read once from the registry.
	 *
	 * @return array Block name by part.
	 */
	private static function declared_replacements() {
		static $declared = null;

		if ( null !== $declared ) {
			return $declared;
		}
		$declared = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_name => $type ) {
			if ( 0 === strpos( $block_name, 'incalendar/' ) || ! is_array( $type->attributes ) || ! isset( $type->attributes['incalendarReplaces']['default'] ) ) {
				continue;
			}
			$part = sanitize_key( (string) $type->attributes['incalendarReplaces']['default'] );
			if ( in_array( $part, self::PARTS, true ) && ! isset( $declared[ $part ] ) ) {
				$declared[ $part ] = $block_name;
			}
		}

		return $declared;
	}

	/**
	 * The event a block is about: the one in its context (a query loop, the
	 * editor's preview), else the current post.
	 *
	 * @param WP_Block|null $block The block being rendered.
	 * @return int Event ID, or 0 when the post is not an event.
	 */
	private static function event_id( $block ) {
		$id = ( $block instanceof WP_Block && isset( $block->context['postId'] ) ) ? (int) $block->context['postId'] : (int) get_the_ID();

		return ( $id && get_post_type( $id ) === InCalendar_Post_Types::EVENT ) ? $id : 0;
	}

	/**
	 * Frontend render of incalendar/event-details — the same template-driven
	 * box classic events get automatically.
	 *
	 * @param array         $attributes Block attributes.
	 * @param string        $content    Inner content (none).
	 * @param WP_Block|null $block      The block.
	 * @return string
	 */
	public static function render_event_details( $attributes = array(), $content = '', $block = null ) {
		$event_id = self::event_id( $block );
		// A password-protected event shows none of its details, wherever a theme puts the block.
		if ( ! $event_id || post_password_required( $event_id ) ) {
			return '';
		}
		return InCalendar_Views::render_event_details( $event_id );
	}

	/**
	 * Frontend render of one part of the details box, through its template, or
	 * through the theme's replacement block. The event's date comes after the
	 * notice of a canceled or postponed event (InCalendar_Event_Flags::before_part()).
	 *
	 * @param string        $part       Key of PARTS.
	 * @param array         $attributes Block attributes.
	 * @param WP_Block|null $block      The block.
	 * @param int           $event_id   The event, when there is no block to take it from.
	 * @return string
	 */
	public static function render_part( $part, array $attributes, $block = null, $event_id = 0 ) {
		$event_id = $event_id ? (int) $event_id : self::event_id( $block );
		if ( ! $event_id || ! in_array( $part, self::PARTS, true ) || self::is_off( $part ) ) {
			return '';
		}
		// A password-protected event shows none of its details, wherever a theme puts them; the link back and the other events stay.
		if ( ! in_array( $part, array( 'back-link', 'more-events' ), true ) && post_password_required( $event_id ) ) {
			return '';
		}
		// The leading link was printed above the event already.
		if ( 'back-link' === $part && isset( self::$back_link_moved[ $event_id ] ) && $block instanceof WP_Block ) {
			return '';
		}

		$name        = 'incalendar/' . $part;
		$replacement = in_array( $part, self::$rendering, true ) ? '' : self::replacement( $name );
		if ( '' !== $replacement ) {
			self::$rendering[] = $part;
			$replaced          = new WP_Block(
				array(
					'blockName'    => $replacement,
					'attrs'        => $attributes,
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
				array(
					'postId'   => $event_id,
					'postType' => InCalendar_Post_Types::EVENT,
				)
			);
			$html              = $replaced->render();
			array_pop( self::$rendering );

			return InCalendar_Event_Flags::before_part( $part, $event_id, $html );
		}

		$html = InCalendar_Templates::render( 'blocks/' . $part, self::part_args( $part, $event_id, $attributes ) );
		if ( '' === trim( $html ) ) {
			return '';
		}

		$wrapper = get_block_wrapper_attributes( array( 'class' => 'incalendar-part incalendar-part--' . $part ) );

		/**
		 * Filters the rendered HTML of one of inCalendar's parts, inside its wrapper.
		 *
		 * @param string $html     The part's HTML.
		 * @param string $part     The part, for example 'event-date'.
		 * @param int    $event_id The event.
		 */
		return InCalendar_Event_Flags::before_part( $part, $event_id, apply_filters( 'incalendar_part_html', '<div ' . $wrapper . '>' . $html . '</div>', $part, $event_id ) );
	}

	/**
	 * What a part's template receives: the event, every detail row, and the
	 * data the part is about.
	 *
	 * @param string $part       Key of PARTS.
	 * @param int    $event_id   The event.
	 * @param array  $attributes Block attributes.
	 * @return array
	 */
	public static function part_args( $part, $event_id, array $attributes ) {
		$rows = InCalendar_Views::event_detail_rows( $event_id );
		$args = array(
			'event_id'   => $event_id,
			'rows'       => $rows,
			'attributes' => $attributes,
			'row'        => null,
		);

		$keys = array(
			'event-venue'     => 'where',
			'event-organizer' => 'organizer',
			'event-cost'      => 'cost',
			'event-website'   => 'website',
		);
		if ( isset( $keys[ $part ] ) ) {
			$args['key'] = $keys[ $part ];
			$args['row'] = isset( $rows[ $keys[ $part ] ] ) ? $rows[ $keys[ $part ] ] : null;
		}

		switch ( $part ) {
			case 'back-link':
				$args['url'] = InCalendar_Views::calendar_url();
				break;

			case 'event-date':
				$occ   = InCalendar_Query::next_occurrence( $event_id );
				$badge = array();
				if ( $occ ) {
					$ts    = strtotime( $occ->start_dt );
					$badge = array(
						'month' => date_i18n( 'M', $ts ),
						'day'   => date_i18n( 'j', $ts ),
					);
				}
				$args['row']   = isset( $rows['when'] ) ? $rows['when'] : null;
				$args['badge'] = $badge;
				break;

			case 'event-categories':
				// Every event taxonomy with terms: the categories, those an add-on registers, the tags.
				$args['taxonomies'] = array();
				foreach ( array_keys( InCalendar_Post_Types::event_taxonomies() ) as $taxonomy ) {
					$key = InCalendar_Views::taxonomy_row_key( $taxonomy );
					if ( isset( $rows[ $key ] ) ) {
						$args['taxonomies'][ $key ] = $rows[ $key ];
					}
				}
				$args['categories'] = isset( $rows['categories'] ) ? $rows['categories'] : null;
				$args['tags']       = isset( $rows['tags'] ) ? $rows['tags'] : null;
				break;

			case 'event-map':
				$venue_id    = (int) get_post_meta( $event_id, '_incalendar_venue_id', true );
				$args['map'] = $venue_id ? InCalendar_Views::map_html( $venue_id ) : '';
				break;

			case 'add-to-calendar':
				$ical_on               = (bool) incalendar_get_setting( 'enable_ical' );
				$args['ical_url']      = $ical_on ? InCalendar_Ical::feed_url( $event_id ) : '';
				$args['calendar_menu'] = $ical_on ? InCalendar_Ical::dropdown( InCalendar_Ical::single_links( $event_id ), __( 'Add to calendar', 'incalendar' ) ) : '';
				break;

			case 'event-nav':
				$links            = InCalendar_Views::adjacent_events( $event_id );
				$args['previous'] = isset( $links['previous'] ) ? $links['previous'] : null;
				$args['next']     = isset( $links['next'] ) ? $links['next'] : null;
				break;

			case 'more-events':
				$count         = isset( $attributes['count'] ) ? max( 1, min( 20, (int) $attributes['count'] ) ) : self::related_count();
				$args['count'] = $count;
				$args['title'] = isset( $attributes['title'] ) && '' !== trim( (string) $attributes['title'] ) ? (string) $attributes['title'] : __( 'Related events', 'incalendar' );
				$args['more']  = InCalendar_Views::related_events( $event_id, $count );
				break;
		}

		return $args;
	}

	/**
	 * One detail row as the details box draws it: the icon, the label, the value.
	 * The part templates call it, so a row looks the same in every block.
	 *
	 * @param string $key Row key, for example 'where'.
	 * @param array  $row Keys 'label' and 'value' (escaped HTML).
	 * @return string
	 */
	public static function detail_html( $key, array $row ) {
		if ( ! isset( $row['label'], $row['value'] ) || '' === (string) $row['value'] ) {
			return '';
		}

		return '<div class="incalendar-detail incalendar-detail--' . esc_attr( sanitize_html_class( $key ) ) . '">'
			. '<span class="incalendar-detail-label">' . InCalendar_Views::detail_icon( $key ) . esc_html( $row['label'] ) . '</span>'
			. '<span class="incalendar-detail-value">' . $row['value'] . '</span>'
			. '</div>';
	}

	/**
	 * Frontend render of incalendar/calendar — same engine as [incalendar]. With
	 * pageTerm, on the page of a term a calendar may be limited to, the calendar
	 * shows that term's events. With pagePlace, on the page of a venue or an
	 * organizer, its events, or nothing to a visitor who may not see it. Anywhere
	 * else, every event.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_calendar( $attributes ) {
		$atts = array( 'view' => isset( $attributes['view'] ) ? $attributes['view'] : 'list' );
		$term = ! empty( $attributes['pageTerm'] ) ? InCalendar_Views::page_term() : null;
		if ( ! $term && ! empty( $attributes['pagePlace'] ) && is_singular( array( InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER ) ) ) {
			return InCalendar_Views::place_calendar( get_queried_object(), $atts );
		}

		return InCalendar_Views::calendar( $atts, $term );
	}

	/**
	 * Frontend render of incalendar/place-details: on the page of a venue or an
	 * organizer, its details box (InCalendar_Theme::place_details()); nothing anywhere else,
	 * nor for a venue or an organizer the visitor may not see.
	 *
	 * @param array         $attributes Block attributes (none).
	 * @param string        $content    Inner content (none).
	 * @param WP_Block|null $block      The block.
	 * @return string
	 */
	public static function render_place_details( $attributes = array(), $content = '', $block = null ) {
		$post_id = ( $block instanceof WP_Block && isset( $block->context['postId'] ) ) ? (int) $block->context['postId'] : (int) get_the_ID();

		return InCalendar_Theme::place_details( $post_id );
	}

	/**
	 * Frontend render of incalendar/term-children: on a term's page, links to the
	 * terms under it; nothing anywhere else.
	 *
	 * @return string
	 */
	public static function render_term_children() {
		return InCalendar_Views::term_children( InCalendar_Views::page_term() );
	}
}
