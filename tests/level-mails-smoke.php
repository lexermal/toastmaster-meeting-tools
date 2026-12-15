<?php
/**
 * Smoke test for the "level finished" reminder. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/level-mails-smoke.php
 * Uses only made-up members (tm_id "lv-...") and writes their path summaries directly; all deleted at the
 * end with their queued e-mails.
 */

global $wpdb;
$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};
$keep    = get_option( 'tmmt_email_toggles', null );
$cleanup = function () use ( $wpdb ) {
	foreach ( array( 'members', 'email_queue', 'member_summary' ) as $t ) {
		// phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query( 'DELETE FROM ' . tmmt_table( $t ) . " WHERE tm_id LIKE 'lv-%'" );
	}
};
$cleanup();
delete_option( 'tmmt_email_toggles' );

foreach ( array( 'lv-member', 'lv-vpe' ) as $id ) {
	TMMT_Members::create( array( 'name' => ucfirst( substr( $id, 3 ) ) . ' T.', 'tm_id' => $id, 'membership' => 'active', 'feature_flags' => array( 'email_level_complete' ) ) );
}
$wpdb->update( tmmt_table( 'members' ), array( 'club_roles' => '["VPE"]' ), array( 'tm_id' => 'lv-vpe' ) );
$level = static fn( $date ) => array( 'complete' => (bool) $date, 'completed_on' => $date, 'slots' => array() );
$put   = static function ( $levels ) use ( $wpdb ) {
	$wpdb->replace(
		tmmt_table( 'member_summary' ),
		array( 'tm_id' => 'lv-member', 'path_name' => 'presentation-mastery', 'data' => wp_json_encode( array( 'progress' => array( 'name' => 'Presentation Mastery', 'levels' => $levels ) ) ), 'updated_at' => current_time( 'mysql' ) )
	);
};
$mine = static fn( $out ) => array_filter( $out, static fn( $k ) => 0 === strpos( $k, 'level_complete:lv-' ), ARRAY_FILTER_USE_KEY );
$day  = static fn( $ago ) => wp_date( 'Y-m-d', time() - $ago * DAY_IN_SECONDS );

$put( array( 1 => $level( $day( 200 ) ), 2 => $level( null ) ) );
$ok( array() === $mine( TMMT_Level_Mails::run() ), 'level finished long ago or unfinished → nothing' );

$put( array( 1 => $level( $day( 200 ) ), 2 => $level( $day( 1 ) ) ) );
update_option( 'tmmt_email_toggles', array( 'level_complete' => false ) );
$ok( array() === $mine( TMMT_Level_Mails::run() ), 'switched off in Settings → nothing' );

delete_option( 'tmmt_email_toggles' );
$out = $mine( TMMT_Level_Mails::run() );
$ok( 2 === count( $out ) && 2 === count( array_filter( $out, 'is_int' ) ), 'level 2 just finished → member and VPE' );
$ok( array() === $mine( TMMT_Level_Mails::run() ), 'only once' );

$cleanup();
null === $keep ? delete_option( 'tmmt_email_toggles' ) : update_option( 'tmmt_email_toggles', $keep );
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
