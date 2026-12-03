<?php
/**
 * Smoke test for the tick-driven member and mentor e-mails (step 5): first-time role, goal e-mail every
 * N months, mentor "goals updated" and "off track", forgot-link. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/member-mails-smoke.php
 * Uses only made-up members (tm_id "mm-...", never a real easy-Speak user) and meetings (es_meeting_id
 * "mm-..."), all deleted at the end, with their queued e-mails.
 */

global $wpdb;
$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};
$run = function ( $name, $input = null ) {
	return wp_get_ability( 'tm-meeting-tools/' . $name )->execute( $input );
};
wp_set_current_user( 1 );
$q    = tmmt_table( 'email_queue' );
$mt   = tmmt_table( 'members' );
$keep = array();
foreach ( array( 'tmmt_email_toggles', 'tmmt_email_subject_prefix', 'tmmt_goal_interval_months' ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
$cleanup = function () use ( $wpdb ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'mm-%'" ) as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	foreach ( array( 'members', 'goals', 'survey_answers', 'member_summary', 'requests', 'email_queue', 'meeting_attendance' ) as $t ) {
		$wpdb->query( 'DELETE FROM ' . tmmt_table( $t ) . " WHERE tm_id LIKE 'mm-%'" );
	}
	$wpdb->query( 'DELETE FROM ' . tmmt_table( 'requests' ) . " WHERE payload LIKE '%mm-user%'" );
	$wpdb->query( 'DELETE FROM ' . tmmt_table( 'resources' ) . " WHERE title LIKE 'MM %'" );
	// phpcs:enable
	update_option( 'tmmt_goal_events', array_values( array_filter( TMMT_Goals::events(), static fn( $e ) => 0 !== strpos( $e['tm_id'], 'mm-' ) ) ), false );
};
$cleanup();
update_option( 'tmmt_email_subject_prefix', '[Test] ' );
delete_option( 'tmmt_email_toggles' );
delete_option( 'tmmt_goal_interval_months' );
$member = function ( $tm_id, $name, $flags = array(), $extra = array() ) use ( $wpdb, $mt ) {
	$wpdb->insert( $mt, array_merge( array( 'name' => $name, 'tm_id' => $tm_id, 'feature_flags' => wp_json_encode( $flags ) ), $extra ) );
};
$rows = function ( $tm_id, $type ) use ( $wpdb, $q ) {
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $q WHERE tm_id = %s AND type = %s ORDER BY id", $tm_id, $type ) ); // phpcs:ignore
};
$member( 'mm-a', 'MM Anna', array( 'email_first_role', 'email_goals' ), array( 'mentor_tm_id' => 'mm-men', 'mentor_name' => 'MM Mentor' ) );
$member( 'mm-b', 'MM Bert', array( 'email_first_role' ) );
$member( 'mm-n', 'MM Noflag' );
$member( 'mm-men', 'MM Mentor', array( 'email_mentor' ), array( 'link_code' => 'MMmentorCode01' ) );
$member( 'mm-c', 'MM Carl', array(), array( 'mentor_tm_id' => 'mm-men', 'mentor_name' => 'MM Mentor' ) );
$member( 'mm-d', 'MM Dora', array(), array( 'mentor_tm_id' => 'mm-n', 'mentor_name' => 'MM Noflag' ) );
$member( 'mm-fl', 'MM Forgot', array( 'email_forgot_link' ), array( 'link_code' => 'MMforgotCode01' ) );
TMMT_Resources::save( array( 'topic' => 'role_grammarian', 'title' => 'MM Grammarian guide', 'link' => 'https://example.org/grammarian', 'note' => '' ) );

// ---- 1. First-time role e-mail ----------------------------------------------------------------------
$sync = function ( $es, $date, $items, $hash, $theme = '' ) use ( $run, $wpdb ) {
	// A new synced meeting adopts a hand-made meeting (no easy-Speak ID) on the same day, and the cleanup
	// would then delete it. The dates here are fixed, so stop rather than touch someone else's meeting.
	$mt = tmmt_table( 'meetings' );
	if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $mt WHERE es_meeting_id = %s", $es ) ) && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $mt WHERE meeting_date = %s AND es_meeting_id IS NULL AND source = 'live'", $date ) ) ) { // phpcs:ignore
		echo "FAIL a local meeting on $date would be taken over; move it or run the test another day\n";
		exit( 1 );
	}
	$r = $run( 'sync-meetings', array( 'meetings' => array( array( 'es_meeting_id' => $es, 'date' => $date, 'time' => '17:45', 'theme' => $theme, 'hash' => $hash, 'items' => $items ) ) ) );
	return $r['meetings'][0]['meeting_id'];
};
$past  = $sync( 'mm-0', wp_date( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ), array( array( 'role' => 'Toastmaster', 'es_role_item_id' => 'mm90', 'slot' => 1, 'tm_id' => 'mm-b', 'person_name' => 'MM Bert' ) ), 'p1' );
$items = array(
	array( 'role' => 'Grammarian and Ah-Counter Introduction', 'es_role_item_id' => 'mm1', 'slot' => 1, 'tm_id' => 'mm-a', 'person_name' => 'MM Anna' ),
	array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'mm2', 'slot' => 1, 'tm_id' => 'mm-b', 'person_name' => 'MM Bert' ),
	array( 'role' => 'Toastmaster', 'es_role_item_id' => 'mm3', 'slot' => 1, 'tm_id' => 'mm-b', 'person_name' => 'MM Bert' ),
	array( 'role' => 'Speaker', 'es_role_item_id' => 'mm4', 'slot' => 1, 'tm_id' => 'mm-a', 'person_name' => 'MM Anna' ),
	array( 'role' => 'Evaluator', 'es_role_item_id' => 'mm5', 'slot' => 1, 'tm_id' => 'mm-n', 'person_name' => 'MM Noflag' ),
	array( 'role' => 'General Evaluator', 'es_role_item_id' => 'mm6', 'slot' => 1, 'tm_id' => 'mm-b', 'person_name' => 'MM Bert' ),
);
$up    = $sync( 'mm-1', wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ), $items, 'u1', 'Courage' );
TMMT_Member_Mails::first_roles();
$ok( 1 === count( $rows( 'mm-a', 'first_role' ) ), 'Grammarian 5 days ahead: due (6 days before)' );
$g = $rows( 'mm-a', 'first_role' );
$ok( $g && 0 === strpos( $g[0]->subject, '[Test] Your first time as Grammarian' ) && false !== strpos( $g[0]->body, 'https://example.org/grammarian' ) && false !== strpos( $g[0]->body, 'MM Mentor' ) && false !== strpos( $g[0]->body, 'Word of the Day' ), 'content: role sentence, resources, mentor' );
$ok( $g && false !== strpos( $g[0]->body, 'Here are some resources explaining the role:' ) && false !== strpos( $g[0]->body, 'theme, &quot;Courage&quot;' ) && false === strpos( $g[0]->body, 'meeting tools' ), 'resources lead-in, Word of the Day fits the theme, no "meeting tools"' );
$tool = TMMT_Member_Mails::tool( 'timekeeper' );
$tk   = TMMT_Member_Mails::first_role_mail( 'mm-b', 'timekeeper', TMMT_Meetings::get( $up, false ) );
$ok( ! $tool || false !== strpos( $tk['html'], '>Timer</a> tool' ), 'Timekeeper: open the Timer tool, linked (when a meeting tools page exists)' );
$ok( false === strpos( $tk['html'], 'theme' ) && false !== strpos( $tk['html'], 'Great news' ), 'Timekeeper: welcome, no Word of the Day text' );
$ok( ! $rows( 'mm-b', 'first_role' ), 'Timekeeper 5 days ahead: not yet (4 days before)' );
$ok( ! $wpdb->get_var( "SELECT id FROM $q WHERE dedupe_key LIKE 'first_role:%:speaker'" ), 'never for Speaker' ); // phpcs:ignore
$ok( ! $rows( 'mm-n', 'first_role' ), 'no e-mail without the flag' );

// Bert drops the General Evaluator role before it is due.
$items[5]['tm_id']       = '';
$items[5]['person_name'] = '';
$sync( 'mm-1', wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ), $items, 'u2' );
$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) ), array( 'id' => $up ) );
TMMT_Member_Mails::first_roles();
$b = $rows( 'mm-b', 'first_role' );
$ok( 1 === count( $b ) && false !== strpos( $b[0]->subject, 'Timekeeper' ), 'Timekeeper 3 days ahead: due now' );
$ok( ! $wpdb->get_var( "SELECT id FROM $q WHERE dedupe_key = 'first_role:mm-b:toastmaster'" ), 'held before (past synced meeting): no e-mail' ); // phpcs:ignore
$ok( ! $wpdb->get_var( "SELECT id FROM $q WHERE dedupe_key = 'first_role:mm-b:general_evaluator'" ), 'role dropped before it was due: no e-mail' ); // phpcs:ignore
TMMT_Member_Mails::first_roles();
$ok( 1 === count( $rows( 'mm-a', 'first_role' ) ) && 1 === count( $b ), 'next tick: nothing twice' );
// A later meeting with the same role: one e-mail per role, ever.
$sync( 'mm-2', wp_date( 'Y-m-d', time() + 4 * DAY_IN_SECONDS ), array( array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'mm7', 'slot' => 1, 'tm_id' => 'mm-b', 'person_name' => 'MM Bert' ) ), 'u3' );
TMMT_Member_Mails::first_roles();
$ok( 1 === count( $rows( 'mm-b', 'first_role' ) ), 'same role at another meeting: still one e-mail' );
TMMT_Email_Settings::save_toggles( array_diff( array_keys( TMMT_Email_Settings::recap_sections() + TMMT_Email_Settings::email_types() ), array( 'first_role' ) ) );
$wpdb->query( "DELETE FROM $q WHERE tm_id = 'mm-b'" ); // phpcs:ignore
TMMT_Member_Mails::first_roles();
$ok( ! $rows( 'mm-b', 'first_role' ), 'admin switch off: no first-time role e-mail' );
delete_option( 'tmmt_email_toggles' );

// ---- 2. Goal e-mail ---------------------------------------------------------------------------------
$gt = tmmt_table( 'goals' );
$old = wp_date( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
foreach ( array( 'presentation-mastery', 'dynamic-leadership' ) as $p ) {
	$wpdb->insert( $gt, array( 'tm_id' => 'mm-a', 'path_name' => $p, 'goal_type' => 'complete_level', 'target' => '2', 'deadline' => wp_date( 'Y-m-d', time() + 200 * DAY_IN_SECONDS ), 'notes' => '', 'set_by' => 'member', 'status' => '', 'created_at' => $old, 'updated_at' => $old ) );
}
$member( 'mm-g', 'MM Recent', array( 'email_goals' ) );
$wpdb->insert( $gt, array( 'tm_id' => 'mm-g', 'path_name' => 'presentation-mastery', 'goal_type' => 'speeches', 'target' => '3', 'deadline' => wp_date( 'Y-m-d', time() + 200 * DAY_IN_SECONDS ), 'notes' => '', 'set_by' => 'member', 'status' => '', 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
$res = TMMT_Member_Mails::goal_mails();
$ga  = $rows( 'mm-a', 'goals' );
$ok( 1 === count( $ga ) && false !== strpos( $ga[0]->body, 'survey=presentation-mastery' ) && false !== strpos( $ga[0]->body, 'survey=dynamic-leadership' ), 'one goal e-mail per member with one survey link per path (2)' );
$ok( ! isset( $res['mm-g'] ) && ! $rows( 'mm-g', 'goals' ), 'goals changed in the last 6 weeks: skipped' );
$ok( ! isset( $res['mm-n'] ) && ! isset( $res['mm-b'] ), 'members without the flag: nothing' );
TMMT_Member_Mails::goal_mails();
$ok( 1 === count( $rows( 'mm-a', 'goals' ) ), 'again the same day / within N months: nothing' );
// As if the first one went out 100 days ago (its dedupe key carries that day).
$wpdb->update( $q, array( 'created_at' => wp_date( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ), 'dedupe_key' => 'goals:mm-a:old' ), array( 'tm_id' => 'mm-a', 'type' => 'goals' ) );
TMMT_Member_Mails::goal_mails();
$ok( 2 === count( $rows( 'mm-a', 'goals' ) ), 'after N months (3, setting): the next one' );
update_option( 'tmmt_goal_interval_months', 6 );
$wpdb->query( "UPDATE $q SET created_at = '" . esc_sql( wp_date( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) ) . "', dedupe_key = CONCAT('goals:mm-a:old', id) WHERE tm_id = 'mm-a' AND type = 'goals'" ); // phpcs:ignore
TMMT_Member_Mails::goal_mails();
$ok( 2 === count( $rows( 'mm-a', 'goals' ) ), 'interval 6 months: 100 days is too soon' );
delete_option( 'tmmt_goal_interval_months' );

// ---- 3. Mentor: goals updated -------------------------------------------------------------------------
TMMT_Mentor_Mails::flush();
TMMT_Goals::save( 'mm-c', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '2', 'deadline' => wp_date( 'Y-m-d', time() + 120 * DAY_IN_SECONDS ) ), 'member' );
TMMT_Survey::save( 'mm-c', 'presentation-mastery', array( 'speech_frequency' => 'month' ) );
$f  = TMMT_Mentor_Mails::flush();
$mu = $rows( 'mm-men', 'mentor_goals_updated' );
$ok( 1 === count( $mu ) && is_int( $f['mm-c'] ), 'mentee updated goals: one e-mail to the mentor' );
$ok( $mu && false !== strpos( $mu[0]->body, 'MM Carl updated their goals' ) && false !== strpos( $mu[0]->body, 'new goal' ) && false !== strpos( $mu[0]->body, 'answered the survey' ) && false !== strpos( $mu[0]->body, 'MMmentorCode01' ), 'lists what changed and links the mentor\'s page' );
TMMT_Goals::save( 'mm-c', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '3', 'deadline' => wp_date( 'Y-m-d', time() + 120 * DAY_IN_SECONDS ) ), 'member' );
$f = TMMT_Mentor_Mails::flush();
$ok( 'already today' === $f['mm-c'] && 1 === count( $rows( 'mm-men', 'mentor_goals_updated' ) ), 'second update the same day: no second e-mail' );
$member( 'mm-e', 'MM Emil', array(), array( 'mentor_tm_id' => 'mm-men', 'mentor_name' => 'MM Mentor' ) );
TMMT_Goals::save( 'mm-e', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '2', 'deadline' => wp_date( 'Y-m-d', time() + 120 * DAY_IN_SECONDS ) ), 'mentor' );
$ok( array() === TMMT_Mentor_Mails::flush(), 'the mentor changed it themselves: no e-mail' );
TMMT_Goals::save( 'mm-d', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '2', 'deadline' => wp_date( 'Y-m-d', time() + 120 * DAY_IN_SECONDS ) ), 'member' );
TMMT_Mentor_Mails::flush();
$ok( ! $rows( 'mm-n', 'mentor_goals_updated' ), 'mentor without email_mentor flag: nothing' );
$wpdb->update( $mt, array( 'mentor_mails_on' => 0 ), array( 'tm_id' => 'mm-men' ) );
TMMT_Goals::save( 'mm-e', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '4', 'deadline' => wp_date( 'Y-m-d', time() + 120 * DAY_IN_SECONDS ) ), 'member' );
TMMT_Mentor_Mails::flush();
$ok( 1 === count( $rows( 'mm-men', 'mentor_goals_updated' ) ), 'mentor switched mentor e-mails off: nothing' );
$wpdb->update( $mt, array( 'mentor_mails_on' => 1 ), array( 'tm_id' => 'mm-men' ) );

// ---- 4. Mentor: off track ----------------------------------------------------------------------------
TMMT_Mentor_Mails::off_track();
$goal = TMMT_Goals::get( 'mm-c', 'presentation-mastery' );
TMMT_Goals::store_status( $goal, array( 'status' => 'green', 'left' => 3, 'interval_days' => 50 ) );
TMMT_Goals::store_status( TMMT_Goals::get( 'mm-c', 'presentation-mastery' ), array( 'status' => 'amber', 'left' => 3, 'interval_days' => 21 ) );
TMMT_Mentor_Mails::off_track();
$ot = $rows( 'mm-men', 'mentor_off_track' );
$ok( 1 === count( $ot ) && false !== strpos( $ot[0]->body, 'is now amber' ) && false !== strpos( $ot[0]->body, '3 projects left' ) && false !== strpos( $ot[0]->body, '1 speech every 3 weeks needed' ), 'green → amber: one e-mail with what is left and the pace' );
$ok( ! TMMT_Goals::events( true ) || ! wp_list_filter( TMMT_Goals::events( true ), array( 'tm_id' => 'mm-c' ) ), 'event marked notified' );
TMMT_Goals::store_status( TMMT_Goals::get( 'mm-c', 'presentation-mastery' ), array( 'status' => 'amber', 'left' => 3, 'interval_days' => 18 ) );
TMMT_Mentor_Mails::off_track();
$ok( 1 === count( $rows( 'mm-men', 'mentor_off_track' ) ), 'staying amber: nothing' );
TMMT_Goals::store_status( TMMT_Goals::get( 'mm-c', 'presentation-mastery' ), array( 'status' => 'red', 'left' => 3, 'interval_days' => 9 ) );
TMMT_Mentor_Mails::off_track();
$ot = $rows( 'mm-men', 'mentor_off_track' );
$ok( 2 === count( $ot ) && false !== strpos( $ot[1]->body, 'is now red' ), 'amber → red: a second e-mail' );
TMMT_Goals::store_status( TMMT_Goals::get( 'mm-c', 'presentation-mastery' ), array( 'status' => 'green', 'left' => 1, 'interval_days' => 60 ) );
TMMT_Mentor_Mails::off_track();
$ok( 2 === count( $rows( 'mm-men', 'mentor_off_track' ) ), 'better again: nothing' );
$dg = TMMT_Goals::get( 'mm-d', 'presentation-mastery' );
TMMT_Goals::store_status( $dg, array( 'status' => 'green', 'left' => 3, 'interval_days' => 50 ) );
TMMT_Goals::store_status( TMMT_Goals::get( 'mm-d', 'presentation-mastery' ), array( 'status' => 'red', 'left' => 3, 'interval_days' => 5 ) );
$out = TMMT_Mentor_Mails::off_track();
$ok( ! $rows( 'mm-n', 'mentor_off_track' ) && ! wp_list_filter( TMMT_Goals::events( true ), array( 'tm_id' => 'mm-d' ) ), 'mentor without flag: no e-mail, event still marked notified' );

// ---- 5. Forgot-link ---------------------------------------------------------------------------------
$req = function ( $user ) use ( $run ) {
	$r = TMMT_Requests::create( 'forgot_link', '', array( 'username' => 'mm-user' ) );
	$run( 'report-request', array( 'id' => $r['id'], 'status' => 'done', 'result' => array( 'user_id' => $user ) ) );
	return $r['id'];
};
$r1  = $req( 'mm-fl' );
$r2  = $req( 'mm-n' );
$r3  = $req( null );
$out = TMMT_Member_Mails::forgot_links();
$fl  = $rows( 'mm-fl', 'forgot_link' );
$code_now = $wpdb->get_var( "SELECT link_code FROM $mt WHERE tm_id = 'mm-fl'" ); // phpcs:ignore
$ok( 'queued' === $out[ $r1 ] && 1 === count( $fl ) && false !== strpos( $fl[0]->body, 'older links no longer work' ) && 'MMforgotCode01' !== $code_now && false !== strpos( $fl[0]->body, $code_now ), 'flagged member: personal link e-mail with a new code' );
$ok( 'skipped' === $out[ $r2 ] && ! $rows( 'mm-n', 'forgot_link' ) && ! $wpdb->get_var( "SELECT link_code FROM $mt WHERE tm_id = 'mm-n'" ), 'member without the flag: nothing, link unchanged' ); // phpcs:ignore
$ok( 'unknown' === $out[ $r3 ], 'unknown username: nothing' );
$ok( array() === TMMT_Member_Mails::forgot_links(), 'each request handled once' );

// ---- 6. Everything runs from the tick ------------------------------------------------------------------
$has = array_map( static fn( $c ) => is_array( $c['function'] ) ? implode( '::', $c['function'] ) : '', array_merge( ...array_values( $GLOBALS['wp_filter']['tmmt_tick']->callbacks ) ) );
$ok( ! array_diff( array( 'TMMT_Recap::tick', 'TMMT_Member_Mails::tick', 'TMMT_Mentor_Mails::off_track' ), $has ), 'recaps, member e-mails and off-track run on tmmt_tick' );

$cleanup();
foreach ( $keep as $o => $v ) {
	null === $v ? delete_option( $o ) : update_option( $o, $v, false );
}
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
