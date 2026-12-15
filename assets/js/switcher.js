/**
 * Mloun Translate - language switcher behaviour.
 */
( function () {
	'use strict';

	function closeAll( except ) {
		document.querySelectorAll( '.mt-switch-dropdown.is-open' ).forEach( function ( dd ) {
			if ( dd !== except ) {
				dd.classList.remove( 'is-open' );
				var btn = dd.querySelector( '.mt-switch-toggle' );
				if ( btn ) {
					btn.setAttribute( 'aria-expanded', 'false' );
				}
			}
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var toggle = e.target.closest ? e.target.closest( '.mt-switch-toggle' ) : null;

		if ( toggle ) {
			e.preventDefault();
			var dd = toggle.closest( '.mt-switch-dropdown' );
			var open = dd.classList.contains( 'is-open' );
			closeAll( dd );
			dd.classList.toggle( 'is-open', ! open );
			toggle.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
			return;
		}

		var inside = e.target.closest ? e.target.closest( '.mt-switch-dropdown' ) : null;
		if ( ! inside ) {
			closeAll( null );
		}
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			closeAll( null );
		}
		if ( ( e.key === 'Enter' || e.key === ' ' ) && e.target.classList && e.target.classList.contains( 'mt-switch-toggle' ) ) {
			e.preventDefault();
			e.target.click();
		}
	} );

	/* Match the pill to whatever background it floats over. */
	function adaptOne( el ) {
		if ( ! el.classList.contains( 'mt-theme-auto' ) ) {
			return;
		}
		var rect = el.getBoundingClientRect();
		var stack = document.elementsFromPoint( rect.left + rect.width / 2, rect.top + rect.height / 2 ) || [];
		var under = null;
		for ( var i = 0; i < stack.length; i++ ) {
			if ( stack[ i ] !== el && ! el.contains( stack[ i ] ) ) {
				under = stack[ i ];
				break;
			}
		}
		var node = under;
		var bg = '';
		while ( node ) {
			bg = window.getComputedStyle( node ).backgroundColor;
			if ( bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent' ) {
				break;
			}
			node = node.parentElement;
		}
		var m = /rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec( bg || '' );
		if ( ! m ) {
			return;
		}
		var lum = ( 0.299 * ( +m[ 1 ] ) + 0.587 * ( +m[ 2 ] ) + 0.114 * ( +m[ 3 ] ) ) / 255;
		el.classList.toggle( 'mt-dark', lum < 0.55 );
	}

	function adapt() {
		document.querySelectorAll( '.mt-floating' ).forEach( adaptOne );
	}

	window.addEventListener( 'load', adapt );
	window.addEventListener( 'scroll', function () {
		clearTimeout( window.__mlountrAdaptT );
		window.__mlountrAdaptT = setTimeout( adapt, 120 );
	}, { passive: true } );
	setTimeout( adapt, 600 );
} )();
