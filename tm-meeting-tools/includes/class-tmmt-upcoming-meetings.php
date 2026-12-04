<?php
/**
 * Shortcode [tm_upcoming_meetings]: the coming meetings with date, theme and meeting text, for the
 * events page.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upcoming meetings list.
 */
class TMMT_Upcoming_Meetings {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action(
			'init',
			static function () {
				add_shortcode( 'tm_upcoming_meetings', array( __CLASS__, 'shortcode' ) );
			}
		);
	}

	/**
	 * Shortcode [tm_upcoming_meetings limit="5" empty=""].
	 *
	 * @param array|string $atts Attributes: limit (how many meetings), empty (text when none is planned).
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'limit' => 5,
				'empty' => __( 'No meetings are planned yet.', 'tm-meeting-tools' ),
			),
			$atts,
			'tm_upcoming_meetings'
		);
		wp_enqueue_style( 'tmmt-front' );
		wp_enqueue_script( 'tmmt-more' );
		// Rendered on the server: a cached page would keep listing meetings that are over.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$meetings = TMMT_Meetings::list_meetings(
			array(
				'when'  => 'upcoming',
				'limit' => (int) $atts['limit'],
			)
		);
		if ( ! $meetings ) {
			return '<div class="tmmt"><p>' . esc_html( $atts['empty'] ) . '</p></div>';
		}
		$out = '<div class="tmmt"><ul class="tmmt-upcoming">';
		foreach ( $meetings as $meeting ) {
			$start = tmmt_meeting_start( $meeting );
			$id    = wp_unique_id( 'tmmt-upcoming-' );
			$out  .= '<li><p class="tmmt-upcoming-date">' . esc_html( wp_date( 'j F Y', $start ) );
			if ( $meeting['time'] ) {
				$out .= '<span>' . esc_html( wp_date( 'l H:i', $start ) ) . '</span>';
			}
			$out .= '</p><div><h3 class="tmmt-upcoming-theme">' . esc_html( in_array( $meeting['theme'], array( '', 'TBA' ), true ) ? __( 'Club meeting', 'tm-meeting-tools' ) : $meeting['theme'] ) . '</h3>';
			if ( '' !== $meeting['description'] ) {
				$out .= '<p class="tmmt-description tmmt-description--clamped" id="' . esc_attr( $id ) . '">' . nl2br( esc_html( $meeting['description'] ) ) . '</p>';
				$out .= self::more_button( $id );
			}
			$out .= '</div></li>';
		}
		return $out . '</ul></div>';
	}

	/**
	 * The "Show more" button of a clamped text (see assets/js/more.js).
	 *
	 * @param string $id Element ID of the text.
	 * @return string
	 */
	public static function more_button( $id ) {
		return '<button type="button" class="tmmt-link tmmt-more" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" data-less="' . esc_attr__( 'Show less', 'tm-meeting-tools' ) . '" hidden>' . esc_html__( 'Show more', 'tm-meeting-tools' ) . '</button>';
	}
}
