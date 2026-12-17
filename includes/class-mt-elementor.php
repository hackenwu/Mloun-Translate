<?php
/**
 * Elementor data walker.
 *
 * Elementor stores every widget's copy inside `_elementor_data` as a nested
 * JSON structure. Translating the settings values before render keeps the
 * markup intact and gives us exact field boundaries.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_Elementor
 */
class MLOUNTR_Elementor {

	/**
	 * Keys that never carry user-visible copy.
	 *
	 * @var string[]
	 */
	private static $skip_keys = array(
		'_id', '_element_id', '_css_classes', '_template', '_column_size',
		'eltype', 'widgettype', 'templateid', 'template_id',
		'url', 'link', 'src', 'href', 'target', 'nofollow', 'custom_attributes',
		'color', 'background', 'image', 'icon', 'svg', 'media',
		'animation', 'position', 'align', 'spacing', 'padding', 'margin',
		'border', 'radius', 'shadow', 'typography', 'font', 'weight',
		'transform', 'transition', 'duration', 'delay', 'opacity', 'z_index',
		'column', 'columns', 'gap', 'order', 'offset', 'width', 'height',
		'size', 'min_height', 'max_height', 'unit', 'units',
		'template', 'post_type', 'taxonomy', 'query', 'include', 'exclude',
		'selector', 'css', 'style', 'layout', 'direction', 'justify', 'wrap',
		'overflow', 'display', 'visibility', 'breakpoint', 'responsive',
		'cache', 'cache_key', 'global', 'id', 'class', 'tag', 'html_tag',
		'_animation', 'space', 'space_between', 'space_around',
	);

	/**
	 * Enum-ish values that are layout tokens, not copy.
	 *
	 * @var string[]
	 */
	private static $enums = array(
		'none', 'yes', 'no', 'true', 'false', 'left', 'right', 'center', 'top',
		'bottom', 'start', 'end', 'middle', 'solid', 'dashed', 'dotted', 'double',
		'hidden', 'visible', 'auto', 'inherit', 'initial', 'unset',
		'block', 'inline', 'inline-block', 'flex', 'grid', 'row', 'column',
		'wrap', 'nowrap', 'cover', 'contain', 'repeat', 'stretch', 'baseline',
		'italic', 'normal', 'bold', 'bolder', 'lighter', 'uppercase', 'lowercase',
		'capitalize', 'underline', 'overline', 'line-through', 'ltr', 'rtl',
		'absolute', 'relative', 'fixed', 'static', 'sticky', 'pointer',
		'px', 'em', 'rem', 'vh', 'vw', 'ms', 'deg', 'custom',
	);

	/**
	 * Register hooks.
	 */
	/**
	 * Elementor caches rendered widget HTML per element, keyed on the raw
	 * settings — not on the language. Without these guards the first language
	 * to render wins and every other language shows its markup.
	 */
	public static function init() {
		add_filter( 'elementor/frontend/builder_content_data', array( __CLASS__, 'filter_data' ), 20, 2 );
		add_filter( 'elementor/element/is_cached', array( __CLASS__, 'element_cache_off' ) );

		add_action( 'elementor/element/after_section_end', array( __CLASS__, 'controls' ), 10, 3 );

		// Hard stop: never read a cached element while translating, and never
		// let a translated render write one back. This is what actually keeps
		// languages apart when Elementor still has its cache module loaded.
		add_filter( 'get_post_metadata', array( __CLASS__, 'block_cache_read' ), 10, 4 );
		add_filter( 'update_post_metadata', array( __CLASS__, 'block_cache_write' ), 10, 4 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'block_cache_write' ), 10, 4 );
	}

	/**
	 * Disable Elementor's element cache for translated pages only, at runtime.
	 *
	 * Nothing is persisted: the experiment option stays untouched and the
	 * original behaviour comes back as soon as the plugin is deactivated.
	 *
	 * @param bool $cached Whether Elementor may serve a cached element.
	 * @return bool
	 */
	public static function element_cache_off( $cached ) {
		if ( ! mlountr_is_translating() ) {
			return $cached;
		}
		return false;
	}

	/**
	 * Is this meta key an Elementor render cache?
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_elementor_cache_key( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}
		$k = strtolower( $key );
		return false !== strpos( $k, 'elementor' ) && false !== strpos( $k, 'cache' );
	}

	/**
	 * Hide cached element HTML from translated requests.
	 *
	 * @param mixed  $value     Short-circuit value.
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Single.
	 * @return mixed
	 */
	public static function block_cache_read( $value, $object_id, $meta_key, $single ) {
		if ( mlountr_is_translating() && self::is_elementor_cache_key( $meta_key ) ) {
			return $single ? '' : array();
		}
		return $value;
	}

	/**
	 * Prevent translated renders from poisoning the cache.
	 *
	 * @param mixed  $check     Short-circuit value.
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @param mixed  $meta_value Value.
	 * @return mixed
	 */
	public static function block_cache_write( $check, $object_id, $meta_key, $meta_value = null ) {
		if ( mlountr_is_translating() && self::is_elementor_cache_key( $meta_key ) ) {
			return false;
		}
		return $check;
	}



	/**
	 * "Mloun Translate" panel in the Elementor Advanced tab.
	 *
	 * @param \Elementor\Element_Base $element    Element.
	 * @param string                  $section_id Section id.
	 * @param array                   $args       Args.
	 */
	public static function controls( $element, $section_id, $args ) {
		if ( ! is_object( $element ) || ! method_exists( $element, 'start_controls_section' ) ) {
			return;
		}
		if ( ! class_exists( '\Elementor\Controls_Manager' ) ) {
			return;
		}

		// Containers and widgets fire different section ids, so add the panel on
		// the first section we see for each element instance instead of matching
		// a hard-coded section name.
		static $done = array();
		$key = spl_object_id( $element );
		if ( isset( $done[ $key ] ) ) {
			return;
		}
		$done[ $key ] = true;

		$options = array();
		foreach ( (array) MLOUNTR_Languages::codes() as $code ) {
			$options[ $code ] = MLOUNTR_Languages::native( $code );
		}

		$element->start_controls_section(
			'mlountr_language_section',
			array(
				'label' => __( 'Mloun Translate', 'mloun-translate' ),
				'tab'   => \Elementor\Controls_Manager::TAB_ADVANCED,
			)
		);

		$element->add_control(
			'mlountr_restrict',
			array(
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label'        => __( 'Restrict element to language', 'mloun-translate' ),
				/* translators: %s: language code */
				'description'  => __( 'Show this element only in the selected languages.', 'mloun-translate' ),
				'label_on'     => __( 'Yes', 'mloun-translate' ),
				'label_off'    => __( 'No', 'mloun-translate' ),
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$element->add_control(
			'mlountr_langs',
			array(
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'multiple'    => true,
				'label'       => __( 'Select language', 'mloun-translate' ),
				'options'     => $options,
				'condition'   => array( 'mlountr_restrict' => 'yes' ),
				'label_block' => true,
			)
		);

		$element->end_controls_section();
	}

	/**
	 * Is the element hidden in the current language?
	 *
	 * @param array $settings Element settings.
	 * @return bool
	 */
	private static function hidden_here( array $settings ) {
		if ( empty( $settings['mlountr_restrict'] ) || 'yes' !== $settings['mlountr_restrict'] ) {
			return false;
		}
		$allowed = isset( $settings['mlountr_langs'] ) ? (array) $settings['mlountr_langs'] : array();
		$allowed = array_filter( array_map( 'strval', $allowed ) );
		if ( ! $allowed ) {
			return false;
		}
		return ! in_array( (string) MLOUNTR_Router::current(), $allowed, true );
	}


	/**
	 * Filter the Elementor element tree.
	 *
	 * @param array $data    Elements.
	 * @param int   $post_id Post id.
	 * @return array
	 */
	public static function filter_data( $data, $post_id = 0 ) {
		if ( ! is_array( $data ) || ! $data ) {
			return $data;
		}
		// Language restriction must also run on the default language, where
		// nothing is translated but elements still need to be filtered out.
		return self::walk( $data, (int) $post_id, mlountr_is_translating() );
	}

	/**
	 * Recurse through elements.
	 *
	 * @param array $elements Elements.
	 * @param int   $post_id  Post id.
	 * @return array
	 */
	private static function walk( array $elements, $post_id, $translate = true ) {
		foreach ( $elements as $i => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$settings = ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) ? $element['settings'] : array();

			// Hidden in this language: drop the element (and its children) entirely.
			if ( $settings && self::hidden_here( $settings ) ) {
				unset( $elements[ $i ] );
				continue;
			}

			if ( $translate && $settings ) {
				$elements[ $i ]['settings'] = self::walk_settings( $settings, $post_id );
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$elements[ $i ]['elements'] = self::walk( $element['elements'], $post_id, $translate );
			}
		}
		return $elements;
	}

	/**
	 * Recurse through a settings array.
	 *
	 * @param array $settings Settings.
	 * @param int   $post_id  Post id.
	 * @return array
	 */
	private static function walk_settings( array $settings, $post_id ) {
		foreach ( $settings as $key => $value ) {
			$key_l = strtolower( (string) $key );

			if ( 0 === strpos( $key_l, 'mlountr_' ) || 0 === strpos( $key_l, 'mt_' ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$settings[ $key ] = self::walk_settings( $value, $post_id );
				continue;
			}

			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			if ( self::skip_key( $key_l ) || ! self::looks_like_copy( $value ) ) {
				continue;
			}

			$settings[ $key ] = ( false !== strpos( $value, '<' ) && false !== strpos( $value, '>' ) )
				? MLOUNTR_Translator::translate_html( $value, 'elementor' )
				: MLOUNTR_Translator::translate( $value, 'elementor' );

			// Inline-only source (e.g. "About our <u>x</u>") is wrapped by the
			// theme later; returning a block element here nests <h2><h2>…</h2></h2>.
			if ( ! preg_match( '#<(p|h[1-6]|li|div)\b#i', $value ) ) {
				$settings[ $key ] = preg_replace( '#^\s*<(p|h[1-6]|li|div)\b[^>]*>(.*)</\1>\s*$#is', '$2', (string) $settings[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * Whether a settings key is structural rather than copy.
	 *
	 * @param string $key Lowercased key.
	 * @return bool
	 */
	private static function skip_key( $key ) {
		if ( 0 === strpos( $key, '_' ) ) {
			return true;
		}
		foreach ( self::$skip_keys as $needle ) {
			if ( false !== strpos( $key, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a value looks like human copy.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function looks_like_copy( $value ) {
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 5000 ) {
			return false;
		}
		if ( ! preg_match( '/[a-zA-Z\x{4e00}-\x{9fff}]/u', $value ) ) {
			return false;
		}
		if ( preg_match( '~^(https?:|//|mailto:|tel:|data:|#|\{|\[])~i', $value ) ) {
			return false;
		}
		if ( preg_match( '/^(rgba?|hsla?)\(/i', $value ) ) {
			return false;
		}
		if ( preg_match( '/^-?[\d.]+(px|em|rem|%|vh|vw|s|ms|deg)?$/', $value ) ) {
			return false;
		}
		$lower = strtolower( $value );
		if ( in_array( $lower, self::$enums, true ) ) {
			return false;
		}
		// Icon class strings are markup, not copy: "far fa-envelope", "fas fa-phone",
		// "eicon-mail". Translating them turns the icon into an unknown class and the
		// icon-list / icon-box on the page loses its glyph.
		if ( preg_match( '/^(fa[srlb]?|fab|far|fas|fal|fad)\s+fa-/i', $value ) ) {
			return false;
		}
		if ( preg_match( '/^(eicon|wd-icon|icomoon|fontawesome)[-\w]/i', $value ) ) {
			return false;
		}
		// class lists and slugs: no spaces, lowercase, no sentence punctuation.
		if ( ! preg_match( '/\s/u', $value ) && preg_match( '/^[a-z0-9_-]+$/', $value ) ) {
			return false;
		}
		return true;
	}
}
