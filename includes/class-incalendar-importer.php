<?php
/**
 * Writes imported events: stages the items a source built, previews what an import
 * would do, runs it in batches with a checkpoint after every item, and keeps the
 * history of the runs. One place for what every source shares: finding an event
 * imported before, the rule that an editor's change wins, venues, organizers,
 * categories, tags and images.
 *
 * Meta on an imported event: _incalendar_import_source (the source's key), _incalendar_import_uid,
 * _incalendar_import_hash (md5 of the item last applied), _incalendar_import_at (UTC) and
 * _incalendar_import_edited (1 once someone saves the event by hand). On a venue or an
 * organizer an import created: _incalendar_import_source. On an image it brought:
 * _incalendar_import_image_url.
 *
 * @package InCalendar
 */

defined( 'ABSPATH' ) || exit;

class InCalendar_Importer {

	const SOURCE_META    = '_incalendar_import_source';
	const UID_META       = '_incalendar_import_uid';
	const HASH_META      = '_incalendar_import_hash';
	const AT_META        = '_incalendar_import_at';
	const EDITED_META    = '_incalendar_import_edited';
	const IMAGE_URL_META = '_incalendar_import_image_url';

	const JOB_PREFIX  = 'incalendar_import_job_'; // The job: incalendar_import_job_{id}; its items: incalendar_import_job_{id}_{n}.
	const JOBS_OPTION = 'incalendar_import_jobs'; // Every job staged and not removed yet: ID => when it was staged.
	const HISTORY     = 'incalendar_import_history';

	const CHUNK         = 50;
	const BATCH         = 15;
	const HISTORY_MAX   = 30;
	const ERRORS_MAX    = 50;
	const JOB_TTL       = DAY_IN_SECONDS;
	const TIME_BUDGET   = 20; // Seconds a batch may take before it stops and reports it is not done.
	const IMAGE_TIMEOUT = 15; // Seconds an image's download may take.
	const IMAGE_BYTES   = 10485760; // The most an image's download may weigh: 10 MB.
	const MAX_ITEMS     = 5000; // The most events one import takes: a source cannot fill the site.
	const REQUEST_LIMIT = 28; // Seconds a batch must end within: no download starts that could run past it.

	/**
	 * Whether import_item() is writing, so its own saves are not taken for an editor's.
	 *
	 * @var bool
	 */
	private static $importing = false;

	/**
	 * Lookups of this request: venues, organizers, terms and images, by what was asked.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * What went wrong while the current item was written, one line each, for the job's errors.
	 *
	 * @var string[]
	 */
	private static $item_errors = array();

	/**
	 * Hooks the moment an editor saves an event, in the classic editor and the block editor.
	 */
	public static function init() {
		add_action( 'save_post_' . InCalendar_Post_Types::EVENT, array( __CLASS__, 'on_save' ), 10, 1 );
		add_action( 'rest_after_insert_' . InCalendar_Post_Types::EVENT, array( __CLASS__, 'mark_edited_rest' ), 10, 1 );
	}

	/**
	 * Forgets the lookups of this request. The tests call it between cases.
	 */
	public static function forget() {
		self::$cache       = array();
		self::$item_errors = array();
		self::$importing   = false;
	}

	/* -------------------------------------------------------------- sources */

	/**
	 * The options of an import and their defaults.
	 *
	 * @return array
	 */
	public static function option_defaults() {
		return array(
			'post_status'     => 'publish',
			'category'        => 0,
			'update_existing' => true,
			'missing'         => 'keep',
			'images'          => true,
		);
	}

	/**
	 * A source with every key, its options sanitized and its key filled in when it was left empty.
	 *
	 * @param array $source 'type' ('csv', 'ics_file' or a type an add-on lists through
	 *                      incalendar_import_sources; anything else is 'csv'), 'key', 'label',
	 *                      'import_id' (set by an add-on only) and 'options'.
	 * @return array
	 */
	public static function source( array $source ) {
		$type = isset( $source['type'] ) && is_string( $source['type'] ) && isset( InCalendar_Import_Admin::sources()[ $source['type'] ] ) ? $source['type'] : 'csv';
		$out  = array(
			'type'      => $type,
			'key'       => isset( $source['key'] ) && is_scalar( $source['key'] ) ? sanitize_text_field( (string) $source['key'] ) : '',
			'label'     => isset( $source['label'] ) && is_scalar( $source['label'] ) ? sanitize_text_field( (string) $source['label'] ) : '',
			'import_id' => isset( $source['import_id'] ) && is_scalar( $source['import_id'] ) ? sanitize_key( (string) $source['import_id'] ) : '',
			'options'   => self::options( isset( $source['options'] ) ? (array) $source['options'] : array() ),
		);
		if ( '' === $out['key'] ) {
			$out['key'] = self::source_key( $type, $out['label'] );
		}
		return $out;
	}

	/**
	 * Options of an import, sanitized, with the defaults for what is missing.
	 *
	 * @param array $options Raw options.
	 * @return array
	 */
	public static function options( array $options ) {
		$options  = array_merge( self::option_defaults(), array_intersect_key( $options, self::option_defaults() ) );
		$category = absint( $options['category'] );
		if ( $category && ! ( get_term( $category, InCalendar_Post_Types::CATEGORY ) instanceof WP_Term ) ) {
			$category = 0;
		}
		return array(
			'post_status'     => in_array( $options['post_status'], array( 'publish', 'draft', 'pending', 'private' ), true ) ? $options['post_status'] : 'publish',
			'category'        => $category,
			'update_existing' => self::truthy( $options['update_existing'] ),
			'missing'         => 'trash' === $options['missing'] ? 'trash' : 'keep',
			'images'          => self::truthy( $options['images'] ),
		);
	}

	/**
	 * What makes two runs the same source: sha1 of the type and the file name for a file,
	 * so the same export uploaded again updates instead of duplicating. A source an add-on
	 * reads names its own key (incalendar_import_source_key).
	 *
	 * @param string $type  'csv', 'ics_file' or an add-on's type.
	 * @param string $value The file's name, or what the add-on's source is read from.
	 * @return string
	 */
	public static function source_key( $type, $value ) {
		$key = sha1( $type . ':' . basename( str_replace( '\\', '/', trim( (string) $value ) ) ) );
		return (string) apply_filters( 'incalendar_import_source_key', $key, (string) $type, (string) $value );
	}

	/* ----------------------------------------------------------------- jobs */

	/**
	 * Puts the items of one run aside until they are imported: in options of CHUNK items
	 * each, not autoloaded, and the job beside them. Removes the jobs left over a day.
	 *
	 * @param array $items  The items the source built (InCalendar_Import_Item).
	 * @param array $source The source (see source()).
	 * @param array $errors The source's error lines (rows it could not read), kept with the job's.
	 * @return string The job's ID.
	 */
	public static function stage( array $items, array $source, array $errors = array() ) {
		self::cleanup();

		$id    = bin2hex( random_bytes( 8 ) );
		$items = array_values( $items );

		// A source, which someone else writes, cannot fill the site: the events past the limit are left out, and said.
		$limit  = max( 1, (int) apply_filters( 'incalendar_import_max_items', self::MAX_ITEMS, $source ) );
		$capped = count( $items ) > $limit;
		if ( $capped ) {
			$errors[] = sprintf(
				/* translators: 1: how many events the source has, 2: the most one import takes */
				__( 'The source has %1$s events; one import takes %2$s at most, so the rest were left out.', 'incalendar' ),
				number_format_i18n( count( $items ) ),
				number_format_i18n( $limit )
			);
			$items = array_slice( $items, 0, $limit );
		}
		$chunks = array_chunk( $items, self::CHUNK );
		foreach ( $chunks as $n => $chunk ) {
			$normalized = array();
			foreach ( $chunk as $item ) {
				$normalized[] = InCalendar_Import_Item::normalize( is_array( $item ) ? $item : array() );
			}
			update_option( self::JOB_PREFIX . $id . '_' . $n, $normalized, false );
		}

		$job = array(
			'id'       => $id,
			'source'   => self::source( $source ),
			'total'    => count( $items ),
			'chunks'   => count( $chunks ),
			'cursor'   => 0,
			'counts'   => self::zero_counts(),
			'errors'   => self::clip_errors( array_map( 'sanitize_text_field', array_filter( $errors, 'is_scalar' ) ) ),
			'started'  => time(),
			'finished' => 0,
			'capped'   => $capped,
		);
		update_option( self::JOB_PREFIX . $id, $job, false );

		$jobs        = self::jobs();
		$jobs[ $id ] = $job['started'];
		update_option( self::JOBS_OPTION, $jobs, false );

		InCalendar_Logger::info( 'Import: staged', array( 'job' => $id, 'type' => $job['source']['type'], 'label' => $job['source']['label'], 'total' => $job['total'] ) );

		return $id;
	}

	/**
	 * A job as it stands.
	 *
	 * @param string $job_id The job.
	 * @return array|null 'id', 'source', 'total', 'chunks', 'cursor', 'counts', 'errors',
	 *                    'started' and 'finished' (timestamps, 0 while it runs); null when there is none.
	 */
	public static function job( $job_id ) {
		if ( ! self::valid_id( $job_id ) ) {
			return null;
		}
		$job = get_option( self::JOB_PREFIX . $job_id, null );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * What an import would do, without writing anything: the counts of every item and the
	 * first rows.
	 *
	 * @param string $job_id The job.
	 * @param int    $limit  How many rows.
	 * @return array|WP_Error 'total', 'create', 'update', 'unchanged', 'kept', 'failed', 'errors'
	 *                        and 'rows': each 'uid', 'title', 'start', 'end', 'all_day', 'venue'
	 *                        (its name), 'recurrence' (described), 'action' ('create', 'update',
	 *                        'unchanged', 'kept' or 'failed') and 'notes'.
	 */
	public static function preview( $job_id, $limit = 25 ) {
		$job = self::job( $job_id );
		if ( ! $job ) {
			return self::missing_job();
		}
		$out = array(
			'total'     => (int) $job['total'],
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'kept'      => 0,
			'failed'    => 0,
			'errors'    => $job['errors'],
			'rows'      => array(),
		);
		for ( $n = 0; $n < (int) $job['chunks']; $n++ ) {
			foreach ( self::chunk( $job_id, $n ) as $item ) {
				$decision = self::decide( $item, $job['source'] );
				$action   = $decision['action'];
				++$out[ $action ];
				if ( count( $out['rows'] ) < max( 0, (int) $limit ) ) {
					$notes = $item['notes'];
					if ( $item['recurrence_lossy'] ) {
						$notes[] = __( 'The repeat rule was approximated: review it after the import.', 'incalendar' );
					}
					if ( 'failed' === $action ) {
						$notes[] = self::invalid_reason( $item );
					}
					$out['rows'][] = array(
						'uid'        => $item['uid'],
						'title'      => sanitize_text_field( $item['title'] ),
						'start'      => $item['start'],
						'end'        => $item['end'],
						'all_day'    => $item['all_day'],
						'venue'      => isset( $item['venue']['name'] ) ? sanitize_text_field( $item['venue']['name'] ) : '',
						'recurrence' => InCalendar_Recurrence::describe( InCalendar_Blocks::sanitize_recurrence( $item['recurrence'] ) ),
						'action'     => $action,
						'notes'      => $notes,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Imports the next items of a job, with a checkpoint after each, and stops early when
	 * the batch has taken TIME_BUDGET seconds, or before an image whose download could
	 * take it past REQUEST_LIMIT (at least one item is always imported). On
	 * the last batch: the rule for the events that left the source, the history entry,
	 * the job's items removed and incalendar_import_completed.
	 *
	 * @param string $job_id The job.
	 * @param int    $limit  Items at most.
	 * @return array|WP_Error 'done' (bool), 'processed' (items imported so far, of the whole
	 *                        job), 'batch' (items imported by this call), 'total', 'counts'
	 *                        (created, updated, unchanged, kept, failed, trashed) and 'errors'.
	 */
	public static function run_batch( $job_id, $limit = self::BATCH ) {
		$job = self::job( $job_id );
		if ( ! $job ) {
			return self::missing_job();
		}
		$began  = microtime( true );
		$budget = (float) apply_filters( 'incalendar_import_time_budget', self::TIME_BUDGET );
		$limit  = max( 1, (int) $limit );
		$batch  = 0;
		$chunks = array();

		while ( ! $job['finished'] && (int) $job['cursor'] < (int) $job['total'] && $batch < $limit ) {
			$index = (int) $job['cursor'];
			$n     = (int) floor( $index / self::CHUNK );
			if ( ! isset( $chunks[ $n ] ) ) {
				$chunks[ $n ] = self::chunk( $job_id, $n );
			}
			$item = isset( $chunks[ $n ][ $index % self::CHUNK ] ) ? $chunks[ $n ][ $index % self::CHUNK ] : InCalendar_Import_Item::normalize( array() );

			// Out of time, or an image to download that could take the request past its limit: the next batch goes on.
			$elapsed = microtime( true ) - $began;
			$image   = $job['source']['options']['images'] && '' !== $item['image'];
			if ( $batch > 0 && ( $elapsed >= $budget || ( $image && $elapsed + self::IMAGE_TIMEOUT > self::REQUEST_LIMIT ) ) ) {
				break;
			}

			$action = self::import_item( $item, $job['source'] );
			++$job['counts'][ $action ];
			$job['errors'] = self::clip_errors( array_merge( $job['errors'], self::$item_errors ) );
			$job['cursor'] = $index + 1;
			update_option( self::JOB_PREFIX . $job_id, $job, false ); // Checkpoint per item.
			++$batch;
		}

		$done = (int) $job['cursor'] >= (int) $job['total'];
		if ( $done && ! $job['finished'] ) {
			$job = self::finish( $job );
		}

		return array(
			'done'      => $done,
			'processed' => (int) $job['cursor'],
			'batch'     => $batch,
			'total'     => (int) $job['total'],
			'counts'    => $job['counts'],
			'errors'    => $job['errors'],
		);
	}

	/**
	 * Removes a job and its items.
	 *
	 * @param string $job_id The job.
	 * @return bool Whether there was one.
	 */
	public static function discard( $job_id ) {
		if ( ! self::valid_id( $job_id ) ) {
			return false;
		}
		$jobs  = self::jobs();
		$found = null !== self::job( $job_id ) || isset( $jobs[ $job_id ] );
		self::remove_job( $job_id );
		return $found;
	}

	/**
	 * Removes the jobs staged over a day ago, finished or not.
	 *
	 * @return int How many.
	 */
	public static function cleanup() {
		$removed = 0;
		foreach ( self::jobs() as $id => $started ) {
			if ( (int) $started < time() - self::JOB_TTL ) {
				self::remove_job( (string) $id );
				++$removed;
			}
		}
		if ( $removed ) {
			InCalendar_Logger::info( 'Import: removed stale jobs', array( 'count' => $removed ) );
		}
		return $removed;
	}

	/**
	 * The last runs, newest first.
	 *
	 * @return array Each 'when' (timestamp), 'label', 'type', 'key', 'import_id', 'scheduled'
	 *               (bool), 'total', 'counts' and 'errors' (lines).
	 */
	public static function history() {
		$history = get_option( self::HISTORY, array() );
		return is_array( $history ) ? array_values( $history ) : array();
	}

	/**
	 * Adds a run to the history, which keeps the last HISTORY_MAX. An add-on that runs
	 * imports on its own records a fetch that failed with it too. The entry keeps the type
	 * the run was staged with, even one no add-on lists any more.
	 *
	 * @param array $source The source (see source()).
	 * @param array $counts The counts (see zero_counts()); missing ones are 0.
	 * @param array $errors Error lines.
	 * @param int   $total  Items in the run.
	 * @return array The entry.
	 */
	public static function add_history( array $source, array $counts, array $errors, $total = 0 ) {
		$type   = isset( $source['type'] ) && is_string( $source['type'] ) ? sanitize_key( $source['type'] ) : '';
		$source = self::source( $source );
		if ( '' !== $type ) {
			$source['type'] = $type;
		}
		$entry  = array(
			'when'      => time(),
			'label'     => $source['label'],
			'type'      => $source['type'],
			'key'       => $source['key'],
			'import_id' => $source['import_id'],
			'scheduled' => '' !== $source['import_id'],
			'total'     => (int) $total,
			'counts'    => array_map( 'intval', array_merge( self::zero_counts(), array_intersect_key( $counts, self::zero_counts() ) ) ),
			'errors'    => self::clip_errors( array_map( 'strval', array_filter( $errors, 'is_scalar' ) ) ),
		);
		$history = self::history();
		array_unshift( $history, $entry );
		update_option( self::HISTORY, array_slice( $history, 0, self::HISTORY_MAX ), false );
		return $entry;
	}

	/* ---------------------------------------------------------------- items */

	/**
	 * Writes one item: creates the event, updates it, or leaves it, as decide() says.
	 *
	 * @param array $item   An item (InCalendar_Import_Item).
	 * @param array $source The source (see source()).
	 * @return string 'created', 'updated', 'unchanged', 'kept' or 'failed'.
	 */
	public static function import_item( array $item, array $source ) {
		self::$item_errors = array();
		$item              = InCalendar_Import_Item::normalize( $item );
		$source            = self::source( $source );
		$decision          = self::decide( $item, $source );

		switch ( $decision['action'] ) {
			case 'failed':
				self::$item_errors[] = self::invalid_reason( $item );
				InCalendar_Logger::warning( 'Import: an item could not become an event', array( 'uid' => $item['uid'], 'title' => $item['title'], 'start' => $item['start'] ) );
				return 'failed';
			case 'unchanged':
				// An event whose image could not be brought the last time gets it now, unless someone edited the event since.
				if ( $source['options']['images'] && '' !== $item['image'] && $decision['event_id'] && ! get_post_thumbnail_id( $decision['event_id'] ) && '' === (string) get_post_meta( $decision['event_id'], self::EDITED_META, true ) ) {
					self::$importing = true;
					try {
						self::image( $decision['event_id'], $item['image'], $item['title'] );
					} finally {
						self::$importing = false;
					}
				}
				return 'unchanged';
			case 'kept':
				return 'kept';
		}

		self::$importing = true;
		try {
			if ( 'create' === $decision['action'] ) {
				$event_id = self::create_event( $item, $source );
				if ( ! $event_id ) {
					return 'failed';
				}
			} else {
				$event_id = $decision['event_id'];
				$args     = array(
					'ID'           => $event_id,
					'post_title'   => sanitize_text_field( $item['title'] ),
					'post_content' => self::content( $item['description'] ),
					'post_excerpt' => sanitize_textarea_field( $item['excerpt'] ),
				);
				// The status the site gave the event stays, and so does its address.
				$updated = wp_update_post( wp_slash( $args ), true );
				if ( is_wp_error( $updated ) ) {
					self::$item_errors[] = sprintf(
						/* translators: 1: the event's title, 2: why it failed */
						__( '%1$s: could not be updated (%2$s).', 'incalendar' ),
						sanitize_text_field( $item['title'] ),
						$updated->get_error_message()
					);
					InCalendar_Logger::error( 'Import: failed to update an event', array( 'event_id' => $event_id, 'uid' => $item['uid'], 'error' => $updated->get_error_message() ) );
					return 'failed';
				}
			}

			self::write_event( $event_id, $item, $source );

			if ( 'create' === $decision['action'] ) {
				do_action( 'incalendar_event_imported', $event_id, $item, $source );
				return 'created';
			}
			return 'updated';
		} finally {
			self::$importing = false;
		}
	}

	/**
	 * What importing an item would do, without writing anything.
	 *
	 * @param array $item   A normalized item.
	 * @param array $source A source (see source()).
	 * @return array 'action' ('failed', 'create', 'kept', 'unchanged' or 'update') and 'event_id'.
	 */
	public static function decide( array $item, array $source ) {
		if ( ! InCalendar_Import_Item::valid( $item ) ) {
			return array( 'action' => 'failed', 'event_id' => 0 );
		}
		$event_id = self::find_event( $source['key'], $item['uid'] );
		if ( ! $event_id ) {
			return array( 'action' => 'create', 'event_id' => 0 );
		}
		if ( 'trash' === get_post_status( $event_id ) ) {
			$action = 'kept'; // Someone trashed it: it is not brought back.
		} elseif ( self::hash( $item ) === (string) get_post_meta( $event_id, self::HASH_META, true ) ) {
			$action = 'unchanged';
		} elseif ( '' !== (string) get_post_meta( $event_id, self::EDITED_META, true ) ) {
			$action = 'kept'; // Edited by hand: the editor's version wins, whatever the source says.
		} elseif ( ! $source['options']['update_existing'] ) {
			$action = 'unchanged';
		} else {
			$action = 'update';
		}
		return array( 'action' => $action, 'event_id' => $event_id );
	}

	/**
	 * The fingerprint of an item, to tell whether the source changed it since the last run.
	 *
	 * @param array $item A normalized item.
	 * @return string
	 */
	public static function hash( array $item ) {
		return md5( (string) wp_json_encode( $item ) );
	}

	/**
	 * The event imported before from a source with a uid, in any status (a trashed one
	 * too, so it is not created again). One indexed meta query.
	 *
	 * @param string $key The source's key.
	 * @param string $uid The item's uid.
	 * @return int Its ID, or 0.
	 */
	public static function find_event( $key, $uid ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an event already imported, by its source and UID: a join of posts and meta no WordPress function answers in one query; read as the import runs.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} incalendar_uid ON incalendar_uid.post_id = p.ID AND incalendar_uid.meta_key = %s
				 INNER JOIN {$wpdb->postmeta} incalendar_src ON incalendar_src.post_id = p.ID AND incalendar_src.meta_key = %s
				 WHERE incalendar_uid.meta_value = %s AND incalendar_src.meta_value = %s
				 AND p.post_type = %s AND p.post_status NOT IN ('auto-draft','inherit')
				 ORDER BY p.ID ASC LIMIT 1",
				self::UID_META,
				self::SOURCE_META,
				(string) $uid,
				(string) $key,
				InCalendar_Post_Types::EVENT
			)
		);
	}

	/**
	 * A save of the event's own edit screen, of Quick Edit or of Bulk Edit marks an imported
	 * event as edited by hand. A save made by code (a layout applied to every event, an
	 * update's repair) is no one's edit and leaves it to the source. Hooked on save_post_incalendar_event.
	 *
	 * @param int $post_id The event.
	 */
	public static function on_save( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- read only to tell whose save this is; WordPress verified the request.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $action, array( 'editpost', 'inline-save' ), true ) || isset( $_REQUEST['bulk_edit'] ) ) {
			self::mark_edited( $post_id );
		}
	}

	/**
	 * Marks an imported event as edited by hand, unless an import is writing it or it is
	 * an autosave or a revision.
	 *
	 * @param int $post_id The event.
	 */
	public static function mark_edited( $post_id ) {
		$post_id = (int) $post_id;
		if ( self::$importing || ! $post_id ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( '' === (string) get_post_meta( $post_id, self::UID_META, true ) ) {
			return;
		}
		update_post_meta( $post_id, self::EDITED_META, 1 );
	}

	/**
	 * The same after a save of the block editor, through REST. Hooked on rest_after_insert_incalendar_event.
	 *
	 * @param WP_Post $post The event.
	 */
	public static function mark_edited_rest( $post ) {
		if ( is_object( $post ) && isset( $post->ID ) ) {
			self::mark_edited( (int) $post->ID );
		}
	}

	/* -------------------------------------------------------------- writing */

	/**
	 * Creates the post of a new event, with the meta that finds it again.
	 *
	 * @param array $item   A valid item.
	 * @param array $source The source.
	 * @return int Its ID, or 0 when WordPress refused it.
	 */
	protected static function create_event( array $item, array $source ) {
		$args = array(
			'post_type'    => InCalendar_Post_Types::EVENT,
			'post_title'   => sanitize_text_field( $item['title'] ),
			'post_content' => self::content( $item['description'] ),
			'post_excerpt' => sanitize_textarea_field( $item['excerpt'] ),
			'post_status'  => '' !== $item['post_status'] ? $item['post_status'] : $source['options']['post_status'],
		);
		$slug = sanitize_title( $item['slug'] );
		if ( '' !== $slug ) {
			$args['post_name'] = $slug;
		}
		$event_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $event_id ) || ! $event_id ) {
			$message             = is_wp_error( $event_id ) ? $event_id->get_error_message() : '';
			self::$item_errors[] = sprintf(
				/* translators: 1: the event's title, 2: why it failed */
				__( '%1$s: could not be created (%2$s).', 'incalendar' ),
				sanitize_text_field( $item['title'] ),
				$message
			);
			InCalendar_Logger::error( 'Import: failed to create an event', array( 'uid' => $item['uid'], 'error' => $message ) );
			return 0;
		}
		// Written first: an import stopped halfway finds this event again instead of making another.
		update_post_meta( $event_id, self::SOURCE_META, $source['key'] );
		update_post_meta( $event_id, self::UID_META, $item['uid'] );
		return (int) $event_id;
	}

	/**
	 * Writes everything an event takes from its item, in the migrator's order: the dates,
	 * cost and address, the rule, the venue, the organizer, the terms, the image, the
	 * flags, the attendance, the notes, then the occurrences.
	 *
	 * @param int   $event_id The event.
	 * @param array $item     A valid item.
	 * @param array $source   The source.
	 */
	protected static function write_event( $event_id, array $item, array $source ) {
		$start = $item['start'];
		$end   = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item['end'] ) && $item['end'] >= $start ? $item['end'] : $start;
		if ( $item['all_day'] ) {
			$start = substr( $start, 0, 10 ) . ' 00:00:00';
			$end   = substr( $end, 0, 10 ) . ' 23:59:59';
		}
		update_post_meta( $event_id, '_incalendar_start', $start );
		update_post_meta( $event_id, '_incalendar_end', $end );
		update_post_meta( $event_id, '_incalendar_all_day', $item['all_day'] ? 1 : 0 );
		update_post_meta( $event_id, '_incalendar_cost', sanitize_text_field( $item['cost'] ) );
		update_post_meta( $event_id, '_incalendar_url', esc_url_raw( $item['url'] ) );

		$rule = InCalendar_Blocks::sanitize_recurrence( $item['recurrence'] );
		update_post_meta( $event_id, '_incalendar_recurrence', $rule );
		if ( $item['recurrence_lossy'] ) {
			update_post_meta( $event_id, '_incalendar_needs_recurrence_review', 1 );
			InCalendar_Logger::warning( 'Import: approximated a repeat rule', array( 'event_id' => $event_id, 'uid' => $item['uid'], 'rule' => $rule ) );
		} else {
			delete_post_meta( $event_id, '_incalendar_needs_recurrence_review' );
		}

		$venue_id = $item['venue'] ? self::venue( $item['venue'], $source ) : 0;
		if ( $venue_id ) {
			update_post_meta( $event_id, '_incalendar_venue_id', $venue_id );
		} else {
			delete_post_meta( $event_id, '_incalendar_venue_id' );
		}
		$organizer_id = $item['organizer'] ? self::organizer( $item['organizer'], $source ) : 0;
		if ( $organizer_id ) {
			update_post_meta( $event_id, '_incalendar_organizer_id', $organizer_id );
		} else {
			delete_post_meta( $event_id, '_incalendar_organizer_id' );
		}

		self::terms( $event_id, $item, $source );

		if ( $source['options']['images'] && '' !== $item['image'] ) {
			self::image( $event_id, $item['image'], $item['title'] );
		}

		// The status, its reason and featured, before the occurrences are built.
		InCalendar_Event_Flags::write_flags(
			$event_id,
			array(
				'status'   => $item['status'],
				'reason'   => $item['status_reason'],
				'featured' => $item['featured'],
			)
		);
		InCalendar_Registration_Meta::write(
			$event_id,
			array(
				'attendance' => $item['attendance'],
				'join_url'   => $item['join_url'],
			)
		);

		$notes = array_values( array_filter( array_map( 'sanitize_text_field', $item['notes'] ) ) );
		if ( $notes ) {
			update_post_meta( $event_id, InCalendar_Migrator::NOTES_META, $notes );
		} else {
			delete_post_meta( $event_id, InCalendar_Migrator::NOTES_META );
		}

		update_post_meta( $event_id, self::HASH_META, self::hash( $item ) );
		update_post_meta( $event_id, self::AT_META, gmdate( 'Y-m-d H:i:s' ) );

		InCalendar_Recurrence::rebuild_occurrences( $event_id );
	}

	/**
	 * An event's content: HTML through wp_kses_post(), plain text in paragraphs first.
	 *
	 * @param string $description The item's description.
	 * @return string
	 */
	protected static function content( $description ) {
		$description = (string) $description;
		if ( ! preg_match( '#<(?:[a-z][a-z0-9]*|/[a-z][a-z0-9]*|!--)[^>]*>#i', $description ) ) {
			$description = wpautop( $description );
		}
		return wp_kses_post( $description );
	}

	/**
	 * The venue of an item: the one with its exact name (and its address, when the item
	 * gives one) among the published, draft and private venues, else a new one. An
	 * existing venue is never modified.
	 *
	 * @param array $venue  The item's venue.
	 * @param array $source The source.
	 * @return int The venue's ID, or 0.
	 */
	protected static function venue( array $venue, array $source ) {
		$venue   = array_merge( InCalendar_Import_Item::venue_defaults(), $venue );
		$name    = sanitize_text_field( $venue['name'] );
		$address = sanitize_text_field( $venue['address'] );
		if ( '' === $name ) {
			return 0;
		}
		$cache_key = 'venue:' . md5( $name . "\n" . strtolower( $address ) );
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}

		foreach ( self::places( InCalendar_Post_Types::VENUE, $name ) as $candidate ) {
			if ( '' === $address || 0 === strcasecmp( trim( (string) get_post_meta( $candidate, '_incalendar_venue_address', true ) ), $address ) ) {
				self::$cache[ $cache_key ] = $candidate;
				return $candidate;
			}
		}

		$venue_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => InCalendar_Post_Types::VENUE,
					'post_title'  => $name,
					'post_status' => 'publish',
				)
			),
			true
		);
		if ( is_wp_error( $venue_id ) || ! $venue_id ) {
			InCalendar_Logger::error( 'Import: failed to create a venue', array( 'name' => $name, 'error' => is_wp_error( $venue_id ) ? $venue_id->get_error_message() : '' ) );
			return 0;
		}
		$venue_id = (int) $venue_id;
		update_post_meta( $venue_id, self::SOURCE_META, $source['key'] );
		foreach ( array( 'address', 'city', 'state', 'zip', 'country', 'phone', 'website' ) as $field ) {
			$value = 'website' === $field ? esc_url_raw( $venue[ $field ] ) : sanitize_text_field( $venue[ $field ] );
			update_post_meta( $venue_id, '_incalendar_venue_' . $field, $value );
		}
		$coords = InCalendar_Migrator::source_coordinates( $venue['lat'], $venue['lng'] );
		if ( $coords ) {
			update_post_meta( $venue_id, '_incalendar_venue_lat', $coords['lat'] );
			update_post_meta( $venue_id, '_incalendar_venue_lng', $coords['lng'] );
		} else {
			InCalendar_Geo::queue( $venue_id );
		}
		self::$cache[ $cache_key ] = $venue_id;
		return $venue_id;
	}

	/**
	 * The organizer of an item: the one with its exact name, else a new one.
	 *
	 * @param array $organizer The item's organizer.
	 * @param array $source    The source.
	 * @return int The organizer's ID, or 0.
	 */
	protected static function organizer( array $organizer, array $source ) {
		$organizer = array_merge( InCalendar_Import_Item::organizer_defaults(), $organizer );
		$name      = sanitize_text_field( $organizer['name'] );
		if ( '' === $name ) {
			return 0;
		}
		$cache_key = 'organizer:' . md5( $name );
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}
		$found = self::places( InCalendar_Post_Types::ORGANIZER, $name );
		if ( $found ) {
			self::$cache[ $cache_key ] = $found[0];
			return $found[0];
		}

		$organizer_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => InCalendar_Post_Types::ORGANIZER,
					'post_title'  => $name,
					'post_status' => 'publish',
				)
			),
			true
		);
		if ( is_wp_error( $organizer_id ) || ! $organizer_id ) {
			InCalendar_Logger::error( 'Import: failed to create an organizer', array( 'name' => $name, 'error' => is_wp_error( $organizer_id ) ? $organizer_id->get_error_message() : '' ) );
			return 0;
		}
		$organizer_id = (int) $organizer_id;
		update_post_meta( $organizer_id, self::SOURCE_META, $source['key'] );
		update_post_meta( $organizer_id, '_incalendar_organizer_phone', sanitize_text_field( $organizer['phone'] ) );
		update_post_meta( $organizer_id, '_incalendar_organizer_email', sanitize_email( $organizer['email'] ) );
		update_post_meta( $organizer_id, '_incalendar_organizer_website', esc_url_raw( $organizer['website'] ) );
		self::$cache[ $cache_key ] = $organizer_id;
		return $organizer_id;
	}

	/**
	 * Venues or organizers with exactly this title, published, draft or private, oldest first.
	 *
	 * @param string $post_type The post type.
	 * @param string $title     The title.
	 * @return int[]
	 */
	protected static function places( $post_type, $title ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a venue or an organizer by its title, which no WordPress function looks up; the import may have made it a moment ago.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_title = %s AND post_status IN ('publish','draft','private')
				 ORDER BY ID ASC LIMIT 20",
				$post_type,
				$title
			)
		);
		$out = array();
		foreach ( (array) $ids as $id ) {
			// The database compares without case; the title must be the same.
			if ( (string) get_post_field( 'post_title', (int) $id, 'raw' ) === $title ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Gives an event its categories (by name, created when missing, and the import's own)
	 * and its tags.
	 *
	 * @param int   $event_id The event.
	 * @param array $item     The item.
	 * @param array $source   The source.
	 */
	protected static function terms( $event_id, array $item, array $source ) {
		$ids = array();
		foreach ( $item['categories'] as $name ) {
			$id = self::category( $name );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		if ( $source['options']['category'] ) {
			$ids[] = (int) $source['options']['category'];
		}
		wp_set_object_terms( $event_id, array_values( array_unique( $ids ) ), InCalendar_Post_Types::CATEGORY );

		$tags = array_values( array_filter( array_map( 'sanitize_text_field', $item['tags'] ) ) );
		wp_set_object_terms( $event_id, $tags, InCalendar_Post_Types::TAG );
	}

	/**
	 * The event category with a name, at the top level when there are several, created when missing.
	 *
	 * @param string $name The name.
	 * @return int Its ID, or 0.
	 */
	protected static function category( $name ) {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return 0;
		}
		$cache_key = 'category:' . md5( $name );
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}
		$found    = 0;
		$existing = get_terms(
			array(
				'taxonomy'   => InCalendar_Post_Types::CATEGORY,
				'name'       => $name,
				'hide_empty' => false,
			)
		);
		foreach ( is_wp_error( $existing ) ? array() : (array) $existing as $term ) {
			if ( $term->name === $name && ( ! $found || 0 === (int) $term->parent ) ) {
				$found = (int) $term->term_id;
			}
		}
		if ( ! $found ) {
			$created = wp_insert_term( $name, InCalendar_Post_Types::CATEGORY );
			if ( is_wp_error( $created ) ) {
				$found = 'term_exists' === $created->get_error_code() ? (int) $created->get_error_data() : 0;
			} else {
				$found = (int) $created['term_id'];
			}
		}
		if ( $found ) {
			self::$cache[ $cache_key ] = $found;
		}
		return $found;
	}

	/**
	 * Gives an event the image at an address: the attachment brought from it before, else
	 * a download. A failure is a line in the job's errors, never a failed event.
	 *
	 * @param int    $event_id The event.
	 * @param string $url      The address.
	 * @param string $title    The event's title, for the image's description and the error.
	 */
	protected static function image( $event_id, $url, $title ) {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return;
		}
		$attachment_id = self::find_image( $url );
		if ( ! $attachment_id ) {
			if ( ! wp_http_validate_url( $url ) ) {
				self::image_error( $title, $url, __( 'the address is not allowed', 'incalendar' ) );
				return;
			}
			if ( ! function_exists( 'media_sideload_image' ) ) {
				// Not loaded outside wp-admin, as in a WP-Cron run.
				require_once ABSPATH . 'wp-admin/includes/media.php';
				require_once ABSPATH . 'wp-admin/includes/file.php';
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
			add_filter( 'http_request_args', array( __CLASS__, 'image_request_args' ) );
			add_filter( 'image_sideload_extensions', array( __CLASS__, 'image_extensions' ) );
			$attachment_id = media_sideload_image( $url, $event_id, sanitize_text_field( $title ), 'id' );
			remove_filter( 'image_sideload_extensions', array( __CLASS__, 'image_extensions' ) );
			remove_filter( 'http_request_args', array( __CLASS__, 'image_request_args' ) );
			if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
				self::image_error( $title, $url, is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : '' );
				return;
			}
			$attachment_id = (int) $attachment_id;
			update_post_meta( $attachment_id, self::IMAGE_URL_META, $url );
			self::$cache[ 'image:' . md5( $url ) ] = $attachment_id;
		}
		if ( (int) get_post_thumbnail_id( $event_id ) !== $attachment_id ) {
			set_post_thumbnail( $event_id, $attachment_id );
		}
	}

	/**
	 * The download of an image waits IMAGE_TIMEOUT seconds at most. Hooked on
	 * http_request_args while one is downloaded.
	 *
	 * @param array $args The request's arguments.
	 * @return array
	 */
	public static function image_request_args( $args ) {
		$args                        = (array) $args;
		$args['timeout']             = self::IMAGE_TIMEOUT;
		$args['limit_response_size'] = self::IMAGE_BYTES;
		$args['reject_unsafe_urls']  = true;
		return $args;
	}

	/**
	 * The image formats an import brings: WordPress's own list for an image brought from
	 * an address (JPEG, PNG, GIF, WebP), and the newer ones this site accepts as uploads,
	 * which that list leaves out. Hooked on image_sideload_extensions while one is downloaded.
	 *
	 * @param string[] $extensions The extensions allowed.
	 * @return string[]
	 */
	public static function image_extensions( $extensions ) {
		$extensions = (array) $extensions;
		$accepted   = get_allowed_mime_types();
		foreach ( array( 'avif', 'heic' ) as $extension ) {
			if ( in_array( 'image/' . $extension, $accepted, true ) && ! in_array( $extension, $extensions, true ) ) {
				$extensions[] = $extension;
			}
		}
		return $extensions;
	}

	/**
	 * The attachment an import brought from an address before.
	 *
	 * @param string $url The address.
	 * @return int Its ID, or 0.
	 */
	protected static function find_image( $url ) {
		$cache_key = 'image:' . md5( $url );
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an image by the address it came from, a join of meta and posts; the answer is kept in self::$cache for the run.
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} m
				 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = 'attachment'
				 ORDER BY p.ID ASC LIMIT 1",
				self::IMAGE_URL_META,
				$url
			)
		);
		if ( $id ) {
			self::$cache[ $cache_key ] = $id;
		}
		return $id;
	}

	/**
	 * Records an image that could not be brought.
	 *
	 * @param string $title  The event's title.
	 * @param string $url    The image's address.
	 * @param string $reason Why.
	 */
	protected static function image_error( $title, $url, $reason ) {
		self::$item_errors[] = sprintf(
			/* translators: 1: the event's title, 2: the image's address, 3: why it failed */
			__( '%1$s: the image %2$s could not be brought (%3$s). The event was imported without it.', 'incalendar' ),
			sanitize_text_field( $title ),
			$url,
			$reason
		);
		// The host alone: an address can carry a key in its path or its query.
		InCalendar_Logger::warning( 'Import: an image could not be brought', array( 'host' => (string) wp_parse_url( $url, PHP_URL_HOST ), 'error' => $reason ) );
	}

	/* ---------------------------------------------------------- end of a run */

	/**
	 * Closes a job: the events that left the source go to the trash when the import says
	 * so, the run goes to the history, the items are removed.
	 *
	 * @param array $job The job, all its items imported.
	 * @return array The job, finished.
	 */
	protected static function finish( array $job ) {
		$uids = array();
		for ( $n = 0; $n < (int) $job['chunks']; $n++ ) {
			foreach ( self::chunk( $job['id'], $n ) as $item ) {
				if ( InCalendar_Import_Item::valid( $item ) ) {
					$uids[ $item['uid'] ] = true;
				}
			}
			delete_option( self::JOB_PREFIX . $job['id'] . '_' . $n );
		}

		// An empty or broken feed trashes nothing; nor does a run that left events out, which are not gone from the source.
		if ( 'trash' === $job['source']['options']['missing'] && $uids && empty( $job['capped'] ) ) {
			$job['counts']['trashed'] += self::trash_missing( $job['source']['key'], $uids );
		}

		$job['finished'] = time();
		update_option( self::JOB_PREFIX . $job['id'], $job, false );

		self::add_history( $job['source'], $job['counts'], $job['errors'], (int) $job['total'] );
		InCalendar_Logger::info(
			'Import: completed',
			array(
				'job'    => $job['id'],
				'type'   => $job['source']['type'],
				'label'  => $job['source']['label'],
				'counts' => $job['counts'],
				'errors' => count( $job['errors'] ),
			)
		);
		do_action( 'incalendar_import_completed', $job );

		return $job;
	}

	/**
	 * Trashes the events of a source that this run did not bring, that are still to come
	 * (a series: until its last date) and that nobody edited.
	 *
	 * @param string $key  The source's key.
	 * @param array  $uids The uids of the run, as keys.
	 * @return int How many went to the trash.
	 */
	protected static function trash_missing( $key, array $uids ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the events a source no longer lists, a join of posts and meta read once a run.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, incalendar_uid.meta_value AS uid FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} incalendar_src ON incalendar_src.post_id = p.ID AND incalendar_src.meta_key = %s
				 INNER JOIN {$wpdb->postmeta} incalendar_uid ON incalendar_uid.post_id = p.ID AND incalendar_uid.meta_key = %s
				 WHERE incalendar_src.meta_value = %s AND p.post_type = %s
				 AND p.post_status NOT IN ('trash','auto-draft','inherit')",
				self::SOURCE_META,
				self::UID_META,
				(string) $key,
				InCalendar_Post_Types::EVENT
			),
			ARRAY_A
		);
		$now     = current_time( 'mysql' );
		$today   = substr( $now, 0, 10 );
		$trashed = 0;
		foreach ( (array) $rows as $row ) {
			$row      = (array) $row;
			$event_id = (int) $row['id'];
			if ( isset( $uids[ (string) $row['uid'] ] ) || '' !== (string) get_post_meta( $event_id, self::EDITED_META, true ) ) {
				continue;
			}
			$rule = wp_parse_args( (array) get_post_meta( $event_id, '_incalendar_recurrence', true ), InCalendar_Recurrence::rule_defaults() );
			if ( 'none' !== $rule['freq'] ) {
				$future = '' === (string) $rule['until'] || (string) $rule['until'] >= $today || (string) get_post_meta( $event_id, '_incalendar_start', true ) > $now;
			} else {
				$future = (string) get_post_meta( $event_id, '_incalendar_start', true ) > $now;
			}
			if ( ! $future ) {
				continue;
			}
			self::$importing = true;
			try {
				$done = wp_trash_post( $event_id );
			} finally {
				self::$importing = false;
			}
			if ( $done ) {
				++$trashed;
			}
		}
		if ( $trashed ) {
			InCalendar_Logger::info( 'Import: trashed the events that left the source', array( 'source' => $key, 'count' => $trashed ) );
		}
		return $trashed;
	}

	/* -------------------------------------------------------------- helpers */

	/**
	 * Counts of a run, all zero.
	 *
	 * @return int[]
	 */
	public static function zero_counts() {
		return array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
			'kept'      => 0,
			'failed'    => 0,
			'trashed'   => 0,
		);
	}

	/**
	 * The items of one chunk of a job.
	 *
	 * @param string $job_id The job.
	 * @param int    $n      The chunk.
	 * @return array[]
	 */
	protected static function chunk( $job_id, $n ) {
		$items = get_option( self::JOB_PREFIX . $job_id . '_' . (int) $n, array() );
		$out   = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$out[] = InCalendar_Import_Item::normalize( is_array( $item ) ? $item : array() );
		}
		return $out;
	}

	/**
	 * The jobs staged and not removed yet.
	 *
	 * @return int[] When each was staged, by ID.
	 */
	protected static function jobs() {
		$jobs = get_option( self::JOBS_OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * Removes a job, its items and its entry in the list of jobs.
	 *
	 * @param string $job_id The job.
	 */
	protected static function remove_job( $job_id ) {
		$job    = get_option( self::JOB_PREFIX . $job_id, null );
		$chunks = is_array( $job ) && isset( $job['chunks'] ) ? (int) $job['chunks'] : 0;
		// Without the job, its chunks are found one after the other.
		for ( $n = 0; $n < $chunks || ( ! $chunks && false !== get_option( self::JOB_PREFIX . $job_id . '_' . $n, false ) ); $n++ ) {
			delete_option( self::JOB_PREFIX . $job_id . '_' . $n );
		}
		delete_option( self::JOB_PREFIX . $job_id );
		$jobs = self::jobs();
		if ( isset( $jobs[ $job_id ] ) ) {
			unset( $jobs[ $job_id ] );
			update_option( self::JOBS_OPTION, $jobs, false );
		}
	}

	/**
	 * Whether a job ID has the shape stage() gives.
	 *
	 * @param mixed $job_id The ID.
	 * @return bool
	 */
	protected static function valid_id( $job_id ) {
		return is_string( $job_id ) && (bool) preg_match( '/^[a-f0-9]{16}$/', $job_id );
	}

	/**
	 * The error of a job that does not exist (any more).
	 *
	 * @return WP_Error
	 */
	protected static function missing_job() {
		return new WP_Error( 'incalendar_import_no_job', __( 'This import is no longer available. Preview it again.', 'incalendar' ) );
	}

	/**
	 * Why an item cannot become an event, as a line that names it.
	 *
	 * @param array $item A normalized item.
	 * @return string
	 */
	protected static function invalid_reason( array $item ) {
		$name = '' !== $item['title'] ? sanitize_text_field( $item['title'] ) : ( '' !== $item['uid'] ? sanitize_text_field( $item['uid'] ) : __( 'An event', 'incalendar' ) );
		if ( '' === $item['title'] ) {
			$why = __( 'no title', 'incalendar' );
		} elseif ( '' === $item['uid'] ) {
			$why = __( 'no identifier', 'incalendar' );
		} else {
			$why = __( 'no valid start date', 'incalendar' );
		}
		/* translators: 1: the event's title or identifier, 2: what it lacks */
		return sprintf( __( '%1$s: %2$s, not imported.', 'incalendar' ), $name, $why );
	}

	/**
	 * The first ERRORS_MAX lines of a list.
	 *
	 * @param array $errors Lines.
	 * @return string[]
	 */
	protected static function clip_errors( array $errors ) {
		return array_slice( array_values( $errors ), 0, self::ERRORS_MAX );
	}

	/**
	 * Whether an option's value says yes: true, 1, '1', 'yes', 'on' or 'true'.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	protected static function truthy( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) ( is_scalar( $value ) ? $value : '' ) ) ), array( '1', 'yes', 'on', 'true' ), true );
	}
}
