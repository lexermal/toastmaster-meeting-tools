<?php
/**
 * Table creation and default role seeding.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
class TMMT_Install {

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		self::seed_roles();
		TMMT_Cron::schedule();
		update_option( 'tmmt_db_version', TMMT_DB_VERSION );
	}

	/**
	 * Re-runs dbDelta when the schema version changes (plugin updated by file upload, no activation).
	 */
	public static function maybe_upgrade() {
		$from = get_option( 'tmmt_db_version' );
		if ( $from !== TMMT_DB_VERSION ) {
			// Before dbDelta: it cannot rename, it would add an empty to_improve next to the old notes column.
			if ( $from && (int) $from < 8 ) {
				self::rename_filler_notes();
			}
			self::activate();
			if ( '1' === $from ) {
				self::untime_default_roles();
			}
			if ( $from && (int) $from < 6 ) {
				self::stamp_existing_members();
				self::time_meet_and_greet();
			}
			if ( $from && (int) $from < 9 ) {
				self::upgrade_memberships();
			}
			if ( $from && (int) $from < 10 ) {
				self::backfill_tm_ids();
			}
			if ( $from && (int) $from < 12 ) {
				self::match_easyspeak_agenda();
			}
			if ( $from && (int) $from < 13 ) {
				self::resync_upcoming_meetings();
			}
			if ( $from && (int) $from < 14 ) {
				self::remove_speaker_introductions();
				self::resync_upcoming_meetings();
			}
			// 15 added the offboarding reminders: only streaks that grow after the update may mail anyone.
			if ( $from && (int) $from < 15 ) {
				TMMT_Offboarding::remark_all();
			}
			// 11 added meetings.description: dbDelta in activate() adds the column, and NULL reads as no
			// description, so there is nothing to fill in.
		}
	}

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

	/**
	 * Creates or updates all tables.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		// dbDelta is picky: two spaces after PRIMARY KEY, one field per line.
		$sql = array();

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'role_types' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL,
			category varchar(20) NOT NULL DEFAULT 'role',
			green_sec int(11) NOT NULL DEFAULT 0,
			yellow_sec int(11) NOT NULL DEFAULT 0,
			red_sec int(11) NOT NULL DEFAULT 0,
			sort_order int(11) NOT NULL DEFAULT 0,
			timed tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'members' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			last_synced_at datetime NULL DEFAULT NULL,
			membership varchar(20) NOT NULL DEFAULT 'active',
			paused_until date NULL DEFAULT NULL,
			last_attended_on date NULL DEFAULT NULL,
			mentor_tm_id varchar(30) NOT NULL DEFAULT '',
			mentor_name varchar(190) NOT NULL DEFAULT '',
			es_username varchar(100) NOT NULL DEFAULT '',
			joined_on date NULL DEFAULT NULL,
			link_code varchar(32) NULL DEFAULT NULL,
			link_sent_at datetime NULL DEFAULT NULL,
			recaps_on tinyint(1) NOT NULL DEFAULT 1,
			mentor_mails_on tinyint(1) NOT NULL DEFAULT 1,
			consent_feedback tinyint(1) NOT NULL DEFAULT 0,
			feature_flags varchar(255) NOT NULL DEFAULT '',
			club_roles text NULL,
			offboarding_stage tinyint(1) NOT NULL DEFAULT 0,
			wa_id varchar(40) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY link_code (link_code),
			KEY tm_id (tm_id),
			KEY es_username (es_username)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'meetings' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_date date NOT NULL,
			start_time time NOT NULL DEFAULT '18:00:00',
			theme varchar(190) NOT NULL DEFAULT '',
			description text NULL,
			word_of_day varchar(190) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'planned',
			completed_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			es_meeting_id varchar(30) NULL DEFAULT NULL,
			synced_at datetime NULL DEFAULT NULL,
			sync_hash varchar(64) NOT NULL DEFAULT '',
			source varchar(10) NOT NULL DEFAULT 'live',
			section_starts varchar(255) NULL DEFAULT NULL,
			attendance_final tinyint(1) NOT NULL DEFAULT 0,
			venue varchar(190) NOT NULL DEFAULT '',
			open_speech_slots tinyint(3) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY es_meeting_id (es_meeting_id),
			KEY meeting_date (meeting_date)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'agenda_items' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_id bigint(20) unsigned NOT NULL,
			role_type_id bigint(20) unsigned NOT NULL,
			person_name varchar(190) NOT NULL DEFAULT '',
			speech_title varchar(190) NOT NULL DEFAULT '',
			speech_description text NULL,
			speech_category varchar(30) NOT NULL DEFAULT '',
			green_sec int(11) NULL DEFAULT NULL,
			yellow_sec int(11) NULL DEFAULT NULL,
			red_sec int(11) NULL DEFAULT NULL,
			position int(11) NOT NULL DEFAULT 0,
			is_adhoc tinyint(1) NOT NULL DEFAULT 0,
			is_guest tinyint(1) NOT NULL DEFAULT 0,
			tm_id varchar(30) NOT NULL DEFAULT '',
			es_role_item_id varchar(30) NOT NULL DEFAULT '',
			slot int(11) NOT NULL DEFAULT 0,
			path_name varchar(190) NOT NULL DEFAULT '',
			level tinyint(3) unsigned NULL DEFAULT NULL,
			project varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY meeting_id (meeting_id),
			KEY tm_id (tm_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'timings' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_id bigint(20) unsigned NOT NULL,
			agenda_item_id bigint(20) unsigned NULL DEFAULT NULL,
			person_name varchar(190) NOT NULL DEFAULT '',
			role_label varchar(190) NOT NULL DEFAULT '',
			green_sec int(11) NOT NULL DEFAULT 0,
			yellow_sec int(11) NOT NULL DEFAULT 0,
			red_sec int(11) NOT NULL DEFAULT 0,
			duration_sec int(11) NOT NULL DEFAULT 0,
			recorded_at datetime NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY meeting_id (meeting_id),
			KEY agenda_item_id (agenda_item_id),
			KEY tm_id (tm_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'filler_counts' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_id bigint(20) unsigned NOT NULL,
			agenda_item_id bigint(20) unsigned NULL DEFAULT NULL,
			person_name varchar(190) NOT NULL DEFAULT '',
			counts text NOT NULL,
			total int(11) NOT NULL DEFAULT 0,
			to_improve text NULL,
			expressions text NULL,
			created_at datetime NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY meeting_id (meeting_id),
			KEY tm_id (tm_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . tmmt_table( 'feedback' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_id bigint(20) unsigned NOT NULL,
			agenda_item_id bigint(20) unsigned NULL DEFAULT NULL,
			person_name varchar(190) NOT NULL DEFAULT '',
			kind varchar(20) NOT NULL DEFAULT 'audience',
			giver_name varchar(190) NOT NULL DEFAULT '',
			about varchar(190) NOT NULL DEFAULT '',
			went_well text NOT NULL,
			potential text NOT NULL,
			body text NOT NULL,
			created_at datetime NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			ratings text NULL,
			PRIMARY KEY  (id),
			KEY meeting_id (meeting_id),
			KEY person_name (person_name),
			KEY tm_id (tm_id)
		) $c;";

		// One row per member per synced meeting: what they answered on easy-Speak and whether they came.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'meeting_attendance' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			meeting_id bigint(20) unsigned NOT NULL,
			tm_id varchar(30) NOT NULL,
			answer varchar(10) NOT NULL DEFAULT '',
			attended tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY meeting_member (meeting_id,tm_id),
			KEY tm_id (tm_id)
		) $c;";

		// A member's goal for one Pathways path. status: '' (not calculated yet), green, amber, red, done.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'goals' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tm_id varchar(30) NOT NULL,
			path_name varchar(190) NOT NULL DEFAULT '',
			goal_type varchar(30) NOT NULL DEFAULT '',
			target varchar(190) NOT NULL DEFAULT '',
			deadline date NULL DEFAULT NULL,
			notes text NULL,
			set_by varchar(10) NOT NULL DEFAULT 'member',
			status varchar(10) NOT NULL DEFAULT '',
			status_changed_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY tm_path (tm_id,path_name)
		) $c;";

		// Survey answers as JSON; path_name '' is the member part, otherwise the path part.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'survey_answers' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tm_id varchar(30) NOT NULL,
			path_name varchar(190) NOT NULL DEFAULT '',
			answers longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY tm_path (tm_id,path_name)
		) $c;";

		// The club's own links behind each recommendation topic.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'resources' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			topic varchar(40) NOT NULL,
			title varchar(190) NOT NULL DEFAULT '',
			link text NOT NULL,
			note varchar(190) NOT NULL DEFAULT '',
			sort_order int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY topic (topic)
		) $c;";

		// The plugin never sends e-mail itself: the bridge picks these up with the tick ability.
		// status: queued, sent, failed. leased_until hides a row handed out by a tick, so overlapping
		// ticks do not send it twice; it comes back if no result is reported in time.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'email_queue' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tm_id varchar(30) NOT NULL,
			type varchar(30) NOT NULL,
			subject varchar(255) NOT NULL DEFAULT '',
			body longtext NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'queued',
			tries int(11) NOT NULL DEFAULT 0,
			error text NULL,
			dedupe_key varchar(190) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			leased_until datetime NULL DEFAULT NULL,
			sent_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY status (status),
			KEY tm_id (tm_id)
		) $c;";

		// Work only the bridge can do (forgot-link, take-role). status: open, done, failed.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'requests' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(32) NOT NULL,
			type varchar(20) NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'open',
			result longtext NULL,
			created_at datetime NOT NULL,
			leased_until datetime NULL DEFAULT NULL,
			done_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			KEY status (status)
		) $c;";

		// Precalculated per member (path_name '') and per member and path, so the page is one read.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'member_summary' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tm_id varchar(30) NOT NULL,
			path_name varchar(190) NOT NULL DEFAULT '',
			data longtext NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY tm_path (tm_id,path_name)
		) $c;";

		// Messages to the WhatsApp group: send queue and log, and what each poll asked. status: queued,
		// sent, failed, skipped.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'wa_messages' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(20) NOT NULL,
			meeting_id bigint(20) unsigned NOT NULL DEFAULT 0,
			dedupe_key varchar(190) NULL DEFAULT NULL,
			body text NOT NULL,
			poll longtext NULL,
			closes_at bigint(20) NOT NULL DEFAULT 0,
			snapshot_at bigint(20) NOT NULL DEFAULT 0,
			message_id varchar(64) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'queued',
			tries int(11) NOT NULL DEFAULT 0,
			error text NULL,
			created_at datetime NOT NULL,
			sent_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY message_id (message_id),
			KEY status (status)
		) $c;";

		// One row per voter and poll: what they choose now, what is booked, and the request under way.
		$sql[] = 'CREATE TABLE ' . tmmt_table( 'wa_votes' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			poll_id bigint(20) unsigned NOT NULL,
			voter varchar(40) NOT NULL,
			tm_id varchar(30) NOT NULL DEFAULT '',
			choice int(11) NOT NULL DEFAULT -1,
			booked_choice int(11) NOT NULL DEFAULT -1,
			by_poll tinyint(1) NOT NULL DEFAULT 0,
			es_role_item_id varchar(30) NOT NULL DEFAULT '',
			slot int(11) NOT NULL DEFAULT 0,
			request_id bigint(20) unsigned NOT NULL DEFAULT 0,
			state varchar(10) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY poll_voter (poll_id,voter)
		) $c;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * Default role list from the club agenda. Times in seconds.
	 *
	 * @return array<int,array{0:string,1:string,2:int,3:int,4:int,5:bool}> 5 = timed by the timekeeper.
	 */
	public static function default_roles() {
		return array(
			array( __( 'Meet and Greet', 'tm-meeting-tools' ), 'other', 900, 900, 900, false ),
			array( __( "President's Introduction", 'tm-meeting-tools' ), 'role', 360, 420, 480, true ),
			array( __( 'Toastmaster', 'tm-meeting-tools' ), 'role', 180, 210, 240, true ),
			array( __( 'General Evaluator Introduction', 'tm-meeting-tools' ), 'role', 60, 90, 120, true ),
			array( __( 'Timekeeper Introduction', 'tm-meeting-tools' ), 'role', 60, 90, 120, false ),
			// 4 minutes: it includes introducing the Word of the Day.
			array( __( 'Grammarian and Ah-Counter Introduction', 'tm-meeting-tools' ), 'role', 180, 210, 240, true ),
			array( __( 'Speaker', 'tm-meeting-tools' ), 'speech', 300, 360, 420, true ),
			array( __( 'Break', 'tm-meeting-tools' ), 'break', 540, 570, 600, true ),
			// 11 minutes: the whole Table Topics part, the speakers included (see TMMT_Meetings::planned_seconds).
			array( __( 'Table Topics Master', 'tm-meeting-tools' ), 'table_topic', 600, 630, 660, false ),
			array( __( 'Table Topic Speaker', 'tm-meeting-tools' ), 'table_topic', 60, 90, 120, true ),
			array( __( 'Evaluator', 'tm-meeting-tools' ), 'role', 120, 150, 180, true ),
			array( __( 'Grammarian and Ah-Counter Report', 'tm-meeting-tools' ), 'role', 120, 150, 180, true ),
			array( __( 'Timekeeper Report', 'tm-meeting-tools' ), 'role', 60, 90, 120, false ),
			array( __( 'General Evaluator', 'tm-meeting-tools' ), 'role', 180, 210, 240, false ),
			// Added later; at the end so the positions above keep their meaning. The last value is the sort order.
			array( __( 'Club Business', 'tm-meeting-tools' ), 'role', 240, 270, 300, false, 150 ),
		);
	}

	/**
	 * Seeds the default roles once (only when the table is empty).
	 */
	public static function seed_roles() {
		global $wpdb;
		$table = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		if ( $count > 0 ) {
			return;
		}
		foreach ( self::default_roles() as $i => $r ) {
			$wpdb->insert(
				$table,
				array(
					'name'       => $r[0],
					'category'   => $r[1],
					'green_sec'  => $r[2],
					'yellow_sec' => $r[3],
					'red_sec'    => $r[4],
					'sort_order' => isset( $r[6] ) ? $r[6] : ( $i + 1 ) * 10,
					'timed'      => $r[5] ? 1 : 0,
				),
				array( '%s', '%s', '%d', '%d', '%d', '%d', '%d' )
			);
		}
	}

	/**
	 * Standard agenda every new meeting starts from: role names in club order.
	 * Indexes point into default_roles() so translated names stay in sync: update them whenever
	 * a role is added to or removed from default_roles().
	 *
	 * @return string[]
	 */
	public static function standard_agenda() {
		$roles = self::default_roles();
		// 0-5 intro roles, 6 Speaker x4, 7 Break, 8 Table Topics Master, 10 Evaluator x4, 11-13 reports and General Evaluator.
		$order = array( 0, 1, 2, 3, 4, 5, 6, 6, 6, 6, 7, 8, 10, 10, 10, 10, 11, 12, 13, 14 );
		return array_map(
			static function ( $i ) use ( $roles ) {
				return $roles[ $i ][0];
			},
			$order
		);
	}
}
