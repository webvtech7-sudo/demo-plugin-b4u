<?php
/**
 * Google reCAPTCHA v2 (checkbox) and v3 (score) support.
 *
 * The secret key is only ever used in the server-side siteverify request.
 * The site key is public by design (it must be rendered in the page).
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'B4LZ_Captcha' ) ) :

class B4LZ_Captcha {

	const ACTION = 'b4lz_lead';

	/**
	 * Whether reCAPTCHA is effectively enabled (toggle on AND both keys saved).
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$s = B4LZ_Settings::get();
		return ! empty( $s['captcha_enabled'] )
			&& '' !== trim( (string) $s['captcha_site_key'] )
			&& '' !== trim( (string) $s['captcha_secret'] );
	}

	/**
	 * Current version: 'v2' or 'v3'.
	 *
	 * @return string
	 */
	public static function version() {
		return 'v3' === B4LZ_Settings::get( 'captcha_version' ) ? 'v3' : 'v2';
	}

	/**
	 * Enqueue the Google reCAPTCHA script appropriate for the version.
	 * Called when a form is rendered so pages without the form stay light.
	 */
	public static function enqueue() {
		if ( ! self::is_enabled() ) {
			return;
		}
		$site_key = trim( (string) B4LZ_Settings::get( 'captcha_site_key' ) );
		$src      = 'v3' === self::version()
			? 'https://www.google.com/recaptcha/api.js?render=' . rawurlencode( $site_key )
			: 'https://www.google.com/recaptcha/api.js';
		wp_enqueue_script( 'b4lz-recaptcha', $src, array(), null, true );
	}

	/**
	 * Render the reCAPTCHA markup for a form instance.
	 *
	 * @param int $instance Form instance number (for unique ids).
	 * @return string HTML or empty string.
	 */
	public static function render( $instance ) {
		if ( ! self::is_enabled() ) {
			return '';
		}
		$site_key = trim( (string) B4LZ_Settings::get( 'captcha_site_key' ) );
		if ( 'v3' === self::version() ) {
			return '<div class="bzldf-field bzldf-field--wide bzldf-recaptcha-wrap">'
				. '<input type="hidden" name="g-recaptcha-response" id="bzldf-recaptcha-token-' . esc_attr( $instance ) . '" value="">'
				. '<p class="bzldf-recaptcha-note">' . esc_html__( 'Protected by reCAPTCHA. By submitting, you agree to your enquiry being processed for follow-up.', 'build4u-zoho-leads' ) . '</p>'
				. '</div>';
		}
		return '<div class="bzldf-field bzldf-field--wide bzldf-recaptcha-wrap">'
			. '<div class="g-recaptcha" data-sitekey="' . esc_attr( $site_key ) . '" data-theme="light"></div>'
			. '</div>';
	}

	/**
	 * Verify a token with Google. Fails closed: any problem verifying means reject.
	 *
	 * @param string $token Visitor token.
	 * @param string $ip    Visitor IP (hashed by caller for storage; raw IP is sent only to Google).
	 * @return bool
	 */
	public static function verify( $token, $ip ) {
		if ( ! self::is_enabled() ) {
			return true;
		}
		$token = trim( (string) $token );
		if ( '' === $token ) {
			return false;
		}
		$secret = trim( (string) B4LZ_Settings::get( 'captcha_secret' ) );
		$body   = array(
			'secret'   => $secret,
			'response' => $token,
		);
		if ( '' !== $ip ) {
			$body['remoteip'] = $ip;
		}
		$response = wp_remote_post(
			'https://www.google.com/recaptcha/api/siteverify',
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'body'      => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || empty( $decoded['success'] ) ) {
			return false;
		}
		if ( 'v3' === self::version() ) {
			$action = isset( $decoded['action'] ) ? (string) $decoded['action'] : '';
			if ( 0 !== strcasecmp( $action, self::ACTION ) ) {
				return false;
			}
			$score = isset( $decoded['score'] ) ? floatval( $decoded['score'] ) : 0;
			$min   = floatval( B4LZ_Settings::get( 'captcha_min_score' ) );
			if ( $score < $min ) {
				return false;
			}
		}
		return true;
	}
}

endif;
