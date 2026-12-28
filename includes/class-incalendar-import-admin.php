<?php
/**
 * Events → Import: brings events in from a CSV file or an iCal file, once.
 *
 * The page has two panels of its own. New import: the source, its file and the options;
 * Preview stages the items and shows what would happen, Import runs the batches with a
 * progress bar, Cancel discards. History: the last runs. The migration from The Events
 * Calendar has its panel between them.
 *
 * An add-on brings sources of its own through the points of docs/extension-points.md:
 * incalendar_import_sources lists them, incalendar_import_source_fields and
 * incalendar_import_panels print what they need, incalendar_import_preview reads them (what it
 * gives is staged and cleaned as a file's items are), the batch hooks follow a run, and
 * incalendar_import_assets loads their script.
 *
 * An uploaded file is read from its temporary path and never kept. To map the columns of
 * a CSV file again, the browser sends the same file once more with the new map: the
 * server holds nothing of it between two requests but the staged items.
 *
 * Every AJAX handler checks the incalendar_import nonce and manage_options, and answers
 * wp_send_json_success() or wp_send_json_error() with a sentence in 'message'.
 *
 * @package InCalendar
 */

defined( 'ABSPATH' ) || exit;

class InCalendar_Import_Admin {

	const PAGE = 'incalendar-import';

	/** The largest file an import reads, in bytes: 10 MB. */
	const MAX_BYTES = 10485760;

	/** How many rows the preview shows. */
	const PREVIEW_ROWS = 25;

	/** How many of the source's error lines a preview sends to the page. */
	const ERRORS_SHOWN = 100;

	/**
	 * Hook suffix of the Import page, as add_submenu_page() returned it.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Adds the menu, the assets and the AJAX handlers.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_incalendar_import_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_incalendar_import_remap', array( __CLASS__, 'ajax_remap' ) );
		add_action( 'wp_ajax_incalendar_import_batch', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'wp_ajax_incalendar_import_discard', array( __CLASS__, 'ajax_discard' ) );
	}

	/**
	 * The address of Events → Import.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'edit.php?post_type=' . InCalendar_Post_Types::EVENT . '&page=' . self::PAGE );
	}

	/**
	 * Adds Events → Import.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . InCalendar_Post_Types::EVENT,
			__( 'Import events', 'incalendar' ),
			__( 'Import', 'incalendar' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Loads the admin design system and the import script on the Import page only, with
	 * the script's address, nonce, limits and words; then an add-on's (incalendar_import_assets).
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function assets( $hook_suffix ) {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		InCalendar_Settings::enqueue_design();
		if ( InCalendar_Migrator::source_detected() ) {
			InCalendar_Migrator::enqueue();
		}
		wp_enqueue_script( 'incalendar-import', INCALENDAR_URL . 'assets/import.js', array( 'wp-hooks' ), INCALENDAR_VERSION, true );
		wp_add_inline_script(
			'incalendar-import',
			'window.incalendarImport = ' . wp_json_encode(
				array(
					'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'incalendar_import' ),
					'maxBytes' => self::max_bytes(),
					'i18n'     => array(
						'reading'      => __( 'Reading the source…', 'incalendar' ),
						'noFile'       => __( 'Choose a file to import.', 'incalendar' ),
						/* translators: %s: the largest file accepted, as "10 MB". */
						'tooLarge'     => sprintf( __( 'The file is larger than %s. Split it into smaller files and import each.', 'incalendar' ), size_format( self::max_bytes() ) ),
						'previewed'    => __( 'The preview is ready. Nothing has been imported yet.', 'incalendar' ),
						'remapping'    => __( 'Previewing again with the new columns…', 'incalendar' ),
						'starting'     => __( 'Importing…', 'incalendar' ),
						'failed'       => __( 'The connection was lost. What was imported stays; press Continue the import to go on from there.', 'incalendar' ),
						'continue'     => __( 'Continue the import', 'incalendar' ),
						'import'       => __( 'Import', 'incalendar' ),
						'changed'      => __( 'The choices changed: preview again before importing.', 'incalendar' ),
						'requestError' => __( 'Something went wrong. Try again.', 'incalendar' ),
						'canceled'     => __( 'The preview was discarded. Nothing was imported.', 'incalendar' ),
						/* translators: %s: the number of a column of the file that has no header. */
						'column'       => __( 'Column %s', 'incalendar' ),
						/* translators: %s: the value of a column in the file's first row. */
						'sample'       => __( 'First row: %s', 'incalendar' ),
						'sampleEmpty'  => __( 'First row: empty', 'incalendar' ),
					),
				)
			) . ';',
			'before'
		);

		// An add-on's script, which builds on this one: the sources it reads, the panels it prints.
		do_action( 'incalendar_import_assets' );
	}

	/* ----------------------------------------------------------------- Page */

	/**
	 * Prints the page: the header, the New import panel, the migration's, an add-on's
	 * (incalendar_import_panels) and History.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// A preview left behind goes once its day is over, whatever else runs on the site.
		InCalendar_Importer::cleanup();

		$history = InCalendar_Importer::history();
		if ( $history ) {
			/* translators: %s: date and time of the last import. */
			$status = array( 'icon' => 'connected', 'text' => sprintf( __( 'Last import %s', 'incalendar' ), self::time_text( (int) $history[0]['when'] ) ) );
		} else {
			$status = array( 'icon' => 'clock', 'text' => __( 'No imports yet', 'incalendar' ) );
		}
		?>
		<div class="wrap incalendar-admin">
			<?php
			/* translators: %s: the plugin's author. */
			InCalendar_Settings::render_header( sprintf( __( 'Bring events in from another calendar or a spreadsheet · by %s', 'incalendar' ), InCalendar_Brand::AUTHOR ), $status );
			?>

			<div class="incalendar-admin__body">
				<?php
				self::render_new();
				// The Events Calendar's own data, where this site has it: the same page, not one apart.
				InCalendar_Migrator::render_panel();
				// An add-on's panels.
				do_action( 'incalendar_import_panels' );
				self::render_history( $history );
				?>
			</div>

			<?php // Pills the script copies into the rows it fills: always an icon and a word. ?>
			<template id="incalendar-import-pills">
				<?php
				foreach ( self::action_pills() as $action => $pill ) {
					echo '<div data-incalendar-pill="' . esc_attr( $action ) . '">';
					InCalendar_Settings::render_pill( $pill[0], $pill[1] );
					echo '</div>';
				}
				?>
			</template>
		</div>
		<?php
	}

	/**
	 * The New import panel: the form, then the preview the script fills.
	 */
	private static function render_new() {
		$sources    = self::sources();
		$categories = get_terms(
			array(
				'taxonomy'   => InCalendar_Post_Types::CATEGORY,
				'hide_empty' => false,
			)
		);
		$categories = is_array( $categories ) ? $categories : array();
		$defaults   = InCalendar_Importer::option_defaults();
		$limit      = size_format( self::max_bytes() );
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-import-new-title">
			<h3 class="incalendar-panel__title" id="incalendar-import-new-title"><?php esc_html_e( 'New import', 'incalendar' ); ?></h3>
			<p class="incalendar-panel__intro"><?php esc_html_e( 'Choose where the events come from and preview what would happen: nothing is written until you press Import. An event imported before from the same source is updated, never added twice, and an event someone edited here is never overwritten.', 'incalendar' ); ?></p>

			<form id="incalendar-import-form" method="post" novalidate>
				<fieldset class="incalendar-fieldset">
					<legend class="incalendar-field__label"><?php esc_html_e( 'Import from', 'incalendar' ); ?></legend>
					<div class="incalendar-engines">
						<?php
						foreach ( $sources as $value => $words ) :
							$words = self::source_words( $words );
							$hint  = '' !== $words[1] ? 'incalendar-import-source-' . $value . '-hint' : '';
							?>
							<label class="incalendar-engine" for="<?php echo esc_attr( 'incalendar-import-source-' . $value ); ?>">
								<?php // The two files are read from an upload: the script shows the file field for them. ?>
								<input type="radio" id="<?php echo esc_attr( 'incalendar-import-source-' . $value ); ?>" name="source" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'csv', $value ); ?><?php echo '' !== $hint ? ' aria-describedby="' . esc_attr( $hint ) . '"' : ''; ?> data-incalendar-import-source<?php echo self::is_file_type( $value ) ? ' data-incalendar-upload' : ''; ?>>
								<span class="incalendar-engine__text">
									<strong class="incalendar-engine__name"><?php echo esc_html( $words[0] ); ?></strong>
									<?php if ( '' !== $hint ) : ?>
										<span class="incalendar-field__hint" id="<?php echo esc_attr( $hint ); ?>"><?php echo esc_html( $words[1] ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<div class="incalendar-fields">
					<div class="incalendar-field" data-incalendar-import-file>
						<label class="incalendar-field__label" for="incalendar-import-file"><?php esc_html_e( 'File', 'incalendar' ); ?></label>
						<input type="file" class="incalendar-input" id="incalendar-import-file" name="file" accept=".csv,.txt,text/csv" aria-describedby="incalendar-import-file-hint" data-incalendar-accept-csv=".csv,.txt,text/csv" data-incalendar-accept-ics=".ics,text/calendar">
						<?php /* translators: %s: the largest file accepted, as "10 MB". */ ?>
						<p class="incalendar-field__hint" id="incalendar-import-file-hint" data-incalendar-hint-csv="<?php echo esc_attr( sprintf( __( 'A CSV file with a header row, up to %s. Its columns are matched to event fields, and the preview lets you change the match.', 'incalendar' ), $limit ) ); ?>" data-incalendar-hint-ics="<?php echo esc_attr( sprintf( __( 'A calendar exported as .ics, up to %s. The file is read and then forgotten: it is not kept on the site.', 'incalendar' ), $limit ) ); ?>"><?php echo esc_html( sprintf( __( 'A CSV file with a header row, up to %s. Its columns are matched to event fields, and the preview lets you change the match.', 'incalendar' ), $limit ) ); ?></p>
						<?php // The sample is the plugin's own file. A line of its own: the script rewrites the hint's text, and hides this line for a file that is not CSV. ?>
						<p class="incalendar-field__hint" data-incalendar-import-sample><?php esc_html_e( 'A sample file has a column for each field and three example events, imported as drafts: keep the columns you need and delete the rest.', 'incalendar' ); ?> <a href="<?php echo esc_url( INCALENDAR_URL . 'assets/sample-events.csv' ); ?>" download><?php esc_html_e( 'Download the sample CSV', 'incalendar' ); ?></a></p>
					</div>
				</div>

				<?php
				// The fields of an add-on's sources, between the file and the options.
				do_action( 'incalendar_import_source_fields' );
				?>

				<h4 class="incalendar-panel__group"><?php esc_html_e( 'Options', 'incalendar' ); ?></h4>
				<div class="incalendar-fields incalendar-fields--columns">
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="incalendar-import-status-choice"><?php esc_html_e( 'Status of new events', 'incalendar' ); ?></label>
						<select class="incalendar-input" id="incalendar-import-status-choice" name="options[post_status]" aria-describedby="incalendar-import-status-choice-hint">
							<option value="publish" <?php selected( $defaults['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published', 'incalendar' ); ?></option>
							<option value="draft" <?php selected( $defaults['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft', 'incalendar' ); ?></option>
						</select>
						<p class="incalendar-field__hint" id="incalendar-import-status-choice-hint"><?php esc_html_e( 'An event imported before keeps the status it has on this site.', 'incalendar' ); ?></p>
					</div>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="incalendar-import-category"><?php esc_html_e( 'Category for all of them', 'incalendar' ); ?></label>
						<select class="incalendar-input" id="incalendar-import-category" name="options[category]" aria-describedby="incalendar-import-category-hint">
							<option value="0"><?php esc_html_e( 'None', 'incalendar' ); ?></option>
							<?php foreach ( $categories as $term ) : ?>
								<option value="<?php echo esc_attr( (int) $term->term_id ); ?>"><?php echo esc_html( $term->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="incalendar-field__hint" id="incalendar-import-category-hint"><?php esc_html_e( 'Added to every imported event, besides the categories the source gives it.', 'incalendar' ); ?></p>
					</div>
					<div class="incalendar-field">
						<label class="incalendar-field__label" for="incalendar-import-missing"><?php esc_html_e( 'When an event leaves the source', 'incalendar' ); ?></label>
						<select class="incalendar-input" id="incalendar-import-missing" name="options[missing]" aria-describedby="incalendar-import-missing-hint">
							<option value="keep" <?php selected( $defaults['missing'], 'keep' ); ?>><?php esc_html_e( 'Keep it', 'incalendar' ); ?></option>
							<option value="trash" <?php selected( $defaults['missing'], 'trash' ); ?>><?php esc_html_e( 'Move it to the trash', 'incalendar' ); ?></option>
						</select>
						<p class="incalendar-field__hint" id="incalendar-import-missing-hint"><?php esc_html_e( 'Only events that have not started yet and that nobody edited here are moved to the trash. A source that comes back empty removes nothing.', 'incalendar' ); ?></p>
					</div>
				</div>
				<fieldset class="incalendar-fieldset">
					<legend class="incalendar-field__label"><?php esc_html_e( 'Also', 'incalendar' ); ?></legend>
					<label class="incalendar-check" for="incalendar-import-update">
						<input type="checkbox" id="incalendar-import-update" name="options[update_existing]" value="1" <?php checked( (bool) $defaults['update_existing'] ); ?> aria-describedby="incalendar-import-update-hint">
						<span><?php esc_html_e( 'Update the events imported before when the source changes them', 'incalendar' ); ?></span>
					</label>
					<p class="incalendar-field__hint" id="incalendar-import-update-hint"><?php esc_html_e( 'An event someone edited here by hand is kept as it is, whatever the source says.', 'incalendar' ); ?></p>
					<label class="incalendar-check" for="incalendar-import-images">
						<input type="checkbox" id="incalendar-import-images" name="options[images]" value="1" <?php checked( (bool) $defaults['images'] ); ?> aria-describedby="incalendar-import-images-hint">
						<span><?php esc_html_e( 'Bring the images', 'incalendar' ); ?></span>
					</label>
					<p class="incalendar-field__hint" id="incalendar-import-images-hint"><?php esc_html_e( 'Each image is downloaded once into the Media Library and becomes the event\'s featured image.', 'incalendar' ); ?></p>
				</fieldset>

				<div class="incalendar-fields">
					<div class="incalendar-fields__actions">
						<button type="submit" class="incalendar-button incalendar-button--primary" id="incalendar-import-preview-button" data-incalendar-busy="<?php esc_attr_e( 'Reading…', 'incalendar' ); ?>"><?php esc_html_e( 'Preview', 'incalendar' ); ?></button>
					</div>
					<p class="incalendar-fields__note" id="incalendar-import-form-status" role="status"></p>
				</div>
			</form>

			<div id="incalendar-import-preview" hidden>
				<h4 class="incalendar-panel__group" id="incalendar-import-preview-title" tabindex="-1"><?php esc_html_e( 'Preview', 'incalendar' ); ?></h4>
				<p class="incalendar-panel__intro" id="incalendar-import-preview-intro"></p>
				<div data-incalendar-import-tiles>
					<?php
					InCalendar_Settings::render_tiles(
						array(
							array( __( 'To create', 'incalendar' ), '0', null ),
							array( __( 'To update', 'incalendar' ), '0', null ),
							array( __( 'Unchanged', 'incalendar' ), '0', null ),
							array( __( 'Kept as edited here', 'incalendar' ), '0', null ),
							array( __( 'Cannot be imported', 'incalendar' ), '0', null ),
						)
					);
					?>
				</div>

				<div id="incalendar-import-map" hidden>
					<h4 class="incalendar-panel__group" id="incalendar-import-map-title"><?php esc_html_e( 'Columns', 'incalendar' ); ?></h4>
					<p class="incalendar-panel__intro"><?php esc_html_e( 'Each column of the file and the event field it fills, with its value in the first row. Changing one previews again.', 'incalendar' ); ?></p>
					<div class="incalendar-fields incalendar-fields--columns" id="incalendar-import-map-fields" role="group" aria-labelledby="incalendar-import-map-title"></div>
					<p class="incalendar-fields__note" id="incalendar-import-map-status" role="status"></p>
				</div>

				<details class="incalendar-disclosure" id="incalendar-import-errors" hidden>
					<summary id="incalendar-import-errors-summary"></summary>
					<ul class="incalendar-list" id="incalendar-import-errors-list"></ul>
				</details>

				<?php /* translators: %d: how many events the preview lists at most. */ ?>
				<p class="incalendar-panel__state" id="incalendar-import-rows-title"><?php echo esc_html( sprintf( __( 'The first %d events', 'incalendar' ), self::PREVIEW_ROWS ) ); ?></p>
				<?php // A focusable region, so a keyboard can scroll the table sideways when the screen is narrow. ?>
				<div class="incalendar-table-wrap" role="region" aria-labelledby="incalendar-import-rows-title" tabindex="0">
					<table class="incalendar-table" aria-labelledby="incalendar-import-rows-title">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Event', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'When', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Venue', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Repeats', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'What happens', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Notes', 'incalendar' ); ?></th>
							</tr>
						</thead>
						<tbody id="incalendar-import-rows"></tbody>
					</table>
				</div>

				<div class="incalendar-panel__actions">
					<?php // Only the import script makes these buttons do anything. ?>
					<button type="button" class="incalendar-button incalendar-button--primary" id="incalendar-import-start" data-incalendar-busy="<?php esc_attr_e( 'Importing…', 'incalendar' ); ?>"><?php esc_html_e( 'Import', 'incalendar' ); ?></button>
					<button type="button" class="incalendar-button incalendar-button--secondary" id="incalendar-import-cancel"><?php esc_html_e( 'Cancel', 'incalendar' ); ?></button>
				</div>

				<div class="incalendar-progress" id="incalendar-import-progress" hidden>
					<div class="incalendar-progress__track"><div class="incalendar-progress__bar"></div></div>
					<p class="incalendar-progress__status" id="incalendar-import-progress-status" role="status"></p>
				</div>
			</div>

			<div class="incalendar-import__outcome" id="incalendar-import-done" hidden>
				<?php
				InCalendar_Settings::alert(
					'success',
					'<p class="incalendar-alert__title" id="incalendar-import-done-text"></p><p id="incalendar-import-done-errors"></p><p><a href="' . esc_url( admin_url( 'edit.php?post_type=' . InCalendar_Post_Types::EVENT ) ) . '">' . esc_html__( 'Open the Events list', 'incalendar' ) . '</a></p>'
				);
				?>
			</div>
			<div class="incalendar-import__outcome" id="incalendar-import-error" hidden>
				<?php InCalendar_Settings::alert( 'error', '<p id="incalendar-import-error-text"></p><ul class="incalendar-list" id="incalendar-import-error-list"></ul>' ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * The History panel: the last runs, newest first, or an empty state.
	 *
	 * @param array $history What InCalendar_Importer::history() returns.
	 */
	private static function render_history( array $history ) {
		$types = self::type_labels();
		// How a run started is told once a run started on its own: only an add-on starts one so.
		$started = false;
		foreach ( $history as $entry ) {
			$started = $started || ( is_array( $entry ) && ! empty( $entry['scheduled'] ) );
		}
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-import-history-title">
			<h3 class="incalendar-panel__title" id="incalendar-import-history-title"><?php esc_html_e( 'History', 'incalendar' ); ?></h3>
			<?php if ( $history ) : ?>
				<p class="incalendar-panel__intro">
					<?php
					printf(
						/* translators: %s: how many runs the history keeps. */
						esc_html__( 'The last %s imports, newest first.', 'incalendar' ),
						esc_html( number_format_i18n( InCalendar_Importer::HISTORY_MAX ) )
					);
					?>
				</p>
				<div class="incalendar-table-wrap" role="region" aria-labelledby="incalendar-import-history-title" tabindex="0">
					<table class="incalendar-table" aria-labelledby="incalendar-import-history-title">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'When', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Source', 'incalendar' ); ?></th>
								<?php if ( $started ) : ?>
									<th scope="col"><?php esc_html_e( 'Started', 'incalendar' ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Result', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Problems', 'incalendar' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $history as $entry ) : ?>
								<?php
								$entry  = is_array( $entry ) ? $entry : array();
								$errors = isset( $entry['errors'] ) ? array_filter( (array) $entry['errors'], 'is_scalar' ) : array();
								$type   = isset( $entry['type'] ) && is_scalar( $entry['type'] ) ? (string) $entry['type'] : '';
								// A type no one claims any more, an add-on's that is off, shows as it is stored.
								$type = isset( $types[ $type ] ) ? $types[ $type ] : $type;
								?>
								<tr>
									<td class="incalendar-log__time"><?php echo esc_html( self::time_text( isset( $entry['when'] ) ? (int) $entry['when'] : 0 ) ); ?></td>
									<td class="incalendar-log__message">
										<?php echo esc_html( isset( $entry['label'] ) ? (string) $entry['label'] : '' ); ?>
										<?php if ( '' !== $type ) : ?>
											<br><span><?php echo esc_html( $type ); ?></span>
										<?php endif; ?>
									</td>
									<?php if ( $started ) : ?>
										<td><?php echo esc_html( ! empty( $entry['scheduled'] ) ? __( 'On schedule', 'incalendar' ) : __( 'By hand', 'incalendar' ) ); ?></td>
									<?php endif; ?>
									<td><?php echo esc_html( self::counts_text( isset( $entry['counts'] ) ? (array) $entry['counts'] : array() ) ); ?></td>
									<td>
										<?php if ( $errors ) : ?>
											<details class="incalendar-disclosure">
												<summary><?php echo esc_html( self::errors_text( count( $errors ) ) ); ?></summary>
												<ul class="incalendar-list">
													<?php foreach ( $errors as $line ) : ?>
														<li><?php echo esc_html( (string) $line ); ?></li>
													<?php endforeach; ?>
												</ul>
											</details>
										<?php else : ?>
											<?php esc_html_e( 'None', 'incalendar' ); ?>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<div class="incalendar-empty">
					<p class="incalendar-empty__title"><?php esc_html_e( 'Nothing imported yet', 'incalendar' ); ?></p>
					<p><?php esc_html_e( 'Each import is listed here with what it created, updated and left alone, and the lines it could not read.', 'incalendar' ); ?></p>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/* ----------------------------------------------------------------- AJAX */

	/**
	 * Reads a source and stages what it would import. Takes 'source' (csv, ics_file or a
	 * type an add-on lists), the file in $_FILES['file'] for a file, 'options', and
	 * 'previous' (a preview this one replaces, discarded); an add-on reads the fields of its
	 * own sources. Answers the preview (see preview_data()).
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'incalendar_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import events.', 'incalendar' ) ), 403 );
		}

		self::discard_previous();
		$type = self::posted_type();
		$data = self::build_preview( $type, null );
		if ( is_wp_error( $data ) ) {
			self::send_error( $data );
		}
		wp_send_json_success( $data );
	}

	/**
	 * Previews a CSV file again with another column map. The browser sends the same file
	 * again, with 'map' (column index => field key, '' for none) and 'previous', the
	 * preview it replaces. Answers as ajax_preview() does.
	 */
	public static function ajax_remap() {
		check_ajax_referer( 'incalendar_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import events.', 'incalendar' ) ), 403 );
		}

		self::discard_previous();
		$data = self::build_preview( 'csv', self::posted_map() );
		if ( is_wp_error( $data ) ) {
			self::send_error( $data );
		}
		wp_send_json_success( $data );
	}

	/**
	 * Imports the next batch of a staged import, 'job'. Answers 'done', 'processed',
	 * 'total', 'percent', 'progress' (a sentence), 'counts', and once done 'summary',
	 * 'errors' and 'errors_text'; an add-on adds what it follows of the run
	 * (incalendar_import_batch_data), after incalendar_import_batch_start before the batch.
	 */
	public static function ajax_batch() {
		check_ajax_referer( 'incalendar_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import events.', 'incalendar' ) ), 403 );
		}

		$job_id = self::posted_key( 'job' );
		$job    = InCalendar_Importer::job( $job_id );
		do_action( 'incalendar_import_batch_start', $job_id, $job );

		$result = InCalendar_Importer::run_batch( $job_id );
		if ( is_wp_error( $result ) ) {
			self::send_error( $result );
		}

		$total     = (int) $result['total'];
		$processed = (int) $result['processed'];
		$data      = array(
			'done'      => (bool) $result['done'],
			'processed' => $processed,
			'total'     => $total,
			'percent'   => $total > 0 ? (int) min( 100, floor( $processed / $total * 100 ) ) : 100,
			/* translators: 1: events imported so far, 2: events in the import. */
			'progress'  => sprintf( __( '%1$s of %2$s events imported', 'incalendar' ), number_format_i18n( $processed ), number_format_i18n( $total ) ),
			'counts'    => $result['counts'],
		);

		if ( $result['done'] ) {
			$errors              = array_values( array_map( 'strval', array_filter( (array) $result['errors'], 'is_scalar' ) ) );
			$data['summary']     = self::counts_text( (array) $result['counts'] );
			$data['errors']      = $errors;
			$data['errors_text'] = $errors ? self::errors_text( count( $errors ) ) : '';
		}

		$filtered = apply_filters( 'incalendar_import_batch_data', $data, $job_id, $job, $result );
		wp_send_json_success( is_array( $filtered ) ? $filtered : $data );
	}

	/**
	 * Discards a staged import, 'job': its items and its record. Answers 'discarded'.
	 */
	public static function ajax_discard() {
		check_ajax_referer( 'incalendar_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import events.', 'incalendar' ) ), 403 );
		}

		wp_send_json_success( array( 'discarded' => InCalendar_Importer::discard( self::posted_key( 'job' ) ) ) );
	}

	/* -------------------------------------------------------------- preview */

	/**
	 * Reads the source posted, stages its items and describes what an import would do.
	 *
	 * A source that is not a file is an add-on's: incalendar_import_preview reads it and
	 * answers 'parsed' (the parser's 'items' and 'errors'), 'label' and 'key', or a WP_Error.
	 * What it gives is no more trusted than a file: its items, label and key go through the
	 * same staging and cleaning.
	 *
	 * @param string     $type 'csv', 'ics_file' or a type an add-on lists.
	 * @param array|null $map  For a CSV file, the column map; null for the guessed one.
	 * @return array|WP_Error See preview_data().
	 */
	private static function build_preview( $type, $map ) {
		$csv = null;
		if ( self::is_file_type( $type ) ) {
			$file = self::read_upload();
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$label = $file['name'];
			$key   = InCalendar_Importer::source_key( $type, $file['name'] );
			if ( 'csv' === $type ) {
				$parsed = InCalendar_Csv_Parser::parse( $file['text'], $map ? $map : array() );
				$read   = InCalendar_Csv_Parser::read( $file['text'] );
				if ( ! $read['headers'] ) {
					return new WP_Error( 'incalendar_import_empty', __( 'The file is empty.', 'incalendar' ) );
				}
				$csv = array(
					'headers' => array_values( array_map( 'strval', $read['headers'] ) ),
					'sample'  => isset( $read['rows'][0] ) ? array_values( array_map( 'strval', $read['rows'][0] ) ) : array(),
					'map'     => array_values( array_map( 'strval', (array) $parsed['meta']['map'] ) ),
					'fields'  => self::field_choices(),
				);
			} else {
				$parsed = InCalendar_Ics_Parser::parse( $file['text'] );
			}
		} else {
			$answer = apply_filters( 'incalendar_import_preview', null, $type );
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			if ( ! is_array( $answer ) || ! isset( $answer['parsed'] ) || ! is_array( $answer['parsed'] ) ) {
				return new WP_Error( 'incalendar_import_source', __( 'This source cannot be read on this site.', 'incalendar' ) );
			}
			$parsed = $answer['parsed'];
			$label  = isset( $answer['label'] ) && is_scalar( $answer['label'] ) ? (string) $answer['label'] : '';
			$key    = isset( $answer['key'] ) && is_scalar( $answer['key'] ) ? (string) $answer['key'] : '';
		}

		$items  = isset( $parsed['items'] ) ? (array) $parsed['items'] : array();
		$errors = isset( $parsed['errors'] ) ? array_values( array_map( 'strval', array_filter( (array) $parsed['errors'], 'is_scalar' ) ) ) : array();

		// A CSV file whose columns are mapped wrong still shows its columns, so they can be put right.
		if ( ! $items && null === $csv ) {
			return new WP_Error(
				'incalendar_import_nothing',
				$errors ? $errors[0] : __( 'No events were found in this source.', 'incalendar' ),
				array( 'errors' => array_slice( $errors, 1, self::ERRORS_SHOWN ) )
			);
		}

		$source = InCalendar_Importer::source(
			array(
				'type'      => $type,
				'key'       => $key,
				'label'     => $label,
				'import_id' => '',
				'options'   => self::posted_options(),
			)
		);
		$job_id  = InCalendar_Importer::stage( $items, $source, $errors );
		$preview = InCalendar_Importer::preview( $job_id, self::PREVIEW_ROWS );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		return self::preview_data( $job_id, $source, $preview, $errors, $csv );
	}

	/**
	 * What the page shows of a preview.
	 *
	 * @param string     $job_id  The staged import.
	 * @param array      $source  Its source.
	 * @param array      $preview What InCalendar_Importer::preview() returned.
	 * @param string[]   $errors  The source's error lines.
	 * @param array|null $csv     For a CSV file: 'headers', 'sample', 'map' and 'fields'; null otherwise.
	 * @return array 'job', 'type', 'label', 'intro', 'total', 'tiles' (five formatted counts:
	 *               create, update, unchanged, kept, failed), 'rows' (each 'title', 'when',
	 *               'venue', 'recurrence', 'action', 'notes'), 'errors', 'errors_text' and 'csv'.
	 */
	private static function preview_data( $job_id, array $source, array $preview, array $errors, $csv ) {
		$rows = array();
		foreach ( (array) $preview['rows'] as $row ) {
			$rows[] = array(
				'title'      => (string) $row['title'],
				'when'       => self::when_text( (string) $row['start'], (string) $row['end'], ! empty( $row['all_day'] ) ),
				'venue'      => (string) $row['venue'],
				'recurrence' => (string) $row['recurrence'],
				'action'     => (string) $row['action'],
				'notes'      => array_values( array_map( 'strval', array_filter( (array) $row['notes'], 'is_scalar' ) ) ),
			);
		}
		$total = (int) $preview['total'];

		return array(
			'job'         => $job_id,
			'type'        => $source['type'],
			'label'       => $source['label'],
			'intro'       => sprintf(
				/* translators: 1: how many events the source has, 2: the file's name or the source's name. */
				_n( '%1$s event found in “%2$s”. Nothing has been imported yet.', '%1$s events found in “%2$s”. Nothing has been imported yet.', $total, 'incalendar' ),
				number_format_i18n( $total ),
				$source['label']
			),
			'total'       => $total,
			'tiles'       => array(
				number_format_i18n( (int) $preview['create'] ),
				number_format_i18n( (int) $preview['update'] ),
				number_format_i18n( (int) $preview['unchanged'] ),
				number_format_i18n( (int) $preview['kept'] ),
				number_format_i18n( (int) $preview['failed'] + count( $errors ) ),
			),
			'rows'        => $rows,
			'errors'      => array_slice( $errors, 0, self::ERRORS_SHOWN ),
			'errors_text' => $errors ? self::errors_text( count( $errors ) ) : '',
			'csv'         => $csv,
		);
	}

	/**
	 * The file posted in $_FILES['file'], read from its temporary path and never moved or
	 * kept.
	 *
	 * @return array|WP_Error 'name' (sanitize_file_name()) and 'text'; or why it cannot be read.
	 */
	private static function read_upload() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked by the handler; each part of the upload is checked or sanitized where it is read below.
		$file = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : null;
		if ( ! $file || ! isset( $file['error'] ) || is_array( $file['error'] ) ) {
			return new WP_Error( 'incalendar_import_no_file', __( 'Choose a file to import.', 'incalendar' ) );
		}

		$code = (int) $file['error'];
		if ( UPLOAD_ERR_OK !== $code ) {
			switch ( $code ) {
				case UPLOAD_ERR_NO_FILE:
					$message = __( 'Choose a file to import.', 'incalendar' );
					break;
				case UPLOAD_ERR_INI_SIZE:
				case UPLOAD_ERR_FORM_SIZE:
					/* translators: %s: the largest file accepted, as "10 MB". */
					$message = sprintf( __( 'The file is larger than %s. Split it into smaller files and import each.', 'incalendar' ), size_format( self::max_bytes() ) );
					break;
				case UPLOAD_ERR_PARTIAL:
					$message = __( 'The file did not arrive whole. Try again.', 'incalendar' );
					break;
				default:
					$message = __( 'The server could not receive the file. Try again, or ask your host to check the upload settings.', 'incalendar' );
			}
			return new WP_Error( 'incalendar_import_upload', $message );
		}

		$path = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( '' === $path || ! static::is_upload( $path ) ) {
			return new WP_Error( 'incalendar_import_upload', __( 'The server could not receive the file. Try again, or ask your host to check the upload settings.', 'incalendar' ) );
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		$real = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file is answered below.
		if ( max( $size, $real ) > self::MAX_BYTES ) {
			/* translators: %s: the largest file accepted, as "10 MB". */
			return new WP_Error( 'incalendar_import_too_large', sprintf( __( 'The file is larger than %s. Split it into smaller files and import each.', 'incalendar' ), size_format( self::MAX_BYTES ) ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file.
		$text = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'incalendar_import_empty', __( 'The file is empty.', 'incalendar' ) );
		}

		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		return array(
			'name' => '' !== $name ? $name : 'import',
			'text' => $text,
		);
	}

	/**
	 * Whether a path is a file PHP received with this request.
	 *
	 * @param string $path The temporary path.
	 * @return bool
	 */
	protected static function is_upload( $path ) {
		return is_uploaded_file( $path );
	}

	/* ------------------------------------------------------------- the input */

	/**
	 * Discards the preview the request replaces, when it names one.
	 */
	private static function discard_previous() {
		$previous = self::posted_key( 'previous' );
		if ( '' !== $previous ) {
			InCalendar_Importer::discard( $previous );
		}
	}

	/**
	 * The source type posted.
	 *
	 * @return string 'csv', 'ics_file' or a type an add-on lists (sources()); 'csv' for anything else.
	 */
	private static function posted_type() {
		$type = self::posted_key( 'source' );
		return isset( self::sources()[ $type ] ) ? $type : 'csv';
	}

	/**
	 * A key posted: a job, a source type.
	 *
	 * @param string $name The field.
	 * @return string '' for none.
	 */
	private static function posted_key( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by the handler.
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * The options posted, whitelisted through InCalendar_Importer::options(). A box left unchecked
	 * is not posted, so it reads as off. Public for an add-on that saves an import's options
	 * from the same form; it reads $_POST, so call it only behind a handler's nonce check.
	 *
	 * @return array
	 */
	public static function posted_options() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by the handler.
		$raw = isset( $_POST['options'] ) && is_array( $_POST['options'] ) ? map_deep( wp_unslash( $_POST['options'] ), 'sanitize_text_field' ) : array();
		$get = function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
		};
		$status = sanitize_key( $get( 'post_status' ) );

		return InCalendar_Importer::options(
			array(
				'post_status'     => 'draft' === $status ? 'draft' : 'publish',
				'category'        => absint( $get( 'category' ) ),
				'update_existing' => '1' === $get( 'update_existing' ),
				'missing'         => 'trash' === sanitize_key( $get( 'missing' ) ) ? 'trash' : 'keep',
				'images'          => '1' === $get( 'images' ),
			)
		);
	}

	/**
	 * The column map posted: column index => a field of InCalendar_Csv_Parser::fields(), or ''.
	 *
	 * @return array Empty when none was posted.
	 */
	private static function posted_map() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by the handler.
		$raw    = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? map_deep( wp_unslash( $_POST['map'] ), 'sanitize_text_field' ) : array();
		$fields = InCalendar_Csv_Parser::fields();
		$map    = array();
		foreach ( $raw as $index => $field ) {
			if ( ! is_numeric( $index ) || (int) $index < 0 || ! is_string( $field ) ) {
				continue;
			}
			$field                 = sanitize_key( $field );
			$map[ (int) $index ] = isset( $fields[ $field ] ) ? $field : '';
		}
		ksort( $map );
		return $map;
	}

	/**
	 * Answers an error with its sentence, and the lines it carries.
	 *
	 * @param WP_Error $error The error.
	 */
	private static function send_error( $error ) {
		$data = $error->get_error_data();
		wp_send_json_error(
			array(
				'message' => $error->get_error_message(),
				'code'    => (string) $error->get_error_code(),
				'errors'  => is_array( $data ) && isset( $data['errors'] ) ? array_values( (array) $data['errors'] ) : array(),
			)
		);
	}

	/* ------------------------------------------------------------- the words */

	/**
	 * The sources, each its name and what it takes: the two files, then those an add-on
	 * lists (incalendar_import_sources). InCalendar_Importer::source() keeps a type listed here.
	 *
	 * @return array Type => array( name, description ), or Type => name for a source with no description.
	 */
	public static function sources() {
		$own     = array(
			'csv'      => array( __( 'CSV file', 'incalendar' ), __( 'A spreadsheet saved as CSV, such as an export of The Events Calendar.', 'incalendar' ) ),
			'ics_file' => array( __( 'iCal file', 'incalendar' ), __( 'A calendar exported as .ics from Google Calendar, Outlook or Apple Calendar.', 'incalendar' ) ),
		);
		$sources = apply_filters( 'incalendar_import_sources', $own );
		$out     = array();
		foreach ( is_array( $sources ) ? $sources : $own as $type => $words ) {
			// A type is a key, as the form posts it back; a source with no name is no source.
			if ( is_string( $type ) && sanitize_key( $type ) === $type && '' !== self::source_words( $words )[0] ) {
				$out[ $type ] = $words;
			}
		}
		return $out ? $out : $own;
	}

	/**
	 * A source's words as sources() gives them: its name and its description, '' for none.
	 *
	 * @param mixed $words array( name, description ), or a name.
	 * @return string[] array( name, description ).
	 */
	private static function source_words( $words ) {
		$words = is_array( $words ) ? array_values( $words ) : array( $words );
		return array(
			isset( $words[0] ) && is_scalar( $words[0] ) ? (string) $words[0] : '',
			isset( $words[1] ) && is_scalar( $words[1] ) ? (string) $words[1] : '',
		);
	}

	/**
	 * Whether a source is one of the two files, read from an upload.
	 *
	 * @param string $type The source's type.
	 * @return bool
	 */
	private static function is_file_type( $type ) {
		return 'csv' === $type || 'ics_file' === $type;
	}

	/**
	 * Each source type's name.
	 *
	 * @return array Type => name.
	 */
	private static function type_labels() {
		$labels = array();
		foreach ( self::sources() as $type => $words ) {
			$labels[ $type ] = self::source_words( $words )[0];
		}
		return $labels;
	}

	/**
	 * The fields a column can fill, "Do not import" first, as pairs so their order holds.
	 *
	 * @return array[] Each array( key, label ).
	 */
	private static function field_choices() {
		$choices = array( array( '', __( 'Do not import', 'incalendar' ) ) );
		foreach ( InCalendar_Csv_Parser::fields() as $key => $label ) {
			$choices[] = array( (string) $key, (string) $label );
		}
		return $choices;
	}

	/**
	 * The pills of the preview's actions.
	 *
	 * @return array Name => array( pill status, word ).
	 */
	private static function action_pills() {
		return array(
			'create'    => array( 'connected', __( 'New', 'incalendar' ) ),
			'update'    => array( 'incomplete', __( 'Update', 'incalendar' ) ),
			'unchanged' => array( 'none', __( 'No change', 'incalendar' ) ),
			'kept'      => array( 'none', __( 'Kept as edited here', 'incalendar' ) ),
			'failed'    => array( 'attention', __( 'Cannot be imported', 'incalendar' ) ),
		);
	}

	/**
	 * The counts of a run in words, those above zero only.
	 *
	 * @param array $counts 'created', 'updated', 'unchanged', 'kept', 'failed', 'trashed'.
	 * @return string
	 */
	public static function counts_text( array $counts ) {
		$n     = function ( $key ) use ( $counts ) {
			return isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
		};
		$parts = array();
		if ( $n( 'created' ) ) {
			/* translators: %s: how many events were created. */
			$parts[] = sprintf( _n( '%s created', '%s created', $n( 'created' ), 'incalendar' ), number_format_i18n( $n( 'created' ) ) );
		}
		if ( $n( 'updated' ) ) {
			/* translators: %s: how many events were updated. */
			$parts[] = sprintf( _n( '%s updated', '%s updated', $n( 'updated' ), 'incalendar' ), number_format_i18n( $n( 'updated' ) ) );
		}
		if ( $n( 'unchanged' ) ) {
			/* translators: %s: how many events had not changed. */
			$parts[] = sprintf( _n( '%s unchanged', '%s unchanged', $n( 'unchanged' ), 'incalendar' ), number_format_i18n( $n( 'unchanged' ) ) );
		}
		if ( $n( 'kept' ) ) {
			/* translators: %s: how many events were kept because someone edited them here. */
			$parts[] = sprintf( _n( '%s kept as edited here', '%s kept as edited here', $n( 'kept' ), 'incalendar' ), number_format_i18n( $n( 'kept' ) ) );
		}
		if ( $n( 'failed' ) ) {
			/* translators: %s: how many events could not be imported. */
			$parts[] = sprintf( _n( '%s could not be imported', '%s could not be imported', $n( 'failed' ), 'incalendar' ), number_format_i18n( $n( 'failed' ) ) );
		}
		if ( $n( 'trashed' ) ) {
			/* translators: %s: how many events were moved to the trash. */
			$parts[] = sprintf( _n( '%s moved to the trash', '%s moved to the trash', $n( 'trashed' ), 'incalendar' ), number_format_i18n( $n( 'trashed' ) ) );
		}
		if ( ! $parts ) {
			return __( 'Nothing to import', 'incalendar' );
		}
		/* translators: Separates the counts of an import, as "3 created, 1 updated". */
		return implode( _x( ', ', 'list separator', 'incalendar' ), $parts );
	}

	/**
	 * How many lines went wrong, in words.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	public static function errors_text( $count ) {
		/* translators: %s: how many lines of the source or the import went wrong. */
		return sprintf( _n( '%s problem', '%s problems', (int) $count, 'incalendar' ), number_format_i18n( (int) $count ) );
	}

	/**
	 * When an event of the preview takes place, in the site's formats.
	 *
	 * @param string $start   'Y-m-d H:i:s', site time.
	 * @param string $end     'Y-m-d H:i:s', site time.
	 * @param bool   $all_day Whether it lasts whole days.
	 * @return string
	 */
	public static function when_text( $start, $end, $all_day ) {
		$from = '' !== $start ? strtotime( $start . ' UTC' ) : false;
		if ( false === $from ) {
			return '';
		}
		$to   = '' !== $end ? strtotime( $end . ' UTC' ) : false;
		$to   = false === $to || $to < $from ? $from : $to;
		$date = (string) get_option( 'date_format', 'F j, Y' );
		$time = (string) get_option( 'time_format', 'g:i a' );
		$same = gmdate( 'Y-m-d', $from ) === gmdate( 'Y-m-d', $to );

		if ( $all_day ) {
			/* translators: 1: first day, 2: last day. */
			return $same ? date_i18n( $date, $from ) : sprintf( __( '%1$s – %2$s', 'incalendar' ), date_i18n( $date, $from ), date_i18n( $date, $to ) );
		}
		if ( $same ) {
			/* translators: 1: day, 2: start time, 3: end time. */
			return sprintf( __( '%1$s, %2$s – %3$s', 'incalendar' ), date_i18n( $date, $from ), date_i18n( $time, $from ), date_i18n( $time, $to ) );
		}
		/* translators: 1: start, 2: end, each a date and a time. */
		return sprintf( __( '%1$s – %2$s', 'incalendar' ), date_i18n( $date . ' ' . $time, $from ), date_i18n( $date . ' ' . $time, $to ) );
	}

	/**
	 * A moment in the site's time and formats.
	 *
	 * @param int $timestamp Unix time.
	 * @return string '' for none.
	 */
	public static function time_text( $timestamp ) {
		if ( (int) $timestamp <= 0 ) {
			return '';
		}
		$site = ( new DateTime( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		return date_i18n( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), strtotime( $site . ' UTC' ) );
	}

	/**
	 * The largest file the page accepts: 10 MB, or less when the server takes less.
	 *
	 * @return int Bytes.
	 */
	private static function max_bytes() {
		$server = (int) wp_max_upload_size();
		return $server > 0 ? min( self::MAX_BYTES, $server ) : self::MAX_BYTES;
	}
}
