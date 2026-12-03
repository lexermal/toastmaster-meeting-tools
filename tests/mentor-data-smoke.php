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

// MENTOR_SMOKE_MORE

$wpdb->query( "DELETE FROM $mt WHERE name LIKE 'Mentor smoke%'" ); // phpcs:ignore
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
