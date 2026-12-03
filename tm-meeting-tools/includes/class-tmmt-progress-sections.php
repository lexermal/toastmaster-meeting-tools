<?php
/**
 * Sections of the progress page: level and projects, the speeches of a path (each linking to its
 * meeting, where timing and feedback are shown), roles held and attendance.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page sections.
 */
class TMMT_Progress_Sections {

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
	 * Current level, projects done, the next project; every level folded below.
	 *
	 * @param array $p Path progress.
	 * @return string
	 */
	public static function level( $p ) {
		$out = '';
		if ( null === $p['current_level'] ) {
			$out .= '<p><strong>' . esc_html__( 'All five levels: speeches given.', 'tm-meeting-tools' ) . '</strong></p>';
		} else {
			$slots = $p['levels'][ $p['current_level'] ]['slots'];
			$done  = count( array_filter( array_column( $slots, 'done' ) ) );
			/* translators: 1: level, 2: projects done, 3: projects in the level. */
			$out .= '<p><strong>' . esc_html( sprintf( __( 'Level %1$d: %2$d of %3$d projects done', 'tm-meeting-tools' ), $p['current_level'], $done, count( $slots ) ) ) . '</strong></p>';
			$out .= '<progress class="tmmt-bar" max="' . count( $slots ) . '" value="' . $done . '"></progress>';
			if ( $p['next'] ) {
				$kinds = array(
					TMMT_Pathways::SPEECH_EVALUATE => __( 'a speech, then evaluating someone else', 'tm-meeting-tools' ),
					TMMT_Pathways::EDUCATION       => __( 'an education slot (5 to 10 min presentation)', 'tm-meeting-tools' ),
					TMMT_Pathways::OUTSIDE         => __( 'done outside the meeting, so talk to your mentor or the VPE', 'tm-meeting-tools' ),
				);
				/* translators: %s: project. */
				$out .= '<p>' . esc_html( sprintf( __( 'Next project: %s', 'tm-meeting-tools' ), TMMT_Recommend_Text::project( $p['next'] ) ) );
				$out .= isset( $kinds[ $p['next']['kind'] ] ) ? ' <span class="tmmt-muted">(' . esc_html( $kinds[ $p['next']['kind'] ] ) . ')</span>' : '';
				$out .= '</p>';
			}
		}
		// Base Camp is not synced: remind about the highest level with all speeches given.
		$complete = 0;
		foreach ( $p['levels'] as $level => $l ) {
			$complete = $l['complete'] ? $level : $complete;
		}
		if ( $complete ) {
			$out .= '<p class="tmmt-hint">' . esc_html( TMMT_Recommend_Text::base_camp( $complete ) ) . '</p>';
		}
		$out .= '<details class="tmmt-fold"><summary>' . esc_html__( 'All levels', 'tm-meeting-tools' ) . '</summary>';
		foreach ( $p['levels'] as $level => $l ) {
			/* translators: %d: level. */
			$out .= '<h4 class="tmmt-h4">' . esc_html( sprintf( __( 'Level %d', 'tm-meeting-tools' ), $level ) ) . '</h4><ul class="tmmt-projects">';
			foreach ( $l['slots'] as $slot ) {
				$name = $slot['name'] ? $slot['name'] : __( 'Elective of your choice', 'tm-meeting-tools' );
				if ( $slot['parts'] > 1 ) {
					/* translators: 1: project, 2: parts done, 3: parts. */
					$name = sprintf( __( '%1$s (%2$d of %3$d parts)', 'tm-meeting-tools' ), $name, count( $slot['parts_done'] ), $slot['parts'] );
				}
				$out .= '<li class="' . ( $slot['done'] ? 'tmmt-done' : '' ) . '"><span class="tmmt-check-mark" aria-hidden="true">' . ( $slot['done'] ? '✓' : '○' ) . '</span> ' . esc_html( $name ) . ( $slot['done'] ? '<span class="screen-reader-text"> ' . esc_html__( '(done)', 'tm-meeting-tools' ) . '</span>' : '' ) . '</li>';
			}
			$out .= '</ul>';
		}
		$out .= '<p class="tmmt-muted">' . esc_html__( 'Speeches given at our meetings. Base Camp completion is tracked by Toastmasters International.', 'tm-meeting-tools' ) . '</p>';
		return $out . '</details>';
	}

	/**
	 * Timing of a talk against its window.
	 *
	 * @param int|null    $duration Seconds.
	 * @param int|null    $green    Green.
	 * @param int|null    $red      Red.
	 * @param string|null $verdict  within|under|over.
	 * @return string
	 */
	public static function timing( $duration, $green, $red, $verdict ) {
		if ( ! $duration ) {
			return '';
		}
		$labels = array(
			'within' => __( 'on time', 'tm-meeting-tools' ),
			'under'  => __( 'under time', 'tm-meeting-tools' ),
			'over'   => __( 'over time', 'tm-meeting-tools' ),
		);
		$text = tmmt_format_time( $duration );
		if ( $green && $red ) {
			/* translators: 1: green time, 2: red time. */
			$text .= ' ' . sprintf( __( '(green %1$s, red %2$s)', 'tm-meeting-tools' ), tmmt_format_time( $green ), tmmt_format_time( $red ) );
		}
		return '<span class="tmmt-timing tmmt-timing-' . esc_attr( (string) $verdict ) . '">' . esc_html( $text . ( $verdict && isset( $labels[ $verdict ] ) ? ' · ' . $labels[ $verdict ] : '' ) ) . '</span>';
	}

	/**
	 * The speeches of a path, newest first, each linking to its meeting (timing and feedback are shown
	 * there, per meeting).
	 *
	 * @param array[] $speeches Path speeches.
	 * @param array   $args     Link args of the meetings view.
	 * @return string
	 */
	public static function speeches( $speeches, $args ) {
		if ( ! $speeches ) {
			return '<p class="tmmt-muted">' . esc_html__( 'No speeches in this path yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$out = '<ol class="tmmt-speeches">';
		foreach ( $speeches as $sp ) {
			$project = $sp['project'] . ( $sp['part'] ? ', ' . $sp['part'] : '' );
			$title   = '' !== $sp['title'] ? $sp['title'] : $project;
			$link    = '<a class="tmmt-link" href="' . esc_url( TMMT_Progress_Page::link( $args + array( 'meeting' => $sp['meeting_id'] ) ) ) . '">' . esc_html( $title ) . '</a>';
			$out    .= '<li class="tmmt-speech"><p class="tmmt-speech-head"><span class="tmmt-muted">' . esc_html( TMMT_Recommend_Text::date( $sp['date'] ) ) . '</span> <strong>' . $link . '</strong></p>';
			/* translators: %d: level. */
			$out .= '<p class="tmmt-muted">' . esc_html( $project . ( $sp['level'] ? ' · ' . sprintf( __( 'Level %d', 'tm-meeting-tools' ), $sp['level'] ) : '' ) ) . '</p></li>';
		}
		return $out . '</ol>';
	}

	/**
	 * Roles held with "last time: N days ago", and roles coming up.
	 *
	 * @param array $s Summary.
	 * @return string
	 */
	public static function roles( $s ) {
		$out = '';
		if ( $s['roles'] ) {
			$out .= '<ul class="tmmt-list">';
			foreach ( $s['roles'] as $r ) {
				/* translators: %d: times. */
				$times = sprintf( _n( '%d time', '%d times', $r['count'], 'tm-meeting-tools' ), $r['count'] );
				/* translators: %d: days. */
				$ago  = sprintf( _n( 'last time: %d day ago', 'last time: %d days ago', $r['days_since'], 'tm-meeting-tools' ), $r['days_since'] );
				$out .= '<li class="tmmt-row"><span>' . esc_html( $r['label'] ) . '</span><span class="tmmt-muted">' . esc_html( $times . ' · ' . $ago ) . '</span></li>';
			}
			$out .= '</ul>';
		} else {
			$out .= '<p class="tmmt-muted">' . esc_html__( 'No roles yet.', 'tm-meeting-tools' ) . '</p>';
		}
		if ( $s['upcoming_roles'] ) {
			$out .= '<p><strong>' . esc_html__( 'Coming up:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( implode( ', ', array_map( static fn( $u ) => $u['label'] . ' (' . TMMT_Recommend_Text::date( $u['date'] ) . ')', $s['upcoming_roles'] ) ) ) . '</p>';
		}
		return self::section( 'tmmt-roles-' . sanitize_key( $s['tm_id'] ), __( 'Roles', 'tm-meeting-tools' ), $out );
	}

	/**
	 * Attendance at the last 8 meetings.
	 *
	 * @param array $s Summary.
	 * @return string
	 */
	public static function attendance( $s ) {
		if ( ! $s['attendance'] ) {
			return '';
		}
		$list = array_reverse( $s['attendance'] );
		/* translators: 1: meetings attended, 2: meetings. */
		$body = '<p>' . esc_html( sprintf( __( '%1$d of the last %2$d meetings', 'tm-meeting-tools' ), $s['attended_last'], count( $list ) ) ) . '</p><ol class="tmmt-attendance">';
		foreach ( $list as $a ) {
			$label = TMMT_Recommend_Text::date( $a['date'] ) . ': ' . ( $a['attended'] ? __( 'there', 'tm-meeting-tools' ) : __( 'not there', 'tm-meeting-tools' ) );
			$body .= '<li class="' . ( $a['attended'] ? 'tmmt-att-yes' : 'tmmt-att-no' ) . '" title="' . esc_attr( $label ) . '"><span class="screen-reader-text">' . esc_html( $label ) . '</span><span aria-hidden="true">' . esc_html( wp_date( 'j/n', strtotime( $a['date'] . ' 12:00' ) ) ) . '</span></li>';
		}
		return self::section( 'tmmt-att-' . sanitize_key( $s['tm_id'] ), __( 'Attendance', 'tm-meeting-tools' ), $body . '</ol>' );
	}
}
