<?php
/**
 * Smoke test for the member progress data layer (DB version 10): the upgrade, speech evaluation and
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
$wpdb->query( "DELETE FROM $mt WHERE name LIKE 'Mentor smoke%'" ); // phpcs:ignore

// ---- 1. Upgrade ------------------------------------------------------------------------------
$ok( '10' === get_option( 'tmmt_db_version' ), 'DB version is 10' );
foreach ( array( 'meeting_attendance', 'goals', 'survey_answers', 'busy_periods', 'resources', 'email_queue', 'requests', 'member_summary' ) as $t ) {
	$ok( (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', tmmt_table( $t ) ) ), "table $t exists" );
}
$ok( ! array_diff( array( 'es_username', 'joined_on', 'link_code', 'link_sent_at', 'recaps_on', 'mentor_mails_on', 'consent_feedback', 'feature_flags' ), $cols( 'members' ) ), 'members has the new columns' );
$ok( ! array_diff( array( 'es_meeting_id', 'synced_at', 'source' ), $cols( 'meetings' ) ), 'meetings has the new columns' );
$ok( ! array_diff( array( 'tm_id', 'es_role_item_id', 'slot', 'path_name', 'level', 'project' ), $cols( 'agenda_items' ) ), 'agenda_items has the new columns' );
foreach ( array( 'timings', 'filler_counts', 'feedback' ) as $t ) {
	$ok( in_array( 'tm_id', $cols( $t ), true ), "$t has tm_id" );
}
$ok( in_array( 'ratings', $cols( 'feedback' ), true ), 'feedback has ratings' );

// Backfill: a name that matches exactly one member gets linked, a name shared by two stays unlinked.
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Unique', 'tm_id' => 'ms-u' ) );
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Twin', 'tm_id' => 'ms-t1' ) );
$wpdb->insert( $mt, array( 'name' => 'Mentor smoke Twin', 'tm_id' => 'ms-t2' ) );
$up_meeting = TMMT_Meetings::create( array( 'date' => '2026-01-05' ) );
$fb         = tmmt_table( 'feedback' );
foreach ( array( 'Mentor smoke Unique', 'Mentor smoke Twin' ) as $who ) {
	$wpdb->insert( $fb, array( 'meeting_id' => $up_meeting['id'], 'person_name' => $who, 'kind' => 'general', 'went_well' => '', 'potential' => '', 'body' => 'x', 'created_at' => current_time( 'mysql' ) ) );
}
update_option( 'tmmt_db_version', '9' );
TMMT_Install::maybe_upgrade();
$ok( '10' === get_option( 'tmmt_db_version' ), 'upgrade from 9 sets version 10' );
$linked = $wpdb->get_results( $wpdb->prepare( "SELECT person_name, tm_id FROM $fb WHERE meeting_id = %d", $up_meeting['id'] ), OBJECT_K ); // phpcs:ignore
$ok( 'ms-u' === $linked['Mentor smoke Unique']->tm_id, 'backfill links a unique name' );
$ok( '' === $linked['Mentor smoke Twin']->tm_id, 'backfill leaves an ambiguous name unlinked' );
TMMT_Meetings::delete( $up_meeting['id'] );

$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => 'ms-u' ) );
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
$ok( ! is_wp_error( $saved ) && 'ms-u' === $saved['feedback']['tm_id'], 'evaluation linked to the member by name' );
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

// MENTOR_SMOKE_MORE

TMMT_Meetings::delete( $ev_meeting['id'] );
$wpdb->query( "DELETE FROM $mt WHERE name LIKE 'Mentor smoke%'" ); // phpcs:ignore
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
