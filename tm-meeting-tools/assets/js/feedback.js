/**
 * Audience form: anonymous "great" / "potential" feedback and optional 1-5 stars per criterion,
 * server-rendered and submitted here. The form is for one speech: the agenda's "Give Feedback" button
 * chooses it, otherwise (e.g. the QR code form) a list of the speeches comes first.
 * (The General Evaluator tool lives in general-evaluator.js.)
 */
( function ( T ) {
	const { h, run, __ } = T;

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
		form.tmmtChoose && form.tmmtChoose( form.querySelector( '[name=agenda_item_id]' ).value );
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
		const agendaPanel = meetingRoot && meetingRoot.querySelector( '[data-panel=agenda]' );
		let thanksEl = form.querySelector( '[data-fb-thanks]' );
		if ( agendaPanel ) {
			thanksEl = h( 'p', { class: 'tmmt-msg', 'data-fb-thanks': '', role: 'status', 'aria-live': 'polite' } );
			agendaPanel.prepend( thanksEl );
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

		form.addEventListener( 'click', ( e ) => {
			const speech = e.target.closest( '.tmmt-fb-speech' );
			if ( speech ) {
				T.say( msg, '' );
				T.say( thanksEl, '' );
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
					T.say( thanksEl, '' );
					choose( a.dataset.feedbackFor );
					// The agenda may be scrolled far down; the form starts at the top of the panel.
					requestAnimationFrame( () => form.getBoundingClientRect().top < 0 && form.scrollIntoView( { block: 'start' } ) );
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
		form.addEventListener( 'submit', async ( e ) => {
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
			const btn = form.querySelector( 'button[type=submit]' );
			btn.disabled = true;
			const { error } = await run( 'submit-feedback', {
				meeting_id: Number( form.dataset.meeting ),
				kind: 'audience',
				agenda_item_id: item,
				went_well: great,
				potential,
				ratings: { criteria },
				nonce: String( fd.get( 'nonce' ) || '' ),
				website: String( fd.get( 'website' ) || '' ),
			} );
			btn.disabled = false;
			if ( error ) {
				T.say( msg, error.status === 403 ? __( 'This form has expired. Please reload the page and try again.', 'tm-meeting-tools' ) : error.message, 'error' );
				return;
			}
			form.querySelector( '[name=went_well]' ).value = '';
			form.querySelector( '[name=potential]' ).value = '';
			form.querySelectorAll( '.tmmt-rate-input:checked' ).forEach( ( input ) => ( input.checked = false ) );
			Object.keys( last ).forEach( ( k ) => delete last[ k ] );
			const more = form.querySelector( '.tmmt-rate-more' );
			if ( more ) {
				more.open = false;
			}
			T.say( msg, '' );
			choose( '' );
			// Back to where the person came from: the agenda inside the meeting page, else the list.
			if ( agendaPanel ) {
				location.hash = 'agenda';
			}
			const thanks = __( 'Thank you for your feedback!', 'tm-meeting-tools' );
			T.say( thanksEl, thanks, 'ok' );
			thanksEl.scrollIntoView( { block: 'center' } );
			// Only clear our own message: a newer one must stay visible.
			setTimeout( () => thanksEl.textContent === thanks && T.say( thanksEl, '' ), 7000 );
		} );
	}

	T.audience = { enhance: enhanceAudienceForm, refresh: refreshAudienceOptions };
} )( window.TMMT );
