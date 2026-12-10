/**
 * The Grammarian's own table topic speaker handling, so they don't depend on the timekeeper: on the Table
 * Topics Master a member can be picked or a name typed, which adds that speaker to the agenda.
 */
( function ( T ) {
	const { h, run, __, sprintf } = T;
	const norm = ( name ) => name.trim().replace( /\s+/g, ' ' ).toLowerCase();

	T.tableTopics = function ( ctx, redraw, select ) {
		// Member names to pick from; any other name is a guest.
		let members = [];
		let busy = false;
		let note = '';
		let open = false;

		const isMaster = ( i ) => {
			const role = ctx.tableTopicRole();
			return i.category === 'table_topic' && ( ! role || i.role_type_id !== role.id );
		};
		const unnamed = ( i ) => i.category === 'table_topic' && ! isMaster( i ) && i.is_adhoc && ! i.person_name;
		const isGuest = ( name ) => members.length > 0 && ! members.some( ( m ) => norm( m ) === norm( name ) );

		run( 'list-member-names', null, 'read' ).then( ( { data } ) => data && ( members = data.names ) );

		/** Names the unnamed speaker, or (on the master) adds a new one unless that person is listed already. */
		async function save( item, raw ) {
			const name = raw.trim().replace( /\s+/g, ' ' );
			const role = ctx.tableTopicRole();
			if ( ! name || busy || ! role ) {
				return;
			}
			busy = true;
			// Fresh agenda first: the timekeeper may just have added the same person.
			await ctx.reload();
			let known = ctx.meeting.agenda.find( ( i ) => i.category === 'table_topic' && ! isMaster( i ) && norm( i.person_name ) === norm( name ) );
			let error = null;
			if ( ! known && ! isMaster( item ) ) {
				( { data: known, error } = await run( 'update-agenda-item', { item_id: item.id, person_name: name, is_guest: isGuest( name ) } ) );
			} else if ( ! known ) {
				const input = { meeting_id: ctx.meeting.id, role_type_id: role.id, person_name: name, is_guest: isGuest( name ) };
				const all = ctx.meeting.agenda.filter( ( i ) => i.category === 'table_topic' );
				if ( all.length ) {
					input.after_item_id = all[ all.length - 1 ].id;
				}
				( { data: known, error } = await run( 'add-agenda-item', input ) );
			}
			busy = false;
			if ( error ) {
				ctx.error( error.message );
				return;
			}
			/* translators: %s: speaker name. */
			note = known.is_guest ? sprintf( __( '%s was added as a guest. Guests are not counted.', 'tm-meeting-tools' ), name ) : '';
			const input = document.getElementById( 'tmmt-ah-tt' );
			if ( input ) {
				input.value = '';
				input.blur();
			}
			await ctx.reload();
			if ( known.is_guest ) {
				redraw();
			} else {
				select( known.id );
			}
		}

		function field( item ) {
			if ( ! isMaster( item ) && ! unnamed( item ) ) {
				return null;
			}
			const list = h( 'ul', { class: 'tmmt-suggest', id: 'tmmt-ah-suggest', role: 'listbox', hidden: true } );
			const input = h( 'input', {
				class: 'tmmt-input',
				id: 'tmmt-ah-tt',
				type: 'text',
				role: 'combobox',
				'aria-controls': 'tmmt-ah-suggest',
				'aria-expanded': 'false',
				autocomplete: 'off',
				maxlength: 190,
				placeholder: __( 'Name', 'tm-meeting-tools' ),
				onfocus: () => draw( '' ),
				onclick: () => ! open && draw( '' ),
				oninput: ( e ) => draw( e.target.value ),
				onblur: () => close(),
			} );
			function close() {
				open = false;
				list.hidden = true;
				input.setAttribute( 'aria-expanded', 'false' );
			}
			function draw( typed ) {
				const q = norm( typed );
				const found = members.filter( ( m ) => ! q || norm( m ).startsWith( q ) || norm( m ).includes( ' ' + q ) );
				list.replaceChildren(
					...found.map( ( name ) =>
						h(
							'li',
							{
								role: 'option',
								// Keeps the focus in the input, so the list is not closed before the click arrives.
								onmousedown: ( e ) => e.preventDefault(),
								onclick: () => save( item, name ),
							},
							name
						)
					)
				);
				open = found.length > 0;
				list.hidden = ! open;
				input.setAttribute( 'aria-expanded', String( open ) );
			}
			return h(
				'form',
				{
					class: 'tmmt-tt-field',
					onsubmit: ( e ) => {
						e.preventDefault();
						save( item, input.value );
					},
				},
				h( 'label', { class: 'tmmt-label', for: 'tmmt-ah-tt' }, __( 'Table topic speaker', 'tm-meeting-tools' ) ),
				h( 'div', { class: 'tmmt-row' }, h( 'div', { class: 'tmmt-combo' }, input, list ), h( 'button', { type: 'submit', class: 'tmmt-btn' }, __( 'Add', 'tm-meeting-tools' ) ) ),
				note ? h( 'p', { class: 'tmmt-muted', role: 'status' }, note ) : null
			);
		}

		/** Call before a redraw; the returned function puts back a half-typed name. */
		function keepTyping( panel ) {
			const old = panel.querySelector( '#tmmt-ah-tt' );
			if ( ! old || ! old.value ) {
				return () => {};
			}
			const value = old.value;
			const focused = document.activeElement === old;
			return () => {
				const input = panel.querySelector( '#tmmt-ah-tt' );
				if ( input ) {
					input.value = value;
					if ( focused ) {
						input.focus();
					}
				}
			};
		}

		/** From a table topic speaker straight back to the master, to add the next one. */
		function nextButton( item, list ) {
			const master = list.find( isMaster );
			if ( item.category !== 'table_topic' || isMaster( item ) || ! master ) {
				return null;
			}
			return h(
				'button',
				{
					type: 'button',
					class: 'tmmt-btn',
					onclick: () => {
						note = '';
						select( master.id );
					},
				},
				__( 'Next Table Topic Speaker', 'tm-meeting-tools' )
			);
		}

		return { field, keepTyping, nextButton, unnamed };
	};
} )( window.TMMT );
