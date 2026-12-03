<?php
/**
 * The forward-looking part of the recap e-mail: tips (one per rating source) with a resource, praise, the
 * next role or speech with the Base Camp reminder, the "Yes, take this role" button and goal progress.
 * Texts come from TMMT_Recommend_Text (templates, no LLM), data from the member summary.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recap: tips, next step, goal.
 */
class TMMT_Recap_Next {

	/** Next-step actions that book one easy-Speak role slot. */
	const BOOKABLE = array( 'role_slot', 'speech_slot', 'evaluator_role' );

	/**
	 * Tips, praise and the next step. Tips and praise are about the latest talk, so they only show when the
	 * member talked at this meeting (a role-only recap gets just the next step).
	 *
	 * @param array   $rec      Recommendation (TMMT_Recommend::run()).
	 * @param bool    $talked   Spoke at this meeting (speech, Table Topics).
	 * @param array[] $speeches Speech items of this meeting.
	 * @param array   $meeting  Meeting.
	 * @param array   $sent     topics, resources: filled with what this recap recommends.
	 * @return string
	 */
	public static function tips( $rec, $talked, $speeches, $meeting, &$sent ) {
		$lines = array();
		if ( $talked ) {
			foreach ( $rec['tips'] as $tip ) {
				$line = esc_html( TMMT_Recommend_Text::tip( $tip ) );
				if ( ! empty( $tip['resource'] ) ) {
					$line                .= ' &rarr; ' . TMMT_Mail_Html::resource( $tip['resource'] );
					$sent['resources'][] = (int) $tip['resource']['id'];
				}
				$sent['topics'][] = (string) $tip['topic'];
				$lines[]          = $line;
			}
			foreach ( $rec['praise'] as $p ) {
				$lines[] = esc_html( TMMT_Recommend_Text::praise( $p ) );
			}
		}
		$out  = $lines ? TMMT_Mail_Html::h( __( 'Tips for next time', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::ul( $lines ) : '';
		$next = $rec['next'];
		$text = esc_html( TMMT_Recommend_Text::next_step( $next ) );
		if ( ! empty( $next['resource'] ) && ! in_array( (int) $next['resource']['id'], $sent['resources'], true ) ) {
			$text               .= ' ' . TMMT_Mail_Html::resource( $next['resource'] );
			$sent['resources'][] = (int) $next['resource']['id'];
		}
		$out .= TMMT_Mail_Html::h( __( 'Your next step', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::p_html( $text );
		if ( $speeches ) {
			// Base Camp is TI's own system; the club can't tick projects off there, the member has to.
			$base = esc_html__( 'Mark this project complete in Base Camp.', 'tm-meeting-tools' );
			$lvl  = $rec['base_camp_level'];
			if ( $lvl && $lvl['completed_on'] === $meeting['date'] ) {
				$base .= ' ' . esc_html( TMMT_Recommend_Text::base_camp( $lvl['level'] ) );
			}
			$out .= TMMT_Mail_Html::p_html( $base );
		}
		return $out;
	}

	/**
	 * "Yes, give me the speech slot on 13 Jan": only for a bookable open slot, for members with the
	 * take_role flag (off → no button), and only while the meeting hasn't started.
	 *
	 * @param string $tm_id Member.
	 * @param array  $next  Next step.
	 * @return string
	 */
	public static function take_button( $tm_id, $next ) {
		if ( empty( $next['slot']['es_role_item_id'] ) || ! in_array( $next['action'], self::BOOKABLE, true ) || ! tmmt_member_has_flag( $tm_id, 'take_role' ) ) {
			return '';
		}
		$code = TMMT_Take_Role::create( $tm_id, $next['slot'] );
		if ( is_wp_error( $code ) ) {
			return '';
		}
		$on = TMMT_Recommend_Text::date( $next['slot']['date'] );
		/* translators: %s: date. */
		$label = 'speech_slot' === $next['action'] ? sprintf( __( 'Yes, give me the speech slot on %s', 'tm-meeting-tools' ), $on )
			/* translators: 1: role, 2: date. */
			: sprintf( __( 'Yes, I\'ll be %1$s on %2$s', 'tm-meeting-tools' ), TMMT_Role_Ladder::label( $next['slot']['role'] ), $on );
		return TMMT_Mail_Html::button( TMMT_Take_Role::url( $code ), $label );
	}

	/**
	 * Where the member stands with the goal of their main path.
	 *
	 * @param string $tm_id   Member.
	 * @param array  $summary Member summary.
	 * @return string
	 */
	public static function goal_progress( $tm_id, $summary ) {
		$path = ! empty( $summary['recommendation']['path'] ) ? $summary['recommendation']['path'] : $summary['default_path'];
		$row  = $path ? TMMT_Summary::get( $tm_id, $path ) : null;
		if ( ! $row || empty( $row['goal'] ) || empty( $row['goal_eval']['status'] ) ) {
			return '';
		}
		$text = self::goal_text( $row['goal'], $row['goal_eval'] );
		return '' !== $text ? TMMT_Mail_Html::h( __( 'Your goal', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::p( $text ) : '';
	}

	/**
	 * "Complete Level 2 by 31 Mar".
	 *
	 * @param array $goal Goal.
	 * @return string
	 */
	public static function goal_name( $goal ) {
		$title = TMMT_Goals::title( $goal );
		/* translators: 1: goal, 2: deadline. */
		return $goal['deadline'] ? sprintf( __( '%1$s by %2$s', 'tm-meeting-tools' ), $title, wp_date( 'j M Y', strtotime( $goal['deadline'] . ' 12:00:00' ) ) ) : $title;
	}

	/**
	 * "2 projects left" for a goal type.
	 *
	 * @param array $goal Goal.
	 * @param int   $left Left.
	 * @return string
	 */
	public static function left_text( $goal, $left ) {
		if ( 'speeches' === $goal['goal_type'] || 'event' === $goal['goal_type'] ) {
			/* translators: %d: speeches left. */
			return sprintf( _n( '%d speech left', '%d speeches left', $left, 'tm-meeting-tools' ), $left );
		}
		/* translators: %d: projects left. */
		return sprintf( _n( '%d project left', '%d projects left', $left, 'tm-meeting-tools' ), $left );
	}

	/**
	 * One sentence on a goal's status.
	 *
	 * @param array $goal Goal.
	 * @param array $eval TMMT_Goals::evaluate() result.
	 * @return string
	 */
	public static function goal_text( $goal, $eval ) {
		$name = self::goal_name( $goal );
		$left = null !== $eval['left'] && $eval['left'] > 0 && 'first_role' !== $goal['goal_type'] ? self::left_text( $goal, (int) $eval['left'] ) : '';
		$pace = TMMT_Goals::pace_text( $eval );
		switch ( $eval['status'] ) {
			case 'done':
				/* translators: %s: goal. */
				return sprintf( __( 'You reached your goal "%s". Time to set the next one!', 'tm-meeting-tools' ), $name );
			case 'green':
				/* translators: %s: goal. */
				$text = sprintf( __( 'You\'re on track for "%s".', 'tm-meeting-tools' ), $name );
				break;
			case 'amber':
				/* translators: %s: goal. */
				$text = sprintf( __( 'You\'re a little behind on "%s".', 'tm-meeting-tools' ), $name );
				break;
			case 'red':
				/* translators: %s: goal. */
				$text = sprintf( __( '"%s" is hard to reach now – talk to your mentor or change the goal.', 'tm-meeting-tools' ), $name );
				break;
			default:
				return '';
		}
		$extra = array_filter( array( $left, '' !== $pace ? sprintf( /* translators: %s: e.g. "1 speech every 3 weeks". */ __( '%s needed', 'tm-meeting-tools' ), $pace ) : '' ) );
		return $text . ( $extra ? ' ' . ucfirst( implode( ', ', $extra ) ) . '.' : '' );
	}
}
