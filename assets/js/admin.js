/* Mloun Translate - admin inline editing */
( function () {
	'use strict';

	var cfg = window.MLOUNTR_ADMIN || {};
	if ( ! cfg.restUrl ) {
		return;
	}

	function toast( text ) {
		var el = document.createElement( 'span' );
		el.className = 'mt-save-toast';
		el.textContent = text;
		document.body.appendChild( el );
		setTimeout( function () {
			el.classList.add( 'is-out' );
		}, 1600 );
		setTimeout( function () {
			if ( el.parentNode ) { el.parentNode.removeChild( el ); }
		}, 2200 );
	}

	function setStatus( row, translated ) {
		var cell = row.querySelector( '.mt-status' );
		if ( ! cell ) {
			return;
		}
		var i18n = cfg.i18n || {};
		if ( ! translated ) {
			cell.innerHTML = '<span class="mt-badge mt-badge-missing">' + ( i18n.untranslated || 'Untranslated' ) + '</span>';
		} else {
			cell.innerHTML = '<span class="mt-badge mt-badge-ok">' + ( i18n.reviewed || 'Reviewed' ) + '</span>';
		}
	}

	function save( ta ) {
		var row = ta.closest( 'tr' );
		var value = ta.value;
		if ( ta.dataset.lastValue === value ) {
			return;
		}

		ta.classList.add( 'is-saving' );

		fetch( cfg.restUrl + 'string', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				'X-WP-Nonce': cfg.nonce
			},
			credentials: 'same-origin',
			body: new URLSearchParams( {
				lang: ta.dataset.lang || cfg.lang,
				source: ta.dataset.source,
				translated: value,
				context: ta.dataset.context
			} ).toString()
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				return r.text().then( function ( body ) {
					throw new Error( 'HTTP ' + r.status + ( body ? ' · ' + body.replace( /<[^>]*>/g, '' ).slice( 0, 140 ) : '' ) );
				} );
			}
			return r.json();
		} ).then( function () {
			ta.dataset.lastValue = value;
			ta.classList.remove( 'is-saving' );
			ta.classList.add( 'is-saved' );
			setTimeout( function () {
				ta.classList.remove( 'is-saved' );
			}, 900 );
			setStatus( row, value );
			toast( ( cfg.i18n && cfg.i18n.saved ) || 'Saved' );
		} ).catch( function ( e ) {
			ta.classList.remove( 'is-saving' );
			ta.classList.add( 'is-error' );
			setTimeout( function () {
				ta.classList.remove( 'is-error' );
			}, 1500 );
			toast( '✗ ' + ( e && e.message ? e.message : 'not saved' ) );
			window.console && window.console.error( e );
		} );
	}

	document.querySelectorAll( '.mt-inline' ).forEach( function ( ta ) {
		ta.dataset.lastValue = ta.value;
		var timer;

		ta.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				save( ta );
			}, 800 );
		} );

		ta.addEventListener( 'blur', function () {
			clearTimeout( timer );
			save( ta );
		} );

		ta.addEventListener( 'keydown', function ( e ) {
			if ( ( e.ctrlKey || e.metaKey ) && e.key === 'Enter' ) {
				clearTimeout( timer );
				save( ta );
			}
		} );
	} );
} )();

	// The default language is the source: its cells cannot be translated.
	if ( cfg.defaultLang && cfg.lang === cfg.defaultLang ) {
		document.querySelectorAll( '.mt-inline' ).forEach( function ( ta ) {
			ta.readOnly = true;
			ta.title = '默认语言是源语言，请切换到其它语言标签编辑译文';
			ta.classList.add( 'source-readonly' );
		} );
	}
