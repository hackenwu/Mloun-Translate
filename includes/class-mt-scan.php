<?php
/**
 * Site scanner: visits published URLs server-side and records translatable
 * strings so the manager can be populated without opening the visual editor.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Scanner.
 */
class MLOUNTR_Scan {

	/**
	 * Diagnostics of the last visit().
	 *
	 * @var array
	 */
	public static $last_dbg = array();

	/**
	 * Transient that marks the current request as a collector.
	 */
	const TOKEN = 'mlountr_scan_token';

	/**
	 * Option holding progress.
	 */
	const STATE = 'mlountr_scan_state';

	/**
	 * Hook.
	 */
	public static function init() {
		// The crawler reads default-language pages, where the translator would
		// otherwise consider itself inactive and collect nothing. Scan requests
		// must run the full text-node pipeline so new source strings (misses)
		// are discovered.
		add_filter( 'mlountr_should_translate', array( __CLASS__, 'activate_during_scan' ) );
	}

	/**
	 * Keep the pipeline running while the crawler reads a page.
	 *
	 * @param bool $should Whether the pipeline should run.
	 * @return bool
	 */
	public static function activate_during_scan( $should ) {
		if ( $should ) {
			return $should;
		}
		return self::active() ? true : $should;
	}

	/**
	 * True when the current request was started by the scanner.
	 *
	 * @return bool
	 */
	public static function active() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$t = isset( $_GET['mlountr_scan'] ) ? sanitize_text_field( wp_unslash( $_GET['mlountr_scan'] ) ) : '';
		if ( '' === $t ) {
			return false;
		}
		$stored = get_transient( self::TOKEN );
		return $stored && hash_equals( (string) $stored, $t );
	}

	/**
	 * Create a scan token valid for this run.
	 *
	 * @return string
	 */
	public static function start_token() {
		$token = wp_generate_password( 20, false );
		set_transient( self::TOKEN, $token, HOUR_IN_SECONDS );
		return $token;
	}

	/**
	 * Content types the user can scan.
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		$types = array(
			'page'    => __( 'Pages', 'mloun-translate' ),
			'post'    => __( 'Posts', 'mloun-translate' ),
		);
		if ( post_type_exists( 'product' ) ) {
			$types['product'] = __( 'Products', 'mloun-translate' );
		}
		foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $pt ) {
			if ( in_array( $pt->name, array( 'product', 'elementor_library', 'cms_block', 'attachment' ), true ) ) {
				continue;
			}
			$types[ $pt->name ] = $pt->labels->name;
		}
		return $types;
	}

	/**
	 * Collect URLs for the requested types.
	 *
	 * @param array $types     Post types.
	 * @param int   $per_type  Max per type.
	 * @return array<int,array{url:string,type:string,id:int}>
	 */
	public static function urls( $types, $per_type = 50 ) {
		$out = array();
		foreach ( (array) $types as $type ) {
			$type = sanitize_key( $type );
			$ids  = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => 'publish',
					'numberposts'      => (int) $per_type,
					'fields'           => 'ids',
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
				)
			);
			foreach ( $ids as $id ) {
				$url = get_permalink( $id );
				if ( $url ) {
					$out[] = array(
						'url'  => $url,
						'type' => $type,
						'id'   => (int) $id,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Fetch one URL so its strings get recorded, then classify them.
	 *
	 * @param string $url  URL.
	 * @param string $type Post type.
	 * @return int Number of strings recorded for this URL.
	 */

	/**
	 * Was this string produced by a theme/plugin .mo file rather than written
	 * by the site owner? Those must never become source strings.
	 *
	 * @param string $text Raw text found on the page.
	 * @param string $lang Target language.
	 * @return bool
	 */

	/**
	 * Strip the language prefix from a URL so the crawler always reads the
	 * default-language page (that is the only place real source strings live).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function strip_prefix( $url ) {
		$url = (string) $url;
		$codes = array_map( 'strval', (array) MLOUNTR_Languages::codes() );
		$codes[] = MLOUNTR_Languages::default_code();

		foreach ( array_unique( array_filter( $codes ) ) as $code ) {
			$pattern = '#^(https?://[^/]+)/' . preg_quote( $code, '#' ) . '(/.*)?$#i';
			if ( preg_match( $pattern, $url, $m ) ) {
				$rest = isset( $m[2] ) && '' !== $m[2] ? $m[2] : '/';
				return $m[1] . $rest;
			}
		}
		return $url;
	}

	public static function skip_as_source( $text, $lang = '' ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
		if ( '' === $text || mb_strlen( $text ) < 2 ) {
			return true;
		}

		// 2) A text that is already a stored translation (in ANY language) is
		// translated output — theme .mo strings render exactly like this on
		// translated pages — so it must never become a source.
		if ( '' !== $lang ) {
			global $wpdb;
			$table = MLOUNTR_Store::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$hit = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE translated = %s AND translated <> '' LIMIT 1", $text ) );
			if ( $hit ) {
				return true;
			}
		}

		return false;
	}

	public static function visit( $url, $type = '', $lang = '' ) {
		// Always read the default-language page: real source strings only live
		// there. Crawling an /xx/ URL would record .mo-translated theme strings
		// ("Leer más", Spanish month names…) as sources.
		$url = self::strip_prefix( $url );
		$token = get_transient( self::TOKEN );
		if ( ! $token ) {
			$token = self::start_token();
		}
		$sep = false === strpos( $url, '?' ) ? '?' : '&';
		// is_scan() validates mlountr_scan; mt_scan stays for legacy callers.
		$target = $url . $sep . 'mlountr_scan=' . rawurlencode( $token ) . '&mt_scan=' . rawurlencode( $token );
		if ( '' !== $lang ) {
			// The discoveries are filed under this language even though the
			// page itself renders the default language (see flush_misses).
			$target .= '&mlountr_scan_lang=' . rawurlencode( $lang );
		}

		delete_transient( 'mlountr_scan_dbg' );
		$before = self::count_total();

		// Page caches (LiteSpeed, WP Rocket, Cloudflare APO…) would hand back a
		// stale copy and PHP would never run, so nothing gets collected.
		if ( function_exists( 'do_action' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party (LiteSpeed Cache) hook.
			do_action( 'litespeed_purge_url', $url );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party (LiteSpeed Cache) hook.
			do_action( 'litespeed_purge_url', $target );
		}
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( array( $url ) );
		}

		$res = wp_remote_get(
			$target,
			array(
				'timeout'     => 25,
				'redirection' => 3,
				'method'      => 'POST',
				'body'        => array( 'mlountr_scan_ping' => 1 ),
				'headers'     => array(
					'X-MT-Scan'      => '1',
					'Cache-Control'  => 'no-cache, no-store, must-revalidate',
					'Pragma'         => 'no-cache',
				),
				'cookies'     => array(),
			)
		);

		if ( is_wp_error( $res ) ) {
			return 0;
		}

		$after = self::count_total();
		$found = max( 0, $after - $before );
		$dbg   = (array) get_transient( 'mlountr_scan_dbg' );
		$dbg   = array_merge(
			array(
				'http'   => (int) wp_remote_retrieve_response_code( $res ),
				'bytes'  => strlen( (string) wp_remote_retrieve_body( $res ) ),
				'buffer' => 0,
				'misses' => 0,
				'wrote'  => 0,
				'lang'   => '',
			),
			$dbg
		);
		$body = (string) wp_remote_retrieve_body( $res );
		$dbg['marker'] = false !== strpos( $body, '<!--MTSCANOK:' ) ? substr( $body, strpos( $body, '<!--MTSCANOK:' ), 30 ) : '';
		$dbg['http_code'] = (int) wp_remote_retrieve_response_code( $res );
		$dbg['final_url'] = $target;
		$last = (array) get_option( 'mlountr_scan_last', array() );
		if ( ! empty( $last['ts'] ) && ( time() - (int) $last['ts'] ) < 20 ) {
			$found = max( (int) $found, (int) $last['wrote'] );
			$dbg['wrote'] = (int) $last['wrote'];
		}
		$dbg['found'] = (int) $found;
		self::$last_dbg = $dbg;

		// Everything collected on a normal front-end page is page content.
		self::classify_recent( $type );
		return $found;
	}

	/**
	 * Total rows in the dictionary.
	 *
	 * @return int
	 */
	public static function count_total() {
		global $wpdb;
		$table = MLOUNTR_Store::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Mark freshly added strings as content (they came from a rendered post).
	 *
	 * @param string $type Post type.
	 */
	public static function classify_recent( $type = '' ) {
		global $wpdb;
		$tt = MLOUNTR_Store::translations_table();
		$st = MLOUNTR_Store::strings_table();
		$ctx = $type ? 'content:' . sanitize_key( $type ) : 'content';
		// One multi-table UPDATE on the base tables (a view cannot take it).
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"UPDATE {$tt} t JOIN {$st} s ON s.id = t.string_id
				 SET t.source_type = 'content',
				     s.context = CASE WHEN s.context IN ( '', 'content' ) THEN %s ELSE s.context END
				 WHERE ( t.source_type IS NULL OR t.source_type = '' OR t.source_type IN ( 'unknown', 'scan', 'editor' ) )
				   AND s.context NOT LIKE %s",
				$ctx,
				'gettext:%'
			)
		);
	}

	/**
	 * Progress state.
	 *
	 * @param array|null $set Set state.
	 * @return array
	 */
	public static function state( $set = null ) {
		if ( is_array( $set ) ) {
			update_option( self::STATE, $set, false );
			return $set;
		}
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Import msgids from the active theme and active plugins .mo catalogues.
	 * These are the "theme" and "plugin" UI strings — they never appear inside
	 * post content, so crawling pages alone cannot find them.
	 *
	 * @param string $kind theme|plugin.
	 * @return array{files:int,strings:int,inserted:int}
	 */

	/**
	 * Read msgids out of a .pot template (no translations inside).
	 *
	 * @param string $file Absolute path.
	 * @return array
	 */
	private static function read_pot( $file ) {
		$out   = array();
		$lines = @file( $file, FILE_IGNORE_NEW_LINES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $lines ) ) {
			return $out;
		}
		$buf   = '';
		$state = '';
		foreach ( $lines as $line ) {
			if ( preg_match( '/^msgid_plural\s+"(.*)"\s*$/', $line ) ) {
				$state = 'ignore';
				continue;
			}
			if ( preg_match( '/^msgid\s+"(.*)"\s*$/', $line, $m ) ) {
				$buf   = stripcslashes( $m[1] );
				$state = 'id';
				continue;
			}
			if ( 'id' === $state && preg_match( '/^"(.*)"\s*$/', $line, $m ) ) {
				$buf .= stripcslashes( $m[1] );
				continue;
			}
			if ( preg_match( '/^msgstr/', $line ) ) {
				if ( 'id' === $state && '' !== trim( $buf ) ) {
					$out[] = trim( $buf );
				}
				$buf   = '';
				$state = '';
			}
		}
		if ( '' !== trim( $buf ) ) {
			$out[] = trim( $buf );
		}
		return array_values( array_unique( $out ) );
	}


	/**
	 * Folders that hold catalogues for a kind.
	 *
	 * @param string $kind theme|plugin.
	 * @return array
	 */
	public static function catalog_dirs( $kind ) {
		if ( 'theme' === $kind ) {
			return array_unique(
				array(
					get_template_directory() . '/languages',
					get_stylesheet_directory() . '/languages',
					WP_LANG_DIR . '/themes',
				)
			);
		}
		$dirs = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $rel ) {
			$dirs[] = WP_PLUGIN_DIR . '/' . dirname( $rel ) . '/languages';
		}
		$dirs[] = WP_LANG_DIR . '/plugins';
		return array_unique( $dirs );
	}

	/**
	 * Fingerprint of every catalogue file (name + mtime).
	 *
	 * @param string $kind theme|plugin.
	 * @return string
	 */
	public static function catalog_signature( $kind ) {
		$parts = array();
		foreach ( self::catalog_dirs( $kind ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*.{mo,pot,l10n.php}', GLOB_BRACE ) as $file ) {
				$parts[] = basename( $file ) . ':' . (int) @filemtime( $file ); // phpcs:ignore
			}
		}
		sort( $parts );
		return md5( implode( '|', $parts ) );
	}

	/**
	 * True when the catalogues changed since the last import.
	 *
	 * @param string $kind theme|plugin.
	 * @return bool
	 */
	public static function catalogs_changed( $kind ) {
		$state = (array) get_option( 'mlountr_import_state', array() );
		if ( empty( $state[ $kind ]['sig'] ) ) {
			return true;
		}
		return $state[ $kind ]['sig'] !== self::catalog_signature( $kind );
	}

	public static function import_catalogs( $kind = 'theme' ) {
		$files = array();

		$dirs = self::catalog_dirs( $kind );

		foreach ( array_unique( $dirs ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*.mo' ) as $file ) {
				$files[] = $file;
			}
			foreach ( (array) glob( $dir . '/*.l10n.php' ) as $file ) {
				$files[] = $file;
			}
			foreach ( (array) glob( $dir . '/*.pot' ) as $file ) {
				$files[] = $file;
			}
		}

		$strings = array();
		$slug    = 'theme' === $kind ? get_template() : '';

		foreach ( $files as $file ) {
			$file_slug = $slug;
			if ( '' === $file_slug ) {
				$base_name = basename( $file );
				// woocommerce-zh_CN.mo -> woocommerce ; fluentform-zh_CN.l10n.php -> fluentform
				$file_slug = preg_replace( '/-[a-z]{2}(?:_[A-Z]{2})?\.(mo|l10n\.php|pot)$/i', '', $base_name );
				$file_slug = preg_replace( '/\.(mo|l10n\.php|pot)$/i', '', (string) $file_slug );
				if ( false === strpos( $file, '/languages/' ) ) {
					$path_slug = '';
					if ( false !== strpos( $file, '/plugins/' ) ) {
						$rel       = substr( $file, strpos( $file, '/plugins/' ) + 9 );
						$path_slug = strtok( $rel, '/' );
					}
					if ( $path_slug ) {
						$file_slug = $path_slug;
					}
				}
			}
			$ctx   = $kind . ':' . sanitize_key( (string) $file_slug );
			$pairs = array();

			// A pack named <domain>-zh_CN.mo holds ready-made translations for that locale.
			$file_locale = '';
			if ( preg_match( '/-([a-z]{2}(?:_[A-Z]{2})?)\.(?:mo|l10n\.php)$/i', basename( $file ), $mt_m ) ) {
				$file_locale = $mt_m[1];
			}

			if ( substr( $file, -4 ) === '.pot' ) {
				foreach ( self::read_pot( $file ) as $mt_src ) {
					$pairs[ $mt_src ] = '';
				}
			} elseif ( substr( $file, -10 ) === '.l10n.php' ) {
				$data = include $file; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.FileInclude.FileInclude
				if ( is_array( $data ) && ! empty( $data['messages'] ) && is_array( $data['messages'] ) ) {
					foreach ( $data['messages'] as $mt_k => $mt_v ) {
						$pairs[ (string) $mt_k ] = (string) $mt_v;
					}
				}
			} else {
				$mo = new MO();
				if ( ! $mo->import_from_file( $file ) ) {
					continue;
				}
				foreach ( $mo->entries as $entry ) {
					$pairs[ (string) $entry->singular ] = isset( $entry->translations[0] ) ? (string) $entry->translations[0] : '';
				}
			}

			foreach ( $pairs as $src => $dst ) {
				$src = trim( wp_strip_all_tags( (string) $src ) );
				if ( '' === $src || mb_strlen( $src ) >= 300 ) {
					continue;
				}
				if ( ! isset( $strings[ $src ] ) ) {
					$strings[ $src ] = array( 'ctx' => $ctx, 'pack' => array() );
				}
				if ( '' !== $dst && '' !== $file_locale ) {
					$strings[ $src ]['pack'][ $file_locale ] = $dst;
				}
			}
		}

		global $wpdb;
		$table    = MLOUNTR_Store::table();
		$inserted = 0;
		$langs    = array_diff( MLOUNTR_Languages::codes(), array( MLOUNTR_Languages::default_code() ) );

		// Preload what already exists: 1 query per language instead of N x L.
		$existing = array();
		foreach ( $langs as $lang ) {
			$existing[ $lang ] = array();
			$rows_ex = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT id, hash, translated, context, source_type FROM {$table} WHERE lang = %s LIMIT 200000", $lang ),
				ARRAY_A
			);
			foreach ( (array) $rows_ex as $mt_row ) {
				$existing[ $lang ][ $mt_row['hash'] ] = array(
					'id'   => (int) $mt_row['id'],
					'tr'   => (string) $mt_row['translated'],
					'ctx'  => (string) $mt_row['context'],
					'type' => (string) $mt_row['source_type'],
				);
			}
		}

		$now     = current_time( 'mysql' );
		$inserts = array();
		$updates = array();

		foreach ( $strings as $src => $data ) {
			$ctx  = $data['ctx'];
			$hash = MLOUNTR_Store::hash( MLOUNTR_Store::normalize( $src ) );

			foreach ( $langs as $lang ) {
				$pack = '';
				foreach ( (array) $data['pack'] as $mt_loc => $mt_val ) {
					if ( 0 === stripos( (string) $mt_loc, $lang ) ) {
						$pack = $mt_val;
						break;
					}
				}

				if ( isset( $existing[ $lang ][ $hash ] ) ) {
					$row       = $existing[ $lang ][ $hash ];
					$need_tr   = ( '' !== $pack && '' === trim( $row['tr'] ) );
					$need_meta = ( $row['ctx'] !== $ctx || $row['type'] !== $kind );
					if ( $need_tr || $need_meta ) {
						$updates[] = array(
							'id'   => $row['id'],
							'ctx'  => $ctx,
							'kind' => $kind,
							'tr'   => $need_tr ? $pack : null,
						);
						if ( $need_tr ) {
							$existing[ $lang ][ $hash ]['tr'] = $pack;
						}
					}
					continue;
				}

				if ( ! isset( $inserts[ $lang ] ) ) {
					$inserts[ $lang ] = array();
				}
				$inserts[ $lang ][] = array(
					'hash' => $hash,
					'ctx'  => $ctx,
					'src'  => $src,
					'tr'   => $pack,
				);
				$existing[ $lang ][ $hash ] = array(
					'id'   => 0,
					'tr'   => $pack,
					'ctx'  => $ctx,
					'type' => $kind,
				);
			}
		}

		// Bulk insert: strings once (shared), then 300 translations per statement.
		$now     = current_time( 'mysql' );
		$string_ids = array();
		foreach ( $inserts as $lang => $rows_in ) {
			foreach ( $rows_in as $item ) {
				if ( ! isset( $string_ids[ $item['hash'] ] ) ) {
					$string_ids[ $item['hash'] ] = MLOUNTR_Store::ensure_string_public( $item['hash'], $item['src'], $item['ctx'] );
				}
			}
		}
		foreach ( $inserts as $lang => $rows_in ) {
			foreach ( array_chunk( $rows_in, 300 ) as $chunk ) {
				$ph   = array();
				$vals = array();
				foreach ( $chunk as $item ) {
					$ph[]   = '(%d,%s,%s,%d,%s,%s)';
					$status = '' === $item['tr'] ? 0 : 2;
					array_push( $vals, $string_ids[ $item['hash'] ], $lang, $item['tr'], $status, $now, $kind );
				}
				// Placeholders are generated above, one group per row.
				$tt  = MLOUNTR_Store::translations_table();
				$sql = "INSERT INTO {$tt} (string_id, lang, translated, status, updated_at, source_type)
					 VALUES " . implode( ',', $ph ) . '
					 ON DUPLICATE KEY UPDATE
					   translated = IF( VALUES(translated) = \'\', translated, VALUES(translated) ),
					   status     = IF( VALUES(translated) = \'\', status, 2 ),
					   updated_at = VALUES(updated_at)';
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( $sql, $vals ) );
				$inserted += count( $chunk );
			}
		}

		// Only rows whose context / pack translation actually changed get updated.
		$tt = MLOUNTR_Store::translations_table();
		$st = MLOUNTR_Store::strings_table();
		foreach ( $updates as $u ) {
			if ( null !== $u['tr'] ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"UPDATE {$tt} SET translated = %s, status = 2, source_type = %s WHERE id = %d",
						$u['tr'],
						$u['kind'],
						(int) $u['id']
					)
				);
			} else {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "UPDATE {$tt} SET source_type = %s WHERE id = %d", $u['kind'], (int) $u['id'] ) )
				;
			}
			// Context lives on the shared strings row.
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$st} s JOIN {$tt} t ON t.string_id = s.id SET s.context = %s WHERE t.id = %d",
					$u['ctx'],
					(int) $u['id']
				)
			);
		}

		// Remember the catalog fingerprint so the UI can flag updates.
		update_option(
			'mlountr_import_state',
			array_merge(
				(array) get_option( 'mlountr_import_state', array() ),
				array(
					$kind => array(
						'time' => time(),
						'sig'  => self::catalog_signature( $kind ),
					),
				)
			),
			false
		);

		foreach ( MLOUNTR_Languages::codes() as $mt_l ) {
			if ( class_exists( 'MLOUNTR_Cache' ) ) {
				MLOUNTR_Cache::mark_dirty( $mt_l );
			}
		}

		return array(
			'files'    => count( $files ),
			'strings'  => count( $strings ),
			'inserted' => $inserted,
		);
	}
}
