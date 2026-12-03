<?php
/**
 * Renders the progress page from the member summary (plan section 2): the path part (goal, level,
 * speeches) follows the path dropdown, the rest is per member. The mentor view shows one card per mentee
 * with the same content; WP feedback (ratings, notes, filler words) only when the mentee consented.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page view.
 */
class TMMT_Progress_View {

	/**
	 * The whole page for a member.
	 *
	 * @param array    $viewer Member.
	 * @param string   $path   Selected path ('' = default).
	 * @param string[] $mpaths Selected path per mentee (tm_id => path).
	 * @return string
	 */
	public static function page( $viewer, $path, $mpaths ) {
		$s       = self::summary( $viewer['tm_id'] );
		$mentees = TMMT_Progress_Page::mentees( $viewer );
		/* translators: %s: first name. */
		$out  = '<h2 class="tmmt-h">' . esc_html( sprintf( __( 'Hi %s!', 'tm-meeting-tools' ), strtok( $viewer['name'], ' ' ) ) ) . '</h2>';
		$out .= self::content( $viewer, $s, $path, 'path', $viewer, false, $mpaths, $path );
		$out .= self::section( 'tmmt-busy', __( 'Busy periods', 'tm-meeting-tools' ), TMMT_Progress_Forms::busy( $viewer ) );
		$out .= self::section( 'tmmt-settings', __( 'Settings', 'tm-meeting-tools' ), TMMT_Progress_Forms::settings( $viewer, (bool) $mentees ) . '<p><a class="tmmt-link" href="' . esc_url( add_query_arg( 'survey', '1', remove_query_arg( 'tmmt_msg' ) ) ) . '">' . esc_html__( 'Redo the survey', 'tm-meeting-tools' ) . '</a></p>' );
		if ( $mentees ) {
			$cards = '';
			foreach ( $mentees as $m ) {
				$ms     = self::summary( $m['tm_id'] );
				$cards .= '<details class="tmmt-card tmmt-mentee"' . ( isset( $mpaths[ $m['tm_id'] ] ) ? ' open' : '' ) . '><summary><span class="tmmt-mentee-name">' . esc_html( $m['name'] ) . '</span>' . self::status_pill( $ms['goal_status'] ) . '</summary>';
				$cards .= self::content( $m, $ms, isset( $mpaths[ $m['tm_id'] ] ) ? $mpaths[ $m['tm_id'] ] : '', 'mpath[' . $m['tm_id'] . ']', $viewer, true, $mpaths, $path ) . '</details>';
			}
			$out .= self::section( 'tmmt-mentees', __( 'Your mentees', 'tm-meeting-tools' ), $cards );
		}
		/* translators: %s: date and time. */
		$out .= '<p class="tmmt-muted tmmt-updated">' . esc_html( sprintf( __( 'Last updated: %s', 'tm-meeting-tools' ), mysql2date( get_option( 'date_format' ) . ' H:i', $s['computed_at'] ) ) ) . '</p>';
		return $out;
	}

	/**
	 * Stored summary, calculated once when missing.
	 *
	 * @param string $tm_id Member.
	 * @return array
	 */
	private static function summary( $tm_id ) {
		$s = TMMT_Summary::get( $tm_id );
		return $s ? $s : TMMT_Summary::rebuild( $tm_id );
	}

	/**
	 * A section with a heading.
	 *
	 * @param string $id    Anchor.
	 * @param string $title Heading.
	 * @param string $body  HTML.
	 * @return string
	 */
	private static function section( $id, $title, $body ) {
		return '<section class="tmmt-card" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-h"><h3 class="tmmt-h3" id="' . esc_attr( $id ) . '-h">' . esc_html( $title ) . '</h3>' . $body . '</section>';
	}

	/**
	 * Green / amber / red / done as a labelled pill (never color alone).
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function status_pill( $status ) {
		$labels = array(
			'green' => __( 'On track', 'tm-meeting-tools' ),
			'amber' => __( 'Needs a push', 'tm-meeting-tools' ),
			'red'   => __( 'Off track', 'tm-meeting-tools' ),
			'done'  => __( 'Done', 'tm-meeting-tools' ),
		);
		return isset( $labels[ $status ] ) ? '<span class="tmmt-pill tmmt-pill-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ) . '</span>' : '';
	}

	/**
	 * Everything about one member (own page or a mentee card).
	 *
	 * @param array  $member    Member shown.
	 * @param array  $s         Their summary.
	 * @param string $path      Selected path.
	 * @param string $param     URL parameter of the path dropdown.
	 * @param array  $viewer    Member viewing.
	 * @param bool   $as_mentor Mentor view.
	 * @param array  $mpaths    Mentee path selections (kept in the dropdown forms).
	 * @param string $own_path  The viewer's own path selection (kept too).
	 * @return string
	 */
	private static function content( $member, $s, $path, $param, $viewer, $as_mentor, $mpaths, $own_path ) {
		$ids    = array_column( $s['paths'], 'id' );
		$path   = in_array( $path, $ids, true ) ? $path : (string) $s['default_path'];
		$shared = ! $as_mentor || $member['consent_feedback'];
		$out    = '';
		if ( count( $ids ) > 1 ) {
			$id   = 'tmmt-path-' . sanitize_key( $member['tm_id'] );
			$keep = '';
			if ( $as_mentor && '' !== $own_path ) {
				$keep .= '<input type="hidden" name="path" value="' . esc_attr( $own_path ) . '">';
			}
			foreach ( $mpaths as $tm => $p ) {
				if ( 'mpath[' . $tm . ']' !== $param ) {
					$keep .= '<input type="hidden" name="mpath[' . esc_attr( $tm ) . ']" value="' . esc_attr( $p ) . '">';
				}
			}
			$out .= '<form method="get" class="tmmt-path-form">' . $keep . '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Path', 'tm-meeting-tools' ) . '</label>';
			$out .= TMMT_Progress_Forms::select( $id, $param, array_combine( $ids, array_column( $s['paths'], 'name' ) ), $path );
			$out .= '<noscript><button type="submit" class="tmmt-btn tmmt-btn-small">' . esc_html__( 'Show', 'tm-meeting-tools' ) . '</button></noscript></form>';
		}
		if ( '' !== $path ) {
			$row  = TMMT_Summary::get( $member['tm_id'], $path );
			$out .= $row ? self::path_part( $row, $viewer, $as_mentor ? $member['tm_id'] : '', $shared ) : '';
		} else {
			$out .= self::section(
				'tmmt-nopath-' . sanitize_key( $member['tm_id'] ),
				__( 'Pathways', 'tm-meeting-tools' ),
				'<p class="tmmt-muted">' . esc_html__( 'No speech in a Pathways path yet.', 'tm-meeting-tools' ) . '</p>' . ( $as_mentor ? '' : '<p><a class="tmmt-btn tmmt-btn--primary" href="' . esc_url( add_query_arg( 'survey', '1', remove_query_arg( 'tmmt_msg' ) ) ) . '">' . esc_html__( 'Tell us your path and goal', 'tm-meeting-tools' ) . '</a></p>' )
			);
		}
		$out .= self::recommendation( $s, $as_mentor, $shared );
		$out .= TMMT_Progress_Sections::roles( $s );
		$out .= TMMT_Progress_Sections::table_topics( $s, $shared );
		$out .= self::section( 'tmmt-fillers-' . sanitize_key( $member['tm_id'] ), __( 'Filler words', 'tm-meeting-tools' ), $shared ? TMMT_Filler_Chart::render( $s['fillers'] ) : self::not_shared() );
		$out .= TMMT_Progress_Sections::attendance( $s );
		// The own page has its busy section (with the add / remove forms) outside this shared part.
		if ( $as_mentor ) {
			$out .= self::section( 'tmmt-busy-' . sanitize_key( $member['tm_id'] ), __( 'Busy periods', 'tm-meeting-tools' ), TMMT_Progress_Forms::busy_list( $member['tm_id'] ) );
		}
		return $out;
	}

	/**
	 * "Not shared" for mentors without the mentee's consent.
	 *
	 * @return string
	 */
	public static function not_shared() {
		return '<p class="tmmt-muted tmmt-not-shared">' . esc_html__( 'Not shared', 'tm-meeting-tools' ) . '</p>';
	}

	/**
	 * Goal, level and speeches of the selected path.
	 *
	 * @param array  $row    Path summary.
	 * @param array  $viewer Member viewing.
	 * @param string $mentee Mentee tm_id in the mentor view, else ''.
	 * @param bool   $shared Feedback may be shown.
	 * @return string
	 */
	private static function path_part( $row, $viewer, $mentee, $shared ) {
		$goal = $row['goal'];
		$body = '';
		if ( $goal ) {
			$eval  = $row['goal_eval'];
			$body .= '<p class="tmmt-goal"><strong>' . esc_html( TMMT_Goals::title( $goal ) ) . '</strong>';
			/* translators: %s: date. */
			$body .= ' <span class="tmmt-muted">' . esc_html( sprintf( __( 'by %s', 'tm-meeting-tools' ), TMMT_Recommend_Text::date( $goal['deadline'] ) ) ) . '</span> ' . self::status_pill( $goal['status'] ) . '</p>';
			if ( $eval && $eval['left'] ) {
				/* translators: %d: number of projects or speeches. */
				$line = sprintf( _n( '%d left', '%d left', (int) $eval['left'], 'tm-meeting-tools' ), (int) $eval['left'] );
				$pace = TMMT_Goals::pace_text( $eval );
				$body .= '<p>' . esc_html( $line . ( '' !== $pace ? ' – ' . $pace . ' ' . __( 'needed', 'tm-meeting-tools' ) : '' ) ) . '</p>';
			}
			if ( '' !== $goal['notes'] ) {
				$body .= '<p class="tmmt-notes">' . esc_html( $goal['notes'] ) . '</p>';
			}
			if ( 'mentor' === $goal['set_by'] ) {
				$body .= '<p class="tmmt-muted">' . esc_html__( 'Set by the mentor.', 'tm-meeting-tools' ) . '</p>';
			}
		} else {
			$body .= '<p class="tmmt-muted">' . esc_html__( 'No goal for this path yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$body .= '<div class="tmmt-actions">' . TMMT_Progress_Forms::goal( $viewer, $row['path'], $goal, $mentee );
		if ( ! $mentee ) {
			$body .= '<a class="tmmt-btn" href="' . esc_url( add_query_arg( 'survey', $row['path'], remove_query_arg( 'tmmt_msg' ) ) ) . '">' . esc_html__( 'Redo survey for this path', 'tm-meeting-tools' ) . '</a>';
			if ( $goal && 'contest' === $goal['goal_type'] && 'done' !== $goal['status'] ) {
				$body .= TMMT_Progress_Forms::open( 'goal_done', $viewer, array( 'path' => $row['path'] ), 'tmmt-inline' ) . '<button type="submit" class="tmmt-btn">' . esc_html__( 'Mark as done', 'tm-meeting-tools' ) . '</button></form>';
			}
		}
		$body .= '</div>';
		$key   = sanitize_key( $row['path'] . '-' . ( $mentee ? $mentee : 'me' ) );
		$out   = self::section( 'tmmt-goal-' . $key, sprintf( /* translators: %s: path name. */ __( 'Goal – %s', 'tm-meeting-tools' ), $row['name'] ), $body );
		$out  .= self::section( 'tmmt-level-' . $key, __( 'Level and projects', 'tm-meeting-tools' ), TMMT_Progress_Sections::level( $row['progress'] ) );
		$out  .= self::section( 'tmmt-speeches-' . $key, __( 'Speeches in this path', 'tm-meeting-tools' ), TMMT_Progress_Sections::speeches( $row['speeches'], $shared ) );
		return $out;
	}

	/**
	 * Latest recommendation: next step and tips.
	 *
	 * @param array $s         Summary.
	 * @param bool  $as_mentor Mentor view.
	 * @param bool  $shared    Whether this viewer may see feedback.
	 * @return string
	 */
	private static function recommendation( $s, $as_mentor, $shared ) {
		$r    = $s['recommendation'];
		$body = '<p class="tmmt-next-step">' . esc_html( TMMT_Recommend_Text::next_step( $r['next'] ) ) . '</p>';
		if ( ! empty( $r['next']['resource'] ) ) {
			$body .= self::resource( $r['next']['resource'] );
		}
		// Praise and tips come from ratings, filler counts and timing: a mentor needs the mentee's consent.
		foreach ( $shared ? $r['praise'] : array() as $p ) {
			$body .= '<p>' . esc_html( TMMT_Recommend_Text::praise( $p ) ) . '</p>';
		}
		foreach ( $shared ? $r['tips'] : array() as $tip ) {
			$body .= '<p>' . esc_html( TMMT_Recommend_Text::tip( $tip ) ) . '</p>' . ( $tip['resource'] ? self::resource( $tip['resource'] ) : '' );
		}
		return self::section( 'tmmt-next-' . sanitize_key( $s['tm_id'] ), $as_mentor ? __( 'Next step', 'tm-meeting-tools' ) : __( 'Your next step', 'tm-meeting-tools' ), $body );
	}

	/**
	 * A resource link: title + note.
	 *
	 * @param array $r Resource.
	 * @return string
	 */
	public static function resource( $r ) {
		return '<p class="tmmt-resource"><a class="tmmt-link" href="' . esc_url( $r['link'] ) . '">' . esc_html( $r['title'] ) . '</a>' . ( '' !== $r['note'] ? ' <span class="tmmt-muted">(' . esc_html( $r['note'] ) . ')</span>' : '' ) . '</p>';
	}
}
