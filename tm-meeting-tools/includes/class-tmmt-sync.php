<?php
/**
 * Meetings pushed by the club manager (bridge) from easy-Speak in one call: meeting, agenda slots
 * (filled or empty) and attendance. Matched by easy-Speak's meeting ID, so pushing the same meeting
 * again changes nothing; with a hash per meeting, an unchanged meeting is not even written.
 *
 * Old speeches (outside the synced window) come as meetings with source "imported" that hold only
 * their speech items.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * easy-Speak meeting sync.
 */
class TMMT_Sync {

	const ANSWERS = array( '', 'yes', 'no', 'maybe' );

	/**
	 * Upserts meetings.
	 *
	 * @param array[] $meetings See sync_one().
	 * @return array[] es_meeting_id, meeting_id, status (created|updated|unchanged|error), warnings, error.
	 */
	public static function meetings( $meetings ) {
		TMMT_Cron::lock();
		$out = array();
		foreach ( (array) $meetings as $m ) {
			$res = self::sync_one( (array) $m );
			if ( is_wp_error( $res ) ) {
				$res = array(
					'es_meeting_id' => isset( $m['es_meeting_id'] ) ? (string) $m['es_meeting_id'] : '',
					'meeting_id'    => null,
					'status'        => 'error',
					'warnings'      => array(),
					'error'         => $res->get_error_message(),
				);
			}
			$out[] = $res;
		}
		// Progress, goal status and every member's open-slot recommendation depend on the meetings.
		if ( array_intersect( array( 'created', 'updated' ), array_column( $out, 'status' ) ) ) {
			TMMT_Summary::flush_cache();
			TMMT_Summary::rebuild_all();
		}
		return $out;
	}

	/**
	 * Upserts one meeting.
	 *
	 * @param array $m es_meeting_id, date, time, theme, description, source (live|imported), hash, items, attendance.
	 *                 items: role_type_id or role (agenda point name), slot, es_role_item_id, tm_id,
	 *                 person_name, speech_title, path_name, level, project, green_sec, red_sec.
	 *                 attendance: tm_id, answer (yes|no|maybe|''), attended. Left out = not touched.
	 *                 attendance_final: officers closed the meeting in easy-Speak, so attendance is real.
	 * @return array|WP_Error
	 */
	private static function sync_one( $m ) {
		global $wpdb;
		$table  = tmmt_table( 'meetings' );
		$es_id  = substr( tmmt_clean_line( isset( $m['es_meeting_id'] ) ? $m['es_meeting_id'] : '' ), 0, 30 );
		$source = isset( $m['source'] ) && 'imported' === $m['source'] ? 'imported' : 'live';
		$hash   = substr( tmmt_clean_line( isset( $m['hash'] ) ? $m['hash'] : '' ), 0, 64 );
		if ( '' === $es_id ) {
			return new WP_Error( 'tmmt_invalid', __( 'A synced meeting needs its easy-Speak ID.', 'tm-meeting-tools' ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, sync_hash FROM $table WHERE es_meeting_id = %s", $es_id ), ARRAY_A );
		if ( $row && '' !== $hash && $hash === $row['sync_hash'] ) {
			return self::result( $es_id, (int) $row['id'], 'unchanged' );
		}
		$fields = array_intersect_key( $m, array_flip( array( 'date', 'time', 'theme', 'description' ) ) );
		foreach ( array( 'theme', 'description' ) as $key ) {
			if ( isset( $fields[ $key ] ) && '' === trim( (string) $fields[ $key ] ) ) {
				// Empty on easy-Speak must not wipe what the officers typed here.
				unset( $fields[ $key ] );
			}
		}
		$id = $row ? (int) $row['id'] : 0;
		if ( ! $id && 'live' === $source && ! empty( $m['date'] ) ) {
			// A meeting made by hand (or by the older sync) on the same day becomes the synced one.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE meeting_date = %s AND es_meeting_id IS NULL AND source = 'live' ORDER BY id LIMIT 1", $m['date'] ) );
		}
		$status = $id ? 'updated' : 'created';
		if ( $id ) {
			$res = $fields ? TMMT_Meetings::update( $id, $fields ) : true;
		} else {
			// Live meetings start from the standard agenda, so Break, reports etc. are there too.
			$res = TMMT_Meetings::create( $fields + array( 'template' => 'imported' === $source ? 'empty' : 'standard' ) );
			$id  = is_wp_error( $res ) ? 0 : $res['id'];
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$update = array(
			'es_meeting_id' => $es_id,
			'source'        => $source,
			'sync_hash'     => $hash,
			'synced_at'     => current_time( 'mysql' ),
		);
		// An old speech is history: nothing will be timed or evaluated there any more. The same goes for a
		// live meeting whose day has passed (the backfill sends past meetings): it must count as held, or
		// members would be marked as missing meetings that never "completed".
		$date = $id ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT meeting_date FROM $table WHERE id = %d", $id ) ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 'imported' === $source || ( '' !== $date && $date < current_time( 'Y-m-d' ) ) ) {
			$update['status'] = 'completed';
		}
		if ( isset( $m['attendance_final'] ) ) {
			// Until then the meeting does not count as missed for anyone (TMMT_Members::missed_sql()).
			$update['attendance_final'] = $m['attendance_final'] ? 1 : 0;
		}
		if ( isset( $m['section_starts'] ) ) {
			$starts                   = array_filter(
				array_intersect_key( (array) $m['section_starts'], array_flip( TMMT_Meetings::SECTIONS ) ),
				static fn( $t ) => (bool) preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', (string) $t )
			);
			$update['section_starts'] = $starts ? wp_json_encode( $starts ) : null;
		}
		if ( isset( $m['venue'] ) ) {
			$update['venue'] = tmmt_clean_line( $m['venue'] );
		}
		if ( isset( $m['open_speech_slots'] ) ) {
			$update['open_speech_slots'] = max( 0, min( 20, (int) $m['open_speech_slots'] ) );
		}
		$wpdb->update( $table, $update, array( 'id' => $id ) );
		$warnings = self::items( $id, isset( $m['items'] ) ? (array) $m['items'] : array() );
		if ( isset( $m['attendance'] ) ) {
			self::attendance( $id, (array) $m['attendance'] );
		}
		return self::result( $es_id, $id, $status, $warnings );
	}

	/**
	 * Result row of one meeting.
	 *
	 * @param string   $es_id    easy-Speak meeting ID.
	 * @param int      $id       Meeting.
	 * @param string   $status   created|updated|unchanged.
	 * @param string[] $warnings Items that were skipped.
	 * @return array
	 */
	private static function result( $es_id, $id, $status, $warnings = array() ) {
		return array(
			'es_meeting_id' => $es_id,
			'meeting_id'    => $id,
			'status'        => $status,
			'warnings'      => $warnings,
			'error'         => '',
		);
	}

	/**
	 * Fills the agenda slots. A slot is found by its easy-Speak role item and slot, else it takes the
	 * first agenda item of that agenda point that no easy-Speak slot holds yet (the standard agenda's
	 * empty lines), else it is added after the last item of that agenda point (a first Table Topic slot after the Table Topics Master).
	 * Speaker and evaluator slots nobody needs are removed afterwards. Items added on the day
	 * (table topic speakers from the timer) are never touched.
	 *
	 * @param int     $meeting_id Meeting.
	 * @param array[] $items      Slots from easy-Speak.
	 * @return string[] Warnings.
	 */
	private static function items( $meeting_id, $items ) {
		global $wpdb;
		$table    = tmmt_table( 'agenda_items' );
		$warnings = array();
		$taken    = array();
		$pending  = array();
		foreach ( $items as $n => $raw ) {
			$raw  = (array) $raw;
			$role = ! empty( $raw['role_type_id'] ) ? TMMT_Roles::get( (int) $raw['role_type_id'] ) : TMMT_Roles::find_by_name( isset( $raw['role'] ) ? (string) $raw['role'] : '' );
			if ( ! $role ) {
				/* translators: 1: item number, 2: role name. */
				$warnings[] = sprintf( __( 'Item %1$d: unknown agenda point "%2$s", skipped.', 'tm-meeting-tools' ), $n + 1, isset( $raw['role'] ) ? $raw['role'] : '' );
				continue;
			}
			$es_item = substr( tmmt_clean_line( isset( $raw['es_role_item_id'] ) ? $raw['es_role_item_id'] : '' ), 0, 30 );
			$slot    = isset( $raw['slot'] ) ? max( 0, (int) $raw['slot'] ) : 0;
			$id      = 0;
			if ( '' !== $es_item ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE meeting_id = %d AND role_type_id = %d AND es_role_item_id = %s AND slot = %d LIMIT 1", $meeting_id, $role['id'], $es_item, $slot ) );
			}
			if ( $id ) {
				$taken[ $id ] = true;
			}
			$pending[] = array( $id, $role, $es_item, $slot, $raw );
		}
		// Second pass, so a slot already linked is never handed to another one first.
		foreach ( $pending as list( $id, $role, $es_item, $slot, $raw ) ) {
			if ( ! $id ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$free = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE meeting_id = %d AND role_type_id = %d AND is_adhoc = 0 AND es_role_item_id = '' ORDER BY position, id", $meeting_id, $role['id'] ) );
				$free = array_values( array_filter( array_map( 'intval', $free ), static fn( $i ) => ! isset( $taken[ $i ] ) ) );
				$id   = $free ? $free[0] : 0;
			}
			if ( ! $id ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE meeting_id = %d AND role_type_id = %d ORDER BY position DESC, id DESC LIMIT 1", $meeting_id, $role['id'] ) );
				// The first Table Topic slot of a meeting goes with the Table Topics, not to the end of the
				// agenda, where it would open a second Table Topics section.
				if ( ! $after && 'table_topic' === $role['category'] ) {
					$tt    = array_filter( TMMT_Meetings::items( $meeting_id ), static fn( $i ) => 'table_topic' === $i['category'] );
					$after = $tt ? end( $tt )['id'] : 0;
				}
				$added = TMMT_Meetings::add_item( $meeting_id, array( 'role_type_id' => $role['id'] ) + ( $after ? array( 'after_item_id' => $after ) : array() ) );
				if ( is_wp_error( $added ) ) {
					$warnings[] = $added->get_error_message();
					continue;
				}
				$id = $added['id'];
			}
			$taken[ $id ] = true;
			self::fill_item( $id, $es_item, $slot, $raw );
		}
		self::remove_unused_slots( $meeting_id );
		return $warnings;
	}

	/**
	 * Takes the speaker and evaluator slots nobody needs off the agenda, so no tool lists them. A later
	 * sync adds a slot again once someone signs up. A slot with a speech title or recorded results stays.
	 *
	 * @param int $meeting_id Meeting.
	 */
	private static function remove_unused_slots( $meeting_id ) {
		global $wpdb;
		$agenda = TMMT_Meetings::items( $meeting_id );
		$unused = TMMT_Meetings::unused_slots( $agenda );
		foreach ( $agenda as $item ) {
			if ( ! in_array( $item['id'], $unused, true ) || '' !== $item['speech_title'] ) {
				continue;
			}
			foreach ( array( 'timings', 'filler_counts', 'feedback' ) as $table ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . tmmt_table( $table ) . ' WHERE agenda_item_id = %d LIMIT 1', $item['id'] ) ) ) {
					continue 2;
				}
			}
			TMMT_Meetings::remove_item( $item['id'] );
		}
	}

	/**
	 * Writes one slot. The speech title from easy-Speak only fills an empty one: officers may have
	 * written a better one here.
	 *
	 * @param int    $id      Agenda item.
	 * @param string $es_item easy-Speak role item ID.
	 * @param int    $slot    Slot.
	 * @param array  $raw     Pushed fields.
	 */
	private static function fill_item( $id, $es_item, $slot, $raw ) {
		global $wpdb;
		$table = tmmt_table( 'agenda_items' );
		$level = isset( $raw['level'] ) && '' !== $raw['level'] && null !== $raw['level'] ? max( 1, min( 5, (int) $raw['level'] ) ) : null;
		if ( null === $level ) {
			// easy-Speak's speech list (imported speeches) has no level: take it from the Pathways structure.
			$level = TMMT_Pathways::level_for( isset( $raw['path_name'] ) ? (string) $raw['path_name'] : '', isset( $raw['project'] ) ? (string) $raw['project'] : '' );
		}
		$row   = array(
			'es_role_item_id' => $es_item,
			'slot'            => $slot,
			'person_name'     => tmmt_clean_line( isset( $raw['person_name'] ) ? $raw['person_name'] : '' ),
			'tm_id'           => substr( tmmt_clean_line( isset( $raw['tm_id'] ) ? $raw['tm_id'] : '' ), 0, 30 ),
			'path_name'       => tmmt_clean_line( isset( $raw['path_name'] ) ? $raw['path_name'] : '' ),
			'level'           => $level,
			'project'         => tmmt_clean_line( isset( $raw['project'] ) ? $raw['project'] : '' ),
		);
		$title = tmmt_clean_line( isset( $raw['speech_title'] ) ? $raw['speech_title'] : '' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$old = $wpdb->get_row( $wpdb->prepare( "SELECT tm_id, speech_title FROM $table WHERE id = %d", $id ), ARRAY_A );
		// Someone else took the slot: the previous speaker's title and description are not theirs.
		$changed = '' !== (string) $old['tm_id'] && $old['tm_id'] !== $row['tm_id'];
		$current = $changed ? '' : (string) $old['speech_title'];
		if ( $changed ) {
			$row['speech_title']       = '';
			$row['speech_description'] = '';
		}
		if ( isset( $raw['speech_description'] ) ) {
			$row['speech_description'] = mb_substr( trim( sanitize_textarea_field( (string) $raw['speech_description'] ) ), 0, 1000 );
		}
		if ( '' !== $title && '' === $current ) {
			$row['speech_title'] = $title;
		}
		$green = isset( $raw['green_sec'] ) ? (int) $raw['green_sec'] : 0;
		$red   = isset( $raw['red_sec'] ) ? (int) $raw['red_sec'] : 0;
		if ( $green > 0 && $red >= $green ) {
			$row['green_sec']  = $green;
			$row['yellow_sec'] = (int) ( ( $green + $red ) / 2 );
			$row['red_sec']    = $red;
		} elseif ( '' === $row['person_name'] ) {
			// A vacated slot must not keep the timing of the speech that was there.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$speech = $wpdb->get_var( $wpdb->prepare( 'SELECT r.category FROM ' . $table . ' i JOIN ' . tmmt_table( 'role_types' ) . ' r ON r.id = i.role_type_id WHERE i.id = %d', $id ) );
			if ( 'speech' === $speech ) {
				$row['green_sec']  = null;
				$row['yellow_sec'] = null;
				$row['red_sec']    = null;
			}
		}
		$wpdb->update( $table, $row, array( 'id' => $id ) );
	}

	/**
	 * Replaces the meeting's attendance rows.
	 *
	 * @param int     $meeting_id Meeting.
	 * @param array[] $rows       tm_id, answer, attended.
	 */
	private static function attendance( $meeting_id, $rows ) {
		global $wpdb;
		$table = tmmt_table( 'meeting_attendance' );
		$wpdb->delete( $table, array( 'meeting_id' => $meeting_id ), array( '%d' ) );
		$seen = array();
		foreach ( $rows as $r ) {
			$r     = (array) $r;
			$tm_id = substr( tmmt_clean_line( isset( $r['tm_id'] ) ? $r['tm_id'] : '' ), 0, 30 );
			if ( '' === $tm_id || isset( $seen[ $tm_id ] ) ) {
				continue;
			}
			$seen[ $tm_id ] = true;
			$answer         = isset( $r['answer'] ) && in_array( $r['answer'], self::ANSWERS, true ) ? $r['answer'] : '';
			$wpdb->insert(
				$table,
				array(
					'meeting_id' => $meeting_id,
					'tm_id'      => $tm_id,
					'answer'     => $answer,
					'attended'   => empty( $r['attended'] ) ? 0 : 1,
				)
			);
		}
	}

	/**
	 * Attendance of a meeting.
	 *
	 * @param int $meeting_id Meeting.
	 * @return array[] tm_id, answer, attended.
	 */
	public static function get_attendance( $meeting_id ) {
		global $wpdb;
		$table = tmmt_table( 'meeting_attendance' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT tm_id, answer, attended FROM $table WHERE meeting_id = %d ORDER BY tm_id", $meeting_id ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'tm_id'    => (string) $r['tm_id'],
				'answer'   => (string) $r['answer'],
				'attended' => (bool) $r['attended'],
			),
			(array) $rows
		);
	}
}
