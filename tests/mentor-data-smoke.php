<?php
/**
 * Smoke test for the member progress data layer (DB version 10+): the upgrade, speech evaluation and
 * audience ratings, feature flags, settings, the e-mail queue and log, and the abilities the club
 * manager (bridge) uses. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/mentor-data-smoke.php
 * Everything it creates is named "Mentor smoke ..." and deleted again at the end.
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
	$a = wp_get_ability( 'tm-meeting-tools/' . $name );
	if ( ! $a ) {
		return new WP_Error( 'missing', "ability $name missing" );
	}
	return $a->execute( $input );
};
$err = function ( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : '';
};
$cols = function ( $table ) use ( $wpdb ) {
	return $wpdb->get_col( 'SHOW COLUMNS FROM ' . tmmt_table( $table ) ); // phpcs:ignore
};

wp_set_current_user( 1 );
$mt = tmmt_table( 'members' );
// The member that gets feature flags here has a made-up tm_id ("test-155341") that can never be a real
// easy-Speak user, so even a bridge running next to this test can't e-mail anyone (SAFE_RECIPIENTS blocks
// it too), and every queued subject starts with "[Test]". Never change a member this test didn't create.
if ( $wpdb->get_var( "SELECT COUNT(*) FROM $mt WHERE tm_id = 'test-155341' AND name NOT LIKE 'Mentor smoke%'" ) ) { // phpcs:ignore
	echo "FAIL a member with tm_id test-155341 not made by this test exists in this database; this test would change it. Stopping.\n";
	return;
}
$wpdb->query( "DELETE FROM $mt WHERE name LIKE 'Mentor smoke%'" ); // phpcs:ignore
// The subjects below already start with "[Test]"; a local subject prefix would double it.
$prefix_before = get_option( 'tmmt_email_subject_prefix', null );
delete_option( 'tmmt_email_subject_prefix' );

// ---- 1. Upgrade ------------------------------------------------------------------------------
$ok( TMMT_DB_VERSION === get_option( 'tmmt_db_version' ), 'DB version is ' . TMMT_DB_VERSION );
foreach ( array( 'meeting_attendance', 'goals', 'survey_answers', 'busy_periods', 'resources', 'email_queue', 'requests', 'member_summary' ) as $t ) {
	$ok( (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', tmmt_table( $t ) ) ), "table $t exists" );
}
$ok( ! array_diff( array( 'es_username', 'joined_on', 'link_code', 'link_sent_at', 'recaps_on', 'mentor_mails_on', 'consent_feedback', 'feature_flags' ), $cols( 'members' ) ), 'members has the new columns' );
$ok( ! array_diff( array( 'es_meeting_id', 'synced_at', 'source', 'description' ), $cols( 'meetings' ) ), 'meetings has the new columns' );
$ok( ! array_diff( array( 'tm_id', 'es_role_item_id', 'slot', 'path_name', 'level', 'project' ), $cols( 'agenda_items' ) ), 'agenda_items has the new columns' );
foreach ( array( 'timings', 'filler_counts', 'feedback' ) as $t ) {
	$ok( in_array( 'tm_id', $cols( $t ), true ), "$t has tm_id" );
}
$ok( in_array( 'ratings', $cols( 'feedback' ), true ), 'feedback has ratings' );

// Backfill: a name that matches exactly one member gets linked, a name shared by two stays unlinked.
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341' ) );
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Twin', 'tm_id' => 'ms-t1' ) );
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Twin', 'tm_id' => 'ms-t2' ) );
$up_meeting = TMMT_Meetings::create( array( 'date' => '2026-01-05' ) );
$fb         = tmmt_table( 'feedback' );
foreach ( array( 'Mentor smoke Unique', 'Mentor smoke Twin' ) as $who ) {
	$wpdb->insert( $fb, array( 'meeting_id' => $up_meeting['id'], 'person_name' => $who, 'kind' => 'general', 'went_well' => '', 'potential' => '', 'body' => 'x', 'created_at' => current_time( 'mysql' ) ) );
}
update_option( 'tmmt_db_version', '9' );
TMMT_Install::maybe_upgrade();
$ok( TMMT_DB_VERSION === get_option( 'tmmt_db_version' ), 'upgrade from 9 sets version ' . TMMT_DB_VERSION );
$linked = $wpdb->get_results( $wpdb->prepare( "SELECT person_name, tm_id FROM $fb WHERE meeting_id = %d", $up_meeting['id'] ), OBJECT_K ); // phpcs:ignore
$ok( 'test-155341' === $linked['Mentor smoke Unique']->tm_id, 'backfill links a unique name' );
$ok( '' === $linked['Mentor smoke Twin']->tm_id, 'backfill leaves an ambiguous name unlinked' );
TMMT_Meetings::delete( $up_meeting['id'] );

$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'test-155341' ) );
$member = reset( $member );
$ok( $member && true === $member['recaps_on'] && true === $member['mentor_mails_on'] && false === $member['consent_feedback'], 'member defaults: recaps on, mentor mails on, no consent' );

// ---- 2. Speech evaluation as JSON, stars, old text ---------------------------------------------------
$ok( null === TMMT_Ratings::median( array( 5, 1 ) ), 'median hidden below 3 ratings' );
$ok( 3 === TMMT_Ratings::median( array( 1, 3, 5 ) ), 'median of 1, 3, 5 is 3' );
$ok( 2 === TMMT_Ratings::median( array( 5, 1, 2, 4 ) ), 'median of an even count is the lower middle (1,2,4,5 -> 2)' );
$ok( 4 === TMMT_Ratings::median( array( 4, 4, 5, 5 ) ), 'median 4,4,5,5 -> 4 (never flatters)' );
$ok( '★★★☆☆' === TMMT_Ratings::stars( 3 ), 'stars as text' );
$clean = TMMT_Ratings::sanitize( array( 'criteria' => array( 'clarity' => 9, 'gestures' => 2, 'bogus' => 3 ), 'comments' => array( 'gestures' => ' More hands ' ), 'tip' => 'Pause' ), true );
$ok( array( 'gestures' => 2 ) === $clean['criteria'] && 'More hands' === $clean['comments']['gestures'], 'sanitize drops unknown criteria and out-of-range stars' );

$ev_meeting = $run( 'create-meeting', array( 'date' => gmdate( 'Y-m-d', strtotime( '+2 days' ) ), 'template' => 'standard', 'theme' => 'Mentor smoke' ) );
$speech     = $ev_meeting['agenda'][6];
$run( 'update-agenda-item', array( 'item_id' => $speech['id'], 'person_name' => 'Mentor smoke Unique', 'speech_title' => 'Dots' ) );
$token = 'mentor-smoke-token';
$run( 'claim-speech-evaluation', array( 'meeting_id' => $ev_meeting['id'], 'agenda_item_id' => $speech['id'], 'token' => $token ) );
$data = array(
	'criteria' => array( 'clarity' => 4, 'vocal_variety' => 2 ),
	'comments' => array( 'clarity' => 'Clear structure', 'vocal_variety' => 'Vary the pace' ),
	'tip'      => 'Pause after the key sentence',
);
$saved = $run( 'save-speech-evaluation', array( 'meeting_id' => $ev_meeting['id'], 'agenda_item_id' => $speech['id'], 'giver_name' => 'Eva', 'ratings' => $data, 'token' => $token ) );
$ok( ! is_wp_error( $saved ) && 4 === $saved['feedback']['ratings']['criteria']['clarity'] && 'Pause after the key sentence' === $saved['feedback']['ratings']['tip'], 'speech evaluation saved as JSON ' . $err( $saved ) );
$ok( ! is_wp_error( $saved ) && false !== strpos( $saved['feedback']['body'], 'Clarity: ★★★★☆ Excels' ) && false !== strpos( $saved['feedback']['body'], 'Speech title: Dots' ), 'readable body generated from the JSON (for e-mails and the e-ink report)' );
$ok( ! is_wp_error( $saved ) && 'test-155341' === $saved['feedback']['tm_id'], 'evaluation linked to the member by name' );
$listed = $run( 'list-feedback', array( 'meeting_id' => $ev_meeting['id'], 'kind' => 'evaluation' ) );
$ok( $data['comments'] === $listed['feedback'][0]['ratings']['comments'], 'JSON round trip through list-feedback' );
$with_body = $run( 'save-speech-evaluation', array( 'meeting_id' => $ev_meeting['id'], 'agenda_item_id' => $speech['id'], 'giver_name' => 'Eva', 'ratings' => $data, 'body' => 'Text from the phone', 'token' => $token ) );
$ok( 'Text from the phone' === $with_body['feedback']['body'], 'a body sent by the tool is kept as the readable copy' );

// Audience stars: 3 people rate clarity, only 2 rate gestures (hidden).
foreach ( array( array( 5, 3 ), array( 2, 1 ), array( 4, null ) ) as $i => $stars ) {
	$crit = array( 'clarity' => $stars[0] );
	if ( $stars[1] ) {
		$crit['gestures'] = $stars[1];
	}
	$r = $run( 'submit-feedback', array( 'meeting_id' => $ev_meeting['id'], 'agenda_item_id' => $speech['id'], 'ratings' => array( 'criteria' => $crit ), 'went_well' => 0 === $i ? 'Great story' : '' ) );
	$ok( ! is_wp_error( $r ), 'audience feedback with stars saved ' . ( 0 === $i ? '(with text)' : '(stars only)' ) . ' ' . $err( $r ) );
}
$empty = $run( 'submit-feedback', array( 'meeting_id' => $ev_meeting['id'], 'agenda_item_id' => $speech['id'], 'ratings' => array( 'criteria' => array( 'clarity' => 0 ) ) ) );
$ok( is_wp_error( $empty ), 'audience feedback with neither text nor valid stars is rejected' );
$aud = $run( 'list-feedback', array( 'meeting_id' => $ev_meeting['id'], 'kind' => 'audience' ) )['feedback'];
$ok( array( 'clarity' => 4 ) === TMMT_Ratings::audience_medians( $aud ), 'audience median: clarity 2,4,5 -> 4; gestures with 2 ratings hidden' );

$html = TMMT_Report_View::render( array( 'meeting_id' => $ev_meeting['id'] ), 'admin' );
$ok( false !== strpos( $html, 'tmmt-ratings' ) && false !== strpos( $html, '4 of 5 stars' ) && false !== strpos( $html, 'Vary the pace' ), 'results show evaluator and audience stars and the comments' );
$ok( false === strpos( $html, '3 ratings' ) && false === strpos( $html, '(3)' ), 'no rating count shown' );

// An evaluation saved as plain text before this version still shows its text.
$wpdb->update( $fb, array( 'ratings' => null, 'body' => "Clarity: Accomplished (old text)\nOld comment" ), array( 'id' => $saved['feedback']['id'] ) );
$html = TMMT_Report_View::render( array( 'meeting_id' => $ev_meeting['id'] ), 'admin' );
$ok( false !== strpos( $html, 'Clarity: Accomplished (old text)' ), 'old text-only evaluation still displays' );
$pages = ( new ReflectionMethod( 'TMMT_OPDS_Reports', 'evaluator' ) );
$pages->setAccessible( true );
$evaluator_item = array_values( array_filter( $ev_meeting['agenda'], static fn( $i ) => 'Evaluator 1' === $i['label'] ) )[0];
$ctx            = array( 'meeting' => TMMT_Meetings::get( $ev_meeting['id'] ), 'feedback' => TMMT_Results::list_feedback( array( 'meeting_id' => $ev_meeting['id'] ) ) );
$opds           = $pages->invoke( null, $ctx, array( 'item' => $evaluator_item ) );
$ok( count( $opds ) >= 2 && 'Clarity' === $opds[1]['heading'], 'e-ink report still reads the old text evaluation' );
$wpdb->update( $fb, array( 'ratings' => wp_json_encode( $data ), 'body' => TMMT_Ratings::evaluation_text( $data ) ), array( 'id' => $saved['feedback']['id'] ) );
$ctx['feedback'] = TMMT_Results::list_feedback( array( 'meeting_id' => $ev_meeting['id'] ) );
$opds            = $pages->invoke( null, $ctx, array( 'item' => $evaluator_item ) );
$ok( 'Clarity' === $opds[1]['heading'] && false !== strpos( $opds[1]['blocks'][0]['t'], '★★★★☆' ), 'e-ink report shows stars for a JSON evaluation' );

// ---- 3. Feature flags and settings ----------------------------------------------------------------------
$uid = (int) $member['id'];
$ok( array() === $member['feature_flags'] && ! tmmt_member_has_flag( 'test-155341', 'email_recap' ), 'feature flags are all off by default' );
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'feature_flags' => array( 'email_recap', 'bogus' ) ) );
$ok( tmmt_member_has_flag( 'test-155341', 'email_recap' ) && ! tmmt_member_has_flag( 'test-155341', 'take_role' ), 'one flag switches on only its action; unknown flags dropped' );
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341' ) );
$ok( tmmt_member_has_flag( 'test-155341', 'email_recap' ), 'editing a member without flags keeps them' );
// Mentor picked in wp-admin (the Members edit dialog): by Toastmasters ID, the name comes from the list.
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Coach', 'tm_id' => 'test-mscoach' ) );
$coach_id = (int) $wpdb->insert_id;
$mentor_of = static fn() => $wpdb->get_row( "SELECT mentor_tm_id, mentor_name FROM $mt WHERE id = $uid", ARRAY_A ); // phpcs:ignore
$mentor_ok = TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'mentor_tm_id' => 'test-mscoach' ) );
$ok( true === $mentor_ok && array( 'mentor_tm_id' => 'test-mscoach', 'mentor_name' => 'Mentor smoke Coach' ) === $mentor_of(), 'mentor set by Toastmasters ID, name copied' );
$ok( is_wp_error( TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'mentor_tm_id' => 'test-155341' ) ) ) && is_wp_error( TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'mentor_tm_id' => 'nobody-here' ) ) ), 'no self or unknown mentor' );
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341' ) );
$ok( 'test-mscoach' === $mentor_of()['mentor_tm_id'], 'editing without a mentor keeps it' );
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'mentor_tm_id' => '' ) );
$ok( array( 'mentor_tm_id' => '', 'mentor_name' => '' ) === $mentor_of(), 'mentor cleared' );
TMMT_Members::delete( $coach_id );
delete_option( 'tmmt_email_toggles' );
$ok( TMMT_Email_Settings::enabled( 'recap_timing' ) && TMMT_Email_Settings::type_allowed( 'goals' ) && TMMT_Email_Settings::type_allowed( 'recap' ), 'e-mail switches are on by default' );
$ok( 3 === TMMT_Email_Settings::goal_interval_months() && 5 === TMMT_Email_Settings::sync_upcoming_meetings() && 12 === TMMT_Email_Settings::backfill_months() && 365 === tmmt_feedback_keep_days_consent(), 'setting defaults 3 months / 5 meetings / 12 months / 365 days' );
TMMT_Email_Settings::save_toggles( array( 'goals' ) );
$ok( ! TMMT_Email_Settings::type_allowed( 'recap' ) && TMMT_Email_Settings::type_allowed( 'goals' ), 'all recap sections off means no recaps' );
delete_option( 'tmmt_email_toggles' );

// Consent: feedback is kept longer for members who share it with their mentor.
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Consent', 'tm_id' => 'ms-c', 'consent_feedback' => 1 ) );
$purge_meeting = TMMT_Meetings::create( array( 'date' => '2026-01-12' ) );
$old           = wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
foreach ( array( 'ms-c', 'test-155341' ) as $who ) {
	$wpdb->insert( $fb, array( 'meeting_id' => $purge_meeting['id'], 'person_name' => $who, 'tm_id' => $who, 'kind' => 'audience', 'went_well' => 'x', 'potential' => '', 'body' => '', 'created_at' => $old ) );
}
delete_transient( 'tmmt_purge_feedback' );
TMMT_Results::purge_old_feedback();
$left = $wpdb->get_col( $wpdb->prepare( "SELECT tm_id FROM $fb WHERE meeting_id = %d", $purge_meeting['id'] ) ); // phpcs:ignore
$ok( array( 'ms-c' ) === $left, 'purge keeps 30-day-old feedback only for the consenting member' );
$ok( 365 === tmmt_feedback_keep_days_for( 'ms-c' ) && tmmt_feedback_keep_days() === tmmt_feedback_keep_days_for( 'test-155341' ), 'retention per member' );
TMMT_Meetings::delete( $purge_meeting['id'] );

// ---- 4. E-mail queue, log file, bridge abilities ------------------------------------------------------
$qt = tmmt_table( 'email_queue' );
$rt = tmmt_table( 'requests' );
$wpdb->query( "DELETE FROM $qt WHERE subject LIKE '[Test] Mentor smoke%'" ); // phpcs:ignore
$log_dir = TMMT_Email_Log::dir();
$ok( $log_dir && file_exists( "$log_dir/.htaccess" ) && file_exists( "$log_dir/index.php" ) && preg_match( '/tmmt-email-log-[A-Za-z0-9]{20}$/', $log_dir ), 'log folder has a random name, .htaccess and index.php' );
$today_file = $log_dir . '/' . current_time( 'Y-m-d' ) . '.log.php';
$old_file   = $log_dir . '/' . wp_date( 'Y-m-d', time() - 40 * DAY_IN_SECONDS ) . '.log.php';
file_put_contents( $old_file, TMMT_Email_Log::GUARD ); // phpcs:ignore
$log_lines = function () use ( $today_file ) {
	return file_exists( $today_file ) ? count( file( $today_file ) ) : 0;
};
$before = $log_lines();

$skip = TMMT_Email_Queue::enqueue( 'test-155341', 'goals', '[Test] Mentor smoke goals', '<p>Goals</p>' );
$ok( is_wp_error( $skip ) && 'tmmt_email_skipped' === $skip->get_error_code(), 'no flag: goal e-mail refused (' . $err( $skip ) . ')' );
$ok( $log_lines() > $before && false !== strpos( file_get_contents( $today_file ), '"skipped"' ), 'skipped e-mail written to the log' );
$ok( ! file_exists( $old_file ), 'log files older than 30 days deleted on write' );
$wpdb->update( $mt, array( 'recaps_on' => 0 ), array( 'id' => $uid ) );
$ok( is_wp_error( TMMT_Email_Queue::enqueue( 'test-155341', 'recap', '[Test] Mentor smoke recap', 'x' ) ), 'member switched recaps off: recap refused' );
$wpdb->update( $mt, array( 'recaps_on' => 1 ), array( 'id' => $uid ) );
TMMT_Email_Settings::save_toggles( array() );
$ok( is_wp_error( TMMT_Email_Queue::enqueue( 'test-155341', 'recap', '[Test] Mentor smoke recap', 'x' ) ), 'admin switch off beats the member flag' );
delete_option( 'tmmt_email_toggles' );
$q1 = TMMT_Email_Queue::enqueue( 'test-155341', 'recap', '[Test] Mentor smoke recap 1', '<p>Hello <strong>you</strong></p>', 'smoke-recap-1' );
$q2 = TMMT_Email_Queue::enqueue( 'test-155341', 'personal_link', '[Test] Mentor smoke link', '<p>Link</p>' );
$ok( is_int( $q1 ) && is_int( $q2 ), 'flagged recap and personal link (no flag needed) queued ' . $err( $q1 ) );
$ok( is_wp_error( TMMT_Email_Queue::enqueue( 'test-155341', 'recap', '[Test] Mentor smoke recap 1', 'x', 'smoke-recap-1' ) ), 'same dedupe key is not queued twice' );
$ok( false !== strpos( file_get_contents( $today_file ), '[Test] Mentor smoke recap 1' ), 'queued e-mail written to the log with its subject' );

$tick = $run( 'tick', array( 'limit' => 50 ) );
$mine = array_values( array_filter( is_wp_error( $tick ) ? array() : $tick['emails'], static fn( $e ) => in_array( $e['id'], array( $q1, $q2 ), true ) ) );
$ok( 2 === count( $mine ) && '<p>Hello <strong>you</strong></p>' === $mine[0]['body'] && 'test-155341' === $mine[0]['tm_id'] && 'Mentor smoke Unique' === $mine[0]['name'], 'tick returns the queued e-mails with tm_id, subject and HTML body ' . $err( $tick ) );
$ok( 5 === $tick['settings']['sync_upcoming_meetings'], 'tick tells the bridge the sync settings' );
$again = $run( 'tick', array( 'limit' => 50 ) );
$ok( ! array_intersect( array( $q1, $q2 ), wp_list_pluck( $again['emails'], 'id' ) ), 'a handed-out e-mail is not handed out again by the next tick' );
$sent = $run( 'report-email', array( 'id' => $q1, 'status' => 'sent' ) );
$ok( ! is_wp_error( $sent ) && 'sent' === $sent['status'] && 'sent' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $qt WHERE id = %d", $q1 ) ), 'report-email marks sent ' . $err( $sent ) ); // phpcs:ignore
$retry = $run( 'report-email', array( 'id' => $q2, 'status' => 'failed', 'error' => 'wait 3 seconds', 'retry' => true ) );
$ok( 'queued' === $retry['status'], 'failed with retry goes back to the queue' );
$back = $run( 'tick', array( 'limit' => 50 ) );
$ok( in_array( $q2, wp_list_pluck( $back['emails'], 'id' ), true ), 'retried e-mail handed out again' );
$fail = $run( 'report-email', array( 'id' => $q2, 'status' => 'failed', 'error' => 'easy-Speak said no' ) );
$ok( 'failed' === $fail['status'] && 'easy-Speak said no' === $wpdb->get_var( $wpdb->prepare( "SELECT error FROM $qt WHERE id = %d", $q2 ) ), 'report-email marks failed with the error' ); // phpcs:ignore
$log = file_get_contents( $today_file );
$ok( false !== strpos( $log, '"sent"' ) && false !== strpos( $log, '"retry"' ) && false !== strpos( $log, 'easy-Speak said no' ), 'sent, retry and failed written to the log' );
$ok( 0 === strpos( $log, '<?php exit; ?>' ), 'log file starts with an exit guard' );
$entries = TMMT_Email_Log::read( current_time( 'Y-m-d' ) );
$ok( $entries && 'failed' === $entries[0]['event'], 'admin log reader shows the newest entry first' );
// Whether the folder is reachable over HTTP is checked from outside (curl, see README): the CLI container can't reach the site's URL.
$ok( is_wp_error( $run( 'report-email', array( 'id' => 99999999, 'status' => 'sent' ) ) ), 'report-email for an unknown id fails' );

// Requests (forgot-link, take-role).
$take = array( 'es_meeting_id' => 'smoke-1', 'es_role_item_id' => '42', 'slot' => 1 );
$ok( is_wp_error( TMMT_Requests::create( 'take_role', 'ms-c', $take ) ), 'take_role request refused without the take_role flag' );
$flags_before = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'test-155341' ) );
$flags_before = reset( $flags_before )['feature_flags'];
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'feature_flags' => array_merge( $flags_before, array( 'take_role' ) ) ) );
$req = TMMT_Requests::create( 'take_role', 'test-155341', $take );
TMMT_Members::update( $uid, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'test-155341', 'feature_flags' => $flags_before ) );
$tick = $run( 'tick', array() );
$got  = wp_list_filter( $tick['requests'], array( 'id' => $req['id'] ) );
$got  = reset( $got );
$ok( $got && '42' === $got['payload']['es_role_item_id'] && ! isset( $got['code'] ), 'tick returns open requests (without their code)' );
$done = $run( 'report-request', array( 'id' => $req['id'], 'status' => 'done', 'result' => array( 'status' => 'assigned' ) ) );
$ok( ! is_wp_error( $done ) && 'done' === $done['status'] && 'assigned' === TMMT_Requests::get( 'code', $req['code'] )['result']['status'], 'report-request stores the result ' . $err( $done ) );
$tick = $run( 'tick', array() );
$ok( ! wp_list_filter( $tick['requests'], array( 'id' => $req['id'] ) ), 'done request no longer handed out' );
$wpdb->delete( $rt, array( 'id' => $req['id'] ) );
$wpdb->query( "DELETE FROM $qt WHERE subject LIKE '[Test] Mentor smoke%'" ); // phpcs:ignore

// tmmt_tick hook: later steps queue due work there.
add_action( 'tmmt_tick', static function () { TMMT_Email_Queue::enqueue( 'test-155341', 'personal_link', '[Test] Mentor smoke from hook', 'x' ); } );
$tick = $run( 'tick', array() );
$ok( in_array( '[Test] Mentor smoke from hook', wp_list_pluck( $tick['emails'], 'subject' ), true ), 'e-mails queued in the tmmt_tick hook come out of the same tick' );
remove_all_actions( 'tmmt_tick' );
$wpdb->query( "DELETE FROM $qt WHERE subject LIKE '[Test] Mentor smoke%'" ); // phpcs:ignore

// ---- 5. sync-meetings and sync-members ---------------------------------------------------------------
$sync_members = $run( 'sync-members', array( 'members' => array( array( 'tm_id' => 'test-155341', 'name' => 'Mentor smoke Unique', 'es_username' => 'smokeuser', 'joined_on' => '2025-03-01' ) ) ) );
$m_now        = wp_list_filter( $sync_members['members'], array( 'tm_id' => 'test-155341' ) );
$m_now        = reset( $m_now );
$ok( 'smokeuser' === $m_now['es_username'] && '2025-03-01' === $m_now['joined_on'] && in_array( 'email_recap', $m_now['feature_flags'], true ), 'sync-members stores username and joined date, list shows flags ' . $err( $sync_members ) );
$run( 'sync-members', array( 'members' => array( array( 'tm_id' => 'test-155341', 'name' => 'Mentor smoke Unique' ) ) ) );
$m_now = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'test-155341' ) );
$ok( 'smokeuser' === reset( $m_now )['es_username'], 'a sync without username keeps it' );

$es_date = gmdate( 'Y-m-d', strtotime( '+20 days' ) );
$push    = array(
	'es_meeting_id' => 'smoke-es-1',
	'date'          => $es_date,
	'time'          => '17:45',
	'theme'         => 'Mentor smoke sync',
	'hash'          => 'h1',
	'items'         => array(
		array( 'role' => 'Toastmaster', 'es_role_item_id' => '900', 'slot' => 1, 'tm_id' => 'test-155341', 'person_name' => 'Mentor smoke Unique' ),
		array( 'role' => 'Speaker', 'es_role_item_id' => '901', 'slot' => 1, 'tm_id' => 'test-155341', 'person_name' => 'Mentor smoke Unique', 'speech_title' => 'Dots', 'path_name' => 'Presentation Mastery', 'level' => 2, 'project' => 'Active Listening' ),
		array( 'role' => 'Speaker', 'es_role_item_id' => '901', 'slot' => 2 ),
		array( 'role' => 'Speaker', 'es_role_item_id' => '901', 'slot' => 5 ),
		array( 'role' => 'No such role' ),
	),
	'attendance'    => array( array( 'tm_id' => 'test-155341', 'answer' => 'yes' ), array( 'tm_id' => 'ms-c', 'answer' => 'no' ) ),
);
$r1 = $run( 'sync-meetings', array( 'meetings' => array( $push ) ) );
$s1 = is_wp_error( $r1 ) ? array() : $r1['meetings'][0];
$ok( $s1 && 'created' === $s1['status'] && 1 === count( $s1['warnings'] ), 'sync-meetings creates the meeting, warns about the unknown role ' . $err( $r1 ) );
$sm = TMMT_Meetings::get( $s1['meeting_id'] );
$speakers = array_values( wp_list_filter( $sm['agenda'], array( 'category' => 'speech' ) ) );
$ok( 'smoke-es-1' === $sm['es_meeting_id'] && 'live' === $sm['source'] && '17:45' === $sm['time'] && count( $sm['agenda'] ) === 19, 'live meeting from the standard agenda; the 3 easy-Speak speaker slots fill its 4 speaker lines (' . count( $sm['agenda'] ) . ' items)' );
$ok( 'test-155341' === $speakers[0]['tm_id'] && '901' === $speakers[0]['es_role_item_id'] && 2 === $speakers[0]['level'] && 'Active Listening' === $speakers[0]['project'] && 'Dots' === $speakers[0]['speech_title'], 'speaker slot holds tm_id, role item, path, level, project' );
$ok( '' === $speakers[1]['person_name'] && 2 === $speakers[1]['slot'] && 5 === $speakers[2]['slot'] && '' === $speakers[3]['es_role_item_id'], 'open slots are kept as empty agenda items' );
$ok( 2 === count( TMMT_Sync::get_attendance( $s1['meeting_id'] ) ), 'attendance stored' );

$r2 = $run( 'sync-meetings', array( 'meetings' => array( $push ) ) );
$ok( 'unchanged' === $r2['meetings'][0]['status'] && $r2['meetings'][0]['meeting_id'] === $s1['meeting_id'], 'same hash: unchanged, nothing written' );
$wpdb->update( tmmt_table( 'agenda_items' ), array( 'speech_title' => 'Officer title' ), array( 'id' => $speakers[0]['id'] ) );
$push['hash']                       = 'h2';
$push['items'][2]['tm_id']          = 'ms-c';
$push['items'][2]['person_name']    = 'Mentor smoke Consent';
$push['attendance'][1]['attended'] = true;
$r3 = $run( 'sync-meetings', array( 'meetings' => array( $push ) ) );
$sm = TMMT_Meetings::get( $s1['meeting_id'] );
$speakers = array_values( wp_list_filter( $sm['agenda'], array( 'category' => 'speech' ) ) );
$ok( 'updated' === $r3['meetings'][0]['status'] && count( $sm['agenda'] ) === 19, 'new hash: updated without adding items again' );
$ok( 'Mentor smoke Consent' === $speakers[1]['person_name'] && 'Officer title' === $speakers[0]['speech_title'], 'slot filled by its role item; an officer\'s speech title is kept' );
$att = wp_list_filter( TMMT_Sync::get_attendance( $s1['meeting_id'] ), array( 'tm_id' => 'ms-c' ) );
$ok( true === reset( $att )['attended'], 'attendance replaced' );

$imp = $run(
	'sync-meetings',
	array(
		'meetings' => array(
			array(
				'es_meeting_id' => 'smoke-speech-77',
				'date'          => '2022-05-02',
				'source'        => 'imported',
				'items'         => array( array( 'role' => 'Speaker', 'tm_id' => 'test-155341', 'person_name' => 'Mentor smoke Unique', 'speech_title' => 'Ice Breaker', 'path_name' => 'Presentation Mastery', 'level' => 1, 'project' => 'Ice Breaker' ) ),
			),
		),
	)
);
$im = TMMT_Meetings::get( $imp['meetings'][0]['meeting_id'] );
$ok( 'imported' === $im['source'] && 'completed' === $im['status'] && 1 === count( $im['agenda'] ) && 'Ice Breaker' === $im['agenda'][0]['project'], 'imported old speech: a completed meeting with only the speech' );
TMMT_Meetings::delete( $im['id'] );
TMMT_Meetings::delete( $s1['meeting_id'] );
$ok( ! TMMT_Sync::get_attendance( $s1['meeting_id'] ), 'deleting a meeting deletes its attendance' );

wp_set_current_user( 0 );
foreach ( array( 'tick' => array(), 'sync-meetings' => array( 'meetings' => array() ), 'report-email' => array( 'id' => 1, 'status' => 'sent' ), 'report-request' => array( 'id' => 1, 'status' => 'done' ) ) as $name => $in ) {
	$ok( is_wp_error( $run( $name, $in ) ), "visitor cannot run $name" );
}
wp_set_current_user( 1 );

// MENTOR_SMOKE_MORE

TMMT_Meetings::delete( $ev_meeting['id'] );
$wpdb->query( "DELETE FROM $mt WHERE name LIKE 'Mentor smoke%'" ); // phpcs:ignore
if ( null !== $prefix_before ) {
	update_option( 'tmmt_email_subject_prefix', $prefix_before, false );
}
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
