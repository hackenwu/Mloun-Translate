<?php
/**
 * Language switcher: shortcode, floating widget, dropdown or inline.
 *
 * The switcher must never be translated — language names stay in their own
 * language — so its output is wrapped in markers the output pass skips.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Switcher
 */
class MLOUNTR_Switcher {

	/**
	 * Register hooks.
	 */
	/**
	 * Which switcher is being rendered: floating|menu|shortcode.
	 *
	 * @var string
	 */
	private static $type = 'floating';

	/**
	 * Set only while rendering an admin preview.
	 *
	 * @var string
	 */
	private static $preview_type = '';

	/**
	 * Floating switcher already printed.
	 *
	 * @var bool
	 */
	private static $floating_done = false;

	public static function init() {
		add_shortcode( 'mlountr_language_switcher', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'mlountr-switcher', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'mloun-translate-switcher', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'floating' ), 20 );
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 200 );
	}

	/**
	 * Assets.
	 */
	public static function assets() {
		if ( count( MLOUNTR_Languages::codes() ) < 2 ) {
			return;
		}

		// Load on every front-end page. The switcher can live anywhere —
		// post content, theme/page-builder headers (Woodmart header builder,
		// Elementor templates), widgets — and scanning all of those from
		// wp_enqueue_scripts is unreliable. The assets are tiny; a page
		// without any switcher just pays a couple of cached requests.
		wp_enqueue_style( 'mt-switcher', MLOUNTR_URL . 'assets/css/switcher.css', array(), MLOUNTR_VERSION );
		wp_enqueue_script(
			'mt-switcher',
			MLOUNTR_URL . 'assets/js/switcher.js',
			array(),
			MLOUNTR_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * How many switchers already rendered on this page.
	 *
	 * @var int
	 */
	private static $rendered = 0;

	/**
	 * Wrap output in the markers that keep it out of the translation pass.
	 * The markers are only needed (and only emitted) when translating.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function wrap( $html ) {
		if ( ! mlountr_is_translating() ) {
			return $html;
		}
		return '<!--MTSWS-->' . $html . '<!--MTSWE-->';
	}

	/**
	 * Build the switch markup.
	 *
	 * @param string $style  dropdown|inline.
	 * @param string $label  Optional label.
	 * @return string
	 */
	private static function markup( $style = 'inline', $label = '' ) {
		$codes = MLOUNTR_Languages::codes();
		if ( count( $codes ) < 2 ) {
			return '';
		}
		$current = MLOUNTR_Router::current();

		$items = '';
		foreach ( $codes as $code ) {
			$info  = MLOUNTR_Languages::info( $code );
			$url   = ( $code === $current ) ? MLOUNTR_Router::canonical() : MLOUNTR_Router::url_for( $code );
			$url   = (string) strtok( $url, '?' );
			$class = ( $code === $current ) ? ' class="is-current"' : '';
			$items .= sprintf(
				'<li%s><a href="%s" hreflang="%s" lang="%s" data-mt-lang="%s">%s</a></li>',
				$class,
				esc_url( $url ),
				esc_attr( str_replace( '_', '-', $info['locale'] ) ),
				esc_attr( $code ),
				esc_attr( $code ),
				self::item_label( $code, $info )
			);
		}

		if ( 'dropdown' === $style ) {
			$html  = '<div class="mt-switch mt-switch-dropdown">';
			$html .= '<span class="mt-switch-toggle" role="button" tabindex="0" aria-haspopup="true" aria-expanded="false">';
			$html .= '<span class="mt-switch-current">' . self::item_label( $current, MLOUNTR_Languages::info( $current ), true ) . '</span>';
			$html .= '<svg class="mt-switch-caret" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
			$html .= '</span>';
			$html .= '<ul class="mt-switch-menu">' . $items . '</ul>';
			$html .= '</div>';
			return $html;
		}

		$html = '<div class="mt-switch mt-switch-inline">';
		if ( '' !== $label ) {
			$html .= '<span class="mt-switch-label">' . esc_html( $label ) . '</span>';
		}
		$html .= '<ul>' . $items . '</ul></div>';
		return $html;
	}

	/**
	 * Shortcode.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	/**
	 * Flag + name markup for one language.
	 *
	 * @param string $code     Language code.
	 * @param array  $info     Language info.
	 * @param bool   $escaped  Return HTML (true) instead of escaped text.
	 * @return string
	 */
	public static function item_label( $code, $info, $escaped = false ) {
		$flags = (bool) MLOUNTR_Languages::sw( self::$type, 'flags', 1 );
		$pos   = (string) MLOUNTR_Languages::sw( self::$type, 'flag_pos', 'before' );
		$names = (string) MLOUNTR_Languages::sw( self::$type, 'names', 'full' );

		$name = '';
		if ( 'full' === $names ) {
			$name = $info['native'];
		} elseif ( 'short' === $names ) {
			$name = strtoupper( str_replace( '_', '-', $code ) );
		}

		$shape = (string) MLOUNTR_Languages::sw( self::$type, 'flag_shape', 'rect' );
		$size  = (int) MLOUNTR_Languages::sw( self::$type, 'flag_size', 18 );
		$img   = $flags ? self::flag_span( $code, $size, $shape, $pos ) : '';

		$tpl = $img . '<span class="mt-lang-name">' . esc_html( $name ) . '</span>';

		if ( ! $img ) {
			$tpl = '<span class="mt-lang-name">' . esc_html( $name ) . '</span>';
		} elseif ( 'after' === $pos ) {
			$tpl = '<span class="mt-lang-name">' . esc_html( $name ) . '</span>' . $img;
		}

		if ( '' === $name && '' === $img ) {
			$tpl = esc_html( $info['native'] );
		}

		return $tpl;
	}

	/**
	 * Admin preview of the switcher with the current settings.
	 *
	 * @return string
	 */
	/**
	 * Flag rendered as a styled <span> with an inline background image.
	 * Themes style <img> aggressively (max-width, height, border-radius), a span
	 * with inline declarations is far more reliable across themes.
	 *
	 * @param string $code  Language code.
	 * @param int    $size  Pixel size.
	 * @param string $shape rect|square|circle.
	 * @param string $pos   before|after.
	 * @return string
	 */
	public static function flag_span( $code, $size = 18, $shape = 'rect', $pos = 'before' ) {
		$url = MLOUNTR_Languages::flag_url( $code );
		if ( ! $url ) {
			return '';
		}
		$size  = max( 10, min( 48, (int) $size ) );
		$shape = 'square' === $shape ? 'rect' : $shape;   // square crops a 4:3 flag
		$w    = 'rect' === $shape ? round( $size * 4 / 3 ) : $size;
		$h    = $size;
		$rad  = 'circle' === $shape ? '50%' : ( 'square' === $shape ? '2px' : '2px' );
		// Logical margin so RTL languages (Arabic, Hebrew) get the gap on the correct side.
		$side = 'after' === $pos ? 'margin-inline-start' : 'margin-inline-end';

		return sprintf(
			'<span class="mt-flag mt-flag-%1$s" aria-hidden="true" style="display:inline-block!important;width:%2$dpx!important;height:%3$dpx!important;min-width:%2$dpx!important;max-width:none!important;%4$s:%5$dpx!important;border-radius:%6$s!important;background:url(%7$s) center/cover no-repeat!important;vertical-align:middle!important;flex:0 0 auto!important;box-shadow:0 0 0 1px rgba(0,0,0,.08)"></span>',
			esc_attr( $shape ),
			$w,
			$h,
			$side,
			6,
			$rad,
			esc_url( $url )
		);
	}

	public static function preview( $type = 'shortcode' ) {
		$type              = in_array( $type, array( 'floating', 'menu', 'shortcode' ), true ) ? $type : 'shortcode';
		self::$type        = $type;
		self::$preview_type = $type;

		if ( 'menu' === $type ) {
			$html = '<div class="mt-menu-preview" style="display:flex!important;align-items:center!important;flex-wrap:wrap!important;gap:34px!important;padding:14px 20px!important;background:#fff;border:1px solid #e5e7eb;border-radius:6px">';
			foreach ( MLOUNTR_Languages::codes() as $code ) {
				$html .= '<span class="mt-menu-preview-item">' . self::item_label( $code, MLOUNTR_Languages::info( $code ), true ) . '</span>';
			}
			$html .= '</div>';
			return '<div class="mt-preview-box mt-preview-box-nav">' . $html . '</div>';
		}

		$out                = '<div class="mt-preview-box">' . self::shortcode( array( 'style' => 'dropdown' ) ) . '</div>';
		self::$preview_type = '';
		return $out;
	}

	public static function shortcode( $atts = array() ) {
		// A shortcode always uses the shortcode settings; only the admin preview
		// may borrow another type's settings.
		self::$type = ( '' !== self::$preview_type ) ? self::$preview_type : 'shortcode';
		$atts = shortcode_atts(
			array(
				'style' => '',
				'label' => '',
			),
			$atts,
			'mlountr_language_switcher'
		);
		$sc_style = ( '' !== (string) $atts['style'] )
			? (string) $atts['style']
			: (string) MLOUNTR_Languages::sw( 'shortcode', 'style', 'inline' );
		$html = self::markup( $sc_style, $atts['label'] );
		if ( '' === $html ) {
			return '';
		}
		++self::$rendered;
		$theme_val = (string) MLOUNTR_Languages::sw( 'shortcode', 'theme', 'light' );
		$sc_theme  = ( 0 === strpos( $theme_val, 'dark' ) ) ? 'dark' : 'light';
		$look      = in_array( $theme_val, array( 'dark-pill', 'light-pill' ), true )
			? $theme_val
			: ( in_array( $theme_val, array( 'dark-plain', 'light-plain', 'dark-border', 'light-border' ), true ) ? $theme_val : $sc_theme . '-pill' );
		$cls       = 'mt-shortcode mt-theme-' . $sc_theme . ' mt-look-' . $look;
		return self::wrap( '<div class="' . esc_attr( $cls ) . '">' . $html . '</div>' );
	}

	/**
	 * Expand the shortcode in contexts where do_shortcode already ran.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( is_string( $content ) && false !== strpos( $content, '[language-switcher' ) ) {
			$content = do_shortcode( $content );
		}
		return $content;
	}

	/**
	 * Floating switcher.
	 */
	public static function floating() {
		self::$type = 'floating';
		if ( ! MLOUNTR_Languages::get( 'switcher_fixed' ) ) {
			return;
		}
		if ( self::$floating_done ) {
			return; // printed once per request
		}
		self::$floating_done = true;
		$style = (string) MLOUNTR_Languages::sw( 'floating', 'style', 'dropdown' );
		$pos   = MLOUNTR_Languages::get( 'switcher_position', 'bottom-right' );
		$off_x = max( 0, min( 500, (int) MLOUNTR_Languages::get( 'switcher_offset_x', 18 ) ) );
		$off_y = max( 0, min( 500, (int) MLOUNTR_Languages::get( 'switcher_offset_y', 18 ) ) );
		$html  = self::markup( $style );
		if ( '' === $html ) {
			return;
		}
		++self::$rendered;
		$theme = (string) MLOUNTR_Languages::sw( 'floating', 'theme', 'dark' );
		echo self::wrap( '<div class="mt-floating mt-pos-' . esc_attr( $pos ) . ' mt-theme-' . esc_attr( $theme ) . '" style="--mt-sw-x:' . (int) $off_x . 'px;--mt-sw-y:' . (int) $off_y . 'px">' . $html . '</div>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}
}
