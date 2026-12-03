<?php
/**
 * The recommendation engine (plan 6.4, 6.4a, 6.4b, 6.6): which resource tips to give after a talk and
 * what the member's next role or speech should be. Pure and deterministic: everything comes in as one
 * array (built by TMMT_Summary from the database), the result is a structured array that the page and
 * the recap e-mail turn into text. No database access here.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recommendation rules.
 */
class TMMT_Recommend {

	/** Speech pace when the member did not say (6 weeks). */
	const DEFAULT_PACE_DAYS = 42;

	/** A first-time role older than this is only repeated when no meeting was attended since (plan 6.4b). */
	const REPEAT_WITHIN_DAYS = 60;

	/** Not repeated after the first time: if they went fine there is little to practise (plan 6.4b). */
	const NO_REPEAT = array( 'timekeeper', 'ah_counter', 'speaker', 'table_topic' );

	/**
	 * Input defaults; see TMMT_Summary::recommend_input() for how they are filled.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'today'             => '',
			'is_new'            => false,
			'has_ice_breaker'   => true,
			'path'              => null,    // id, progress (TMMT_Path_Progress::calculate()).
			'pace_days'         => self::DEFAULT_PACE_DAYS, // null = "when I'm ready".
			'days_since_speech' => null,
			'speeches'          => 0,
			'evaluations'       => 0,
			'table_topics'      => 0,
			'attended'          => 0,
			'last_attended'     => null,    // Y-m-d of the latest meeting attended (or held a role at).
			'role_history'      => array(), // date, role (key), meeting_id; past, oldest first.
			'upcoming_mine'     => array(), // date, role, meeting_id.
			'open_slots'        => array(), // meeting_id, es_meeting_id, date, role, role_type_id, agenda_item_id, es_role_item_id, slot.
			'busy'              => array(), // from, to, note.
			'roles_per_month'   => null,    // 1, 2 or null (every meeting).
			'role_try'          => '',
			'role_avoid'        => '',
			'latest_talk'       => null,    // kind, date, evaluator, audience, verdict, filler.
			'recent_topics'     => array(), // topics of the last 2 recaps.
			'resources'         => array(), // topic => resources in order.
			'sent_resource_ids' => array(),
		);
	}

	/**
	 * Runs all rules.
	 *
	 * @param array $in See defaults().
	 * @return array tips, praise, next, base_camp_level, path.
	 */
	public static function run( $in ) {
		$in    = array_merge( self::defaults(), (array) $in );
		$tips  = TMMT_Recommend_Tips::tips( $in );
		$level = null;
		if ( $in['path'] ) {
			// Base Camp reminder: the highest level with all speeches given.
			foreach ( $in['path']['progress']['levels'] as $l => $data ) {
				if ( $data['complete'] ) {
					$level = array(
						'level'        => $l,
						'completed_on' => $data['completed_on'],
					);
				}
			}
		}
		return array(
			'tips'            => $tips['tips'],
			'praise'          => $tips['praise'],
			'next'            => self::next_step( $in ),
			'base_camp_level' => $level,
			'path'            => $in['path'] ? $in['path']['id'] : null,
		);
	}

	// ---- Next role or speech -------------------------------------------------------------------------

	/**
	 * The next role or speech (plan 6.6 point 1): new members first (Ice Breaker, then Timekeeper /
	 * Ah-Counter), (a) first time in a role → the same role again, (b) speech due → the next project of the
	 * path, (c) the role ladder with readiness gates; only open slots in synced upcoming meetings, outside
	 * busy periods and within the roles-per-month limit.
	 *
	 * @param array $in Input.
	 * @return array type (speech|repeat_role|role|rest|none), reason, role, project, action, slot, busy_until, topic, resource.
	 */
	public static function next_step( $in ) {
		$in    = array_merge( self::defaults(), (array) $in );
		$avoid = (string) $in['role_avoid'];
		$block = array(
			'busy'  => 0,
			'limit' => 0,
		);

		$booked = in_array( 'speaker', array_column( $in['upcoming_mine'], 'role' ), true );
		if ( ! $in['has_ice_breaker'] && ! $booked ) {
			$project = array(
				'name'  => 'Ice Breaker',
				'kind'  => TMMT_Pathways::SPEECH,
				'level' => 1,
				'part'  => null,
				'path'  => $in['path'] ? $in['path']['id'] : null,
			);
			$slot    = self::slot_for( 'speaker', $in, $block );
			if ( $slot ) {
				return self::result( 'speech', 'ice_breaker', 'speaker', $project, 'speech_slot', $slot, $in );
			}
		}

		// (a) The role they just did for the first time, once more.
		$last = self::fresh_last_roles( $in );
		foreach ( $last as $role ) {
			if ( in_array( $role, self::NO_REPEAT, true ) || $role === $avoid ) {
				continue;
			}
			if ( 1 === count( array_keys( array_column( $in['role_history'], 'role' ), $role, true ) ) ) {
				$slot = self::slot_for( $role, $in, $block );
				if ( $slot ) {
					return self::result( 'repeat_role', 'first_time_role', $role, null, 'role_slot', $slot, $in );
				}
			}
		}

		// (b) A speech is due (not when one is booked already).
		$due    = $in['has_ice_breaker'] && null !== $in['pace_days'] && ! $booked
			&& ( null === $in['days_since_speech'] || $in['days_since_speech'] >= $in['pace_days'] );
		if ( $due ) {
			$speech = self::speech_step( $in, $block );
			if ( $speech ) {
				return $speech;
			}
		}

		// (c) The role ladder.
		foreach ( self::ladder_order( $in ) as list( $role, $reason ) ) {
			$slot = self::slot_for( $role, $in, $block );
			if ( $slot ) {
				return self::result( 'role', $reason, $role, null, 'role_slot', $slot, $in );
			}
		}

		if ( $block['busy'] ) {
			return self::result( 'rest', 'busy', null, null, null, null, $in );
		}
		return self::result( $block['limit'] ? 'rest' : 'none', $block['limit'] ? 'roles_limit' : 'no_open_slot', null, null, null, null, $in );
	}

	/**
	 * The next project of the path with the slot its kind needs.
	 *
	 * @param array $in    Input.
	 * @param array $block Blocked meeting counters.
	 * @return array|null
	 */
	private static function speech_step( $in, &$block ) {
		$next    = $in['path'] ? $in['path']['progress']['next'] : null;
		$project = $next ? array(
			'name'    => $next['name'],
			'kind'    => $next['kind'],
			'level'   => $next['level'],
			'part'    => $next['part'],
			'options' => $next['options'],
			'path'    => $in['path']['id'],
		) : null;
		$kind    = $project ? $project['kind'] : TMMT_Pathways::SPEECH;
		if ( TMMT_Pathways::OUTSIDE === $kind ) {
			return self::result( 'speech', 'speech_due', null, $project, 'talk_to_mentor', null, $in );
		}
		if ( TMMT_Pathways::EDUCATION === $kind ) {
			// No booking: the VPE plans education slots into the agenda. Suggest the next meeting they can do.
			$meeting = self::first_free_meeting( $in, $block );
			return $meeting ? self::result( 'speech', 'speech_due', null, $project, 'education_slot', $meeting, $in ) : null;
		}
		if ( TMMT_Pathways::SPEECH_EVALUATE === $kind && 2 === $project['part'] ) {
			$slot = self::slot_for( 'evaluator', $in, $block );
			return $slot ? self::result( 'speech', 'speech_due', 'evaluator', $project, 'evaluator_role', $slot, $in ) : null;
		}
		$slot = self::slot_for( 'speaker', $in, $block );
		return $slot ? self::result( 'speech', 'speech_due', 'speaker', $project, 'speech_slot', $slot, $in ) : null;
	}

	/**
	 * Ladder candidates in order: the survey's "role to try", then roles never held (easiest first), then
	 * roles held before (the one held longest ago first). Gates, "role to avoid", new-member roles and
	 * "never 3 times in a row" filter them.
	 *
	 * @param array $in Input.
	 * @return array[] [role, reason].
	 */
	private static function ladder_order( $in ) {
		$history = $in['role_history'];
		$held    = array_values( array_unique( array_column( $history, 'role' ) ) );
		$facts   = array(
			'attended'       => (int) $in['attended'],
			'speeches'       => (int) $in['speeches'],
			'table_topics'   => (int) $in['table_topics'],
			'evaluations'    => (int) $in['evaluations'],
			'distinct_roles' => count( array_diff( $held, array( 'table_topic' ) ) ),
			'held'           => $held,
		);
		$recent  = array_slice( array_column( $history, 'role' ), -2 );
		$ok      = static function ( $role ) use ( $in, $facts, $recent ) {
			if ( $role === $in['role_avoid'] || ! TMMT_Role_Ladder::ready( $role, $facts ) ) {
				return false;
			}
			if ( $in['is_new'] && ! in_array( $role, TMMT_Role_Ladder::FIRST_ROLES, true ) ) {
				return false;
			}
			return ! ( 2 === count( $recent ) && $recent[0] === $role && $recent[1] === $role );
		};
		$out = array();
		if ( '' !== $in['role_try'] && $ok( $in['role_try'] ) ) {
			$out[ $in['role_try'] ] = array( $in['role_try'], 'role_to_try' );
		}
		foreach ( TMMT_Role_Ladder::LADDER as $role ) {
			if ( ! in_array( $role, $held, true ) && $ok( $role ) && ! isset( $out[ $role ] ) ) {
				$out[ $role ] = array( $role, 'ladder_gap' );
			}
		}
		$last = array();
		foreach ( $history as $h ) {
			$last[ $h['role'] ] = $h['date'];
		}
		asort( $last );
		foreach ( array_keys( $last ) as $role ) {
			if ( in_array( $role, TMMT_Role_Ladder::LADDER, true ) && $ok( $role ) && ! isset( $out[ $role ] ) ) {
				$out[ $role ] = array( $role, 'ladder' );
			}
		}
		return array_values( $out );
	}

	/**
	 * Roles of the latest role meeting, only while repeating them still makes sense: it was the most recent
	 * meeting the member attended, or at most REPEAT_WITHIN_DAYS ago. A Toastmaster from 5 months ago who
	 * has been to meetings since gets the ladder instead of "do it once more".
	 *
	 * @param array $in Input.
	 * @return string[]
	 */
	private static function fresh_last_roles( $in ) {
		$roles = self::last_role_meeting( $in['role_history'] );
		if ( ! $roles ) {
			return array();
		}
		$date   = end( $in['role_history'] )['date'];
		$latest = null === $in['last_attended'] || $date >= $in['last_attended'];
		$recent = '' === $in['today'] || TMMT_Summary_Parts::days( $date, $in['today'] ) <= self::REPEAT_WITHIN_DAYS;
		return $latest || $recent ? $roles : array();
	}

	/**
	 * Roles held at the most recent past meeting where the member had one.
	 *
	 * @param array[] $history Role history, oldest first.
	 * @return string[]
	 */
	private static function last_role_meeting( $history ) {
		if ( ! $history ) {
			return array();
		}
		$last = end( $history );
		$out  = array();
		foreach ( $history as $h ) {
			if ( $h['meeting_id'] === $last['meeting_id'] ) {
				$out[] = $h['role'];
			}
		}
		return $out;
	}

	/**
	 * Whether a meeting may get a role for this member: not in a busy period, no role of theirs there
	 * already, and the roles-per-month limit not reached. Counts why meetings were blocked.
	 *
	 * @param string $date       Meeting date.
	 * @param int    $meeting_id Meeting.
	 * @param array  $in         Input.
	 * @param array  $block      Counters (updated).
	 * @return bool
	 */
	private static function meeting_ok( $date, $meeting_id, $in, &$block ) {
		foreach ( $in['busy'] as $b ) {
			if ( $date >= $b['from'] && $date <= $b['to'] ) {
				++$block['busy'];
				return false;
			}
		}
		if ( in_array( $meeting_id, array_column( $in['upcoming_mine'], 'meeting_id' ), true ) ) {
			return false;
		}
		if ( $in['roles_per_month'] ) {
			$month    = substr( $date, 0, 7 );
			$meetings = array();
			foreach ( array_merge( $in['role_history'], $in['upcoming_mine'] ) as $r ) {
				if ( substr( $r['date'], 0, 7 ) === $month && 'table_topic' !== $r['role'] ) {
					$meetings[ $r['meeting_id'] ] = true;
				}
			}
			if ( count( $meetings ) >= $in['roles_per_month'] ) {
				++$block['limit'];
				return false;
			}
		}
		return true;
	}

	/**
	 * First open slot of a role in an allowed meeting (earliest first).
	 *
	 * @param string $role  Role key.
	 * @param array  $in    Input.
	 * @param array  $block Counters.
	 * @return array|null Slot.
	 */
	private static function slot_for( $role, $in, &$block ) {
		$slots = $in['open_slots'];
		usort( $slots, static fn( $a, $b ) => strcmp( $a['date'], $b['date'] ) );
		foreach ( $slots as $s ) {
			if ( $s['role'] === $role && self::meeting_ok( $s['date'], $s['meeting_id'], $in, $block ) ) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * The first upcoming meeting the member could present at (for an education slot).
	 *
	 * @param array $in    Input.
	 * @param array $block Counters.
	 * @return array|null meeting_id, es_meeting_id, date (no role item: nothing to book).
	 */
	private static function first_free_meeting( $in, &$block ) {
		$slots = $in['open_slots'];
		usort( $slots, static fn( $a, $b ) => strcmp( $a['date'], $b['date'] ) );
		foreach ( $slots as $s ) {
			if ( self::meeting_ok( $s['date'], $s['meeting_id'], $in, $block ) ) {
				return array(
					'meeting_id'    => $s['meeting_id'],
					'es_meeting_id' => $s['es_meeting_id'],
					'date'          => $s['date'],
				);
			}
		}
		return null;
	}

	/**
	 * Builds the next-step result with the role's resource.
	 *
	 * @param string      $type    speech|repeat_role|role|rest|none.
	 * @param string      $reason  Reason code.
	 * @param string|null $role    Role key.
	 * @param array|null  $project Project (name, kind, level, part, options, path).
	 * @param string|null $action  speech_slot|education_slot|evaluator_role|talk_to_mentor|role_slot.
	 * @param array|null  $slot    Slot.
	 * @param array       $in      Input.
	 * @return array
	 */
	private static function result( $type, $reason, $role, $project, $action, $slot, $in ) {
		$topic = null;
		if ( $project && 'speech_slot' === $action ) {
			$topic = 'level_' . $project['level'];
		} elseif ( $role ) {
			$topic = 'role_' . $role;
		}
		$busy_until = null;
		foreach ( $in['busy'] as $b ) {
			if ( $b['to'] >= $in['today'] && ( null === $busy_until || $b['to'] > $busy_until ) && $b['from'] <= $in['today'] ) {
				$busy_until = $b['to'];
			}
		}
		if ( 'busy' === $reason && null === $busy_until && $in['busy'] ) {
			$busy_until = max( array_column( $in['busy'], 'to' ) );
		}
		return array(
			'type'       => $type,
			'reason'     => $reason,
			'role'       => $role,
			'project'    => $project,
			'action'     => $action,
			'slot'       => $slot,
			'busy_until' => $busy_until,
			'topic'      => $topic,
			'resource'   => $topic ? TMMT_Resources::pick( isset( $in['resources'][ $topic ] ) ? $in['resources'][ $topic ] : array(), $in['sent_resource_ids'] ) : null,
		);
	}
}
