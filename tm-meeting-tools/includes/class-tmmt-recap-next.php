<?php
/**
 * The forward-looking part of the recap e-mail: tips (one per rating source) with a resource, and "Your
 * next step": a lead-in from the goal status, ONE recommended role or speech with a "Yes, I'll take it"
 * link, and after a speech the Base Camp reminder. Texts are templates (no LLM), data comes from the member
 * summary.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recap: tips and next step.
 */
class TMMT_Recap_Next {

	/** Next-step actions that book one easy-Speak role slot. */
	const BOOKABLE = array( 'role_slot', 'speech_slot', 'evaluator_role' );

	/** Where members tick off their Pathways projects (TI's own system). */
	const BASE_CAMP_URL = 'https://basecamp.toastmasters.org/';

	/**
	 * Tips about the latest talk, so only when the member talked at this meeting. The Word of the Day and
	 * the filler drop are shown in the language section instead.
	 *
	 * @param array $rec    Recommendation (TMMT_Recommend::run()).
	 * @param bool  $talked Spoke at this meeting (speech, Table Topics).
	 * @param array $sent   topics, resources: filled with what this recap recommends.
	 * @return string
	 */
	public static function tips( $rec, $talked, &$sent ) {
		if ( ! $talked ) {
			return '';
		}
		$lines = array();
		foreach ( $rec['tips'] as $tip ) {
			$line = esc_html( self::tip_text( $tip ) );
			if ( ! empty( $tip['resource'] ) ) {
				$line                .= '<br>' . TMMT_Mail_Html::resource( $tip['resource'] );
				$sent['resources'][] = (int) $tip['resource']['id'];
			}
			$sent['topics'][] = (string) $tip['topic'];
			$lines[]          = $line;
		}
		return $lines ? TMMT_Mail_Html::h( __( 'Tips for next time', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::ul( $lines ) : '';
	}

	/**
	 * What to practise, as said after "recommends practicing".
	 *
	 * @param string $criterion Rating criterion key.
	 * @return string
	 */
	public static function skill( $criterion ) {
		$s = array(
			'clarity'            => __( 'clarity and structure', 'tm-meeting-tools' ),
			'vocal_variety'      => __( 'vocal variety', 'tm-meeting-tools' ),
			'eye_contact'        => __( 'eye contact', 'tm-meeting-tools' ),
			'gestures'           => __( 'gestures and body language', 'tm-meeting-tools' ),
			'audience_awareness' => __( 'audience awareness', 'tm-meeting-tools' ),
			'comfort_level'      => __( 'speaking with confidence', 'tm-meeting-tools' ),
			'interest'           => __( 'making your speech interesting', 'tm-meeting-tools' ),
			'well_supported'     => __( 'supporting your points', 'tm-meeting-tools' ),
		);
		return isset( $s[ $criterion ] ) ? $s[ $criterion ] : strtolower( (string) $criterion );
	}

	/**
	 * One tip's sentence in the recap. Rating tips say who recommends what; the filler tip doesn't repeat
	 * "filler words" (the language section above names them).
	 *
	 * @param array $tip Tip from TMMT_Recommend_Tips.
	 * @return string
	 */
	public static function tip_text( $tip ) {
		if ( 'lowest_rating' === $tip['reason'] ) {
			$skill = self::skill( $tip['criterion'] );
			if ( 'both' === $tip['source'] ) {
				/* translators: %s: skill, e.g. vocal variety. */
				return sprintf( __( 'Your evaluator and the audience recommend practicing %s:', 'tm-meeting-tools' ), $skill );
			}
			return 'evaluator' === $tip['source']
				/* translators: %s: skill, e.g. vocal variety. */
				? sprintf( __( 'Your evaluator recommends practicing %s:', 'tm-meeting-tools' ), $skill )
				/* translators: %s: skill, e.g. eye contact. */
				: sprintf( __( 'The audience recommends practicing %s:', 'tm-meeting-tools' ), $skill );
		}
		if ( 'fillers_high' === $tip['reason'] ) {
			$median = number_format_i18n( $tip['detail']['median'], 1 );
			return '' !== $tip['detail']['top_word']
				/* translators: 1: filler word, 2: club median per minute. */
				? sprintf( __( 'Try a short pause instead of "%1$s" (you\'re above the club median of %2$s per minute):', 'tm-meeting-tools' ), $tip['detail']['top_word'], $median )
				/* translators: %s: club median per minute. */
				: sprintf( __( 'Try short pauses (you\'re above the club median of %s per minute):', 'tm-meeting-tools' ), $median );
		}
		return TMMT_Recommend_Text::tip( $tip );
	}

	/**
	 * "Your next step": the goal lead-in, one recommended action with the take link, the Base Camp line
	 * after a speech, and for a goal that is behind a gentle hint to adjust it with the mentor.
	 *
	 * @param array   $member   Member (TMMT_Members::all() shape).
	 * @param array   $summary  Member summary.
	 * @param array[] $speeches Speech items of this meeting.
	 * @param array   $meeting  Meeting.
	 * @param array   $on       Recap section switches.
	 * @param array   $sent     topics, resources: the linked next-step resource is added.
	 * @return string
	 */
	public static function next_step( $member, $summary, $speeches, $meeting, $on, &$sent ) {
		$rec  = $summary['recommendation'];
		$next = $rec['next'];
		$goal = $on['recap_goal_progress'] ? self::goal( $member['tm_id'], $summary ) : null;

		$action = self::action_html( $next );
		// action_html() links the resource only for an action with a role or speech slot.
		if ( ! empty( $next['resource'] ) && in_array( $next['action'], self::BOOKABLE, true ) ) {
			$sent['resources'][] = (int) $next['resource']['id'];
		}
		$take = $on['recap_take_role'] ? self::take_link( $member['tm_id'], $next ) : '';
		if ( '' !== $take ) {
			$action .= '<br>' . $take;
			if ( 'speech_slot' === $next['action'] ) {
				$action .= '<br><span style="font-size:14px;color:' . TMMT_Mail_Html::MUTED . '">' . esc_html__( 'You can fill in the title and description later in easy-Speak.', 'tm-meeting-tools' ) . '</span>';
			}
		}
		$items = array( $action );
		if ( $speeches ) {
			$items[] = self::base_camp_line( $speeches[0], $rec['base_camp_level'], $meeting );
		}

		$lead = __( 'We recommend:', 'tm-meeting-tools' );
		$hint = '';
		if ( $goal ) {
			switch ( $goal['status'] ) {
				case 'green':
					$lead = __( 'You\'re on track with your goal. Based on it, we recommend:', 'tm-meeting-tools' );
					break;
				case 'amber':
					$lead = __( 'You\'re a little behind with your goal. Based on it, we recommend:', 'tm-meeting-tools' );
					$hint = self::adjust_hint( $member, $goal['url'] );
					break;
				case 'red':
					$lead = __( 'Your goal has become hard to reach. Based on it, we recommend:', 'tm-meeting-tools' );
					$hint = self::adjust_hint( $member, $goal['url'] );
					break;
				case 'done':
					$lead = __( 'You reached your goal, well done! We recommend:', 'tm-meeting-tools' );
					/* translators: %s: link "set a new goal". */
					$hint = TMMT_Mail_Html::p_html( sprintf( esc_html__( 'Time for the next one: %s', 'tm-meeting-tools' ), TMMT_Mail_Html::link( $goal['url'], __( 'set a new goal', 'tm-meeting-tools' ) ) ) );
					break;
			}
		}
		return TMMT_Mail_Html::h( __( 'Your next step', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::p( $lead ) . TMMT_Mail_Html::ul( $items ) . $hint;
	}

	/**
	 * The recommended action as one question, the role or project linked to its resource.
	 *
	 * @param array $next Next step (TMMT_Recommend::next_step()).
	 * @return string HTML.
	 */
	public static function action_html( $next ) {
		$on   = ! empty( $next['slot']['date'] ) ? esc_html( TMMT_Recommend_Text::date( $next['slot']['date'] ) ) : '';
		$link = static fn( $text ) => ! empty( $next['resource'] ) ? TMMT_Mail_Html::link( $next['resource']['link'], $text ) : esc_html( $text );
		$role = $next['role'] && 'speaker' !== $next['role'] ? $link( TMMT_Role_Ladder::label( $next['role'] ) ) : '';
		switch ( $next['action'] ) {
			case 'role_slot':
				return 'repeat_role' === $next['type']
					/* translators: 1: linked role, 2: date. */
					? sprintf( esc_html__( 'How about being %1$s once more on %2$s? That\'s when the General Evaluator\'s tips pay off.', 'tm-meeting-tools' ), $role, $on )
					/* translators: 1: linked role, 2: date. */
					: sprintf( esc_html__( 'How about being %1$s on %2$s?', 'tm-meeting-tools' ), $role, $on );
			case 'evaluator_role':
				/* translators: 1: linked role, 2: date, 3: project. */
				return sprintf( esc_html__( 'How about being %1$s on %2$s? It finishes %3$s.', 'tm-meeting-tools' ), $role, $on, esc_html( TMMT_Recommend_Text::project( $next['project'] ) ) );
			case 'speech_slot':
				if ( 'ice_breaker' === $next['reason'] ) {
					/* translators: 1: linked "Ice Breaker", 2: date. */
					return sprintf( esc_html__( 'How about giving your %1$s on %2$s?', 'tm-meeting-tools' ), $link( __( 'Ice Breaker', 'tm-meeting-tools' ) ), $on );
				}
				$project = $next['project'] ? $link( TMMT_Recommend_Text::project( $next['project'] ) ) : '';
				return '' !== $project
					/* translators: 1: date, 2: linked project. */
					? sprintf( esc_html__( 'How about giving your next speech on %1$s? Next project: %2$s.', 'tm-meeting-tools' ), $on, $project )
					/* translators: %s: date. */
					: sprintf( esc_html__( 'How about giving your next speech on %s?', 'tm-meeting-tools' ), $on );
		}
		// Education slot, outside the meeting, rest: nothing to book.
		return esc_html( TMMT_Recommend_Text::next_step( $next ) );
	}

	/**
	 * "Yes, I'll take it": only for a bookable open slot, for members with the take_role flag, and only
	 * while the meeting hasn't started.
	 *
	 * @param string $tm_id Member.
	 * @param array  $next  Next step.
	 * @return string HTML or ''.
	 */
	public static function take_link( $tm_id, $next ) {
		if ( empty( $next['slot']['es_role_item_id'] ) || ! in_array( $next['action'], self::BOOKABLE, true ) || ! tmmt_member_has_flag( $tm_id, 'take_role' ) ) {
			return '';
		}
		$code = TMMT_Take_Role::create( $tm_id, $next['slot'] );
		if ( is_wp_error( $code ) ) {
			return '';
		}
		return '<strong>' . TMMT_Mail_Html::link( TMMT_Take_Role::url( $code ), __( 'Yes, I\'ll take it', 'tm-meeting-tools' ) ) . '</strong>';
	}

	/**
	 * "Mark Level 1: Evaluation and Feedback (part 1) complete in Base Camp.", plus the level note when this
	 * speech gave the level's last speech.
	 *
	 * @param array      $speech  Speech item.
	 * @param array|null $level   base_camp_level of the recommendation.
	 * @param array      $meeting Meeting.
	 * @return string HTML.
	 */
	private static function base_camp_line( $speech, $level, $meeting ) {
		$base    = TMMT_Mail_Html::link( self::BASE_CAMP_URL, __( 'Base Camp', 'tm-meeting-tools' ) );
		$project = trim( (string) $speech['project'] );
		if ( '' !== $project ) {
			// easy-Speak writes multi-part projects as "Evaluation and Feedback - 1".
			$project = preg_replace( '/\s+-\s+(\d+)$/', ' (part $1)', $project );
			/* translators: 1: level number, 2: project. */
			$project = $speech['level'] ? sprintf( __( 'Level %1$d: %2$s', 'tm-meeting-tools' ), (int) $speech['level'], $project ) : $project;
			/* translators: 1: project, 2: linked "Base Camp". */
			$line = sprintf( esc_html__( 'Mark %1$s complete in %2$s.', 'tm-meeting-tools' ), esc_html( $project ), $base );
		} else {
			/* translators: %s: linked "Base Camp". */
			$line = sprintf( esc_html__( 'Mark this project complete in %s.', 'tm-meeting-tools' ), $base );
		}
		if ( $level && $level['completed_on'] === $meeting['date'] ) {
			$line .= ' ' . esc_html( TMMT_Recommend_Text::base_camp( $level['level'] ) );
		}
		return $line;
	}

	/**
	 * Status of the goal of the member's main path and where to change it.
	 *
	 * @param string $tm_id   Member.
	 * @param array  $summary Member summary.
	 * @return array|null status, url (survey of that path).
	 */
	private static function goal( $tm_id, $summary ) {
		$path = ! empty( $summary['recommendation']['path'] ) ? $summary['recommendation']['path'] : $summary['default_path'];
		$row  = $path ? TMMT_Summary::get( $tm_id, $path ) : null;
		if ( ! $row || empty( $row['goal'] ) || empty( $row['goal_eval']['status'] ) ) {
			return null;
		}
		$url = TMMT_Mail_Html::progress_url( $tm_id );
		return array(
			'status' => $row['goal_eval']['status'],
			'url'    => '' !== $url ? add_query_arg( 'survey', $path, $url ) : '',
		);
	}

	/**
	 * Gentle hint to adjust a goal that is behind, with the mentor.
	 *
	 * @param array  $member Member.
	 * @param string $url    Survey link ('' when there is no progress page).
	 * @return string
	 */
	private static function adjust_hint( $member, $url ) {
		$text = '' !== $member['mentor_name']
			/* translators: %s: mentor's name. */
			? sprintf( __( 'If your goal feels too tight, your mentor %s can help you adjust it:', 'tm-meeting-tools' ), $member['mentor_name'] )
			: __( 'If your goal feels too tight, it\'s fine to adjust it:', 'tm-meeting-tools' );
		$html = esc_html( $text );
		if ( '' !== $url ) {
			$html .= ' ' . TMMT_Mail_Html::link( $url, __( 'Update your goal', 'tm-meeting-tools' ) );
		}
		return TMMT_Mail_Html::p_html( $html );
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
}
