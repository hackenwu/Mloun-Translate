<?php
/**
 * Interface translation screen: theme and plugin UI strings.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the "Interface translation" admin page.
 */
class MLOUNTR_Interface {

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permission', 'mloun-translate' ) );
		}

		$lang  = MLOUNTR_Languages::default_code();
		$codes = array_values( array_diff( MLOUNTR_Languages::codes(), array( $lang ) ) );
		$code  = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : ( $codes ? $codes[0] : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $code, $codes, true ) ) {
			$code = $codes ? $codes[0] : '';
		}

		$groups = MLOUNTR_Store::context_groups( $code );
		$limit  = (int) MLOUNTR_Languages::get( 'daily_char_limit' );
		$used   = MLOUNTR_REST::chars_today();
		$left   = $limit > 0 ? max( 0, $limit - $used ) : 0;

		/* translators: 1: theme or plugin name, 2: number of strings. */
		$mt_purge_msg = __( 'Delete every string of “%1$s” (%2$s) in all languages? This cannot be undone — use it only for plugins or themes that are already removed.', 'mloun-translate' );
		?>
		<div class="wrap mt-wrap"
			data-mt-purge-msg="<?php echo esc_attr( $mt_purge_msg ); ?>">
			<?php MLOUNTR_Admin::head(); ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Interface translation', 'mloun-translate' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=mloun-translate' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Content translation', 'mloun-translate' ); ?></a>
			<hr class="wp-header-end" />

			<div class="mt-step" style="margin:16px 0">
				<div class="mt-step-head">
					<span class="mt-step-no">1</span>
					<h2><?php esc_html_e( 'Choose language', 'mloun-translate' ); ?></h2>
				</div>
				<p class="mt-step-hint"><?php esc_html_e( 'Theme and plugin strings listed below belong to the language selected here.', 'mloun-translate' ); ?></p>
				<ul class="mt-lang-tabs">
					<?php
					foreach ( $codes as $mt_c ) :
						$mt_s = MLOUNTR_Store::stats( $mt_c );
						?>
						<li class="<?php echo $mt_c === $code ? 'is-active' : ''; ?>">
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'mloun-translate-interface', 'lang' => $mt_c ), admin_url( 'admin.php' ) ) ); ?>">
								<img class="mt-lang-flag" src="<?php echo esc_url( MLOUNTR_Languages::flag_url( $mt_c ) ); ?>" alt="" width="18" height="12" />
								<?php echo esc_html( MLOUNTR_Languages::native( $mt_c ) ); ?>
								<span class="mt-pill"><?php echo (int) $mt_s['total']; ?></span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>

			<?php
			$mt_src = isset( $_GET['src'] ) ? sanitize_text_field( wp_unslash( $_GET['src'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( '' !== $mt_src ) :
				$mt_q      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				$mt_st     = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				$mt_res = MLOUNTR_Store::query(
					array(
						'lang'         => $code,
						'context_like' => $mt_src,
						'search'       => $mt_q,
						'status'       => ( '' === $mt_st ) ? '' : (int) $mt_st,
						'per_page'     => 50,
						'paged'        => isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1, // phpcs:ignore WordPress.Security.NonceVerification
					)
				);
				?>
				<div class="mt-card">
					<h2>
						<?php echo esc_html( str_replace( array( 'theme:', 'plugin:' ), array( 'Theme · ', 'Plugin · ' ), $mt_src ) ); ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'mloun-translate-interface', 'lang' => $code ), admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Back', 'mloun-translate' ); ?></a>
					</h2>
					<p class="description"><?php esc_html_e( 'Edit any string by hand — changes save automatically. Use machine translation only where you need it.', 'mloun-translate' ); ?></p>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mt-filters" style="margin:0 0 12px">
						<input type="hidden" name="page" value="mloun-translate-interface" />
						<input type="hidden" name="lang" value="<?php echo esc_attr( $code ); ?>" />
						<input type="hidden" name="src" value="<?php echo esc_attr( $mt_src ); ?>" />
						<select name="status">
							<option value=""><?php esc_html_e( 'Any status', 'mloun-translate' ); ?></option>
							<option value="0" <?php selected( $mt_st, '0' ); ?>><?php esc_html_e( 'Untranslated', 'mloun-translate' ); ?></option>
							<option value="1" <?php selected( $mt_st, '1' ); ?>><?php esc_html_e( 'Machine', 'mloun-translate' ); ?></option>
							<option value="2" <?php selected( $mt_st, '2' ); ?>><?php esc_html_e( 'Reviewed', 'mloun-translate' ); ?></option>
						</select>
						<input type="search" name="s" value="<?php echo esc_attr( $mt_q ); ?>" placeholder="<?php esc_attr_e( 'Search strings…', 'mloun-translate' ); ?>" />
						<button class="button"><?php esc_html_e( 'Filter', 'mloun-translate' ); ?></button>
						<span class="mt-test" style="margin-left:8px">
							<?php
							printf(
								/* translators: 1: shown rows, 2: total rows. */
								esc_html__( '%1$s of %2$s strings', 'mloun-translate' ),
								esc_html( number_format_i18n( count( $mt_res['rows'] ) ) ),
								esc_html( number_format_i18n( (int) $mt_res['total'] ) )
							);
							?>
						</span>
					</form>

					<table class="widefat striped mt-strings">
						<thead>
							<tr>
								<th style="width:38%"><?php esc_html_e( 'Source', 'mloun-translate' ); ?></th>
								<th style="width:44%"><?php esc_html_e( 'Translation', 'mloun-translate' ); ?></th>
								<th style="width:18%"><?php esc_html_e( 'Status', 'mloun-translate' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( ! $mt_res['rows'] ) : ?>
								<tr><td colspan="3"><em><?php esc_html_e( 'No strings match this filter.', 'mloun-translate' ); ?></em></td></tr>
							<?php else : ?>
								<?php foreach ( $mt_res['rows'] as $mt_row ) : ?>
									<tr>
										<td><?php echo esc_html( $mt_row['source'] ); ?></td>
										<td>
											<textarea class="mt-inline" rows="2"
												data-source="<?php echo esc_attr( $mt_row['source'] ); ?>"
												data-context="<?php echo esc_attr( $mt_row['context'] ); ?>"><?php echo esc_textarea( (string) $mt_row['translated'] ); ?></textarea>
										</td>
										<td class="mt-status">
											<?php if ( '' === trim( (string) $mt_row['translated'] ) ) : ?>
												<span class="mt-badge mt-badge-missing"><?php esc_html_e( 'Untranslated', 'mloun-translate' ); ?></span>
											<?php elseif ( 2 === (int) $mt_row['status'] ) : ?>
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
					<?php if ( $mt_res['pages'] > 1 ) : ?>
						<div class="tablenav"><div class="tablenav-pages">
							<?php
							echo wp_kses_post(
								paginate_links(
									array(
										'base'      => add_query_arg( 'paged', '%#%' ),
										'format'    => '',
										'total'     => (int) $mt_res['pages'],
										'current'   => isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1, // phpcs:ignore WordPress.Security.NonceVerification
										'prev_text' => '&laquo;',
										'next_text' => '&raquo;',
									)
								)
							);
							?>
						</div></div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="mt-card">
				<div class="mt-step-head" style="margin-bottom:6px">
					<span class="mt-step-no">2</span>
					<h2><?php esc_html_e( 'Theme and plugin UI strings', 'mloun-translate' ); ?></h2>
				</div>
				<p class="description">
					<?php esc_html_e( 'Buttons, navigation, checkout labels and messages. These live in .mo catalogues, not in page content. Changes here affect the whole site.', 'mloun-translate' ); ?>
				</p>

				<p>
					<button type="button" class="button" id="mt-load-theme"><?php esc_html_e( 'Load theme strings', 'mloun-translate' ); ?></button>
					<button type="button" class="button" id="mt-load-plugin"><?php esc_html_e( 'Load plugin strings', 'mloun-translate' ); ?></button>
					<button type="button" class="button" id="mt-export-mo"><?php esc_html_e( 'Write language packs (.mo)', 'mloun-translate' ); ?></button>
					<span id="mt-load-out" class="mt-test" style="margin-left:8px"></span>
				</p>
				<?php
				$mt_th_new = MLOUNTR_Scan::catalogs_changed( 'theme' );
				$mt_pl_new = MLOUNTR_Scan::catalogs_changed( 'plugin' );
				?>
				<?php if ( $mt_th_new || $mt_pl_new ) : ?>
					<p class="mt-catalog-update">
						<strong><?php esc_html_e( 'Catalogs changed since the last import:', 'mloun-translate' ); ?></strong>
						<?php
						$mt_parts = array();
						if ( $mt_th_new ) {
							$mt_parts[] = __( 'theme', 'mloun-translate' );
						}
						if ( $mt_pl_new ) {
							$mt_parts[] = __( 'plugins', 'mloun-translate' );
						}
						echo esc_html( implode( ' + ', $mt_parts ) . ' — ' . __( 'reload to merge the new strings.', 'mloun-translate' ) );
						?>
					</p>
				<?php endif; ?>
				<p class="description" style="margin:8px 0 14px;max-width:820px">
					<?php esc_html_e( '“Write language packs” does not download anything: it builds standard .mo files in uploads/mloun-translate/mo/ (separate folders for plugins and themes, for example woocommerce-zh_CN.mo). They are never written to wp-content/languages — a plugin is not allowed to modify that directory. WordPress picks them up through the override_load_textdomain filter, so theme and plugin strings are translated on prefixed URLs such as /zh/ even while the WordPress locale itself stays English. The database remains the source of truth: write the packs again after editing translations.', 'mloun-translate' ); ?>
					<?php
					$mt_state = (array) get_option( 'mlountr_import_state', array() );
					if ( ! empty( $mt_state['theme']['time'] ) || ! empty( $mt_state['plugin']['time'] ) ) {
						$mt_last = max( (int) ( $mt_state['theme']['time'] ?? 0 ), (int) ( $mt_state['plugin']['time'] ?? 0 ) );
						/* translators: %s: date and time of the last catalog import. */
						echo '<br /><em>' . esc_html( sprintf( __( 'Last import: %s', 'mloun-translate' ), date_i18n( 'Y-m-d H:i', $mt_last ) ) ) . '</em>';
					}
					?>
				</p>
					<?php $mt_mo_r = (array) get_option( 'mlountr_mo_result', array() ); ?>
<p style="display:none">
				</p>

				<?php
				$mt_mo_map = array();
				if ( ( $mt_mo_r['lang'] ?? '' ) === $code ) {
					foreach ( (array) ( $mt_mo_r['files'] ?? array() ) as $mt_mf ) {
						$mt_mo_map[ (string) $mt_mf['slug'] ] = $mt_mf;
					}
				}
				?>
				<?php if ( ! $groups ) : ?>
					<p><em><?php esc_html_e( 'Nothing loaded yet. Use the buttons above to read the theme and plugin catalogues.', 'mloun-translate' ); ?></em></p>
				<?php else : ?>
					<table class="widefat striped" style="margin-top:10px">
						<thead>
							<tr>
								<th style="width:34px"><input type="checkbox" id="mt-if-all" /></th>
								<th><?php esc_html_e( 'Source', 'mloun-translate' ); ?></th>
								<th style="width:230px"><?php esc_html_e( 'Language pack', 'mloun-translate' ); ?></th>
								<th style="width:80px"><?php esc_html_e( 'Size', 'mloun-translate' ); ?></th>
								<th style="width:110px"><?php esc_html_e( 'Strings', 'mloun-translate' ); ?></th>
								<th style="width:110px"><?php esc_html_e( 'Untranslated', 'mloun-translate' ); ?></th>
								<th style="width:130px"><?php esc_html_e( 'Est. characters', 'mloun-translate' ); ?></th>
								<th style="width:90px"><?php esc_html_e( 'Front end', 'mloun-translate' ); ?></th>
								<th style="width:80px"><?php esc_html_e( 'PO', 'mloun-translate' ); ?></th>
								<th style="width:70px"></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $groups as $mt_ctx => $mt_total ) :
								$mt_missing = MLOUNTR_Store::pending_count( $code, 0, $mt_ctx );
								$mt_chars   = MLOUNTR_Store::context_chars( $code, $mt_ctx );
								?>
								<tr>
									<td><input type="checkbox" class="mt-if-cb" value="<?php echo esc_attr( $mt_ctx ); ?>"
										data-pending="<?php echo (int) $mt_missing; ?>" data-chars="<?php echo (int) $mt_chars; ?>" /></td>
									<td>
										<strong>
											<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'mloun-translate-interface', 'lang' => $code, 'src' => $mt_ctx ), admin_url( 'admin.php' ) ) ); ?>">
												<?php echo esc_html( str_replace( array( 'theme:', 'plugin:' ), array( 'Theme · ', 'Plugin · ' ), $mt_ctx ) ); ?>
											</a>
										</strong>
										<?php if ( $mt_chars > $left && $left > 0 ) : ?>
											<span class="mt-badge mt-badge-missing" style="margin-left:6px"><?php esc_html_e( 'over today\'s quota', 'mloun-translate' ); ?></span>
										<?php endif; ?>
									</td>
									<?php
									$mt_slug = preg_replace( '/^(theme|plugin):/', '', (string) $mt_ctx );
									$mt_pack = isset( $mt_mo_map[ $mt_slug ] ) ? $mt_mo_map[ $mt_slug ] : null;
									?>
									<td><?php echo $mt_pack ? '<code>' . esc_html( basename( $mt_pack['file'] ) ) . '</code>' : '—'; ?></td>
									<td><?php echo ( $mt_pack && file_exists( $mt_pack['file'] ) ) ? esc_html( size_format( (int) filesize( $mt_pack['file'] ) ) ) : '—'; ?></td>
									<td><?php echo esc_html( number_format_i18n( $mt_total ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $mt_missing ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $mt_chars ) ); ?></td>
									<td>
										<?php
										$mt_group = MLOUNTR_Cache::group_of( $mt_ctx );
										$mt_front = ! in_array( strtolower( $mt_group ), array_map( 'strtolower', (array) MLOUNTR_Cache::admin_only() ), true );
										?>
										<label class="mt-toggle" title="<?php esc_attr_e( 'Load this domain on the front end', 'mloun-translate' ); ?>">
											<input type="checkbox" class="mt-scope-toggle" data-group="<?php echo esc_attr( $mt_group ); ?>" <?php checked( $mt_front ); ?> />
											<span></span>
										</label>
									</td>
									<td>
										<a class="button button-small"
											href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mlountr_po&lang=' . rawurlencode( $code ) . '&group=' . rawurlencode( $mt_group ) ), 'mlountr_po' ) ); ?>">
											.po
										</a>
									</td>
									<td>
										<span role="button" tabindex="0" class="mt-purge"
											data-group="<?php echo esc_attr( $mt_group ); ?>"
											data-name="<?php echo esc_attr( str_replace( array( 'theme:', 'plugin:' ), array( 'Theme · ', 'Plugin · ' ), $mt_ctx ) ); ?>"
											data-total="<?php echo (int) $mt_total; ?>">
											<?php esc_html_e( 'Delete', 'mloun-translate' ); ?>
										</span>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<p style="margin-top:12px">
						<button type="button" class="button button-primary" id="mt-if-translate">
							<?php esc_html_e( 'Machine-translate selected', 'mloun-translate' ); ?>
						</button>
						<button type="button" class="button" id="mt-if-stop" style="display:none"><?php esc_html_e( 'Stop', 'mloun-translate' ); ?></button>
						<span id="mt-if-out" class="mt-test" style="margin-left:8px">
							<?php
							printf(
								/* translators: 1: characters used today, 2: daily limit. */
								esc_html__( 'Today: %1$s used, %2$s left', 'mloun-translate' ),
								esc_html( number_format_i18n( $used ) ),
								$limit > 0 ? esc_html( number_format_i18n( $left ) ) : esc_html__( 'unlimited', 'mloun-translate' )
							);
							?>
						</span>
					</p>
				<?php endif; ?>
			</div>

			<?php ob_start(); ?>
			( function () {
				var S = <?php echo wp_json_encode(
					array(
						'exporting'  => __( 'Exporting…', 'mloun-translate' ),
						/* translators: 1: number of .mo files, 2: number of strings, 3: target directory. */
						'exported'   => __( 'Exported %1$s .mo files · %2$s strings → %3$s', 'mloun-translate' ),
						'exportFail' => __( 'Export failed.', 'mloun-translate' ),
						'frontOn'    => __( 'front end enabled', 'mloun-translate' ),
						'frontOff'   => __( 'front end disabled', 'mloun-translate' ),
						'deleting'   => __( 'Deleting…', 'mloun-translate' ),
						/* translators: 1: number of deleted strings, 2: theme or plugin name. */
						'deleted'    => __( 'Deleted %1$s strings of %2$s', 'mloun-translate' ),
						'deleteFail' => __( 'Delete failed.', 'mloun-translate' ),
					)
				); ?>;

				function load( kind ) {
					var o = document.getElementById( 'mt-load-out' );
					o.textContent = 'Reading ' + kind + ' catalogues…';
					fetch( MLOUNTR_ADMIN.restUrl + 'import-catalog', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MLOUNTR_ADMIN.nonce },
						body: JSON.stringify( { kind: kind } )
					} ).then( function ( r ) { return r.json(); } ).then( function ( r ) {
						o.textContent = kind + ': ' + ( r.files || 0 ) + ' files, ' + ( r.strings || 0 ) + ' strings, ' + ( r.inserted || 0 ) + ' rows';
						setTimeout( function () { location.reload(); }, 1200 );
					} ).catch( function () { o.textContent = 'Failed.'; } );
				}
				// Front-end scope toggles.
				[].forEach.call( document.querySelectorAll( '.mt-scope-toggle' ), function ( cb ) {
					cb.addEventListener( 'change', function () {
						var group = cb.getAttribute( 'data-group' );
						if ( ! window.MLOUNTR_ADMIN ) { return; }
						fetch( MLOUNTR_ADMIN.restUrl + 'scope', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MLOUNTR_ADMIN.nonce },
							body: JSON.stringify( { group: group, front: cb.checked } )
						} ).then( function ( r ) { return r.json(); } ).then( function () {
							var o = document.getElementById( 'mt-load-out' );
							if ( o ) { o.textContent = group + ' · ' + ( cb.checked ? S.frontOn : S.frontOff ); }
						} ).catch( function () { cb.checked = ! cb.checked; } );
					} );
				} );

				// Delete a domain that no longer exists.
				[].forEach.call( document.querySelectorAll( '.mt-purge' ), function ( el ) {
					function run() {
						if ( ! window.MLOUNTR_ADMIN ) { return; }
						var group = el.getAttribute( 'data-group' );
						var name  = el.getAttribute( 'data-name' );
						var total = el.getAttribute( 'data-total' );
						var holder = document.querySelector( '.mt-wrap' );
						var msg   = ( holder ? holder.getAttribute( 'data-mt-purge-msg' ) : '' ) || '';
						msg = msg.replace( '%1$s', name ).replace( '%2$s', total );
						var NL = String.fromCharCode( 10 ), BS = String.fromCharCode( 92 );
						msg = msg.split( BS + 'n' ).join( NL );
						if ( ! window.confirm( msg ) ) { return; }
						var o = document.getElementById( 'mt-load-out' );
						if ( o ) { o.textContent = S.deleting; }
						fetch( MLOUNTR_ADMIN.restUrl + 'purge-domain', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MLOUNTR_ADMIN.nonce },
							body: JSON.stringify( { group: group } )
						} ).then( function ( r ) { return r.json(); } ).then( function ( r ) {
							var row = el.closest( 'tr' );
							if ( row && row.parentNode ) { row.parentNode.removeChild( row ); }
							if ( o ) { o.textContent = S.deleted.replace( '%1$s', r.deleted || 0 ).replace( '%2$s', group ); }
						} ).catch( function () { if ( o ) { o.textContent = S.deleteFail; } } );
					}
					el.addEventListener( 'click', run );
					el.addEventListener( 'keydown', function ( e ) {
						if ( 'Enter' === e.key || ' ' === e.key ) { e.preventDefault(); run(); }
					} );
				} );

				var moBtn = document.getElementById( 'mt-export-mo' );
				if ( moBtn ) {
					moBtn.addEventListener( 'click', function () {
						if ( ! window.MLOUNTR_ADMIN ) { return; }
						var o = document.getElementById( 'mt-load-out' );
						moBtn.disabled = true;
						o.textContent = S.exporting;
						fetch( MLOUNTR_ADMIN.restUrl + 'export-mo', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MLOUNTR_ADMIN.nonce },
							body: JSON.stringify( { lang: '<?php echo esc_js( $code ); ?>' } )
						} ).then( function ( r ) { return r.json(); } ).then( function ( r ) {
							moBtn.disabled = false;
							o.textContent = S.exported.replace( '%1$s', r.files || 0 ).replace( '%2$s', r.entries || 0 ).replace( '%3$s', r.dir || '' );
						} ).catch( function () { moBtn.disabled = false; o.textContent = S.exportFail; } );
					} );
				}

				var lt = document.getElementById( 'mt-load-theme' );
				var lp = document.getElementById( 'mt-load-plugin' );
				if ( lt ) { lt.addEventListener( 'click', function () { load( 'theme' ); } ); }
				if ( lp ) { lp.addEventListener( 'click', function () { load( 'plugin' ); } ); }

				var all = document.getElementById( 'mt-if-all' );
				if ( all ) {
					all.addEventListener( 'change', function () {
						[].forEach.call( document.querySelectorAll( '.mt-if-cb' ), function ( c ) { c.checked = all.checked; } );
					} );
				}

				var btn  = document.getElementById( 'mt-if-translate' );
				var stop = document.getElementById( 'mt-if-stop' );
				var out  = document.getElementById( 'mt-if-out' );
				if ( ! btn ) { return; }

				var halted = false, done = 0;
				stop.addEventListener( 'click', function () { halted = true; } );

				btn.addEventListener( 'click', function () {
					var picked = [].filter.call( document.querySelectorAll( '.mt-if-cb:checked' ), function ( c ) { return c.checked; } );
					if ( ! picked.length ) { out.textContent = 'Select at least one source.'; return; }
					halted = false; done = 0;
					btn.disabled = true; stop.style.display = '';

					var queue = picked.map( function ( c ) { return c.value; } );

					( function nextSource() {
						if ( halted || ! queue.length ) {
							btn.disabled = false; stop.style.display = 'none';
							out.textContent = ( halted ? 'Stopped. ' : 'Done. ' ) + done + ' strings translated.';
							if ( ! halted ) { setTimeout( function () { window.location.reload(); }, 700 ); }
							return;
						}
						var ctx = queue.shift();
						( function step() {
							fetch( MLOUNTR_ADMIN.restUrl + 'translate-pending', {
								method: 'POST',
								headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': MLOUNTR_ADMIN.nonce },
								body: JSON.stringify( { lang: '<?php echo esc_js( $code ); ?>', limit: 20, context: ctx } )
							} ).then( function ( r ) { return r.json(); } ).then( function ( r ) {
								var b = ( r && r.data ) ? r.data : r;
								done += ( b && b.translated ) ? b.translated : 0;
								out.textContent = ctx + ' — translated ' + done + ' · remaining ' + ( ( b && b.remaining ) || 0 );
								if ( halted ) { nextSource(); return; }
								if ( b && b.stuck ) { nextSource(); return; }
								if ( b && b.remaining > 0 ) { setTimeout( step, 150 ); } else { nextSource(); }
							} ).catch( function () { nextSource(); } );
						} )();
					} )();
				} );
			} )();
			<?php mlountr_collect_js( ob_get_clean() ); ?>
		</div>
		<?php
	}
}
