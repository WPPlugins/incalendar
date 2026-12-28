<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-click migration from The Events Calendar.
 *
 * Design decisions (see readme):
 * - NON-DESTRUCTIVE: source posts are left untouched; inCalendar creates
 *   copies and records the source ID, so the migration is idempotent and
 *   reversible (deactivate inCalendar and nothing was lost).
 * - BATCHED: runs in AJAX-driven chunks with an ID cursor, so 20k-event
 *   sites migrate without a single request ever timing out.
 * - RESUMABLE: state lives in an option; a closed browser tab just means
 *   pressing the button again continues where it left off.
 */
class InCalendar_Migrator {

	const BATCH_SIZE  = 25;
	const STATE_KEY   = 'incalendar_migration_state';

	/**
	 * The option that remembers the notice on the Events list was hidden.
	 */
	const NOTICE_HIDDEN_KEY = 'incalendar_migration_notice_hidden';
	const SOURCE_META = '_incalendar_migrated_from'; // On inCalendar posts: source post ID.
	const NOTES_META  = '_incalendar_migration_notes'; // On inCalendar events: what the migration could not bring, for whoever edits it.
	const PAGE        = 'incalendar-migrate';

	const MIGRATION_REV = 2; // On inCalendar events: 2 once the copy has the status, featured and hidden flags and the folded cost.

	/**
	 * The source's flag keys: the status and its reason, the keys of the Events Control
	 * extension The Events Calendar 5.11 took them from, featured, and hidden.
	 */
	const SOURCE_FLAG_KEYS = array(
		'_tribe_events_status',
		'_tribe_events_status_reason',
		'_tribe_events_control_status',
		'_tribe_events_control_status_canceled_reason',
		'_tribe_events_control_status_postponed_reason',
		'_tribe_featured',
		'_EventHideFromUpcoming',
	);

	/**
	 * What the event being migrated leaves behind, by kind, for the run's count.
	 *
	 * @var int[]
	 */
	private static $left_behind = array();

	public static function init() {
		if ( ! self::source_detected() ) {
			return;
		}
		// The migration lives on Events → Import, which draws its panel and loads its script.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_old_page' ) );
		add_action( 'wp_ajax_incalendar_migrate_batch', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_incalendar_hide_migration_notice', array( __CLASS__, 'hide_notice' ) );
	}

	/**
	 * The Events Calendar present? Detect by data, not just active code —
	 * the source plugin may already be deactivated but its posts remain.
	 */
	public static function source_detected() {
		if ( post_type_exists( 'tribe_events' ) || class_exists( 'Tribe__Events__Main' ) ) {
			return true;
		}
		global $wpdb;
		$found = wp_cache_get( 'incalendar_tec_detected' );
		if ( false === $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The Events Calendar's posts, whose post type is not registered when its plugin is off; the answer is cached, above and below.
			$found = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tribe_events' LIMIT 1"
			);
			wp_cache_set( 'incalendar_tec_detected', $found, '', HOUR_IN_SECONDS );
		}
		return $found > 0;
	}

	/**
	 * Where the migration is: its panel on Events → Import.
	 *
	 * @return string
	 */
	public static function page_url() {
		return InCalendar_Import_Admin::page_url() . '#' . self::PAGE;
	}

	/**
	 * The migration once had a page of its own, Events → Migrate. A bookmark
	 * of it, or a link in an old notice, goes on to Events → Import. WordPress refuses
	 * a page that is not registered before admin_init; this runs just before the
	 * refusal, and only for a user who could open the old page.
	 */
	public static function redirect_old_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the address asked for.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::PAGE !== $page || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Loads the migration script. Called by Events → Import, on its page only, when
	 * there is something to migrate.
	 */
	public static function enqueue() {
		wp_enqueue_script( 'incalendar-migrate', INCALENDAR_URL . 'assets/migrate.js', array(), INCALENDAR_VERSION, true );
		wp_add_inline_script(
			'incalendar-migrate',
			'window.incalendarMigrate = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'incalendar_migrate' ),
					'i18n'    => array(
						'working'  => __( 'Migrating…', 'incalendar' ),
						'done'     => __( 'Migration complete!', 'incalendar' ),
						'failed'   => __( 'Something went wrong. You can safely press the button again to resume.', 'incalendar' ),
						'progress' => /* translators: 1: migrated count, 2: total count */ __( '%1$s of %2$s events migrated', 'incalendar' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Offers the migration on the Events list, and nowhere else: to whoever can run it, until
	 * it is done or the notice is hidden ("Hide this notice", for good). Action admin_notices.
	 */
	public static function notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . InCalendar_Post_Types::EVENT !== $screen->id ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || get_option( self::NOTICE_HIDDEN_KEY, false ) ) {
			return;
		}
		$state = get_option( self::STATE_KEY, array() );
		if ( ! empty( $state['completed_at'] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a> &nbsp; <a href="%s">%s</a></p></div>',
			esc_html__( 'The Events Calendar data was detected on this site.', 'incalendar' ),
			esc_url( self::page_url() ),
			esc_html__( 'Migrate it to inCalendar →', 'incalendar' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=incalendar_hide_migration_notice' ), 'incalendar_hide_migration_notice' ) ),
			esc_html__( 'Hide this notice', 'incalendar' )
		);
	}

	/**
	 * Hides the notice for good, and goes back to the Events list: the migration stays on
	 * Events → Import. Action admin_post_incalendar_hide_migration_notice.
	 */
	public static function hide_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'incalendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'incalendar_hide_migration_notice' );
		update_option( self::NOTICE_HIDDEN_KEY, 1, false );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . InCalendar_Post_Types::EVENT ) );
		exit;
	}

	/* ----------------------------------------------------------------- Page */

	/**
	 * The migration's panel on Events → Import: what there is to migrate, what comes
	 * along, and the button that runs it. Always drawn, so a site knows inCalendar can
	 * migrate from The Events Calendar: where its data is not, the panel is set back
	 * (incalendar-panel--inactive), says so, and its button does nothing.
	 */
	public static function render_panel() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::source_detected() ) {
			self::render_inactive_panel();
			return;
		}

		$total      = self::count_source_events();
		$venues     = self::count_source_type( 'tribe_venue' );
		$organizers = self::count_source_type( 'tribe_organizer' );
		$state      = get_option( self::STATE_KEY, array() );
		$migrated   = isset( $state['migrated'] ) ? (int) $state['migrated'] : 0;
		$done       = ! empty( $state['completed_at'] );

		if ( $done ) {
			/* translators: %s: date and time of the last completed run. */
			$completed = sprintf( __( 'Last completed %s', 'incalendar' ), date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['completed_at'] ) );
		} else {
			$completed = '';
		}
		?>
		<section class="incalendar-panel" id="<?php echo esc_attr( self::PAGE ); ?>" aria-labelledby="incalendar-migrate-title">
			<h3 class="incalendar-panel__title" id="incalendar-migrate-title"><?php esc_html_e( 'From The Events Calendar, on this site', 'incalendar' ); ?></h3>
			<?php InCalendar_Settings::render_pill( 'connected', __( 'Found on this site', 'incalendar' ) ); ?>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'This site has events of The Events Calendar. Every event, venue, organizer, category, tag and featured image is copied into inCalendar. The original data is not modified or deleted: verify everything, then remove the old plugin whenever you are ready.', 'incalendar' ); ?></p>
			<?php
			InCalendar_Settings::render_tiles(
				array(
					array( __( 'Events found', 'incalendar' ), number_format_i18n( $total ), null ),
					array( __( 'Venues found', 'incalendar' ), number_format_i18n( $venues ), null ),
					array( __( 'Organizers found', 'incalendar' ), number_format_i18n( $organizers ), null ),
				)
			);
			?>
			<?php self::render_what_is_migrated(); ?>

			<p class="incalendar-panel__intro"><?php esc_html_e( 'It runs in batches from this page, so even a very large site finishes without a request timing out. Keep the page open until it reports it is complete; if it is closed, pressing the button again continues where it left off.', 'incalendar' ); ?></p>
			<div class="incalendar-fields">
				<div class="incalendar-fields__actions">
					<?php // Only the migration script makes this button do anything; a disabled one says why below. ?>
					<button type="button" class="incalendar-button incalendar-button--primary" id="incalendar-migrate-start" data-incalendar-busy="<?php esc_attr_e( 'Migrating…', 'incalendar' ); ?>"<?php echo 0 === $total ? ' disabled aria-describedby="incalendar-migrate-none"' : ''; ?>>
						<?php echo esc_html( $done ? __( 'Re-run migration (skips existing)', 'incalendar' ) : __( 'Migrate everything now', 'incalendar' ) ); ?>
					</button>
				</div>
				<?php if ( 0 === $total ) : ?>
					<p class="incalendar-fields__note" id="incalendar-migrate-none"><?php esc_html_e( 'There are no events from The Events Calendar to migrate.', 'incalendar' ); ?></p>
				<?php endif; ?>
			</div>

			<div class="incalendar-progress" id="incalendar-migrate-progress" hidden>
				<div class="incalendar-progress__track"><div class="incalendar-progress__bar" style="width:<?php echo esc_attr( $total ? min( 100, round( $migrated / max( 1, $total ) * 100 ) ) : 0 ); ?>%"></div></div>
				<p class="incalendar-progress__status" id="incalendar-migrate-status" role="status"></p>
			</div>

			<?php
			if ( $done ) {
				InCalendar_Settings::alert( 'success', '<p>' . esc_html( $completed ) . '</p>', false );
			}
			?>
		</section>
		<?php
	}

	/**
	 * The panel where this site has nothing of The Events Calendar: what inCalendar could
	 * do, why it cannot here, and a button that is there to be seen, not pressed.
	 */
	protected static function render_inactive_panel() {
		?>
		<section class="incalendar-panel incalendar-panel--inactive" id="<?php echo esc_attr( self::PAGE ); ?>" aria-labelledby="incalendar-migrate-title">
			<h3 class="incalendar-panel__title" id="incalendar-migrate-title"><?php esc_html_e( 'From The Events Calendar, on this site', 'incalendar' ); ?></h3>
			<?php InCalendar_Settings::render_pill( 'none', __( 'Not found on this site', 'incalendar' ) ); ?>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'inCalendar can bring over everything from The Events Calendar when both are on the same site: every event, venue, organizer, category, tag and featured image, in one press. This site has no events of The Events Calendar, so there is nothing to migrate here. To bring them from another site, export them there and import the CSV or iCal file above.', 'incalendar' ); ?></p>
			<?php self::render_what_is_migrated(); ?>
			<div class="incalendar-fields">
				<div class="incalendar-fields__actions">
					<button type="button" class="incalendar-button incalendar-button--primary" disabled aria-describedby="incalendar-migrate-none"><?php esc_html_e( 'Migrate everything now', 'incalendar' ); ?></button>
				</div>
				<p class="incalendar-fields__note" id="incalendar-migrate-none"><?php esc_html_e( 'Available when this site has events of The Events Calendar, even if that plugin is deactivated.', 'incalendar' ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * What the migration brings, as a list that opens.
	 */
	protected static function render_what_is_migrated() {
		?>
		<details class="incalendar-disclosure">
			<summary><?php esc_html_e( 'What is migrated', 'incalendar' ); ?></summary>
			<ul class="incalendar-list">
				<li><?php esc_html_e( 'Venues and organizers are migrated with their events; those no event refers to, at the end of the run.', 'incalendar' ); ?></li>
				<li><?php esc_html_e( 'Each event\'s status (canceled or postponed, with its reason), whether it is featured or hidden from listings, and its cost with the currency symbol come along, and each venue\'s coordinates when The Events Calendar stored them; venues without them are located in the background.', 'incalendar' ); ?></li>
				<li><?php esc_html_e( 'Re-running is always safe: already-migrated events are never duplicated, and missing details (venue or organizer links) are filled in.', 'incalendar' ); ?></li>
				<li><?php esc_html_e( 'Recurring events keep repeating: daily, weekly, monthly and yearly rules, with their intervals, end conditions, multi-weekday patterns ("Monday and Wednesday"), weekday positions ("the third Friday"), hand-picked date lists and excluded dates, are translated automatically. Only rare patterns (stacked rules, repeating exclusions, yearly in several months) are approximated and flagged for review.', 'incalendar' ); ?></li>
				<li><?php esc_html_e( 'Each event keeps its address (slug), its categories keep their parents, an event in another timezone than the site\'s is converted, and a virtual or hybrid event of Virtual Events is online in inCalendar, with its link.', 'incalendar' ); ?></li>
				<li><?php esc_html_e( 'What inCalendar has no place for is named on the event in the Events list, for whoever edits it: the organizers beyond the first, the Additional Fields of Events Calendar Pro, and the tickets and attendees of Event Tickets, which stay there.', 'incalendar' ); ?></li>
			</ul>
		</details>
		<?php
	}

	protected static function count_source_events() {
		global $wpdb;
		// post_parent = 0: legacy Events Calendar PRO created a child post per
		// occurrence of a recurring event. We translate the parent's rule
		// instead, so children would only produce duplicates.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- counts The Events Calendar's events, whose post type may not be registered; the count is read as the migration starts.
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_type = 'tribe_events'
			 AND post_parent = 0
			 AND post_status IN ('publish','draft','pending','private','future')"
		);
	}

	protected static function count_source_type( $post_type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- counts The Events Calendar's venues or organizers, whose post type may not be registered; read as the migration starts.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_status IN ('publish','draft','private')",
				$post_type
			)
		);
	}

	/* ----------------------------------------------------------------- AJAX */

	public static function ajax_batch() {
		check_ajax_referer( 'incalendar_migrate', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		global $wpdb;

		$state  = wp_parse_args( get_option( self::STATE_KEY, array() ), array( 'cursor' => 0, 'migrated' => 0, 'left_behind' => array() ) );
		$cursor = (int) $state['cursor'];

		// Cursor (last processed ID), never OFFSET — stable and indexed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the next batch after the cursor: it changes with every batch.
		$batch = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'tribe_events'
				 AND post_parent = 0
				 AND post_status IN ('publish','draft','pending','private','future')
				 AND ID > %d
				 ORDER BY ID ASC
				 LIMIT %d",
				$cursor,
				self::BATCH_SIZE
			)
		);

		foreach ( $batch as $source_id ) {
			self::$left_behind = array();
			self::migrate_event( (int) $source_id );
			foreach ( self::$left_behind as $what => $n ) {
				$state['left_behind'][ $what ] = ( isset( $state['left_behind'][ $what ] ) ? (int) $state['left_behind'][ $what ] : 0 ) + $n;
			}
			$state['cursor'] = (int) $source_id;
			$state['migrated']++;
			update_option( self::STATE_KEY, $state, false ); // Checkpoint per item.
		}

		$total = self::count_source_events();
		$done  = count( $batch ) < self::BATCH_SIZE;

		if ( $done ) {
			// Sweep venues/organizers no event references; they'd otherwise
			// never migrate (linked ones migrate with their events).
			self::migrate_unreferenced( 'tribe_venue' );
			self::migrate_unreferenced( 'tribe_organizer' );

			$state['completed_at'] = time();
			$state['cursor']       = 0; // Re-runs start from the top (existing items are backfilled, not duplicated).
			update_option( self::STATE_KEY, $state, false );
			InCalendar_Logger::info( 'Migration completed', array( 'migrated' => (int) $state['migrated'], 'total' => $total, 'left_behind' => (array) $state['left_behind'] ) );
			do_action( 'incalendar_migration_completed', $state );
		}

		wp_send_json_success(
			array(
				'done'     => $done,
				'migrated' => (int) $state['migrated'],
				'total'    => $total,
			)
		);
	}

	/* ------------------------------------------------------------ Migration */

	/**
	 * Migrate one source event (and its venue/organizer on demand). Idempotent.
	 */
	protected static function migrate_event( $source_id ) {
		$existing = self::already_migrated( $source_id );
		if ( $existing ) {
			// Don't just skip: earlier interrupted or partial runs can leave
			// migrated events without their venue/organizer. Re-running the
			// migration heals those instead of silently ignoring them.
			self::backfill_relations( $existing, $source_id );
			return;
		}

		$source = get_post( $source_id );
		if ( ! $source ) {
			InCalendar_Logger::warning( 'Migration: source event vanished mid-run', array( 'source_id' => $source_id ) );
			return;
		}

		$args                 = self::copy_args( $source, InCalendar_Post_Types::EVENT );
		$args['post_content'] = self::convert_content( $source->post_content );
		$new_id               = wp_insert_post( $args, true );
		if ( is_wp_error( $new_id ) ) {
			InCalendar_Logger::error(
				'Migration: failed to create event copy',
				array( 'source_id' => $source_id, 'error' => $new_id->get_error_message() )
			);
			return;
		}

		update_post_meta( $new_id, self::SOURCE_META, $source_id );

		// Source plugin stores dates as 'Y-m-d H:i:s' in these public meta keys, in the
		// event's own timezone; an event of another timezone than the site's is converted.
		$all_day = get_post_meta( $source_id, '_EventAllDay', true );
		$all_day = ( 'yes' === $all_day || '1' === (string) $all_day );
		$dates   = self::source_dates( $source_id, $all_day );
		$start   = $dates['start'];
		$end     = $dates['end'];
		if ( $dates['converted'] ) {
			InCalendar_Logger::info(
				'Migration: converted the dates from the event\'s timezone to the site\'s',
				array( 'source_id' => $source_id, 'timezone' => $dates['timezone'], 'start' => $start )
			);
		}

		// Recurring source events can carry the SERIES end in _EventEndDate,
		// which would render as one giant weeks-long event. Rebuild the real
		// end from the stored per-occurrence duration instead.
		if ( get_post_meta( $source_id, '_EventRecurrence', true ) && $start && $end ) {
			$occurrence_end = self::occurrence_end( $start, $end, (int) get_post_meta( $source_id, '_EventDuration', true ) );
			if ( $occurrence_end !== $end ) {
				$end = $occurrence_end;
				InCalendar_Logger::info(
					'Migration: clamped series end date on recurring source event',
					array( 'source_id' => $source_id, 'new_end' => $end )
				);
			}
		}

		update_post_meta( $new_id, '_incalendar_start', $start );
		update_post_meta( $new_id, '_incalendar_end', $end ? $end : $start );
		update_post_meta( $new_id, '_incalendar_all_day', $all_day ? 1 : 0 );
		update_post_meta( $new_id, '_incalendar_cost', self::source_cost( $source_id ) );
		update_post_meta( $new_id, '_incalendar_url', esc_url_raw( get_post_meta( $source_id, '_EventURL', true ) ) );

		// Recurrence: translate the source rule where the formats overlap
		// (daily/weekly/monthly/yearly + interval + end). Patterns inCalendar
		// can't express collapse to their closest base rule and get flagged.
		$translated = self::translate_recurrence( $source_id, $start );
		update_post_meta( $new_id, '_incalendar_recurrence', $translated['recurrence'] );
		if ( $translated['lossy'] ) {
			update_post_meta( $new_id, '_incalendar_needs_recurrence_review', 1 );
		}
		if ( 'none' !== $translated['recurrence']['freq'] ) {
			InCalendar_Logger::info(
				'Migration: translated recurrence rule',
				array( 'source_id' => $source_id, 'rule' => $translated['recurrence'], 'lossy' => $translated['lossy'] )
			);
		}

		// Venue / organizer: migrate on demand so ordering never matters. An event
		// with several organizers keeps the first; the others are named for review.
		$venue_source = (int) get_post_meta( $source_id, '_EventVenueID', true );
		if ( $venue_source ) {
			update_post_meta( $new_id, '_incalendar_venue_id', self::migrate_venue( $venue_source ) );
		}
		$org_sources = self::source_organizers( $source_id );
		if ( $org_sources ) {
			update_post_meta( $new_id, '_incalendar_organizer_id', self::migrate_organizer( $org_sources[0] ) );
		}
		if ( count( $org_sources ) > 1 ) {
			// An organizer deleted since is named by its ID.
			$names = array_map(
				function ( $id ) {
					$title = get_post( $id ) ? trim( (string) get_the_title( $id ) ) : '';
					return '' !== $title ? $title : '#' . (int) $id;
				},
				$org_sources
			);
			self::note(
				$new_id,
				sprintf(
					/* translators: 1: how many organizers, 2: the one kept, 3: the others, comma-separated */
					__( 'The Events Calendar listed %1$d organizers. inCalendar keeps one, %2$s; the others were: %3$s.', 'incalendar' ),
					count( $org_sources ),
					$names[0],
					implode( ', ', array_slice( $names, 1 ) )
				)
			);
			InCalendar_Logger::warning( 'Migration: an event has several organizers; inCalendar keeps the first', array( 'event_id' => $new_id, 'source_id' => $source_id, 'kept' => $org_sources[0], 'others' => array_slice( $org_sources, 1 ) ) );
			self::$left_behind['organizers'] = count( $org_sources ) - 1;
		}

		// Categories → incalendar_category (created by name, under their parents), tags copied directly.
		self::migrate_terms( $new_id, $source_id );

		// Featured image: reuse the same attachment, no file duplication.
		$thumb = get_post_thumbnail_id( $source_id );
		if ( $thumb ) {
			set_post_thumbnail( $new_id, $thumb );
		}

		// The status and its reason, featured and hidden, before the occurrences are built, so
		// whatever listens to incalendar_occurrences_rebuilt sees the whole event.
		$flags = self::migrate_flags( $new_id, $source_id, false );

		// Virtual Events: an online or hybrid event, or one moved online, is online in
		// inCalendar too, with its link and the text of its button as the instructions.
		$virtual = self::virtual_meta( $source_id );
		if ( $flags['moved_online'] && 'in_person' === $virtual['attendance'] ) {
			$virtual['attendance'] = 'online';
		}
		if ( 'in_person' !== $virtual['attendance'] ) {
			update_post_meta( $new_id, InCalendar_Registration_Meta::ATTENDANCE, $virtual['attendance'] );
			if ( '' !== $virtual['join_url'] ) {
				update_post_meta( $new_id, InCalendar_Registration_Meta::JOIN_URL, $virtual['join_url'] );
			}
			if ( '' !== $virtual['join_notes'] ) {
				update_post_meta( $new_id, InCalendar_Registration_Meta::JOIN_NOTES, $virtual['join_notes'] );
			}
		}

		// What has no place in inCalendar is named for whoever edits the event, and counted.
		foreach ( self::additional_fields( $source_id ) as $label => $value ) {
			/* translators: 1: the field's label in The Events Calendar, 2: its value */
			self::note( $new_id, sprintf( __( 'Additional field "%1$s" (The Events Calendar): %2$s', 'incalendar' ), $label, $value ) );
			self::$left_behind['additional_fields'] = ( isset( self::$left_behind['additional_fields'] ) ? self::$left_behind['additional_fields'] : 0 ) + 1;
		}
		$tickets = self::ticket_counts( $source_id );
		if ( $tickets['tickets'] || $tickets['attendees'] ) {
			self::note(
				$new_id,
				sprintf(
					/* translators: 1: how many tickets, 2: how many attendees */
					__( 'Event Tickets holds %1$d tickets and %2$d attendees for this event. They stay there: inCalendar does not migrate tickets.', 'incalendar' ),
					$tickets['tickets'],
					$tickets['attendees']
				)
			);
			InCalendar_Logger::warning( 'Migration: the event\'s tickets and attendees stay in Event Tickets', array( 'event_id' => $new_id, 'source_id' => $source_id ) + $tickets );
			self::$left_behind['events_with_tickets'] = 1;
		}
		// Sticky in month view has no equivalent; a map or its link hidden on purpose neither (inCalendar shows both).
		if ( in_array( strtolower( (string) get_post_meta( $source_id, 'sticky', true ) ), array( '1', 'yes', 'true' ), true ) ) {
			self::$left_behind['sticky'] = 1;
		}
		foreach ( array( '_EventShowMap', '_EventShowMapLink' ) as $key ) {
			$shown = strtolower( (string) get_post_meta( $source_id, $key, true ) );
			if ( metadata_exists( 'post', $source_id, $key ) && in_array( $shown, array( '', '0', 'no', 'false' ), true ) ) {
				self::$left_behind[ 'hidden_' . ltrim( $key, '_' ) ] = 1;
			}
		}

		update_post_meta( $new_id, '_incalendar_migration_rev', self::MIGRATION_REV );

		InCalendar_Recurrence::rebuild_occurrences( $new_id );

		do_action( 'incalendar_event_migrated', $new_id, $source_id );
	}

	/**
	 * Adds a line to what the migration could not bring for an event, shown in the
	 * events list until the event is saved.
	 *
	 * @param int    $event_id inCalendar event ID.
	 * @param string $text     The line.
	 */
	protected static function note( $event_id, $text ) {
		$notes   = (array) get_post_meta( $event_id, self::NOTES_META, true );
		$notes[] = $text;
		update_post_meta( $event_id, self::NOTES_META, array_values( array_unique( array_filter( array_map( 'strval', $notes ) ) ) ) );
	}

	/**
	 * An event's start and end as inCalendar stores them: site time. The Events Calendar
	 * stores them in the event's own timezone (_EventTimezone), which may not be the
	 * site's; then they are converted, from the stored UTC times when they are there.
	 * All-day events are whole days and are never converted.
	 *
	 * Public so the tests reach it.
	 *
	 * @param int  $source_id Source event ID.
	 * @param bool $all_day   Whether the event is all-day.
	 * @return array 'start' and 'end' ('Y-m-d H:i:s' or ''), 'converted' (bool) and 'timezone' (the event's, when converted).
	 */
	public static function source_dates( $source_id, $all_day = false ) {
		$start = sanitize_text_field( (string) get_post_meta( $source_id, '_EventStartDate', true ) );
		$end   = sanitize_text_field( (string) get_post_meta( $source_id, '_EventEndDate', true ) );
		$out   = array( 'start' => $start, 'end' => $end, 'converted' => false, 'timezone' => '' );
		$zone  = trim( (string) get_post_meta( $source_id, '_EventTimezone', true ) );
		$site  = wp_timezone();
		if ( $all_day || '' === $start || '' === $zone || $zone === $site->getName() ) {
			return $out;
		}
		$event_zone = self::timezone( $zone );
		foreach ( array( 'start' => '_EventStartDateUTC', 'end' => '_EventEndDateUTC' ) as $key => $utc_key ) {
			$local = $out[ $key ];
			$utc   = sanitize_text_field( (string) get_post_meta( $source_id, $utc_key, true ) );
			if ( '' === $local ) {
				continue;
			}
			try {
				if ( '' !== $utc ) {
					$moment = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
				} elseif ( $event_zone ) {
					$moment = new DateTimeImmutable( $local, $event_zone );
				} else {
					return array( 'start' => $start, 'end' => $end, 'converted' => false, 'timezone' => '' ); // Neither a known zone nor a UTC time: kept as written.
				}
				$out[ $key ] = $moment->setTimezone( $site )->format( 'Y-m-d H:i:s' );
			} catch ( Exception $e ) {
				return array( 'start' => $start, 'end' => $end, 'converted' => false, 'timezone' => '' );
			}
		}
		$out['converted'] = $out['start'] !== $start || $out['end'] !== $end;
		$out['timezone']  = $out['converted'] ? $zone : '';
		return $out;
	}

	/**
	 * A timezone as The Events Calendar names it: a zone name, or a UTC offset written
	 * "UTC+2", "UTC-3.5" or "UTC+05:30".
	 *
	 * @param string $zone The name.
	 * @return DateTimeZone|null Null for one PHP does not know.
	 */
	protected static function timezone( $zone ) {
		if ( preg_match( '/^UTC\s*([+-])\s*(\d{1,2})(?::(\d{2})|\.(\d+))?$/i', $zone, $m ) ) {
			$minutes = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : ( isset( $m[4] ) ? (int) round( 60 * (float) ( '0.' . $m[4] ) ) : 0 );
			$zone    = sprintf( '%s%02d:%02d', $m[1], (int) $m[2], $minutes );
		}
		try {
			return new DateTimeZone( $zone );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * The end of the first occurrence of a series whose _EventEndDate may hold the end of
	 * the whole series: the start plus the stored duration of one occurrence, however long
	 * it is (a ten-day festival that repeats yearly lasts ten days); with no duration
	 * stored, the start itself when the span is over a day, as before.
	 *
	 * Public so the tests reach it.
	 *
	 * @param string $start    'Y-m-d H:i:s'.
	 * @param string $end      'Y-m-d H:i:s'.
	 * @param int    $duration Seconds of one occurrence (_EventDuration), 0 when unknown.
	 * @return string The end to store.
	 */
	public static function occurrence_end( $start, $end, $duration ) {
		$span = strtotime( $end ) - strtotime( $start );
		if ( $duration > 0 && $span > $duration ) {
			return gmdate( 'Y-m-d H:i:s', strtotime( $start ) + $duration );
		}
		if ( $duration <= 0 && $span > DAY_IN_SECONDS ) {
			return $start;
		}
		return $end;
	}

	/**
	 * The organizers of a source event, in order: The Events Calendar keeps one meta row
	 * per organizer.
	 *
	 * Public so the tests reach it.
	 *
	 * @param int $source_id Source event ID.
	 * @return int[]
	 */
	public static function source_organizers( $source_id ) {
		$ids = array();
		foreach ( (array) get_post_meta( $source_id, '_EventOrganizerID' ) as $value ) {
			foreach ( (array) $value as $id ) { // A row holding a list, should one ever be stored serialized.
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * How a source event is attended, from Virtual Events' meta: online, hybrid (both a
	 * venue and a link), or in person; its link and the text of its button.
	 *
	 * Public so the tests reach it.
	 *
	 * @param int $source_id Source event ID.
	 * @return array 'attendance' ('in_person', 'online' or 'mixed'), 'join_url' and 'join_notes'.
	 */
	public static function virtual_meta( $source_id ) {
		$url     = InCalendar_Registration_Meta::sanitize_join_url( get_post_meta( $source_id, '_tribe_events_virtual_url', true ) );
		$virtual = 'yes' === get_post_meta( $source_id, '_tribe_events_is_virtual', true ) || '' !== $url;
		$hybrid  = $virtual && 'yes' === get_post_meta( $source_id, '_tribe_events_is_hybrid', true );
		return array(
			'attendance' => $hybrid ? 'mixed' : ( $virtual ? 'online' : 'in_person' ),
			'join_url'   => $virtual ? $url : '',
			'join_notes' => $virtual ? InCalendar_Registration_Meta::sanitize_join_notes( get_post_meta( $source_id, '_tribe_events_virtual_linked_button_text', true ) ) : '',
		);
	}

	/**
	 * The Additional Fields of Events Calendar Pro on a source event, by their label.
	 *
	 * @param int $source_id Source event ID.
	 * @return string[] Label => value, text.
	 */
	protected static function additional_fields( $source_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the source's custom fields, by the prefix of their keys: no meta function reads by prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key", $source_id, $wpdb->esc_like( '_ecp_custom_' ) . '%' ),
			ARRAY_A
		);
		if ( ! $rows ) {
			return array();
		}
		$labels  = array();
		$options = get_option( 'tribe_events_calendar_options', array() );
		foreach ( isset( $options['custom-fields'] ) && is_array( $options['custom-fields'] ) ? $options['custom-fields'] : array() as $field ) {
			if ( is_array( $field ) && ! empty( $field['name'] ) && ! empty( $field['label'] ) ) {
				$labels[ $field['name'] ] = sanitize_text_field( $field['label'] );
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$value = is_string( $row['meta_value'] ) ? trim( wp_strip_all_tags( $row['meta_value'] ) ) : '';
			if ( '' !== $value ) {
				$label         = isset( $labels[ $row['meta_key'] ] ) ? $labels[ $row['meta_key'] ] : $row['meta_key'];
				$out[ $label ] = $value;
			}
		}
		return $out;
	}

	/**
	 * How many tickets and attendees Event Tickets holds for a source event, whichever
	 * of its ways of selling made them: Tickets Commerce, RSVP, PayPal tickets or
	 * WooCommerce tickets.
	 *
	 * Public so the tests reach it.
	 *
	 * @param int $source_id Source event ID.
	 * @return int[] 'tickets' and 'attendees'.
	 */
	public static function ticket_counts( $source_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the tickets sold for the source event, counted by type in one join; read once an event.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_type, COUNT(*) AS n FROM {$wpdb->postmeta} m
				 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE m.meta_key IN ( '_tec_tickets_commerce_event', '_tribe_rsvp_for_event', '_tribe_tpp_for_event', '_tribe_wooticket_for_event', '_tribe_rsvp_event', '_tribe_tpp_event', '_tribe_wooticket_event' )
				 AND m.meta_value = %s AND p.post_status <> 'trash'
				 GROUP BY p.post_type",
				(string) (int) $source_id
			),
			ARRAY_A
		);
		$counts = array( 'tickets' => 0, 'attendees' => 0 );
		foreach ( (array) $rows as $row ) {
			$kind = in_array( $row['post_type'], array( 'tec_tc_attendee', 'tribe_rsvp_attendees', 'tribe_tpp_attendees', 'tribe_wooticket' ), true ) ? 'attendees' : 'tickets';
			$counts[ $kind ] += (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Attach venue/organizer to an already-migrated event when the source
	 * has one and the copy lacks it.
	 *
	 * @param int $event_id  inCalendar event ID.
	 * @param int $source_id Source event ID.
	 */
	protected static function backfill_relations( $event_id, $source_id ) {
		$venue_source = (int) get_post_meta( $source_id, '_EventVenueID', true );
		if ( $venue_source && ! (int) get_post_meta( $event_id, '_incalendar_venue_id', true ) ) {
			$venue_id = self::migrate_venue( $venue_source );
			if ( $venue_id ) {
				update_post_meta( $event_id, '_incalendar_venue_id', $venue_id );
				InCalendar_Logger::info( 'Migration: backfilled venue link', array( 'event_id' => $event_id, 'venue_id' => $venue_id ) );
			}
		}
		$org_sources = self::source_organizers( $source_id );
		if ( $org_sources && ! (int) get_post_meta( $event_id, '_incalendar_organizer_id', true ) ) {
			$org_id = self::migrate_organizer( $org_sources[0] );
			if ( $org_id ) {
				update_post_meta( $event_id, '_incalendar_organizer_id', $org_id );
				InCalendar_Logger::info( 'Migration: backfilled organizer link', array( 'event_id' => $event_id, 'organizer_id' => $org_id ) );
			}
		}

		// Categories/tags: fills only empty taxonomies, so curated terms stay.
		self::migrate_terms( $event_id, $source_id );

		// Copies made before the flags came along get them and the cost's currency, once.
		self::refresh_copy( $event_id, $source_id );
	}

	/**
	 * Copy the source event's categories (→ incalendar_category, each under its parent, the
	 * parents recreated as needed) and tags onto the inCalendar copy. Only fills empty
	 * taxonomies, so re-runs never overwrite terms an editor already curated.
	 *
	 * @param int $new_id    inCalendar event ID.
	 * @param int $source_id Source event ID.
	 */
	protected static function migrate_terms( $new_id, $source_id ) {
		$existing_cats = wp_get_object_terms( $new_id, InCalendar_Post_Types::CATEGORY, array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $existing_cats ) && empty( $existing_cats ) ) {
			$new_term_ids = array();
			foreach ( self::source_terms( $source_id, 'tribe_events_cat' ) as $term ) {
				$target = self::target_category( $term );
				if ( $target ) {
					$new_term_ids[] = $target;
				}
			}
			if ( $new_term_ids ) {
				wp_set_object_terms( $new_id, array_values( array_unique( $new_term_ids ) ), InCalendar_Post_Types::CATEGORY );
			}
		}

		$existing_tags = wp_get_object_terms( $new_id, 'post_tag', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $existing_tags ) && empty( $existing_tags ) ) {
			$tags = self::source_terms( $source_id, 'post_tag' );
			if ( $tags ) {
				wp_set_object_terms( $new_id, wp_list_pluck( $tags, 'name' ), 'post_tag' );
			}
		}
	}

	/**
	 * The event category standing for a source category: the one with its name under the
	 * same parent (two "Youth" under different parents stay two), created when missing,
	 * its parents first. Two source categories with one name and one parent are one.
	 *
	 * Public so the tests reach it.
	 *
	 * @param object $term  A row of source_terms(): term_id, name, slug, parent.
	 * @param int    $depth How deep the parents go, so a loop in the source ends.
	 * @return int The term's ID, or 0 when it could not be created.
	 */
	public static function target_category( $term, $depth = 0 ) {
		$parent_target = 0;
		if ( ! empty( $term->parent ) && $depth < 10 ) {
			$parent_source = self::source_term( (int) $term->parent, 'tribe_events_cat' );
			if ( $parent_source ) {
				$parent_target = self::target_category( $parent_source, $depth + 1 );
			}
		}
		$existing = get_terms(
			array(
				'taxonomy'   => InCalendar_Post_Types::CATEGORY,
				'name'       => $term->name,
				'parent'     => $parent_target,
				'hide_empty' => false,
			)
		);
		foreach ( is_wp_error( $existing ) ? array() : (array) $existing as $candidate ) {
			if ( $candidate->name === $term->name && (int) $candidate->parent === $parent_target ) {
				return (int) $candidate->term_id;
			}
		}
		$created = wp_insert_term( $term->name, InCalendar_Post_Types::CATEGORY, array( 'slug' => $term->slug . '-incalendar', 'parent' => $parent_target ) );
		if ( is_wp_error( $created ) ) {
			// The slug taken by a category under another parent: WordPress chooses one.
			$created = wp_insert_term( $term->name, InCalendar_Post_Types::CATEGORY, array( 'parent' => $parent_target ) );
		}
		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	/**
	 * Terms attached to a source post, read straight from the term tables.
	 *
	 * get_the_terms() errors out when the taxonomy isn't registered — and
	 * tribe_events_cat only exists while The Events Calendar is ACTIVE. The
	 * migrator promises to work from data alone (source plugin deactivated),
	 * so relationships are read directly; they persist either way.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $taxonomy  Taxonomy name.
	 * @return object[] Rows with term_id, name, slug and parent.
	 */
	protected static function source_terms( $source_id, $taxonomy ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the terms of The Events Calendar's taxonomy, which is not registered when its plugin is off: get_terms() would refuse it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.parent FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				 WHERE tr.object_id = %d AND tt.taxonomy = %s",
				$source_id,
				$taxonomy
			)
		);
		return $rows ? $rows : array();
	}

	/**
	 * One term of the source, by ID, read the same way.
	 *
	 * @param int    $term_id  Its ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return object|null Row with term_id, name, slug and parent.
	 */
	protected static function source_term( $term_id, $taxonomy ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a term of The Events Calendar's taxonomy, which is not registered when its plugin is off: get_term() would refuse it.
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.parent FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE t.term_id = %d AND tt.taxonomy = %s",
				$term_id,
				$taxonomy
			)
		);
	}

	/**
	 * Migrate source venues/organizers that no event references — they only
	 * migrate on demand otherwise, so standalone records would never arrive.
	 * Runs once at the end of a migration pass.
	 *
	 * @param string $post_type 'tribe_venue' or 'tribe_organizer'.
	 */
	protected static function migrate_unreferenced( $post_type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the venues or organizers no event names, a join of posts and meta; read once, as the migration ends.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.meta_key = %s AND m.meta_value = p.ID
				 WHERE p.post_type = %s AND p.post_status IN ('publish','draft','private')
				 AND m.post_id IS NULL
				 LIMIT 500",
				self::SOURCE_META,
				$post_type
			)
		);
		foreach ( $ids as $id ) {
			if ( 'tribe_venue' === $post_type ) {
				self::migrate_venue( (int) $id );
			} else {
				self::migrate_organizer( (int) $id );
			}
		}
		if ( $ids ) {
			InCalendar_Logger::info( 'Migration: migrated unreferenced records', array( 'post_type' => $post_type, 'count' => count( $ids ) ) );
		}
	}

	protected static function migrate_venue( $source_id ) {
		$existing = self::already_migrated( $source_id );
		if ( $existing ) {
			return $existing;
		}
		$source = get_post( $source_id );
		if ( ! $source ) {
			return 0;
		}
		$new_id = wp_insert_post( self::copy_args( $source, InCalendar_Post_Types::VENUE ), true );
		if ( is_wp_error( $new_id ) ) {
			InCalendar_Logger::error( 'Migration: failed to create venue copy', array( 'source_id' => $source_id, 'error' => $new_id->get_error_message() ) );
			return 0;
		}
		update_post_meta( $new_id, self::SOURCE_META, $source_id );

		$map = array(
			'_VenueAddress' => '_incalendar_venue_address',
			'_VenueCity'    => '_incalendar_venue_city',
			'_VenueState'   => '_incalendar_venue_state',
			'_VenueZip'     => '_incalendar_venue_zip',
			'_VenueCountry' => '_incalendar_venue_country',
			'_VenuePhone'   => '_incalendar_venue_phone',
			'_VenueURL'     => '_incalendar_venue_website',
		);
		foreach ( $map as $from => $to ) {
			$value = get_post_meta( $source_id, $from, true );
			update_post_meta( $new_id, $to, '_incalendar_venue_website' === $to ? esc_url_raw( $value ) : sanitize_text_field( $value ) );
		}
		// Outside the US The Events Calendar keeps the state as a province.
		if ( '' === get_post_meta( $new_id, '_incalendar_venue_state', true ) ) {
			update_post_meta( $new_id, '_incalendar_venue_state', sanitize_text_field( get_post_meta( $source_id, '_VenueProvince', true ) ) );
		}
		// The coordinates The Events Calendar stored (Pro writes them), else a lookup in the background.
		$coords = self::source_coordinates( get_post_meta( $source_id, '_VenueLat', true ), get_post_meta( $source_id, '_VenueLng', true ) );
		if ( $coords ) {
			update_post_meta( $new_id, '_incalendar_venue_lat', $coords['lat'] );
			update_post_meta( $new_id, '_incalendar_venue_lng', $coords['lng'] );
		} else {
			InCalendar_Geo::queue( $new_id );
		}
		return (int) $new_id;
	}

	protected static function migrate_organizer( $source_id ) {
		$existing = self::already_migrated( $source_id );
		if ( $existing ) {
			return $existing;
		}
		$source = get_post( $source_id );
		if ( ! $source ) {
			return 0;
		}
		$new_id = wp_insert_post( self::copy_args( $source, InCalendar_Post_Types::ORGANIZER ), true );
		if ( is_wp_error( $new_id ) ) {
			InCalendar_Logger::error( 'Migration: failed to create organizer copy', array( 'source_id' => $source_id, 'error' => $new_id->get_error_message() ) );
			return 0;
		}
		update_post_meta( $new_id, self::SOURCE_META, $source_id );

		$map = array(
			'_OrganizerPhone'   => '_incalendar_organizer_phone',
			'_OrganizerEmail'   => '_incalendar_organizer_email',
			'_OrganizerWebsite' => '_incalendar_organizer_website',
		);
		foreach ( $map as $from => $to ) {
			$value = get_post_meta( $source_id, $from, true );
			if ( '_incalendar_organizer_email' === $to ) {
				$value = sanitize_email( $value );
			} elseif ( '_incalendar_organizer_website' === $to ) {
				$value = esc_url_raw( $value );
			} else {
				$value = sanitize_text_field( $value );
			}
			update_post_meta( $new_id, $to, $value );
		}
		return (int) $new_id;
	}

	/**
	 * Gives a copy its source's status and reason, featured and hidden flags, through
	 * InCalendar_Event_Flags::write_flags(). A new copy gets them as they are. With $fill_only,
	 * for a copy made before the flags came along that may have been edited since, only what the source
	 * sets and the copy lacks: the status and its reason while the copy is Scheduled,
	 * featured and hidden while the copy has them off. No flag the copy has is taken away.
	 *
	 * An event moved online (Virtual Events) has no inCalendar status: it stays Scheduled,
	 * with a warning in the log.
	 *
	 * @param int  $event_id  inCalendar event ID.
	 * @param int  $source_id Source event ID.
	 * @param bool $fill_only Whether only what the copy lacks is written.
	 * @return array The source's flags, as source_flags() reads them.
	 */
	public static function migrate_flags( $event_id, $source_id, $fill_only ) {
		$meta = array();
		foreach ( self::SOURCE_FLAG_KEYS as $key ) {
			$meta[ $key ] = get_post_meta( $source_id, $key, true );
		}
		$flags = self::source_flags( $meta );

		if ( $flags['moved_online'] ) {
			InCalendar_Logger::warning(
				'Migration: an event moved online in The Events Calendar is Scheduled',
				array( 'event_id' => $event_id, 'source_id' => $source_id )
			);
		}

		if ( ! $fill_only ) {
			$write = array(
				'status'   => $flags['status'],
				'reason'   => $flags['reason'],
				'featured' => $flags['featured'],
				'hidden'   => $flags['hidden'],
			);
		} else {
			$write = array();
			if ( '' !== $flags['status'] && 'scheduled' === InCalendar_Event_Flags::status( $event_id ) ) {
				$write['status'] = $flags['status'];
				$write['reason'] = $flags['reason'];
			}
			if ( $flags['featured'] && ! InCalendar_Event_Flags::is_featured( $event_id ) ) {
				$write['featured'] = true;
			}
			if ( $flags['hidden'] && ! InCalendar_Event_Flags::is_hidden( $event_id ) ) {
				$write['hidden'] = true;
			}
		}
		InCalendar_Event_Flags::write_flags( $event_id, $write );

		return $flags;
	}

	/**
	 * Gives a copy made before the flags came along what the migration brings since, once: the flags
	 * its source sets and it lacks (migrate_flags(), filling only), and the currency
	 * symbol in its cost while the cost is still the one copied. The marker
	 * _incalendar_migration_rev keeps a later edit, such as a status set back to Scheduled,
	 * from being undone by the next run.
	 *
	 * @param int $event_id  inCalendar event ID.
	 * @param int $source_id Source event ID; 0 when unknown, and only the marker is written.
	 * @return bool False when the copy had them already.
	 */
	public static function refresh_copy( $event_id, $source_id ) {
		if ( (int) get_post_meta( $event_id, '_incalendar_migration_rev', true ) >= self::MIGRATION_REV ) {
			return false;
		}

		if ( $source_id ) {
			self::migrate_flags( $event_id, $source_id, true );
			// A cost edited since the migration is the editor's: only the one copied as it was gets the symbol.
			if ( (string) get_post_meta( $event_id, '_incalendar_cost', true ) === sanitize_text_field( get_post_meta( $source_id, '_EventCost', true ) ) ) {
				update_post_meta( $event_id, '_incalendar_cost', self::source_cost( $source_id ) );
			}
		}
		update_post_meta( $event_id, '_incalendar_migration_rev', self::MIGRATION_REV );

		return true;
	}

	/**
	 * An event's flags as The Events Calendar stores them. The status is
	 * _tribe_events_status, else the older key of the Events Control extension with
	 * the reason it kept per status; 'cancelled' reads as canceled. Moved online
	 * becomes no status, and 'moved_online' says so.
	 *
	 * Public so the tests reach it.
	 *
	 * @param array $meta The raw values of SOURCE_FLAG_KEYS, by key; a key left out reads as ''.
	 * @return array 'status' ('canceled', 'postponed' or ''), 'reason' ('' without a status),
	 *               'featured', 'hidden' and 'moved_online' (bool).
	 */
	public static function source_flags( array $meta ) {
		$meta = array_map(
			function ( $value ) {
				return is_scalar( $value ) ? trim( (string) $value ) : '';
			},
			wp_parse_args( $meta, array_fill_keys( self::SOURCE_FLAG_KEYS, '' ) )
		);

		$status = strtolower( $meta['_tribe_events_status'] );
		$reason = $meta['_tribe_events_status_reason'];
		if ( '' === $status ) {
			// Before 5.11 the Events Control extension kept the status, and a reason per status.
			$status = strtolower( $meta['_tribe_events_control_status'] );
			$legacy = '_tribe_events_control_status_' . ( 'cancelled' === $status ? 'canceled' : $status ) . '_reason';
			$reason = isset( $meta[ $legacy ] ) ? $meta[ $legacy ] : '';
		}
		$moved_online = 'moved-online' === $status;
		$status       = InCalendar_Event_Flags::sanitize_status( 'cancelled' === $status ? 'canceled' : $status );

		return array(
			'status'       => $status,
			'reason'       => '' === $status ? '' : sanitize_text_field( $reason ),
			'featured'     => ! empty( $meta['_tribe_featured'] ),
			'hidden'       => in_array( strtolower( $meta['_EventHideFromUpcoming'] ), array( 'yes', '1' ), true ),
			'moved_online' => $moved_online,
		);
	}

	/**
	 * An event's cost as The Events Calendar shows it: with the event's currency symbol,
	 * else the site-wide default symbol, else $, before the number, or after it when the
	 * event (or else the site-wide setting) says so. The Events Calendar writes "after" as
	 * 'suffix' from its editors and as 'postfix' through its repository (REST, imports);
	 * both are read. Clean text, whatever the source holds.
	 *
	 * Public so the tests reach it.
	 *
	 * @param int $source_id Source event ID.
	 * @return string
	 */
	public static function source_cost( $source_id ) {
		$options = get_option( 'tribe_events_calendar_options', array() );
		$options = is_array( $options ) ? $options : array();

		$cost   = sanitize_text_field( get_post_meta( $source_id, '_EventCost', true ) );
		$symbol = sanitize_text_field( get_post_meta( $source_id, '_EventCurrencySymbol', true ) );
		if ( '' === $symbol ) {
			$symbol = isset( $options['defaultCurrencySymbol'] ) && is_scalar( $options['defaultCurrencySymbol'] ) ? sanitize_text_field( $options['defaultCurrencySymbol'] ) : '';
			$symbol = '' === $symbol ? '$' : $symbol;
		}
		$position = (string) get_post_meta( $source_id, '_EventCurrencyPosition', true );
		if ( 'postfix' === $position ) {
			$position = 'suffix';
		}
		if ( '' === $position ) {
			// The site-wide setting, stored as a checkbox: true, 1, 'yes' and the like put the symbol after.
			$reverse  = isset( $options['reverseCurrencyPosition'] ) && is_scalar( $options['reverseCurrencyPosition'] ) ? strtolower( (string) $options['reverseCurrencyPosition'] ) : '';
			$position = in_array( $reverse, array( '1', 'yes', 'true', 'on' ), true ) ? 'suffix' : 'prefix';
		}

		return sanitize_text_field( self::cost_with_currency( $cost, $symbol, $position ) );
	}

	/**
	 * A cost with its currency symbol, as The Events Calendar formats one: only a number
	 * or a range of numbers gets it ("10 - 20" becomes "$10 - $20", "10" with a suffix
	 * "10€"). Text, a cost that holds the symbol already and 0 stay as written.
	 *
	 * Public so the tests reach it.
	 *
	 * @param string $cost     The cost.
	 * @param string $symbol   The currency symbol; '' for none.
	 * @param string $position 'suffix' for after the number; anything else is before it.
	 * @return string
	 */
	public static function cost_with_currency( $cost, $symbol, $position ) {
		$cost   = (string) $cost;
		$symbol = (string) $symbol;
		if ( '' === $symbol || ! preg_match( '/^\s*\d[\d.,]*(\s*(?:-|–|—|to)\s*\d[\d.,]*)?\s*$/u', $cost ) || ! preg_match( '/[1-9]/', $cost ) ) {
			return $cost;
		}

		return preg_replace_callback(
			'/\d[\d.,]*\d|\d/',
			function ( $number ) use ( $symbol, $position ) {
				return 'suffix' === $position ? $number[0] . $symbol : $symbol . $number[0];
			},
			$cost
		);
	}

	/**
	 * A venue's coordinates as The Events Calendar stored them (_VenueLat, _VenueLng):
	 * both numbers, in range, and not both 0, which marks a venue never placed.
	 *
	 * Public so the importer can reuse it (InCalendar_Importer).
	 *
	 * @param mixed $lat The stored latitude.
	 * @param mixed $lng The stored longitude.
	 * @return array|null 'lat' and 'lng' as strings, or null.
	 */
	public static function source_coordinates( $lat, $lng ) {
		$lat = InCalendar_Blocks::sanitize_coordinate( $lat );
		$lng = InCalendar_Blocks::sanitize_coordinate( $lng );
		if ( '' === $lat || '' === $lng || ( 0.0 === (float) $lat && 0.0 === (float) $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
			return null;
		}

		return array(
			'lat' => $lat,
			'lng' => $lng,
		);
	}

	/**
	 * The wp_insert_post() arguments of a copy: the source's title, raw content and
	 * password; for an event also its excerpt, status, date and author; for a venue
	 * or an organizer the status 'private' when the source is private, else
	 * 'publish'. The Events Calendar's free plugin has no pages for venues and
	 * organizers, so a draft one was never meant hidden; a private one stays
	 * private, since inCalendar gives it a page and a REST endpoint.
	 *
	 * Public so the tests reach it.
	 *
	 * @param WP_Post $source    The post of The Events Calendar.
	 * @param string  $post_type The copy's post type.
	 * @return array
	 */
	public static function copy_args( $source, $post_type ) {
		$args = array(
			'post_type'     => $post_type,
			'post_title'    => $source->post_title,
			// The public address stays; WordPress makes it unique among inCalendar's own.
			'post_name'     => isset( $source->post_name ) ? (string) $source->post_name : '',
			'post_content'  => $source->post_content,
			// Slashed, as wp_insert_post() unslashes it: a backslash in the password is kept.
			'post_password' => wp_slash( (string) $source->post_password ),
		);
		if ( InCalendar_Post_Types::EVENT === $post_type ) {
			$args['post_excerpt'] = $source->post_excerpt;
			$args['post_status']  = $source->post_status;
			$args['post_date']    = $source->post_date;
			$args['post_author']  = $source->post_author;
		} else {
			$args['post_status'] = 'private' === $source->post_status ? 'private' : 'publish';
		}
		// WordPress keeps no password on a private post (wp_insert_post()).
		if ( 'private' === $args['post_status'] ) {
			$args['post_password'] = '';
		}

		return $args;
	}

	/**
	 * An event's content as inCalendar keeps it: without the source plugin's shortcodes and
	 * blocks, and, when it has blocks, with the details block first unless it has one.
	 *
	 * Content without blocks, written in the classic editor, stays without one. It relies on
	 * wpautop for its paragraphs and line breaks, which do_blocks() turns off for content
	 * that has a block, and the event's page prepends the details box to it anyway
	 * (InCalendar_Views::single_event_details()).
	 *
	 * @param string $content The source event's content.
	 * @return string
	 */
	public static function convert_content( $content ) {
		$content = (string) $content;

		// The source's shortcodes ([tribe_events], [tribe_event_inline]…) would print as text.
		$content = (string) preg_replace( '/\\[\\/?tribe_[a-z_]*(?:\\s[^\\]]*)?\\]/i', '', $content );

		if ( false !== strpos( $content, 'wp:tribe/' ) ) {
			$content = trim( serialize_blocks( self::without_source_blocks( parse_blocks( $content ) ) ) );
		}

		if ( has_blocks( $content ) && ! has_block( 'incalendar/event-details', $content ) ) {
			$content = "<!-- wp:incalendar/event-details /-->\n\n" . $content;
		}

		return $content;
	}

	/**
	 * Blocks without the source plugin's, at any depth: a tribe/* block inside a group
	 * goes too, and the group's inner content loses its place for it, so the group
	 * serializes whole.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	protected static function without_source_blocks( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) && 0 === strpos( $block['blockName'], 'tribe/' ) ) {
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$kept    = array();
				$content = array();
				$index   = 0;
				foreach ( (array) $block['innerContent'] as $chunk ) {
					if ( is_string( $chunk ) ) {
						$content[] = $chunk;
						continue;
					}
					$inner = isset( $block['innerBlocks'][ $index ] ) ? self::without_source_blocks( array( $block['innerBlocks'][ $index ] ) ) : array();
					++$index;
					if ( $inner ) {
						$kept[]    = $inner[0];
						$content[] = null;
					}
				}
				$block['innerBlocks']  = $kept;
				$block['innerContent'] = $content;
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * Translate The Events Calendar's `_EventRecurrence` structure into
	 * inCalendar's freq/interval/until format.
	 *
	 * Handles both the TEC 4+ shape (rules nested under 'rules') and the
	 * TEC 3 flat shape. Rules with no inCalendar equivalent (specific-date
	 * lists, multi-weekday patterns, month-position patterns, stacked
	 * rules, exclusions) translate to their closest base rule and are
	 * reported as lossy so the event gets the review flag.
	 *
	 * @param int    $source_id Source event ID.
	 * @param string $start     Event start datetime 'Y-m-d H:i:s'.
	 * @return array { recurrence: array, lossy: bool }
	 */
	public static function translate_recurrence( $source_id, $start ) {
		$out = InCalendar_Recurrence::rule_defaults();
		$raw = get_post_meta( $source_id, '_EventRecurrence', true );

		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return array( 'recurrence' => $out, 'lossy' => false );
		}

		$rules = isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? array_values( $raw['rules'] ) : array( $raw );
		$lossy = false;

		// The source stores each hand-picked date as its own rule; split
		// those from actual repeating rules.
		$recurring = array();
		foreach ( $rules as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$r_custom = isset( $r['custom'] ) && is_array( $r['custom'] ) ? $r['custom'] : array();
			if ( isset( $r_custom['type'] ) && 'Date' === $r_custom['type'] ) {
				$picked = isset( $r_custom['date']['date'] ) ? substr( sanitize_text_field( $r_custom['date']['date'] ), 0, 10 ) : '';
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $picked ) ) {
					$out['dates'][] = $picked;
				} else {
					$lossy = true;
				}
				continue;
			}
			$recurring[] = $r;
		}
		$out['dates'] = array_values( array_unique( $out['dates'] ) );
		if ( count( $recurring ) > 1 ) {
			$lossy = true; // Stacked repeating rules: only the first translates.
		}

		$rule   = $recurring ? $recurring[0] : array();
		$type   = isset( $rule['type'] ) ? $rule['type'] : '';
		$custom = isset( $rule['custom'] ) && is_array( $rule['custom'] ) ? $rule['custom'] : array();

		$simple_map = array(
			'Every Day'   => 'daily',
			'Every Week'  => 'weekly',
			'Every Month' => 'monthly',
			'Every Year'  => 'yearly',
		);
		$custom_map = array(
			'Daily'   => 'daily',
			'Weekly'  => 'weekly',
			'Monthly' => 'monthly',
			'Yearly'  => 'yearly',
		);

		if ( isset( $simple_map[ $type ] ) ) {
			$out['freq'] = $simple_map[ $type ];
		} elseif ( 'Custom' === $type && isset( $custom['type'] ) && isset( $custom_map[ $custom['type'] ] ) ) {
			$out['freq']     = $custom_map[ $custom['type'] ];
			$out['interval'] = isset( $custom['interval'] ) ? max( 1, (int) $custom['interval'] ) : 1;

			// Weekly on specific days ("Monday and Wednesday") — exact now.
			// Source weekday numbers are ISO (1 Mon … 7 Sun), same as ours.
			if ( 'weekly' === $out['freq'] && ! empty( $custom['week']['day'] ) ) {
				$out['weekdays'] = array_values(
					array_unique(
						array_filter(
							array_map( 'intval', (array) $custom['week']['day'] ),
							function ( $d ) {
								return $d >= 1 && $d <= 7;
							}
						)
					)
				);
			}

			// Monthly patterns: same-date, or a weekday position ("third Friday").
			if ( 'monthly' === $out['freq'] && ! empty( $custom['month'] ) && is_array( $custom['month'] ) ) {
				$month    = $custom['month'];
				$ordinals = array(
					'First'  => 1,
					'Second' => 2,
					'Third'  => 3,
					'Fourth' => 4,
					'Last'   => -1,
				);
				if ( isset( $month['number'], $month['day'] ) && isset( $ordinals[ $month['number'] ] ) ) {
					$out['monthday'] = 'position';
					$out['position'] = array(
						'week' => $ordinals[ $month['number'] ],
						'day'  => min( 7, max( 1, (int) $month['day'] ) ),
					);
				} elseif ( isset( $month['number'] ) && 'Fifth' === $month['number'] ) {
					$lossy = true; // A "fifth X" position has no equivalent; falls back to same-date.
				} elseif ( isset( $month['number'] ) && is_numeric( $month['number'] ) ) {
					// "On day N of the month" — exact only when N is the start's day.
					if ( $start && (int) substr( $start, 8, 2 ) !== (int) $month['number'] ) {
						$lossy = true;
					}
				}
			}

			// Yearly in several months, or in another month than the start's, has no
			// equivalent: yearly repeats in the start's month. Events Calendar Pro 7
			// writes the months as one string, "3,9".
			if ( 'yearly' === $out['freq'] && ! empty( $custom['year']['month'] ) ) {
				$months = self::listed_numbers( $custom['year']['month'] );
				if ( count( $months ) > 1 || ( $months && $start && (int) substr( $start, 5, 2 ) !== $months[0] ) ) {
					$lossy = true;
				}
			}
		} elseif ( '' !== $type && 'None' !== $type ) {
			$lossy = true; // Unknown rule type: single event (plus any picked dates).
		}

		// Exclusions: specific skipped dates translate exactly; repeating
		// exclusion rules do not.
		if ( ! empty( $raw['exclusions'] ) && is_array( $raw['exclusions'] ) ) {
			foreach ( $raw['exclusions'] as $exclusion ) {
				$ex_custom = isset( $exclusion['custom'] ) && is_array( $exclusion['custom'] ) ? $exclusion['custom'] : array();
				$ex_date   = isset( $ex_custom['date']['date'] ) ? substr( sanitize_text_field( $ex_custom['date']['date'] ), 0, 10 ) : '';
				if ( isset( $ex_custom['type'] ) && 'Date' === $ex_custom['type'] && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ex_date ) ) {
					$out['exclude'][] = $ex_date;
				} else {
					$lossy = true;
				}
			}
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the dates a repeating event skips, a key of its rule: no query, and nothing for get_posts().
			$out['exclude'] = array_values( array_unique( $out['exclude'] ) );
		}

		// End condition: a date, an occurrence count, or never (never is fine —
		// inCalendar expands a series within a window around now that moves along).
		$end_type = isset( $rule['end-type'] ) ? $rule['end-type'] : 'Never';
		if ( 'none' !== $out['freq'] ) {
			if ( 'On' === $end_type && ! empty( $rule['end'] ) ) {
				$out['until'] = substr( sanitize_text_field( $rule['end'] ), 0, 10 );
			} elseif ( 'After' === $end_type && ! empty( $rule['end-count'] ) && $start ) {
				$out['until'] = self::count_to_until( $start, $out, (int) $rule['end-count'] );
			}
			if ( $out['until'] && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $out['until'] ) ) {
				$out['until'] = '';
				$lossy        = true;
			}
		}

		return array( 'recurrence' => $out, 'lossy' => $lossy );
	}

	/**
	 * inCalendar has no "after N occurrences" end type; convert the count to the date of
	 * the Nth occurrence of the rule itself (InCalendar_Recurrence::nth_date()), so "Monday
	 * and Wednesday, 6 times" ends on the sixth, not at the end of its week, and "the
	 * third Friday, 3 times" on the third Friday.
	 *
	 * @param string $start Series start.
	 * @param array  $rule  The translated rule so far.
	 * @param int    $count N.
	 * @return string 'Y-m-d', or '' when it could not be worked out.
	 */
	protected static function count_to_until( $start, array $rule, $count ) {
		return InCalendar_Recurrence::nth_date( $start, $rule, $count );
	}

	/**
	 * Numbers listed in a value, however The Events Calendar wrote them: an array of
	 * numbers, or of strings each holding one or several separated by commas.
	 *
	 * @param mixed $value The value.
	 * @return int[] Distinct, in order, zero and less left out.
	 */
	protected static function listed_numbers( $value ) {
		$numbers = array();
		foreach ( (array) $value as $item ) {
			foreach ( explode( ',', (string) $item ) as $piece ) {
				if ( is_numeric( trim( $piece ) ) && (int) $piece > 0 ) {
					$numbers[] = (int) $piece;
				}
			}
		}
		return array_values( array_unique( $numbers ) );
	}

	/**
	 * Return the inCalendar post ID already created from a source ID, or 0.
	 */
	protected static function already_migrated( $source_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the post a source was migrated to, by its meta; a cached answer would miss what this batch just made.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %d LIMIT 1",
				self::SOURCE_META,
				$source_id
			)
		);
	}
}
