<?php
/**
 * Shortcode [tm_next_meeting_card]: a card with the date, time, theme and place of the next meeting,
 * for the home page, plus an "Add to calendar" (.ics) download.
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
		add_action( 'template_redirect', array( __CLASS__, 'maybe_send_ics' ) );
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
		$ics  = add_query_arg(
			array(
				'tm_ics' => $meeting['id'],
				'loc'    => $atts['address'],
			),
			home_url( '/' )
		);
		$out .= '<a class="tmmt-next-ics" href="' . esc_url( $ics ) . '">' . esc_html__( 'Add to calendar', 'tm-meeting-tools' ) . '</a>';
		$out .= '</div></div>';
		return $out;
	}

	/**
	 * Sends the .ics file for ?tm_ics=ID. Meeting dates are public, so no login is needed.
	 */
	public static function maybe_send_ics() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only download.
		if ( empty( $_GET['tm_ics'] ) ) {
			return;
		}
		$meeting = TMMT_Meetings::get( absint( $_GET['tm_ics'] ) );
		if ( ! $meeting ) {
			return;
		}
		$location = isset( $_GET['loc'] ) ? tmmt_clean_line( wp_unslash( $_GET['loc'] ) ) : '';
		// phpcs:enable
		$start = tmmt_meeting_start( $meeting );
		// The planned length is the sum of the agenda times; a meeting without an agenda gets two hours.
		$length = array_sum( TMMT_Meetings::planned_seconds( $meeting['agenda'] ) );
		$end    = $start + ( $length > 0 ? $length : 2 * HOUR_IN_SECONDS );
		$esc    = fn( $s ) => str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\;', '\,', '\n' ), $s );
		// UTC times, so the file needs no VTIMEZONE block and every calendar app converts it correctly.
		$stamp = fn( $ts ) => gmdate( 'Ymd\THis\Z', $ts );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//TM Meeting Tools//EN',
			'BEGIN:VEVENT',
			'UID:tm-meeting-' . $meeting['id'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'DTSTAMP:' . $stamp( time() ),
			'DTSTART:' . $stamp( $start ),
			'DTEND:' . $stamp( $end ),
			'SUMMARY:' . $esc( get_bloginfo( 'name' ) ),
		);
		if ( $meeting['theme'] ) {
			$lines[] = 'DESCRIPTION:' . $esc( $meeting['theme'] );
		}
		if ( $location ) {
			$lines[] = 'LOCATION:' . $esc( $location );
		}
		array_push( $lines, 'END:VEVENT', 'END:VCALENDAR' );
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="meeting-' . $meeting['date'] . '.ics"' );
		echo implode( "\r\n", $lines ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- ICS text, escaped above.
		exit;
	}
}
