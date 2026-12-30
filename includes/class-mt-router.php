<?php
/**
 * URL routing: /zh/... prefix, language detection, home_url rewriting.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Router
 */
class MLOUNTR_Router {

	/**
	 * Current language.
	 *
	 * @var string
	 */
	private static $lang = '';

	/**
	 * Whether detection already ran.
	 *
	 * @var bool
	 */
	private static $detected = false;

	/**
	 * Request URI exactly as received, before the prefix is stripped.
	 *
	 * @var string|null
	 */
	private static $raw_uri = null;

	/**
	 * Whether the front-end editor is active for this request.
	 *
	 * @var bool
	 */
	private static $editor = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'home_url', array( __CLASS__, 'filter_home_url' ), 99, 4 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'filter_redirect_canonical' ), 10, 2 );
		// WooCommerce caches these permalinks before our home_url filter runs.
		add_filter( 'woocommerce_return_to_shop_redirect', array( __CLASS__, 'filter_home_url' ), 99, 1 );
		add_filter( 'woocommerce_get_return_url', array( __CLASS__, 'filter_home_url' ), 99, 1 );
		add_filter( 'woocommerce_continue_shopping_redirect', array( __CLASS__, 'filter_home_url' ), 99, 1 );
	}

	/**
	 * Stop WordPress from redirecting a prefixed URL onto itself.
	 *
	 * The request URI is stripped before parsing, so core compares "/" with
	 * the filtered home_url() "/zh/" and issues a self-redirect. When the only
	 * difference is the language prefix, cancel the redirect.
	 *
	 * @param string|false $redirect_url  Target.
	 * @param string       $requested_url Requested.
	 * @return string|false
	 */
	public static function filter_redirect_canonical( $redirect_url, $requested_url ) {
		if ( ! $redirect_url || ! self::is_translating() ) {
			return $redirect_url;
		}
		if ( self::normalize_path( $redirect_url ) === self::normalize_path( $requested_url ) ) {
			return false;
		}
		return $redirect_url;
	}

	/**
	 * Path (+query) without host and without the language prefix.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function normalize_path( $url ) {
		$parts = wp_parse_url( (string) $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$lang  = self::current();
		if ( ! MLOUNTR_Languages::is_default( $lang ) ) {
			$path = preg_replace( '#^/' . preg_quote( $lang, '#' ) . '(/|$)#', '/', $path );
		}
		$path = preg_replace( '#/+#', '/', (string) $path );
		if ( '' === $path ) {
			$path = '/';
		}
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return $path . $query;
	}

	/**
	 * Prefix generated front-end URLs with the active language.
	 *
	 * @param string $url     URL.
	 * @param string $path    Path.
	 * @param mixed  $scheme  Scheme.
	 * @param mixed  $blog_id Blog id.
	 * @return string
	 */
	public static function filter_home_url( $url, $path = '', $scheme = null, $blog_id = null ) {
		if ( ! self::is_translating() ) {
			return $url;
		}
		if ( false !== strpos( (string) $url, '/wp-json' ) || false !== strpos( (string) $url, 'rest_route=' ) || false !== strpos( (string) $url, 'wp-admin' ) ) {
			return $url;
		}
		return self::add_prefix( $url );
	}

	/**
	 * Raw request URI, sanitized once per request.
	 *
	 * The value is reused when the router rewrites $_SERVER['REQUEST_URI'],
	 * so it must only ever hold characters that are legal in a URI.
	 *
	 * @return string
	 */
	private static function raw_uri() {
		if ( null === self::$raw_uri ) {
			self::$raw_uri = self::request_uri();
		}
		return self::$raw_uri;
	}

	/**
	 * The request URI, kept byte-for-byte.
	 *
	 * sanitize_text_field() deletes every %XX octet, which erased accented
	 * and non-Latin paths (café → caf, 联系我们 → empty). Only control
	 * characters are unsafe here: the value is parsed, never printed.
	 *
	 * @return string
	 */
	private static function request_uri() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the raw URI is parsed for routing and never printed; sanitize_text_field() would delete every %XX octet and break non-Latin paths.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$uri = preg_replace( '/[\x00-\x1F\x7F]/', '', $uri );
		return is_string( $uri ) ? substr( $uri, 0, 2048 ) : '';
	}

	/**
	 * Detect the language from the request URI.
	 */
	public static function detect() {
		self::raw_uri();
		if ( self::$detected ) {
			return;
		}
		self::$detected = true;
		self::$lang     = MLOUNTR_Languages::default_code();

		if ( defined( 'WP_CLI' ) ) {
			return;
		}

		$uri = self::request_uri();
		if ( '' === $uri ) {
			return;
		}

		// Admin and REST requests never carry a language prefix. Decide by path:
		// is_admin() is false on the front end, yet a logged-in editor request is
		// still a normal front-end page and must keep its language.
		$mt_path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( 0 === strpos( $mt_path, '/wp-admin' ) || 0 === strpos( $mt_path, '/wp-login.php' ) || self::is_rest_request() ) {
			return;
		}

		$parts = wp_parse_url( $uri );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? ( '?' . $parts['query'] ) : '';

		$home     = wp_parse_url( get_option( 'home' ) );
		$base     = isset( $home['path'] ) ? rtrim( $home['path'], '/' ) : '';
		$relative = $path;
		if ( '' !== $base && 0 === strpos( $relative, $base ) ) {
			$relative = substr( $relative, strlen( $base ) );
		}

		$segments = explode( '/', ltrim( $relative, '/' ) );
		$first    = isset( $segments[0] ) ? $segments[0] : '';

		foreach ( MLOUNTR_Languages::targets() as $code ) {
			if ( $first === $code ) {
				self::$lang = $code;
				array_shift( $segments );
				$rest = '/' . implode( '/', $segments );
				if ( '/' === $rest ) {
					$rest = '/';
				}
				/**
				 * Filters the incoming path of a language URL.
				 *
				 * PRO maps translated slugs back to the canonical path here.
				 *
				 * @param string $rest Path without the language prefix.
				 * @param string $code Language code.
				 */
				$rest = (string) apply_filters( 'mlountr_resolve_slug', $rest, $code );
				$_SERVER['REQUEST_URI'] = preg_replace( '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?%\[\]#]/', '', $base . $rest . $query );
				return;
			}
		}

		// No prefix: let PRO map a per-language domain (es.example.com) onto
		// its language. The path is already the canonical one, no rewrite.
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed for comparison only, never printed.
		$host = (string) preg_replace( '/:\d+$/', '', $host );
		/**
		 * Filters the language implied by the request host.
		 *
		 * PRO maps per-language domains onto their language here.
		 *
		 * @param string $lang Detected language code, '' when unknown.
		 * @param string $host Request host, lower case, no port.
		 */
		$host_lang = (string) apply_filters( 'mlountr_host_lang', '', $host );
		if ( '' !== $host_lang && in_array( $host_lang, MLOUNTR_Languages::targets(), true ) ) {
			self::$lang = $host_lang;
		}
	}

	/**
	 * Whether this is a REST request (REST_REQUEST is not defined this early).
	 *
	 * @return bool
	 */
	private static function is_rest_request() {
		$uri = self::request_uri();
		return false !== strpos( $uri, '/wp-json/' ) || false !== strpos( $uri, 'rest_route=' );
	}

	/**
	 * Forget the cached detection and parse the original URI again.
	 *
	 * Used by the front-end editor, which turns the request into an editor
	 * request after some code has already asked for the current language.
	 */
	public static function redetect() {
		self::raw_uri();

		self::$lang = MLOUNTR_Languages::default_code();

		$parts = wp_parse_url( self::$raw_uri );
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? ( '?' . $parts['query'] ) : '';

		$home     = wp_parse_url( get_option( 'home' ) );
		$base     = isset( $home['path'] ) ? rtrim( (string) $home['path'], '/' ) : '';
		$relative = $path;
		if ( '' !== $base && 0 === strpos( $relative, $base ) ) {
			$relative = substr( $relative, strlen( $base ) );
		}

		$segments = explode( '/', ltrim( $relative, '/' ) );
		$first    = isset( $segments[0] ) ? strtolower( (string) $segments[0] ) : '';

		$targets = array_map( 'strtolower', (array) MLOUNTR_Languages::targets() );
		if ( '' !== $first && in_array( $first, $targets, true ) ) {
			self::$lang = $first;
			array_shift( $segments );
			$rest = '/' . implode( '/', $segments );
			if ( '' === $rest || '/' === $rest ) {
				$rest = '/';
			}
			/** This filter is documented in includes/class-mt-router.php */
			$rest = (string) apply_filters( 'mlountr_resolve_slug', $rest, self::$lang );
			$_SERVER['REQUEST_URI'] = preg_replace( '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?%\[\]#]/', '', $base . $rest . $query );
		}

		// No prefix: fall back to a PRO per-language domain, see detect().
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed for comparison only, never printed.
		$host = (string) preg_replace( '/:\d+$/', '', $host );
		/** This filter is documented in includes/class-mt-router.php */
		$host_lang = (string) apply_filters( 'mlountr_host_lang', '', $host );
		if ( '' !== $host_lang && in_array( $host_lang, MLOUNTR_Languages::targets(), true ) ) {
			self::$lang = $host_lang;
		}

		self::$detected = true;
		if ( class_exists( 'MLOUNTR_Translator' ) ) {
			MLOUNTR_Translator::reset_active();
		}
	}

	public static function current() {
		self::raw_uri();
		if ( ! self::$detected ) {
			self::detect();
		}
		return self::$lang ? self::$lang : MLOUNTR_Languages::default_code();
	}

	/**
	 * Whether filters should translate this request.
	 *
	 * @return bool
	 */
	public static function is_translating() {
		if ( self::is_editor() ) {
			return ! MLOUNTR_Languages::is_default( self::current() );
		}
		if ( is_admin() || defined( 'WP_CLI' ) ) {
			return false;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}
		return ! MLOUNTR_Languages::is_default( self::current() );
	}

	/**
	 * Whether the front-end editor is active.
	 *
	 * @return bool
	 */
	public static function is_editor() {
		return self::$editor || self::is_scan();
	}

	/**
	 * True when the request carries a valid scan token (server-side crawler).
	 *
	 * @return bool
	 */
	public static function is_scan() {
		if ( empty( $_GET['mlountr_scan'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return false;
		}
		$sent   = sanitize_text_field( wp_unslash( $_GET['mlountr_scan'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$stored = get_transient( 'mlountr_scan_token' );
		return $stored && hash_equals( (string) $stored, $sent );
	}

	/**
	 * Target language of the current scan request.
	 *
	 * The crawler reads the default-language page (that is where real source
	 * strings live), but discoveries must be filed under the language the
	 * manager tab is scanning for. The scan URL carries it explicitly.
	 *
	 * @var string
	 */
	private static $scan_lang = '';

	/**
	 * Target language of the running scan, when the request carries a valid one.
	 *
	 * @return string Language code or '' when absent/invalid.
	 */
	public static function scan_lang() {
		if ( '' !== self::$scan_lang ) {
			return self::$scan_lang;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- read-only routing hint, validated below.
		if ( ! self::is_scan() || empty( $_GET['mlountr_scan_lang'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- validated against the target list right after.
		$code = sanitize_key( wp_unslash( $_GET['mlountr_scan_lang'] ) );
		if ( '' !== $code && in_array( $code, MLOUNTR_Languages::targets(), true ) ) {
			self::$scan_lang = $code;
		}
		return self::$scan_lang;
	}

	/**
	 * Flag the editor for this request (called from MLOUNTR_Editor).
	 *
	 * @param bool $state State.
	 */
	public static function set_editor( $state ) {
		self::$editor = (bool) $state;
	}

	/**
	 * Whether the default language is being requested without a prefix.
	 *
	 * @return bool
	 */
	public static function is_default_lang() {
		return MLOUNTR_Languages::is_default( self::current() );
	}

	/**
	 * Prefix a URL with the current language.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function add_prefix( $url ) {
		$lang = self::current();

		// PRO: a language bound to its own domain gets that host, no prefix.
		$bound = (string) apply_filters( 'mlountr_lang_host', '', $lang );
		if ( '' !== $bound ) {
			$parts = wp_parse_url( $url );
			if ( empty( $parts['host'] ) ) {
				return $url;
			}
			$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
			$path = preg_replace( '#/+#', '/', $path );
			$out  = ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//' ) . $bound;
			$out .= ( isset( $parts['port'] ) && false === strpos( $bound, ':' ) ) ? ':' . $parts['port'] : '';
			$out .= $path;
			$out .= isset( $parts['query'] ) ? '?' . $parts['query'] : '';
			$out .= isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
			return $out;
		}

		if ( MLOUNTR_Languages::is_default( $lang ) ) {
			return $url;
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return $url;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		if ( preg_match( '#^/' . preg_quote( $lang, '#' ) . '(/|$)#', $path ) ) {
			return $url;
		}
		$new  = '/' . $lang . ( '/' === $path ? '/' : $path );
		$new  = preg_replace( '#/+#', '/', $new );
		$out  = ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//' ) . $parts['host'];
		$out .= isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$out .= $new;
		$out .= isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$out .= isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		return $out;
	}

	/**
	 * Path and query of the request as it arrived, before the router rewrote it.
	 *
	 * Switcher and hreflang URLs must be derived from the original URI, because
	 * the rewritten one has already lost the language prefix.
	 *
	 * @return array{0:string,1:string} Path, query string.
	 */
	public static function original_path() {
		$parts = wp_parse_url( self::raw_uri() );
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';

		$home = wp_parse_url( (string) get_option( 'home' ) );
		$hp   = isset( $home['path'] ) ? rtrim( (string) $home['path'], '/' ) : '';
		if ( '' !== $hp && '/' !== $hp && 0 === strpos( $path, $hp ) ) {
			$path = substr( $path, strlen( $hp ) );
		}

		return array( '/' . ltrim( $path, '/' ), $query );
	}

	/**
	 * Build a URL for an arbitrary language from the current request.
	 *
	 * @param string $lang Target language.
	 * @return string
	 */
	public static function url_for( $lang ) {
		$home_base = rtrim( (string) get_option( 'home' ), '/' );

		list( $rel, $query ) = self::original_path();

		$current = self::current();
		if ( ! MLOUNTR_Languages::is_default( $current ) ) {
			$rel = preg_replace( '#^/' . preg_quote( $current, '#' ) . '/?#', '/', $rel );
		}
		if ( '' === $rel ) {
			$rel = '/';
		}

		/**
		 * Filters the path used for a language URL.
		 *
		 * PRO uses it to serve translated slugs (/zh/product/大西洋鲑鱼/).
		 *
		 * @param string $rel     Relative path, leading slash.
		 * @param string $lang    Target language code.
		 * @param string $current Language of the current request.
		 */
		$rel = (string) apply_filters( 'mlountr_slug_map', $rel, $lang, $current );

		if ( MLOUNTR_Languages::is_default( $lang ) ) {
			$url = $home_base . $rel . $query;
		} else {
			$url = $home_base . '/' . $lang . ( '/' === $rel ? '/' : $rel ) . $query;
		}

		// PRO: a language bound to its own domain serves from that host
		// without the path prefix.
		$bound = (string) apply_filters( 'mlountr_lang_host', '', $lang );
		if ( '' !== $bound ) {
			$scheme = is_ssl() ? 'https' : 'http';
			$url    = $scheme . '://' . $bound . ( '/' === $rel ? '/' : $rel ) . $query;
		}
		return $url;
	}

	/**
	 * Canonical URL for the current language.
	 *
	 * @return string
	 */
	public static function canonical() {
		return self::url_for( self::current() );
	}
}
