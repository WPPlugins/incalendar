<?php
/**
 * Theme-overridable templates.
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Theme-overridable templates.
 *
 * Resolution order for a template named "event-details":
 *   1. {child theme}/incalendar/event-details.php
 *   2. {parent theme}/incalendar/event-details.php
 *   3. {plugin}/templates/event-details.php
 *
 * A name may hold a folder, as in "blocks/event-date", which resolves the
 * same way under incalendar/blocks/ in the theme and templates/blocks/ here.
 *
 * Themes copy the plugin file as a starting point and keep full control of
 * the markup; plugin updates never overwrite theme copies.
 */
class InCalendar_Templates {

	/**
	 * Resolve a template name to the file that should render it.
	 *
	 * @param string $name Template name without extension, e.g. 'event-details' or 'blocks/event-date'.
	 * @return string Absolute file path.
	 */
	public static function locate( $name ) {
		// Each segment is a file name; the slashes between them are kept.
		$segments = array();
		foreach ( explode( '/', (string) $name ) as $segment ) {
			$segment = sanitize_file_name( $segment );
			if ( '' !== $segment && '.' !== $segment && '..' !== $segment ) {
				$segments[] = $segment;
			}
		}
		$name       = implode( '/', $segments );
		$theme_file = '' !== $name ? locate_template( array( 'incalendar/' . $name . '.php' ) ) : '';
		$file       = $theme_file ? $theme_file : INCALENDAR_DIR . 'templates/' . $name . '.php';

		if ( ! $theme_file && '' !== $name ) {
			/**
			 * Filters the folders searched for a template after the theme's incalendar/ folder, in order.
			 *
			 * @param string[] $dirs Absolute folders, each ending in a slash.
			 */
			$dirs = (array) apply_filters( 'incalendar_template_dirs', array( INCALENDAR_DIR . 'templates/' ) );
			foreach ( $dirs as $dir ) {
				$candidate = rtrim( (string) $dir, '/\\' ) . '/' . $name . '.php';
				if ( file_exists( $candidate ) ) {
					$file = $candidate;
					break;
				}
			}
		}

		/**
		 * Filter the resolved template path (e.g. to point at another plugin).
		 *
		 * @param string $file Absolute path about to be loaded.
		 * @param string $name Template name.
		 */
		return apply_filters( 'incalendar_template', $file, $name );
	}

	/**
	 * Whether a template resolves to a copy of a theme's (or of a file the incalendar_template filter
	 * names) that never names a part a later version added to the plugin's own: a copy made
	 * before that version, which keeps rendering, without the part. The caller adds the part
	 * after the copy's output, so what must reach people (a receipt) still does.
	 *
	 * @param string $name   Template name without extension.
	 * @param string $needle What the plugin's own template names to render the part, such
	 *                       as an email's $args['sections'].
	 * @return bool False for the plugin's own template, or a copy that names the part.
	 */
	public static function copy_without( $name, $needle ) {
		$file = self::locate( $name );
		if ( 0 === strpos( $file, INCALENDAR_DIR . 'templates/' ) || ! is_readable( $file ) ) {
			return false;
		}
		$source = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local template file, read as text.

		return is_string( $source ) && false === strpos( $source, (string) $needle );
	}

	/**
	 * Render a template to a string. $args is available inside the template
	 * as the $args variable (standard load_template behavior).
	 *
	 * @param string $name Template name without extension.
	 * @param array  $args Data for the template.
	 * @return string Rendered HTML, '' if the template is missing.
	 */
	public static function render( $name, $args = array() ) {
		$file = self::locate( $name );
		if ( ! file_exists( $file ) ) {
			InCalendar_Logger::warning( 'Template not found', array( 'template' => $name, 'path' => $file ) );
			return '';
		}
		ob_start();
		load_template( $file, false, $args );
		return (string) ob_get_clean();
	}

	/**
	 * The HTML a template lets through when it prints what another plugin gave it: wp_kses() takes
	 * this list where the HTML is printed, so nothing an add-on adds goes out unfiltered.
	 *
	 * 'sections' (what an add-on adds to an email or to "Your registration", a receipt for one):
	 * the tags and attributes WordPress allows in a post's content, tables, inline styles and
	 * buttons among them. 'form_fields' (what a spam challenge adds among the
	 * registration form's fields): those, and a form's fields. Never a script: a plugin enqueues
	 * its own. Nor a noscript element: wp_kses() drops everything from one on.
	 *
	 * @param string $context 'sections' or 'form_fields'.
	 * @return array Tags, each with its attributes, as wp_kses() takes them.
	 */
	public static function allowed_html( $context ) {
		$allowed = wp_kses_allowed_html( 'post' );
		$every   = isset( $allowed['div'] ) && is_array( $allowed['div'] ) ? $allowed['div'] : array();
		if ( 'form_fields' === $context ) {
			$field               = array(
				'name'         => true,
				'value'        => true,
				'disabled'     => true,
				'required'     => true,
				'readonly'     => true,
				'autocomplete' => true,
				'placeholder'  => true,
			);
			$allowed['input']    = $every + $field + array(
				'type'      => true,
				'checked'   => true,
				'min'       => true,
				'max'       => true,
				'step'      => true,
				'minlength' => true,
				'maxlength' => true,
				'pattern'   => true,
				'inputmode' => true,
				'tabindex'  => true,
			);
			$allowed['textarea'] = $every + $field + array(
				'rows'      => true,
				'cols'      => true,
				'maxlength' => true,
			);
			$allowed['select']   = $every + $field + array( 'multiple' => true );
			$allowed['option']   = $every + array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			);
		}

		/**
		 * Filters the HTML inCalendar lets through where it prints what another plugin gave it.
		 *
		 * @param array  $allowed Tags, each with its attributes, as wp_kses() takes them.
		 * @param string $context 'sections': an email's or "Your registration"'s added sections.
		 *                        'form_fields': what incalendar_registration_form_fields adds.
		 */
		$filtered = apply_filters( 'incalendar_allowed_html', $allowed, (string) $context );

		return is_array( $filtered ) ? $filtered : $allowed;
	}
}
