<?php
/**
 * Reads what one member did from the synced meetings (agenda items with role, speech and project, live and
 * imported), the meeting results (timings, filler words) and attendance. Only database reads; used by
 * TMMT_Summary to precalculate the progress page and the recommendation.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Member history queries.
 */
class TMMT_Member_Data {

	/** A talk shorter than this has no meaningful filler rate. */
	const MIN_TALK_SEC = 30;

	/**
	 * Every agenda item the member held, past and upcoming, one row per item.
	 *
	 * @param string $tm_id Member.
	 * @return array[] item_id, meeting_id, date, source, completed, es_meeting_id, role (key or null), role_name, category,
	 *                 title, path, level, project.
	 */
	public static function items( $tm_id ) {
		global $wpdb;
		$i = tmmt_table( 'agenda_items' );
		$m = tmmt_table( 'meetings' );
		$r = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.id, i.meeting_id, m.meeting_date, m.status, m.source, m.es_meeting_id, r.name AS role_name, r.category, i.speech_title, i.path_name, i.level, i.project FROM $i i JOIN $m m ON m.id = i.meeting_id LEFT JOIN $r r ON r.id = i.role_type_id WHERE i.tm_id = %s ORDER BY m.meeting_date, i.position, i.id", $tm_id ), ARRAY_A );
		return array_map(
			static fn( $row ) => array(
				'item_id'       => (int) $row['id'],
				'meeting_id'    => (int) $row['meeting_id'],
				'date'          => (string) $row['meeting_date'],
				'source'        => (string) $row['source'],
				'completed'     => 'completed' === $row['status'],
				'es_meeting_id' => (string) $row['es_meeting_id'],
				'role'          => TMMT_Role_Ladder::key_for( (string) $row['role_name'], (string) $row['category'] ),
				'role_name'     => (string) $row['role_name'],
				'category'      => (string) $row['category'],
				'title'         => (string) $row['speech_title'],
				'path'          => (string) $row['path_name'],
				'level'         => null === $row['level'] ? null : (int) $row['level'],
				'project'       => (string) $row['project'],
			),
			(array) $rows
		);
	}

	/**
	 * Speeches and Table Topics answers with timing and filler counts (club-wide, last 12 months, or one
	 * member's, all time). An answer counts for a member when the agenda item, its timing or its filler
	 * count is linked to them: Table Topics speakers added on the evening have no synced agenda link.
	 *
	 * @param string|null $tm_id Member, or null for everyone (club medians).
	 * @return array[] item_id, meeting_id, date, kind (speech|table_topics), tm_id, duration, green, red, counts, total, word_of_day.
	 */
	public static function talks( $tm_id = null ) {
		global $wpdb;
		$i     = tmmt_table( 'agenda_items' );
		$m     = tmmt_table( 'meetings' );
		$r     = tmmt_table( 'role_types' );
		$t     = tmmt_table( 'timings' );
		$f     = tmmt_table( 'filler_counts' );
		$today = current_time( 'Y-m-d' );
		$where = 'm.meeting_date <= %s';
		$vals  = array( $today );
		if ( null === $tm_id ) {
			$where .= ' AND m.meeting_date >= %s';
			$vals[] = wp_date( 'Y-m-d', strtotime( '-12 months' ) );
		} else {
			$where .= " AND (i.tm_id = %s OR f.tm_id = %s OR EXISTS (SELECT 1 FROM $t tt WHERE tt.agenda_item_id = i.id AND tt.tm_id = %s))";
			array_push( $vals, $tm_id, $tm_id, $tm_id );
		}
		// The latest timing of the item: the timekeeper may time a talk again.
		$sql  = "SELECT i.id, i.meeting_id, m.meeting_date, m.word_of_day, r.category, COALESCE(NULLIF(i.tm_id, ''), f.tm_id, '') AS who,
				t.duration_sec, t.green_sec, t.red_sec, f.counts, f.total
			FROM $i i JOIN $m m ON m.id = i.meeting_id JOIN $r r ON r.id = i.role_type_id
			LEFT JOIN $t t ON t.id = (SELECT MAX(t2.id) FROM $t t2 WHERE t2.agenda_item_id = i.id)
			LEFT JOIN $f f ON f.id = (SELECT MAX(f2.id) FROM $f f2 WHERE f2.agenda_item_id = i.id)
			WHERE r.category IN ('speech', 'table_topic') AND $where
			ORDER BY m.meeting_date, i.position, i.id";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $vals ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$counts = json_decode( (string) $row['counts'], true );
			$out[]  = array(
				'item_id'     => (int) $row['id'],
				'meeting_id'  => (int) $row['meeting_id'],
				'date'        => (string) $row['meeting_date'],
				'kind'        => 'speech' === $row['category'] ? 'speech' : 'table_topics',
				'tm_id'       => (string) $row['who'],
				'duration'    => null === $row['duration_sec'] ? null : (int) $row['duration_sec'],
				'green'       => null === $row['green_sec'] ? null : (int) $row['green_sec'],
				'red'         => null === $row['red_sec'] ? null : (int) $row['red_sec'],
				'counts'      => is_array( $counts ) ? array_map( 'intval', $counts ) : null,
				'total'       => null === $row['total'] ? null : (int) $row['total'],
				'word_of_day' => (string) $row['word_of_day'],
			);
		}
		return $out;
	}

	/**
	 * Fillers per minute of a talk: filler count ÷ timed duration. Null without both.
	 *
	 * @param array $talk From talks().
	 * @return float|null
	 */
	public static function filler_rate( $talk ) {
		if ( null === $talk['total'] || ! $talk['duration'] || $talk['duration'] < self::MIN_TALK_SEC ) {
			return null;
		}
		return $talk['total'] / ( $talk['duration'] / 60 );
	}

	/**
	 * Median of numbers (middle value, average of the two middle ones for an even count).
	 *
	 * @param float[] $values Values.
	 * @return float|null
	 */
	public static function median( $values ) {
		$values = array_values( (array) $values );
		$n      = count( $values );
		if ( ! $n ) {
			return null;
		}
		sort( $values );
		$mid = intdiv( $n, 2 );
		return $n % 2 ? (float) $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/**
	 * Club median of fillers per minute per kind of talk (last 12 months), once per request.
	 *
	 * @return array{speech:float|null,table_topics:float|null}
	 */
	public static function club_medians() {
		static $cache = null;
		if ( null === $cache ) {
			$rates = array(
				'speech'       => array(),
				'table_topics' => array(),
			);
			foreach ( self::talks() as $talk ) {
				$rate = self::filler_rate( $talk );
				if ( null !== $rate ) {
					$rates[ $talk['kind'] ][] = $rate;
				}
			}
			$cache = array_map( array( __CLASS__, 'median' ), $rates );
		}
		return $cache;
	}

	/**
	 * Upcoming synced meetings (the next N, admin setting) and their open role slots.
	 *
	 * @return array[] meeting_id, es_meeting_id, date, role (key), role_name, role_type_id, agenda_item_id, es_role_item_id, slot.
	 */
	public static function open_slots() {
		global $wpdb;
		$i = tmmt_table( 'agenda_items' );
		$m = tmmt_table( 'meetings' );
		$r = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $m WHERE es_meeting_id IS NOT NULL AND source = 'live' AND meeting_date >= %s ORDER BY meeting_date LIMIT %d", current_time( 'Y-m-d' ), TMMT_Email_Settings::sync_upcoming_meetings() ) );
		if ( ! $ids ) {
			return array();
		}
		$in = implode( ',', array_map( 'intval', $ids ) );
		// An easy-Speak role with two agenda points (introduction + report) is one slot: grouped by role item and slot.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and integer IDs only.
		$rows = $wpdb->get_results( "SELECT MIN(i.id) AS id, i.meeting_id, m.meeting_date, m.es_meeting_id, MIN(r.name) AS role_name, MIN(r.category) AS category, MIN(i.role_type_id) AS role_type_id, i.es_role_item_id, i.slot FROM $i i JOIN $m m ON m.id = i.meeting_id JOIN $r r ON r.id = i.role_type_id WHERE i.meeting_id IN ($in) AND i.es_role_item_id <> '' AND i.tm_id = '' AND i.person_name = '' GROUP BY i.meeting_id, m.meeting_date, m.es_meeting_id, i.es_role_item_id, i.slot ORDER BY m.meeting_date, MIN(i.position)", ARRAY_A );
		$out = array();
		foreach ( (array) $rows as $row ) {
			$role = TMMT_Role_Ladder::key_for( (string) $row['role_name'], (string) $row['category'] );
			if ( ! $role ) {
				continue;
			}
			$out[] = array(
				'meeting_id'      => (int) $row['meeting_id'],
				'es_meeting_id'   => (string) $row['es_meeting_id'],
				'date'            => (string) $row['meeting_date'],
				'role'            => $role,
				'role_name'       => (string) $row['role_name'],
				'role_type_id'    => (int) $row['role_type_id'],
				'agenda_item_id'  => (int) $row['id'],
				'es_role_item_id' => (string) $row['es_role_item_id'],
				'slot'            => (int) $row['slot'],
			);
		}
		return $out;
	}

	/**
	 * Dates of all synced meetings, past and upcoming; used to count the meetings between two roles.
	 *
	 * @return string[] Y-m-d.
	 */
	public static function meeting_dates() {
		global $wpdb;
		$m = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return $wpdb->get_col( "SELECT DISTINCT meeting_date FROM $m WHERE source = 'live'" );
	}

	/**
	 * Attendance at the last past synced meetings: there when easy-Speak says so or when they held a role.
	 *
	 * @param string $tm_id         Member.
	 * @param int[]  $role_meetings Meetings where the member held a role.
	 * @param int    $limit         Meetings.
	 * @return array{last:array[],total:int,last_attended:string|null} last: date, meeting_id, attended, answer (newest first).
	 */
	public static function attendance( $tm_id, $role_meetings, $limit = 8 ) {
		global $wpdb;
		$m     = tmmt_table( 'meetings' );
		$a     = tmmt_table( 'meeting_attendance' );
		$today = current_time( 'Y-m-d' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$recent = $wpdb->get_results( $wpdb->prepare( "SELECT m.id, m.meeting_date, a.answer, a.attended FROM $m m LEFT JOIN $a a ON a.meeting_id = m.id AND a.tm_id = %s WHERE m.source = 'live' AND m.meeting_date < %s ORDER BY m.meeting_date DESC LIMIT %d", $tm_id, $today, $limit ), ARRAY_A );
		$there  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT a.meeting_id FROM $a a JOIN $m m ON m.id = a.meeting_id WHERE a.tm_id = %s AND a.attended = 1 AND m.meeting_date < %s", $tm_id, $today ) ) );
		// phpcs:enable
		$all  = array_unique( array_merge( $there, array_map( 'intval', $role_meetings ) ) );
		$last = array();
		foreach ( (array) $recent as $row ) {
			$last[] = array(
				'date'       => (string) $row['meeting_date'],
				'meeting_id' => (int) $row['id'],
				'attended'   => ! empty( $row['attended'] ) || in_array( (int) $row['id'], $all, true ),
				'answer'     => (string) $row['answer'],
			);
		}
		$dates = array();
		if ( $all ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and integer IDs only.
			$dates = $wpdb->get_col( "SELECT meeting_date FROM $m WHERE source = 'live' AND id IN (" . implode( ',', $all ) . ')' );
		}
		return array(
			'last'          => $last,
			'total'         => count( $dates ),
			'last_attended' => $dates ? max( $dates ) : null,
		);
	}

	/**
	 * Ratings of a speech: the evaluator's stars and tip, the audience medians (only criteria with enough
	 * ratings). Read live, since feedback is deleted after the retention period.
	 *
	 * @param int $item_id Agenda item of the speech.
	 * @return array evaluator (criterion => stars), tip, evaluator_name, audience (criterion => median), rows (feedback records).
	 */
	public static function ratings( $item_id ) {
		global $wpdb;
		$table = tmmt_table( 'feedback' );
		$m     = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT x.*, m.meeting_date FROM $table x LEFT JOIN $m m ON m.id = x.meeting_id WHERE x.agenda_item_id = %d ORDER BY x.id", $item_id ), ARRAY_A );
		$rows = array_map( static fn( $r ) => TMMT_Results::format( 'feedback', $r ), (array) $rows );
		$out  = array(
			'evaluator'      => array(),
			'tip'            => '',
			'evaluator_name' => '',
			'audience'       => TMMT_Ratings::audience_medians( $rows ),
			'rows'           => $rows,
		);
		foreach ( $rows as $r ) {
			if ( 'evaluation' === $r['kind'] ) {
				$out['evaluator_name'] = $r['giver_name'];
				if ( ! empty( $r['ratings']['criteria'] ) ) {
					$out['evaluator'] = $r['ratings']['criteria'];
					$out['tip']       = isset( $r['ratings']['tip'] ) ? (string) $r['ratings']['tip'] : '';
				}
			}
		}
		return $out;
	}
}
