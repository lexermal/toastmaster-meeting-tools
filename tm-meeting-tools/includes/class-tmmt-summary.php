<?php
/**
 * The precalculated member summary (table member_summary): one row per member (path_name '') and one per
 * member and Pathways path. Calculated once, after every sync that changed something, once a day in the
 * daily job (TMMT_Cron; deadlines move closer without new data) and when the member changes something on the page. The
 * progress page and the admin overview only read it.
 *
 * Member row data: see build(). Path row data: path, name, progress, speeches, goal, goal_eval, survey.
 * Feedback texts and stars are not copied here: they are read live, so the retention rules still apply.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Member summary.
 */
class TMMT_Summary {

	/** How many recaps the sent-topics log keeps (the rules look at the last 2). */
	const SENT_KEEP = 10;

	/** @var array[]|null Open slots, cached per request. */
	private static $slots = null;

	/** @var array|null Resources by topic, cached per request. */
	private static $resources = null;

	/**
	 * Stored summary.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path id, '' for the member row.
	 * @return array|null
	 */
	public static function get( $tm_id, $path_id = '' ) {
		global $wpdb;
		$table = tmmt_table( 'member_summary' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM $table WHERE tm_id = %s AND path_name = %s", $tm_id, $path_id ) );
		$out = json_decode( (string) $raw, true );
		return is_array( $out ) ? $out : null;
	}

	/**
	 * Member rows of everyone (admin overview), by Toastmasters ID.
	 *
	 * @return array<string,array>
	 */
	public static function all_members() {
		global $wpdb;
		$table = tmmt_table( 'member_summary' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT tm_id, data FROM $table WHERE path_name = ''", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$data = json_decode( (string) $r['data'], true );
			if ( is_array( $data ) ) {
				$out[ $r['tm_id'] ] = $data;
			}
		}
		return $out;
	}

	/**
	 * Path rows of everyone.
	 *
	 * @return array[] tm_id, path (id), data.
	 */
	public static function all_paths() {
		global $wpdb;
		$table = tmmt_table( 'member_summary' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT tm_id, path_name, data FROM $table WHERE path_name <> ''", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$data = json_decode( (string) $r['data'], true );
			if ( ! empty( $data['progress'] ) ) {
				$out[] = array(
					'tm_id' => (string) $r['tm_id'],
					'path'  => (string) $r['path_name'],
					'data'  => $data,
				);
			}
		}
		return $out;
	}

	/**
	 * Writes one row.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path id or ''.
	 * @param array  $data    Data.
	 */
	private static function store( $tm_id, $path_id, $data ) {
		global $wpdb;
		$table = tmmt_table( 'member_summary' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "INSERT INTO $table (tm_id, path_name, data, updated_at) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)", $tm_id, $path_id, wp_json_encode( $data ), current_time( 'mysql' ) ) );
	}

	/**
	 * The daily job (TMMT_Cron): recalculates every member.
	 */
	public static function daily() {
		self::flush_cache();
		self::rebuild_all();
	}

	/**
	 * Recalculates every member who is still around (not departed).
	 *
	 * @return int Members done.
	 */
	public static function rebuild_all() {
		$done = 0;
		foreach ( TMMT_Members::all() as $m ) {
			if ( '' !== $m['tm_id'] && 'departed' !== $m['membership'] ) {
				self::rebuild( $m['tm_id'] );
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Recalculates one member: progress per path, goal status (status changes to worse are recorded),
	 * fillers, roles, attendance and the recommendation.
	 *
	 * @param string $tm_id Member.
	 * @return array|null The member row data, null when there is no such member.
	 */
	public static function rebuild( $tm_id ) {
		global $wpdb;
		$tm_id  = (string) $tm_id;
		$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => $tm_id ) );
		$member = reset( $member );
		if ( '' === $tm_id || ! $member ) {
			return null;
		}
		$today = current_time( 'Y-m-d' );
		$items = TMMT_Member_Data::items( $tm_id );
		$past  = array_values( array_filter( $items, static fn( $i ) => $i['date'] < $today || $i['completed'] ) );
		$next  = array_values( array_filter( $items, static fn( $i ) => ! ( $i['date'] < $today || $i['completed'] ) && '' !== $i['es_meeting_id'] && 'live' === $i['source'] ) );

		// One history entry per meeting and role (Timekeeper has an introduction and a report).
		$history = array();
		foreach ( $past as $i ) {
			if ( $i['role'] ) {
				$history[ $i['meeting_id'] . ':' . $i['role'] ] = array(
					'date'       => $i['date'],
					'role'       => $i['role'],
					'meeting_id' => $i['meeting_id'],
				);
			}
		}
		$history  = array_values( $history );
		$upcoming = array();
		foreach ( $next as $i ) {
			if ( $i['role'] ) {
				$upcoming[ $i['meeting_id'] . ':' . $i['role'] ] = array(
					'date'       => $i['date'],
					'role'       => $i['role'],
					'meeting_id' => $i['meeting_id'],
					'label'      => TMMT_Role_Ladder::label( $i['role'] ),
				);
			}
		}
		$upcoming = array_values( $upcoming );

		$speech_items = array_values( array_filter( $past, static fn( $i ) => 'speaker' === $i['role'] || '' !== $i['project'] ) );
		$speeches     = array_map(
			static fn( $i ) => array(
				'path'    => $i['path'],
				'project' => $i['project'],
				'date'    => $i['date'],
			),
			array_filter( $speech_items, static fn( $i ) => '' !== $i['project'] )
		);
		$ice_breaker  = (bool) array_filter( $speeches, static fn( $s ) => 'Ice Breaker' === TMMT_Pathways::parse_project( $s['project'] )[0] );
		// A member who gave 2 speeches without an Ice Breaker on record did it elsewhere (another club, an older manual).
		$has_ice = $ice_breaker || count( $speech_items ) >= 2;
		$is_new  = ! $has_ice || ( $member['joined_on'] && TMMT_Summary_Parts::days( $member['joined_on'], $today ) < 42 );

		$talks   = TMMT_Member_Data::talks( $tm_id );
		$by_item = array();
		foreach ( $talks as $t ) {
			$by_item[ $t['item_id'] ] = $t;
		}
		$medians = TMMT_Member_Data::club_medians();

		// Paths: where they spoke, set a goal or answered the survey.
		$goals    = TMMT_Goals::for_member( $tm_id );
		$path_ids = array();
		$latest   = array();
		foreach ( $speeches as $s ) {
			$pid = TMMT_Pathways::path_id( $s['path'] );
			if ( $pid ) {
				$path_ids[ $pid ] = true;
				$latest[ $pid ]   = $s['date'];
			}
		}
		foreach ( array_merge( array_keys( $goals ), TMMT_Survey::paths( $tm_id ) ) as $pid ) {
			if ( isset( TMMT_Pathways::paths()[ $pid ] ) ) {
				$path_ids[ $pid ] = true;
			}
		}
		arsort( $latest );
		$default = $latest ? array_key_first( $latest ) : ( $path_ids ? array_key_first( $path_ids ) : null );

		$held  = array_values( array_unique( array_column( $history, 'role' ) ) );
		$paths = array();
		$worst = '';
		$rank  = array( '' => 0, 'done' => 0 ) + TMMT_Goals::RANK;
		foreach ( array_keys( $path_ids ) as $pid ) {
			$progress = TMMT_Path_Progress::calculate( $pid, $speeches );
			$survey   = TMMT_Survey::get( $tm_id, $pid );
			$goal     = isset( $goals[ $pid ] ) ? $goals[ $pid ] : null;
			$eval     = null;
			if ( $goal ) {
				$dates = array_column( array_filter( $speeches, static fn( $s ) => TMMT_Pathways::path_id( $s['path'] ) === $pid ), 'date' );
				$eval  = TMMT_Goals::evaluate(
					$goal,
					array(
						'progress'     => $progress,
						'speech_dates' => $dates,
						'roles_held'   => $held,
						'pace_days'    => TMMT_Survey::pace_days( $survey ),
					),
					$today
				);
				TMMT_Goals::store_status( $goal, $eval );
				$goal['status'] = $eval['status'];
				if ( $rank[ $eval['status'] ] > $rank[ $worst ] ) {
					$worst = $eval['status'];
				}
			}
			$paths[ $pid ] = array(
				'path'      => $pid,
				'name'      => TMMT_Pathways::paths()[ $pid ],
				'progress'  => $progress,
				'speeches'  => TMMT_Summary_Parts::path_speeches( $speech_items, $pid, $by_item ),
				'goal'      => $goal,
				'goal_eval' => $eval,
				'survey'    => $survey,
			);
			self::store( $tm_id, $pid, $paths[ $pid ] );
		}
		// Paths that are gone (e.g. a goal removed by hand) must not show stale data.
		$table = tmmt_table( 'member_summary' );
		$keep  = array_merge( array( '' ), array_keys( $paths ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name and placeholders only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE tm_id = %s AND path_name NOT IN (" . implode( ',', array_fill( 0, count( $keep ), '%s' ) ) . ')', array_merge( array( $tm_id ), $keep ) ) );

		$old       = self::get( $tm_id );
		$sent      = isset( $old['sent'] ) ? $old['sent'] : array(
			'topics'    => array(),
			'resources' => array(),
		);
		$main      = $default ? $paths[ $default ] : null;
		$member_sv = TMMT_Survey::get( $tm_id );
		$role_meetings = array_column( $history, 'meeting_id' );
		$attendance    = TMMT_Member_Data::attendance( $tm_id, $role_meetings );
		$last_speech   = $speech_items ? end( $speech_items )['date'] : null;
		$recent        = array();
		foreach ( array_slice( $sent['topics'], -2 ) as $topics ) {
			$recent = array_merge( $recent, (array) $topics );
		}

		$input = array(
			'today'             => $today,
			'is_new'            => $is_new,
			'has_ice_breaker'   => $has_ice,
			'path'              => $main ? array(
				'id'       => $default,
				'progress' => $main['progress'],
			) : null,
			'pace_days'         => TMMT_Survey::pace_days( $main ? $main['survey'] : array() ),
			'days_since_speech' => $last_speech ? TMMT_Summary_Parts::days( $last_speech, $today ) : null,
			'speeches'          => count( $speech_items ),
			'evaluations'       => count( array_keys( array_column( $history, 'role' ), 'evaluator', true ) ),
			'table_topics'      => count( array_filter( $talks, static fn( $t ) => 'table_topics' === $t['kind'] ) ),
			'attended'          => $attendance['total'],
			'last_attended'     => $attendance['last_attended'],
			'role_history'      => $history,
			'upcoming_mine'     => $upcoming,
			'open_slots'        => self::open_slots(),
			'role_every'        => TMMT_Survey::role_every( $member_sv ),
			'meeting_dates'     => TMMT_Member_Data::meeting_dates(),
			'role_try'          => $main && isset( $main['survey']['role_try'] ) ? $main['survey']['role_try'] : '',
			'role_avoid'        => $main && isset( $main['survey']['role_avoid'] ) ? $main['survey']['role_avoid'] : '',
			'latest_talk'       => TMMT_Summary_Parts::latest_talk( $talks, $medians ),
			'recent_topics'     => $recent,
			'resources'         => self::resources(),
			'sent_resource_ids' => $sent['resources'],
		);

		$data = array(
			'tm_id'             => $tm_id,
			'computed_at'       => current_time( 'mysql' ),
			'is_new'            => $is_new,
			'has_ice_breaker'   => $has_ice,
			'paths'             => array_map(
				static fn( $p ) => array(
					'id'          => $p['path'],
					'name'        => $p['name'],
					'speeches'    => $p['progress']['speeches'],
					'last_speech' => $p['progress']['last_speech'],
				),
				array_values( $paths )
			),
			'default_path'      => $default,
			'speeches_total'    => count( $speech_items ),
			'last_speech'       => $last_speech,
			'days_since_speech' => $input['days_since_speech'],
			'roles'             => TMMT_Summary_Parts::roles( $history, $today ),
			'upcoming_roles'    => $upcoming,
			'evaluations'       => $input['evaluations'],
			'table_topics'      => TMMT_Summary_Parts::table_topics( $talks ),
			'fillers'           => TMMT_Summary_Parts::fillers( $talks, $medians ),
			'attendance'        => $attendance['last'],
			'attended_last'     => count( array_filter( array_column( $attendance['last'], 'attended' ) ) ),
			'meetings_attended' => $attendance['total'],
			'last_attended'     => $attendance['last_attended'],
			'goal_status'       => $worst,
			'recommendation'    => TMMT_Recommend::run( $input ),
			'sent'              => $sent,
		);
		self::store( $tm_id, '', $data );
		return $data;
	}

	/**
	 * Open slots of the upcoming meetings, once per request (the same for every member).
	 *
	 * @return array[]
	 */
	private static function open_slots() {
		if ( null === self::$slots ) {
			self::$slots = TMMT_Member_Data::open_slots();
		}
		return self::$slots;
	}

	/**
	 * Resources by topic, once per request.
	 *
	 * @return array
	 */
	private static function resources() {
		if ( null === self::$resources ) {
			self::$resources = TMMT_Resources::by_topic();
		}
		return self::$resources;
	}

	/**
	 * Forgets the per-request caches, so a rebuild right after a sync or an admin change sees the new data.
	 */
	public static function flush_cache() {
		self::$slots     = null;
		self::$resources = null;
	}

	/**
	 * Records what a recap e-mail recommended, for "skip a topic sent in the last 2 recaps" and the
	 * resource rotation. Call once per sent recap.
	 *
	 * @param string $tm_id        Member.
	 * @param string[] $topics     Topics of the tips in that recap.
	 * @param int[]    $resource_ids Resources linked in it.
	 */
	public static function record_sent( $tm_id, $topics, $resource_ids ) {
		$data = self::get( $tm_id );
		if ( ! $data ) {
			$data = self::rebuild( $tm_id );
			if ( ! $data ) {
				return;
			}
		}
		$data['sent']['topics'][]  = array_values( array_map( 'strval', (array) $topics ) );
		$data['sent']['topics']    = array_slice( $data['sent']['topics'], -self::SENT_KEEP );
		$data['sent']['resources'] = array_slice( array_merge( $data['sent']['resources'], array_map( 'intval', (array) $resource_ids ) ), -100 );
		self::store( $tm_id, '', $data );
	}
}
