/**
 * Speech Evaluator: the Toastmasters speech evaluation form, one criterion per step. Each criterion
 * gets a 1-5 star rating (Developing ... Exemplary, with what the level means) and a comment, then "Try this next time".
 * Submitting shows the report as a feedback sandwich: two strengths, two things to improve, one more strength.
 *
 * The form and report live only in this phone's localStorage, so only the evaluator who filled it in
 * can see them (a reload or a locked phone loses nothing); they are wiped once the meeting is closed.
 * The server gets the evaluation as data (stars 1-5 per criterion, comments, tip; see TMMT_Ratings)
 * plus a readable copy, where it shows up with the speaker's other feedback.
 */
( function ( T ) {
	const { h, run, __, sprintf, store } = T;

	const LEVELS = [
		{ key: 'developing', label: __( 'Developing', 'tm-meeting-tools' ) },
		{ key: 'emerging', label: __( 'Emerging', 'tm-meeting-tools' ) },
		{ key: 'accomplished', label: __( 'Accomplished', 'tm-meeting-tools' ) },
		{ key: 'excels', label: __( 'Excels', 'tm-meeting-tools' ) },
		{ key: 'exemplary', label: __( 'Exemplary', 'tm-meeting-tools' ) },
	];

	// Criterion names come from TMMT_Ratings::criteria() so a rename happens in one place; the key is the fallback.
	const criterionName = ( key ) => ( T.cfg.criteria || {} )[ key ] || key;

	// From the Toastmasters evaluation form: what each level means, Developing first.
	const CRITERIA = [
		{
			key: 'clarity',
			title: criterionName( 'clarity' ),
			levels: [
				__( 'Spoken language is unclear or not easily understood', 'tm-meeting-tools' ),
				__( 'Spoken language is somewhat unclear or challenging to understand', 'tm-meeting-tools' ),
				__( 'Spoken language is clear and is easily understood', 'tm-meeting-tools' ),
				__( 'Excels at communicating using the spoken word', 'tm-meeting-tools' ),
				__( 'Is an exemplary public speaker who is always understood', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'vocal_variety',
			title: criterionName( 'vocal_variety' ),
			levels: [
				__( 'Ineffective use of tone, speed, and volume', 'tm-meeting-tools' ),
				__( 'Use of tone, speed, and volume requires further practice', 'tm-meeting-tools' ),
				__( 'Uses tone, speed, and volume as tools', 'tm-meeting-tools' ),
				__( 'Excels at using tone, speed, and volume as tools', 'tm-meeting-tools' ),
				__( 'Uses the tools of tone, speed, and volume to perfection', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'eye_contact',
			title: criterionName( 'eye_contact' ),
			levels: [
				__( 'Makes little or no eye contact with audience', 'tm-meeting-tools' ),
				__( 'Eye contact with audience needs improvement', 'tm-meeting-tools' ),
				__( 'Effectively uses eye contact to engage audience', 'tm-meeting-tools' ),
				__( 'Uses eye contact to gauge audience reaction and response', 'tm-meeting-tools' ),
				__( 'Uses eye contact to convey emotion and elicit response', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'gestures',
			title: criterionName( 'gestures' ),
			levels: [
				__( 'Uses very distracting gestures or no gestures', 'tm-meeting-tools' ),
				__( 'Uses somewhat distracting or limited gestures', 'tm-meeting-tools' ),
				__( 'Uses physical gestures effectively', 'tm-meeting-tools' ),
				__( 'Uses physical gestures as a tool to enhance speech', 'tm-meeting-tools' ),
				__( 'Fully integrates physical gestures with content to deliver an exemplary speech', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'audience_awareness',
			title: criterionName( 'audience_awareness' ),
			levels: [
				__( 'Makes little or no attempt to engage audience or meet audience needs', 'tm-meeting-tools' ),
				__( 'Audience engagement or awareness of audience requires further practice', 'tm-meeting-tools' ),
				__( 'Demonstrates awareness of audience engagement and needs', 'tm-meeting-tools' ),
				__( 'Is fully aware of audience engagement/needs and responds effectively', 'tm-meeting-tools' ),
				__( 'Engages audience completely and anticipates audience needs', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'comfort_level',
			title: criterionName( 'comfort_level' ),
			levels: [
				__( 'Appears highly uncomfortable with the audience', 'tm-meeting-tools' ),
				__( 'Appears uncomfortable with the audience', 'tm-meeting-tools' ),
				__( 'Appears comfortable with the audience', 'tm-meeting-tools' ),
				__( 'Appears fully at ease with the audience', 'tm-meeting-tools' ),
				__( 'Appears completely self-assured with the audience', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'interest',
			title: criterionName( 'interest' ),
			levels: [
				__( 'Content is neither interesting nor well-constructed', 'tm-meeting-tools' ),
				__( 'Content is interesting but not well-constructed or is well-constructed but not interesting', 'tm-meeting-tools' ),
				__( 'Engages audience with interesting, well-constructed content', 'tm-meeting-tools' ),
				__( 'Engages audience with highly compelling, well-constructed content', 'tm-meeting-tools' ),
				__( 'Fully engages audience with exemplary, well-constructed content', 'tm-meeting-tools' ),
			],
		},
		{
			key: 'well_supported',
			title: criterionName( 'well_supported' ),
			levels: [
				__( 'Speech content is unrelated to the topic of the speech', 'tm-meeting-tools' ),
				__( 'Speech contains content that supports the topic though some content may seem disconnected', 'tm-meeting-tools' ),
				__( 'Speech topic is well-supported by content of speech', 'tm-meeting-tools' ),
				__( 'Speech is excellent with a topic that is well-supported by content of the speech', 'tm-meeting-tools' ),
				__( 'Delivers exemplary speech with a topic that is well-supported by content of the speech', 'tm-meeting-tools' ),
			],
		},
	];

	const NEXT_TIME = __( 'Try this next time', 'tm-meeting-tools' );

	// The criteria, then one last step for "Try this next time".
	const STEPS = CRITERIA.length + 1;

	/** Level name, its definition and stars (1-5) for a criterion, or null when not rated yet. */
	function ratingOf( criterion, key ) {
		const i = LEVELS.findIndex( ( l ) => l.key === key );
		return i < 0 ? null : { label: LEVELS[ i ].label, def: criterion.levels[ i ], stars: i + 1 };
	}

	/** "★★★☆☆" as text, for the readable copy. */
	const starText = ( n ) => '★'.repeat( n ) + '☆'.repeat( 5 - n );

	/** Stars as an element: the level name is the tooltip, screen readers hear "3 of 5 stars". */
	function starsEl( n, label ) {
		const text = sprintf( __( '%d of 5 stars', 'tm-meeting-tools' ), n );
		return h(
			'span',
			{ class: 'tmmt-stars-view', role: 'img', 'aria-label': label ? text + ', ' + label : text, title: label || text },
			h( 'span', { class: 'tmmt-star-on' }, '★'.repeat( n ) ),
			h( 'span', { class: 'tmmt-star-off' }, '★'.repeat( 5 - n ) )
		);
	}

	/** One criterion as text: title, stars and level with its definition, comment below. */
	function criterionText( ev, c ) {
		const r = ratingOf( c, ev.ratings[ c.key ] );
		const note = ( ev.comments[ c.key ] || '' ).trim();
		if ( ! r && ! note ) {
			return '';
		}
		const head = c.title + ': ' + ( r ? starText( r.stars ) + ' ' + r.label + ' (' + r.def + ')' : '-' );
		return note ? head + '\n' + note : head;
	}

	/** The evaluation as data for the server: { criteria: { key: 1-5 }, comments: { key: text }, tip }. */
	function asData( ev ) {
		const criteria = {};
		const comments = {};
		CRITERIA.forEach( ( c ) => {
			const r = ratingOf( c, ev.ratings[ c.key ] );
			if ( r ) {
				criteria[ c.key ] = r.stars;
			}
			const note = ( ev.comments[ c.key ] || '' ).trim();
			if ( note ) {
				comments[ c.key ] = note;
			}
		} );
		return { criteria, comments, tip: ( ev.challenge || '' ).trim() };
	}

	/** The evaluation as plain text, for the results page and the speaker's feedback. */
	function asText( ev, title ) {
		const lines = CRITERIA.map( ( c ) => criterionText( ev, c ) ).filter( Boolean );
		if ( title ) {
			lines.unshift( __( 'Speech title', 'tm-meeting-tools' ) + ': ' + title );
		}
		const next = ( ev.challenge || '' ).trim();
		if ( next ) {
			lines.push( NEXT_TIME + ':\n' + next );
		}
		return lines.join( '\n\n' );
	}

	/**
	 * The rated criteria split like a feedback sandwich: the two strongest, the two weakest, and the
	 * third strongest to close on. Ties keep the form's order.
	 */
	function sandwich( ev ) {
		const level = ( c ) => LEVELS.findIndex( ( l ) => l.key === ev.ratings[ c.key ] );
		const sorted = CRITERIA.filter( ( c ) => level( c ) >= 0 )
			.map( ( c, i ) => ( { c, i } ) )
			.sort( ( a, b ) => level( b.c ) - level( a.c ) || a.i - b.i )
			.map( ( x ) => x.c );
		const rest = sorted.slice( 2 );
		return { strong: sorted.slice( 0, 2 ), weak: rest.slice( -2 ).reverse(), closing: rest.length > 2 ? rest[ 0 ] : null };
	}

	function mount( panel, ctx ) {
		const key = 'tmmt_se_' + ctx.meeting.id;
		const saved = store.get( key, {} );
		const st = { sel: saved.sel || 0, step: saved.step || 0, evals: saved.evals || {} };
		const timers = {};
		let queue = Promise.resolve();
		const persist = () => store.set( key, { sel: st.sel, step: st.step, evals: st.evals } );
		// Identifies this phone to the server, which lets only one phone evaluate a speech at a time.
		let token = store.get( 'tmmt_device', '' );
		if ( ! token ) {
			token = window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : String( Math.random() ).slice( 2 ) + Date.now();
			store.set( 'tmmt_device', token );
		}
		// Speeches someone is evaluating: [{ agenda_item_id, mine }]. Null until loaded.
		let claims = null;
		const claimOf = ( id ) => ( claims || [] ).find( ( c ) => c.agenda_item_id === id );

		const speakers = () => ctx.meeting.agenda.filter( ( i ) => i.category === 'speech' && i.person_name );
		// The nth evaluator on the agenda evaluates the nth speaker.
		const evaluatorFor = ( speech ) => {
			const evaluators = ctx.meeting.agenda.filter( ( i ) => /evaluator/i.test( i.label ) && ! /general/i.test( i.label ) );
			const e = evaluators[ speakers().indexOf( speech ) ];
			return e ? e.person_name : '';
		};
		const evalOf = ( id ) => {
			if ( ! st.evals[ id ] ) {
				st.evals[ id ] = { ratings: {}, comments: {}, challenge: '', submitted: false };
			}
			return st.evals[ id ];
		};

		/** Saves one speaker's evaluation shortly after the last change; saves run one after another. */
		function schedule( id ) {
			persist();
			clearTimeout( timers[ id ] );
			timers[ id ] = setTimeout( () => ( queue = queue.then( () => send( id ) ) ), 600 );
		}

		/** Saves the evaluation as data plus readable text; with `remove` nothing, which deletes the stored one. */
		async function send( id, remove = false ) {
			const speech = speakers().find( ( i ) => i.id === id );
			// The speech was taken off the agenda: nothing left to save the evaluation on.
			if ( ! speech ) {
				return;
			}
			const input = {
				meeting_id: ctx.meeting.id,
				agenda_item_id: id,
				giver_name: evaluatorFor( speech ),
				body: remove ? '' : asText( evalOf( id ), speech.speech_title ),
				token,
			};
			if ( ! remove ) {
				input.ratings = asData( evalOf( id ) );
			}
			const { error } = await run( 'save-speech-evaluation', input );
			if ( error && error.code === 'tmmt_claim_lost' ) {
				if ( ! remove ) {
					lost( id );
				}
			} else if ( error ) {
				ctx.error( error.message );
				if ( error.status === 401 || error.status === 403 ) {
					T.setUnlocked( false );
				}
			}
		}

		/** This phone no longer holds the speech (an admin reset it): drop the local evaluation. */
		function lost( id ) {
			clearTimeout( timers[ id ] );
			delete st.evals[ id ];
			if ( st.sel === id ) {
				st.sel = 0;
				st.step = 0;
			}
			persist();
			ctx.error( __( 'This evaluation was reset by an admin, or someone else is evaluating this speech.', 'tm-meeting-tools' ) );
			draw();
		}

		let shownClaims = '';
		// Bumped on every claim: a claims list fetched before this phone claimed a speech doesn't know the
		// claim yet and would otherwise make the fresh evaluation look "lost".
		let claimSeq = 0;
		async function loadClaims() {
			const seq = claimSeq;
			const { data } = await run( 'list-speech-evaluation-claims', { meeting_id: ctx.meeting.id, token }, 'read' );
			if ( ! data || seq !== claimSeq ) {
				return;
			}
			claims = data.claims;
			const mine = claimOf( st.sel );
			if ( st.sel && st.evals[ st.sel ] && ! ( mine && mine.mine ) ) {
				lost( st.sel );
			} else if ( ! st.sel && JSON.stringify( claims ) !== shownClaims ) {
				// Only the speaker list shows the claims; redraw it when they changed.
				draw();
			}
			shownClaims = JSON.stringify( claims );
		}

		async function start( id ) {
			const { error } = await run( 'claim-speech-evaluation', { meeting_id: ctx.meeting.id, agenda_item_id: id, token } );
			if ( error ) {
				ctx.error( error.message );
				loadClaims();
				return;
			}
			++claimSeq;
			claims = ( claims || [] ).filter( ( c ) => c.agenda_item_id !== id ).concat( [ { agenda_item_id: id, mine: true } ] );
			go( id, 0 );
		}

		function go( sel, step ) {
			st.sel = sel;
			st.step = step;
			persist();
			draw();
		}

		function intro() {
			const speech = speakers().find( ( i ) => i.id === st.sel );
			const blank = '________';
			return h(
				'div',
				{ class: 'tmmt-se-intro' },
				// The evaluator gives a report rather than introducing a role: an opening and some tips.
				T.helpCard(
					'speech-evaluator',
					__( 'How to give your report', 'tm-meeting-tools' ),
					h( 'p', null, h( 'strong', null, __( 'You could start like this:', 'tm-meeting-tools' ) ) ),
					h(
						'p',
						null,
						sprintf(
							/* translators: 1: speaker name, 2: speech title; blanks until a speech is chosen. */
							__( '"Dear members and guests. Tonight I had the pleasure of evaluating %1$s and the speech \'%2$s\'. The goal of the speech was ________. What I liked most was ________."', 'tm-meeting-tools' ),
							( speech && speech.person_name ) || blank,
							( speech && speech.speech_title ) || blank
						)
					),
					h( 'p', null, h( 'strong', null, __( 'Tips', 'tm-meeting-tools' ) ) ),
					h(
						'ul',
						null,
						h( 'li', null, __( 'Talk to the audience about the speaker by name ("Anna opened with a question"), not "you".', 'tm-meeting-tools' ) ),
						h( 'li', null, __( 'Start with strengths, then one or two things to improve.', 'tm-meeting-tools' ) ),
						h( 'li', null, __( 'Give a concrete moment from the speech as an example.', 'tm-meeting-tools' ) ),
						h( 'li', null, __( 'Say it as your own view ("I would have liked..."), not as a fact.', 'tm-meeting-tools' ) ),
						h( 'li', null, __( 'Conclude by repeating the strongest improvement hints.', 'tm-meeting-tools' ) )
					)
				),
				h(
					'details',
					{ class: 'tmmt-se-about' },
					h( 'summary', null, __( 'About this speech', 'tm-meeting-tools' ) ),
					h(
						'ul',
						null,
						h( 'li', null, __( 'This presentation should not be a direct reading of the presentation outline.', 'tm-meeting-tools' ) ),
						h( 'li', null, __( 'Use of visual aids should support and not distract from the presentation topic.', 'tm-meeting-tools' ) )
					)
				)
			);
		}

		/**
		 * The rating for one criterion: five stars like the General Evaluator's, and below them what the
		 * chosen level means. Nothing is shown below until a star is chosen.
		 */
		function choices( speech, c ) {
			const ev = evalOf( speech.id );
			const r = ratingOf( c, ev.ratings[ c.key ] );
			const pick = ( k ) => {
				// Tapping the chosen star again clears the rating.
				ev.ratings[ c.key ] = ev.ratings[ c.key ] === k ? '' : k;
				schedule( speech.id );
				draw();
			};
			const star = ( l, i ) =>
				h(
					'button',
					{
						type: 'button',
						class: 'tmmt-ge-star tmmt-se-star' + ( r && i < r.stars ? ' tmmt-ge-star--on' : '' ),
						role: 'radio',
						'data-star': i + 1,
						'aria-checked': String( ev.ratings[ c.key ] === l.key ),
						'aria-label': sprintf( __( '%d of 5 stars', 'tm-meeting-tools' ), i + 1 ) + ', ' + l.label,
						title: l.label,
						onclick: () => pick( l.key ),
					},
					'★'
				);
			return [
				h( 'div', { class: 'tmmt-ge-stars tmmt-se-stars', role: 'radiogroup', 'aria-label': sprintf( __( 'Rating for %s', 'tm-meeting-tools' ), c.title ) }, LEVELS.map( star ) ),
				r ? h( 'p', { class: 'tmmt-se-meaning', 'aria-live': 'polite' }, h( 'strong', null, __( 'Meaning:', 'tm-meeting-tools' ) ), ' ' + r.def ) : null,
			];
		}

		/**
		 * A notes box that saves while typing. Nothing is redrawn, so typing is not interrupted.
		 * It has no visible label: the placeholder (if any) says what goes in, and screen readers get `name`.
		 */
		function notes( speech, id, name, placeholder, value, onchange ) {
			return [
				h( 'textarea', {
					class: 'tmmt-input',
					id,
					'aria-label': name,
					placeholder,
					rows: 3,
					maxlength: 2000,
					value,
					oninput: ( e ) => {
						onchange( e.target.value );
						schedule( speech.id );
						updateNext( speech );
					},
				} ),
			];
		}

		/** A criterion step is done once a level is chosen and a comment is written; the last once "Try this next time" is. */
		function stepDone( speech ) {
			const ev = evalOf( speech.id );
			const c = CRITERIA[ st.step ];
			return c ? !! ev.ratings[ c.key ] && !! ( ev.comments[ c.key ] || '' ).trim() : !! ( ev.challenge || '' ).trim();
		}

		// Typing redraws nothing, so the Next / Submit button's state is updated here.
		function updateNext( speech ) {
			const btn = panel.querySelector( '.tmmt-se-next' );
			if ( btn ) {
				btn.disabled = ! stepDone( speech );
			}
		}

		function submit( speech ) {
			evalOf( speech.id ).submitted = true;
			clearTimeout( timers[ speech.id ] );
			persist();
			queue = queue.then( () => send( speech.id ) );
			draw();
		}

		/** Throws the evaluation away (here and on the server) and goes back to choosing a speaker. */
		function abort( speech ) {
			if ( ! window.confirm( __( 'Abort this evaluation? Everything you entered for this speaker is deleted.', 'tm-meeting-tools' ) ) ) {
				return;
			}
			clearTimeout( timers[ speech.id ] );
			delete st.evals[ speech.id ];
			queue = queue.then( () => send( speech.id, true ) ).then( loadClaims );
			go( 0, 0 );
		}

		const abortButton = ( speech ) => h( 'button', { type: 'button', class: 'tmmt-btn tmmt-btn--block tmmt-se-abort', onclick: () => abort( speech ) }, __( 'Abort evaluation', 'tm-meeting-tools' ) );

		/** First step: who is evaluated. */
		function pickView( list ) {
			return h(
				'div',
				{ class: 'tmmt-timer-box' },
				h( 'p', { class: 'tmmt-card-person' }, __( 'Whose speech are you evaluating?', 'tm-meeting-tools' ) ),
				h(
					'div',
					{ class: 'tmmt-se-choices' },
					list.map( ( i, n ) => {
						const c = claimOf( i.id );
						// Greyed out while someone else evaluates this speech.
						const taken = !! c && ! c.mine;
						return h(
							'button',
							{
								type: 'button',
								class: 'tmmt-se-choice tmmt-se-speaker',
								disabled: taken,
								onclick: () => start( i.id ),
							},
							h( 'strong', null, sprintf( __( 'Speaker %d', 'tm-meeting-tools' ), n + 1 ) + ' - ' + i.person_name ),
							i.speech_title ? h( 'span', { class: 'tmmt-muted' }, i.speech_title ) : null,
							taken ? h( 'span', { class: 'tmmt-muted' }, __( 'Someone else is evaluating this speech.', 'tm-meeting-tools' ) ) : null
						);
					} )
				)
			);
		}

		function edit( speech ) {
			evalOf( speech.id ).submitted = false;
			go( speech.id, 0 );
		}

		function stepView( speech ) {
			const ev = evalOf( speech.id );
			const c = CRITERIA[ st.step ];
			// Small line under the heading: which speech (title from the agenda) and whose.
			const whose = h( 'p', { class: 'tmmt-se-whose' }, speech.speech_title ? sprintf( __( '“%1$s” by %2$s', 'tm-meeting-tools' ), speech.speech_title, speech.person_name ) : sprintf( __( 'Speech by %s', 'tm-meeting-tools' ), speech.person_name ) );
			if ( c ) {
				return [
					h( 'div', { class: 'tmmt-se-criterion' }, h( 'p', { class: 'tmmt-se-criterion-title' }, sprintf( __( 'Evaluate: %s', 'tm-meeting-tools' ), c.title ) ), whose ),
					choices( speech, c ),
					notes( speech, 'tmmt-se-comment', __( 'Comments', 'tm-meeting-tools' ), __( 'Comments...', 'tm-meeting-tools' ), ev.comments[ c.key ] || '', ( v ) => ( ev.comments[ c.key ] = v ) ),
				];
			}
			return [
				h( 'div', { class: 'tmmt-se-criterion' }, h( 'p', { class: 'tmmt-se-criterion-title' }, NEXT_TIME ), whose, h( 'p', { class: 'tmmt-muted' }, __( 'What is one thing the speaker could try next time to make their speech even stronger?', 'tm-meeting-tools' ) ) ),
				notes( speech, 'tmmt-se-challenge', NEXT_TIME, null, ev.challenge, ( v ) => ( ev.challenge = v ) ),
			];
		}

		/** The submitted evaluation as a feedback sandwich: two strengths, two things to improve, one more strength, then the tip. */
		function report( speech ) {
			const ev = evalOf( speech.id );
			const parts = sandwich( ev );
			// One list in sandwich order. The criterion is a small muted heading with an icon (strength or
			// to improve); the evaluator's comment is the main text. Icons are static SVG markup, so innerHTML is safe.
			const svg = ( d ) => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + d + '</svg>';
			const icons = {
				good: svg( '<path d="M20 6 9 17l-5-5"/>' ),
				improve: svg( '<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>' ),
				next: svg( '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>' ),
			};
			const labels = { good: __( 'Strength', 'tm-meeting-tools' ), improve: __( 'To improve', 'tm-meeting-tools' ), next: NEXT_TIME };
			const row = ( type, title, note, stars ) => {
				const icon = h( 'span', { class: 'tmmt-se-icon tmmt-se-icon--' + type, role: 'img', 'aria-label': labels[ type ] } );
				icon.innerHTML = icons[ type ];
				return h(
					'li',
					{ class: 'tmmt-se-item tmmt-se-item--' + type },
					icon,
					h(
						'div',
						{ class: 'tmmt-se-item-body' },
						h( 'p', { class: 'tmmt-se-item-head' }, title, stars ? ' ' : null, stars || null ),
						note ? h( 'p', { class: 'tmmt-se-item-note' }, note ) : null
					)
				);
			};
			const criterion = ( type ) => ( c ) => {
				const r = ratingOf( c, ev.ratings[ c.key ] );
				return row( type, c.title, ( ev.comments[ c.key ] || '' ).trim(), starsEl( r.stars, r.label ) );
			};
			const next = ( ev.challenge || '' ).trim();
			return h(
				'div',
				{ class: 'tmmt-live-report tmmt-se-report' },
				h( 'h3', { class: 'tmmt-h' }, sprintf( __( 'Speech evaluation for %s', 'tm-meeting-tools' ), speech.person_name ) ),
				speech.speech_title ? h( 'p', { class: 'tmmt-muted' }, speech.speech_title ) : null,
				h(
					'ul',
					{ class: 'tmmt-se-items' },
					parts.strong.map( criterion( 'good' ) ),
					parts.weak.map( criterion( 'improve' ) ),
					parts.closing ? criterion( 'good' )( parts.closing ) : null,
					next ? row( 'next', NEXT_TIME, next ) : null
				),
				h( 'button', { type: 'button', class: 'tmmt-btn tmmt-btn--block', onclick: () => edit( speech ) }, __( 'Edit evaluation', 'tm-meeting-tools' ) ),
				abortButton( speech )
			);
		}

		function draw() {
			// Once the meeting is closed the evaluation is wiped from this phone, so nobody can open it later.
			if ( ctx.meeting.status === 'completed' ) {
				Object.values( timers ).forEach( clearTimeout );
				st.evals = {};
				store.remove( key );
				panel.replaceChildren( h( 'div', { class: 'tmmt-se' }, h( 'h3', { class: 'tmmt-h' }, __( 'Speech Evaluator', 'tm-meeting-tools' ) ), h( 'p', { class: 'tmmt-empty' }, __( 'This meeting is closed. Speech evaluations are no longer shown.', 'tm-meeting-tools' ) ) ) );
				return;
			}
			const list = speakers();
			if ( ! list.length ) {
				panel.replaceChildren( h( 'div', { class: 'tmmt-se' }, h( 'h3', { class: 'tmmt-h' }, __( 'Speech Evaluator', 'tm-meeting-tools' ) ), intro(), h( 'p', { class: 'tmmt-empty' }, __( 'There are no speakers on the agenda yet.', 'tm-meeting-tools' ) ) ) );
				return;
			}
			const idx = list.findIndex( ( i ) => i.id === st.sel );
			if ( idx < 0 ) {
				panel.replaceChildren( h( 'div', { class: 'tmmt-se' }, h( 'h3', { class: 'tmmt-h' }, __( 'Speech Evaluator', 'tm-meeting-tools' ) ), intro(), pickView( list ) ) );
				return;
			}
			const speech = list[ idx ];
			const last = st.step === STEPS - 1;
			// Once submitted only the report shows; the speaker can no longer be switched, only the evaluation aborted.
			const body = evalOf( speech.id ).submitted
				? report( speech )
				: h(
						'div',
						{ class: 'tmmt-timer-box' },
						// h() flattens one level only; the step view nests arrays (notes box, stars and meaning).
						stepView( speech ).flat( 2 ),
						h(
							'div',
							{ class: 'tmmt-nav-row' },
							// The last step only submits: going back is done with "Edit evaluation" in the report.
							last ? null : h( 'button', { type: 'button', class: 'tmmt-btn', onclick: () => go( speech.id, st.step - 1 ), disabled: st.step === 0 }, __( 'Previous', 'tm-meeting-tools' ) ),
							h( 'button', { type: 'button', class: 'tmmt-btn tmmt-btn--primary tmmt-se-next', onclick: () => ( last ? submit( speech ) : go( speech.id, st.step + 1 ) ), disabled: ! stepDone( speech ) }, last ? __( 'Submit', 'tm-meeting-tools' ) : __( 'Next', 'tm-meeting-tools' ) )
						),
						abortButton( speech )
				  );
			panel.replaceChildren( h( 'div', { class: 'tmmt-se' }, h( 'h3', { class: 'tmmt-h' }, __( 'Speech Evaluator', 'tm-meeting-tools' ) ), intro(), body ) );
		}

		let shown = '';
		const signature = () => JSON.stringify( [ ctx.meeting.status, speakers().map( ( i ) => [ i.id, i.person_name, i.speech_title ] ) ] );

		// After a reload only redraw when the speakers changed, so typing is not interrupted for nothing.
		function refresh() {
			if ( signature() !== shown ) {
				shown = signature();
				draw();
			}
		}

		shown = signature();
		draw();
		loadClaims();
		// Keep the taken speeches current, and notice an admin reset while filling in.
		setInterval( () => panel.isConnected && panel.offsetParent && loadClaims(), 15000 );
		return { refresh };
	}

	T.tools[ 'speech-evaluator' ] = { mount };
} )( window.TMMT );
