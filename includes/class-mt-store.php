<?php
/**
 * Dictionary storage.
 *
 * One row per (source string, language). The hash is md5 of the normalized
 * source so that punctuation/whitespace edits can be migrated independently
 * from the string identity used at runtime.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_Store
 */
class MLOUNTR_Store {

	const DB_VERSION = MLOUNTR_DB_VERSION;

	/**
	 * Per-request normalization memo (pages repeat the same strings a lot).
	 *
	 * @var array
	 */
	private static $norm_cache = array();

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mlountr_strings';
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
			hash char(32) NOT NULL,
			source_type varchar(20) DEFAULT 'unknown',
			lang varchar(20) NOT NULL,
			context varchar(40) NOT NULL DEFAULT 'content',
			source longtext NOT NULL,
			translated longtext NULL,
			status tinyint(1) NOT NULL DEFAULT 0,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash_lang (hash,lang),
			KEY lang_context (lang,context),
			KEY lang_status (lang,status)
		) {$charset};";

		dbDelta( $sql );
		update_option( 'mlountr_db_version', self::DB_VERSION );

		if ( class_exists( 'MLOUNTR_SEO' ) ) {
			MLOUNTR_SEO::install();
		}
	}

	/**
	 * Run upgrade on version drift.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'mlountr_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Normalize a source string the same way everywhere.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function normalize( $text ) {
		$text = (string) $text;
		if ( isset( self::$norm_cache[ $text ] ) ) {
			return self::$norm_cache[ $text ];
		}
		$raw  = $text;
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\xc2\xa0", "\xe2\x80\x8b" ), ' ', $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		$text = trim( (string) $text );
		if ( count( self::$norm_cache ) < 20000 ) {
			self::$norm_cache[ $raw ] = $text;
		}
		return $text;
	}

	/**
	 * Stable hash of a normalized source string.
	 *
	 * @param string $normalized Normalized source.
	 * @return string
	 */
	public static function hash( $normalized ) {
		return md5( $normalized );
	}

	/**
	 * Normalized translation → source map.
	 *
	 * Used to put rendered strings back into the source language (free: JSON-LD
	 * must keep the source wording). Identity rows (source === translated) are
	 * skipped so they can never hide a real translation pair.
	 *
	 * @param string $lang Language.
	 * @return array<string,string>
	 */
	public static function reverse_map( $lang ) {
		global $wpdb;

		$cache_key = 'mlountr_rev_' . $lang;
		$cached    = wp_cache_get( $cache_key, 'mloun_translate' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$stored = get_transient( $cache_key );
		if ( is_array( $stored ) ) {
			wp_cache_set( $cache_key, $stored, 'mloun_translate', 3600 );
			return $stored;
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source, translated FROM {$table} WHERE lang = %s AND context <> 'block' AND translated <> '' AND translated <> source LIMIT 60000",
				$lang
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$t = self::normalize( (string) $row['translated'] );
			if ( '' !== $t && ! isset( $map[ $t ] ) ) {
				$map[ $t ] = (string) $row['source'];
			}
		}
		set_transient( $cache_key, $map, 6 * HOUR_IN_SECONDS );
		wp_cache_set( $cache_key, $map, 'mloun_translate', 3600 );

		return $map;
	}

	/**
	 * Read one stored translation back.
	 *
	 * @param string $lang   Language code.
	 * @param string $source Source string.
	 * @return string|null Null when the row does not exist.
	 */
	public static function get( $lang, $source ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT translated FROM {$table} WHERE hash = %s AND lang = %s", self::hash( $source ), $lang ) );

		return null === $val ? null : (string) $val;
	}

	/**
	 * Insert or update one translation.
	 *
	 * @param string $lang       Language code.
	 * @param string $source     Source string.
	 * @param string $translated Translation.
	 * @param string $context    Context bucket.
	 * @param int    $status     0 untranslated / 1 machine / 2 human.
	 * @return int|false Row id.
	 */
	public static function put( $lang, $source, $translated, $context = 'content', $status = 2 ) {
		global $wpdb;

		// The default language is the source: it must never carry translations.
		if ( class_exists( 'MLOUNTR_Languages' ) && $lang === MLOUNTR_Languages::default_code() ) {
			return false;
		}

		$source     = self::normalize( $source );
		$translated = (string) $translated;
		$status     = $translated === '' ? 0 : (int) $status;
		$hash       = self::hash( $source );
		$table      = self::table();

		// Empty value = "untranslate": drop the row so the source shows again.
		if ( '' === trim( $translated ) ) {
			if ( class_exists( 'MLOUNTR_Cache' ) ) {
				MLOUNTR_Cache::mark_dirty( $lang );
			}
			$wpdb->delete( $table, array( 'hash' => $hash, 'lang' => $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}

		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::mark_dirty( $lang );
		}

		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (hash, lang, context, source, translated, status, updated_at)
			 VALUES (%s, %s, %s, %s, %s, %d, %s)
			 ON DUPLICATE KEY UPDATE translated = VALUES(translated), status = VALUES(status),
				context = VALUES(context), updated_at = VALUES(updated_at)",
			$hash,
			$lang,
			$context,
			$source,
			$translated,
			$status,
			current_time( 'mysql' )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$ok = $wpdb->query( $sql );
		if ( false === $ok ) {
			return false;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE hash = %s AND lang = %s", $hash, $lang ) );
		/**
		 * Fires after one translation was stored.
		 *
		 * @param string $lang       Language code.
		 * @param string $source     Source text.
		 * @param string $translated Translated text.
		 * @param string $context    Context bucket.
		 * @param int    $id         Row id.
		 */
		do_action( 'mlountr_after_save', $lang, $source, $translated, $context, $id );
		return $id;
	}

	/**
	 * Bulk upsert.
	 *
	 * @param string $lang  Language.
	 * @param array  $items List of array( source, translated, context, status ).
	 * @return int Number written.
	 */
	public static function bulk_put( $lang, array $items ) {
		$n = 0;
		foreach ( $items as $item ) {
			$source     = isset( $item['source'] ) ? $item['source'] : '';
			if ( '' === self::normalize( $source ) ) {
				continue;
			}
			$translated = isset( $item['translated'] ) ? $item['translated'] : '';
			$context    = isset( $item['context'] ) ? $item['context'] : 'content';
			$status     = isset( $item['status'] ) ? (int) $item['status'] : 2;
			if ( false !== self::put( $lang, $source, $translated, $context, $status ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Fetch the full map for a language.
	 *
	 * @param string $lang Language.
	 * @param int    $cap  Maximum rows.
	 * @return array<string,string> hash => translation
	 */
	public static function map( $lang, $cap = 50000 ) {
		global $wpdb;

		$cache_key = 'mlountr_map_' . $lang;
		$cached    = wp_cache_get( $cache_key, 'mloun_translate' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// Compiled file (wp-content/uploads/mloun-translate/dict-{lang}.php).
		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			$file_dict = MLOUNTR_Cache::load( $lang );
			if ( is_array( $file_dict ) ) {
				wp_cache_set( $cache_key, $file_dict, 'mloun_translate', 300 );
				return $file_dict;
			}
		}

		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, translated FROM {$table} WHERE lang = %s AND context <> 'block' AND translated IS NOT NULL AND translated <> '' LIMIT %d",
				$lang,
				$cap
			),
			ARRAY_A
		);

		$map = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				$map[ $row['hash'] ] = (string) $row['translated'];
			}
		}
		return $map;
	}

	/**
	 * Full rows for a language (gettext bootstrap and editor payloads).
	 *
	 * @param string $lang  Language.
	 * @param int    $cap   Max rows.
	 * @return array
	 */
	public static function rows( $lang, $cap = 20000 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT hash, source, translated, context, status FROM {$table} WHERE lang = %s LIMIT %d", $lang, $cap ),
			ARRAY_A
		);
	}

	/**
	 * Paged query for the admin table.
	 *
	 * @param array $args Query args.
	 * @return array{rows:array,total:int}
	 */
	public static function query( array $args ) {
		global $wpdb;

		$lang    = isset( $args['lang'] ) ? $args['lang'] : MLOUNTR_Languages::default_code();
		$context = isset( $args['context'] ) ? $args['context'] : '';
		$status  = isset( $args['status'] ) ? $args['status'] : '';
		$search  = isset( $args['search'] ) ? trim( $args['search'] ) : '';
		$paged   = max( 1, isset( $args['paged'] ) ? (int) $args['paged'] : 1 );
		$per     = min( 200, max( 1, isset( $args['per_page'] ) ? (int) $args['per_page'] : 50 ) );

		$table = self::table();
		$where = array( 'lang = %s' );
		$vals  = array( $lang );

		$ctx_like = isset( $args['context_like'] ) ? (string) $args['context_like'] : '';
		if ( '' !== $ctx_like ) {
			$where[] = 'context LIKE %s';
			$vals[]  = $wpdb->esc_like( $ctx_like ) . '%';
		} elseif ( '' !== $context ) {
			$where[] = 'context = %s';
			$vals[]  = $context;
		}
		if ( '' !== $status && null !== $status ) {
			$where[] = 'status = %d';
			$vals[]  = (int) $status;
		}
		$ctx_not = isset( $args['context_not_like'] ) ? (array) $args['context_not_like'] : array();
		foreach ( $ctx_not as $mt_pref ) {
			if ( '' === $mt_pref ) {
				continue;
			}
			$where[] = 'context NOT LIKE %s';
			$vals[]  = $wpdb->esc_like( (string) $mt_pref ) . '%';
		}
		if ( ! empty( $args['context_not_regex'] ) ) {
			$where[] = 'context NOT REGEXP %s';
			$vals[]  = (string) $args['context_not_regex'];
		}
		$src = isset( $args['source_type'] ) ? sanitize_key( (string) $args['source_type'] ) : '';
		if ( '' !== $src ) {
			$where[] = 'source_type = %s';
			$vals[]  = $src;
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(source LIKE %s OR translated LIKE %s)';
			$vals[]  = $like;
			$vals[]  = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$offset    = ( $paged - 1 ) * $per;

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $vals ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, hash, source, translated, context, status, updated_at, source_type FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $vals, array( $per, $offset ) )
			),
			ARRAY_A
		);

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
			'pages' => (int) ceil( $total / $per ),
			'paged' => $paged,
		);
	}

	/**
	 * Untranslated rows, oldest first (batch machine translation).
	 *
	 * @param string $lang  Language.
	 * @param int    $limit How many.
	 * @return array
	 */
	public static function pending( $lang, $limit = 50, $ctx = '' ) {
		global $wpdb;
		$table = self::table();

		$sql  = "SELECT id, source, context FROM {$table}
			 WHERE lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";
		$args = array( $lang );

		$sql .= self::scope_sql( $ctx, $args );

		$sql   .= ' ORDER BY id ASC LIMIT %d';
		$args[] = (int) $limit;

		return $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( $sql, $args ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	/**
	 * How many untranslated rows are left.
	 *
	 * @param string $lang Language.
	 * @return int
	 */
	public static function pending_count( $lang, $limit = 0, $ctx = '' ) {
		global $wpdb;
		$table = self::table();

		$sql  = "SELECT COUNT(*) FROM {$table} WHERE lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";
		$args = array( $lang );

		$scoped = self::scope_sql( $ctx, $args );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( $sql . $scoped, $args ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/**
	 * Build the context filter used by pending(), pending_count() and the REST queue.
	 *
	 * Accepts:
	 *   ''                 → no filter
	 *   '__content__'      → everything that is NOT a theme/plugin catalogue string
	 *   'a,b,c'            → OR of prefixes
	 *   'a'                → single prefix
	 *
	 * @param string $ctx  Scope.
	 * @param array  $args Values (appended).
	 * @return string SQL fragment prefixed with AND.
	 */
	public static function scope_sql( $ctx, &$args ) {
		global $wpdb;
		$ctx = trim( (string) $ctx );
		if ( '' === $ctx ) {
			return '';
		}
		if ( '__content__' === $ctx ) {
			$args[] = $wpdb->esc_like( 'gettext:' ) . '%';
			$args[] = $wpdb->esc_like( 'plugin:' ) . '%';
			$args[] = $wpdb->esc_like( 'theme:' ) . '%';
			return " AND context NOT LIKE %s AND context NOT LIKE %s AND context NOT LIKE %s AND context NOT REGEXP '^(gettext|plugin|theme)[^:]'";
		}
		$parts = array_filter( array_map( 'trim', explode( ',', $ctx ) ) );
		$ors   = array();
		foreach ( $parts as $pref ) {
			$ors[]  = 'context LIKE %s';
			$args[] = $wpdb->esc_like( $pref ) . '%';
		}
		return ' AND ( ' . implode( ' OR ', $ors ) . ' )';
	}

	/**
	 * Fetch a paragraph translation by its plain text.
	 *
	 * @param string $lang Language.
	 * @param string $text Plain text key.
	 * @return array{source:string,translated:string}|null
	 */
	public static function block_get( $lang, $text ) {
		global $wpdb;

		// Prefix keeps block rows from colliding with fragment rows
		// (same text, different context, unique key is hash+lang only).
		$hash      = md5( 'block:' . $text );
		$cache_key = 'mlountr_blk_' . $lang . '_' . $hash;
		$cached    = wp_cache_get( $cache_key, 'mloun_translate' );

		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}

		$table = self::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT source, translated FROM {$table} WHERE hash = %s AND lang = %s AND context = 'block' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash,
				$lang
			),
			ARRAY_A
		);

		if ( ! $row || ! isset( $row['translated'] ) ) {
			return null;
		}

		$out = array(
			'source'     => (string) $row['source'],
			'translated' => (string) $row['translated'],
		);

		wp_cache_set( $cache_key, $out, 'mloun_translate', 3600 );

		return $out;
	}

	/**
	 * Save a paragraph translation keyed by its plain text.
	 *
	 * @param string $lang       Language.
	 * @param string $text       Plain text key.
	 * @param string $translated Translated HTML.
	 * @param int    $status     0 untranslated / 1 machine / 2 human.
	 * @return bool
	 */
	public static function block_put( $lang, $text, $translated, $status = 1 ) {
		global $wpdb;

		if ( class_exists( 'MLOUNTR_Languages' ) && $lang === MLOUNTR_Languages::default_code() ) {
			return false;
		}

		$table = self::table();
		$hash  = md5( 'block:' . $text );

		wp_cache_delete( 'mlountr_blk_' . $lang . '_' . $hash, 'mloun_translate' );

		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE hash = %s AND lang = %s AND context = 'block' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash,
				$lang
			)
		);

		$data = array(
			'translated' => $translated,
			'status'     => (int) $status,
			'updated_at' => current_time( 'mysql', true ),
		);

		$wpdb->suppress_errors( true );

		if ( $id ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$data['hash']    = $hash;
			$data['lang']    = $lang;
			$data['context'] = 'block';
			$data['source']  = $text;
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$wpdb->suppress_errors( false );

		wp_cache_delete( 'mlountr_blk_' . $lang . '_' . $hash, 'mloun_translate' );

		return true;
	}

	/**
	 * Delete every block translation for a language.
	 *
	 * @param string $lang Language.
	 * @return int
	 */
	public static function block_purge( $lang ) {
		global $wpdb;
		$table = self::table();
		$n     = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$table} WHERE lang = %s AND context = 'block'", $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return (int) $n;
	}

	/**
	 * Counts for the cleanup actions.
	 *
	 * @param string $lang Language.
	 * @return array{gettext:int,long:int}
	 */
	public static function cleanup_counts( $lang ) {
		global $wpdb;
		$table = self::table();
		$base  = "lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";

		return array(
			'gettext' => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$base} AND context LIKE %s", $lang, 'gettext:%' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
			'long'    => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$base} AND CHAR_LENGTH(source) > 300", $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
		);
	}

	/**
	 * Delete untranslated rows matching a scope.
	 *
	 * @param string $lang  Language.
	 * @param string $scope 'gettext' or 'long'.
	 * @return int Deleted rows.
	 */
	public static function cleanup( $lang, $scope ) {
		global $wpdb;
		$table = self::table();
		$base  = "lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";

		if ( 'gettext' === $scope ) {
			$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE {$base} AND context LIKE %s", $lang, 'gettext:%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( 'long' === $scope ) {
			$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE {$base} AND CHAR_LENGTH(source) > 300", $lang ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			return 0;
		}

		$deleted = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		self::flush( $lang );

		return (int) $deleted;
	}

	/**
	 * Stats.
	 *
	 * @param string $lang Language.
	 * @return array
	 */
	public static function stats( $lang ) {
		global $wpdb;
		$table = self::table();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					SUM(CASE WHEN translated IS NULL OR translated = '' THEN 1 ELSE 0 END) AS missing,
					SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS human,
					SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS machine
				 FROM {$table} WHERE lang = %s",
				$lang
			),
			ARRAY_A
		);
		return array(
			'total'   => isset( $row['total'] ) ? (int) $row['total'] : 0,
			'missing' => isset( $row['missing'] ) ? (int) $row['missing'] : 0,
			'human'   => isset( $row['human'] ) ? (int) $row['human'] : 0,
			'machine' => isset( $row['machine'] ) ? (int) $row['machine'] : 0,
		);
	}

	/**
	 * Distinct contexts.
	 *
	 * @param string $lang Language.
	 * @return string[]
	 */
	public static function contexts( $lang, $prefix = '' ) {
		global $wpdb;
		$table = self::table();
		if ( '' !== $prefix ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cols = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT context FROM {$table} WHERE lang = %s AND context LIKE %s ORDER BY context", $lang, $wpdb->esc_like( $prefix ) . '%' ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cols = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT context FROM {$table} WHERE lang = %s ORDER BY context", $lang ) );
		}
		return $cols ? $cols : array();
	}

	/**
	 * Delete a language's rows.
	 *
	 * @param string $lang Language.
	 * @return int
	 */
	public static function delete_lang( $lang ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lang = %s", $lang ) );
		wp_cache_delete( 'mlountr_map_' . $lang, 'mloun_translate' );
		return $n;
	}

	/**
	 * Image replacements for a language: original URL => new URL.
	 *
	 * @param string $lang Language.
	 * @return array<string,string>
	 */
	public static function image_map( $lang ) {
		global $wpdb;


		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source, translated FROM {$table} WHERE lang = %s AND context = 'image' AND translated <> ''",
				$lang
			),
			ARRAY_A
		);

		$map = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				$map[ $row['source'] ] = $row['translated'];
			}
		}
		return $map;
	}

	/**
	 * Whether the table carries the source_type column.
	 *
	 * @return bool
	 */
	private static function has_type_column() {
		static $has = null;
		if ( null !== $has ) {
			return $has;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$has = ! empty( $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'source_type'" ) );
		return $has;
	}

	/**
	 * Batch-insert discovered strings in a single query.
	 *
	 * @param string $lang  Language.
	 * @param array  $items List of array( s, c ).
	 * @return int
	 */
	public static function bulk_miss( $lang, array $items, $type = 'editor' ) {
		global $wpdb;
		if ( ! $items ) {
			return 0;
		}
		$table = self::table();
		$now   = current_time( 'mysql' );
		$rows  = array();
		$vals  = array();

		// A scan of a translated page sees translated text. If that text is
		// already a translation in this language it must not become a source.
		$probe   = array_slice( $items, 0, 200 );
		$sources = array();
		foreach ( $probe as $item ) {
			$sources[] = (string) $item['s'];
		}
		if ( $sources ) {
			$in   = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
			$args = array_merge( array( $lang ), $sources );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$known = $wpdb->get_col( $wpdb->prepare( "SELECT translated FROM {$table} WHERE lang = %s AND translated IN ( {$in} )", $args ) );
			if ( $known ) {
				$known = array_flip( array_map( 'strval', $known ) );
				$probe = array_values(
					array_filter(
						$probe,
						function ( $item ) use ( $known ) {
							return ! isset( $known[ (string) $item['s'] ] );
						}
					)
				);
			}
		}

		$type    = in_array( (string) $type, array( 'scan', 'editor', 'import', 'manual' ), true ) ? (string) $type : 'editor';
		$has_col = self::has_type_column();

		foreach ( $probe as $item ) {
			if ( $has_col ) {
				$rows[] = '(%s,%s,%s,%s,%s,%d,%s,%s)';
				array_push( $vals, self::hash( $item['s'] ), $lang, $item['c'], $item['s'], '', 0, $now, $type );
			} else {
				$rows[] = '(%s,%s,%s,%s,%s,%d,%s)';
				array_push( $vals, self::hash( $item['s'] ), $lang, $item['c'], $item['s'], '', 0, $now );
			}
		}

		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::mark_dirty( $lang );
		}

		$cols = $has_col ? ',source_type' : '';
		$sql  = "INSERT INTO {$table} (hash,lang,context,source,translated,status,updated_at{$cols}) VALUES "
			. implode( ',', $rows )
			. ' ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		return (int) $wpdb->query( $wpdb->prepare( $sql, $vals ) );
		if ( ! $res && $wpdb->last_error ) {
			set_transient( 'mlountr_last_sql', array( 'err' => $wpdb->last_error, 'sql' => substr( $sql, 0, 120 ) ), 600 );
		}
		return (int) $res;
	}

	/**
	 * Flush caches after writes.
	 *
	 * @param string $lang Language.
	 */
	public static function flush( $lang ) {
		wp_cache_delete( 'mlountr_map_' . $lang, 'mloun_translate' );
		wp_cache_delete( 'mlountr_img_' . $lang, 'mloun_translate' );
		wp_cache_delete( 'mlountr_rev_' . $lang, 'mloun_translate' );
		delete_transient( 'mlountr_rev_' . $lang );
	}

	/**
	 * Languages that actually have dictionary rows (regardless of enabled state).
	 *
	 * @return array
	 */
	public static function langs_with_data() {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_col( "SELECT DISTINCT lang FROM {$table}" ); // phpcs:ignore WordPress.DB
		$def   = class_exists( 'MLOUNTR_Languages' ) ? MLOUNTR_Languages::default_code() : '';
		$out   = array();
		foreach ( (array) $rows as $code ) {
			$code = (string) $code;
			if ( '' !== $code && $code !== $def ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Languages worth showing in admin pickers: enabled ones plus any that hold data.
	 *
	 * @return array
	 */
	public static function selectable_langs() {
		$out = class_exists( 'MLOUNTR_Languages' ) ? MLOUNTR_Languages::codes() : array();
		foreach ( self::langs_with_data() as $code ) {
			if ( ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * All stored translations of one source string, keyed by language.
	 *
	 * @param string $source Source text.
	 * @return array<string,string>
	 */
	public static function by_source( $source ) {
		global $wpdb;
		$table = self::table();
		$hash  = self::hash( self::normalize( $source ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT lang, translated FROM {$table} WHERE hash = %s", $hash ),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['lang'] ] = (string) $r['translated'];
		}
		return $out;
	}

	/**
	 * Row counts grouped by source type.
	 *
	 * @param string $lang Language.
	 * @return array<string,int>
	 */
	public static function source_counts( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT source_type, COUNT(*) AS n FROM {$table} WHERE lang = %s GROUP BY source_type", $lang ),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['source_type'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Context groups (theme:woodmart, plugin:woocommerce …) with counts.
	 *
	 * @param string $lang Language.
	 * @return array<string,int>
	 */
	public static function context_groups( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT context, COUNT(*) AS n FROM {$table} WHERE lang = %s AND ( context LIKE %s OR context LIKE %s ) GROUP BY context ORDER BY n DESC",
				$lang,
				'theme:%',
				'plugin:%'
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['context'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Total characters of untranslated sources in a context group.
	 *
	 * @param string $lang Language.
	 * @param string $ctx  Context prefix.
	 * @return int
	 */
	public static function context_chars( $lang, $ctx ) {
		global $wpdb;
		$table = self::table();
		$sql  = "SELECT SUM(CHAR_LENGTH(source)) FROM {$table}
			 WHERE lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";
		$args = array( $lang );
		$sql .= self::scope_sql( $ctx, $args );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( $sql, $args ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/**
	 * Content contexts (everything that is not a gettext catalogue string).
	 *
	 * @param string $lang Language.
	 * @return array context => total rows
	 */
	public static function content_contexts( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT context, COUNT(*) AS n FROM {$table}
				 WHERE lang = %s
				   AND context NOT LIKE %s
				   AND context NOT LIKE %s
				   AND context NOT LIKE %s
				   AND context NOT REGEXP '^(gettext|plugin|theme)[^:]'
				 GROUP BY context ORDER BY n DESC", // phpcs:ignore WordPress.DB.PreparedSQL
				$lang,
				$wpdb->esc_like( 'gettext:' ) . '%',
				$wpdb->esc_like( 'plugin:' ) . '%',
				$wpdb->esc_like( 'theme:' ) . '%'
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->context ] = (int) $r->n;
		}
		return $out;
	}

	/**
	 * Rows that belong to page content (no theme/plugin/gettext catalogues).
	 *
	 * @param string $lang Language.
	 * @return int
	 */
	public static function content_total( $lang ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE lang = %s
				   AND context NOT LIKE %s
				   AND context NOT LIKE %s
				   AND context NOT LIKE %s
				   AND context NOT REGEXP '^(gettext|plugin|theme)[^:]'", // phpcs:ignore WordPress.DB.PreparedSQL
				$lang,
				$wpdb->esc_like( 'gettext:' ) . '%',
				$wpdb->esc_like( 'plugin:' ) . '%',
				$wpdb->esc_like( 'theme:' ) . '%'
			)
		);
	}

	/**
	 * Total rows in a scope (translated or not).
	 *
	 * @param string $lang Language.
	 * @param string $ctx  Scope (see scope_sql()).
	 * @return int
	 */
	public static function scope_total( $lang, $ctx ) {
		global $wpdb;
		$table = self::table();
		$args  = array( $lang );
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE lang = %s" . self::scope_sql( $ctx, $args );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( $sql, $args ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/**
	 * Last database error seen by a store write.
	 *
	 * @return string
	 */
	public static function last_error() {
		global $wpdb;
		return (string) $wpdb->last_error;
	}

	/**
	 * Share of stored sources that already contain Chinese characters.
	 *
	 * A high value means the site renders its own zh_CN pack, so the editor
	 * collected translations instead of English sources.
	 *
	 * @param string $lang Language.
	 * @return array{total:int,sample:int,pct:int}
	 */
	public static function cjk_sample( $lang ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE lang = %s", $lang ) );
		if ( $total < 1 ) {
			return array( 'total' => 0, 'sample' => 0, 'pct' => 0 );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$non_ascii = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE lang = %s AND source <> CONVERT(source USING ASCII)", $lang ) );
		$n         = $total;
		$cjk       = $non_ascii;
		return array(
			'total'  => $total,
			'sample' => $n,
			'pct'    => $n ? (int) round( $cjk * 100 / $n ) : 0,
		);
	}
}
