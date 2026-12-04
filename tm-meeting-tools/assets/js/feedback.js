/**
 * Audience form: anonymous "great" / "potential" feedback and optional 1-5 stars per criterion,
 * server-rendered and submitted here. The form is for one speech: the agenda's "Give Feedback" button
 * chooses it, otherwise (e.g. the QR code form) a list of the speeches comes first.
 * (The General Evaluator tool lives in general-evaluator.js.)
 */
( function ( T ) {
	const { h, run, __, store } = T;

	/*
	 * Feedback is sent in the background: the form answers at once, and what was typed waits on the
	 * device until the server confirms it. Failures are silent on purpose.
	 */
	const QUEUE = 'tmmt_feedback_queue';
	const KEEP_MS = 7 * 24 * 60 * 60 * 1000;
	let sending = false;
	let retry = null;

	const queued = () => store.get( QUEUE, [] ).filter( ( q ) => Date.now() - q.at < KEEP_MS );

	async function flush() {
		// The form nonce of the page now open, so an entry kept from yesterday does not go out expired.
		const nonce = document.querySelector( '.tmmt-audience-form [name=nonce]' );
		if ( sending || ! nonce ) {
			return;
		}
		sending = true;
		clearTimeout( retry );
		let next = queued()[ 0 ];
		while ( next ) {
			const { data, error } = await run( 'submit-feedback', Object.assign( { nonce: nonce.value }, next.input ) );
			// No "saved" without an error: the host answered with a page of its own, not the plugin.
			const saved = ! error && data && data.saved;
			// Offline, server trouble, rate limit or an expired nonce can pass later; anything else never will.
			const later = ! saved && ( ! error || [ 0, 403, 429 ].includes( error.status ) || error.status >= 500 );
			if ( later ) {
				retry = setTimeout( flush, 15000 );
				break;
			}
			// Read again: more may have been added while this one was on its way.
			const id = next.input.submission_id;
			store.set( QUEUE, queued().filter( ( q ) => q.input.submission_id !== id ) );
			next = queued()[ 0 ];
		}
		sending = false;
	}

	/** Queues one feedback; without working storage (private mode) it is sent once, directly. */
	function send( input ) {
		store.set( QUEUE, queued().concat( { at: Date.now(), input } ) );
		if ( queued().some( ( q ) => q.input.submission_id === input.submission_id ) ) {
			flush();
		} else {
			const nonce = document.querySelector( '.tmmt-audience-form [name=nonce]' );
			run( 'submit-feedback', Object.assign( { nonce: nonce.value }, input ) );
		}
	}

	window.addEventListener( 'online', flush );

	/** Keeps the list of speeches fresh. Only prepared speeches get audience feedback, not table topics. */
	function refreshAudienceOptions( form, meeting ) {
		const list = form.querySelector( '.tmmt-fb-speeches' );
		if ( ! list ) {
			return;
		}
		const speakers = meeting.agenda.filter( ( i ) => i.person_name && i.category === 'speech' );
		list.replaceChildren(
			...speakers.map( ( i ) =>
				h(
					'li',
					null,
					h(
						'button',
						{ type: 'button', class: 'tmmt-fb-speech', 'data-item': String( i.id ), 'data-name': i.person_name, 'data-title': i.speech_title || '' },
						h( 'span', { class: 'tmmt-fb-speech-name' }, i.person_name ),
						i.speech_title ? h( 'span', { class: 'tmmt-fb-speech-title' }, i.speech_title ) : null
					)
				)
			)
		);
		form.querySelector( '.tmmt-fb-pick .tmmt-empty' ).hidden = speakers.length > 0;
		// Update the heading (name or title may have changed), or go back to the list if the speech is gone.
		const thanking = form.querySelector( '.tmmt-fb-pick' ).hidden && form.querySelector( '.tmmt-fb-fields' ).hidden;
		if ( ! thanking ) {
			form.tmmtChoose && form.tmmtChoose( form.querySelector( '[name=agenda_item_id]' ).value );
		}
	}

	function enhanceAudienceForm( form ) {
		if ( form.dataset.ready ) {
			return;
		}
		form.dataset.ready = '1';
		const msg = form.querySelector( '.tmmt-fb-fields .tmmt-msg' );
		const pick = form.querySelector( '.tmmt-fb-pick' );
		const fields = form.querySelector( '.tmmt-fb-fields' );
		const itemInput = form.querySelector( '[name=agenda_item_id]' );
		// Inside the meeting page the form sits in a panel next to the agenda.
		const meetingRoot = form.closest( '.tmmt-meeting' );
		const thanksEl = form.querySelector( '[data-fb-thanks]' );
		let thanksTimer = null;

		/** Ends the "Thank you" screen early or on time; the form or list shows again. */
		function endThanks() {
			clearTimeout( thanksTimer );
			thanksTimer = null;
			T.say( thanksEl, '' );
		}

		/** Shows the form for one speech, or the list when the id is empty or no longer on the agenda. */
		function choose( id ) {
			const btn = id ? form.querySelector( `.tmmt-fb-speech[data-item="${ CSS.escape( String( id ) ) }"]` ) : null;
			itemInput.value = btn ? btn.dataset.item : '';
			pick.hidden = !! btn;
			fields.hidden = ! btn;
			if ( btn ) {
				form.querySelector( '.tmmt-fb-name' ).textContent = btn.dataset.name;
				const title = form.querySelector( '.tmmt-fb-title' );
				title.textContent = btn.dataset.title;
				title.hidden = ! btn.dataset.title;
			}
		}
		form.tmmtChoose = choose;
		choose( '' );
		window.addEventListener( 'hashchange', () => {
			if ( thanksTimer && location.hash !== '#audience' && meetingRoot ) {
				endThanks();
				pick.hidden = false;
			}
		} );

		form.addEventListener( 'click', ( e ) => {
			const speech = e.target.closest( '.tmmt-fb-speech' );
			if ( speech ) {
				T.say( msg, '' );
				endThanks();
				choose( speech.dataset.item );
				form.scrollIntoView( { block: 'start' } );
			} else if ( e.target.closest( '[data-fb-back]' ) ) {
				choose( '' );
			}
		} );
		if ( meetingRoot ) {
			meetingRoot.querySelectorAll( '[data-feedback-for]' ).forEach( ( a ) =>
				a.addEventListener( 'click', () => {
					T.say( msg, '' );
					endThanks();
					choose( a.dataset.feedbackFor );
					// The agenda may be scrolled far down, and its panel is only swapped on the hashchange that
					// follows this click: go to the top of the page right away.
					window.scrollTo( 0, 0 );
				} )
			);
		}

		// Radios can't be unticked by tapping them; this makes a second tap on the chosen star clear the row.
		// Arrow keys also fire click, but always on a new value, so they never clear.
		const last = {};
		form.querySelectorAll( '.tmmt-rate-input' ).forEach( ( input ) =>
			input.addEventListener( 'click', () => {
				if ( last[ input.name ] === input.value ) {
					input.checked = false;
					last[ input.name ] = '';
				} else {
					last[ input.name ] = input.value;
				}
			} )
		);
		const ratings = () => {
			const criteria = {};
			form.querySelectorAll( '.tmmt-rate-input:checked' ).forEach( ( input ) => {
				criteria[ input.name.slice( 7, -1 ) ] = Number( input.value );
			} );
			return criteria;
		};
		form.addEventListener( 'submit', ( e ) => {
			e.preventDefault();
			const fd = new FormData( form );
			const item = Number( fd.get( 'agenda_item_id' ) );
			const great = String( fd.get( 'went_well' ) || '' ).trim();
			const potential = String( fd.get( 'potential' ) || '' ).trim();
			if ( ! item ) {
				choose( '' );
				return;
			}
			const criteria = ratings();
			if ( ! great && ! potential && ! Object.keys( criteria ).length ) {
				T.say( msg, __( 'Please give some stars or write something in at least one of the boxes.', 'tm-meeting-tools' ), 'error' );
				return;
			}
			send( {
				meeting_id: Number( form.dataset.meeting ),
				kind: 'audience',
				agenda_item_id: item,
				went_well: great,
				potential,
				ratings: { criteria },
				website: String( fd.get( 'website' ) || '' ),
				// Lets the server ignore a repeat when it saved the first try but the answer got lost.
				submission_id: Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 10 ),
			} );
			form.querySelector( '[name=went_well]' ).value = '';
			form.querySelector( '[name=potential]' ).value = '';
			form.querySelectorAll( '.tmmt-rate-input:checked' ).forEach( ( input ) => ( input.checked = false ) );
			Object.keys( last ).forEach( ( k ) => delete last[ k ] );
			T.say( msg, '' );
			// Only the thank you for five seconds, then back to where the person came from.
			choose( '' );
			pick.hidden = true;
			T.say( thanksEl, __( 'Thank you for your feedback!', 'tm-meeting-tools' ), 'ok' );
			if ( meetingRoot ) {
				window.scrollTo( 0, 0 );
			} else {
				thanksEl.scrollIntoView( { block: 'center' } );
			}
			thanksTimer = setTimeout( () => {
				endThanks();
				pick.hidden = false;
				// Not if they have moved on to another tab meanwhile.
				if ( meetingRoot && location.hash === '#audience' ) {
					location.hash = 'agenda';
					window.scrollTo( 0, 0 );
				}
			}, 5000 );
		} );
	}

	// Anything left over from an earlier visit goes out once the page is ready.
	window.addEventListener( 'load', flush );

	T.audience = { enhance: enhanceAudienceForm, refresh: refreshAudienceOptions };
} )( window.TMMT );
