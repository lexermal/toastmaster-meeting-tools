/**
 * Browser check of the star ratings at phone width: the Speech Evaluator saves its evaluation as data
 * (stars per criterion, comments, tip) and the audience form sends optional stars. Creates its own
 * meeting (via WP-CLI in Docker), checks what was stored, takes light and dark screenshots, then deletes it.
 *   node tests/ratings-e2e.mjs [baseUrl] [screenshotDir]
 * Needs the docker compose stack and the pages /meeting/ and /feedback/ (tests/seed.php), tools password club2026.
 */
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const pwPath = process.env.PLAYWRIGHT || '/home/mmoobil2/code/toastmaster-club-api/node_modules/playwright/index.mjs';
const { chromium } = await import( pwPath );
const BASE = process.argv[ 2 ] || 'http://localhost:8087';
const SHOTS = process.argv[ 3 ] || './screenshots';
const ROOT = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const fs = await import( 'node:fs' );
fs.mkdirSync( SHOTS, { recursive: true } );

let fails = 0;
const ok = ( cond, msg ) => {
	console.log( ( cond ? 'PASS ' : 'FAIL ' ) + msg );
	if ( ! cond ) {
		fails++;
	}
};
const wp = ( code ) => execFileSync( 'docker', [ 'compose', 'run', '--rm', '-T', 'cli', 'wp', 'eval', code ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();

const meetingId = Number(
	wp( `wp_set_current_user(1); $m = TMMT_Meetings::create( array( 'date' => wp_date( 'Y-m-d', strtotime( '+1 day' ) ), 'template' => 'standard', 'theme' => 'Ratings e2e' ) ); TMMT_Meetings::update_item( $m['agenda'][6]['id'], array( 'person_name' => 'Rita Rating', 'speech_title' => 'Stars' ) ); TMMT_Meetings::update_item( $m['agenda'][12]['id'], array( 'person_name' => 'Eva Eval' ) ); echo $m['id'];` )
);
ok( meetingId > 0, 'test meeting created (' + meetingId + ')' );

const browser = await chromium.launch();
try {
	for ( const scheme of [ 'light', 'dark' ] ) {
		const ctx = await browser.newContext( { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true, colorScheme: scheme } );
		const page = await ctx.newPage();
		const errors = [];
		page.on( 'pageerror', ( e ) => ! e.message.includes( 'domContentLoadedEventStart' ) && errors.push( e.message ) );
		page.on( 'dialog', ( d ) => d.accept() );

		// Tap the star itself (the label), like a person would.
		const star = ( group, n ) => page.getByRole( 'radiogroup', { name: group } ).locator( `label[title="${ n } of 5 stars"]` ).click();

		// Audience: all eight rows in two groups, plainer names; tapping the same star again clears the row.
		await page.goto( `${ BASE }/feedback/?tm_meeting=${ meetingId }` );
		await page.locator( '.tmmt-fb-speech' ).first().click();
		ok( ( await page.locator( '.tmmt-fb-head' ).innerText() ) === 'Feedback for Rita Rating', `${ scheme }: form names the chosen speaker` );
		const visibleRows = await page.locator( '.tmmt-rate-row:visible' ).count();
		ok( visibleRows === 8 && await page.getByText( 'Engagement' ).isVisible(), `${ scheme }: 8 star rows in two groups (${ visibleRows })` );
		await star( 'Easy to follow', 4 );
		await star( 'Eye Contact', 2 );
		await star( 'Eye Contact', 2 );
		ok( ! ( await page.getByRole( 'radiogroup', { name: 'Eye Contact' } ).locator( 'input:checked' ).count() ), `${ scheme }: second tap clears a row` );
		await star( 'Supporting gestures', 5 );
		await page.screenshot( { path: `${ SHOTS }/ratings-${ scheme }-audience.png`, fullPage: true } );
		const width = await page.evaluate( () => document.documentElement.scrollWidth );
		ok( width <= 390, `${ scheme }: no horizontal scroll (${ width })` );
		await page.getByRole( 'button', { name: 'Send feedback' } ).click();
		await page.getByText( 'Thank you for your feedback!' ).waitFor();
		ok( ! ( await page.locator( '.tmmt-rate-input:checked' ).count() ), `${ scheme }: stars cleared after sending` );
		ok( await page.locator( '.tmmt-fb-pick' ).isVisible(), `${ scheme }: back to the list of speeches after sending` );

		if ( scheme === 'light' ) {
			// Speech Evaluator: one star level and comment per criterion, then the tip.
			await page.goto( `${ BASE }/meeting/?tm_meeting=${ meetingId }` );
			await page.getByRole( 'link', { name: 'Role tools' } ).click();
			await page.locator( 'input[type=password]' ).fill( 'club2026' );
			await page.getByRole( 'button', { name: 'Unlock' } ).click();
			await page.locator( 'a[data-tab="speech-evaluator"]' ).click();
			await page.locator( '.tmmt-se-speaker' ).first().click();
			for ( let i = 0; i < 8; i++ ) {
				// A background redraw (claims / agenda refresh) can swallow a tap right after the step opens; tap again then.
				const choice = page.locator( '.tmmt-se-choice' ).nth( i % 5 );
				for ( let t = 0; t < 3 && ( await choice.getAttribute( 'aria-checked' ) ) !== 'true'; t++ ) {
					await choice.click();
				}
				await page.locator( '#tmmt-se-comment' ).fill( 'Comment ' + ( i + 1 ) );
				if ( i === 0 ) {
					await page.screenshot( { path: `${ SHOTS }/ratings-evaluator-step.png`, fullPage: true } );
				}
				await page.locator( '.tmmt-se-next' ).click();
			}
			await page.locator( '#tmmt-se-challenge' ).fill( 'Pause more' );
			await page.locator( '.tmmt-se-next' ).click();
			await page.locator( '.tmmt-se-report' ).waitFor();
			ok( ( await page.locator( '.tmmt-se-report .tmmt-stars-view' ).count() ) >= 5, 'evaluator report shows stars' );
			await page.screenshot( { path: `${ SHOTS }/ratings-evaluator-report.png`, fullPage: true } );
			await page.waitForTimeout( 1500 );
		}
		ok( errors.length === 0, `${ scheme }: no JS errors ${ errors.join( ' | ' ) }` );
		await ctx.close();
	}

	const stored = JSON.parse(
		wp( `echo wp_json_encode( TMMT_Results::list_feedback( array( 'meeting_id' => ${ meetingId } ) ) );` )
	);
	const evaluation = stored.find( ( f ) => f.kind === 'evaluation' );
	ok( evaluation && evaluation.ratings && evaluation.ratings.criteria.clarity === 1 && evaluation.ratings.criteria.gestures === 4 && evaluation.ratings.tip === 'Pause more', 'evaluation stored as JSON (clarity 1 star, gestures 4, tip)' );
	ok( evaluation && evaluation.body.includes( 'Clarity: ★☆☆☆☆ Developing' ) && evaluation.body.includes( 'Comment 1' ), 'readable copy with stars kept in body' );
	const audience = stored.filter( ( f ) => f.kind === 'audience' );
	ok( audience.length === 2 && audience.every( ( a ) => a.ratings.criteria.clarity === 4 && a.ratings.criteria.gestures === 5 && ! a.ratings.criteria.eye_contact ), 'audience stars stored (cleared row left out)' );
} finally {
	await browser.close();
	wp( `wp_set_current_user(1); TMMT_Meetings::delete( ${ meetingId } );` );
}
console.log( fails ? `\n${ fails } FAILED` : '\nALL PASSED' );
process.exit( fails ? 1 : 0 );
