<?php
/**
 * Smoke test for the meeting recap e-mail and the "Yes, take this role" codes (step 5). Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/recap-smoke.php
 * Uses only made-up members (tm_id "rc-...", never a real easy-Speak user) and meetings (es_meeting_id
 * "rc-..."), all deleted at the end. Queued e-mails are deleted too; subjects start with "[Test]".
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
$q        = tmmt_table( 'email_queue' );
$keep     = array();
foreach ( array( 'tmmt_email_toggles', 'tmmt_email_subject_prefix', 'tmmt_recaps_since', 'tmmt_recap_meetings_done' ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
$cleanup = function () use ( $wpdb ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'rc-%'" ) as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	foreach ( array( 'members', 'goals', 'survey_answers', 'member_summary', 'requests', 'email_queue', 'meeting_attendance' ) as $t ) {
		$wpdb->query( 'DELETE FROM ' . tmmt_table( $t ) . " WHERE tm_id LIKE 'rc-%'" );
	}
	$wpdb->query( 'DELETE FROM ' . tmmt_table( 'resources' ) . " WHERE title LIKE 'RC %'" );
	// phpcs:enable
	update_option( 'tmmt_take_codes', array_filter( (array) get_option( 'tmmt_take_codes', array() ), static fn( $c ) => 0 !== strpos( $c['tm_id'], 'rc-' ) ), false );
};
$cleanup();
update_option( 'tmmt_email_subject_prefix', '[Test] ' );
delete_option( 'tmmt_email_toggles' );

// ---- Setup: members, a meeting today with results, an upcoming meeting with open slots ------------------
$mt = tmmt_table( 'members' );
$wpdb->insert( $mt, array( 'name' => 'RC Speaker', 'tm_id' => 'rc-sp', 'feature_flags' => wp_json_encode( array( 'email_recap', 'take_role' ) ), 'link_code' => 'RCspeakerCode1' ) );
$wpdb->insert( $mt, array( 'name' => 'RC Role', 'tm_id' => 'rc-ro', 'feature_flags' => wp_json_encode( array( 'email_recap' ) ) ) );
$wpdb->insert( $mt, array( 'name' => 'RC Noflag', 'tm_id' => 'rc-nf' ) );
$wpdb->insert( $mt, array( 'name' => 'RC Other', 'tm_id' => 'rc-ot', 'feature_flags' => wp_json_encode( array( 'email_recap' ) ) ) );
$res = array();
foreach ( array( 'vocal_variety', 'eye_contact', 'clarity', 'gestures', 'audience_awareness', 'confidence', 'interest', 'well_supported', 'role_timekeeper', 'role_toastmaster', 'level_2', 'level_3' ) as $topic ) {
	$res[ $topic ] = TMMT_Resources::save( array( 'topic' => $topic, 'title' => "RC $topic", 'link' => "https://example.org/$topic", 'note' => '3 min' ) );
}
// A new synced meeting adopts a hand-made meeting (no easy-Speak ID) on the same day, and the cleanup would
// then delete it: only use days without any meeting. The recap needs a day of the last 3, the slots a future one.
$free  = function ( $days, $step ) use ( $wpdb ) {
	do {
		$d     = wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
		$days += $step;
	} while ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . ' WHERE meeting_date = %s', $d ) ) ); // phpcs:ignore
	return $d;
};
$today = $free( 0, -1 );
$later = $free( 1, 1 );
$sync  = function ( $es, $date, $items ) use ( $run ) {
	// As the club manager does: WordPress drops unused speaker lines, so free speech slots are counted there.
	$open = count( array_filter( $items, static fn( $i ) => 'Speaker' === $i['role'] && empty( $i['tm_id'] ) ) );
	$r    = $run( 'sync-meetings', array( 'meetings' => array( array( 'es_meeting_id' => $es, 'date' => $date, 'time' => '17:45', 'open_speech_slots' => $open, 'hash' => md5( wp_json_encode( $items ) ), 'items' => $items ) ) ) );
	return $r['meetings'][0]['meeting_id'];
};
$m1 = $sync(
	'rc-1',
	$today,
	array(
		array( 'role' => 'Toastmaster', 'es_role_item_id' => 'rc100', 'slot' => 1, 'tm_id' => 'rc-ro', 'person_name' => 'RC Role' ),
		array( 'role' => 'Speaker', 'es_role_item_id' => 'rc101', 'slot' => 1, 'tm_id' => 'rc-sp', 'person_name' => 'RC Speaker', 'speech_title' => 'Connecting the dots', 'path_name' => 'Presentation Mastery', 'level' => 1, 'project' => 'Ice Breaker' ),
		array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'rc102', 'slot' => 1, 'tm_id' => 'rc-nf', 'person_name' => 'RC Noflag' ),
	)
);
$m2 = $sync(
	'rc-2',
	$later,
	array(
		array( 'role' => 'Speaker', 'es_role_item_id' => 'rc201', 'slot' => 1 ),
		array( 'role' => 'Speaker', 'es_role_item_id' => 'rc201', 'slot' => 2 ),
		array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'rc202', 'slot' => 1 ),
		array( 'role' => 'Toastmaster', 'es_role_item_id' => 'rc203', 'slot' => 1 ),
	)
);
$items  = TMMT_Meetings::items( $m1 );
$speech = current( wp_list_filter( $items, array( 'tm_id' => 'rc-sp' ) ) );
$tmr    = current( wp_list_filter( $items, array( 'tm_id' => 'rc-ro' ) ) );
TMMT_Results::record_timing( $speech['id'], 408 );
$fb = tmmt_table( 'feedback' );
$wpdb->insert(
	$fb,
	array(
		'meeting_id'     => $m1,
		'agenda_item_id' => $speech['id'],
		'person_name'    => 'RC Speaker',
		'tm_id'          => 'rc-sp',
		'kind'           => 'evaluation',
		'giver_name'     => 'Hans E.',
		'about'          => 'Speech evaluation',
		'went_well'      => 'A strong opening story.',
		'potential'      => '',
		'body'           => 'text copy',
		'ratings'        => wp_json_encode( array( 'criteria' => array( 'clarity' => 4, 'vocal_variety' => 2, 'eye_contact' => 3 ), 'comments' => array( 'vocal_variety' => 'Quite flat in the middle.' ), 'tip' => 'Pause after your key sentence.' ) ),
		'created_at'     => current_time( 'mysql' ),
	)
);
foreach ( array( array( 4, 2, 'Calm voice' ), array( 5, 3, 'Great story' ), array( 3, 2, '' ) ) as list( $c, $v, $w ) ) {
	TMMT_Results::submit_feedback( array( 'meeting_id' => $m1, 'kind' => 'audience', 'agenda_item_id' => $speech['id'], 'went_well' => $w, 'potential' => 'Look up from the notes', 'ratings' => array( 'criteria' => array( 'clarity' => $c, 'vocal_variety' => $v ) ) ) );
}
TMMT_Results::save_ge_notes( array( 'meeting_id' => $m1, 'topic' => 'toastmaster', 'person_name' => 'RC Role', 'body' => 'Smooth hand-overs between speakers.' ) );
$wpdb->update( tmmt_table( 'meetings' ), array( 'word_of_day' => 'momentum' ), array( 'id' => $m1 ) );
TMMT_Results::save_filler_counts( array( 'meeting_id' => $m1, 'agenda_item_id' => $speech['id'], 'person_name' => 'RC Speaker', 'counts' => array( 'so' => 3, 'um' => 1, 'momentum' => 2 ), 'expressions' => 'Like a river at night', 'to_improve' => 'Me and him went' ) );
// A goal far away: green, so the next step starts with "on track".
$wpdb->insert( tmmt_table( 'goals' ), array( 'tm_id' => 'rc-sp', 'path_name' => 'presentation-mastery', 'goal_type' => 'complete_level', 'target' => '1', 'deadline' => wp_date( 'Y-m-d', time() + 300 * DAY_IN_SECONDS ), 'notes' => '', 'set_by' => 'member', 'status' => '', 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
// Completed 20 minutes ago (the grace period is 15).
$wpdb->update( tmmt_table( 'meetings' ), array( 'status' => 'completed', 'completed_at' => wp_date( 'Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS ) ), array( 'id' => $m1 ) );
update_option( 'tmmt_recaps_since', $today, false );
update_option( 'tmmt_recap_meetings_done', array_values( array_diff( (array) get_option( 'tmmt_recap_meetings_done', array() ), array( $m1 ) ) ), false );

// ---- 1. Recaps queued by the tick --------------------------------------------------------------------
$handled = TMMT_Recap::tick();
$ok( in_array( $m1, $handled, true ), 'tick handles the meeting completed 20 min ago' );
$rows  = $wpdb->get_results( "SELECT * FROM $q WHERE tm_id LIKE 'rc-%' AND type = 'recap'", OBJECT_K ); // phpcs:ignore
$by    = array();
foreach ( $rows as $r ) {
	$by[ $r->tm_id ] = $r;
}
$ok( isset( $by['rc-sp'], $by['rc-ro'] ) && ! isset( $by['rc-nf'] ) && ! isset( $by['rc-ot'] ), 'recaps for the speaker and the role holder; none without flag, none for a member not at the meeting' );
$sp = isset( $by['rc-sp'] ) ? $by['rc-sp'] : (object) array( 'subject' => '', 'body' => '' );
$ok( 0 === strpos( $sp->subject, '[Test] Your speech on ' ), 'subject prefix and speech subject: ' . $sp->subject );
$ok( false !== strpos( $sp->body, 'on time, 6:48 (green 5:00, red 7:00)' ), 'timing: verdict, time, green and red' );
$ok( false !== strpos( $sp->body, 'Thank you for your speech &quot;Connecting the dots&quot; at the meeting on' ), 'intro without the project in brackets' );
$ok( false !== strpos( $sp->body, 'Evaluator (Hans E.)' ) && false !== strpos( $sp->body, '>Audience<' ) && false !== strpos( $sp->body, '&#9733;' ), 'evaluator and audience stars side by side' );
$ok( 0 === preg_match( '/\d+ (anonymous|ratings)/', $sp->body ), 'no rating counts shown' );
$ok( false !== strpos( $sp->body, 'Pause after your key sentence.' ) && false !== strpos( $sp->body, 'Quite flat in the middle.' ), 'evaluator tip and notes' );
$ok( false !== strpos( $sp->body, 'Great story' ) && false !== strpos( $sp->body, 'Look up from the notes' ), 'audience notes' );
$ok( false !== strpos( $sp->body, 'so ×3' ) && false !== strpos( $sp->body, 'Outstanding expressions:</strong> Like a river at night' ) && false !== strpos( $sp->body, 'Things to improve:</strong> Me and him went' ) && false === strpos( $sp->body, 'Grammarian:' ), 'filler words and Grammarian notes, labelled inline' );
$ok( 1 === substr_count( strtolower( wp_strip_all_tags( $sp->body ) ), 'filler word' ), 'the words "filler words" appear once' );
$tip = array( 'reason' => 'lowest_rating', 'criterion' => 'eye_contact', 'topic' => 'eye_contact', 'detail' => array() );
$ok( 'Your evaluator recommends practicing eye contact:' === TMMT_Recap_Next::tip_text( array( 'source' => 'evaluator' ) + $tip ) && 'The audience recommends practicing eye contact:' === TMMT_Recap_Next::tip_text( array( 'source' => 'audience' ) + $tip ), 'evaluator and audience tips each say who recommends what' );
$fill = TMMT_Recap_Next::tip_text( array( 'source' => '', 'reason' => 'fillers_high', 'criterion' => null, 'topic' => 'pausing', 'detail' => array( 'rate' => 3.1, 'median' => 1.8, 'top_word' => 'so' ) ) );
$ok( false === stripos( $fill, 'filler' ) && false !== strpos( $fill, '"so"' ) && false !== strpos( $fill, '1.8' ), 'filler tip without repeating "filler words": ' . $fill );
$ok( false !== strpos( $sp->body, 'Word of the Day (&quot;momentum&quot;):</strong> used 2 times' ) && 1 === substr_count( $sp->body, 'Word of the Day' ), 'how often the Word of the Day was used, once' );
$ok( 1 === preg_match( '/Your evaluator (and the audience recommend|recommends) practicing vocal variety:/', $sp->body ) && false !== strpos( $sp->body, 'https://example.org/vocal_variety' ), 'rating tip: "recommends practicing" + resource' );
$ok( false !== strpos( $sp->body, 'Your next step' ) && false !== strpos( $sp->body, 'Mark Level 1: Ice Breaker complete in <a href="https://basecamp.toastmasters.org/"' ), 'next step and Base Camp line with the project and link' );
$ok( false !== strpos( $sp->body, 'on track with your goal. Based on it, we recommend:' ) && false === strpos( $sp->body, 'Your goal<' ), 'goal lead-in, no separate goal section' );
$ok( 1 === preg_match( '#How about (being|giving)#', $sp->body ) && false !== strpos( $sp->body, 'tmmt_take=' ) && false !== strpos( $sp->body, 'Yes, I&#039;ll take it' ), 'one recommended action with the "Yes, I\'ll take it" link (flag take_role)' );
$ok( false !== strpos( $sp->body, 'RCspeakerCode1' ), 'link to the personal progress page' );
$ok( false === strpos( $sp->body, '<style' ) && false === strpos( $sp->body, '<script' ) && false !== strpos( $sp->body, 'style="' ), 'inline styles only, no style or script blocks' );
$ro = isset( $by['rc-ro'] ) ? $by['rc-ro'] : (object) array( 'subject' => '', 'body' => '' );
$ok( false !== strpos( $ro->body, 'Smooth hand-overs between speakers.' ) && false !== strpos( $ro->subject, 'Your meeting on' ) && false !== strpos( $ro->body, 'being Toastmaster' ), 'role holder: General Evaluator\'s notes on the role' );
$ok( false !== strpos( $ro->body, 'We recommend:' ) && false === strpos( $ro->body, 'Base Camp' ) && false === strpos( $ro->body, 'Tips for next time' ), 'role only: no goal lead-in without a goal, no Base Camp, no tips' );
$ok( false === strpos( $ro->body, 'tmmt_take=' ), 'no take-role button without the flag' );
$sum = TMMT_Summary::get( 'rc-sp' );
$ok( $sum && in_array( 'vocal_variety', (array) end( $sum['sent']['topics'] ), true ) && in_array( (int) $res['vocal_variety'], $sum['sent']['resources'], true ), 'record_sent stores the topics and resources of the recap' );

// Never twice.
$again = TMMT_Recap::queue_meeting( $m1 );
$ok( 'already' === $again['rc-sp'] && 'already' === $again['rc-ro'] && 'not allowed' === $again['rc-nf'], 'queueing again: already queued (dedupe), no flag: not allowed' );
$ok( array() === TMMT_Recap::tick(), 'next tick: meeting already handled' );
$ok( 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q WHERE tm_id LIKE 'rc-%' AND type = 'recap'" ), 'still exactly two recaps' ); // phpcs:ignore

// Old meetings and meetings before the feature started send nothing.
$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => wp_date( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ) ), array( 'id' => $m1 ) );
update_option( 'tmmt_recap_meetings_done', array(), false );
$ok( array() === TMMT_Recap::tick(), 'a meeting 10 days old gets no recaps' );
$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => $today ), array( 'id' => $m1 ) );
update_option( 'tmmt_recaps_since', wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ), false );
$ok( array() === TMMT_Recap::tick(), 'meetings before tmmt_recaps_since get no recaps' );
update_option( 'tmmt_recap_meetings_done', array( $m1 ), false );

// ---- 2. Section switches ------------------------------------------------------------------------------
$meeting = TMMT_Meetings::get( $m1, false );
$member  = current( wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'rc-sp' ) ) );
$role_m  = current( wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'rc-ro' ) ) );
$only    = function ( $off ) {
	TMMT_Email_Settings::save_toggles( array_diff( array_keys( TMMT_Email_Settings::recap_sections() ), (array) $off ) );
};
$only( array( 'recap_eval_ratings' ) );
$b = TMMT_Recap_Builder::build( $meeting, $member );
$ok( false === strpos( $b['html'], 'Evaluator (' ) && false === strpos( $b['html'], 'Quite flat' ) && false !== strpos( $b['html'], '>Audience<' ), 'evaluator ratings off: evaluator column and notes gone, audience stays' );
$only( array( 'recap_timing', 'recap_eval_tip', 'recap_audience_notes', 'recap_fillers' ) );
$b = TMMT_Recap_Builder::build( $meeting, $member );
$ok( false === strpos( $b['html'], '6:48' ) && false === strpos( $b['html'], 'Pause after' ) && false === strpos( $b['html'], 'Great story' ) && false === strpos( $b['html'], 'so ×3' ), 'timing, tip, audience notes and fillers switched off: gone' );
$only( array( 'recap_take_role' ) );
$b = TMMT_Recap_Builder::build( $meeting, $member );
$ok( false === strpos( $b['html'], 'tmmt_take=' ) && false !== strpos( $b['html'], 'Your next step' ), 'take-role link off: no link, next step stays' );
$only( array( 'recap_goal_progress' ) );
$b = TMMT_Recap_Builder::build( $meeting, $member );
$ok( false === strpos( $b['html'], 'your goal' ) && false !== strpos( $b['html'], 'We recommend:' ), 'goal progress off: plain lead-in' );
$only( array( 'recap_ge_notes' ) );
$b = TMMT_Recap_Builder::build( $meeting, $role_m );
$ok( false === strpos( $b['html'], 'Smooth hand-overs' ), 'GE notes off: gone' );
TMMT_Email_Settings::save_toggles( array( 'recap_timing' ) );
$ok( null === TMMT_Recap_Builder::build( $meeting, $role_m ), 'only timing on and the role holder has no timing: no recap' );
$wpdb->query( "DELETE FROM $q WHERE tm_id = 'rc-ro'" ); // phpcs:ignore
$res2 = TMMT_Recap::queue_meeting( $m1 );
$ok( 'no content' === $res2['rc-ro'] && ! $wpdb->get_var( "SELECT id FROM $q WHERE tm_id = 'rc-ro'" ), 'recap skipped (not queued) without content in an enabled section' ); // phpcs:ignore
TMMT_Email_Settings::save_toggles( array() );
$ok( ! TMMT_Email_Settings::type_allowed( 'recap' ) && is_wp_error( TMMT_Email_Queue::enqueue( 'rc-sp', 'recap', 'x', 'x' ) ), 'all recap sections off: no recaps at all' );
delete_option( 'tmmt_email_toggles' );
$wpdb->update( $mt, array( 'recaps_on' => 0 ), array( 'tm_id' => 'rc-ro' ) );
$ok( 'not allowed' === TMMT_Recap::queue_meeting( $m1 )['rc-ro'], 'member switched recaps off: no recap' );

// ---- 3. Take-this-role codes -------------------------------------------------------------------------
preg_match( '/tmmt_take=([A-Za-z0-9]+)/', $sp->body, $mm );
$code = isset( $mm[1] ) ? $mm[1] : '';
$st   = TMMT_Take_Role::state( $code );
$want = TMMT_Summary::get( 'rc-sp' )['recommendation']['next']['slot'];
$ok( 'open' === $st['state'] && 'rc-sp' === $st['c']['tm_id'] && $want['es_meeting_id'] === $st['c']['es_meeting_id'] && $want['es_role_item_id'] === $st['c']['es_role_item_id'], 'code bound to member, meeting and slot of the next step; slot open' );
$ok( 'invalid' === TMMT_Take_Role::state( 'nonsense' )['state'], 'unknown code: invalid' );
$after = TMMT_Take_Role::confirm( $code );
$ok( 'pending' === $after['state'], 'confirm opens a request: pending' );
TMMT_Take_Role::confirm( $code );
$reqs = $wpdb->get_results( 'SELECT * FROM ' . tmmt_table( 'requests' ) . " WHERE tm_id = 'rc-sp'" ); // phpcs:ignore
$ok( 1 === count( $reqs ) && 'take_role' === $reqs[0]->type, 'single use: confirming twice opens one request' );
$payload = json_decode( $reqs[0]->payload, true );
$ok( $want['es_meeting_id'] === $payload['es_meeting_id'] && $want['es_role_item_id'] === $payload['es_role_item_id'] && (int) $want['slot'] === $payload['slot'], 'request payload: es_meeting_id, es_role_item_id, slot' );
TMMT_Requests::report( (int) $reqs[0]->id, 'done', array( 'status' => 'assigned' ) );
$ok( 'assigned' === TMMT_Take_Role::state( $code )['state'] && false !== strpos( TMMT_Take_Role_Page::card( TMMT_Take_Role::state( $code ) ), 'Done!' ), 'bridge says assigned: "Done!"' );

$slot = array( 'meeting_id' => $m2, 'es_meeting_id' => 'rc-2', 'date' => $later, 'role' => 'timekeeper', 'es_role_item_id' => 'rc202', 'slot' => 1 );
$c2   = TMMT_Take_Role::create( 'rc-sp', $slot );
TMMT_Take_Role::confirm( $c2 );
TMMT_Requests::report( TMMT_Requests::get( 'code', TMMT_Take_Role::get( $c2 )['request'] )['id'], 'done', array( 'status' => 'taken', 'holder' => 'Someone E.' ) );
$s2 = TMMT_Take_Role::state( $c2 );
$ok( 'taken' === $s2['state'] && false !== strpos( TMMT_Take_Role_Page::card( $s2 ), 'view_meeting.php?t=rc-2' ), 'bridge says taken: message + easy-Speak link' );
$c3 = TMMT_Take_Role::create( 'rc-sp', $slot );
TMMT_Take_Role::confirm( $c3 );
TMMT_Requests::report( TMMT_Requests::get( 'code', TMMT_Take_Role::get( $c3 )['request'] )['id'], 'failed', array( 'status' => 'failed', 'error' => 'x' ) );
$ok( 'failed' === TMMT_Take_Role::state( $c3 )['state'] && false !== strpos( TMMT_Take_Role_Page::card( TMMT_Take_Role::state( $c3 ) ), 'sign up on easy-Speak' ), 'bridge says failed: sign up on easy-Speak' );

$c4 = TMMT_Take_Role::create( 'rc-sp', $slot );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . tmmt_table( 'agenda_items' ) . " SET tm_id = 'rc-ot', person_name = 'RC Other' WHERE meeting_id = %d AND es_role_item_id = 'rc202'", $m2 ) ); // phpcs:ignore
$ok( 'taken' === TMMT_Take_Role::state( $c4 )['state'] && 'taken' === TMMT_Take_Role::confirm( $c4 )['state'], 'slot taken in the synced meeting: taken, no request' );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . tmmt_table( 'agenda_items' ) . " SET tm_id = 'rc-sp', person_name = 'RC Speaker' WHERE meeting_id = %d AND es_role_item_id = 'rc202'", $m2 ) ); // phpcs:ignore
$ok( 'mine' === TMMT_Take_Role::state( $c4 )['state'], 'member already holds the slot: done' );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . tmmt_table( 'agenda_items' ) . " SET tm_id = '', person_name = '' WHERE meeting_id = %d AND es_role_item_id = 'rc202'", $m2 ) ); // phpcs:ignore

$codes                   = get_option( 'tmmt_take_codes' );
$codes[ $c4 ]['expires'] = time() - 60;
update_option( 'tmmt_take_codes', $codes, false );
$ok( 'expired' === TMMT_Take_Role::state( $c4 )['state'] && 'expired' === TMMT_Take_Role::confirm( $c4 )['state'], 'code expired once the meeting started' );
$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ), array( 'id' => $m2 ) );
$ok( is_wp_error( TMMT_Take_Role::create( 'rc-sp', $slot ) ), 'no code for a meeting that has started' );
$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => $slot['date'] ), array( 'id' => $m2 ) );
$c5 = TMMT_Take_Role::create( 'rc-ro', $slot );
$ok( 'no_flag' === TMMT_Take_Role::state( $c5 )['state'] && 'no_flag' === TMMT_Take_Role::confirm( $c5 )['state'], 'member without take_role flag: no booking' );

// A speech slot books the Speaker line like a role; title and description come later in easy-Speak.
$speak = array( 'role' => 'speaker', 'es_role_item_id' => 'rc201', 'slot' => 2 ) + $slot;
$c6    = TMMT_Take_Role::create( 'rc-sp', $speak );
$card  = TMMT_Take_Role_Page::card( TMMT_Take_Role::state( $c6 ) );
$ok( false !== strpos( $card, 'Speaker on' ) && false !== strpos( $card, 'title and description later in easy-Speak' ), 'speech slot: confirm page says title and description come later' );
TMMT_Take_Role::confirm( $c6 );
$req6 = TMMT_Requests::get( 'code', TMMT_Take_Role::get( $c6 )['request'] );
$ok( 'take_role' === $req6['type'] && 'speaker' === $req6['payload']['any'] && 'rc-2' === $req6['payload']['es_meeting_id'] && empty( $req6['payload']['es_role_item_id'] ), 'speech slot: take_role for any free speaker slot of the meeting with room' );
TMMT_Requests::report( (int) $req6['id'], 'done', array( 'status' => 'assigned' ) );
$ok( false !== strpos( TMMT_Take_Role_Page::card( TMMT_Take_Role::state( $c6 ) ), 'speech title and description in easy-Speak' ), 'speech slot booked: reminder to fill in the details' );
$next  = array( 'type' => 'speech', 'reason' => 'speech_due', 'role' => 'speaker', 'project' => array( 'name' => 'Active Listening', 'kind' => 'speech', 'level' => 2, 'part' => null, 'options' => array() ), 'action' => 'speech_slot', 'slot' => $speak, 'resource' => array( 'id' => 1, 'title' => 'L2', 'link' => 'https://example.org/level_2', 'note' => '' ) );
$ok( false !== strpos( TMMT_Recap_Next::action_html( $next ), 'How about giving your next speech on' ) && false !== strpos( TMMT_Recap_Next::action_html( $next ), 'Level 2: Active Listening</a>' ), 'speech next step: one question, project linked to the level resource' );

// ---- Cleanup -----------------------------------------------------------------------------------------
$cleanup();
foreach ( $keep as $o => $v ) {
	null === $v ? delete_option( $o ) : update_option( $o, $v, false );
}
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
