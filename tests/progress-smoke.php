<?php
/**
 * Smoke test for member progress (step 4): Pathways matching, progress, goal status, fillers, the
 * recommendation rules, personal links and forgot-link, and the sync changes. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/progress-smoke.php
 * Uses only made-up members (tm_id "pg-...") and meetings (es_meeting_id "pg-..."), deleted at the end.
 * Nothing is sent: no member here has an e-mail flag.
 */

global $wpdb;
$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};
wp_set_current_user( 1 );

$cleanup = function () use ( $wpdb ) {
	// phpcs:disable WordPress.DB.PreparedSQL
	$ids = $wpdb->get_col( 'SELECT id FROM ' . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'pg-%'" );
	foreach ( $ids as $id ) {
		TMMT_Meetings::delete( (int) $id );
	}
	foreach ( array( 'members', 'goals', 'survey_answers', 'member_summary', 'requests', 'email_queue', 'meeting_attendance' ) as $t ) {
		$wpdb->query( 'DELETE FROM ' . tmmt_table( $t ) . " WHERE tm_id LIKE 'pg-%'" );
	}
	$wpdb->query( 'DELETE FROM ' . tmmt_table( 'resources' ) . " WHERE title LIKE 'PG %'" );
	// phpcs:enable
	update_option( 'tmmt_goal_events', array_values( array_filter( TMMT_Goals::events(), static fn( $e ) => 0 !== strpos( $e['tm_id'], 'pg-' ) ) ), false );
};
$cleanup();

// ---- 1. Pathways matching ----------------------------------------------------------------------
$ok( array( 'Ice Breaker', null ) === TMMT_Pathways::parse_project( 'Icebreaker' ), 'Icebreaker = Ice Breaker' );
$ok( array( 'Ice Breaker', null ) === TMMT_Pathways::parse_project( 'the ice-breaker' ), 'case, dashes and "the" ignored' );
$ok( array( 'Evaluation and Feedback', 2 ) === TMMT_Pathways::parse_project( 'evaluation AND feedback - 2' ), '"- 2" suffix gives part 2' );
$ok( 'effective-coaching' === TMMT_Pathways::path_id( 'Legacy: Effective Coaching' ) && 'presentation-mastery' === TMMT_Pathways::path_id( 'presentation mastery' ), 'path names, legacy prefix tolerated' );
$ok( null === TMMT_Pathways::path_id( 'Competent Communication Manual' ), 'old manuals are not Pathways paths' );
$ok( 11 === count( TMMT_Pathways::paths() ), '11 paths' );
$ok( 2 === TMMT_Pathways::level_for( 'Presentation Mastery', 'Effective Body Language' ) && 3 === TMMT_Pathways::level_for( 'Dynamic Leadership', 'Connect with Storytelling' ) && 1 === TMMT_Pathways::level_for( 'Engaging Humor', 'Evaluation and Feedback - 1' ), 'level from path + project (required and elective)' );
$kinds = array(
	TMMT_Pathways::kind( 'Ice Breaker' ),
	TMMT_Pathways::kind( 'Evaluation and Feedback' ),
	TMMT_Pathways::kind( 'Successful Club Series' ),
	TMMT_Pathways::kind( 'Introduction to Toastmasters Mentoring' ),
);
$ok( array( 'speech', 'speech_evaluate', 'education', 'outside' ) === $kinds, 'project kinds' );

$sp = function ( $path, $project, $date ) {
	return compact( 'path', 'project', 'date' );
};
$pm = TMMT_Path_Progress::calculate(
	'presentation-mastery',
	array(
		$sp( 'Presentation Mastery', 'Icebreaker', '2025-01-01' ),
		$sp( 'Presentation Mastery', 'Writing a Speech with Purpose', '2025-02-01' ),
		$sp( 'Presentation Mastery', 'Introduction to Vocal Variety and Body Language', '2025-03-01' ),
		$sp( 'Presentation Mastery', 'Evaluation and Feedback - 1', '2025-04-01' ),
		$sp( 'The Successful Club Series', 'Creating the Best Club Climate', '2025-05-01' ),
		$sp( 'Presentation Mastery', 'Deliver Social Speeches - 1', '2025-06-01' ),
		$sp( 'Dynamic Leadership', 'Understanding Your Communication Style', '2025-06-02' ),
	)
);
$ok( ! $pm['levels'][1]['complete'] && array( 1 ) === $pm['levels'][1]['slots'][3]['parts_done'], 'multi-part: only part 1 → not done' );
$ok( 'Evaluation and Feedback' === $pm['next']['name'] && 2 === $pm['next']['part'] && 'speech_evaluate' === $pm['next']['kind'], 'next = Evaluation and Feedback part 2' );
$ok( $pm['levels'][3]['slots'][3]['done'] && 'Successful Club Series' === $pm['levels'][3]['slots'][3]['name'], 'series presentation (own workbook) fills the level 3 slot' );
$ok( 'Deliver Social Speeches' === $pm['levels'][3]['slots'][1]['name'] && ! $pm['levels'][3]['slots'][1]['done'], 'half-done multi-part elective shown, not done' );
$ok( 5 === $pm['speeches'], 'other paths and series not counted as speeches of this path' );
$ok( 1 === TMMT_Path_Progress::items_left( $pm, 1 ), 'items left to level 1: one part' );
$pm2 = TMMT_Path_Progress::calculate( 'presentation-mastery', array( $sp( 'Presentation Mastery', 'Evaluation and Feedback - 2', '2025-04-02' ), $sp( 'Presentation Mastery', 'Evaluation and Feedback - 1', '2025-04-01' ) ) );
$ok( $pm2['levels'][1]['slots'][3]['done'], 'multi-part done when both parts exist' );

// ---- 2. Goal status --------------------------------------------------------------------------
$goal  = array(
	'id'         => 0,
	'tm_id'      => 'pg-x',
	'path'       => 'presentation-mastery',
	'goal_type'  => 'complete_level',
	'target'     => '1',
	'deadline'   => '2025-06-01',
	'status'     => '',
	'created_at' => '2025-01-01 10:00:00',
);
$facts = array(
	'progress'     => $pm,
	'speech_dates' => array(),
	'roles_held'   => array(),
	'pace_days'    => 42,
);
$ok( 'green' === TMMT_Goals::evaluate( $goal, $facts, '2025-04-10' )['status'], '1 left, 52 days → green' );
$ok( 'amber' === TMMT_Goals::evaluate( $goal, $facts, '2025-05-10' )['status'], 'deadline closer (22 days) → amber (daily recalculation effect)' );
$ok( 'red' === TMMT_Goals::evaluate( $goal, $facts, '2025-05-25' )['status'], '7 days left → red' );
$ok( 'red' === TMMT_Goals::evaluate( $goal, $facts, '2025-06-02' )['status'], 'past the deadline → red' );
$l1 = TMMT_Path_Progress::calculate( 'presentation-mastery', array( $sp( 'Presentation Mastery', 'Ice Breaker', '2025-01-01' ), $sp( 'Presentation Mastery', 'Writing a Speech with Purpose', '2025-01-02' ), $sp( 'Presentation Mastery', 'Introduction to Vocal Variety and Body Language', '2025-01-03' ), $sp( 'Presentation Mastery', 'Evaluation and Feedback - 1', '2025-01-04' ), $sp( 'Presentation Mastery', 'Evaluation and Feedback - 2', '2025-01-05' ) ) );
$ok( 'done' === TMMT_Goals::evaluate( $goal, array( 'progress' => $l1 ) + $facts, '2025-05-25' )['status'] && $l1['levels'][1]['complete'], 'all level 1 projects given → goal done' );
$lvl3 = array( 'target' => '3', 'deadline' => '2025-12-31' ) + $goal;
$e3   = TMMT_Goals::evaluate( $lvl3, $facts, '2025-07-01' );
$ok( $e3['left'] > 5 && '' !== TMMT_Goals::pace_text( $e3 ), 'pace text: ' . TMMT_Goals::pace_text( $e3 ) );
$ok( 'done' === TMMT_Goals::evaluate( array( 'goal_type' => 'first_role', 'target' => 'evaluator' ) + $goal, array( 'roles_held' => array( 'evaluator' ) ) + $facts, '2025-04-01' )['status'], 'first-time role held → done' );
$ok( 'done' === TMMT_Goals::evaluate( array( 'goal_type' => 'speeches', 'target' => '2' ) + $goal, array( 'speech_dates' => array( '2025-02-01', '2025-03-01' ) ) + $facts, '2025-04-01' )['status'], 'N speeches since the goal was set → done' );
$ok( '' === TMMT_Goals::evaluate( array( 'goal_type' => 'contest', 'target' => 'Humorous' ) + $goal, $facts, '2025-04-01' )['status'], 'contest: no automatic status' );

// Status changes: stored, only worse ones recorded; staying amber records nothing; a changed goal starts fresh.
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'PG Member', 'tm_id' => 'pg-m1', 'mentor_tm_id' => 'pg-mentor', 'mentor_name' => 'PG Mentor', 'consent_feedback' => 0 ) );
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'PG Mentor', 'tm_id' => 'pg-mentor' ) );
$g      = TMMT_Goals::save( 'pg-m1', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '1', 'deadline' => '2025-06-01' ) );
$before = count( TMMT_Goals::events() );
$e      = TMMT_Goals::store_status( $g, array( 'status' => 'green', 'left' => 1, 'interval_days' => 50 ) );
$ok( null === $e, 'first status (from nothing) is not an event' );
$g = TMMT_Goals::get( 'pg-m1', 'presentation-mastery' );
$e = TMMT_Goals::store_status( $g, array( 'status' => 'amber', 'left' => 1, 'interval_days' => 20 ) );
$ok( $e && 'green' === $e['from'] && 'amber' === $e['to'] && ! $e['notified'], 'green → amber recorded' );
$g = TMMT_Goals::get( 'pg-m1', 'presentation-mastery' );
$ok( null === TMMT_Goals::store_status( $g, array( 'status' => 'amber', 'left' => 1, 'interval_days' => 18 ) ), 'staying amber records nothing' );
$e = TMMT_Goals::store_status( $g, array( 'status' => 'red', 'left' => 1, 'interval_days' => 5 ) );
$ok( $e && 'red' === $e['to'], 'amber → red recorded again' );
$ok( count( TMMT_Goals::events() ) === $before + 2 && 2 <= count( TMMT_Goals::events( true ) ), 'two pending events' );
$ok( TMMT_Goals::mark_event_notified( $e['id'] ) && ! wp_list_filter( TMMT_Goals::events( true ), array( 'id' => $e['id'] ) ), 'event marked notified' );
$g = TMMT_Goals::save( 'pg-m1', 'presentation-mastery', array( 'goal_type' => 'complete_level', 'target' => '2', 'deadline' => '2025-09-01' ) );
$ok( '' === $g['status'], 'changed goal starts fresh (no status)' );
$ok( is_wp_error( TMMT_Goals::save( 'pg-m1', 'nope', array( 'goal_type' => 'complete_level', 'deadline' => '2025-09-01' ) ) ) && is_wp_error( TMMT_Goals::save( 'pg-m1', 'presentation-mastery', array( 'goal_type' => 'complete_level' ) ) ), 'unknown path / missing deadline refused' );

// ---- 3. Fillers, medians ----------------------------------------------------------------------
$ok( 2.0 === TMMT_Member_Data::median( array( 3, 1, 2 ) ) && 2.5 === TMMT_Member_Data::median( array( 1, 2, 3, 4 ) ) && null === TMMT_Member_Data::median( array() ), 'median (odd, even, empty)' );
$talk = array( 'total' => 6, 'duration' => 240 );
$ok( 1.5 === TMMT_Member_Data::filler_rate( $talk ), '6 fillers in 4:00 = 1.5 per minute' );
$ok( null === TMMT_Member_Data::filler_rate( array( 'total' => 3, 'duration' => 20 ) ) && null === TMMT_Member_Data::filler_rate( array( 'total' => null, 'duration' => 300 ) ), 'no rate without counts or for a talk under 30 s' );
$mk = function ( $i, $date, $kind, $total, $dur, $counts ) {
	return array( 'item_id' => $i, 'meeting_id' => $i, 'date' => $date, 'kind' => $kind, 'tm_id' => 'pg-m1', 'duration' => $dur, 'green' => 300, 'red' => 420, 'counts' => $counts, 'total' => $total, 'word_of_day' => 'bold' );
};
$talks = array(
	$mk( 1, '2025-01-01', 'speech', 6, 360, array( 'so' => 4, 'um' => 2 ) ),
	$mk( 2, '2025-02-01', 'table_topics', 2, 90, array( 'so' => 1, 'like' => 1 ) ),
);
$f = TMMT_Summary_Parts::fillers( $talks, array( 'speech' => 1.0, 'table_topics' => 1.0 ) );
$ok( ! $f['show_chart'] && 'so' === $f['top3'][0], 'chart hidden below 3 talks; top word "so"' );
$talks[] = $mk( 3, '2025-03-01', 'speech', 3, 300, array( 'um' => 3, 'bold' => 2 ) );
$f       = TMMT_Summary_Parts::fillers( $talks, array( 'speech' => 1.0, 'table_topics' => 1.0 ) );
$ok( $f['show_chart'] && 3 === count( $f['series']['so'] ) && ! in_array( 'bold', $f['top3'], true ), 'chart from 3 talks; series per talk; Word of the Day not a filler' );
$ok( false !== strpos( TMMT_Filler_Chart::render( $f ), '<svg' ) && false !== strpos( TMMT_Filler_Chart::render( $f ), 'tmmt-chart-s2' ), 'chart SVG with a Table Topics line' );
$latest = TMMT_Summary_Parts::latest_talk( $talks, array( 'speech' => 1.0, 'table_topics' => 1.0 ) );
$ok( 0.6 === round( $latest['filler']['rate'], 1 ) && 'bold' === $latest['filler']['word_of_day_used'] && 2 === count( $latest['filler']['prev_rates'] ), 'latest talk: rate, Word of the Day used, previous rates' );

// ---- 4. Tips ------------------------------------------------------------------------------------
$res = function ( $topics ) {
	$out = array();
	$id  = 100;
	foreach ( $topics as $t ) {
		$out[ $t ] = array(
			array( 'id' => ++$id, 'topic' => $t, 'title' => "PG $t A", 'link' => 'https://example.org/a', 'note' => '' ),
			array( 'id' => ++$id, 'topic' => $t, 'title' => "PG $t B", 'link' => 'https://example.org/b', 'note' => '4 min' ),
		);
	}
	return $out;
};
$all  = $res( array( 'clarity', 'vocal_variety', 'eye_contact', 'gestures', 'audience_awareness', 'confidence', 'interest', 'pausing', 'filler_words', 'preparation', 'impromptu', 'level_1', 'level_2', 'role_grammarian', 'role_evaluator' ) );
$base = array(
	'today'     => '2025-05-01',
	'resources' => $all,
);
$speech = array( 'kind' => 'speech', 'date' => '2025-04-28', 'item_id' => 1, 'verdict' => 'within', 'filler' => null );
$t      = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => $speech + array( 'evaluator' => array( 'clarity' => 4, 'vocal_variety' => 2, 'eye_contact' => 3 ), 'audience' => array( 'clarity' => 4, 'eye_contact' => 2, 'vocal_variety' => 4 ) ) ) );
$ok( 2 === count( $t['tips'] ) && 'evaluator' === $t['tips'][0]['source'] && 'vocal_variety' === $t['tips'][0]['topic'] && 'audience' === $t['tips'][1]['source'] && 'eye_contact' === $t['tips'][1]['topic'], 'one tip per rating source, never combined' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => $speech + array( 'evaluator' => array( 'vocal_variety' => 2, 'clarity' => 4 ), 'audience' => array( 'vocal_variety' => 3, 'clarity' => 5 ) ) ) );
$ok( 1 === count( $t['tips'] ) && 'both' === $t['tips'][0]['source'] && false !== strpos( TMMT_Recommend_Text::tip( $t['tips'][0] ), 'agree' ), 'same criterion from both → "agree", shown once' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'recent_topics' => array( 'clarity' ), 'latest_talk' => $speech + array( 'evaluator' => array( 'clarity' => 2, 'gestures' => 2 ), 'audience' => array() ) ) );
$ok( 'gestures' === $t['tips'][0]['topic'], 'tie: the topic not sent in the last 2 recaps wins' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'recent_topics' => array( 'vocal_variety' ), 'latest_talk' => $speech + array( 'evaluator' => array( 'vocal_variety' => 1 ), 'audience' => array() ) ) );
$ok( ! wp_list_filter( $t['tips'], array( 'topic' => 'vocal_variety' ) ) && 'level' === $t['tips'][0]['source'], 'topic sent in the last 2 recaps skipped → next signal (level)' );
$t = TMMT_Recommend_Tips::tips( array( 'resources' => array( 'level_1' => $all['level_1'] ) ) + $base + array( 'latest_talk' => $speech + array( 'evaluator' => array( 'gestures' => 1 ), 'audience' => array() ) ) );
$ok( 'level_1' === $t['tips'][0]['topic'], 'topic without resources skipped' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => array( 'verdict' => 'over', 'evaluator' => array(), 'audience' => array() ) + $speech ) );
$ok( 'preparation' === $t['tips'][0]['topic'], 'no ratings, over time → preparation & practice' );
$filler_talk = array( 'kind' => 'table_topics', 'verdict' => 'within', 'filler' => array( 'rate' => 4.0, 'club_median' => 2.0, 'counts' => array( 'like' => 5, 'um' => 1 ), 'prev_rates' => array() ) ) + $speech;
$t           = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => $filler_talk ) );
$ok( 'filler_words' === $t['tips'][0]['topic'] && 'like' === $t['tips'][0]['detail']['top_word'], 'Table Topics, fillers above the club median, mostly "like" → filler words' );
$ok( 'pausing' === TMMT_Recommend_Tips::filler_topic( array( 'um' => 3, 'so' => 1 ) )[0] && 'preparation' === TMMT_Recommend_Tips::filler_topic( array( 'repeat' => 4 ) )[0], 'um → pausing, repeat → preparation' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => array( 'filler' => array( 'prev_rates' => array( 3.0, 3.2, 3.1 ), 'rate' => 1.2 ) + $filler_talk['filler'] ) + $filler_talk ) );
$ok( 'fillers_dropped' === $t['praise'][0]['type'] && 3.1 === $t['praise'][0]['from'] && ! wp_list_filter( $t['tips'], array( 'source' => 'fillers' ) ), 'fillers dropped vs last 3 talks → praise, no filler tip' );
$t = TMMT_Recommend_Tips::tips( $base + array( 'latest_talk' => array( 'verdict' => 'within', 'filler' => null ) + $filler_talk ) );
$ok( 'impromptu' === $t['tips'][0]['topic'], 'Table Topics, nothing else → impromptu speaking' );
$ok( 101 === TMMT_Resources::pick( $all['clarity'], array() )['id'] && 102 === TMMT_Resources::pick( $all['clarity'], array( 101 ) )['id'] && 101 === TMMT_Resources::pick( $all['clarity'], array( 101, 102 ) )['id'], 'resource rotation: first not sent, then the oldest sent' );

// ---- 5. Next role or speech -------------------------------------------------------------------
$slot = function ( $mid, $date, $role ) {
	return array( 'meeting_id' => $mid, 'es_meeting_id' => "pg-$mid", 'date' => $date, 'role' => $role, 'role_type_id' => 1, 'agenda_item_id' => $mid * 10, 'es_role_item_id' => "r$mid$role", 'slot' => 1 );
};
$slots = array( $slot( 1, '2025-05-05', 'grammarian' ), $slot( 1, '2025-05-05', 'timekeeper' ), $slot( 1, '2025-05-05', 'speaker' ), $slot( 1, '2025-05-05', 'evaluator' ), $slot( 1, '2025-05-05', 'tt_master' ), $slot( 1, '2025-05-05', 'ah_counter' ), $slot( 2, '2025-05-19', 'toastmaster' ), $slot( 2, '2025-05-19', 'general_evaluator' ), $slot( 2, '2025-05-19', 'grammarian' ) );
$h     = function ( $date, $role, $mid ) {
	return array( 'date' => $date, 'role' => $role, 'meeting_id' => $mid );
};
$in = array(
	'today'             => '2025-05-01',
	'open_slots'        => $slots,
	'resources'         => $all,
	'has_ice_breaker'   => true,
	'days_since_speech' => 10,
	'speeches'          => 3,
	'attended'          => 10,
	'table_topics'      => 3,
	'role_history'      => array( $h( '2025-03-01', 'timekeeper', 90 ), $h( '2025-04-01', 'grammarian', 91 ) ),
);
$n = TMMT_Recommend::next_step( $in );
$ok( 'repeat_role' === $n['type'] && 'grammarian' === $n['role'] && 'r1grammarian' === $n['slot']['es_role_item_id'] && 'role_grammarian' === $n['topic'] && $n['resource'], 'first time Grammarian → Grammarian again, with slot and role resource' );
$old_first = array( 'today' => '2025-08-01', 'role_history' => array( $h( '2025-03-01', 'timekeeper', 90 ), $h( '2025-04-01', 'grammarian', 91 ) ) ) + $in;
$n         = TMMT_Recommend::next_step( array( 'last_attended' => '2025-07-15' ) + $old_first );
$ok( 'repeat_role' !== $n['type'], 'first time 4 months ago, meetings attended since → no "do it once more"' );
$n = TMMT_Recommend::next_step( array( 'last_attended' => '2025-04-01' ) + $old_first );
$ok( 'repeat_role' === $n['type'], 'first time long ago but no meeting attended since → still "once more"' );
$n = TMMT_Recommend::next_step( array( 'today' => '2025-05-25', 'last_attended' => '2025-05-20' ) + $in );
$ok( 'repeat_role' === $n['type'], 'first time within 60 days → "once more" even with a meeting attended since' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-04-01', 'timekeeper', 91 ) ) ) + $in );
$ok( 'role' === $n['type'] && 'timekeeper' !== $n['role'], 'first time Timekeeper is not repeated' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-03-01', 'grammarian', 90 ), $h( '2025-04-01', 'grammarian', 91 ) ) ) + $in );
$ok( 'role' === $n['type'] && 'timekeeper' === $n['role'] && 'ladder_gap' === $n['reason'], 'after the second time → next role (easiest never held first)' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-02-01', 'timekeeper', 89 ), $h( '2025-03-01', 'ah_counter', 90 ), $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-04-15', 'grammarian', 92 ) ), 'speeches' => 1 ) + $in );
$ok( 'tt_master' === $n['role'], 'ladder: Evaluator gate (2 speeches) not met → Table Topics Master' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-02-01', 'timekeeper', 89 ), $h( '2025-03-01', 'ah_counter', 90 ), $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-04-15', 'grammarian', 92 ) ), 'table_topics' => 0 ) + $in );
$ok( 'evaluator' === $n['role'], 'ladder: TTM gate (2 Table Topics) not met → Evaluator' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-04-15', 'grammarian', 92 ) ), 'role_try' => 'evaluator' ) + $in );
$ok( 'evaluator' === $n['role'] && 'role_to_try' === $n['reason'], 'survey "role to try" first' );
$n = TMMT_Recommend::next_step( array( 'role_history' => array( $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-04-15', 'grammarian', 92 ) ), 'role_avoid' => 'timekeeper' ) + $in );
$ok( 'ah_counter' === $n['role'], 'survey "role to avoid" skipped' );
$ok( ! TMMT_Role_Ladder::ready( 'general_evaluator', array( 'attended' => 9, 'speeches' => 5, 'table_topics' => 5, 'evaluations' => 1, 'distinct_roles' => 6, 'held' => array() ) ) && TMMT_Role_Ladder::ready( 'toastmaster', array( 'attended' => 9, 'speeches' => 5, 'table_topics' => 5, 'evaluations' => 1, 'distinct_roles' => 5, 'held' => array( 'tt_master', 'evaluator' ) ) ), 'gates: GE needs 2 evaluations; Toastmaster needs TTM + Evaluator + 5 roles' );
$every = array( 'role_history' => array( $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-05-05', 'grammarian', 93 ) ), 'meeting_dates' => array( '2025-05-05', '2025-05-19', '2025-06-02', '2025-06-16' ), 'open_slots' => array( array( 'role' => 'timekeeper', 'date' => '2025-05-19', 'meeting_id' => 2 ) + $slots[0] ) ) + $in;
$ok( 'role' === TMMT_Recommend::next_step( array( 'role_every' => 1 ) + $every )['type'], 'every meeting → the next meeting is fine' );
$n = TMMT_Recommend::next_step( array( 'role_every' => 2 ) + $every );
$ok( 'rest' === $n['type'] && 'roles_limit' === $n['reason'], 'every second meeting → not the meeting right after a role' );
$ok( 2 === TMMT_Survey::role_every( array( 'roles_per_month' => '1' ) ) && 1 === TMMT_Survey::role_every( array( 'roles_per_month' => '2' ) ) && 3 === TMMT_Survey::role_every( array( 'role_every' => '3' ) ), 'old "roles per month" answers map to every Nth meeting' );
$new = array( 'has_ice_breaker' => false, 'is_new' => true, 'role_history' => array(), 'speeches' => 0 ) + $in;
$n   = TMMT_Recommend::next_step( $new );
$ok( 'speech' === $n['type'] && 'ice_breaker' === $n['reason'] && 'Ice Breaker' === $n['project']['name'] && 'speaker' === $n['slot']['role'], 'new member: Ice Breaker first' );
$n = TMMT_Recommend::next_step( array( 'open_slots' => array_values( array_filter( $slots, static fn( $s ) => 'speaker' !== $s['role'] ) ) ) + $new );
$ok( 'role' === $n['type'] && in_array( $n['role'], array( 'timekeeper', 'ah_counter' ), true ), 'new member without a speech slot: Timekeeper / Ah-Counter only' );
$n = TMMT_Recommend::next_step( array( 'upcoming_mine' => array( array( 'date' => '2025-05-19', 'role' => 'speaker', 'meeting_id' => 2 ) ) ) + $new );
$ok( 'ice_breaker' !== $n['reason'], 'Ice Breaker already booked → not suggested again' );

// Speech due: the next project's kind decides the slot.
$due = array( 'days_since_speech' => 60, 'role_history' => array( $h( '2025-04-01', 'grammarian', 91 ), $h( '2025-04-15', 'grammarian', 92 ) ) ) + $in;
$pth = function ( $next ) {
	return array( 'id' => 'presentation-mastery', 'progress' => array( 'next' => $next, 'levels' => array() ) );
};
$n = TMMT_Recommend::next_step( array( 'path' => $pth( array( 'level' => 2, 'name' => 'Effective Body Language', 'kind' => 'speech', 'part' => null, 'options' => array() ) ) ) + $due );
$ok( 'speech' === $n['type'] && 'speech_slot' === $n['action'] && 'speaker' === $n['slot']['role'] && 'level_2' === $n['topic'], 'speech due → next project + speech slot' );
$n = TMMT_Recommend::next_step( array( 'path' => $pth( array( 'level' => 1, 'name' => 'Evaluation and Feedback', 'kind' => 'speech_evaluate', 'part' => 2, 'options' => array() ) ) ) + $due );
$ok( 'evaluator_role' === $n['action'] && 'evaluator' === $n['slot']['role'], 'Evaluation and Feedback part 2 → Evaluator role' );
$n = TMMT_Recommend::next_step( array( 'path' => $pth( array( 'level' => 3, 'name' => 'Successful Club Series', 'kind' => 'education', 'part' => null, 'options' => array() ) ) ) + $due );
$ok( 'education_slot' === $n['action'] && empty( $n['slot']['es_role_item_id'] ) && false !== strpos( TMMT_Recommend_Text::next_step( $n ), 'education slot' ), 'education series → "ask the VPE for an education slot"' );
$n = TMMT_Recommend::next_step( array( 'path' => $pth( array( 'level' => 2, 'name' => 'Introduction to Toastmasters Mentoring', 'kind' => 'outside', 'part' => null, 'options' => array() ) ) ) + $due );
$ok( 'talk_to_mentor' === $n['action'] && null === $n['slot'], 'outside-the-meeting project → talk to mentor, no slot' );
$n = TMMT_Recommend::next_step( array( 'pace_days' => null ) + $due );
$ok( 'role' === $n['type'], '"when I\'m ready" → no speech pushed' );

// ---- 6. Sync: past meetings completed, level derived, imported speeches count -------------------
$sync = TMMT_Sync::meetings(
	array(
		array(
			'es_meeting_id' => 'pg-1',
			'date'          => '2020-03-02',
			'items'         => array(
				array( 'role' => 'Speaker', 'es_role_item_id' => 'pg-s', 'slot' => 1, 'tm_id' => 'pg-m1', 'person_name' => 'PG Member', 'speech_title' => 'Me', 'path_name' => 'Presentation Mastery', 'project' => 'Icebreaker' ),
				array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'pg-t', 'slot' => 1, 'tm_id' => 'pg-m1', 'person_name' => 'PG Member' ),
				array( 'role' => 'Timekeeper Report', 'es_role_item_id' => 'pg-t', 'slot' => 1, 'tm_id' => 'pg-m1', 'person_name' => 'PG Member' ),
			),
			'attendance'    => array( array( 'tm_id' => 'pg-m1', 'answer' => 'yes', 'attended' => true ) ),
		),
		array(
			'es_meeting_id' => 'pg-2',
			'date'          => '2019-05-06',
			'source'        => 'imported',
			'items'         => array( array( 'role' => 'Speaker', 'es_role_item_id' => 'pg-i', 'slot' => 1, 'tm_id' => 'pg-m1', 'person_name' => 'PG Member', 'path_name' => 'Presentation Mastery', 'project' => 'Writing a Speech with Purpose' ) ),
		),
	)
);
$m1 = TMMT_Meetings::get( $sync[0]['meeting_id'], false );
$ok( 'completed' === $m1['status'], 'past live meeting from the sync is stored as completed' );
$lv = $wpdb->get_var( $wpdb->prepare( 'SELECT level FROM ' . tmmt_table( 'agenda_items' ) . ' WHERE meeting_id = %d AND project <> ""', $sync[1]['meeting_id'] ) ); // phpcs:ignore
$ok( '1' === (string) $lv, 'imported speech without level gets level 1 from the structure' );
$s1 = TMMT_Summary::get( 'pg-m1' );
$ok( $s1 && 2 === $s1['speeches_total'] && 'presentation-mastery' === $s1['default_path'] && 1 === $s1['roles']['timekeeper']['count'], 'sync rebuilt the summary: 2 speeches (1 imported), Timekeeper once (intro + report = one role)' );
$p1 = TMMT_Summary::get( 'pg-m1', 'presentation-mastery' );
$ok( $p1 && 'Introduction to Vocal Variety and Body Language' === $p1['progress']['next']['name'] && 2 === count( $p1['speeches'] ), 'progress counts imported speeches; next project' );
$ok( $p1['goal'] && 'complete_level' === $p1['goal']['goal_type'] && in_array( $p1['goal']['status'], array( 'red', 'amber', 'green' ), true ), 'goal status calculated in the summary: ' . $p1['goal']['status'] );
$ok( 1 === $s1['meetings_attended'] && ! $s1['is_new'], 'attendance counted; member with 2 speeches and an Ice Breaker is not new' );

// ---- 7. Personal link, forgot link, take_role flag ---------------------------------------------
// A made-up IP of our own, so the wrong-code counter starts at 0 and nothing real is blocked.
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
delete_transient( 'tmmt_lk_' . md5( '203.0.113.77' ) );
$code = TMMT_Personal_Link::generate_code();
$ok( 1 === preg_match( '/^[A-Za-z0-9]{14}$/', $code ), '14-character code' );
$c1 = TMMT_Personal_Link::regenerate( 'pg-m1' );
$ok( 'pg-m1' === TMMT_Personal_Link::lookup( $c1 )['tm_id'], 'lookup finds the member' );
$flip = preg_replace_callback( '/[A-Za-z]/', static fn( $m ) => ctype_upper( $m[0] ) ? strtolower( $m[0] ) : strtoupper( $m[0] ), $c1, 1 );
$ok( $flip === $c1 || is_wp_error( TMMT_Personal_Link::lookup( $flip ) ), 'code is case-sensitive' );
$c2 = TMMT_Personal_Link::regenerate( 'pg-m1' );
$ok( is_wp_error( TMMT_Personal_Link::lookup( $c1 ) ) && 'pg-m1' === TMMT_Personal_Link::lookup( $c2 )['tm_id'], 'new link: the old one no longer works' );
delete_transient( 'tmmt_lk_' . md5( '203.0.113.77' ) );
for ( $i = 0; $i < TMMT_Personal_Link::MAX_BAD_LOOKUPS; $i++ ) {
	TMMT_Personal_Link::lookup( 'AAAAAAAAAAAAA' . $i );
}
$ok( 'tmmt_rate_limited' === TMMT_Personal_Link::lookup( $c2 )->get_error_code(), 'after 10 wrong codes the IP is blocked (even for a good code)' );
delete_transient( 'tmmt_lk_' . md5( '203.0.113.77' ) );
$sent = TMMT_Personal_Link::send_new( 'pg-m1' );
$q    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . tmmt_table( 'email_queue' ) . ' WHERE id = %d', $sent['queue_id'] ), ARRAY_A ); // phpcs:ignore
$ok( $q && 'personal_link' === $q['type'] && false !== strpos( $q['body'], 'older links no longer work' ) && false !== strpos( $q['body'], esc_url( $sent['url'] ) ), 'Send new personal link queues the e-mail with the new link' );
// Pretty permalinks: the code is a path segment (…/progress/CODE/); plain ones keep ?k=CODE.
$code = (string) $wpdb->get_var( "SELECT link_code FROM " . tmmt_table( 'members' ) . " WHERE tm_id = 'pg-m1'" ); // phpcs:ignore
$ok( get_option( 'permalink_structure' ) ? 1 === preg_match( '#/' . $code . '/$#', $sent['url'] ) : false !== strpos( $sent['url'], 'k=' . $code ), 'personal link format: ' . $sent['url'] );
delete_transient( 'tmmt_lk_' . md5( '203.0.113.77' ) );
$wpdb->update( tmmt_table( 'members' ), array( 'es_username' => 'pguser' ), array( 'tm_id' => 'pg-m1' ) );
$rt = tmmt_table( 'requests' );
$_SERVER['REMOTE_ADDR'] = '203.0.113.78';
foreach ( array( 'pguser', 'pg-nobody' ) as $u ) {
	delete_transient( 'tmmt_fl_h_' . md5( $u ) );
	delete_transient( 'tmmt_fl_d_' . md5( $u . current_time( 'Y-m-d' ) ) );
}
delete_transient( 'tmmt_fl_i_' . md5( '203.0.113.78' . current_time( 'Y-m-d' ) ) );
// The site-wide daily cap counts test runs too: keep the real count and put it back afterwards.
$forgot_count = get_option( 'tmmt_forgot_count' );
delete_option( 'tmmt_forgot_count' );
$ok( false === TMMT_Personal_Link::forgot( 'PGUser' ), 'forgot link: known member without the flag → no request' );
$ok( true === TMMT_Personal_Link::forgot( 'pg-nobody' ), 'forgot link: unknown username → request for the club manager to resolve' );
$ok( false === TMMT_Personal_Link::forgot( 'pg-nobody' ), 'forgot link: second request within the hour ignored' );
$wpdb->query( "DELETE FROM $rt WHERE type = 'forgot_link' AND payload LIKE '%pg-nobody%'" ); // phpcs:ignore
false === $forgot_count ? delete_option( 'tmmt_forgot_count' ) : update_option( 'tmmt_forgot_count', $forgot_count, false );
$ok( is_wp_error( TMMT_Requests::create( 'take_role', 'pg-m1', array( 'es_meeting_id' => 'x', 'es_role_item_id' => '1', 'slot' => 1 ) ) ), 'take_role request refused without the take_role flag' );

// ---- 8. Recommendation from the database, daily job --------------------------------------------
TMMT_Resources::save( array( 'topic' => 'level_1', 'title' => 'PG level one', 'link' => 'https://example.org/l1', 'note' => '3 min' ) );
TMMT_Summary::flush_cache();
$s1 = TMMT_Summary::rebuild( 'pg-m1' );
$ok( isset( $s1['recommendation']['next']['type'] ) && is_array( $s1['recommendation']['tips'] ), 'recommendation stored in the summary (' . $s1['recommendation']['next']['type'] . '/' . $s1['recommendation']['next']['reason'] . ')' );
TMMT_Summary::record_sent( 'pg-m1', array( 'clarity' ), array( 101 ) );
$ok( array( array( 'clarity' ) ) === TMMT_Summary::get( 'pg-m1' )['sent']['topics'], 'record_sent logs the recap topics' );
TMMT_Summary::rebuild( 'pg-m1' );
$ok( array( 101 ) === TMMT_Summary::get( 'pg-m1' )['sent']['resources'], 'sent log survives a rebuild' );
// The daily recalculation moved from the tick to the daily cron job (TMMT_Cron).
$wpdb->delete( tmmt_table( 'member_summary' ), array( 'tm_id' => 'pg-m1' ) );
TMMT_Summary::daily();
$ok( null !== TMMT_Summary::get( 'pg-m1' ) && in_array( array( 'TMMT_Summary', 'daily' ), TMMT_Cron::jobs(), true ), 'the daily job recalculates every member' );

$cleanup();
$ok( ! $wpdb->get_var( 'SELECT COUNT(*) FROM ' . tmmt_table( 'members' ) . " WHERE tm_id LIKE 'pg-%'" ), 'cleaned up' ); // phpcs:ignore
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
