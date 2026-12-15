<?php
/**
 * Smoke test for the WhatsApp group: webhook setup and takeover, the webhook route, admin groups, the
 * schedule, votes and bookings, mentions and the 4 h poll. Green API is faked (nothing leaves the
 * machine). Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/whatsapp-smoke.php
 * Uses made-up members (tm_id "wa-...") and meetings (es_meeting_id "wa-..."), deleted at the end. It
 * empties the WhatsApp tables, so never run it on the live site.
 */

global $wpdb;
foreach ( array( 'GREEN_API_URL' => 'https://fake.green', 'GREEN_API_INSTANCE_ID' => '1101', 'GREEN_API_TOKEN' => 'fake' ) as $c => $v ) {
	defined( $c ) || define( $c, $v );
}
$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	$fails += $cond ? 0 : 1;
};
wp_set_current_user( 1 );
// Access data saved on the settings page must not reach the fake.
add_filter( 'pre_option_tmmt_wa_api', '__return_empty_array' );

// ---- Fake Green API ---------------------------------------------------------------------------------
$fake = (object) array( 'settings' => array( 'wid' => '46700000000@c.us', 'webhookUrl' => '' ), 'calls' => array(), 'sent' => array(), 'fail_send' => false );
$answer = static fn( $body, $code = 200 ) => array( 'response' => array( 'code' => $code ), 'body' => wp_json_encode( $body ), 'headers' => array() );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $fake, $answer ) {
		if ( ! preg_match( '#/waInstance[^/]+/([A-Za-z]+)/#', $url, $m ) ) {
			return $answer( array(), 500 );
		}
		$api           = $m[1];
		$body          = empty( $args['body'] ) ? array() : json_decode( $args['body'], true );
		$fake->calls[] = $api;
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		switch ( $api ) {
			case 'getSettings':
				return $answer( $fake->settings );
			case 'setSettings':
				$fake->settings = array_merge( $fake->settings, $body );
				return $answer( array( 'saveSettings' => true ) );
			case 'logout':
				return $answer( array( 'isLogout' => true ) );
			case 'getContacts':
				return $answer( array( array( 'id' => 'old@g.us' ), array( 'id' => 'club@g.us' ), array( 'id' => 'other@g.us' ) ) );
			case 'getChats':
				return $answer( array( array( 'id' => 'other@g.us' ), array( 'id' => 'club@g.us' ) ) );
			case 'getGroupData':
				$id = $body['groupId'] ?? $q['groupId'];
				return $answer(
					array(
						'subject'      => $id,
						'participants' => array(
							array( 'id' => '46700000000@c.us', 'isAdmin' => 'other@g.us' !== $id ),
							array( 'id' => '46701111111@c.us' ),
							array( 'id' => '46702222222@c.us' ),
						),
					)
				);
			case 'getContactInfo':
				return $answer( array( 'name' => 'Nick' ) );
			case 'sendMessage':
			case 'sendPoll':
				if ( $fake->fail_send ) {
					return $answer( array(), 429 );
				}
				$fake->sent[] = array( $api, $body );
				return $answer( array( 'idMessage' => 'MSG' . count( $fake->sent ) ) );
		}
		return $answer( array(), 404 );
	},
	10,
	3
);

// ---- Setup ------------------------------------------------------------------------------------------
$mt      = tmmt_table( 'members' );
$msgs    = tmmt_table( 'wa_messages' );
$votes   = tmmt_table( 'wa_votes' );
$reqs    = tmmt_table( 'requests' );
$keep    = get_option( TMMT_WA::OPTION, null );
$cleanup = static function () use ( $wpdb, $mt, $msgs, $votes, $reqs ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'wa-%'" ) as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	$wpdb->query( "DELETE FROM $mt WHERE tm_id LIKE 'wa-%'" );
	$wpdb->query( "DELETE FROM $reqs WHERE tm_id LIKE 'wa-%' OR payload LIKE '%\"wa-%'" );
	$wpdb->query( "DELETE FROM $msgs" );
	$wpdb->query( "DELETE FROM $votes" );
	// phpcs:enable
	TMMT_WA_Sync::clear();
};
$cleanup();
delete_option( TMMT_WA::OPTION );

// ---- 1. Webhook setup, takeover, logout --------------------------------------------------------------
$ok( 'changed' === TMMT_WA::ensure_webhook(), 'webhook set' );
$ok( 'Bearer ' . TMMT_WA::secret() === $fake->settings['webhookUrlToken'] && 'yes' === $fake->settings['pollMessageWebhook'], 'with secret and poll events' );
$ok( 'ok' === TMMT_WA::ensure_webhook(), 'not written again when unchanged (it restarts the instance)' );
$fake->settings['webhookUrl'] = 'https://live.example/wp-json/tmmt/v1/wa-webhook';
$ok( is_wp_error( TMMT_WA::ensure_webhook() ) && is_wp_error( TMMT_WA::logout() ), 'another site\'s instance is not taken over or logged out' );
$ok( 'changed' === TMMT_WA::ensure_webhook( true ), 'take over' );
$fake->calls = array();
$ok( true === TMMT_WA::logout() && '' === $fake->settings['webhookUrl'] && array_search( 'setSettings', $fake->calls, true ) < array_search( 'logout', $fake->calls, true ), 'logout clears the webhook first' );

// ---- 2. Groups ---------------------------------------------------------------------------------------
TMMT_WA_Sync::step( 60, true );
$groups = TMMT_WA_Sync::groups();
$want = TMMT_WA_Sync::ADMIN_ONLY ? array( 'club@g.us', 'old@g.us' ) : array( 'other@g.us', 'club@g.us', 'old@g.us' );
$got  = wp_list_pluck( $groups, 'jid' );
$ok( $want === $got, 'admin groups (or all, see ADMIN_ONLY), active before inactive' );
TMMT_WA::set( array( 'group' => 'club@g.us' ) );
TMMT_WA_Sync::step( 60, true );

// ---- 3. Meeting and members --------------------------------------------------------------------------
$sync = static function ( $es, $start, $items ) {
	$r = wp_get_ability( 'tm-meeting-tools/sync-meetings' )->execute(
		array(
			'meetings' => array(
				array(
					'es_meeting_id'     => $es,
					'date'              => wp_date( 'Y-m-d', $start ),
					'time'              => wp_date( 'H:i', $start ),
					'theme'             => 'WA theme',
					'open_speech_slots' => 2,
					'hash'              => wp_generate_password( 12, false ),
					'items'             => $items,
				),
			),
		)
	);
	return (int) $r['meetings'][0]['meeting_id'];
};
$open  = static fn( $role, $item ) => array( 'role' => $role, 'es_role_item_id' => $item, 'slot' => 0, 'tm_id' => '', 'person_name' => '' );
$items = array(
	$open( 'Toastmaster', 'wa1' ),
	$open( 'Timekeeper Introduction', 'wa2' ),
	$open( 'Timekeeper Report', 'wa2' ),
	$open( 'Speaker', 'wa3' ),
	$open( 'Evaluator', 'wa4' ),
);
$start = time() + 3 * DAY_IN_SECONDS;
$mid   = $sync( 'wa-1', $start, $items );
foreach ( array( 'wa-a' => array( 'WA Anna', '46701111111@c.us', array( 'take_role' ) ), 'wa-b' => array( 'WA Bert', '46702222222@c.us', array( 'take_role' ) ), 'wa-c' => array( 'WA Carl', '', array( 'take_role' ) ) ) as $tm => $m ) {
	$wpdb->insert( $mt, array( 'name' => $m[0], 'tm_id' => $tm, 'wa_id' => $m[1], 'feature_flags' => wp_json_encode( $m[2] ) ) );
}

// ---- 4. Announcement and poll ------------------------------------------------------------------------
$fake->fail_send = true;
TMMT_WA_Schedule::run();
$mine = static fn() => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $msgs WHERE meeting_id = %d ORDER BY id", $mid ) ); // phpcs:ignore
// Other local meetings may be queued too: the oldest row was tried once, nothing went out.
$ok( 2 === count( $mine() ) && 1 === (int) $wpdb->get_var( "SELECT tries FROM $msgs ORDER BY id LIMIT 1" ) && ! $wpdb->get_var( "SELECT COUNT(*) FROM $msgs WHERE status <> 'queued'" ), 'queued; a failed send stops the run and is retried' ); // phpcs:ignore
$fake->fail_send = false;
// A server error leaves open whether it was posted: no second try by itself.
$server_error = static fn( $pre, $args, $url ) => preg_match( '#/send(Message|Poll)/#', $url ) ? array( 'response' => array( 'code' => 500 ), 'body' => '{}', 'headers' => array() ) : $pre;
add_filter( 'pre_http_request', $server_error, 20, 3 );
TMMT_WA_Queue::flush();
remove_filter( 'pre_http_request', $server_error, 20 );
$first = $wpdb->get_row( "SELECT * FROM $msgs ORDER BY id LIMIT 1" ); // phpcs:ignore
$ok( 'failed' === $first->status, 'a server error is not retried by itself' );
TMMT_WA_Queue::retry_or_cancel( (int) $first->id, true );
TMMT_WA_Schedule::run();
TMMT_WA_Schedule::run();
TMMT_WA_Queue::flush();
list( $theme, $poll ) = $mine();
$ok( 2 === count( $mine() ) && 'sent' === $theme->status && 'sent' === $poll->status, 'sent once' );
$ok( tmmt_meeting_start( TMMT_Meetings::get( $mid, false ) ) - 16200 === (int) $poll->closes_at, 'weekly poll closes 4.5 h before' );
$labels = wp_list_pluck( json_decode( $poll->poll, true ), 'label' );
$ok( array( 'Speaker (2 slots available)', 'Evaluator (mention for whom)', 'Toastmaster', 'Timekeeper' ) === $labels, 'options: ' . implode( ' | ', $labels ) );

// ---- 5. Votes ----------------------------------------------------------------------------------------
$time = time();
$hook = static function ( $by_label, $at, $chat = 'club@g.us', $secret = null ) use ( $poll ) {
	$v = array();
	foreach ( $by_label as $label => $voters ) {
		$v[] = array( 'optionName' => $label, 'optionVoters' => $voters );
	}
	$req = new WP_REST_Request( 'POST', '/tmmt/v1/wa-webhook' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_header( 'authorization', 'Bearer ' . ( null === $secret ? TMMT_WA::secret() : $secret ) );
	$req->set_body(
		wp_json_encode(
			array(
				'typeWebhook'  => 'incomingMessageReceived',
				'instanceData' => array( 'idInstance' => (int) TMMT_WA_Client::instance_id() ),
				'timestamp'    => $at,
				'senderData'   => array( 'chatId' => $chat ),
				'messageData'  => array( 'typeMessage' => 'pollUpdateMessage', 'pollMessageData' => array( 'stanzaId' => $poll->message_id, 'votes' => $v ) ),
			)
		)
	);
	return rest_do_request( $req )->get_status();
};
$vote    = static fn( $voter ) => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $votes WHERE poll_id = %d AND voter = %s", $poll->id, $voter ) ); // phpcs:ignore
$request = static fn( $id ) => TMMT_Requests::get( 'id', (int) $id );
$count   = static fn( $type ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $reqs WHERE type = %s AND tm_id LIKE 'wa-%%'", $type ) ); // phpcs:ignore
$taken   = static fn() => $wpdb->get_col( "SELECT body FROM $msgs WHERE kind = 'taken' ORDER BY id" ); // phpcs:ignore
$a       = '46701111111@c.us';
$b       = '46702222222@c.us';

$ok( in_array( $hook( array( 'Timekeeper' => array( $a ) ), $time, 'club@g.us', 'wrong' ), array( 401, 403 ), true ), 'wrong secret refused' );
$hook( array( 'Timekeeper' => array( $a ) ), $time, 'private@c.us' );
$ok( ! $vote( $a ), 'votes from other chats are not stored' );

$hook( array( 'Timekeeper' => array( $a, $b ) ), $time );
$ra = $request( $vote( $a )->request_id );
$ok( $ra && 'take_role' === $ra['type'] && 'wa2' === $ra['payload']['es_role_item_id'] && $ra['payload']['expires'] > time(), 'vote asks for the booking' );
$ok( 'waiting' === $vote( $b )->state && 1 === $count( 'take_role' ), 'second voter waits, not yet told anything' );
TMMT_Requests::report( $ra['id'], 'done', array( 'status' => 'assigned', 'es_role_item_id' => 'wa2', 'slot' => 0 ) );
$ok( 'booked' === $vote( $a )->state && 1 === (int) $vote( $a )->by_poll, 'first voter booked' );
$ok( 'taken' === $vote( $b )->state && 1 === count( $taken() ) && '@46702222222 sorry, WA was faster for Timekeeper.' === $taken()[0], 'second voter mentioned after the booking is confirmed: ' . implode( '|', $taken() ) );
$hook( array( 'Timekeeper' => array( $a, $b ) ), $time );
$ok( 1 === count( $taken() ) && 1 === $count( 'take_role' ), 'the same webhook twice changes nothing' );

$hook( array(), $time + 2 );
$rel = $request( $vote( $a )->request_id );
$ok( $rel && 'release_role' === $rel['type'] && 'wa2' === $rel['payload']['es_role_item_id'], 'removing the vote releases the booking' );
$hook( array( 'Timekeeper' => array( $a ) ), $time + 1 );
$ok( -1 === (int) $vote( $a )->choice, 'an older snapshot is ignored' );
TMMT_Requests::report( $rel['id'], 'done', array( 'status' => 'released' ) );
$ok( -1 === (int) $vote( $a )->booked_choice && 0 === (int) $vote( $a )->request_id, 'released' );

$hook( array( 'Speaker (2 slots available)' => array( $a ) ), $time + 3 );
$rs = $request( $vote( $a )->request_id );
$ok( 'speaker' === ( $rs['payload']['any'] ?? '' ), 'speaker: the bridge picks the free slot' );
TMMT_Requests::report( $rs['id'], 'done', array( 'status' => 'assigned', 'held' => true, 'es_role_item_id' => 'wa3', 'slot' => 1 ) );
$n = $count( 'release_role' );
$hook( array(), $time + 4 );
$ok( $n === $count( 'release_role' ) && -1 === (int) $vote( $a )->booked_choice, 'a slot held before the vote is never released' );

$n = count( $taken() );
$hook( array( 'Toastmaster' => array( $b ) ), $time + 5 );
TMMT_Requests::report( (int) $vote( $b )->request_id, 'failed', array( 'status' => 'failed', 'error' => 'boom' ) );
$ok( 'failed' === $vote( $b )->state && $n === count( $taken() ), 'a system error is not announced' );

$stranger = '46703333333@c.us';
$hook( array( 'Evaluator (mention for whom)' => array( $stranger ) ), $time + 6 );
$ok( 'unmatched' === $vote( $stranger )->state, 'unmatched voter kept' );
TMMT_WA::match( (int) $wpdb->get_var( "SELECT id FROM $mt WHERE tm_id = 'wa-c'" ), $stranger ); // phpcs:ignore
TMMT_WA_Polls::housekeeping();
$ok( 'pending' === $vote( $stranger )->state && 'evaluator' === $request( $vote( $stranger )->request_id )['payload']['any'], 'booked once matched' );

$wpdb->update( $msgs, array( 'closes_at' => time() - 60 ), array( 'id' => $poll->id ) );
$n = $count( 'take_role' );
$hook( array( 'Toastmaster' => array( $a ) ), $time + 7 );
$ok( 'late' === $vote( $a )->state && $n === $count( 'take_role' ), 'late vote books nothing' );
$wpdb->update( $msgs, array( 'closes_at' => time() - 3600 ), array( 'id' => $poll->id ) );
TMMT_WA_Polls::housekeeping();
TMMT_WA_Polls::housekeeping();
$ok( 0 === (int) $vote( $stranger )->request_id, 'an old request is given up after the poll closed' );

// ---- 6. The 4 h poll ---------------------------------------------------------------------------------
TMMT_Meetings::delete( $mid );
$mid = $sync( 'wa-2', time() + 3 * HOUR_IN_SECONDS, $items );
$lm  = static fn() => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $msgs WHERE dedupe_key = %s", "last-minute-poll:$mid" ) ); // phpcs:ignore
$ref = static fn() => $wpdb->get_results( "SELECT * FROM $reqs WHERE type = 'refresh_meeting' AND payload LIKE '%\"wa-2\"%'" ); // phpcs:ignore
TMMT_WA_Schedule::run();
TMMT_WA_Schedule::run();
$ok( 1 === count( $ref() ) && ! $lm(), 'asks the bridge to re-read the meeting and waits' );
TMMT_Requests::report( (int) $ref()[0]->id, 'done', array() );
TMMT_WA_Schedule::run();
$ok( $lm() && tmmt_meeting_start( TMMT_Meetings::get( $mid, false ) ) === (int) $lm()->closes_at, '4 h poll closes when the meeting starts' );

// ---- 7. Monthly allowance used up -------------------------------------------------------------------
$queue = tmmt_table( 'email_queue' );
$wpdb->insert( $mt, array( 'name' => 'Vera Vpe', 'tm_id' => 'wa-vpe', 'club_roles' => '["VPE"]' ) );
$wpdb->query( "DELETE FROM $msgs" ); // phpcs:ignore
TMMT_WA::set( array( 'group' => 'club@g.us' ) );
$quota = $sync( 'wa-3', time() + 6 * DAY_IN_SECONDS, $items );
$limit = static fn( $pre, $args, $url ) => preg_match( '#/send(Message|Poll)/#', $url ) ? array( 'response' => array( 'code' => 466 ), 'body' => '{}', 'headers' => array() ) : $pre;
add_filter( 'pre_http_request', $limit, 20, 3 );
// Only this meeting is looked at.
TMMT_WA_Queue::add( array( 'kind' => 'theme', 'meeting_id' => $quota, 'dedupe_key' => "theme:$quota", 'body' => 'Our next meeting' ) );
TMMT_WA_Queue::add( array( 'kind' => 'poll', 'meeting_id' => $quota, 'dedupe_key' => "roles-poll:$quota", 'body' => 'Pick your role', 'poll' => array( array( 'label' => 'Timekeeper', 'kind' => 'slot' ) ), 'closes_at' => time() + DAY_IN_SECONDS ) );
TMMT_WA_Queue::flush();
TMMT_WA_Queue::flush();
remove_filter( 'pre_http_request', $limit, 20 );
$mail = $wpdb->get_results( "SELECT * FROM $queue WHERE tm_id = 'wa-vpe' AND type = 'wa_fallback'" ); // phpcs:ignore
$ok( 1 === count( $mail ) && false !== strpos( $mail[0]->body, 'WA theme' ) && false !== strpos( $mail[0]->body, 'Our next meeting' ) && false !== strpos( $mail[0]->body, 'Timekeeper' ), 'the VP Education gets theme, message and poll, once' );
$ok( '2' === $wpdb->get_var( "SELECT COUNT(*) FROM $msgs WHERE meeting_id = $quota AND status = 'handed'" ), 'the bot does not post them later' ); // phpcs:ignore
$handed = (int) $wpdb->get_var( "SELECT id FROM $msgs WHERE status = 'handed' LIMIT 1" ); // phpcs:ignore
TMMT_WA_Queue::retry_or_cancel( $handed, true );
$ok( 'handed' === $wpdb->get_var( "SELECT status FROM $msgs WHERE id = $handed" ), 'a handed-over message cannot be retried' ); // phpcs:ignore
TMMT_WA_Fallback::unmatched( '46709999999@c.us', 'Timekeeper', $quota );
TMMT_WA_Fallback::unmatched( '46709999999@c.us', 'Timekeeper', $quota );
$mail = $wpdb->get_results( "SELECT * FROM $queue WHERE tm_id = 'wa-vpe' AND type = 'wa_unmatched'" ); // phpcs:ignore
$ok( 1 === count( $mail ) && false !== strpos( $mail[0]->body, '+46709999999' ) && false !== strpos( $mail[0]->body, 'Timekeeper' ), 'the VP Education hears about an unmatched voter, once' );
$wpdb->query( "DELETE FROM $queue WHERE tm_id = 'wa-vpe'" ); // phpcs:ignore

// ---- 7. No group -------------------------------------------------------------------------------------
TMMT_WA::set( array( 'group' => '' ) );
$n = count( $fake->sent );
TMMT_WA_Queue::add( array( 'kind' => 'theme', 'body' => 'no' ) );
TMMT_WA_Queue::flush();
$ok( count( $fake->sent ) === $n, 'nothing is posted without a chosen group' );

$cleanup();
null === $keep ? delete_option( TMMT_WA::OPTION ) : update_option( TMMT_WA::OPTION, $keep, false );
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
exit( $fails ? 1 : 0 );
