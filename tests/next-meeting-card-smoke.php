<?php
/**
 * Smoke test for [tm_next_meeting_card], run with:
 *   docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/next-meeting-card-smoke.php
 * Creates a meeting 3 days ahead, checks the card HTML and the .ics, then deletes it.
 */

$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};

$date = wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS );
$m    = TMMT_Meetings::create(
	array(
		'date'  => $date,
		'time'  => '17:45',
		'theme' => 'Smoke, test; theme',
	)
);
$ok( ! is_wp_error( $m ), 'meeting created' );
$id = $m['id'];

$html = do_shortcode( '[tm_next_meeting_card address="Grynbodgatan 20, Malmö" button_text="Visit" button_url="/visit" note="Free for guests"]' );
$ok( false !== strpos( $html, wp_date( 'l j F', strtotime( $date ) ) ), 'card shows the date' );
$ok( false !== strpos( $html, 'Doors open 17:45' ), 'card shows doors time' );
$ok( false !== strpos( $html, 'Theme: Smoke, test; theme' ), 'card shows theme' );
$ok( false !== strpos( $html, 'google.com/maps/search' ), 'address links to a map' );
$ok( false !== strpos( $html, 'tm_ics=' . $id ), 'card links to the ics' );
$ok( false !== strpos( $html, 'tmmt-next-btn' ), 'button is shown with text and url' );
$ok( false === strpos( do_shortcode( '[tm_next_meeting_card button_text="Visit"]' ), 'tmmt-next-btn' ), 'no button without a url' );

TMMT_Meetings::delete( $id );
$ok( '' === do_shortcode( '[tm_next_meeting_card]' ) || false === strpos( do_shortcode( '[tm_next_meeting_card]' ), $date ), 'no card for a deleted meeting' );

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
