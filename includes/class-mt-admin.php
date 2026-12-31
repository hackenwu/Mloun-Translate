<?php
/**
 * Admin screens: translation manager, settings, tools.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_Admin
 */
class MLOUNTR_Admin {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'in_admin_footer', array( __CLASS__, 'close_body' ), 1 );
		add_action( 'admin_init', array( __CLASS__, 'quiet_notices' ), 999 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mlountr_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_mlountr_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_mlountr_import', array( __CLASS__, 'import_csv' ) );
		add_action( 'admin_post_mlountr_dict', array( __CLASS__, 'dict_tool' ) );
		add_action( 'admin_post_mlountr_po', array( __CLASS__, 'export_po' ) );
		add_action( 'admin_post_mlountr_delete_lang', array( __CLASS__, 'delete_lang' ) );
		add_action( 'wp_ajax_mlountr_test_provider', array( __CLASS__, 'ajax_test_provider' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MLOUNTR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=mloun-translate-settings' ) ) . '">' . esc_html__( 'Settings', 'mloun-translate' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Mloun Translate', 'mloun-translate' ),
			__( 'Mloun Translate', 'mloun-translate' ),
			'edit_posts',
			'mloun-translate',
			array( __CLASS__, 'page_strings' ),
			'dashicons-translation',
			58
		);
		add_submenu_page(
			'mloun-translate',
			__( 'Content translation', 'mloun-translate' ),
			__( 'Content translation', 'mloun-translate' ),
			'edit_posts',
			'mloun-translate',
			array( __CLASS__, 'page_strings' )
		);
		add_submenu_page(
			'mloun-translate',
			__( 'Interface translation', 'mloun-translate' ),
			__( 'Interface translation', 'mloun-translate' ),
			'edit_posts',
			'mloun-translate-interface',
			array( 'MLOUNTR_Interface', 'render' )
		);
		add_submenu_page(
			'mloun-translate',
			__( 'Settings', 'mloun-translate' ),
			__( 'Settings', 'mloun-translate' ),
			'manage_options',
			'mloun-translate-settings',
			array( __CLASS__, 'page_settings' )
		);
	}

	/**
	 * Assets.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		$mt_is_menu = ( 'nav-menus.php' === $hook );
		if ( ! $mt_is_menu && false === strpos( (string) $hook, 'mloun-translate' ) ) {
			return;
		}
		wp_enqueue_media();   // media picker for custom flag images
		wp_enqueue_style( 'mt-admin', MLOUNTR_URL . 'assets/css/admin.css', array(), MLOUNTR_VERSION );
		wp_enqueue_script( 'mlountr-admin', MLOUNTR_URL . 'assets/js/admin.js', array( 'wp-api-fetch' ), MLOUNTR_VERSION, true );
		wp_localize_script(
			'mlountr-admin',
			'MLOUNTR_ADMIN',
			array(
				'restUrl' => esc_url_raw( rest_url( 'mloun-translate/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'defaultLang' => MLOUNTR_Languages::default_code(),
				'lang'    => isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : MLOUNTR_Languages::default_code(), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin view filter.
				'i18n'    => array(
					'untranslated' => __( 'Untranslated', 'mloun-translate' ),
					'reviewed'     => __( 'Reviewed', 'mloun-translate' ),
					'saving'       => __( 'Saving…', 'mloun-translate' ),
					'saved'        => __( 'Saved', 'mloun-translate' ),
				), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			)
		);
	}

	/**
	 * Current language for admin screens.
	 *
	 * @return string
	 */
	private static function admin_lang() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$lang = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : '';
		if ( in_array( $lang, MLOUNTR_Languages::targets(), true ) ) {
			return $lang;
		}
		// The default language is the source, not a translation target.
		$targets = MLOUNTR_Languages::targets();
		return $targets ? $targets[0] : MLOUNTR_Languages::default_code();
	}

	/**
	 * Translation manager screen.
	 */

	/**
	 * True on one of our admin screens.
	 *
	 * @return bool
	 */
	/**
	 * Whether the body container is open.
	 *
	 * @var bool
	 */
	protected static $body_open = false;

	public static function is_ours() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return 0 === strpos( $page, 'mloun-translate' );
	}

	/**
	 * Full-width flag for our screens.
	 *
	 * @param string $classes Body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		return self::is_ours() ? $classes . ' mlountr-wide' : $classes;
	}

	/**
	 * Drop other plugins' notices on our screens only.
	 */
	public static function quiet_notices() {
		if ( ! self::is_ours() ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'network_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
	}

	/**
	 * Page header: plugin name on the left, version on the right.
	 */
	public static function head() {
		self::$body_open = true;
		?>
		<div class="mlountr-head">
			<span class="mlountr-head-name">
				<?php
				$mt_logo = '';
				foreach ( array( 'logo.svg', 'logo.png' ) as $mt_lf ) {
					if ( file_exists( MLOUNTR_DIR . 'assets/img/' . $mt_lf ) ) {
						$mt_logo = MLOUNTR_URL . 'assets/img/' . $mt_lf;
						break;
					}
				}
				?>
				<?php if ( '' !== $mt_logo ) : ?>
					<img class="mlountr-logo" src="<?php echo esc_url( $mt_logo ); ?>" alt="" width="22" height="22" />
				<?php endif; ?>
				<?php esc_html_e( 'Mloun Translate', 'mloun-translate' ); ?>
			</span>
			<span class="mlountr-head-ver">v<?php echo esc_html( MLOUNTR_VERSION ); ?></span>
		</div>
		<div class="mlountr-body">
		<?php
	}

	/**
	 * Close the container opened by head().
	 */
	public static function close_body() {
		if ( self::$body_open ) {
			self::$body_open = false;
			echo '</div><!-- .mlountr-body -->';
		}
	}

	public static function page_strings() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$lang    = self::admin_lang();
		$stats   = MLOUNTR_Store::stats( $lang );
		$context = isset( $_GET['context'] ) ? sanitize_text_field( wp_unslash( $_GET['context'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status  = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = isset( $_GET['per_page'] ) ? (int) $_GET['per_page'] : 50; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $per_page, array( 20, 50, 100, 200 ), true ) ) {
			$per_page = 50;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$src    = isset( $_GET['src'] ) ? sanitize_key( wp_unslash( $_GET['src'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin view filter.
		$ctx    = isset( $_GET['ctx'] ) ? sanitize_text_field( wp_unslash( $_GET['ctx'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin view filter.
		$result = MLOUNTR_Store::query(
			array(
				'lang'        => $lang,
				'context'     => $context,
				'status'      => $status,
				'search'      => $search,
				'context_not_like'  => array( 'gettext:', 'plugin:', 'theme:' ),
				'context_not_regex' => '^(gettext|plugin|theme)[^:]',
				'paged'   => $paged,
				'per_page' => $per_page,
			)
		);

		// Front-end editor entry point. url_for() is useless here: in wp-admin the
		// request URI has nothing to do with the page being translated.
		$home_raw   = rtrim( (string) get_option( 'home' ), '/' );
		$editor_url = MLOUNTR_Languages::is_default( $lang )
			? $home_raw . '/'
			: $home_raw . '/' . $lang . '/';
		$editor_url = add_query_arg( 'mlountr_edit', '1', $editor_url );
		?>
		<div class="wrap mt-wrap">
		<?php self::head(); ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Content translation', 'mloun-translate' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=mloun-translate-interface' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Interface translation', 'mloun-translate' ); ?></a>
			<hr class="wp-header-end" />
			<div class="mt-steps">

				<div class="mt-step">
					<div class="mt-step-head">
						<span class="mt-step-no">1</span>
						<h2><?php esc_html_e( 'Choose language', 'mloun-translate' ); ?></h2>
					</div>
					<p class="mt-step-hint"><?php esc_html_e( 'Everything below works on the language selected here: scanning, machine translation and manual editing.', 'mloun-translate' ); ?></p>
					<ul class="mt-lang-tabs">
						<?php
						// The default language is the source: it is never a translation
						// target, so it gets no tab here (its legacy rows are untouched).
						foreach ( MLOUNTR_Languages::targets() as $mt_c ) :
							$mt_s = array( 'total' => MLOUNTR_Store::content_total( $mt_c ) );
							?>
							<li class="<?php echo $mt_c === $lang ? 'is-active' : ''; ?>">
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'mloun-translate', 'lang' => $mt_c ), admin_url( 'admin.php' ) ) ); ?>">
									<img class="mt-lang-flag" src="<?php echo esc_url( MLOUNTR_Languages::flag_url( $mt_c ) ); ?>" alt="" width="18" height="12" />
									<?php echo esc_html( MLOUNTR_Languages::native( $mt_c ) ); ?>
									<span class="mt-pill"><?php echo (int) $mt_s['total']; ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>

				<div class="mt-step">
					<div class="mt-step-head">
						<span class="mt-step-no">2</span>
						<h2><?php esc_html_e( 'Scan site content', 'mloun-translate' ); ?></h2>
					</div>
					<p class="mt-step-hint"><?php esc_html_e( 'Visits the selected content types and records their strings. Nothing is translated in this step.', 'mloun-translate' ); ?></p>
					<p style="margin:0">
						<?php foreach ( MLOUNTR_Scan::types() as $mt_type => $mt_label ) : ?>
							<label style="margin-right:14px">
								<input type="checkbox" class="mt-scan-type" value="<?php echo esc_attr( $mt_type ); ?>" <?php checked( in_array( $mt_type, array( 'page', 'post' ), true ) ); ?> />
								<?php echo esc_html( $mt_label ); ?>
							</label>
						<?php endforeach; ?>
					</p>
					<p style="margin:12px 0 0">
						<button type="button" class="button" id="mt-scan-start"><?php esc_html_e( 'Start scan', 'mloun-translate' ); ?></button>
						<button type="button" class="button" id="mt-scan-stop" style="display:none"><?php esc_html_e( 'Stop', 'mloun-translate' ); ?></button>
						<span id="mt-scan-out" class="mt-test" style="margin-left:10px"></span>
					</p>
				</div>

				<div class="mt-step">
					<div class="mt-step-head">
						<span class="mt-step-no">3</span>
						<h2><?php esc_html_e( 'Machine translate', 'mloun-translate' ); ?></h2>
					</div>
					<p class="mt-step-hint"><?php esc_html_e( 'Translates the untranslated strings of the selected scope in one go. You can stop at any time.', 'mloun-translate' ); ?></p>
					<?php
					$mt_scopes = array(
						'__content__'               => __( 'All content', 'mloun-translate' ),
						'content:page'              => __( 'Pages', 'mloun-translate' ),
						'content:post'              => __( 'Posts', 'mloun-translate' ),
						'content:product,term,attr' => __( 'Products', 'mloun-translate' ),
					);
					$mt_counts = array();
					$mt_chars  = array();
					$mt_total  = array();
					foreach ( $mt_scopes as $mt_k => $mt_lbl ) {
						$mt_counts[ $mt_k ] = MLOUNTR_Store::pending_count( $lang, 0, $mt_k );
						$mt_chars[ $mt_k ]  = MLOUNTR_Store::context_chars( $lang, $mt_k );
						$mt_total[ $mt_k ]  = MLOUNTR_Store::scope_total( $lang, $mt_k );
					}
					?>
					<p style="margin:0">
						<label for="mt-scope" style="margin-right:6px"><?php esc_html_e( 'Translate only', 'mloun-translate' ); ?></label>
						<select id="mt-scope">
							<?php foreach ( $mt_scopes as $mt_k => $mt_lbl ) : ?>
								<option value="<?php echo esc_attr( $mt_k ); ?>" data-count="<?php echo (int) $mt_counts[ $mt_k ]; ?>" data-chars="<?php echo (int) $mt_chars[ $mt_k ]; ?>">
									<?php
									printf(
										/* translators: 1: scope label, 2: untranslated, 3: total, 4: characters. */
										esc_html__( '%1$s — %2$s to translate of %3$s (%4$s chars)', 'mloun-translate' ),
										esc_html( $mt_lbl ),
										esc_html( number_format_i18n( $mt_counts[ $mt_k ] ) ),
										esc_html( number_format_i18n( $mt_total[ $mt_k ] ) ),
										esc_html( number_format_i18n( $mt_chars[ $mt_k ] ) )
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<button type="button" class="button button-primary" id="mt-content-mt" data-lang="<?php echo esc_attr( $lang ); ?>" style="margin-left:6px">
							<?php
							printf(
								/* translators: %d: pending count. */
								esc_html__( 'Machine-translate %d content strings', 'mloun-translate' ),
								(int) $mt_counts['__content__']
							);
							?>
						</button>
						<button type="button" class="button" id="mt-content-stop" style="display:none"><?php esc_html_e( 'Stop', 'mloun-translate' ); ?></button>
						<span id="mt-content-out" class="mt-test" style="margin-left:8px"></span>
					</p>
				</div>

				<div class="mt-step">
					<div class="mt-step-head">
						<span class="mt-step-no">4</span>
						<h2><?php esc_html_e( 'Review and edit by hand', 'mloun-translate' ); ?></h2>
					</div>
					<p class="mt-step-hint"><?php esc_html_e( 'Filter the list, then edit any translation in place — changes save automatically.', 'mloun-translate' ); ?></p>

					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mt-filters" style="margin:0 0 12px">
						<input type="hidden" name="page" value="mloun-translate" />
						<input type="hidden" name="lang" value="<?php echo esc_attr( $lang ); ?>" />
						<select name="context">
							<option value=""><?php esc_html_e( 'All contexts', 'mloun-translate' ); ?></option>
							<?php foreach ( MLOUNTR_Store::content_contexts( $lang ) as $mt_ctx => $mt_n ) : ?>
								<option value="<?php echo esc_attr( $mt_ctx ); ?>" <?php selected( $context, $mt_ctx ); ?>>
									<?php echo esc_html( $mt_ctx . ' (' . number_format_i18n( $mt_n ) . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<select name="status">
							<option value=""><?php esc_html_e( 'Any status', 'mloun-translate' ); ?></option>
							<option value="0" <?php selected( (string) $status, '0' ); ?>><?php esc_html_e( 'Untranslated', 'mloun-translate' ); ?></option>
							<option value="1" <?php selected( (string) $status, '1' ); ?>><?php esc_html_e( 'Machine', 'mloun-translate' ); ?></option>
							<option value="2" <?php selected( (string) $status, '2' ); ?>><?php esc_html_e( 'Reviewed', 'mloun-translate' ); ?></option>
						</select>
						<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search strings…', 'mloun-translate' ); ?>" />
						<select name="per_page">
							<?php foreach ( array( 20, 50, 100, 200 ) as $mt_pp ) : ?>
								<option value="<?php echo (int) $mt_pp; ?>" <?php selected( $per_page, $mt_pp ); ?>>
									<?php
									printf(
										/* translators: %d: rows per page. */
										esc_html__( '%d / page', 'mloun-translate' ),
										(int) $mt_pp
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<button class="button"><?php esc_html_e( 'Filter', 'mloun-translate' ); ?></button>
					</form>

<?php ob_start(); ?>
			( function () {
				function boot() {
					var MT = window.MLOUNTR_ADMIN;
					var scanBtn = document.getElementById( 'mt-scan-start' );
					var scanStop = document.getElementById( 'mt-scan-stop' );
					var scanOut = document.getElementById( 'mt-scan-out' );
					var halted = false, done = 0, total = 0, lastTotal = 0, added = 0;

					if ( scanBtn ) {
						scanStop.addEventListener( 'click', function () { halted = true; scanStop.disabled = true; } );
						scanBtn.addEventListener( 'click', function () {
							if ( ! MT ) { scanOut.textContent = 'Not ready, reload the page.'; return; }
							var types = [].map.call( document.querySelectorAll( '.mt-scan-type:checked' ), function ( c ) { return c.value; } );
							if ( ! types.length ) { scanOut.textContent = 'Select at least one content type.'; return; }
							halted = false; done = 0; added = 0;
							scanBtn.disabled = true; scanStop.style.display = ''; scanStop.disabled = false;
							scanOut.textContent = 'Collecting URLs...';
							fetch( MT.restUrl + 'scan-urls', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MT.nonce }, body: JSON.stringify( { types: types } ) } )
								.then( function ( r ) { return r.json(); } )
								.then( function ( res ) {
									var items = ( res && res.items ) || [];
									total = items.length;
									if ( ! total ) { scanOut.textContent = 'Nothing to scan.'; scanBtn.disabled = false; scanStop.style.display = 'none'; return; }
									( function step() {
										if ( halted || done >= total ) {
											scanOut.textContent = ( halted ? 'Stopped. ' : 'Done. ' ) + 'Visited ' + done + '/' + total + ' · new strings ' + added + ' · dictionary ' + lastTotal;
										scanOut.classList.add( halted ? 'is-stopped' : 'is-done' );
										if ( ! halted ) {
											setTimeout( function () { window.location.reload(); }, 1400 );
										}
											scanBtn.disabled = false; scanStop.style.display = 'none';
											return;
										}
										scanOut.textContent = 'Scanning ' + ( done + 1 ) + '/' + total + ' · new strings ' + added + ' · dictionary ' + lastTotal;
										var it = items[ done ];
										fetch( MT.restUrl + 'scan-visit', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MT.nonce }, body: JSON.stringify( { url: it.url, type: it.type, lang: MT.lang } ) } )
											.then( function ( r ) { return r.json(); } )
											.then( function ( r ) { lastTotal = ( r && r.total ) ? r.total : lastTotal; if ( r && r.found ) { added += r.found; } } )
											.catch( function () {} )
											.then( function () { done++; setTimeout( step, 150 ); } );
									} )();
								} )
								.catch( function () { scanOut.textContent = 'Failed to collect URLs.'; scanBtn.disabled = false; scanStop.style.display = 'none'; } );
						} );
					}

					var scope = document.getElementById( 'mt-scope' );
					var btn = document.getElementById( 'mt-content-mt' );
					var stop = document.getElementById( 'mt-content-stop' );
					var out = document.getElementById( 'mt-content-out' );
					if ( ! btn || ! scope ) { return; }

					function label() {
						var o = scope.options[ scope.selectedIndex ];
						var n = parseInt( o.getAttribute( 'data-count' ) || '0', 10 );
						btn.textContent = 'Machine-translate ' + n + ' content strings';
					}
					scope.addEventListener( 'change', label );

					var runHalt = false, runLang = '', runCtx = '';
					stop.addEventListener( 'click', function () { runHalt = true; } );
					function pollJob( r ) {
						if ( r && r.code && r.message ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = r.message; return;
						}
						var d = ( r && r.data ) ? r.data : r;
						if ( ! d || 'none' === d.status ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = 'Nothing to translate.'; return;
						}
						if ( 'done' === d.status ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = 'Done — ' + d.total + ' string(s) machine-translated.';
							setTimeout( function () { window.location.reload(); }, 700 ); return;
						}
						if ( 'failed' === d.status ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = 'Stopped: ' + ( d.message || 'unrecoverable error' ) + ' The remaining strings stay under Untranslated for manual handling.'; return;
						}
						if ( 'paused_quota' === d.status ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = 'Paused: ' + ( d.message || 'daily quota used up' ) + ' The job resumes automatically when quota is available again.'; return;
						}
						out.textContent = 'Translating ' + ( d.total - d.remaining ) + ' / ' + d.total + ' · remaining ' + d.remaining;
						if ( runHalt ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent += ' — polling stopped. The job keeps running in the background; reopen this page to watch it.'; return;
						}
						setTimeout( function () {
							fetch( MT.restUrl + 'translate-job?lang=' + encodeURIComponent( runLang ) + '&context=' + encodeURIComponent( runCtx ), {
								headers: { 'X-WP-Nonce': MT.nonce }
							} ).then( function ( r ) { return r.json(); } ).then( pollJob )
							  .catch( function () { btn.disabled = false; stop.style.display = 'none'; out.textContent = 'Failed.'; } );
						}, 2500 );
					}
					btn.addEventListener( 'click', function () {
						if ( btn.disabled ) { return; }
						if ( ! MT ) { out.textContent = 'Not ready, reload the page.'; return; }
						runHalt = false;
						runLang = btn.getAttribute( 'data-lang' ); runCtx = scope.value;
						btn.disabled = true; stop.style.display = '';
						out.textContent = 'Starting…';
						fetch( MT.restUrl + 'translate-job', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MT.nonce },
							body: JSON.stringify( { lang: runLang, context: runCtx } )
						} ).then( function ( r ) { return r.json(); } ).then( pollJob )
						  .catch( function () { btn.disabled = false; stop.style.display = 'none'; out.textContent = 'Failed to start.'; } );
					} );
				}

				if ( document.readyState === 'loading' ) {
					document.addEventListener( 'DOMContentLoaded', boot );
				} else {
					boot();
				}
			} )();
			<?php mlountr_collect_js( ob_get_clean() ); ?>

<table class="widefat striped mt-strings">
				<thead>
					<tr>
						<th style="width:34%"><?php esc_html_e( 'Source', 'mloun-translate' ); ?></th>
						<th style="width:34%"><?php esc_html_e( 'Translation', 'mloun-translate' ); ?></th>
						<th style="width:20%"><?php esc_html_e( 'Context', 'mloun-translate' ); ?></th>
						<th style="width:12%"><?php esc_html_e( 'Status', 'mloun-translate' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $result['rows'] ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No strings yet. Open the visual editor and browse the site to collect them.', 'mloun-translate' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $result['rows'] as $row ) : ?>
						<tr data-id="<?php echo (int) $row['id']; ?>">
							<td class="mt-src"><?php echo esc_html( $row['source'] ); ?></td>
							<td>
								<textarea class="mt-inline" rows="2" data-lang="<?php echo esc_attr( $lang ); ?>" data-source="<?php echo esc_attr( $row['source'] ); ?>" data-context="<?php echo esc_attr( $row['context'] ); ?>"><?php echo esc_textarea( (string) $row['translated'] ); ?></textarea>
							</td>
							<td>
								<?php
								$mt_origin = isset( $row['source_type'] ) ? (string) $row['source_type'] : '';
								$mt_origins = array(
									'scan'   => array( 'mt-badge-scan', __( 'Scan', 'mloun-translate' ) ),
									'editor' => array( 'mt-badge-editor', __( 'Editor', 'mloun-translate' ) ),
									'import' => array( 'mt-badge-import', __( 'Import', 'mloun-translate' ) ),
									'manual' => array( 'mt-badge-manual', __( 'Manual', 'mloun-translate' ) ),
								);
								$mt_meta = isset( $mt_origins[ $mt_origin ] ) ? $mt_origins[ $mt_origin ] : array( 'mt-badge-unknown', __( 'Other', 'mloun-translate' ) );
								?>
								<span class="mt-badge <?php echo esc_attr( $mt_meta[0] ); ?>"><?php echo esc_html( $mt_meta[1] ); ?></span><br />
								<code><?php echo esc_html( $row['context'] ); ?></code>
							</td>
							<td class="mt-status">
								<?php if ( '' === (string) $row['translated'] ) : ?>
									<span class="mt-badge mt-badge-missing"><?php esc_html_e( 'Untranslated', 'mloun-translate' ); ?></span>
								<?php elseif ( 2 === (int) $row['status'] ) : ?>
									<span class="mt-badge mt-badge-ok"><?php esc_html_e( 'Reviewed', 'mloun-translate' ); ?></span>
								<?php else : ?>
									<span class="mt-badge"><?php esc_html_e( 'Machine', 'mloun-translate' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
				</div><!-- .mt-step -->
			</div><!-- .mt-steps -->

			<?php if ( $result['rows'] ) : ?>
				<div class="tablenav"><div class="tablenav-pages" style="display:flex;align-items:center;gap:10px">
					<span class="displaying-num"><?php
					printf(
						/* translators: %s: number of strings currently listed. */
						esc_html__( '%s strings', 'mloun-translate' ),
						esc_html( number_format_i18n( $result['total'] ) )
					);
					?></span>
				<?php if ( $result['pages'] > 1 ) : ?>
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $result['pages'],
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
							)
						)
					);
					?>
				<?php endif; ?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Settings screen.
	 */
	public static function page_settings() {
		// This screen shows provider API keys, so it must stay admin-only.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s       = MLOUNTR_Languages::all();
		$catalog = MLOUNTR_Languages::catalog();
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$tabs = array(
			'general'  => __( 'General', 'mloun-translate' ),
			'switcher' => __( 'Language switcher', 'mloun-translate' ),
			'provider' => __( 'Auto translation', 'mloun-translate' ),
			'tools'    => __( 'Tools', 'mloun-translate' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'general';
		}

		$base = admin_url( 'admin.php?page=mloun-translate-settings' );
		?>
		<div class="wrap mt-wrap">
		<?php self::head(); ?>
			<?php self::notices(); ?>

			<nav class="nav-tab-wrapper mt-tabs">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $key, $base ) ); ?>"
						class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'tools' === $tab ) : ?>

<div class="mt-card">
					<h2><?php esc_html_e( 'Compiled dictionary cache', 'mloun-translate' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Each language gets one PHP file in wp-content/uploads/mloun-translate/. Front-end requests read that file instead of querying the database.', 'mloun-translate' ); ?></p>
					<?php
					$mt_meta   = (array) get_option( 'mlountr_dict_meta', array() );
					$mt_notice = get_option( 'mlountr_dict_notice' );
					if ( $mt_notice ) {
						delete_option( 'mlountr_dict_notice' );
					}
					?>
					<?php if ( $mt_notice ) : ?>
						<p><strong><?php echo esc_html( $mt_notice ); ?></strong></p>
					<?php endif; ?>
					<table class="widefat striped" style="max-width:660px">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Language', 'mloun-translate' ); ?></th>
								<th><?php esc_html_e( 'Entries', 'mloun-translate' ); ?></th>
								<th><?php esc_html_e( 'File size', 'mloun-translate' ); ?></th>
								<th><?php esc_html_e( 'Built', 'mloun-translate' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( MLOUNTR_Languages::codes() as $mt_c ) : ?>
								<?php
								if ( MLOUNTR_Languages::is_default( $mt_c ) ) {
									continue;
								}
								$mt_files = (array) glob( MLOUNTR_Cache::dir() . '/dict-' . preg_replace( '/[^a-z0-9_-]/i', '', $mt_c ) . '-*.json' );
								$mt_size  = 0;
								foreach ( $mt_files as $mt_f ) {
									$mt_size += (int) @filesize( $mt_f ); // phpcs:ignore
								}
								$mt_has  = (bool) $mt_files;
								$mt_grp  = (array) ( MLOUNTR_Cache::manifest( $mt_c )['groups'] ?? array() );
								?>
								<tr>
									<td><?php echo esc_html( MLOUNTR_Languages::native( $mt_c ) ); ?></td>
									<td><?php echo $mt_has ? esc_html( number_format_i18n( (int) ( isset( $mt_meta[ $mt_c ]['entries'] ) ? $mt_meta[ $mt_c ]['entries'] : 0 ) ) ) : '—'; ?></td>
									<td><?php echo $mt_has ? esc_html( size_format( $mt_size ) ) : '—'; ?></td>
									<td><?php echo $mt_has ? esc_html( date_i18n( 'Y-m-d H:i', (int) ( $mt_meta[ $mt_c ]['built'] ?? time() ) ) ) : esc_html__( 'Not built', 'mloun-translate' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php foreach ( MLOUNTR_Languages::codes() as $mt_c ) : ?>
						<?php
						if ( MLOUNTR_Languages::is_default( $mt_c ) ) {
							continue;
						}
						$mt_grp = (array) ( MLOUNTR_Cache::manifest( $mt_c )['groups'] ?? array() );
						if ( ! $mt_grp ) {
							continue;
						}
						arsort( $mt_grp );
						?>
						<p class="description" style="margin-top:10px">
							<strong><?php echo esc_html( MLOUNTR_Languages::native( $mt_c ) ); ?></strong>：
							<?php
							$mt_parts = array();
							foreach ( $mt_grp as $mt_g => $mt_n ) {
								$mt_parts[] = $mt_g . ' ' . number_format_i18n( (int) $mt_n );
							}
							echo esc_html( implode( ' · ', $mt_parts ) );
							?>
						</p>
					<?php endforeach; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mt-tool" style="margin-top:12px">
						<input type="hidden" name="action" value="mlountr_dict" />
						<?php wp_nonce_field( 'mlountr_dict' ); ?>
						<button class="button button-primary" name="op" value="rebuild"><?php esc_html_e( 'Rebuild all', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="clear" id="mt-cache-clear"><?php esc_html_e( 'Clear cache', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="purge_default" onclick="return confirm('Delete every row stored for the default language? They can never be used.');"><?php esc_html_e( 'Purge default-language rows', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="clean_html" onclick="return confirm('Delete untranslated rows whose source is raw HTML markup?');"><?php esc_html_e( 'Delete HTML junk rows', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="clean_code" onclick="return confirm('Delete dictionary rows whose source is a product model / SKU code?');"><?php esc_html_e( 'Delete model-code rows', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="clean_js" onclick="return confirm('Delete dictionary rows whose source is inline JavaScript / JSON?');"><?php esc_html_e( 'Delete JS/JSON junk rows', 'mloun-translate' ); ?></button>
						<button class="button" name="op" value="clean_target" onclick="return confirm('Delete rows whose source is already in the target language (translated text captured as source)?');"><?php esc_html_e( 'Delete translated-as-source rows', 'mloun-translate' ); ?></button>
					<button class="button" name="op" value="clean_wronglang" onclick="return confirm('Delete untranslated rows whose source is written in the target language, e.g. Spanish text captured as source for Spanish? Rows you already translated are kept.');"><?php esc_html_e( 'Delete wrong-language source rows', 'mloun-translate' ); ?></button>
					<button class="button" name="op" value="align_langs" onclick="return confirm('Add empty rows so every target language covers the same source strings? Existing translations are kept.');"><?php esc_html_e( 'Align language rows', 'mloun-translate' ); ?></button>
					</form>

					<?php
					$mt_health = array();
					foreach ( MLOUNTR_Languages::targets() as $mt_hc ) {
						$mt_health[ $mt_hc ] = MLOUNTR_Store::cjk_sample( $mt_hc );
					}
					$mt_bad = array();
					foreach ( $mt_health as $mt_hc => $mt_hd ) {
						if ( $mt_hd['pct'] >= 30 ) {
							$mt_bad[] = $mt_hc . ' ' . $mt_hd['pct'] . '%';
						}
					}
					?>
					<?php
					$mt_hp = array();
					foreach ( $mt_health as $mt_hc => $mt_hd ) {
						$mt_hp[] = strtoupper( $mt_hc ) . ' ' . $mt_hd['pct'] . '%';
					}
					?>
					<p class="description"><?php esc_html_e( 'Sources already written in the target language:', 'mloun-translate' ); ?> <strong><?php echo esc_html( implode( ' · ', $mt_hp ) ); ?></strong></p>
					<?php if ( $mt_bad ) : ?>
						<div class="notice notice-warning inline" id="mlountr_mo_warn" style="margin:10px 0">
							<p><strong><?php esc_html_e( 'Language packs will not help yet', 'mloun-translate' ); ?></strong><?php echo esc_html( ' (' . implode( ' · ', $mt_bad ) . ')' ); ?></p>
							<p><?php esc_html_e( 'These rows store Chinese as the source text, which means the theme or a plugin already supplies that language. Turn off “Switch WordPress locale” in General, delete those rows, then browse the pages again with ?mlountr_edit=1 so the pack is built from English sources.', 'mloun-translate' ); ?></p>
						</div>
					<?php endif; ?>
					<?php $mt_mo = (array) get_option( 'mlountr_mo_result', array() ); ?>
					<?php if ( ! empty( $mt_mo['files'] ) ) : ?>
						<p class="description" style="margin-top:10px"><strong><?php esc_html_e( 'Last language pack export', 'mloun-translate' ); ?></strong>
						<?php echo esc_html( ' · ' . gmdate( 'Y-m-d H:i', (int) $mt_mo['ts'] ) . ' · ' . $mt_mo['lang'] ); ?></p>
						<table class="widefat striped" style="max-width:720px">
							<thead><tr><th><?php esc_html_e( 'File', 'mloun-translate' ); ?></th><th><?php esc_html_e( 'Entries', 'mloun-translate' ); ?></th><th><?php esc_html_e( 'Size', 'mloun-translate' ); ?></th></tr></thead><tbody>
							<?php foreach ( $mt_mo['files'] as $mt_f ) : ?>
								<tr><td><code><?php echo esc_html( $mt_f['kind'] . '/' . basename( $mt_f['file'] ) ); ?></code></td><td><?php echo (int) $mt_f['entries']; ?></td><td><?php echo file_exists( $mt_f['file'] ) ? esc_html( size_format( (int) filesize( $mt_f['file'] ) ) ) : '—'; ?></td></tr>
							<?php endforeach; ?>
						</tbody></table>
					<?php endif; ?>

					<?php ob_start(); ?>
					document.getElementById( 'mt-cache-clear' ).addEventListener( 'click', function ( e ) {
						var msg = <?php echo wp_json_encode(
							__( 'Clear the compiled files?', 'mloun-translate' ) . "

"
							. __( 'Impact while the cache is empty:', 'mloun-translate' ) . "
"
							. __( '· Every page view falls back to a database query (about 50 ms slower per request).', 'mloun-translate' ) . "
"
							. __( '· The site keeps working normally; nothing is lost.', 'mloun-translate' ) . "
"
							. __( '· Translations are not deleted — only the compiled files.', 'mloun-translate' ) . "
"
							. __( '· Files are rebuilt on the next save, or immediately with “Rebuild all”.', 'mloun-translate' )
						); ?>;
						if ( ! window.confirm( msg ) ) {
							e.preventDefault();
							return false;
						}
					} );
					<?php mlountr_collect_js( ob_get_clean() ); ?>
				</div>


				<div class="mt-card">
					<?php $mt_tp_pairs = self::tp_pairs(); ?>
					<?php if ( $mt_tp_pairs ) : ?>
						<h2><?php esc_html_e( 'Import existing translations', 'mloun-translate' ); ?></h2>
						<p class="description" style="max-width:760px">
							<?php esc_html_e( 'Translation tables from a previous multilingual plugin were found on this site. Importing copies every non-empty translation into the Mloun dictionary; strings that contain markup become whole-paragraph entries. Nothing is deleted from that plugin.', 'mloun-translate' ); ?>
						</p>
						<table class="widefat striped" style="max-width:760px">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Table', 'mloun-translate' ); ?></th>
									<th><?php esc_html_e( 'Languages', 'mloun-translate' ); ?></th>
									<th><?php esc_html_e( 'Translated rows', 'mloun-translate' ); ?></th>
									<th></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $mt_tp_pairs as $mt_tp ) : ?>
									<tr>
										<td><code><?php echo esc_html( $mt_tp['table'] ); ?></code></td>
										<td><?php echo esc_html( $mt_tp['source'] . ' &rarr; ' . $mt_tp['target'] ); ?></td>
										<td><?php echo esc_html( number_format_i18n( (int) $mt_tp['rows'] ) ); ?></td>
										<td style="text-align:right;min-width:190px">
											<button type="button" class="button button-primary mt-tp-run"
												data-table="<?php echo esc_attr( $mt_tp['table'] ); ?>"
												data-lang="<?php echo esc_attr( $mt_tp['target'] ); ?>"
												data-v2="<?php echo $mt_tp['v2'] ? '1' : '0'; ?>"
												data-total="<?php echo (int) $mt_tp['rows']; ?>"><?php esc_html_e( 'Import', 'mloun-translate' ); ?></button>
											<div class="mt-tp-progress" hidden>
												<div class="mt-tp-bar"><span></span></div>
												<small></small>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>

					<?php endif; ?>

					
						<?php ob_start(); ?>
						(function () {
							var REST = <?php echo wp_json_encode( rest_url( 'mloun-translate/v1/tp-import' ) ); ?>;
							var NONCE = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
							document.querySelectorAll( '.mt-tp-run' ).forEach( function ( btn ) {
								btn.addEventListener( 'click', function () {
									var table = btn.dataset.table, lang = btn.dataset.lang, v2 = btn.dataset.v2 === '1';
									var total = parseInt( btn.dataset.total, 10 ) || 0;
									var box = btn.parentNode.querySelector( '.mt-tp-progress' );
									var bar = box.querySelector( '.mt-tp-bar span' );
									var txt = box.querySelector( 'small' );
									box.hidden = false;
									btn.disabled = true;
									var offset = 0, imported = 0, skipped = 0;

									function finish( msg ) {
										txt.textContent = msg;
										btn.textContent = '<?php echo esc_js( __( 'Done', 'mloun-translate' ) ); ?>';
										setTimeout( function () { window.location.reload(); }, 1500 );
									}

									function step() {
										fetch( REST, {
											method: 'POST',
											headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE },
											credentials: 'same-origin',
											body: JSON.stringify( { table: table, lang: lang, v2: v2, offset: offset } )
										} ).then( function ( r ) {
											return r.json();
										} ).then( function ( res ) {
											if ( res && res.code ) {
												throw new Error( res.message || res.code );
											}
											imported += res.imported;
											skipped += res.skipped;
											offset = res.next;
											var pct = total ? Math.min( 100, Math.round( offset / total * 100 ) ) : 0;
											bar.style.width = pct + '%';
											txt.textContent = offset.toLocaleString() + ' / ' + total.toLocaleString() +
												'<?php echo esc_js( __( ' · written ', 'mloun-translate' ) ); ?>' + imported.toLocaleString() +
												( skipped ? '<?php echo esc_js( __( ' · skipped ', 'mloun-translate' ) ); ?>' + skipped.toLocaleString() : '' ) + '  (' + pct + '%)';
											if ( res.processed < 200 ) {
												finish( '<?php echo esc_js( __( 'Import finished: ', 'mloun-translate' ) ); ?>' + imported.toLocaleString() + '<?php echo esc_js( __( ' written', 'mloun-translate' ) ); ?>' +
													( skipped ? '<?php echo esc_js( __( ', ', 'mloun-translate' ) ); ?>' + skipped.toLocaleString() + '<?php echo esc_js( __( ' skipped', 'mloun-translate' ) ); ?>' : '' ) + '<?php echo esc_js( __( ' · reloading…', 'mloun-translate' ) ); ?>' );
												return;
											}
											setTimeout( step, 30 );
										} ).catch( function ( e ) {
											txt.textContent = '<?php echo esc_js( __( 'Import failed: ', 'mloun-translate' ) ); ?>' + e.message;
											btn.disabled = false;
										} );
									}

									step();
								} );
							} );
						}() );
						<?php mlountr_collect_js( ob_get_clean() ); ?>
					<h2><?php esc_html_e( 'Import / Export', 'mloun-translate' ); ?></h2>
					<p class="description"><?php esc_html_e( 'CSV for outsourced translation: export → translate → import. Columns: source, translated, context, status', 'mloun-translate' ); ?></p>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mt-tool">
						<input type="hidden" name="action" value="mlountr_export" />
						<?php wp_nonce_field( 'mlountr_export' ); ?>
						<select name="lang">
							<?php foreach ( MLOUNTR_Languages::codes() as $code ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( MLOUNTR_Languages::native( $code ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<button class="button"><?php esc_html_e( 'Export CSV', 'mloun-translate' ); ?></button>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="mt-tool">
						<input type="hidden" name="action" value="mlountr_import" />
						<?php wp_nonce_field( 'mlountr_import' ); ?>
						<select name="lang">
							<?php foreach ( MLOUNTR_Languages::codes() as $code ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( MLOUNTR_Languages::native( $code ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<input type="file" name="mlountr_csv" accept=".csv,text/csv" required />
						<button class="button"><?php esc_html_e( 'Import CSV', 'mloun-translate' ); ?></button>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mt-tool mt-tool-danger" onsubmit="return confirm('Delete every string for this language?');">
						<input type="hidden" name="action" value="mlountr_delete_lang" />
						<?php wp_nonce_field( 'mlountr_delete_lang' ); ?>
						<select name="lang">
							<?php foreach ( MLOUNTR_Languages::targets() as $code ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( MLOUNTR_Languages::native( $code ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<button class="button button-link-delete"><?php esc_html_e( 'Delete language data', 'mloun-translate' ); ?></button>
					</form>
					<?php
					$mt_orphans = array_diff( MLOUNTR_Store::langs_with_data(), MLOUNTR_Languages::codes() );
					foreach ( $mt_orphans as $mt_code ) :
						$mt_rows = MLOUNTR_Store::stats( $mt_code );
						?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mt-tool mt-tool-danger"
							onsubmit="return confirm('Delete all leftover data for this language?');">
							<input type="hidden" name="action" value="mlountr_delete_lang" />
							<input type="hidden" name="lang" value="<?php echo esc_attr( $mt_code ); ?>" />
							<?php wp_nonce_field( 'mlountr_delete_lang' ); ?>
							<span class="description">
								<?php
								printf(
									/* translators: 1: language name, 2: number of rows. */
									esc_html__( 'Leftover data from a disabled language: %1$s (%2$d rows)', 'mloun-translate' ),
									esc_html( MLOUNTR_Languages::native( $mt_code ) ),
									(int) $mt_rows['total']
								);
								?>
							</span>
							<button class="button button-link-delete"><?php esc_html_e( 'Clean up', 'mloun-translate' ); ?></button>
						</form>
					<?php endforeach; ?>
				</div>

			<?php else : ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mt-card">
					<input type="hidden" name="action" value="mlountr_save_settings" />
					<input type="hidden" name="mlountr_tab" value="<?php echo esc_attr( $tab ); ?>" />
					<?php wp_nonce_field( 'mlountr_save_settings' ); ?>

					<?php if ( 'general' === $tab ) : ?>

						<h2><?php esc_html_e( 'Languages', 'mloun-translate' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Default language', 'mloun-translate' ); ?></th>
								<td>
									<select name="default_lang">
										<?php foreach ( $catalog as $code => $meta ) : ?>
											<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['default_lang'], $code ); ?>>
												<?php echo esc_html( $meta[1] . ' (' . $code . ')' ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description"><?php esc_html_e( 'The default language has no URL prefix. It must match the real language of the content in the database — the plugin never translates the default language.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Front-end editor entry', 'mloun-translate' ); ?></th>
								<td>
									<select name="edit_mode">
										<option value="pencil" <?php selected( $s['edit_mode'] ?? 'pencil', 'pencil' ); ?>><?php esc_html_e( 'Hover pencil button (recommended)', 'mloun-translate' ); ?></option>
										<option value="click" <?php selected( $s['edit_mode'] ?? 'pencil', 'click' ); ?>><?php esc_html_e( 'Click the element itself', 'mloun-translate' ); ?></option>
									</select>
									<p class="description"><?php esc_html_e( 'With the pencil, clicking a link or image keeps working normally; the pencil only appears while editing.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<tr class="mt-row-languages">
								<th scope="row"><?php esc_html_e( 'Enabled languages', 'mloun-translate' ); ?></th>
								<td>
									<div class="mt-lang-grid" data-mt-max="<?php echo esc_attr( MLOUNTR_Languages::max_langs() ); ?>" data-mt-default="<?php echo esc_attr( $s['default_lang'] ); ?>">
										<?php foreach ( $catalog as $code => $meta ) : ?>
											<label>
												<input type="checkbox" name="languages[]" value="<?php echo esc_attr( $code ); ?>" <?php checked( ! empty( $s['languages'][ $code ] ) ); ?> <?php disabled( $code, $s['default_lang'] ); ?> />
												<?php $mt_gfu = MLOUNTR_Languages::flag_url( $code ); ?>
												<?php if ( $mt_gfu ) : ?><img class="mt-lang-flag" src="<?php echo esc_url( $mt_gfu ); ?>" alt="" width="18" height="18" /><?php endif; ?>
												<?php echo esc_html( $meta[1] ); ?>
												<code><?php echo esc_html( $code ); ?></code>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description">
										<?php
										echo esc_html( __( 'Every non-default language gets its own URL prefix, e.g. /zh/. There is no limit on the number of languages.', 'mloun-translate' ) );
										?>
									</p>
									<?php ob_start(); ?>
									( function () {
										var grid = document.querySelector( '.mt-lang-grid' );
										if ( ! grid ) { return; }
										var max = parseInt( grid.getAttribute( 'data-mt-max' ) || '2', 10 );
										if ( isNaN( max ) || max <= 0 ) { max = 999; }   // 0 or less means unlimited
										var def = grid.getAttribute( 'data-mt-default' ) || '';

										function sync() {
											var boxes = [].slice.call( grid.querySelectorAll( 'input[type=checkbox]' ) );
											var on = boxes.filter( function ( b ) { return b.checked && b.value !== def; } ).length;
											boxes.forEach( function ( b ) {
												if ( b.value === def ) { return; }
												b.disabled = ! b.checked && on >= max;
												b.parentNode.classList.toggle( 'is-off', b.disabled );
											} );
										}

										grid.addEventListener( 'change', sync );
										sync();
									} )();
									<?php mlountr_collect_js( ob_get_clean() ); ?>
								</td>
							</tr>
						</table>

						<h2><?php esc_html_e( 'Runtime', 'mloun-translate' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Collect new strings', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="collect_miss" value="1" <?php checked( $s['collect_miss'] ); ?> />
										<?php esc_html_e( 'Record untranslated strings so they show up in the manager.', 'mloun-translate' ); ?></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Numbers, prices and units', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="translate_numbers" value="1" <?php checked( ! empty( MLOUNTR_Languages::get( 'translate_numbers' ) ) ); ?> />
										<?php esc_html_e( 'Also translate numbers, prices and units (off: they stay exactly as written).', 'mloun-translate' ); ?></label>
									<p class="description"><?php esc_html_e( 'Off by default: “€2.13”, “-25%”, “500g”, “10 - 20 kg” are left untouched in the editor and in auto translation. Currency symbols always follow the WooCommerce currency setting and are never translated, even when this is on.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Preload dictionary', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="preload_all" value="1" <?php checked( $s['preload_all'] ); ?> />
										<?php esc_html_e( 'Load the whole dictionary in one query per request (recommended up to 30k strings).', 'mloun-translate' ); ?></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Switch WordPress locale', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="locale_switch" value="1" <?php checked( ! empty( $s['locale_switch'] ) ); ?> />
										<?php esc_html_e( 'Also switch the WordPress language pack. Off by default: theme/plugin translation packs take over UI strings.', 'mloun-translate' ); ?></label>
									<p class="description"><?php esc_html_e( 'When enabled, WordPress asks for the official pack in wp-content/languages (and each plugin’s own languages folder). Packs written by this plugin still win, unless the option below is on.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Prefer official language packs', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="mo_prefer_official" value="1" <?php checked( ! empty( $s['mo_prefer_official'] ) ); ?> />
										<?php esc_html_e( 'Let wp-content/languages win when both exist.', 'mloun-translate' ); ?></label>
									<p class="description">
										<?php esc_html_e( 'Off by default: on /zh/ pages the .mo files written by “Write language packs” take priority over the same domain in wp-content/languages. Turn this on to prefer the official packs (WordPress core, wordpress.org-listed plugins and themes) and only fall back to this plugin’s packs where no official one exists. English and the WordPress admin are never affected either way.', 'mloun-translate' ); ?>
									</p>
								</td>
							</tr>
						</table>

<h2><?php esc_html_e( 'Custom flag images', 'mloun-translate' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Optional. Paste an image URL to replace the bundled flag for a language (applies to all three switcher types).', 'mloun-translate' ); ?></p>
					<table class="form-table" role="presentation">
						<?php
						$mt_flags = (array) MLOUNTR_Languages::get( 'flag_map', array() );
						foreach ( MLOUNTR_Languages::codes() as $mt_code ) :
							?>
							<tr>
								<th scope="row">
									<?php $mt_prev = MLOUNTR_Languages::flag_url( $mt_code ); ?>
									<?php if ( $mt_prev ) : ?>
										<img src="<?php echo esc_url( $mt_prev ); ?>" alt="" style="width:20px;height:15px;object-fit:cover;vertical-align:middle;margin-right:6px" />
									<?php endif; ?>
									<?php echo esc_html( MLOUNTR_Languages::native( $mt_code ) ); ?>
								</th>
								<td>
									<input type="url" class="regular-text code" name="flag_map[<?php echo esc_attr( $mt_code ); ?>]"
										value="<?php echo esc_attr( isset( $mt_flags[ $mt_code ] ) ? $mt_flags[ $mt_code ] : '' ); ?>"
										placeholder="https://example.com/flag.svg" />
<button type="button" class="button mt-pick-flag"><?php esc_html_e( 'Choose image', 'mloun-translate' ); ?></button>
								</td>
							</tr>
						<?php endforeach; ?>
					</table>

					<?php elseif ( 'switcher' === $tab ) :
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$mt_sw = isset( $_GET['sw'] ) ? sanitize_key( $_GET['sw'] ) : 'floating';
					$mt_sw = in_array( $mt_sw, array( 'floating', 'menu', 'shortcode' ), true ) ? $mt_sw : 'floating';
					$mt_sub = array(
						'floating'  => __( 'Floating switcher', 'mloun-translate' ),
						'menu'      => __( 'Menu items', 'mloun-translate' ),
						'shortcode' => __( 'Shortcode', 'mloun-translate' ),
					);
					?>
					<ul class="mt-tabs mt-subtabs">
						<?php foreach ( $mt_sub as $mt_code => $mt_name ) : ?>
							<li>
								<a class="nav-tab <?php echo $mt_sw === $mt_code ? 'nav-tab-active' : ''; ?>"
									href="<?php echo esc_url( add_query_arg( array( 'page' => 'mloun-translate-settings', 'tab' => 'switcher', 'sw' => $mt_code ), admin_url( 'admin.php' ) ) ); ?>">
									<?php echo esc_html( $mt_name ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>

					<input type="hidden" name="_mt_sw" value="<?php echo esc_attr( $mt_sw ); ?>" />

					<?php if ( 'floating' === $mt_sw ) : ?>

						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Show floating switcher', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="switcher_fixed" value="1" <?php checked( $s['switcher_fixed'] ); ?> />
										<?php esc_html_e( 'Show a floating language switcher in the corner of the front end.', 'mloun-translate' ); ?></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Position', 'mloun-translate' ); ?></th>
								<td>
									<select name="switcher_position">
										<?php
										$positions = array(
											'bottom-right'  => __( 'Bottom right', 'mloun-translate' ),
											'bottom-left'   => __( 'Bottom left', 'mloun-translate' ),
											'bottom-center' => __( 'Bottom center', 'mloun-translate' ),
											'top-right'     => __( 'Top right', 'mloun-translate' ),
											'top-left'      => __( 'Top left', 'mloun-translate' ),
										);
										foreach ( $positions as $value => $label ) :
											?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['switcher_position'], $value ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
										</select>
										</td>
										</tr>
										<tr>
										<th scope="row"><?php esc_html_e( 'Offset', 'mloun-translate' ); ?></th>
										<td>
										<label style="margin-right:18px"><?php esc_html_e( 'Horizontal', 'mloun-translate' ); ?>
										<input type="number" name="switcher_offset_x" class="small-text" min="0" max="500" step="1" value="<?php echo isset( $s['switcher_offset_x'] ) ? (int) $s['switcher_offset_x'] : 18; ?>" /> px</label>
										<label><?php esc_html_e( 'Vertical', 'mloun-translate' ); ?>
										<input type="number" name="switcher_offset_y" class="small-text" min="0" max="500" step="1" value="<?php echo isset( $s['switcher_offset_y'] ) ? (int) $s['switcher_offset_y'] : 18; ?>" /> px</label>
										<p class="description"><?php esc_html_e( 'Bottom center uses only the vertical offset. Corners: horizontal = distance from the left/right edge, vertical = distance from the top/bottom edge.', 'mloun-translate' ); ?></p>
										</td>
										</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Style', 'mloun-translate' ); ?></th>
								<td>
									<select name="floating_style">
										<option value="dropdown" <?php selected( isset( $s['floating_style'] ) ? $s['floating_style'] : $s['switcher_style'], 'dropdown' ); ?>><?php esc_html_e( 'Dropdown (compact)', 'mloun-translate' ); ?></option>
										<option value="inline" <?php selected( isset( $s['floating_style'] ) ? $s['floating_style'] : $s['switcher_style'], 'inline' ); ?>><?php esc_html_e( 'Inline', 'mloun-translate' ); ?></option>
									</select>
									<select name="floating_theme">
										<option value="dark" <?php selected( isset( $s['floating_theme'] ) ? $s['floating_theme'] : $s['switcher_theme'], 'dark' ); ?>><?php esc_html_e( 'Dark pill (readable on any background)', 'mloun-translate' ); ?></option>
										<option value="light" <?php selected( isset( $s['floating_theme'] ) ? $s['floating_theme'] : $s['switcher_theme'], 'light' ); ?>><?php esc_html_e( 'Light pill', 'mloun-translate' ); ?></option>
									</select>
								</td>
							</tr>
						</table>

					<?php elseif ( 'menu' === $mt_sw ) : ?>

						<p class="description">
							<?php
							printf(
								/* translators: %s: menus screen link. */
								esc_html__( 'Language items are real menu entries: add them under %s, then drag to reorder or nest them.', 'mloun-translate' ),
								'<a href="' . esc_url( admin_url( 'nav-menus.php' ) ) . '">' . esc_html__( 'Appearance → Menus', 'mloun-translate' ) . '</a>'
							);
							?>
						</p>

					<?php else : ?>

						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Style', 'mloun-translate' ); ?></th>
								<td>
									<select name="shortcode_style">
										<option value="inline" <?php selected( isset( $s['shortcode_style'] ) ? $s['shortcode_style'] : 'inline', 'inline' ); ?>><?php esc_html_e( 'Inline', 'mloun-translate' ); ?></option>
										<option value="dropdown" <?php selected( isset( $s['shortcode_style'] ) ? $s['shortcode_style'] : 'inline', 'dropdown' ); ?>><?php esc_html_e( 'Dropdown (compact)', 'mloun-translate' ); ?></option>
									</select>
									<select name="shortcode_theme">
										<?php
										$mt_looks = array(
											'dark'        => __( 'Dark pill (rounded)', 'mloun-translate' ),
											'light'       => __( 'Light pill (rounded)', 'mloun-translate' ),
											'dark-plain'  => __( 'Dark, no background', 'mloun-translate' ),
											'light-plain' => __( 'Light, no background', 'mloun-translate' ),
											'dark-border' => __( 'Dark, outline', 'mloun-translate' ),
											'light-border'=> __( 'Light, outline', 'mloun-translate' ),
										);
										$mt_cur = isset( $s['shortcode_theme'] ) ? $s['shortcode_theme'] : 'light';
										foreach ( $mt_looks as $mt_v => $mt_l ) :
											?>
											<option value="<?php echo esc_attr( $mt_v ); ?>" <?php selected( $mt_cur, $mt_v ); ?>><?php echo esc_html( $mt_l ); ?></option>
										<?php endforeach; ?>
									</select>

								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Shortcode', 'mloun-translate' ); ?></th>
								<td>
									<p><?php esc_html_e( 'Simplest usage (uses the style selected above):', 'mloun-translate' ); ?></p>
									<input type="text" readonly onclick="this.select()" value='[mlountr_language_switcher]' class="regular-text code" />
									<p style="margin-top:8px"><?php esc_html_e( 'Force a style for one place:', 'mloun-translate' ); ?></p>
									<input type="text" readonly onclick="this.select()" value='[mlountr_language_switcher style="inline"]' class="regular-text code" />
									<br />
									<input type="text" readonly onclick="this.select()" value='[mlountr_language_switcher style="dropdown" label="Language"]' class="regular-text code" style="margin-top:6px" />
								</td>
							</tr>
						</table>

					<?php endif; ?>

					<?php
					$mt_type = $mt_sw;
					$mt_get  = function ( $key, $default ) use ( $s, $mt_type ) {
						if ( isset( $s[ $mt_type . '_' . $key ] ) && '' !== $s[ $mt_type . '_' . $key ] ) {
							return $s[ $mt_type . '_' . $key ];
						}
						$legacy = 'switcher_' . $key;
						return isset( $s[ $legacy ] ) ? $s[ $legacy ] : $default;
					};
					?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Flag icons', 'mloun-translate' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $mt_type ); ?>_flags" value="1" <?php checked( (bool) $mt_get( 'flags', 1 ) ); ?> />
									<?php esc_html_e( 'Show a flag next to each language', 'mloun-translate' ); ?></label>
								<p style="margin:8px 0 0">
									<select name="<?php echo esc_attr( $mt_type ); ?>_flag_pos" style="min-width:130px">
										<option value="before" <?php selected( $mt_get( 'flag_pos', 'before' ), 'before' ); ?>><?php esc_html_e( 'Flag before name', 'mloun-translate' ); ?></option>
										<option value="after" <?php selected( $mt_get( 'flag_pos', 'before' ), 'after' ); ?>><?php esc_html_e( 'Flag after name', 'mloun-translate' ); ?></option>
									</select>
									<select name="<?php echo esc_attr( $mt_type ); ?>_names" style="min-width:150px">
										<option value="full" <?php selected( $mt_get( 'names', 'full' ), 'full' ); ?>><?php esc_html_e( 'Full language name', 'mloun-translate' ); ?></option>
										<option value="short" <?php selected( $mt_get( 'names', 'full' ), 'short' ); ?>><?php esc_html_e( 'Short code (EN)', 'mloun-translate' ); ?></option>
										<option value="none" <?php selected( $mt_get( 'names', 'full' ), 'none' ); ?>><?php esc_html_e( 'Flag only', 'mloun-translate' ); ?></option>
									</select>
									<select name="<?php echo esc_attr( $mt_type ); ?>_flag_shape" style="min-width:130px">
										<option value="rect" <?php selected( $mt_get( 'flag_shape', 'rect' ), 'rect' ); ?>><?php esc_html_e( 'Rectangle 4:3', 'mloun-translate' ); ?></option>
										<option value="circle" <?php selected( $mt_get( 'flag_shape', 'rect' ), 'circle' ); ?>><?php esc_html_e( 'Circle', 'mloun-translate' ); ?></option>
									</select>
									<select name="<?php echo esc_attr( $mt_type ); ?>_flag_size" style="min-width:100px">
										<?php foreach ( array( 14, 16, 18, 22, 24 ) as $mt_px ) : ?>
											<option value="<?php echo (int) $mt_px; ?>" <?php selected( (int) $mt_get( 'flag_size', 18 ), $mt_px ); ?>><?php echo (int) $mt_px; ?> px</option>
										<?php endforeach; ?>
									</select>
								</p>
							</td>
						</tr>
					</table>

					
					<h2><?php esc_html_e( 'Preview', 'mloun-translate' ); ?></h2>
					<p class="description">
						<?php
						echo 'menu' === $mt_sw
							? esc_html__( 'Simulated navigation bar - the real look depends on your theme.', 'mloun-translate' )
							: esc_html__( 'Rendered with the settings on this tab - save to update it.', 'mloun-translate' );
						?>
					</p>
					<?php echo MLOUNTR_Switcher::preview( $mt_sw ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

					<?php elseif ( 'provider' === $tab ) : ?>

						<h2><?php esc_html_e( 'Machine translation', 'mloun-translate' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Stored keys are never sent back to the browser. Leave a key field empty to keep the saved key; tick “Remove saved key” to delete it.', 'mloun-translate' ); ?></p>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Provider', 'mloun-translate' ); ?></th>
								<td>
									<select name="auto_provider">
										<option value="" <?php selected( $s['auto_provider'], '' ); ?>><?php esc_html_e( 'Disabled', 'mloun-translate' ); ?></option>
										<?php foreach ( MLOUNTR_Languages::providers() as $mt_pc => $mt_pm ) : ?>
											<option value="<?php echo esc_attr( $mt_pc ); ?>" <?php selected( $s['auto_provider'], $mt_pc ); ?>>
												<?php echo esc_html( $mt_pm['label'] ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description"><?php esc_html_e( 'With a key, Google uses the official Cloud Translation v2. Without one it falls back to the keyless public endpoint.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<tr data-for="google">
								<th scope="row"><?php esc_html_e( 'Google API key', 'mloun-translate' ); ?></th>
								<td>
									<?php $mt_has = '' !== trim( (string) $s['google_key'] ); ?>
									<input type="password" class="regular-text" name="google_key" value="" placeholder="<?php echo esc_attr( $mt_has ? self::mask_key( $s['google_key'] ) : __( 'Paste the API key', 'mloun-translate' ) ); ?>" autocomplete="new-password" />
									<?php if ( $mt_has ) : ?>
										<label style="margin-left:10px"><input type="checkbox" name="google_key_clear" value="1" /> <?php esc_html_e( 'Remove saved key', 'mloun-translate' ); ?></label>
									<?php endif; ?>
									<p class="description"><?php esc_html_e( 'Google Cloud Console → APIs & Services → Credentials; enable the Cloud Translation API. If the test reports “referer … blocked”, set the key\'s Application restrictions to None or IP addresses (enter the server IP).', 'mloun-translate' ); ?></p>
									<p class="description"><a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create a Google Cloud API key', 'mloun-translate' ); ?> →</a></p>
								</td>
							</tr>
							<tr data-for="deepseek">
								<th scope="row"><?php esc_html_e( 'DeepSeek API key', 'mloun-translate' ); ?></th>
								<td>
									<?php $mt_has = '' !== trim( (string) $s['deepseek_key'] ); ?>
									<input type="password" class="regular-text" name="deepseek_key" value="" placeholder="<?php echo esc_attr( $mt_has ? self::mask_key( $s['deepseek_key'] ) : __( 'Paste the API key', 'mloun-translate' ) ); ?>" autocomplete="new-password" />
									<?php if ( $mt_has ) : ?>
										<label style="margin-left:10px"><input type="checkbox" name="deepseek_key_clear" value="1" /> <?php esc_html_e( 'Remove saved key', 'mloun-translate' ); ?></label>
									<?php endif; ?>
									<p class="description"><?php esc_html_e( 'platform.deepseek.com → API keys. Reachable from mainland China and better on long sentences.', 'mloun-translate' ); ?></p>
									<p class="description"><a href="https://platform.deepseek.com/api_keys" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create a DeepSeek API key', 'mloun-translate' ); ?> →</a></p>
								</td>
							</tr>
							<tr data-for="deepseek">
								<th scope="row"><?php esc_html_e( 'DeepSeek model', 'mloun-translate' ); ?></th>
								<td>
									<input type="text" class="regular-text" name="deepseek_model" value="<?php echo esc_attr( $s['deepseek_model'] ); ?>" placeholder="deepseek-chat" />
								</td>
							</tr>
							<tr data-for="deepl">
								<th scope="row"><?php esc_html_e( 'DeepL API key', 'mloun-translate' ); ?></th>
								<td>
									<?php $mt_has = '' !== trim( (string) $s['deepl_key'] ); ?>
									<input type="password" class="regular-text" name="deepl_key" value="" placeholder="<?php echo esc_attr( $mt_has ? self::mask_key( $s['deepl_key'] ) : __( 'Paste the API key', 'mloun-translate' ) ); ?>" autocomplete="new-password" />
									<?php if ( $mt_has ) : ?>
										<label style="margin-left:10px"><input type="checkbox" name="deepl_key_clear" value="1" /> <?php esc_html_e( 'Remove saved key', 'mloun-translate' ); ?></label>
									<?php endif; ?>
									<p class="description"><?php esc_html_e( 'Free keys start with fx: and are detected automatically.', 'mloun-translate' ); ?></p>
									<p class="description"><a href="https://www.deepl.com/pro-api" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get a DeepL API key', 'mloun-translate' ); ?> →</a></p>
								</td>
							</tr>
							<?php if ( defined( 'MTP_VERSION' ) ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Translate pages on visit', 'mloun-translate' ); ?></th>
								<td>
									<p class="description"><?php esc_html_e( 'Paused while Mloun Translate PRO is active — its Instant translation "Who triggers it" setting governs instead. Your previous choice here is kept and resumes if PRO is deactivated.', 'mloun-translate' ); ?>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=mloun-translate-pro&tab=instant' ) ); ?>"><?php esc_html_e( 'Open PRO settings →', 'mloun-translate' ); ?></a></p>
								</td>
							</tr>
							<?php else : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Translate pages on visit', 'mloun-translate' ); ?></th>
								<td>
									<label><input type="checkbox" name="auto_on_visit" value="1" <?php checked( ! empty( $s['auto_on_visit'] ) ); ?> />
										<?php esc_html_e( 'When an administrator opens a translated page, translate the strings still missing on it.', 'mloun-translate' ); ?></label>
									<p class="description"><?php esc_html_e( 'Administrators only — visitors never trigger it, so the provider bill stays under control. The page renders immediately with the existing translations, the missing ones are sent in small batches (30 per request, 90 per page view) and the page reloads once when they are stored.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
							<?php endif; ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Connection test', 'mloun-translate' ); ?></th>
								<td>
									<button type="button" class="button" id="mt-test-provider"><?php esc_html_e( 'Test connection', 'mloun-translate' ); ?></button>
									<span id="mt-test-result" class="mt-test"></span>
									<p class="description"><?php esc_html_e( 'Save the settings first, then run the test. It translates one sample sentence with the selected provider.', 'mloun-translate' ); ?></p>
									<?php ob_start(); ?>
									( function () {
										var btn = document.getElementById( 'mt-test-provider' );
										if ( ! btn ) { return; }
										btn.addEventListener( 'click', function () {
											var out = document.getElementById( 'mt-test-result' );
											btn.disabled = true;
											out.className = 'mt-test is-wait';
											out.textContent = '<?php echo esc_js( __( 'Testing…', 'mloun-translate' ) ); ?>';

											fetch( window.ajaxurl, {
												method: 'POST',
												credentials: 'same-origin',
												headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
												body: new URLSearchParams( {
													action: 'mlountr_test_provider',
													_wpnonce: '<?php echo esc_js( wp_create_nonce( 'mlountr_test_provider' ) ); ?>'
												} ).toString()
											} ).then( function ( r ) {
												return r.json();
											} ).then( function ( res ) {
												btn.disabled = false;
												if ( res && res.success ) {
													out.className = 'mt-test is-ok';
													out.textContent = '<?php echo esc_js( __( '✓ Connection OK · ', 'mloun-translate' ) ); ?>' + res.data.provider + ' (' + res.data.from + ' → ' + res.data.to + '): ' + res.data.sample;
												} else {
													out.className = 'mt-test is-err';
													out.textContent = '✗ ' + ( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Failed', 'mloun-translate' ) ); ?>' );
												}
											} ).catch( function () {
												btn.disabled = false;
												out.className = 'mt-test is-err';
												out.textContent = '<?php echo esc_js( __( '✗ Request failed', 'mloun-translate' ) ); ?>';
											} );
										} );
									} )();
									<?php mlountr_collect_js( ob_get_clean() ); ?>
								</td>
							</tr>
							<tr class="mt-row-daily-limit">
								<th scope="row"><?php esc_html_e( 'Daily character limit', 'mloun-translate' ); ?></th>
								<td>
									<input type="number" class="small-text" name="daily_char_limit" min="0" step="1000"
										style="width:120px;min-width:120px;"
										value="<?php echo esc_attr( (int) $s['daily_char_limit'] ); ?>" />
									<?php esc_html_e( 'characters / day', 'mloun-translate' ); ?>
									<span style="margin-left:12px;color:#50575e">
										<?php
										printf(
											/* translators: %s: characters used today. */
											esc_html__( '%s characters used today', 'mloun-translate' ),
											'<b>' . esc_html( number_format_i18n( MLOUNTR_REST::chars_today() ) ) . '</b>'
										);
										?>
									</span>
									<p class="description"><?php esc_html_e( '0 = unlimited. Once the limit is reached all machine translation stops, so a runaway batch cannot run up a bill. Resets at 00:00 UTC.', 'mloun-translate' ); ?></p>
								</td>
							</tr>
						</table>

						<?php ob_start(); ?>
						( function () {
							var sel = document.querySelector( '.mt-card select[name="auto_provider"]' );
							if ( ! sel ) { return; }
							function sync() {
								var v = sel.value;
								Array.prototype.forEach.call(
									document.querySelectorAll( '.mt-card tr[data-for]' ),
									function ( tr ) {
										tr.style.display = ( tr.getAttribute( 'data-for' ) === v ) ? '' : 'none';
									}
								);
							}
							sel.addEventListener( 'change', sync );
							sync();
						} )();
						<?php mlountr_collect_js( ob_get_clean() ); ?>

					<?php else : ?>

						<h2><?php esc_html_e( 'SEO', 'mloun-translate' ); ?></h2>

						<p class="mt-seo-lead">
							<span class="mt-seo-pill"><?php esc_html_e( 'On by default', 'mloun-translate' ); ?></span>
							<?php esc_html_e( 'Everything below is emitted automatically for every translated URL — no configuration, no extra plugin needed.', 'mloun-translate' ); ?>
						</p>

						<div class="mt-seo-grid">
							<?php
							$mt_seo_items = array(
								array(
									't' => __( 'Document language', 'mloun-translate' ),
									'd' => __( 'Sets <html lang> and dir on every translated page, including right-to-left languages.', 'mloun-translate' ),
									'c' => 'lang',
								),
								array(
									't' => __( 'hreflang + x-default', 'mloun-translate' ),
									'd' => __( 'Complete hreflang cluster for all enabled languages, with x-default pointing at the default language.', 'mloun-translate' ),
									'c' => 'hreflang',
								),
								array(
									't' => __( 'SEO plugin friendly', 'mloun-translate' ),
									'd' => __( 'Title and description filters work with Yoast, Rank Math, SEOPress, AIOSEO and The SEO Framework.', 'mloun-translate' ),
									'c' => 'compat',
								),
							);
							foreach ( $mt_seo_items as $mt_item ) :
								?>
								<div class="mt-seo-card">
									<span class="mt-seo-ico">✓</span>
									<div class="mt-seo-body">
										<strong><?php echo esc_html( $mt_item['t'] ); ?></strong>
										<span><?php echo wp_kses_post( $mt_item['d'] ); ?></span>
										<code><?php echo esc_html( $mt_item['c'] ); ?></code>
									</div>
								</div>
							<?php endforeach; ?>
						</div>

						<h3 class="mt-seo-h3"><?php esc_html_e( 'How to edit the per-language SEO fields', 'mloun-translate' ); ?></h3>
						<ol class="mt-seo-steps">
							<li><span class="mt-step-dot">1</span><?php esc_html_e( 'Open any page on the front end with ?mlountr_edit=1 (or use the editor button in the admin bar).', 'mloun-translate' ); ?></li>
							<li><span class="mt-step-dot">2</span><?php esc_html_e( 'Click “SEO” in the bottom bar and pick a language.', 'mloun-translate' ); ?></li>
							<li><span class="mt-step-dot">3</span><?php esc_html_e( 'Write a title and description — or hit translate to fill them automatically.', 'mloun-translate' ); ?></li>
						</ol>
						<p class="description"><?php esc_html_e( 'The default language keeps the site\'s own SEO settings; the plugin never overrides them.', 'mloun-translate' ); ?></p>

	
					<?php endif; ?>

					<?php ob_start(); ?>
(function () {
	function openPicker( btn ) {
		if ( ! window.wp || ! wp.media ) { return; }
		var input = btn.parentNode.querySelector( 'input[name^="flag_map"]' );
		var frame = wp.media( { title: 'Select flag image', library: { type: 'image' }, multiple: false, button: { text: 'Use this image' } } );
		frame.on( 'select', function () {
			var att = frame.state().get( 'selection' ).first().toJSON();
			if ( input && att && att.url ) { input.value = att.url; }
		} );
		frame.open();
	}
	document.addEventListener( 'click', function ( e ) {
		var t = e.target;
		while ( t && t !== document ) {
			if ( t.classList && t.classList.contains( 'mt-pick-flag' ) ) { e.preventDefault(); openPicker( t ); return; }
			t = t.parentNode;
		}
	} );
})();
<?php mlountr_collect_js( ob_get_clean() ); ?>
<?php submit_button( __( 'Save settings', 'mloun-translate' ) ); ?>
				</form>

			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * AJAX: test the configured translation provider.
	 */
	public static function ajax_test_provider() {
		if ( MLOUNTR_Languages::is_locked_provider( (string) MLOUNTR_Languages::get( 'auto_provider' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'This provider is not available.', 'mloun-translate' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permission', 'mloun-translate' ) ), 403 );
		}
		check_ajax_referer( 'mlountr_test_provider' );

		$provider = (string) MLOUNTR_Languages::get( 'auto_provider' );
		if ( '' === $provider ) {
			wp_send_json_error( array( 'message' => __( 'No translation provider selected yet.', 'mloun-translate' ) ) );
		}

		$target = 'zh';
		$map    = MLOUNTR_REST::test_translate( 'Hello, this is a connection test from your WordPress site.', $target );

		if ( is_wp_error( $map ) ) {
			wp_send_json_error( array( 'message' => $map->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'provider' => $provider,
				'sample'   => (string) reset( $map ),
				'from'     => 'en',
				'to'       => $target,
			)
		);
	}

	/**
	 * Admin notices from query args.
	 */
	/**
	 * Rebuild or clear the compiled dictionaries.
	 */

	/**
	 * Detect TranslatePress language-pair tables.
	 *
	 * TranslatePress 1.x keeps `original` in the dictionary table, 2.x moved it
	 * to trp_original_strings and linked it through original_id.
	 *
	 * @return array<int,array{table:string,source:string,target:string,v2:bool,rows:int}>
	 */
	public static function tp_pairs() {
		global $wpdb;

		$out    = array();
		$prefix = $wpdb->prefix . 'trp_dictionary_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		if ( ! $tables ) {
			return $out;
		}

		$map = array();
		foreach ( MLOUNTR_Languages::catalog() as $code => $meta ) {
			$map[ strtolower( str_replace( '-', '_', $meta[2] ) ) ] = $code;
			$map[ strtolower( str_replace( '-', '_', $code ) ) ]    = $code;
		}

		foreach ( (array) $tables as $table ) {
			$suffix = substr( $table, strlen( $prefix ) );
			$parts  = explode( '_', $suffix );
			$found  = null;
			for ( $i = 1; $i < count( $parts ); $i++ ) {
				$left  = implode( '_', array_slice( $parts, 0, $i ) );
				$right = implode( '_', array_slice( $parts, $i ) );
				if ( isset( $map[ $left ], $map[ $right ] ) ) {
					$found = array( $map[ $left ], $map[ $right ] );
					break;
				}
			}
			if ( ! $found ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$cols = (array) $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`' );
			$v2   = ! in_array( 'original', $cols, true ) && in_array( 'original_id', $cols, true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE translated <> ''" );

			$out[] = array(
				'table'  => $table,
				'source' => $found[0],
				'target' => $found[1],
				'v2'     => $v2,
				'rows'   => $rows,
			);
		}

		return $out;
	}

	/**
	 * Copy one TranslatePress pair into the Mloun dictionary.
	 *
	 * @param string $table Source table.
	 * @param string $lang  Target language code.
	 * @param bool   $v2    True for the 2.x schema.
	 * @return array{0:int,1:int} imported, skipped
	 */
	private static function tp_import( $table, $lang, $v2 ) {
		global $wpdb;

		$imported = 0;
		$skipped  = 0;
		$offset   = 0;
		$batch    = 200;

		while ( true ) {
			if ( $v2 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT o.original AS original, d.translated AS translated
						 FROM `{$table}` d
						 JOIN {$wpdb->prefix}trp_original_strings o ON o.id = d.original_id
						 WHERE d.translated <> '' LIMIT %d OFFSET %d",
						$batch,
						$offset
					),
					ARRAY_A
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT original, translated FROM `{$table}` WHERE translated <> '' LIMIT %d OFFSET %d",
						$batch,
						$offset
					),
					ARRAY_A
				);
			}

			if ( ! $rows ) {
				break;
			}

			foreach ( $rows as $row ) {
				$src = trim( (string) $row['original'] );
				$tr  = trim( (string) $row['translated'] );
				if ( '' === $src || '' === $tr ) {
					$skipped++;
					continue;
				}
				if ( false !== strpos( $src, '<' ) ) {
					// Paragraph with markup: keep it as a whole-segment entry.
					$plain = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $src ) ) );
					if ( '' === $plain ) {
						$skipped++;
						continue;
					}
					MLOUNTR_Store::block_put( $lang, $plain, $tr, 2 );
				} else {
					MLOUNTR_Store::put( $lang, $src, $tr, 'content', 2 );
				}
				$imported++;
			}

			$offset += $batch;
			if ( count( $rows ) < $batch ) {
				break;
			}
		}

		MLOUNTR_Store::flush( $lang );
		if ( class_exists( 'MLOUNTR_Cache' ) ) {
			MLOUNTR_Cache::mark_dirty( $lang );
		}

		return array( $imported, $skipped );
	}


	/**
	 * Import one batch (used by the AJAX progress UI).
	 *
	 * @param string $table  Table name.
	 * @param string $lang   Target language code.
	 * @param bool   $v2     TranslatePress 2.x schema.
	 * @param int    $offset Row offset.
	 * @param int    $batch  Rows per call.
	 * @return array{0:int,1:int,2:int} imported, skipped, processed
	 */
	public static function tp_import_batch( $table, $lang, $v2, $offset, $batch = 200 ) {
		global $wpdb;

		if ( $v2 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.original AS original, d.translated AS translated
					 FROM `{$table}` d
					 JOIN {$wpdb->prefix}trp_original_strings o ON o.id = d.original_id
					 WHERE d.translated <> '' LIMIT %d OFFSET %d",
					$batch,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT original, translated FROM `{$table}` WHERE translated <> '' LIMIT %d OFFSET %d",
					$batch,
					$offset
				),
				ARRAY_A
			);
		}

		$imported = 0;
		$skipped  = 0;

		foreach ( (array) $rows as $row ) {
			$src = trim( (string) $row['original'] );
			$tr  = trim( (string) $row['translated'] );
			if ( '' === $src || '' === $tr ) {
				$skipped++;
				continue;
			}
			if ( false !== strpos( $src, '<' ) ) {
				$plain = trim( preg_replace( '/\\s+/u', ' ', wp_strip_all_tags( $src ) ) );
				if ( '' === $plain ) {
					$skipped++;
					continue;
				}
				MLOUNTR_Store::block_put( $lang, $plain, $tr, 2 );
			} else {
				MLOUNTR_Store::put( $lang, $src, $tr, 'content', 2 );
			}
			$imported++;
		}

		return array( $imported, $skipped, count( (array) $rows ) );
	}

	public static function dict_tool() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permission', 'mloun-translate' ) );
		}
		check_admin_referer( 'mlountr_dict' );

		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'purge_default' === $op ) {
			$n = MLOUNTR_Store::delete_lang( MLOUNTR_Languages::default_code() );
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Removed %d default-language rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clear' === $op ) {
			$n = MLOUNTR_Cache::clear();
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of files */ __( 'Cleared %d cache files', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clean_html' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'html' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Deleted %d HTML junk rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clean_code' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'code' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Deleted %d model-code rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clean_js' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'js' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Deleted %d JS/JSON junk rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clean_target' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'target' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Deleted %d translated-as-source rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'clean_wronglang' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'wronglang' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Deleted %d wrong-language source rows', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'align_langs' === $op ) {
			$n = 0;
			foreach ( MLOUNTR_Languages::targets() as $lang ) {
				$n += (int) MLOUNTR_Store::cleanup( $lang, 'align' );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of rows */ __( 'Added %d rows to align languages', 'mloun-translate' ), (int) $n ), false );
		} elseif ( 'admin_only' === $op ) {
			$groups = isset( $_POST['groups'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['groups'] ) ) : array();
			MLOUNTR_Cache::set_admin_only( $groups );
			update_option( 'mlountr_dict_notice', __( '“Admin only” flags saved', 'mloun-translate' ), false );
		} elseif ( 'export_mo' === $op ) {
			$lang = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
			$res  = MLOUNTR_Cache::export_mo( $lang );
			$sum  = 0;
			foreach ( $res as $r ) {
				$sum += (int) $r['entries'];
			}
			update_option( 'mlountr_mo_result', array( 'ts' => time(), 'lang' => $lang, 'files' => $res ), false );
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %1$d: file count, %2$d: string count, %3$s: folder */ __( 'Exported %1$d .mo files with %2$d strings (%3$s)', 'mloun-translate' ), count( $res ), $sum, 'wp-content/uploads/mloun-translate/mo/' ), false );
		} elseif ( 'tp_import' === $op ) {
			$table = isset( $_POST['tp_table'] ) ? sanitize_text_field( wp_unslash( $_POST['tp_table'] ) ) : '';
			$lang  = '';
			$v2    = false;
			foreach ( self::tp_pairs() as $pair ) {
				if ( $pair['table'] === $table ) {
					$lang = $pair['target'];
					$v2   = (bool) $pair['v2'];
					break;
				}
			}
			if ( $lang ) {
				list( $mt_n, $mt_s ) = self::tp_import( $table, $lang, $v2 );
				update_option( 'mlountr_dict_notice', sprintf( /* translators: %1$s: language, %2$d: written, %3$d: skipped */ __( 'Legacy import finished (%1$s): %2$d written, %3$d skipped', 'mloun-translate' ), $lang, (int) $mt_n, (int) $mt_s ), false );
			} else {
				update_option( 'mlountr_dict_notice', __( 'No matching legacy translation table found', 'mloun-translate' ), false );
			}
		} else {
			$total = 0;
			foreach ( MLOUNTR_Languages::codes() as $lang ) {
				if ( MLOUNTR_Languages::is_default( $lang ) ) {
					continue;
				}
				$total += MLOUNTR_Cache::build( $lang );
			}
			update_option( 'mlountr_dict_notice', sprintf( /* translators: %d: number of translations */ __( 'Rebuilt — %d translations in total', 'mloun-translate' ), (int) $total ), false );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mloun-translate-settings&tab=tools' ) );
		exit;
	}

	/**
	 * Download one domain as a .po file.
	 */
	public static function export_po() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permission', 'mloun-translate' ) );
		}
		check_admin_referer( 'mlountr_po' );

		global $wpdb;
		$lang  = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
		$group = isset( $_GET['group'] ) ? sanitize_text_field( wp_unslash( $_GET['group'] ) ) : '';
		if ( '' === $lang || '' === $group ) {
			wp_die( esc_html__( 'Missing parameter', 'mloun-translate' ) );
		}

		$info   = MLOUNTR_Languages::info( $lang );
		$locale = ! empty( $info['locale'] ) ? $info['locale'] : $lang;
		$table  = MLOUNTR_Store::table();
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				"SELECT source, translated FROM {$table}
				 WHERE lang = %s AND context IN ( %s, %s, %s ) AND translated IS NOT NULL AND translated <> ''
				 ORDER BY source ASC", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$lang,
				'plugin:' . $group,
				'theme:' . $group,
				'gettext:' . $group
			),
			ARRAY_A
		);

		$out  = '# Mloun Translate export' . "\n";
		$out .= '# domain: ' . $group . ' · language: ' . $locale . ' · entries: ' . count( (array) $rows ) . "\n";
		$out .= 'msgid ""' . "\n" . 'msgstr ""' . "\n";
		$out .= '"Project-Id-Version: ' . $group . '\n"' . "\n";
		$out .= '"Language: ' . $locale . '\n"' . "\n";
		$out .= '"Content-Type: text/plain; charset=UTF-8\n"' . "\n";
		$out .= '"MIME-Version: 1.0\n"' . "\n";
		$out .= '"Content-Transfer-Encoding: 8bit\n"' . "\n\n";

		foreach ( (array) $rows as $r ) {
			$out .= 'msgid "' . self::po_escape( $r['source'] ) . '"' . "\n";
			$out .= 'msgstr "' . self::po_escape( $r['translated'] ) . '"' . "\n\n";
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		$fname = sanitize_file_name( $group . '-' . $locale ) . '.po';
		header( 'Content-Disposition: attachment; filename="' . esc_attr( $fname ) . '"' );
		header( 'Content-Length: ' . strlen( $out ) );
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/**
	 * Escape a value for a .po string.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function po_escape( $v ) {
		$v = str_replace( '\\', '\\\\', (string) $v );
		$v = str_replace( '"', '\\"', $v );
		$v = str_replace( array( "\r\n", "\r", "\n" ), '\\n', $v );
		return $v;
	}

	private static function notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['mlountr_msg'] ) ) {
			return;
		}
		$map = array(
			'saved'   => __( 'Settings saved.', 'mloun-translate' ),
			'imported' => __( 'Translations imported.', 'mloun-translate' ),
			'deleted' => __( 'Language data deleted.', 'mloun-translate' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = sanitize_key( wp_unslash( $_GET['mlountr_msg'] ) );
		if ( isset( $map[ $key ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $map[ $key ] ) . '</p></div>';
		}
	}

	/**
	 * Save settings.
	 */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'mlountr_save_settings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mloun-translate' ) );
		}

		$post    = wp_unslash( $_POST );
		$tab     = isset( $post['mlountr_tab'] ) ? sanitize_key( $post['mlountr_tab'] ) : '';

		// Not every settings form carries the hidden mt_tab field; fall back to
		// the tab the user came from so saving never bounces back to General.
		if ( '' === $tab ) {
			$ref = wp_get_referer();
			if ( $ref ) {
				$args = array();
				parse_str( (string) wp_parse_url( $ref, PHP_URL_QUERY ), $args );
				if ( ! empty( $args['tab'] ) ) {
					$tab = sanitize_key( $args['tab'] );
				}
			}
		}
		if ( '' === $tab ) {
			$tab = 'general';
		}

		$current = MLOUNTR_Languages::all();
		$data    = array();

		// Each tab only owns its own keys — saving one tab must never wipe another
		// (that is what used to disable every language when saving the provider tab).
		if ( 'general' === $tab ) {
			$langs = array();
			if ( ! empty( $post['languages'] ) && is_array( $post['languages'] ) ) {
				foreach ( $post['languages'] as $code ) {
					$code = sanitize_key( $code );
					if ( '' !== $code ) {
						$langs[ $code ] = 1;
					}
				}
			}

			$default           = isset( $post['default_lang'] ) ? sanitize_key( $post['default_lang'] ) : $current['default_lang'];
			$langs[ $default ] = 1;


			$mt_mode = isset( $post['edit_mode'] ) ? sanitize_key( $post['edit_mode'] ) : 'pencil';
			$mt_mode = in_array( $mt_mode, array( 'pencil', 'click' ), true ) ? $mt_mode : 'pencil';

			$data = array(
				'edit_mode'     => $mt_mode,
				'default_lang'  => $default,
				'languages'     => $langs,
				'collect_miss'  => empty( $post['collect_miss'] ) ? 0 : 1,
				'preload_all'   => empty( $post['preload_all'] ) ? 0 : 1,
				'locale_switch' => empty( $post['locale_switch'] ) ? 0 : 1,
				'mo_prefer_official' => empty( $post['mo_prefer_official'] ) ? 0 : 1,
				'translate_numbers' => empty( $post['translate_numbers'] ) ? 0 : 1,
			);
		} elseif ( 'switcher' === $tab ) {
			// Only the active sub-tab posts its fields; never wipe the other groups.
			$mt_sw = isset( $post['_mt_sw'] ) ? sanitize_key( $post['_mt_sw'] ) : 'floating';
			$mt_sw = in_array( $mt_sw, array( 'floating', 'menu', 'shortcode' ), true ) ? $mt_sw : 'floating';
			$data  = array();

			if ( 'floating' === $mt_sw ) {
				$data['switcher_fixed']    = empty( $post['switcher_fixed'] ) ? 0 : 1;
				$mt_pos                    = isset( $post['switcher_position'] ) ? sanitize_key( $post['switcher_position'] ) : '';
				$data['switcher_position'] = in_array( $mt_pos, array( 'bottom-right', 'bottom-left', 'bottom-center', 'top-right', 'top-left' ), true ) ? $mt_pos : 'bottom-right';
				$data['switcher_offset_x'] = isset( $post['switcher_offset_x'] ) ? max( 0, min( 500, absint( $post['switcher_offset_x'] ) ) ) : 18;
				$data['switcher_offset_y'] = isset( $post['switcher_offset_y'] ) ? max( 0, min( 500, absint( $post['switcher_offset_y'] ) ) ) : 18;
			}
			if ( 'floating' === $mt_sw || 'shortcode' === $mt_sw ) {
				$data[ $mt_sw . '_style' ] = isset( $post[ $mt_sw . '_style' ] ) ? sanitize_key( $post[ $mt_sw . '_style' ] ) : 'dropdown';
				$data[ $mt_sw . '_theme' ] = isset( $post[ $mt_sw . '_theme' ] ) ? sanitize_key( $post[ $mt_sw . '_theme' ] ) : 'dark';
				if ( 'shortcode' === $mt_sw ) {
					$data['shortcode_look'] = isset( $post['shortcode_look'] ) ? sanitize_key( $post['shortcode_look'] ) : 'light-pill';
				}
			}

			$data[ $mt_sw . '_flags' ]      = empty( $post[ $mt_sw . '_flags' ] ) ? 0 : 1;
			$data[ $mt_sw . '_flag_pos' ]   = isset( $post[ $mt_sw . '_flag_pos' ] ) ? sanitize_key( $post[ $mt_sw . '_flag_pos' ] ) : 'before';
			$data[ $mt_sw . '_names' ]      = isset( $post[ $mt_sw . '_names' ] ) ? sanitize_key( $post[ $mt_sw . '_names' ] ) : 'full';
			$data[ $mt_sw . '_flag_shape' ] = isset( $post[ $mt_sw . '_flag_shape' ] ) ? sanitize_key( $post[ $mt_sw . '_flag_shape' ] ) : 'rect';
			$data[ $mt_sw . '_flag_size' ]  = isset( $post[ $mt_sw . '_flag_size' ] ) ? absint( $post[ $mt_sw . '_flag_size' ] ) : 18;
			if ( isset( $post['flag_map'] ) && is_array( $post['flag_map'] ) ) {
				$data['flag_map'] = array();
				foreach ( $post['flag_map'] as $mt_k => $mt_v ) {
					$mt_v = trim( (string) $mt_v );
					if ( '' !== $mt_v ) {
						$data['flag_map'][ sanitize_key( $mt_k ) ] = esc_url_raw( $mt_v );
					}
				}
			}
		} elseif ( 'provider' === $tab ) {
			$mt_chosen_provider = isset( $post['auto_provider'] ) ? sanitize_key( $post['auto_provider'] ) : '';
			$data = array(
				'auto_provider'    => $mt_chosen_provider,
				'deepseek_model'   => isset( $post['deepseek_model'] ) ? trim( sanitize_text_field( $post['deepseek_model'] ) ) : 'deepseek-chat',
				'daily_char_limit' => isset( $post['daily_char_limit'] ) ? max( 0, (int) $post['daily_char_limit'] ) : 200000,
				// The row is hidden (handed over to PRO) when the PRO plugin is
				// active, so its posted state must not clobber the stored value.
				'auto_on_visit'    => defined( 'MTP_VERSION' ) ? ( isset( $current['auto_on_visit'] ) ? (int) $current['auto_on_visit'] : 0 ) : ( empty( $post['auto_on_visit'] ) ? 0 : 1 ),
			);
			// Keys are write-only: an empty field keeps the stored key, "Remove saved key" clears it.
			foreach ( array( 'deepl_key', 'google_key', 'deepseek_key' ) as $mt_key_field ) {
				$mt_key_value = isset( $post[ $mt_key_field ] ) ? trim( sanitize_text_field( $post[ $mt_key_field ] ) ) : '';
				if ( ! empty( $post[ $mt_key_field . '_clear' ] ) ) {
					$mt_key_value = '';
				} elseif ( '' === $mt_key_value && isset( $current[ $mt_key_field ] ) ) {
					$mt_key_value = (string) $current[ $mt_key_field ];
				}
				$data[ $mt_key_field ] = $mt_key_value;
			}
		}

		// Custom flag images live on the General tab but apply to every switcher.
		if ( isset( $post['flag_map'] ) && is_array( $post['flag_map'] ) ) {
			$data['flag_map'] = array();
			foreach ( wp_unslash( $post['flag_map'] ) as $mt_k => $mt_v ) {
				$mt_v = trim( (string) $mt_v );
				if ( '' !== $mt_v ) {
					$data['flag_map'][ sanitize_key( $mt_k ) ] = esc_url_raw( $mt_v );
				}
			}
		}

		if ( $data ) {
			MLOUNTR_Languages::update( $data );
		}

		$mt_back = admin_url( 'admin.php?page=mloun-translate-settings&tab=' . $tab );
		// Stay on the same sub-tab (Floating / Menu items / Shortcode) after saving.
		if ( 'switcher' === $tab && ! empty( $mt_sw ) ) {
			$mt_back = add_query_arg( 'sw', $mt_sw, $mt_back );
		}
		wp_safe_redirect( add_query_arg( 'mlountr_msg', 'saved', $mt_back ) );
		exit;
	}

	/**
	 * Export CSV.
	 */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'mlountr_export' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mloun-translate' ) );
		}
		$lang  = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : MLOUNTR_Languages::default_code();
		$rows  = MLOUNTR_Store::rows( $lang, 100000 );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=mloun-translate-' . $lang . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv( $out, array( 'source', 'translated', 'context', 'status' ) );
		foreach ( $rows as $row ) {
			fputcsv( $out, array( $row['source'], $row['translated'], $row['context'], $row['status'] ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Import CSV.
	 */
	public static function import_csv() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'mlountr_import' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mloun-translate' ) );
		}
		$lang = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : MLOUNTR_Languages::default_code();

		if ( empty( $_FILES['mlountr_csv']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( 'mlountr_msg', 'imported', admin_url( 'admin.php?page=mloun-translate-settings' ) ) );
			exit;
		}

		// 5 MB is far beyond a realistic dictionary export and keeps a bad
		// upload from exhausting memory.
		if ( isset( $_FILES['mlountr_csv']['size'] ) && (int) $_FILES['mlountr_csv']['size'] > 5 * 1024 * 1024 ) {
			wp_die( esc_html__( 'The CSV file is larger than 5 MB.', 'mloun-translate' ) );
		}

		$mt_csv_tmp = isset( $_FILES['mlountr_csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['mlountr_csv']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP temp path, not user input.
		$handle = fopen( $mt_csv_tmp, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$items  = array();
		$first  = true;
		while ( false !== ( $row = fgetcsv( $handle ) ) ) {
			if ( $first ) {
				$first = false;
				if ( isset( $row[0] ) && in_array( strtolower( trim( $row[0] ) ), array( 'source', '源文' ), true ) ) {
					continue;
				}
			}
			if ( ! isset( $row[0] ) || '' === trim( (string) $row[0] ) ) {
				continue;
			}
			$items[] = array(
				'source'     => (string) $row[0],
				'translated' => isset( $row[1] ) ? (string) $row[1] : '',
				'context'    => isset( $row[2] ) && '' !== $row[2] ? sanitize_key( $row[2] ) : 'content',
				'status'     => isset( $row[3] ) ? (int) $row[3] : 2,
			);
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		MLOUNTR_Store::bulk_put( $lang, $items );
		MLOUNTR_Store::flush( $lang );

		wp_safe_redirect( add_query_arg( 'mlountr_msg', 'imported', admin_url( 'admin.php?page=mloun-translate-settings' ) ) );
		exit;
	}

	/**
	 * Delete a language.
	 */
	public static function delete_lang() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'mlountr_delete_lang' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mloun-translate' ) );
		}
		$lang = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		if ( $lang && ! MLOUNTR_Languages::is_default( $lang ) ) {
			MLOUNTR_Store::delete_lang( $lang );
		}
		wp_safe_redirect( add_query_arg( 'mlountr_msg', 'deleted', admin_url( 'admin.php?page=mloun-translate-settings' ) ) );
		exit;
	}

	/**
	 * Partially mask a stored secret for placeholder display.
	 *
	 * @param string $key Stored key.
	 * @return string
	 */
	public static function mask_key( $key ) {
		$key = (string) $key;
		$len = strlen( $key );
		if ( 0 === $len ) {
			return '';
		}
		if ( $len <= 8 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 3 ) . str_repeat( '•', 6 ) . substr( $key, -4 );
	}


}
