<?php
/**
 * Shortcode [tm_next_meeting_card]: a card with the date, time, theme and place of the next meeting,
 * for the home page.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Next-meeting card.
 */
class TMMT_Next_Meeting_Card {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Registers the shortcode.
	 */
	public static function register() {
		add_shortcode( 'tm_next_meeting_card', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Shortcode [tm_next_meeting_card address="" button_text="" button_url="" note="" on_dark="" empty=""].
	 *
	 * @param array|string $atts Attributes: address (place, linked to a map), button_text and button_url
	 *                           (call to action, hidden without a URL), note (small extra line, e.g. "Free for guests"),
	 *                           on_dark (1 = white text, for a dark hero image), empty (text when no meeting is planned;
	 *                           without it nothing is shown).
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'address'     => '',
				'button_text' => '',
				'button_url'  => '',
				'note'        => '',
				'on_dark'     => '',
				'empty'       => '',
			),
			$atts,
			'tm_next_meeting_card'
		);
		wp_enqueue_style( 'tmmt-front' );
		// The date is rendered on the server. A page cache (W3 Total Cache on the live site) would keep showing
		// a meeting that is already over, so pages with the card must not be cached.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$class   = 'tmmt tmmt-next' . ( $atts['on_dark'] ? ' tmmt-next-on-dark' : '' );
		$meeting = TMMT_Meetings::next();
		if ( ! $meeting ) {
			return $atts['empty'] ? '<div class="' . esc_attr( $class ) . '"><p class="tmmt-next-date">' . esc_html( $atts['empty'] ) . '</p></div>' : '';
		}
		$start = tmmt_meeting_start( $meeting );
		$out   = '<div class="' . esc_attr( $class ) . '">';
		$out  .= '<p class="tmmt-next-label">' . esc_html__( 'Next meeting', 'tm-meeting-tools' ) . '</p>';
		$out  .= '<p class="tmmt-next-date">' . esc_html( wp_date( 'l j F', $start ) ) . '</p>';
		if ( $meeting['time'] ) {
			/* translators: %s: time such as 17:45. */
			$out .= '<p class="tmmt-next-time">' . esc_html( sprintf( __( 'Doors open %s', 'tm-meeting-tools' ), wp_date( 'H:i', $start ) ) ) . '</p>';
		}
		if ( $meeting['theme'] ) {
			/* translators: %s: theme of the meeting. */
			$out .= '<p class="tmmt-next-theme">' . esc_html( sprintf( __( 'Theme: %s', 'tm-meeting-tools' ), $meeting['theme'] ) ) . '</p>';
		}
		if ( $atts['address'] ) {
			$map  = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $atts['address'] );
			$out .= '<p class="tmmt-next-where"><a href="' . esc_url( $map ) . '">' . esc_html( $atts['address'] ) . '</a></p>';
		}
		if ( $atts['note'] ) {
			$out .= '<p class="tmmt-next-note">' . esc_html( $atts['note'] ) . '</p>';
		}
		$out .= '<div class="tmmt-next-actions">';
		if ( $atts['button_text'] && $atts['button_url'] ) {
			$out .= '<a class="tmmt-next-btn" href="' . esc_url( $atts['button_url'] ) . '">' . esc_html( $atts['button_text'] ) . '</a>';
		}
		$out .= '</div></div>';
		return $out;
	}
}
