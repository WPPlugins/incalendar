<?php
/**
 * The support log, shown in the Support tab of Events → Settings.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lightweight support log.
 *
 * Entries are kept in a capped ring buffer inside a non-autoloaded option:
 * no file permissions to worry about, nothing written to a world-readable
 * path, and old entries age out automatically. The Support tab of
 * Events → Settings shows the log (InCalendar_Support::render() calls render()),
 * so the site owner can copy or download it to share when reporting a
 * problem, or clear it. The log once had a page of its own
 * (incalendar-log), whose address now opens that tab.
 */
class InCalendar_Logger {

	const OPTION      = 'incalendar_log';
	const MAX_ENTRIES = 300;

	/**
	 * The slug of the page the log once had: its address opens the Support tab.
	 */
	const LEGACY_PAGE = 'incalendar-log';

	public static function init() {
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_legacy_page' ) );
		add_action( 'admin_post_incalendar_download_log', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_incalendar_clear_log', array( __CLASS__, 'clear' ) );

		// Catch fatals that originate in inCalendar's own files.
		register_shutdown_function( array( __CLASS__, 'catch_fatal' ) );
	}

	/* -------------------------------------------------------------- Writing */

	public static function error( $message, $context = array() ) {
		self::log( 'error', $message, $context );
	}

	public static function warning( $message, $context = array() ) {
		self::log( 'warning', $message, $context );
	}

	public static function info( $message, $context = array() ) {
		self::log( 'info', $message, $context );
	}

	public static function log( $level, $message, $context = array() ) {
		if ( ! apply_filters( 'incalendar_log_enabled', true ) ) {
			return;
		}

		$entries   = self::entries();
		$entries[] = array(
			't'   => current_time( 'mysql' ),
			'lvl' => in_array( $level, array( 'error', 'warning', 'info' ), true ) ? $level : 'info',
			'msg' => (string) $message,
			'ctx' => $context ? wp_json_encode( $context ) : '',
		);

		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES );
		}

		update_option( self::OPTION, $entries, false ); // Never autoload the log.
	}

	public static function entries() {
		$entries = get_option( self::OPTION, array() );
		return is_array( $entries ) ? $entries : array();
	}

	public static function catch_fatal() {
		$error = error_get_last();
		if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR ), true ) ) {
			return;
		}
		// Only log fatals coming from this plugin — other plugins' crashes
		// aren't ours to record and would just add noise.
		if ( false === strpos( (string) $error['file'], INCALENDAR_DIR ) ) {
			return;
		}
		self::log(
			'error',
			'Fatal: ' . $error['message'],
			array(
				'file' => str_replace( ABSPATH, '', $error['file'] ),
				'line' => $error['line'],
			)
		);
	}

	/* ------------------------------------------------------------- Exporting */

	/**
	 * Plain-text export with an environment header — exactly what's useful
	 * when pasting a bug report.
	 */
	public static function export_text() {
		global $wp_version;

		$lines   = array();
		$lines[] = '=== inCalendar Support Log ===';
		$lines[] = 'Generated: ' . current_time( 'mysql' ) . ' (site time)';
		$lines[] = 'inCalendar: ' . INCALENDAR_VERSION . ' | DB schema: ' . get_option( 'incalendar_db_version', '?' );
		$lines[] = 'WordPress: ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' );
		$lines[] = 'PHP: ' . PHP_VERSION;
		$lines[] = 'Theme: ' . wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' );
		$lines[] = 'Active plugins: ' . implode( ', ', array_map( 'dirname', (array) get_option( 'active_plugins', array() ) ) );
		$state   = get_option( 'incalendar_migration_state', array() );
		$lines[] = 'Migration state: ' . ( $state ? wp_json_encode( $state ) : 'never run' );

		/**
		 * Filters the lines of the support log's header, above its rule and its entries: an add-on adds
		 * what it knows of the site, never a secret. An answer that is not a non-empty list of strings is the default.
		 *
		 * @param string[] $lines The header's lines, from the title to the migration state.
		 */
		$header = apply_filters( 'incalendar_support_log_header', $lines );
		if ( is_array( $header ) && $header && count( array_filter( $header, 'is_string' ) ) === count( $header ) ) {
			$lines = array_values( $header );
		}
		$lines[] = str_repeat( '-', 40 );

		$entries = self::entries();
		if ( ! $entries ) {
			$lines[] = '(log is empty)';
		}
		foreach ( $entries as $entry ) {
			$lines[] = sprintf(
				'[%s] %s: %s%s',
				$entry['t'],
				strtoupper( $entry['lvl'] ),
				$entry['msg'],
				$entry['ctx'] ? ' | ' . $entry['ctx'] : ''
			);
		}

		return implode( "\n", $lines );
	}

	/* ---------------------------------------------------------------- Admin */

	/**
	 * URL of the log: the Support tab of the settings page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return InCalendar_Settings::page_url() . '#support';
	}

	/**
	 * Sends the address of the page the log once had
	 * (edit.php?post_type=incalendar_event&page=incalendar-log), from a bookmark or an old link, to
	 * the Support tab. WordPress refuses that page, no longer registered, before
	 * admin_init; this runs on admin_page_access_denied, just before the refusal, and
	 * only for a user who could open the old page. Anyone else is refused as before.
	 */
	public static function redirect_legacy_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the address asked for.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::LEGACY_PAGE !== $page || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * The pill of a log level: an icon and a word, so the level is never color alone.
	 *
	 * @param string $level 'error', 'warning' or 'info'.
	 */
	private static function render_level( $level ) {
		$levels = array(
			'error'   => array( 'attention', __( 'Error', 'incalendar' ) ),
			'warning' => array( 'incomplete', __( 'Warning', 'incalendar' ) ),
			'info'    => array( 'none', __( 'Info', 'incalendar' ) ),
		);
		$level  = isset( $levels[ $level ] ) ? $level : 'info';

		InCalendar_Settings::render_pill( $levels[ $level ][0], $levels[ $level ][1] );
	}

	/**
	 * The log in the Support tab (InCalendar_Support::render()): the support log to copy or
	 * download, the entries, newest first, and Clear log, confirmed in place. Its form
	 * comes after the cards: the Support panel follows the settings form, so forms are
	 * never nested.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$entries  = array_reverse( self::entries() ); // Newest first for humans.
		$download = sprintf(
			'<a class="incalendar-button incalendar-button--secondary" href="%1$s">%2$s</a>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=incalendar_download_log' ), 'incalendar_download_log' ) ),
			esc_html__( 'Download .txt', 'incalendar' )
		);
		?>
		<section class="incalendar-panel" aria-labelledby="incalendar-log-export-title">
			<div class="incalendar-panel__headrow">
				<h3 class="incalendar-panel__title" id="incalendar-log-export-title"><label for="incalendar-log-text"><?php esc_html_e( 'Support log', 'incalendar' ); ?></label></h3>
				<div class="incalendar-fields__actions">
					<button type="button" class="incalendar-button incalendar-button--secondary" data-incalendar-copy="incalendar-log-text" data-incalendar-done="<?php esc_attr_e( 'Copied', 'incalendar' ); ?>" aria-label="<?php esc_attr_e( 'Copy log', 'incalendar' ); ?>" hidden><?php esc_html_e( 'Copy log', 'incalendar' ); ?></button>
					<?php echo $download; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above. ?>
				</div>
			</div>
			<p class="incalendar-panel__intro" id="incalendar-log-text-hint"><?php esc_html_e( 'Recent inCalendar activity and errors, with the environment details needed to diagnose a problem. When reporting one, copy the log and paste it into your message. No passwords, keys or visitor data are ever logged. Clicking in the box selects all of it.', 'incalendar' ); ?></p>
			<textarea class="incalendar-input incalendar-input--code incalendar-textarea" id="incalendar-log-text" rows="14" readonly spellcheck="false" aria-describedby="incalendar-log-text-hint" data-incalendar-select><?php echo esc_textarea( self::export_text() ); ?></textarea>
			<p class="screen-reader-text" role="status" data-incalendar-copy-status="<?php esc_attr_e( 'Log copied.', 'incalendar' ); ?>"></p>
		</section>

		<section class="incalendar-panel" aria-labelledby="incalendar-log-entries-title">
			<h3 class="incalendar-panel__title" id="incalendar-log-entries-title"><?php esc_html_e( 'Entries', 'incalendar' ); ?></h3>
			<?php if ( $entries ) : ?>
				<p class="incalendar-panel__intro">
					<?php
					printf(
						/* translators: %s: the maximum number of entries kept. */
						esc_html__( 'Newest first. The log keeps the last %s entries; older ones age out by themselves.', 'incalendar' ),
						esc_html( number_format_i18n( self::MAX_ENTRIES ) )
					);
					?>
				</p>
				<?php // A focusable region, so a keyboard can scroll the table sideways when the screen is narrow. ?>
				<div class="incalendar-table-wrap" role="region" aria-labelledby="incalendar-log-entries-title" tabindex="0">
					<table class="incalendar-table" aria-labelledby="incalendar-log-entries-title">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Time', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Level', 'incalendar' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Message', 'incalendar' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $entries as $entry ) : ?>
								<tr>
									<td class="incalendar-log__time"><?php echo esc_html( $entry['t'] ); ?></td>
									<td><?php self::render_level( $entry['lvl'] ); ?></td>
									<td class="incalendar-log__message">
										<?php echo esc_html( $entry['msg'] ); ?>
										<?php if ( ! empty( $entry['ctx'] ) ) : ?>
											<code class="incalendar-log__context"><?php echo esc_html( $entry['ctx'] ); ?></code>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php // Confirmed in place, never in a dialog. The button submits the hidden form below. ?>
				<div class="incalendar-panel__actions">
					<details class="incalendar-danger">
						<summary aria-describedby="incalendar-log-entries-title"><?php esc_html_e( 'Clear log', 'incalendar' ); ?></summary>
						<div class="incalendar-danger__body">
							<p><?php esc_html_e( 'This removes every entry. It cannot be undone; download the log first if you may need it.', 'incalendar' ); ?></p>
							<button type="submit" form="incalendar-form-clear-log" id="incalendar-clear-log" class="incalendar-button incalendar-button--danger" data-incalendar-busy="<?php esc_attr_e( 'Clearing…', 'incalendar' ); ?>"><?php esc_html_e( 'Yes, clear the log', 'incalendar' ); ?></button>
						</div>
					</details>
				</div>
			<?php else : ?>
				<div class="incalendar-empty">
					<p class="incalendar-empty__title"><?php esc_html_e( 'The log is empty', 'incalendar' ); ?></p>
					<p><?php esc_html_e( 'Nothing has gone wrong yet. inCalendar writes here when it migrates data or runs into an error.', 'incalendar' ); ?></p>
				</div>
			<?php endif; ?>
		</section>

		<?php if ( $entries ) : ?>
			<form id="incalendar-form-clear-log" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
				<input type="hidden" name="action" value="incalendar_clear_log">
				<?php wp_nonce_field( 'incalendar_clear_log', '_wpnonce', false ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/* -------------------------------------------------------- Admin actions */

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'incalendar' ) );
		}
		check_admin_referer( 'incalendar_download_log' );

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="incalendar-log-' . gmdate( 'Ymd-His' ) . '.txt"' );
		echo self::export_text(); // phpcs:ignore WordPress.Security.EscapeOutput -- plain-text download, not HTML context.
		exit;
	}

	public static function clear() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'incalendar' ) );
		}
		check_admin_referer( 'incalendar_clear_log' );

		delete_option( self::OPTION );
		self::info( 'Log cleared by ' . wp_get_current_user()->user_login );

		wp_safe_redirect( self::page_url() );
		exit;
	}
}
