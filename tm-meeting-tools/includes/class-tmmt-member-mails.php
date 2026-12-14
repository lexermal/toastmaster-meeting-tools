<?php
/**
 * E-mails to members that the tick works out: the first-time role e-mail (plan section 7), the goal
 * e-mail every N months (section 1) and the forgot-link e-mail once the club manager has looked up the
 * username (section 10). Each is checked against the admin switch, the member's flag and its dedupe key
 * before anything is built, so a tick every minute never sends twice and never floods the log.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tick-driven member e-mails.
 */
class TMMT_Member_Mails {

	/** Days before the meeting the first-time role e-mail goes out; Grammarian earlier (Word of the Day). */
	const FIRST_ROLE_DAYS            = 4;
	const FIRST_ROLE_DAYS_GRAMMARIAN = 6;

	/** No goal e-mail when the member changed goals or answered the survey this recently (6 weeks). */
	const GOALS_QUIET_DAYS = 42;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_tick', array( __CLASS__, 'tick' ) );
	}

	/**
	 * Runs on every tick.
	 */
	public static function tick() {
		self::first_roles();
		self::forgot_links();
		$today = current_time( 'Y-m-d' );
		if ( get_option( 'tmmt_goal_mail_day' ) !== $today ) {
			update_option( 'tmmt_goal_mail_day', $today, false );
			self::goal_mails();
		}
	}

	/**
	 * One sentence per role: what it does.
	 *
	 * @param string $role Role key.
	 * @return string
	 */
	public static function role_sentence( $role ) {
		$s = array(
			'timekeeper'        => __( 'You keep the evening on time and show speakers green, yellow and red.', 'tm-meeting-tools' ),
			'ah_counter'        => __( 'You listen for filler words such as "um", "ah" and "so" and report them at the end.', 'tm-meeting-tools' ),
			'grammarian'        => __( 'You bring a Word of the Day, listen for good and clumsy language and report at the end.', 'tm-meeting-tools' ),
			'tt_master'         => __( 'You run Table Topics: short questions that members answer on the spot.', 'tm-meeting-tools' ),
			'evaluator'         => __( 'You give one speaker a short, kind and useful evaluation of their speech.', 'tm-meeting-tools' ),
			'general_evaluator' => __( 'You evaluate the whole meeting and lead the evaluation team.', 'tm-meeting-tools' ),
			'toastmaster'       => __( 'You host the evening: you introduce the speakers and keep the meeting flowing.', 'tm-meeting-tools' ),
		);
		return isset( $s[ $role ] ) ? $s[ $role ] : '';
	}

	/**
	 * The meeting tools page (first published page with the meeting block), with the tab for a role.
	 *
	 * @param string $role Role key.
	 * @return array{0:string,1:string}|null URL and the tab's name ("Timer"), or null when the role has no tool
	 *                                       or there is no such page.
	 */
	public static function tool( $role ) {
		global $wpdb;
		// The Ah-Counter and the Grammarian share one tab; the General Evaluator's tab is called "feedback".
		$tabs = array(
			'timekeeper'        => 'timer',
			'ah_counter'        => 'ah-counter',
			'grammarian'        => 'ah-counter',
			'evaluator'         => 'speech-evaluator',
			'general_evaluator' => 'feedback',
		);
		if ( ! isset( $tabs[ $role ] ) ) {
			return null;
		}
		$id    = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%<!-- wp:tm-meeting-tools/meeting%' ORDER BY ID LIMIT 1" );
		$names = TMMT_Frontend::tabs();
		return $id ? array( get_permalink( $id ) . '#' . $tabs[ $role ], $names[ $tabs[ $role ] ] ) : null;
	}

	// ---- First-time role ----------------------------------------------------------------------------

	/**
	 * Queues the first-time role e-mails that are due: a member on an upcoming synced meeting in a role
	 * they never held in a past synced meeting, from N days before (right away when they signed up later).
	 * Not for Speaker and Table Topics. Someone who dropped the role before it was due is no longer on the
	 * agenda, so nothing goes out. One e-mail per member and role, ever.
	 *
	 * @return array[] tm_id, role, result (queue ID or reason) of what was tried.
	 */
	public static function first_roles() {
		global $wpdb;
		$i     = tmmt_table( 'agenda_items' );
		$m     = tmmt_table( 'meetings' );
		$r     = tmmt_table( 'role_types' );
		$today = current_time( 'Y-m-d' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.tm_id, i.meeting_id, m.meeting_date, r.name AS role_name, r.category FROM $i i JOIN $m m ON m.id = i.meeting_id JOIN $r r ON r.id = i.role_type_id WHERE i.tm_id <> '' AND m.source = 'live' AND m.es_meeting_id IS NOT NULL AND m.status <> 'completed' AND m.meeting_date >= %s AND m.meeting_date <= %s ORDER BY m.meeting_date, i.position", $today, wp_date( 'Y-m-d', time() + self::FIRST_ROLE_DAYS_GRAMMARIAN * DAY_IN_SECONDS ) ), ARRAY_A );
		$out  = array();
		$seen = array();
		foreach ( (array) $rows as $row ) {
			$role = TMMT_Role_Ladder::key_for( $row['role_name'], $row['category'] );
			if ( ! $role || in_array( $role, array( 'speaker', 'table_topic' ), true ) || isset( $seen[ $row['tm_id'] . ':' . $role ] ) ) {
				continue;
			}
			$seen[ $row['tm_id'] . ':' . $role ] = true;
			// The preparation e-mail covers it, with more detail.
			if ( 'toastmaster' === $role && TMMT_Email_Queue::allowed( $row['tm_id'], 'tm_prep' ) ) {
				continue;
			}
			$lead                                = 'grammarian' === $role ? self::FIRST_ROLE_DAYS_GRAMMARIAN : self::FIRST_ROLE_DAYS;
			if ( TMMT_Summary_Parts::days( $today, $row['meeting_date'] ) > $lead ) {
				continue;
			}
			$key = 'first_role:' . $row['tm_id'] . ':' . $role;
			if ( TMMT_Email_Queue::is_queued( $key ) || ! TMMT_Email_Queue::allowed( $row['tm_id'], 'first_role' ) || self::held_before( $row['tm_id'], $role ) ) {
				continue;
			}
			$out[] = array(
				'tm_id'  => $row['tm_id'],
				'role'   => $role,
				'result' => self::queue_first_role( $row['tm_id'], $role, $row['meeting_id'], $key ),
			);
		}
		return $out;
	}

	/**
	 * Whether the member held the role at a past synced meeting.
	 *
	 * @param string $tm_id Member.
	 * @param string $role  Role key.
	 * @return bool
	 */
	public static function held_before( $tm_id, $role ) {
		$today = current_time( 'Y-m-d' );
		foreach ( TMMT_Member_Data::items( $tm_id ) as $item ) {
			if ( $item['role'] === $role && ( $item['date'] < $today || ( $item['completed'] && 'live' === $item['source'] && $item['date'] <= $today ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Builds and queues one first-time role e-mail.
	 *
	 * @param string $tm_id      Member.
	 * @param string $role       Role key.
	 * @param int    $meeting_id Meeting.
	 * @param string $key        Dedupe key.
	 * @return int|string Queue ID or the reason.
	 */
	private static function queue_first_role( $tm_id, $role, $meeting_id, $key ) {
		$mail = self::first_role_mail( $tm_id, $role, TMMT_Meetings::get( (int) $meeting_id, false ) );
		if ( ! $mail ) {
			return 'no member';
		}
		$id = TMMT_Email_Queue::enqueue( $tm_id, 'first_role', $mail['subject'], $mail['html'], $key );
		return is_wp_error( $id ) ? $id->get_error_message() : $id;
	}

	/**
	 * The meeting's theme, or '' while it is a placeholder such as "TBA".
	 *
	 * @param array $meeting Meeting.
	 * @return string
	 */
	private static function theme( $meeting ) {
		$theme = trim( (string) $meeting['theme'] );
		return preg_match( '/^(tba|tbd|n\/?a|-+|\?+)?$/i', $theme ) ? '' : $theme;
	}

	/**
	 * The first-time role e-mail: a warm welcome, what the role does, for the Grammarian the Word of the Day
	 * and the meeting's theme, the role's resources, the tool to open on the evening and the mentor.
	 *
	 * @param string     $tm_id   Member.
	 * @param string     $role    Role key.
	 * @param array|null $meeting Meeting (TMMT_Meetings::get()).
	 * @return array|null subject, html; null when the member or meeting is unknown.
	 */
	public static function first_role_mail( $tm_id, $role, $meeting ) {
		$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => $tm_id ) );
		$member = reset( $member );
		if ( ! $member || ! $meeting ) {
			return null;
		}
		$label = TMMT_Role_Ladder::label( $role );
		$on    = TMMT_Recommend_Text::date( $meeting['date'] );
		$html  = TMMT_Mail_Html::hello( $member['name'] );
		/* translators: 1: date, 2: role. */
		$html .= TMMT_Mail_Html::p( sprintf( __( 'Great news: on %1$s you\'ll be our %2$s for the first time! A new role is the best way to see the meeting from a new side, and we\'re all happy to help.', 'tm-meeting-tools' ), $on, $label ) );
		$html .= TMMT_Mail_Html::p( self::role_sentence( $role ) );
		if ( 'grammarian' === $role ) {
			$theme = self::theme( $meeting );
			$html .= TMMT_Mail_Html::p(
				'' !== $theme
					/* translators: %s: meeting theme. */
					? sprintf( __( 'About the Word of the Day: it should fit the meeting\'s theme, "%s". Pick a word the speakers can easily use, present it at the start and count who uses it.', 'tm-meeting-tools' ), $theme )
					: __( 'About the Word of the Day: it should fit the meeting\'s theme (ask the Toastmaster of the evening if it isn\'t set yet). Pick a word the speakers can easily use, present it at the start and count who uses it.', 'tm-meeting-tools' )
			);
		}
		$res = TMMT_Resources::by_topic();
		$res = isset( $res[ 'role_' . $role ] ) ? $res[ 'role_' . $role ] : array();
		if ( $res ) {
			$html .= TMMT_Mail_Html::p( __( 'Here are some resources explaining the role:', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::ul( array_map( array( 'TMMT_Mail_Html', 'resource' ), $res ) );
		}
		$tool = self::tool( $role );
		if ( $tool ) {
			/* translators: %s: linked tool name, e.g. Timer. */
			$html .= TMMT_Mail_Html::p_html( sprintf( esc_html__( 'On the evening, open the %s tool on your phone.', 'tm-meeting-tools' ), TMMT_Mail_Html::link( $tool[0], $tool[1] ) ) );
		}
		if ( '' !== $member['mentor_name'] ) {
			/* translators: %s: mentor's name. */
			$html .= TMMT_Mail_Html::p( sprintf( __( 'Questions? Your mentor %s is happy to help.', 'tm-meeting-tools' ), $member['mentor_name'] ) );
		}
		$html .= TMMT_Mail_Html::p( __( 'Have fun, we\'re looking forward to it!', 'tm-meeting-tools' ) );
		return array(
			/* translators: 1: role, 2: date. */
			'subject' => sprintf( __( 'Your first time as %1$s on %2$s', 'tm-meeting-tools' ), $label, $on ),
			'html'    => TMMT_Mail_Html::doc( $html ),
		);
	}

	// ---- Goal e-mail ------------------------------------------------------------------------------

	/**
	 * Once a day: members due for the "update your goals" e-mail get ONE e-mail with a survey link per
	 * Pathways path. Due = no goal e-mail in the last N months (setting) and no goal or survey change in
	 * the last 6 weeks.
	 *
	 * @return array<string,int|string> tm_id => queue ID or reason, for members that were due.
	 */
	public static function goal_mails() {
		global $wpdb;
		$out    = array();
		$months = TMMT_Email_Settings::goal_interval_months();
		$quiet  = wp_date( 'Y-m-d H:i:s', time() - self::GOALS_QUIET_DAYS * DAY_IN_SECONDS );
		$q      = tmmt_table( 'email_queue' );
		$g      = tmmt_table( 'goals' );
		$s      = tmmt_table( 'survey_answers' );
		$after  = wp_date( 'Y-m-d H:i:s', strtotime( '-' . $months . ' months' ) );
		foreach ( TMMT_Members::all() as $m ) {
			$tm_id = $m['tm_id'];
			if ( '' === $tm_id || 'departed' === $m['membership'] || isset( $out[ $tm_id ] ) || ! TMMT_Email_Queue::allowed( $tm_id, 'goals' ) ) {
				continue;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
			$recent_mail = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $q WHERE tm_id = %s AND type = 'goals' AND created_at > %s LIMIT 1", $tm_id, $after ) );
			$changed     = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $g WHERE tm_id = %s AND updated_at > %s UNION SELECT 1 FROM $s WHERE tm_id = %s AND created_at > %s LIMIT 1", $tm_id, $quiet, $tm_id, $quiet ) );
			// phpcs:enable
			if ( $recent_mail || $changed ) {
				continue;
			}
			$out[ $tm_id ] = self::queue_goal_mail( $m );
		}
		return $out;
	}

	/**
	 * The member's paths: where they gave speeches, set a goal or answered the survey.
	 *
	 * @param string $tm_id Member.
	 * @return string[] Path ids.
	 */
	public static function member_paths( $tm_id ) {
		$summary = TMMT_Summary::get( $tm_id );
		$ids     = $summary ? array_column( $summary['paths'], 'id' ) : array();
		$ids     = array_merge( $ids, array_keys( TMMT_Goals::for_member( $tm_id ) ), TMMT_Survey::paths( $tm_id ) );
		return array_values( array_unique( array_filter( $ids, static fn( $p ) => isset( TMMT_Pathways::paths()[ $p ] ) ) ) );
	}

	/**
	 * Builds and queues one goal e-mail.
	 *
	 * @param array $m Member.
	 * @return int|string Queue ID or the reason.
	 */
	private static function queue_goal_mail( $m ) {
		$code = TMMT_Mail_Html::link_code( $m['tm_id'] );
		if ( '' === $code || '' === TMMT_Personal_Link::page_url() ) {
			return 'no progress page';
		}
		$paths = self::member_paths( $m['tm_id'] );
		$links = array();
		foreach ( $paths as $pid ) {
			$links[] = TMMT_Mail_Html::link( add_query_arg( 'survey', $pid, TMMT_Personal_Link::url( $code ) ), TMMT_Pathways::paths()[ $pid ] );
		}
		if ( ! $links ) {
			$links[] = TMMT_Mail_Html::link( add_query_arg( 'survey', '1', TMMT_Personal_Link::url( $code ) ), __( 'Answer the short survey', 'tm-meeting-tools' ) );
		}
		$html  = TMMT_Mail_Html::hello( $m['name'] );
		$html .= TMMT_Mail_Html::p( __( 'A few months have passed, so it is a good moment to look at your goals. Where do you want to be in your path, and how often do you want to speak? It takes two minutes.', 'tm-meeting-tools' ) );
		$html .= TMMT_Mail_Html::p( _n( 'Update your goal:', 'Update your goals, one link per path:', max( 1, count( $paths ) ), 'tm-meeting-tools' ) ) . TMMT_Mail_Html::ul( $links );
		if ( '' !== $m['mentor_name'] ) {
			/* translators: %s: mentor's name. */
			$html .= TMMT_Mail_Html::p( sprintf( __( 'Your mentor %s will see your new goals. They are a good start for your next talk.', 'tm-meeting-tools' ), $m['mentor_name'] ) );
		}
		$id = TMMT_Email_Queue::enqueue( $m['tm_id'], 'goals', __( 'Time to update your goals', 'tm-meeting-tools' ), TMMT_Mail_Html::doc( $html ), 'goals:' . $m['tm_id'] . ':' . current_time( 'Y-m-d' ) );
		return is_wp_error( $id ) ? $id->get_error_message() : $id;
	}

	// ---- Forgot-link -------------------------------------------------------------------------------

	/**
	 * Forgot-link requests the club manager answered ({user_id}): a member with the email_forgot_link flag
	 * gets the personal link e-mail with a new code; anyone else gets nothing. Each request is handled once
	 * (marked "handled" in its result).
	 *
	 * @return array<int,string> request ID => what happened.
	 */
	public static function forgot_links() {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, result FROM $table WHERE type = 'forgot_link' AND status = 'done' AND created_at > %s AND (result IS NULL OR result NOT LIKE %s)", wp_date( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), '%"handled":true%' ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$result            = json_decode( (string) $row['result'], true );
			$result            = is_array( $result ) ? $result : array();
			$user              = isset( $result['user_id'] ) && null !== $result['user_id'] ? (string) $result['user_id'] : '';
			$result['handled'] = true;
			// Marked first: if queueing fails, the member can ask again; it must never loop.
			$wpdb->update( $table, array( 'result' => wp_json_encode( $result ) ), array( 'id' => (int) $row['id'] ) );
			if ( '' === $user || ! wp_list_filter( TMMT_Members::all(), array( 'tm_id' => $user ) ) ) {
				$out[ (int) $row['id'] ] = 'unknown';
				continue;
			}
			$sent                    = TMMT_Personal_Link::send_new( $user, 'forgot_link' );
			$out[ (int) $row['id'] ] = is_wp_error( $sent ) ? 'skipped' : 'queued';
		}
		return $out;
	}
}
