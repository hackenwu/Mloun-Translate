<?php
/**
 * Automatic page translation on visit (administrators only).
 *
 * The page renders immediately with whatever is already in the dictionary,
 * then a small inline script hands the still-untranslated strings of that
 * page to the REST layer in batches. Nothing is translated for visitors.
 *
 * @package Mloun_Translate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Auto
 */
class MLOUNTR_Auto {

	/**
	 * Strings per REST call.
	 *
	 * @var int
	 */
	const BATCH = 30;

	/**
	 * Safety cap per page view: never fire more than this many strings.
	 *
	 * @var int
	 */
	const MAX_PER_PAGE = 90;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'maybe_queue' ), 98 );
	}

	/**
	 * Feature switch.
	 *
	 * @return bool
	 */
	public static function enabled() {
		// Superseded by PRO instant translation while the PRO plugin is active:
		// its own "Who triggers it" setting (Nobody / Editors / Every visitor)
		// governs instead. The stored checkbox value is kept untouched, so
		// deactivating PRO restores the previous free behaviour.
		if ( defined( 'MTP_VERSION' ) ) {
			return false;
		}
		return ! empty( MLOUNTR_Languages::get( 'auto_on_visit' ) );
	}

	/**
	 * Only administrators ever trigger translation.
	 *
	 * @return bool
	 */
	public static function can_trigger() {
		return self::enabled()
			&& is_user_logged_in()
			&& current_user_can( 'manage_options' )
			&& ! is_admin()
			&& MLOUNTR_Router::is_translating()
			&& ! MLOUNTR_Languages::is_default( MLOUNTR_Router::current() )
			&& (bool) MLOUNTR_Languages::get( 'auto_provider' );
	}

	/**
	 * Is this string worth sending to a provider?
	 *
	 * @param string $source Source text.
	 * @return bool
	 */
	public static function translatable( $source, $lang = '' ) {
		$source = (string) $source;
		if ( '' === trim( $source ) ) {
			return false;
		}
		if ( MLOUNTR_Translator::is_number_like( $source ) || MLOUNTR_Translator::is_currency_like( $source ) ) {
			return false;
		}
		if ( '' !== $lang && self::already_translated( $source, $lang ) ) {
			return false;
		}
		// Never send markup blobs; the paragraph editor handles those.
		return strlen( $source ) <= 2000;
	}

	/**
	 * Does this source already look like it is written in the target language?
	 *
	 * Stops CJK-to-CJK round trips that cost quota and return the input.
	 *
	 * @param string $source Source text.
	 * @param string $lang   Language code.
	 * @return bool
	 */
	private static function already_translated( $source, $lang ) {
		$short = strtolower( substr( (string) $lang, 0, 2 ) );
		if ( ! in_array( $short, array( 'zh', 'ja', 'ko' ), true ) ) {
			return false;
		}
		$cjk = preg_match_all( '/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $source );
		$all = preg_match_all( '/\S/u', $source );
		return $all > 0 && ( $cjk / $all ) > 0.3;
	}

	/**
	 * Print the boot payload when this page still has untranslated strings.
	 *
	 * @return void
	 */
	public static function maybe_queue() {
		if ( ! self::can_trigger() || ! is_admin_bar_showing() ) {
			return;
		}

		$lang = MLOUNTR_Router::current();
		$seen = MLOUNTR_Translator::seen();
		if ( ! $seen ) {
			return;
		}

		$dict    = MLOUNTR_Store::map( $lang );
		$pending = array();
		foreach ( $seen as $source => $row ) {
			if ( ! self::translatable( $source, $lang ) ) {
				continue;
			}
			$hash = MLOUNTR_Store::hash( $source );
			if ( ! empty( $dict[ $hash ] ) ) {
				continue;
			}
			$pending[] = $source;
			if ( count( $pending ) >= self::MAX_PER_PAGE ) {
				break;
			}
		}

		if ( ! $pending ) {
			return;
		}

		// UI text follows the editing user's profile language, not the page
		// language (the page may be /fr/ while the profile is Chinese).
		if ( class_exists( 'MLOUNTR_Editor' ) ) {
			MLOUNTR_Editor::load_user_locale_domain();
		}

		$payload = array(
			'rest'  => esc_url_raw( rest_url( 'mloun-translate/v1/auto-page' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'lang'  => $lang,
			'texts' => array_values( $pending ),
			'batch' => self::BATCH,
			'msg'   => __( 'Translating this page…', 'mloun-translate' ),
		);

		printf(
			'<script id="mt-auto-page" type="application/json">%s</script>',
			wp_json_encode( $payload ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON inside a script tag, slashes escaped by json_encode.
		);
		self::script();
	}

	/**
	 * Client: send batches, then reload once.
	 *
	 * @return void
	 */
	private static function script() {
		?>
<script>
( function () {
	var node = document.getElementById( 'mt-auto-page' );
	if ( ! node ) { return; }
	var data;
	try { data = JSON.parse( node.textContent ); } catch ( e ) { return; }
	if ( ! data || ! data.texts || ! data.texts.length ) { return; }

	var key = 'mlountr_auto_' + data.lang + ':' + location.pathname;
	try { if ( sessionStorage.getItem( key ) === 'done' ) { return; } } catch ( e ) {}

	var toast = document.createElement( 'div' );
	toast.textContent = data.msg;
	toast.style.cssText = 'position:fixed;left:18px;bottom:18px;z-index:2147483000;background:#111;color:#fff;padding:9px 14px;border-radius:8px;font:13px/1.4 system-ui,-apple-system,sans-serif;box-shadow:0 6px 18px rgba(0,0,0,.25);transition:opacity .25s';
	document.body.appendChild( toast );
	requestAnimationFrame( function () { toast.style.opacity = '1'; } );

	var queue = data.texts.slice();
	var translated = 0;
	var rounds = 0;

	function finish() {
		try { sessionStorage.setItem( key, 'done' ); } catch ( e ) {}
		toast.style.opacity = '0';
		setTimeout( function () { toast.parentNode && toast.parentNode.removeChild( toast ); }, 300 );
		if ( translated > 0 ) {
			location.reload();
		}
	}

	function step() {
		if ( ! queue.length || rounds >= 3 ) { finish(); return; }
		rounds++;
		var batch = queue.slice( 0, data.batch || 30 );
		fetch( data.rest, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
			body: JSON.stringify( { lang: data.lang, texts: batch } )
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( ! res || ! res.ok ) { finish(); return; }
			var map = res.map || {};
			var got = 0;
			for ( var k in map ) {
				if ( Object.prototype.hasOwnProperty.call( map, k ) && map[ k ] ) { got++; }
			}
			translated += got;
			queue = queue.filter( function ( t ) { return ! ( t in map ); } );
			if ( ! got ) { finish(); return; }
			step();
		} ).catch( function () { finish(); } );
	}

	step();
}() );
</script>
		<?php
	}
}
