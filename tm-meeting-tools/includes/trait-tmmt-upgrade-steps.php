<?php
/**
 * The one-off data changes of earlier versions, run by TMMT_Install::maybe_upgrade().
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upgrade steps.
 */
trait TMMT_Upgrade_Steps {

	/**
	 * Version 14 takes the parts' start times from easy-Speak, so the Speaker Introductions point (only
	 * there to make the calculated times add up) goes. Lines somebody holds or with results stay, and
	 * then so does the agenda point.
	 */
	private static function remove_speaker_introductions() {
		global $wpdb;
		$role = TMMT_Roles::find_by_name( __( 'Speaker Introductions', 'tm-meeting-tools' ) );
		if ( ! $role ) {
			return;
		}
		$items = tmmt_table( 'agenda_items' );
		$sql   = "DELETE FROM $items WHERE role_type_id = %d AND person_name = ''";
		foreach ( array( 'timings', 'filler_counts', 'feedback' ) as $t ) {
			$sql .= " AND id NOT IN (SELECT agenda_item_id FROM " . tmmt_table( $t ) . ' WHERE agenda_item_id IS NOT NULL)';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names and fixed fragments only.
		$wpdb->query( $wpdb->prepare( $sql, $role['id'] ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $items WHERE role_type_id = %d LIMIT 1", $role['id'] ) ) ) {
			$wpdb->delete( tmmt_table( 'role_types' ), array( 'id' => $role['id'] ), array( '%d' ) );
		}
	}

	/**
	 * Version 13 made the sync leave unused speaker and evaluator slots off the agenda. Forgetting the
	 * hashes makes the next sync rewrite the meetings still to come, although easy-Speak did not change.
	 */
	private static function resync_upcoming_meetings() {
		global $wpdb;
		$table = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET sync_hash = '' WHERE meeting_date >= %s", current_time( 'Y-m-d' ) ) );
	}

	/**
	 * Version 12 brought the default agenda in line with easy-Speak: a longer Grammarian introduction and
	 * Table Topics, plus Club Business, also on meetings still to come. Role
	 * times the club changed itself stay.
	 */
	private static function match_easyspeak_agenda() {
		global $wpdb;
		$roles    = self::default_roles();
		$table    = tmmt_table( 'role_types' );
		$old_red  = array(
			5 => 120,
			8 => 180,
		);
		foreach ( $old_red as $i => $red ) {
			$wpdb->update(
				$table,
				array(
					'green_sec'  => $roles[ $i ][2],
					'yellow_sec' => $roles[ $i ][3],
					'red_sec'    => $roles[ $i ][4],
				),
				array(
					'name'    => $roles[ $i ][0],
					'red_sec' => $red,
				)
			);
		}
		foreach ( array( 14 ) as $i ) {
			$r = $roles[ $i ];
			if ( ! TMMT_Roles::find_by_name( $r[0] ) ) {
				$wpdb->insert(
					$table,
					array(
						'name'       => $r[0],
						'category'   => $r[1],
						'green_sec'  => $r[2],
						'yellow_sec' => $r[3],
						'red_sec'    => $r[4],
						'sort_order' => $r[6],
						'timed'      => 0,
					)
				);
			}
		}
		$meetings = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $meetings WHERE meeting_date >= %s AND status <> 'completed' AND source = 'live'", current_time( 'Y-m-d' ) ) );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			self::add_new_agenda_points( $id );
		}
	}

	/**
	 * Club Business at the end, if the meeting has speeches and lacks it.
	 *
	 * @param int $meeting_id Meeting.
	 */
	private static function add_new_agenda_points( $meeting_id ) {
		$name   = self::default_roles()[14][0];
		$agenda = TMMT_Meetings::items( $meeting_id );
		$role   = TMMT_Roles::find_by_name( $name );
		if ( $role && in_array( 'speech', wp_list_pluck( $agenda, 'category' ), true ) && ! in_array( $name, wp_list_pluck( $agenda, 'role_name' ), true ) ) {
			TMMT_Meetings::add_item( $meeting_id, array( 'role_type_id' => $role['id'] ) );
		}
	}

	/**
	 * Version 2 added the "timed" flag (default on). Turn it off for the default roles that the
	 * timekeeper does not time, matched by their default names.
	 */
	private static function untime_default_roles() {
		global $wpdb;
		foreach ( self::default_roles() as $r ) {
			if ( ! $r[5] ) {
				$wpdb->update( tmmt_table( 'role_types' ), array( 'timed' => 0 ), array( 'name' => $r[0] ), array( '%d' ), array( '%s' ) );
			}
		}
	}

	/**
	 * Version 6 gave Meet and Greet its 15 minutes: the meeting start (from tmclub.eu) is when Meet
	 * and Greet begins, so with 0 seconds every later start time on the agenda was 15 minutes early.
	 * Only touches the untouched default (0 seconds).
	 */
	private static function time_meet_and_greet() {
		global $wpdb;
		$wpdb->update(
			tmmt_table( 'role_types' ),
			array(
				'green_sec'  => 900,
				'yellow_sec' => 900,
				'red_sec'    => 900,
			),
			array(
				'name'    => self::default_roles()[0][0],
				'red_sec' => 0,
			),
			array( '%d', '%d', '%d' ),
			array( '%s', '%d' )
		);
	}

	/**
	 * Version 6 added last_synced_at; members not synced within the configured period are pruned,
	 * rows with NULL never are. Stamp the existing members with "now" so they get the same grace
	 * period as everyone else and are removed if the club manager sync never sees them.
	 */
	private static function stamp_existing_members() {
		global $wpdb;
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET last_synced_at = %s WHERE last_synced_at IS NULL", current_time( 'mysql' ) ) );
	}

	/**
	 * Version 9 added membership. Missed meetings are counted from today for existing members. The
	 * delete period went from 60 to 270 days; a saved 60 is the old default (saving the settings form
	 * stored it), so it is dropped. Any other saved value was chosen on purpose and stays.
	 */
	private static function upgrade_memberships() {
		global $wpdb;
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET last_attended_on = %s WHERE last_attended_on IS NULL", current_time( 'Y-m-d' ) ) );
		if ( 60 === (int) get_option( 'tmmt_member_inactive_days' ) ) {
			delete_option( 'tmmt_member_inactive_days' );
		}
	}

	/**
	 * Version 10 links results to members by Toastmasters ID instead of the display name. Existing rows
	 * get it where their name matches exactly one member that has an ID; ambiguous names stay unlinked
	 * rather than guessing, since a wrong link would show one member's feedback to another.
	 */
	private static function backfill_tm_ids() {
		global $wpdb;
		$members = tmmt_table( 'members' );
		$unique  = "SELECT name, MIN(tm_id) AS tm_id FROM $members WHERE tm_id <> '' GROUP BY name HAVING COUNT(*) = 1";
		foreach ( array( 'agenda_items', 'timings', 'filler_counts', 'feedback' ) as $t ) {
			$table = tmmt_table( $t );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
			$wpdb->query( "UPDATE $table x JOIN ($unique) m ON m.name = x.person_name SET x.tm_id = m.tm_id WHERE x.tm_id = '' AND x.person_name <> ''" );
		}
	}

	/**
	 * The Grammarian's free-text "notes" became "to_improve" (what could be said better).
	 */
	private static function rename_filler_notes() {
		global $wpdb;
		$table = tmmt_table( 'filler_counts' );
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $table LIKE %s", 'notes' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE $table CHANGE notes to_improve text NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}
