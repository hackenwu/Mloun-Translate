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
	 * Compatibility view name. Since DB v5 this is a VIEW joining the strings
	 * and translations tables, so every read query written against the old
	 * single table keeps working unchanged (SELECT and single-table UPDATE
	 * on an updatable join view are supported by MySQL/MariaDB).
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mlountr_strings';
	}

	/**
	 * Real strings table (language-independent sources), v5.
	 *
	 * @return string
	 */
	public static function strings_table() {
		global $wpdb;
		return $wpdb->prefix . 'mlountr_strings_v5';
	}

	/**
	 * Real translations table (per-language state), v5.
	 *
	 * @return string
	 */
	public static function translations_table() {
		global $wpdb;
		return $wpdb->prefix . 'mlountr_translations';
	}

	/**
	 * How specific a context is. The strings table holds ONE context per
	 * source; when writers disagree, the more specific bucket wins
	 * (gettext catalogues and image maps must never be downgraded to
	 * plain content by a later scan).
	 *
	 * @param string $context Context bucket.
	 * @return int
	 */
	private static function context_priority( $context ) {
		$context = (string) $context;
		if ( 0 === strpos( $context, 'gettext:' ) || 0 === strpos( $context, 'theme:' ) || 0 === strpos( $context, 'plugin:' ) ) {
			return 3;
		}
		if ( 'image' === $context ) {
			return 2;
		}
		if ( 'block' === $context ) {
			return 1;
		}
		return 0;
	}

	/**
	 * Make sure a source string exists and return its strings-table id.
	 *
	 * @param string $hash    Source hash.
	 * @param string $source  Source text.
	 * @param string $context Context bucket.
	 * @return int Strings row id.
	 */
	public static function ensure_string( $hash, $source, $context ) {
		global $wpdb;
		$st = self::strings_table();
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$st} WHERE hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null !== $id ) {
			// Upgrade the context when the new bucket is more specific.
			$cur = $wpdb->get_var( $wpdb->prepare( "SELECT context FROM {$st} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null !== $cur && self::context_priority( $context ) > self::context_priority( (string) $cur ) ) {
				$wpdb->update( $st, array( 'context' => $context ), array( 'id' => (int) $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return (int) $id;
		}
		$wpdb->insert(
			$st,
			array(
				'hash'       => $hash,
				'source'     => (string) $source,
				'context'    => (string) $context,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
		if ( $wpdb->insert_id ) {
			return (int) $wpdb->insert_id;
		}
		// Lost an insert race: read back the winner.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$st} WHERE hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Drop strings that no language references any more.
	 */
	public static function gc_strings_public() {
		self::gc_strings();
	}

	/**
	 * Drop strings that no language references any more.
	 */
	private static function gc_strings() {
		global $wpdb;
		$st = self::strings_table();
		$tt = self::translations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE s FROM {$st} s LEFT JOIN {$tt} t ON t.string_id = s.id WHERE t.id IS NULL" );
	}

	/**
	 * True when the compatibility name currently is a view (v5 installed).
	 *
	 * @return bool
	 */
	private static function is_view() {
		global $wpdb;
		$col = 'Tables_in_' . $wpdb->dbname;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- db name from wp-config, table name from our own prefix.
		$row = $wpdb->get_row( "SHOW FULL TABLES WHERE `{$col}` = '" . esc_sql( self::table() ) . "' AND Table_type = 'VIEW'" );
		return ! empty( $row );
	}

	/**
	 * Create/upgrade the storage. v5 = strings + translations tables with a
	 * compatibility view under the old table name.
	 *
	 * @return bool True when v5 is in place; false when migration rolled back.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$st      = self::strings_table();
		$tt      = self::translations_table();
		$view    = self::table();
		$legacy  = $wpdb->prefix . 'mlountr_strings_legacy';

		$v = (string) get_option( 'mlountr_db_version' );

		if ( '5' !== $v && self::is_view() ) {
			// Migration already finished (e.g. interrupted before the option write).
			update_option( 'mlountr_db_version', '5' );
			return true;
		}

		$has_type_col = self::has_type_column();

		if ( '5' !== $v ) {
			$col        = 'Tables_in_' . $wpdb->dbname;
			$base_table = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SHOW FULL TABLES WHERE `{$col}` = '" . esc_sql( $view ) . "' AND Table_type = 'BASE TABLE'"
			);
			if ( ! empty( $base_table ) ) {
				// Move the v4 table aside; a stale leftover from an interrupted
				// run gets dropped first so the rename always succeeds.
				$wpdb->query( "DROP TABLE IF EXISTS {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "RENAME TABLE {$view} TO {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		$sql_st = "CREATE TABLE {$st} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hash char(32) NOT NULL,
			source longtext NOT NULL,
			context varchar(64) NOT NULL DEFAULT 'content',
			created_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash),
			KEY context (context)
		) {$charset};";
		$sql_tt = "CREATE TABLE {$tt} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			string_id bigint(20) unsigned NOT NULL,
			lang varchar(20) NOT NULL,
			translated longtext NULL,
			status tinyint(1) NOT NULL DEFAULT 0,
			source_type varchar(20) DEFAULT 'unknown',
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY string_lang (string_id,lang),
			KEY lang_status (lang,status),
			KEY lang_updated (lang,updated_at)
		) {$charset};";

		dbDelta( $sql_st );
		dbDelta( $sql_tt );

		if ( '5' !== $v && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) ) === $legacy ) {
			if ( ! self::migrate_v4( $legacy, $has_type_col ) ) {
				// Validation failed: roll back to the v4 table untouched.
				$wpdb->query( "DROP VIEW IF EXISTS {$view}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DROP TABLE IF EXISTS {$st}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DROP TABLE IF EXISTS {$tt}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "RENAME TABLE {$legacy} TO {$view}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				update_option( 'mlountr_migration_error', time(), false );
				return false;
			}
		}

		// Compatibility view: same column names the v4 table had.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"CREATE OR REPLACE VIEW {$view} AS
			SELECT t.id AS id, s.hash AS hash, t.lang AS lang, s.context AS context,
			       s.source AS source, t.translated AS translated, t.status AS status,
			       t.updated_at AS updated_at, t.source_type AS source_type
			FROM {$st} s JOIN {$tt} t ON t.string_id = s.id"
		);

		update_option( 'mlountr_db_version', '5' );

		if ( class_exists( 'MLOUNTR_SEO' ) ) {
			MLOUNTR_SEO::install();
		}
		return true;
	}

	/**
	 * Move v4 rows into the two v5 tables, in id chunks, then validate counts.
	 *
	 * @param string $legacy        Old table name.
	 * @param bool   $has_type_col  Whether the old table has source_type.
	 * @return bool Success.
	 */
	private static function migrate_v4( $legacy, $has_type_col ) {
		global $wpdb;
		$st = self::strings_table();
		$tt = self::translations_table();

		$min = (int) $wpdb->get_var( "SELECT MIN(id) FROM {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $max ) {
			return true; // empty table: nothing to move
		}

		$type_expr = $has_type_col ? 'source_type' : "'import'";
		$step      = 20000;
		for ( $start = $min; $start <= $max; $start += $step ) {
			$end = $start + $step - 1;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				"INSERT IGNORE INTO {$st} (hash, source, context, created_at)
				SELECT hash, source, context, updated_at FROM {$legacy}
				WHERE id BETWEEN {$start} AND {$end}"
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				"INSERT IGNORE INTO {$tt} (string_id, lang, translated, status, source_type, updated_at)
				SELECT s.id, t.lang, t.translated, t.status, {$type_expr}, t.updated_at
				FROM {$legacy} t JOIN {$st} s ON s.hash = t.hash
				WHERE t.id BETWEEN {$start} AND {$end}"
			);
		}

		$old_rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$new_rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tt}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$old_hashes = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT hash) FROM {$legacy}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$new_hashes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$st}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return ( $old_rows === $new_rows ) && ( $old_hashes === $new_hashes );
	}

	/**
	 * Run upgrade on version drift.
	 */
	public static function maybe_upgrade() {
		// Schema work must never run inside AJAX, REST or cron.
		if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		if ( get_option( 'mlountr_db_version' ) !== self::DB_VERSION ) {
			if ( ! self::install() ) {
				return; // migration rolled back: stay on the old schema
			}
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
	 * Does this source start with an HTML tag (raw markup, never a string)?
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function looks_like_markup( $text ) {
		return (bool) preg_match( '/^\s*<\s*[a-z!\/]/i', (string) $text );
	}

	/**
	 * Regex matching the script of a target language, empty for Latin ones.
	 *
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function target_script_regex( $lang ) {
		$lang = strtolower( substr( (string) $lang, 0, 3 ) );
		$map  = array(
			'zh'  => '[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]',
			'ja'  => '[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}]',
			'ko'  => '[\x{ac00}-\x{d7af}]',
			'ar'  => '[\x{0600}-\x{06ff}]',
			'fa'  => '[\x{0600}-\x{06ff}]',
			'ur'  => '[\x{0600}-\x{06ff}]',
			'ps'  => '[\x{0600}-\x{06ff}]',
			'sd'  => '[\x{0600}-\x{06ff}]',
			'ckb' => '[\x{0600}-\x{06ff}]',
			'he'  => '[\x{0590}-\x{05ff}]',
			'iw'  => '[\x{0590}-\x{05ff}]',
			'yi'  => '[\x{0590}-\x{05ff}]',
			'el'  => '[\x{0370}-\x{03ff}]',
			'ru'  => '[\x{0400}-\x{04ff}]',
			'uk'  => '[\x{0400}-\x{04ff}]',
			'be'  => '[\x{0400}-\x{04ff}]',
			'bg'  => '[\x{0400}-\x{04ff}]',
			'sr'  => '[\x{0400}-\x{04ff}]',
			'kk'  => '[\x{0400}-\x{04ff}]',
			'mk'  => '[\x{0400}-\x{04ff}]',
			'th'  => '[\x{0e00}-\x{0e7f}]',
			'hi'  => '[\x{0900}-\x{097f}]',
			'mr'  => '[\x{0900}-\x{097f}]',
			'ne'  => '[\x{0900}-\x{097f}]',
		);
		$key = substr( $lang, 0, 2 );
		return isset( $map[ $key ] ) ? $map[ $key ] : ( isset( $map[ $lang ] ) ? $map[ $lang ] : '' );
	}

	/**
	 * Is this text already written in the target language's script?
	 *
	 * @param string $text Text.
	 * @param string $lang Target language.
	 * @return bool
	 */
	public static function looks_target_script( $text, $lang ) {
		$lang = (string) $lang;
		if ( '' === $lang || ( class_exists( 'MLOUNTR_Languages' ) && MLOUNTR_Languages::is_default( $lang ) ) ) {
			return false;
		}
		$re = self::target_script_regex( $lang );
		if ( '' === $re ) {
			return false;
		}
		if ( ! preg_match( '/' . $re . '/u', (string) $text ) ) {
			return false;
		}
		$letters = (int) preg_match_all( '/\p{L}/u', (string) $text );
		$target  = (int) preg_match_all( '/' . $re . '/u', (string) $text );
		return $letters > 0 && ( $target / $letters ) > 0.3;
	}

	/**
	 * Inline JavaScript / JSON blobs (Elementor config, escaped unicode data)
	 * that leaked into the page as text. Never translatable copy.
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function looks_like_code_blob( $text ) {
		$t = (string) $text;
		if ( preg_match( '/\\\\u[0-9a-fA-F]{4}/', $t ) ) {
			return true; // JSON-escaped unicode (\u0647\u0646\u0627...).
		}
		if ( preg_match( '/\bvar\s+[A-Za-z_$][A-Za-z0-9_$]*\s*=\s*[\{\[]/', $t ) ) {
			return true;
		}
		if ( preg_match( '/\bfunction\s*\(|=>\s*\{/', $t ) ) {
			return true;
		}
		$len = strlen( $t );
		if ( $len >= 120 ) {
			$punct = preg_match_all( '#["\'\{\}\[\]:;,=\\\\/]#', $t );
			if ( $punct / $len > 0.15 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Product models, SKUs, grades and technical codes (XL-FZ014, 6063-T5,
	 * IP65, 380V) are identifiers or units: they must never be translated.
	 * Only ASCII, no spaces, has both a letter and a digit, no lowercase.
	 *
	 * @param string $text Source text.
	 * @return bool
	 */
	public static function looks_like_code( $text ) {
		$t = trim( (string) $text );
		$len = strlen( $t );
		if ( $len < 4 || $len > 40 ) {
			return false;
		}
		if ( ! preg_match( '/^[A-Z0-9][A-Z0-9._\/-]*$/', $t ) ) {
			return false;
		}
		return (bool) preg_match( '/[0-9]/', $t ) && (bool) preg_match( '/[A-Z]/', $t );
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
	 * @param bool   $force      Skip the junk-source guards (store-as-is paths).
	 * @return int|false Row id.
	 */
	public static function put( $lang, $source, $translated, $context = 'content', $status = 2, $force = false ) {
		global $wpdb;

		// The default language is the source: it must never carry translations.
		if ( class_exists( 'MLOUNTR_Languages' ) && $lang === MLOUNTR_Languages::default_code() ) {
			return false;
		}

		$source     = self::normalize( $source );
		// The junk-source guards only apply when storing a translation.
		// An empty value means "delete this row": blocking it would leave
		// wrong-language rows (e.g. Chinese titles under Japanese) that the
		// user can never remove, because the same guard rejects the cleanup.
		if ( ! $force
			&& '' !== trim( (string) $translated )
			&& ( self::looks_like_markup( $source ) || self::looks_like_code( $source ) || self::looks_like_code_blob( $source ) || self::looks_target_script( $source, $lang ) )
		) {
			return false; // Raw HTML, model/SKU codes, JS blobs and translated text are never sources.
		}
		$translated = (string) $translated;
		$status     = $translated === '' ? 0 : (int) $status;
		$hash       = self::hash( $source );
		$tt         = self::translations_table();
		$string_id  = self::ensure_string( $hash, $source, $context );

		// Empty value = "untranslate": drop the row so the source shows again.
		if ( '' === trim( $translated ) ) {
			if ( class_exists( 'MLOUNTR_Cache' ) ) {
				MLOUNTR_Cache::mark_dirty( $lang );
			}
			$wpdb->delete( $tt, array( 'string_id' => $string_id, 'lang' => $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::gc_strings();
			return true;
		}

		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::mark_dirty( $lang );
		}

		$sql = $wpdb->prepare(
			"INSERT INTO {$tt} (string_id, lang, translated, status, source_type, updated_at)
			 VALUES (%d, %s, %s, %d, 'editor', %s)
			 ON DUPLICATE KEY UPDATE translated = VALUES(translated), status = VALUES(status),
				updated_at = VALUES(updated_at)",
			$string_id,
			$lang,
			$translated,
			$status,
			current_time( 'mysql' )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$ok = $wpdb->query( $sql );
		if ( false === $ok ) {
			return false;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tt} WHERE string_id = %d AND lang = %s", $string_id, $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		if ( self::looks_target_script( (string) $text, $lang ) ) {
			return false; // A translated paragraph is never a source block.
		}

		$hash  = md5( 'block:' . $text );
		$tt    = self::translations_table();
		$st    = self::strings_table();

		wp_cache_delete( 'mlountr_blk_' . $lang . '_' . $hash, 'mloun_translate' );

		$string_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.id FROM {$tt} t JOIN {$st} s ON s.id = t.string_id
				WHERE s.hash = %s AND t.lang = %s AND s.context = 'block' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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

		if ( $string_id ) {
			$wpdb->update( $tt, $data, array( 'id' => (int) $string_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$sid = self::ensure_string( $hash, $text, 'block' );
			if ( $sid ) {
				$data['string_id'] = $sid;
				$data['lang']      = $lang;
				$wpdb->insert( $tt, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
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
		$tt = self::translations_table();
		$st = self::strings_table();
		$n  = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$tt} WHERE lang = %s AND string_id IN (SELECT id FROM {$st} WHERE context = 'block')", $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		self::gc_strings();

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
			'html'    => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$base} AND TRIM(source) LIKE %s", $lang, '<%' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
			'code'    => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE lang = %s AND CHAR_LENGTH(source) BETWEEN 4 AND 40 AND BINARY source REGEXP %s AND BINARY source REGEXP %s AND BINARY source REGEXP %s", $lang, '^[A-Z0-9][A-Z0-9._/-]*$', '[0-9]', '[A-Z]' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
			'js'      => count( self::code_blob_ids( $lang ) ),
			'target'  => count( self::target_source_ids( $lang ) ),
			'wronglang' => count( self::wrong_language_ids( $lang ) ),
			'long'    => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$base} AND CHAR_LENGTH(source) > 300", $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
		);
	}

	/**
	 * Delete one paragraph translation (context = block).
	 *
	 * @param string $lang Language.
	 * @param string $text Source plain text (the block key).
	 * @return int Rows deleted.
	 */
	public static function block_delete( $lang, $text ) {
		global $wpdb;
		$text = (string) $text;
		if ( '' === trim( $text ) ) {
			return 0;
		}
		$tt   = self::translations_table();
		$st   = self::strings_table();
		$hash = md5( 'block:' . $text );
		wp_cache_delete( 'mlountr_blk_' . $lang . '_' . $hash, 'mloun_translate' );
		$n = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$tt} WHERE lang = %s AND string_id IN (SELECT id FROM {$st} WHERE hash = %s AND context = 'block')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$lang,
				$hash
			)
		);
		self::gc_strings();
		if ( $n ) {
			self::flush( $lang );
		}
		return (int) $n;
	}

	/**
	 * High-precision function words per language. Used to detect rows whose
	 * stored "source" is actually written in the target language (Spanish
	 * captured as source for Spanish) — the script-based check above cannot
	 * tell Latin-script languages apart, so word choice is the only signal.
	 * Words that also exist in English (a, no, in, an, on…) are deliberately
	 * excluded to keep false positives near zero.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static $latin_stopwords = array(
		'es' => array( 'el'=>1,'la'=>1,'los'=>1,'las'=>1,'de'=>1,'del'=>1,'que'=>1,'en'=>1,'se'=>1,'por'=>1,'con'=>1,'su'=>1,'más'=>1,'mas'=>1,'como'=>1,'pero'=>1,'sus'=>1,'este'=>1,'esta'=>1,'estos'=>1,'estas'=>1,'un'=>1,'una'=>1,'sobre'=>1,'entre'=>1,'cuando'=>1,'hasta'=>1,'donde'=>1,'ya'=>1,'al'=>1,'muy'=>1,'sin'=>1,'también'=>1,'tambien'=>1,'hay'=>1,'está'=>1,'son'=>1,'todo'=>1,'porque'=>1,'para'=>1,'mi'=>1,'tus'=>1,'nuestro'=>1,'puede'=>1,'pueden'=>1,'desde'=>1,'mismo'=>1,'misma'=>1,'antes'=>1,'después'=>1,'despues'=>1 ),
		'fr' => array( 'le'=>1,'la'=>1,'les'=>1,'des'=>1,'de'=>1,'du'=>1,'que'=>1,'et'=>1,'est'=>1,'pas'=>1,'pour'=>1,'avec'=>1,'sur'=>1,'son'=>1,'sa'=>1,'ses'=>1,'plus'=>1,'comme'=>1,'mais'=>1,'dans'=>1,'vous'=>1,'nous'=>1,'aux'=>1,'ce'=>1,'cette'=>1,'ces'=>1,'une'=>1,'sont'=>1,'être'=>1,'était'=>1,'leur'=>1,'leurs'=>1,'qui'=>1,'quoi'=>1,'dont'=>1 ),
		'de' => array( 'der'=>1,'die'=>1,'das'=>1,'und'=>1,'den'=>1,'von'=>1,'zu'=>1,'mit'=>1,'ist'=>1,'nicht'=>1,'ein'=>1,'eine'=>1,'auf'=>1,'für'=>1,'fur'=>1,'auch'=>1,'sind'=>1,'sich'=>1,'dem'=>1,'des'=>1,'ich'=>1,'sie'=>1,'wir'=>1,'oder'=>1,'als'=>1,'wird'=>1,'werden'=>1,'hat'=>1,'zum'=>1,'beim'=>1,'dass'=>1,'noch'=>1,'nur'=>1 ),
		'it' => array( 'il'=>1,'lo'=>1,'la'=>1,'le'=>1,'di'=>1,'che'=>1,'per'=>1,'non'=>1,'con'=>1,'una'=>1,'un'=>1,'sono'=>1,'più'=>1,'piu'=>1,'come'=>1,'ma'=>1,'su'=>1,'sua'=>1,'suo'=>1,'nel'=>1,'nella'=>1,'dello'=>1,'della'=>1,'delle'=>1,'degli'=>1,'dei'=>1,'anche'=>1,'alla'=>1,'allo'=>1,'questo'=>1,'questa'=>1,'sono'=>1,'dalla'=>1,'dalle'=>1 ),
		'pt' => array( 'o'=>1,'os'=>1,'as'=>1,'de'=>1,'que'=>1,'em'=>1,'para'=>1,'com'=>1,'não'=>1,'nao'=>1,'uma'=>1,'um'=>1,'por'=>1,'mais'=>1,'como'=>1,'mas'=>1,'seu'=>1,'sua'=>1,'nos'=>1,'nas'=>1,'dos'=>1,'das'=>1,'ao'=>1,'à'=>1,'também'=>1,'tambem'=>1,'está'=>1,'são'=>1,'sao'=>1,'este'=>1,'pelo'=>1,'pela'=>1,'pelos'=>1,'pelas'=>1 ),
		'en' => array( 'the'=>1,'of'=>1,'and'=>1,'to'=>1,'in'=>1,'is'=>1,'you'=>1,'that'=>1,'it'=>1,'he'=>1,'was'=>1,'for'=>1,'on'=>1,'are'=>1,'as'=>1,'with'=>1,'his'=>1,'they'=>1,'at'=>1,'be'=>1,'this'=>1,'have'=>1,'from'=>1,'or'=>1,'one'=>1,'had'=>1,'by'=>1,'what'=>1,'some'=>1,'we'=>1,'can'=>1,'out'=>1,'other'=>1,'were'=>1,'all'=>1,'there'=>1,'when'=>1,'up'=>1,'use'=>1,'your'=>1,'how'=>1,'said'=>1,'an'=>1,'each'=>1,'she'=>1,'which'=>1,'their'=>1,'them'=>1,'then'=>1,'than'=>1,'these'=>1,'also'=>1 ),
	);

	/**
	 * True when the text reads like it was written in the target language
	 * (rather than the default language) — detected via function-word
	 * frequency, which is the only signal for Latin-script pairs like
	 * English/Spanish that share an alphabet.
	 *
	 * @param string $text Candidate source text.
	 * @param string $lang Target language.
	 * @return bool
	 */
	public static function looks_like_target_language( $text, $lang ) {
		$lang = (string) $lang;
		if ( '' === $lang || ( class_exists( 'MLOUNTR_Languages' ) && MLOUNTR_Languages::is_default( $lang ) ) ) {
			return false;
		}
		$stop = isset( self::$latin_stopwords[ $lang ] ) ? self::$latin_stopwords[ $lang ] : array();
		if ( ! $stop ) {
			return false;
		}
		$text = trim( (string) $text );
		if ( '' === $text || ! preg_match( '/\p{L}/u', $text ) ) {
			return false;
		}
		$lower  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$words = preg_split( '/[^\p{L}\p{N}\'\-’]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || count( $words ) < 3 ) {
			return false;
		}
		$hits = 0;
		foreach ( $words as $w ) {
			if ( isset( $stop[ $w ] ) ) {
				++$hits;
			}
		}
		$n = count( $words );
		if ( ( $hits < 2 && ! ( $n >= 4 && $hits >= 1 ) ) || ( $hits / $n ) < 0.2 ) {
			return false;
		}
		// A text that uses the DEFAULT language's function words just as often
		// is default-language copy, not a captured translation.
		$def_code = class_exists( 'MLOUNTR_Languages' ) ? MLOUNTR_Languages::default_code() : '';
		if ( '' !== $def_code && isset( self::$latin_stopwords[ $def_code ] ) && $def_code !== $lang ) {
			$def_hits = 0;
			foreach ( $words as $w ) {
				if ( isset( self::$latin_stopwords[ $def_code ][ $w ] ) ) {
					++$def_hits;
				}
			}
			if ( $def_hits >= $hits ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Row ids in a language whose stored "source" is actually target-language text.
	 *
	 * @param string $lang Language.
	 * @return int[]
	 */
	private static function target_source_ids( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source FROM {$table} WHERE lang = %s", $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$ids   = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( self::looks_target_script( (string) $row['source'], $lang ) ) {
					$ids[] = (int) $row['id'];
				}
			}
		}
		return $ids;
	}

	/**
	 * Row ids whose source is written in the target language rather than the
	 * default one (function-word detection for Latin-script pairs).
	 *
	 * @param string $lang Language.
	 * @return int[]
	 */
	private static function wrong_language_ids( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source FROM {$table} WHERE lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )", $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$ids   = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( self::looks_like_target_language( (string) $row['source'], $lang ) ) {
					$ids[] = (int) $row['id'];
				}
			}
		}
		return $ids;
	}

	/**
	 * Row ids in a language whose source is a JavaScript/JSON blob.
	 *
	 * @param string $lang Language.
	 * @return int[]
	 */
	private static function code_blob_ids( $lang ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source FROM {$table} WHERE lang = %s", $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$ids   = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( self::looks_like_code_blob( (string) $row['source'] ) ) {
					$ids[] = (int) $row['id'];
				}
			}
		}
		return $ids;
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
		$tt    = self::translations_table();
		$st    = self::strings_table();
		$base  = "lang = %s AND status = 0 AND ( translated IS NULL OR translated = '' )";

		if ( 'gettext' === $scope ) {
			$sql = $wpdb->prepare( "DELETE FROM {$tt} WHERE {$base} AND string_id IN (SELECT id FROM {$st} WHERE context LIKE %s)", $lang, 'gettext:%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( 'html' === $scope ) {
			$sql = $wpdb->prepare( "DELETE FROM {$tt} WHERE {$base} AND string_id IN (SELECT id FROM {$st} WHERE TRIM(source) LIKE %s)", $lang, '<%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( 'target' === $scope ) {
			$ids     = self::target_source_ids( $lang );
			$deleted = 0;
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$in = implode( ',', array_map( 'intval', $chunk ) );
				$deleted += (int) $wpdb->query( "DELETE FROM {$tt} WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			}
			self::gc_strings();
			self::flush( $lang );
			return $deleted;
		} elseif ( 'wronglang' === $scope ) {
			// Sources written in the target language (Latin-script pairs the
			// script check cannot tell apart). Only untranslated rows: a row
			// the user already translated on purpose is left alone.
			$ids     = self::wrong_language_ids( $lang );
			$deleted = 0;
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$in = implode( ',', array_map( 'intval', $chunk ) );
				$deleted += (int) $wpdb->query( "DELETE FROM {$tt} WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			}
			self::gc_strings();
			self::flush( $lang );
			return $deleted;
		} elseif ( 'align' === $scope ) {
			// Insert an empty row for every source string missing in this
			// language. Legacy rows were created per language at different
			// times, so totals drifted apart; after aligning, every target
			// language covers the same source set. Existing rows are kept.
			$inserted = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$tt} (string_id, lang, translated, status, source_type, updated_at)
					 SELECT s.id, %s, '', 0, 'align', %s FROM {$st} s
					 WHERE NOT EXISTS (SELECT 1 FROM {$tt} t WHERE t.string_id = s.id AND t.lang = %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$lang,
					current_time( 'mysql' ),
					$lang
				)
			);
			self::flush( $lang );
			return $inserted;
		} elseif ( 'js' === $scope ) {
			$ids = self::code_blob_ids( $lang );
			$deleted = 0;
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$in = implode( ',', array_map( 'intval', $chunk ) );
				$deleted += (int) $wpdb->query( "DELETE FROM {$tt} WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			}
			self::gc_strings();
			self::flush( $lang );
			return $deleted;
		} elseif ( 'code' === $scope ) {
			// Case-sensitive ASCII code pattern (MySQL/MariaDB REGEXP on binary string).
			$sql = $wpdb->prepare( "DELETE FROM {$tt} WHERE lang = %s AND string_id IN (SELECT id FROM {$st} WHERE CHAR_LENGTH(source) BETWEEN 4 AND 40 AND BINARY source REGEXP %s AND BINARY source REGEXP %s AND BINARY source REGEXP %s)", $lang, '^[A-Z0-9][A-Z0-9._/-]*$', '[0-9]', '[A-Z]' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( 'long' === $scope ) {
			$sql = $wpdb->prepare( "DELETE FROM {$tt} WHERE {$base} AND string_id IN (SELECT id FROM {$st} WHERE CHAR_LENGTH(source) > 300)", $lang ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			return 0;
		}

		$deleted = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		self::gc_strings();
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
		$tt = self::translations_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$tt} WHERE lang = %s", $lang ) );
		self::gc_strings();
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
		return self::bulk_miss_langs( array( $lang ), $items, $type );
	}

	/**
	 * Batch-insert discovered strings for several languages at once. The
	 * source is stored once (shared across languages); every language gets
	 * its own pending translation row. Used by the scanner so one crawl of
	 * the default-language site feeds every target dictionary.
	 *
	 * @param array  $langs Languages.
	 * @param array  $items List of array( s, c ).
	 * @param string $type  Discovery source (scan/editor/import/manual).
	 * @return int
	 */
	public static function bulk_miss_langs( array $langs, array $items, $type = 'editor' ) {
		global $wpdb;
		$langs = array_values( array_filter( array_map( 'strval', $langs ) ) );
		if ( ! $items || ! $langs ) {
			return 0;
		}
		$tt  = self::translations_table();
		$now = current_time( 'mysql' );

		// A scan of a translated page sees translated text. If that text is
		// already a translation in this language it must not become a source.
		$probe   = array_slice( $items, 0, 200 );
		$sources = array();
		foreach ( $probe as $item ) {
			$sources[] = (string) $item['s'];
		}
		if ( $sources ) {
			$in    = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
			$table = self::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$known = $wpdb->get_col( $wpdb->prepare( "SELECT translated FROM {$table} WHERE translated <> '' AND translated IN ( {$in} )", $sources ) );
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

		$type = in_array( (string) $type, array( 'scan', 'editor', 'import', 'manual' ), true ) ? (string) $type : 'editor';

		// Strings first: one row per unique source, shared by all languages.
		$ids = array();
		foreach ( $probe as $item ) {
			$hash         = self::hash( $item['s'] );
			$ids[ $hash ] = self::ensure_string( $hash, $item['s'], isset( $item['c'] ) ? $item['c'] : 'content' );
		}

		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			foreach ( $langs as $lang ) {
				MLOUNTR_Cache::mark_dirty( $lang );
			}
		}

		$written = 0;
		foreach ( $langs as $lang ) {
			$rows = array();
			$vals = array();
			foreach ( $ids as $hash => $string_id ) {
				$rows[] = '(%d,%s,%s,%d,%s,%s)';
				array_push( $vals, $string_id, $lang, '', 0, $type, $now );
			}
			$sql = "INSERT INTO {$tt} (string_id,lang,translated,status,source_type,updated_at) VALUES "
				. implode( ',', $rows )
				. ' ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)';

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
			$written += (int) $wpdb->query( $wpdb->prepare( $sql, $vals ) );
		}
		return $written;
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
