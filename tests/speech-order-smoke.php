<?php
/**
 * Smoke test for speech scheduling and order: which meeting a speech goes to (poll vote, "take this
 * role" button, easy-Speak requests), ranking and ties, the reorder request and its group message, the
 * start-of-meeting cut-off and the switches. Nothing leaves the machine. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/speech-order-smoke.php
 * Uses made-up members (tm_id "sp-...") and meetings (es_meeting_id "sp-..."), deleted at the end. Other
 * upcoming meetings are set aside while it runs. It empties the WhatsApp tables, so never run it on the
 * live site.
 */

global $wpdb;
$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	$fails += $cond ? 0 : 1;
};
wp_set_current_user( 1 );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'No network in this test.' ), 99 );

$mt       = tmmt_table( 'members' );
$meetings = tmmt_table( 'meetings' );
$msgs     = tmmt_table( 'wa_messages' );
$votes    = tmmt_table( 'wa_votes' );
$reqs     = tmmt_table( 'requests' );
$options  = array( TMMT_WA::OPTION, TMMT_Speeches::OPTION, TMMT_Speeches::QUEUE, TMMT_Speeches::BOOKED, TMMT_Speech_Order::SIGNUPS, TMMT_Speech_Order::ASKED, TMMT_Take_Role::OPTION );
$keep     = array();
foreach ( $options as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
// phpcs:disable WordPress.DB.PreparedSQL
$aside   = $wpdb->get_col( "SELECT id FROM $meetings WHERE status = 'planned' AND es_meeting_id IS NOT NULL AND es_meeting_id NOT LIKE 'sp-%' AND meeting_date >= '" . current_time( 'Y-m-d' ) . "'" );
$cleanup = static function () use ( $wpdb, $mt, $meetings, $msgs, $votes, $reqs, $options ) {
	foreach ( $wpdb->get_col( "SELECT id FROM $meetings WHERE es_meeting_id LIKE 'sp-%'" ) as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	$wpdb->query( "DELETE FROM $mt WHERE tm_id LIKE 'sp-%'" );
	$wpdb->query( "DELETE FROM $reqs WHERE tm_id LIKE 'sp-%' OR payload LIKE '%\"sp-%'" );
	$wpdb->query( "DELETE FROM $msgs" );
	$wpdb->query( "DELETE FROM $votes" );
	foreach ( $options as $o ) {
		delete_option( $o );
	}
};
register_shutdown_function(
	static function () use ( $wpdb, $meetings, $aside, $keep, $cleanup ) {
		$cleanup();
		foreach ( $aside as $id ) {
			$wpdb->update( $meetings, array( 'status' => 'planned' ), array( 'id' => $id ) );
		}
		foreach ( $keep as $name => $value ) {
			null === $value || update_option( $name, $value, false );
		}
	}
);
foreach ( $aside as $id ) {
	$wpdb->update( $meetings, array( 'status' => 'in_progress' ), array( 'id' => $id ) );
}
$cleanup();

// ---- Setup ------------------------------------------------------------------------------------------
$sync = static function ( $es, $start, $items, $extra = array() ) {
	$r = wp_get_ability( 'tm-meeting-tools/sync-meetings' )->execute(
		array(
			'meetings' => array(
				$extra + array(
					'es_meeting_id' => $es,
					'date'          => wp_date( 'Y-m-d', $start ),
					'time'          => wp_date( 'H:i', $start ),
					'hash'          => wp_generate_password( 12, false ),
					'items'         => $items,
				),
			),
		)
	);
	return (int) $r['meetings'][0]['meeting_id'];
};
$speaker = static fn( $n, $tm = '' ) => array( 'role' => 'Speaker', 'es_role_item_id' => 'sp-s', 'slot' => $n, 'tm_id' => $tm, 'person_name' => $tm ? 'SP ' . $tm : '' );
$member  = static function ( $tm, $name, $wa = '', $flags = array( 'take_role' ) ) use ( $wpdb, $mt ) {
	$wpdb->insert( $mt, array( 'name' => $name, 'tm_id' => $tm, 'wa_id' => $wa, 'feature_flags' => wp_json_encode( $flags ) ) );
};
$member( 'sp-new', 'Nora New', '46703000001@c.us' );
$member( 'sp-ice', 'Ivan Ice', '46703000002@c.us' );
$member( 'sp-ice2', 'Ida Ice' );
$member( 'sp-pro', 'Pia Pro' );
$member( 'sp-off', 'Olle Off', '', array() );

// Past speeches: Ivan and Ida did their Ice Breaker, Pia finished level 1.
$path = 'Presentation Mastery';
$past = static function ( $tm, $project, $n ) use ( $sync, $speaker, $path ) {
	$sync( "sp-past-$tm-$n", strtotime( '-400 days' ) + $n * DAY_IN_SECONDS, array( array( 'path_name' => $path, 'project' => $project ) + $speaker( 0, $tm ) ), array( 'source' => 'imported' ) );
};
$past( 'sp-ice', 'Ice Breaker', 1 );
$past( 'sp-ice2', 'Ice Breaker', 2 );
$n = 10;
foreach ( TMMT_Pathways::structure( TMMT_Pathways::path_id( $path ) )[1] as $slot ) {
	for ( $p = 1; $p <= $slot['parts']; $p++ ) {
		$past( 'sp-pro', $slot['name'] . ( $slot['parts'] > 1 ? " - $p" : '' ), ++$n );
	}
}

// ---- 1. Ranking -------------------------------------------------------------------------------------
$ok( array( 0, 0 ) === TMMT_Speech_Order::experience( 'sp-new' ) && array( 1, 1 ) === TMMT_Speech_Order::experience( 'sp-ice' ), 'newcomer below an Ice Breaker' );
$ok( 2 === TMMT_Speech_Order::experience( 'sp-pro' )[0], 'level 1 done ranks as level 2' );
$held = static fn( $tms ) => array_map( static fn( $tm, $i ) => array( 'slot' => $i + 1, 'tm_id' => $tm ), $tms, array_keys( $tms ) );
$ok( array( 'sp-new', 'sp-ice', 'sp-pro' ) === TMMT_Speech_Order::desired( $held( array( 'sp-pro', 'sp-ice', 'sp-new' ) ), array() ), 'least experienced first' );
$ok( array( 'sp-ice2', 'sp-ice' ) === TMMT_Speech_Order::desired( $held( array( 'sp-ice', 'sp-ice2' ) ), array( 'sp-ice' => 200, 'sp-ice2' => 100 ) ), 'a tie goes to who signed up first' );

// ---- 2. A full meeting overflows --------------------------------------------------------------------
$day    = DAY_IN_SECONDS;
$start1 = time() + 5 * $day;
$start2 = time() + 19 * $day;
$full   = array( $speaker( 1, 'sp-x1' ), $speaker( 2, 'sp-x2' ), $speaker( 3, 'sp-x3' ), $speaker( 4, 'sp-x4' ), $speaker( 5 ) );
$m1     = $sync( 'sp-1', $start1, $full, array( 'open_speech_slots' => 1 ) );
$m2     = $sync( 'sp-2', $start2, array( $speaker( 1 ) ), array( 'open_speech_slots' => 4 ) );
$t      = TMMT_Speeches::target( 'sp-new' );
$ok( $t && $m2 === $t['meeting']['id'] && ! $t['held'], '4 speeches: the next meeting is taken' );
$t = TMMT_Speeches::target( 'sp-x1' );
$ok( $t && $m1 === $t['meeting']['id'] && $t['held'], 'who already speaks gets no second slot' );

// A poll vote for the full meeting.
TMMT_WA::set( array( 'group' => 'sp@g.us' ) );
$wpdb->insert( $msgs, array( 'kind' => 'poll', 'meeting_id' => $m1, 'body' => 'Pick', 'poll' => wp_json_encode( array( array( 'label' => 'Speaker', 'kind' => 'speaker', 'name' => 'Speaker' ) ) ), 'closes_at' => time() + $day, 'message_id' => 'SPPOLL', 'status' => 'sent', 'created_at' => current_time( 'mysql' ) ) );
$wa      = '46703000001@c.us';
$vote    = static fn() => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $votes WHERE voter = %s", $wa ) );
$request = static fn( $id ) => TMMT_Requests::get( 'id', (int) $id );
$dates   = static fn() => $wpdb->get_col( "SELECT body FROM $msgs WHERE kind = 'speech_date'" );
$time    = time();
TMMT_WA_Polls::apply( 'SPPOLL', array( 'Speaker' => array( $wa ) ), $time );
$r = $request( $vote()->request_id );
$ok( $r && 'sp-2' === $r['payload']['es_meeting_id'] && 'speaker' === $r['payload']['any'] && empty( $r['payload']['speech_id'] ), 'the vote books the next meeting with room' );
$ok( ! $dates(), 'no date before it is booked' );
TMMT_Requests::report( $r['id'], 'done', array( 'status' => 'assigned', 'es_role_item_id' => 'sp-s', 'slot' => 1 ) );
$ok( array( '@46703000001 your speech is on ' . wp_date( 'j M', tmmt_meeting_start( TMMT_Meetings::get( $m2, false ) ) ) . '.' ) === $dates(), 'the group is told the date: ' . implode( '|', $dates() ) );
$wpdb->update( $msgs, array( 'closes_at' => time() - 60 ), array( 'message_id' => 'SPPOLL' ) );
TMMT_WA_Polls::apply( 'SPPOLL', array(), $time + 1 );
$r = $request( $vote()->request_id );
$ok( $r && 'release_role' === $r['type'] && 'sp-2' === $r['payload']['es_meeting_id'] && 'speaker' === $r['payload']['any'], 'removing the vote releases it where it was booked, also after the poll closed' );
TMMT_Requests::report( $r['id'], 'done', array( 'status' => 'released' ) );

// easy-Speak says a meeting is full although ours did not know yet.
$wpdb->query( "DELETE FROM $votes" );
$wpdb->update( $msgs, array( 'closes_at' => time() + $day, 'snapshot_at' => 0, 'meeting_id' => $m2 ), array( 'message_id' => 'SPPOLL' ) );
$m3 = $sync( 'sp-3', time() + 33 * $day, array( $speaker( 1 ) ), array( 'open_speech_slots' => 4 ) );
TMMT_WA_Polls::apply( 'SPPOLL', array( 'Speaker' => array( $wa ) ), $time + 2 );
$r = $request( $vote()->request_id );
TMMT_Requests::report( $r['id'], 'done', array( 'status' => 'taken' ) );
$r = $request( $vote()->request_id );
$ok( $r && 'sp-3' === $r['payload']['es_meeting_id'], '"taken" tries the meeting after' );
TMMT_Requests::report( $r['id'], 'done', array( 'status' => 'taken' ) );
$ok( 'taken' === $vote()->state && 0 === (int) $vote()->request_id, 'and gives up when none is left' );

// "Take this role" for a speaker slot of a meeting that has 4 speeches.
$wpdb->query( "DELETE FROM $reqs WHERE tm_id LIKE 'sp-%'" );
$code = TMMT_Take_Role::create( 'sp-new', array( 'meeting_id' => $m1, 'es_meeting_id' => 'sp-1', 'es_role_item_id' => 'sp-s', 'slot' => 5, 'role' => 'Speaker' ) );
$s    = TMMT_Take_Role::state( $code );
$ok( 'open' === $s['state'] && TMMT_Meetings::get( $m2, false )['date'] === $s['c']['date'], 'the button shows the day it will book' );
$s = TMMT_Take_Role::confirm( $code );
$r = $s['request'];
$ok( $r && 'sp-2' === $r['payload']['es_meeting_id'] && 'speaker' === $r['payload']['any'], 'and books it' );
$ok( 'pending' === TMMT_Take_Role::requested( 'sp-new', array( 'es_meeting_id' => 'sp-1', 'es_role_item_id' => 'sp-s', 'slot' => 5 ) ), 'the button it came from knows it is under way' );
$wpdb->query( "DELETE FROM $reqs WHERE tm_id LIKE 'sp-%'" );

// ---- 3. Requests made in easy-Speak -----------------------------------------------------------------
$queue = static function ( $list ) {
	return wp_get_ability( 'tm-meeting-tools/set-speech-queue' )->execute( array( 'speeches' => $list ) );
};
$r = $queue(
	array(
		array( 'speech_id' => '11', 'tm_id' => 'sp-ice', 'requested_on' => '2026-01-02', 'preferences' => array( wp_date( 'Y-m-d', time() + 30 * $day ) ) ),
		array( 'speech_id' => '10', 'tm_id' => 'sp-new', 'requested_on' => '2026-01-01' ),
		array( 'speech_id' => '12', 'tm_id' => 'sp-off', 'requested_on' => '2026-01-01' ),
	)
);
$ok( 3 === ( $r['stored'] ?? 0 ), 'the request list is stored' );
$booked = static fn() => $wpdb->get_results( "SELECT tm_id, payload FROM $reqs WHERE type = 'take_role' AND tm_id LIKE 'sp-%' ORDER BY id" );
update_option( TMMT_Speeches::OPTION, array( 'queue' => false ) );
TMMT_Speeches::schedule_queue();
$ok( ! $booked(), 'switch off: requests are not scheduled' );
update_option( TMMT_Speeches::OPTION, array( 'queue' => true ) );
TMMT_Speeches::schedule_queue();
TMMT_Speeches::schedule_queue();
$got = array();
foreach ( $booked() as $b ) {
	$p                = json_decode( $b->payload, true );
	$got[ $b->tm_id ] = $p['es_meeting_id'] . '/' . $p['speech_id'];
}
$ok( array( 'sp-new' => 'sp-2/10', 'sp-ice' => 'sp-3/11' ) === $got, 'next with room, not before the preferred date, only with the flag, once: ' . wp_json_encode( $got ) );
$id = (int) $wpdb->get_var( "SELECT id FROM $reqs WHERE tm_id = 'sp-new'" );
TMMT_Requests::report( $id, 'done', array( 'status' => 'assigned', 'speech' => true, 'es_role_item_id' => 'sp-s', 'slot' => 1 ) );
TMMT_Speeches::schedule_queue();
$ok( 2 === count( $booked() ), 'a scheduled speech is not booked again, even if it comes back to the list' );
delete_option( TMMT_Speeches::OPTION );
$wpdb->query( "DELETE FROM $reqs WHERE tm_id LIKE 'sp-%'" );
$wpdb->query( "DELETE FROM $msgs" );

// ---- 4. Order ---------------------------------------------------------------------------------------
foreach ( array( $m1, $m2, $m3 ) as $id ) {
	TMMT_Meetings::delete( $id );
}
delete_option( TMMT_Speech_Order::SIGNUPS );
delete_option( TMMT_Speech_Order::ASKED );
$orders = static fn() => $wpdb->get_results( "SELECT * FROM $reqs WHERE type = 'reorder_speeches' AND payload LIKE '%\"sp-%' ORDER BY id" );
$soon   = $sync( 'sp-soon', time() + 40 * HOUR_IN_SECONDS, array( $speaker( 1, 'sp-pro' ), $speaker( 2, 'sp-new' ) ) );
$later  = $sync( 'sp-later', time() + 10 * $day, array( $speaker( 1, 'sp-pro' ), $speaker( 2, 'sp-ice' ) ) );
update_option( TMMT_Speeches::OPTION, array( 'order' => false ) );
TMMT_Speech_Order::run();
$ok( ! $orders(), 'switch off: nothing is moved' );
delete_option( TMMT_Speeches::OPTION );
$ok( TMMT_Speeches::on( 'order' ) && TMMT_Speeches::on( 'queue' ), 'both switches are on by default' );
update_option( TMMT_Speeches::OPTION, array( 'order' => true ) );
TMMT_Speech_Order::run();
TMMT_Speech_Order::run();
$o = $orders();
$late = array_values( array_filter( $o, static fn( $r ) => false !== strpos( $r->payload, '"sp-later"' ) ) );
$p    = $late ? json_decode( $late[0]->payload, true ) : array();
$ok( 2 === count( $o ) && array( 'sp-ice', 'sp-pro' ) === ( $p['order'] ?? null ), 'one request per meeting, also 40 h before one' );
$ok( $p && tmmt_meeting_start( TMMT_Meetings::get( $later, false ) ) === $p['expires'], 'the bridge stops at the start' );
TMMT_Requests::report( (int) $late[0]->id, 'done', array( 'status' => 'reordered', 'moved' => array( array( 'tm_id' => 'sp-pro', 'slot' => 2 ), array( 'tm_id' => 'sp-ice', 'slot' => 1 ) ) ) );
$body = $wpdb->get_col( "SELECT body FROM $msgs WHERE kind = 'reorder'" );
$ok( 1 === count( $body ) && false !== strpos( $body[0], '@46703000002 is now speaker 1, Pia is now speaker 2' ), 'one message names who moved: ' . implode( '|', $body ) );
TMMT_Speech_Order::run();
$ok( 2 === count( $orders() ), 'an order is asked for once, so a later manual change stays' );

// A newcomer signs up last and goes to speaker 1.
$sync( 'sp-later', time() + 10 * $day, array( $speaker( 1, 'sp-ice' ), $speaker( 2, 'sp-pro' ), $speaker( 3, 'sp-new' ) ) );
TMMT_Speech_Order::run();
$o = $orders();
$p = json_decode( end( $o )->payload, true );
$ok( 3 === count( $o ) && array( 'sp-new', 'sp-ice', 'sp-pro' ) === $p['order'], 'the newcomer moves to first' );
TMMT_Requests::report( (int) end( $o )->id, 'failed', array( 'status' => 'failed', 'error' => 'boom' ) );
TMMT_Speech_Order::run();
$ok( 3 === count( $orders() ), 'a failed reorder is not repeated right away' );
$asked = get_option( TMMT_Speech_Order::ASKED );
$asked[ $later ]['at'] = time() - TMMT_Speech_Order::RETRY - 1;
update_option( TMMT_Speech_Order::ASKED, $asked );
TMMT_Speech_Order::run();
$ok( 4 === count( $orders() ), 'but again after a while' );

echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
exit( $fails ? 1 : 0 );
