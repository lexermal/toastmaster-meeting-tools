<?php
/**
 * Club members: name and Toastmasters member ID. The agenda editor picks people from this list.
 * The club manager syncs them from tmclub.eu (easy-Speak); tm_id is the tmclub.eu user ID. Members
 * it has not seen for the configured number of days (Settings) are removed.
 *
 * Membership: active, drifting (missed a few meetings), inactive (missed many), paused (until a date) or departed. A sync
 * sets it only when it creates the member; later it changes here, in wp-admin or by attending.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Member repository.
 */
class TMMT_Members {

	const MEMBERSHIPS = array( 'active', 'drifting', 'inactive', 'paused', 'departed' );

	/**
	 * Days after which a held meeting counts even when officers never closed it in easy-Speak (the club
	 * manager stops looking for the attendance list after the same time).
	 */
	const FINAL_AFTER_DAYS = 7;

	/**
	 * Feature flags: one per outgoing action (e-mails, writes to easy-Speak). All off by default, so a
	 * feature can be tried with one member first and then switched on for more.
	 */
	const FLAGS = array( 'email_recap', 'email_first_role', 'email_tm_prep', 'email_speech_missing', 'email_goals', 'email_mentor', 'email_offboarding', 'email_level_complete', 'email_forgot_link', 'take_role' );

	/**
	 * Stored flags (JSON list) to a clean list; unknown flags are dropped.
	 *
	 * @param string|null $raw Column value.
	 * @return string[]
	 */
	public static function decode_flags( $raw ) {
		$list = json_decode( (string) $raw, true );
		return is_array( $list ) ? array_values( array_intersect( self::FLAGS, $list ) ) : array();
	}

	/**
	 * All members, by name.
	 *
	 * @return array[] id, name, tm_id, last_synced_at (site time or null), membership, paused_until, last_attended_on, mentor_tm_id, mentor_name,
	 *                 es_username, joined_on, link_sent_at, recaps_on, mentor_mails_on, consent_feedback, feature_flags (list),
	 *                 club_roles (list, see TMMT_Board_Roles), offboarding_stage (0-3, see TMMT_Offboarding), wa_id
	 *                 (WhatsApp user, '' = not matched).
	 */
	public static function all() {
		global $wpdb;
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY name ASC, id ASC", ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'id'                => (int) $r['id'],
				'name'              => (string) $r['name'],
				'tm_id'             => (string) $r['tm_id'],
				'last_synced_at'    => null === $r['last_synced_at'] ? null : (string) $r['last_synced_at'],
				'membership'        => (string) $r['membership'],
				'paused_until'      => null === $r['paused_until'] ? null : (string) $r['paused_until'],
				'last_attended_on'  => null === $r['last_attended_on'] ? null : (string) $r['last_attended_on'],
				'mentor_tm_id'      => (string) $r['mentor_tm_id'],
				'mentor_name'       => (string) $r['mentor_name'],
				'es_username'       => (string) $r['es_username'],
				'joined_on'         => null === $r['joined_on'] ? null : (string) $r['joined_on'],
				'link_sent_at'      => null === $r['link_sent_at'] ? null : (string) $r['link_sent_at'],
				'recaps_on'         => (bool) $r['recaps_on'],
				'mentor_mails_on'   => (bool) $r['mentor_mails_on'],
				'consent_feedback'  => (bool) $r['consent_feedback'],
				'feature_flags'     => self::decode_flags( $r['feature_flags'] ),
				'club_roles'        => TMMT_Board_Roles::decode( $r['club_roles'] ),
				'offboarding_stage' => (int) $r['offboarding_stage'],
				'wa_id'             => (string) $r['wa_id'],
			),
			(array) $rows
		);
	}

	/**
	 * Cleaned fields, or an error. Membership is only included when given.
	 *
	 * @param array $data name, tm_id, optional membership, paused_until (Y-m-d), feature_flags (list), mentor_tm_id ('' = none).
	 * @return array|WP_Error
	 */
	private static function prepare( $data ) {
		$row = array(
			'name'  => tmmt_clean_line( isset( $data['name'] ) ? $data['name'] : '' ),
			'tm_id' => substr( tmmt_clean_line( isset( $data['tm_id'] ) ? $data['tm_id'] : '' ), 0, 30 ),
		);
		if ( '' === $row['name'] ) {
			return new WP_Error( 'tmmt_invalid', __( 'A member needs a name.', 'tm-meeting-tools' ), array( 'status' => 400 ) );
		}
		if ( isset( $data['feature_flags'] ) ) {
			$row['feature_flags'] = wp_json_encode( array_values( array_intersect( self::FLAGS, (array) $data['feature_flags'] ) ) );
		}
		if ( isset( $data['mentor_tm_id'] ) ) {
			$mentor = self::mentor_fields( (string) $data['mentor_tm_id'], $row['tm_id'] );
			if ( is_wp_error( $mentor ) ) {
				return $mentor;
			}
			$row += $mentor;
		}
		if ( isset( $data['membership'] ) ) {
			if ( ! in_array( $data['membership'], self::MEMBERSHIPS, true ) ) {
				return new WP_Error( 'tmmt_invalid', __( 'Unknown membership.', 'tm-meeting-tools' ), array( 'status' => 400 ) );
			}
			$row['membership']   = $data['membership'];
			$row['paused_until'] = null;
			if ( 'paused' === $row['membership'] ) {
				$until = isset( $data['paused_until'] ) ? (string) $data['paused_until'] : '';
				$date  = DateTime::createFromFormat( '!Y-m-d', $until );
				if ( ! $date || $date->format( 'Y-m-d' ) !== $until ) {
					/* translators: %s: member name. */
					return new WP_Error( 'tmmt_invalid', sprintf( __( '%s: a paused membership needs a date.', 'tm-meeting-tools' ), $row['name'] ), array( 'status' => 400 ) );
				}
				$row['paused_until'] = $until;
			}
		}
		return $row;
	}

	/**
	 * Mentor columns for a mentor picked by Toastmasters ID ('' = none). The name is copied from the
	 * members list, like the easy-Speak sync stores it.
	 *
	 * @param string $mentor_tm_id Mentor's Toastmasters ID.
	 * @param string $own_tm_id    The member's own ID (nobody mentors themselves).
	 * @return array|WP_Error mentor_tm_id, mentor_name.
	 */
	private static function mentor_fields( $mentor_tm_id, $own_tm_id ) {
		global $wpdb;
		$mentor_tm_id = substr( tmmt_clean_line( $mentor_tm_id ), 0, 30 );
		if ( '' === $mentor_tm_id ) {
			return array(
				'mentor_tm_id' => '',
				'mentor_name'  => '',
			);
		}
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM $table WHERE tm_id = %s ORDER BY id LIMIT 1", $mentor_tm_id ) );
		if ( null === $name || $mentor_tm_id === $own_tm_id ) {
			return new WP_Error( 'tmmt_invalid', __( 'Pick a mentor from the members list.', 'tm-meeting-tools' ), array( 'status' => 400 ) );
		}
		return array(
			'mentor_tm_id' => $mentor_tm_id,
			'mentor_name'  => (string) $name,
		);
	}

	/**
	 * Whether a feature flag is on for the member with this Toastmasters ID.
	 *
	 * @param string $tm_id Toastmasters ID.
	 * @param string $flag  One of FLAGS.
	 * @return bool
	 */
	public static function has_flag( $tm_id, $flag ) {
		global $wpdb;
		if ( '' === (string) $tm_id || ! in_array( $flag, self::FLAGS, true ) ) {
			return false;
		}
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT feature_flags FROM $table WHERE tm_id = %s ORDER BY id LIMIT 1", $tm_id ) );
		return in_array( $flag, self::decode_flags( $raw ), true );
	}

	/**
	 * Fields that give a member a fresh start: without them someone set back to active would at once
	 * be marked inactive again (old attendance) or deleted (old sync date).
	 *
	 * @return array
	 */
	private static function fresh_start() {
		return array(
			'last_attended_on' => current_time( 'Y-m-d' ),
			'last_synced_at'   => current_time( 'mysql' ),
		);
	}

	/**
	 * Adds a member.
	 *
	 * @param array $data See prepare().
	 * @return int|WP_Error New ID.
	 */
	public static function create( $data ) {
		global $wpdb;
		$row = self::prepare( $data );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		// Manually added members get the same grace periods as synced ones.
		$row += self::fresh_start();
		$wpdb->insert( tmmt_table( 'members' ), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Changes a member. The sync fields stay as they are, unless the member is set back to active.
	 *
	 * @param int   $id   Member.
	 * @param array $data See prepare().
	 * @return true|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;
		$row = self::prepare( $data );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT membership FROM $table WHERE id = %d", $id ) );
		if ( isset( $row['membership'] ) && 'active' === $row['membership'] && 'active' !== $old ) {
			$row += self::fresh_start();
		}
		$wpdb->update( tmmt_table( 'members' ), $row, array( 'id' => (int) $id ) );
		return true;
	}

	/**
	 * Removes a member. Agenda items keep the name they were given.
	 *
	 * @param int $id Member.
	 * @return true
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( tmmt_table( 'members' ), array( 'id' => (int) $id ), array( '%d' ) );
		return true;
	}

	/**
	 * Replaces all mentors with what easy-Speak has: members not listed have none. This also replaces
	 * a mentor picked in wp-admin, since easy-Speak is the source of truth. It does not count as seeing anyone.
	 *
	 * @param array[] $mentors List of { tm_id, mentor_tm_id, mentor_name }.
	 * @return int Members that now have a mentor.
	 */
	public static function set_mentors( $mentors ) {
		global $wpdb;
		TMMT_Cron::lock();
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( "UPDATE $table SET mentor_tm_id = '', mentor_name = ''" );
		$updated = 0;
		foreach ( (array) $mentors as $m ) {
			$uid = tmmt_clean_line( $m['tm_id'] );
			if ( '' === $uid ) {
				continue;
			}
			$row      = array(
				'mentor_tm_id' => substr( tmmt_clean_line( $m['mentor_tm_id'] ), 0, 30 ),
				'mentor_name'  => tmmt_clean_line( $m['mentor_name'] ),
			);
			$updated += (int) $wpdb->update( $table, $row, array( 'tm_id' => $uid ) );
		}
		return $updated;
	}

	/**
	 * Upserts members seen by the club manager in a meeting and stamps them as synced now.
	 * A member is matched by tm_id (the tmclub.eu user ID), else by name (case-insensitive) among
	 * members without a tm_id yet (which links them), else added.
	 *
	 * @param array[] $people List of { tm_id, name, membership?, attended_on?, es_username?, joined_on? }. Entries missing tm_id
	 *                        or name are skipped. membership only counts for new members; attended_on
	 *                        (Y-m-d) brings a drifting or inactive member back to active.
	 * @return array created, updated, members (all()).
	 */
	public static function sync( $people ) {
		global $wpdb;
		TMMT_Cron::lock();
		$table   = tmmt_table( 'members' );
		$now     = current_time( 'mysql' );
		$created = 0;
		$updated = 0;
		foreach ( (array) $people as $person ) {
			$person = (array) $person;
			$uid    = substr( tmmt_clean_line( isset( $person['tm_id'] ) ? $person['tm_id'] : '' ), 0, 30 );
			$name   = tmmt_clean_line( isset( $person['name'] ) ? $person['name'] : '' );
			if ( '' === $uid || '' === $name ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE tm_id = %s ORDER BY id LIMIT 1", $uid ) );
			if ( ! $id ) {
				// LOWER() on both sides so the match does not depend on the table collation.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE tm_id = '' AND LOWER(name) = LOWER(%s) ORDER BY id LIMIT 1", $name ) );
			}
			$row = array(
				'name'           => $name,
				'tm_id'          => $uid,
				'last_synced_at' => $now,
			);
			// Only set when given: the frequent meeting syncs don't know them, the weekly member sync does.
			if ( ! empty( $person['es_username'] ) ) {
				$row['es_username'] = substr( tmmt_clean_line( $person['es_username'] ), 0, 100 );
			}
			$joined = isset( $person['joined_on'] ) ? (string) $person['joined_on'] : '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $joined ) ) {
				$row['joined_on'] = $joined;
			}
			$attended = isset( $person['attended_on'] ) ? (string) $person['attended_on'] : '';
			if ( $id ) {
				$wpdb->update( $table, $row, array( 'id' => (int) $id ) );
				if ( '' !== $attended ) {
					// Only a newer attendance counts, so an old meeting never reactivates anyone.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
					$wpdb->query( $wpdb->prepare( "UPDATE $table SET membership = IF(membership IN ('drifting', 'inactive'), 'active', membership), last_attended_on = %s WHERE id = %d AND (last_attended_on IS NULL OR last_attended_on < %s)", $attended, $id, $attended ) );
				}
				++$updated;
			} else {
				$membership = isset( $person['membership'] ) ? $person['membership'] : '';
				// A pause needs a date, which easy-Speak does not have.
				$row['membership']       = in_array( $membership, array( 'inactive', 'departed' ), true ) ? $membership : 'active';
				$row['last_attended_on'] = '' !== $attended ? $attended : current_time( 'Y-m-d' );
				$wpdb->insert( $table, $row );
				++$created;
			}
		}
		return array(
			'created' => $created,
			'updated' => $updated,
			'members' => self::all(),
		);
	}

	/**
	 * SQL for "completed meetings member m missed", for a query on the members table with the alias m.
	 * Shared by the status (refresh_memberships()) and the reminders (missed_counts()), so they can never
	 * disagree.
	 *
	 * A meeting only counts once its attendance is final: before officers close it in easy-Speak only
	 * RSVPs and role holders are known, and someone who came without an RSVP would look absent. Final
	 * means the club manager said so (attendance_final) or the meeting is FINAL_AFTER_DAYS old.
	 *
	 * @return string Prepared subquery.
	 */
	private static function missed_sql() {
		global $wpdb;
		$meetings = tmmt_table( 'meetings' );
		$today    = current_time( 'Y-m-d' );
		$final    = ( new DateTimeImmutable( $today, wp_timezone() ) )->modify( '-' . self::FINAL_AFTER_DAYS . ' days' )->format( 'Y-m-d' );
		// A meeting can be marked completed ahead of its date by hand; it was not missed yet. Imported
		// meetings only hold old speeches, nobody could attend them.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return $wpdb->prepare( "(SELECT COUNT(*) FROM $meetings t WHERE t.status = 'completed' AND t.source = 'live' AND t.meeting_date > m.last_attended_on AND t.meeting_date <= %s AND (t.attendance_final = 1 OR t.meeting_date <= %s))", $today, $final );
	}

	/**
	 * Completed meetings each member missed in a row (see missed_sql()), whatever their membership.
	 *
	 * @return array<string,int> tm_id => meetings missed. Members without a tm_id are left out.
	 */
	public static function missed_counts() {
		global $wpdb;
		$table = tmmt_table( 'members' );
		$sql   = self::missed_sql();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and a prepared subquery.
		$rows = $wpdb->get_results( "SELECT m.tm_id, $sql AS missed FROM $table m WHERE m.tm_id <> '' AND m.last_attended_on IS NOT NULL", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['tm_id'] ] = (int) $r['missed'];
		}
		return $out;
	}

	/**
	 * Ends pauses whose date has come, and marks members drifting (default 3) or inactive (default 8)
	 * once they missed that many completed meetings (Settings). Runs in the daily job (TMMT_Cron),
	 * before prune_inactive().
	 */
	public static function refresh_memberships() {
		global $wpdb;
		$table = tmmt_table( 'members' );
		$fresh = self::fresh_start();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET membership = 'active', paused_until = NULL, last_attended_on = %s, last_synced_at = %s WHERE membership = 'paused' AND paused_until <= %s", $fresh['last_attended_on'], $fresh['last_synced_at'], $fresh['last_attended_on'] ) );
		$missed = self::missed_sql();
		// Inactive first: someone past both limits must not end up as drifting.
		$steps = array(
			array( 'inactive', "'active', 'drifting'", tmmt_member_inactive_meetings() ),
			array( 'drifting', "'active'", tmmt_member_drifting_meetings() ),
		);
		foreach ( $steps as list( $to, $from, $limit ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names, fixed values and a prepared subquery only.
			$wpdb->query( $wpdb->prepare( "UPDATE $table m SET membership = '$to' WHERE m.membership IN ($from) AND m.last_attended_on IS NOT NULL AND $missed >= %d", $limit ) );
		}
	}

	/**
	 * Deletes members not synced for the number of days set in Settings (default 270).
	 * Members with no last_synced_at and paused members are kept. Runs in the daily job (TMMT_Cron).
	 */
	public static function prune_inactive() {
		global $wpdb;
		$after = tmmt_member_inactive_days() * DAY_IN_SECONDS;
		$table = tmmt_table( 'members' );
		// last_synced_at is stored in site time (current_time( 'mysql' )), so compare in site time too.
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - $after );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE membership <> 'paused' AND last_synced_at IS NOT NULL AND last_synced_at < %s", $cutoff ) );
	}
}
