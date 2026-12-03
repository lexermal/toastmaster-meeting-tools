<?php
/**
 * Plain-English texts for a recommendation result (TMMT_Recommend::run()): the next step, the tips and the
 * praise. Templates, no LLM. Used by the progress page; the recap e-mail can use the same.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recommendation texts.
 */
class TMMT_Recommend_Text {

	/**
	 * "13 Jan".
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	public static function date( $date ) {
		return wp_date( 'j M', strtotime( $date . ' 12:00:00' ) );
	}

	/**
	 * "Level 2 – Understanding Your Communication Style (part 2)", or the elective choice.
	 *
	 * @param array $project name, level, part, options.
	 * @return string
	 */
	public static function project( $project ) {
		if ( empty( $project['name'] ) ) {
			$example = ! empty( $project['options'] ) ? $project['options'][0] : '';
			/* translators: 1: level, 2: an example elective. */
			return sprintf( __( 'Level %1$d – an elective of your choice (e.g. %2$s)', 'tm-meeting-tools' ), (int) $project['level'], $example );
		}
		$name = $project['name'];
		if ( ! empty( $project['part'] ) ) {
			/* translators: 1: project, 2: part number. */
			$name = sprintf( __( '%1$s (part %2$d)', 'tm-meeting-tools' ), $name, (int) $project['part'] );
		}
		/* translators: 1: level, 2: project. */
		return sprintf( __( 'Level %1$d – %2$s', 'tm-meeting-tools' ), (int) $project['level'], $name );
	}

	/**
	 * The next step in one or two sentences.
	 *
	 * @param array $next TMMT_Recommend::next_step() result.
	 * @return string
	 */
	public static function next_step( $next ) {
		$on   = ! empty( $next['slot']['date'] ) ? self::date( $next['slot']['date'] ) : '';
		$role = $next['role'] ? TMMT_Role_Ladder::label( $next['role'] ) : '';
		switch ( $next['type'] ) {
			case 'speech':
				if ( 'ice_breaker' === $next['reason'] ) {
					/* translators: %s: date. */
					return sprintf( __( 'Give your Ice Breaker: a speech slot is open on %s.', 'tm-meeting-tools' ), $on );
				}
				$what = $next['project'] ? self::project( $next['project'] ) : __( 'your next speech', 'tm-meeting-tools' );
				switch ( $next['action'] ) {
					case 'evaluator_role':
						/* translators: 1: date, 2: project. */
						return sprintf( __( 'Take the Evaluator role on %1$s to finish %2$s.', 'tm-meeting-tools' ), $on, $what );
					case 'education_slot':
						/* translators: 1: date, 2: project. */
						return sprintf( __( 'Ask the VPE for an education slot on %1$s: %2$s.', 'tm-meeting-tools' ), $on, $what );
					case 'talk_to_mentor':
						/* translators: %s: project. */
						return sprintf( __( 'Next project: %s. It happens outside the meeting – talk to your mentor or the VPE about it.', 'tm-meeting-tools' ), $what );
				}
				/* translators: 1: date, 2: project. */
				return sprintf( __( 'Time for a speech: a speech slot is open on %1$s. Next project: %2$s.', 'tm-meeting-tools' ), $on, $what );
			case 'repeat_role':
				/* translators: 1: role, 2: date. */
				return sprintf( __( 'You were %1$s for the first time. Do it once more on %2$s – that\'s when the General Evaluator\'s tips pay off.', 'tm-meeting-tools' ), $role, $on );
			case 'role':
				if ( 'role_to_try' === $next['reason'] ) {
					/* translators: 1: role, 2: date. */
					return sprintf( __( 'You wanted to try %1$s: the role is open on %2$s.', 'tm-meeting-tools' ), $role, $on );
				}
				if ( 'ladder_gap' === $next['reason'] ) {
					/* translators: 1: role, 2: date. */
					return sprintf( __( 'Try a role you haven\'t done yet: %1$s on %2$s.', 'tm-meeting-tools' ), $role, $on );
				}
				/* translators: 1: role, 2: date. */
				return sprintf( __( 'Next role: %1$s on %2$s.', 'tm-meeting-tools' ), $role, $on );
			case 'rest':
				if ( 'busy' === $next['reason'] && ! empty( $next['busy_until'] ) ) {
					/* translators: %s: date. */
					return sprintf( __( 'You\'re busy until %s – enjoy the meetings, no role needed.', 'tm-meeting-tools' ), self::date( $next['busy_until'] ) );
				}
				return __( 'You have as many roles this month as you wanted – enjoy the meeting.', 'tm-meeting-tools' );
		}
		return __( 'No open role in the next meetings fits right now. Enjoy the meeting and answer a Table Topic!', 'tm-meeting-tools' );
	}

	/**
	 * Why a tip is given, labelled by its source.
	 *
	 * @param array $tip Tip from TMMT_Recommend_Tips.
	 * @return string
	 */
	public static function tip( $tip ) {
		$topic = TMMT_Resources::label( $tip['topic'] );
		$crit  = $tip['criterion'] ? strtolower( TMMT_Ratings::criteria()[ $tip['criterion'] ] ) : '';
		$d     = $tip['detail'];
		switch ( $tip['reason'] ) {
			case 'lowest_rating':
				if ( 'both' === $tip['source'] ) {
					/* translators: %s: criterion. */
					return sprintf( __( 'Your evaluator and the audience agree: %s.', 'tm-meeting-tools' ), $crit );
				}
				return 'evaluator' === $tip['source']
					/* translators: %s: criterion. */
					? sprintf( __( 'Your evaluator rated %s lowest.', 'tm-meeting-tools' ), $crit )
					/* translators: %s: criterion. */
					: sprintf( __( 'The audience rated %s lowest.', 'tm-meeting-tools' ), $crit );
			case 'over_time':
				return __( 'Your speech went over the red time.', 'tm-meeting-tools' );
			case 'under_time':
				return __( 'Your speech ended before the green time.', 'tm-meeting-tools' );
			case 'fillers_high':
				$text = sprintf(
					/* translators: 1: fillers per minute, 2: club median. */
					__( 'Filler words: %1$s per minute (club median %2$s).', 'tm-meeting-tools' ),
					number_format_i18n( $d['rate'], 1 ),
					number_format_i18n( $d['median'], 1 )
				);
				if ( '' !== $d['top_word'] ) {
					/* translators: %s: filler word. */
					$text .= ' ' . sprintf( __( 'Mostly "%s" – try a short pause instead.', 'tm-meeting-tools' ), $d['top_word'] );
				}
				return $text;
			case 'impromptu':
				return __( 'More practice for speaking off the cuff:', 'tm-meeting-tools' );
			case 'level':
				/* translators: %s: topic, e.g. Level 2. */
				return sprintf( __( 'For your next steps: %s.', 'tm-meeting-tools' ), $topic );
		}
		return $topic;
	}

	/**
	 * Praise lines.
	 *
	 * @param array $praise Praise item.
	 * @return string
	 */
	public static function praise( $praise ) {
		if ( 'fillers_dropped' === $praise['type'] ) {
			/* translators: 1: earlier rate, 2: new rate. */
			return sprintf( __( 'Fewer filler words: down from %1$s to %2$s per minute.', 'tm-meeting-tools' ), number_format_i18n( $praise['from'], 1 ), number_format_i18n( $praise['to'], 1 ) );
		}
		/* translators: %s: word of the day. */
		return sprintf( __( 'You used the Word of the Day ("%s").', 'tm-meeting-tools' ), $praise['word'] );
	}

	/**
	 * Base Camp reminder for a level with all speeches given.
	 *
	 * @param int $level Level.
	 * @return string
	 */
	public static function base_camp( $level ) {
		/* translators: %d: level. */
		return sprintf( __( 'Level %d: all speeches given – complete it in Base Camp.', 'tm-meeting-tools' ), (int) $level );
	}
}
