/**
 * Section links (class-tmmt-anchors.php): a "#" button next to every heading and details summary with an
 * id copies the link to that section; a #hash in the address opens the collapsed <details> around its
 * target and scrolls there. No dependencies.
 */
( function () {
	const t = window.tmmtAnchors || { copy: 'Copy link to this section', copied: 'Link copied' };

	function copy( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		// Old browsers and plain http: the textarea trick.
		const ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		try {
			document.execCommand( 'copy' );
		} finally {
			ta.remove();
		}
		return Promise.resolve();
	}

	function addButton( host, id ) {
		const btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'tmmt-anchor';
		btn.textContent = '#';
		btn.setAttribute( 'aria-label', t.copy );
		btn.title = t.copy;
		btn.addEventListener( 'click', ( e ) => {
			// Inside a <summary> a click would also open or close the section.
			e.preventDefault();
			e.stopPropagation();
			const url = location.href.split( '#' )[ 0 ] + '#' + encodeURIComponent( id );
			copy( url ).then( () => {
				let msg = host.querySelector( '.tmmt-anchor-msg' );
				if ( ! msg ) {
					msg = document.createElement( 'span' );
					msg.className = 'tmmt-anchor-msg';
					msg.setAttribute( 'role', 'status' );
					host.appendChild( msg );
				}
				msg.textContent = t.copied;
				clearTimeout( msg.tmmtTimer );
				msg.tmmtTimer = setTimeout( () => msg.remove(), 2000 );
			} );
		} );
		host.appendChild( btn );
	}

	function openHash() {
		let id = '';
		try {
			id = decodeURIComponent( location.hash.slice( 1 ) );
		} catch ( e ) {
			return;
		}
		const el = id && document.getElementById( id );
		if ( ! el ) {
			return;
		}
		let opened = false;
		for ( let p = el; p; p = p.parentElement ) {
			if ( p.tagName === 'DETAILS' && ! p.open ) {
				p.open = true;
				opened = true;
			}
		}
		if ( opened ) {
			el.scrollIntoView();
		}
	}

	function init() {
		// Heading blocks, headings with an id in the post content (older pages), and details blocks.
		const sel = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ].map( ( h ) => `${ h }.wp-block-heading[id], .entry-content ${ h }[id], .wp-block-post-content ${ h }[id]` ).join( ', ' );
		new Set( document.querySelectorAll( sel + ', details.wp-block-details[id] > summary' ) ).forEach( ( h ) => {
			addButton( h, h.id || h.parentElement.id );
		} );
		openHash();
	}

	window.addEventListener( 'hashchange', openHash );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
