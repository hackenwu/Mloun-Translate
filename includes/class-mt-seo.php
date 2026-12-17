<?php
/**
 * SEO integration: hreflang, language attributes, locale switching,
 * and per-language SEO title / description.
 *
 * SEO metadata is keyed by request path (language prefix stripped), not by
 * post id: the same path exists in every language, and archives/home need a
 * key too. That keeps one row per (path, language) regardless of post type.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_SEO
 */
class MLOUNTR_SEO {

	/**
	 * Bypass our own filters while reading untranslated source values.
	 *
	 * @var bool
	 */
	private static $raw = false;

	/**
	 * Per-request row memo.
	 *
	 * @var array
	 */
	private static $rows = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		// $wp_locale is not available at plugins_loaded and may not exist yet at
		// setup_theme, so try again once the query is parsed and before styles print.
		add_action( 'setup_theme', array( __CLASS__, 'force_rtl' ), 0 );
		add_action( 'wp', array( __CLASS__, 'force_rtl' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'force_rtl' ), 0 );
		add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ) );
		add_action( 'wp_head', array( __CLASS__, 'hreflang' ), 3 );
		add_filter( 'determine_locale', array( __CLASS__, 'determine_locale' ) );

		add_filter( 'pre_get_document_title', array( __CLASS__, 'core_title' ), 20 );
		add_filter( 'document_title_parts', array( __CLASS__, 'core_title_parts' ), 20 );

		foreach ( array( 'seopress_titles_title', 'rank_math/frontend/title', 'wpseo_title', 'aioseo_title', 'the_seo_framework_title_from_custom_field', 'the_seo_framework_title_from_generation' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'filter_title' ), 20 );
		}
		foreach ( array( 'seopress_titles_desc', 'rank_math/frontend/description', 'wpseo_metadesc', 'aioseo_description', 'the_seo_framework_custom_field_description', 'the_seo_framework_generated_description' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'filter_desc' ), 20 );
		}

	}

	/* ---------------------------------------------------------------- storage */

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mlountr_seo';
	}

	/**
	 * Create/upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path varchar(191) NOT NULL DEFAULT '/',
			lang varchar(20) NOT NULL,
			title text NULL,
			description text NULL,
			og_image varchar(500) NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_lang (path(150),lang),
			KEY lang (lang)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Content key for the current request: path without the language prefix.
	 *
	 * @return string
	 */
	public static function path_key() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$uri = (string) strtok( $uri, '?' );
		$uri = rawurldecode( $uri );

		// REST/admin requests carry no page path — the caller must supply one.
		if ( false !== strpos( $uri, '/wp-json' ) || false !== strpos( $uri, 'rest_route=' ) ) {
			return '/';
		}

		$home = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = $home ? $home : '/';
		if ( '/' !== $home && 0 === strpos( $uri, $home ) ) {
			$uri = substr( $uri, strlen( $home ) - 1 );
			if ( '' === $uri ) {
				$uri = '/';
			}
		}

		$segments = explode( '/', trim( $uri, '/' ) );
		if ( ! empty( $segments[0] ) && in_array( $segments[0], MLOUNTR_Languages::codes(), true ) ) {
			array_shift( $segments );
		}

		$path = '/' . implode( '/', array_filter( $segments, 'strlen' ) );
		return ( '/' === $path ) ? '/' : trailingslashit( $path );
	}

	/**
	 * Stored row for a path + language.
	 *
	 * @param string $path Path key.
	 * @param string $lang Language code.
	 * @return array
	 */
	public static function row( $path, $lang ) {
		$key = $path . '|' . $lang;
		if ( isset( self::$rows[ $key ] ) ) {
			return self::$rows[ $key ];
		}

		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT title, description, og_image FROM {$table} WHERE path = %s AND lang = %s LIMIT 1", $path, $lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$out = array(
			'title'       => $row && isset( $row['title'] ) ? (string) $row['title'] : '',
			'description' => $row && isset( $row['description'] ) ? (string) $row['description'] : '',
			'og_image'    => $row && isset( $row['og_image'] ) ? (string) $row['og_image'] : '',
		);

		self::$rows[ $key ] = $out;
		return $out;
	}

	/**
	 * Row for the current request + current language.
	 *
	 * @param string|null $lang Language override.
	 * @return array
	 */
	public static function current_row( $lang = null ) {
		$lang = $lang ? $lang : MLOUNTR_Router::current();
		return self::row( self::path_key(), $lang );
	}

	/**
	 * Save one language's SEO fields.
	 *
	 * @param string $path  Path key.
	 * @param string $lang  Language.
	 * @param string $title Title.
	 * @param string $desc  Description.
	 * @param string $image OG image.
	 * @return bool
	 */
	public static function save( $path, $lang, $title, $desc, $image = '' ) {
		global $wpdb;
		$table = self::table();

		$existing = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id FROM {$table} WHERE path = %s AND lang = %s LIMIT 1", $path, $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$data = array(
			'path'        => $path,
			'lang'        => $lang,
			'title'       => $title,
			'description' => $desc,
			'og_image'    => $image,
			'updated_at'  => current_time( 'mysql' ),
		);

		if ( $existing ) {
			$ok = $wpdb->update( $table, $data, array( 'id' => (int) $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$ok = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		unset( self::$rows[ $path . '|' . $lang ] );
		return false !== $ok;
	}

	/**
	 * All languages for a path (editor payload).
	 *
	 * @param string $path Path key.
	 * @return array
	 */
	public static function all( $path ) {
		$out = array();
		foreach ( MLOUNTR_Languages::codes() as $code ) {
			$out[ $code ] = self::row( $path, $code );
		}
		return $out;
	}

	/* ----------------------------------------------------------------- title */

	/**
	 * Will an SEO plugin print title/meta itself?
	 *
	 * @return bool
	 */
	public static function plugin_active() {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' );
	}

	/**
	 * Core <title> short-circuit.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function core_title( $title ) {
		if ( self::$raw || ! mlountr_is_translating() ) {
			return $title;
		}
		$row = self::current_row();
		return '' !== $row['title'] ? $row['title'] : $title;
	}

	/**
	 * Core title parts fallback: translate whatever WordPress built.
	 *
	 * @param array $parts Title parts.
	 * @return array
	 */
	public static function core_title_parts( $parts ) {
		if ( self::$raw || ! mlountr_is_translating() ) {
			return $parts;
		}
		$row = self::current_row();
		if ( '' !== $row['title'] ) {
			return array( 'title' => $row['title'] );
		}
		foreach ( $parts as $key => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$parts[ $key ] = mlountr_t( $value, 'seo:title' );
			}
		}
		return $parts;
	}

	/**
	 * SEO plugin title filter.
	 *
	 * @param string $value Title.
	 * @return string
	 */
	public static function filter_title( $value ) {
		if ( self::$raw || ! mlountr_is_translating() ) {
			return $value;
		}
		$row = self::current_row();
		if ( '' !== $row['title'] ) {
			return $row['title'];
		}
		return '' !== (string) $value ? mlountr_t( $value, 'seo:title' ) : $value;
	}

	/**
	 * SEO plugin description filter.
	 *
	 * @param string $value Description.
	 * @return string
	 */
	public static function filter_desc( $value ) {
		if ( self::$raw || ! mlountr_is_translating() ) {
			return $value;
		}
		$row = self::current_row();
		if ( '' !== $row['description'] ) {
			return $row['description'];
		}
		return '' !== (string) $value ? mlountr_t( $value, 'seo:desc' ) : $value;
	}

	/**
	 * Source (untranslated) title + description, for the editor.
	 *
	 * @return array
	 */
	public static function source_meta( $path = null ) {
		$path = $path ? $path : self::path_key();
		$out  = array(
			'title'       => '',
			'description' => '',
			'object'      => 'none',
			'id'          => 0,
		);

		$post_id = url_to_postid( home_url( '/' . ltrim( (string) $path, '/' ) ) );
		if ( ! $post_id && '/' === $path ) {
			$post_id = (int) get_option( 'page_on_front' );
		}

		if ( $post_id ) {
			$out['object'] = 'post';
			$out['id']     = $post_id;

			$title = self::read_meta( $post_id, array( '_seopress_titles_title', 'rank_math_title', '_yoast_wpseo_title', '_genesis_title', '_aioseo_title' ) );
			$desc  = self::read_meta( $post_id, array( '_seopress_titles_desc', 'rank_math_description', '_yoast_wpseo_metadesc', '_genesis_description', '_aioseo_description' ) );

			if ( '' === $title ) {
				$title = (string) get_the_title( $post_id );
			}
			if ( '' === $desc ) {
				$post = get_post( $post_id );
				if ( $post ) {
					$raw  = '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : wp_strip_all_tags( (string) $post->post_content );
					$desc = wp_trim_words( $raw, 32, '…' );
				}
			}

			$out['title']       = (string) $title;
			$out['description'] = (string) $desc;
			return $out;
		}

		// Term archives (category / tag / product_cat …).
		$segments = array_values( array_filter( explode( '/', trim( (string) $path, '/' ) ), 'strlen' ) );
		$slug     = $segments ? (string) end( $segments ) : '';

		if ( '' !== $slug ) {
			foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $tax ) {
				$term = get_term_by( 'slug', $slug, $tax );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$t = (string) get_term_meta( $term->term_id, '_seopress_titles_title', true );
				$d = (string) get_term_meta( $term->term_id, '_seopress_titles_desc', true );

				$out['object']      = 'term';
				$out['id']          = (int) $term->term_id;
				$out['title']       = '' !== $t ? $t : (string) $term->name;
				$out['description'] = '' !== $d ? $d : (string) $term->description;
				return $out;
			}
		}

		$out['title']       = (string) get_bloginfo( 'name' );
		$out['description'] = (string) get_bloginfo( 'description' );
		return $out;
	}

	/**
	 * First non-empty SEO meta value for a post.
	 *
	 * @param int   $id   Post id.
	 * @param array $keys Meta keys.
	 * @return string
	 */
	private static function read_meta( $id, array $keys ) {
		foreach ( $keys as $key ) {
			$value = get_post_meta( $id, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/* -------------------------------------------------------------- head net */

	/* ------------------------------------------------------------ meta output */

	/* ---------------------------------------------------------------- basics */

	/**
	 * BCP47 locale for a language code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function bcp47( $code ) {
		$info = MLOUNTR_Languages::info( $code );
		return str_replace( '_', '-', $info['locale'] );
	}

	/**
	 * Make WordPress treat an RTL language as RTL for the whole request.
	 *
	 * Core and themes choose their `-rtl.css` assets and the `rtl` body class
	 * from is_rtl(), which reads the site locale. The site locale stays the
	 * default language here, so on an Arabic page only our dir="rtl" was on
	 * <html> and every physically positioned theme module stayed LTR: menus,
	 * arrows, badges and dropdowns sat on the wrong side.
	 *
	 * Flip the locale's text direction for this request instead of switching
	 * every string to the RTL locale.
	 *
	 * @return void
	 */
	public static function force_rtl() {
		if ( is_admin() ) {
			return;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( ! mlountr_is_translating() ) {
			return;
		}
		$info = MLOUNTR_Languages::info( MLOUNTR_Router::current() );
		if ( empty( $info['dir'] ) || 'rtl' !== $info['dir'] ) {
			return;
		}
		global $wp_locale;
		if ( $wp_locale instanceof WP_Locale ) {
			$wp_locale->text_direction = 'rtl';
		}
	}

	/**
	 * Replace lang/dir on <html>.
	 *
	 * @param string $output Attributes string.
	 * @return string
	 */
	public static function language_attributes( $output ) {
		if ( ! mlountr_is_translating() ) {
			return $output;
		}
		$code = MLOUNTR_Router::current();
		$info = MLOUNTR_Languages::info( $code );
		$out  = preg_replace( '/(^|\s)lang="[^"]*"/i', '$1', (string) $output );
		$out  = preg_replace( '/(^|\s)dir="[^"]*"/i', '$1', (string) $out );
		$out  = trim( preg_replace( '/\s+/', ' ', (string) $out ) );
		return trim( $out . ' lang="' . esc_attr( self::bcp47( $code ) ) . '" dir="' . esc_attr( $info['dir'] ) . '"' );
	}

	/**
	 * hreflang alternates.
	 */
	public static function hreflang() {
		$codes = MLOUNTR_Languages::codes();
		if ( count( $codes ) < 2 ) {
			return;
		}
		$current = MLOUNTR_Router::current();

		foreach ( $codes as $code ) {
			$url = ( $code === $current ) ? MLOUNTR_Router::canonical() : MLOUNTR_Router::url_for( $code );
			printf(
				'<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
				esc_attr( self::bcp47( $code ) ),
				esc_url( (string) strtok( $url, '?' ) )
			);
		}
		$default = MLOUNTR_Languages::default_code();
		printf(
			'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
			esc_url( (string) strtok( $default === $current ? MLOUNTR_Router::canonical() : MLOUNTR_Router::url_for( $default ), '?' ) )
		);
	}

	/**
	 * Switch the WordPress locale when enabled.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	public static function determine_locale( $locale ) {
		if ( is_admin() || ! MLOUNTR_Router::is_translating() ) {
			return $locale;
		}
		if ( ! MLOUNTR_Languages::get( 'locale_switch' ) ) {
			return $locale;
		}
		$info = MLOUNTR_Languages::info( MLOUNTR_Router::current() );
		return $info['locale'] ? $info['locale'] : $locale;
	}
}
