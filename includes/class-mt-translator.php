<?php
/**
 * Translation filter layer.
 *
 * Every translatable value is resolved here. No HTML parsing of the whole
 * document: we translate structured fields (post fields, Elementor settings,
 * terms, menus, gettext) as they are produced.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Translator
 */
class MLOUNTR_Translator {

	/**
	 * hash => translation (may be '' for known-but-untranslated).
	 *
	 * @var array|null
	 */
	private static $dict = null;

	/**
	 * translation => hash, used to avoid re-translating output.
	 *
	 * @var array|null
	 */
	private static $reverse = null;

	/**
	 * Strings touched during this request: source => array( t, c ).
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Misses queued for insertion.
	 *
	 * @var array
	 */
	private static $misses = array();

	/**
	 * Loaded compiled groups (text domains).
	 *
	 * @var array
	 */
	private static $groups = array();

	/**
	 * True once the whole dictionary is in memory.
	 *
	 * @var bool
	 */
	private static $all_loaded = false;

	/**
	 * Fast flag.
	 *
	 * @var bool|null
	 */
	private static $active = null;

	/**
	 * False until template_redirect fired.
	 *
	 * Strings translated during init (block registration, plugin bootstrap) are
	 * never rendered, so they must not pollute the dictionary.
	 *
	 * @var bool
	 */
	private static $rendering = false;

	/**
	 * Suppress translation while the admin bar is being rendered.
	 *
	 * @var bool
	 */
	public static $suppress = false;

	/**
	 * Return the source string while the admin bar renders.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Source text.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function adminbar_source( $translation, $text, $domain ) {
		return 'mloun-translate' === $domain ? $translation : $text;
	}

	/**
	 * Attach or detach the “return source strings” filters.
	 *
	 * @param bool $add Whether to add or remove them.
	 * @return void
	 */
	private static function adminbar_source_filters( $add ) {
		$fn = $add ? 'add_filter' : 'remove_filter';
		$fn( 'gettext', array( __CLASS__, 'adminbar_source' ), PHP_INT_MAX, 3 );
		$fn( 'gettext_with_context', array( __CLASS__, 'adminbar_source_context' ), PHP_INT_MAX, 4 );
		$fn( 'ngettext', array( __CLASS__, 'adminbar_source_plural' ), PHP_INT_MAX, 5 );
		$fn( 'ngettext_with_context', array( __CLASS__, 'adminbar_source_plural_context' ), PHP_INT_MAX, 6 );
	}

	/**
	 * Same, for contextual strings.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Source text.
	 * @param string $context     Context.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function adminbar_source_context( $translation, $text, $context, $domain ) {
		return 'mloun-translate' === $domain ? $translation : $text;
	}

	/**
	 * Same, for plural strings.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      Singular source.
	 * @param string $plural      Plural source.
	 * @param int    $number      Number.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function adminbar_source_plural( $translation, $single, $plural, $number, $domain ) {
		if ( 'mloun-translate' === $domain ) {
			return $translation;
		}
		return 1 === (int) $number ? $single : $plural;
	}

	/**
	 * Same, for contextual plural strings.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      Singular source.
	 * @param string $plural      Plural source.
	 * @param int    $number      Number.
	 * @param string $context     Context.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function adminbar_source_plural_context( $translation, $single, $plural, $number, $context, $domain ) {
		if ( 'mloun-translate' === $domain ) {
			return $translation;
		}
		return 1 === (int) $number ? $single : $plural;
	}

	/**
	 * Woodmart theme options cache.
	 *
	 * @var array|null
	 */
	private static $options_cache = null;

	/**
	 * Per-request translation memo.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Direct database lookups used as a fallback when a compiled
	 * dictionary is stale (bounded per request).
	 *
	 * @var int
	 */
	private static $db_lookups = 0;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'the_title', array( __CLASS__, 'filter_title' ), 99, 2 );
		add_filter( 'single_post_title', array( __CLASS__, 'filter_string_title' ), 99, 1 );
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 99 );
		add_filter( 'the_excerpt', array( __CLASS__, 'filter_content' ), 99 );
		add_filter( 'get_the_excerpt', array( __CLASS__, 'filter_excerpt' ), 99, 2 );
		add_filter( 'widget_text_content', array( __CLASS__, 'filter_content' ), 99 );
		add_filter( 'render_block', array( __CLASS__, 'filter_block' ), 10, 2 );
		add_filter( 'the_posts', array( __CLASS__, 'prime_excerpts' ), 99, 2 );
		add_filter( 'get_term', array( __CLASS__, 'filter_term' ), 99, 3 );
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'filter_menu' ), 99, 2 );
		add_filter( 'document_title_parts', array( __CLASS__, 'filter_document_title' ), 99 );
		add_filter( 'option_blogname', array( __CLASS__, 'filter_option' ) );
		add_filter( 'option_blogdescription', array( __CLASS__, 'filter_option' ) );

		add_filter( 'gettext', array( __CLASS__, 'filter_gettext' ), 99, 3 );
		add_filter( 'gettext_with_context', array( __CLASS__, 'filter_gettext_context' ), 99, 4 );
		add_filter( 'ngettext', array( __CLASS__, 'filter_ngettext' ), 99, 5 );

		if ( class_exists( 'WooCommerce' ) ) {
			add_filter( 'woocommerce_product_get_name', array( __CLASS__, 'filter_plain' ), 99 );
			add_filter( 'woocommerce_product_get_title', array( __CLASS__, 'filter_plain' ), 99 );
			add_filter( 'woocommerce_product_get_description', array( __CLASS__, 'filter_content' ), 99 );
			add_filter( 'woocommerce_product_get_short_description', array( __CLASS__, 'filter_content' ), 99 );
			add_filter( 'woocommerce_product_variation_get_name', array( __CLASS__, 'filter_plain' ), 99 );
		}

		add_action( 'shutdown', array( __CLASS__, 'flush_misses' ), 99 );
		add_action(
			'template_redirect',
			function () {
				self::$rendering = true;
				/**
				 * Fires once a translated page starts rendering.
				 *
				 * PRO uses this to inject per-language OG/schema tags.
				 *
				 * @param string $lang Current language code.
				 */
				do_action( 'mlountr_before_render', MLOUNTR_Router::current() );
			},
			1
		);

		// The admin toolbar is WordPress chrome, never site copy. Node titles are
		// translated when the menu is built (init), labels when it renders.
		add_action(
			'admin_bar_menu',
			function () {
				self::$suppress = true;
				// Node titles are translated while the menu is built, not when
				// it renders: neutralise translations for the whole window.
				self::adminbar_source_filters( true );
			},
			0
		);
		add_action(
			'admin_bar_menu',
			function () {
				self::adminbar_source_filters( false );
				self::$suppress = false;
			},
			9999
		);
		add_action(
			'wp_before_admin_bar_render',
			function () {
				self::$suppress = true;
				// The toolbar is WordPress chrome, never site copy: strings
				// rendered late must come from the source as well.
				self::adminbar_source_filters( true );
				echo '<!--MTADS-->';
			},
			0
		);
		add_action(
			'wp_after_admin_bar_render',
			function () {
				self::adminbar_source_filters( false );
				self::$suppress = false;
				echo '<!--MTADE-->';
			},
			999
		);

		// Last-mile safety net: theme settings, custom fields and plugin output
		// that no filter reaches still get translated at the buffer level.
		
		// Warm up the groups this page type needs (skips admin-only domains).
		add_action(
			'template_redirect',
			function () {
				if ( ! class_exists( 'MLOUNTR_Cache' ) ) {
					return;
				}
				foreach ( (array) MLOUNTR_Cache::preload_for_request() as $group ) {
					self::load_group( $group );
				}
			},
			5
		);

		add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), 2 );

		add_action(
			'wp_footer',
			function () {
				if ( ! isset( $_GET['mlountr_debug'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					return;
				}
				printf(
					"\n<!--MTDEBUG lang=%s translating=%d seen=%d version=%s-->\n",
					esc_attr( MLOUNTR_Router::current() ),
					mlountr_is_translating() ? 1 : 0,
					count( self::$seen ),
					esc_attr( MLOUNTR_VERSION )
				);
			},
			999
		);

		// Woodmart (and any theme using a single settings array) keeps header,
		// footer and button copy in wp_options. The output-level pass below
		// already covers those strings, so the option array is left untouched.
		// add_filter( 'option_xts-woodmart-options', array( __CLASS__, 'filter_options_array' ), 99 );
	}

	/**
	 * Is translation active for this request?
	 *
	 * @return bool
	 */
	public static function reset_active() {
		self::$active = null;
		self::$memo   = array();
		self::$suppress = false;
	}

	/**
	 * Whether a string is worth collecting for the current language.
	 *
	 * When the target is Chinese and the source already contains Chinese,
	 * it comes from a theme/plugin translation pack - not from site copy.
	 *
	 * @param string $text Normalized source.
	 * @return bool
	 */
	private static function collectable( $text ) {
		if ( MLOUNTR_Store::looks_like_markup( (string) $text ) || MLOUNTR_Store::looks_like_code( (string) $text ) || MLOUNTR_Store::looks_like_code_blob( (string) $text ) ) {
			return false;
		}
		if ( self::looks_target_script( (string) $text ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Is this text already written in the current target language's script?
	 *
	 * @param string      $text Text.
	 * @param string|null $lang Language (defaults to the current one).
	 * @return bool
	 */
	private static function looks_target_script( $text, $lang = null ) {
		$lang = null === $lang ? (string) MLOUNTR_Router::current() : (string) $lang;
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return false;
		}
		return MLOUNTR_Store::looks_target_script( (string) $text, $lang );
	}

	/**
	 * Replace already-translated text nodes with their stored source strings.
	 *
	 * @param string $html Fragment.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function restore_source_html( $html, $lang ) {
		if ( ! is_string( $html ) || '' === $html || false === strpos( $html, '<' ) ) {
			return $html;
		}
		$lang = (string) $lang;
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return $html;
		}
		$re = MLOUNTR_Store::target_script_regex( $lang );
		if ( '' === $re || ! preg_match( '/' . $re . '/u', $html ) ) {
			return $html;
		}
		static $maps = array();
		if ( ! isset( $maps[ $lang ] ) ) {
			$maps[ $lang ] = MLOUNTR_Store::reverse_map( $lang );
		}
		$map = $maps[ $lang ];
		if ( ! is_array( $map ) || ! $map ) {
			return $html;
		}
		$saved = array();
		$html  = preg_replace_callback(
			'#<(script|style|pre|code|textarea)\b[^>]*>.*?</\1>#is',
			function ( $m ) use ( &$saved ) {
				$key           = '<!--mtrs' . count( $saved ) . '-->';
				$saved[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		$html = preg_replace_callback(
			'#>([^<>]+)<#u',
			function ( $m ) use ( $map ) {
				$raw  = $m[1];
				$norm = MLOUNTR_Store::normalize( $raw );
				if ( '' === $norm || ! isset( $map[ $norm ] ) ) {
					return $m[0];
				}
				$lead = preg_match( '/^(\s*)/u', $raw, $a ) ? $a[1] : '';
				$tail = preg_match( '/(\s*)$/u', $raw, $b ) ? $b[1] : '';
				return '>' . $lead . esc_html( (string) $map[ $norm ] ) . $tail . '<';
			},
			$html
		);
		if ( $saved ) {
			$html = strtr( (string) $html, $saved );
		}
		return (string) $html;
	}

	private static function active() {
		if ( null === self::$active ) {
			/** This filter is documented in includes/class-mt-translator.php */
			self::$active = (bool) apply_filters( 'mlountr_should_translate', mlountr_is_translating(), 'render' );
		}
		return self::$active;
	}

	/**
	 * Dictionary for the current language.
	 *
	 * @return array
	 */
	private static function dict() {
		if ( null !== self::$dict ) {
			return self::$dict;
		}

		self::$dict    = array();
		self::$reverse = array();
		self::$groups  = array();

		// Page content + terms + attributes + SEO rows.
		self::load_group( 'content' );

		if ( ! self::$groups ) {
			// No compiled files yet — fall back to the legacy single file or the DB.
			self::$dict = self::filter_dictionary( MLOUNTR_Store::map( MLOUNTR_Router::current() ) );
			self::rebuild_reverse();
			self::$all_loaded = true;
			return self::$dict;
		}

		// The admin needs every string, front-end pages load domains on demand.
		if ( is_admin() ) {
			self::load_all_groups();
		}

		return self::$dict;
	}

	/**
	 * Lazily merge one compiled group (a text domain) into the dictionary.
	 *
	 * @param string $group Domain / slug / 'content'.
	 */
	private static function load_group( $group ) {
		$group = (string) $group;
		if ( '' === $group || isset( self::$groups[ $group ] ) || self::$all_loaded ) {
			return;
		}
		// Domains marked "admin only" never load on the front end.
		if ( ! is_admin() && class_exists( 'MLOUNTR_Cache' ) ) {
			$skip = array_map( 'strtolower', (array) MLOUNTR_Cache::admin_only() );
			if ( in_array( strtolower( $group ), $skip, true ) ) {
				self::$groups[ $group ] = true;
				return;
			}
		}
		self::$groups[ $group ] = true;

		if ( ! class_exists( 'MLOUNTR_Cache' ) ) {
			return;
		}
		$rows = MLOUNTR_Cache::load_group( MLOUNTR_Router::current(), $group );
		if ( ! is_array( $rows ) || ! $rows ) {
			// The compiled file is missing (uploads cleaned, directory not
			// writable …). Forget the group so dict() falls back to the DB
			// instead of serving an empty dictionary.
			unset( self::$groups[ $group ] );
			return;
		}
		// PRO may drop entries (e.g. translations awaiting review) per batch.
		if ( has_filter( 'mlountr_dictionary' ) ) {
			/** This filter is documented in includes/class-mt-translator.php */
			$rows = (array) apply_filters( 'mlountr_dictionary', $rows, MLOUNTR_Router::current() );
		}
		foreach ( $rows as $hash => $value ) {
			self::$dict[ $hash ] = $value;
			if ( '' !== (string) $value ) {
				$norm = MLOUNTR_Store::normalize( (string) $value );
				if ( '' !== $norm ) {
					self::$reverse[ $norm ] = $hash;
				}
			}
		}
	}

	/**
	 * Load every compiled group (admin screens).
	 */
	private static function load_all_groups() {
		if ( self::$all_loaded || ! class_exists( 'MLOUNTR_Cache' ) ) {
			return;
		}
		foreach ( array_keys( (array) MLOUNTR_Cache::manifest( MLOUNTR_Router::current() )['groups'] ?? array() ) as $g ) {
			self::load_group( $g );
		}
	}

	/**
	 * Run one dictionary batch through the PRO filter.
	 *
	 * @param array $dict Hash → translated (one group, or the full map).
	 * @return array
	 */
	private static function filter_dictionary( $dict ) {
		if ( ! is_array( $dict ) || ! has_filter( 'mlountr_dictionary' ) ) {
			return $dict;
		}
		/**
		 * Filters the whole dictionary before rendering.
		 *
		 * @param array  $dict hash → translated.
		 * @param string $lang Current language code.
		 */
		$filtered = apply_filters( 'mlountr_dictionary', $dict, MLOUNTR_Router::current() );
		return is_array( $filtered ) ? $filtered : $dict;
	}

	/**
	 * Rebuild the reverse map from the current dictionary.
	 */
	private static function rebuild_reverse() {
		self::$reverse = array();
		foreach ( (array) self::$dict as $hash => $value ) {
			if ( '' !== $value && null !== $value ) {
				$norm = MLOUNTR_Store::normalize( $value );
				if ( '' !== $norm ) {
					self::$reverse[ $norm ] = $hash;
				}
			}
		}
	}

	/**
	 * Collect strings that were produced on this page.
	 *
	 * @return array<string,array{t:string,c:string}>
	 */
	public static function seen() {
		return self::$seen;
	}

	/**
	 * Translate one plain string.
	 *
	 * @param string $text    Source.
	 * @param string $context Bucket.
	 * @return string
	 */
	/**
	 * Language names must never be translated (switchers, menus, language lists).
	 *
	 * @param string $text Raw text.
	 * @return bool
	 */
	public static function is_language_label( $text ) {
		static $labels = null;
		if ( null === $labels ) {
			$labels = array();
			if ( class_exists( 'MLOUNTR_Languages' ) ) {
				foreach ( MLOUNTR_Languages::labels() as $l ) {
					$l = strtolower( trim( wp_strip_all_tags( (string) $l ) ) );
					if ( '' !== $l ) {
						$labels[ $l ] = 1;
					}
				}
			}
		}
		$t = strtolower( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) ) );
		if ( '' === $t || mb_strlen( $t ) > 40 ) {
			return false;
		}
		return isset( $labels[ $t ] );
	}

	/**
	 * Translate alt/title on WordPress-generated <img> tags.
	 *
	 * @param array  $attr       Attributes.
	 * @param mixed  $attachment Attachment.
	 * @param string $size       Size.
	 * @return array
	 */
	public static function image_attributes( $attr, $attachment = null, $size = null ) {
		// translate() is a no-op on the default language (nothing is stored for it).
		foreach ( array( 'alt', 'title' ) as $key ) {
			if ( empty( $attr[ $key ] ) ) {
				continue;
			}
			$src = (string) $attr[ $key ];
			$tr  = self::translate( $src );
			if ( $tr !== $src && '' !== $tr ) {
				$attr[ $key ]       = $tr;
				$attr['data-mt-alt-src'] = $src; // original wording for the editor
			}
		}

		// Image replacement by attachment ID (no URL string matching involved).
		if ( $attachment instanceof WP_Post || ( is_object( $attachment ) && isset( $attachment->ID ) ) ) {
			$swap = self::image_by_attachment( (int) $attachment->ID );
			if ( '' !== $swap ) {
				$attr['src']    = $swap;
				$attr['srcset'] = '';
				$attr['sizes']  = '';
				$attr['data-mt-img-orig'] = (string) wp_get_attachment_url( (int) $attachment->ID );
			}
		}

		return $attr;
	}

	/**
	 * Localised replacement image for an attachment, resolved by ID.
	 *
	 * The stored source is a full-size URL, so we compare the file name of the
	 * attachment against the file name of every stored source. This keeps the
	 * lookup independent of domain, protocol and size suffix.
	 */
	public static function image_by_attachment( $id ) {
		static $norm = array();

		$lang = (string) MLOUNTR_Router::current();
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$segs = array_values( array_filter( explode( '/', (string) $uri ), 'strlen' ) );
			$all  = array_map( 'strtolower', (array) MLOUNTR_Languages::codes() );
			if ( $segs && in_array( strtolower( $segs[0] ), $all, true ) ) {
				$lang = strtolower( $segs[0] );
			}
		}

		if ( '' === $lang || ! isset( $norm[ $lang ] ) ) {
			$map  = MLOUNTR_Store::image_map( $lang );
			$flat = array();
			foreach ( (array) $map as $from => $to ) {
				if ( '' === $from || '' === $to ) {
					continue;
				}
				$name = strtolower( (string) basename( (string) wp_parse_url( (string) $from, PHP_URL_PATH ) ) );
				$name = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $name );
				$flat[ $name ] = $to;
			}
			$norm[ $lang ] = $flat;
		}

		$url = (string) wp_get_attachment_url( (int) $id );
		if ( '' === $url ) {
			return '';
		}
		$key = strtolower( (string) basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$key = (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $key );

		return isset( $norm[ $lang ][ $key ] ) ? (string) $norm[ $lang ][ $key ] : '';
	}


	/**
	 * True when the text is nothing but shortcodes, e.g. [gallery ids="1,2"].
	 *
	 * Translating those breaks the shortcode, so they are passed through.
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function is_shortcode_only( $text ) {
		$text = trim( (string) $text );
		if ( '' === $text || '[' !== $text[0] ) {
			return false;
		}
		$stripped = preg_replace( '/\[[a-z0-9_-]+[^\]]*\]/i', '', $text );
		return '' === trim( (string) $stripped );
	}

	/**
	 * True when the text contains a shortcode anywhere.
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function has_shortcode( $text ) {
		return (bool) preg_match( '/\[[a-z0-9_-]+[^\]\[]{0,200}\]/i', (string) $text );
	}

	public static function translate( $text, $context = 'content' ) {
		// A shortcode must reach the page verbatim, otherwise it stops working.
		if ( self::is_shortcode_only( $text ) ) {
			return $text;
		}
		// Never translate language names - the switcher must stay native.
		if ( self::is_language_label( $text ) ) {
			return $text;
		}
		if ( ! self::active() || self::$suppress ) {
			return $text;
		}
		if ( ! is_string( $text ) || '' === $text ) {
			return $text;
		}
		if ( isset( self::$memo[ $text ] ) ) {
			return self::$memo[ $text ];
		}
		$result = self::translate_raw( $text, $context );
		if ( count( self::$memo ) < 20000 ) {
			self::$memo[ $text ] = $result;
		}
		// PRO listens here to patch translated nodes in place (no reload).
		if ( $result !== $text && has_action( 'mlountr_text_rendered' ) ) {
			/**
			 * Fires when a translated string is rendered.
			 *
			 * @param string $source     Source text.
			 * @param string $translated Translated text.
			 * @param string $lang       Current language code.
			 */
			do_action( 'mlountr_text_rendered', $text, $result, MLOUNTR_Router::current() );
		}
		return $result;
	}

	/**
	 * Uncached translation path.
	 *
	 * @param string $text    Source.
	 * @param string $context Bucket.
	 * @return string
	 */
	private static function translate_raw( $text, $context = 'content' ) {

		$lead = '';
		$tail = '';
		if ( preg_match( '/^(\s*)/u', $text, $m ) ) {
			$lead = $m[1];
		}
		if ( preg_match( '/(\s*)$/u', $text, $m ) ) {
			$tail = $m[1];
		}

		$norm = MLOUNTR_Store::normalize( $text );
		if ( '' === $norm || self::skip( $norm ) ) {
			return $text;
		}

		$dict = self::dict();

		// Already translated output (e.g. a block rendered before the_content).
		if ( null !== self::$reverse && isset( self::$reverse[ $norm ] ) ) {
			return $text;
		}
		// Text already written in the target language can never be a source.
		if ( self::looks_target_script( $norm ) ) {
			return $text;
		}

		$hash = MLOUNTR_Store::hash( $norm );
		if ( isset( $dict[ $hash ] ) && '' !== (string) $dict[ $hash ] ) {
			$out = $dict[ $hash ];
			if ( ! isset( self::$seen[ $norm ] ) ) {
				self::$seen[ $norm ] = array(
					't' => $out,
					'c' => $context,
				);
			}
			return $lead . $out . $tail;
		}

		// The compiled dictionary can lag behind an admin edit. Fall back to the
		// database so a saved translation is shown immediately.
		if ( self::$db_lookups < 500 ) {
			self::$db_lookups++;
			$row = MLOUNTR_Store::get( MLOUNTR_Router::current(), $norm );
			if ( null !== $row && '' !== trim( (string) $row ) ) {
				self::$dict[ $hash ] = (string) $row;
				$rev_norm = MLOUNTR_Store::normalize( (string) $row );
				if ( '' !== $rev_norm ) {
					self::$reverse[ $rev_norm ] = $hash;
				}
				self::$seen[ $norm ] = array(
					't' => (string) $row,
					'c' => $context,
				);
				return $lead . $row . $tail;
			}
		}

		// Known but untranslated, or brand new.
		if ( ! isset( self::$seen[ $norm ] ) ) {
			self::$seen[ $norm ] = array(
				't' => '',
				'c' => $context,
			);
		}
		if ( ! isset( $dict[ $hash ] ) && MLOUNTR_Languages::get( 'collect_miss' ) && self::collectable( $norm ) ) {
			self::$misses[ $hash ] = array(
				's' => $norm,
				'c' => $context,
			);
		}
		return $text;
	}



	/**
	 * Translate every text node in an HTML fragment.
	 *
	 * Attributes are left untouched on purpose: rewriting them safely requires
	 * a real HTML5 parser, and the fields we feed in are content fragments.
	 *
	 * @param string $html    Fragment.
	 * @param string $context Bucket.
	 * @return string
	 */
	public static function translate_html( $html, $context = 'content' ) {
		if ( ! self::active() || ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		if ( false === strpos( $html, '<' ) ) {
			// Plain text in, plain text out: a stored translation must never
			// inject markup into a text-only fragment.
			return esc_html( self::translate( $html, $context ) );
		}

		$lang = MLOUNTR_Router::current();

		// Elementor (and some content filters) translate their data before the
		// buffer pass, so this HTML can arrive already translated. Put it back
		// into the source language first: otherwise the editor records Arabic
		// paragraphs as "source" and the block dictionary keys are wrong.
		$restored = self::restore_source_html( $html, $lang );
		if ( $restored !== $html ) {
			$html = $restored;
		}

		// Paragraph translation wins: it keeps the source word order and tags.
		$whole_text = self::plain_text( $html );
		if ( '' !== $whole_text ) {
			$row = MLOUNTR_Store::block_get( $lang, $whole_text );
			if ( $row ) {
				if ( '' === trim( (string) $row['translated'] ) ) {
					return '<!--mtkeep-->' . $html . '<!--/mtkeep-->';
				}
				if ( MLOUNTR_Router::is_editor() || ( class_exists( 'MLOUNTR_Scan' ) && MLOUNTR_Scan::active() ) ) {
					self::remember_block( $html, $row['translated'], $row['translated'], self::true_source( $row['source'], $html ) );
				}
				list( $pre, $core ) = self::split_prefix( $html );
				$merged = self::merge_block( $core, $row['translated'] );
				return self::stamp_source( $pre . $merged, $row['source'] );
			}
		}

		$source_html = $html;

		// Paragraph-level blocks first: whole <p> translations keep word order.
		if ( (bool) apply_filters( 'mlountr_block_first', true ) ) {
			$html = self::translate_paragraphs( $html, $context, $lang );
		}
		$html = self::translate_nodes( $html, $context );

		// Image ALT, aria-label, placeholder and title live in attributes, so the
		// node pass never sees them. Form fields (Fluent Forms, CF7, Elementor
		// forms...) keep their visible label in placeholder=, so this pass is what
		// makes a form translatable at all.
		$html = preg_replace_callback(
			'/\s(alt|aria-label|placeholder|title)=(["\'])(.*?)\2/is',
			function ( $m ) {
				$raw = trim( html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $raw ) {
					return $m[0];
				}
				// A stored translation always wins, even for slug-style alts.
				$tr = self::translate( $raw );
				if ( $tr !== $raw && '' !== $tr ) {
					return ' ' . $m[1] . '=' . $m[2] . esc_attr( $tr ) . $m[2];
				}
				// Nothing stored: never spend quota on filenames / single tokens.
				if ( ! preg_match( '/\s/', $raw ) || preg_match( '/^[\w.\-]+$/', $raw ) ) {
					return $m[0];
				}
				return $m[0];
			},
			$html
		);

		// <input type="submit" value="Send"> keeps its label in value=.
		$html = preg_replace_callback(
			'/<input\b[^>]*\btype=(["\'])(?:submit|button|reset)\1[^>]*>/i',
			function ( $m ) {
				return preg_replace_callback(
					'/\svalue=(["\'])(.*?)\1/i',
					function ( $v ) {
						$raw = trim( html_entity_decode( $v[2], ENT_QUOTES, 'UTF-8' ) );
						if ( '' === $raw ) {
							return $v[0];
						}
						$tr = self::translate( $raw );
						if ( $tr !== $raw && '' !== $tr ) {
							return ' value=' . $v[1] . esc_attr( $tr ) . $v[1];
						}
						return $v[0];
					},
					$m[0]
				);
			},
			$html
		);

		if ( MLOUNTR_Router::is_editor() || ( class_exists( 'MLOUNTR_Scan' ) && MLOUNTR_Scan::active() ) ) {
			self::remember_block( $source_html, $html, '' );
		}

		return $html;
	}

	/**
	 * Whole-<p> translation: rows saved from the paragraph editor win here.
	 *
	 * @param string $html    HTML.
	 * @param string $context Context.
	 * @param string $lang    Language.
	 * @return string
	 */
	private static function translate_paragraphs( $html, $context, $lang ) {
		if ( ! preg_match( '#<(p|h[1-6]|li)\b#i', $html ) ) {
			return $html;
		}

		return preg_replace_callback(
			'#<(p|h[1-6]|li)\b[^>]*>.*?</\1>#is',
			function ( $m ) use ( $context, $lang ) {
				$seg = $m[0];
				$txt = self::plain_text( $seg );
				$row = '' === $txt ? null : MLOUNTR_Store::block_get( $lang, $txt );

				if ( $row ) {
					if ( '' === trim( (string) $row['translated'] ) ) {
						// Explicitly cleared: show the source, skip fragments too.
						if ( MLOUNTR_Router::is_editor() || ( class_exists( 'MLOUNTR_Scan' ) && MLOUNTR_Scan::active() ) ) {
							self::remember_block( $seg, $seg, '', $row['source'] );
						}
						return '<!--mtkeep-->' . $seg . '<!--/mtkeep-->';
					}
					if ( MLOUNTR_Router::is_editor() || ( class_exists( 'MLOUNTR_Scan' ) && MLOUNTR_Scan::active() ) ) {
						self::remember_block( $seg, $row['translated'], $row['translated'], self::true_source( $row['source'], $seg ) );
					}
					// The block translation is authoritative for this segment: wrap it
					// so the node pass below cannot re-translate its own output
					// (that used to overwrite every hand edit with the old string row).
					return '<!--mtkeep-->' . self::stamp_source( self::merge_block( $seg, $row['translated'] ), $row['source'] ) . '<!--/mtkeep-->';
				}

				$out = self::translate_nodes( $seg, $context );

				if ( MLOUNTR_Router::is_editor() || ( class_exists( 'MLOUNTR_Scan' ) && MLOUNTR_Scan::active() ) ) {
					self::remember_block( $seg, $out, '', $txt );
				}

				return $out;
			},
			$html
		);
	}

	/**
	 * Node-by-node translation inside an HTML string.
	 *
	 * @param string $html    HTML.
	 * @param string $context Context.
	 * @return string
	 */
	private static function translate_nodes( $html, $context ) {
		// Paragraphs explicitly reset to "untranslated" must stay untouched.
		$keep = array();
		$html = preg_replace_callback(
			'#<!--mtkeep-->(.*?)<!--/mtkeep-->#s',
			function ( $m ) use ( &$keep ) {
				$key          = '<!--mtkp' . count( $keep ) . '-->';
				$keep[ $key ] = $m[1];
				return $key;
			},
			$html
		);

		$saved = array();
		$html  = preg_replace_callback(
			'#<(script|style|pre|code|textarea)\b[^>]*>.*?</\1>#is',
			function ( $m ) use ( &$saved ) {
				$key           = '<!--mtph' . count( $saved ) . '-->';
				$saved[ $key ] = $m[0];
				return $key;
			},
			$html
		);

		$html = preg_replace_callback(
			'#>([^<>]+)<#u',
			function ( $m ) use ( $context ) {
				$raw  = $m[1];
				$norm = MLOUNTR_Store::normalize( $raw );
				if ( '' === $norm || self::skip( $norm ) ) {
					return $m[0];
				}
				$out = self::translate( $norm, $context );
				if ( $out === $norm ) {
					return $m[0];
				}
				$lead = preg_match( '/^(\s*)/u', $raw, $a ) ? $a[1] : '';
				$tail = preg_match( '/(\s*)$/u', $raw, $b ) ? $b[1] : '';
				// A text node never carries markup: strip anything a translation
				// (machine output, CSV import) may have smuggled in, then keep it
				// as plain text so the DOM cannot be injected.
				$out = wp_kses( (string) $out, array() );
				return '>' . $lead . $out . $tail . '<';
			},
			$html
		);

		if ( $saved ) {
			$html = strtr( $html, $saved );
		}

		if ( $keep ) {
			$html = strtr( $html, $keep );
		}

		return $html;
	}

	/**
	 * Blocks rendered on this page, for the whole-paragraph editor.
	 *
	 * @var array<string,array>
	 */
	private static $blocks = array();

	/**
	 * Intermediate output-buffer chunks held until the final flush.
	 *
	 * @var string
	 */
	private static $buffer_hold = '';

	/**
	 * Remember a rendered block so the editor can offer paragraph-level editing.
	 *
	 * @param string $source      Source HTML.
	 * @param string $current     HTML currently output (node-level translation).
	 * @param string $translation Saved block translation, if any.
	 */
	private static function remember_block( $source, $current, $translation, $source_text = '' ) {
		$txt = '' !== (string) $source_text ? (string) $source_text : self::plain_text( $source );
		if ( '' === $txt || mb_strlen( $txt ) < 12 ) {
			return;
		}

		$key = md5( $txt );
		if ( isset( self::$blocks[ $key ] ) ) {
			return;
		}

		// Elementor renders some widgets twice; the second pass already carries
		// the translated text. Never show (or re-save) that as a source.
		if ( self::looks_translated( $txt ) || self::looks_target_script( $txt ) ) {
			return;
		}

		list( $pre, $core ) = self::split_prefix( $source );

		if ( strlen( $core ) < 20 ) {
			return;
		}

		// Only paragraphs carrying inline formatting need an HTML editor.
		$rich = (bool) preg_match( '#<(strong|b|em|i|u|mark|small|sup|sub|br|a|span)\b#i', $core );

		// Containers (sections, multi-paragraph blobs) are never one unit:
		// their children get their own rows. Without this the panel would show
		// a wall of markup for a single sentence.
		if ( preg_match_all( '#<(p|h[1-6]|div|section|ul|ol|li|table|tr|td)\b#i', $core ) > 2 ) {
			return;
		}

		self::$blocks[ $key ] = array(
			's'    => self::plain_text( $source ),
			'h'    => $rich ? $core : '',
			'rich' => $rich,
			't'    => $rich ? (string) $translation : self::plain_text( $translation ),
			'cur'  => $rich ? (string) $current : self::plain_text( $current ),
			'txt'  => $txt,
			'pre'  => $pre,
			'full' => $source,
		);
	}

	/**
	 * Keep the theme's wrapper tag (classes, ids, data attributes) and swap
	 * only the copy. Saved translations often carry a bare <h2> — without this
	 * the styled heading loses every class the theme added.
	 *
	 * @param string $source     Original rendered HTML.
	 * @param string $translated Saved translation.
	 * @return string
	 */
	private static function merge_block( $source, $translated ) {
		// Ignore leading <link>/<meta>/comments: the real wrapper is the tag after them.
		$source = preg_replace( '#^\s*(?:(?:<!--.*?-->|<link\b[^>]*>|<meta\b[^>]*>)\s*)*#is', '', (string) $source );

		if ( ! preg_match( '#^\s*<([a-z0-9]+)((?:\s[^>]*)?)>#i', $source, $s ) ) {
			return wp_kses_post( $translated );
		}
		if ( ! preg_match( '#^\s*<([a-z0-9]+)(?:\s[^>]*)?>(.*)</\1>\s*$#is', (string) $translated, $t ) ) {
			return wp_kses_post( $translated );
		}
		if ( strtolower( $t[1] ) !== strtolower( $s[1] ) ) {
			return wp_kses_post( $translated );
		}

		// Heading without attributes: the theme already wraps it in its own
		// <h2 class="…">. Returning the element again produces <h2><h2>…</h2></h2>.
		$attrs = trim( (string) $s[2] );
		if ( 'p' !== strtolower( $s[1] ) && '' === $attrs ) {
			return wp_kses_post( $t[2] );
		}

		return '<' . $s[1] . $s[2] . '>' . wp_kses_post( $t[2] ) . '</' . $s[1] . '>';
	}

	/**
	 * Stamp the untranslated source on the rendered element.
	 *
	 * Without it the editor only sees translated text and has to guess which
	 * paragraph it belongs to (double-rendered widgets made that guess wrong).
	 *
	 * @param string $html   Translated HTML.
	 * @param string $source Source text.
	 * @return string
	 */
	private static function stamp_source( $html, $source ) {
		if ( '' === (string) $source || false !== strpos( $html, 'data-mt-src' ) ) {
			return $html;
		}
		// Never advertise a half-translated string as the source.
		if ( self::looks_translated( $source ) ) {
			return $html;
		}
		if ( preg_match( '#^<([a-z0-9]+)([^>]*)>#i', (string) $html, $m ) ) {
			return '<' . $m[1] . $m[2] . ' data-mt-src="' . esc_attr( $source ) . '">' . substr( $html, strlen( $m[0] ) );
		}
		return $html;
	}

	/**
	 * A stored source that is already in the target language is bad data from
	 * an old double-rendered pass: fall back to the live markup's text.
	 *
	 * @param string $stored Stored source text.
	 * @param string $html   Live markup.
	 * @return string
	 */
	private static function true_source( $stored, $html ) {
		$stored = (string) $stored;
		if ( '' !== $stored && ! self::looks_translated( $stored ) ) {
			return $stored;
		}
		return self::plain_text( $html );
	}

	/**
	 * Whether a string is already written in the current target language.
	 *
	 * Guards against double-rendered widgets showing translated text as source.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function looks_translated( $text ) {
		$lang = substr( (string) MLOUNTR_Router::current(), 0, 2 );

		$len = mb_strlen( $text );
		if ( $len < 4 ) {
			return false;
		}

		if ( 'zh' === $lang ) {
			$cjk = (int) preg_match_all( '/[\x{4e00}-\x{9fff}]/u', $text );
			if ( $cjk < 1 ) {
				return false;
			}
			// Fully translated, or half-translated by an earlier render pass.
			return ( $cjk / $len ) > 0.3 || preg_match( '/[a-z]{3,}/i', $text );
		}

		return false;
	}

	/**
	 * Plain text of an HTML fragment, used as the paragraph dictionary key.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function plain_text( $html ) {
		$txt = preg_replace( '#<[^>]+>#', ' ', (string) $html );
		$txt = html_entity_decode( $txt, ENT_QUOTES, 'UTF-8' );
		$txt = preg_replace( '/\s+/u', ' ', $txt );
		return trim( (string) $txt );
	}

	/**
	 * Split leading non-content tags (<link>, <meta>, comments) from the copy.
	 *
	 * @param string $html HTML.
	 * @return array{0:string,1:string}
	 */
	private static function split_prefix( $html ) {
		if ( preg_match( '#^((?:\s|<!--.*?-->|<link\b[^>]*>|<meta\b[^>]*>)+)(.*)$#is', $html, $m ) ) {
			return array( $m[1], $m[2] );
		}
		return array( '', $html );
	}

	/**
	 * Blocks collected during this request.
	 *
	 * @return array
	 */
	public static function blocks() {
		return array_values( self::$blocks );
	}


	/**
	 * Make every internal link carry the current language prefix.
	 *
	 * Menu items, Elementor buttons, theme options and cached widgets store
	 * absolute URLs that never pass through home_url(), so they used to stay
	 * unprefixed while permalinks were prefixed. This pass fixes them at output.
	 *
	 * @param string $html Markup.
	 * @return string
	 */

	/**
	 * Rebuild language-switcher links from their own language code.
	 *
	 * Runs on the finished document so it also covers switchers printed by
	 * theme header builders, which are emitted outside the content pass.
	 *
	 * @param string $html Document HTML.
	 * @return string
	 */
	private static function fix_switcher_hrefs( $html ) {
		if ( false === strpos( $html, 'data-mt-lang' ) ) {
			return $html;
		}
		$codes = array_map( 'strtolower', (array) MLOUNTR_Languages::codes() );

		return preg_replace_callback(
			'#<a\b[^>]*>#i',
			function ( $m ) use ( $codes ) {
				$tag         = isset( $m[0] ) ? (string) $m[0] : '';
				$is_switcher = ( false !== strpos( $tag, 'data-mt-lang' ) )
					|| ( false !== strpos( $tag, 'hreflang=' ) && false !== strpos( $tag, 'lang=' ) );
				if ( ! $is_switcher ) {
					return $tag;
				}
				if ( ! preg_match( '#data-mt-lang="?([A-Za-z_-]+)#i', $tag, $c )
					&& ! preg_match( '#hreflang="([A-Za-z]{2})#i', $tag, $c ) ) {
					return $tag;
				}
				if ( ! preg_match( '#href="([^"]*)"#i', $tag, $h ) ) {
					return $tag;
				}
				$parts = wp_parse_url( $h[1] );
				$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
				$segs  = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
				if ( $segs && in_array( strtolower( $segs[0] ), $codes, true ) ) {
					array_shift( $segs );
				}
				$new = '/' . implode( '/', $segs );
				$new = ( '/' === $new ) ? '/' : rtrim( $new, '/' ) . '/';
				if ( strtolower( $c[1] ) !== strtolower( MLOUNTR_Languages::default_code() ) ) {
					$new = '/' . strtolower( $c[1] ) . $new;
				}
				if ( isset( $parts['query'] ) ) {
					$new .= '?' . $parts['query'];
				}
				return preg_replace( "#\shref=([\"'])[^\"']*\1#i", ' href="' . esc_url( $new ) . '"', $tag, 1 );
			},
			$html
		);
	}

	private static function prefix_links( $html ) {
		$lang = (string) MLOUNTR_Router::current();
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return $html;
		}
		if ( false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$home = untrailingslashit( (string) get_option( 'home' ) );
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$base = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );

		$langs = array_map( 'strtolower', (array) MLOUNTR_Languages::codes() );

		return preg_replace_callback(
			'#<a\b[^>]*>#i',
			function ( $m ) use ( $lang, $home, $host, $base, $langs ) {
				$tag = $m[0];

				// Language switcher links and hreflang alternates already point at
				// their own language: never rewrite them.
				if ( false !== stripos( $tag, 'hreflang' ) || false !== stripos( $tag, 'data-mt-lang' ) ) {
					return $tag;
				}

				if ( ! preg_match( '#(\shref\s*=\s*)(["\'])([^"\']*)\2#i', $tag, $h ) ) {
					return $tag;
				}

				$raw = $h[3];
				$url = trim( $raw );
				if ( '' === $url ) {
					return $tag;
				}

				$low = strtolower( $url );
				if ( '#' === $low[0] || 0 === strpos( $low, 'mailto:' ) || 0 === strpos( $low, 'tel:' )
					|| 0 === strpos( $low, 'javascript:' ) || 0 === strpos( $low, 'data:' ) ) {
					return $tag;
				}
				foreach ( array( '/wp-admin', '/wp-json', '/wp-login', '/wp-content', '/wp-includes', '/cdn-cgi', 'rest_route=' ) as $skip ) {
					if ( false !== strpos( $low, $skip ) ) {
						return $tag;
					}
				}

				$pre = '';
				if ( preg_match( '#^(https?:)?//#i', $url ) ) {
					$u_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
					if ( $u_host !== $host ) {
						return $tag;
					}
					$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
					$path  = '' === $path ? '/' : $path;
					$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
					$frag  = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
					$url   = $path . ( '' !== $query ? '?' . $query : '' ) . ( '' !== $frag ? '#' . $frag : '' );
					$pre   = $home;
				} elseif ( '/' !== substr( $url, 0, 1 ) ) {
					return $tag;
				}

				// The site root belongs to the default language.
				$probe = strtok( $url, '?#' );
				if ( '' === $probe || '/' === $probe ) {
					return $tag;
				}

				if ( '' !== $base && 0 === strpos( $url, $base . '/' ) ) {
					$url = substr( $url, strlen( $base ) );
				}

				// Already carries a language prefix?
				if ( preg_match( '#^/(' . implode( '|', array_map( 'preg_quote', $langs ) ) . ')(/|$|\?)#i', $url ) ) {
					return $tag;
				}

				$new = $pre . rtrim( $base, '/' ) . '/' . $lang . ( '/' === $url ? '/' : $url );

				return preg_replace( '#(\shref\s*=\s*)(["\'])[^"\']*\2#i', '$1"' . esc_url( $new ) . '"', $tag, 1 );
			},
			$html
		);
	}


	/**
	 * Links built by JavaScript (WooCommerce cart fragments, popups, sliders)
	 * never pass through the output buffer, so they get prefixed in the browser.
	 */
	public static function fix_links_script() {
		$lang = (string) MLOUNTR_Router::current();
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return;
		}
		$codes = array_map( 'strtolower', (array) MLOUNTR_Languages::codes() );
		?>
		<script id="mt-fix-links">
		(function () {
			var P = <?php echo wp_json_encode( '/' . $lang ); ?>;
			var OTHERS = <?php echo wp_json_encode( $codes ); ?>;
			var DEF = <?php echo wp_json_encode( MLOUNTR_Languages::default_code() ); ?>;
			var ALL = OTHERS.concat( [ DEF ] );
			// mlountrSwFix: recompute every hreflang link before the user clicks it.
			function mlountrSwFix() {
				var segs = location.pathname.split( '/' ).filter( Boolean );
				if ( segs.length && ALL.indexOf( segs[ 0 ] ) > -1 ) { segs.shift(); }
				var path = '/' + segs.join( '/' ) + ( segs.length ? '/' : '' );
				var links = document.querySelectorAll( 'a[hreflang]' );
				for ( var i = 0; i < links.length; i++ ) {
					var m = /^([a-zA-Z]{2})/.exec( links[ i ].getAttribute( 'hreflang' ) || '' );
					if ( ! m ) { continue; }
					var code = m[ 1 ].toLowerCase();
					links[ i ].setAttribute( 'href', code === DEF ? path : '/' + code + path );
				}
			}
			var busy = false;
			function fix() {
				busy = false;
				var links = document.querySelectorAll( 'a[href]' );
				for ( var i = 0; i < links.length; i++ ) {
					var a = links[ i ];
					if ( a.dataset.mtFixed || a.hasAttribute( 'data-mt-lang' ) || a.hasAttribute( 'hreflang' ) ) { continue; }
					var h = a.getAttribute( 'href' );
					if ( ! h || h.charAt( 0 ) === '#' ) { continue; }
					if ( /^(mailto:|tel:|javascript:|data:)/i.test( h ) ) { continue; }
					var u;
					try { u = new URL( h, location.origin ); } catch ( e ) { continue; }
					if ( u.host !== location.host ) { continue; }
					if ( /\/(wp-admin|wp-content|wp-json|wp-login|cdn-cgi|wp-includes)(\/|$)/.test( u.pathname ) ) { continue; }
					if ( '/' === u.pathname ) { continue; }
					var seg = u.pathname.split( '/' )[ 1 ] || '';
					if ( P === '/' + seg || OTHERS.indexOf( seg ) > -1 ) { continue; }
					a.setAttribute( 'href', P + u.pathname + u.search + u.hash );
					a.dataset.mtFixed = '1';
				}
			}
			function queue() {
				if ( busy ) { return; }
				busy = true;
				requestAnimationFrame( fix );
			}
			document.addEventListener( 'DOMContentLoaded', queue );
			window.addEventListener( 'load', queue );
			document.addEventListener( 'wc_fragments_refreshed', queue );
			document.addEventListener( 'wc_fragments_loaded', queue );
			try {
				new MutationObserver( queue ).observe( document.documentElement, { childList: true, subtree: true } );
			} catch ( e ) {}
		}() );
		</script>
		<?php
	}


	/**
	 * Close the page buffer we opened on template_redirect.
	 *
	 * @return void
	 */
	public static function mlountr_close_buffer() {
		$level = isset( $GLOBALS['mlountr_ob_level'] ) ? (int) $GLOBALS['mlountr_ob_level'] : -1;
		if ( $level < 0 || ob_get_level() !== $level + 1 ) {
			// Buffers opened on top of ours belong to other code; PHP unwinds
			// them (and ours) at the end of the request, so leave them alone.
			return;
		}
		$status = ob_get_status();
		$name   = isset( $status['name'] ) ? (string) $status['name'] : '';
		if ( false === strpos( $name, 'buffer_callback' ) ) {
			return;
		}
		ob_end_flush();
	}

	/**
	 * Currency symbols and amounts. Always excluded: the shop currency comes
	 * from WooCommerce settings and switching language must not rewrite it.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_currency_like( $text ) {
		$t = trim( (string) preg_replace( '#<[^>]+>#', '', (string) $text ) );
		if ( '' === $t ) {
			return false;
		}
		$symbols = '/[\x{20AC}\x{0024}\x{00A3}\x{00A5}\x{20BD}\x{20B9}\x{20A9}\x{20AA}\x{20AB}\x{0E3F}\x{20B4}\x{20A6}\x{20B1}]/u';
		if ( preg_match( $symbols, $t ) ) {
			return true;
		}
		if ( preg_match( '/\b(?:USD|EUR|GBP|CNY|RMB|JPY|AUD|CAD|CHF|HKD|SGD|INR|BRL|MXN|PLN|SEK|NOK|DKK|RUB|KRW)\b/i', $t ) && preg_match( '/\d/', $t ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a string carries no prose: prices, bare numbers, percentages,
	 * units, currency symbols and punctuation only.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_number_like( $text ) {
		$t = trim( (string) $text );
		if ( '' === $t ) {
			return true;
		}
		// Currency symbols and amounts follow WooCommerce settings; they must
		// never be editable, not even when the numbers option is on.
		if ( self::is_currency_like( $t ) ) {
			return true;
		}
		if ( ! empty( MLOUNTR_Languages::get( 'translate_numbers' ) ) ) {
			return false;
		}
		$plain = trim( (string) preg_replace( '#<[^>]+>#', '', $t ) );
		// No letters at all: 12, 3.5, -25%, /, +, #1 … (currency glyphs included)
		if ( ! preg_match( '/\p{L}/u', $plain ) ) {
			return true;
		}
		// Currency + number (+ up to five letters of unit): €2.13, 500g, 12 pcs
		if ( preg_match( '/^[^\p{L}\d]*[-+]?\d[\d\.,\s\x{00A0}]*\s*(?:%|‰|°[CF]?)?\s*\p{L}{0,5}\s*$/u', $plain ) ) {
			return true;
		}
		// Dash ranges: 10 - 20 kg, 3–5 days
		if ( preg_match( '/^[^\p{L}\d]*\d[\d\.,\s\x{00A0}]*\s*[-\x{2013}\x{2014}]\s*\d[\d\.,\s\x{00A0}]*\s*(?:%|\p{L}{0,5})\s*$/u', $plain ) ) {
			return true;
		}
		// Ranges and multiples: 10 - 20 kg, 3×500 g, 2 x 500ml
		if ( preg_match( '/^[^\p{L}\d]*\d[\d\.,\s\x{00A0}]*\s*[×xX*\/]\s*\d[\d\.,\s\x{00A0}]*\s*(?:%|\p{L}{0,5})\s*$/u', $plain ) ) {
			return true;
		}
		return false;
	}

	private static function skip( $text ) {
		if ( strlen( $text ) > 5000 ) {
			return true;
		}
		// Prices, units and grading marks stay untouched unless the site owner
		// explicitly asks for them to be translated.
		if ( self::is_number_like( $text ) ) {
			return true;
		}
		// Model numbers, SKUs and technical codes stay verbatim.
		if ( MLOUNTR_Store::looks_like_code( $text ) || MLOUNTR_Store::looks_like_code_blob( $text ) ) {
			return true;
		}
		// Asset handles, file names and slugs are not site copy.
		if ( preg_match( '/\.[a-z0-9]{2,4}$/i', $text ) || preg_match( '/^[a-z0-9]+(-[a-z0-9]+){3,}$/i', $text ) ) {
			return true;
		}
		if ( ! preg_match( '/[a-zA-Z\x{4e00}-\x{9fff}\x{0600}-\x{06ff}]/u', $text ) ) {
			return true;
		}
		if ( preg_match( '~^(https?:|//|mailto:|tel:|data:|#)~i', $text ) ) {
			return true;
		}
		if ( preg_match( '/^(rgba?|hsla?)\(/i', $text ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Public probe helper: would this source be skipped by the renderer?
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function is_skipped( $text ) {
		return self::skip( MLOUNTR_Store::normalize( (string) $text ) );
	}

	/**
	 * the_title.
	 *
	 * @param string $title   Title.
	 * @param int    $post_id Post id.
	 * @return string
	 */
	public static function filter_title( $title, $post_id = 0 ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return wp_kses_post( $title );
		}
		if ( ! self::active() ) {
			return $title;
		}
		return wp_kses_post( self::translate( $title, 'title' ) );
	}

	/**
	 * single_post_title.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function filter_string_title( $title ) {
		return self::translate( $title, 'title' );
	}

	/**
	 * the_content / excerpt.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( ! self::active() ) {
			return $content;
		}
		// Every stored fragment is escaped with wp_kses_post() by merge_block()
		// before it reaches the document, including the branch where the saved
		// wrapper does not match the source. Passing the whole document through
		// wp_kses_post() here would strip page-builder markup.
		return self::translate_html( $content, 'content' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}


	/**
	 * Give loop posts a translated excerpt so the editor can offer a pencil on
	 * theme-generated summaries (Woodmart builds them straight from post_content).
	 *
	 * @param array    $posts Posts.
	 * @param WP_Query $query Query.
	 * @return array
	 */
	public static function prime_excerpts( $posts, $query = null ) {
		if ( ! self::active() || ! is_array( $posts ) || ! MLOUNTR_Router::is_editor() ) {
			return $posts;
		}
		if ( ! function_exists( 'woodmart_excerpt_from_content' ) ) {
			return $posts;
		}
		$len = function_exists( 'woodmart_get_opt' ) ? (int) woodmart_get_opt( 'blog_excerpt_length' ) : 130;
		if ( $len <= 0 ) {
			$len = 130;
		}
		foreach ( (array) $posts as $mt_post ) {
			if ( ! $mt_post instanceof WP_Post || 'post' !== $mt_post->post_type ) {
				continue;
			}
			if ( '' !== trim( (string) $mt_post->post_excerpt ) ) {
				continue;
			}
			$src = woodmart_excerpt_from_content( (string) $mt_post->post_content, $len );
			if ( '' === $src ) {
				continue;
			}
			$tr = self::translate( $src, 'content' );
			// Always take over the excerpt: even an untranslated one then goes
			// through get_the_excerpt(), which registers it for the editor.
			$mt_post->post_excerpt = ( $tr !== $src && '' !== $tr ) ? $tr : $src;
		}
		return $posts;
	}

	/**
	 * get_the_excerpt() filter.
	 *
	 * A manual excerpt lives in post_excerpt and never passes through the
	 * content filters, so themes that call get_the_excerpt() (Woodmart's
	 * .wd-post-excerpt block, post grids …) printed it in the source language.
	 * Auto excerpts are trimmed by WordPress from the already translated
	 * content, so only manual excerpts are handled here.
	 *
	 * @param string  $excerpt Excerpt.
	 * @param WP_Post $post    Post.
	 * @return string
	 */
	public static function filter_excerpt( $excerpt, $post = null ) {
		if ( ! self::active() || ! is_string( $excerpt ) || '' === trim( $excerpt ) ) {
			return $excerpt;
		}
		$post = get_post( $post );
		if ( ! $post || '' === trim( (string) $post->post_excerpt ) ) {
			return $excerpt;
		}
		return self::translate_html( $excerpt, 'content' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Plain value filter (product names).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function filter_plain( $value ) {
		return self::translate( $value, 'title' );
	}

	/**
	 * Gutenberg block.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Block.
	 * @return string
	 */
	public static function filter_block( $content, $block ) {
		if ( ! self::active() ) {
			return $content;
		}
		return self::translate_html( $content, 'content' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Term name and description.
	 *
	 * @param mixed  $term     Term.
	 * @param string $taxonomy Taxonomy.
	 * @param string $context  Context.
	 * @return mixed
	 */
	public static function filter_term( $term, $taxonomy = '', $context = 'display' ) {
		if ( ! self::active() || ! is_object( $term ) || 'raw' === $context ) {
			return $term;
		}
		if ( isset( $term->name ) ) {
			$term->name = self::translate( $term->name, 'term' );
		}
		if ( isset( $term->description ) && '' !== $term->description ) {
			$term->description = self::translate_html( $term->description, 'term' );
		}
		return $term;
	}

	/**
	 * Nav menu items.
	 *
	 * @param array $items Items.
	 * @param mixed $args  Args.
	 * @return array
	 */
	public static function filter_menu( $items, $args = null ) {
		if ( ! self::active() || ! is_array( $items ) ) {
			return $items;
		}
		foreach ( $items as $item ) {
			if ( isset( $item->title ) ) {
				$item->title = self::translate( $item->title, 'menu' );
			}
			if ( isset( $item->attr_title ) && '' !== $item->attr_title ) {
				$item->attr_title = self::translate( $item->attr_title, 'menu' );
			}
		}
		return $items;
	}

	/**
	 * document_title_parts.
	 *
	 * @param array $parts Parts.
	 * @return array
	 */
	public static function filter_document_title( $parts ) {
		if ( ! self::active() || ! is_array( $parts ) ) {
			return $parts;
		}
		foreach ( $parts as $k => $v ) {
			if ( is_string( $v ) && '' !== $v ) {
				$parts[ $k ] = self::translate( $v, 'seo' );
			}
		}
		return $parts;
	}

	/**
	 * option_blogname / option_blogdescription.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function filter_option( $value ) {
		if ( is_admin() ) {
			return $value;
		}
		return self::translate( $value, 'option' );
	}

	/**
	 * gettext.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Source.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public static function filter_gettext( $translation, $text, $domain ) {
		if ( ! self::active() ) {
			return $translation;
		}
		$out = self::translate_gettext( $text, $domain );
		return null === $out ? $translation : $out;
	}

	/**
	 * gettext with context.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Source.
	 * @param string $context     Context.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public static function filter_gettext_context( $translation, $text, $context, $domain ) {
		if ( ! self::active() ) {
			return $translation;
		}
		$out = self::translate_gettext( $text, $domain );
		return null === $out ? $translation : $out;
	}

	/**
	 * ngettext.
	 *
	 * @param string $translation Translation.
	 * @param string $single      Single.
	 * @param string $plural      Plural.
	 * @param int    $number      Number.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public static function filter_ngettext( $translation, $single, $plural, $number, $domain ) {
		if ( ! self::active() ) {
			return $translation;
		}
		$src = ( 1 === (int) $number ) ? $single : $plural;
		$out = self::translate_gettext( $src, $domain );
		return null === $out ? $translation : $out;
	}

	/**
	 * Gettext lookup with a cheap fast path.
	 *
	 * @param string $text   Source.
	 * @param string $domain Domain.
	 * @return string|null
	 */
	private static function translate_gettext( $text, $domain ) {
		if ( self::$suppress ) {
			return null;
		}
		// The editor UI belongs to the editing user: keep our own interface in
		// the profile language instead of translating it into the page language.
		if ( 'mloun-translate' === (string) $domain ) {
			return null;
		}
		if ( ! is_string( $text ) || strlen( $text ) < 2 || strlen( $text ) > 400 ) {
			return null;
		}
		$norm = MLOUNTR_Store::normalize( $text );
		if ( '' === $norm || ! preg_match( '/[a-zA-Z\x{4e00}-\x{9fff}]/u', $norm ) ) {
			return null;
		}
		self::dict();
		if ( $domain ) {
			self::load_group( $domain );
		}
		$dict = self::$dict;
		if ( null !== self::$reverse && isset( self::$reverse[ $norm ] ) ) {
			return null;
		}
		$hash = MLOUNTR_Store::hash( $norm );
		if ( isset( $dict[ $hash ] ) && '' !== (string) $dict[ $hash ] ) {
			$out = $dict[ $hash ];
			if ( ! isset( self::$seen[ $norm ] ) ) {
				self::$seen[ $norm ] = array(
					't' => $out,
					'c' => 'gettext' . ( $domain ? ':' . $domain : '' ),
				);
			}
			return $out;
		}
		if ( ! isset( $dict[ $hash ] ) && self::$rendering && MLOUNTR_Languages::get( 'collect_miss' ) && self::collectable( $norm ) ) {
			$ctx = 'gettext' . ( $domain ? ':' . $domain : '' );
			self::$misses[ $hash ] = array(
				's' => $norm,
				'c' => $ctx,
			);
		}
		return null;
	}

	/**
	 * Translate a theme settings array (Woodmart et al).
	 *
	 * Only values that already exist in the dictionary are replaced, so
	 * structural settings (colors, selectors, URLs, enum tokens) are never
	 * touched even though we walk the whole array.
	 *
	 * @param mixed $value Option value.
	 * @return mixed
	 */
	public static function filter_options_array( $value ) {
		if ( ! is_array( $value ) || ! self::active() || self::$suppress ) {
			return $value;
		}
		if ( null !== self::$options_cache ) {
			return self::$options_cache;
		}
		self::$options_cache = self::walk_options( $value );
		return self::$options_cache;
	}

	/**
	 * Recurse through a settings array.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function walk_options( array $data ) {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::walk_options( $value );
				continue;
			}
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 400 ) {
				continue;
			}
			$norm = MLOUNTR_Store::normalize( $value );
			if ( '' === $norm ) {
				continue;
			}
			$dict = self::dict();
			$hash = MLOUNTR_Store::hash( $norm );
			if ( isset( $dict[ $hash ] ) && '' !== (string) $dict[ $hash ] ) {
				$data[ $key ] = $dict[ $hash ];
				if ( ! isset( self::$seen[ $norm ] ) ) {
					self::$seen[ $norm ] = array(
						't' => $dict[ $hash ],
						'c' => 'option',
					);
				}
			}
		}
		return $data;
	}

	/**
	 * Start the output buffer used by the last-mile pass.
	 */
	public static function start_buffer() {
		$mt_scan = MLOUNTR_Router::is_scan();

		if ( ! $mt_scan && ! mlountr_is_translating() ) {
			return;
		}
		if ( MLOUNTR_Router::is_scan() ) {
			set_transient( 'mlountr_scan_dbg', array( 'buffer' => 1, 'lang' => MLOUNTR_Router::current() ), 300 );
		}
		$GLOBALS['mlountr_ob_level'] = ob_get_level();
		ob_start( array( __CLASS__, 'buffer_callback' ) );
		add_action( 'shutdown', array( __CLASS__, 'mlountr_close_buffer' ), 0 );
	}

	/**
	 * Translate the finished document, skipping regions that must stay as-is.
	 *
	 * Only text nodes are touched; scripts, styles and the admin bar are
	 * extracted first and re-inserted verbatim.
	 *
	 * @param string $html Buffered HTML.
	 * @return string
	 */
	public static function buffer_callback( $html, $phase = 0 ) {
		// Output buffers can be flushed in chunks (compression, explicit flush).
		// A chunk may start in the middle of an inline <script>, so the script
		// guard cannot see its opening tag and would translate JSON/JS as copy.
		// Hold intermediate chunks and only process the complete document.
		if ( ! is_string( $html ) ) {
			return $html;
		}
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			self::$buffer_hold .= $html;
			return '';
		}
		if ( '' !== self::$buffer_hold ) {
			$html              = self::$buffer_hold . $html;
			self::$buffer_hold = '';
		}
		if ( '' === $html || strlen( $html ) > 4000000 ) {
			return $html;
		}

		// Split around regions that must stay verbatim (admin bar, editor UI,
		// switchers). Done with strpos instead of a regex: on very large pages
		// (the editor adds a multi-megabyte data payload) a regex with lazy
		// quantifiers hits the PCRE backtrack limit and preg_split() returns
		// false, which used to silently skip the whole document.
		$mt_markers = array(
			'<!--MTADS-->' => '<!--MTADE-->',
			'<!--MTEDS-->' => '<!--MTEDE-->',
			'<!--MTSWS-->' => '<!--MTSWE-->',
		);
		$parts      = array();
		$mt_pos     = 0;
		$mt_len     = strlen( $html );
		while ( $mt_pos < $mt_len ) {
			$mt_open  = false;
			$mt_close = '';
			foreach ( $mt_markers as $mt_o => $mt_c ) {
				$mt_f = strpos( $html, $mt_o, $mt_pos );
				if ( false !== $mt_f && ( false === $mt_open || $mt_f < $mt_open ) ) {
					$mt_open  = $mt_f;
					$mt_close = $mt_c;
				}
			}
			if ( false === $mt_open ) {
				$parts[] = substr( $html, $mt_pos );
				break;
			}
			$mt_end = strpos( $html, $mt_close, $mt_open );
			if ( false === $mt_end ) {
				// Unclosed marker: keep the rest as normal content.
				$parts[] = substr( $html, $mt_pos );
				break;
			}
			$mt_end += strlen( $mt_close );
			if ( $mt_open > $mt_pos ) {
				$parts[] = substr( $html, $mt_pos, $mt_open - $mt_pos );
			}
			$parts[] = substr( $html, $mt_open, $mt_end - $mt_open );
			$mt_pos  = $mt_end;
		}
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		foreach ( $parts as $i => $part ) {
			if ( 0 === strpos( $part, '<!--MTADS-->' ) || 0 === strpos( $part, '<!--MTEDS-->' ) || 0 === strpos( $part, '<!--MTSWS-->' ) ) {
				$parts[ $i ] = preg_replace( '/<!--(MTAD|MTED|MTSW)[SE]-->/', '', $part );
				continue;
			}
			$parts[ $i ] = self::translate_html( $part, 'content' );
		}

		$out = implode( '', $parts );
		if ( MLOUNTR_Router::is_scan() ) {
			$out .= '<!--MTSCANOK:' . esc_html( (string) MLOUNTR_Router::current() ) . ':' . esc_html( MLOUNTR_VERSION ) . '-->';
			$dbg            = (array) get_transient( 'mlountr_scan_dbg' );
			$dbg['cb']      = 1;
			$dbg['lang']    = MLOUNTR_Router::current();
			$dbg['seen']    = count( self::$seen );
			$dbg['miss_cb'] = count( self::$misses );
			$dbg['acc']     = self::active() ? 1 : 0;
			$dbg['cm']      = (int) MLOUNTR_Languages::get( 'collect_miss' );
			set_transient( 'mlountr_scan_dbg', $dbg, 300 );
		}

		// Image replacements (localised screenshots / packshots).
		// Compare by file name: the stored source is an absolute URL while the
		// rendered <img> usually carries a relative one (and a size suffix).
		$mt_img_lang = (string) MLOUNTR_Router::current();
		if ( '' === $mt_img_lang || MLOUNTR_Languages::is_default( $mt_img_lang ) ) {
			$mt_uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$mt_path = (string) wp_parse_url( $mt_uri, PHP_URL_PATH );
			$mt_segs = array_values( array_filter( explode( '/', $mt_path ), 'strlen' ) );
			$mt_all  = array_map( 'strtolower', (array) MLOUNTR_Languages::codes() );
			if ( $mt_segs && in_array( strtolower( $mt_segs[0] ), $mt_all, true ) ) {
				$mt_img_lang = strtolower( $mt_segs[0] );
			}
		}

		$images = MLOUNTR_Store::image_map( $mt_img_lang );

		if ( $images ) {
			$mt_norm = static function ( $url ) {
				$name = strtolower( (string) basename( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) ) );
				return (string) preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $name );
			};

			$mt_by_name = array();
			foreach ( $images as $from => $to ) {
				if ( '' === $from || '' === $to ) {
					continue;
				}
				$mt_by_name[ $mt_norm( $from ) ] = $to;
			}

			$out = preg_replace_callback(
				'/<img\b[^>]*>/i',
				function ( $m ) use ( $mt_by_name, $mt_norm ) {
					$tag = $m[0];
					if ( ! preg_match( '#src=(["\']?)([^"\'>\s]+)\1#i', $tag, $sm ) ) {
						return $tag;
					}
					$key = $mt_norm( $sm[2] );
					if ( '' === $key || ! isset( $mt_by_name[ $key ] ) ) {
						return $tag;
					}
					$tag = preg_replace( '#src=(["\']?)[^"\'>\s]+\1#i', 'src="' . esc_url( $mt_by_name[ $key ] ) . '"', $tag, 1 );
					if ( false === strpos( $tag, 'data-mt-img-orig' ) ) {
						$tag = preg_replace( '/^<img\b/i', '<img data-mt-img-orig="' . esc_attr( $sm[2] ) . '"', $tag, 1 );
					}
					return $tag;
				},
				$out
			);
		}


		// Persist discoveries right away: the editor request itself is the only
		// moment we are certain the misses belong to this page and language.
		if ( self::$misses && MLOUNTR_Languages::get( 'collect_miss' ) && MLOUNTR_Router::is_editor() ) {
			$mt_scan = MLOUNTR_Router::is_scan();
			if ( $mt_scan ) {
				// Scan-once-shared: the crawled page is always the default-language
				// one, so discoveries are filed for EVERY target language at once.
				$mt_langs = MLOUNTR_Languages::targets();
				$mt_kind  = 'scan';
			} else {
				$mt_langs = array( (string) MLOUNTR_Router::current() );
				$mt_kind  = 'editor';
			}
			$mt_langs = array_values( array_filter( $mt_langs ) );
			if ( $mt_langs ) {
				$mt_sum = 0;
				foreach ( array_chunk( array_values( self::$misses ), 200 ) as $mt_chunk ) {
					$mt_sum += (int) MLOUNTR_Store::bulk_miss_langs( $mt_langs, $mt_chunk, $mt_kind );
				}
				self::$misses = array();
				if ( $mt_sum ) {
					foreach ( $mt_langs as $mt_lang_now ) {
						MLOUNTR_Store::flush( $mt_lang_now );
					}
				}
			}
		}

		$out = self::prefix_links( $out );
		$out = self::fix_switcher_hrefs( $out );
		/**
		 * Fires on the finished document HTML before it is sent.
		 *
		 * PRO uses this to translate JSON-LD schema blocks, which the free
		 * plugin keeps in the source language.
		 *
		 * @param string $out Document HTML.
		 */
		$out = apply_filters( 'mlountr_final_html', $out );
		$out = self::revert_schema_json( $out );
		return $out;
	}

	/**
	 * Put structured data (JSON-LD) back into the source language.
	 *
	 * Schema translation belongs to PRO. Schema strings can still arrive
	 * translated because the values they read (site name, FAQ copies) are
	 * translated for the page itself, so without this pass the free plugin
	 * would look like it translates JSON-LD too.
	 *
	 * @param string $html Document.
	 * @return string
	 */
	public static function revert_schema_json( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, 'application/ld+json' ) ) {
			return $html;
		}
		// PRO owns schema translation (it works with or without a licence).
		if ( defined( 'MTP_VERSION' ) ) {
			return $html;
		}
		$lang = MLOUNTR_Router::current();
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return $html;
		}
		$skip = array( '@context', '@type', '@id', 'url', 'image', 'logo', 'contentUrl', 'embedUrl', 'sameAs', 'datePublished', 'dateModified' );
		return preg_replace_callback(
			'#(<script[^>]*type=["\']application/ld\+json["\'][^>]*>)(.*?)(</script>)#is',
			function ( $m ) use ( $skip ) {
				$data = json_decode( trim( $m[2] ), true );
				if ( ! is_array( $data ) ) {
					return $m[0];
				}
				$changed = false;
				$walk    = function ( $node ) use ( &$walk, $skip, &$changed ) {
					foreach ( $node as $key => $value ) {
						if ( is_array( $value ) ) {
							$node[ $key ] = $walk( $value );
							continue;
						}
						if ( ! is_string( $value ) || '' === trim( $value ) || in_array( (string) $key, $skip, true ) ) {
							continue;
						}
						$src = self::source_text( $value );
						if ( $src !== $value ) {
							$node[ $key ] = $src;
							$changed      = true;
						}
					}
					return $node;
				};
				$back = $walk( $data );
				$json = wp_json_encode( $back, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				return ( $changed && is_string( $json ) && '' !== $json ) ? $m[1] . $json . $m[3] : $m[0];
			},
			$html
		);
	}

	/**
	 * Map a translated string back to its stored source.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function source_text( $text ) {
		$norm = MLOUNTR_Store::normalize( (string) $text );
		if ( '' === $norm ) {
			return $text;
		}
		$map = MLOUNTR_Store::reverse_map( MLOUNTR_Router::current() );
		return isset( $map[ $norm ] ) ? (string) $map[ $norm ] : $text;
	}

	/**
	 * Persist newly discovered strings so the editor can list them.
	 */
	public static function flush_misses() {

		if ( ! self::$misses || ! self::active() ) {
			return;
		}
		if ( ! MLOUNTR_Languages::get( 'collect_miss' ) ) {
			return;
		}
		// Discovery is an editor-time activity: browse the site with ?mt_edit=1
		// so normal traffic never pays for writes.
		if ( ! MLOUNTR_Router::is_editor() ) {
			return;
		}
		$lang = MLOUNTR_Router::current();
		$is_scan = MLOUNTR_Router::is_scan();
		if ( $is_scan ) {
			// Scan-once-shared: file discoveries for every target language.
			$langs = MLOUNTR_Languages::targets();
		} else {
			$langs = array( $lang );
		}
		$langs = array_values( array_filter( array_map( 'strval', $langs ) ) );
		$n     = count( self::$misses );
		$items = array_values( self::$misses );
		$rows  = 0;
		foreach ( array_chunk( $items, 200 ) as $chunk ) {
			$rows += (int) MLOUNTR_Store::bulk_miss_langs( $langs, $chunk, $is_scan ? 'scan' : 'editor' );
		}
		foreach ( $langs as $lang ) {
			MLOUNTR_Store::flush( $lang );
		}
		update_option( 'mlountr_scan_last', array( 'wrote' => (int) $rows, 'lang' => $is_scan ? implode( ',', $langs ) : $lang, 'ts' => time() ), false );
		if ( $is_scan ) {
			$dbg = (array) get_transient( 'mlountr_scan_dbg' );
			$dbg = array_merge( $dbg, array( 'misses' => $n, 'wrote' => (int) $rows, 'lang' => implode( ',', $langs ) ) );
			set_transient( 'mlountr_scan_dbg', $dbg, 300 );
		}
	}
}
