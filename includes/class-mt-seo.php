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
	 * Memo for the source / translated SEO title and description.
	 *
	 * @var array|null
	 */
	private static $social = null;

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

		// Free version does not translate social metadata. SEOPress builds
		// og:title / og:description / twitter:* from the same SEO title and
		// description we translate for <title> and the meta description, so
		// without this pass the translated wording would leak into the social
		// tags too. Put the source wording back at priority 5, before any
		// add-on can decide to translate it again.
		foreach ( array( 'seopress_social_og_title', 'seopress_social_twitter_card_title' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'social_title' ), 5 );
		}
		foreach ( array( 'seopress_social_og_desc', 'seopress_social_twitter_card_desc' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'social_desc' ), 5 );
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
			$wpdb->prepare( "SELECT title, description FROM {$table} WHERE path = %s AND lang = %s LIMIT 1", $path, $lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$out = array(
			'title'       => $row && isset( $row['title'] ) ? (string) $row['title'] : '',
			'description' => $row && isset( $row['description'] ) ? (string) $row['description'] : '',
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
	 * @return bool
	 */
	public static function save( $path, $lang, $title, $desc ) {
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
		return self::expand_output( '' !== $row['title'] ? $row['title'] : $title );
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
			return array( 'title' => self::expand_output( $row['title'] ) );
		}
		foreach ( $parts as $key => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$parts[ $key ] = self::expand_output( mlountr_t( $value, 'seo:title' ) );
			}
		}
		return $parts;
	}

	/**
	 * Social title filter: restore the source title.
	 *
	 * @param string $value Meta tag HTML or bare value.
	 * @return string
	 */
	public static function social_title( $value ) {
		return self::social_source( $value, 'title' );
	}

	/**
	 * Social description filter: restore the source description.
	 *
	 * @param string $value Meta tag HTML or bare value.
	 * @return string
	 */
	public static function social_desc( $value ) {
		return self::social_source( $value, 'description' );
	}

	/**
	 * Put the source wording back into a SEOPress social tag.
	 *
	 * @param string $value Meta tag HTML or bare value.
	 * @param string $key   title|description.
	 * @return string
	 */
	private static function social_source( $value, $key ) {
		if ( self::$raw || ! is_string( $value ) || '' === trim( $value ) || ! mlountr_is_translating() ) {
			return $value;
		}
		if ( MLOUNTR_Languages::is_default( MLOUNTR_Router::current() ) ) {
			return $value;
		}
		$source = self::social_values();
		if ( empty( $source[ $key ] ) ) {
			return $value;
		}
		if ( false !== strpos( $value, '<meta' ) ) {
			return preg_replace_callback(
				'/\scontent=(["\'])(.*?)\1/is',
				function ( $m ) use ( $source, $key ) {
					$src = self::social_match( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ), $source, $key );
					if ( null === $src ) {
						return $m[0];
					}
					return ' content=' . $m[1] . esc_attr( $src ) . $m[1];
				},
				$value
			);
		}
		$src = self::social_match( $value, $source, $key );
		return null === $src ? $value : $src;
	}

	/**
	 * Source SEO title / description for the current request.
	 *
	 * @return array<string,string>
	 */
	private static function social_values() {
		if ( null !== self::$social ) {
			return self::$social;
		}
		self::$social = array();
		if ( ! function_exists( 'seopress_titles_the_title' ) ) {
			return self::$social;
		}

		// Source: run SEOPress with our title / description filters switched off.
		remove_filter( 'seopress_titles_title', array( __CLASS__, 'filter_title' ), 20 );
		remove_filter( 'seopress_titles_desc', array( __CLASS__, 'filter_desc' ), 20 );
		remove_filter( 'option_blogname', array( 'MLOUNTR_Translator', 'filter_option' ) );
		remove_filter( 'option_blogdescription', array( 'MLOUNTR_Translator', 'filter_option' ) );

		$title = (string) seopress_titles_the_title();
		$desc  = function_exists( 'seopress_titles_the_description_content' ) ? (string) seopress_titles_the_description_content() : '';

		add_filter( 'seopress_titles_title', array( __CLASS__, 'filter_title' ), 20 );
		add_filter( 'seopress_titles_desc', array( __CLASS__, 'filter_desc' ), 20 );
		add_filter( 'option_blogname', array( 'MLOUNTR_Translator', 'filter_option' ) );
		add_filter( 'option_blogdescription', array( 'MLOUNTR_Translator', 'filter_option' ) );

		// SEOPress returns an empty description in some contexts (the meta
		// description is built by a different path). Fall back to the source
		// meta the editor shows for this path.
		if ( '' === trim( $title ) || '' === trim( $desc ) ) {
			$source = self::source_meta( self::path_key() );
			if ( '' === trim( $title ) && ! empty( $source['title'] ) ) {
				$title = (string) $source['title'];
			}
			if ( '' === trim( $desc ) && ! empty( $source['description'] ) ) {
				$desc = (string) $source['description'];
			}
		}

		self::$social = array(
			'title'       => $title,
			'description' => $desc,
		);
		return self::$social;
	}

	/**
	 * Replace a translated social value with the source wording.
	 *
	 * @param string $text   Decoded content value.
	 * @param array  $source Source title / description.
	 * @param string $key    title|description.
	 * @return string|null
	 */
	private static function social_match( $text, array $source, $key ) {
		$src = isset( $source[ $key ] ) ? trim( preg_replace( '/\s+/u', ' ', (string) $source[ $key ] ) ) : '';
		if ( '' === $src ) {
			return null;
		}
		if ( trim( preg_replace( '/\s+/u', ' ', (string) $text ) ) === $src ) {
			return null;
		}
		// Social tags on a translated page always carry the source wording:
		// the free plugin does not translate Open Graph / Twitter.
		return $src;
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
			return self::expand_output( $row['title'] );
		}
		return '' !== (string) $value ? self::expand_output( mlountr_t( $value, 'seo:title' ) ) : $value;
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
			return self::expand_output( $row['description'] );
		}
		return '' !== (string) $value ? self::expand_output( mlountr_t( $value, 'seo:desc' ) ) : $value;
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

		// Post type archives (shop / product archive …) take their SEO title and
		// description from SEOPress → Titles & Metas → Archives, not from a page.
		$archive = self::archive_source( $path );
		if ( $archive ) {
			return $archive;
		}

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

			$out['title']       = self::expand_source( (string) $title, $post_id );
			$out['description'] = self::expand_source( (string) $desc, $post_id );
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
				$out['title']       = self::expand_source( '' !== $t ? $t : (string) $term->name, 0, $term );
				$out['description'] = self::expand_source( '' !== $d ? $d : (string) $term->description, 0, $term );
				return $out;
			}
		}

		$out['title']       = (string) get_bloginfo( 'name' );
		$out['description'] = (string) get_bloginfo( 'description' );
		return $out;
	}


	/**
	 * SEOPress archive template for a path (Titles & Metas → Archives).
	 *
	 * @param string $path Path key.
	 * @return array|null source_meta shape, or null when the path is not an archive.
	 */
	private static function archive_source( $path ) {
		$path = '/' . trim( (string) $path, '/' );
		if ( '/' === $path ) {
			return null;
		}
		$opt = get_option( 'seopress_titles_option_name' );
		if ( ! is_array( $opt ) || empty( $opt['seopress_titles_archive_titles'] ) || ! is_array( $opt['seopress_titles_archive_titles'] ) ) {
			return null;
		}
		$arch  = $opt['seopress_titles_archive_titles'];
		$types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $types as $type ) {
			$link = get_post_type_archive_link( $type );
			if ( ! $link ) {
				continue;
			}
			$link_path = '/' . trim( (string) wp_parse_url( $link, PHP_URL_PATH ), '/' );
			if ( $link_path !== $path ) {
				continue;
			}
			$title = isset( $arch[ $type ]['title'] ) ? (string) $arch[ $type ]['title'] : '';
			$desc  = isset( $arch[ $type ]['description'] ) ? (string) $arch[ $type ]['description'] : '';
			if ( '' === trim( $title ) && '' === trim( $desc ) ) {
				continue;
			}
			$obj   = get_post_type_object( $type );
			$label = ( $obj && isset( $obj->labels->name ) ) ? (string) $obj->labels->name : $type;
			$extra = array(
				'%%cpt_plural%%'      => $label,
				'%%post_type_plural%%' => $label,
				'%%archive_title%%'   => $label,
			);
			return array(
				'title'       => self::expand_source( $title, 0, null, $extra ),
				'description' => self::expand_source( $desc, 0, null, $extra ),
				'object'      => 'archive',
				'id'          => 0,
			);
		}
		return null;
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

	/**
	 * Resolve SEOPress %%variables%% in a saved SEO template.
	 *
	 * source_meta() reads the raw post meta, e.g.
	 * "Aluminum Profile Manufacturer in Foshan %%sep%% %%sitetitle%%".
	 * Handing that string to the editor or to a machine translator leaks the
	 * placeholders (and a translator mangles them), so expand the tokens to
	 * the default-language wording first.
	 *
	 * @param string       $text    Template.
	 * @param int          $post_id Post id (0 for term / home fallbacks).
	 * @param WP_Term|null $term    Term for term archives.
	 * @param array        $extra   Extra token → value pairs (post type archive …).
	 * @return string
	 */
	private static function expand_source( $text, $post_id = 0, $term = null, $extra = array() ) {
		$text = (string) $text;
		if ( '' === $text || false === strpos( $text, '%%' ) ) {
			return $text;
		}
		$sep  = (string) get_option( 'seopress_titles_sep', '-' );
		$sep  = '' !== $sep ? $sep : '-';
		$name = self::raw_option( 'blogname' );
		$desc = self::raw_option( 'blogdescription' );

		$map = array(
			'%%sep%%'          => $sep,
			'%%sitetitle%%'    => $name,
			'%%sitename%%'     => $name,
			'%%sitedesc%%'     => $desc,
			'%%tagline%%'      => $desc,
			'%%currentyear%%'  => gmdate( 'Y' ),
			'%%currentmonth%%' => gmdate( 'F' ),
			'%%currentday%%'   => gmdate( 'j' ),
		);

		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$excerpt = '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ), 30, '…' );
				$date    = mysql2date( get_option( 'date_format' ), $post->post_date );
				$map    += array(
					'%%post_title%%'   => (string) $post->post_title,
					'%%title%%'        => (string) $post->post_title,
					'%%post_excerpt%%' => $excerpt,
					'%%excerpt%%'      => $excerpt,
					'%%post_content%%' => wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ), 55, '…' ),
					'%%post_url%%'     => (string) get_permalink( $post ),
					'%%post_date%%'    => $date,
					'%%date%%'         => $date,
				);
			}
		} elseif ( $term instanceof WP_Term ) {
			$map += array(
				'%%term_title%%'       => (string) $term->name,
				'%%term_description%%' => (string) $term->description,
			);
		}

		if ( is_array( $extra ) && $extra ) {
			$map += $extra;
		}

		return str_replace( array_keys( $map ), array_values( $map ), $text );
	}

	/**
	 * Leftover %%variables%% in a translated SEO value: swap them for the
	 * current-language equivalents so the front end never prints them.
	 *
	 * @param string $text Value.
	 * @return string
	 */
	private static function expand_output( $text ) {
		$text = (string) $text;
		if ( '' === $text || false === strpos( $text, '%%' ) ) {
			return $text;
		}
		$sep = (string) get_option( 'seopress_titles_sep', '-' );
		$sep = '' !== $sep ? $sep : '-';

		$map = array(
			'%%sep%%'       => $sep,
			'%%sitetitle%%' => (string) get_bloginfo( 'name' ),
			'%%sitename%%'  => (string) get_bloginfo( 'name' ),
			'%%sitedesc%%'  => (string) get_bloginfo( 'description' ),
			'%%tagline%%'   => (string) get_bloginfo( 'description' ),
		);
		return str_replace( array_keys( $map ), array_values( $map ), $text );
	}

	/**
	 * Read a WP option without our own translation filter.
	 *
	 * @param string $name Option name.
	 * @return string
	 */
	private static function raw_option( $name ) {
		$hook = 'option_' . $name;
		$had  = has_filter( $hook, array( 'MLOUNTR_Translator', 'filter_option' ) );
		if ( $had ) {
			remove_filter( $hook, array( 'MLOUNTR_Translator', 'filter_option' ) );
		}
		$value = (string) get_option( $name );
		if ( $had ) {
			add_filter( $hook, array( 'MLOUNTR_Translator', 'filter_option' ) );
		}
		return $value;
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
