<?php
/**
 * Smoke test for the General Evaluator's stars: stored next to the notes, a field left out is kept,
 * shown in the recap e-mail of the role holder only, median per role (lower middle value, from one rating).
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/ge-stars-smoke.php
 * Creates two meetings and a member "gs-role" and deletes them again.
 */
wp_set_current_user( 1 );
global $wpdb;
$fails = 0;
$ok    = static function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	$fails += $cond ? 0 : 1;
};
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'GS Role', 'tm_id' => 'gs-role' ) );
$member = (int) $wpdb->insert_id;
$ids    = array();
foreach ( array( 4, 2 ) as $stars ) {
	$m     = TMMT_Meetings::create( array( 'date' => wp_date( 'Y-m-d', time() - ( 3 + count( $ids ) ) * DAY_IN_SECONDS ), 'template' => 'standard' ) );
	$ids[] = $m['id'];
	TMMT_Results::save_ge_notes( array( 'meeting_id' => $m['id'], 'topic' => 'timer', 'person_name' => 'GS Role', 'stars' => $stars ) );
}
$row = static fn() => TMMT_Results::list_feedback( array( 'meeting_id' => $ids[0], 'kind' => 'general' ) );
$ok( 4 === TMMT_Ratings::ge_stars( $row()[0] ) && '' === $row()[0]['body'], 'stars without notes are saved' );
TMMT_Results::save_ge_notes( array( 'meeting_id' => $ids[0], 'topic' => 'timer', 'person_name' => 'GS Role', 'body' => 'Clear signals' ) );
$ok( 4 === TMMT_Ratings::ge_stars( $row()[0] ) && 'Clear signals' === $row()[0]['body'], 'saving notes keeps the stars' );
TMMT_Results::save_ge_notes( array( 'meeting_id' => $ids[0], 'topic' => 'timer', 'person_name' => 'GS Role', 'stars' => 5 ) );
$ok( 5 === TMMT_Ratings::ge_stars( $row()[0] ) && 'Clear signals' === $row()[0]['body'], 'saving stars keeps the notes' );
$ok( "★★★★★\nClear signals" === TMMT_Ratings::ge_text( $row()[0] ), 'text form: stars, then notes' );
$ok( array( 'timekeeper' => 2 ) === TMMT_Ratings::ge_role_medians( 'gs-role', array( 'timekeeper' ) ), 'median of 5 and 2 is the lower value, under Timekeeper' );
TMMT_Results::save_ge_notes( array( 'meeting_id' => $ids[0], 'topic' => 'ah_counter', 'person_name' => 'GS Role', 'stars' => 3 ) );
$ok( 3 === TMMT_Ratings::ge_role_medians( 'gs-role', array( 'grammarian' ) )['grammarian'], 'Ah-Counter stars count as Grammarian when only that role is listed' );
$mine = array_values( wp_list_filter( $row(), array( 'tm_id' => 'gs-role' ) ) );
$m    = new ReflectionMethod( 'TMMT_Recap_Builder', 'ge_notes' );
$m->setAccessible( true );
$html = $m->invoke( null, $mine );
$ok( false !== strpos( $html, '★★★★★' ) && false !== strpos( $html, '★★★☆☆' ), 'recap e-mail section has the stars' );
ob_start();
TMMT_Meeting_Report::render( TMMT_Meetings::get( $ids[0] ), TMMT_Results::full_report( array( 'meeting_id' => $ids[0] ) ), 'widefat' );
$ok( false !== strpos( ob_get_clean(), '★★★★★' ), 'meeting results show the stars' );
foreach ( $ids as $id ) {
	TMMT_Meetings::delete( $id );
}
$wpdb->delete( tmmt_table( 'members' ), array( 'id' => $member ) );
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
