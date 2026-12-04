/**
 * Progress page: the path dropdown opens the chosen path right away; the goal form only shows the target
 * field that fits the chosen goal type, and the deadline's earliest date (min + the note below it) follows
 * the goal. The dates come from the server (data-earliest, TMMT_Goals::earliest_deadlines()), which checks
 * them again on save. Also opens the dialogs and saves the settings boxes on change. Without JavaScript
 * all fields show and a button submits the path.
 */
( function () {
	var t = window.tmmtProgress || {};

	// Y-m-d plus days, in UTC so a daylight saving switch can't shift the date.
	function addDays( ymd, days ) {
		var d = new Date( ymd + 'T12:00:00Z' );
		d.setUTCDate( d.getUTCDate() + days );
		return d.toISOString().slice( 0, 10 );
	}

	function label( ymd ) {
		var d = new Date( ymd + 'T12:00:00Z' );
		try {
			return d.toLocaleDateString( t.locale || undefined, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' } );
		} catch ( e ) {
			return ymd;
		}
	}

	// Binds everything inside root: the page, and later each swapped-in mentee view.
	function init( root ) {
		root.querySelectorAll( '.tmmt-path-form select' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				select.form.submit();
			} );
		} );

		root.querySelectorAll( '[data-tmmt-dialog]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var dialog = document.getElementById( button.getAttribute( 'data-tmmt-dialog' ) );
				if ( dialog ) {
					dialog.showModal();
				}
			} );
		} );

		// The two tabs of the settings dialog.
		root.querySelectorAll( '.tmmt-dialog-tabs' ).forEach( function ( list ) {
			list.addEventListener( 'click', function ( e ) {
				if ( ! e.target.matches( '[role="tab"]' ) ) {
					return;
				}
				list.querySelectorAll( '[role="tab"]' ).forEach( function ( tab ) {
					var on = tab === e.target;
					tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
					document.getElementById( tab.getAttribute( 'aria-controls' ) ).hidden = ! on;
				} );
			} );
		} );

		// Settings save as soon as a box is ticked or a choice changes; sent in the background so the dialog stays open.
		root.querySelectorAll( '.tmmt-autosave' ).forEach( function ( form ) {
			var state = form.querySelector( '.tmmt-autosave-state' );
			form.addEventListener( 'change', function ( e ) {
				state.textContent = '';
				fetch( form.getAttribute( 'action' ), { method: 'POST', body: new URLSearchParams( new FormData( form ) ), credentials: 'same-origin' } )
					.then( function ( response ) {
						// The server redirects back to the page with the result in the address.
						if ( ! response.ok || response.url.indexOf( 'tmmt_msg=saved' ) < 0 ) {
							throw new Error( 'not saved' );
						}
						state.textContent = t.saved || '';
					} )
					.catch( function () {
						if ( 'checkbox' === e.target.type ) {
							e.target.checked = ! e.target.checked;
						}
						state.textContent = t.notSaved || '';
					} );
			} );
		} );

		root.querySelectorAll( '.tmmt-goal-fields' ).forEach( function ( box ) {
			var type = box.querySelector( 'select[name="goal_type"]' );
			if ( ! type ) {
				return;
			}
			var map = {};
			try {
				map = JSON.parse( box.getAttribute( 'data-earliest' ) || '{}' );
			} catch ( e ) {}
			var date = box.querySelector( 'input[name="deadline"]' );
			var note = box.querySelector( '.tmmt-earliest' );
			var level = box.querySelector( 'select[name="target_level"]' );
			var count = box.querySelector( 'input[name="target_count"]' );
			var role = box.querySelector( 'select[name="target_role"]' );

			function earliest() {
				switch ( type.value ) {
					case 'complete_level':
						return map.complete_level && map.complete_level[ level.value ];
					case 'complete_path':
						return map.complete_path;
					case 'speeches':
						return addDays( map.today, Math.max( 1, Math.min( 50, parseInt( count.value, 10 ) || 1 ) ) * map.step_days );
					case 'first_role':
						return map.first_role && map.first_role[ role.value ];
				}
				return map.today;
			}

			function update() {
				box.setAttribute( 'data-goal-type', type.value );
				if ( ! date || ! map.today ) {
					return;
				}
				var min = earliest() || map.today;
				date.min = min;
				if ( note ) {
					var text = 'first_role' === type.value ? t.earliestRole : t.earliest;
					note.textContent = 'event' === type.value || 'contest' === type.value || ! text ? '' : text.replace( '%s', label( min ) );
				}
			}

			[ type, level, count, role ].forEach( function ( el ) {
				if ( el ) {
					el.addEventListener( 'change', update );
					el.addEventListener( 'input', update );
				}
			} );
			update();
		} );
	}

	init( document );

	// The mentee dialog: cards and "All mentees" swap its content without leaving the page.
	var mentees = document.getElementById( 'tmmt-mentees' );
	if ( mentees ) {
		mentees.addEventListener( 'click', function ( e ) {
			var link = e.target.closest( 'a[data-tmmt-pane]' );
			if ( ! link || e.ctrlKey || e.metaKey || e.shiftKey ) {
				return;
			}
			e.preventDefault();
			fetch( link.href, { credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.text();
				} )
				.then( function ( html ) {
					var pane = new DOMParser().parseFromString( html, 'text/html' ).querySelector( '.tmmt-mentee-pane' );
					mentees.querySelector( '.tmmt-mentee-pane' ).replaceWith( pane );
					init( pane );
					mentees.scrollTop = 0;
				} )
				.catch( function () {
					window.location.href = link.href;
				} );
		} );
		if ( mentees.hasAttribute( 'data-tmmt-open' ) ) {
			mentees.showModal();
			var open = mentees.querySelector( '.tmmt-meeting[open]' );
			if ( open ) {
				open.scrollIntoView();
			}
			mentees.addEventListener( 'close', function ( e ) {
				// A goal dialog inside also fires "close".
				if ( e.target === mentees ) {
					window.location.href = mentees.getAttribute( 'data-tmmt-home' );
				}
			} );
		}
	}
} )();
