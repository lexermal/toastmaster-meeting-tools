/**
 * Browser check for step 5: the "Yes, take this role" page (?tmmt_take=CODE) at phone width with all three
 * club manager results (assigned / taken / failed, simulated by reporting the request like the bridge does),
 * the local "already taken" check, single use and a bad code; and the section links: the "#" button copies
 * the link and shows "Link copied", a #hash opens the collapsed section around its target.
 * Creates a made-up member and meeting (tm_id / es_meeting_id "tr-e...") and a page "tr-e-anchors" via
 * WP-CLI in Docker and deletes them again.
 *   node tests/take-role-e2e.mjs [baseUrl] [screenshotDir]
 */
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import fs from 'node:fs';

const pwPath = process.env.PLAYWRIGHT || '/home/mmoobil2/code/toastmaster-club-api/node_modules/playwright/index.mjs';
const { chromium } = await import( pwPath );
const BASE = process.argv[ 2 ] || 'http://localhost:8087';
const SHOTS = process.argv[ 3 ] || './screenshots';
const ROOT = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
fs.mkdirSync( SHOTS, { recursive: true } );

let fails = 0;
const ok = ( cond, msg ) => {
	console.log( ( cond ? 'PASS ' : 'FAIL ' ) + msg );
	if ( ! cond ) {
		fails++;
	}
};
const wp = ( code ) => execFileSync( 'docker', [ 'compose', 'run', '--rm', '-T', 'cli', 'wp', 'eval', code ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();

const cleanup = `global $wpdb; wp_set_current_user(1);
foreach ( $wpdb->get_col( "SELECT id FROM " . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'tr-e%'" ) as $id ) { TMMT_Meetings::delete( (int) $id ); }
foreach ( array( 'members', 'requests', 'member_summary' ) as $t ) { $wpdb->query( "DELETE FROM " . tmmt_table( $t ) . " WHERE tm_id LIKE 'tr-e%'" ); }
update_option( 'tmmt_take_codes', array_filter( (array) get_option( 'tmmt_take_codes', array() ), static fn( $c ) => 0 !== strpos( $c['tm_id'], 'tr-e' ) ), false );
$p = get_page_by_path( 'tr-e-anchors' ); if ( $p ) { wp_delete_post( $p->ID, true ); }`;

// One member with the take_role flag, one upcoming meeting with open Timekeeper, Grammarian and Speaker
// slots, one code per scenario. The meeting goes on a day without any meeting: a new synced meeting takes
// over a hand-made one on the same day, and the cleanup would then delete it.
const setup = `${ cleanup }
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'Tara Role', 'tm_id' => 'tr-e1', 'feature_flags' => wp_json_encode( array( 'take_role' ) ) ) );
$days = 2;
do { $date = wp_date( 'Y-m-d', time() + $days++ * DAY_IN_SECONDS ); } while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . tmmt_table( 'meetings' ) . " WHERE meeting_date = %s", $date ) ) );
$res = TMMT_Sync::meetings( array( array( 'es_meeting_id' => 'tr-e-m', 'date' => $date, 'time' => '17:45', 'items' => array(
	array( 'role' => 'Timekeeper Introduction', 'es_role_item_id' => 'tr1', 'slot' => 1 ),
	array( 'role' => 'Grammarian and Ah-Counter Introduction', 'es_role_item_id' => 'tr2', 'slot' => 1 ),
	array( 'role' => 'Speaker', 'es_role_item_id' => 'tr3', 'slot' => 1 ),
) ) ) );
$m = $res[0]['meeting_id'];
$slot = function ( $role, $item ) use ( $m, $date ) { return array( 'meeting_id' => $m, 'es_meeting_id' => 'tr-e-m', 'date' => $date, 'role' => $role, 'es_role_item_id' => $item, 'slot' => 1 ); };
$codes = array();
foreach ( array( 'assigned', 'taken', 'failed' ) as $k ) { $codes[ $k ] = TMMT_Take_Role::create( 'tr-e1', $slot( 'timekeeper', 'tr1' ) ); }
$codes['local'] = TMMT_Take_Role::create( 'tr-e1', $slot( 'grammarian', 'tr2' ) );
$codes['speech'] = TMMT_Take_Role::create( 'tr-e1', $slot( 'speaker', 'tr3' ) );
$codes['meeting'] = $m;
wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'tr-e-anchors', 'post_title' => 'Anchor test', 'post_content' => '<!-- wp:heading -->
<h2 class="wp-block-heading">Vocal variety</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>' . str_repeat( 'Filler text to make the page long. ', 120 ) . '</p>
<!-- /wp:paragraph -->

<!-- wp:details -->
<details class="wp-block-details"><summary>Eye contact</summary><!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading">Look at one person</h3>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Hidden until opened.</p>
<!-- /wp:paragraph --></details>
<!-- /wp:details -->' ) );
echo wp_json_encode( $codes );`;

const codes = JSON.parse( wp( setup ) );
ok( codes.assigned && codes.taken && codes.failed && codes.local, 'member, meeting, codes and the anchor page created' );
// Like the bridge: report the request of a code.
const report = ( code, status, result ) => wp( `$c = TMMT_Take_Role::get( '${ code }' ); $r = TMMT_Requests::get( 'code', $c['request'] ); wp_set_current_user( 1 ); $out = wp_get_ability( 'tm-meeting-tools/report-request' )->execute( array( 'id' => $r['id'], 'status' => '${ status }', 'result' => json_decode( '${ JSON.stringify( result ) }', true ) ) ); echo is_wp_error( $out ) ? 'error' : 'ok';` );

const browser = await chromium.launch();
const phone = async () => {
	const ctx = await browser.newContext( { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true } );
	const page = await ctx.newPage();
	page.errors = [];
	page.on( 'pageerror', ( e ) => page.errors.push( e.message ) );
	return page;
};
const take = ( code ) => `${ BASE }/?tmmt_take=${ code }`;
const card = ( page ) => page.locator( '#card' );

try {
	// Assigned.
	const page = await phone();
	await page.goto( take( codes.assigned ) );
	ok( await page.getByRole( 'heading', { name: /Timekeeper on / } ).isVisible() && await page.getByRole( 'button', { name: 'Yes, book it' } ).isVisible(), 'open slot: role, date and "Yes, book it"' );
	await page.screenshot( { path: `${ SHOTS }/take-role-open.png` } );
	const w = await page.evaluate( () => document.documentElement.scrollWidth );
	ok( w <= 390, `no horizontal scroll (${ w })` );
	await page.getByRole( 'button', { name: 'Yes, book it' } ).click();
	await page.waitForLoadState();
	ok( await page.getByRole( 'heading', { name: 'Booking your role…' } ).isVisible(), 'after confirming: "Booking your role…"' );
	await page.screenshot( { path: `${ SHOTS }/take-role-pending.png` } );
	ok( 'ok' === report( codes.assigned, 'done', { status: 'assigned' } ), 'bridge reports assigned' );
	await page.getByRole( 'heading', { name: 'Done!' } ).waitFor( { timeout: 15000 } );
	ok( ( await card( page ).textContent() ).includes( "You're Timekeeper on" ), 'polling shows "Done! You\'re Timekeeper on …"' );
	await page.screenshot( { path: `${ SHOTS }/take-role-assigned.png` } );
	await page.goto( take( codes.assigned ) );
	ok( await page.getByRole( 'heading', { name: 'Done!' } ).isVisible() && ! await page.getByRole( 'button', { name: 'Yes, book it' } ).count(), 'opening the used link again: result, no second booking' );
	const n = wp( `global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM " . tmmt_table( 'requests' ) . " WHERE tm_id = 'tr-e1'" );` );
	ok( '1' === n, 'one request for the code' );

	// Taken (the bridge found someone in the slot).
	await page.goto( take( codes.taken ) );
	await page.getByRole( 'button', { name: 'Yes, book it' } ).click();
	await page.waitForLoadState();
	report( codes.taken, 'done', { status: 'taken', holder: 'Someone E.' } );
	await page.getByRole( 'heading', { name: 'Sorry, this role was just taken' } ).waitFor( { timeout: 15000 } );
	const es = await page.getByRole( 'link', { name: 'Open the meeting on easy-Speak' } ).getAttribute( 'href' );
	ok( es === 'https://tmclub.eu/view_meeting.php?t=tr-e-m', 'taken: "Pick another one" + easy-Speak sign-up page of the meeting' );
	await page.screenshot( { path: `${ SHOTS }/take-role-taken.png` } );

	// Failed.
	await page.goto( take( codes.failed ) );
	await page.getByRole( 'button', { name: 'Yes, book it' } ).click();
	await page.waitForLoadState();
	report( codes.failed, 'failed', { status: 'failed', error: 'test' } );
	await page.getByRole( 'heading', { name: "That didn't work" } ).waitFor( { timeout: 15000 } );
	ok( ( await card( page ).textContent() ).includes( 'Please sign up on easy-Speak' ), 'failed: "That didn\'t work. Please sign up on easy-Speak" + link' );
	await page.screenshot( { path: `${ SHOTS }/take-role-failed.png` } );

	// A speech slot: same flow, and the member learns the title and description come later.
	await page.goto( take( codes.speech ) );
	ok( await page.getByRole( 'heading', { name: /Speaker on / } ).isVisible() && ( await card( page ).textContent() ).includes( 'title and description later in easy-Speak' ), 'speech slot: "Speaker on …", title and description later' );
	await page.screenshot( { path: `${ SHOTS }/take-role-speech-open.png` } );
	await page.getByRole( 'button', { name: 'Yes, book it' } ).click();
	await page.waitForLoadState();
	report( codes.speech, 'done', { status: 'assigned' } );
	await page.getByRole( 'heading', { name: 'Done!' } ).waitFor( { timeout: 15000 } );
	ok( ( await card( page ).textContent() ).includes( 'speech title and description in easy-Speak' ) && await page.getByRole( 'link', { name: 'Open the meeting on easy-Speak' } ).isVisible(), 'speech booked: fill in the details in easy-Speak + link' );
	await page.screenshot( { path: `${ SHOTS }/take-role-speech-done.png` } );

	// Taken locally: the synced meeting already has someone in the slot, nothing goes to the bridge.
	wp( `global $wpdb; $wpdb->query( "UPDATE " . tmmt_table( 'agenda_items' ) . " SET tm_id = 'x', person_name = 'Other P.' WHERE meeting_id = ${ codes.meeting } AND es_role_item_id = 'tr2'" );` );
	await page.goto( take( codes.local ) );
	ok( await page.getByRole( 'heading', { name: 'Sorry, this role was just taken' } ).isVisible() && ! await page.getByRole( 'button', { name: 'Yes, book it' } ).count(), 'slot taken in the synced meeting: message right away, no booking button' );

	await page.goto( take( 'nonsense' ) );
	ok( await page.getByRole( 'heading', { name: "This link doesn't work" } ).isVisible(), 'unknown code: "This link doesn\'t work"' );
	ok( ! page.errors.length, 'no JavaScript errors: ' + page.errors.join( '; ' ) );

	// Dark mode keeps the text readable.
	const dark = await browser.newContext( { viewport: { width: 390, height: 844 }, colorScheme: 'dark' } );
	const dp = await dark.newPage();
	await dp.goto( take( codes.assigned ) );
	const bg = await dp.evaluate( () => getComputedStyle( document.body ).backgroundColor );
	ok( bg === 'rgb(18, 20, 23)', 'dark mode background (' + bg + ')' );
	await dp.screenshot( { path: `${ SHOTS }/take-role-dark.png` } );

	// ---- Section links ----
	const desk = await browser.newContext( { viewport: { width: 1200, height: 800 } } );
	await desk.grantPermissions( [ 'clipboard-read', 'clipboard-write' ], { origin: BASE } );
	const ap = await desk.newPage();
	ap.errors = [];
	ap.on( 'pageerror', ( e ) => ap.errors.push( e.message ) );
	await ap.goto( `${ BASE }/tr-e-anchors/` );
	const h2 = ap.locator( 'h2#vocal-variety' );
	ok( await h2.count() === 1, 'heading has its saved id #vocal-variety' );
	const btn = h2.locator( '.tmmt-anchor' );
	const op = async ( loc ) => Number( await loc.evaluate( ( e ) => getComputedStyle( e ).opacity ) );
	ok( await op( btn ) === 0, 'desktop: "#" hidden until hover' );
	await h2.hover();
	await ap.waitForTimeout( 300 );
	ok( await op( btn ) > 0.5, 'desktop: "#" shown on hover' );
	await btn.click();
	ok( await h2.locator( '.tmmt-anchor-msg' ).textContent() === 'Link copied', '"Link copied" shown' );
	const clip = await ap.evaluate( () => navigator.clipboard.readText() );
	ok( clip === `${ BASE }/tr-e-anchors/#vocal-variety`, 'clipboard holds the section link: ' + clip );
	await ap.screenshot( { path: `${ SHOTS }/anchors-copied.png`, clip: { x: 0, y: 0, width: 1200, height: 400 } } );
	const det = ap.locator( 'details#eye-contact' );
	await det.locator( 'summary .tmmt-anchor' ).click( { force: true } );
	ok( ! await det.evaluate( ( d ) => d.open ), '"#" in a section title copies without opening the section' );
	ok( ( await ap.evaluate( () => navigator.clipboard.readText() ) ).endsWith( '#eye-contact' ), 'section link copied' );

	await ap.goto( `${ BASE }/tr-e-anchors/#look-at-one-person` );
	await ap.waitForTimeout( 500 );
	ok( await det.evaluate( ( d ) => d.open ), 'link to a heading inside a collapsed section opens it' );
	const top = await ap.locator( '#look-at-one-person' ).evaluate( ( e ) => e.getBoundingClientRect().top );
	ok( top >= 0 && top < 800, 'and scrolls there (' + Math.round( top ) + ' px from the top)' );
	ok( ! ap.errors.length, 'no JavaScript errors on the anchor page: ' + ap.errors.join( '; ' ) );

	const mp = await phone();
	await mp.goto( `${ BASE }/tr-e-anchors/` );
	const mop = await op( mp.locator( 'h2#vocal-variety .tmmt-anchor' ) );
	ok( mop > 0 && mop < 0.6, 'phone: "#" faintly visible (' + mop + ')' );
	await mp.screenshot( { path: `${ SHOTS }/anchors-phone.png` } );
} finally {
	await browser.close();
	wp( cleanup );
}

console.log( fails ? `\n${ fails } FAILED` : '\nALL PASSED' );
process.exit( fails ? 1 : 0 );
