<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta boxes for events (dates, recurrence, venue, organizer, cost)
 * plus venue address and organizer contact fields.
 */
class InCalendar_Meta {

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_action( 'save_post_' . InCalendar_Post_Types::EVENT, array( __CLASS__, 'save_event' ), 10, 2 );
		add_action( 'save_post_' . InCalendar_Post_Types::VENUE, array( __CLASS__, 'save_venue' ), 10, 2 );
		add_action( 'save_post_' . InCalendar_Post_Types::ORGANIZER, array( __CLASS__, 'save_organizer' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'manage_' . InCalendar_Post_Types::EVENT . '_posts_columns', array( __CLASS__, 'event_columns' ) );
		add_action( 'manage_' . InCalendar_Post_Types::EVENT . '_posts_custom_column', array( __CLASS__, 'event_column_content' ), 10, 2 );
	}

	/* ------------------------------------------------------ List table column */

	/**
	 * Add a "Repeats" column to the events list, before the Date column.
	 *
	 * @param array $columns Column key => label.
	 * @return array
	 */
	public static function event_columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$new['incalendar_recurrence'] = __( 'Repeats', 'incalendar' );
			}
			$new[ $key ] = $label;
		}
		if ( ! isset( $new['incalendar_recurrence'] ) ) {
			$new['incalendar_recurrence'] = __( 'Repeats', 'incalendar' );
		}
		return $new;
	}

	/**
	 * Render the recurrence summary, occurrence count, and — for migrated
	 * events whose source rule could only be approximated — a review marker.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Event ID.
	 */
	public static function event_column_content( $column, $post_id ) {
		if ( 'incalendar_recurrence' !== $column ) {
			return;
		}
		global $wpdb;

		$description = InCalendar_Recurrence::describe( get_post_meta( $post_id, '_incalendar_recurrence', true ) );

		if ( '' === $description ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Does not repeat', 'incalendar' ) . '</span>';
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- inCalendar's own table of dates; the column shows the count as it is now.
			$count = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}incalendar_occurrences WHERE event_id = %d", $post_id )
			);
			echo esc_html( $description );
			/* translators: %d: number of calendar occurrences */
			echo '<br><span class="description">' . esc_html( sprintf( _n( '%d occurrence', '%d occurrences', $count, 'incalendar' ), $count ) ) . '</span>';
		}

		if ( get_post_meta( $post_id, '_incalendar_needs_recurrence_review', true ) ) {
			printf(
				'<br><span style="color:#b32d2e;font-weight:600;" title="%s">%s</span>',
				esc_attr__( 'The original schedule from The Events Calendar could not be translated exactly — open the event and check its recurrence settings. Saving the event clears this marker.', 'incalendar' ),
				esc_html__( '⚠ Needs review', 'incalendar' )
			);
		}
		$notes = array_filter( (array) get_post_meta( $post_id, InCalendar_Migrator::NOTES_META, true ) );
		if ( $notes ) {
			// What the migration could not bring, for whoever edits the event; saving it clears the note.
			printf(
				'<br><span style="color:#b32d2e;font-weight:600;" title="%s">%s</span>',
				esc_attr( implode( "\n", array_map( 'strval', $notes ) ) ),
				esc_html__( '⚠ Migration notes', 'incalendar' )
			);
		}
	}

	/**
	 * Loads the stylesheet and the script of inCalendar's edit screens.
	 *
	 * @param string $hook_suffix The admin page.
	 */
	public static function assets( $hook_suffix ) {
		// The edit screens, and the events list (edit.php), which loads the same
		// stylesheet for its Start and End columns.
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php', 'edit.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		$ours   = array( InCalendar_Post_Types::EVENT, InCalendar_Post_Types::VENUE, InCalendar_Post_Types::ORGANIZER );
		if ( ! $screen || ! in_array( $screen->post_type, $ours, true ) ) {
			return; // Only load on our own screens.
		}
		wp_enqueue_style( 'incalendar-event-box', INCALENDAR_URL . 'assets/admin.css', array(), INCALENDAR_VERSION );
		// The script is the Event Details box's: the list does not need it.
		if ( 'edit.php' !== $hook_suffix ) {
			wp_enqueue_script( 'incalendar-event-box', INCALENDAR_URL . 'assets/admin.js', array(), INCALENDAR_VERSION, true );

			/**
			 * Fires on the edit screens of events, venues and organizers, after the Event Details box's own
			 * stylesheet and script: where an add-on enqueues what it adds to the box.
			 */
			do_action( 'incalendar_event_box_assets' );
		}
	}

	public static function register_boxes() {
		// __back_compat_meta_box: the block editor hides this box (the
		// event-details block replaces it there); the classic editor still
		// shows it. Without this, the stale box values would overwrite
		// block-edited meta on every block-editor save.
		add_meta_box( 'incalendar_event_details', __( 'Event Details', 'incalendar' ), array( __CLASS__, 'render_event_box' ), InCalendar_Post_Types::EVENT, 'normal', 'high', array( '__back_compat_meta_box' => true ) );
		add_meta_box( 'incalendar_venue_details', __( 'Venue Details', 'incalendar' ), array( __CLASS__, 'render_venue_box' ), InCalendar_Post_Types::VENUE, 'normal', 'high' );
		add_meta_box( 'incalendar_organizer_details', __( 'Organizer Details', 'incalendar' ), array( __CLASS__, 'render_organizer_box' ), InCalendar_Post_Types::ORGANIZER, 'normal', 'high' );
	}

	/* ---------------------------------------------------------------- Event */

	public static function render_event_box( $post ) {
		wp_nonce_field( 'incalendar_save_event', 'incalendar_event_nonce' );

		$start      = get_post_meta( $post->ID, '_incalendar_start', true );
		$end        = get_post_meta( $post->ID, '_incalendar_end', true );
		$all_day    = (bool) get_post_meta( $post->ID, '_incalendar_all_day', true );
		$cost       = get_post_meta( $post->ID, '_incalendar_cost', true );
		$url        = get_post_meta( $post->ID, '_incalendar_url', true );
		$venue_id   = (int) get_post_meta( $post->ID, '_incalendar_venue_id', true );
		$org_id     = (int) get_post_meta( $post->ID, '_incalendar_organizer_id', true );
		$recurrence = wp_parse_args(
			(array) get_post_meta( $post->ID, '_incalendar_recurrence', true ),
			InCalendar_Recurrence::rule_defaults()
		);

		$start_date = $start ? substr( $start, 0, 10 ) : '';
		$start_time = $start ? substr( $start, 11, 5 ) : '';
		$end_date   = $end ? substr( $end, 0, 10 ) : '';
		$end_time   = $end ? substr( $end, 11, 5 ) : '';
		?>
		<table class="form-table incalendar-meta-table" role="presentation">
			<tr>
				<th scope="row"><label for="incalendar_start_date"><?php esc_html_e( 'Start', 'incalendar' ); ?></label></th>
				<td>
					<input type="date" id="incalendar_start_date" name="incalendar_start_date" value="<?php echo esc_attr( $start_date ); ?>">
					<input type="time" id="incalendar_start_time" name="incalendar_start_time" value="<?php echo esc_attr( $start_time ); ?>" class="incalendar-time-field" aria-label="<?php esc_attr_e( 'Start time', 'incalendar' ); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="incalendar_end_date"><?php esc_html_e( 'End', 'incalendar' ); ?></label></th>
				<td>
					<input type="date" id="incalendar_end_date" name="incalendar_end_date" value="<?php echo esc_attr( $end_date ); ?>">
					<input type="time" id="incalendar_end_time" name="incalendar_end_time" value="<?php echo esc_attr( $end_time ); ?>" class="incalendar-time-field" aria-label="<?php esc_attr_e( 'End time', 'incalendar' ); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'All day', 'incalendar' ); ?></th>
				<td>
					<label><input type="checkbox" id="incalendar_all_day" name="incalendar_all_day" value="1" <?php checked( $all_day ); ?>> <?php esc_html_e( 'This is an all-day event', 'incalendar' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="incalendar_recurrence_freq"><?php esc_html_e( 'Repeats', 'incalendar' ); ?></label></th>
				<td>
					<select id="incalendar_recurrence_freq" name="incalendar_recurrence_freq">
						<?php
						$freqs = array(
							'none'    => __( 'Does not repeat', 'incalendar' ),
							'daily'   => __( 'Daily', 'incalendar' ),
							'weekly'  => __( 'Weekly', 'incalendar' ),
							'monthly' => __( 'Monthly', 'incalendar' ),
							'yearly'  => __( 'Yearly', 'incalendar' ),
						);
						foreach ( $freqs as $value => $label ) {
							printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $recurrence['freq'], $value, false ), esc_html( $label ) );
						}
						?>
					</select>
					<span class="incalendar-recurrence-extra" <?php echo 'none' === $recurrence['freq'] ? 'hidden' : ''; ?>>
						<label><?php esc_html_e( 'every', 'incalendar' ); ?>
							<input type="number" name="incalendar_recurrence_interval" min="1" max="99" value="<?php echo esc_attr( (int) $recurrence['interval'] ); ?>" class="small-text">
						</label>
						<label><?php esc_html_e( 'until', 'incalendar' ); ?>
							<input type="date" name="incalendar_recurrence_until" value="<?php echo esc_attr( $recurrence['until'] ); ?>">
						</label>
					</span>

					<?php
					$weekday_labels = array(
						1 => __( 'Mon', 'incalendar' ),
						2 => __( 'Tue', 'incalendar' ),
						3 => __( 'Wed', 'incalendar' ),
						4 => __( 'Thu', 'incalendar' ),
						5 => __( 'Fri', 'incalendar' ),
						6 => __( 'Sat', 'incalendar' ),
						7 => __( 'Sun', 'incalendar' ),
					);
					$selected_weekdays = array_map( 'intval', (array) $recurrence['weekdays'] );
					?>
					<p class="incalendar-rec-weekly" <?php echo 'weekly' === $recurrence['freq'] ? '' : 'hidden'; ?>>
						<?php esc_html_e( 'On:', 'incalendar' ); ?>
						<?php foreach ( $weekday_labels as $num => $label ) : ?>
							<label style="margin-right:.6em">
								<input type="checkbox" name="incalendar_recurrence_weekdays[]" value="<?php echo (int) $num; ?>" <?php checked( in_array( $num, $selected_weekdays, true ) ); ?>>
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
						<span class="description"><?php esc_html_e( 'Leave all unchecked to repeat on the start date’s weekday.', 'incalendar' ); ?></span>
					</p>

					<?php
					$position       = wp_parse_args( (array) $recurrence['position'], array( 'week' => 1, 'day' => 1 ) );
					$week_labels    = array(
						1  => __( 'first', 'incalendar' ),
						2  => __( 'second', 'incalendar' ),
						3  => __( 'third', 'incalendar' ),
						4  => __( 'fourth', 'incalendar' ),
						-1 => __( 'last', 'incalendar' ),
					);
					?>
					<p class="incalendar-rec-monthly" <?php echo 'monthly' === $recurrence['freq'] ? '' : 'hidden'; ?>>
						<select name="incalendar_recurrence_monthday" id="incalendar_recurrence_monthday">
							<option value="date" <?php selected( $recurrence['monthday'], 'date' ); ?>><?php esc_html_e( 'On the same date each month', 'incalendar' ); ?></option>
							<option value="position" <?php selected( $recurrence['monthday'], 'position' ); ?>><?php esc_html_e( 'On a weekday position (e.g. the third Friday)', 'incalendar' ); ?></option>
						</select>
						<span class="incalendar-rec-position" <?php echo 'position' === $recurrence['monthday'] ? '' : 'hidden'; ?>>
							<select name="incalendar_recurrence_pos_week" aria-label="<?php esc_attr_e( 'Week of the month', 'incalendar' ); ?>">
								<?php foreach ( $week_labels as $value => $label ) : ?>
									<option value="<?php echo (int) $value; ?>" <?php selected( (int) $position['week'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<select name="incalendar_recurrence_pos_day" aria-label="<?php esc_attr_e( 'Weekday', 'incalendar' ); ?>">
								<?php foreach ( $weekday_labels as $num => $label ) : ?>
									<option value="<?php echo (int) $num; ?>" <?php selected( (int) $position['day'], $num ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</span>
					</p>

					<p>
						<label for="incalendar_recurrence_dates"><?php esc_html_e( 'Additional dates', 'incalendar' ); ?></label><br>
						<input type="text" id="incalendar_recurrence_dates" name="incalendar_recurrence_dates" class="regular-text"
							value="<?php echo esc_attr( implode( ', ', (array) $recurrence['dates'] ) ); ?>"
							placeholder="2026-08-01, 2026-09-15">
						<span class="description"><?php esc_html_e( 'Extra dates the event also happens, comma-separated (YYYY-MM-DD). Works with or without a repeat rule.', 'incalendar' ); ?></span>
					</p>
					<p>
						<label for="incalendar_recurrence_exclude"><?php esc_html_e( 'Skipped dates', 'incalendar' ); ?></label><br>
						<input type="text" id="incalendar_recurrence_exclude" name="incalendar_recurrence_exclude" class="regular-text"
							value="<?php echo esc_attr( implode( ', ', (array) $recurrence['exclude'] ) ); ?>"
							placeholder="2026-12-25">
						<span class="description"><?php esc_html_e( 'Dates to skip (holidays, cancellations), comma-separated (YYYY-MM-DD).', 'incalendar' ); ?></span>
					</p>
				</td>
			</tr>
			<?php // A field whose part is turned off (the filter incalendar_layout_off) is not shown; what it holds stays. ?>
			<?php if ( ! InCalendar_Blocks::is_off( 'event-venue' ) ) : ?>
			<tr>
				<th scope="row"><label for="incalendar_venue_id"><?php esc_html_e( 'Venue', 'incalendar' ); ?></label></th>
				<td><?php self::post_dropdown( 'incalendar_venue_id', InCalendar_Post_Types::VENUE, $venue_id, __( '— No venue —', 'incalendar' ) ); ?></td>
			</tr>
			<?php endif; ?>
			<?php if ( ! InCalendar_Blocks::is_off( 'event-organizer' ) ) : ?>
			<tr>
				<th scope="row"><label for="incalendar_organizer_id"><?php esc_html_e( 'Organizer', 'incalendar' ); ?></label></th>
				<td><?php self::post_dropdown( 'incalendar_organizer_id', InCalendar_Post_Types::ORGANIZER, $org_id, __( '— No organizer —', 'incalendar' ) ); ?></td>
			</tr>
			<?php endif; ?>
			<?php if ( ! InCalendar_Blocks::is_off( 'event-cost' ) ) : ?>
			<tr>
				<th scope="row"><label for="incalendar_cost"><?php esc_html_e( 'Cost', 'incalendar' ); ?></label></th>
				<td><input type="text" id="incalendar_cost" name="incalendar_cost" value="<?php echo esc_attr( $cost ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. Free, $10, 10–25 €', 'incalendar' ); ?>"></td>
			</tr>
			<?php endif; ?>
			<?php if ( ! InCalendar_Blocks::is_off( 'event-website' ) ) : ?>
			<tr>
				<th scope="row"><label for="incalendar_url"><?php esc_html_e( 'Event website', 'incalendar' ); ?></label></th>
				<td><input type="url" id="incalendar_url" name="incalendar_url" value="<?php echo esc_attr( $url ); ?>" class="regular-text" placeholder="https://"></td>
			</tr>
			<?php endif; ?>
			<?php // The status and the listings are not parts of the layout: always shown. ?>
			<?php InCalendar_Event_Flags::render_box_rows( $post->ID ); ?>
		</table>
		<?php // Registration and attendance, in a table of their own after the flags' rows. ?>
		<?php InCalendar_Registration_Meta::render_box( $post->ID ); ?>
		<?php
		/**
		 * Fires last in the classic Event Details box, after the registration table: where an add-on
		 * prints a section of its own, such as the ticket types. What it prints, it escapes.
		 *
		 * @param int $post_id The event.
		 */
		do_action( 'incalendar_event_box', (int) $post->ID );
	}

	/**
	 * Prints a venue or organizer menu of the classic event box: a first option for
	 * none, then what dropdown_posts() lists, labeled by dropdown_label().
	 *
	 * @param string $name       The field's name and id.
	 * @param string $post_type  The venue or organizer post type.
	 * @param int    $selected   The post the event has, or 0.
	 * @param string $none_label The first option's label.
	 */
	protected static function post_dropdown( $name, $post_type, $selected, $none_label ) {
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $name ) );
		printf( '<option value="0">%s</option>', esc_html( $none_label ) );
		foreach ( self::dropdown_posts( $post_type, $selected ) as $item ) {
			printf( '<option value="%d" %s>%s</option>', (int) $item->ID, selected( $selected, $item->ID, false ), esc_html( self::dropdown_label( $item ) ) );
		}
		echo '</select>';
	}

	/**
	 * What a venue or organizer menu of the classic event box lists: the published
	 * ones and the private ones the user may read, by title, and first the one the
	 * event has when the list does not hold it (another author's private one, a
	 * draft), so saving the box never unlinks it.
	 *
	 * @param string $post_type The venue or organizer post type.
	 * @param int    $selected  The post the event has, or 0.
	 * @return WP_Post[]
	 */
	public static function dropdown_posts( $post_type, $selected ) {
		$items    = get_posts(
			array(
				'post_type'      => $post_type,
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'post_status'    => array( 'publish', 'private' ),
				'perm'           => 'readable',
			)
		);
		$selected = (int) $selected;
		foreach ( $items as $item ) {
			if ( (int) $item->ID === $selected ) {
				return $items;
			}
		}
		$post = $selected ? get_post( $selected ) : null;
		if ( $post && $post_type === $post->post_type && 'trash' !== $post->post_status ) {
			array_unshift( $items, $post );
		}

		return $items;
	}

	/**
	 * A menu option's label: the title, with the status of a post not published,
	 * for example "Town Hall (Private)".
	 *
	 * @param WP_Post $post A venue or organizer.
	 * @return string
	 */
	public static function dropdown_label( $post ) {
		$title  = get_the_title( $post );
		$status = 'publish' === $post->post_status ? null : get_post_status_object( $post->post_status );
		if ( ! $status ) {
			return $title;
		}

		/* translators: 1: venue or organizer name, 2: post status, for example "Private". */
		return sprintf( __( '%1$s (%2$s)', 'incalendar' ), $title, $status->label );
	}

	public static function save_event( $post_id, $post ) {
		if ( ! isset( $_POST['incalendar_event_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['incalendar_event_nonce'] ) ), 'incalendar_save_event' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$start_date = isset( $_POST['incalendar_start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_start_date'] ) ) : '';
		$start_time = isset( $_POST['incalendar_start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_start_time'] ) ) : '';
		$end_date   = isset( $_POST['incalendar_end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_end_date'] ) ) : '';
		$end_time   = isset( $_POST['incalendar_end_time'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_end_time'] ) ) : '';
		$all_day    = ! empty( $_POST['incalendar_all_day'] );

		$start = self::to_datetime( $start_date, $all_day ? '00:00' : $start_time );
		$end   = self::to_datetime( $end_date ? $end_date : $start_date, $all_day ? '23:59' : $end_time );

		// An event that ends before it starts is a data-entry mistake; fix quietly.
		if ( $start && $end && $end < $start ) {
			$end = $start;
		}

		update_post_meta( $post_id, '_incalendar_start', $start );
		update_post_meta( $post_id, '_incalendar_end', $end );
		update_post_meta( $post_id, '_incalendar_all_day', $all_day ? 1 : 0 );
		// A field whose part is turned off was not shown, so what it holds is kept, not emptied.
		if ( ! InCalendar_Blocks::is_off( 'event-cost' ) ) {
			update_post_meta( $post_id, '_incalendar_cost', isset( $_POST['incalendar_cost'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_cost'] ) ) : '' );
		}
		if ( ! InCalendar_Blocks::is_off( 'event-website' ) ) {
			update_post_meta( $post_id, '_incalendar_url', isset( $_POST['incalendar_url'] ) ? esc_url_raw( wp_unslash( $_POST['incalendar_url'] ) ) : '' );
		}
		if ( ! InCalendar_Blocks::is_off( 'event-venue' ) ) {
			update_post_meta( $post_id, '_incalendar_venue_id', isset( $_POST['incalendar_venue_id'] ) ? absint( wp_unslash( $_POST['incalendar_venue_id'] ) ) : 0 );
		}
		if ( ! InCalendar_Blocks::is_off( 'event-organizer' ) ) {
			update_post_meta( $post_id, '_incalendar_organizer_id', isset( $_POST['incalendar_organizer_id'] ) ? absint( wp_unslash( $_POST['incalendar_organizer_id'] ) ) : 0 );
		}

		$freq_whitelist = array( 'none', 'daily', 'weekly', 'monthly', 'yearly' );
		$freq           = isset( $_POST['incalendar_recurrence_freq'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_recurrence_freq'] ) ) : 'none';

		$weekdays = isset( $_POST['incalendar_recurrence_weekdays'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['incalendar_recurrence_weekdays'] ) ) : array();
		$weekdays = array_values( array_filter( $weekdays, function ( $d ) {
			return $d >= 1 && $d <= 7;
		} ) );

		$monthday = isset( $_POST['incalendar_recurrence_monthday'] ) && 'position' === sanitize_key( wp_unslash( $_POST['incalendar_recurrence_monthday'] ) ) ? 'position' : 'date';
		$pos_week = isset( $_POST['incalendar_recurrence_pos_week'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['incalendar_recurrence_pos_week'] ) ) : 1;
		$pos_day  = isset( $_POST['incalendar_recurrence_pos_day'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['incalendar_recurrence_pos_day'] ) ) : 1;

		$recurrence = array(
			'freq'     => in_array( $freq, $freq_whitelist, true ) ? $freq : 'none',
			'interval' => isset( $_POST['incalendar_recurrence_interval'] ) ? max( 1, absint( wp_unslash( $_POST['incalendar_recurrence_interval'] ) ) ) : 1,
			'until'    => isset( $_POST['incalendar_recurrence_until'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_recurrence_until'] ) ) : '',
			'weekdays' => 'weekly' === $freq ? $weekdays : array(),
			'monthday' => 'monthly' === $freq ? $monthday : 'date',
			'position' => ( 'monthly' === $freq && 'position' === $monthday ) ? array(
				'week' => in_array( $pos_week, array( 1, 2, 3, 4, -1 ), true ) ? $pos_week : 1,
				'day'  => min( 7, max( 1, $pos_day ) ),
			) : array(),
			'dates'    => self::parse_date_list( isset( $_POST['incalendar_recurrence_dates'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_recurrence_dates'] ) ) : '' ),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
			'exclude'  => self::parse_date_list( isset( $_POST['incalendar_recurrence_exclude'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_recurrence_exclude'] ) ) : '' ),
		);
		update_post_meta( $post_id, '_incalendar_recurrence', $recurrence );

		// A human just saved the schedule — the migration review flag and its notes are done.
		delete_post_meta( $post_id, '_incalendar_needs_recurrence_review' );
		delete_post_meta( $post_id, InCalendar_Migrator::NOTES_META );

		// The status and the listing flags are not parts of the layout: always saved.
		InCalendar_Event_Flags::write_flags(
			$post_id,
			array(
				'status'   => isset( $_POST['incalendar_status'] ) ? sanitize_key( wp_unslash( $_POST['incalendar_status'] ) ) : '',
				'reason'   => isset( $_POST['incalendar_status_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['incalendar_status_reason'] ) ) : '',
				'featured' => ! empty( $_POST['incalendar_featured'] ),
				'hidden'   => ! empty( $_POST['incalendar_hide_from_listings'] ),
			)
		);

		// Registration and attendance, before the occurrences are built: the capacity goes to the dates' rows.
		InCalendar_Registration_Meta::save_posted( $post_id );

		/**
		 * Fires when the classic Event Details box is saved, once the nonce and the capability were
		 * checked, after the registration's fields and before the occurrences are built: where an
		 * add-on saves what it printed in the box (incalendar_event_box).
		 *
		 * @param int $post_id The event.
		 */
		do_action( 'incalendar_event_box_save', (int) $post_id );

		InCalendar_Recurrence::rebuild_occurrences( $post_id );
	}

	/**
	 * "2026-08-01, 2026-09-15" → array of valid Y-m-d strings.
	 *
	 * @param string $raw Comma-separated input.
	 * @return array
	 */
	public static function parse_date_list( $raw ) {
		$out = array();
		foreach ( explode( ',', (string) $raw ) as $piece ) {
			$piece = trim( sanitize_text_field( $piece ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $piece ) ) {
				$out[] = $piece;
			}
		}
		return array_values( array_unique( $out ) );
	}

	protected static function to_datetime( $date, $time ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
			$time = '00:00';
		}
		return $date . ' ' . $time . ':00';
	}

	/* ---------------------------------------------------------------- Venue */

	public static function render_venue_box( $post ) {
		wp_nonce_field( 'incalendar_save_venue', 'incalendar_venue_nonce' );
		$fields = array(
			'address' => __( 'Address', 'incalendar' ),
			'city'    => __( 'City', 'incalendar' ),
			'state'   => __( 'State / province', 'incalendar' ),
			'zip'     => __( 'Postal code', 'incalendar' ),
			'country' => __( 'Country', 'incalendar' ),
			'phone'   => __( 'Phone', 'incalendar' ),
			'website' => __( 'Website', 'incalendar' ),
			'lat'     => __( 'Latitude', 'incalendar' ),
			'lng'     => __( 'Longitude', 'incalendar' ),
		);
		echo '<table class="form-table" role="presentation">';
		foreach ( $fields as $key => $label ) {
			$value = get_post_meta( $post->ID, '_incalendar_venue_' . $key, true );
			printf(
				'<tr><th scope="row"><label for="incalendar_venue_%1$s">%2$s</label></th><td><input type="text" id="incalendar_venue_%1$s" name="incalendar_venue_%1$s" value="%3$s" class="regular-text"></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $value )
			);
		}
		echo '</table>';
		echo '<p class="description">' . esc_html__( 'Leave latitude and longitude empty to locate the venue from its address, in the background, a few minutes after saving. After editing the address, clear both so the location refreshes.', 'incalendar' ) . '</p>';
	}

	public static function save_venue( $post_id, $post ) {
		if ( ! isset( $_POST['incalendar_venue_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['incalendar_venue_nonce'] ) ), 'incalendar_save_venue' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( array( 'address', 'city', 'state', 'zip', 'country', 'phone', 'website' ) as $key ) {
			$field = 'incalendar_venue_' . $key;
			if ( ! isset( $_POST[ $field ] ) ) {
				$value = '';
			} elseif ( 'website' === $key ) {
				$value = esc_url_raw( wp_unslash( $_POST[ $field ] ) );
			} else {
				$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
			update_post_meta( $post_id, '_' . $field, $value );
		}

		foreach ( array( 'lat', 'lng' ) as $key ) {
			$field = 'incalendar_venue_' . $key;
			$raw   = isset( $_POST[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : '';
			update_post_meta( $post_id, '_' . $field, is_numeric( $raw ) ? (float) $raw : '' );
		}
		// Cleared coordinates mean "locate again from the address": the failed-attempt
		// marker goes, so the queue looks it up again.
		if ( '' === get_post_meta( $post_id, '_incalendar_venue_lat', true ) ) {
			delete_post_meta( $post_id, '_incalendar_geo_tried' );
		}

		// Located in the background, never while a visitor waits.
		InCalendar_Geo::queue( $post_id );
	}

	/* ------------------------------------------------------------ Organizer */

	public static function render_organizer_box( $post ) {
		wp_nonce_field( 'incalendar_save_organizer', 'incalendar_organizer_nonce' );
		$fields = array(
			'phone'   => __( 'Phone', 'incalendar' ),
			'email'   => __( 'Email', 'incalendar' ),
			'website' => __( 'Website', 'incalendar' ),
		);
		echo '<table class="form-table" role="presentation">';
		foreach ( $fields as $key => $label ) {
			$value = get_post_meta( $post->ID, '_incalendar_organizer_' . $key, true );
			printf(
				'<tr><th scope="row"><label for="incalendar_organizer_%1$s">%2$s</label></th><td><input type="text" id="incalendar_organizer_%1$s" name="incalendar_organizer_%1$s" value="%3$s" class="regular-text"></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $value )
			);
		}
		echo '</table>';
	}

	public static function save_organizer( $post_id, $post ) {
		if ( ! isset( $_POST['incalendar_organizer_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['incalendar_organizer_nonce'] ) ), 'incalendar_save_organizer' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( array( 'phone', 'email', 'website' ) as $key ) {
			$field = 'incalendar_organizer_' . $key;
			if ( ! isset( $_POST[ $field ] ) ) {
				$value = '';
			} elseif ( 'email' === $key ) {
				$value = sanitize_email( wp_unslash( $_POST[ $field ] ) );
			} elseif ( 'website' === $key ) {
				$value = esc_url_raw( wp_unslash( $_POST[ $field ] ) );
			} else {
				$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
			update_post_meta( $post_id, '_' . $field, $value );
		}
	}
}
