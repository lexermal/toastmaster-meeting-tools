<?php
/**
 * Demo data for the OPDS report feed: a complete meeting dated today, as if it had just finished,
 * with every role filled, timings, Ah-Counter counts, four speech evaluations and General Evaluator
 * notes. Run with:
 *   docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-demo.php
 * Replaces the meeting an earlier run created (and the opds-smoke.php meetings kept with TMMT_KEEP=1).
 */

TMMT_Auth::set_password( 'club2026' );

foreach ( TMMT_Meetings::list_meetings( array( 'limit' => 200 ) ) as $old ) {
	if ( in_array( $old['theme'], array( 'Courage to Change', 'Risk & "quotes"' ), true ) ) {
		TMMT_Meetings::delete( $old['id'] );
	}
}

$m   = TMMT_Meetings::create(
	array(
		'date'        => current_time( 'Y-m-d' ),
		'time'        => '18:00',
		'theme'       => 'Courage to Change',
		'word_of_day' => 'venture',
		'template'    => 'standard',
	)
);
$mid = $m['id'];

$people = array(
	'Meet and Greet'                         => 'Sofia Lind',
	"President's Introduction"               => 'Johan Persson',
	'Toastmaster'                            => 'Maria Karlsson',
	'General Evaluator Introduction'         => 'Lars Berg',
	'Timekeeper Introduction'                => 'Nils Andersson',
	'Grammarian and Ah-Counter Introduction' => 'Emma Svensson',
	'Speaker 1'                              => 'Anna Lindqvist',
	'Speaker 2'                              => 'David Kowalski',
	'Speaker 3'                              => 'Fatima Rahimi',
	'Speaker 4'                              => 'Oskar Wikström',
	'Table Topics Master'                    => 'Ingrid Holm',
	'Evaluator 1'                            => 'Karin Mattsson',
	'Evaluator 2'                            => 'Peter Johansson',
	'Evaluator 3'                            => 'Elin Sandberg',
	'Evaluator 4'                            => 'Mats Nyberg',
	'Grammarian and Ah-Counter Report'       => 'Emma Svensson',
	'Timekeeper Report'                      => 'Nils Andersson',
	'General Evaluator'                      => 'Lars Berg',
);
$speeches = array(
	'Speaker 1' => array( 'My First Marathon', 'icebreaker' ),
	'Speaker 2' => array( 'Why We Fear Change', 'standard' ),
	'Speaker 3' => array( 'Three Lessons from Lisbon', 'standard' ),
	'Speaker 4' => array( 'Leading Without a Title', 'long' ),
);
$by = array();
foreach ( TMMT_Meetings::items( $mid ) as $i ) {
	$by[ $i['label'] ] = $i;
	$data              = array();
	if ( isset( $people[ $i['label'] ] ) ) {
		$data['person_name'] = $people[ $i['label'] ];
	}
	if ( isset( $speeches[ $i['label'] ] ) ) {
		$data['speech_title']    = $speeches[ $i['label'] ][0];
		$data['speech_category'] = $speeches[ $i['label'] ][1];
	}
	if ( $data ) {
		TMMT_Meetings::update_item( $i['id'], $data );
	}
}

// Table topic speakers, added on the day by the timekeeper (one guest: timed, not rated).
$tt_role = TMMT_Roles::find_by_name( 'Table Topic Speaker' );
$after   = $by['Table Topics Master']['id'];
foreach ( array( array( 'Henrik Dahl', false ), array( 'Lena Forsberg', false ), array( 'Tom Baker', true ), array( 'Sara Viklund', false ) ) as $tt ) {
	$added = TMMT_Meetings::add_item(
		$mid,
		array(
			'role_type_id'  => $tt_role['id'],
			'person_name'   => $tt[0],
			'is_adhoc'      => 1,
			'is_guest'      => $tt[1] ? 1 : 0,
			'after_item_id' => $after,
		)
	);
	$after = $added['id'];
}

// Timings in seconds, by person and label; a few over or under on purpose.
$agenda   = TMMT_Meetings::items( $mid );
$durations = array(
	"President's Introduction"               => 515,
	'Toastmaster'                            => 228,
	'General Evaluator Introduction'         => 84,
	'Grammarian and Ah-Counter Introduction' => 131,
	'Speaker 1'                              => 312,
	'Speaker 2'                              => 401,
	'Speaker 3'                              => 252,
	'Speaker 4'                              => 641,
	'Break'                                  => 585,
	'Henrik Dahl'                            => 97,
	'Lena Forsberg'                          => 24,
	'Tom Baker'                              => 141,
	'Sara Viklund'                           => 118,
	'Evaluator 1'                            => 162,
	'Evaluator 2'                            => 171,
	'Evaluator 3'                            => 199,
	'Evaluator 4'                            => 148,
	'Grammarian and Ah-Counter Report'       => 167,
);
foreach ( $agenda as $i ) {
	$key = isset( $durations[ $i['person_name'] ] ) ? $i['person_name'] : $i['label'];
	if ( isset( $durations[ $key ] ) ) {
		TMMT_Results::record_timing( $i['id'], $durations[ $key ] );
	}
}

// Ah-Counter: every rated speaking slot before the Ah-Counter report.
$fillers = array(
	'Johan Persson'   => array( array( 'um' => 3, 'so' => 2 ), '', '' ),
	'Maria Karlsson'  => array( array( 'ah' => 1, 'and' => 4, 'venture' => 2 ), 'warm welcome, "let\'s venture into the unknown"', '' ),
	'Lars Berg'       => array( array( 'um' => 1 ), '', '' ),
	'Emma Svensson'   => array( array(), '', '' ),
	'Anna Lindqvist'  => array( array( 'um' => 6, 'like' => 3, 'so' => 2, 'venture' => 1 ), '"the last kilometre was the first one I ran for myself"', '"very much unique" → "unique"' ),
	'David Kowalski'  => array( array( 'ah' => 2, 'you know' => 5, 'well' => 1 ), 'strong opening question', '"you know" at the start of most sentences' ),
	'Fatima Rahimi'   => array( array( 'er' => 1, 'venture' => 3 ), 'vivid pictures: "the tram groaned up the hill"', '' ),
	'Oskar Wikström'  => array( array( 'so' => 7, 'and' => 5, 'um' => 2 ), '', 'long sentences joined with "and so"' ),
	'Ingrid Holm'     => array( array( 'um' => 2 ), '', '' ),
	'Henrik Dahl'     => array( array( 'um' => 4, 'like' => 2 ), '', '' ),
	'Lena Forsberg'   => array( array( 'ah' => 1 ), 'short and sharp answer', '' ),
	'Sara Viklund'    => array( array( 'like' => 3, 'so' => 1, 'venture' => 1 ), '', '' ),
	'Karin Mattsson'  => array( array( 'um' => 2 ), '', '' ),
	'Peter Johansson' => array( array( 'and' => 3, 'so' => 2 ), '', '' ),
	'Elin Sandberg'   => array( array( 'er' => 2, 'repeat' => 1 ), '', 'repeated "I think" three times in a row' ),
	'Mats Nyberg'     => array( array(), 'clear structure: one praise, one tip, one praise', '' ),
);
$cut = count( $agenda );
foreach ( $agenda as $n => $i ) {
	if ( preg_match( '/ah-counter/i', $i['label'] ) ) {
		$cut = $n;
	}
}
foreach ( array_slice( $agenda, 0, $cut ) as $i ) {
	if ( isset( $fillers[ $i['person_name'] ] ) && $i['red_sec'] > 0 && ! $i['is_guest'] ) {
		list( $counts, $expr, $improve ) = $fillers[ $i['person_name'] ];
		TMMT_Results::save_filler_counts(
			array(
				'meeting_id'     => $mid,
				'agenda_item_id' => $i['id'],
				'person_name'    => $i['person_name'],
				'counts'         => $counts,
				'expressions'    => $expr,
				'to_improve'     => $improve,
			)
		);
	}
}

// Speech evaluations, in the text format the Speech Evaluator tool saves (speech-evaluator.js asText()).
$levels = array(
	'Clarity'            => array( 'Spoken language is clear and is easily understood', 'Excels at communicating using the spoken word' ),
	'Vocal Variety'      => array( 'Uses tone, speed, and volume as tools', 'Excels at using tone, speed, and volume as tools' ),
	'Eye Contact'        => array( 'Effectively uses eye contact to engage audience', 'Uses eye contact to gauge audience reaction and response' ),
	'Gestures'           => array( 'Uses physical gestures effectively', 'Uses physical gestures as a tool to enhance speech' ),
	'Audience Awareness' => array( 'Demonstrates awareness of audience engagement and needs', 'Is fully aware of audience engagement/needs and responds effectively' ),
	'Comfort Level'      => array( 'Appears comfortable with the audience', 'Appears fully at ease with the audience' ),
	'Interest'           => array( 'Engages audience with interesting, well-constructed content', 'Engages audience with highly compelling, well-constructed content' ),
);
$evals = array(
	'Speaker 1' => array(
		'Karin Mattsson',
		array( 'Clarity' => array( 1, 'Every word reached the back row.' ), 'Vocal Variety' => array( 0, 'Speed up in the race part to match the excitement.' ), 'Eye Contact' => array( 0, '' ), 'Gestures' => array( 0, 'Hands stayed in pockets in the opening.' ), 'Comfort Level' => array( 1, 'Remarkably calm for an Ice Breaker!' ), 'Interest' => array( 1, 'The kilometre-by-kilometre structure kept us hooked.' ) ),
		'Leave your notes on the chair and trust your story.',
	),
	'Speaker 2' => array(
		'Peter Johansson',
		array( 'Clarity' => array( 0, '' ), 'Vocal Variety' => array( 1, 'The pause after "what if it works?" was powerful.' ), 'Eye Contact' => array( 0, 'Looked mostly at the left side of the room.' ), 'Audience Awareness' => array( 1, 'The show of hands drew everyone in.' ), 'Interest' => array( 0, 'Middle part had three examples where one would do.' ) ),
		'Cut to one example in the middle and give it more detail.',
	),
	'Speaker 3' => array(
		'Elin Sandberg',
		array( 'Clarity' => array( 1, '' ), 'Gestures' => array( 1, 'Showing the steep street with your arm made it real.' ), 'Eye Contact' => array( 1, '' ), 'Comfort Level' => array( 0, 'Rushed the ending.' ), 'Interest' => array( 1, 'Three clear lessons, easy to remember.' ) ),
		'Slow down for the last lesson and end on a pause.',
	),
	'Speaker 4' => array(
		'Mats Nyberg',
		array( 'Clarity' => array( 0, 'Some sentences were too long to follow.' ), 'Vocal Variety' => array( 1, '' ), 'Audience Awareness' => array( 0, '' ), 'Comfort Level' => array( 1, 'You owned the stage.' ), 'Interest' => array( 1, 'The story about the night shift was the highlight.' ) ),
		'Split long sentences in two; let the stories breathe.',
	),
);
foreach ( $evals as $label => $e ) {
	$speech = $by[ $label ];
	$lines  = array( 'Speech title: ' . $speeches[ $label ][0] );
	foreach ( $e[1] as $title => $r ) {
		$head    = $title . ': ' . ( $r[0] ? 'Excels' : 'Accomplished' ) . ' (' . $levels[ $title ][ $r[0] ] . ')';
		$lines[] = '' !== $r[1] ? $head . "\n" . $r[1] : $head;
	}
	$lines[] = "Try this next time:\n" . $e[2];
	$token   = 'demo-' . $speech['id'];
	TMMT_Results::claim_speech_evaluation(
		array(
			'meeting_id'     => $mid,
			'agenda_item_id' => $speech['id'],
			'token'          => $token,
		)
	);
	TMMT_Results::save_speech_evaluation(
		array(
			'meeting_id'     => $mid,
			'agenda_item_id' => $speech['id'],
			'giver_name'     => $e[0],
			'token'          => $token,
			'body'           => implode( "\n\n", $lines ),
		)
	);
}

// General Evaluator notes. "Break" is left empty on purpose to show the "No notes" page.
$ge = array(
	'setup'       => array( '', 'Room ready 10 minutes early, timing lights tested. Agendas were missing on two tables.' ),
	'meet_greet'  => array( 'Sofia Lind', 'Every guest was greeted by name at the door. Lovely!' ),
	'opening'     => array( 'Johan Persson', 'Energetic welcome, explained the club well for the three guests. Ran 30 seconds long.' ),
	'toastmaster' => array( 'Maria Karlsson', 'Great theme tie-ins between speakers. Introduce the evaluators a bit more.' ),
	'tt_master'   => array( 'Ingrid Holm', 'Fun questions about first times. Picked a guest last, which was a kind touch.' ),
	'ah_counter'  => array( 'Emma Svensson', 'Accurate counts, nice that you highlighted the best expressions too.' ),
	'grammarian'  => array( 'Emma Svensson', '"Venture" got 7 uses, a good word choice for the theme.' ),
	'timer'       => array( 'Nils Andersson', 'Clear report. Mention the guest results without a verdict, as you did.' ),
	'closing'     => array( '', 'Ended 4 minutes late, mostly from the opening and the second speech.' ),
	'overall'     => array( '', 'A warm, well-run meeting. Biggest win: the speakers. Next time: keep the agenda tighter.' ),
);
foreach ( $ge as $topic => $n ) {
	TMMT_Results::save_ge_notes(
		array(
			'meeting_id'  => $mid,
			'topic'       => $topic,
			'person_name' => $n[0],
			'body'        => $n[1],
			'stars'       => 3 + strlen( $topic ) % 3,
		)
	);
}
$ev_notes = array(
	'Evaluator 1' => 'Specific praise, very encouraging for an Ice Breaker.',
	'Evaluator 2' => 'Good structure. One more concrete tip would help.',
	'Evaluator 3' => 'Over time by 19 seconds; content was excellent.',
	'Evaluator 4' => 'Short and to the point.',
);
foreach ( $ev_notes as $label => $text ) {
	TMMT_Results::save_ge_notes(
		array(
			'meeting_id'     => $mid,
			'topic'          => 'evaluator',
			'agenda_item_id' => $by[ $label ]['id'],
			'person_name'    => $by[ $label ]['person_name'],
			'body'           => $text,
			'stars'          => 3 + (int) substr( $label, -1 ) % 3,
		)
	);
}

echo "Demo meeting $mid created for " . current_time( 'Y-m-d' ) . "\n";
