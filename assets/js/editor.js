/**
 * Mloun Translate - front-end visual editor.
 *
 * Text: click any string, edit every enabled language in one panel.
 * Images: click any image, give every language its own replacement.
 */
( function () {
	'use strict';

	var SKIP_TAGS = {
		SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, SVG: 1, IFRAME: 1, CANVAS: 1,
		TEXTAREA: 1, INPUT: 1, SELECT: 1, OPTION: 1, CODE: 1, PRE: 1,
		KBD: 1, SAMP: 1, TEMPLATE: 1
	};
	var INLINE_TAGS = {
		A: 1, SPAN: 1, STRONG: 1, EM: 1, B: 1, I: 1, U: 1, S: 1, SMALL: 1,
		BR: 1, SUP: 1, SUB: 1, MARK: 1, INS: 1, DEL: 1, ABBR: 1, TIME: 1,
		FONT: 1, LABEL: 1
	};
	var ATTR_TARGETS = [ 'alt', 'placeholder', 'title' ];

	var DATA = null;
	/* ------------------------------------------------------------ i18n */
	function T( key ) {
		var i18n = ( DATA && DATA.i18n ) || {};
		return Object.prototype.hasOwnProperty.call( i18n, key ) ? i18n[ key ] : key;
	}
	function Ts( key ) {
		var s = T( key );
		var args = Array.prototype.slice.call( arguments, 1 );
		s = s.replace( /%(\d+)\$[ds]/g, function ( m, n ) { return args[ n - 1 ]; } );
		var seq = 0;
		s = s.replace( /%[ds]/g, function () { return args[ seq++ ]; } );
		return s;
	}

	var root = null;
	var state = {
		bySource: new Map(),
		byTrans: new Map(),
		bound: new WeakMap(),
		attrBound: new WeakMap(),
		current: null,
		currentImg: null,
		imgMaps: {},
		imgBound: new WeakSet(),
		scan: false,
		started: false
	};

	/* ---------------------------------------------------------------- utils */

	function norm( s ) {
		return String( s || '' )
			.replace( /\u00a0/g, ' ' )
			.replace( /\u200b/g, '' )
			.replace( /\s+/g, ' ' )
			.trim();
	}

	function depth( el ) {
		var d = 0;
		while ( el && el.parentElement ) {
			d++;
			el = el.parentElement;
		}
		return d;
	}

		// Persistent status bar: the batch toast used to vanish every 2 s, so the
	// user could not tell whether translation was still running.
	var mtBar = null;

	function progressBar( text, actionLabel, actionFn ) {
		if ( ! mtBar ) {
			mtBar = document.createElement( 'div' );
			mtBar.className = 'mt-progress';
			document.body.appendChild( mtBar );
		}
		mtBar.innerHTML = '';
		var dot = document.createElement( 'span' );
		dot.className = 'mt-progress-dot';
		mtBar.appendChild( dot );

		var txt = document.createElement( 'span' );
		txt.className = 'mt-progress-text';
		txt.textContent = text;
		mtBar.appendChild( txt );

		if ( actionLabel && actionFn ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'mt-progress-btn';
			btn.textContent = actionLabel;
			btn.addEventListener( 'click', actionFn );
			mtBar.appendChild( btn );
			mtBar.classList.add( 'is-done' );
		}
		mtBar.classList.remove( 'is-hidden' );
	}

	function progressDone() {
		if ( mtBar ) {
			mtBar.classList.add( 'is-hidden' );
		}
	}

function toast( msg, kind ) {
		var el = document.getElementById( 'mt-toast' );
		if ( ! el ) {
			return;
		}
		el.textContent = msg;
		el.className = 'mt-toast' + ( kind ? ' is-' + kind : '' );
		el.hidden = false;
		clearTimeout( el._t );
		el._t = setTimeout( function () {
			el.hidden = true;
		}, 2400 );
	}

	function numbersAllowed() {
		return !!( DATA && DATA.translateNumbers );
	}

	// Currency symbols and amounts always follow WooCommerce settings: never
	// editable, not even when numbers are allowed to be translated.
	function isCurrencyLike( t ) {
		var s = ( t || '' ).replace( /<[^>]+>/g, '' ).trim();
		if ( ! s ) {
			return false;
		}
		if ( /[€$£¥₽₹₩₪₫฿₴₦₱]/.test( s ) ) {
			return true;
		}
		if ( /(USD|EUR|GBP|CNY|RMB|JPY|AUD|CAD|CHF|HKD|SGD|INR|BRL|MXN|PLN|SEK|NOK|DKK|RUB|KRW)/i.test( s ) && /\d/.test( s ) ) {
			return true;
		}
		return false;
	}

	// Prices, units, percentages: not prose unless the site owner opted in.
	function isNumberLike( s ) {
		var t = ( s || '' ).replace( /\s+/g, ' ' ).trim();
		if ( ! t ) {
			return true;
		}
		if ( isCurrencyLike( t ) ) {
			return true;
		}
		if ( numbersAllowed() ) {
			return false;
		}
		if ( ! /[A-Za-zÀ-ɏЀ-ӿ؀-ۿ一-鿿]/.test( t ) ) {
			return true;
		}
		if ( /^[^\p{L}\d]*[-+]?\d[\d.,\s ]*\s*(?:%|‰|°[CF]?)?\s*\p{L}{0,5}\s*$/u.test( t ) ) {
			return true;
		}
		if ( /^[^\p{L}\d]*\d[\d.,\s ]*\s*[×xX*\/]\s*\d[\d.,\s ]*\s*(?:%|\p{L}{0,5})\s*$/u.test( t ) ) {
			return true;
		}
		if ( /^[^\p{L}\d]*\d[\d.,\s ]*\s*[-–—]\s*\d[\d.,\s ]*\s*(?:%|\p{L}{0,5})\s*$/u.test( t ) ) {
			return true;
		}
		return false;
	}

	// WooCommerce price blocks print number + currency + unit together. The
	// unit word ("each", "per kg") is a separate text node, so it used to get
	// its own pencil next to the amount. Translations still apply; editing is
	// blocked for the whole block.
	var MT_PRICE_SEL = '.price, .woocommerce-Price-amount, .woocommerce-Price-currencySymbol, .wd-price, .product-price, .woocommerce-Price-amount bdi';

	function isPriceContext( el ) {
		return !!( el && el.closest && el.closest( MT_PRICE_SEL ) );
	}

	// Screen-reader labels and visually hidden helpers are not site copy: they
	// only exist for assistive tech and made widgets like the quantity box look
	// editable.
	function isHiddenText( el ) {
		if ( ! el || ! el.closest ) {
			return false;
		}
		return !! el.closest( '.screen-reader-text,.sr-only,.visually-hidden,[hidden],[aria-hidden="true"]' );
	}

	// A label whose children are all numbers ("价格：" + €0 + €10) is a numeric
	// widget, not a sentence: only its raw numbers would change.
	function hasNumericChildren( el ) {
		if ( ! el || ! el.children || ! el.children.length ) {
			return false;
		}
		var numeric = 0, prose = 0;
		for ( var i = 0; i < el.children.length; i++ ) {
			var t = norm( el.children[ i ].textContent );
			if ( ! t ) {
				continue;
			}
			if ( isNumberLike( t ) ) {
				numeric++;
			} else {
				prose++;
			}
		}
		return numeric > 0 && prose === 0;
	}

	function isProse( s ) {
		if ( ! s || s.length < 2 || s.length > 600 ) {
			return false;
		}
		if ( isNumberLike( s ) ) {
			return false;
		}
		if ( ! /[a-zA-Z\u4e00-\u9fff\u0600-\u06ff]/.test( s ) ) {
			return false;
		}
		if ( /^(https?:|\/\/|mailto:|tel:|#)/i.test( s ) ) {
			return false;
		}
		if ( /^-?[\d.,\s%$€¥+\-–—/()[\]{}:]*$/.test( s ) ) {
			return false;
		}
		return true;
	}

	function languages() {
		return ( DATA && DATA.languages ) || [];
	}

	/* ------------------------------------------------------------- indexing */

	function buildMaps() {
		state.bySource.clear();
		state.byTrans.clear();
		( DATA.entries || [] ).forEach( function ( entry ) {
			var s = norm( entry.s );
			if ( ! s ) {
				return;
			}
			entry.sn = s;
			if ( ! entry.tr ) {
				entry.tr = {};
				entry.tr[ DATA.lang ] = entry.t || '';
			}
			state.bySource.set( s, entry );
			Object.keys( entry.tr ).forEach( function ( code ) {
				var t = norm( entry.tr[ code ] );
				if ( t ) {
					state.byTrans.set( t, entry );
				}
			} );
		} );
	}

	function lookup( text ) {
		var n = norm( text );
		if ( ! n ) {
			return null;
		}
		return state.byTrans.get( n ) || state.bySource.get( n ) || null;
	}

	/**
	 * Paragraphs translated as a whole no longer match any fragment entry:
	 * their DOM text is the translation. Match them by translated text so
	 * they stay clickable.
	 */
	function blockLookup( text ) {
		var n = norm( text );
		if ( ! n ) {
			return null;
		}
		var list = DATA.blocks || [];
		for ( var i = 0; i < list.length; i++ ) {
			var b = list[ i ];
			if ( ! b || ! b.t ) {
				continue;
			}
			// b.t may hold markup; compare its text only.
			if ( norm( String( b.t ).replace( /<[^>]*>/g, ' ' ) ) !== n ) {
				continue;
			}
			return { s: b.s, t: b.t, tr: {}, c: 'block', sn: b.txt || n };
		}
		return null;
	}

	/**
	 * Match a block by its visible (already translated) text. Without this,
	 * hovering the paragraph itself (pencil) found no entry and fell through
	 * to a fragment panel that showed the Arabic text as the source.
	 */
	function findBlockByVisible( text ) {
		var want = norm( text );
		if ( ! want ) {
			return null;
		}
		var list = DATA.blocks || [];
		var best = null;
		for ( var i = 0; i < list.length; i++ ) {
			var b = list[ i ];
			if ( ! b ) { continue; }
			var cands = [ b.cur || '', b.t || '' ];
			for ( var k = 0; k < cands.length; k++ ) {
				var plain = norm( String( cands[ k ] ).replace( /<[^>]*>/g, ' ' ) );
				if ( plain && plain === want ) {
					if ( ! best || blockScore( b ) < blockScore( best ) ) {
						best = b;
					}
					break;
				}
			}
		}
		return best;
	}

	function currentValue( entry ) {
		if ( ! entry || ! entry.tr ) {
			return '';
		}
		return entry.tr[ DATA.lang ] || '';
	}

	/* -------------------------------------------------------------- marking */

	function leafish( el ) {
		var kids = el.children;
		var n = kids.length;
		if ( n === 0 ) {
			return true;
		}
		if ( n > 5 ) {
			return false;
		}
		for ( var i = 0; i < n; i++ ) {
			if ( ! INLINE_TAGS[ kids[ i ].tagName ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bare text nodes living next to inline tags (<strong>, <em>, <a>…) are
	 * invisible to the element pass: the <p> as a whole has no entry (the
	 * server stores it split by tag), and the inline elements are marked on
	 * their own. Wrap those loose nodes individually.
	 */
	function markTextNodes() {
		var walker = document.createTreeWalker( document.body, NodeFilter.SHOW_TEXT, null, false );
		var node;
		var batch = [];

		while ( ( node = walker.nextNode() ) ) {
			var p = node.parentElement;
			if ( ! p || SKIP_TAGS[ p.tagName ] || root.contains( p ) ) {
				continue;
			}
			if ( p.closest( '#wpadminbar' ) || p.closest( '.mt-switch' ) || p.closest( 'a[hreflang]' ) || p.closest( '.mt-menu-item' ) || isHiddenText( p ) ) {
				continue;
			}

			var old = p.closest( '[data-mt-tn]' );
			if ( old ) {
				if ( ! old.classList.contains( 'mt-hit' ) && state.bound.has( old ) ) {
					old.classList.add( 'mt-hit' );
				}
				continue;
			}

			if ( p.closest( '.mt-hit' ) ) {
				continue;
			}

			var txt = norm( node.nodeValue );
			if ( ! isProse( txt ) ) {
				continue;
			}

			var entry = lookup( txt );
			if ( ! entry ) {
				continue;
			}

			batch.push( { node: node, entry: entry } );
		}

		for ( var i = 0; i < batch.length; i++ ) {
			var span = document.createElement( 'span' );
			span.setAttribute( 'data-mt-tn', '1' );
			span.className = 'mt-hit' + ( currentValue( batch[ i ].entry ) ? '' : ' mt-missing' );
			batch[ i ].node.parentNode.replaceChild( span, batch[ i ].node );
			span.appendChild( batch[ i ].node );
			state.bound.set( span, batch[ i ].entry );
		}
	}

	function collect() {
		var all = document.body.querySelectorAll( '*' );
		var cands = [];

		for ( var i = 0; i < all.length; i++ ) {
			var el = all[ i ];
			if ( SKIP_TAGS[ el.tagName ] || root.contains( el ) ) {
				continue;
			}
			if ( el.closest && ( el.closest( '#wpadminbar' ) || el.closest( '.mt-switch' ) || el.closest( 'a[hreflang]' ) || el.closest( '.mt-menu-item' ) ) || isHiddenText( el ) ) {
				continue;
			}
			if ( el.classList && el.classList.contains( 'mt-hit' ) ) {
				continue;
			}
			if ( ! leafish( el ) ) {
				continue;
			}
			if ( ! el.getClientRects().length ) {
				continue;
			}
			var txt = norm( el.textContent );
			var srcAttr = el.getAttribute ? el.getAttribute( 'data-mt-src' ) : '';
			var entry = null;

			// Rendered paragraphs carry their original source: exact match.
			if ( srcAttr ) {
				var stamped = findBlockByText( srcAttr );
				if ( stamped ) {
					entry = { s: stamped.s, t: stamped.t, tr: {}, c: 'block', sn: stamped.txt || norm( srcAttr ) };
				}
			}

			if ( ! entry ) {
				if ( ! isProse( txt ) ) {
					continue;
				}
				entry = lookup( txt ) || blockLookup( txt );
			}

			// Untranslated paragraph that already exists as a block: make the
			// whole paragraph clickable instead of only its <strong> parts.
			if ( ! entry ) {
				var blk = findBlockByText( txt );
				if ( blk ) {
					entry = { s: blk.s, t: blk.t, tr: {}, c: 'block', sn: blk.txt || txt };
				}
			}
			if ( ! entry && ! state.scan ) {
				continue;
			}
			cands.push( { el: el, entry: entry, text: txt, d: depth( el ) } );
		}

		cands.sort( function ( a, b ) {
			return b.d - a.d;
		} );

		for ( var j = 0; j < cands.length; j++ ) {
			var c = cands[ j ];
			if ( c.el.__mtHasMarked || state.bound.has( c.el ) ) {
				continue;
			}
			var p = c.el.parentElement;
			while ( p ) {
				p.__mtHasMarked = true;
				p = p.parentElement;
			}
			var e = c.entry || { s: c.text, t: '', tr: {}, c: 'content', sn: c.text, isNew: true };
			state.bound.set( c.el, e );
			c.el.classList.add( 'mt-hit' );
			if ( ! currentValue( e ) ) {
				c.el.classList.add( 'mt-missing' );
			}
		}

		markTextNodes();
		markAttributes();
		markImages();
		updateStat();
	}

	function markAttributes() {
		var selector = ATTR_TARGETS.map( function ( a ) {
			return '[' + a + ']';
		} ).join( ',' );

		document.body.querySelectorAll( selector ).forEach( function ( el ) {
			if ( root.contains( el ) || state.attrBound.has( el ) ) {
				return;
			}
			if ( el.closest && ( el.closest( '#wpadminbar' ) || el.closest( '.mt-switch' ) ) ) {
				return;
			}
			for ( var i = 0; i < ATTR_TARGETS.length; i++ ) {
				var attr = ATTR_TARGETS[ i ];
				var val = el.getAttribute( attr );
				if ( ! val || val.length < 2 ) {
					continue;
				}
				var entry = lookup( val );
				if ( ! entry && ! state.scan ) {
					continue;
				}
				if ( ! entry ) {
					entry = { s: norm( val ), t: '', tr: {}, c: 'attribute', sn: norm( val ), isNew: true };
				}
				state.attrBound.set( el, { attr: attr, entry: entry } );
				el.classList.add( 'mt-hit', 'mt-hit-attr' );
				if ( ! currentValue( entry ) ) {
					el.classList.add( 'mt-missing' );
				}
				break;
			}
		} );
	}

	/* --------------------------------------------------------------- images */

	function imgOriginal( el ) {
		return el.getAttribute( 'data-mt-img-orig' ) || el.getAttribute( 'src' ) || el.getAttribute( 'data-src' ) || '';
	}

	function markImages() {
		document.body.querySelectorAll( 'img' ).forEach( function ( el ) {
			if ( root.contains( el ) || state.imgBound.has( el ) ) {
				return;
			}
			if ( el.closest && ( el.closest( '#wpadminbar' ) || el.closest( '.mt-switch' ) ) ) {
				return;
			}
			var src = imgOriginal( el );
			if ( ! src || src.indexOf( 'data:image' ) === 0 ) {
				return;
			}
			if ( ! el.getClientRects().length ) {
				return;
			}
			state.imgBound.add( el );
			el.classList.add( 'mt-hit-img' );
			if ( el.getAttribute( 'data-mt-img-orig' ) ) {
				el.classList.add( 'mt-img-swapped' );
			}
		} );
	}

	function openImage( el ) {
		closePanel();
		state.currentImg = el;
		document.querySelectorAll( '.mt-hit-img.mt-active' ).forEach( function ( n ) {
			n.classList.remove( 'mt-active' );
		} );
		el.classList.add( 'mt-active' );

		var panel = document.getElementById( 'mt-imgpanel' );
		document.getElementById( 'mt-img-ctx' ).textContent = el.getAttribute( 'alt' ) || '';

		// ALT translation: one row per target language (source = original ALT).
		// data-mt-alt-src always holds the untranslated wording (alt itself is localized).
		el.__mtAltOrig = el.getAttribute( 'data-mt-alt-src' ) || el.__mtAltOrig || el.getAttribute( 'alt' ) || '';
		var rowsBox = document.getElementById( 'mt-alt-rows' );
		var altBtn2 = document.getElementById( 'mt-img-alt-save' );
		if ( rowsBox ) {
			var langs = DATA.languages || [];
			var def = String( DATA.defaultLang || '' );
			var html = '';
			langs.forEach( function ( l ) {
				var code = l.code || l.slug || '';
				if ( ! code || code === def || code === DATA.defLang ) { return; }
				var label = l.native || l.name || code.toUpperCase();
				var val = '';
				html += '<div class="mt-alt-i"><span class="mt-alt-lang">' + label + '</span>' +
					'<input type="text" data-alt-lang="' + code + '" value="' + val.replace( /"/g, '&quot;' ) + '" placeholder="' + el.__mtAltOrig.replace( /"/g, '&quot;' ) + '"></div>';
			} );
			rowsBox.innerHTML = html;
			// Fill each language with its stored translation.
			fetch( DATA.restUrl + 'alt-map?source=' + encodeURIComponent( el.__mtAltOrig ), {
				headers: { 'X-WP-Nonce': DATA.nonce }
			} ).then( function ( r ) { return r.json(); } ).then( function ( map ) {
				if ( ! map || typeof map !== 'object' ) { return; }
				[].forEach.call( rowsBox.querySelectorAll( 'input[data-alt-lang]' ), function ( inp ) {
					var c = inp.getAttribute( 'data-alt-lang' );
					if ( map[ c ] ) { inp.value = map[ c ]; }
				} );
			} ).catch( function () {} );
		}
		if ( altBtn2 ) {
			var saveAltAll = function () {
				var inputs = rowsBox ? rowsBox.querySelectorAll( 'input[data-alt-lang]' ) : [];
				var jobs = [];
				[].forEach.call( inputs, function ( inp ) {
					var code = inp.getAttribute( 'data-alt-lang' );
					var v = ( inp.value || '' ).trim();
					jobs.push( fetch( DATA.restUrl + 'string', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
						body: JSON.stringify( { source: el.__mtAltOrig, translated: v, lang: code, context: 'attr' } )
					} ) );
					if ( code === DATA.lang ) {
						el.alt = v || el.__mtAltOrig;
					}
				} );
				Promise.all( jobs ).then( function () { toast( 'ALT saved', 'ok' ); } );
			};
			altBtn2.onclick = saveAltAll;
			altBtn2.onkeydown = function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); saveAltAll(); }
			};
		}
		panel.hidden = false;

		var source = imgOriginal( el );
		state.imgMaps = {};

		fetch( DATA.restUrl + 'image-map?source=' + encodeURIComponent( source ), {
			headers: { 'X-WP-Nonce': DATA.nonce },
			credentials: 'same-origin'
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			state.imgMaps = res.map || {};
		} ).catch( function () {
			state.imgMaps = {};
		} ).finally( function () {
			buildImgRows( el );
		} );
	}

	function buildImgRows( el ) {
		var box = document.getElementById( 'mt-img-fields' );
		box.innerHTML = '';
		var source = imgOriginal( el );

		// Current language first — same rule as the text panel.
		var list = languages().slice().sort( function ( a, b ) {
			if ( a.code === DATA.lang ) { return -1; }
			if ( b.code === DATA.lang ) { return 1; }
			return 0;
		} );

		list.forEach( function ( lg ) {
			var localized = state.imgMaps[ lg.code ] || ( lg.code === DATA.lang ? ( el.getAttribute( 'data-mt-img-orig' ) ? el.getAttribute( 'src' ) : '' ) : '' );
			var preview = localized || source;

			var row = document.createElement( 'div' );
			row.className = 'mt-img-row' + ( lg.code === DATA.lang ? ' is-current' : '' );
			row.dataset.lang = lg.code;

			var head = document.createElement( 'div' );
			head.className = 'mt-img-rowhead';
			head.innerHTML = '<span class="mt-field-lang">' + lg.name + ' · ' + lg.code + '</span>' +
				'<span class="mt-img-state">' + ( localized ? T('setDone') : T('setTodo') ) + '</span>';

			var thumb = document.createElement( 'div' );
			thumb.className = 'mt-img-thumb' + ( localized ? ' is-swapped' : '' );
			var img = document.createElement( 'img' );
			img.src = preview;
			img.alt = '';
			thumb.appendChild( img );

			var actions = document.createElement( 'div' );
			actions.className = 'mt-img-actions';

			var pick = document.createElement( 'button' );
			pick.type = 'button';
			pick.className = 'mt-btn mt-btn-primary';
			pick.textContent = T('chooseImage');

			var reset = document.createElement( 'button' );
			reset.type = 'button';
			reset.className = 'mt-btn';
			reset.textContent = T('restoreImage');
			reset.disabled = ! localized;

			pick.addEventListener( 'click', function () {
				pickImageFor( el, lg.code, source, row );
			} );
			reset.addEventListener( 'click', function () {
				saveImageFor( el, lg.code, source, '', row );
			} );

			actions.appendChild( pick );
			actions.appendChild( reset );

			row.appendChild( head );
			row.appendChild( thumb );
			row.appendChild( actions );
			box.appendChild( row );
		} );
	}

	function closeImage() {
		var panel = document.getElementById( 'mt-imgpanel' );
		if ( panel ) {
			panel.hidden = true;
		}
		document.querySelectorAll( '.mt-hit-img.mt-active' ).forEach( function ( n ) {
			n.classList.remove( 'mt-active' );
		} );
		state.currentImg = null;
		state.imgMaps = {};
	}

	function saveImageFor( el, lang, source, url, row ) {
		fetch( DATA.restUrl + 'image', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
			credentials: 'same-origin',
			body: JSON.stringify( { lang: lang, source: source, translated: url || '' } )
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( 'HTTP ' + r.status );
			}
			return r.json();
		} ).then( function () {
			state.imgMaps[ lang ] = url || '';

			if ( row ) {
				var thumb = row.querySelector( '.mt-img-thumb' );
				var img = row.querySelector( '.mt-img-thumb img' );
				if ( img ) {
					img.src = url || source;
				}
				if ( thumb ) {
					thumb.classList.toggle( 'is-swapped', !! url );
				}
				var reset = row.querySelector( '.mt-img-actions .mt-btn:not(.mt-btn-primary)' );
				if ( reset ) {
					reset.disabled = ! url;
				}
				var st = row.querySelector( '.mt-img-state' );
				if ( st ) {
					st.textContent = url ? T('setDone') : T('setTodo');
					st.classList.toggle( 'is-on', !! url );
				}
			}

			if ( lang === DATA.lang ) {
				if ( url ) {
					el.setAttribute( 'data-mt-img-orig', source );
					el.setAttribute( 'src', url );
					el.removeAttribute( 'srcset' );
					el.classList.add( 'mt-img-swapped' );
				} else {
					el.removeAttribute( 'data-mt-img-orig' );
					el.setAttribute( 'src', source );
					el.classList.remove( 'mt-img-swapped' );
				}
			}
			toast( T('imageUpdated'), 'ok' );
		} ).catch( function ( e ) {
			toast( Ts('saveFailed', e.message), 'err' );
		} );
	}

	/* --------------------------------------------------------- image picker */

	var PICK = null;
	var pickerBound = false;

	function initPicker() {
		if ( pickerBound ) {
			return;
		}
		var root = document.getElementById( 'mt-picker' );
		if ( ! root ) {
			return;
		}
		pickerBound = true;

		document.getElementById( 'mt-picker-x' ).addEventListener( 'click', closePicker );
		document.getElementById( 'mt-picker-search' ).addEventListener( 'input', function () {
			clearTimeout( window.__mlountrPickT );
			var v = this.value;
			window.__mlountrPickT = setTimeout( function () {
				loadPicker( v );
			}, 280 );
		} );
		document.getElementById( 'mt-picker-file' ).addEventListener( 'change', function () {
			if ( this.files && this.files[ 0 ] ) {
				uploadPicker( this.files[ 0 ] );
				this.value = '';
			}
		} );
	}

	function pickImageFor( el, lang, source, row ) {
		var root = document.getElementById( 'mt-picker' );
		if ( ! root ) {
			return;
		}
		initPicker();
		PICK = { el: el, lang: lang, source: source, row: row };
		document.getElementById( 'mt-picker-search' ).value = '';
		root.hidden = false;
		loadPicker( '' );
		setTimeout( function () {
			document.getElementById( 'mt-picker-search' ).focus();
		}, 60 );
	}

	function closePicker() {
		var root = document.getElementById( 'mt-picker' );
		if ( ! root || root.hidden ) {
			return false;
		}
		root.hidden = true;
		PICK = null;
		return true;
	}

	function pickerMsg( text, err ) {
		var grid = document.getElementById( 'mt-picker-grid' );
		grid.innerHTML = '';
		var p = document.createElement( 'p' );
		p.className = 'mt-picker-empty' + ( err ? ' is-err' : '' );
		p.textContent = text;
		grid.appendChild( p );
	}

	function pickerThumb( item ) {
		var d = item.media_details && item.media_details.sizes ? item.media_details.sizes : {};
		var pick = d.medium || d.thumbnail || d.medium_large || null;
		return ( pick && pick.source_url ) || item.source_url;
	}

	function loadPicker( search ) {
		pickerMsg( T('loading') );
		var sep = DATA.mediaUrl.indexOf( '?' ) > -1 ? '&' : '?';
		var url = DATA.mediaUrl + sep + 'media_type=image&per_page=30&orderby=date&order=desc&search=' + encodeURIComponent( search || '' );

		fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': DATA.nonce }
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( items ) {
			var grid = document.getElementById( 'mt-picker-grid' );
			if ( ! Array.isArray( items ) || ! items.length ) {
				pickerMsg( T('noImages') );
				return;
			}
			grid.innerHTML = '';
			items.forEach( function ( it ) {
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'mt-picker-item';
				b.title = it.title && it.title.rendered ? it.title.rendered : '';
				var img = document.createElement( 'img' );
				img.src = pickerThumb( it );
				img.alt = '';
				img.loading = 'lazy';
				b.appendChild( img );
				b.addEventListener( 'click', function () {
					if ( PICK ) {
						saveImageFor( PICK.el, PICK.lang, PICK.source, it.source_url, PICK.row );
					}
					closePicker();
				} );
				grid.appendChild( b );
			} );
		} ).catch( function () {
			pickerMsg( T('loadFailed'), true );
		} );
	}

	function uploadPicker( file ) {
		pickerMsg( T('uploading') );
		fetch( DATA.mediaUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': DATA.nonce,
				'Content-Type': file.type || 'image/jpeg',
				'Content-Disposition': 'attachment; filename="' + file.name.replace( /"/g, '' ) + '"'
			},
			body: file
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( att ) {
			if ( att && att.source_url ) {
				if ( PICK ) {
					saveImageFor( PICK.el, PICK.lang, PICK.source, att.source_url, PICK.row );
				}
				closePicker();
			} else {
				pickerMsg( ( att && att.message ) || T('uploadFailed'), true );
			}
		} ).catch( function () {
			pickerMsg( T('uploadFailed'), true );
		} );
	}

	/* ------------------------------------------------------------- seo panel */

	var SEO_DATA = null;

	function seoEsc( s ) {
		return String( s === null || s === undefined ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function openSeo() {
		var panel = document.getElementById( 'mt-seopanel' );
		if ( ! panel ) {
			return;
		}
		panel.hidden = false;
		document.getElementById( 'mt-seo-ctx' ).textContent = location.pathname;
		document.getElementById( 'mt-seo-fields' ).innerHTML = '<p class="mt-seo-hint">' + T('loading') + '</p>';

		fetch( DATA.restUrl + 'seo?path=' + encodeURIComponent( location.pathname ), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': DATA.nonce }
		} ).then( function ( r ) {
			return r.json();
		} ).then( renderSeo ).catch( function () {
			document.getElementById( 'mt-seo-fields' ).innerHTML = '<p class="mt-seo-hint">' + T('loadFailed') + '</p>';
		} );
	}

	function renderSeo( data ) {
		SEO_DATA = data;
		var box = document.getElementById( 'mt-seo-fields' );
		var sourceTitle = ( data.source && data.source.title ) || '';
		var sourceDesc = ( data.source && data.source.description ) || '';
		box.innerHTML = '';

		if ( sourceTitle || sourceDesc ) {
			var src = document.createElement( 'div' );
			src.className = 'mt-seo-src';
			src.innerHTML =
				'<div class="mt-seo-src-l">' + Ts('sourceLang', seoEsc( DATA.defaultLang || 'en' )) + '</div>' +
				'<div class="mt-seo-src-row"><b>' + T('seoTitle') + '</b>' + seoEsc( sourceTitle || '—' ) + '</div>' +
				'<div class="mt-seo-src-row"><b>' + T('seoDesc') + '</b>' + seoEsc( sourceDesc || '—' ) + '</div>';
			box.appendChild( src );
		}

		var names = {};
		( DATA.langs || [] ).forEach( function ( lg ) {
			names[ lg.code ] = lg.name;
		} );

		var codes = ( data.langs && data.langs.length ) ? data.langs.slice() : Object.keys( data.items || {} );

		// Current language first — same rule as the text and image panels.
		codes.sort( function ( a, b ) {
			if ( a === DATA.lang ) { return -1; }
			if ( b === DATA.lang ) { return 1; }
			return 0;
		} );

		codes.forEach( function ( code ) {
			var item = ( data.items && data.items[ code ] ) || {};
			var row = document.createElement( 'div' );
			row.className = 'mt-seo-row' + ( code === DATA.lang ? ' is-current' : '' );
			row.innerHTML =
				'<div class="mt-seo-head"><span class="mt-seo-name">' + seoEsc( names[ code ] || code ) + '</span>' +
				'<span class="mt-seo-code">' + seoEsc( code ) + '</span>' +
				'<button type="button" class="mt-seo-auto" data-lang="' + seoEsc( code ) + '">' + T('machineTranslate') + '</button></div>' +
				'<input type="text" class="mt-seo-title" data-lang="' + seoEsc( code ) + '" maxlength="70" value="' +
				seoEsc( item.title ) + '" placeholder="' + seoEsc( sourceTitle ) + '" />' +
				'<textarea class="mt-seo-desc" data-lang="' + seoEsc( code ) + '" rows="3" maxlength="220" placeholder="meta description…">' +
				seoEsc( item.description ) + '</textarea>' +
				'<div class="mt-seo-meter"><span class="c-title">0</span>/60 · <span class="c-desc">0</span>/160</div>';
			box.appendChild( row );
		} );

		box.querySelectorAll( '.mt-seo-row' ).forEach( function ( row ) {
			var t = row.querySelector( '.mt-seo-title' );
			var d = row.querySelector( '.mt-seo-desc' );
			var ct = row.querySelector( '.c-title' );
			var cd = row.querySelector( '.c-desc' );

			function meter() {
				ct.textContent = t.value.length;
				cd.textContent = d.value.length;
				ct.className = 'c-title' + ( t.value.length > 60 ? ' is-over' : '' );
				cd.className = 'c-desc' + ( d.value.length > 160 ? ' is-over' : '' );
			}

			t.addEventListener( 'input', meter );
			d.addEventListener( 'input', meter );
			meter();
		} );

		box.querySelectorAll( '.mt-seo-auto' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				autoSeo( btn );
			} );
		} );
	}

	/**
	 * Fill one language from the source via the configured machine translator.
	 */
	function autoSeo( btn ) {
		var lang = btn.getAttribute( 'data-lang' );
		btn.disabled = true;
		btn.textContent = T('translating');

		fetch( DATA.restUrl + 'seo-auto', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': DATA.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify( {
				path: SEO_DATA ? SEO_DATA.path : location.pathname,
				langs: [ lang ]
			} )
		} ).then( function ( r ) {
			return r.json().then( function ( j ) {
				return { ok: r.ok, body: j };
			} );
		} ).then( function ( res ) {
			btn.disabled = false;
			btn.textContent = T('machineTranslate');

			if ( ! res.ok ) {
				toast( ( res.body && res.body.message ) || T('mtNotConfigured'), 'err' );
				return;
			}

			var item = ( res.body.items && res.body.items[ lang ] ) || {};
			var row = btn.closest( '.mt-seo-row' );
			if ( item.title ) {
				row.querySelector( '.mt-seo-title' ).value = item.title;
			}
			if ( item.description ) {
				row.querySelector( '.mt-seo-desc' ).value = item.description;
			}
			row.querySelector( '.mt-seo-title' ).dispatchEvent( new Event( 'input' ) );
			row.querySelector( '.mt-seo-desc' ).dispatchEvent( new Event( 'input' ) );
			toast( T('mtFilled'), 'ok' );
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = T('machineTranslate');
			toast( T('mtFailed'), 'err' );
		} );
	}

	function closeSeo() {
		var panel = document.getElementById( 'mt-seopanel' );
		if ( panel && ! panel.hidden ) {
			panel.hidden = true;
			return true;
		}
		return false;
	}

	function saveSeo() {
		var items = [];
		document.querySelectorAll( '#mt-seo-fields .mt-seo-row' ).forEach( function ( row ) {
			var t = row.querySelector( '.mt-seo-title' );
			var d = row.querySelector( '.mt-seo-desc' );
			items.push( {
				lang: t.getAttribute( 'data-lang' ),
				title: t.value,
				description: d.value
			} );
		} );

		fetch( DATA.restUrl + 'seo', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': DATA.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify( { path: SEO_DATA ? SEO_DATA.path : location.pathname, items: items } )
		} ).then( function ( r ) {
			return r.json();
		} ).then( function () {
			toast( T('seoSaved'), 'ok' );
		} ).catch( function ( e ) {
			toast( Ts('saveFailed', e.message), 'err' );
		} );
	}

	/* --------------------------------------------------------------- panel */

	function buildFields( entry ) {
		var box = document.getElementById( 'mt-fields' );
		box.innerHTML = '';

		// Current language first: you are editing /es/, so Español leads.
		var list = languages().slice().sort( function ( a, b ) {
			if ( a.code === DATA.lang ) { return -1; }
			if ( b.code === DATA.lang ) { return 1; }
			return 0;
		} );

		list.forEach( function ( lg ) {
			var wrap = document.createElement( 'div' );
			wrap.className = 'mt-field' + ( lg.code === DATA.lang ? ' is-current' : '' );

			var label = document.createElement( 'label' );
			label.className = 'mt-field-lang';
			label.textContent = lg.name + ' · ' + lg.code;

			var ta = document.createElement( 'textarea' );
			ta.rows = 3;
			ta.spellcheck = false;
			ta.dataset.lang = lg.code;
			ta.value = ( entry.tr && entry.tr[ lg.code ] ) || '';
			ta.placeholder = Ts('inputPh', lg.name);

			wrap.appendChild( label );
			wrap.appendChild( ta );
			box.appendChild( wrap );
		} );
	}

	// Tags allowed inside a real paragraph: only inline formatting. Anything
	// else (img, svg, div, ul …) means the block is really a layout container
	// and must never be dumped into the editor as markup.
	var MLOUNTR_INLINE_OK = { STRONG:1, B:1, EM:1, I:1, U:1, S:1, DEL:1, INS:1, MARK:1, SMALL:1, SUB:1, SUP:1, SPAN:1, A:1, BR:1, CODE:1, ABBR:1, CITE:1, Q:1, TIME:1 };
	var MLOUNTR_BLOCK_TAG = /^(P|LI|H[1-6]|TD|TH|BLOCKQUOTE|FIGCAPTION|DT|DD)$/;

	function paragraphHost( el ) {
		if ( ! el || ! el.closest ) {
			return null;
		}
		return el.closest( 'h1,h2,h3,h4,h5,h6,p,li,blockquote,td,th,figcaption,dt,dd' );
	}

	// A container only qualifies for whole-paragraph editing when it is a real
	// text block: semantic tag, no navigation wrapper, inline children only.
	function qualifiesAsParagraph( host, sourceText ) {
		if ( ! host || ! MLOUNTR_BLOCK_TAG.test( host.tagName ) ) {
			return false;
		}
		if ( host.closest( 'nav,header,.menu,.wd-nav,ul.menu,[role="navigation"]' ) ) {
			return false;
		}
		var kids = host.querySelectorAll( '*' );
		for ( var i = 0; i < kids.length; i++ ) {
			if ( ! MLOUNTR_INLINE_OK[ kids[ i ].tagName ] ) {
				return false;
			}
		}
		// Length is judged on the SOURCE text: on a translated page the visible
		// text is already Chinese, which used to fail the word-count test.
		var t = ( sourceText || host.getAttribute( 'data-mt-src' ) || host.textContent || '' ).replace( /\s+/g, ' ' ).trim();
		var cjk = ( t.match( /[\u4e00-\u9fff]/g ) || [] ).length;
		return t.split( ' ' ).length > 1 || cjk >= 4 || t.length >= 12;
	}


	// Elements such as Elementor's empty "content" wrapper carry no text.
	// Walk up a few levels to the nearest element that does, so the panel always
	// has something to translate.
	function textHostFrom( el ) {
		var cur = el, hops = 0;
		while ( cur && hops < 4 ) {
			if ( cur.nodeType === 1 ) {
				var t = norm( cur.textContent );
				if ( t && t.length <= 300 ) {
					return cur;
				}
			}
			cur = cur.parentElement;
			hops++;
		}
		return null;
	}

	function openPanel( el, attr, entry ) {
		// Paragraph-level editing by default: fragments translated in isolation
		// break word order (EN→ZH reorders clauses around the bold parts).
		var b = null;
		if ( ! attr ) {
			var host = paragraphHost( el );
			var srcAttr = ( host && host.getAttribute ) ? ( host.getAttribute( 'data-mt-src' ) || '' ) : '';
			if ( host ) {
				// A stamped paragraph carries its original source: that is the only
				// reliable key for an existing paragraph translation.
				if ( srcAttr ) {
					b = findBlockExact( srcAttr ) || findBlockByText( srcAttr );
				}
				if ( ! b ) {
					b = findBlockExact( host.textContent );
				}
				if ( ! b ) {
					b = findBlockByVisible( host.textContent || '' );
				}
				if ( ! b && qualifiesAsParagraph( host, srcAttr ) ) {
					b = findBlock( entry );
				}
			}
		}
		if ( b ) {
			openBlockPanel( b, entry, el );
			return;
		}
		// No stored block entry (e.g. a heading rendered by a page builder for the
		// first time): build a synthetic one so the panel still opens.
		if ( ! entry || ! entry.s ) {
			var srcEl  = textHostFrom( el ) || el;
			var srcTxt = ( srcEl.getAttribute && srcEl.getAttribute( 'data-mt-src' ) ) || norm( srcEl.textContent ) || '';
			if ( ! srcTxt ) {
				toast( T('noTranslatable'), 'err' );
				return;
			}
			entry = { s: srcTxt, t: '', tr: {}, c: ( entry && entry.c ) || 'fragment' };
		}
		openFragmentPanel( el, attr, entry );
	}

	// Prefer the cleanest unit: a real paragraph beats a whole section.
	function blockScore( b ) {
		var tags = ( String( b.h || '' ).match( /</g ) || [] ).length;
		var cjk = ( String( b.s || '' ).match( /[\u4e00-\u9fff]/g ) || [] ).length;
		return tags * 100000 + ( cjk ? 50000 : 0 ) + String( b.s || '' ).length;
	}

	// Exact normalised match: the clicked element's own text must win over
	// any longer paragraph that merely contains the same words.
	function findBlockExact( text ) {
		var want = norm( text );
		if ( ! want ) {
			return null;
		}
		var list = DATA.blocks || [];
		for ( var i = 0; i < list.length; i++ ) {
			if ( norm( list[ i ].s ) === want ) {
				return list[ i ];
			}
		}
		return null;
	}

	function findBlockByText( text ) {
		var want = norm( text );
		if ( ! want ) {
			return null;
		}
		var list = DATA.blocks || [];
		var best = null;
		for ( var i = 0; i < list.length; i++ ) {
			var b = list[ i ];
			if ( ! b || norm( b.s ) !== want ) {
				continue;
			}
			if ( ! best || blockScore( b ) < blockScore( best ) ) {
				best = b;
			}
		}
		return best;
	}

	function findBlock( entry ) {
		var list = DATA.blocks || [];
		var txt = norm( ( entry && entry.s ) || '' );
		if ( ! txt ) {
			return null;
		}

		var best = null;
		for ( var i = 0; i < list.length; i++ ) {
			var b = list[ i ];
			if ( ! b || ! b.s ) {
				continue;
			}
			var src = norm( b.s );
			var tr = norm( String( b.t || '' ).replace( /<[^>]*>/g, ' ' ) );
			if ( src.indexOf( txt ) === -1 && ( '' === tr || tr.indexOf( txt ) === -1 ) ) {
				continue;
			}
			if ( ! best || blockScore( b ) < blockScore( best ) ) {
				best = b;
			}
		}
		return best;
	}

	function openBlockPanel( b, entry, el, force ) {
		// Safety net: never dump a huge markup blob at the user. Only a real
		// paragraph (inline tags inside a text block) may show raw markup, and
		// even then the manual "整段翻译" button can override it.
		var markup = String( b.h || b.s || '' );
		var tags   = ( markup.match( /</g ) || [] ).length;
		var layout = /<\s*(div|ul|ol|li|table|section|nav|svg|img|picture|iframe|form|video|canvas)\b/i.test( markup );
		if ( ! force && ( tags > 24 || layout ) ) {
			openFragmentPanel( el, null, entry || { s: b.s, t: b.t || '', tr: {}, c: 'content' }, b );
			return;
		}

		closeImage();
		mtPanelGuard();
		state.current = { block: b, entry: entry, el: el || null };

		document.querySelectorAll( '.mt-hit.mt-active' ).forEach( function ( n ) {
			n.classList.remove( 'mt-active' );
		} );
		if ( el && el.classList ) {
			el.classList.add( 'mt-active' );
		}

		var src = document.getElementById( 'mt-source' );
		src.textContent = b.s;
		src.classList.remove( 'is-html' );
		document.getElementById( 'mt-ctx' ).textContent = Ts('fullSegment', DATA.langName || DATA.lang );

		var box = document.getElementById( 'mt-fields' );
		box.innerHTML = '';

		box.appendChild( blockModeTabs( b, entry, el, 'full' ) );

		var wrap = document.createElement( 'div' );
		wrap.className = 'mt-field is-current';

		var label = document.createElement( 'label' );
		label.className = 'mt-field-lang';
		label.textContent = b.rich ? T('fullLabel') : T('translation');

		var ta;
		if ( b.rich ) {
			// WYSIWYG: bold/links stay formatted instead of exposing raw tags.
			var rbar = document.createElement( 'div' );
			rbar.className = 'mt-rich-bar';
			[ [ 'B', 'bold' ], [ 'I', 'italic' ], [ T('richLink'), 'link' ], [ T('richClear'), 'removeFormat' ] ].forEach( function ( spec ) {
				var rb = document.createElement( 'button' );
				rb.type = 'button';
				rb.className = 'mt-btn mt-btn-sm';
				rb.textContent = spec[ 0 ];
				rb.addEventListener( 'mousedown', function ( e ) {
					e.preventDefault();
				} );
				rb.addEventListener( 'click', function () {
					if ( 'link' === spec[ 1 ] ) {
						var href = window.prompt( T('richLinkPrompt'), '' );
						if ( null === href ) { return; }
						if ( '' === String( href ).trim() ) {
							document.execCommand( 'unlink', false, null );
						} else {
							document.execCommand( 'createLink', false, String( href ).trim() );
						}
						return;
					}
					document.execCommand( spec[ 1 ], false, null );
					ta.focus();
				} );
				rbar.appendChild( rb );
			} );
			ta = document.createElement( 'div' );
			ta.id = 'mt-block-ta';
			ta.className = 'mt-rich-edit';
			ta.contentEditable = 'true';
			ta.spellcheck = false;
			ta.innerHTML = String( b.t || b.cur || '' );
			wrap.appendChild( label );
			wrap.appendChild( rbar );
			wrap.appendChild( ta );
		} else {
			ta = document.createElement( 'textarea' );
			ta.id = 'mt-block-ta';
			ta.rows = 4;
			ta.spellcheck = false;
			ta.value = b.t || b.cur || '';
			ta.placeholder = T('fullPh');
			wrap.appendChild( label );
			wrap.appendChild( ta );
		}
		box.appendChild( wrap );

		var bar = document.createElement( 'div' );
		bar.className = 'mt-block-bar';

		var mt = document.createElement( 'button' );
		mt.type = 'button';
		mt.className = 'mt-btn';
		mt.textContent = T('mtFull');
		if ( ! DATA.autoTranslate ) {
			mt.disabled = true;
		}
		mt.addEventListener( 'click', function () {
			blockAuto( b, ta, mt );
		} );

		var only = document.createElement( 'button' );
		only.type = 'button';
		only.className = 'mt-btn mt-btn-ghost';
		only.textContent = T('onlyThis');
		only.addEventListener( 'click', function () {
			src.classList.remove( 'is-html' );
			var targetEntry = entry;
			if ( ! targetEntry || ! targetEntry.s || targetEntry.s === b.s ) {
				// Hovering the paragraph itself leaves no single entry: use the
				// first fragment entry so the panel opens with an English source.
				var frags = blockFragments( b );
				for ( var fi = 0; fi < frags.length; fi++ ) {
					var fe = findEntryBySource( frags[ fi ].s );
					if ( fe ) { targetEntry = fe; break; }
				}
			}
			openFragmentPanel( el, null, targetEntry, b );
		} );

		bar.appendChild( mt );
		bar.appendChild( only );

		// Raw HTML is shown only for paragraphs that actually carry inline tags.
		if ( b.rich ) {
			var toggle = document.createElement( 'button' );
			toggle.type = 'button';
			toggle.className = 'mt-btn mt-btn-ghost';
			toggle.textContent = T('sourceCode');
			toggle.addEventListener( 'click', function () {
				var on = src.classList.toggle( 'is-html' );
				src.textContent = on ? b.h : b.s;
				toggle.classList.toggle( 'is-on', on );
			} );
			bar.appendChild( toggle );
		}

		box.appendChild( bar );

		document.getElementById( 'mt-panel' ).hidden = false;
		setTimeout( function () {
			ta.focus();
		}, 30 );
	}

	function blockModeTabs( b, entry, el, mode ) {
		var bar = document.createElement( 'div' );
		bar.className = 'mt-mode-tabs';
		[ [ 'full', T('modeFull') ], [ 'split', T('modeSplit') ] ].forEach( function ( spec ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'mt-btn mt-btn-sm' + ( spec[ 0 ] === mode ? ' is-on' : '' );
			btn.textContent = spec[ 1 ];
			btn.addEventListener( 'click', function () {
				if ( spec[ 0 ] === mode ) { return; }
				if ( 'split' === spec[ 0 ] ) {
					openBlockFragments( b, entry, el );
				} else {
					openBlockPanel( b, entry, el, true );
				}
			} );
			bar.appendChild( btn );
		} );
		return bar;
	}

	function findEntryBySource( txt ) {
		var want = norm( txt );
		if ( ! want ) { return null; }
		var list = DATA.entries || [];
		for ( var i = 0; i < list.length; i++ ) {
			if ( norm( list[ i ].s ) === want ) { return list[ i ]; }
		}
		return null;
	}

	function blockFragments( b ) {
		var list = [];
		var html = String( b.h || '' );
		if ( ! html ) {
			var one = norm( b.s || b.txt || '' );
			return one ? [ { s: one } ] : [];
		}
		var box = document.createElement( 'div' );
		box.innerHTML = html;
		var walker = document.createTreeWalker( box, NodeFilter.SHOW_TEXT, {
			acceptNode: function ( node ) {
				var v = norm( node.nodeValue || '' );
				if ( ! v ) { return NodeFilter.FILTER_REJECT; }
				if ( ! /[A-Za-z\u00C0-\u024F\u0370-\u03FF\u0400-\u04FF\u0600-\u06FF\u0900-\u097F\u0E00-\u0E7F\u4E00-\u9FFF\d]/.test( v ) ) {
					return NodeFilter.FILTER_REJECT;
				}
				return NodeFilter.FILTER_ACCEPT;
			}
		} );
		var n;
		while ( ( n = walker.nextNode() ) ) {
			var s = norm( n.nodeValue );
			if ( s ) { list.push( { s: s } ); }
		}
		return list;
	}

	function openBlockFragments( b, entry, el ) {
		closeImage();
		mtPanelGuard();
		state.current = { block: b, entry: entry, el: el || null, mode: 'fragments' };

		document.querySelectorAll( '.mt-hit.mt-active' ).forEach( function ( n ) { n.classList.remove( 'mt-active' ); } );
		if ( el && el.classList ) { el.classList.add( 'mt-active' ); }

		var src = document.getElementById( 'mt-source' );
		src.textContent = b.s;
		src.classList.remove( 'is-html' );
		document.getElementById( 'mt-ctx' ).textContent = Ts('fullSegment', DATA.langName || DATA.lang) + ' · ' + T('modeSplit');

		var box = document.getElementById( 'mt-fields' );
		box.innerHTML = '';
		box.appendChild( blockModeTabs( b, entry, el, 'split' ) );

		var hasBlock = !! String( b.t || '' ).trim();
		if ( hasBlock ) {
			var note = document.createElement( 'div' );
			note.className = 'mt-seg-note';
			var p = document.createElement( 'p' );
			p.textContent = T('segNoteBlock');
			note.appendChild( p );
			var use = document.createElement( 'button' );
			use.type = 'button';
			use.className = 'mt-btn mt-btn-sm mt-btn-primary';
			use.textContent = T('segUseFragments');
			use.addEventListener( 'click', function () {
				if ( ! window.confirm( T('segConfirm') ) ) { return; }
				use.disabled = true;
				fetch( DATA.restUrl + 'block-delete', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
					body: JSON.stringify( { lang: DATA.lang, text: b.txt || b.s } )
				} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
					if ( res && res.ok ) {
						toast( T('segDeleted'), 'ok' );
						setTimeout( function () { location.reload(); }, 600 );
					} else {
						use.disabled = false;
						toast( T('saveFailed').replace( '%s', ( res && res.message ) || 'HTTP' ), 'err' );
					}
				} ).catch( function ( e ) {
					use.disabled = false;
					toast( Ts('saveFailed', e.message), 'err' );
				} );
			} );
			note.appendChild( use );
			box.appendChild( note );
		}

		var frags = blockFragments( b );
		if ( ! frags.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'mt-seg-note';
			empty.textContent = T('segNoFrags');
			box.appendChild( empty );
			document.getElementById( 'mt-panel' ).hidden = false;
			return;
		}

		var list = document.createElement( 'div' );
		list.className = 'mt-seg-list';
		frags.forEach( function ( f, idx ) {
			var row = document.createElement( 'div' );
			row.className = 'mt-seg-row';
			var head = document.createElement( 'div' );
			head.className = 'mt-seg-src';
			head.textContent = f.s;
			var ta = document.createElement( 'textarea' );
			ta.rows = 2;
			ta.spellcheck = false;
			ta.className = 'mt-seg-ta';
			ta.dataset.idx = String( idx );
			var e = findEntryBySource( f.s );
			ta.value = ( e && ( ( e.tr && e.tr[ DATA.lang ] ) || e.t ) ) || '';
			var mtb = document.createElement( 'button' );
			mtb.type = 'button';
			mtb.className = 'mt-btn mt-btn-sm';
			mtb.textContent = T('machineTranslate');
			mtb.addEventListener( 'click', function () {
				mtb.disabled = true;
				fetch( DATA.restUrl + 'auto-translate', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
					body: JSON.stringify( { lang: DATA.lang, texts: [ f.s ], save: false } )
				} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
					var got = res && res.map ? res.map[ f.s ] : '';
					if ( got ) {
						ta.value = got;
					} else {
						toast( T('mtFailed'), 'err' );
					}
				} ).catch( function ( e ) {
					toast( Ts('saveFailed', e.message), 'err' );
				} ).then( function () {
					mtb.disabled = false;
				} );
			} );
			row.appendChild( head );
			row.appendChild( ta );
			row.appendChild( mtb );
			list.appendChild( row );
		} );
		box.appendChild( list );

		var bar = document.createElement( 'div' );
		bar.className = 'mt-block-bar';
		var save = document.createElement( 'button' );
		save.type = 'button';
		save.className = 'mt-btn mt-btn-primary';
		save.textContent = T('segSave');
		save.addEventListener( 'click', function () {
			saveBlockFragments( b, list, entry, el, save );
		} );
		var back = document.createElement( 'button' );
		back.type = 'button';
		back.className = 'mt-btn mt-btn-ghost';
		back.textContent = T('segBackFull');
		back.addEventListener( 'click', function () {
			openBlockPanel( b, entry, el, true );
		} );
		bar.appendChild( save );
		bar.appendChild( back );
		box.appendChild( bar );

		document.getElementById( 'mt-panel' ).hidden = false;
	}

	function saveBlockFragments( b, list, entry, el, btn ) {
		var frags = blockFragments( b );
		var jobs = [];
		[].forEach.call( list.querySelectorAll( '.mt-seg-ta' ), function ( ta ) {
			var f = frags[ parseInt( ta.dataset.idx, 10 ) ];
			if ( f && String( ta.value || '' ).trim() ) { jobs.push( { s: f.s, v: ta.value } ); }
		} );
		if ( ! jobs.length ) { return; }
		btn.disabled = true;
		var chain = Promise.resolve();
		Promise.all( jobs.map( function ( job ) {
			return fetch( DATA.restUrl + 'multi', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
				body: JSON.stringify( { source: job.s, context: 'content', translations: ( function () { var o = {}; o[ DATA.lang ] = job.v; return o; } )() } )
			} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
				if ( res && false !== res.ok ) {
					var e = findEntryBySource( job.s );
					if ( e ) {
						e.tr = e.tr || {};
						e.tr[ DATA.lang ] = job.v;
						e.t = job.v;
					} else {
						var ne = { s: job.s, t: job.v, tr: ( function () { var o = {}; o[ DATA.lang ] = job.v; return o; } )(), c: 'content' };
						DATA.entries.push( ne );
					}
				}
			} );
		} ) ).then( function () {
			btn.disabled = false;
			toast( T('segSaved'), 'ok' );
			closePanel();
			setTimeout( function () { location.reload(); }, 700 );
		} ).catch( function ( e ) {
			btn.disabled = false;
			if ( window.console ) { console.log( e ); }
			toast( Ts('saveFailed', e.message || 'error' ), 'err' );
		} );
	}

	function blockAuto( b, ta, btn ) {
		btn.disabled = true;
		btn.textContent = T('translating');

		fetch( DATA.restUrl + 'block-translate', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
			body: JSON.stringify( { html: b.full || b.s, lang: DATA.lang } )
		} ).then( function ( r ) {
			return r.json().then( function ( j ) {
				if ( ! r.ok ) {
					throw new Error( j.message || ( 'HTTP ' + r.status ) );
				}
				return j;
			} );
		} ).then( function ( res ) {
			if ( ta.isContentEditable ) {
				ta.innerHTML = res.html || '';
			} else {
				ta.value = res.html || '';
			}
			btn.textContent = T('mtFull');
			btn.disabled = false;
			toast( res.tagWarn ? T('mtDoneCheck') : T('mtDone'), res.tagWarn ? 'err' : 'ok' );
		} ).catch( function ( e ) {
			btn.textContent = T('mtFull');
			btn.disabled = false;
			toast( Ts('mtFailedPrefix', e.message), 'err' );
		} );
	}

	function saveBlock() {
		var b = state.current.block;
		var ta = document.getElementById( 'mt-block-ta' );
		if ( ! b || ! ta ) {
			return;
		}
		var val = ta.isContentEditable ? String( ta.innerHTML || '' ) : String( ta.value || '' );
		var plain = val.replace( /<[^>]*>/g, '' ).replace( /&nbsp;/g, ' ' );

		fetch( DATA.restUrl + 'block', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
			body: JSON.stringify( { text: b.txt || '', html: b.full || b.s, lang: DATA.lang, translated: ( b.pre || '' ) + val } )
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			var empty = ! String( plain || '' ).trim();
			b.t = empty ? '' : val;

			// Patch the page in place: no reload, no re-request, no flash.
			var host = state.current && state.current.el
				? ( state.current.el.closest( 'p,h1,h2,h3,h4,h5,h6,li,td' ) || state.current.el )
				: null;

			if ( host ) {
				var html = empty ? String( b.full || b.s || '' ) : val;
				if ( html.indexOf( '<' ) > -1 ) {
					var box  = document.createElement( 'div' );
					box.innerHTML = html;
					var node = box.firstElementChild;
					if ( node ) {
						node.setAttribute( 'data-mt-src', b.txt || '' );
						host.replaceWith( node );
					}
				} else {
					host.textContent = html;
				}
			}

			toast( empty ? T('cleared') : T('savedUpdated'), 'ok' );
			closePanel();
			unmark();
			collect();
			updateStat();
		} ).catch( function ( e ) {
			toast( Ts('saveFailed', e.message), 'err' );
		} );
	}

	// Escape hatch: the click landed on a layout container (menu, card, icon),
	// so the panel opened in word mode. Let the user promote it to the whole
	// paragraph anyway.
	function addExpandButton( el, entry, block ) {
		var host = block ? null : paragraphHost( el );
		var b    = block || null;
		if ( ! b && host ) {
			var txt = ( host.textContent || '' ).replace( /\s+/g, ' ' ).trim();
			if ( txt && txt.split( ' ' ).length > 1 ) {
				b = { s: txt, t: '', h: host.innerHTML, rich: true };
			}
		}
		if ( ! b ) {
			return;
		}
		var box = document.getElementById( 'mt-fields' );
		if ( ! box ) {
			return;
		}
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'mt-btn mt-expand';
		btn.textContent = T('expandFull');
		btn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			openBlockPanel( b, entry, el, true );
		} );
		box.appendChild( btn );
	}

	function openFragmentPanel( el, attr, entry, block ) {
		closeImage();
		mtPanelGuard();
		entry = entry || {};
		if ( entry.s ) {
			var mappedSrc = lookup( entry.s );
			if ( mappedSrc ) { entry = mappedSrc; }
		}
		if ( typeof entry.s === 'undefined' || ! entry.s ) {
			var visSrc = ( el.getAttribute && el.getAttribute( 'data-mt-src' ) ) || norm( el.textContent ) || '';
			var mappedVis = lookup( visSrc );
			if ( mappedVis ) { entry = mappedVis; } else { entry.s = visSrc; }
		}
		state.current = { el: el, attr: attr, entry: entry };

		document.querySelectorAll( '.mt-hit.mt-active' ).forEach( function ( n ) {
			n.classList.remove( 'mt-active' );
		} );
		el.classList.add( 'mt-active' );

		var mtSrcBox = document.getElementById( 'mt-source' );
		if ( mtSrcBox ) {
			mtSrcBox.textContent = entry.s || '';
		}
		var mtCtxBox = document.getElementById( 'mt-ctx' );
		if ( mtCtxBox ) {
			mtCtxBox.textContent = entry.c || 'content';
		}
		buildFields( entry );
		addExpandButton( el, entry, block );

		var panel = document.getElementById( 'mt-panel' );
		panel.hidden = false;

		var current = panel.querySelector( '.mt-field.is-current textarea' ) || panel.querySelector( 'textarea' );
		if ( current ) {
			setTimeout( function () {
				current.focus();
				current.select();
			}, 30 );
		}
	}

	function closePanel() {
		var panel = document.getElementById( 'mt-panel' );
		if ( panel ) {
			panel.hidden = true;
		}
		var src = document.getElementById( 'mt-source' );
		if ( src ) {
			src.classList.remove( 'is-html' );
		}
		document.querySelectorAll( '.mt-hit.mt-active' ).forEach( function ( n ) {
			n.classList.remove( 'mt-active' );
		} );
		state.current = null;
	}

	/* ---------------------------------------------------------------- save */

	function applyTo( entry ) {
		var live = currentValue( entry );
		if ( norm( live ) ) {
			state.byTrans.set( norm( live ), entry );
		}
		document.body.querySelectorAll( '.mt-hit' ).forEach( function ( el ) {
			if ( state.bound.get( el ) === entry ) {
				el.textContent = live || entry.s;
				el.classList.toggle( 'mt-missing', ! live );
				return;
			}
			var ab = state.attrBound.get( el );
			if ( ab && ab.entry === entry ) {
				el.setAttribute( ab.attr, live || entry.s );
				el.classList.toggle( 'mt-missing', ! live );
			}
		} );
	}

	function saveMulti() {
		if ( ! state.current ) {
			return;
		}
		if ( state.current.block ) {
			saveBlock();
			return;
		}
		var entry = state.current.entry;
		if ( ! entry || ! String( entry.s || '' ).trim() ) {
			toast( T('emptySource'), 'err' );
			return;
		}
		var values = {};
		document.querySelectorAll( '#mt-fields textarea' ).forEach( function ( ta ) {
			values[ ta.dataset.lang ] = ta.value;
		} );

		fetch( DATA.restUrl + 'multi', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
			credentials: 'same-origin',
			body: JSON.stringify( {
				source: entry.s,
				context: String( entry.c || 'content' ).split( ':' )[ 0 ],
				translations: values
			} )
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				return r.json().then( function ( body ) {
					throw new Error( ( body && body.message ) || ( 'HTTP ' + r.status ) );
				}, function () {
					throw new Error( 'HTTP ' + r.status );
				} );
			}
			return r.json();
		} ).then( function ( res ) {
			entry.tr = entry.tr || {};
			Object.keys( res.translations || {} ).forEach( function ( code ) {
				entry.tr[ code ] = res.translations[ code ];
			} );
			entry.t = entry.tr[ DATA.lang ] || '';
			entry.isNew = false;
			if ( ! state.bySource.has( entry.sn ) ) {
				state.bySource.set( entry.sn, entry );
				DATA.entries.push( entry );
			}
			var liveEl = state.current ? state.current.el : null;
			var liveVal = entry.tr[ DATA.lang ] || '';
			applyTo( entry );
			// The pencil target is not part of the mark map, so refresh it here:
			// otherwise the page keeps showing the old text until a reload.
			if ( liveEl && liveVal ) {
				try {
					if ( state.current && state.current.block ) {
						liveEl.innerHTML = liveVal;
					} else {
						liveEl.textContent = liveVal;
					}
					liveEl.classList.remove( 'mt-hover' );
				} catch ( err ) {}
			}
			updateStat();
			var n = Object.keys( entry.tr ).filter( function ( k ) {
				return !! entry.tr[ k ];
			} ).length;
			toast( Ts('savedLangs', n), 'ok' );
			closePanel();
		} ).catch( function ( e ) {
			toast( Ts('saveFailed', e.message), 'err' );
		} );
	}

	/* ---------------------------------------------------------------- stat */

	function updateStat() {
		var el = document.getElementById( 'mt-stat' );
		if ( ! el ) {
			return;
		}
		var total = ( DATA.entries || [] ).length;
		var missing = ( DATA.entries || [] ).filter( function ( e ) {
			return ! currentValue( e );
		} ).length;
		el.textContent = missing
			? Ts('pageStat', total, missing)
			: Ts('pageStatAll', total);
		el.classList.toggle( 'is-warn', missing > 0 );
	}

	function unmark() {
		document.body.querySelectorAll( '.mt-hit' ).forEach( function ( el ) {
			el.classList.remove( 'mt-hit', 'mt-missing', 'mt-hit-attr', 'mt-active' );
		} );
		document.body.querySelectorAll( '*' ).forEach( function ( el ) {
			if ( el.__mtHasMarked ) {
				el.__mtHasMarked = false;
			}
		} );
		state.bound = new WeakMap();
		state.attrBound = new WeakMap();
	}

	/* --------------------------------------------------------------- events */

	function bindEvents() {
		var EDIT_MODE = ( DATA && DATA.editMode ) || 'pencil';
		if ( EDIT_MODE === 'pencil' ) {
			document.body.classList.add( 'mt-pencil-mode' );
		}
		document.addEventListener( 'click', function ( e ) {
			if ( EDIT_MODE !== 'click' ) {
				return;   // pencil mode: the page keeps its normal behaviour
			}
			if ( root.contains( e.target ) ) {
				return;
			}
			var img = e.target.closest ? e.target.closest( '.mt-hit-img' ) : null;
			if ( img ) {
				e.preventDefault();
				e.stopPropagation();
				openImage( img );
				return;
			}
			var el = e.target.closest ? e.target.closest( '.mt-hit' ) : null;
			if ( ! el ) {
				return;
			}
			e.preventDefault();
			e.stopPropagation();

			var ab = state.attrBound.get( el );
			if ( ab ) {
				openPanel( el, ab.attr, ab.entry );
				return;
			}
			var entry = state.bound.get( el );
			if ( entry ) {
				openPanel( el, null, entry );
			}
		}, true );

		// Some themes (Woodmart header builder) stop the click event before it
		// reaches us; pointerdown fires earlier and always gets through.
		document.addEventListener( 'pointerdown', function ( e ) {
			if ( EDIT_MODE !== 'click' ) {
				return;
			}
			if ( root.contains( e.target ) ) {
				return;
			}
			var el = e.target.closest ? e.target.closest( '.mt-hit' ) : null;
			if ( ! el || el.__mtPd ) {
				return;
			}
			el.__mtPd = true;
			setTimeout( function () { el.__mtPd = false; }, 500 );

			var ab = state.attrBound.get( el );
			var entry = ab ? ab.entry : state.bound.get( el );
			if ( ! entry ) {
				return;
			}
			e.preventDefault();
			e.stopPropagation();
			openPanel( el, ab ? ab.attr : null, entry );
		}, true );

		// Fallback for everything the overlay pass does not cover: in edit mode a
		// click on a picture or on text is always an edit intent, never navigation.
		document.addEventListener( 'click', function ( e ) {
			if ( EDIT_MODE !== 'click' ) {
				return;
			}
			if ( root.contains( e.target ) ) {
				return;
			}
			if ( e.target.closest && ( e.target.closest( '#wpadminbar' ) || e.target.closest( '.mt-switch' )
				|| e.target.closest( 'a[hreflang]' ) || e.target.closest( '.mt-menu-item' ) ) ) {
				return;
			}

			var img = ( e.target.tagName === 'IMG' ) ? e.target
				: ( e.target.closest ? e.target.closest( 'img' ) : null );
			if ( img ) {
				e.preventDefault();
				e.stopPropagation();
				openImage( img );
				return;
			}

			var host = paragraphHost( e.target );
			if ( ! host && e.target.closest ) {
				host = e.target.closest( 'span,strong,b,em,i,small,dt,dd,figcaption,a' );
			}
			if ( ! host ) {
				host = e.target;
			}
			var textHost = textHostFrom( host );
			if ( ! textHost ) {
				toast( T('noTranslatable'), 'err' );
				return;
			}
			host = textHost;
			if ( host.closest( '.mt-hit' ) ) {
				return;
			}
			if ( host.closest( 'a' ) ) {
				e.preventDefault();
				e.stopPropagation();
			}
			openPanel( host, null, null );
		}, true );



		// Edit mode must survive navigation: rewrite same-site links so the next
		// page loads with ?mlountr_edit=1 as well.
		document.addEventListener( 'click', function ( e ) {
			if ( root.contains( e.target ) ) {
				return;
			}
			var a = e.target.closest ? e.target.closest( 'a[href]' ) : null;
			if ( ! a ) {
				return;
			}
			var raw = a.getAttribute( 'href' ) || '';
			if ( ! raw || raw.charAt( 0 ) === '#' || /^(mailto:|tel:|javascript:)/i.test( raw ) ) {
				return;
			}
			var u;
			try {
				u = new URL( a.href, location.href );
			} catch ( err ) {
				return;
			}
			if ( u.origin !== location.origin ) {
				return;
			}
			if ( u.searchParams.get( 'mlountr_edit' ) === '1' ) {
				return;
			}
			u.searchParams.set( 'mlountr_edit', '1' );
			e.preventDefault();
			window.location.href = u.toString();
		}, true );

		/* ------------------------------------------------------------ pencil */
		var pencilEl = null;
		var pencilTarget = null;
		var pencilTimer = 0;
		var pencilFrame = 0;
		var pencilPending = null;

		function pencilNode() {
			if ( pencilEl && document.body.contains( pencilEl ) ) {
				return pencilEl;
			}
			pencilEl = document.createElement( 'span' );
			pencilEl.id = 'mt-pencil';
			pencilEl.setAttribute( 'role', 'button' );
			pencilEl.setAttribute( 'tabindex', '0' );
			pencilEl.setAttribute( 'aria-label', T('editTranslation') );
			pencilEl.textContent = '\u270E';
			pencilEl.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				e.stopPropagation();
				activatePencil();
			}, true );
			pencilEl.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) {
					e.preventDefault();
					activatePencil();
				}
			} );
			document.body.appendChild( pencilEl );
			return pencilEl;
		}

		function clearHover() {
			document.querySelectorAll( '.mt-hover' ).forEach( function ( n ) {
				n.classList.remove( 'mt-hover' );
			} );
		}

		function hidePencil() {
			if ( pencilTimer ) {
				clearTimeout( pencilTimer );
				pencilTimer = 0;
			}
			if ( pencilEl ) {
				pencilEl.classList.remove( 'is-on' );
			}
			pencilTarget = null;
			clearHover();
		}


		// Breadcrumbs come from the theme or from a dozen SEO plugins; treat every
		// crumb as its own unit instead of the whole trail.
		var MT_CRUMB_SEL = '[class*="breadcrumb" i], nav[aria-label*="breadcrumb" i], [itemtype*="BreadcrumbList"], .yoast-breadcrumb, .rank-math-breadcrumb, .seopress-breadcrumb, .aioseo-breadcrumbs, .woocommerce-breadcrumb';

		function crumbTarget( el ) {
			var box = el.closest ? el.closest( MT_CRUMB_SEL ) : null;
			if ( ! box ) {
				return null;
			}
			var cand = el.closest( 'a,span,li' );
			while ( cand && cand !== box ) {
				var t = norm( cand.textContent );
				if ( t && t.length <= 80 && ! /^[\/\>\-|]+$/.test( t ) ) {
					return cand;
				}
				cand = cand.parentElement ? cand.parentElement.closest( 'a,span,li' ) : null;
			}
			return null;
		}

		function pencilTargetFor( el ) {
			if ( ! el || ! el.closest ) {
				return null;
			}
			if ( el.closest( '#wpadminbar' ) || isOurUI( el ) ) {
				return null;
			}
			// Only the wrapper spans we inject around text nodes are opaque;
			// real elements carry .mt-hit as a state class and stay editable.
			if ( el.hasAttribute && el.hasAttribute( 'data-mt-tn' ) ) {
				return null;
			}
			if ( isHiddenText( el ) ) {
				return null;
			}
			// Quantity pickers and other form widgets are controls, not copy.
			if ( el.closest && el.closest( '.quantity, .wd-quantity, form.cart, .wd-add-to-cart' ) ) {
				return null;
			}
			if ( isPriceContext( el ) ) {
				return null;
			}
			if ( /^(INPUT|SELECT|TEXTAREA|BUTTON|OPTION)$/.test( el.tagName ) ) {
				return null;
			}
			if ( el.closest( '.mt-switch' ) || el.closest( 'a[hreflang]' ) || el.closest( '.mt-menu-item' ) ) {
				return null;
			}
			if ( el.tagName === 'IMG' ) {
				return el;
			}

			if ( el.closest && el.closest( MT_CRUMB_SEL ) ) {
				return crumbTarget( el );   // null for "/" separators: no pencil
			}

			var inner = el.closest( 'img' );
			if ( inner ) {
				return inner;
			}

			// Icon wrappers hold exactly one image and no text: that image is the
			// editable unit, otherwise such cards never show a pencil.
			if ( el.querySelectorAll ) {
				var imgs = el.querySelectorAll( 'img' );
				if ( 1 === imgs.length && ! norm( el.textContent ) ) {
					return imgs[ 0 ];
				}
			}
			// Word-level precision: a standalone inline element is its own unit.
			// Inside a paragraph that mixes text and inline markup the paragraph
			// wins, otherwise editing one word would destroy the sentence.
			var inline = el.closest( 'span,strong,b,em,i,small,code,mark,del,ins,sup,sub,a' );
			if ( inline ) {
				var itxt = norm( inline.textContent );
				if ( itxt && itxt.length <= 120 && ! isNumberLike( itxt ) && ! hasNumericChildren( inline ) ) {
					var para = inline.closest( 'p' );
					if ( para && norm( para.textContent ) !== itxt ) {
						return para;
					}
					return inline;
				}
			}

			var block = paragraphHost( el );
			if ( block ) {
				return block;
			}

			// Layout containers built from plain divs: only accept the element the
			// pointer is actually over, and only when it holds a single short text
			// run — never climb to a wrapper that spans several lines.
			var own = norm( el.textContent );
			if ( ! own || own.length > 120 || isNumberLike( own ) || hasNumericChildren( el ) ) {
				return null;
			}
			var kids = el.children || [];
			for ( var k = 0; k < kids.length; k++ ) {
				if ( /^(DIV|P|H[1-6]|LI|UL|OL|TABLE|SECTION|ARTICLE)$/.test( kids[ k ].tagName ) ) {
					return null;
				}
			}
			return el;
		}


		// Many builders cover a card with an absolutely positioned <a> that has no
		// text (Woodmart "wd-fill", Elementor overlay links). e.target is then the
		// overlay, so look through the stack and take the first real target.

		// Pick the crumb under the pointer by geometry: overlays and pointer-events
		// tricks make hit testing unreliable inside breadcrumb trails.
		function crumbAt( box, x, y ) {
			var items = box.querySelectorAll( 'a,span,li' );
			var best = null;
			var bestArea = Infinity;
			for ( var i = 0; i < items.length; i++ ) {
				var el = items[ i ];
				var t = norm( el.textContent );
				if ( ! t || t.length > 80 || isNumberLike( t ) || /^[\/\>\-|]+$/.test( t ) ) {
					continue;
				}
				var r = el.getBoundingClientRect();
				if ( x >= r.left && x <= r.right && y >= r.top && y <= r.bottom ) {
					var area = r.width * r.height;
					if ( area < bestArea ) {
						best = el;
						bestArea = area;
					}
				}
			}
			return best;
		}

		function targetAtPoint( x, y, fallback ) {
			// Pointer over our own chrome or the WordPress toolbar: never look
			// through it at the page underneath, otherwise those labels get a
			// pencil.
			var topEl = document.elementFromPoint( x, y );
			if ( topEl && ( isOurUI( topEl ) || ( topEl.closest && topEl.closest( '#wpadminbar' ) ) ) ) {
				return null;
			}

			// Breadcrumbs first: geometry decides, separators get nothing.
			var cbox = topEl && topEl.closest ? topEl.closest( MT_CRUMB_SEL ) : null;
			if ( cbox ) {
				return crumbAt( cbox, x, y );
			}

			var stack = [];
			try {
				stack = document.elementsFromPoint( x, y ) || [];
			} catch ( err ) {
				stack = [];
			}
			for ( var i = 0; i < stack.length; i++ ) {
				var cand = pencilTargetFor( stack[ i ] );
				if ( cand ) {
					// A banner image often lies under its own caption: prefer the
					// caption when the pointer is really over text.
					if ( 'IMG' === cand.tagName ) {
						var asText = pickInside( boxFor( cand ), x, y, true );
						if ( asText ) {
							return asText;
						}
					}
					return cand;
				}
			}

			var direct = pencilTargetFor( fallback );
			if ( direct ) {
				return direct;
			}

			// Last resort: geometry inside the enclosing card.
			return pickInside( boxFor( fallback ), x, y );
		}


		// Our editor chrome (panel, bottom bar, pickers, toasts) must never be a target.
		function isOurUI( el ) {
			var n = el;
			while ( n && n !== document.body ) {
				if ( n.id && 0 === n.id.indexOf( 'mt-' ) ) {
					return true;
				}
				// The admin toolbar is WordPress chrome, not translatable copy.
				if ( 'wpadminbar' === n.id ) {
					return true;
				}
				if ( n.classList && ( n.classList.contains( 'mt-toast' ) || n.classList.contains( 'mt-switch' ) ) ) {
					return true;
				}
				n = n.parentElement;
			}
			return false;
		}

		// Some builders set pointer-events:none on card content, so hit testing
		// never returns the text. Fall back to pure geometry inside the card.
		var BLOCK_TEXT_TAG = /^(P|LI|H1|H2|H3|H4|H5|H6|TD|TH|FIGCAPTION|DT|DD|BLOCKQUOTE|PRE)$/;

		function pickInside( box, x, y, textOnly ) {
			if ( ! box || ! box.querySelectorAll ) {
				return null;
			}
			if ( box.closest && box.closest( '#wpadminbar' ) ) {
				return null;
			}
			var cands = box.querySelectorAll( 'h1,h2,h3,h4,h5,h6,p,span,strong,em,b,i,li,td,figcaption,dt,dd,div' );
			var best = null;
			var bestArea = Infinity;
			for ( var j = 0; j < cands.length; j++ ) {
				var el = cands[ j ];
				if ( isOurUI( el ) ) {
					continue;
				}
				var txt = directText( el );
				if ( isNumberLike( txt ) || isHiddenText( el ) || hasNumericChildren( el ) ) {
					continue;
				}
				if ( el.closest && el.closest( '.quantity, .wd-quantity, form.cart, .wd-add-to-cart' ) ) {
					continue;
				}
				if ( isPriceContext( el ) ) {
					continue;
				}
				// Real text blocks (a paragraph, a list item) can be long; inline
				// markup and layout divs stay tightly capped.
				var cap = BLOCK_TEXT_TAG.test( el.tagName ) ? 2000 : 120;
				if ( ! txt || txt.length > cap ) {
					continue;
				}
				var r = el.getBoundingClientRect();
				if ( x >= r.left && x <= r.right && y >= r.top && y <= r.bottom ) {
					var area = r.width * r.height;
					if ( area < bestArea ) {
						best = el;
						bestArea = area;
					}
				}
			}
			if ( best || textOnly ) {
				return best;
			}

			var imgs = box.querySelectorAll( 'img' );
			var bestImg = null;
			var bestImgArea = Infinity;
			for ( var k = 0; k < imgs.length; k++ ) {
				if ( isOurUI( imgs[ k ] ) ) {
					continue;
				}
				var ri = imgs[ k ].getBoundingClientRect();
				if ( x >= ri.left && x <= ri.right && y >= ri.top && y <= ri.bottom ) {
					var ia = ri.width * ri.height;
					if ( ia < bestImgArea ) {
						bestImg = imgs[ k ];
						bestImgArea = ia;
					}
				}
			}
			return bestImg;
		}

		// Only text that belongs to this element directly, so wrappers that just
		// hold other elements are never offered as a target.
		function directText( el ) {
			var out = '';
			for ( var n = el.firstChild; n; n = n.nextSibling ) {
				if ( 3 === n.nodeType ) {
					out += n.nodeValue;
				}
			}
			return norm( out );
		}

		function boxFor( el ) {
			if ( ! el || ! el.closest ) {
				return null;
			}
			var box = el.closest( '.promo-banner, .wd-info-box, .info-box-wrapper, .banner, .wd-cat, .product, article, li, .elementor-element' );
			if ( box ) {
				return box;
			}
			// Unknown markup: climb a few levels so captions inside the card are
			// still reachable from the image that sits behind them.
			var n = el;
			for ( var i = 0; i < 6 && n && n.parentElement; i++ ) {
				n = n.parentElement;
			}
			return n || el.parentElement;
		}

		
		function pencilSize() {
			// Coarse pointers get the larger CSS size; keep positioning in sync
			// so the button stays centred on the element corner.
			return window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches ? 40 : 32;
		}

		function showPencil( el, px, py ) {
			var node = pencilNode();
			var r = el.getBoundingClientRect();
			if ( ! r || ! r.width || ! r.height ) {
				return;
			}
			pencilTarget = el;
			var isImg = el.tagName === 'IMG';
			node.textContent = isImg ? '\uD83D\uDDBC' : '\u270E';
			node.dataset.kind = isImg ? 'img' : 'text';
			var half = pencilSize() / 2;
			var tx, ty;
			if ( typeof px === 'number' ) {
				tx = px + 14;
				ty = py - pencilSize() - 6;
			} else {
				// Centre of the visible part: easier to hit than the corner, and
				// still reachable for elements taller than the viewport.
				var vw = window.innerWidth || 0;
				var vh = window.innerHeight || 0;
				var left = Math.max( r.left, 0 );
				var right = Math.min( r.right, vw );
				var top = Math.max( r.top, 0 );
				var bottom = Math.min( r.bottom, vh );
				if ( right <= left || bottom <= top ) {
					left = r.left;
					right = r.right;
					top = r.top;
					bottom = r.bottom;
				}
				tx = ( left + right ) / 2 - half;
				ty = ( top + bottom ) / 2 - half;
			}
			tx = Math.max( 4, Math.min( window.innerWidth - pencilSize() - 4, Math.round( tx ) ) );
			ty = Math.max( 4, Math.min( window.innerHeight - pencilSize() - 4, Math.round( ty ) ) );
			node.style.top = ty + 'px';
			node.style.left = tx + 'px';
			node.classList.add( 'is-on' );
			clearHover();
			el.classList.add( 'mt-hover' );
		}

		function activatePencil() {
			if ( ! pencilTarget ) {
				return;
			}
			var t = pencilTarget;
			try {
				if ( t.tagName === 'IMG' ) {
					openImage( t );
				} else {
					// Prefer the stored source: on a translated page the visible
					// text is already the translation.
					var entry = null;
					var srcAttr = ( t.getAttribute && t.getAttribute( 'data-mt-src' ) ) || '';
					var visible = t.textContent ? norm( t.textContent ) : '';
					var list = DATA.entries || [];
					if ( srcAttr ) {
						entry = { s: srcAttr, t: '', tr: {}, c: 'title' };
					} else if ( visible ) {
						entry = lookup( visible );
						// Whole paragraph visible text has no single entry: let
						// openPanel resolve the block by its translated text.
					}
					openPanel( t, null, entry );
				}
			} catch ( err ) {
				toast( T('cantOpen'), 'err' );
			}
			hidePencil();
		}

		document.addEventListener( 'pointermove', function ( e ) {
			if ( EDIT_MODE !== 'pencil' ) {
				return;
			}
			if ( pencilEl && pencilEl.contains( e.target ) ) {
				return;
			}
			pencilPending = { x: e.clientX, y: e.clientY, el: e.target };
			if ( pencilFrame ) {
				return;
			}
			// A timeout instead of requestAnimationFrame: rAF is paused in
			// background tabs, which made the pencil look broken there.
			pencilFrame = setTimeout( function () {
				pencilFrame = 0;
				var pt = pencilPending || {};
				var t = targetAtPoint( pt.x || 0, pt.y || 0, pt.el || null );
				if ( ! t ) {
					hidePencil();
					return;
				}
				if ( t !== pencilTarget ) {
					showPencil( t );
				}
			}, 50 );
		}, { passive: true } );

		document.addEventListener( 'touchstart', function ( e ) {
			if ( EDIT_MODE !== 'pencil' ) {
				return;
			}
			var touch = ( e.touches && e.touches[ 0 ] ) || e;
			var t = targetAtPoint( touch.clientX || 0, touch.clientY || 0, e.target );
			if ( ! t ) {
				return;
			}
			showPencil( t );
			if ( pencilTimer ) {
				clearTimeout( pencilTimer );
			}
			pencilTimer = setTimeout( hidePencil, 3000 );
		}, { passive: true } );

		window.addEventListener( 'scroll', function () {
			if ( EDIT_MODE === 'pencil' && pencilTarget ) {
				showPencil( pencilTarget );
			}
		}, { passive: true } );

		var saveBtn = document.getElementById( 'mt-save' );
		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', saveMulti );
		}

		var xBtn = document.getElementById( 'mt-x' );
		if ( xBtn ) {
			xBtn.addEventListener( 'click', closePanel );
		}

		var imgX = document.getElementById( 'mt-img-x' );
		if ( imgX ) {
			imgX.addEventListener( 'click', closeImage );
		}

		initPicker();

		var seoBtn = document.getElementById( 'mt-seo' );
		if ( seoBtn ) {
			seoBtn.addEventListener( 'click', openSeo );
		}
		var seoX = document.getElementById( 'mt-seo-x' );
		if ( seoX ) {
			seoX.addEventListener( 'click', closeSeo );
		}
		var seoSave = document.getElementById( 'mt-seo-save' );
		if ( seoSave ) {
			seoSave.addEventListener( 'click', saveSeo );
		}

		document.addEventListener( 'keydown', function ( e ) {
			if ( ( e.ctrlKey || e.metaKey ) && e.key === 'Enter' ) {
				var p = document.getElementById( 'mt-panel' );
				if ( p && ! p.hidden ) {
					saveMulti();
				}
			}
			if ( e.key === 'Escape' ) {
				if ( closePicker() ) {
					return;
				}
				closeSeo();
				closePanel();
				closeImage();
		mtPanelGuard();
			}
		} );

		var exit = document.getElementById( 'mt-exit' );
		if ( exit ) {
			exit.addEventListener( 'click', function () {
				var u = new URL( location.href );
				u.searchParams.delete( 'mlountr_edit' );
				location.href = u.toString();
			} );
		}

		var scanBtn = document.getElementById( 'mt-toggle-scan' );
		if ( scanBtn ) {
			scanBtn.addEventListener( 'click', function () {
				state.scan = ! state.scan;
				scanBtn.classList.toggle( 'is-on', state.scan );
				unmark();
				collect();
				toast( state.scan ? T('scanOn') : T('scanOff'), 'ok' );
			} );
		}

		var autoBtn = document.getElementById( 'mt-auto' );
		if ( autoBtn ) {
			autoBtn.addEventListener( 'click', function () {
				var pending = ( DATA.entries || [] ).filter( function ( e ) {
					return ! currentValue( e );
				} );
				if ( ! pending.length ) {
					toast( T('noPending'), 'ok' );
					return;
				}
				autoBtn.disabled = true;
				var done = 0;
				var totalPending = pending.length;

				function patchDom() {
					// state.bound is a WeakMap (not iterable) — walk the DOM instead.
					[].forEach.call( document.body.querySelectorAll( '.mt-hit' ), function ( el ) {
						var entry = state.bound.get( el );
						if ( ! entry ) { return; }
						var live = currentValue( entry );
						if ( ! live || ( el.children && el.children.length > 0 ) ) { return; }
						el.textContent = live;
						el.classList.remove( 'mt-missing' );
					} );
					unmark();
					buildMaps();
					collect();
					updateStat();
				}

				function step() {
					var batch = ( DATA.entries || [] ).filter( function ( e ) {
						return ! currentValue( e );
					} ).slice( 0, 20 );

					if ( ! batch.length ) {
						try {
							patchDom();
						} catch ( e ) {
							// Never mask a finished translation: fall back to a reload.
							location.reload();
							return;
						}
						progressBar(
							Ts('batchDone', done),
							T('refreshPage'),
							function () { location.reload(); }
						);
						autoBtn.disabled = false;
						return;
					}

					progressBar( Ts('batchProgress', done, totalPending) );

					fetch( DATA.restUrl + 'auto-translate', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': DATA.nonce },
						credentials: 'same-origin',
						body: JSON.stringify( {
							lang: DATA.lang,
							texts: batch.map( function ( e ) {
								return e.s;
							} ),
							save: true
						} )
					} ).then( function ( r ) {
						return r.json();
					} ).then( function ( res ) {
						var map = res.map || {};
						var n = 0;
						batch.forEach( function ( e ) {
							if ( map[ e.s ] ) {
								e.tr = e.tr || {};
								e.tr[ DATA.lang ] = map[ e.s ];
								e.t = map[ e.s ];
								n++;
							}
						} );
						if ( ! n ) {
							patchDom();
							progressBar(
								res && res.message ? Ts('mtFailedPrefix', res.message) : Ts('batchEmpty', totalPending),
								T('close'),
								progressDone
							);
							autoBtn.disabled = false;
							return;
						}
						done += n;
						step();
					} ).catch( function ( err ) {
						progressBar( Ts('mtFailedPrefix', err.message), T('close'), progressDone );
						autoBtn.disabled = false;
					} );
				}

				step();
			} );
		}
	}

	/* ---------------------------------------------------------------- start */

	
	// Clicks inside the image panel must never reach the theme/Elementor
	// handlers underneath (sticky headers, link wrappers, lightboxes).
	function mtPanelGuard() {
		var panel = document.getElementById( 'mt-imgpanel' );
		if ( ! panel || panel.dataset.mtGuard ) {
			return;
		}
		panel.dataset.mtGuard = '1';
		[ 'mousedown', 'mouseup', 'click', 'touchstart', 'touchend', 'pointerdown' ].forEach( function ( ev ) {
			panel.addEventListener( ev, function ( e ) {
				e.stopPropagation();
			}, false );
		} );
		// A click on the row but outside the input should still focus the input.
		panel.addEventListener( 'click', function ( e ) {
			var row = e.target && e.target.closest ? e.target.closest( '.mt-alt-i' ) : null;
			if ( row && e.target.tagName !== 'INPUT' ) {
				var inp = row.querySelector( 'input' );
				if ( inp ) { inp.focus(); }
			}
		}, false );
	}


	/* ---------------------------------------------------------------- drag */

	var DRAG_KEY = 'mlountr_panel_pos';

	function panelPosKey( panel ) {
		return DRAG_KEY + ':' + ( panel.id || 'panel' );
	}

	function restorePanelPos( panel ) {
		try {
			var p = JSON.parse( localStorage.getItem( panelPosKey( panel ) ) || 'null' );
			if ( ! p || ! p.l || ! p.t ) {
				return;
			}
			panel.style.left = p.l;
			panel.style.top = p.t;
			panel.style.right = 'auto';
			panel.style.bottom = 'auto';
		} catch ( e ) {}
	}

	function resetPanelPos( panel ) {
		panel.style.left = '';
		panel.style.top = '';
		panel.style.right = '';
		panel.style.bottom = '';
		try { localStorage.removeItem( panelPosKey( panel ) ); } catch ( e ) {}
	}

	function makeDraggable( panel ) {
		var head = panel.querySelector( '.mt-panel-head' );
		if ( ! head || head.__mtDrag ) {
			return;
		}
		head.__mtDrag = true;
		restorePanelPos( panel );

		head.addEventListener( 'pointerdown', function ( e ) {
			if ( e.button !== undefined && e.button !== 0 ) {
				return;
			}
			if ( e.target.closest && e.target.closest( '.mt-x,button,a,input,textarea,select' ) ) {
				return;
			}
			var r = panel.getBoundingClientRect();
			panel.style.left = r.left + 'px';
			panel.style.top = r.top + 'px';
			panel.style.right = 'auto';
			panel.style.bottom = 'auto';

			var dx = e.clientX - r.left;
			var dy = e.clientY - r.top;
			document.body.classList.add( 'mt-dragging' );

			function onMove( ev ) {
				var w = panel.offsetWidth || 400;
				var x = Math.max( 4, Math.min( window.innerWidth - Math.min( w, window.innerWidth - 8 ) - 4, ev.clientX - dx ) );
				var y = Math.max( 4, Math.min( window.innerHeight - 44, ev.clientY - dy ) );
				panel.style.left = x + 'px';
				panel.style.top = y + 'px';
			}

			function onUp() {
				document.removeEventListener( 'pointermove', onMove );
				document.removeEventListener( 'pointerup', onUp );
				document.removeEventListener( 'pointercancel', onUp );
				document.body.classList.remove( 'mt-dragging' );
				try {
					localStorage.setItem( panelPosKey( panel ), JSON.stringify( { l: panel.style.left, t: panel.style.top } ) );
				} catch ( err ) {}
			}

			document.addEventListener( 'pointermove', onMove );
			document.addEventListener( 'pointerup', onUp );
			document.addEventListener( 'pointercancel', onUp );
			e.preventDefault();
		} );

		// Double-click the title bar to snap back to the default corner.
		head.addEventListener( 'dblclick', function ( e ) {
			if ( e.target.closest && e.target.closest( '.mt-x' ) ) {
				return;
			}
			resetPanelPos( panel );
		} );
	}

	function initDraggable() {
		[].forEach.call( document.querySelectorAll( '#mt-panel, #mt-imgpanel, #mt-seopanel' ), makeDraggable );
	}

function boot() {
		if ( state.started ) {
			return;
		}
		root = document.getElementById( 'mt-editor-root' );
		if ( ! root ) {
			return;
		}
		state.started = true;

		try {
			DATA = JSON.parse( root.getAttribute( 'data-boot' ) || '{}' );
		} catch ( e ) {
			// Fallback: boot payload is base64 (block HTML contains quotes/JSON).
			try {
				var bin = atob( root.getAttribute( 'data-boot' ) || '' );
				var bytes = new Uint8Array( bin.length );
				for ( var i = 0; i < bin.length; i++ ) {
					bytes[ i ] = bin.charCodeAt( i );
				}
				DATA = JSON.parse( new TextDecoder().decode( bytes ) );
			} catch ( e2 ) {
				DATA = {};
			}
		}

		document.body.classList.add( 'mt-editing' );
		buildMaps();
		bindEvents();
		initDraggable();
		collect();

		setTimeout( function () {
			unmark();
			collect();
		}, 1800 );

		// Save confirmation survives the reload that follows a save.
		try {
			var flash = sessionStorage.getItem( 'mlountr_flash' );
			if ( flash ) {
				sessionStorage.removeItem( 'mlountr_flash' );
				setTimeout( function () {
					toast( flash, 'ok' );
				}, 600 );
			}
		} catch ( e ) {}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();


/* Close buttons are spans (theme button styles are avoided), so add keyboard support. */
( function () {
	function bind() {
		[].forEach.call( document.querySelectorAll( '.mt-x' ), function ( b ) {
			if ( b.__mtKey ) { return; }
			b.__mtKey = true;
			b.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar' ) {
					e.preventDefault();
					b.click();
				}
			} );
		} );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', bind );
	} else {
		bind();
	}
} )();


/* Image panel tabs: Image / ALT */
( function () {
	function show( which ) {
		var altSec = document.getElementById( 'mt-alt-sec' );
		var imgSec = document.getElementById( 'mt-img-sec' );
		var tabAlt = document.getElementById( 'mt-tab-alt' );
		var tabImg = document.getElementById( 'mt-tab-img' );
		if ( ! altSec || ! imgSec ) { return; }
		var isAlt = which === 'alt';
		altSec.hidden = ! isAlt;
		imgSec.hidden = isAlt;
		if ( tabAlt ) { tabAlt.classList.toggle( 'is-on', isAlt ); }
		if ( tabImg ) { tabImg.classList.toggle( 'is-on', ! isAlt ); }
	}
	function bind() {
		var a = document.getElementById( 'mt-tab-alt' );
		var i = document.getElementById( 'mt-tab-img' );
		if ( a ) { a.addEventListener( 'click', function () { show( 'alt' ); } ); }
		if ( i ) { i.addEventListener( 'click', function () { show( 'img' ); } ); }
		[ a, i ].forEach( function ( el ) {
			if ( ! el ) { return; }
			el.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); el.click(); }
			} );
		} );
	}
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', bind ); } else { bind(); }
} )();
