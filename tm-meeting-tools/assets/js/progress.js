/**
 * Progress page: the path dropdown opens the chosen path right away, and the goal form only shows the
 * target field that fits the chosen goal type. Without JavaScript all fields show and a button submits.
 */
( function () {
	document.querySelectorAll( '.tmmt-path-form select' ).forEach( function ( select ) {
		select.addEventListener( 'change', function () {
			select.form.submit();
		} );
	} );
	document.querySelectorAll( '.tmmt-goal-fields' ).forEach( function ( box ) {
		var type = box.querySelector( 'select[name="goal_type"]' );
		if ( ! type ) {
			return;
		}
		var show = function () {
			box.setAttribute( 'data-goal-type', type.value );
		};
		type.addEventListener( 'change', show );
		show();
	} );
} )();
