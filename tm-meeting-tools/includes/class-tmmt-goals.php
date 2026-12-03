<?php
/**
 * Goals per member and Pathways path (plan section 4): one goal per path with a deadline, set by the
 * member (page, survey) or their mentor. The status (green / amber / red / done) is recalculated after
 * every sync and once a day, since deadlines move closer without new data. A change to worse is recorded
 * as an event; the "off track" mentor e-mail (sent elsewhere) reads and marks them.
 *
 * goals.path_name holds the path id (TMMT_Pathways::paths() key), like survey_answers and member_summary.
 * Events: option tmmt_goal_events (list, newest last, at most 200).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Goals.
 */
class TMMT_Goals {

	const TYPES = array( 'complete_level', 'complete_path', 'speeches', 'first_role', 'event', 'contest' );

	/** Amber ends here: more than 2 speeches a month is not realistic (decision tree section 7). */
	const RED_INTERVAL_DAYS = 15;

	/** The club meets every 2 weeks: the step for the earliest possible deadline of a goal. */
	const MEETING_INTERVAL_DAYS = 14;

	/** Status order for "worse": done and '' (not calculated) never count as a step down. */
	const RANK = array(
		'green' => 1,
		'amber' => 2,
		'red'   => 3,
	);

	/**
	 * Goal type labels.
	 *
	 * @return array<string,string>
	 */
	public static function type_labels() {
		return array(
			'complete_level' => __( 'Complete a level', 'tm-meeting-tools' ),
			'complete_path'  => __( 'Complete the path', 'tm-meeting-tools' ),
			'speeches'       => __( 'Give a number of speeches', 'tm-meeting-tools' ),
			'first_role'     => __( 'Hold a role for the first time', 'tm-meeting-tools' ),
			'event'          => __( 'Be ready for an event', 'tm-meeting-tools' ),
			'contest'        => __( 'Compete in a contest', 'tm-meeting-tools' ),
		);
	}

	/**
	 * A member's goal for a path.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path.
	 * @return array|null id, tm_id, path, goal_type, target, deadline, notes, set_by, status, status_changed_at, created_at, updated_at.
	 */
	public static function get( $tm_id, $path_id ) {
		global $wpdb;
		$table = tmmt_table( 'goals' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE tm_id = %s AND path_name = %s ORDER BY id DESC LIMIT 1", $tm_id, $path_id ), ARRAY_A );
		return $row ? self::format( $row ) : null;
	}

	/**
	 * All goals of a member, by path id.
	 *
	 * @param string $tm_id Member.
	 * @return array<string,array>
	 */
	public static function for_member( $tm_id ) {
		global $wpdb;
		$table = tmmt_table( 'goals' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE tm_id = %s ORDER BY id", $tm_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['path_name'] ] = self::format( $r );
		}
		return $out;
	}

	/**
	 * Casts a row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private static function format( $r ) {
		return array(
			'id'                => (int) $r['id'],
			'tm_id'             => (string) $r['tm_id'],
			'path'              => (string) $r['path_name'],
			'goal_type'         => (string) $r['goal_type'],
			'target'            => (string) $r['target'],
			'deadline'          => $r['deadline'] ? (string) $r['deadline'] : null,
			'notes'             => (string) $r['notes'],
			'set_by'            => (string) $r['set_by'],
			'status'            => (string) $r['status'],
			'status_changed_at' => $r['status_changed_at'] ? (string) $r['status_changed_at'] : null,
			'created_at'        => (string) $r['created_at'],
			'updated_at'        => (string) $r['updated_at'],
		);
	}

	/**
	 * Sets the goal of a member for a path. A new or changed goal starts fresh: no status yet, so the first
	 * calculation is never reported as "off track".
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path.
	 * @param array  $data    goal_type, target, deadline (Y-m-d), notes.
	 * @param string $set_by  member|mentor.
	 * @return array|WP_Error The goal.
	 */
	public static function save( $tm_id, $path_id, $data, $set_by = 'member' ) {
		global $wpdb;
		if ( ! isset( TMMT_Pathways::paths()[ $path_id ] ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Please choose a path.', 'tm-meeting-tools' ) );
		}
		$type = isset( $data['goal_type'] ) ? (string) $data['goal_type'] : '';
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Please choose a goal.', 'tm-meeting-tools' ) );
		}
		$target = tmmt_clean_line( isset( $data['target'] ) ? $data['target'] : '' );
		if ( 'complete_level' === $type ) {
			$target = (string) max( 1, min( 5, (int) $target ) );
		} elseif ( 'speeches' === $type ) {
			$target = (string) max( 1, min( 50, (int) $target ) );
		} elseif ( 'first_role' === $type && ! isset( TMMT_Role_Ladder::labels()[ $target ] ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Please choose a role.', 'tm-meeting-tools' ) );
		} elseif ( 'complete_path' === $type ) {
			$target = '';
		}
		$deadline = isset( $data['deadline'] ) ? (string) $data['deadline'] : '';
		$date     = DateTime::createFromFormat( '!Y-m-d', $deadline );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $deadline ) {
			return new WP_Error( 'tmmt_invalid', __( 'Please pick a deadline.', 'tm-meeting-tools' ) );
		}
		$old = self::get( $tm_id, $path_id );
		$now = current_time( 'mysql' );
		$row = array(
			'goal_type'         => $type,
			'target'            => $target,
			'deadline'          => $deadline,
			'notes'             => tmmt_clean_text( isset( $data['notes'] ) ? $data['notes'] : '', 2000 ),
			'set_by'            => 'mentor' === $set_by ? 'mentor' : 'member',
			'updated_at'        => $now,
		);
		$changed = ! $old || $old['goal_type'] !== $row['goal_type'] || $old['target'] !== $row['target'] || $old['deadline'] !== $row['deadline'];
		if ( $changed ) {
			$row['status']            = '';
			$row['status_changed_at'] = null;
		}
		if ( $old ) {
			$wpdb->update( tmmt_table( 'goals' ), $row, array( 'id' => $old['id'] ) );
		} else {
			$wpdb->insert(
				tmmt_table( 'goals' ),
				$row + array(
					'tm_id'      => (string) $tm_id,
					'path_name'  => $path_id,
					'created_at' => $now,
				)
			);
		}
		$goal = self::get( $tm_id, $path_id );
		/**
		 * A goal was set or changed (from the page, the survey or by the mentor).
		 *
		 * @param array      $goal   The goal now.
		 * @param array|null $old    The goal before.
		 * @param string     $set_by member|mentor.
		 */
		do_action( 'tmmt_goal_saved', $goal, $old, $row['set_by'] );
		return $goal;
	}

	/**
	 * Marks a contest goal done (it can't be calculated).
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path.
	 * @return bool
	 */
	public static function mark_done( $tm_id, $path_id ) {
		global $wpdb;
		$goal = self::get( $tm_id, $path_id );
		if ( ! $goal || 'contest' !== $goal['goal_type'] ) {
			return false;
		}
		$wpdb->update( tmmt_table( 'goals' ), array( 'status' => 'done', 'status_changed_at' => current_time( 'mysql' ) ), array( 'id' => $goal['id'] ) );
		return true;
	}

	/**
	 * Status of a goal (pure). Projects or speeches left and the days to the deadline give the interval the
	 * member needs ("1 speech every 3 weeks"): green when their own pace is enough, amber up to 2 speeches a
	 * month, red beyond that or after the deadline. A first-time role: green with 4 weeks left, amber with 2.
	 * A contest is only ever done by hand. An event goal is done once its date has passed and green once a
	 * speech in the path was given after the goal was set.
	 *
	 * @param array  $goal  Goal.
	 * @param array  $facts progress (path progress or null), speech_dates (Y-m-d, this path), roles_held (keys), pace_days.
	 * @param string $today Y-m-d.
	 * @return array status (''|green|amber|red|done), left, days_left, interval_days.
	 */
	public static function evaluate( $goal, $facts, $today ) {
		$days_left = null === $goal['deadline'] ? null : (int) floor( ( strtotime( $goal['deadline'] ) - strtotime( $today ) ) / DAY_IN_SECONDS );
		$out       = array(
			'status'        => '',
			'left'          => null,
			'days_left'     => $days_left,
			'interval_days' => null,
		);
		$since    = substr( $goal['created_at'], 0, 10 );
		$progress = isset( $facts['progress'] ) ? $facts['progress'] : null;
		switch ( $goal['goal_type'] ) {
			case 'contest':
				$out['status'] = 'done' === $goal['status'] ? 'done' : '';
				return $out;
			case 'first_role':
				if ( in_array( $goal['target'], (array) $facts['roles_held'], true ) ) {
					$out['status'] = 'done';
					$out['left']   = 0;
				} else {
					$out['left']   = 1;
					$out['status'] = null === $days_left || $days_left >= 28 ? 'green' : ( $days_left >= 14 ? 'amber' : 'red' );
				}
				return $out;
			case 'event':
				if ( null !== $days_left && $days_left < 0 ) {
					$out['status'] = 'done';
					return $out;
				}
				$given       = count( array_filter( (array) $facts['speech_dates'], static fn( $d ) => $d >= $since ) );
				$out['left'] = $given ? 0 : 1;
				break;
			case 'speeches':
				$given       = count( array_filter( (array) $facts['speech_dates'], static fn( $d ) => $d >= $since ) );
				$out['left'] = max( 0, (int) $goal['target'] - $given );
				break;
			case 'complete_level':
				$out['left'] = $progress ? TMMT_Path_Progress::items_left( $progress, (int) $goal['target'] ) : null;
				break;
			case 'complete_path':
				$out['left'] = $progress ? TMMT_Path_Progress::items_left( $progress, 5 ) : null;
				break;
		}
		if ( null === $out['left'] ) {
			return $out;
		}
		if ( 0 === $out['left'] ) {
			$out['status'] = 'event' === $goal['goal_type'] ? 'green' : 'done';
			return $out;
		}
		if ( null === $days_left ) {
			$out['status'] = 'green';
			return $out;
		}
		if ( $days_left < 0 ) {
			$out['status'] = 'red';
			return $out;
		}
		$pace                 = ! empty( $facts['pace_days'] ) ? (int) $facts['pace_days'] : TMMT_Recommend::DEFAULT_PACE_DAYS;
		$out['interval_days'] = $days_left / $out['left'];
		if ( $out['interval_days'] >= $pace ) {
			$out['status'] = 'green';
		} elseif ( $out['interval_days'] >= self::RED_INTERVAL_DAYS ) {
			$out['status'] = 'amber';
		} else {
			$out['status'] = 'red';
		}
		return $out;
	}

	/**
	 * Stores a newly calculated status. A step down from green or amber is recorded as an event (once per
	 * change: staying amber records nothing).
	 *
	 * @param array  $goal       Goal (with its stored status).
	 * @param array  $eval       From evaluate().
	 * @param string $busy_until Y-m-d when the member is in a busy period now, else ''.
	 * @return array|null The event, when one was recorded.
	 */
	public static function store_status( $goal, $eval, $busy_until = '' ) {
		global $wpdb;
		$new = $eval['status'];
		$old = $goal['status'];
		if ( $new === $old || ( 'done' === $old && 'contest' === $goal['goal_type'] ) ) {
			return null;
		}
		$wpdb->update( tmmt_table( 'goals' ), array( 'status' => $new, 'status_changed_at' => current_time( 'mysql' ) ), array( 'id' => $goal['id'] ) );
		if ( ! isset( self::RANK[ $old ], self::RANK[ $new ] ) || self::RANK[ $new ] <= self::RANK[ $old ] ) {
			return null;
		}
		$events = self::events();
		$last   = $events ? end( $events ) : null;
		$event  = array(
			'id'            => $last ? $last['id'] + 1 : 1,
			'tm_id'         => $goal['tm_id'],
			'path'          => $goal['path'],
			'goal_id'       => $goal['id'],
			'goal_type'     => $goal['goal_type'],
			'target'        => $goal['target'],
			'deadline'      => $goal['deadline'],
			'from'          => $old,
			'to'            => $new,
			'left'          => $eval['left'],
			'interval_days' => $eval['interval_days'],
			'busy_until'    => $busy_until,
			'at'            => current_time( 'mysql' ),
			'notified'      => false,
		);
		$events[] = $event;
		update_option( 'tmmt_goal_events', array_slice( $events, -200 ), false );
		return $event;
	}

	/**
	 * Recorded status changes to worse.
	 *
	 * @param bool $pending_only Only the ones not marked notified yet.
	 * @return array[] id, tm_id, path, goal_id, goal_type, target, deadline, from, to, left, interval_days, busy_until, at, notified.
	 */
	public static function events( $pending_only = false ) {
		$events = get_option( 'tmmt_goal_events', array() );
		$events = is_array( $events ) ? $events : array();
		return $pending_only ? array_values( array_filter( $events, static fn( $e ) => empty( $e['notified'] ) ) ) : $events;
	}

	/**
	 * Marks an event as handled (the mentor was e-mailed, or nothing is to be sent).
	 *
	 * @param int $id Event.
	 * @return bool Found.
	 */
	public static function mark_event_notified( $id ) {
		$events = self::events();
		foreach ( $events as $i => $e ) {
			if ( (int) $e['id'] === (int) $id ) {
				$events[ $i ]['notified'] = true;
				update_option( 'tmmt_goal_events', $events, false );
				return true;
			}
		}
		return false;
	}

	/**
	 * "1 speech every 3 weeks" for a calculated status.
	 *
	 * @param array $eval From evaluate().
	 * @return string '' when there is no pace to show.
	 */
	public static function pace_text( $eval ) {
		if ( empty( $eval['interval_days'] ) || empty( $eval['left'] ) ) {
			return '';
		}
		$weeks = (int) floor( $eval['interval_days'] / 7 );
		if ( $weeks >= 2 ) {
			/* translators: %d: number of weeks. */
			return sprintf( __( '1 speech every %d weeks', 'tm-meeting-tools' ), $weeks );
		}
		if ( 1 === $weeks ) {
			return __( '1 speech every week', 'tm-meeting-tools' );
		}
		/* translators: %d: number of days. */
		return sprintf( _n( '1 speech every %d day', '1 speech every %d days', max( 1, (int) floor( $eval['interval_days'] ) ), 'tm-meeting-tools' ), max( 1, (int) floor( $eval['interval_days'] ) ) );
	}

	/**
	 * The earliest deadline per goal type, for the survey's date field and its server check. The club meets
	 * every 2 weeks and a member gives at most one speech per meeting, so N projects or speeches need N × 2
	 * weeks. A first-time role: the next synced meeting where that role is free, else 2 weeks. Event and
	 * contest: any date from today.
	 *
	 * @param array|null $progress   Path progress (TMMT_Path_Progress::calculate()), null without a path.
	 * @param string[]   $roles_held Role keys the member held.
	 * @param array[]    $open_slots TMMT_Member_Data::open_slots().
	 * @param string     $today      Y-m-d.
	 * @return array today, step_days, complete_level (level => Y-m-d), complete_path, first_role (role => Y-m-d).
	 */
	public static function earliest_deadlines( $progress, $roles_held, $open_slots, $today ) {
		$after = static fn( $n ) => wp_date( 'Y-m-d', strtotime( $today . ' 12:00' ) + $n * self::MEETING_INTERVAL_DAYS * DAY_IN_SECONDS );
		$out   = array(
			'today'          => $today,
			'step_days'      => self::MEETING_INTERVAL_DAYS,
			'complete_level' => array(),
			'complete_path'  => $today,
			'first_role'     => array(),
		);
		for ( $level = 1; $level <= 5; $level++ ) {
			$out['complete_level'][ $level ] = $after( $progress ? TMMT_Path_Progress::items_left( $progress, $level ) : 0 );
		}
		$out['complete_path'] = $out['complete_level'][5];
		foreach ( array_keys( TMMT_Role_Ladder::labels() ) as $role ) {
			$date = in_array( $role, (array) $roles_held, true ) ? $today : $after( 1 );
			foreach ( (array) $open_slots as $slot ) {
				if ( $slot['role'] === $role && $slot['date'] >= $today && $slot['date'] < $date ) {
					$date = $slot['date'];
				}
			}
			$out['first_role'][ $role ] = $date;
		}
		return $out;
	}

	/**
	 * Earliest deadline of one goal (see earliest_deadlines()).
	 *
	 * @param string $type   Goal type.
	 * @param string $target Target.
	 * @param array  $map    From earliest_deadlines().
	 * @return string Y-m-d.
	 */
	public static function earliest_deadline( $type, $target, $map ) {
		switch ( $type ) {
			case 'complete_level':
				$level = max( 1, min( 5, (int) $target ) );
				return $map['complete_level'][ $level ];
			case 'complete_path':
				return $map['complete_path'];
			case 'speeches':
				return wp_date( 'Y-m-d', strtotime( $map['today'] . ' 12:00' ) + max( 1, min( 50, (int) $target ) ) * $map['step_days'] * DAY_IN_SECONDS );
			case 'first_role':
				return isset( $map['first_role'][ $target ] ) ? $map['first_role'][ $target ] : $map['today'];
		}
		return $map['today'];
	}

	/**
	 * Short text of a goal: "Complete Level 2", "Give 4 speeches", "First time as Toastmaster".
	 *
	 * @param array $goal Goal.
	 * @return string
	 */
	public static function title( $goal ) {
		switch ( $goal['goal_type'] ) {
			case 'complete_level':
				/* translators: %d: Pathways level. */
				return sprintf( __( 'Complete Level %d', 'tm-meeting-tools' ), (int) $goal['target'] );
			case 'complete_path':
				return __( 'Complete the path', 'tm-meeting-tools' );
			case 'speeches':
				/* translators: %d: number of speeches. */
				return sprintf( _n( 'Give %d speech', 'Give %d speeches', (int) $goal['target'], 'tm-meeting-tools' ), (int) $goal['target'] );
			case 'first_role':
				/* translators: %s: role name. */
				return sprintf( __( 'First time as %s', 'tm-meeting-tools' ), TMMT_Role_Ladder::label( $goal['target'] ) );
			case 'event':
				/* translators: %s: the event in the member's words. */
				return sprintf( __( 'Be ready for: %s', 'tm-meeting-tools' ), $goal['target'] );
			case 'contest':
				/* translators: %s: contest type. */
				return sprintf( __( 'Compete in a contest: %s', 'tm-meeting-tools' ), $goal['target'] );
		}
		return '';
	}
}
