<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customizer color controls (Appearance → Customize → inCalendar).
 *
 * Every color the frontend uses is a CSS custom property on .incalendar-wrap with
 * a theme-derived default. A control left empty outputs nothing, so the
 * stylesheet's own fallback (theme palette / link color) stays in charge;
 * a chosen color is emitted as an inline override of the same property.
 */
class InCalendar_Customizer {

	const OPTION = 'incalendar_colors';

	/**
	 * key => [ CSS custom property, label, description ]
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'accent'          => array(
				'--incalendar-accent',
				__( 'Accent color', 'incalendar' ),
				__( 'Buttons, links, the today marker, and event chips. Empty = your theme\'s primary/link color.', 'incalendar' ),
			),
			'accent_contrast' => array(
				'--incalendar-accent-contrast',
				__( 'Text on accent', 'incalendar' ),
				__( 'Text sitting on top of the accent color. Empty = white.', 'incalendar' ),
			),
			'muted'           => array(
				'--incalendar-muted',
				__( 'Muted text', 'incalendar' ),
				__( 'Dates, venues, weekday headers, and other secondary text.', 'incalendar' ),
			),
			'border'          => array(
				'--incalendar-border',
				__( 'Borders', 'incalendar' ),
				__( 'Card outlines and calendar grid lines. Empty = derived from the accent color.', 'incalendar' ),
			),
			'tint'            => array(
				'--incalendar-tint',
				__( 'Highlight background', 'incalendar' ),
				__( 'Weekday header row, event chips, and hover fills. Empty = derived from the accent color.', 'incalendar' ),
			),
			'alert'           => array(
				'--incalendar-alert',
				__( 'Status labels', 'incalendar' ),
				__( 'Canceled and postponed labels and notices. Empty = red.', 'incalendar' ),
			),
		);
	}

	public static function init() {
		add_action( 'customize_register', array( __CLASS__, 'register' ) );
	}

	/**
	 * Stored colors with defaults applied (all default to '' = inherit).
	 *
	 * @return array
	 */
	public static function get() {
		$defaults = array_fill_keys( array_keys( self::fields() ), '' );
		return wp_parse_args( (array) get_option( self::OPTION, array() ), $defaults );
	}

	/**
	 * Register the section and one color control per token.
	 *
	 * @param WP_Customize_Manager $wp_customize Customizer manager.
	 */
	public static function register( $wp_customize ) {
		$wp_customize->add_section(
			'incalendar_colors',
			array(
				'title'       => __( 'inCalendar', 'incalendar' ),
				'description' => __( 'Colors for event lists, calendars, and event pages. Leave a color empty to inherit it from your theme. Fonts and text sizes always come from the theme.', 'incalendar' ),
				'priority'    => 160,
			)
		);

		foreach ( self::fields() as $key => $field ) {
			$wp_customize->add_setting(
				'incalendar_colors[' . $key . ']',
				array(
					'type'              => 'option',
					'default'           => '',
					'sanitize_callback' => 'sanitize_hex_color',
					'transport'         => 'refresh',
				)
			);
			$wp_customize->add_control(
				new WP_Customize_Color_Control(
					$wp_customize,
					'incalendar_colors_' . $key,
					array(
						'label'       => $field[1],
						'description' => $field[2],
						'section'     => 'incalendar_colors',
						'settings'    => 'incalendar_colors[' . $key . ']',
					)
				)
			);
		}
	}

	/**
	 * Inline CSS overriding the custom properties for any color that is set.
	 * Attached after frontend.css, so it wins over both the defaults and the
	 * color-mix derivations at equal specificity.
	 *
	 * @return string Empty string when every control is left on "inherit".
	 */
	public static function inline_css() {
		$colors = self::get();
		$vars   = '';

		foreach ( self::fields() as $key => $field ) {
			$value = sanitize_hex_color( $colors[ $key ] );
			if ( $value ) {
				$vars .= $field[0] . ':' . $value . ';';
			}
		}

		return $vars ? '.incalendar-wrap{' . $vars . '}' : '';
	}
}
