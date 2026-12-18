<?php
/**
 * Compiled dictionary cache: one PHP file per language **and per text domain**.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Builds and reads wp-content/uploads/mlountr-translate/dict-{lang}-{group}.json.
 */
class MLOUNTR_Cache {

	/**
	 * Languages written to during this request.
	 *
	 * @var array
	 */
	public static $touched = array();

	/**
	 * Quote a value for the generated PHP dictionary file.
	 *
	 * @param string $s Raw value.
	 * @return string
	 */
	private static function php_str( $s ) {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s ) . "'";
	}

	/**
	 * Directory holding the compiled files.
	 *
	 * @return string
	 */
	public static function dir() {
		$up = wp_get_upload_dir();
		return trailingslashit( $up['basedir'] ) . 'mloun-translate';
	}

	/**
	 * File path. Without $group the legacy single-file path is returned.
	 *
	 * @param string      $lang  Language code.
	 * @param string|null $group Group name.
	 * @return string
	 */
	public static function path( $lang, $group = null ) {
		$lang = preg_replace( '/[^a-z0-9_-]/i', '', (string) $lang );
		$salt = self::salt();
		if ( null === $group ) {
			return self::dir() . '/dict-' . $lang . '-' . $salt . '.json';
		}
		$group = preg_replace( '/[^a-z0-9_.*-]/i', '', (string) $group );
		return self::dir() . '/dict-' . $lang . '-' . $salt . '-' . $group . '.json';
	}

	/**
	 * Per-site random suffix so cached translations are not guessable by URL.
	 *
	 * @return string
	 */
	public static function salt() {
		$salt = (string) get_option( 'mlountr_cache_salt', '' );
		if ( ! preg_match( '/^[A-Za-z0-9]{8,32}$/', $salt ) ) {
			$salt = wp_generate_password( 12, false, false );
			update_option( 'mlountr_cache_salt', $salt, false );
		}
		return $salt;
	}

	/**
	 * Directory holding the compiled language packs.
	 *
	 * @return string
	 */
	public static function mo_dir() {
		return self::dir() . '/mo-' . self::salt();
	}

	/**
	 * Move packs written by older builds into the salted layout, once.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( 'v2' === (string) get_option( 'mlountr_cache_layout', '' ) ) {
			return;
		}
		$up  = wp_get_upload_dir();
		$old = trailingslashit( $up['basedir'] ) . 'mloun-translate/mo';
		$new = self::mo_dir();
		if ( is_dir( $old ) && ! is_dir( $new ) ) {
			wp_mkdir_p( dirname( $new ) );
			@rename( $old, $new ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename
		}
		self::protect_dir();
		update_option( 'mlountr_cache_layout', 'v2', false );
	}

	/**
	 * Deny direct web access to the cache directory (Apache + IIS).
	 *
	 * Nginx ignores .htaccess, which is why file names carry a random salt.
	 *
	 * @return void
	 */
	private static function protect_dir() {
		$dir = self::dir();

		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, '', LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
			@file_put_contents( $htaccess, $rules, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$webconfig = $dir . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n"
				. "  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n"
				. "    </authorization>\n  </system.webServer>\n</configuration>\n";
			@file_put_contents( $webconfig, $xml, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Bucket a database context belongs to.
	 *
	 * @param string $context Row context.
	 * @return string
	 */
	public static function group_of( $context ) {
		$context = (string) $context;
		if ( '' === $context || 0 === strpos( $context, 'content' ) ) {
			return 'content';
		}
		if ( 0 === strpos( $context, 'plugin:' ) || 0 === strpos( $context, 'theme:' ) || 0 === strpos( $context, 'gettext:' ) ) {
			$slug = substr( $context, strpos( $context, ':' ) + 1 );
			return $slug ? $slug : 'misc';
		}
		// term / attr / title / option / menu / seo:* — page-side data.
		return 'content';
	}

	/**
	 * Load one group file.
	 *
	 * @param string $lang  Language.
	 * @param string $group Group name.
	 * @return array|null
	 */
	public static function load_group( $lang, $group ) {
		$file = self::path( $lang, $group );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$raw  = @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Legacy single-file dictionary (kept as a fallback).
	 *
	 * @param string $lang Language.
	 * @return array|null
	 */
	public static function load( $lang ) {
		$file = self::path( $lang );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$raw  = @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Manifest: language => groups / counts / built time.
	 *
	 * @param string $lang Empty for the whole manifest.
	 * @return array
	 */
	public static function manifest( $lang = '' ) {
		$all = (array) get_option( 'mlountr_dict_manifest', array() );
		if ( '' === $lang ) {
			return $all;
		}
		return isset( $all[ $lang ] ) ? (array) $all[ $lang ] : array();
	}

	/**
	 * Rebuild every group file for one language.
	 *
	 * @param string $lang Language.
	 * @return int Entries written.
	 */
	public static function build( $lang ) {
		global $wpdb;

		if ( get_transient( 'mlountr_dict_lock_' . $lang ) ) {
			return 0;
		}
		set_transient( 'mlountr_dict_lock_' . $lang, 1, 300 );

		$table = MLOUNTR_Store::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT hash, translated, context FROM {$table}
				 WHERE lang = %s AND context <> 'block' AND translated IS NOT NULL AND translated <> ''
				 LIMIT 80000", // phpcs:ignore WordPress.DB.PreparedSQL
				$lang
			),
			ARRAY_A
		);

		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			delete_transient( 'mlountr_dict_lock_' . $lang );
			return 0;
		}
		self::protect_dir();

		$buckets = array();
		foreach ( (array) $rows as $row ) {
			$g = self::group_of( $row['context'] );
			if ( ! isset( $buckets[ $g ] ) ) {
				$buckets[ $g ] = array();
			}
			$buckets[ $g ][ (string) $row['hash'] ] = (string) $row['translated'];
		}

		$counts = array();
		$total  = 0;
		foreach ( $buckets as $group => $entries ) {
			$payload = (string) wp_json_encode( $entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			$tmp = self::path( $lang, $group ) . '.tmp';
			$ok  = @file_put_contents( $tmp, $payload, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false !== $ok && @rename( $tmp, self::path( $lang, $group ) ) ) { // phpcs:ignore
				$counts[ $group ] = count( $entries );
				$total           += count( $entries );
			} else {
				@unlink( $tmp ); // phpcs:ignore
			}
		}

		// Drop group files that no longer exist. Names carry the site salt:
		// dict-{lang}-{salt}-{group}.json — strip it before looking up the group.
		$salt_prefix = self::salt() . '-';
		foreach ( (array) glob( self::path( $lang, '*' ) ) as $file ) {
			if ( ! preg_match( '/^dict-' . preg_quote( $lang, '/' ) . '-(.+)\.json$/', basename( $file ), $m ) ) {
				continue;
			}
			if ( 0 !== strpos( $m[1], $salt_prefix ) ) {
				continue;
			}
			$mt_group = substr( $m[1], strlen( $salt_prefix ) );
			if ( ! isset( $counts[ $mt_group ] ) ) {
				@unlink( $file ); // phpcs:ignore
			}
		}

		// The grouped layout replaces the old single-file dictionary.
		$legacy = self::path( $lang );
		if ( file_exists( $legacy ) ) {
			@unlink( $legacy ); // phpcs:ignore
		}

		$manifest          = (array) get_option( 'mlountr_dict_manifest', array() );
		$manifest[ $lang ] = array(
			'groups' => $counts,
			'built'  => time(),
			'total'  => $total,
		);
		update_option( 'mlountr_dict_manifest', $manifest, false );

		$meta          = (array) get_option( 'mlountr_dict_meta', array() );
		$meta[ $lang ] = array( 'entries' => $total, 'built' => time(), 'ok' => true );
		update_option( 'mlountr_dict_meta', $meta, false );

		delete_option( 'mlountr_dict_dirty_' . $lang );
		delete_transient( 'mlountr_dict_lock_' . $lang );
		wp_cache_delete( 'mlountr_map_' . $lang, 'mloun_translate' );

		return $total;
	}

	/**
	 * Flag a language as needing a rebuild.
	 *
	 * @param string $lang Language code.
	 */
	public static function mark_dirty( $lang ) {
		if ( '' === (string) $lang ) {
			return;
		}
		self::$touched[ $lang ] = true;
		update_option( 'mlountr_dict_dirty_' . $lang, time(), false );
		wp_cache_delete( 'mlountr_map_' . $lang, 'mloun_translate' );
	}

	/**
	 * Rebuild every language flagged dirty (immediately for touched ones).
	 *
	 * @param bool $force Ignore the debounce window.
	 * @return array lang => entries
	 */
	public static function flush_dirty( $force = false ) {
		$out = array();
		foreach ( MLOUNTR_Languages::codes() as $lang ) {
			$ts = (int) get_option( 'mlountr_dict_dirty_' . $lang, 0 );
			if ( ! $ts ) {
				continue;
			}
			$fresh = isset( self::$touched[ $lang ] );
			if ( ! $force && ! $fresh && ( time() - $ts ) < 5 ) {
				continue;
			}
			$out[ $lang ] = self::build( $lang );
		}
		return $out;
	}

	/**
	 * Delete all compiled files.
	 *
	 * @return int Files removed.
	 */
	public static function clear() {
		$n = 0;
		foreach ( (array) glob( self::dir() . '/dict-*.json' ) as $file ) {
			if ( @unlink( $file ) ) { // phpcs:ignore
				$n++;
			}
		}
		delete_option( 'mlountr_dict_manifest' );
		wp_cache_delete( 'mlountr_map_all', 'mloun_translate' );
		return $n;
	}

	/**
	 * Groups that never load on the front end.
	 *
	 * @return array
	 */
	public static function admin_only() {
		$default = array( 'elementor', 'wp-seopress', 'translatepress-multilingual', 'blocksy-companion' );
		$saved   = get_option( 'mlountr_admin_only_groups', null );
		return is_array( $saved ) ? $saved : $default;
	}

	/**
	 * Persist the admin-only list.
	 *
	 * @param array $groups Group names.
	 */
	public static function set_admin_only( array $groups ) {
		update_option( 'mlountr_admin_only_groups', array_values( array_filter( array_map( 'sanitize_key', $groups ) ) ), false );
	}

	/**
	 * Load the groups a page is likely to need.
	 *
	 * @return array Groups requested (for debugging).
	 */
	public static function preload_for_request() {
		if ( is_admin() ) {
			return array();
		}
		$want = array( get_template(), get_stylesheet() );
		if ( function_exists( 'is_woocommerce' ) ) {
			if ( is_woocommerce() || is_cart() || is_checkout() || is_account_page() ) {
				$want[] = 'woocommerce';
			}
		}
		$want = array_values( array_unique( array_filter( $want ) ) );
		$skip = array_map( 'strtolower', self::admin_only() );
		$out  = array();
		foreach ( $want as $g ) {
			if ( in_array( strtolower( $g ), $skip, true ) ) {
				continue;
			}
			$out[] = $g;
		}
		return $out;
	}

	/**
	 * Export every translation of a language as .mo files (one per domain).
	 *
	 * @param string $lang Language code.
	 * @return array group => [file, entries]
	 */
	public static function export_mo( $lang ) {
		global $wpdb;

		$info   = MLOUNTR_Languages::info( $lang );
		$locale = ! empty( $info['locale'] ) ? $info['locale'] : $lang;
		$theme  = strtolower( (string) get_template() );

		$table = MLOUNTR_Store::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT source, translated, context FROM {$table}
				 WHERE lang = %s AND translated IS NOT NULL AND translated <> ''
				 LIMIT 80000", // phpcs:ignore WordPress.DB.PreparedSQL
				$lang
			),
			ARRAY_A
		);

		// domain => [kind, pairs]
		$buckets = array();
		foreach ( (array) $rows as $row ) {
			$ctx = (string) $row['context'];
			$kind = '';
			if ( 0 === strpos( $ctx, 'theme:' ) ) {
				$kind = 'themes';
				$slug = substr( $ctx, 6 );
			} elseif ( 0 === strpos( $ctx, 'plugin:' ) ) {
				$kind = 'plugins';
				$slug = substr( $ctx, 7 );
			} elseif ( 0 === strpos( $ctx, 'gettext:' ) ) {
				$slug = substr( $ctx, 8 );
				$kind = ( $slug && strtolower( $slug ) === $theme ) ? 'themes' : 'plugins';
			} else {
				// Page copy has no text domain of its own. Ship it with the active
				// theme so the pack still carries every collected translation.
				$kind = 'themes';
				$slug = $theme;
			}
			if ( '' === $slug ) {
				continue;
			}
			// Never let a context value reach the filesystem verbatim.
			$slug = sanitize_file_name( $slug );
			if ( '' === $slug || '.' === $slug || '..' === $slug ) {
				continue;
			}
			$key = $kind . '|' . $slug;
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array( 'kind' => $kind, 'slug' => $slug, 'pairs' => array() );
			}
			$buckets[ $key ]['pairs'][] = array( (string) $row['source'], (string) $row['translated'] );
		}

		if ( ! class_exists( 'MO' ) ) {
			require_once ABSPATH . WPINC . '/pomo/mo.php';
		}

		self::protect_dir();

		$out = array();
		foreach ( $buckets as $key => $data ) {
			$dir = self::mo_dir() . '/' . $data['kind'];
			if ( ! wp_mkdir_p( $dir ) ) {
				continue;
			}
			$file = $dir . '/' . $data['slug'] . '-' . $locale . '.mo';

			// Never destroy a language pack silently.
			if ( file_exists( $file ) ) {
				$bak = $file . '.mlountr-bak-' . gmdate( 'YmdHis' );
				@copy( $file, $bak ); // phpcs:ignore
			}

			$mo = new MO();
			foreach ( $data['pairs'] as $pair ) {
				$mo->add_entry(
					new Translation_Entry(
						array(
							'singular'     => $pair[0],
							'translations' => array( $pair[1] ),
						)
					)
				);
			}
			$ok = $mo->export_to_file( $file );
			$out[ $key ] = array(
				'file'    => $file,
				'kind'    => $data['kind'],
				'slug'    => $data['slug'],
				'entries' => count( $data['pairs'] ),
				'ok'      => (bool) $ok,
			);
		}

		return $out;
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'load_textdomain_mofile', array( __CLASS__, 'override_mo' ), 99, 2 );
		add_filter( 'override_load_textdomain', array( __CLASS__, 'override_load' ), 10, 3 );
	}

	/**
	 * Point WordPress at the language pack we exported into uploads.
	 *
	 * WordPress only looks in WP_LANG_DIR, which a plugin may not write to,
	 * so the exported file is served from here instead.
	 *
	 * @param string $mofile Path WordPress wants to load.
	 * @param string $domain Text domain.
	 * @return string
	 */
	/**
	 * Language code taken from the request URI prefix.
	 *
	 * @return string Empty when the request is not a prefixed front-end page.
	 */
	private static function uri_lang() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( '' === $path || 0 === strpos( $path, '/wp-admin' ) || 0 === strpos( $path, '/wp-json' ) || 0 === strpos( $path, '/wp-login' ) ) {
			return '';
		}

		$home     = wp_parse_url( get_option( 'home' ) );
		$base     = isset( $home['path'] ) ? rtrim( (string) $home['path'], '/' ) : '';
		$relative = $path;
		if ( '' !== $base && 0 === strpos( $relative, $base ) ) {
			$relative = substr( $relative, strlen( $base ) );
		}

		$segments = explode( '/', ltrim( $relative, '/' ) );
		$first    = isset( $segments[0] ) ? strtolower( (string) $segments[0] ) : '';
		$targets  = array_map( 'strtolower', (array) MLOUNTR_Languages::targets() );
		if ( '' === $first || ! in_array( $first, $targets, true ) ) {
			return '';
		}
		return $first;
	}

	/**
	 * Path of our exported pack for a domain, or '' when there is none.
	 *
	 * @param string $domain Text domain.
	 * @param string $lang   Language code.
	 * @return string
	 */
	public static function mo_file_for( $domain, $lang ) {
		$info   = MLOUNTR_Languages::info( $lang );
		$locale = ! empty( $info['locale'] ) ? (string) $info['locale'] : $lang;
		$slug   = sanitize_file_name( (string) $domain );
		if ( '' === $slug ) {
			return '';
		}
		foreach ( array( 'plugins', 'themes' ) as $kind ) {
			foreach ( array( $locale, $lang ) as $suffix ) {
				$try = self::mo_dir() . '/' . $kind . '/' . $slug . '-' . $suffix . '.mo';
				if ( file_exists( $try ) ) {
					return $try;
				}
			}
		}
		return '';
	}

	/**
	 * Serve our exported pack instead of the file WordPress asked for.
	 *
	 * @param string $mofile Path WordPress resolved.
	 * @param string $domain Text domain.
	 * @return string
	 */
	public static function override_mo( $mofile, $domain ) {
		if ( MLOUNTR_Languages::get( 'mo_prefer_official' ) ) {
			return $mofile;
		}
		if ( class_exists( 'MLOUNTR_Translator' ) && MLOUNTR_Translator::$suppress ) {
			return $mofile;
		}
		$lang = self::uri_lang();
		if ( '' === $lang ) {
			return $mofile;
		}
		$file = self::mo_file_for( $domain, $lang );
		return '' !== $file ? $file : $mofile;
	}

	/**
	 * Load our pack directly. Runs on every load_textdomain() call, including
	 * the just-in-time path used by WordPress 6.7+, where load_textdomain_mofile
	 * is not reached for already-resolved domains.
	 *
	 * @param bool   $override Whether to short-circuit.
	 * @param string $domain   Text domain.
	 * @param string $mofile   Resolved file.
	 * @return bool
	 */
	public static function override_load( $override, $domain, $mofile ) {
		if ( $override || MLOUNTR_Languages::get( 'mo_prefer_official' ) ) {
			return $override;
		}
		// WordPress chrome (admin bar) renders in the site language: never
		// swap a pack in while that region is being generated.
		if ( class_exists( 'MLOUNTR_Translator' ) && MLOUNTR_Translator::$suppress ) {
			return $override;
		}
		$lang = self::uri_lang();
		if ( '' === $lang ) {
			return $override;
		}
		$file = self::mo_file_for( $domain, $lang );
		if ( '' === $file ) {
			return $override;
		}

		if ( ! class_exists( 'MO' ) ) {
			require_once ABSPATH . WPINC . '/pomo/mo.php';
		}
		$GLOBALS['mlountr_mo_log'][ $domain ] = $file;
		$mo = new MO();
		if ( ! $mo->import_from_file( $file ) ) {
			return $override;
		}

		global $l10n;
		$l10n[ $domain ] = $mo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		return true;
	}
}
