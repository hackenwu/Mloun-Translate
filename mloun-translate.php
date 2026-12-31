<?php
/**
 * Plugin Name:       Mloun Translate
 * Plugin URI:        https://wordpress.org/plugins/mloun-translate/
 * Description:       Add extra languages without duplicating content — translations live in a dictionary and render at runtime, with a front-end visual editor.
 * Version: 0.99.249
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Mloun
 * Author URI:        https://mloun.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mloun-translate
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

define( 'MLOUNTR_DB_VERSION', '5' );
define( 'MLOUNTR_VERSION', '0.99.249' );
define( 'MLOUNTR_FILE', __FILE__ );
define( 'MLOUNTR_DIR', plugin_dir_path( __FILE__ ) );
define( 'MLOUNTR_URL', plugin_dir_url( __FILE__ ) );

// Free tier: target languages allowed besides the default one.


/* MLOUNTR mbstring fallback: hosts without the extension must not fatal. */
if ( ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $str, $encoding = null ) { // phpcs:ignore
		return strlen( (string) $str );
	}
}
if ( ! function_exists( 'mb_substr' ) ) {
	function mb_substr( $str, $start, $length = null, $encoding = null ) { // phpcs:ignore
		return null === $length ? substr( (string) $str, $start ) : substr( (string) $str, $start, $length );
	}
}
if ( ! function_exists( 'mb_strtolower' ) ) {
	function mb_strtolower( $str, $encoding = null ) { // phpcs:ignore
		return strtolower( (string) $str );
	}
}
if ( ! function_exists( 'mb_strtoupper' ) ) {
	function mb_strtoupper( $str, $encoding = null ) { // phpcs:ignore
		return strtoupper( (string) $str );
	}
}
if ( ! function_exists( 'mb_strpos' ) ) {
	function mb_strpos( $haystack, $needle, $offset = 0, $encoding = null ) { // phpcs:ignore
		return strpos( (string) $haystack, (string) $needle, $offset );
	}
}

require_once MLOUNTR_DIR . 'includes/class-mt-languages.php';

// Translations ship inside the plugin (languages/), so load them explicitly —
// wp.org language packs are not involved. English is the source language.
require_once MLOUNTR_DIR . 'includes/class-mt-store.php';
require_once MLOUNTR_DIR . 'includes/class-mt-cache.php';
require_once MLOUNTR_DIR . 'includes/class-mt-scan.php';
require_once MLOUNTR_DIR . 'includes/class-mt-interface.php';
require_once MLOUNTR_DIR . 'includes/class-mt-router.php';
require_once MLOUNTR_DIR . 'includes/class-mt-translator.php';
require_once MLOUNTR_DIR . 'includes/class-mt-auto.php';
require_once MLOUNTR_DIR . 'includes/class-mt-elementor.php';
require_once MLOUNTR_DIR . 'includes/class-mt-seo.php';
require_once MLOUNTR_DIR . 'includes/class-mt-forms.php';
require_once MLOUNTR_DIR . 'includes/class-mt-editor.php';
require_once MLOUNTR_DIR . 'includes/class-mt-rest.php';
require_once MLOUNTR_DIR . 'includes/class-mt-jobs.php';
// Image ALT text: WordPress renders <img> via wp_get_attachment_image(), which
// never passes through the HTML buffer, so translate the attributes directly.
add_filter( 'wp_get_attachment_image_attributes', array( 'MLOUNTR_Translator', 'image_attributes' ), 10, 3 );

require_once MLOUNTR_DIR . 'includes/class-mt-switcher.php';
require_once MLOUNTR_DIR . 'includes/class-mt-menu.php';
require_once MLOUNTR_DIR . 'includes/class-mt-admin.php';

/**
 * Current language code.
 *
 * @return string
 */
function mlountr_current_lang() {
	return MLOUNTR_Router::current();
}

/**
 * Default language code.
 *
 * @return string
 */
function mlountr_default_lang() {
	return MLOUNTR_Languages::default_code();
}

/**
 * Whether the current request needs translating.
 *
 * @return bool
 */
function mlountr_is_translating() {
	return MLOUNTR_Router::is_translating();
}

/**
 * Translate a single string (never HTML).
 *
 * @param string $text    Source text.
 * @param string $context Coarse context bucket.
 * @return string
 */
function mlountr_t( $text, $context = 'content' ) {
	return MLOUNTR_Translator::translate( $text, $context );
}

/**
 * Translate every text node inside an HTML fragment.
 *
 * @param string $html    HTML fragment.
 * @param string $context Context bucket.
 * @return string
 */
function mlountr_t_html( $html, $context = 'content' ) {
	return MLOUNTR_Translator::translate_html( $html, $context );
}

/**
 * Bootstrap.
 */

/**
 * Queue inline JS so it is printed through wp_add_inline_script().
 *
 * @param string $js Raw JavaScript.
 * @return void
 */
function mlountr_collect_js( $js ) {
	if ( ! isset( $GLOBALS['mlountr_inline_js'] ) ) {
		$GLOBALS['mlountr_inline_js'] = array();
	}
	$GLOBALS['mlountr_inline_js'][] = (string) $js;
}

add_action(
	'admin_print_footer_scripts', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	function () {
		foreach ( (array) ( $GLOBALS['mlountr_inline_js'] ?? array() ) as $js ) {
			if ( '' !== trim( $js ) ) {
				wp_add_inline_script( 'mlountr-admin', $js );
			}
		}
	},
	10
);


/**
 * Temporary diagnostic: print the last fatal error for our own admin-post
 * requests instead of dying with a blank page.
 *
 * @return void
 */
function mlountr_fatal_probe() {
	$mlountr_act = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	if ( '' === $mlountr_act || 0 !== strpos( $mlountr_act, 'mlountr_' ) ) {
		return;
	}
	register_shutdown_function(
		function () {
			$err = error_get_last();
			if ( ! $err || ! in_array( (int) $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
				return;
			}
			echo '<pre style="background:#fff;color:#111;padding:24px;font:13px/1.6 monospace">';
			echo esc_html( $err['message'] . "
" . $err['file'] . ':' . $err['line'] );
			echo '</pre>';
		}
	);
}
add_action( 'admin_init', 'mlountr_fatal_probe', 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

// Register text-domain hooks at file-load time: WooCommerce and the theme
// load their .mo files on plugins_loaded, before our bootstrap runs.
if ( class_exists( 'MLOUNTR_Cache' ) ) {
	MLOUNTR_Cache::init(); // early
}

/**
 * Load the bundled own-domain translation when the site has no language pack.
 *
 * load_plugin_textdomain() is discouraged for wordpress.org plugins (WordPress
 * loads hosted language packs on its own), so the bundled file is opened by
 * path instead. The bundled file is the source of truth: it ships with the
 * release and is always in sync with the UI strings. A wordpress.org pack can
 * lag behind a release, which would leave brand-new strings untranslated —
 * therefore the bundled file wins whenever it exists, and the pack is only a
 * fallback for locales we do not bundle.
 *
 * @return void
 */
function mlountr_load_bundled_translations() {
	$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
	if ( ! $locale ) {
		return;
	}
	$bundled = MLOUNTR_DIR . 'languages/mloun-translate-' . $locale . '.mo';
	if ( file_exists( $bundled ) ) {
		unload_textdomain( 'mloun-translate' );
		load_textdomain( 'mloun-translate', $bundled );
		return;
	}
	if ( is_textdomain_loaded( 'mloun-translate' ) ) {
		return;
	}
}

function mlountr_bootstrap() {
	add_action( 'admin_init', 'mlountr_load_bundled_translations', 1 );
	MLOUNTR_Router::init();
	MLOUNTR_Jobs::init();
	MLOUNTR_Router::detect();
	MLOUNTR_Translator::init();
	MLOUNTR_Auto::init();
	add_action( 'wp_footer', array( 'MLOUNTR_Translator', 'fix_links_script' ), 99 );
	MLOUNTR_Elementor::init();
	MLOUNTR_Cache::init();
	MLOUNTR_SEO::init();
	MLOUNTR_Forms::init();
	MLOUNTR_Editor::init();
	MLOUNTR_REST::init();
	if ( class_exists( 'MLOUNTR_Cache' ) && method_exists( 'MLOUNTR_Cache', 'maybe_migrate' ) ) {
		MLOUNTR_Cache::maybe_migrate();
	}
	add_action( 'admin_init', 'mlountr_maybe_upgrade', 1 );
	add_action( 'admin_init', 'mlountr_migrate_menu_meta', 2 );
	// Rebuild compiled dictionaries after a save (debounced) and via cron.
add_action(
	'shutdown',
	function () {
		// Rebuilding a dictionary loads every row of a language. Doing that at the
		// end of a short AJAX/REST request (Plugin Check, heartbeat, admin-ajax)
		// is what produces a "critical error" on shared hosts, so defer it.
		if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::flush_dirty();
		}
	},
	100
);
add_action(
	'mlountr_dict_rebuild',
	function () {
		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::flush_dirty( true );
		}
	}
);
add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'mlountr_dict_rebuild' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'mlountr_dict_rebuild' );
		}
	}
);

MLOUNTR_Switcher::init();
	MLOUNTR_Menu::init();
	MLOUNTR_Scan::init();

	if ( is_admin() ) {
		MLOUNTR_Admin::init();
	}
}
add_action( 'plugins_loaded', 'mlountr_bootstrap', 1 );

/**
 * Activation.
 */

/**
 * Rename tables and options created by pre-0.96.0 builds (mt_* prefix).
 *
 * Runs on activation only; the old names are kept if the new one already has data.
 *
 * @return void
 */

/**
 * Run the legacy rename once per version, even on plugin update (activation
 * hooks do not fire when a plugin is replaced via the updater).
 *
 * @return void
 */
function mlountr_maybe_upgrade() {
	// Schema work must never run inside AJAX, REST or cron: those requests are
	// short-lived and a dbDelta pass there shows up as a "critical error".
	if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return;
	}
	if ( get_option( 'mlountr_db_version' ) === MLOUNTR_DB_VERSION ) {
		return;
	}
	mlountr_migrate_legacy();
	if ( ! MLOUNTR_Store::install() ) {
		return; // migration rolled back: keep the v4 schema, retry next request
	}
	// Cache file names are salted, so anything written by an older build is
	// unreachable: drop it and let the dictionaries rebuild on the next page.
	if ( class_exists( 'MLOUNTR_Cache' ) ) {
		MLOUNTR_Cache::clear();
		if ( class_exists( 'MLOUNTR_Languages' ) ) {
			foreach ( (array) MLOUNTR_Languages::codes() as $mt_code ) {
				MLOUNTR_Cache::mark_dirty( $mt_code );
			}
		}
		if ( method_exists( 'MLOUNTR_Cache', 'maybe_migrate' ) ) {
			MLOUNTR_Cache::maybe_migrate();
		}
	}
	update_option( 'mlountr_db_version', MLOUNTR_DB_VERSION, false );
}

/**
 * Rename the legacy menu-item meta key once.
 */
function mlountr_migrate_menu_meta() {
	if ( '1' === (string) get_option( 'mlountr_menu_meta_v2', '' ) ) {
		return;
	}
	global $wpdb;
	$wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_key = '_mlountr_lang' WHERE meta_key = '_mt_lang'" ); // phpcs:ignore WordPress.DB
	update_option( 'mlountr_menu_meta_v2', '1', false );
}

function mlountr_migrate_legacy() {
	global $wpdb;

	$tables = array(
		$wpdb->prefix . 'mt_strings' => $wpdb->prefix . 'mlountr_strings',
		$wpdb->prefix . 'mt_seo'     => $wpdb->prefix . 'mlountr_seo',
	);

	foreach ( $tables as $old => $new ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$has_old = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$has_new = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) );
		if ( $has_old && ! $has_new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
		} elseif ( $has_old && $has_new && false !== strpos( $new, 'strings' ) ) {
			// The new table already exists (created by a previous build), so the
			// rename above is impossible: copy the legacy rows over instead.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" );
			if ( 0 === $rows ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				// Explicit column list: legacy tables were created with a different column order,
				// so "SELECT *" would shift values into the wrong columns.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( "INSERT IGNORE INTO `{$new}` (hash, lang, context, source, translated, status, updated_at, source_type) SELECT hash, lang, context, source, translated, status, updated_at, source_type FROM `{$old}`" );
			}
		}
	}

	$options = array( 'settings', 'dict_meta', 'dict_manifest', 'dict_notice' );
	foreach ( $options as $suffix ) {
		$old = get_option( 'mt_' . $suffix, null );
		if ( null !== $old && false === get_option( 'mlountr_' . $suffix, false ) ) {
			update_option( 'mlountr_' . $suffix, $old, false );
		}
	}
}

function mlountr_activate() {
	mlountr_migrate_legacy();
	MLOUNTR_Store::install();
	MLOUNTR_Languages::ensure_defaults();
}
register_activation_hook( __FILE__, 'mlountr_activate' );

/**
 * Deactivation: flush rewrite/runtime caches only. Data is preserved.
 */
function mlountr_deactivate() {
	wp_cache_flush();
}
register_deactivation_hook( __FILE__, 'mlountr_deactivate' );

add_action( 'plugins_loaded', array( 'MLOUNTR_Store', 'maybe_upgrade' ), 0 );
