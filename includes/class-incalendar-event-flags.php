<?php
/**
 * An event's status and its place in the listings.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The flags of an event, as The Events Calendar has them: a status
 * (Scheduled, Canceled or Postponed) with an optional reason, whether the
 * event is featured, and whether it is hidden from the event listings.
 *
 * Each is post meta of the event, absent while it says nothing: _incalendar_status
 * holds 'canceled' or 'postponed', _incalendar_status_reason a line of text beside
 * it, _incalendar_featured and _incalendar_hide_from_listings '1'. The classic box, REST
 * and the migration write them through write_flags().
 *
 * The class also draws them: the label and the star the listings put before
 * a title, the classes post_class() adds, and the notice on the event's own
 * page, printed once whichever of the event-date block, the details box or
 * the content asks first. Which listings leave a hidden event out is
 * InCalendar_Query's business (listed_condition()).
 */
class InCalendar_Event_Flags {

	const STATUS   = '_incalendar_status';
	const REASON   = '_incalendar_status_reason';
	const FEATURED = '_incalendar_featured';
	const HIDDEN   = '_incalendar_hide_from_listings';

	/**
	 * The events whose status notice was printed in this request.
	 *
	 * @var bool[] By event ID.
	 */
	private static $noticed = array();

	/**
	 * Adds the hooks.
	 */
	public static function init() {
		add_filter( 'post_class', array( __CLASS__, 'post_classes' ), 10, 3 );
	}

	/**
	 * The statuses an event can have, with their labels. Scheduled is stored as nothing.
	 *
	 * @return array Label by status.
	 */
	public static function statuses() {
		return array(
			'scheduled' => __( 'Scheduled', 'incalendar' ),
			'canceled'  => __( 'Canceled', 'incalendar' ),
			'postponed' => __( 'Postponed', 'incalendar' ),
		);
	}

	/**
	 * A status as it is stored: 'canceled', 'postponed', or '' for Scheduled and
	 * anything else. The REST sanitize callback of _incalendar_status.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_status( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';

		return in_array( $value, array( 'canceled', 'postponed' ), true ) ? $value : '';
	}

	/**
	 * An event's status.
	 *
	 * @param int $event_id The event.
	 * @return string 'scheduled', 'canceled' or 'postponed'.
	 */
	public static function status( $event_id ) {
		$status = self::sanitize_status( get_post_meta( $event_id, self::STATUS, true ) );

		return '' === $status ? 'scheduled' : $status;
	}

	/**
	 * Why an event is canceled or postponed; '' while it is scheduled or nothing was said.
	 *
	 * @param int $event_id The event.
	 * @return string Plain text.
	 */
	public static function status_reason( $event_id ) {
		return 'scheduled' === self::status( $event_id ) ? '' : (string) get_post_meta( $event_id, self::REASON, true );
	}

	/**
	 * Whether an event is featured.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function is_featured( $event_id ) {
		return '1' === (string) get_post_meta( $event_id, self::FEATURED, true );
	}

	/**
	 * Whether an event is hidden from the event listings.
	 *
	 * @param int $event_id The event.
	 * @return bool
	 */
	public static function is_hidden( $event_id ) {
		return '1' === (string) get_post_meta( $event_id, self::HIDDEN, true );
	}

	/**
	 * Writes the flags given, and only those, leaving no meta that says nothing.
	 *
	 * @param int   $event_id The event.
	 * @param array $flags    Any of 'status' (a status; Scheduled or anything unknown clears
	 *                        the status and its reason), 'reason' (kept only beside a status),
	 *                        'featured' and 'hidden' (truthy or not).
	 */
	public static function write_flags( $event_id, array $flags ) {
		if ( array_key_exists( 'status', $flags ) ) {
			$status = self::sanitize_status( $flags['status'] );
			if ( '' === $status ) {
				delete_post_meta( $event_id, self::STATUS );
				delete_post_meta( $event_id, self::REASON );
			} else {
				update_post_meta( $event_id, self::STATUS, $status );
			}
		}
		if ( array_key_exists( 'reason', $flags ) ) {
			$reason = is_scalar( $flags['reason'] ) ? sanitize_text_field( (string) $flags['reason'] ) : '';
			if ( '' === $reason || 'scheduled' === self::status( $event_id ) ) {
				delete_post_meta( $event_id, self::REASON );
			} else {
				update_post_meta( $event_id, self::REASON, $reason );
			}
		}
		foreach ( array( 'featured' => self::FEATURED, 'hidden' => self::HIDDEN ) as $flag => $key ) {
			if ( ! array_key_exists( $flag, $flags ) ) {
				continue;
			}
			if ( $flags[ $flag ] ) {
				update_post_meta( $event_id, $key, '1' );
			} else {
				delete_post_meta( $event_id, $key );
			}
		}
	}

	/**
	 * Writes the four flags again as they are, after a REST save: a REST false is
	 * stored as '', and a Scheduled status as '', which the flags never keep.
	 *
	 * @param int $event_id The event.
	 */
	public static function normalize_flags( $event_id ) {
		self::write_flags(
			$event_id,
			array(
				'status'   => get_post_meta( $event_id, self::STATUS, true ),
				'reason'   => get_post_meta( $event_id, self::REASON, true ),
				'featured' => self::is_featured( $event_id ),
				'hidden'   => self::is_hidden( $event_id ),
			)
		);
	}

	/**
	 * How the flags are registered for REST, by meta key. InCalendar_Blocks::register_meta()
	 * adds 'single', 'show_in_rest' and its auth callback. No enum in the schema: the
	 * editor sends '' for Scheduled, and sanitize_status() whitelists the rest.
	 *
	 * @return array Arguments of register_post_meta() by key.
	 */
	public static function rest_meta() {
		return array(
			self::STATUS   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_status' ),
			),
			self::REASON   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			self::FEATURED => array(
				'type'    => 'boolean',
				'default' => false,
			),
			self::HIDDEN   => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	/**
	 * The rows of the classic Event Details box that edit the flags. They are not
	 * parts of the layout, so the filter incalendar_layout_off never hides them.
	 *
	 * @param int $event_id The event.
	 */
	public static function render_box_rows( $event_id ) {
		$status = self::status( $event_id );
		?>
		<tr>
			<th scope="row"><label for="incalendar_status"><?php esc_html_e( 'Status', 'incalendar' ); ?></label></th>
			<td>
				<select id="incalendar_status" name="incalendar_status">
					<?php foreach ( self::statuses() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="incalendar-status-reason"<?php echo 'scheduled' === $status ? ' hidden' : ''; ?>>
					<label for="incalendar_status_reason"><?php esc_html_e( 'Reason (optional)', 'incalendar' ); ?></label><br>
					<input type="text" id="incalendar_status_reason" name="incalendar_status_reason" value="<?php echo esc_attr( self::status_reason( $event_id ) ); ?>" class="large-text">
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Listings', 'incalendar' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Listings', 'incalendar' ); ?></legend>
					<label><input type="checkbox" id="incalendar_featured" name="incalendar_featured" value="1" <?php checked( self::is_featured( $event_id ) ); ?>> <?php esc_html_e( 'Feature event', 'incalendar' ); ?></label><br>
					<label><input type="checkbox" id="incalendar_hide_from_listings" name="incalendar_hide_from_listings" value="1" aria-describedby="incalendar_hide_from_listings-description" <?php checked( self::is_hidden( $event_id ) ); ?>> <?php esc_html_e( 'Hide from event listings', 'incalendar' ); ?></label>
					<p class="description" id="incalendar_hide_from_listings-description"><?php esc_html_e( 'A hidden event keeps its own page and link, and is left out of the calendar, the event lists and the iCal feed.', 'incalendar' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<?php
	}

	/**
	 * The words an event's flags add to class names: its status unless scheduled, and 'featured'.
	 *
	 * @param int $event_id The event.
	 * @return string[]
	 */
	public static function class_words( $event_id ) {
		$words  = array();
		$status = self::status( $event_id );
		if ( 'scheduled' !== $status ) {
			$words[] = $status;
		}
		if ( self::is_featured( $event_id ) ) {
			$words[] = 'featured';
		}

		return $words;
	}

	/**
	 * Modifier classes for a listing item, each with a leading space.
	 *
	 * @param int    $event_id The event.
	 * @param string $prefix   For example 'incalendar-list-item--'.
	 * @return string '' for a scheduled event that is not featured.
	 */
	public static function modifiers( $event_id, $prefix ) {
		$classes = '';
		foreach ( self::class_words( $event_id ) as $word ) {
			$classes .= ' ' . $prefix . $word;
		}

		return $classes;
	}

	/**
	 * The status label the listings put before a title.
	 *
	 * @param int $event_id The event.
	 * @return string '' while the event is scheduled.
	 */
	public static function label_html( $event_id ) {
		$status = self::status( $event_id );
		if ( 'scheduled' === $status ) {
			return '';
		}
		$labels = self::statuses();

		return '<span class="incalendar-status incalendar-status--' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ) . '</span>';
	}

	/**
	 * The star the listings put before a featured event's title, named for screen readers.
	 *
	 * @param int $event_id The event.
	 * @return string '' unless the event is featured.
	 */
	public static function featured_mark_html( $event_id ) {
		if ( ! self::is_featured( $event_id ) ) {
			return '';
		}

		return '<span class="incalendar-featured-mark">' . InCalendar_Views::detail_icon( 'featured' ) . '<span class="incalendar-sr">' . esc_html__( 'Featured', 'incalendar' ) . '</span></span>';
	}

	/**
	 * The notice of a canceled or postponed event, with its reason, on the event's own
	 * page. The event-date block, the details box and the content each ask for it after
	 * rendering, and the first to ask prints it: once per event per request. Nothing on
	 * another page (a Query Loop elsewhere is a listing), inside get_the_excerpt or
	 * wp_head (a plugin rendering the content for a description would use it up), or
	 * for a password-protected event.
	 *
	 * @param int $event_id The event.
	 * @return string '' when there is nothing to print here, or it was printed already.
	 */
	public static function notice( $event_id ) {
		$event_id = (int) $event_id;
		$status   = self::status( $event_id );
		if (
			'scheduled' === $status
			|| isset( self::$noticed[ $event_id ] )
			|| ! is_singular( InCalendar_Post_Types::EVENT )
			|| (int) get_queried_object_id() !== $event_id
			|| doing_filter( 'get_the_excerpt' )
			|| doing_action( 'wp_head' )
			|| post_password_required( $event_id )
		) {
			return '';
		}
		self::$noticed[ $event_id ] = true;

		$labels = self::statuses();
		$reason = self::status_reason( $event_id );
		$html   = '<div class="incalendar-wrap incalendar-status-notice incalendar-status-notice--' . esc_attr( $status ) . '">'
			. '<p class="incalendar-status-notice__label">' . InCalendar_Views::detail_icon( 'status' ) . esc_html( $labels[ $status ] ) . '</p>'
			. ( '' !== $reason ? '<p class="incalendar-status-notice__reason">' . esc_html( $reason ) . '</p>' : '' )
			. '</div>';

		/**
		 * Filters the notice of a canceled or postponed event on its own page.
		 *
		 * @param string $html     The notice.
		 * @param int    $event_id The event.
		 * @param string $status   'canceled' or 'postponed'.
		 */
		return (string) apply_filters( 'incalendar_status_notice', $html, $event_id, $status );
	}

	/**
	 * A part's HTML with the status notice before it, when the part is the event's
	 * date and printed something. InCalendar_Blocks::render_part() passes every part here.
	 *
	 * @param string $part     Key of InCalendar_Blocks::PARTS.
	 * @param int    $event_id The event.
	 * @param string $html     The part's HTML, already rendered.
	 * @return string
	 */
	public static function before_part( $part, $event_id, $html ) {
		if ( 'event-date' !== $part || '' === trim( (string) $html ) ) {
			return $html;
		}

		return self::notice( $event_id ) . $html;
	}

	/**
	 * Classes of an event's post: incalendar-event-canceled or incalendar-event-postponed, and
	 * incalendar-event-featured. Filter post_class.
	 *
	 * @param string[] $classes   Classes.
	 * @param string[] $css_class Classes asked for.
	 * @param int      $post_id   The post.
	 * @return string[]
	 */
	public static function post_classes( $classes, $css_class, $post_id ) {
		if ( InCalendar_Post_Types::EVENT !== get_post_type( $post_id ) ) {
			return $classes;
		}
		foreach ( self::class_words( $post_id ) as $word ) {
			$classes[] = 'incalendar-event-' . $word;
		}

		return $classes;
	}
}
