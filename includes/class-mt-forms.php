<?php
/**
 * Form plugins: translate what Fluent Forms returns over AJAX.
 *
 * The confirmation message ("Thank you for your message…") is not part of the
 * page HTML: Fluent Forms submits in the background and returns the message in
 * the JSON response. The output buffer never sees it, wp_doing_ajax() turns
 * translation off and the string is not discoverable from a page scan.
 *
 * These filters read the language from the page the form was submitted on,
 * look the message up in the dictionary and — when it is missing — record it
 * as a pending string so it shows up in Content translation.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Forms
 */
class MLOUNTR_Forms {

	/**
	 * Resolved language for this request ('' when unknown).
	 *
	 * @var string|null
	 */
	private static $lang = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'fluentform/submission_message_parse', array( __CLASS__, 'fluent_message' ), 20, 4 );
		add_filter( 'fluentform/submission_confirmation', array( __CLASS__, 'fluent_confirmation' ), 20, 3 );
	}

	/**
	 * Fluent Forms: confirmation message (samePage behaviour).
	 *
	 * @param string $message   Message HTML / text.
	 * @param int    $insert_id Submission id.
	 * @param array  $form_data Submitted data.
	 * @param mixed  $form      Form object.
	 * @return string
	 */
	public static function fluent_message( $message, $insert_id = 0, $form_data = array(), $form = null ) {
		return self::translate( $message );
	}

	/**
	 * Fluent Forms: final confirmation payload (also covers redirect messages).
	 *
	 * @param array $data         Return data (message, redirectUrl, action).
	 * @param mixed $form         Form object.
	 * @param array $confirmation Confirmation settings.
	 * @return array
	 */
	public static function fluent_confirmation( $data, $form = null, $confirmation = array() ) {
		if ( is_array( $data ) && ! empty( $data['message'] ) ) {
			$data['message'] = self::translate( $data['message'] );
		}
		return $data;
	}

	/**
	 * Target language for this AJAX request.
	 *
	 * The submission arrives on admin-ajax.php, so the URL carries no language
	 * prefix. The page the form lives on does: HTTP_REFERER (or WP's own
	 * _wp_http_referer field) still has the /ar/… path.
	 *
	 * @return string Language code or ''.
	 */
	private static function lang() {
		if ( null !== self::$lang ) {
			return self::$lang;
		}
		self::$lang = '';
		$targets    = array_map( 'strtolower', (array) MLOUNTR_Languages::targets() );
		if ( ! $targets ) {
			return '';
		}
		$urls = array();
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$urls[] = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		if ( ! empty( $_POST['_wp_http_referer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$urls[] = esc_url_raw( wp_unslash( $_POST['_wp_http_referer'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		foreach ( $urls as $url ) {
			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$first = strtok( ltrim( $path, '/' ), '/' );
			$first = strtolower( (string) $first );
			if ( '' !== $first && in_array( $first, $targets, true ) ) {
				self::$lang = $first;
				break;
			}
		}
		return self::$lang;
	}

	/**
	 * Translate one AJAX message, or queue it for translation.
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	private static function translate( $text ) {
		$text = (string) $text;
		if ( '' === trim( $text ) || ! class_exists( 'MLOUNTR_Store' ) ) {
			return $text;
		}
		$lang = self::lang();
		if ( '' === $lang || MLOUNTR_Languages::is_default( $lang ) ) {
			return $text;
		}

		$plain = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) ) );

		// Whole-paragraph translation (editor block, paragraph auto translate).
		if ( '' !== $plain ) {
			$row = MLOUNTR_Store::block_get( $lang, $plain );
			if ( $row && '' !== trim( (string) $row['translated'] ) ) {
				return (string) $row['translated'];
			}
		}

		$source = MLOUNTR_Store::normalize( '' !== $plain ? $plain : $text );
		if ( '' !== $source ) {
			$tr = MLOUNTR_Store::get( $lang, $source );
			if ( null !== $tr && '' !== trim( (string) $tr ) ) {
				return $tr;
			}
			// Not translated yet: queue it so Content translation can translate it.
			if ( MLOUNTR_Languages::get( 'collect_miss' ) ) {
				MLOUNTR_Store::bulk_miss(
					$lang,
					array(
						array(
							's' => $source,
							'c' => 'content',
						),
					),
					'editor'
				);
			}
		}

		return $text;
	}
}
