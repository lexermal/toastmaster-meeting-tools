<?php
/**
 * "My mentees" tab of the progress page: one card per mentee, clearly labelled "Your mentee", with goal
 * status and next step; opening a mentee shows their overview (the mentor may change the goal), their
 * meetings and busy periods. WP feedback only when the mentee consented.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mentor view.
 */
class TMMT_Progress_Mentees {

	/**
	 * The tab.
	 *
	 * @param array   $viewer  Mentor.
	 * @param array[] $mentees Mentees.
	 * @param array   $q       tab, path, meeting, mentee.
	 * @return string
	 */
	public static function render( $viewer, $mentees, $q ) {
		$mentee = wp_list_filter( $mentees, array( 'tm_id' => (string) $q['mentee'] ) );
		if ( $mentee ) {
			return self::one( $viewer, reset( $mentee ), $q );
		}
		$out = '';
		foreach ( $mentees as $m ) {
			$out .= self::card( $m );
		}
		return $out;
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
		$body = '<p class="tmmt-badge">' . esc_html__( 'Your mentee', 'tm-meeting-tools' ) . '</p>';
		$body .= '<h3 class="tmmt-h3" id="' . esc_attr( $key ) . '-h">' . esc_html( $m['name'] ) . '</h3>';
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
		/* translators: %s: mentee name. */
		$body .= '<p class="tmmt-actions"><a class="tmmt-btn tmmt-btn--primary" href="' . esc_url( TMMT_Progress_Page::link( array( 'tab' => 'mentees', 'mentee' => $m['tm_id'], 'path' => '' ) ) ) . '">' . esc_html( sprintf( __( 'Open %s\'s progress', 'tm-meeting-tools' ), strtok( $m['name'], ' ' ) ) ) . '</a></p>';
		return '<section class="tmmt-card tmmt-mentee" id="' . esc_attr( $key ) . '" aria-labelledby="' . esc_attr( $key ) . '-h">' . $body . '</section>';
	}

	/**
	 * One mentee: overview with path dropdown and goal form, their meetings, busy periods.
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
		$view = isset( $_GET['view'] ) && 'meetings' === $_GET['view'] ? 'meetings' : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selection.
		$out  = '<p><a class="tmmt-link" href="' . esc_url( TMMT_Progress_Page::link( array( 'tab' => 'mentees', 'path' => '' ) ) ) . '">' . esc_html__( 'All mentees', 'tm-meeting-tools' ) . '</a></p>';
		/* translators: %s: mentee name. */
		$out .= '<div class="tmmt-banner"><span class="tmmt-badge">' . esc_html__( 'Your mentee', 'tm-meeting-tools' ) . '</span> <strong>' . esc_html( $m['name'] ) . '</strong>';
		$out .= '<p class="tmmt-muted">' . esc_html( $m['consent_feedback'] ? __( 'Shares feedback with you.', 'tm-meeting-tools' ) : __( 'Doesn\'t share feedback with you, so ratings and notes show as "Not shared".', 'tm-meeting-tools' ) ) . '</p></div>';
		$sub  = array(
			'overview' => __( 'Overview', 'tm-meeting-tools' ),
			'meetings' => __( 'Meetings', 'tm-meeting-tools' ),
		);
		$out .= '<nav class="tmmt-subtabs" aria-label="' . esc_attr__( 'Mentee sections', 'tm-meeting-tools' ) . '"><ul>';
		foreach ( $sub as $k => $label ) {
			$out .= '<li><a href="' . esc_url( TMMT_Progress_Page::link( $args + array( 'view' => 'overview' === $k ? '' : $k, 'path' => '' ) ) ) . '"' . ( $k === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		$out .= '</ul></nav>';
		if ( 'meetings' === $view ) {
			return $out . TMMT_Progress_Meetings::render( $viewer, $m, $q['meeting'], $args + array( 'view' => 'meetings' ) );
		}
		$out .= TMMT_Progress_View::overview( $viewer, $m, $q['path'], $args );
		return $out . TMMT_Progress_View::section( 'tmmt-busy-' . sanitize_key( $m['tm_id'] ), __( 'Busy periods', 'tm-meeting-tools' ), TMMT_Progress_Forms::busy_list( $m['tm_id'] ) );
	}
}
