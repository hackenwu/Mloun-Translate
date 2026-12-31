<?php
/**
 * REST API for the editor and the admin screen.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_REST
 */
class MLOUNTR_REST {

	const NS = 'mloun-translate/v1';

	/**
	 * Last provider error, surfaced by the connection test.
	 *
	 * @var string
	 */
	private static $last_error = '';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Routes.
	 */
	public static function routes() {
		$auth = array( __CLASS__, 'can_edit' );

		register_rest_route(
			self::NS,
			'/tp-import',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'tp_import_route' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/string',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_string' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/strings',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_strings' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/seo',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'seo_get' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'seo_save' ),
					'permission_callback' => $auth,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/seo-auto',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'seo_auto' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/translate-pending',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'translate_pending' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/translate-job',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'translate_job_start' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/translate-job',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'translate_job_status' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/cleanup',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cleanup' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/block',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_block' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/block-delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'delete_block' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/block-purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'purge_blocks' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/block-translate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'translate_block' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/multi',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_multi' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/image',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_image' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/image-map',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'image_map_route' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/alt-map',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'alt_map_route' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/import-catalog',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import_catalog' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scope',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_scope' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/purge-domain',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'purge_domain' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/export-mo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'export_mo' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scan-urls',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan_urls' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scan-visit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan_visit' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/debug',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'debug' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'bulk' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/auto-translate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'auto_translate' ),
				'permission_callback' => $auth,
			)
		);

		// Administrators only: the front-end page triggers it, never a visitor.
		register_rest_route(
			self::NS,
			'/auto-page',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'auto_page' ),
				'permission_callback' => array( __CLASS__, 'can_auto_page' ),
			)
		);
	}

	/**
	 * Permission.
	 *
	 * @return bool
	 */

	/**
	 * Import one TranslatePress batch (progress UI).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function tp_import_route( WP_REST_Request $req ) {
		if ( ! class_exists( 'MLOUNTR_Admin' ) ) {
			return new WP_Error( 'mlountr_no_admin', __( 'Admin layer not loaded.', 'mloun-translate' ), array( 'status' => 500 ) );
		}

		$table  = sanitize_text_field( (string) $req->get_param( 'table' ) );
		$lang   = sanitize_key( (string) $req->get_param( 'lang' ) );
		$offset = max( 0, (int) $req->get_param( 'offset' ) );

		$valid = false;
		$v2    = false;
		foreach ( MLOUNTR_Admin::tp_pairs() as $pair ) {
			if ( $pair['table'] === $table && $pair['target'] === $lang ) {
				$valid = true;
				$v2    = (bool) $pair['v2'];
				break;
			}
		}
		if ( ! $valid ) {
			return new WP_Error( 'mlountr_bad_tp', __( 'Unknown translation table.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( $lang === MLOUNTR_Languages::default_code() ) {
			return new WP_Error( 'mlountr_default_lang', __( 'The default language is the source and cannot be translated.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		list( $imported, $skipped, $processed ) = MLOUNTR_Admin::tp_import_batch( $table, $lang, $v2, $offset, 200 );

		if ( $processed < 200 ) {
			MLOUNTR_Store::flush( $lang );
			if ( class_exists( 'MLOUNTR_Cache' ) ) {
				MLOUNTR_Cache::mark_dirty( $lang );
			}
		}

		return rest_ensure_response(
			array(
				'imported'  => (int) $imported,
				'skipped'   => (int) $skipped,
				'processed' => (int) $processed,
				'next'      => $offset + 200,
			)
		);
	}

	public static function can_edit( $req = null ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		/**
		 * Allow other roles (e.g. PRO's reviewer) to use the editing endpoints.
		 *
		 * @param bool             $allowed Current decision.
		 * @param WP_REST_Request $req     Current request.
		 */
		if ( ! apply_filters( 'mlountr_rest_can_edit', false, $req ) ) {
			return false;
		}
		if ( $req instanceof WP_REST_Request ) {
			$lang = (string) $req->get_param( 'lang' );
			if ( '' === $lang ) {
				// Listing strings without a language would expose every language.
				if ( false !== strpos( (string) $req->get_route(), '/strings' ) ) {
					return false;
				}
				return true;
			}
			/**
			 * Per-language permission for non-admin editors.
			 *
			 * @param bool   $allowed Allowed by default.
			 * @param string $lang    Language code.
			 */
			return (bool) apply_filters( 'mlountr_can_edit_lang', true, $lang );
		}
		return true;
	}

	/**
	 * Normalize a path so the editor and the front end agree on the key.
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	private static function clean_path( $path ) {
		$path = (string) strtok( (string) $path, '?' );
		$path = rawurldecode( $path );

		$segments = explode( '/', trim( $path, '/' ) );
		if ( ! empty( $segments[0] ) && in_array( $segments[0], MLOUNTR_Languages::codes(), true ) ) {
			array_shift( $segments );
		}

		$path = '/' . implode( '/', array_filter( $segments, 'strlen' ) );
		return ( '/' === $path ) ? '/' : trailingslashit( $path );
	}

	/**
	 * Validate a language code.
	 *
	 * @param string $lang Language.
	 * @return bool
	 */
	private static function valid_lang( $lang ) {
		return in_array( $lang, MLOUNTR_Languages::codes(), true );
	}

	/**
	 * Save a single translation.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_string( WP_REST_Request $req ) {
		$lang       = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$source     = (string) $req->get_param( 'source' );
		$translated = (string) $req->get_param( 'translated' );
		$context    = preg_replace( '/[^a-zA-Z0-9:_.\-]/', '', (string) $req->get_param( 'context' ) );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( $lang === MLOUNTR_Languages::default_code() ) {
			return new WP_Error( 'mlountr_default_lang', __( 'The default language is the source and cannot be translated.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === MLOUNTR_Store::normalize( $source ) ) {
			return new WP_Error( 'mlountr_empty_source', __( 'Empty source string.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === $context ) {
			$context = 'content';
		}

		$status = '' === trim( $translated ) ? 0 : 2;

		// Paragraph translations are stored under a different hash
		// (md5('block:' . text)), so they must not go through put().
		if ( 'block' === $context ) {
			MLOUNTR_Store::block_put( $lang, $source, $translated, $status );
			MLOUNTR_Store::flush( $lang );
			$brow   = MLOUNTR_Store::block_get( $lang, $source );
			$stored = ( $brow && isset( $brow['translated'] ) ) ? (string) $brow['translated'] : '';
			$id     = $brow ? 1 : false;
		} else {
			$id = MLOUNTR_Store::put( $lang, $source, $translated, $context, $status );
			MLOUNTR_Store::flush( $lang );

			// Read back what actually landed: a silent write failure used to look
			// like a successful save in the editor.
			$stored = MLOUNTR_Store::get( $lang, $source );
			if ( null === $stored ) {
				$stored = '';
			}
		}

		if ( '' !== trim( $translated ) && trim( $stored ) !== trim( $translated ) ) {
			return new WP_Error(
				'mlountr_not_saved',
				__( 'The translation was not stored. Please reload and try again.', 'mloun-translate' ),
				array( 'status' => 500, 'stored' => $stored )
			);
		}

		// Page caches keep serving the old text otherwise.
		if ( defined( 'LSCWP_V' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party (LiteSpeed Cache) hook.
			do_action( 'litespeed_purge_all' );
		}

		return rest_ensure_response(
			array(
				'ok'         => false !== $id,
				'id'         => $id,
				'translated' => $stored,
				'status'     => $status,
			)
		);
	}

	/**
	 * List strings.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function list_strings( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) ( $req->get_param( 'lang' ) ? $req->get_param( 'lang' ) : MLOUNTR_Languages::default_code() ) );
		$args = array(
			'lang'     => $lang,
			'context'  => sanitize_text_field( (string) $req->get_param( 'context' ) ),
			'status'   => $req->get_param( 'status' ),
			'search'   => sanitize_text_field( (string) $req->get_param( 'search' ) ),
			'paged'    => (int) $req->get_param( 'paged' ),
			'per_page' => (int) $req->get_param( 'per_page' ),
		);
		return rest_ensure_response( MLOUNTR_Store::query( $args ) );
	}

	/**
	 * Save the same source string in several languages at once.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_multi( WP_REST_Request $req ) {
		$source       = (string) $req->get_param( 'source' );
		$context      = sanitize_key( (string) $req->get_param( 'context' ) );
		$translations = $req->get_param( 'translations' );

		if ( '' === MLOUNTR_Store::normalize( $source ) ) {
			return new WP_Error( 'mlountr_empty_source', __( 'Empty source string.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $translations ) ) {
			return new WP_Error( 'mlountr_bad_data', __( 'translations must be an object.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === $context ) {
			$context = 'content';
		}

		$saved = array();
		foreach ( $translations as $lang => $value ) {
			$lang = sanitize_text_field( (string) $lang );
			if ( ! self::valid_lang( $lang ) ) {
				continue;
			}
			$value  = (string) $value;
			$status = '' === trim( $value ) ? 0 : 2;
			MLOUNTR_Store::put( $lang, $source, $value, $context, $status );
			MLOUNTR_Store::flush( $lang );
			$saved[ $lang ] = $value;
		}

		return rest_ensure_response(
			array(
				'ok'           => true,
				'translations' => $saved,
			)
		);
	}

	/**
	 * Existing image replacements for every language.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function image_map_route( WP_REST_Request $req ) {
		$source = esc_url_raw( (string) $req->get_param( 'source' ) );
		$out    = array();
		if ( '' !== $source ) {
			foreach ( MLOUNTR_Languages::targets() as $code ) {
				$map          = MLOUNTR_Store::image_map( $code );
				$out[ $code ] = isset( $map[ $source ] ) ? $map[ $source ] : '';
			}
		}
		return rest_ensure_response(
			array(
				'source' => $source,
				'map'    => $out,
			)
		);
	}

	/**
	 * Store (or clear) a per-language image replacement.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_image( WP_REST_Request $req ) {
		$lang   = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$source = esc_url_raw( (string) $req->get_param( 'source' ) );
		$target = esc_url_raw( (string) $req->get_param( 'translated' ) );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === $source ) {
			return new WP_Error( 'mlountr_bad_source', __( 'Missing image source.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		MLOUNTR_Store::put( $lang, $source, $target, 'image', '' === $target ? 0 : 2 );
		wp_cache_delete( 'mlountr_img_' . $lang, 'mloun_translate' ); // image_map() caches per language.
		MLOUNTR_Store::flush( $lang );

		return rest_ensure_response(
			array(
				'ok'         => true,
				'source'     => $source,
				'translated' => $target,
			)
		);
	}

	/**
	 * Diagnostic dump: where does the Chinese actually live?
	 *
	 * @return WP_REST_Response
	 */
	public static function debug( $req = null ) {
		$out = array(
			'version'      => MLOUNTR_VERSION,
			'collect_miss' => (int) MLOUNTR_Languages::get( 'collect_miss' ),
			'output_fallback' => (int) MLOUNTR_Languages::get( 'output_fallback' ),
			'suppress'     => self::$suppress ?? null,
			'default_lang' => MLOUNTR_Languages::default_code(),
			'codes'        => MLOUNTR_Languages::codes(),
			'ext_cache'    => wp_using_ext_object_cache() ? 'yes' : 'no',
			'dict'         => array(),
			'last_sql'     => (array) get_transient( 'mlountr_last_sql' ),
			'cache_dir'    => array(
				'salt'      => (string) get_option( 'mlountr_cache_salt', '' ),
				'layout'    => (string) get_option( 'mlountr_cache_layout', '' ),
				'mo_dir'    => MLOUNTR_Cache::mo_dir(),
				'mo_exists' => is_dir( MLOUNTR_Cache::mo_dir() ) ? 1 : 0,
				'mo_files'  => count( (array) glob( MLOUNTR_Cache::mo_dir() . '/*/*.mo' ) ),
				'old_mo'    => is_dir( trailingslashit( wp_get_upload_dir()['basedir'] ) . 'mloun-translate/mo' ) ? 1 : 0,
				'dicts'     => count( (array) glob( MLOUNTR_Cache::dir() . '/dict-*.json' ) ),
			),
		);
		foreach ( MLOUNTR_Languages::codes() as $lang ) {
			$stats = MLOUNTR_Store::stats( $lang );
			$out['dict'][ $lang ] = array(
				'total'   => (int) $stats['total'],
				'missing' => (int) $stats['missing'],
				'groups'  => array_keys( (array) ( MLOUNTR_Cache::manifest( $lang )['groups'] ?? array() ) ),
				'images'  => count( (array) MLOUNTR_Store::image_map( $lang ) ),
				'img_src' => array_slice( array_keys( (array) MLOUNTR_Store::image_map( $lang ) ), 0, 4 ),
			);
		}
		if ( $req && '' !== (string) $req->get_param( 'probe' ) ) {
			$pl  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
			$pl  = '' === $pl ? 'ar' : $pl;
			$src = (string) $req->get_param( 'probe' );
			$nm  = MLOUNTR_Store::normalize( $src );
			$hs  = MLOUNTR_Store::hash( $nm );
			$grp = MLOUNTR_Cache::load_group( $pl, 'content' );
			$man = MLOUNTR_Cache::manifest( $pl );
			$out['probe'] = array(
				'lang'             => $pl,
				'norm'             => $nm,
				'hash'             => $hs,
				'skip'             => MLOUNTR_Translator::is_skipped( $nm ) ? 1 : 0,
				'content_file'     => MLOUNTR_Cache::path( $pl, 'content' ),
				'content_readable' => is_readable( MLOUNTR_Cache::path( $pl, 'content' ) ) ? 1 : 0,
				'content_entries'  => is_array( $grp ) ? count( $grp ) : -1,
				'compiled_hit'     => ( is_array( $grp ) && isset( $grp[ $hs ] ) ) ? (string) $grp[ $hs ] : null,
				'db'               => MLOUNTR_Store::get( $pl, $nm ),
				'dir'              => MLOUNTR_Cache::dir(),
				'dir_exists'       => is_dir( MLOUNTR_Cache::dir() ) ? 1 : 0,
				'manifest'         => $man,
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Bulk upsert.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function bulk( WP_REST_Request $req ) {
		$lang  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$items = $req->get_param( 'items' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'mlountr_bad_items', __( 'items must be an array.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$n = MLOUNTR_Store::bulk_put( $lang, array_slice( $items, 0, 2000 ) );
		MLOUNTR_Store::flush( $lang );

		return rest_ensure_response(
			array(
				'ok'      => true,
				'written' => $n,
			)
		);
	}

	/**
	 * Register strings discovered by the browser scanner.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function scan( WP_REST_Request $req ) {
		$lang  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$items = $req->get_param( 'items' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $items ) ) {
			return rest_ensure_response( array( 'ok' => true, 'added' => 0 ) );
		}

		$added = 0;
		foreach ( array_slice( $items, 0, 1000 ) as $item ) {
			$source = isset( $item['s'] ) ? (string) $item['s'] : '';
			if ( '' === MLOUNTR_Store::normalize( $source ) ) {
				continue;
			}
			$context = isset( $item['c'] ) ? sanitize_key( $item['c'] ) : 'content';
			if ( MLOUNTR_Scan::skip_as_source( $source, $lang ) ) {
				continue;
			}
			MLOUNTR_Store::put( $lang, $source, '', $context, 0 );
			++$added;
		}
		MLOUNTR_Store::flush( $lang );

		return rest_ensure_response(
			array(
				'ok'    => true,
				'added' => $added,
			)
		);
	}

	/**
	 * Stats.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function stats( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) ( $req->get_param( 'lang' ) ? $req->get_param( 'lang' ) : MLOUNTR_Languages::default_code() ) );
		return rest_ensure_response( MLOUNTR_Store::stats( $lang ) );
	}

	/**
	 * Machine translate a batch.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function auto_translate( WP_REST_Request $req ) {
		$lang  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$texts = $req->get_param( 'texts' );
		$save  = (bool) $req->get_param( 'save' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $texts ) || ! $texts ) {
			return rest_ensure_response( array( 'ok' => true, 'map' => array() ) );
		}

		$texts = array_values( array_unique( array_map( 'strval', array_slice( $texts, 0, 50 ) ) ) );
		$texts = array_values(
			array_filter(
				$texts,
				function ( $t ) {
					return '' !== trim( $t ) && ! MLOUNTR_Store::looks_like_markup( $t ) && ! MLOUNTR_Store::looks_like_code_blob( $t );
				}
			)
		);
		if ( ! $texts ) {
			return new WP_Error( 'mlountr_nothing', __( 'Nothing translatable in this batch.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		$map = self::provider_translate( $texts, $lang );
		if ( is_array( $map ) ) {
			$map = array_filter(
				$map,
				function ( $v ) {
					return is_string( $v ) && '' !== trim( $v );
				}
			);
		}

		if ( ! is_array( $map ) || ! $map ) {
			return new WP_Error( 'mlountr_no_provider', __( 'No translation provider configured or provider failed.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		if ( $save ) {
			foreach ( $map as $source => $translated ) {
				MLOUNTR_Store::put( $lang, $source, $translated, 'content', 1 );
			}
			MLOUNTR_Store::flush( $lang );
			/**
			 * Fires after one machine-translation batch was stored.
			 *
			 * @param string $lang  Language code.
			 * @param int    $count Strings stored.
			 */
			do_action( 'mlountr_after_batch', $lang, count( $map ) );
		}

		return rest_ensure_response(
			array(
				'ok'  => true,
				'map' => $map,
			)
		);
	}

	/**
	 * Permission callback: administrators only, and only when the feature is on.
	 *
	 * @return bool
	 */
	public static function can_auto_page() {
		return current_user_can( 'manage_options' ) && ! empty( MLOUNTR_Languages::get( 'auto_on_visit' ) );
	}

	/**
	 * POST /auto-page — machine-translate the still-untranslated strings of one page.
	 *
	 * Called by the front end for administrators when "Translate pages on visit"
	 * is enabled. Bounded per request, skips strings that already exist, and
	 * holds a short lock per string so two tabs cannot pay twice.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function auto_page( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( MLOUNTR_Languages::is_default( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'The default language is the source — nothing to translate.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( ! MLOUNTR_Languages::get( 'auto_provider' ) ) {
			return new WP_Error( 'mlountr_no_provider', __( 'No translation provider selected yet.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$texts = $req->get_param( 'texts' );
		if ( ! is_array( $texts ) || ! $texts ) {
			return rest_ensure_response( array( 'ok' => true, 'map' => array() ) );
		}
		$texts = array_slice( array_values( array_unique( array_map( 'strval', $texts ) ) ), 0, MLOUNTR_Auto::BATCH );

		$dict = MLOUNTR_Store::map( $lang );
		$todo = array();
		foreach ( $texts as $text ) {
			$text = trim( $text );
			if ( ! MLOUNTR_Auto::translatable( $text, $lang ) ) {
				continue;
			}
			$hash = MLOUNTR_Store::hash( $text );
			if ( ! empty( $dict[ $hash ] ) ) {
				continue; // Another request already stored it.
			}
			$lock = 'mlountr_auto_' . md5( $lang . '|' . $text );
			if ( get_transient( $lock ) ) {
				continue; // Being translated right now.
			}
			set_transient( $lock, 1, 120 );
			$todo[] = $text;
		}

		if ( ! $todo ) {
			return rest_ensure_response( array( 'ok' => true, 'map' => array(), 'skipped' => true ) );
		}

		$map = self::provider_translate( $todo, $lang );

		foreach ( $todo as $text ) {
			delete_transient( 'mlountr_auto_' . md5( $lang . '|' . $text ) );
		}

		if ( ! is_array( $map ) || ! $map ) {
			return new WP_Error( 'mlountr_no_provider', __( 'No translation provider configured or provider failed.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		foreach ( $map as $source => $translated ) {
			MLOUNTR_Store::put( $lang, $source, $translated, 'content', 1 );
		}
		MLOUNTR_Store::flush( $lang );

		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::mark_dirty( $lang );
			MLOUNTR_Cache::flush_dirty( true );
		}

		/** This action is documented in includes/class-mt-rest.php */
		do_action( 'mlountr_after_batch', $lang, count( $map ) );

		return rest_ensure_response(
			array(
				'ok'  => true,
				'map' => $map,
			)
		);
	}

	/**
	 * Outbound IP of this server (cached for a day), for key allow-listing.
	 *
	 * @return string
	 */
		/**
	 * POST /translate-pending — machine-translate the next N untranslated strings.
	 *
	 * The client calls this in a loop with a progress bar; each call is bounded
	 * so nothing times out on a big site.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function translate_pending( WP_REST_Request $req ) {
		$lang  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$limit = (int) $req->get_param( 'limit' );
		$limit = $limit > 0 ? min( 50, $limit ) : 20;

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( MLOUNTR_Languages::is_default( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'The default language is the source — nothing to translate.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$ctx = sanitize_text_field( (string) $req->get_param( 'context' ) );
		$res = self::run_pending_batch( $lang, $ctx, $limit );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! $res['had_rows'] ) {
			return rest_ensure_response( array( 'done' => true, 'translated' => 0, 'remaining' => 0 ) );
		}
		$response = array(
			'done'       => false,
			'translated' => $res['translated'],
			'remaining'  => $res['remaining'],
		);
		if ( ! empty( $res['stuck'] ) ) {
			$response['stuck'] = $res['remaining'];
		}
		return rest_ensure_response( $response );
	}

	/**
	 * Start (or resume) a server-side machine-translation job and run its
	 * first tick. The UI then polls translate_job_status; the job also keeps
	 * running via WP-Cron when the browser is closed.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function translate_job_start( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( MLOUNTR_Languages::is_default( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'The default language is the source — nothing to translate.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$ctx = sanitize_text_field( (string) $req->get_param( 'context' ) );
		$job = MLOUNTR_Jobs::start( $lang, $ctx );
		if ( 'done' === $job['status'] ) {
			return rest_ensure_response( MLOUNTR_Jobs::snapshot( $job ) );
		}
		return rest_ensure_response( MLOUNTR_Jobs::tick( $job, 12, 20 ) );
	}

	/**
	 * Job status for the UI poll. When nobody has ticked a running job for
	 * a while (browser closed, cron asleep), the poll itself resumes it —
	 * that is the resume-after-close path.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function translate_job_status( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$ctx  = sanitize_text_field( (string) $req->get_param( 'context' ) );
		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$job = MLOUNTR_Jobs::latest( $lang, $ctx );
		if ( ! $job ) {
			return rest_ensure_response( array( 'status' => 'none' ) );
		}

		if ( 'running' === $job['status'] ) {
			$idle = current_time( 'timestamp' ) - mysql2date( 'U', $job['updated_at'] );
			if ( $idle > 25 ) {
				return rest_ensure_response( MLOUNTR_Jobs::tick( $job, 8, 20 ) );
			}
		}
		return rest_ensure_response( MLOUNTR_Jobs::snapshot( $job ) );
	}

	/**
	 * Translate one pending batch. Shared by the /translate-pending REST
	 * endpoint (one batch per call) and the server-side queue, which loops
	 * over this method until a time budget is spent.
	 *
	 * @param string $lang  Language code.
	 * @param string $ctx   Context scope, '' = all content.
	 * @param int    $limit Batch size.
	 * @return array|WP_Error Array with had_rows/translated/remaining/stuck keys,
	 *                        or WP_Error when the provider refuses/fails.
	 */
	public static function run_pending_batch( $lang, $ctx, $limit = 20 ) {
		$rows = MLOUNTR_Store::pending( $lang, $limit, $ctx );
		if ( ! $rows ) {
			return array( 'had_rows' => false, 'translated' => 0, 'remaining' => 0, 'stuck' => false );
		}

		$texts   = array();
		$skipped = 0;
		foreach ( $rows as $row ) {
			if ( class_exists( 'MLOUNTR_Translator' ) && MLOUNTR_Translator::has_shortcode( $row['source'] ) ) {
				// Store as-is so it leaves the queue and never gets mangled.
				if ( false !== MLOUNTR_Store::put( $lang, $row['source'], $row['source'], $row['context'], 2, true ) ) {
					++$skipped;
					continue;
				}
			}
			// Junk sources put() would refuse (markup/code blobs, or text
			// already in the target script — e.g. Chinese template titles
			// filed under Japanese). Store as-is so they leave the queue;
			// otherwise the batch loops forever, re-calling the provider.
			if ( MLOUNTR_Store::looks_like_markup( $row['source'] )
				|| MLOUNTR_Store::looks_like_code( $row['source'] )
				|| MLOUNTR_Store::looks_like_code_blob( $row['source'] )
				|| MLOUNTR_Store::looks_target_script( $row['source'], $lang )
			) {
				if ( false !== MLOUNTR_Store::put( $lang, $row['source'], $row['source'], $row['context'], 2, true ) ) {
					++$skipped;
					continue;
				}
			}
			$texts[] = $row['source'];
		}
		$texts = array_values( array_unique( $texts ) );

		if ( ! $texts ) {
			MLOUNTR_Store::flush( $lang );
			return array(
				'had_rows'   => true,
				'translated' => $skipped,
				'remaining'  => MLOUNTR_Store::pending_count( $lang, 0, $ctx ),
				'stuck'      => false,
			);
		}

		$map = self::provider_translate( $texts, $lang );

		if ( ! is_array( $map ) || ! $map ) {
			return new WP_Error(
				'mlountr_no_provider',
				self::$last_error ? self::$last_error : __( 'No translation provider configured or provider failed.', 'mloun-translate' ),
				array( 'status' => 400 )
			);
		}

		$saved = 0;
		foreach ( $rows as $row ) {
			if ( isset( $map[ $row['source'] ] ) && '' !== trim( (string) $map[ $row['source'] ] ) ) {
				if ( false !== MLOUNTR_Store::put( $lang, $row['source'], $map[ $row['source'] ], $row['context'], 1 ) ) {
					++$saved;
				}
			}
		}
		MLOUNTR_Store::flush( $lang );

		$remaining = MLOUNTR_Store::pending_count( $lang, 0, $ctx );

		return array(
			'had_rows'   => true,
			'translated' => $saved + $skipped,
			'remaining'  => $remaining,
			'stuck'      => ( 0 === $saved && 0 === $skipped && $remaining > 0 ),
		);
	}

	/**
	 * Replace HTML tags with %%N%% placeholders.
	 *
	 * @param string $html HTML.
	 * @return array{0:string,1:array}
	 */
	private static function tokenize_tags( $html ) {
		if ( false === strpos( (string) $html, '<' ) ) {
			return array( (string) $html, array() );
		}

		$map  = array();
		$i    = 0;
		$text = preg_replace_callback(
			'#<[^>]+>#',
			function ( $m ) use ( &$map, &$i ) {
				$i++;
				$key         = '%%' . $i . '%%';
				$map[ $key ] = $m[0];
				return $key;
			},
			(string) $html
		);

		return array( (string) $text, $map );
	}

	/**
	 * Put the real tags back; drop placeholders the provider swallowed.
	 *
	 * @param string $out  Provider output.
	 * @param array  $tags Placeholder map.
	 * @return string
	 */
	private static function restore_tags( $out, array $tags ) {
		$restored = strtr( (string) $out, $tags );

		foreach ( array_keys( $tags ) as $key ) {
			if ( false !== strpos( $restored, $key ) ) {
				$restored = str_replace( $key, '', $restored );
			}
		}

		return $restored;
	}

	/**
	 * Wrap plain-text translations back into the source paragraph tag so the
	 * markup survives an edit that drops the HTML.
	 *
	 * @param string $html       Source HTML.
	 * @param string $translated Edited translation.
	 * @return string
	 */
	private static function rehydrate( $html, $translated ) {
		$translated = trim( (string) $translated );

		if ( '' === $translated || false !== strpos( $translated, '<' ) ) {
			return $translated;
		}

		if ( preg_match( '#^\s*(<([a-z0-9]+)[^>]*>)#i', (string) $html, $m ) ) {
			return $m[1] . $translated . '</' . strtolower( $m[2] ) . '>';
		}

		return $translated;
	}

	/**
	 * POST /block — save a whole-paragraph translation (HTML kept intact).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_block( WP_REST_Request $req ) {
		$lang       = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$html       = (string) $req->get_param( 'html' );
		$text       = (string) $req->get_param( 'text' );
		$translated = (string) $req->get_param( 'translated' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( $lang === MLOUNTR_Languages::default_code() ) {
			return new WP_Error( 'mlountr_default_lang', __( 'The default language is the source and cannot be translated.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		if ( '' === trim( $text ) ) {
			$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		}

		if ( '' === $text ) {
			return new WP_Error( 'mlountr_no_html', __( 'Missing source HTML.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$translated = self::rehydrate( $html, $translated );

		MLOUNTR_Store::block_put( $lang, $text, $translated );

		return rest_ensure_response(
			array(
				'ok'      => true,
				'lang'    => $lang,
				'tagWarn' => substr_count( $html, '<' ) !== substr_count( $translated, '<' ),
			)
		);
	}

	/**
	 * POST /block-delete — drop one paragraph translation for a language.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_block( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$text = (string) $req->get_param( 'text' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === MLOUNTR_Store::normalize( $text ) ) {
			return new WP_Error( 'mlountr_empty_source', __( 'Empty source string.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response(
			array(
				'ok'      => true,
				'deleted' => MLOUNTR_Store::block_delete( $lang, $text ),
			)
		);
	}

	/**
	 * POST /block-purge — drop every paragraph translation for a language.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function purge_blocks( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response(
			array(
				'ok'      => true,
				'deleted' => MLOUNTR_Store::block_purge( $lang ),
			)
		);
	}

	/**
	 * GET /seo — per-language SEO title / description for a path.
	 *
	 * Open Graph, Twitter cards and JSON-LD are not translated by the free
	 * plugin; this screen only covers <title> and the meta description.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function seo_get( WP_REST_Request $req ) {
		$path = self::clean_path( (string) $req->get_param( 'path' ) );
		$path = '/' . ltrim( $path, '/' );

		$items = array();
		foreach ( MLOUNTR_Languages::codes() as $code ) {
			$row            = MLOUNTR_SEO::row( $path, $code );
			$items[ $code ] = array(
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
			);
		}

		$source = MLOUNTR_SEO::source_meta( $path );

		return rest_ensure_response(
			array(
				'path'   => $path,
				'langs'  => array_values( MLOUNTR_Languages::codes() ),
				'items'  => $items,
				'source' => array(
					'title'       => isset( $source['title'] ) ? (string) $source['title'] : '',
					'description' => isset( $source['description'] ) ? (string) $source['description'] : '',
				),
			)
		);
	}

	/**
	 * POST /seo — save per-language SEO title / description.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function seo_save( WP_REST_Request $req ) {
		$path  = self::clean_path( (string) $req->get_param( 'path' ) );
		$path  = '/' . ltrim( $path, '/' );
		$items = $req->get_param( 'items' );
		$items = is_array( $items ) ? $items : array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$lang = sanitize_text_field( isset( $item['lang'] ) ? (string) $item['lang'] : '' );
			if ( ! self::valid_lang( $lang ) ) {
				continue;
			}
			$title = sanitize_text_field( isset( $item['title'] ) ? (string) $item['title'] : '' );
			$desc  = sanitize_textarea_field( isset( $item['description'] ) ? (string) $item['description'] : '' );
			MLOUNTR_SEO::save( $path, $lang, $title, $desc );
		}

		return rest_ensure_response(
			array(
				'ok'    => true,
				'items' => MLOUNTR_SEO::all( $path ),
			)
		);
	}

	/**
	 * POST /seo-auto — machine translate the source SEO title / description.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function seo_auto( WP_REST_Request $req ) {
		$path  = self::clean_path( (string) $req->get_param( 'path' ) );
		$path  = '/' . ltrim( $path, '/' );
		$langs = $req->get_param( 'langs' );
		$langs = is_array( $langs ) ? $langs : array();

		$source = MLOUNTR_SEO::source_meta( $path );
		$title  = isset( $source['title'] ) ? trim( (string) $source['title'] ) : '';
		$desc   = isset( $source['description'] ) ? trim( (string) $source['description'] ) : '';
		$texts  = array();
		if ( '' !== $title ) {
			$texts[] = $title;
		}
		if ( '' !== $desc ) {
			$texts[] = $desc;
		}

		if ( ! $texts ) {
			return new WP_Error( 'mlountr_seo_empty', __( 'No source title or description found for this page.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$out = array();
		foreach ( $langs as $lang ) {
			$lang = sanitize_text_field( (string) $lang );
			if ( ! self::valid_lang( $lang ) ) {
				continue;
			}
			$map = self::provider_translate( $texts, $lang );
			if ( ! $map ) {
				return new WP_Error(
					'mlountr_failed',
					self::$last_error ? self::$last_error : __( 'Translation failed.', 'mloun-translate' ),
					array( 'status' => 400 )
				);
			}
			$t = ( '' !== $title && isset( $map[ $title ] ) ) ? (string) $map[ $title ] : '';
			$d = ( '' !== $desc && isset( $map[ $desc ] ) ) ? (string) $map[ $desc ] : '';
			MLOUNTR_SEO::save( $path, $lang, $t, $d );
			$out[ $lang ] = array(
				'title'       => $t,
				'description' => $d,
			);
		}

		return rest_ensure_response(
			array(
				'ok'    => true,
				'items' => $out,
			)
		);
	}

	/**
	 * POST /block-translate — machine translate a whole paragraph, tags preserved.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function translate_block( WP_REST_Request $req ) {
		$lang = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$html = (string) $req->get_param( 'html' );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}
		if ( '' === trim( $html ) ) {
			return new WP_Error( 'mlountr_no_html', __( 'Missing source HTML.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		// Google / DeepL keep markup natively (format=html / tag_handling=html).
		// Chat-style providers drop it, so their
		// tags are swapped for %%N%% placeholders first.
		$provider = (string) MLOUNTR_Languages::get( 'auto_provider' );
		$native   = in_array( $provider, array( 'google', 'deepl' ), true );

		if ( $native ) {
			$payload = $html;
			$tags    = array();
		} else {
			list( $payload, $tags ) = self::tokenize_tags( $html );
		}

		$map = self::provider_translate( array( $payload ), $lang );
		if ( ! $map ) {
			return new WP_Error(
				'mlountr_failed',
				self::$last_error ? self::$last_error : __( 'Translation failed.', 'mloun-translate' ),
				array( 'status' => 400 )
			);
		}

		$out = (string) reset( $map );
		if ( '' === $out ) {
			return new WP_Error( 'mlountr_empty', __( 'Empty translation.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		// Some providers drop the markup; keep at least the outer tag so the
		// page structure survives a save.
		if ( $tags ) {
			$out = self::restore_tags( $out, $tags );
		}

		if ( false === strpos( $out, '<' ) ) {
			$out = self::rehydrate( $html, $out );
		}

		return rest_ensure_response(
			array(
				'ok'      => true,
				'html'    => $out,
				'tagWarn' => substr_count( $html, '<' ) !== substr_count( $out, '<' ),
			)
		);
	}

	/**
	 * POST /cleanup — delete untranslated rows that will never be shown.
	 *
	 * scope=gettext : theme/plugin UI strings (language packs handle those)
	 * scope=long    : over-long blobs (block markup, demo copy)
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cleanup( WP_REST_Request $req ) {
		$lang  = sanitize_text_field( (string) $req->get_param( 'lang' ) );
		$scope = sanitize_key( (string) $req->get_param( 'scope' ) );

		if ( ! self::valid_lang( $lang ) ) {
			return new WP_Error( 'mlountr_bad_lang', __( 'Unknown language.', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		$deleted = MLOUNTR_Store::cleanup( $lang, $scope );

		return rest_ensure_response(
			array(
				'ok'      => true,
				'deleted' => $deleted,
				'counts'  => MLOUNTR_Store::cleanup_counts( $lang ),
			)
		);
	}

	/**
	 * Connection test for the settings screen.
	 *
	 * @param string $text Sample text.
	 * @param string $lang Target language.
	 * @return array|WP_Error
	 */
	public static function test_translate( $text, $lang ) {
		$map = self::provider_translate( array( $text ), $lang );

		if ( ! is_array( $map ) || ! $map ) {
			$message = self::$last_error ? self::$last_error : __( 'The provider returned nothing.', 'mloun-translate' );
			return new WP_Error( 'mlountr_test_failed', $message );
		}

		return $map;
	}

	/**
	 * Machine-translate a batch of strings.
	 *
	 * Public API for add-ons (PRO). Same provider, same quota, same
	 * sanitising as the admin screens.
	 *
	 * @param string[] $texts Texts.
	 * @param string   $lang  Target language code.
	 * @return array<string,string> Source => translated.
	 */
	public static function translate_texts( array $texts, $lang ) {
		if ( ! $texts ) {
			return array();
		}
		return self::provider_translate( $texts, $lang );
	}

	/**
	 * Last provider error, if any.
	 *
	 * @return string
	 */
	public static function last_error() {
		return (string) self::$last_error;
	}

	/**
	 * Dispatch to the configured provider.
	 *
	 * @param string[] $texts Texts.
	 * @param string   $lang  Target language.
	 * @return array<string,string>
	 */
	/**
	 * Glossary terms ordered longest first, so a short term cannot eat a
	 * longer one that contains it.
	 *
	 * @param array $terms source => target.
	 * @return array
	 */
	private static function ordered_terms( array $terms ) {
		$keys = array_keys( $terms );
		usort(
			$keys,
			function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);
		$out = array();
		foreach ( $keys as $k ) {
			$out[ (string) $k ] = (string) $terms[ $k ];
		}
		return $out;
	}

	/**
	 * Replace glossary terms with stable tokens before calling the provider.
	 *
	 * @param string $text  Text.
	 * @param array  $terms source => target.
	 * @param array  $used  Token => target.
	 * @return string
	 */
	private static function protect_terms( $text, array $terms, array &$used ) {
		$i = 0;
		foreach ( self::ordered_terms( $terms ) as $src => $tgt ) {
			$token = '[[MT' . $i . ']]';
			if ( '' !== $src && false !== stripos( $text, $src ) ) {
				$text         = str_ireplace( $src, $token, $text );
				$used[ $token ] = $tgt;
			}
			$i++;
		}
		return $text;
	}

	/**
	 * Put the configured glossary target back where a token was translated.
	 *
	 * @param string $text  Translated text.
	 * @param array  $terms source => target.
	 * @return string
	 */
	private static function restore_terms( $text, array $terms ) {
		if ( '' === (string) $text || ! $terms ) {
			return $text;
		}
		// Token index => locked target, in the exact order protect_terms used.
		$targets = array_values( self::ordered_terms( $terms ) );
		// Providers sometimes mangle the [[MTn]] token: a bracket pair goes
		// missing ("[MT3]"), spaces appear inside, case changes. Accept 1–2
		// brackets and arbitrary inner whitespace so the locked target still
		// lands back in the text instead of leaking onto the page.
		return preg_replace_callback(
			'/\[\[?\s*MT\s*(\d+)\s*\]?\]/i',
			function ( $m ) use ( $targets ) {
				$i = (int) $m[1];
				return isset( $targets[ $i ] ) ? $targets[ $i ] : $m[0];
			},
			(string) $text
		);
	}

	private static function provider_translate( array $texts, $lang ) {
		// Locked glossary terms inside longer sentences: swap them for tokens so
		// the provider cannot translate them, then restore the configured target.
		$terms = (array) apply_filters( 'mlountr_locked_terms', array(), $lang );
		if ( $terms ) {
			$sent = array();
			$used = array();
			foreach ( $texts as $t ) {
				$sent[] = self::protect_terms( (string) $t, $terms, $used );
			}
			if ( $sent !== $texts ) {
				$out = self::provider_translate( $sent, $lang );
				if ( ! is_array( $out ) ) {
					return $out;
				}
				$map = array();
				foreach ( $texts as $i => $orig ) {
					$key = isset( $sent[ $i ] ) ? $sent[ $i ] : $orig;
					if ( isset( $out[ $key ] ) ) {
						$value = self::restore_terms( (string) $out[ $key ], $terms );
						// Defense in depth: never persist a translation that still
						// carries an MT token (provider-invented index, exotic
						// mangling). Leave it pending so it lands in Untranslated
						// instead of leaking "[MT3]" onto the site.
						if ( preg_match( '/\[{1,2}\s*MT\s*\d+/i', $value ) ) {
							continue;
						}
						$map[ (string) $orig ] = $value;
					}
				}
				return $map;
			}
		}
		// Locked glossary terms (PRO) come back verbatim and are never sent to
		// the provider; only the remaining strings cost a request.
		$locked = (array) apply_filters( 'mlountr_protected_translations', array(), $texts, $lang );
		if ( $locked ) {
			$free = array();
			foreach ( $texts as $t ) {
				if ( ! isset( $locked[ $t ] ) ) {
					$free[] = $t;
				}
			}
			if ( ! $free ) {
				return $locked;
			}
			$map = self::provider_translate( $free, $lang );
			if ( is_array( $map ) ) {
				foreach ( $texts as $t ) {
					if ( isset( $locked[ $t ] ) && ! isset( $map[ $t ] ) ) {
						$map[ $t ] = $locked[ $t ];
					}
				}
			}
			return $map;
		}
		$provider          = (string) apply_filters( 'mlountr_provider', MLOUNTR_Languages::get( 'auto_provider' ), $lang );
		self::$last_error  = '';

		// Daily character budget — a runaway batch must never become a huge bill.
		$budget = self::quota_left();
		if ( $budget <= 0 ) {
			self::$last_error = __( 'Daily translation quota used up (adjust it in Settings → Auto translation).', 'mloun-translate' );
			return array();
		}

		$selected = array();
		$used     = 0;
		foreach ( $texts as $text ) {
			$len = mb_strlen( (string) $text );
			if ( $used + $len > $budget ) {
				break;
			}
			$selected[] = $text;
			$used      += $len;
		}

		if ( ! $selected ) {
			self::$last_error = __( 'Not enough quota left today for the next string.', 'mloun-translate' );
			return array();
		}
		$texts = $selected;

		/**
		 * Filter the translation result.
		 *
		 * @param array|null $result Map of source => translation.
		 * @param string[]   $texts  Texts.
		 * @param string     $lang   Target language.
		 */
		$custom = apply_filters( 'mlountr_auto_translate', null, $texts, $lang );
		if ( is_array( $custom ) ) {
			self::add_chars( self::sum_chars( array_keys( $custom ) ) );
			return $custom;
		}

		/**
		 * Ordered list of providers to try for this batch.
		 *
		 * The first entry is the provider chosen in the settings screen; PRO
		 * appends its backup providers here (failover).
		 *
		 * @param string[] $chain Providers, most preferred first.
		 * @param string   $lang  Target language.
		 * @param string[] $texts Texts of this batch.
		 */
		$chain = (array) apply_filters( 'mlountr_provider_chain', array( $provider ), $lang, $texts );
		$chain = array_values( array_filter( array_map( 'strval', $chain ) ) );
		if ( ! $chain ) {
			$chain = array( $provider );
		}
		$retries = max( 0, min( 3, (int) apply_filters( 'mlountr_provider_retries', 0, $lang ) ) );
		$backoff = max( 0, min( 5000, (int) apply_filters( 'mlountr_provider_backoff_ms', 400, $lang ) ) );

		$errors = array();
		foreach ( $chain as $prov ) {
			if ( MLOUNTR_Languages::is_locked_provider( $prov ) ) {
				$errors[] = __( 'This provider is not available. Choose DeepL, Google Translate or DeepSeek.', 'mloun-translate' );
				continue;
			}
			$try      = 0;
			$attempts = 1 + $retries;
			while ( $try < $attempts ) {
				self::$last_error = '';
				$result           = self::provider_call( $prov, $texts, $lang );
				if ( $result ) {
					self::add_chars( self::sum_chars( array_keys( $result ) ) );
					/**
					 * Fires after one provider answered a batch.
					 *
					 * @param string $prov  Provider code.
					 * @param string $lang  Target language.
					 * @param bool   $ok    Whether the call returned translations.
					 * @param string $error Error message (empty on success).
					 * @param int    $try   Attempt number, starting at 1.
					 */
					do_action( 'mlountr_provider_result', $prov, $lang, true, '', $try + 1 );
					return $result;
				}
				$err = (string) self::$last_error;
				if ( '' === $err ) {
					$err = __( 'Unknown provider error.', 'mloun-translate' );
				}
				$errors[] = $err;
				do_action( 'mlountr_provider_result', $prov, $lang, false, $err, $try + 1 );
				$try++;
				if ( $try < $attempts && self::retryable_error( $err ) ) {
					if ( $backoff > 0 ) {
						usleep( (int) ( $backoff * 1000 * $try ) );
					}
					continue;
				}
				break;
			}
		}

		self::$last_error = $errors ? (string) end( $errors ) : '';
		return array();
	}

	/**
	 * Call one provider once.
	 *
	 * @param string   $provider Provider code.
	 * @param string[] $texts    Texts.
	 * @param string   $lang     Target language.
	 * @return array
	 */
	private static function provider_call( $provider, array $texts, $lang ) {
		if ( 'deepl' === $provider ) {
			return self::deepl( $texts, $lang );
		}
		if ( 'google' === $provider ) {
			return self::google( $texts, $lang );
		}
		if ( 'deepseek' === $provider ) {
			return self::chat_compat( $provider, $texts, $lang );
		}
		// Providers registered through mlountr_compat_providers (PRO AI:
		// OpenAI, Claude, Qwen, GLM …) all speak /chat/completions.
		$conf = self::compat_conf( $provider );
		return $conf ? self::chat_compat( $provider, $texts, $lang ) : array();
	}

	/**
	 * Whether an error is worth retrying on the same provider.
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private static function retryable_error( $message ) {
		$message = strtolower( (string) $message );
		if ( preg_match( '/\b(429|500|502|503|504)\b/', $message ) ) {
			return true;
		}
		foreach ( array( 'timed out', 'timeout', 'curl error', 'cURL error', 'rate limit', 'too many requests', 'temporarily', 'overloaded', 'try again', 'connection reset' ) as $needle ) {
			if ( false !== strpos( $message, strtolower( $needle ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Total characters of a list of strings.
	 *
	 * @param array $texts Texts.
	 * @return int
	 */
	private static function sum_chars( array $texts ) {
		$n = 0;
		foreach ( $texts as $text ) {
			$n += mb_strlen( (string) $text );
		}
		return $n;
	}

	/**
	 * Characters already spent today.
	 *
	 * @return int
	 */
	public static function chars_today() {
		// Site-local day, same key basis the PRO dashboard reads back.
		return (int) get_option( 'mlountr_chars_' . current_time( 'Y-m-d' ), 0 );
	}

	/**
	 * Remaining characters in today's budget (PHP_INT_MAX when unlimited).
	 *
	 * @return int
	 */
	private static function quota_left() {
		$limit = (int) MLOUNTR_Languages::get( 'daily_char_limit' );
		if ( $limit <= 0 ) {
			return PHP_INT_MAX;
		}
		return max( 0, $limit - self::chars_today() );
	}

	/**
	 * Record usage for today.
	 *
	 * @param int $n Characters.
	 */
	private static function add_chars( $n ) {
		$n = (int) $n;
		if ( $n <= 0 ) {
			return;
		}
		$key = 'mlountr_chars_' . current_time( 'Y-m-d' ); // Site-local day: the budget tab, the interface badge and PRO all read this key.
		update_option( $key, (int) get_option( $key, 0 ) + $n, false );
	}

	/**
	 * DeepL.
	 *
	 * @param string[] $texts Texts.
	 * @param string   $lang  Target.
	 * @return array
	 */
	private static function deepl( array $texts, $lang ) {
		$key = trim( (string) MLOUNTR_Languages::get( 'deepl_key' ) );
		if ( '' === $key ) {
			return array();
		}
		// DeepL free keys end with ":fx" (older ones start with "fx:"). Wrong
		// endpoint detection is the #1 cause of 403 on DeepL.
		$is_free  = ( 0 === strpos( $key, 'fx:' ) ) || ( ':fx' === substr( $key, -3 ) );
		$endpoint = $is_free ? 'https://api-free.deepl.com/v2/translate' : 'https://api.deepl.com/v2/translate';
		if ( 0 === strpos( $key, 'fx:' ) ) {
			$key = substr( $key, 3 );
		}
		$target = strtoupper( substr( $lang, 0, 2 ) );

		$body = array(
			'auth_key'   => $key,
			'target_lang' => $target,
		);
		if ( false !== strpos( implode( '', $texts ), '<' ) ) {
			$body['tag_handling'] = 'html';
		}
		foreach ( $texts as $t ) {
			$body['text'][] = $t;
		}

		$res = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'DeepL-Auth-Key ' . $key,
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $res ) ) {
			self::$last_error = 'DeepL: ' . $res->get_error_message();
			return array();
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );

		if ( 200 !== $code ) {
			$msg = isset( $data['message'] ) ? (string) $data['message'] : trim( wp_strip_all_tags( substr( $raw, 0, 180 ) ) );
			if ( 403 === $code ) {
				$msg .= ' (free keys start with fx: and must use api-free.deepl.com; api.deepl.com needs a Pro key)';
			} elseif ( 456 === $code ) {
				$msg .= ' (DeepL quota exceeded)';
			} elseif ( 429 === $code ) {
				$msg .= ' (rate limited, try again later)';
			}
			self::$last_error = 'DeepL: HTTP ' . $code . ' ' . $msg;
			return array();
		}

		if ( empty( $data['translations'] ) ) {
			self::$last_error = 'DeepL: response has no translations';
			return array();
		}

		$map = array();
		foreach ( $data['translations'] as $i => $row ) {
			if ( isset( $texts[ $i ], $row['text'] ) ) {
				$map[ $texts[ $i ] ] = $row['text'];
			}
		}
		return $map;
	}

	/**
	 * Google (public endpoint, no key).
	 *
	 * @param string[] $texts Texts.
	 * @param string   $lang  Target.
	 * @return array
	 */
	private static function google( array $texts, $lang ) {
		$key = trim( (string) MLOUNTR_Languages::get( 'google_key' ) );

		// Cloud Translation API v2 (paid key) — one request per 50 strings.
		if ( '' !== $key ) {
			$map = array();
			foreach ( array_chunk( $texts, 50 ) as $chunk ) {
				$res = wp_remote_post(
					'https://translation.googleapis.com/language/translate/v2?key=' . rawurlencode( $key ),
					array(
						'timeout' => 40,
						'headers' => array(
						'Content-Type' => 'application/json',
						'Referer'      => home_url( '/' ),
						'Origin'       => home_url( '/' ),
					),
						'body'    => wp_json_encode(
							array(
								'q'      => array_values( $chunk ),
								'target' => self::google_code( $lang ),
								'format' => ( false !== strpos( implode( '', $chunk ), '<' ) ) ? 'html' : 'text',
							)
						),
					)
				);
				if ( is_wp_error( $res ) ) {
					self::$last_error = $res->get_error_message();
					continue;
				}
				$body = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( isset( $body['error']['message'] ) ) {
					$msg = (string) $body['error']['message'];
					self::$last_error = 'Google: ' . $msg;
					continue;
				}
				if ( empty( $body['data']['translations'] ) || ! is_array( $body['data']['translations'] ) ) {
					self::$last_error = __( 'Google: no translations in the response', 'mloun-translate' );
					continue;
				}
				foreach ( $body['data']['translations'] as $i => $row ) {
					if ( isset( $chunk[ $i ], $row['translatedText'] ) ) {
						$map[ $chunk[ $i ] ] = html_entity_decode( (string) $row['translatedText'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}
			}
			return $map;
		}

		// Fallback: public endpoint, no key, one string per request.
		$map = array();
		foreach ( array_chunk( $texts, 10 ) as $chunk ) {
			foreach ( $chunk as $text ) {
				$url = add_query_arg(
					array(
						'client' => 'gtx',
						'sl'     => 'auto',
						'tl'     => self::google_code( $lang ),
						'dt'     => 't',
						'q'      => rawurlencode( $text ),
					),
					'https://translate.googleapis.com/translate_a/single'
				);
				$res = wp_remote_get( $url, array( 'timeout' => 15 ) );
				if ( is_wp_error( $res ) ) {
					continue;
				}
				$data = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( ! is_array( $data ) || empty( $data[0] ) ) {
					continue;
				}
				$out = '';
				foreach ( (array) $data[0] as $piece ) {
					if ( isset( $piece[0] ) ) {
						$out .= $piece[0];
					}
				}
				if ( '' !== trim( $out ) ) {
					$map[ $text ] = $out;
				}
			}
		}
		return $map;
	}

	/**
	 * Google language code for one of our codes.
	 *
	 * @param string $lang Code.
	 * @return string
	 */
	private static function google_code( $lang ) {
		$map = array(
			'zh'    => 'zh-CN',
			'zh-tw' => 'zh-TW',
			'pt-br' => 'pt-BR',
		);
		return isset( $map[ $lang ] ) ? $map[ $lang ] : substr( $lang, 0, 2 );
	}

	/**
	 * DeepSeek (OpenAI-compatible chat completions).
	 *
	 * @param string[] $texts Texts.
	 * @param string   $lang  Target.
	 * @return array
	 */
	/**
	 * Stable per-site session id (some gateways require one for routing).
	 *
	 * @return string
	 */
		/**
	 * Configuration for every OpenAI-compatible provider.
	 *
	 * @param string $which Provider key.
	 * @return array
	 */
	private static function compat_conf( $which ) {
		$conf = array(
			'deepseek' => array(
				'base'    => 'https://api.deepseek.com',
				'key'     => 'deepseek_key',
				'model'   => 'deepseek_model',
				'default' => 'deepseek-chat',
				'label'   => 'DeepSeek',
			),
		);

		/**
		 * Filters the OpenAI-compatible provider table.
		 *
		 * PRO registers its AI providers here (OpenAI, Claude, Qwen, GLM …)
		 * without touching this file. The free build ships DeepSeek only.
		 *
		 * @param array $conf Provider configs keyed by provider code.
		 */
		$conf = (array) apply_filters( 'mlountr_compat_providers', $conf );

		if ( ! isset( $conf[ $which ] ) || ! is_array( $conf[ $which ] ) ) {
			return array();
		}

		return $conf[ $which ];
	}

	/**
	 * Translate through any OpenAI-compatible /chat/completions endpoint.
	 *
	 * Used for DeepSeek.
	 *
	 * @param string $which Provider key.
	 * @param array  $texts Texts.
	 * @param string $lang  Target language.
	 * @return array
	 */
	private static function chat_compat( $which, array $texts, $lang ) {
		$conf = self::compat_conf( $which );
		if ( ! $conf ) {
			return array();
		}

		$key = trim( (string) MLOUNTR_Languages::get( $conf['key'] ) );
		if ( '' === $key ) {
			self::$last_error = sprintf( /* translators: %s: provider name */ __( '%s: API key is missing', 'mloun-translate' ), $conf['label'] );
			return array();
		}

		$model = trim( (string) MLOUNTR_Languages::get( $conf['model'] ) );
		$model = '' !== $model ? $model : $conf['default'];

		$url = rtrim( (string) $conf['base'], '/' ) . '/chat/completions';

		$info   = MLOUNTR_Languages::info( $lang );
		$target = $info['name'] . ' (' . $info['locale'] . ')';

		$system = 'You are a professional website translator. Translate every string into ' . $target . '. '
			. 'Preserve HTML tags, placeholders (%s, %d, {0}, %%1%%), URLs, numbers, brand names and punctuation exactly. '
			. 'Never merge or split items. Reply with ONLY a JSON array of translated strings, same length and order as the input, no markdown, no explanations.';
		/**
		 * Filters the system prompt of chat-style providers.
		 *
		 * PRO appends glossary terms and tone rules here.
		 *
		 * @param string $system System prompt.
		 * @param string $lang   Target language code.
		 */
		$system = (string) apply_filters( 'mlountr_translation_prompt', $system, $lang );

		$map = array();

		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $key,
		);

		/**
		 * Filters the HTTP headers sent to a chat-style provider.
		 *
		 * PRO adds its user agent and the OpenCode routing session here.
		 *
		 * @param array  $headers Headers.
		 * @param string $which   Provider code.
		 * @param string $lang    Target language.
		 */
		$headers = (array) apply_filters( 'mlountr_provider_headers', $headers, $which, $lang );

		foreach ( array_chunk( $texts, 20 ) as $chunk ) {
			$res = wp_remote_post(
				$url,
				array(
					'timeout' => 90,
					'headers' => $headers,
					'body'    => wp_json_encode(
						array(
							'model'       => $model,
							// Some endpoints (e.g. Kimi for Coding) reject a 0
							// temperature: allow a provider to pin its own value.
							'temperature' => isset( $conf['temperature'] ) ? (float) $conf['temperature'] : 0,
							'messages'    => array(
								array(
									'role'    => 'system',
									'content' => $system,
								),
								array(
									'role'    => 'user',
									'content' => wp_json_encode( array_values( $chunk ), JSON_UNESCAPED_UNICODE ),
								),
							),
						)
					),
				)
			);

			if ( is_wp_error( $res ) ) {
				self::$last_error = $conf['label'] . ': ' . $res->get_error_message();
				continue;
			}

			$data = json_decode( wp_remote_retrieve_body( $res ), true );

			if ( isset( $data['error']['message'] ) ) {
				$msg = (string) $data['error']['message'];
				self::$last_error = $conf['label'] . ': ' . $msg;
				continue;
			}

			$content = isset( $data['choices'][0]['message']['content'] ) ? (string) $data['choices'][0]['message']['content'] : '';
			if ( '' === trim( $content ) ) {
				self::$last_error = sprintf( /* translators: %s: provider name */ __( '%s: empty response', 'mloun-translate' ), $conf['label'] );
				continue;
			}

			$parsed = self::parse_json_array( $content );
			if ( ! $parsed ) {
				self::$last_error = sprintf( /* translators: %s: provider name */ __( '%s: the response is not a JSON array', 'mloun-translate' ), $conf['label'] );
				continue;
			}

			foreach ( $chunk as $i => $source ) {
				if ( isset( $parsed[ $i ] ) && is_string( $parsed[ $i ] ) && '' !== trim( $parsed[ $i ] ) ) {
					$map[ $source ] = $parsed[ $i ];
				}
			}
		}

		return $map;
	}

	/**
	 * Extract a JSON array from an LLM reply (tolerates code fences / prose).
	 *
	 * @param string $content Raw reply.
	 * @return array
	 */
	private static function parse_json_array( $content ) {
		$content = trim( (string) $content );
		$content = preg_replace( '/^```(?:json)?\s*/i', '', $content );
		$content = preg_replace( '/\s*```$/', '', (string) $content );

		$data = json_decode( (string) $content, true );
		if ( is_array( $data ) ) {
			return array_values( $data );
		}

		if ( preg_match( '/\[.*\]/s', (string) $content, $m ) ) {
			$data = json_decode( $m[0], true );
			if ( is_array( $data ) ) {
				return array_values( $data );
			}
		}

		return array();
	}

	/**
	 * Translations of one source string across all languages (used by the ALT editor).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function alt_map_route( WP_REST_Request $req ) {
		$source = (string) $req->get_param( 'source' );
		if ( '' === trim( $source ) ) {
			return rest_ensure_response( array() );
		}
		return rest_ensure_response( MLOUNTR_Store::by_source( $source ) );
	}

	/**
	 * URLs for the requested content types.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function scan_urls( WP_REST_Request $req ) {
		$types = (array) $req->get_param( 'types' );
		$types = array_map( 'sanitize_key', $types );
		// Scanning from the default language tab used to crawl English pages,
		// where the translator never runs and nothing is collected.
		$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
		if ( '' === $lang || $lang === MLOUNTR_Languages::default_code() ) {
			$lang = (string) ( MLOUNTR_Languages::targets()[0] ?? '' );
		}
		$list  = (array) MLOUNTR_Scan::urls( $types, 200 );
		foreach ( $list as $mt_i => $mt_item ) {
			if ( is_array( $mt_item ) && isset( $mt_item['url'] ) ) {
				$list[ $mt_i ]['url'] = MLOUNTR_Scan::strip_prefix( $mt_item['url'] );
			}
		}
		MLOUNTR_Scan::start_token();
		$mt_tok = (string) get_transient( 'mlountr_scan_token' );
		if ( '' !== $mt_tok ) {
			foreach ( $list as $mt_i => $mt_item ) {
				if ( is_array( $mt_item ) && ! empty( $mt_item['url'] ) ) {
					$list[ $mt_i ]['url'] = add_query_arg( 'mlountr_scan', $mt_tok, $mt_item['url'] );
				}
			}
		}

		return rest_ensure_response(
			array(
				'total' => count( $list ),
				'lang'  => $lang,
				'items' => $list,
			)
		);
	}

	/**
	 * Visit one URL and return how many strings were collected.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	/**
	 * Delete every string of one domain, in every language.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function purge_domain( WP_REST_Request $req ) {
		global $wpdb;

		$group = sanitize_text_field( (string) $req->get_param( 'group' ) );
		if ( '' === $group ) {
			return rest_ensure_response( array( 'ok' => false ) );
		}

		$tt     = MLOUNTR_Store::translations_table();
		$st     = MLOUNTR_Store::strings_table();
		$ctxs   = array( 'plugin:' . $group, 'theme:' . $group, 'gettext:' . $group );
		$in     = implode( ',', array_fill( 0, count( $ctxs ), '%s' ) );
		$deleted = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				"DELETE FROM {$tt} WHERE string_id IN (SELECT id FROM {$st} WHERE context IN ( {$in} ))", // phpcs:ignore WordPress.DB.PreparedSQL
				$ctxs
			)
		);
		MLOUNTR_Store::gc_strings_public();

		foreach ( MLOUNTR_Languages::codes() as $lang ) {
			if ( class_exists( 'MLOUNTR_Cache' ) ) {
				MLOUNTR_Cache::mark_dirty( $lang );
				MLOUNTR_Cache::build( $lang );
			}
		}

		return rest_ensure_response(
			array(
				'ok'      => true,
				'group'   => $group,
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * Toggle a domain's front-end scope.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function save_scope( WP_REST_Request $req ) {
		$group = sanitize_text_field( (string) $req->get_param( 'group' ) );
		$front = (bool) $req->get_param( 'front' );
		if ( '' === $group ) {
			return rest_ensure_response( array( 'ok' => false ) );
		}
		$list = array_map( 'strtolower', (array) MLOUNTR_Cache::admin_only() );
		if ( $front ) {
			$list = array_values( array_diff( $list, array( strtolower( $group ) ) ) );
		} elseif ( ! in_array( strtolower( $group ), $list, true ) ) {
			$list[] = strtolower( $group );
		}
		MLOUNTR_Cache::set_admin_only( $list );
		return rest_ensure_response(
			array(
				'ok'    => true,
				'group' => $group,
				'front' => $front,
				'list'  => $list,
			)
		);
	}

	/**
	 * Export every domain of a language as .mo files.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function export_mo( WP_REST_Request $req ) {
		$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
		if ( '' === $lang ) {
			return rest_ensure_response( array( 'ok' => false ) );
		}
		$res = MLOUNTR_Cache::export_mo( $lang );
		$sum = 0;
		foreach ( (array) $res as $r ) {
			$sum += (int) $r['entries'];
		}
		update_option( 'mlountr_mo_result', array( 'ts' => time(), 'lang' => $lang, 'files' => $res ), false );
		return rest_ensure_response(
			array(
				'ok'      => true,
				'files'   => count( (array) $res ),
				'entries' => $sum,
				'dir'     => 'wp-content/uploads/mloun-translate/mo/',
			)
		);
	}

	public static function scan_visit( WP_REST_Request $req ) {
		$url  = esc_url_raw( (string) $req->get_param( 'url' ) );
		$type = sanitize_key( (string) $req->get_param( 'type' ) );
		if ( '' === $url ) {
			return new WP_Error( 'mlountr_no_url', __( 'Missing parameter', 'mloun-translate' ), array( 'status' => 400 ) );
		}

		// Only this site may be scanned: the endpoint exists to warm our own
		// pages, and an open URL fetcher would allow probing internal hosts.
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$home_alt = ( 0 === strpos( $home, 'www.' ) ) ? substr( $home, 4 ) : 'www.' . $home;
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ( $host !== $home && $host !== $home_alt ) ) {
			return new WP_Error( 'mlountr_bad_url', __( 'Only URLs on this site can be scanned.', 'mloun-translate' ), array( 'status' => 403 ) );
		}
		$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
		if ( '' === $lang || $lang === MLOUNTR_Languages::default_code() ) {
			$lang = (string) ( MLOUNTR_Languages::targets()[0] ?? '' );
		}
		$found = MLOUNTR_Scan::visit( $url, $type, $lang );

		return rest_ensure_response(
			array(
				'found' => (int) $found,
				'dbg'   => MLOUNTR_Scan::$last_dbg,
				'total' => MLOUNTR_Scan::count_total(),
			)
		);
	}

	/**
	 * Import theme or plugin catalogue strings.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function import_catalog( WP_REST_Request $req ) {
		$kind = sanitize_key( (string) $req->get_param( 'kind' ) );
		$kind = in_array( $kind, array( 'theme', 'plugin' ), true ) ? $kind : 'theme';
		return rest_ensure_response( MLOUNTR_Scan::import_catalogs( $kind ) );
	}

	/**
	 * Compare loading the compiled file against querying the database.
	 *
	 * @return array
	 */
	private static function bench_dict() {
		global $wpdb;
		$lang = MLOUNTR_Languages::default_code() === 'zh' ? 'zh' : ( MLOUNTR_Languages::codes() ? MLOUNTR_Languages::codes()[0] : 'zh' );
		$lang = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : $lang; // phpcs:ignore WordPress.Security.NonceVerification

		$t0      = microtime( true );
		$file    = MLOUNTR_Cache::load_group( $lang, 'content' );
		$file_ms = round( ( microtime( true ) - $t0 ) * 1000, 2 );
		$full_ms = 0;
		foreach ( array_keys( (array) ( MLOUNTR_Cache::manifest( $lang )['groups'] ?? array() ) ) as $mt_g ) {
			$t_f     = microtime( true );
			MLOUNTR_Cache::load_group( $lang, $mt_g );
			$full_ms += ( microtime( true ) - $t_f ) * 1000;
		}
		$full_ms = round( $full_ms, 2 );

		$table = MLOUNTR_Store::table();
		$t1    = microtime( true );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT hash, translated FROM {$table}
				 WHERE lang = %s AND context <> 'block' AND translated IS NOT NULL AND translated <> ''
				 LIMIT 50000", // phpcs:ignore WordPress.DB.PreparedSQL
				$lang
			),
			ARRAY_A
		);
		$map = array();
		foreach ( (array) $rows as $r ) {
			$map[ $r['hash'] ] = (string) $r['translated'];
		}
		$db_ms = round( ( microtime( true ) - $t1 ) * 1000, 2 );

		return array(
			'lang'      => $lang,
			'file'      => array( 'ms' => $file_ms, 'entries' => is_array( $file ) ? count( $file ) : 0, 'scope' => 'content group only' ),
			'all_groups' => array( 'ms' => $full_ms ),
			'db'        => array( 'ms' => $db_ms, 'entries' => count( $map ) ),
			'speedup'   => ( $file_ms > 0 && $db_ms > 0 ) ? round( $db_ms / max( $file_ms, 0.01 ), 1 ) : null,
		);
	}
}
