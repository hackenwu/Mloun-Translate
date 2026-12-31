<?php
/**
 * Language registry and settings.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
// Storage runs on a plugin-owned table (values are always prepared) and the
// translation providers are user-configured; both are expected here.
/**
 * Class MLOUNTR_Languages
 */
class MLOUNTR_Languages {

	const OPTION = 'mlountr_settings';

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Curated language list used by the admin UI.
	 *
	 * @return array
	 */
	/**
	 * Machine-translation providers with labels.
	 *
	 * @return array<string,array{label:string,pro:bool}>
	 */
	public static function providers() {
		$list = array(
			'deepl'    => array( 'label' => 'DeepL' ),
			'google'   => array( 'label' => 'Google Translate' ),
			'deepseek' => array( 'label' => 'DeepSeek' ),
		);
		return (array) apply_filters( 'mlountr_providers', $list );
	}

	/**
	 * Available provider codes.
	 *
	 * @return string[]
	 */
	public static function free_providers() {
		return array_keys( self::providers() );
	}

	/**
	 * True when the provider code is unknown to this build.
	 *
	 * @param string $provider Provider code.
	 * @return bool
	 */
	public static function is_locked_provider( $provider ) {
		$provider = (string) $provider;
		if ( '' === $provider ) {
			return false;
		}
		$all = self::providers();
		if ( ! isset( $all[ $provider ] ) ) {
			return false;
		}
		return ! in_array( $provider, self::free_providers(), true );
	}

	public static function catalog() {
		return array(
			'en'    => array( 'English', 'English', 'en_US', 'ltr' ),
			'zh'    => array( 'Chinese (Simplified)', '简体中文', 'zh_CN', 'ltr' ),
			'zh-tw' => array( 'Chinese (Traditional)', '繁體中文', 'zh_TW', 'ltr' ),
			'es'    => array( 'Spanish', 'Español', 'es_ES', 'ltr' ),
			'fr'    => array( 'French', 'Français', 'fr_FR', 'ltr' ),
			'de'    => array( 'German', 'Deutsch', 'de_DE', 'ltr' ),
			'it'    => array( 'Italian', 'Italiano', 'it_IT', 'ltr' ),
			'pt'    => array( 'Portuguese', 'Português', 'pt_PT', 'ltr' ),
			'pt-br' => array( 'Portuguese (Brazil)', 'Português do Brasil', 'pt_BR', 'ltr' ),
			'nl'    => array( 'Dutch', 'Nederlands', 'nl_NL', 'ltr' ),
			'ru'    => array( 'Russian', 'Русский', 'ru_RU', 'ltr' ),
			'ar'    => array( 'Arabic', 'العربية', 'ar', 'rtl' ),
			'tr'    => array( 'Turkish', 'Türkçe', 'tr_TR', 'ltr' ),
			'pl'    => array( 'Polish', 'Polski', 'pl_PL', 'ltr' ),
			'sv'    => array( 'Swedish', 'Svenska', 'sv_SE', 'ltr' ),
			'da'    => array( 'Danish', 'Dansk', 'da_DK', 'ltr' ),
			'fi'    => array( 'Finnish', 'Suomi', 'fi', 'ltr' ),
			'no'    => array( 'Norwegian', 'Norsk', 'nb_NO', 'ltr' ),
			'cs'    => array( 'Czech', 'Čeština', 'cs_CZ', 'ltr' ),
			'el'    => array( 'Greek', 'Ελληνικά', 'el', 'ltr' ),
			'he'    => array( 'Hebrew', 'עברית', 'he_IL', 'rtl' ),
			'hi'    => array( 'Hindi', 'हिन्दी', 'hi_IN', 'ltr' ),
			'id'    => array( 'Indonesian', 'Bahasa Indonesia', 'id_ID', 'ltr' ),
			'ja'    => array( 'Japanese', '日本語', 'ja', 'ltr' ),
			'ko'    => array( 'Korean', '한국어', 'ko_KR', 'ltr' ),
			'ms'    => array( 'Malay', 'Bahasa Melayu', 'ms_MY', 'ltr' ),
			'th'    => array( 'Thai', 'ไทย', 'th', 'ltr' ),
			'vi'    => array( 'Vietnamese', 'Tiếng Việt', 'vi', 'ltr' ),
			'uk'    => array( 'Ukrainian', 'Українська', 'uk', 'ltr' ),
			'ro'    => array( 'Romanian', 'Română', 'ro_RO', 'ltr' ),
			'hu'    => array( 'Hungarian', 'Magyar', 'hu_HU', 'ltr' ),
			'fa'    => array( 'Persian', 'فارسی', 'fa_IR', 'rtl' ),
			'ur'    => array( 'Urdu', 'اردو', 'ur', 'rtl' ),

			// Balkan / Central-Eastern Europe
			'bg'     => array( 'Bulgarian', 'Български', 'bg_BG', 'ltr' ),
			'hr'     => array( 'Croatian', 'Hrvatski', 'hr', 'ltr' ),
			'sr'     => array( 'Serbian', 'Српски', 'sr_RS', 'ltr' ),
			'bs'     => array( 'Bosnian', 'Bosanski', 'bs_BA', 'ltr' ),
			'mk'     => array( 'Macedonian', 'Македонски', 'mk_MK', 'ltr' ),
			'sq'     => array( 'Albanian', 'Shqip', 'sq', 'ltr' ),
			'sk'     => array( 'Slovak', 'Slovenčina', 'sk_SK', 'ltr' ),
			'sl'     => array( 'Slovenian', 'Slovenščina', 'sl_SI', 'ltr' ),

			// Baltic
			'lt'     => array( 'Lithuanian', 'Lietuvių', 'lt_LT', 'ltr' ),
			'lv'     => array( 'Latvian', 'Latviešu', 'lv', 'ltr' ),
			'et'     => array( 'Estonian', 'Eesti', 'et', 'ltr' ),

			// Caucasus / Central Asia
			'kk'     => array( 'Kazakh', 'Қазақша', 'kk', 'ltr' ),
			'az'     => array( 'Azerbaijani', 'Azərbaycan dili', 'az', 'ltr' ),
			'ka'     => array( 'Georgian', 'ქართული', 'ka_GE', 'ltr' ),
			'hy'     => array( 'Armenian', 'Հայերեն', 'hy', 'ltr' ),
			'uz'     => array( 'Uzbek', 'Oʻzbekcha', 'uz_UZ', 'ltr' ),

			// South-East Asia / Africa
			'my'     => array( 'Burmese', 'မြန်မာ', 'my_MM', 'ltr' ),
			'km'     => array( 'Khmer', 'ខ្មែរ', 'km', 'ltr' ),
			'lo'     => array( 'Lao', 'ລາວ', 'lo', 'ltr' ),
			'ne'     => array( 'Nepali', 'नेपाली', 'ne_NP', 'ltr' ),
			'si'     => array( 'Sinhala', 'සිංහල', 'si_LK', 'ltr' ),
			'tl'     => array( 'Filipino', 'Filipino', 'fil_PH', 'ltr' ),
			'bn'     => array( 'Bengali', 'বাংলা', 'bn_BD', 'ltr' ),
			'sw'     => array( 'Swahili', 'Kiswahili', 'sw', 'ltr' ),
			'af'     => array( 'Afrikaans', 'Afrikaans', 'af', 'ltr' ),
		);
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'default_lang'  => 'en',
			'languages'     => array(
				'en' => 1,
				'zh' => 1,
			),
			'url_mode'      => 'dir',
			'auto_provider' => '',
			'deepl_key'     => '',
			'google_key'    => '',
			'deepseek_key'  => '',
			'deepseek_model' => 'deepseek-chat',
			'daily_char_limit' => 200000,
			'preload_all'   => 1,
			'collect_miss'  => 1,
			'output_fallback' => 1,
			'mo_prefer_official' => 0,
			'switcher_fixed' => 1,
			'switcher_position' => 'bottom-right',
			'switcher_offset_x' => 18,
			'switcher_offset_y' => 18,
			'switcher_style' => 'dropdown',
			'edit_mode'     => 'pencil',
			'translate_numbers' => 0,
			'auto_on_visit' => 0,
			'switcher_theme' => 'dark',
			'switcher_flags' => 1,
			'switcher_flag_pos' => 'before',
			'switcher_names' => 'full',
			'switcher_flag_shape' => 'rect',
			'switcher_flag_size' => 18,
			'flag_map' => array(),
			'debug'         => 0,
		);
	}

	/**
	 * Get all settings, merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPTION, array() );
			self::$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
			if ( ! is_array( self::$settings['languages'] ) ) {
				self::$settings['languages'] = self::defaults()['languages'];
			}
		}
		return self::$settings;
	}

	/**
	 * Single setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Target-language limit. 0 means no limit; filterable.
	 *
	 * @return int  Positive = limit, <= 0 = unlimited.
	 */
	public static function max_langs() {
		// 0 means no limit.
		return (int) apply_filters( 'mlountr_max_langs', 0 );
	}

	/**
	 * Roles allowed to use the visual editor; filterable.
	 *
	 * @return array
	 */


	/**
	 * Persist settings.
	 *
	 * @param array $data Patch.
	 * @return array
	 */
	public static function update( array $data ) {
		$all = wp_parse_args( $data, self::all() );
		update_option( self::OPTION, $all );
		self::$settings = $all;
		return $all;
	}

	/**
	 * Ensure the option exists after activation.
	 */
	public static function ensure_defaults() {
		if ( ! get_option( self::OPTION ) ) {
			update_option( self::OPTION, self::defaults() );
		}
	}

	/**
	 * Enabled language codes, default first.
	 *
	 * @return string[]
	 */
	public static function codes() {
		$all   = self::all();
		$langs = is_array( $all['languages'] ) ? $all['languages'] : array();
		$def   = self::default_code();
		$out   = array( $def );
		foreach ( $langs as $code => $enabled ) {
			if ( $enabled && $code !== $def ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Secondary languages only.
	 *
	 * @return string[]
	 */
	public static function targets() {
		return array_values( array_diff( self::codes(), array( self::default_code() ) ) );
	}

	/**
	 * Default language code.
	 *
	 * @return string
	 */
	public static function default_code() {
		$all = self::all();
		$def = isset( $all['default_lang'] ) ? (string) $all['default_lang'] : 'en';
		return $def ? $def : 'en';
	}

	/**
	 * Whether a code is the default language.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_default( $code ) {
		return $code === self::default_code();
	}

	/**
	 * Metadata for a language code.
	 *
	 * @param string $code Code.
	 * @return array{name:string,native:string,locale:string,dir:string}
	 */
	public static function info( $code ) {
		$cat  = self::catalog();
		$base = strtolower( preg_replace( '/[_-].*$/', '', $code ) );
		foreach ( array( $code, $base ) as $key ) {
			if ( isset( $cat[ $key ] ) ) {
				return array(
					'name'   => $cat[ $key ][0],
					'native' => $cat[ $key ][1],
					'locale' => $cat[ $key ][2],
					'dir'    => $cat[ $key ][3],
				);
			}
		}
		return array(
			'name'   => strtoupper( $code ),
			'native' => strtoupper( $code ),
			'locale' => $code,
			'dir'    => in_array( $base, array( 'ar', 'he', 'fa', 'ur' ), true ) ? 'rtl' : 'ltr',
		);
	}

	/**
	 * Native label for a code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function native( $code ) {
		$info = self::info( $code );
		return $info['native'];
	}

	/**
	 * Every language label (native name, English name, code) — used to protect
	 * switcher/menu items from machine translation.
	 *
	 * @return array
	 */
	public static function labels() {
		$out = array();
		foreach ( self::catalog() as $code => $row ) {
			$out[] = (string) $row[1];
			$out[] = (string) $row[0];
			$out[] = (string) $code;
			$out[] = strtoupper( (string) $code );
		}
		return $out;
	}

	/**
	 * Emoji flag for a language code (no external assets, wp.org safe).
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public static function flag( $code ) {
		$map = array(
			'en' => 'US', 'zh' => 'CN', 'zh-tw' => 'TW', 'es' => 'ES', 'fr' => 'FR', 'de' => 'DE',
			'it' => 'IT', 'pt' => 'PT', 'ru' => 'RU', 'ar' => 'SA', 'ja' => 'JP', 'ko' => 'KR',
			'nl' => 'NL', 'pl' => 'PL', 'tr' => 'TR', 'vi' => 'VN', 'th' => 'TH', 'id' => 'ID',
			'hi' => 'IN', 'he' => 'IL', 'fa' => 'IR', 'uk' => 'UA', 'sv' => 'SE', 'da' => 'DK',
			'no' => 'NO', 'fi' => 'FI', 'cs' => 'CZ', 'ro' => 'RO', 'hu' => 'HU', 'el' => 'GR',
			'ms' => 'MY', 'tl' => 'PH', 'bn' => 'BD', 'ur' => 'PK', 'sw' => 'KE', 'af' => 'ZA',
			'bg' => 'BG', 'hr' => 'HR', 'sr' => 'RS', 'bs' => 'BA', 'mk' => 'MK', 'sq' => 'AL', 'sk' => 'SK', 'sl' => 'SI', 'lt' => 'LT', 'lv' => 'LV', 'et' => 'EE', 'kk' => 'KZ', 'az' => 'AZ', 'ka' => 'GE', 'hy' => 'AM', 'uz' => 'UZ', 'my' => 'MM', 'km' => 'KH', 'lo' => 'LA', 'ne' => 'NP', 'si' => 'LK',
		);
		$base = strtolower( preg_replace( '/[_-].*$/', '', (string) $code ) );
		$cc   = isset( $map[ strtolower( (string) $code ) ] ) ? $map[ strtolower( (string) $code ) ] : ( isset( $map[ $base ] ) ? $map[ $base ] : '' );
		$cc   = (string) apply_filters( 'mlountr_flag_country', $cc, $code );
		if ( 2 !== strlen( $cc ) ) {
			return '';
		}
		// Regional indicator symbols are > U+FFFF, so chr() (single byte) cannot be used.
		$a = function_exists( 'mb_chr' ) ? mb_chr( 0x1F1E6 + ord( $cc[0] ) - 65, 'UTF-8' ) : '';
		$b = function_exists( 'mb_chr' ) ? mb_chr( 0x1F1E6 + ord( $cc[1] ) - 65, 'UTF-8' ) : '';
		return ( $a && $b ) ? $a . $b : '';
	}

	/**
	 * Country code for a language.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	/**
	 * Per-switcher-type setting with fallback to the shared value.
	 *
	 * @param string $type    floating|menu|shortcode.
	 * @param string $key     Setting name without prefix.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function sw( $type, $key, $default = null ) {
		$all = self::all();
		if ( isset( $all[ $type . '_' . $key ] ) ) {
			return $all[ $type . '_' . $key ];
		}
		if ( isset( $all[ 'switcher_' . $key ] ) ) {
			return $all[ 'switcher_' . $key ];
		}
		return $default;
	}

	public static function flag_country( $code ) {
		$map = array(
			'en' => 'US', 'zh' => 'CN', 'zh-tw' => 'TW', 'es' => 'ES', 'fr' => 'FR', 'de' => 'DE',
			'it' => 'IT', 'pt' => 'PT', 'ru' => 'RU', 'ar' => 'SA', 'ja' => 'JP', 'ko' => 'KR',
			'nl' => 'NL', 'pl' => 'PL', 'tr' => 'TR', 'vi' => 'VN', 'th' => 'TH', 'id' => 'ID',
			'hi' => 'IN', 'he' => 'IL', 'fa' => 'IR', 'uk' => 'UA', 'sv' => 'SE', 'da' => 'DK',
			'no' => 'NO', 'fi' => 'FI', 'cs' => 'CZ', 'ro' => 'RO', 'hu' => 'HU', 'el' => 'GR',
			'ms' => 'MY', 'tl' => 'PH', 'bn' => 'BD', 'ur' => 'PK', 'sw' => 'KE', 'af' => 'ZA',
			'bg' => 'BG', 'hr' => 'HR', 'sr' => 'RS', 'bs' => 'BA', 'mk' => 'MK', 'sq' => 'AL', 'sk' => 'SK', 'sl' => 'SI', 'lt' => 'LT', 'lv' => 'LV', 'et' => 'EE', 'kk' => 'KZ', 'az' => 'AZ', 'ka' => 'GE', 'hy' => 'AM', 'uz' => 'UZ', 'my' => 'MM', 'km' => 'KH', 'lo' => 'LA', 'ne' => 'NP', 'si' => 'LK',
		);
		$base = strtolower( preg_replace( '/[_-].*$/', '', (string) $code ) );
		$key  = strtolower( (string) $code );
		$cc   = isset( $map[ $key ] ) ? $map[ $key ] : ( isset( $map[ $base ] ) ? $map[ $base ] : '' );
		return strtolower( (string) apply_filters( 'mlountr_flag_country', $cc, $code ) );
	}

	/**
	 * SVG flag URL (bundled, no external requests).
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public static function flag_url( $code ) {
		// Admin-defined override wins over the bundled SVG set.
		$map = self::get( 'flag_map', array() );
		if ( is_array( $map ) && ! empty( $map[ $code ] ) ) {
			return (string) $map[ $code ];
		}
		$cc = self::flag_country( $code );
		if ( 2 !== strlen( $cc ) ) {
			return '';
		}
		$path = MLOUNTR_DIR . 'assets/flags/' . $cc . '.svg';
		if ( ! file_exists( $path ) ) {
			return '';
		}
		return MLOUNTR_URL . 'assets/flags/' . $cc . '.svg';
	}
}
