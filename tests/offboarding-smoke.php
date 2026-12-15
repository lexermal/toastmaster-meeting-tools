<?php
/**
 * Smoke test for the offboarding reminders, the daily cron job, board roles and the "attendance is final"
 * rule for missed meetings. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/offboarding-smoke.php
 * Uses only made-up members (tm_id "ob-...", never a real easy-Speak user) and meetings (es_meeting_id
 * "ob-...", dated 2003 or the last few days), all deleted at the end with their queued e-mails. Board
 * roles and the reminder settings of the site are put back afterwards.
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
$mtg  = tmmt_table( 'meetings' );
$keep = array();
foreach ( array( 'tmmt_email_toggles', 'tmmt_email_subject_prefix', 'tmmt_offboarding', 'tmmt_member_drifting_meetings', 'tmmt_member_checkin_meetings', 'tmmt_member_inactive_meetings' ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
// set-board-roles replaces everyone's offices: remember the real ones.
$roles_before = array_map( static fn( $m ) => array( 'tm_id' => $m['tm_id'], 'club_roles' => $m['club_roles'] ), array_filter( TMMT_Members::all(), static fn( $m ) => $m['club_roles'] && 0 !== strpos( $m['tm_id'], 'ob-' ) ) );
$cleanup      = function () use ( $wpdb, $mtg ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	$wpdb->query( "DELETE FROM $mtg WHERE es_meeting_id LIKE 'ob-%'" );
	foreach ( array( 'members', 'email_queue', 'member_summary', 'meeting_attendance' ) as $t ) {
		$wpdb->query( 'DELETE FROM ' . tmmt_table( $t ) . " WHERE tm_id LIKE 'ob-%'" );
	}
	// phpcs:enable
};
$cleanup();
$t0 = current_time( 'mysql' );
update_option( 'tmmt_email_subject_prefix', '[Test] ' );
delete_option( 'tmmt_email_toggles' );
delete_option( 'tmmt_offboarding' );

// ---- 1. Settings: defaults, validation, unknown recipients -------------------------------------------
foreach ( array( 'tmmt_member_drifting_meetings', 'tmmt_member_checkin_meetings', 'tmmt_member_inactive_meetings' ) as $o ) {
	delete_option( $o );
}
$st = TMMT_Offboarding_Settings::get();
$ok( array( 3, 6, 8 ) === array_column( $st, 'meetings' ) && array( true, true, true ) === array_column( $st, 'enabled' ), 'defaults: 3 / 6 / 8, all on' );
$ok( array( array( 'mentor' ), array( 'mentor', 'President' ), array( 'mentor', 'President', 'VPM' ) ) === array_column( $st, 'recipients' ), 'default recipients: mentor; mentor + President; mentor + President + VPM' );
$ok( TMMT_Email_Settings::type_allowed( 'offboarding' ) && ! isset( TMMT_Email_Settings::email_types()['offboarding'] ), 'type allowed while a stage is on, no switch of its own' );
$ok( is_wp_error( TMMT_Offboarding_Settings::save( array( 2 => array( 'meetings' => 3 ) ) ) ), 'N1 < N2 enforced' );
$ok( is_wp_error( TMMT_Offboarding_Settings::save( array( 3 => array( 'meetings' => 6 ) ) ) ), 'N2 < N3 enforced' );
$ok( is_wp_error( TMMT_Offboarding_Settings::save( array( 1 => array( 'meetings' => 0 ) ) ) ), 'N1 at least 1' );
TMMT_Offboarding_Settings::save( array( 1 => array( 'recipients' => array( 'VPE', 'Treasurer', 'x', 'mentor' ) ) ) );
$ok( array( 'mentor', 'VPE' ) === TMMT_Offboarding_Settings::get()[1]['recipients'], 'unknown recipients dropped on save' );
TMMT_Offboarding_Settings::save( array( 1 => array( 'enabled' => false ), 2 => array( 'enabled' => false ), 3 => array( 'enabled' => false ) ) );
$ok( ! TMMT_Email_Settings::type_allowed( 'offboarding' ), 'all stages off: the e-mail type is off' );
delete_option( 'tmmt_offboarding' );

// ---- 2. Board roles ---------------------------------------------------------------------------------
$member = function ( $tm_id, $name, $extra = array() ) use ( $wpdb, $mt ) {
	$wpdb->insert( $mt, array_merge( array( 'name' => $name, 'tm_id' => $tm_id, 'feature_flags' => wp_json_encode( array( 'email_offboarding' ) ), 'last_attended_on' => current_time( 'Y-m-d' ) ), $extra ) );
};
$find   = function ( $tm_id ) {
	$m = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => $tm_id ) );
	return $m ? reset( $m ) : null;
};
// Recipients came today; the absent members (gone since 2003) are a, b, c, d, e, p and x.
$gone = array( 'last_attended_on' => '2003-01-01' );
$member( 'ob-a', 'OB Anna', $gone + array( 'mentor_tm_id' => 'ob-men', 'mentor_name' => 'OB Mentor', 'feature_flags' => '' ) );
$member( 'ob-men', 'OB Mentor' );
$member( 'ob-pres', 'OB President' );
$member( 'ob-vpm', 'OB Vpm' );
$member( 'ob-vpe', 'OB Vpe' );
$member( 'ob-mp', 'OB MentorPres' );
$member( 'ob-b', 'OB Bert', $gone + array( 'mentor_tm_id' => 'ob-mp', 'mentor_name' => 'OB MentorPres' ) );
$member( 'ob-c', 'OB Carl', $gone );
$member( 'ob-nf', 'OB Noflag', array( 'feature_flags' => '' ) );
$member( 'ob-d', 'OB Dora', $gone + array( 'mentor_tm_id' => 'ob-nf', 'mentor_name' => 'OB Noflag' ) );
$member( 'ob-sw', 'OB Switchoff', array( 'mentor_mails_on' => 0 ) );
$member( 'ob-e', 'OB Emil', $gone + array( 'mentor_tm_id' => 'ob-sw', 'mentor_name' => 'OB Switchoff' ) );
$member( 'ob-p', 'OB Paused', $gone + array( 'membership' => 'paused', 'paused_until' => '2099-01-01', 'mentor_tm_id' => 'ob-men' ) );
$member( 'ob-x', 'OB Departed', $gone + array( 'membership' => 'departed', 'mentor_tm_id' => 'ob-men' ) );
$payload = array(
	array( 'tm_id' => 'ob-pres', 'club_roles' => array( 'President' ) ),
	array( 'tm_id' => 'ob-mp', 'club_roles' => array( 'Club President' ) ),
	array( 'tm_id' => 'ob-vpm', 'club_roles' => array( 'VP Membership' ) ),
	array( 'tm_id' => 'ob-vpe', 'club_roles' => array( 'Vice President of Education', 'Webmaster' ) ), // the spelling the live easy-Speak roster uses
	array( 'tm_id' => 'ob-a', 'club_roles' => array( 'Member' ) ),
	array( 'tm_id' => 'ob-c', 'club_roles' => array() ),
);
delete_transient( TMMT_Cron::LOCK );
$r = $run( 'set-board-roles', array( 'members' => $payload ) );
$ok( ! is_wp_error( $r ) && 4 === $r['updated'], 'set-board-roles stores 4 office holders' );
$ok( array( 'President' ) === $find( 'ob-mp' )['club_roles'] && array( 'VPM' ) === $find( 'ob-vpm' )['club_roles'], 'office names normalised' );
$ok( array( 'VPE', 'Webmaster' ) === $find( 'ob-vpe' )['club_roles'], 'unknown office kept as sent' );
$ok( array() === $find( 'ob-a' )['club_roles'] && array() === $find( 'ob-c' )['club_roles'], '"Member" placeholder and empty lists hold nothing' );
$ok( (bool) get_transient( TMMT_Cron::LOCK ), 'set-board-roles sets the sync lock' );
$run( 'set-board-roles', array( 'members' => $payload ) );
$ok( array( 'VPE', 'Webmaster' ) === $find( 'ob-vpe' )['club_roles'] && array( 'ob-mp', 'ob-pres' ) === wp_list_pluck( TMMT_Board_Roles::holders( 'President' ), 'tm_id' ), 'repeating it changes nothing; holders() finds both presidents' );
$run( 'set-board-roles', array( 'members' => array_slice( $payload, 0, 3 ) ) );
$ok( array() === $find( 'ob-vpe' )['club_roles'], 'a member missing from the payload loses the roles' );
$run( 'set-board-roles', array( 'members' => $payload ) );

// ---- 3. Missed meetings only count once attendance is final ------------------------------------------
$today   = current_time( 'Y-m-d' );
$day     = static fn( $n ) => wp_date( 'Y-m-d', strtotime( $today . ' 12:00:00' ) + $n * DAY_IN_SECONDS );
$meeting = function ( $es, $date, $extra = array() ) use ( $wpdb, $mtg ) {
	$wpdb->insert( $mtg, array_merge( array( 'meeting_date' => $date, 'status' => 'completed', 'source' => 'live', 'created_at' => current_time( 'mysql' ), 'es_meeting_id' => $es ), $extra ) );
	return (int) $wpdb->insert_id;
};
$member( 'ob-q', 'OB Probe', array( 'last_attended_on' => $day( -12 ) ) );
$missed = static fn( $tm_id ) => TMMT_Members::missed_counts()[ $tm_id ];
$c0     = $missed( 'ob-q' );
$recent = $meeting( 'ob-recent', $day( -1 ) );
$ok( $c0 === $missed( 'ob-q' ), 'a held meeting younger than 7 days without final attendance does not count' );
$wpdb->update( $mtg, array( 'attendance_final' => 1 ), array( 'id' => $recent ) );
$ok( $c0 + 1 === $missed( 'ob-q' ), 'with attendance_final it counts' );
$meeting( 'ob-old', $day( -9 ) );
$ok( $c0 + 2 === $missed( 'ob-q' ), 'a meeting older than 7 days counts without the flag' );
$meeting( 'ob-imp', $day( -3 ), array( 'source' => 'imported', 'attendance_final' => 1 ) );
$meeting( 'ob-future', $day( 2 ), array( 'attendance_final' => 1 ) );
$ok( $c0 + 2 === $missed( 'ob-q' ), 'imported meetings and meetings not held yet do not count' );
// Came without an RSVP: the meeting only counts once final, and then the attendance arrives with it.
$member( 'ob-r', 'OB Norsvp', array( 'last_attended_on' => $day( -12 ) ) );
$wpdb->update( $mtg, array( 'attendance_final' => 0 ), array( 'id' => $recent ) );
$r0 = $missed( 'ob-r' );
$run( 'sync-members', array( 'members' => array( array( 'tm_id' => 'ob-r', 'name' => 'OB Norsvp', 'attended_on' => $day( -1 ) ) ) ) );
$wpdb->update( $mtg, array( 'attendance_final' => 1 ), array( 'id' => $recent ) );
$ok( 0 === $missed( 'ob-r' ) && $r0 >= 1, 'a member who came without an RSVP is not counted absent once attendance is final' );
$ok( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $mtg WHERE meeting_date = %s AND es_meeting_id IS NULL AND source = 'live'", '2003-03-03' ) ), 'no hand-made meeting on 2003-03-03 (sync below would adopt it)' ); // phpcs:ignore
$sync = static fn( $extra ) => $run( 'sync-meetings', array( 'meetings' => array( array_merge( array( 'es_meeting_id' => 'ob-sync', 'date' => '2003-03-03', 'time' => '17:45' ), $extra ) ) ) );
$fin  = static fn() => (int) $wpdb->get_var( "SELECT attendance_final FROM $mtg WHERE es_meeting_id = 'ob-sync'" ); // phpcs:ignore
$sync( array( 'attendance_final' => true, 'hash' => 'h1' ) );
$f1 = $fin();
$sync( array( 'hash' => 'h2' ) );
$f2 = $fin();
$sync( array( 'attendance_final' => false, 'hash' => 'h3' ) );
$ok( 1 === $f1 && 1 === $f2 && 0 === $fin(), 'sync-meetings stores attendance_final, keeps it when left out' );
$wpdb->query( "DELETE FROM $mtg WHERE es_meeting_id IN ('ob-recent', 'ob-old', 'ob-imp', 'ob-future', 'ob-sync')" ); // phpcs:ignore
$wpdb->query( "DELETE FROM $mt WHERE tm_id IN ('ob-q', 'ob-r')" ); // phpcs:ignore

// ---- 4. Stages: one e-mail per recipient at 3, 6 and 8 ----------------------------------------------
// Every live meeting since 2003 counts for these members, so the numbers are set relative to what is
// already in the database (B).
$base = $missed( 'ob-a' );
TMMT_Offboarding_Settings::save( array( 1 => array( 'meetings' => $base + 3 ), 2 => array( 'meetings' => $base + 6 ), 3 => array( 'meetings' => $base + 8 ) ) );
$n    = 0;
$add  = function ( $k ) use ( &$n, $meeting ) {
	for ( $i = 0; $i < $k; $i++ ) {
		++$n;
		$meeting( 'ob-' . $n, sprintf( '2003-01-%02d', $n + 1 ) );
	}
};
// E-mails to one recipient about one absent member.
$rows = function ( $to, $about = 'OB Anna' ) use ( $wpdb, $q ) {
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $q WHERE tm_id = %s AND type = 'offboarding' AND subject LIKE %s ORDER BY id", $to, '%' . $wpdb->esc_like( $about ) . '%' ) ); // phpcs:ignore
};
$day_job = function () {
	TMMT_Members::refresh_memberships();
	return TMMT_Offboarding::run();
};
$all_ob = function () use ( $wpdb, $q ) {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q WHERE type = 'offboarding' AND tm_id LIKE 'ob-%'" ); // phpcs:ignore
};
$add( 2 );
$day_job();
$ok( 0 === $all_ob(), '2 missed: nothing' );
$add( 1 );
$out = $day_job();
$ok( 1 === count( $rows( 'ob-men' ) ) && 0 === count( $rows( 'ob-pres' ) ) && 1 === $out['ob-a']['stage'], '3 missed: one e-mail to the mentor only' );
$m1 = $rows( 'ob-men' )[0];
$ok( false !== strpos( $m1->subject, '[Test] OB Anna has missed' ) && false !== strpos( $m1->body, 'Reach out to OB personally' ) && false !== strpos( $m1->body, 'page=tmmt-members#tmmt-member-' ) && false === strpos( $m1->body, 'Meetings missed in a row' ) && false === strpos( $m1->body, 'Mentor:' ) && false === strpos( $m1->body, 'Nothing is sent to the member' ), 'stage 1 e-mail to the mentor: facts, steps and the wp-admin link, no missed-count line, no mentor line, no small print' );
$ok( 'drifting' === $find( 'ob-a' )['membership'], 'status drifting at the same number' );
$before = $all_ob();
$day_job();
$ok( $before === $all_ob(), 'a second run sends nothing' );
$add( 2 );
$day_job();
$ok( 1 === count( $rows( 'ob-men' ) ), '5 missed: nothing new' );
$add( 1 );
$day_job();
$ok( 2 === count( $rows( 'ob-men' ) ) && 1 === count( $rows( 'ob-pres' ) ) && 0 === count( $rows( 'ob-vpm' ) ), '6 missed: mentor and President, one each' );
$ok( false !== strpos( $rows( 'ob-pres' )[0]->body, 'pause date' ) && false !== strpos( $rows( 'ob-pres' )[0]->subject, 'check in' ), 'stage 2 e-mail mentions the pause date' );
$ok( false !== strpos( $rows( 'ob-pres' )[0]->body, 'Mentor:' ) && false !== strpos( $rows( 'ob-pres' )[0]->body, 'OB Mentor' ) && false === strpos( $rows( 'ob-men' )[1]->body, 'Mentor:' ), 'a board member sees the mentor line, the mentor does not' );
$ok( 1 === count( $rows( 'ob-mp', 'check in with OB Bert' ) ) && false === strpos( $rows( 'ob-mp', 'check in with OB Bert' )[0]->body, 'Mentor:' ), 'mentor who is also President gets one e-mail for Bert (and none twice), without a mentor line' );
$add( 1 );
$day_job();
$ok( 2 === count( $rows( 'ob-men' ) ), '7 missed: nothing new' );
$add( 1 );
$day_job();
$s3 = $rows( 'ob-vpm' );
$ok( 3 === count( $rows( 'ob-men' ) ) && 2 === count( $rows( 'ob-pres' ) ) && 1 === count( $s3 ) && 0 === count( $rows( 'ob-vpe' ) ), '8 missed: President, VPM and mentor' );
$ok( $s3 && false !== strpos( $s3[0]->body, 'with their consent' ) && false !== strpos( $s3[0]->body, 'inactive in easy-Speak' ) && false !== strpos( $s3[0]->body, 're-join' ), 'stage 3 e-mail: appreciation, consent, door open, easy-Speak' );
$ok( 'inactive' === $find( 'ob-a' )['membership'] && 3 === $find( 'ob-a' )['offboarding_stage'], 'status inactive at the same number, marker 3' );
$ok( 0 === count( $rows( 'ob-a', '' ) ) && 0 === count( $rows( 'ob-b', '' ) ), 'the absent members themselves get nothing' );
$keys = $wpdb->get_col( "SELECT dedupe_key FROM $q WHERE tm_id = 'ob-men' AND type = 'offboarding' ORDER BY id" ); // phpcs:ignore
$ok( 3 === count( array_unique( $keys ) ) && 0 === strpos( $keys[0], 'offboarding:ob-men:ob-a:1:2003-01-01' ), 'per-recipient dedupe key per stage' );
$ok( 0 === $find( 'ob-p' )['offboarding_stage'] && 0 === $find( 'ob-x' )['offboarding_stage'], 'paused and departed members are skipped (marker untouched)' );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q WHERE type = 'offboarding' AND (subject LIKE '%OB Paused%' OR subject LIKE '%OB Departed%')" ), 'no e-mail about paused or departed members' ); // phpcs:ignore

// ---- 5. Recipients that resolve to nobody, no flag, switch off: logged once ---------------------------
// Carl, Dora and Emil went through all three stages with Anna: one log line per stage (the mentor is
// ticked at every stage), and none more on later runs.
$log = function ( $needle ) use ( $t0 ) {
	return count( array_filter( TMMT_Email_Log::read( current_time( 'Y-m-d' ) ), static fn( $e ) => $e['time'] >= $t0 && 'offboarding' === $e['type'] && 'skipped' === $e['event'] && false !== strpos( $e['error'] . ' ' . $e['tm_id'], $needle ) ) );
};
$ok( 3 === $log( 'mentor (for OB Carl)' ) && ! $wpdb->get_var( "SELECT id FROM $q WHERE subject LIKE '%OB Carl has missed%'" ), 'no mentor: logged once per stage; the stage 1 e-mail goes to nobody else' ); // phpcs:ignore
$ok( 0 === count( $rows( 'ob-nf', '' ) ) && 3 === $log( 'ob-nf' ) && false !== strpos( implode( ' ', array_column( TMMT_Email_Log::read( current_time( 'Y-m-d' ) ), 'error' ) ), 'email_offboarding is off' ), 'recipient without email_offboarding: logged once per stage' );
$ok( 0 === count( $rows( 'ob-sw', '' ) ) && 3 === $log( 'ob-sw' ), 'recipient with "E-mails about my mentees" off: logged once per stage' );
$day_job();
$ok( 3 === $log( 'mentor (for OB Carl)' ) && 3 === $log( 'ob-nf' ) && 3 === $log( 'ob-sw' ), 'no daily repeat of the log lines' );

// ---- 6. Jump, migration, reset ------------------------------------------------------------------------
$add( 1 );
$member( 'ob-j', 'OB Jump', $gone + array( 'mentor_tm_id' => 'ob-men', 'mentor_name' => 'OB Mentor' ) );
$day_job();
$jump = $wpdb->get_col( "SELECT subject FROM $q WHERE type = 'offboarding' AND subject LIKE '%OB Jump%'" ); // phpcs:ignore
$ok( $jump && ! array_filter( $jump, static fn( $s ) => false === strpos( $s, 'is now inactive' ) ), '9 missed with marker 0: only the stage 3 e-mail' );
$member( 'ob-mig', 'OB Migrated', $gone + array( 'mentor_tm_id' => 'ob-men', 'mentor_name' => 'OB Mentor' ) );
TMMT_Offboarding::remark_all();
$ok( 3 === $find( 'ob-mig' )['offboarding_stage'], 'migration: marker set to the current stage' );
$day_job();
$ok( ! $wpdb->get_var( "SELECT id FROM $q WHERE subject LIKE '%OB Migrated%'" ), 'migration: nothing sent on the next run' ); // phpcs:ignore
$last = sprintf( '2003-01-%02d', $n + 1 );
$run( 'sync-members', array( 'members' => array( array( 'tm_id' => 'ob-a', 'name' => 'OB Anna', 'attended_on' => $last ) ) ) );
$day_job();
$ok( 0 === $find( 'ob-a' )['offboarding_stage'] && 'active' === $find( 'ob-a' )['membership'], 'attending: marker back to 0, active again' );
$add( 3 );
$out_reset = $day_job()['ob-a']['stage'];
$ok( 4 === count( $rows( 'ob-men' ) ) && false !== strpos( $rows( 'ob-men' )[3]->body, 'Reach out' ) && 1 === $out_reset, 'a new streak of 3: a new stage 1 e-mail' );

// ---- 7. Settings changes re-mark silently --------------------------------------------------------------
$member( 'ob-s', 'OB Settings', array( 'mentor_tm_id' => 'ob-men', 'mentor_name' => 'OB Mentor', 'last_attended_on' => $last ) );
TMMT_Offboarding::remark_all();
$cnt = $all_ob();
TMMT_Offboarding_Settings::save( array( 1 => array( 'meetings' => $base + 1 ), 2 => array( 'meetings' => $base + 2 ) ) );
$day_job();
$ok( $cnt === $all_ob() && 2 === $find( 'ob-s' )['offboarding_stage'], 'lowering N2: re-marked, no e-mail for existing streaks' );
TMMT_Offboarding_Settings::save( array( 1 => array( 'meetings' => $base + 3, 'enabled' => false ), 2 => array( 'meetings' => $base + 6 ) ) );
$member( 'ob-off', 'OB Stageoff', array( 'mentor_tm_id' => 'ob-men', 'mentor_name' => 'OB Mentor', 'last_attended_on' => sprintf( '2003-01-%02d', $n - 2 ) ) );
$out = $day_job();
$ok( 'off' === $out['ob-off']['result'] && $cnt === $all_ob() && 'drifting' === $find( 'ob-off' )['membership'], 'stage switched off: no e-mail, status still flips' );
TMMT_Offboarding_Settings::save( array( 1 => array( 'enabled' => true ) ) );
$day_job();
$ok( $cnt === $all_ob(), 'switching it on again does not mail the old streak' );

// ---- 8. Cron -------------------------------------------------------------------------------------------
$events = static function () {
	$count = 0;
	foreach ( (array) _get_cron_array() as $hooks ) {
		$count += isset( $hooks[ TMMT_Cron::HOOK ] ) ? count( $hooks[ TMMT_Cron::HOOK ] ) : 0;
	}
	return $count;
};
TMMT_Cron::schedule();
TMMT_Cron::schedule();
$next = wp_next_scheduled( TMMT_Cron::HOOK );
$ok( 1 === $events() && $next && '04:00' === wp_date( 'H:i', $next ) && 'daily' === wp_get_schedule( TMMT_Cron::HOOK ), 'tmmt_daily scheduled once, daily at 04:00 site time' );
$ok( array( 'TMMT_Members::refresh_memberships', 'TMMT_Members::prune_inactive', 'TMMT_Summary::daily', 'TMMT_Level_Mails::run', 'TMMT_Offboarding::run' ) === array_map( static fn( $j ) => implode( '::', $j ), TMMT_Cron::jobs() ), 'the five jobs run in order' );
$ok( has_action( TMMT_Cron::HOOK, array( 'TMMT_Cron', 'run' ) ) && ! has_action( 'init', array( 'TMMT_Members', 'refresh_memberships' ) ) && ! has_action( 'tmmt_tick', array( 'TMMT_Summary', 'daily' ) ), 'jobs hang on tmmt_daily, not on init or the tick' );
TMMT_Cron::lock();
$ran = TMMT_Cron::run();
$ok( ! $ran && 2 === $events() && wp_next_scheduled( TMMT_Cron::HOOK ) <= time() + 15 * MINUTE_IN_SECONDS + 5, 'sync lock: the job moves 15 minutes later' );
wp_unschedule_event( wp_next_scheduled( TMMT_Cron::HOOK ), TMMT_Cron::HOOK );
delete_transient( TMMT_Cron::LOCK );
$run( 'sync-members', array( 'members' => array( array( 'tm_id' => 'ob-s', 'name' => 'OB Settings' ) ) ) );
$ok( (bool) get_transient( TMMT_Cron::LOCK ), 'sync-members sets the sync lock' );
delete_transient( TMMT_Cron::LOCK );
// The old transient guards are gone: two refreshes in a row both work.
$wpdb->update( $mt, array( 'membership' => 'active', 'last_attended_on' => '2003-01-01' ), array( 'tm_id' => 'ob-c' ) );
TMMT_Members::refresh_memberships();
$first = $find( 'ob-c' )['membership'];
$wpdb->update( $mt, array( 'membership' => 'active' ), array( 'tm_id' => 'ob-c' ) );
TMMT_Members::refresh_memberships();
$ok( 'inactive' === $first && 'inactive' === $find( 'ob-c' )['membership'], 'refresh_memberships has no 5-minute guard any more' );

$cleanup();
TMMT_Board_Roles::set( array_values( $roles_before ) );
delete_transient( TMMT_Cron::LOCK );
foreach ( $keep as $o => $v ) {
	null === $v ? delete_option( $o ) : update_option( $o, $v, false );
}
TMMT_Offboarding::remark_all();
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
