/**
 * Several minutes of real use on two phones: the tools must stay unlocked, the screen on, and the
 * Grammarian must be able to add table topic speakers.
 *   node tests/tools-session-e2e.mjs [baseUrl] [screenshotDir]
 * Needs: docker compose stack running and tests/seed.php applied. To copy the live host's caching, run the
 * site with "Cache-Control: max-age=31536000" on every response (Apache mod_headers).
 */
const pwPath = process.env.PLAYWRIGHT || '/home/mmoobil2/code/toastmaster-club-api/node_modules/playwright/index.mjs';
const { chromium, devices } = await import( pwPath );
const fs = await import( 'node:fs' );

const BASE = process.argv[ 2 ] || 'http://localhost:8087';
const SHOTS = process.argv[ 3 ] || './screenshots';
const ROUNDS = Number( process.env.ROUNDS || 8 );
fs.mkdirSync( SHOTS, { recursive: true } );

let fails = 0;
const began = Date.now();
const ok = ( cond, msg ) => {
	console.log( `[${ Math.round( ( Date.now() - began ) / 1000 ) }s] ${ cond ? 'PASS' : 'FAIL' } ${ msg }` );
	fails += cond ? 0 : 1;
};
const sleep = ( s ) => new Promise( ( r ) => setTimeout( r, s * 1000 ) );
const until = async ( fn, ms = 10000 ) => {
	const end = Date.now() + ms;
	let v = await fn();
	while ( ! v && Date.now() < end ) {
		await sleep( 0.25 );
		v = await fn();
	}
	return v;
};

// Headless Chromium grants no real screen lock, so count the requests and releases with a stand-in.
const fakeWakeLock = () => {
	window.__locks = { active: 0, taken: 0, list: [] };
	Object.defineProperty( navigator, 'wakeLock', {
		value: {
			request: async () => {
				const lock = new EventTarget();
				window.__locks.active++;
				window.__locks.taken++;
				window.__locks.list.push( lock );
				lock.release = async () => {
					if ( ! lock.gone ) {
						lock.gone = true;
						window.__locks.active--;
						lock.dispatchEvent( new Event( 'release' ) );
					}
				};
				return lock;
			},
		},
	} );
};

const browser = await chromium.launch();
const phone = { ...devices[ 'iPhone 13' ], viewport: { width: 390, height: 844 } };
delete phone.defaultBrowserType;
const errors = [];
async function device( label, options = {} ) {
	const context = await browser.newContext( { ...phone, ...options } );
	await context.addInitScript( fakeWakeLock );
	const page = await context.newPage();
	page.on( 'pageerror', ( e ) => errors.push( label + ': ' + e.message ) );
	page.on( 'dialog', ( d ) => d.accept() );
	return { context, page };
}

const locked = ( page ) => page.locator( '.tmmt-gate:visible' ).count();
const awake = ( page ) => page.evaluate( () => window.__locks.active );
async function tab( page, key ) {
	await page.evaluate( ( k ) => ( location.hash = k ), key );
	await page.locator( `[data-panel="${ key }"]` ).waitFor( { state: key === 'agenda' ? 'attached' : 'visible' } );
	await sleep( 1 );
}
async function unlock( page ) {
	await page.goto( BASE + '/meeting/#unlock' );
	await page.locator( '.tmmt-gate input[type=password]:visible' ).fill( 'club2026' );
	await page.locator( '.tmmt-gate button[type=submit]:visible' ).click();
	await until( async () => ( await page.locator( '.tmmt-tabs:visible' ).count() ) === 1 );
}

const timer = await device( 'timer' );
const gram = await device( 'grammarian' );

// ---------- Unlock, and the caching trap that locked phones again ----------
await timer.page.goto( BASE + '/meeting/' );
const statusUrl = BASE + '/wp-json/wp-abilities/v1/abilities/tm-meeting-tools/get-tools-status/run';
const plain = () => timer.page.evaluate( async ( u ) => ( await fetch( u ) ).json(), statusUrl );
const header = await timer.page.evaluate( async ( u ) => ( await fetch( u, { cache: 'no-store' } ) ).headers.get( 'cache-control' ), statusUrl );
console.log( 'status answer is served with Cache-Control: ' + header );
await plain();
await unlock( timer.page );
console.log( 'plain fetch after unlocking (old behaviour) says unlocked: ' + ( await plain() ).unlocked );
ok( ( await timer.page.evaluate( () => window.TMMT.run( 'get-tools-status', null, 'read' ) ) ).data.unlocked, 'tools call after unlocking says unlocked' );
await unlock( gram.page );
const cookie = ( await timer.context.cookies() ).find( ( c ) => c.name === 'tmmt_tools' );
const days = ( cookie.expires - Date.now() / 1000 ) / 86400;
ok( days > 89, `tools cookie lasts ${ days.toFixed( 1 ) } days` );
ok( ( await awake( timer.page ) ) === 0, 'agenda: screen may sleep' );

// ---------- Screen stays on in every tool ----------
for ( const key of [ 'timer', 'ah-counter', 'speech-evaluator', 'feedback' ] ) {
	await tab( timer.page, key );
	ok( ( await awake( timer.page ) ) === 1 && ( await locked( timer.page ) ) === 0, `${ key }: unlocked, one screen lock held` );
}
await tab( timer.page, 'agenda' );
ok( ( await awake( timer.page ) ) === 0, 'back on the agenda: screen lock released' );

await tab( timer.page, 'timer' );
// A hidden page loses its lock; it must be taken again when the page is back.
await timer.page.evaluate( async () => {
	await window.__locks.list.at( -1 ).release();
	document.dispatchEvent( new Event( 'visibilitychange' ) );
} );
ok( await until( async () => ( await awake( timer.page ) ) === 1 ), 'screen lock taken again after the phone slept' );
await timer.page.locator( '.tmmt-stage-tap' ).click();
await sleep( 5 );
await timer.page.locator( '.tmmt-stage-tap' ).click();
ok( ( await awake( timer.page ) ) === 1, 'stopping the clock keeps the screen on' );

// ---------- Grammarian adds table topic speakers ----------
await tab( gram.page, 'ah-counter' );
const select = gram.page.locator( '.tmmt-ah .tmmt-card-select' );
const master = await select.locator( 'option', { hasText: /Table Topics? Master/i } ).first().getAttribute( 'value' );
await select.selectOption( master );
const name = gram.page.locator( '#tmmt-ah-tt' );
ok( ( await name.count() ) === 1, 'Grammarian: name field on the Table Topics Master' );
// Not a member: added as a guest, and guests are not counted.
await name.fill( 'Zara Guest' );
await name.press( 'Enter' );
ok( await until( async () => ( await gram.page.locator( '.tmmt-tt-field [role=status]' ).count() ) === 1 ), 'Grammarian: a name that is no member is added as a guest, with a note' );
// Members come from the real member list.
const member = ( await gram.page.evaluate( () => window.TMMT.run( 'list-member-names', null, 'read' ) ) ).data.names;
const first = member.at( -1 );
const second = member.at( -2 );
await name.fill( first );
await gram.page.screenshot( { path: SHOTS + '/grammarian-add.png' } );
await name.press( 'Enter' );
const card = gram.page.locator( '.tmmt-ah .tmmt-card-person' );
ok( await until( async () => ( await card.textContent() ) === first ), 'Grammarian: new speaker added and selected' );
await gram.page.locator( '.tmmt-ah-btn' ).first().click();
await gram.page.locator( '.tmmt-ah-btn' ).first().click();
await sleep( 2 );
ok( ( await gram.page.locator( '.tmmt-live-report li', { hasText: first } ).textContent() ).includes( '2x' ), 'Grammarian: counts saved for the new speaker' );
await gram.page.getByRole( 'button', { name: 'Next Table Topic Speaker' } ).click();
await name.fill( first.toLowerCase() );
await name.press( 'Enter' );
await sleep( 3 );
const listed = async ( page, who = first ) => ( await page.evaluate( () => window.TMMT.run( 'get-meeting', { meeting_id: Number( document.querySelector( '.tmmt-meeting' ).dataset.tmmtMeeting ) }, 'read' ) ) ).data.agenda.filter( ( i, n, all ) => i.category === 'table_topic' && i.person_name.toLowerCase() === who.toLowerCase() ).length;
ok( ( await listed( gram.page ) ) === 1, 'Grammarian: same name again does not add a second speaker' );

// The timekeeper picks the same person on the Table Topics Master: no duplicate.
const tSelect = timer.page.locator( '.tmmt-timer .tmmt-card-select' );
await tab( timer.page, 'timer' );
await tSelect.selectOption( master );
await timer.page.locator( '.tmmt-tt-name' ).fill( first );
await sleep( 4 );
ok( ( await listed( timer.page ) ) === 1, 'Timer: reuses the speaker the Grammarian added' );

// Clock started without a name: the Grammarian names that speaker.
// A finger on the picker leaves the name field first; a script does not.
await timer.page.locator( '.tmmt-tt-name' ).evaluate( ( el ) => el.blur() );
await tSelect.selectOption( master );
await timer.page.locator( '.tmmt-stage-tap' ).click();
await sleep( 3 );
await timer.page.locator( '.tmmt-stage-tap' ).click();
const unnamed = await until( () => select.locator( 'option', { hasText: 'No name yet' } ).first().getAttribute( 'value', { timeout: 500 } ).catch( () => null ), 20000 );
ok( !! unnamed, 'Grammarian: sees the speaker the timer started without a name' );
if ( unnamed ) {
	await select.selectOption( unnamed );
	await name.fill( second );
	await name.press( 'Enter' );
	ok( await until( async () => ( await card.textContent() ) === second ), 'Grammarian: named that speaker' );
}

// ---------- Space stops the clock, colours cut hard ----------
await tSelect.selectOption( { index: 0 } );
const redo = timer.page.getByRole( 'button', { name: 'Reset' } );
if ( await redo.count() ) {
	await redo.click();
}
const clockRuns = async () => ( await timer.page.locator( '.tmmt-stage-hint', { hasText: 'Click to stop' } ).count() ) === 1;
await timer.page.locator( '.tmmt-stage-tap' ).click();
await sleep( 2 );
await timer.page.keyboard.press( 'Space' );
await sleep( 1 );
ok( ! ( await clockRuns() ) && ( await redo.count() ) === 1, 'Space stops the running clock' );
const shown = await timer.page.locator( '.tmmt-digits' ).textContent();
await timer.page.keyboard.press( 'Space' );
await sleep( 2 );
ok( ( await timer.page.locator( '.tmmt-digits' ).textContent() ) === shown, 'Space again leaves the stopped time alone' );
await redo.click();
await timer.page.locator( '.tmmt-stage-tap' ).click();
await timer.page.getByRole( 'button', { name: 'Full screen' } ).click();
await timer.page.keyboard.press( 'Space' );
await sleep( 1 );
ok( ! ( await clockRuns() ) && ( await timer.page.locator( '.tmmt-stage--full' ).count() ) === 0, 'Space stops the clock in full screen' );
ok( ( await timer.page.locator( '.tmmt-stage' ).evaluate( ( el ) => getComputedStyle( el ).transitionDuration ) ) === '0s', 'colour change has no transition' );
await redo.click();

// ---------- Speech evaluator stars ----------
await tab( gram.page, 'speech-evaluator' );
await gram.page.locator( '.tmmt-se-speaker:not([disabled])' ).first().click();
const stars = gram.page.locator( '.tmmt-se-stars[role=radiogroup] .tmmt-se-star' );
await stars.first().waitFor();
const meaning = gram.page.locator( '.tmmt-se-meaning' );
ok( ( await stars.count() ) === 5 && ( await meaning.count() ) === 0, 'Evaluator: five stars, no meaning before a star is chosen' );
await stars.nth( 0 ).click();
ok( ( await meaning.innerText() ) === 'Meaning: Spoken language is unclear or not easily understood', 'Evaluator: 1 star shows its meaning' );
await stars.nth( 3 ).click();
ok( ( await meaning.innerText() ) === 'Meaning: Excels at communicating using the spoken word', 'Evaluator: 4 stars change the meaning' );
ok( ( await gram.page.locator( '.tmmt-se-star.tmmt-ge-star--on' ).count() ) === 4 && ( await gram.page.locator( '#tmmt-se-comment' ).count() ) === 1, 'Evaluator: 4 stars filled, comments box below' );
await gram.page.screenshot( { path: SHOTS + '/evaluator-stars.png' } );
await gram.page.emulateMedia( { colorScheme: 'dark' } );
await gram.page.screenshot( { path: SHOTS + '/evaluator-stars-dark.png' } );
await gram.page.emulateMedia( { colorScheme: 'light' } );

// ---------- Minutes of mixed use ----------
const tools = [ 'timer', 'ah-counter', 'speech-evaluator', 'feedback' ];
for ( let r = 0; r < ROUNDS; r++ ) {
	await sleep( 30 );
	const key = tools[ r % tools.length ];
	for ( const d of [ timer, gram ] ) {
		if ( r % 2 ) {
			await d.page.reload();
		} else if ( r % 4 === 2 ) {
			// Like opening the link again from a chat app.
			await d.page.goto( BASE + '/meeting/?r=' + r );
		}
		await tab( d.page, key );
	}
	await sleep( 1 );
	ok( ( await locked( timer.page ) ) + ( await locked( gram.page ) ) === 0 && ( await awake( timer.page ) ) === 1, `round ${ r + 1 }/${ ROUNDS }: ${ key } still unlocked and awake on both phones` );
}

// ---------- A page left open for a day: expired nonce ----------
await tab( timer.page, 'timer' );
await timer.page.evaluate( () => ( window.TMMT.cfg.restNonce = 'expired123' ) );
const res = await timer.page.evaluate( () => window.TMMT.run( 'list-member-names', null, 'read' ) );
ok( !! res.data, 'expired nonce: call is retried and works' );
await timer.page.evaluate( () => ( window.TMMT.cfg.restNonce = 'expired123' ) );
await timer.page.locator( '.tmmt-timer .tmmt-card-select' ).selectOption( { index: 0 } );
const reset = timer.page.getByRole( 'button', { name: 'Reset' } );
if ( await reset.count() ) {
	await reset.click();
}
await timer.page.locator( '.tmmt-stage-tap' ).click();
await sleep( 3 );
await timer.page.locator( '.tmmt-stage-tap' ).click();
await sleep( 2 );
ok( ( await locked( timer.page ) ) === 0, 'expired nonce: saving a time does not throw the phone to the password screen' );

// ---------- Status check fails (bad Wi-Fi) ----------
await timer.page.route( '**/get-tools-status/**', ( route ) => route.abort() );
await timer.page.reload();
await tab( timer.page, 'timer' );
ok( ( await locked( timer.page ) ) === 0, 'status request fails: stays unlocked' );
await timer.page.unroute( '**/get-tools-status/**' );

// ---------- Browser closed and opened again ----------
const state = await timer.context.storageState();
await timer.context.close();
const again = await device( 'reopened', { storageState: state } );
await again.page.goto( BASE + '/meeting/#timer' );
await again.page.locator( '.tmmt-timer' ).waitFor();
ok( ( await locked( again.page ) ) === 0, 'browser reopened: still unlocked' );

// ---------- Lock still locks ----------
await tab( again.page, 'agenda' );
await again.page.getByRole( 'button', { name: 'Lock', exact: true } ).click();
await sleep( 1 );
await again.page.goto( BASE + '/meeting/?after=lock#timer' );
ok( await until( async () => ( await locked( again.page ) ) === 1 ), 'after Lock: password screen' );
ok( ( await awake( again.page ) ) === 0, 'after Lock: screen may sleep' );

ok( errors.length === 0, 'no JavaScript errors' + ( errors.length ? ': ' + errors.join( ' | ' ) : '' ) );
await browser.close();
console.log( fails ? `${ fails } check(s) failed` : 'All checks passed' );
process.exit( fails ? 1 : 0 );
