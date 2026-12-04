<?php
/**
 * Mentees on the progress page, in the dialog behind the heading's mentee button: one card per mentee
 * with goal status and next step; a click shows their page in the same dialog (the mentor may change the
 * goal). WP feedback only when the mentee consented.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mentor view.
 */
class TMMT_Progress_Mentees {

	/**
	 * The dialog's content. progress.js swaps it when a [data-tmmt-pane] link is clicked; without it the
	 * link loads the page with the dialog open.
	 *
	 * @param array   $viewer  Mentor.
	 * @param array[] $mentees Mentees.
	 * @param array   $q       tab, path, meeting, mentee.
	 * @return string
	 */
	public static function render( $viewer, $mentees, $q ) {
		$mentee = 'mentees' === $q['tab'] ? wp_list_filter( $mentees, array( 'tm_id' => (string) $q['mentee'] ) ) : array();
		$out    = '';
		if ( $mentee ) {
			$out = self::one( $viewer, reset( $mentee ), $q );
		} else {
			foreach ( $mentees as $m ) {
				$out .= self::card( $m );
			}
		}
		return '<div class="tmmt-mentee-pane">' . $out . '</div>';
	}

	/**
	 * A mentee card in the list.
	 *
	 * @param array $m Mentee.
	 * @return string
	 */
	private static function card( $m ) {
		$s    = TMMT_Progress_View::summary( $m['tm_id'] );
		$key  = 'tmmt-mentee-' . sanitize_key( $m['tm_id'] );
		$body = '<h4 class="tmmt-h3" id="' . esc_attr( $key ) . '-h">' . esc_html( $m['name'] ) . '</h4>';
		$path  = (string) $s['default_path'];
		if ( '' !== $path ) {
			$row   = TMMT_Progress_View::path_row( $m['tm_id'], $path );
			$body .= '<p class="tmmt-muted">' . esc_html( $row['name'] ) . '</p>' . TMMT_Progress_View::goal_summary( $row );
		} else {
			$body .= '<p class="tmmt-muted">' . esc_html__( 'No Pathways path yet.', 'tm-meeting-tools' ) . '</p>';
		}
		/* translators: %s: next step. */
		$body .= '<p>' . esc_html( sprintf( __( 'Next step: %s', 'tm-meeting-tools' ), TMMT_Recommend_Text::next_step( $s['recommendation']['next'] ) ) ) . '</p>';
		$body .= $m['consent_feedback'] ? '' : '<p class="tmmt-muted">' . esc_html__( 'Feedback not shared with you.', 'tm-meeting-tools' ) . '</p>';
		$url = TMMT_Progress_Page::link(
			array(
				'tab'    => 'mentees',
				'mentee' => $m['tm_id'],
				'path'   => '',
			)
		);
		// The whole card is the link.
		return '<a class="tmmt-card tmmt-mentee" id="' . esc_attr( $key ) . '" href="' . esc_url( $url ) . '" data-tmmt-pane aria-labelledby="' . esc_attr( $key ) . '-h">' . $body . '</a>';
	}

	/**
	 * One mentee: overview with path dropdown and goal form, their meetings.
	 *
	 * @param array $viewer Mentor.
	 * @param array $m      Mentee.
	 * @param array $q      View.
	 * @return string
	 */
	private static function one( $viewer, $m, $q ) {
		$args = array(
			'tab'    => 'mentees',
			'mentee' => $m['tm_id'],
		);
		$out  = '<p><a class="tmmt-link" data-tmmt-pane href="' . esc_url( self::home() ) . '">' . esc_html__( 'All mentees', 'tm-meeting-tools' ) . '</a></p>';
		/* translators: %s: mentee name. */
		$out .= '<div class="tmmt-banner"><span class="tmmt-badge">' . esc_html__( 'Your mentee', 'tm-meeting-tools' ) . '</span> <strong>' . esc_html( $m['name'] ) . '</strong>';
		$out .= '<p class="tmmt-muted">' . esc_html( $m['consent_feedback'] ? __( 'Shares feedback with you.', 'tm-meeting-tools' ) : __( 'Doesn\'t share feedback with you, so ratings and notes show as "Not shared".', 'tm-meeting-tools' ) ) . '</p></div>';
		return $out . TMMT_Progress_View::overview( $viewer, $m, $q['path'], $args, $q['meeting'] );
	}

	/**
	 * The member's page without an open mentee.
	 *
	 * @return string
	 */
	public static function home() {
		return TMMT_Progress_Page::link(
			array(
				'tab'    => '',
				'mentee' => '',
				'path'   => '',
			)
		);
	}
}
