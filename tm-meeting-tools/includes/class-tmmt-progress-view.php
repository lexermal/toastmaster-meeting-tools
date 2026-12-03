<?php
/**
 * Renders the progress page (plan section 2): a header that says who is who (you, your mentor, your
 * mentees), tabs (Overview, Meetings, Goals & wishes, Busy periods, Settings, and My mentees for mentors)
 * and the selected tab. The path dropdown sits on top of the path-specific tabs. A mentor opens one mentee
 * at a time; WP feedback (ratings, notes, filler words) only when that mentee consented.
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
		$tab     = 'mentees' === $q['tab'] && ! $mentees ? 'overview' : $q['tab'];
		$out     = self::header( $viewer, $mentees ) . self::nav( $tab, (bool) $mentees );
		$out    .= '<div class="tmmt-progress-body" id="tmmt-tab">';
		switch ( $tab ) {
			case 'meetings':
				$out .= TMMT_Progress_Meetings::render( $viewer, $viewer, $q['meeting'], array( 'tab' => 'meetings' ) );
				break;
			case 'goals':
				$out .= self::goals( $viewer, $q['path'] );
				break;
			case 'busy':
				$out .= self::section( 'tmmt-busy', __( 'Busy periods', 'tm-meeting-tools' ), '<p class="tmmt-muted">' . esc_html__( 'While you are busy, we don\'t suggest roles or speeches to you.', 'tm-meeting-tools' ) . '</p>' . TMMT_Progress_Forms::busy( $viewer ) );
				break;
			case 'settings':
				$out .= self::section( 'tmmt-settings', __( 'Settings', 'tm-meeting-tools' ), TMMT_Progress_Forms::settings( $viewer, (bool) $mentees ) );
				break;
			case 'mentees':
				$out .= TMMT_Progress_Mentees::render( $viewer, $mentees, $q );
				break;
			default:
				$out .= self::overview( $viewer, $viewer, $q['path'], array( 'tab' => 'overview' ) );
		}
		return $out . '</div>';
	}

	/**
	 * Greeting and who is who: the member, their mentor, their mentees.
	 *
	 * @param array   $viewer  Member.
	 * @param array[] $mentees Mentees.
	 * @return string
	 */
	private static function header( $viewer, $mentees ) {
		$mentor = TMMT_Progress_Page::member( $viewer['mentor_tm_id'] );
		$name   = $mentor ? $mentor['name'] : (string) $viewer['mentor_name'];
		/* translators: %s: first name. */
		$out  = '<header class="tmmt-who"><h2 class="tmmt-h">' . esc_html( sprintf( __( 'Hi %s!', 'tm-meeting-tools' ), strtok( $viewer['name'], ' ' ) ) ) . '</h2>';
		$out .= '<dl class="tmmt-people"><div class="tmmt-person"><dt>' . esc_html__( 'You', 'tm-meeting-tools' ) . '</dt><dd>' . esc_html( $viewer['name'] ) . '</dd></div>';
		$out .= '<div class="tmmt-person"><dt>' . esc_html__( 'Your mentor', 'tm-meeting-tools' ) . '</dt><dd>' . ( '' !== $name ? esc_html( $name ) : '<span class="tmmt-muted">' . esc_html__( 'None yet. The VPE assigns mentors.', 'tm-meeting-tools' ) . '</span>' ) . '</dd></div>';
		if ( $mentees ) {
			$links = array_map( static fn( $m ) => '<a class="tmmt-link" href="' . esc_url( TMMT_Progress_Page::link( array( 'tab' => 'mentees', 'mentee' => $m['tm_id'], 'path' => '' ) ) ) . '">' . esc_html( $m['name'] ) . '</a>', $mentees );
			$out  .= '<div class="tmmt-person"><dt>' . esc_html( _n( 'Your mentee', 'Your mentees', count( $mentees ), 'tm-meeting-tools' ) ) . '</dt><dd>' . implode( ', ', $links ) . '</dd></div>';
		}
		return $out . '</dl></header>';
	}

	/**
	 * Tabs as links (they work without JavaScript and can be bookmarked).
	 *
	 * @param string $tab       Current tab.
	 * @param bool   $is_mentor Has mentees.
	 * @return string
	 */
	private static function nav( $tab, $is_mentor ) {
		$tabs = array(
			'overview' => __( 'Overview', 'tm-meeting-tools' ),
			'meetings' => __( 'Meetings', 'tm-meeting-tools' ),
			'goals'    => __( 'Goals & wishes', 'tm-meeting-tools' ),
			'busy'     => __( 'Busy periods', 'tm-meeting-tools' ),
			'settings' => __( 'Settings', 'tm-meeting-tools' ),
		);
		if ( $is_mentor ) {
			$tabs['mentees'] = __( 'My mentees', 'tm-meeting-tools' );
		}
		$out = '<nav class="tmmt-tabs" aria-label="' . esc_attr__( 'Progress page sections', 'tm-meeting-tools' ) . '"><ul>';
		foreach ( $tabs as $key => $label ) {
			$args = array( 'tab' => 'overview' === $key ? '' : $key );
			if ( 'mentees' === $key ) {
				$args['path'] = '';
			}
			$out .= '<li><a href="' . esc_url( TMMT_Progress_Page::link( $args ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return $out . '</ul></nav>';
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
	 * @return string
	 */
	public static function section( $id, $title, $body, $class = '' ) {
		return '<section class="tmmt-card ' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-h"><h3 class="tmmt-h3" id="' . esc_attr( $id ) . '-h">' . esc_html( $title ) . '</h3>' . $body . '</section>';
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
	 * The path selected for a member: the requested one when valid, else the default (latest speech).
	 *
	 * @param array  $s    Summary.
	 * @param string $path Requested path.
	 * @return string '' when the member has no path yet.
	 */
	public static function selected_path( $s, $path ) {
		if ( '' !== $path && isset( TMMT_Pathways::paths()[ $path ] ) && ( ! TMMT_Progress_Page::is_legacy( $path ) || in_array( $path, array_column( $s['paths'], 'id' ), true ) ) ) {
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
	 * The path dropdown: the member's paths first, then the other current paths (to set a goal there).
	 *
	 * @param array  $member Member shown.
	 * @param array  $s      Their summary.
	 * @param string $path   Selected path ('' = none yet).
	 * @param array  $args   Link args of the current view (tab, mentee).
	 * @return string
	 */
	public static function path_bar( $member, $s, $path, $args ) {
		$id   = 'tmmt-path-' . sanitize_key( $member['tm_id'] );
		$mine = array_column( $s['paths'], 'name', 'id' );
		$out  = self::get_form( TMMT_Progress_Page::link( array_merge( $args, array( 'path' => '' ) ) ), 'tmmt-path-form' );
		$out .= '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Pathways path', 'tm-meeting-tools' ) . '</label><select class="tmmt-input" id="' . esc_attr( $id ) . '" name="path">';
		if ( '' === $path ) {
			$out .= '<option value="" selected>' . esc_html__( 'Choose a path', 'tm-meeting-tools' ) . '</option>';
		}
		$opt  = static fn( $pid, $name ) => '<option value="' . esc_attr( $pid ) . '"' . selected( $path, $pid, false ) . '>' . esc_html( $name ) . '</option>';
		$rest = '';
		foreach ( TMMT_Pathways::paths() as $pid => $name ) {
			if ( ! isset( $mine[ $pid ] ) && ! TMMT_Progress_Page::is_legacy( $pid ) ) {
				$rest .= $opt( $pid, $name );
			}
		}
		if ( $mine ) {
			$out .= '<optgroup label="' . esc_attr__( 'Your paths', 'tm-meeting-tools' ) . '">';
			foreach ( $mine as $pid => $name ) {
				$out .= $opt( $pid, $name );
			}
			$out .= '</optgroup><optgroup label="' . esc_attr__( 'Other paths', 'tm-meeting-tools' ) . '">' . $rest . '</optgroup>';
		} else {
			$out .= $rest;
		}
		return $out . '</select><noscript><button type="submit" class="tmmt-btn tmmt-btn-small">' . esc_html__( 'Show', 'tm-meeting-tools' ) . '</button></noscript></form>';
	}

	/**
	 * Overview: goal at a glance, next step, charts, roles and attendance. Used for the own page and for a
	 * mentee (then with the goal form, since a mentor may change the mentee's goal).
	 *
	 * @param array  $viewer Member viewing.
	 * @param array  $member Member shown.
	 * @param string $path   Requested path.
	 * @param array  $args   Link args of the current view.
	 * @return string
	 */
	public static function overview( $viewer, $member, $path, $args ) {
		$s         = self::summary( $member['tm_id'] );
		$as_mentor = $viewer['tm_id'] !== $member['tm_id'];
		$shared    = ! $as_mentor || $member['consent_feedback'];
		$path      = self::selected_path( $s, $path );
		$out       = self::path_bar( $member, $s, $path, $args );
		$key       = sanitize_key( $member['tm_id'] );
		if ( '' === $path ) {
			$out .= self::section( 'tmmt-goal-' . $key, __( 'Goal', 'tm-meeting-tools' ), '<p class="tmmt-muted">' . esc_html( $as_mentor ? __( 'No Pathways path yet.', 'tm-meeting-tools' ) : __( 'Choose your Pathways path above to see your progress and set a goal.', 'tm-meeting-tools' ) ) . '</p>' );
		} else {
			$row  = self::path_row( $member['tm_id'], $path );
			$body = self::goal_summary( $row );
			if ( $as_mentor ) {
				$body .= '<div class="tmmt-actions">' . TMMT_Progress_Forms::goal( $viewer, $path, $row['goal'], $member['tm_id'] ) . '</div>';
			} else {
				$body .= '<p class="tmmt-actions"><a class="tmmt-btn" href="' . esc_url( TMMT_Progress_Page::link( array( 'tab' => 'goals', 'path' => $path ) ) ) . '">' . esc_html( $row['goal'] ? __( 'Change goal', 'tm-meeting-tools' ) : __( 'Set a goal', 'tm-meeting-tools' ) ) . '</a></p>';
			}
			/* translators: %s: path name. */
			$out .= self::section( 'tmmt-goal-' . $key, sprintf( __( 'Goal: %s', 'tm-meeting-tools' ), $row['name'] ), $body );
		}
		$out .= self::recommendation( $s, $as_mentor, $shared );
		if ( '' !== $path ) {
			$out .= self::section( 'tmmt-levels-' . $key, __( 'Path progress', 'tm-meeting-tools' ), TMMT_Progress_Charts::levels( $row['progress'] ) );
		}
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
	 * @param array $row Path summary.
	 * @return string
	 */
	public static function goal_summary( $row ) {
		$goal = $row['goal'];
		if ( ! $goal ) {
			return '<p class="tmmt-muted">' . esc_html__( 'No goal for this path yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$eval = $row['goal_eval'];
		$body = '<p class="tmmt-goal"><strong>' . esc_html( TMMT_Goals::title( $goal ) ) . '</strong>';
		/* translators: %s: date. */
		$body .= ' <span class="tmmt-muted">' . esc_html( sprintf( __( 'by %s', 'tm-meeting-tools' ), TMMT_Recommend_Text::date( $goal['deadline'] ) ) ) . '</span> ' . self::status_pill( $goal['status'] ) . '</p>';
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
	 * Goals & wishes tab: the path's goal with the change form, the survey answers with the only "Redo the
	 * survey" button, level and projects, the speeches given in the path.
	 *
	 * @param array  $viewer Member.
	 * @param string $path   Requested path.
	 * @return string
	 */
	private static function goals( $viewer, $path ) {
		$s    = self::summary( $viewer['tm_id'] );
		$path = self::selected_path( $s, $path );
		$out  = self::path_bar( $viewer, $s, $path, array( 'tab' => 'goals' ) );
		if ( '' !== $path ) {
			$row  = self::path_row( $viewer['tm_id'], $path );
			$goal = $row['goal'];
			$body = self::goal_summary( $row ) . '<div class="tmmt-actions">' . TMMT_Progress_Forms::goal( $viewer, $path, $goal );
			if ( $goal && 'contest' === $goal['goal_type'] && 'done' !== $goal['status'] ) {
				$body .= TMMT_Progress_Forms::open( 'goal_done', $viewer, array( 'path' => $path ), 'tmmt-inline' ) . '<button type="submit" class="tmmt-btn">' . esc_html__( 'Mark as done', 'tm-meeting-tools' ) . '</button></form>';
			}
			/* translators: %s: path name. */
			$out .= self::section( 'tmmt-goal-me', sprintf( __( 'Goal: %s', 'tm-meeting-tools' ), $row['name'] ), $body . '</div>' );
		}
		$out .= self::section( 'tmmt-wishes', __( 'Your wishes', 'tm-meeting-tools' ), TMMT_Progress_Survey::answers( $viewer['tm_id'], $path ) . '<p class="tmmt-actions"><a class="tmmt-btn tmmt-btn--primary" href="' . esc_url( TMMT_Progress_Page::link( array( 'survey' => '' !== $path ? $path : '1' ) ) ) . '">' . esc_html__( 'Redo the survey', 'tm-meeting-tools' ) . '</a></p>' );
		if ( '' !== $path ) {
			$out .= self::section( 'tmmt-level-me', __( 'Level and projects', 'tm-meeting-tools' ), TMMT_Progress_Sections::level( $row['progress'] ) );
			$out .= self::section( 'tmmt-speeches-me', __( 'Speeches in this path', 'tm-meeting-tools' ), TMMT_Progress_Sections::speeches( $row['speeches'], array( 'tab' => 'meetings' ) ) );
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
