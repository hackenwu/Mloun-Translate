<?php
/**
 * Front-end translation editor.
 *
 * The editor never rewrites markup server-side. It ships the strings that were
 * produced for this page together with their translations, and the browser
 * matches rendered text nodes against that payload. Saving writes to the
 * dictionary and patches the DOM in place.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Editor
 */
class MLOUNTR_Editor {

	/**
	 * Whether the editor is enabled for this request.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'detect' ), 1 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 99 );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 5 );
	}

	/**
	 * Detect ?mt_edit=1 and validate capability.
	 */
	public static function detect() {
		if ( empty( $_GET['mlountr_edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! self::can_edit() ) {
			return;
		}

		/** This filter is documented in admin_bar(). */
		$targets = (array) apply_filters( 'mlountr_editor_targets', MLOUNTR_Languages::targets() );
		if ( ! $targets ) {
			return;
		}

		// Editor requested on the default language: bounce to the first target.
		if ( MLOUNTR_Languages::is_default( MLOUNTR_Router::current() ) ) {
			$url = MLOUNTR_Router::url_for( $targets[0] );
			$url = add_query_arg( 'mlountr_edit', '1', $url );
			wp_safe_redirect( $url );
			exit;
		}

		self::$active = true;
		MLOUNTR_Router::set_editor( true );
		// Re-parse the URI now that this request is known to be an editor page.
		MLOUNTR_Router::redetect();
	}

	/**
	 * Capability check.
	 *
	 * @return bool
	 */
	public static function can_edit() {
		/**
		 * Capability required to open the front-end editor.
		 *
		 * PRO swaps this for its translator role.
		 *
		 * @param string $capability Capability name.
		 */
		$capability = (string) apply_filters( 'mlountr_editor_capability', 'edit_posts' );
		if ( ! current_user_can( $capability ) ) {
			return false;
		}
		/**
		 * Final say on opening the front-end editor for the current language.
		 *
		 * PRO restricts reviewers to their assigned languages.
		 *
		 * @param bool $allowed Allowed by default.
		 */
		return (bool) apply_filters( 'mlountr_editor_can_edit', true );
	}

	/**
	 * Load the plugin's own text domain in the editing user's profile language.
	 *
	 * WP keeps one Translations object per text domain (not per locale), so
	 * switch_to_locale() alone never re-translates a plugin domain on the
	 * front-end. Reload ours explicitly: wordpress.org language pack first,
	 * bundled file as fallback.
	 *
	 * @return bool Whether the domain was reloaded.
	 */
	public static function load_user_locale_domain() {
		// Raw profile language. determine_locale() is filtered by this plugin
		// to the *page* language on translated URLs, and get_user_locale()
		// falls back to the site locale — neither reflects the profile.
		$locale = (string) get_user_meta( get_current_user_id(), 'locale', true );
		if ( '' === $locale ) {
			$locale = (string) get_option( 'WPLANG' );
		}
		if ( '' === $locale ) {
			$locale = 'en_US';
		}

		$mo = WP_LANG_DIR . '/plugins/mloun-translate-' . $locale . '.mo';
		if ( ! file_exists( $mo ) ) {
			$mo = MLOUNTR_DIR . 'languages/mloun-translate-' . $locale . '.mo';
		}

		unload_textdomain( 'mloun-translate' );
		if ( file_exists( $mo ) ) {
			load_textdomain( 'mloun-translate', $mo );
		} else {
			// Mark the domain loaded-but-empty so just-in-time loading cannot
			// pull the page-language translation back in.
			global $l10n;
			$l10n['mloun-translate'] = new NOOP_Translations();
		}

		return true;
	}

	/**
	 * Admin bar entry.
	 *
	 * @param WP_Admin_Bar $bar Bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::can_edit() || is_admin() ) {
			return;
		}
		self::load_user_locale_domain();
		/**
		 * Languages shown in the admin bar editor menu.
		 *
		 * PRO narrows this list to the reviewer's assigned languages.
		 *
		 * @param string[] $targets Target language codes.
		 */
		$targets = (array) apply_filters( 'mlountr_editor_targets', MLOUNTR_Languages::targets() );
		if ( ! $targets ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'mt-editor',
				'title' => '<span class="ab-icon dashicons dashicons-translation" style="top:2px"></span> Mloun Translate',
				'href'  => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $targets[0] ) ),
			)
		);

		foreach ( $targets as $code ) {
			$bar->add_node(
				array(
					'parent' => 'mt-editor',
					'id'     => 'mt-editor-' . $code,
					'title'  => sprintf(
						/* translators: %s: language name */
						__( 'Translate into %s', 'mloun-translate' ),
						MLOUNTR_Languages::native( $code )
					),
					'href'   => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $code ) ),
				)
			);
		}

		if ( current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'mt-editor',
					'id'     => 'mt-editor-manage',
					'title'  => __( 'Translation manager', 'mloun-translate' ),
					'href'   => admin_url( 'admin.php?page=mloun-translate' ),
				)
			);
		}
	}

	/**
	 * Enqueue editor assets.
	 */
	public static function assets() {
		if ( ! self::$active ) {
			return;
		}
		wp_enqueue_style(
			'mt-editor',
			MLOUNTR_URL . 'assets/css/editor.css',
			array(),
			MLOUNTR_VERSION
		);
		// The image picker is self-contained; loading wp.media here only pulled
		// in admin UI styles the theme could fight with.

		wp_enqueue_script(
			'mt-editor',
			MLOUNTR_URL . 'assets/js/editor.js',
			array(),
			MLOUNTR_VERSION,
			true
		);
	}

	/**
	 * Editor UI strings, translated into the editing user's profile language.
	 *
	 * The front-end normally uses the site locale; the editor must follow the
	 * user profile instead, so footer() wraps everything in switch_to_locale().
	 *
	 * @return array<string,string>
	 */
	private static function i18n_strings() {
		return array(
			'setDone'          => __( '✓ Set', 'mloun-translate' ),
			'setTodo'          => __( 'Not set', 'mloun-translate' ),
			'chooseImage'      => __( 'Choose image', 'mloun-translate' ),
			'restoreImage'     => __( 'Restore original', 'mloun-translate' ),
			'imageUpdated'     => __( 'Image updated', 'mloun-translate' ),
			/* translators: %s: error message */
			'saveFailed'       => __( 'Save failed: %s', 'mloun-translate' ),
			'loading'          => __( 'Loading…', 'mloun-translate' ),
			'noImages'         => __( 'No images found', 'mloun-translate' ),
			'loadFailed'       => __( 'Load failed — please refresh the page', 'mloun-translate' ),
			'uploading'        => __( 'Uploading…', 'mloun-translate' ),
			'uploadFailed'     => __( 'Upload failed', 'mloun-translate' ),
			/* translators: %s: language code */
			'sourceLang'       => __( 'Source language (%s)', 'mloun-translate' ),
			'seoTitle'         => __( 'Title', 'mloun-translate' ),
			'seoDesc'          => __( 'Description', 'mloun-translate' ),
			'machineTranslate' => __( 'Auto translate', 'mloun-translate' ),
			'translating'      => __( 'Translating…', 'mloun-translate' ),
			'mtNotConfigured'  => __( 'Machine translation failed: no provider configured', 'mloun-translate' ),
			'mtFilled'         => __( 'Machine translation filled in — review it, then save', 'mloun-translate' ),
			'mtFailed'         => __( 'Machine translation failed', 'mloun-translate' ),
			'seoSaved'         => __( 'SEO saved', 'mloun-translate' ),
			/* translators: %s: language name */
			'inputPh'          => __( 'Enter %s translation…', 'mloun-translate' ),
			/* translators: %s: language name */
			'fullSegment'      => __( 'Full segment · %s', 'mloun-translate' ),
			'fullLabel'        => __( 'Translation (keep formatting tags such as <strong>)', 'mloun-translate' ),
			'translation'      => __( 'Translation', 'mloun-translate' ),
			'fullPhRich'       => __( 'Full-segment translation — keep the tags as they are', 'mloun-translate' ),
			'fullPh'           => __( 'Full-segment translation', 'mloun-translate' ),
			'mtFull'           => __( 'Translate whole segment', 'mloun-translate' ),
			'onlyThis'         => __( 'Edit only this string', 'mloun-translate' ),
			'sourceCode'       => __( 'Source code', 'mloun-translate' ),
			'mtDoneCheck'      => __( 'Translated — the tag count changed, please check', 'mloun-translate' ),
			'mtDone'           => __( 'Translated — review it, then save', 'mloun-translate' ),
			/* translators: %s: error message */
			'mtFailedPrefix'   => __( 'Machine translation failed: %s', 'mloun-translate' ),
			'cleared'          => __( 'Translation cleared — original restored', 'mloun-translate' ),
			'savedUpdated'     => __( 'Saved — page updated', 'mloun-translate' ),
			'expandFull'       => __( 'Expand to full segment ▸', 'mloun-translate' ),
			/* translators: %d: number of languages */
			'savedLangs'       => __( 'Saved (%d languages)', 'mloun-translate' ),
			/* translators: %1$d: total strings, %2$d: untranslated strings */
			'pageStat'         => __( '%1$d strings · %2$d to translate', 'mloun-translate' ),
			/* translators: %1$d: total strings */
			'pageStatAll'      => __( '%1$d strings · all translated', 'mloun-translate' ),
			'scanOn'           => __( 'Scan mode: click any text to translate it', 'mloun-translate' ),
			'scanOff'          => __( 'Scan mode off', 'mloun-translate' ),
			'noPending'        => __( 'Nothing left to translate on this page', 'mloun-translate' ),
			/* translators: %d: number of new translations */
			'batchDone'        => __( 'Machine translation finished: %d new · refresh to see everything', 'mloun-translate' ),
			'refreshPage'      => __( 'Refresh page', 'mloun-translate' ),
			/* translators: %1$d: done count, %2$d: total count */
			'batchProgress'    => __( 'Translating… %1$d / %2$d done', 'mloun-translate' ),
			/* translators: %d: total pending strings */
			'batchEmpty'       => __( 'Machine translation finished: the provider returned nothing (0 / %d) — check the provider and API key under Auto translation', 'mloun-translate' ),
			'close'            => __( 'Close', 'mloun-translate' ),
			'noTranslatable'   => __( 'There is no translatable text here', 'mloun-translate' ),
			'editTranslation'  => __( 'Edit translation', 'mloun-translate' ),
			'cantOpen'         => __( 'Could not open the editor for this element', 'mloun-translate' ),
			'emptySource'      => __( 'Source text is empty — nothing to save', 'mloun-translate' ),
			'modeFull'         => __( 'Full segment', 'mloun-translate' ),
			'modeSplit'        => __( 'Split into fragments', 'mloun-translate' ),
			'segNoteBlock'     => __( 'A full-segment translation is active and takes priority. Save the fragments you need below, then choose “Use fragment translations” to show them on the page.', 'mloun-translate' ),
			'segUseFragments'  => __( 'Use fragment translations', 'mloun-translate' ),
			'segBackFull'      => __( 'Back to full segment', 'mloun-translate' ),
			'segSave'          => __( 'Save fragments', 'mloun-translate' ),
			'segSaved'         => __( 'Fragments saved — reloading', 'mloun-translate' ),
			'segDeleted'       => __( 'Full-segment translation removed — showing fragment translations', 'mloun-translate' ),
			'segNoFrags'       => __( 'No editable text fragments found in this paragraph', 'mloun-translate' ),
			'segConfirm'       => __( 'Remove this paragraph\'s full-segment translation so fragment translations are shown?', 'mloun-translate' ),
			'richLink'         => __( 'Link', 'mloun-translate' ),
			'richClear'        => __( 'Clear formatting', 'mloun-translate' ),
			'richLinkPrompt'   => __( 'Link URL (empty removes the link):', 'mloun-translate' ),
		);
	}

	/**
	 * Print payload and UI shell.
	 */
	public static function footer() {
		if ( ! self::$active ) {
			return;
		}

		// The editor UI follows the editing user's profile language, not the
		// site locale (the front-end would otherwise always use the site one).
		self::load_user_locale_domain();

		$seen    = MLOUNTR_Translator::seen();
		$targets = MLOUNTR_Languages::targets();
		$maps    = array();
		foreach ( $targets as $code ) {
			$maps[ $code ] = MLOUNTR_Store::map( $code );
			// Let PRO glossary / review filters seed protected terms so they are
			// not listed as pending (and never sent to machine translation).
			$maps[ $code ] = (array) apply_filters( 'mlountr_dictionary', $maps[ $code ], $code );
		}
		$entries = array();
		foreach ( $seen as $source => $row ) {
			// Never list HTML markup or JS/JSON blobs as translatable copy.
			if ( MLOUNTR_Store::looks_like_markup( $source ) || MLOUNTR_Store::looks_like_code_blob( $source ) ) {
				continue;
			}
			$hash = MLOUNTR_Store::hash( $source );
			$tr   = array();
			foreach ( $targets as $code ) {
				$tr[ $code ] = isset( $maps[ $code ][ $hash ] ) ? (string) $maps[ $code ][ $hash ] : '';
			}
			$current     = MLOUNTR_Router::current();
			$entries[]   = array(
				's'  => $source,
				't'  => isset( $tr[ $current ] ) ? $tr[ $current ] : (string) $row['t'],
				'c'  => (string) $row['c'],
				'tr' => $tr,
			);
		}

		$stats = MLOUNTR_Store::stats( MLOUNTR_Router::current() );

		$data = array(
			'restUrl'   => esc_url_raw( rest_url( 'mloun-translate/v1/' ) ),
			'mediaUrl'  => esc_url_raw( rest_url( 'wp/v2/media' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'lang'      => MLOUNTR_Router::current(),
			'defaultLang' => MLOUNTR_Languages::default_code(),
			'langName'  => MLOUNTR_Languages::native( MLOUNTR_Router::current() ),
			'languages' => array_map(
				function ( $code ) {
					return array(
						'code'   => $code,
						'name'   => MLOUNTR_Languages::native( $code ),
						'url'    => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $code ) ),
						'active' => $code === MLOUNTR_Router::current(),
					);
				},
				MLOUNTR_Languages::targets()
			),
			'entries'   => $entries,
			'blocks'    => MLOUNTR_Translator::blocks(),
			'stats'     => $stats,
			'adminUrl'  => admin_url( 'admin.php?page=mloun-translate' ),
			'autoTranslate' => (bool) MLOUNTR_Languages::get( 'auto_provider' ),
			'editMode'  => (string) MLOUNTR_Languages::get( 'edit_mode' ) ?: 'pencil',
			'translateNumbers' => ! empty( MLOUNTR_Languages::get( 'translate_numbers' ) ),
			'images'    => true,
			'mediaTitle' => __( 'Choose image', 'mloun-translate' ),
			'mediaBtn'  => __( 'Use this image', 'mloun-translate' ),
			'i18n'      => self::i18n_strings(),
		);
		?>
		<!--MTEDS-->
		<div id="mt-editor-root" class="mt-editor-root" data-boot="<?php echo esc_attr( base64_encode( (string) wp_json_encode( $data ) ) ); ?>">
			<div class="mt-bar">
				<span class="mt-bar-brand">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 5h7M7 5c0 5-2 8-4 9"/><path d="M5 9c1 2 3 4 5 5"/><path d="m13 20 4-11 4 11"/><path d="M14.5 16h5"/></svg>
					Mloun Translate
				</span>
				<span class="mt-bar-lang" id="mt-bar-lang"><?php echo esc_html( MLOUNTR_Languages::native( MLOUNTR_Router::current() ) ); ?></span>
				<span class="mt-bar-sep"></span>
				<button type="button" class="mt-btn" id="mt-toggle-scan"><?php esc_html_e( 'Scan mode', 'mloun-translate' ); ?></button>
				<button type="button" class="mt-btn" id="mt-auto" <?php echo MLOUNTR_Languages::get( 'auto_provider' ) ? '' : 'disabled'; ?>><?php esc_html_e( 'Auto translate page', 'mloun-translate' ); ?></button>
				<span class="mt-bar-stat" id="mt-stat"></span>
				<span class="mt-bar-spacer"></span>
				<button type="button" class="mt-btn" id="mt-seo"><?php esc_html_e( 'SEO', 'mloun-translate' ); ?></button>
				<a class="mt-btn mt-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mloun-translate' ) ); ?>"><?php esc_html_e( 'Manager', 'mloun-translate' ); ?></a>
				<button type="button" class="mt-btn mt-btn-exit" id="mt-exit"><?php esc_html_e( 'Exit editor', 'mloun-translate' ); ?></button>
			</div>
			<div class="mt-panel" id="mt-panel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title"><?php esc_html_e( 'Translate', 'mloun-translate' ); ?></span>
					<span class="mt-panel-ctx" id="mt-ctx"></span>
					<span role="button" tabindex="0" class="mt-x" id="mt-x">&times;</span>
				</div>
				<label class="mt-label"><?php esc_html_e( 'Source', 'mloun-translate' ); ?></label>
				<div class="mt-source" id="mt-source"></div>
				<div id="mt-fields"></div>
				<div class="mt-panel-foot">
					<span class="mt-hint">Ctrl/⌘ + Enter</span>
					<button type="button" class="mt-btn mt-btn-primary" id="mt-save"><?php esc_html_e( 'Save', 'mloun-translate' ); ?></button>
				</div>
			</div>
			<div class="mt-panel mt-imgpanel" id="mt-imgpanel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title"><?php esc_html_e( 'Image', 'mloun-translate' ); ?></span>
					<span class="mt-panel-ctx" id="mt-img-ctx"></span>
				</div>
					<div class="mt-img-tabs">
						<span class="mt-img-tab is-on" id="mt-tab-img" role="button" tabindex="0"><?php esc_html_e( 'Image', 'mloun-translate' ); ?></span>
						<span class="mt-img-tab" id="mt-tab-alt" role="button" tabindex="0"><?php esc_html_e( 'ALT text', 'mloun-translate' ); ?></span>
					</div>
					<div id="mt-alt-sec" class="mt-alt-row" hidden>
						<div class="mt-alt-head">
							<label><?php esc_html_e( 'ALT text', 'mloun-translate' ); ?></label>
							<span class="mt-btn mt-btn-sm" id="mt-img-alt-save" role="button" tabindex="0"><?php esc_html_e( 'Save all', 'mloun-translate' ); ?></span>
						</div>
						<div class="mt-alt-rows" id="mt-alt-rows"></div>
					</div>
				<div id="mt-img-sec"><div id="mt-img-fields"></div></div>
				<span role="button" tabindex="0" class="mt-x" id="mt-img-x">&times;</span>
				<p class="mt-img-hint"><?php esc_html_e( 'Choosing an image saves it immediately and only affects the language being edited; exit the editor to see it on the front-end.', 'mloun-translate' ); ?></p>
			</div>
			<div class="mt-panel mt-seopanel" id="mt-seopanel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title"><?php esc_html_e( 'SEO title / description', 'mloun-translate' ); ?></span>
					<span class="mt-panel-ctx" id="mt-seo-ctx"></span>
					<span role="button" tabindex="0" class="mt-x" id="mt-seo-x">&times;</span>
					</div>
					<p class="mt-seo-hint"><?php echo wp_kses_post( __( 'Set <code>&lt;title&gt;</code> and meta description per language. Leave it empty to use the translated page title automatically; the default language keeps the site settings.', 'mloun-translate' ) ); ?></p>
					<div id="mt-seo-fields"></div>
					<div class="mt-panel-foot">
					<span class="mt-hint"><?php esc_html_e( 'Recommended: title ≤ 60 characters, description ≤ 160 characters', 'mloun-translate' ); ?></span>
					<button type="button" class="mt-btn mt-btn-primary" id="mt-seo-save"><?php esc_html_e( 'Save', 'mloun-translate' ); ?></button>
				</div>
			</div>
			<div class="mt-toast" id="mt-toast" hidden></div>

			<div class="mt-picker" id="mt-picker" hidden>
				<div class="mt-picker-head">
					<input type="search" id="mt-picker-search" placeholder="<?php echo esc_attr__( 'Search images…', 'mloun-translate' ); ?>" autocomplete="off" />
					<label class="mt-picker-upload"><?php esc_html_e( 'Upload', 'mloun-translate' ); ?><input type="file" id="mt-picker-file" accept="image/*" hidden /></label>
					<button type="button" class="mt-picker-x" id="mt-picker-x" aria-label="<?php echo esc_attr__( 'Close', 'mloun-translate' ); ?>">&times;</span>
				</div>
				<div class="mt-picker-grid" id="mt-picker-grid"></div>
			</div>
		</div>
		<!--MTEDE-->
		<?php
	}
}
