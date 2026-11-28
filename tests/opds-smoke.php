<?php
/**
 * Smoke test for the OPDS report feed, run with:
 *   docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-smoke.php
 * Creates a meeting dated today with people and results, checks feed, EPUBs, versions and auth
 * through rest_do_request(), then deletes the meeting. TMMT_KEEP=1 keeps it (to try the feed in a reader).
 */

$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};
$get = function ( $path, $password = 'club2026' ) {
	unset( $_SERVER['PHP_AUTH_PW'] );
	if ( null !== $password ) {
		$_SERVER['PHP_AUTH_PW'] = $password;
	}
	return rest_do_request( new WP_REST_Request( 'GET', $path ) );
};
$epub_files = function ( $bytes ) {
	$path = wp_tempnam( 'opds-test' );
	file_put_contents( $path, $bytes );
	$zip = new ZipArchive();
	$zip->open( $path );
	$out = array(
		'first'  => $zip->getNameIndex( 0 ),
		'stored' => ZipArchive::CM_STORE === $zip->statIndex( 0 )['comp_method'],
		'files'  => array(),
	);
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$out['files'][ $zip->getNameIndex( $i ) ] = $zip->getFromIndex( $i );
	}
	$zip->close();
	unlink( $path );
	return $out;
};

TMMT_Auth::set_password( 'club2026' );
// Each run tries one wrong password; reset the OPDS rate limit so repeated runs do not lock themselves out.
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%tmmt\\_rl\\_opds\\_%'" );

$m = TMMT_Meetings::create(
	array(
		'date'        => current_time( 'Y-m-d' ),
		'theme'       => 'Risk & <Reward> "quotes"',
		'word_of_day' => 'brave',
		'template'    => 'standard',
	)
);
$mid    = $m['id'];
$people = array(
	'Toastmaster'                      => 'Tina T.',
	'Speaker 1'                        => 'Åsa Ö.',
	'Speaker 2'                        => 'Viktor J.',
	'Evaluator 1'                      => 'Eva E.',
	'Evaluator 2'                      => 'Erik E.',
	'Grammarian and Ah-Counter Report' => 'Greta G.',
	'Timekeeper Report'                => 'Tom T.',
	'General Evaluator'                => 'Gus G.',
);
$by = array();
foreach ( TMMT_Meetings::items( $mid ) as $i ) {
	$by[ $i['label'] ] = $i;
	if ( isset( $people[ $i['label'] ] ) ) {
		TMMT_Meetings::update_item( $i['id'], array( 'person_name' => $people[ $i['label'] ] ) );
	}
}
TMMT_Meetings::update_item( $by['Speaker 1']['id'], array( 'speech_title' => 'Fear & me' ) );

TMMT_Results::record_timing( $by['Speaker 1']['id'], 400 );
TMMT_Results::record_timing( $by['Speaker 2']['id'], 500 );
TMMT_Results::save_filler_counts(
	array(
		'meeting_id'     => $mid,
		'agenda_item_id' => $by['Speaker 1']['id'],
		'person_name'    => 'Åsa Ö.',
		'counts'         => array(
			'um'    => 4,
			'so'    => 2,
			'like'  => 1,
			'brave' => 2,
		),
		'expressions'    => "a bold & brave move\nsecond line",
	)
);
TMMT_Results::save_ge_notes(
	array(
		'meeting_id'  => $mid,
		'topic'       => 'timer',
		'person_name' => 'Tom T.',
		'body'        => 'Clear report & on time',
	)
);
TMMT_Results::save_ge_notes(
	array(
		'meeting_id'     => $mid,
		'topic'          => 'evaluator',
		'agenda_item_id' => $by['Evaluator 2']['id'],
		'person_name'    => 'Erik E.',
		'body'           => 'Good sandwich',
	)
);
TMMT_Results::claim_speech_evaluation(
	array(
		'meeting_id'     => $mid,
		'agenda_item_id' => $by['Speaker 1']['id'],
		'token'          => 'opds-test',
	)
);
TMMT_Results::save_speech_evaluation(
	array(
		'meeting_id'     => $mid,
		'agenda_item_id' => $by['Speaker 1']['id'],
		'giver_name'     => 'Eva E.',
		'token'          => 'opds-test',
		'body'           => "Speech title: Fear & me\n\nClarity: Accomplished (Spoken language is clear)\nVery clear \x01opening\n\nTry this next time:\nPause more",
	)
);

// Auth.
$r = $get( '/tm/v1/opds', null );
$ok( 401 === $r->get_status() && false !== strpos( (string) $r->get_headers()['WWW-Authenticate'], 'Basic' ), 'no password: 401 with WWW-Authenticate' );
$r = $get( '/tm/v1/opds', 'wrong' );
$ok( 401 === $r->get_status(), 'wrong password: 401' );

// Feed: today's meeting by default, only the report roles.
// Another meeting may also be dated today (e.g. one kept with TMMT_KEEP=1): then only check the
// default feed is a meeting of today, and read this test's meeting through its own feed.
$def = simplexml_load_string( $get( '/tm/v1/opds' )->get_data() );
$def_id = $def ? (int) preg_replace( '/\D/', '', (string) $def->id ) : 0;
$r   = $get( '/tm/v1/opds/meeting/' . $mid );
$xml = simplexml_load_string( $r->get_data() );
$ok( 200 === $r->get_status() && false !== strpos( $r->get_headers()['Content-Type'], 'profile=opds-catalog;kind=acquisition' ), 'feed 200 with OPDS content type' );
$ok( $def_id && TMMT_Meetings::get( $def_id, false )['date'] === current_time( 'Y-m-d' ), 'default feed is today\'s meeting' );
$titles  = array();
$authors = array();
$links   = array();
foreach ( $xml->entry as $e ) {
	$titles[]  = (string) $e->title;
	$authors[] = (string) $e->author->name;
	$links[]  = (string) $e->link['href'];
}
$ok( array( 'Timing report', 'Ah-Counter report', 'Speech evaluation for Åsa Ö.', 'Speech evaluation for Viktor J.', 'General Evaluator report' ) === $titles, 'entries are the 4 report roles: ' . implode( ' | ', $titles ) );
$ok( array( 'Tom T.', 'Greta G.', 'Eva E.', 'Erik E.', 'Gus G.' ) === $authors, 'authors are the role holders: ' . implode( ' | ', $authors ) );
$ok( false === strpos( $r->get_data(), '<summary>' ), 'entries have no summary' );
$ok( count( $links ) === count( array_filter( $links, static fn( $l ) => preg_match( '#/epub/\d+/\d+/\d{4}-\d\d-\d\d_[a-z0-9-]+_v\d{14}\.epub$#', $l ) ) ), 'acquisition links are versioned .epub' );
$path_of = static fn( $url ) => '/' . preg_replace( '#^.*/wp-json/#', '', $url );

// EPUBs.
$texts = array();
foreach ( $links as $n => $l ) {
	$r     = $get( $path_of( $l ) );
	$z     = $epub_files( $r->get_data() );
	$valid = true;
	$all   = '';
	foreach ( $z['files'] as $name => $content ) {
		if ( preg_match( '/\.(xhtml|opf|ncx|xml)$/', $name ) ) {
			$d      = new DOMDocument();
			$valid  = $valid && @$d->loadXML( $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$all   .= ' ' . ( $d->textContent ?? '' );
		}
	}
	$texts[ $titles[ $n ] ] = $all;
	$ok( 200 === $r->get_status() && 'application/epub+zip' === $r->get_headers()['Content-Type'], $titles[ $n ] . ': EPUB 200' );
	$ok( 'mimetype' === $z['first'] && $z['stored'] && 'application/epub+zip' === $z['files']['mimetype'], $titles[ $n ] . ': mimetype first and stored' );
	$ok( isset( $z['files']['META-INF/container.xml'], $z['files']['OEBPS/content.opf'], $z['files']['OEBPS/nav.xhtml'], $z['files']['OEBPS/toc.ncx'], $z['files']['OEBPS/style.css'] ), $titles[ $n ] . ': container, opf, nav, ncx, css' );
	$ok( $valid, $titles[ $n ] . ': every XML file parses' );
}
$ok( false !== strpos( $texts['Timing report'], 'Within time (6:40)' ) && false !== strpos( $texts['Timing report'], 'Over time (8:20)' ), 'timer book has the verdicts' );
$ok( false !== strpos( $texts['Ah-Counter report'], '4x um, 2x so' ) && false !== strpos( $texts['Ah-Counter report'], 'a bold & brave move' ) && false !== strpos( $texts['Ah-Counter report'], 'Used 2 times' ), 'grammarian book: top two, notes escaped, word of the day' );
$ok( false !== strpos( $texts['Speech evaluation for Åsa Ö.'], 'Very clear opening' ) && false !== strpos( $texts['Speech evaluation for Åsa Ö.'], 'Pause more' ), 'speech evaluator 1 book has the evaluation (control char removed)' );
$ok( false !== strpos( $texts['Speech evaluation for Viktor J.'], 'Nothing recorded yet' ), 'speech evaluator 2 without evaluation: nothing recorded yet' );
$ok( false !== strpos( $texts['General Evaluator report'], 'Clear report & on time' ) && false !== strpos( $texts['General Evaluator report'], 'Good sandwich' ), 'GE book has the notes' );

// Versions: a new timing changes only the timekeeper's book; an old link redirects.
TMMT_Results::record_timing( $by['Speaker 2']['id'], 380 );
$xml2   = simplexml_load_string( $get( '/tm/v1/opds/meeting/' . $mid )->get_data() );
$links2 = array();
foreach ( $xml2->entry as $e ) {
	$links2[] = (string) $e->link['href'];
}
$ok( $links2[0] !== $links[0], 'new timing: timekeeper book gets a new version' );
$ok( array_slice( $links2, 1 ) === array_slice( $links, 1 ), 'new timing: other books keep their version' );
$r = $get( $path_of( $links[0] ) );
$ok( 302 === $r->get_status() && $r->get_headers()['Location'] === $links2[0], 'old timekeeper link redirects to the new version' );
$r = $get( '/tm/v1/epub/' . $mid . '/' . $by['Toastmaster']['id'] . '/x.epub' );
$ok( 404 === $r->get_status(), 'non-report role: 404' );

if ( getenv( 'TMMT_KEEP' ) ) {
	echo "Kept meeting $mid\n";
} else {
	TMMT_Meetings::delete( $mid );
}
echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
