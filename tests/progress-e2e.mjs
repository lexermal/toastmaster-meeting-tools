/**
 * Browser check of the member progress page ([tm_progress] on /progress/) at phone width: the personal
 * link …/progress/CODE/ opens it without a cookie (two links side by side in one browser; old ?k= links
 * work; a replaced link fails), tabs, the path dropdown, change goal, the survey (pre-filled, earliest
 * deadline in the browser and on the server, no legacy paths, Cancel), feedback per meeting, the mentor
 * view ("not shared" without consent, mentor changes the mentee's goal) and the forgot-link form (same answer for known and unknown usernames). Also: no request leaves the site, no
 * horizontal scroll. Creates made-up members and meetings (tm_id / es_meeting_id "pg-e...") via WP-CLI in
 * Docker and deletes them again.
 *   node tests/progress-e2e.mjs [baseUrl] [screenshotDir]
 */
import { readFileSync } from 'node:fs';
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
foreach ( array( 'members', 'goals', 'survey_answers', 'member_summary', 'email_queue', 'feedback' ) as $t ) { $wpdb->query( "DELETE FROM " . tmmt_table( $t ) . " WHERE tm_id LIKE 'pg-e%'" ); }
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
	// Member: the code stays in the address (…/progress/CODE/), no cookie.
	const page = await newPage();
	const memberUrl = `${ BASE }/progress/${ memberCode }/`;
	await page.goto( memberUrl );
	ok( page.url().includes( memberCode ), 'personal link: the code stays in the address' );
	ok( ! ( await page.context().cookies() ).some( ( c ) => c.name.startsWith( 'tmmt' ) ), 'personal link: no cookie set' );
	ok( await page.getByRole( 'heading', { name: 'Progress overview' } ).isVisible(), 'personal link opens the page' );
	ok( ! ( await page.locator( '.tmmt-person' ).count() ) && ! ( await page.getByText( 'Busy periods' ).count() ), 'no who-is-who cards, no busy periods' );
	ok( ( await page.getByLabel( 'Pathways path' ).locator( 'option' ).count() ) === 2, 'path dropdown lists only the member\'s paths' );
	ok( ( await page.locator( '.tmmt-path-form select' ).inputValue() ) === 'presentation-mastery', 'default path = the one with the latest speech' );
	ok( ! ( await page.getByRole( 'navigation', { name: 'Progress page sections' } ).count() ) && await page.getByRole( 'button', { name: 'Settings' } ).isVisible() && ( await page.getByRole( 'heading', { name: 'Progress overview' } ).count() ) === 1, 'one page: one heading with the settings gear, no tabs' );
	await page.screenshot( { path: `${ SHOTS }/progress-member.png`, fullPage: true } );
	await noScroll( page, 'member page' );

	// Old ?k= links keep working and keep the code too.
	const old = await newPage();
	await old.goto( `${ BASE }/progress/?k=${ memberCode }` );
	ok( await old.getByRole( 'heading', { name: 'Progress overview' } ).isVisible() && old.url().includes( memberCode ), 'old ?k= link still works' );

	// Path dropdown (visible on the overview).
	await page.getByLabel( 'Pathways path' ).selectOption( 'dynamic-leadership' );
	await page.waitForURL( /path=dynamic-leadership/ );
	ok( page.url().includes( memberCode ) && ( await page.locator( '.tmmt-path-form select' ).inputValue() ) === 'dynamic-leadership', 'path dropdown switches to Dynamic Leadership (&path=), code kept' );

	// Change goal.
	ok( ! ( await page.getByRole( 'heading', { name: 'Speeches in this path' } ).count() ), 'no "Speeches in this path" card' );
	await page.getByRole( 'button', { name: 'Set a goal' } ).click();
	await page.locator( '#tmmt-goal-me-type' ).selectOption( 'complete_level' );
	await page.locator( '#tmmt-goal-me-level' ).selectOption( '2' );
	ok( ( await page.locator( '#tmmt-goal-me-deadline' ).getAttribute( 'min' ) ) > new Date().toISOString().slice( 0, 10 ), 'deadline has an earliest date (min)' );
	await page.locator( '#tmmt-goal-me-deadline' ).fill( '2027-06-30' );
	await page.locator( '#tmmt-goal-me-notes' ).fill( 'Present at work without notes' );
	ok( ! ( await page.locator( '#tmmt-goal-me-count' ).isVisible() ), 'goal form shows only the target field of the chosen type' );
	await page.getByRole( 'button', { name: 'Save goal' } ).click();
	await page.getByText( 'Saved.' ).waitFor();
	ok( await page.getByRole( 'heading', { name: /^Goal: Complete Level 2 \(by / } ).isVisible() && page.url().includes( 'path=dynamic-leadership' ), 'goal saved for the selected path' );
	ok( ! ( await page.getByRole( 'heading', { name: 'Your next step' } ).count() ) && await page.locator( '.tmmt-todo li' ).first().isVisible(), 'recommendations are in the goal card, no next step card' );
	ok( ! ( await page.getByText( 'Your wishes' ).count() ) && ! ( await page.getByRole( 'link', { name: 'Redo the survey' } ).count() ), 'no "Your wishes" section' );
	const goalCard = page.locator( '[id^="tmmt-goal-pg"]' ).first();
	ok( await goalCard.locator( '.tmmt-lvl-track' ).isVisible(), 'level bar in the goal card' );
	await goalCard.getByText( 'Show progress details' ).click();
	ok( await goalCard.getByRole( 'heading', { name: 'Level 5' } ).isVisible(), '"Show progress details" lists all levels' );

	// Survey (opened from e-mail links): pre-filled, earliest date follows the goal, server refuses a too early date.
	const surveyUrl = `${ memberUrl }?survey=dynamic-leadership&path=dynamic-leadership`;
	await page.goto( surveyUrl );
	ok( await page.getByRole( 'heading', { name: 'My goals and wishes' } ).isVisible(), 'survey heading "My goals and wishes"' );
	ok( ( await page.locator( '#tmmt-survey-goal-level' ).inputValue() ) === '2' && ( await page.locator( '#tmmt-survey-goal-notes' ).inputValue() ) === 'Present at work without notes', 'survey pre-filled with the goal' );
	ok( ! ( await page.getByLabel( 'Which path are you on?' ).count() ), '"Which path are you on?" not asked once there are speeches' );
	ok( ! ( await page.getByRole( 'link', { name: /Back/ } ).count() ) && await page.getByRole( 'link', { name: 'Cancel' } ).isVisible(), 'no back link, Cancel at the end' );
	const minOf = () => page.locator( '#tmmt-survey-goal-deadline' ).getAttribute( 'min' );
	await page.locator( '#tmmt-survey-goal-type' ).selectOption( 'speeches' );
	await page.locator( '#tmmt-survey-goal-count' ).fill( '10' );
	const day = ( n ) => new Date( Date.parse( new Date().toISOString().slice( 0, 10 ) + 'T12:00:00Z' ) + n * 864e5 ).toISOString().slice( 0, 10 );
	ok( ( await minOf() ) === day( 140 ) && ( await page.locator( '#tmmt-survey-goal-earliest' ).innerText() ).includes( 'because meetings happen every 2 weeks' ), '10 speeches: earliest date 20 weeks away, note updated live' );
	await page.locator( '#tmmt-survey-goal-deadline' ).fill( day( 30 ) );
	// Skip the browser's own min check to reach the server's.
	await page.locator( 'form.tmmt-survey' ).evaluate( ( f ) => ( f.noValidate = true ) );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await page.locator( '.tmmt-notice-error' ).waitFor();
	ok( ( await page.locator( '.tmmt-notice-error' ).innerText() ).includes( 'The earliest date to reach this goal is' ), 'server refuses a deadline before the earliest date' );
	await page.locator( '#tmmt-survey-goal-type' ).selectOption( 'complete_level' );
	await page.locator( '#tmmt-survey-goal-level' ).selectOption( '2' );
	await page.locator( '#tmmt-survey-goal-deadline' ).fill( '2027-06-30' );
	await page.locator( '#tmmt-freq' ).selectOption( 'month' );
	await page.locator( '#tmmt-try' ).selectOption( 'evaluator' );
	await page.locator( '#tmmt-rpm' ).selectOption( '2' );
	await page.screenshot( { path: `${ SHOTS }/progress-survey.png`, fullPage: true } );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await page.getByText( 'Saved.' ).waitFor();
	ok( await page.getByRole( 'heading', { name: 'Progress overview' } ).isVisible(), 'back on the overview' );
	await page.goto( surveyUrl );
	ok( ( await page.locator( '#tmmt-freq' ).inputValue() ) === 'month' && ( await page.locator( '#tmmt-try' ).inputValue() ) === 'evaluator' && ( await page.locator( '#tmmt-rpm' ).inputValue() ) === '2', 'survey pre-filled with the last answers on the second visit' );
	await page.getByRole( 'link', { name: 'Cancel' } ).click();

	// The same questions in the settings' second tab, saved on change.
	await page.getByRole( 'button', { name: 'Settings' } ).click();
	await page.getByRole( 'tab', { name: 'Roles and speeches' } ).click();
	ok( ( await page.locator( '#tmmt-set-freq' ).inputValue() ) === 'month' && ! ( await page.getByLabel( 'Send me meeting recaps' ).isVisible() ), 'settings tab "Roles and speeches" shows the answers' );
	await page.locator( '#tmmt-set-freq' ).selectOption( '2months' );
	await page.getByRole( 'dialog' ).getByText( 'Saved.' ).waitFor();
	await page.goto( surveyUrl );
	ok( ( await page.locator( '#tmmt-freq' ).inputValue() ) === '2months', 'a change in the settings is saved' );
	await page.getByRole( 'link', { name: 'Cancel' } ).click();

	// Export: a CSV of the own meetings.
	const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'link', { name: 'Export data' } ).click() ] );
	const csv = readFileSync( await download.path(), 'utf8' ).trim().split( '\n' );
	ok( download.suggestedFilename().endsWith( '.csv' ) && csv[ 0 ].includes( 'Evaluator Clarity' ) && csv[ 0 ].includes( '""um""' ) && csv.length > 1, 'export: CSV with one row per meeting and a column per value' );

	// Meetings: own feedback per meeting.
	await page.locator( '.tmmt-meeting summary', { hasText: 'Oct' } ).first().click();
	ok( await page.getByText( 'Pause more' ).isVisible() && await page.locator( '.tmmt-ratings' ).count() > 0, 'meeting: stars side by side and the evaluator\'s tip' );
	ok( page.url().includes( memberCode ), 'meeting link keeps the code' );
	ok( page.errors.length === 0, 'member page: no JS errors ' + page.errors.join( ' | ' ) );
	ok( page.outside.length === 0, 'member page: no request leaves the site ' + page.outside.join( ' ' ) );

	// Mentor view, in the SAME browser context as the member: each tab shows its own member.
	const mentor = await page.context().newPage();
	mentor.errors = [];
	mentor.on( 'pageerror', ( e ) => mentor.errors.push( e.message ) );
	await mentor.goto( `${ BASE }/progress/${ mentorCode }/` );
	await page.reload();
	ok( await mentor.getByRole( 'button', { name: 'Your mentee' } ).isVisible() && page.url().includes( memberCode ) && await page.locator( '.tmmt-meeting' ).first().isVisible(), 'two personal links side by side in one browser' );
	const card = mentor.locator( '.tmmt-mentee' );
	ok( ! ( await card.isVisible() ) && ! ( await page.getByRole( 'button', { name: /Your mentee/ } ).count() ), 'no mentee cards on the page; the button is for mentors only' );
	await mentor.getByRole( 'button', { name: 'Your mentee' } ).click();
	const box = mentor.locator( '#tmmt-mentees' );
	ok( await box.getByRole( 'heading', { name: 'Your mentee' } ).isVisible() && await card.count() === 1 && await card.isVisible(), 'dialog "Your mentee" with one card' );
	const before = mentor.url();
	await card.click();
	await box.locator( '.tmmt-banner' ).waitFor();
	ok( mentor.url() === before && await box.isVisible(), 'the card opens the mentee inside the dialog' );
	await box.getByRole( 'link', { name: 'All mentees' } ).click();
	await card.click();
	await box.locator( '.tmmt-banner' ).waitFor();
	ok( await mentor.locator( '.tmmt-banner' ).getByText( 'Pia Progress' ).isVisible(), 'mentee view names the mentee' );
	ok( await mentor.getByText( 'Not shared' ).first().isVisible() && ! ( await mentor.getByText( 'Pause more' ).count() ), 'mentor without consent: "Not shared"' );
	await mentor.getByRole( 'button', { name: /^(Set a goal|Change goal)$/ } ).click();
	await mentor.locator( '#tmmt-goal-pg-e1-type' ).selectOption( 'speeches' );
	await mentor.locator( '#tmmt-goal-pg-e1-count' ).fill( '4' );
	await mentor.locator( '#tmmt-goal-pg-e1-deadline' ).fill( '2027-03-31' );
	await mentor.screenshot( { path: `${ SHOTS }/progress-mentor.png`, fullPage: true } );
	await noScroll( mentor, 'mentor page' );
	await mentor.getByRole( 'button', { name: 'Save goal' } ).click();
	await mentor.getByText( 'Saved.' ).waitFor();
	ok( await box.isVisible(), 'after saving the mentee\'s goal the dialog is open again' );
	const goal = JSON.parse( wp( `echo wp_json_encode( TMMT_Goals::get( 'pg-e1', 'presentation-mastery' ) );` ) );
	ok( goal && goal.goal_type === 'speeches' && goal.target === '4' && goal.set_by === 'mentor', 'mentor changed the mentee\'s goal (set by mentor)' );
	await box.getByRole( 'button', { name: 'Close' } ).click();
	await mentor.waitForURL( ( u ) => ! u.search.includes( 'mentee' ) );
	await mentor.getByRole( 'button', { name: 'Settings' } ).click();
	ok( await mentor.getByLabel( 'E-mails about my mentees' ).isVisible(), 'mentor setting "e-mails about my mentees" shown' );

	// The mentor's own survey (no speeches): no legacy paths to choose from.
	await mentor.goto( `${ BASE }/progress/${ mentorCode }/?survey=1` );
	const options = await mentor.locator( '#tmmt-path option' ).allInnerTexts();
	ok( options.length === 6 && ! options.some( ( o ) => o.includes( 'legacy' ) ), 'survey path choice without legacy paths' );

	// Consent on → the mentor sees the feedback in the mentee's meeting.
	await page.goto( memberUrl );
	await page.getByRole( 'button', { name: 'Settings' } ).click();
	await page.getByLabel( 'My mentor may see the feedback I get for my speeches' ).check();
	await page.getByRole( 'dialog' ).getByText( 'Saved.' ).waitFor();
	ok( ! ( await page.getByRole( 'button', { name: 'Save settings' } ).count() ), 'settings save on click, no save button' );
	await mentor.goto( `${ BASE }/progress/${ mentorCode }/?tab=mentees&mentee=pg-e1` );
	await mentor.locator( '#tmmt-mentees .tmmt-meeting summary', { hasText: 'Oct' } ).first().click();
	ok( await mentor.locator( '#tmmt-mentees' ).getByText( 'Pause more' ).isVisible(), 'with consent the mentor sees the evaluation' );

	// Replaced link fails; no code → no member.
	wp( `TMMT_Personal_Link::regenerate( 'pg-e1' );` );
	const stranger = await newPage();
	await stranger.goto( memberUrl );
	ok( await stranger.getByText( 'This link doesn\'t work (any more)' ).isVisible(), 'replaced link no longer works' );
	await stranger.goto( `${ BASE }/progress/` );
	ok( ! ( await stranger.getByRole( 'heading', { name: 'Progress overview' } ).count() ), 'without a code no member is shown' );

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
