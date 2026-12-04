<?php
/**
 * Renders the progress page (plan section 2): the heading with the settings gear, then one page with
 * everything, the path dropdown first. Mentors find their mentees at the bottom and open one at a time;
 * WP feedback (ratings, notes, filler words) only when that mentee consented.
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
	 * @param array $viewer Member.
	 * @param array $q      tab, path, meeting, mentee.
	 * @return string
	 */
	public static function page( $viewer, $q ) {
		$mentees = TMMT_Progress_Page::mentees( $viewer );
		$open = 'mentees' === $q['tab'] && wp_list_filter( $mentees, array( 'tm_id' => (string) $q['mentee'] ) );
		// With a mentee open, path and meeting in the address are about them, not the viewer.
		$path     = $open ? '' : $q['path'];
		$settings = TMMT_Progress_Forms::settings( $viewer, (bool) $mentees, self::selected_path( self::summary( $viewer['tm_id'] ), $path ) );
		$out      = self::title_row( (bool) $mentees ) . self::dialog( 'tmmt-settings', __( 'Settings', 'tm-meeting-tools' ), $settings );
		if ( $mentees ) {
			$body = TMMT_Progress_Mentees::render( $viewer, $mentees, $q ) . '<form method="dialog" class="tmmt-actions"><button type="submit" class="tmmt-btn">' . esc_html__( 'Close', 'tm-meeting-tools' ) . '</button></form>';
			// Closing a dialog that the address opened goes back to the plain page.
			$attrs = $open ? ' data-tmmt-open data-tmmt-home="' . esc_url( TMMT_Progress_Mentees::home() ) . '"' : '';
			$out  .= self::dialog( 'tmmt-mentees', _n( 'Your mentee', 'Your mentees', count( $mentees ), 'tm-meeting-tools' ), $body, 'tmmt-dialog-wide', $attrs );
		}
		$out .= '<div class="tmmt-progress-body" id="tmmt-tab">' . self::overview( $viewer, $viewer, $path, array(), $open ? 0 : $q['meeting'] );
		return $out . '</div>';
	}

	/**
	 * The page heading with the settings gear (and for mentors the mentee button) on its right. Drawn here instead of the theme's title
	 * (hidden by TMMT_Progress_Page::hide_theme_title) so both sit on one line.
	 *
	 * @param bool $is_mentor Has mentees.
	 * @return string
	 */
	private static function title_row( $is_mentor ) {
		$gear = '<svg aria-hidden="true" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1.03 1.56V21a2 2 0 1 1-4 0v-.09A1.7 1.7 0 0 0 9 19.4a1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.56-1.03H3a2 2 0 1 1 0-4h.09A1.7 1.7 0 0 0 4.6 9a1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1.03-1.56V3a2 2 0 1 1 4 0v.09A1.7 1.7 0 0 0 15 4.6a1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.7 1.7 0 0 0 19.4 9a1.7 1.7 0 0 0 1.56 1.03H21a2 2 0 1 1 0 4h-.09A1.7 1.7 0 0 0 19.4 15z"/></svg>';
		$button = static fn( $dialog, $label, $icon ) => '<button type="button" class="tmmt-gear" data-tmmt-dialog="' . esc_attr( $dialog ) . '" aria-haspopup="dialog" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">' . $icon . '</button>';
		$people = '<svg aria-hidden="true" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>';
		$out    = '<div class="tmmt-title-row"><h1 class="tmmt-title">' . esc_html__( 'Progress overview', 'tm-meeting-tools' ) . '</h1><div class="tmmt-title-buttons">';
		$out   .= $is_mentor ? $button( 'tmmt-mentees', __( 'Your mentees', 'tm-meeting-tools' ), $people ) : '';
		return $out . $button( 'tmmt-settings', __( 'Settings', 'tm-meeting-tools' ), $gear ) . '</div></div>';
	}

	/**
	 * A dialog with a heading; opened by a button with data-tmmt-dialog="<id>".
	 *
	 * @param string $id    Dialog ID.
	 * @param string $title Heading.
	 * @param string $body  HTML.
	 * @param string $class Extra class.
	 * @param string $attrs Extra attributes, already escaped.
	 * @return string
	 */
	public static function dialog( $id, $title, $body, $class = '', $attrs = '' ) {
		return '<dialog class="tmmt-dialog-box ' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-h"' . $attrs . '><h3 class="tmmt-h3" id="' . esc_attr( $id ) . '-h">' . esc_html( $title ) . '</h3>' . $body . '</dialog>';
	}

	/**
	 * Stored summary, calculated once when missing.
	 *
	 * @param string $tm_id Member.
	 * @return array
	 */
	public static function summary( $tm_id ) {
		$s = TMMT_Summary::get( $tm_id );
		return $s ? $s : TMMT_Summary::rebuild( $tm_id );
	}

	/**
	 * A section with a heading.
	 *
	 * @param string $id    Anchor.
	 * @param string $title Heading.
	 * @param string $body  HTML.
	 * @param string $class Extra class.
	 * @param string $aside HTML in the top right corner, next to the heading.
	 * @return string
	 */
	public static function section( $id, $title, $body, $class = '', $aside = '' ) {
		$head = '<h3 class="tmmt-h3" id="' . esc_attr( $id ) . '-h">' . esc_html( $title ) . '</h3>';
		if ( '' !== $aside ) {
			$head = '<div class="tmmt-card-head">' . $head . $aside . '</div>';
		}
		return '<section class="tmmt-card ' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-h">' . $head . $body . '</section>';
	}

	/**
	 * Green / amber / red / done as a labelled pill (never color alone).
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_pill( $status ) {
		$labels = array(
			'green' => __( 'On track', 'tm-meeting-tools' ),
			'amber' => __( 'Needs a push', 'tm-meeting-tools' ),
			'red'   => __( 'Off track', 'tm-meeting-tools' ),
			'done'  => __( 'Done', 'tm-meeting-tools' ),
		);
		return isset( $labels[ $status ] ) ? '<span class="tmmt-pill tmmt-pill-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ) . '</span>' : '';
	}

	/**
	 * The path selected for a member: the requested one when it is theirs, else the default (latest speech).
	 *
	 * @param array  $s    Summary.
	 * @param string $path Requested path.
	 * @return string '' when the member has no path yet.
	 */
	public static function selected_path( $s, $path ) {
		if ( '' !== $path && in_array( $path, array_column( $s['paths'], 'id' ), true ) ) {
			return $path;
		}
		return (string) $s['default_path'];
	}

	/**
	 * Summary row of a path; an empty one for a path without speeches, goal or survey yet.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path.
	 * @return array path, name, progress, speeches, goal, goal_eval, survey.
	 */
	public static function path_row( $tm_id, $path_id ) {
		$row = TMMT_Summary::get( $tm_id, $path_id );
		return $row ? $row : array(
			'path'      => $path_id,
			'name'      => TMMT_Pathways::paths()[ $path_id ],
			'progress'  => TMMT_Path_Progress::calculate( $path_id, array() ),
			'speeches'  => array(),
			'goal'      => null,
			'goal_eval' => null,
			'survey'    => array(),
		);
	}

	/**
	 * A GET form to a page link: the link's query args become hidden fields (a GET form drops the query
	 * part of its action).
	 *
	 * @param string $url Link.
	 * @param string $class Class.
	 * @return string Opening tag + hidden fields.
	 */
	public static function get_form( $url, $class ) {
		$parts = wp_parse_url( $url );
		$args  = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $args );
		}
		$out = '<form method="get" class="' . esc_attr( $class ) . '" action="' . esc_url( strtok( $url, '?' ) ) . '">';
		foreach ( $args as $k => $v ) {
			$out .= is_string( $v ) ? '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">' : '';
		}
		return $out;
	}

	/**
	 * The path dropdown: only the paths the member has (speeches, a goal or a survey there).
	 *
	 * @param array  $member Member shown.
	 * @param array  $s      Their summary.
	 * @param string $path   Selected path ('' = none yet).
	 * @param array  $args   Link args of the current view (tab, mentee).
	 * @return string
	 */
	public static function path_bar( $member, $s, $path, $args ) {
		$mine = array_column( $s['paths'], 'name', 'id' );
		if ( ! $mine ) {
			return '';
		}
		$id   = 'tmmt-path-' . sanitize_key( $member['tm_id'] );
		$out  = self::get_form( TMMT_Progress_Page::link( array_merge( $args, array( 'path' => '' ) ) ), 'tmmt-path-form' );
		$out .= '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Pathways path', 'tm-meeting-tools' ) . '</label><select class="tmmt-input" id="' . esc_attr( $id ) . '" name="path">';
		foreach ( $mine as $pid => $name ) {
			$out .= '<option value="' . esc_attr( $pid ) . '"' . selected( $path, $pid, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return $out . '</select><noscript><button type="submit" class="tmmt-btn tmmt-btn-small">' . esc_html__( 'Show', 'tm-meeting-tools' ) . '</button></noscript></form>';
	}

	/**
	 * Everything on one page, the path dropdown first. Used for the own page and for a mentee (a mentor
	 * may change the mentee's goal, and sees no survey answers).
	 *
	 * @param array  $viewer  Member viewing.
	 * @param array  $member  Member shown.
	 * @param string $path    Requested path.
	 * @param array  $args    Link args of the current view.
	 * @param int    $meeting Meeting that starts open, 0 = none.
	 * @return string
	 */
	public static function overview( $viewer, $member, $path, $args, $meeting = 0 ) {
		$s         = self::summary( $member['tm_id'] );
		$as_mentor = $viewer['tm_id'] !== $member['tm_id'];
		$shared    = ! $as_mentor || $member['consent_feedback'];
		$path      = self::selected_path( $s, $path );
		$out       = self::path_bar( $member, $s, $path, $args );
		$key       = sanitize_key( $member['tm_id'] );
		$row       = '' !== $path ? self::path_row( $member['tm_id'], $path ) : null;
		if ( ! $row ) {
			$out .= self::section( 'tmmt-goal-' . $key, __( 'Goal', 'tm-meeting-tools' ), '<p class="tmmt-muted">' . esc_html( $as_mentor ? __( 'No Pathways path yet.', 'tm-meeting-tools' ) : __( 'We don\'t know your Pathways path yet. Tell us in the survey to see your progress and set a goal.', 'tm-meeting-tools' ) ) . '</p>' . ( $as_mentor ? '' : '<p class="tmmt-actions"><a class="tmmt-btn tmmt-btn--primary" href="' . esc_url( TMMT_Progress_Page::link( array( 'survey' => '1' ) ) ) . '">' . esc_html__( 'Open the survey', 'tm-meeting-tools' ) . '</a></p>' ) );
		} else {
			$goal   = $row['goal'];
			/* translators: %s: the goal, e.g. "Complete Level 2". */
			$title  = $goal ? sprintf( __( 'Goal: %s', 'tm-meeting-tools' ), TMMT_Goals::title( $goal ) ) : __( 'Goal', 'tm-meeting-tools' );
			$body   = self::goal_summary( $row, false );
			if ( ! $as_mentor && $goal && 'contest' === $goal['goal_type'] && 'done' !== $goal['status'] ) {
				$body .= '<div class="tmmt-actions">' . TMMT_Progress_Forms::open( 'goal_done', $viewer, array( 'path' => $path ), 'tmmt-inline' ) . '<button type="submit" class="tmmt-btn">' . esc_html__( 'Mark as done', 'tm-meeting-tools' ) . '</button></form></div>';
			}
			$body .= TMMT_Progress_Sections::level( $row['progress'] );
			// Top right corner: the change button, the current level's bar below it.
			$aside = TMMT_Progress_Forms::goal( $viewer, $path, $goal, $as_mentor ? $member['tm_id'] : '' ) . TMMT_Progress_Charts::levels( $row['progress'] );
			$out  .= self::section( 'tmmt-goal-' . $key, $title, $body, '', '<div class="tmmt-card-aside">' . $aside . '</div>' );
		}
		$out .= self::recommendation( $s, $as_mentor, $shared );
		if ( $row ) {
			$out .= self::section( 'tmmt-speeches-' . $key, __( 'Speeches in this path', 'tm-meeting-tools' ), TMMT_Progress_Sections::speeches( $row['speeches'], $args ) );
		}
		$out .= TMMT_Progress_Meetings::render( $viewer, $member, $meeting, $args );
		$out .= '<div class="tmmt-grid">';
		$out .= self::section( 'tmmt-activity-' . $key, __( 'Speeches and roles per month', 'tm-meeting-tools' ), TMMT_Progress_Charts::activity( $member['tm_id'] ) );
		$out .= self::section( 'tmmt-ratings-' . $key, __( 'Speech ratings over time', 'tm-meeting-tools' ), $shared ? TMMT_Progress_Charts::ratings( $member['tm_id'] ) : self::not_shared() );
		$out .= self::section( 'tmmt-fillers-' . $key, __( 'Filler words per minute', 'tm-meeting-tools' ), $shared ? TMMT_Filler_Chart::render( $s['fillers'] ) : self::not_shared() );
		$out .= TMMT_Progress_Sections::attendance( $s );
		return $out . '</div>' . TMMT_Progress_Sections::roles( $s );
	}

	/**
	 * Goal, deadline, status, what is left.
	 *
	 * @param array $row        Path summary.
	 * @param bool  $with_title False when the card heading already names the goal.
	 * @return string
	 */
	public static function goal_summary( $row, $with_title = true ) {
		$goal = $row['goal'];
		if ( ! $goal ) {
			return '<p class="tmmt-muted">' . esc_html__( 'No goal for this path yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$eval = $row['goal_eval'];
		$date = TMMT_Recommend_Text::date( $goal['deadline'] );
		$body = '<p class="tmmt-goal">' . ( $with_title ? '<strong>' . esc_html( TMMT_Goals::title( $goal ) ) . '</strong> ' : '' );
		/* translators: %s: date. */
		$by    = $with_title ? __( 'by %s', 'tm-meeting-tools' ) : __( 'By %s', 'tm-meeting-tools' );
		$body .= '<span class="tmmt-muted">' . esc_html( sprintf( $by, $date ) ) . '</span> ' . self::status_pill( $goal['status'] ) . '</p>';
		if ( $eval && $eval['left'] ) {
			/* translators: %d: number of projects or speeches. */
			$line  = sprintf( _n( '%d left', '%d left', (int) $eval['left'], 'tm-meeting-tools' ), (int) $eval['left'] );
			$pace  = TMMT_Goals::pace_text( $eval );
			$body .= '<p>' . esc_html( $line . ( '' !== $pace ? ', ' . $pace . ' ' . __( 'needed', 'tm-meeting-tools' ) : '' ) ) . '</p>';
		}
		if ( '' !== $goal['notes'] ) {
			$body .= '<p class="tmmt-notes">' . esc_html( $goal['notes'] ) . '</p>';
		}
		if ( 'mentor' === $goal['set_by'] ) {
			$body .= '<p class="tmmt-muted">' . esc_html__( 'Set by the mentor.', 'tm-meeting-tools' ) . '</p>';
		}
		return $body;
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
		return self::section( 'tmmt-next-' . sanitize_key( $s['tm_id'] ), $as_mentor ? __( 'Next step', 'tm-meeting-tools' ) : __( 'Your next step', 'tm-meeting-tools' ), $body, 'tmmt-card-accent' );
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
