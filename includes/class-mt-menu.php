<?php
/**
 * Language switcher as REAL nav menu items.
 *
 * Items are created as nav_menu_item posts flagged with `_mlountr_lang`, so they
 * live in the menu structure like any other item: drag to reorder, nest under
 * a parent, rename, delete.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Menu
 */
class MLOUNTR_Menu {

	const META = '_mlountr_lang';
	const TYPE = 'mlountr_lang';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_head-nav-menus.php', array( __CLASS__, 'metabox' ) );
		add_action( 'wp_ajax_mlountr_menu_add', array( __CLASS__, 'ajax_add' ) );
		add_filter( 'wp_setup_nav_menu_item', array( __CLASS__, 'setup_item' ) );
		add_filter( 'nav_menu_link_attributes', array( __CLASS__, 'link_attributes' ), 10, 3 );
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'dedupe_items' ), 20, 2 );
		add_filter( 'walker_nav_menu_start_el', array( __CLASS__, 'protect_output' ), 10, 4 );
		add_filter( 'nav_menu_item_title', array( __CLASS__, 'filter_title' ), 10, 4 );
	}

	/**
	 * Language names must never go through the translation dictionary.
	 *
	 * Wraps our anchors in the markers the output fallback already skips, so
	 * "简体中文" stays "简体中文" on every language.
	 *
	 * @param string   $output Anchor HTML.
	 * @param WP_Post  $item   Menu item.
	 * @param int      $depth  Depth.
	 * @param stdClass $args   Args.
	 * @return string
	 */
	/**
	 * Menu title with an optional SVG flag in front.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private static function decorate( $code ) {
		$name  = MLOUNTR_Languages::native( $code );
		$flags = (bool) MLOUNTR_Languages::sw( 'menu', 'flags', 1 );
		$names = (string) MLOUNTR_Languages::sw( 'menu', 'names', 'full' );
		$pos   = (string) MLOUNTR_Languages::sw( 'menu', 'flag_pos', 'before' );
		$shape = (string) MLOUNTR_Languages::sw( 'menu', 'flag_shape', 'rect' );
		$size  = (int) MLOUNTR_Languages::sw( 'menu', 'flag_size', 18 );

		$label = 'full' === $names ? $name : ( 'short' === $names ? strtoupper( str_replace( '_', '-', $code ) ) : '' );

		$img = $flags ? MLOUNTR_Switcher::flag_span( $code, $size, $shape, $pos ) : '';


		if ( ! $img ) {
			return '' !== $label ? $label : $name;
		}
		if ( '' === $label ) {
			return $img;
		}
		return ( 'after' === $pos ) ? $label . ' ' . $img : $img . ' ' . $label;
	}

	public static function protect_output( $output, $item, $depth, $args ) {
		if ( empty( $item->ID ) ) {
			return $output;
		}

		$code = self::code_for( (int) $item->ID );
		if ( '' === $code ) {
			return $output;
		}

		// Rewrite the href here: this walker filter always runs, whereas the
		// nav_menu_link_attributes filter is skipped by some theme walkers.
		if ( '__current__' !== $code && in_array( $code, MLOUNTR_Languages::codes(), true ) ) {
			$url  = is_admin() ? home_url( '/' ) : self::target_url( $code );
			$info = MLOUNTR_Languages::info( $code );

			$output = preg_replace( '/\shref="[^"]*"/i', ' href="' . esc_url( $url ) . '"', $output, 1 );
			// Always tag the anchor so the output pass knows this link owns its URL.
			if ( false === stripos( $output, 'data-mt-lang=' ) ) {
				$output = preg_replace( '#<a\b#i', '<a data-mt-lang="' . esc_attr( $code ) . '"', $output, 1 );
			}
			if ( false === stripos( $output, 'hreflang=' ) ) {
				$output = preg_replace(
					'/^<a\b/i',
					'<a data-mt-lang="' . esc_attr( $code ) . '" hreflang="' . esc_attr( str_replace( '_', '-', $info['locale'] ) ) . '" lang="' . esc_attr( $code ) . '"',
					$output,
					1
				);
			}
		}

		// Flag for every language item, including the "current language" placeholder.
		if ( false === strpos( $output, 'mt-flag' ) ) {
			$real  = ( '__current__' === $code ) ? MLOUNTR_Router::current() : $code;
			$deco  = self::decorate( $real );
			$title = isset( $item->title ) ? (string) $item->title : '';
			$hit   = ( '' !== $title ) ? ( '>' . $title . '</a>' ) : '';
			if ( '' !== $hit && false !== strpos( $output, $hit ) ) {
				$output = str_replace( $hit, '>' . $deco . '</a>', $output );
			} else {
				// Themes like Woodmart wrap the title in <span class="nav-link-text">,
				// so the plain-title replace fails: prepend only the flag instead of
				// duplicating the label.
				$flag = MLOUNTR_Switcher::flag_span(
					$real,
					(int) MLOUNTR_Languages::sw( 'menu', 'flag_size', 18 ),
					(string) MLOUNTR_Languages::sw( 'menu', 'flag_shape', 'rect' ),
					(string) MLOUNTR_Languages::sw( 'menu', 'flag_pos', 'before' )
				);
				if ( '' !== $title ) {
					$q = preg_quote( $title, '/' );
					if ( 'after' === MLOUNTR_Languages::sw( 'menu', 'flag_pos', 'before' ) ) {
						// flag after the label text
						$output = preg_replace(
							'/(' . $q . ')((?:\\s|&nbsp;)*<)/u',
							'$1' . $flag . '$2',
							$output,
							1
						);
					} else {
						// flag before the label text (any wrapper element)
						$output = preg_replace(
							'/>((?:\\s|&nbsp;)*' . $q . ')/u',
							'>' . $flag . '$1',
							$output,
							1
						);
					}
				}
				if ( false === strpos( $output, 'mt-flag' ) ) {
					$output = preg_replace( '/(<a\b[^>]*>)/i', '$1' . $flag, $output, 1 );
				}
				if ( false === strpos( $output, 'mt-flag' ) ) {
					$output = preg_replace( '/(<a\b[^>]*>)/i', '$1' . $flag, $output, 1 );
				}

				// Short / flag-only names: rewrite the visible label (the theme keeps
				// its own <span> wrapper, so replace the native name inside it).
				$names = (string) MLOUNTR_Languages::sw( 'menu', 'names', 'full' );
				if ( 'full' !== $names ) {
					$native = MLOUNTR_Languages::native( $real );
					$label  = ( 'short' === $names ) ? strtoupper( str_replace( '_', '-', $real ) ) : '';
					if ( '' !== $native && false !== strpos( $output, $native ) ) {
						$output = str_replace( $native, $label, $output );
					}
				}
			}
		}

		return '<!--MTSWS-->' . $output . '<!--MTSWE-->';
	}

	/**
	 * Kept for the debug endpoint.
	 *
	 * @return array
	 */
	public static function seen() {
		return array();
	}

	/**
	 * Register the metabox.
	 */
	public static function metabox() {
		add_meta_box(
			'mlountr_menu_switcher',
			__( 'Language Switcher', 'mloun-translate' ),
			array( __CLASS__, 'box' ),
			'nav-menus',
			'side',
			'default'
		);
	}

	/**
	 * Metabox body: checkboxes + one "add" button (like WordPress' own panels).
	 */
	public static function box() {
		global $nav_menu_selected_id;
		$menu_id = (int) $nav_menu_selected_id;
		if ( ! $menu_id ) {
			$menu_id = isset( $_GET['menu'] ) ? (int) $_GET['menu'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$nonce   = wp_create_nonce( 'mlountr_menu_add' );

		$rows = array( '__current__' => __( 'Current Language', 'mloun-translate' ) );
		foreach ( MLOUNTR_Languages::codes() as $code ) {
			$rows[ $code ] = MLOUNTR_Languages::native( $code );
		}
		?>
		<div class="mt-menu-box">
			<p class="description" style="margin-top:0">
				<?php esc_html_e( 'Tick the languages to add to this menu, then click “Add to menu”. Afterwards you can drag to reorder and nest them.', 'mloun-translate' ); ?>
			</p>

			<?php foreach ( $rows as $code => $label ) : ?>
				<label style="display:block;margin:6px 0">
					<input type="checkbox" class="mt-lang-cb" value="<?php echo esc_attr( $code ); ?>" />
					<?php echo esc_html( $label ); ?>
					<code style="font-size:11px;color:#888"><?php echo esc_html( substr( $code, 0, 12 ) ); ?></code>
				</label>
			<?php endforeach; ?>

			<p style="margin:12px 0 4px">
				<button type="button" class="button button-primary" id="mt-menu-add"
					data-menu="<?php echo (int) $menu_id; ?>"
					data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<?php esc_html_e( 'Add to menu', 'mloun-translate' ); ?>
				</button>
			</p>
			<p class="description" id="mt-menu-msg" style="margin:6px 0 0"></p>
		</div>
		<?php ob_start(); ?>
		( function () {
			var btn = document.getElementById( 'mt-menu-add' );
			if ( ! btn ) { return; }

			btn.addEventListener( 'click', function () {
				var boxes = document.querySelectorAll( '.mt-lang-cb:checked' );
				var msg   = document.getElementById( 'mt-menu-msg' );

				if ( ! boxes.length ) {
					msg.textContent = '<?php echo esc_js( __( 'Select at least one language first', 'mloun-translate' ) ); ?>';
					return;
				}

				var body = new URLSearchParams();
				body.append( 'action', 'mlountr_menu_add' );
				body.append( 'menu', btn.getAttribute( 'data-menu' ) );
				body.append( '_wpnonce', btn.getAttribute( 'data-nonce' ) );
				Array.prototype.forEach.call( boxes, function ( cb ) {
					body.append( 'codes[]', cb.value );
				} );

				btn.disabled = true;
				msg.textContent = '<?php echo esc_js( __( 'Adding…', 'mloun-translate' ) ); ?>';

				fetch( window.ajaxurl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: body.toString()
				} ).then( function ( r ) {
					return r.json();
				} ).then( function ( res ) {
					if ( res && res.success ) {
						window.location.reload();
						return;
					}
					btn.disabled = false;
					msg.textContent = ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Add failed', 'mloun-translate' ) ); ?>';
				} ).catch( function () {
					btn.disabled = false;
					msg.textContent = '<?php echo esc_js( __( 'Request failed — please refresh the page and try again', 'mloun-translate' ) ); ?>';
				} );
			} );
		} )();
		<?php mlountr_collect_js( ob_get_clean() ); ?>
		<?php
	}

	/**
	 * AJAX: create the checked language items in one go.
	 */
	public static function ajax_add() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permission', 'mloun-translate' ) ), 403 );
		}
		check_ajax_referer( 'mlountr_menu_add' );

		$menu_id = isset( $_POST['menu'] ) ? (int) $_POST['menu'] : 0;
		if ( ! $menu_id && isset( $_POST['menu_id'] ) ) {
			$menu_id = (int) $_POST['menu_id'];
		}
		if ( ! $menu_id && isset( $_REQUEST['menu'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$menu_id = (int) $_REQUEST['menu'];
		}
		if ( ! $menu_id ) {
			wp_send_json_error( 'No menu selected' );
		}
		$codes   = isset( $_POST['codes'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['codes'] ) ) : array();

		if ( ! $menu_id || ! $codes ) {
			wp_send_json_error( array( 'message' => __( 'Missing parameter', 'mloun-translate' ) ) );
		}

		$valid = array_merge( array( '__current__' ), MLOUNTR_Languages::codes() );

		$existing = array();
		foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
			$code = self::code_for( (int) $item->ID );
			if ( '' !== $code ) {
				$existing[ $code ] = true;
			}
		}

		$existing = array_merge( $existing, self::stored_codes( $menu_id ) );

		$added = 0;

		foreach ( $codes as $code ) {
			if ( ! in_array( $code, $valid, true ) || isset( $existing[ $code ] ) ) {
				continue;
			}

			$item_id = wp_update_nav_menu_item(
				$menu_id,
				0,
				array(
					'menu-item-title'   => '',
					'menu-item-type'    => 'custom',
					'menu-item-object'  => 'custom',
					'menu-item-url'     => '',
					'menu-item-classes' => 'mt-menu-item',
					'menu-item-status'  => 'publish',
				)
			);

			if ( is_wp_error( $item_id ) ) {
				continue;
			}

			update_post_meta( $item_id, self::META, $code );
			$existing[ $code ] = true;
			++$added;
		}

		if ( ! $added ) {
			wp_send_json_error( array( 'message' => __( 'All selected languages are already in this menu.', 'mloun-translate' ) ) );
		}

		wp_send_json_success( array( 'added' => $added ) );
	}

	/**
	 * Read the language codes straight from post meta, bypassing any menu query
	 * caching that could hide items added moments ago.
	 *
	 * @param int $menu_id Menu id.
	 * @return array<string,bool>
	 */
	private static function stored_codes( $menu_id ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 WHERE p.post_type = 'nav_menu_item' AND tt.taxonomy = 'nav_menu' AND tt.term_id = %d",
				$menu_id
			)
		);

		$out = array();
		foreach ( (array) $ids as $id ) {
			$code = self::code_for( (int) $id );
			if ( '' !== $code ) {
				$out[ $code ] = true;
			}
		}
		return $out;
	}

	/**
	 * Fill title + URL when WordPress builds the menu item.
	 *
	 * @param object $item Menu item.
	 * @return object
	 */
	public static function setup_item( $item ) {
		if ( empty( $item->ID ) ) {
			return $item;
		}

		$code = self::code_for( (int) $item->ID );
		if ( '' === $code ) {
			return $item;
		}

		$current = MLOUNTR_Router::current();

		// Compute the URL at render time: the stored meta URL goes stale as soon as
		// the visitor moves to another page or language.
		$item->url = is_admin() ? home_url( '/' ) : self::target_url( $code );

		$item->type       = self::TYPE;
		$item->object     = self::TYPE;
		$item->type_label = __( 'Language', 'mloun-translate' );

		if ( '__current__' === $code ) {
			$item->title = MLOUNTR_Languages::native( $current );   // plain text: the admin menu editor must not show HTML
			$item->url   = '#';
		} else {
			$item->title = MLOUNTR_Languages::native( $code );
			if ( is_admin() ) {
				$item->url = home_url( '/' );
			} else {
				// target_url() derives everything from the raw request, which is
				// safe here: menu items are built (and cached) at several points,
				// so MLOUNTR_Router::current() may still be the default language.
				$item->url = self::target_url( $code );
				$item->url = (string) strtok( $item->url, '?' );
			}
		}

		$classes   = is_array( $item->classes ) ? $item->classes : array();
		$classes[] = 'mt-menu-item';
		if ( $code === $current ) {
			$classes[] = 'is-current';
		}
		$item->classes = array_values( array_unique( $classes ) );

		return $item;
	}

	/**
	 * Build the same page in another language, straight from the request path.
	 *
	 * Deliberately does not use MLOUNTR_Router::current(): menu items get set up at
	 * several points in a request (and cached), so we derive everything from
	 * the raw URI and strip whatever language prefix is there.
	 *
	 * @param string $code Target language.
	 * @return string
	 */
	private static function target_url( $code ) {
		list( $path ) = MLOUNTR_Router::original_path();

		// get_option('home'), not home_url(): our own filter prefixes home_url()
		// with the current language, which would double the prefix.
		$home_raw  = rtrim( (string) get_option( 'home' ), '/' );
		$home_path = (string) wp_parse_url( $home_raw, PHP_URL_PATH );

		if ( '' !== $home_path && '/' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		// Keep the trailing slash exactly as the request had it. Adding one
		// unconditionally produced /ar/products/ on a no-trailing-slash site:
		// WordPress' canonical redirect then dropped the language prefix and
		// the click bounced back to the English page.
		$trailing = ( '/' === substr( $path, -1 ) );
		$segments = explode( '/', trim( $path, '/' ) );

		// Strip every leading language prefix (defensive: the URI may already
		// be normalised by the router, or may still carry /zh/).
		while ( ! empty( $segments ) && in_array( $segments[0], MLOUNTR_Languages::codes(), true ) ) {
			array_shift( $segments );
		}

		$rel = '/' . implode( '/', array_filter( $segments, 'strlen' ) );
		if ( '/' !== $rel && $trailing ) {
			$rel .= '/';
		}

		/**
		 * Filters the path of a language menu item.
		 *
		 * Same contract as MLOUNTR_Router::url_for(), so PRO slug translation
		 * applies to menu items too.
		 *
		 * @param string $rel     Relative path.
		 * @param string $code    Target language.
		 * @param string $current Current language.
		 */
		$rel = (string) apply_filters( 'mlountr_slug_map', $rel, $code, MLOUNTR_Router::current() );

		if ( MLOUNTR_Languages::is_default( $code ) ) {
			return $home_raw . $rel;
		}

		return $home_raw . '/' . $code . ( '/' === $rel ? '/' : $rel );
	}


	/**
	 * Language code stored on a menu item, with a fallback to the pre-0.99 key
	 * so menus created by older builds keep working.
	 *
	 * @param int $id Menu item ID.
	 * @return string
	 */
	public static function code_for( $id ) {
		$code = (string) get_post_meta( (int) $id, self::META, true );
		if ( '' === $code ) {
			$code = (string) get_post_meta( (int) $id, '_mt_lang', true );
		}
		return $code;
	}
	/**
	 * Add hreflang/lang to the anchor.
	 *
	 * @param array  $atts Attributes.
	 * @param object $item Menu item.
	 * @param object $args Args.
	 * @return array
	 */
	/**
	 * Front-end only: put the flag into the visible menu title.
	 * The stored title stays plain text so Appearance → Menus shows no markup.
	 *
	 * @param string $title Menu title.
	 * @param object $item  Menu item.
	 * @param object $args  Args.
	 * @param int    $depth Depth.
	 * @return string
	 */
	public static function filter_title( $title, $item, $args = null, $depth = 0 ) {
		if ( ! isset( $item->_mlountr_lang ) || '' === $item->_mlountr_lang ) {
			return $title;
		}
		if ( false !== strpos( (string) $title, 'mt-flag' ) ) {
			return $title;
		}
		return self::decorate( (string) $item->_mlountr_lang );
	}

	public static function link_attributes( $atts, $item, $args ) {
		if ( empty( $item->ID ) ) {
			return $atts;
		}
		$code = self::code_for( (int) $item->ID );
		if ( '' === $code || '__current__' === $code ) {
			return $atts;
		}
		if ( in_array( $code, MLOUNTR_Languages::codes(), true ) ) {
			$info             = MLOUNTR_Languages::info( $code );
			$atts['href']     = is_admin() ? home_url( '/' ) : self::target_url( $code );
			$atts['hreflang'] = str_replace( '_', '-', $info['locale'] );
			$atts['lang']     = $code;
		}
		return $atts;
	}

	/**
	 * The "Current Language" parent already shows the active language, so drop
	 * a nested child that points at that same language (no duplicates).
	 *
	 * @param array    $items Menu items.
	 * @param stdClass $args  Args.
	 * @return array
	 */
	public static function dedupe_items( $items, $args ) {
		$current = MLOUNTR_Router::current();
		$codes   = array();
		$parents = array();

		foreach ( $items as $item ) {
			$code                = self::code_for( (int) $item->ID );
			$codes[ $item->ID ]  = $code;
			if ( '__current__' === $code ) {
				$parents[ $item->ID ] = true;
			}
		}

		if ( ! $parents ) {
			return $items;
		}

		$out  = array();
		$seen = array();

		foreach ( $items as $item ) {
			$code = $codes[ $item->ID ];

			// Never render the same language twice (even if a duplicate row exists).
			if ( '' !== $code ) {
				if ( isset( $seen[ $code ] ) ) {
					continue;
				}
				$seen[ $code ] = true;
			}

			if ( '' !== $code && '__current__' !== $code && $code === $current
				&& ! empty( $item->menu_item_parent ) && isset( $parents[ (int) $item->menu_item_parent ] ) ) {
				continue;
			}
			$out[] = $item;
		}

		return $out;
	}
}
