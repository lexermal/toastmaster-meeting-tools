/**
 * Browser check of the member progress page ([tm_progress] on /progress/) at phone width: the personal
 * link opens it (and a replaced link fails), the path dropdown, change goal, the survey pre-filled on the
 * second visit, the mentor view ("not shared" without consent, mentor changes the mentee's goal) and the
 * forgot-link form (same answer for known and unknown usernames). Also: no request leaves the site, no
 * horizontal scroll. Creates made-up members and meetings (tm_id / es_meeting_id "pg-e...") via WP-CLI in
 * Docker and deletes them again.
 *   node tests/progress-e2e.mjs [baseUrl] [screenshotDir]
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
foreach ( $wpdb->get_col( "SELECT id FROM " . tmmt_table( 'meetings' ) . " WHERE es_meeting_id LIKE 'pg-e%'" ) as $id ) { TMMT_Meetings::delete( (int) $id ); }
foreach ( array( 'members', 'goals', 'survey_answers', 'busy_periods', 'member_summary', 'email_queue', 'feedback' ) as $t ) { $wpdb->query( "DELETE FROM " . tmmt_table( $t ) . " WHERE tm_id LIKE 'pg-e%'" ); }
$wpdb->query( "DELETE FROM " . tmmt_table( 'requests' ) . " WHERE type = 'forgot_link' AND payload LIKE '%pg-e%'" );
foreach ( array( 'pge1user', 'pg-e-nobody' ) as $u ) { delete_transient( 'tmmt_fl_h_' . md5( $u ) ); }`;

// Two members: pg-e1 (speeches in two paths, one evaluated speech, no feedback consent) and pg-e2, the mentor.
const setup = `${ cleanup }
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'Pia Progress', 'tm_id' => 'pg-e1', 'es_username' => 'pge1user', 'mentor_tm_id' => 'pg-e2', 'mentor_name' => 'Max Mentor', 'consent_feedback' => 0 ) );
$wpdb->insert( tmmt_table( 'members' ), array( 'name' => 'Max Mentor', 'tm_id' => 'pg-e2' ) );
$sp = function ( $item, $path, $project, $title ) { return array( 'role' => 'Speaker', 'es_role_item_id' => $item, 'slot' => 1, 'tm_id' => 'pg-e1', 'person_name' => 'Pia Progress', 'speech_title' => $title, 'path_name' => $path, 'project' => $project ); };
$res = TMMT_Sync::meetings( array(
	array( 'es_meeting_id' => 'pg-e-old', 'date' => '2021-03-01', 'source' => 'imported', 'items' => array( $sp( 'pg-e-a', 'Dynamic Leadership', 'Icebreaker', 'Hello' ) ) ),
	array( 'es_meeting_id' => 'pg-e-live', 'date' => '2026-10-05', 'items' => array( $sp( 'pg-e-b', 'Presentation Mastery', 'Writing a Speech with Purpose', 'Purpose' ) ) ),
) );
$m = TMMT_Meetings::get( $res[1]['meeting_id'] );
$item = current( array_filter( $m['agenda'], static fn( $i ) => 'pg-e1' === $i['tm_id'] ) );
$wpdb->insert( tmmt_table( 'feedback' ), array( 'meeting_id' => $m['id'], 'agenda_item_id' => $item['id'], 'person_name' => 'Pia Progress', 'tm_id' => 'pg-e1', 'kind' => 'evaluation', 'giver_name' => 'Eve', 'about' => 'Speech evaluation', 'went_well' => '', 'potential' => '', 'body' => 'Secret evaluation text', 'ratings' => wp_json_encode( array( 'criteria' => array( 'clarity' => 4, 'vocal_variety' => 2 ), 'tip' => 'Pause more' ) ), 'created_at' => current_time( 'mysql' ) ) );
foreach ( array( 'Loved the story', 'Clear message', 'Great start' ) as $i => $note ) {
	$wpdb->insert( tmmt_table( 'feedback' ), array( 'meeting_id' => $m['id'], 'agenda_item_id' => $item['id'], 'person_name' => 'Pia Progress', 'tm_id' => 'pg-e1', 'kind' => 'audience', 'giver_name' => '', 'about' => '', 'went_well' => $note, 'potential' => '', 'body' => '', 'ratings' => wp_json_encode( array( 'criteria' => array( 'clarity' => 3 + $i % 2 ) ) ), 'created_at' => current_time( 'mysql' ) ) );
}
if ( ! get_page_by_path( 'progress' ) ) { wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'progress', 'post_title' => 'My progress', 'post_content' => '[tm_progress]' ) ); }
TMMT_Summary::rebuild( 'pg-e1' ); TMMT_Summary::rebuild( 'pg-e2' );
echo wp_json_encode( array( TMMT_Personal_Link::regenerate( 'pg-e1' ), TMMT_Personal_Link::regenerate( 'pg-e2' ) ) );`;

const [ memberCode, mentorCode ] = JSON.parse( wp( setup ) );
ok( memberCode.length === 14 && mentorCode.length === 14, 'test members and links created' );

const browser = await chromium.launch();
const newPage = async () => {
	const ctx = await browser.newContext( { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true } );
	const page = await ctx.newPage();
	page.errors = [];
	page.outside = [];
	page.on( 'pageerror', ( e ) => page.errors.push( e.message ) );
	page.on( 'request', ( r ) => ! r.url().startsWith( BASE ) && ! r.url().startsWith( 'blob:' + BASE ) && ! r.url().startsWith( 'data:' ) && page.outside.push( r.url() ) );
	return page;
};
const noScroll = async ( page, what ) => {
	const w = await page.evaluate( () => document.documentElement.scrollWidth );
	ok( w <= 390, `${ what }: no horizontal scroll (${ w })` );
};

try {
	// Member: personal link → cookie, clean address bar.
	const page = await newPage();
	await page.goto( `${ BASE }/progress/?k=${ memberCode }` );
	ok( ! page.url().includes( 'k=' ), 'personal link moved into a cookie (no code in the address bar)' );
	ok( await page.getByRole( 'heading', { name: 'Hi Pia!' } ).isVisible(), 'personal link opens the page' );
	ok( await page.getByRole( 'heading', { name: 'Goal – Presentation Mastery' } ).isVisible(), 'default path = the one with the latest speech' );
	await page.screenshot( { path: `${ SHOTS }/progress-member.png`, fullPage: true } );
	await noScroll( page, 'member page' );

	// Path dropdown.
	await page.getByLabel( 'Path', { exact: true } ).selectOption( 'dynamic-leadership' );
	await page.waitForURL( /path=dynamic-leadership/ );
	ok( await page.getByRole( 'heading', { name: 'Goal – Dynamic Leadership' } ).isVisible(), 'path dropdown switches to Dynamic Leadership (&path=)' );
	ok( await page.getByText( 'Hello', { exact: true } ).isVisible(), 'imported speech listed in its path' );

	// Change goal.
	await page.getByText( 'Set a goal' ).click();
	await page.locator( '#tmmt-goal-me-type' ).selectOption( 'complete_level' );
	await page.locator( '#tmmt-goal-me-level' ).selectOption( '2' );
	await page.locator( '#tmmt-goal-me-deadline' ).fill( '2027-06-30' );
	await page.locator( '#tmmt-goal-me-notes' ).fill( 'Present at work without notes' );
	ok( ! ( await page.locator( '#tmmt-goal-me-count' ).isVisible() ), 'goal form shows only the target field of the chosen type' );
	await page.getByRole( 'button', { name: 'Save goal' } ).click();
	await page.getByText( 'Saved.' ).waitFor();
	ok( await page.getByText( 'Complete Level 2' ).isVisible() && page.url().includes( 'path=dynamic-leadership' ), 'goal saved for the selected path' );

	// Survey: pre-filled from the goal, then again with the new answers.
	await page.getByRole( 'link', { name: 'Redo survey for this path' } ).click();
	ok( ( await page.locator( '#tmmt-survey-goal-level' ).inputValue() ) === '2' && ( await page.locator( '#tmmt-survey-goal-notes' ).inputValue() ) === 'Present at work without notes', 'survey pre-filled with the goal' );
	ok( ! ( await page.getByLabel( 'Which path are you on?' ).count() ), '"Which path are you on?" not asked once there are speeches' );
	await page.locator( '#tmmt-freq' ).selectOption( 'month' );
	await page.locator( '#tmmt-try' ).selectOption( 'evaluator' );
	await page.locator( '#tmmt-rpm' ).selectOption( '2' );
	await page.screenshot( { path: `${ SHOTS }/progress-survey.png`, fullPage: true } );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await page.getByText( 'Saved.' ).waitFor();
	await page.getByRole( 'link', { name: 'Redo survey for this path' } ).click();
	ok( ( await page.locator( '#tmmt-freq' ).inputValue() ) === 'month' && ( await page.locator( '#tmmt-try' ).inputValue() ) === 'evaluator' && ( await page.locator( '#tmmt-rpm' ).inputValue() ) === '2', 'survey pre-filled with the last answers on the second visit' );
	await page.getByRole( 'link', { name: '← Back to your progress' } ).click();

	// Own page shows the evaluation (own feedback is always shown).
	await page.getByLabel( 'Path', { exact: true } ).selectOption( 'presentation-mastery' );
	await page.waitForURL( /path=presentation-mastery/ );
	ok( await page.getByText( 'Pause more' ).isVisible() && await page.locator( '.tmmt-ratings' ).count() > 0, 'own speech: stars side by side and the evaluator\'s tip' );
	ok( page.errors.length === 0, 'member page: no JS errors ' + page.errors.join( ' | ' ) );
	ok( page.outside.length === 0, 'member page: no request leaves the site ' + page.outside.join( ' ' ) );

	// Mentor view.
	const mentor = await newPage();
	await mentor.goto( `${ BASE }/progress/?k=${ mentorCode }` );
	const card = mentor.locator( '.tmmt-mentee' );
	ok( await card.count() === 1, 'mentor sees one mentee card' );
	await card.locator( 'summary' ).first().click();
	ok( await card.getByText( 'Not shared' ).first().isVisible() && ! ( await card.getByText( 'Pause more' ).count() ) && ! ( await card.locator( '.tmmt-ratings' ).count() ), 'mentor without consent: "Not shared", no stars or tip' );
	ok( await mentor.getByLabel( 'E-mails about my mentees' ).isVisible(), 'mentor setting "e-mails about my mentees" shown' );
	await card.getByText( /^(Set a goal|Change goal)$/ ).click();
	await card.locator( '#tmmt-goal-pg-e1-type' ).selectOption( 'speeches' );
	await card.locator( '#tmmt-goal-pg-e1-count' ).fill( '4' );
	await card.locator( '#tmmt-goal-pg-e1-deadline' ).fill( '2027-03-31' );
	await mentor.screenshot( { path: `${ SHOTS }/progress-mentor.png`, fullPage: true } );
	await noScroll( mentor, 'mentor page' );
	await card.getByRole( 'button', { name: 'Save goal' } ).click();
	await mentor.getByText( 'Saved.' ).waitFor();
	const goal = JSON.parse( wp( `echo wp_json_encode( TMMT_Goals::get( 'pg-e1', 'presentation-mastery' ) );` ) );
	ok( goal && goal.goal_type === 'speeches' && goal.target === '4' && goal.set_by === 'mentor', 'mentor changed the mentee\'s goal (set by mentor)' );

	// Consent on → the mentor sees the feedback.
	await page.goto( `${ BASE }/progress/` );
	await page.getByLabel( 'My mentor may see the feedback I get for my speeches' ).check();
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await page.getByText( 'Saved.' ).waitFor();
	await mentor.goto( `${ BASE }/progress/?mpath[pg-e1]=presentation-mastery` );
	ok( await mentor.locator( '.tmmt-mentee' ).getByText( 'Pause more' ).isVisible(), 'with consent the mentor sees the evaluation' );

	// Replaced link fails.
	wp( `TMMT_Personal_Link::regenerate( 'pg-e1' );` );
	const stranger = await newPage();
	await stranger.goto( `${ BASE }/progress/?k=${ memberCode }` );
	ok( await stranger.getByText( 'This link doesn\'t work (any more)' ).isVisible(), 'replaced link no longer works' );
	await page.goto( `${ BASE }/progress/` );
	ok( ! ( await page.getByRole( 'heading', { name: 'Hi Pia!' } ).count() ), 'the cookie of the old link stops working too' );

	// Forgot link: same answer for a known and an unknown username.
	await stranger.getByLabel( 'Your easy-Speak username' ).fill( 'pge1user' );
	await stranger.getByRole( 'button', { name: 'Send me my link' } ).click();
	const known = await stranger.locator( '.tmmt-notice' ).innerText();
	await stranger.screenshot( { path: `${ SHOTS }/progress-forgot.png`, fullPage: true } );
	const other = await newPage();
	await other.goto( `${ BASE }/progress/` );
	await other.getByLabel( 'Your easy-Speak username' ).fill( 'pg-e-nobody' );
	await other.getByRole( 'button', { name: 'Send me my link' } ).click();
	const unknown = await other.locator( '.tmmt-notice' ).innerText();
	ok( known === unknown && known.includes( 'within a few minutes' ), 'forgot link: same answer for known and unknown usernames' );
	ok( mentor.errors.length === 0 && stranger.errors.length === 0, 'no JS errors' );
} finally {
	await browser.close();
	wp( cleanup );
}
console.log( fails ? `\n${ fails } FAILED` : '\nALL PASSED' );
process.exit( fails ? 1 : 0 );
