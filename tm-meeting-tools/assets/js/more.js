/**
 * "Show more" under a long meeting text (meeting page and upcoming meetings list): the text starts
 * as two lines, and the button appears only when that cuts something off.
 */
( function () {
	const clamped = 'tmmt-description--clamped';
	document.querySelectorAll( '.tmmt-more' ).forEach( ( more ) => {
		const text = document.getElementById( more.getAttribute( 'aria-controls' ) );
		if ( ! text ) {
			return;
		}
		const showMore = more.textContent;
		let open = false;
		function fit() {
			// Nothing to measure while a tool page hides the text; the next resize or visit measures again.
			if ( open || text.classList.contains( 'tmmt-off-agenda' ) ) {
				return;
			}
			text.classList.add( clamped );
			more.hidden = text.scrollHeight <= text.clientHeight + 1;
			// A text that fits keeps its own line breaks.
			text.classList.toggle( clamped, ! more.hidden );
		}
		more.addEventListener( 'click', () => {
			open = ! open;
			text.classList.toggle( clamped, ! open );
			more.setAttribute( 'aria-expanded', String( open ) );
			more.textContent = open ? more.dataset.less : showMore;
		} );
		// The number of lines depends on the width (turning the phone).
		window.addEventListener( 'resize', fit );
		fit();
	} );
} )();
