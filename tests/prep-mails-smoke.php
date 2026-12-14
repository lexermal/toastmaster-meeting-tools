<?php
/**
 * Smoke test for the meeting preparation e-mails and their editable texts. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/prep-mails-smoke.php
 * Uses only made-up members (tm_id "pm-...") and a meeting "pm-1", all deleted at the end.
 */

global $wpdb;
wp_set_current_user( 1 );
$fails = 0;
$ok    = static function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	$fails += $cond ? 0 : 1;
};
$q       = tmmt_table( 'email_queue' );
$keep    = array();
foreach ( array( 'tmmt_email_toggles', 'tmmt_prep_templates' ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
	delete_option( $o );
}
$cleanup = static function () use ( $wpdb, $q ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . " WHERE es_meeting_id = 'pm-1'" ) as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	$wpdb->query( 'DELETE FROM ' . tmmt_table( 'members' ) . " WHERE tm_id LIKE 'pm-%'" );
	$wpdb->query( "DELETE FROM $q WHERE tm_id LIKE 'pm-%'" );
	// phpcs:enable
};
$cleanup();

$flags = wp_json_encode( array( 'email_tm_prep', 'email_speech_missing' ) );
foreach ( array( 'tm' => 'Tina Master', 's1' => 'Sam One', 's2' => 'Sue Two', 'ev' => 'Eve Val', 'id' => 'Aaron Idle' ) as $id => $name ) {
	$wpdb->insert( tmmt_table( 'members' ), array( 'name' => $name, 'tm_id' => "pm-$id", 'feature_flags' => $flags ) );
}

$item   = static fn( $role, $slot, $who, $more = array() ) => array(
	'role'            => $role,
	'slot'            => $slot,
	'es_role_item_id' => sanitize_title( $role ),
	'tm_id'           => $who ? "pm-$who" : '',
	'person_name'     => $who ? strtoupper( $who ) . ' Person' : '',
) + $more;
$push   = static function ( $items, $hash ) {
	return wp_get_ability( 'tm-meeting-tools/sync-meetings' )->execute(
		array(
			'meetings' => array(
				array(
					'es_meeting_id'     => 'pm-1',
					'date'              => wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ),
					'time'              => '18:00',
					'theme'             => 'Courage',
					'venue'             => 'Room Blue',
					'open_speech_slots' => 1,
					'hash'              => $hash,
					'items'             => $items,
				),
			),
		)
	);
};
$items = array(
	$item( 'Toastmaster', 0, 'tm' ),
	$item( 'Speaker', 1, 's1', array( 'speech_title' => 'Brave', 'speech_description' => 'A story.' ) ),
	$item( 'Speaker', 2, 's2' ),
	$item( 'Evaluator', 1, 'ev' ),
);
// Sets the start to this many seconds from now.
$move = static function ( $seconds ) use ( $wpdb ) {
	$at = time() + $seconds;
	$wpdb->update( tmmt_table( 'meetings' ), array( 'meeting_date' => wp_date( 'Y-m-d', $at ), 'start_time' => wp_date( 'H:i:s', $at ) ), array( 'es_meeting_id' => 'pm-1' ) );
};
$res = $push( $items, 'a' );
$ok( ! is_wp_error( $res ), 'sync accepts speech_description, venue and open_speech_slots' );

$body = static fn( $type, $tm ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT body FROM $q WHERE type = %s AND tm_id = %s", $type, "pm-$tm" ) ); // phpcs:ignore

$names     = wp_list_pluck( TMMT_Board_Roles::holders( 'President' ), 'name' );
$president = $names ? implode( ', ', $names ) : 'the President';
TMMT_Prep_Mails::tm_mails();
$m = $body( 'tm_prep', 'tm' );
$ok( false !== strpos( $m, 'Courage' ) && false !== strpos( $m, 'tell ' . esc_html( $president ) ), 'Toastmaster: theme, and the president by name (the office when nobody holds it)' );
$ok( false !== strpos( $m, 'Brave' ) && false !== strpos( $m, 'evaluator: EV Person' ) && false !== strpos( $m, 'title not set yet' ), 'Toastmaster: speakers with title and evaluator' );
$ok( false !== strpos( $m, 'Aaron Idle' ) && false !== strpos( $m, 'reaching out' ), 'Toastmaster: suggested members while a slot is open' );
$ok( false !== strpos( $m, 'href="http://example.com"' ), 'Toastmaster: link to the preparation steps' );
$ok( ! TMMT_Prep_Mails::tm_mails(), 'Toastmaster: only once' );

TMMT_Prep_Mails::speaker_mails();
$ok( '' === $body( 'speech_missing', 's2' ), 'speaker: nothing more than 36 h before' );
$move( 35 * HOUR_IN_SECONDS );
TMMT_Prep_Mails::speaker_mails();
$m = $body( 'speech_missing', 's2' );
$ok( '' === $body( 'speech_missing', 's1' ), 'speaker with everything gets nothing' );
$ok( false !== strpos( $m, 'the speech title' ) && false !== strpos( $m, 'the speech description' ) && false !== strpos( $m, 'an evaluator' ), 'speaker: all three listed' );
$ok( false !== strpos( $m, 'TM Person' ) && false === strpos( $m, 'Talk to your evaluator' ) && false === strpos( $m, 'Table Topics' ), 'speaker without evaluator: asks the Toastmaster, nothing about Table Topics' );

// A new speaker in a slot must not inherit the old one's title and description.
$items[1] = $item( 'Speaker', 1, 'id' );
$push( $items, 'b' );
$move( 35 * HOUR_IN_SECONDS );
TMMT_Prep_Mails::speaker_mails();
$m = $body( 'speech_missing', 'id' );
$ok( false !== strpos( $m, 'the speech title' ) && false === strpos( $m, '>an evaluator<' ) && false !== strpos( $m, 'EV Person' ), 'changed speaker: title gone, evaluator kept' );

TMMT_Prep_Templates::save( 'tm_prep', 'Hello {first_name}', "Own text for {first_name}.\n\n## Invite\n{suggested_members}\n\nPage: {room}" );
$r = TMMT_Prep_Templates::render( 'tm_prep', array( 'first_name' => 'Tina' ), array( 'suggested_members' => '', 'room' => '' ) );
$ok( 'Hello Tina' === $r['subject'] && false !== strpos( $r['html'], 'Own text for Tina.' ), 'edited text is used' );
$ok( false === strpos( $r['html'], 'Invite' ) && false === strpos( $r['html'], 'Page:' ), 'empty list drops its section, empty value its line' );
TMMT_Prep_Templates::save( 'tm_prep', '', '' );
$r = TMMT_Prep_Templates::render( 'tm_prep', array( 'board_president' => 'Paula P.' ), array( 'speakers' => '<ul><li>Sam</li></ul>', 'suggested_members' => '' ) );
$ok( false !== strpos( $r['html'], 'Speakers' ) && false !== strpos( $r['html'], 'Sam' ) && false === strpos( $r['html'], 'reaching out' ) && false !== strpos( $r['html'], 'Paula P.' ), 'no open slot: speakers stay, the invite paragraph goes' );
$ok( TMMT_Prep_Templates::defaults()['tm_prep'] === TMMT_Prep_Templates::get( 'tm_prep' ), 'reset brings back the default' );

$wpdb->query( "DELETE FROM $q WHERE tm_id LIKE 'pm-%'" ); // phpcs:ignore
update_option( 'tmmt_email_toggles', array( 'tm_prep' => false, 'speech_missing' => false ) );
TMMT_Prep_Mails::tm_mails();
TMMT_Prep_Mails::speaker_mails();
$ok( ! $wpdb->get_var( "SELECT COUNT(*) FROM $q WHERE tm_id LIKE 'pm-%'" ), 'switched off: nothing queued' ); // phpcs:ignore

$cleanup();
foreach ( $keep as $o => $v ) {
	null === $v ? delete_option( $o ) : update_option( $o, $v );
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
