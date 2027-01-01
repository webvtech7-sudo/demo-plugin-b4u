<?php
/**
 * Settings storage, sanitisation and the admin settings screen.
 *
 * Security rules enforced here:
 *  - Secrets (client secret, tokens, reCAPTCHA secret) are never printed back
 *    into the page. Fields render empty with a "saved" placeholder; leaving a
 *    secret field blank keeps the previously saved value.
 *  - The whole settings screen requires the manage_options capability.
 *  - Test-connection / token-exchange AJAX handlers are admin-only + nonce.
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'B4LZ_Settings' ) ) :

class B4LZ_Settings {

	/**
	 * Whether the current write is an intentional programmatic update.
	 *
	 * The settings form sanitiser treats absent checkboxes as unchecked and
	 * blank secrets as "keep the old value". A token exchange or disconnect is
	 * neither a form submission, so it must be able to write one key (including
	 * an intentional blank) without reinterpreting the rest of the option.
	 *
	 * @var bool
	 */
	private static $programmatic_update = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_b4lz_test_zoho', array( __CLASS__, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_b4lz_fetch_fields', array( __CLASS__, 'ajax_fetch_fields' ) );
		add_action( 'wp_ajax_b4lz_exchange_grant', array( __CLASS__, 'ajax_exchange_grant' ) );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'form_title'         => 'Start a project enquiry',
			'form_intro'         => 'Fields marked * are required. We reply personally.',
			'button_text'        => 'Submit Now',
			'success_message'    => 'Thank you. Your enquiry has been received — we will get back to you shortly.',
			'notify_enabled'     => 1,
			'notify_email'       => '',
			'captcha_enabled'    => 0,
			'captcha_version'    => 'v2',
			'captcha_site_key'   => '',
			'captcha_secret'     => '',
			'captcha_min_score'  => 0.5,
			'zoho_enabled'       => 1,
			'zoho_dc'            => 'in',
			'zoho_accounts_url'  => '',
			'zoho_api_domain'    => '',
			'zoho_client_id'     => '',
			'zoho_client_secret' => '',
			'zoho_refresh_token' => '',
			'zoho_access_token'  => '',
			'zoho_redirect_uri'  => '',
			'zoho_module'        => 'Leads',
			'zoho_custom_module' => '',
			'map_first_name'     => 'First_Name',
			'map_last_name'      => 'Last_Name',
			'map_phone'          => 'Phone',
			'map_email'          => 'Email',
			'map_company'        => 'Company',
			'map_services'       => '',
			'map_requirements'   => 'Description',
			'map_source_url'     => '',
			'lead_source_api'    => '',
			'lead_source_value'  => '',
			'lead_status_api'    => '',
			'lead_status_value'  => '',
			'extra_fields'       => '',
		);
	}

	/**
	 * Keys that hold secrets and must never be output.
	 *
	 * @return array
	 */
	public static function secret_keys() {
		return array( 'zoho_client_secret', 'zoho_refresh_token', 'zoho_access_token', 'captcha_secret' );
	}

	/**
	 * Get all settings or a single key.
	 *
	 * @param string|null $key Setting key, or null for all.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$saved    = get_option( B4LZ_OPTION, array() );
		$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( null === $key ) {
			return $settings;
		}
		return isset( $settings[ $key ] ) ? $settings[ $key ] : '';
	}

	/**
	 * Update a single setting key (used after a successful grant-code exchange).
	 *
	 * @param string $key   Setting key.
	 * @param string $value New value.
	 */
	public static function update_key( $key, $value ) {
		$defaults = self::defaults();
		if ( ! array_key_exists( $key, $defaults ) ) {
			return;
		}

		$settings         = self::get();
		$settings[ $key ] = $value;

		// Do not run the settings-form sanitiser for this internal write. It is
		// important for blank secrets: a disconnect must be able to clear one.
		self::$programmatic_update = true;
		try {
			update_option( B4LZ_OPTION, $settings, false );
		} finally {
			self::$programmatic_update = false;
		}
	}

	/**
	 * Explicitly clear a secret without triggering the form's blank-secret
	 * preservation rule.
	 *
	 * @param string $key Secret setting key.
	 */
	public static function clear_key( $key ) {
		if ( ! in_array( $key, self::secret_keys(), true ) ) {
			return;
		}
		self::update_key( $key, '' );
	}

	/**
	 * Seed defaults on activation (without overwriting existing settings).
	 */
	public static function activate_defaults() {
		if ( false === get_option( B4LZ_OPTION, false ) ) {
			add_option( B4LZ_OPTION, self::defaults(), '', false );
		}
	}

	/**
	 * Zoho data centres: accounts host + API domain per data centre.
	 *
	 * @return array
	 */
	public static function dc_presets() {
		return array(
			'in'      => array( 'label' => 'India (zoho.in)', 'accounts' => 'https://accounts.zoho.in', 'api' => 'https://www.zohoapis.in' ),
			'com'     => array( 'label' => 'US (zoho.com)', 'accounts' => 'https://accounts.zoho.com', 'api' => 'https://www.zohoapis.com' ),
			'eu'      => array( 'label' => 'Europe (zoho.eu)', 'accounts' => 'https://accounts.zoho.eu', 'api' => 'https://www.zohoapis.eu' ),
			'com.au'  => array( 'label' => 'Australia (zoho.com.au)', 'accounts' => 'https://accounts.zoho.com.au', 'api' => 'https://www.zohoapis.com.au' ),
			'jp'      => array( 'label' => 'Japan (zoho.jp)', 'accounts' => 'https://accounts.zoho.jp', 'api' => 'https://www.zohoapis.jp' ),
			'cn'      => array( 'label' => 'China (zoho.com.cn)', 'accounts' => 'https://accounts.zoho.com.cn', 'api' => 'https://www.zohoapis.com.cn' ),
			'sa'      => array( 'label' => 'Saudi Arabia (zoho.sa)', 'accounts' => 'https://accounts.zoho.sa', 'api' => 'https://www.zohoapis.sa' ),
			'ca'      => array( 'label' => 'Canada (zohocloud.ca)', 'accounts' => 'https://accounts.zohocloud.ca', 'api' => 'https://www.zohoapis.ca' ),
		);
	}

	/**
	 * Validate a custom Zoho URL override. Only https Zoho hosts are accepted.
	 *
	 * @param string $url Candidate URL.
	 * @return string Sanitised URL or empty string.
	 */
	public static function sanitize_zoho_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host || 0 !== strpos( $url, 'https://' ) ) {
			return '';
		}
		// Allow official Zoho account/API hosts only (including multi-DC domains).
		if ( false === strpos( $host, 'zoho' ) && false === strpos( $host, 'zohocloud' ) ) {
			return '';
		}
		return rtrim( $url, '/' );
	}

	/**
	 * Resolved Zoho Accounts host (token endpoint base).
	 *
	 * @return string
	 */
	public static function accounts_url() {
		$custom = self::sanitize_zoho_url( self::get( 'zoho_accounts_url' ) );
		if ( '' !== $custom ) {
			return $custom;
		}
		$presets = self::dc_presets();
		$dc      = self::get( 'zoho_dc' );
		return isset( $presets[ $dc ] ) ? $presets[ $dc ]['accounts'] : $presets['in']['accounts'];
	}

	/**
	 * Resolved Zoho CRM API domain.
	 *
	 * @return string
	 */
	public static function api_domain() {
		$custom = self::sanitize_zoho_url( self::get( 'zoho_api_domain' ) );
		if ( '' !== $custom ) {
			return $custom;
		}
		$presets = self::dc_presets();
		$dc      = self::get( 'zoho_dc' );
		return isset( $presets[ $dc ] ) ? $presets[ $dc ]['api'] : $presets['in']['api'];
	}

	/**
	 * Validate a Zoho API field/module name.
	 *
	 * @param string $name Candidate API name.
	 * @return string Sanitised API name or empty string.
	 */
	public static function sanitize_api_name( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $name ) ) {
			return '';
		}
		if ( false !== strpos( $name, '__' ) ) {
			return '';
		}
		if ( '_' === substr( $name, -1 ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * Standard modules offered in the module selector.
	 *
	 * @return array
	 */
	public static function standard_modules() {
		return array( 'Leads', 'Contacts', 'Accounts', 'Deals' );
	}

	/**
	 * Resolved target module API name.
	 *
	 * @return string
	 */
	public static function module() {
		$module = self::get( 'zoho_module' );
		if ( 'Custom' === $module ) {
			$custom = self::sanitize_api_name( self::get( 'zoho_custom_module' ) );
			return '' !== $custom ? $custom : 'Leads';
		}
		return in_array( $module, self::standard_modules(), true ) ? $module : 'Leads';
	}

	/**
	 * Field-mapping presets per module. Zoho field API names differ per module,
	 * so the admin can load a preset and fine-tune each mapping afterwards.
	 *
	 * @return array
	 */
	public static function mapping_presets() {
		return array(
			'Leads'    => array(
				'map_first_name' => 'First_Name', 'map_last_name' => 'Last_Name', 'map_phone' => 'Phone',
				'map_email' => 'Email', 'map_company' => 'Company', 'map_services' => '',
				'map_requirements' => 'Description', 'map_source_url' => '',
			),
			'Contacts' => array(
				'map_first_name' => 'First_Name', 'map_last_name' => 'Last_Name', 'map_phone' => 'Phone',
				'map_email' => 'Email', 'map_company' => '', 'map_services' => '',
				'map_requirements' => 'Description', 'map_source_url' => '',
			),
			'Accounts' => array(
				'map_first_name' => '', 'map_last_name' => 'Account_Name', 'map_phone' => 'Phone',
				'map_email' => 'Email', 'map_company' => '', 'map_services' => '',
				'map_requirements' => 'Description', 'map_source_url' => '',
			),
			'Deals'    => array(
				'map_first_name' => '', 'map_last_name' => 'Deal_Name', 'map_phone' => '',
				'map_email' => 'Email', 'map_company' => '', 'map_services' => '',
				'map_requirements' => 'Description', 'map_source_url' => '',
			),
			'Custom'   => array(
				'map_first_name' => '', 'map_last_name' => '', 'map_phone' => '',
				'map_email' => '', 'map_company' => '', 'map_services' => '',
				'map_requirements' => '', 'map_source_url' => '',
			),
		);
	}

	/**
	 * Register the settings group with the sanitiser.
	 */
	public static function register() {
		register_setting(
			'b4lz_settings_group',
			B4LZ_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	/**
	 * Sanitise settings on save. Secret fields: blank input keeps the old value,
	 * so a saved secret is never overwritten with an empty string and never echoed.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		if ( self::$programmatic_update ) {
			return $input;
		}

		$old = self::get();
		if ( ! is_array( $input ) ) {
			return $old;
		}
		$out = $old;

		$text_keys = array( 'form_title', 'form_intro', 'button_text', 'success_message', 'captcha_site_key', 'zoho_client_id', 'zoho_redirect_uri', 'zoho_custom_module', 'lead_source_value', 'lead_status_value' );
		foreach ( $text_keys as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( $input[ $key ] ) );
			}
		}
		$out['form_title']        = wp_trim_words( $out['form_title'], 12, '' );
		$out['form_intro']        = wp_trim_words( $out['form_intro'], 30, '' );
		$out['button_text']       = '' !== $out['button_text'] ? $out['button_text'] : 'Submit Now';
		$out['zoho_redirect_uri'] = esc_url_raw( $out['zoho_redirect_uri'] );
		$out['zoho_custom_module'] = self::sanitize_api_name( $out['zoho_custom_module'] );

		// Checkboxes (absent when unchecked).
		$bool_keys = array( 'notify_enabled', 'captcha_enabled', 'zoho_enabled' );
		foreach ( $bool_keys as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? 1 : 0;
		}

		// Notify email.
		if ( isset( $input['notify_email'] ) ) {
			$out['notify_email'] = sanitize_email( wp_unslash( $input['notify_email'] ) );
		}

		// reCAPTCHA.
		$out['captcha_version'] = ( isset( $input['captcha_version'] ) && 'v3' === $input['captcha_version'] ) ? 'v3' : 'v2';
		if ( isset( $input['captcha_min_score'] ) ) {
			$score                    = floatval( $input['captcha_min_score'] );
			$out['captcha_min_score'] = round( max( 0, min( 1, $score ) ), 2 );
		}

		// Zoho data centre + custom URL overrides.
		$presets = self::dc_presets();
		if ( isset( $input['zoho_dc'] ) && isset( $presets[ $input['zoho_dc'] ] ) ) {
			$out['zoho_dc'] = $input['zoho_dc'];
		}
		foreach ( array( 'zoho_accounts_url', 'zoho_api_domain' ) as $url_key ) {
			if ( isset( $input[ $url_key ] ) ) {
				$clean = self::sanitize_zoho_url( wp_unslash( $input[ $url_key ] ) );
				// An invalid non-empty override is rejected and the old value kept.
				if ( '' !== $clean || '' === trim( (string) $input[ $url_key ] ) ) {
					$out[ $url_key ] = $clean;
				}
			}
		}

		// Module selection.
		if ( isset( $input['zoho_module'] ) ) {
			$allowed = array_merge( self::standard_modules(), array( 'Custom' ) );
			$out['zoho_module'] = in_array( $input['zoho_module'], $allowed, true ) ? $input['zoho_module'] : 'Leads';
		}

		// Field mappings (API names are case-sensitive in Zoho).
		$map_keys = array( 'map_first_name', 'map_last_name', 'map_phone', 'map_email', 'map_company', 'map_services', 'map_requirements', 'map_source_url', 'lead_source_api', 'lead_status_api' );
		foreach ( $map_keys as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = self::sanitize_api_name( wp_unslash( $input[ $key ] ) );
			}
		}

		// Extra static Zoho fields, one "Api_Name|value" per line (max 20 lines).
		if ( isset( $input['extra_fields'] ) ) {
			$lines  = array();
			$raw    = sanitize_textarea_field( wp_unslash( $input['extra_fields'] ) );
			foreach ( explode( "\n", $raw ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$parts = explode( '|', $line, 2 );
				$name  = isset( $parts[0] ) ? self::sanitize_api_name( $parts[0] ) : '';
				$value = isset( $parts[1] ) ? trim( $parts[1] ) : '';
				if ( '' !== $name && '' !== $value ) {
					$lines[] = $name . '|' . $value;
				}
				if ( count( $lines ) >= 20 ) {
					break;
				}
			}
			$out['extra_fields'] = implode( "\n", $lines );
		}

		// Secrets: blank input keeps the previously saved secret (never echoed back).
		foreach ( self::secret_keys() as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$candidate = trim( (string) wp_unslash( $input[ $key ] ) );
				if ( '' !== $candidate ) {
					$out[ $key ] = $candidate;
				}
			}
		}

		return $out;
	}

	/**
	 * Add the settings screen as a submenu of the Leads post type.
	 */
	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . B4LZ_Leads::POST_TYPE,
			__( 'Build4U Leads Settings', 'build4u-zoho-leads' ),
			__( 'Settings & Zoho', 'build4u-zoho-leads' ),
			'manage_options',
			'b4lz-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Enqueue admin assets only on this plugin's screens.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_admin_assets( $hook_suffix ) {
		$screen = get_current_screen();
		$is_settings = $screen && false !== strpos( $screen->id, 'b4lz-settings' );
		$is_leads    = $screen && 'b4u_lead' === $screen->post_type;
		if ( ! $is_settings && ! $is_leads ) {
			return;
		}
		b4lz_enqueue_fonts();
		wp_register_style( 'b4lz-admin', B4LZ_URL . 'assets/css/b4lz-admin.css', array(), B4LZ_VERSION );
		wp_enqueue_style( 'b4lz-admin' );
		wp_register_script( 'b4lz-admin', B4LZ_URL . 'assets/js/b4lz-admin.js', array(), B4LZ_VERSION, true );
		wp_enqueue_script( 'b4lz-admin' );
		wp_localize_script(
			'b4lz-admin',
			'b4lzAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'b4lz_admin' ),
				'i18n'    => array(
					'testing'    => __( 'Testing connection…', 'build4u-zoho-leads' ),
					'fetching'   => __( 'Fetching fields from Zoho…', 'build4u-zoho-leads' ),
					'exchanging' => __( 'Exchanging grant code…', 'build4u-zoho-leads' ),
					'presetNote' => __( 'Mapping preset loaded for this module. Adjust any field API name, then save settings.', 'build4u-zoho-leads' ),
				),
			)
		);
	}

	/**
	 * Check admin AJAX requests: capability + nonce.
	 */
	private static function guard_admin_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'build4u-zoho-leads' ) ), 403 );
		}
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'b4lz_admin' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'build4u-zoho-leads' ) ), 403 );
		}
	}

	/**
	 * AJAX: test the Zoho connection (returns a generic status only, no secrets or raw API data).
	 */
	public static function ajax_test_connection() {
		self::guard_admin_ajax();
		$result = B4LZ_Zoho::test_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 200 );
		}
		wp_send_json_success( array( 'message' => $result ) );
	}

	/**
	 * AJAX: fetch field API names for the selected module to power mapping suggestions.
	 * Returns field API names + labels only (no record data, no secrets).
	 */
	public static function ajax_fetch_fields() {
		self::guard_admin_ajax();
		$requested = isset( $_POST['module'] ) ? self::sanitize_api_name( wp_unslash( $_POST['module'] ) ) : '';
		$module    = '' !== $requested ? $requested : self::module();
		$fields    = B4LZ_Zoho::fetch_fields( $module );
		if ( is_wp_error( $fields ) ) {
			wp_send_json_error( array( 'message' => $fields->get_error_message() ), 200 );
		}
		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: 1: number of fields, 2: module API name. */
				_n( 'Loaded %1$s field from the Zoho %2$s module. Click a mapping box to pick a suggestion.', 'Loaded %1$s fields from the Zoho %2$s module. Click a mapping box to pick a suggestion.', count( $fields ), 'build4u-zoho-leads' ),
				count( $fields ),
				$module
			),
			'fields'  => $fields,
		) );
	}

	/**
	 * AJAX: exchange a one-time Zoho grant code for a refresh token and store it.
	 * The refresh token itself is never returned to the browser.
	 */
	public static function ajax_exchange_grant() {
		self::guard_admin_ajax();
		$code      = isset( $_POST['grant_code'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['grant_code'] ) ) ) : '';
		$redirect  = isset( $_POST['redirect_uri'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_uri'] ) ) : '';
		$saved_uri = trim( (string) self::get( 'zoho_redirect_uri' ) );
		if ( '' === $redirect && '' !== $saved_uri ) {
			$redirect = $saved_uri;
		}
		if ( '' === $code ) {
			wp_send_json_error( array( 'message' => __( 'Paste the grant code generated in Zoho first.', 'build4u-zoho-leads' ) ), 200 );
		}
		if ( '' === $redirect ) {
			wp_send_json_error( array( 'message' => __( 'Enter the exact Redirect URI you used in the Zoho developer console.', 'build4u-zoho-leads' ) ), 200 );
		}
		$result = B4LZ_Zoho::exchange_grant_code( $code, $redirect );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 200 );
		}
		wp_send_json_success( array( 'message' => $result ) );
	}

	/**
	 * Render a secret password field. The saved value is never printed; a
	 * placeholder/pill indicates whether a value is stored.
	 *
	 * @param string $key         Setting key.
	 * @param string $description Help text.
	 */
	private static function secret_field( $key, $description ) {
		$has_value = '' !== trim( (string) self::get( $key ) );
		$id        = 'b4lz-' . $key;
		echo '<input type="password" id="' . esc_attr( $id ) . '" name="b4lz_settings[' . esc_attr( $key ) . ']" value="" autocomplete="new-password" placeholder="' . esc_attr( $has_value ? '••••••••  ' . __( 'Saved — leave blank to keep', 'build4u-zoho-leads' ) : __( 'Not saved yet', 'build4u-zoho-leads' ) ) . '" class="regular-text"> ';
		if ( $has_value ) {
			echo '<span class="b4lz-pill b4lz-pill--ok">' . esc_html__( 'Saved', 'build4u-zoho-leads' ) . '</span>';
		} else {
			echo '<span class="b4lz-pill">' . esc_html__( 'Not saved', 'build4u-zoho-leads' ) . '</span>';
		}
		echo '<p class="description">' . esc_html( $description ) . '</p>';
	}

	/**
	 * Render the settings page.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'build4u-zoho-leads' ) );
		}
		$s                 = self::get();
		$presets           = self::dc_presets();
		$pending           = B4LZ_Leads::count_by_status( 'pending' ) + B4LZ_Leads::count_by_status( 'failed' );
		$synced            = B4LZ_Leads::count_by_status( 'synced' );
		$has_client        = '' !== trim( (string) $s['zoho_client_id'] );
		$has_secret        = '' !== trim( (string) $s['zoho_client_secret'] );
		$has_refresh       = '' !== trim( (string) $s['zoho_refresh_token'] );
		$has_access        = '' !== trim( (string) $s['zoho_access_token'] );
		$has_captcha_keys  = '' !== trim( (string) $s['captcha_site_key'] ) && '' !== trim( (string) $s['captcha_secret'] );
		$module_for_fields = self::module();
		$failed_count       = B4LZ_Leads::count_by_status( 'failed' );
		$total_leads        = $synced + $pending + B4LZ_Leads::count_by_status( 'disabled' );
		$dc_label           = isset( $presets[ $s['zoho_dc'] ]['label'] ) ? (string) $presets[ $s['zoho_dc'] ]['label'] : (string) $s['zoho_dc'];
		$map_keys           = array( 'map_first_name', 'map_last_name', 'map_phone', 'map_email', 'map_company', 'map_services', 'map_requirements', 'map_source_url' );
		$mapped_count       = 0;
		foreach ( $map_keys as $map_key ) {
			if ( isset( $s[ $map_key ] ) && '' !== trim( (string) $s[ $map_key ] ) ) {
				$mapped_count++;
			}
		}
		$missing_bits = array();
		if ( ! $has_client ) {
			$missing_bits[] = __( 'Client ID', 'build4u-zoho-leads' );
		}
		if ( ! $has_secret ) {
			$missing_bits[] = __( 'Client Secret', 'build4u-zoho-leads' );
		}
		if ( ! $has_refresh && ! $has_access ) {
			$missing_bits[] = __( 'Refresh/Access Token', 'build4u-zoho-leads' );
		}
		$creds_ok = empty( $missing_bits );
		?>
		<div class="wrap b4lz-admin">
			<h1><?php esc_html_e( 'Build4U Leads — Settings & Zoho Sync', 'build4u-zoho-leads' ); ?></h1>
			<p class="b4lz-lead-copy">
				<?php
				printf(
					/* translators: shortcode */
					esc_html__( 'Add the form to any page with the shortcode %s — it is fully independent of your theme. Leads are always saved in WordPress first, then synced to Zoho CRM.', 'build4u-zoho-leads' ),
					'<code>[build4u_lead_form]</code>'
				);
				?>
				<button type="button" class="button b4lz-copy-btn" data-copy-text="[build4u_lead_form]"><?php esc_html_e( 'Copy shortcode', 'build4u-zoho-leads' ); ?></button>
				<span class="b4lz-copy-status" aria-live="polite"></span>
			</p>

			<div class="b4lz-status-grid">
				<div class="b4lz-status-card">
					<span class="b4lz-status-label"><?php esc_html_e( 'Zoho credentials', 'build4u-zoho-leads' ); ?></span>
					<?php if ( $has_client && $has_secret && ( $has_refresh || $has_access ) ) : ?>
						<span class="b4lz-pill b4lz-pill--ok"><?php esc_html_e( 'Configured', 'build4u-zoho-leads' ); ?></span>
					<?php else : ?>
						<span class="b4lz-pill b4lz-pill--warn"><?php esc_html_e( 'Incomplete', 'build4u-zoho-leads' ); ?></span>
					<?php endif; ?>
					<p><?php if ( $creds_ok ) { esc_html_e( 'All set — test the connection in section 3 below.', 'build4u-zoho-leads' ); } else { printf( esc_html__( 'Missing: %s. See section 3.', 'build4u-zoho-leads' ), esc_html( implode( ', ', $missing_bits ) ) ); } ?></p>
				</div>
				<div class="b4lz-status-card">
					<span class="b4lz-status-label"><?php esc_html_e( 'Target module', 'build4u-zoho-leads' ); ?></span>
					<strong><?php echo esc_html( $module_for_fields ); ?></strong>
					<p><?php printf( /* translators: 1: data centre label, 2: mapped fields, 3: total mappable fields. */ esc_html__( 'Data centre: %1$s · %2$s of %3$s fields mapped (section 4).', 'build4u-zoho-leads' ), esc_html( $dc_label ), esc_html( number_format_i18n( $mapped_count ) ), esc_html( number_format_i18n( count( $map_keys ) ) ) ); ?></p>
				</div>
				<div class="b4lz-status-card">
					<span class="b4lz-status-label"><?php esc_html_e( 'reCAPTCHA', 'build4u-zoho-leads' ); ?></span>
					<?php if ( $s['captcha_enabled'] && $has_captcha_keys ) : ?>
						<span class="b4lz-pill b4lz-pill--ok"><?php echo esc_html( 'v3' === $s['captcha_version'] ? __( 'On (v3)', 'build4u-zoho-leads' ) : __( 'On (v2 checkbox)', 'build4u-zoho-leads' ) ); ?></span>
					<?php elseif ( $s['captcha_enabled'] ) : ?>
						<span class="b4lz-pill b4lz-pill--warn"><?php esc_html_e( 'On but keys missing', 'build4u-zoho-leads' ); ?></span>
					<?php else : ?>
						<span class="b4lz-pill"><?php esc_html_e( 'Off', 'build4u-zoho-leads' ); ?></span>
					<?php endif; ?>
					<p><?php esc_html_e( 'Honeypot, nonce and rate limiting are always active.', 'build4u-zoho-leads' ); ?></p>
				</div>
				<div class="b4lz-status-card">
					<span class="b4lz-status-label"><?php esc_html_e( 'Leads', 'build4u-zoho-leads' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $total_leads ) ); ?> <?php esc_html_e( 'leads in total', 'build4u-zoho-leads' ); ?></strong>
					<p>
						<?php
						printf( /* translators: 1: synced count, 2: failed count. */ esc_html__( '%1$s synced · %2$s failed.', 'build4u-zoho-leads' ), esc_html( number_format_i18n( $synced ) ), esc_html( number_format_i18n( $failed_count ) ) );
						echo ' ';
						if ( $pending > 0 ) {
							printf(
								/* translators: 1: pending count, 2: leads URL. */
								esc_html__( '%1$s waiting or failed — they retry automatically every 10 minutes. %2$s', 'build4u-zoho-leads' ),
								esc_html( number_format_i18n( $pending ) ),
								'<a href="' . esc_url( admin_url( 'edit.php?post_type=' . B4LZ_Leads::POST_TYPE ) ) . '">' . esc_html__( 'View leads', 'build4u-zoho-leads' ) . '</a>'
							);
						} else {
							esc_html_e( 'Nothing is waiting to sync.', 'build4u-zoho-leads' );
						}
						?>
					</p>
				</div>
			</div>

			<ol class="b4lz-setup-steps">
				<li class="<?php echo $creds_ok ? 'is-done' : 'is-todo'; ?>"><span class="b4lz-setup-marker"><?php echo $creds_ok ? '✓' : '1'; ?></span><span><strong><?php esc_html_e( 'Zoho credentials', 'build4u-zoho-leads' ); ?></strong><?php esc_html_e( 'Client ID, Secret & token — section 3', 'build4u-zoho-leads' ); ?></span></li>
				<li class="<?php echo $mapped_count >= 5 ? 'is-done' : 'is-todo'; ?>"><span class="b4lz-setup-marker"><?php echo $mapped_count >= 5 ? '✓' : '2'; ?></span><span><strong><?php esc_html_e( 'Module & field mapping', 'build4u-zoho-leads' ); ?></strong><?php printf( esc_html__( '%s fields mapped — section 4', 'build4u-zoho-leads' ), esc_html( number_format_i18n( $mapped_count ) ) ); ?></span></li>
				<li class="is-optional"><span class="b4lz-setup-marker">3</span><span><strong><?php esc_html_e( 'reCAPTCHA (optional)', 'build4u-zoho-leads' ); ?></strong><?php esc_html_e( 'Spam protection — section 2', 'build4u-zoho-leads' ); ?></span></li>
				<li class="is-todo"><span class="b4lz-setup-marker">4</span><span><strong><?php esc_html_e( 'Add the form to a page', 'build4u-zoho-leads' ); ?></strong><code>[build4u_lead_form]</code></span></li>
			</ol>

			<form method="post" action="options.php">
				<?php settings_fields( 'b4lz_settings_group' ); ?>

				<h2 class="b4lz-section-title" id="b4lz-form-settings"><?php esc_html_e( '1 · Form & notifications', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Text visitors see on the form, and where new-lead email notifications are sent.', 'build4u-zoho-leads' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="b4lz-form_title"><?php esc_html_e( 'Form title', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="text" id="b4lz-form_title" name="b4lz_settings[form_title]" value="<?php echo esc_attr( $s['form_title'] ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-form_intro"><?php esc_html_e( 'Intro text', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="text" id="b4lz-form_intro" name="b4lz_settings[form_intro]" value="<?php echo esc_attr( $s['form_intro'] ); ?>" class="large-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-button_text"><?php esc_html_e( 'Button text', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="text" id="b4lz-button_text" name="b4lz_settings[button_text]" value="<?php echo esc_attr( $s['button_text'] ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-success_message"><?php esc_html_e( 'Success message', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="text" id="b4lz-success_message" name="b4lz_settings[success_message]" value="<?php echo esc_attr( $s['success_message'] ); ?>" class="large-text"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email new leads to', 'build4u-zoho-leads' ); ?></th>
						<td>
							<label><input type="checkbox" name="b4lz_settings[notify_enabled]" value="1" <?php checked( $s['notify_enabled'], 1 ); ?>> <?php esc_html_e( 'Send an email notification for every new lead', 'build4u-zoho-leads' ); ?></label>
							<p><input type="email" name="b4lz_settings[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" class="regular-text"></p>
							<p class="description"><?php esc_html_e( 'Leave empty to use the WordPress admin email.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="b4lz-section-title" id="b4lz-captcha-settings"><?php esc_html_e( '2 · reCAPTCHA (optional)', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Optional spam protection. Keys are stored privately and never shown on the website.', 'build4u-zoho-leads' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable reCAPTCHA', 'build4u-zoho-leads' ); ?></th>
						<td>
							<label><input type="checkbox" name="b4lz_settings[captcha_enabled]" value="1" <?php checked( $s['captcha_enabled'], 1 ); ?>> <?php esc_html_e( 'Verify every submission with Google reCAPTCHA', 'build4u-zoho-leads' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-captcha_version"><?php esc_html_e( 'reCAPTCHA version', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<select id="b4lz-captcha_version" name="b4lz_settings[captcha_version]">
								<option value="v2" <?php selected( $s['captcha_version'], 'v2' ); ?>><?php esc_html_e( 'v2 — “I’m not a robot” checkbox', 'build4u-zoho-leads' ); ?></option>
								<option value="v3" <?php selected( $s['captcha_version'], 'v3' ); ?>><?php esc_html_e( 'v3 — invisible, score based', 'build4u-zoho-leads' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Create matching keys at google.com/recaptcha/admin. v2 keys and v3 keys are not interchangeable.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-captcha_site_key"><?php esc_html_e( 'Site key (public)', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="text" id="b4lz-captcha_site_key" name="b4lz_settings[captcha_site_key]" value="<?php echo esc_attr( $s['captcha_site_key'] ); ?>" class="regular-text" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Secret key', 'build4u-zoho-leads' ); ?></th>
						<td><?php self::secret_field( 'captcha_secret', __( 'Server-side only. Never shown on the website, in emails or in error messages.', 'build4u-zoho-leads' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-captcha_min_score"><?php esc_html_e( 'v3 minimum score', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<input type="number" id="b4lz-captcha_min_score" name="b4lz_settings[captcha_min_score]" value="<?php echo esc_attr( $s['captcha_min_score'] ); ?>" min="0" max="1" step="0.05" class="small-text">
							<p class="description"><?php esc_html_e( '0.0 (allow almost everyone) to 1.0 (strict). 0.5 is a good starting point.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="b4lz-section-title" id="b4lz-zoho-settings"><?php esc_html_e( '3 · Zoho CRM connection', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Connect Zoho CRM with OAuth credentials. Secrets stay server-side — leaving a secret field blank keeps its saved value.', 'build4u-zoho-leads' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable Zoho sync', 'build4u-zoho-leads' ); ?></th>
						<td>
							<label><input type="checkbox" name="b4lz_settings[zoho_enabled]" value="1" <?php checked( $s['zoho_enabled'], 1 ); ?>> <?php esc_html_e( 'Sync every saved lead to Zoho CRM', 'build4u-zoho-leads' ); ?></label>
							<p class="description"><?php esc_html_e( 'Leads are stored in WordPress even when sync is off or Zoho is unreachable, and retry automatically later.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-zoho_dc"><?php esc_html_e( 'Zoho data centre', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<select id="b4lz-zoho_dc" name="b4lz_settings[zoho_dc]">
								<?php foreach ( $presets as $dc_key => $dc ) : ?>
									<option value="<?php echo esc_attr( $dc_key ); ?>" <?php selected( $s['zoho_dc'], $dc_key ); ?>><?php echo esc_html( $dc['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Must match the data centre where your Zoho CRM organisation and developer client were created (Indian accounts: India).', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-zoho_accounts_url"><?php esc_html_e( 'Custom Accounts URL (advanced)', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="url" id="b4lz-zoho_accounts_url" name="b4lz_settings[zoho_accounts_url]" value="<?php echo esc_attr( $s['zoho_accounts_url'] ); ?>" placeholder="<?php echo esc_attr( $presets[ isset( $presets[ $s['zoho_dc'] ] ) ? $s['zoho_dc'] : 'in' ]['accounts'] ); ?>" class="regular-text"><p class="description"><?php esc_html_e( 'Optional override. Only https Zoho hosts are accepted.', 'build4u-zoho-leads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-zoho_api_domain"><?php esc_html_e( 'Custom API domain (advanced)', 'build4u-zoho-leads' ); ?></label></th>
						<td><input type="url" id="b4lz-zoho_api_domain" name="b4lz_settings[zoho_api_domain]" value="<?php echo esc_attr( $s['zoho_api_domain'] ); ?>" placeholder="<?php echo esc_attr( $presets[ isset( $presets[ $s['zoho_dc'] ] ) ? $s['zoho_dc'] : 'in' ]['api'] ); ?>" class="regular-text"><p class="description"><?php esc_html_e( 'Optional override. Only https Zoho hosts are accepted.', 'build4u-zoho-leads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-zoho_client_id"><?php esc_html_e( 'Client ID', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<input type="text" id="b4lz-zoho_client_id" name="b4lz_settings[zoho_client_id]" value="<?php echo esc_attr( $s['zoho_client_id'] ); ?>" class="regular-text" autocomplete="off">
							<p class="description"><?php esc_html_e( 'From Zoho API Console → your Server-based Application. A Self Client is only needed for the legacy grant-code helper below.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Client Secret', 'build4u-zoho-leads' ); ?></th>
						<td><?php self::secret_field( 'zoho_client_secret', __( 'Server-side only. Never sent to visitors or included in any page source.', 'build4u-zoho-leads' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Zoho connection', 'build4u-zoho-leads' ); ?></th>
						<td><?php B4LZ_Zoho_Connect::render_connect_field(); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Access Token (optional)', 'build4u-zoho-leads' ); ?></th>
						<td><?php self::secret_field( 'zoho_access_token', __( 'Optional fallback. Zoho access tokens expire after 1 hour — Connect with Zoho above is recommended so a Refresh Token is saved automatically.', 'build4u-zoho-leads' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="b4lz-redirect-row"><?php esc_html_e( 'Redirect URI (for grant exchange)', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<input type="url" id="b4lz-redirect-row" name="b4lz_settings[zoho_redirect_uri]" value="<?php echo esc_attr( $s['zoho_redirect_uri'] ); ?>" placeholder="https://your-site.com/zoho-callback" class="regular-text">
							<p class="description"><?php esc_html_e( 'For the legacy grant-code exchanger below: must exactly match the Redirect URI registered for that Self Client. The one-click button uses its own Redirect URI shown above.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Test connection', 'build4u-zoho-leads' ); ?></th>
						<td>
							<button type="button" class="button" id="b4lz-test-btn"><?php esc_html_e( 'Test Zoho connection', 'build4u-zoho-leads' ); ?></button>
							<span id="b4lz-test-status" class="b4lz-ajax-status" aria-live="polite"></span>
							<p class="description"><?php esc_html_e( 'Save settings first. The result never includes tokens or API credentials.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="b4lz-section-title" id="b4lz-module-settings"><?php esc_html_e( '4 · Zoho module & field mapping', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Choose the Zoho module new leads are sent to, then map each form field to its exact Zoho API field name (the Fetch fields button lists them).', 'build4u-zoho-leads' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="b4lz-zoho_module"><?php esc_html_e( 'Zoho module', 'build4u-zoho-leads' ); ?></label></th>
						<td>
							<select id="b4lz-zoho_module" name="b4lz_settings[zoho_module]">
								<?php foreach ( array_merge( self::standard_modules(), array( 'Custom' ) ) as $mod ) : ?>
									<option value="<?php echo esc_attr( $mod ); ?>" <?php selected( $s['zoho_module'], $mod ); ?>><?php echo esc_html( $mod ); ?></option>
								<?php endforeach; ?>
							</select>
							<span id="b4lz-custom-module-row" <?php echo 'Custom' === $s['zoho_module'] ? '' : 'hidden'; ?>>
								<input type="text" name="b4lz_settings[zoho_custom_module]" value="<?php echo esc_attr( $s['zoho_custom_module'] ); ?>" placeholder="Custom module API name, e.g. Enquiries" class="regular-text">
							</span>
							<p class="description"><?php esc_html_e( 'Changing the module loads its mapping preset below — adjust anything, then save.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fetch field suggestions', 'build4u-zoho-leads' ); ?></th>
						<td>
							<button type="button" class="button" id="b4lz-fetch-fields-btn"><?php esc_html_e( 'Fetch fields from Zoho', 'build4u-zoho-leads' ); ?></button>
							<span id="b4lz-fetch-status" class="b4lz-ajax-status" aria-live="polite"></span>
							<p class="description"><?php esc_html_e( 'Needs the ZohoCRM.settings.fields.READ scope on your Zoho application (see help below). Suggestions then appear in every mapping box.', 'build4u-zoho-leads' ); ?></p>
						</td>
					</tr>
				</table>

				<table class="widefat striped b4lz-mapping-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Website form field', 'build4u-zoho-leads' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Zoho field API name', 'build4u-zoho-leads' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Notes', 'build4u-zoho-leads' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$map_rows = array(
							array( 'map_first_name', __( 'Full Name → First Name', 'build4u-zoho-leads' ), __( 'First word of the full name. Leave blank for Accounts/Deals presets.', 'build4u-zoho-leads' ) ),
							array( 'map_last_name', __( 'Full Name → Last Name / primary name', 'build4u-zoho-leads' ), __( 'Remaining words. For Leads/Contacts this satisfies Zoho’s mandatory Last_Name; a one-word name is sent whole.', 'build4u-zoho-leads' ) ),
							array( 'map_phone', __( 'Phone / WhatsApp Number', 'build4u-zoho-leads' ), __( 'Default Phone. Use Mobile if your module calls it Mobile.', 'build4u-zoho-leads' ) ),
							array( 'map_email', __( 'Email Address', 'build4u-zoho-leads' ), __( 'Sent only when the visitor provided an email.', 'build4u-zoho-leads' ) ),
							array( 'map_company', __( 'Business / Company Name', 'build4u-zoho-leads' ), __( 'Leads default: Company. Leave blank if your module has no plain text company field.', 'build4u-zoho-leads' ) ),
							array( 'map_services', __( 'Which services are you interested in?', 'build4u-zoho-leads' ), __( 'Leave blank (recommended) to append services to the Requirements/Description field. Map to your own multi-select field only if its picklist values exactly match the form values.', 'build4u-zoho-leads' ) ),
							array( 'map_requirements', __( 'Tell Us Your Requirements', 'build4u-zoho-leads' ), __( 'Default Description.', 'build4u-zoho-leads' ) ),
							array( 'map_source_url', __( 'Form page URL (source tracking)', 'build4u-zoho-leads' ), __( 'Optional. Map to a URL/text field in Zoho to record which page sent the lead.', 'build4u-zoho-leads' ) ),
						);
						foreach ( $map_rows as $row ) :
							list( $key, $label, $note ) = $row;
							?>
							<tr>
								<th scope="row"><label for="b4lz-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
								<td><input type="text" id="b4lz-<?php echo esc_attr( $key ); ?>" name="b4lz_settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $s[ $key ] ); ?>" list="b4lz-field-list" class="regular-text" autocomplete="off" spellcheck="false"></td>
								<td><p class="description"><?php echo esc_html( $note ); ?></p></td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<th scope="row"><label for="b4lz-lead_source_api"><?php esc_html_e( 'Lead Source (static field + value)', 'build4u-zoho-leads' ); ?></label></th>
							<td>
								<input type="text" id="b4lz-lead_source_api" name="b4lz_settings[lead_source_api]" value="<?php echo esc_attr( $s['lead_source_api'] ); ?>" list="b4lz-field-list" placeholder="Lead_Source" class="regular-text" autocomplete="off" spellcheck="false"><br>
								<input type="text" name="b4lz_settings[lead_source_value]" value="<?php echo esc_attr( $s['lead_source_value'] ); ?>" placeholder="<?php esc_attr_e( 'Value, e.g. Website (must match your Zoho picklist)', 'build4u-zoho-leads' ); ?>" class="regular-text">
							</td>
							<td><p class="description"><?php esc_html_e( 'Optional. Only sent when both field and value are set. The value must exist in your Zoho picklist.', 'build4u-zoho-leads' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="b4lz-lead_status_api"><?php esc_html_e( 'Lead Status (static field + value)', 'build4u-zoho-leads' ); ?></label></th>
							<td>
								<input type="text" id="b4lz-lead_status_api" name="b4lz_settings[lead_status_api]" value="<?php echo esc_attr( $s['lead_status_api'] ); ?>" list="b4lz-field-list" placeholder="Lead_Status" class="regular-text" autocomplete="off" spellcheck="false"><br>
								<input type="text" name="b4lz_settings[lead_status_value]" value="<?php echo esc_attr( $s['lead_status_value'] ); ?>" placeholder="<?php esc_attr_e( 'Value, e.g. New (must match your Zoho picklist)', 'build4u-zoho-leads' ); ?>" class="regular-text">
							</td>
							<td><p class="description"><?php esc_html_e( 'Optional, same rule as Lead Source.', 'build4u-zoho-leads' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="b4lz-extra_fields"><?php esc_html_e( 'Extra static fields', 'build4u-zoho-leads' ); ?></label></th>
							<td colspan="2">
								<textarea id="b4lz-extra_fields" name="b4lz_settings[extra_fields]" rows="4" class="large-text code" placeholder="Lead_Source|Website&#10;Rating|Hot"><?php echo esc_textarea( $s['extra_fields'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One field per line as Api_Name|value (max 20). Values are sent exactly as typed, so picklist values must match Zoho.', 'build4u-zoho-leads' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				<datalist id="b4lz-field-list"></datalist>

				<?php submit_button( __( 'Save settings', 'build4u-zoho-leads' ) ); ?>
			</form>

			<h2 class="b4lz-section-title"><?php esc_html_e( 'Legacy grant-code exchanger (Self Client)', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Optional legacy helper only. The Connect with Zoho button above is the recommended one-click setup; this section is unchanged for existing Self Client setups.', 'build4u-zoho-leads' ); ?></p>
			<div class="b4lz-card">
				<?php
				// Legacy Self Client grant-code helper. The primary one-click
				// Server-based Application flow is handled by B4LZ_Zoho_Connect
				// in the connection panel above; this legacy UI remains intact.
				$auth_client_id    = trim( (string) $s['zoho_client_id'] );
				$auth_redirect_uri = trim( (string) $s['zoho_redirect_uri'] );
				$auth_ready        = '' !== $auth_client_id && '' !== $auth_redirect_uri;
				$auth_url          = $auth_ready ? add_query_arg(
					array(
						'response_type' => 'code',
						'client_id'     => $auth_client_id,
						'scope'         => 'ZohoCRM.modules.ALL,ZohoCRM.settings.ALL',
						'redirect_uri'  => $auth_redirect_uri,
						'access_type'   => 'offline',
						'prompt'        => 'consent',
					),
					self::accounts_url() . '/oauth/v2/auth'
				) : '';
				?>
				<p>
					<?php if ( $auth_ready ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( $auth_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Authenticate with Zoho — get grant code', 'build4u-zoho-leads' ); ?></a>
					<?php else : ?>
						<button type="button" class="button" disabled><?php esc_html_e( 'Authenticate with Zoho — get grant code', 'build4u-zoho-leads' ); ?></button>
					<?php endif; ?>
				</p>
				<p class="description"><?php esc_html_e( 'First save your Client ID, data centre and Redirect URI above (register the same Redirect URI in Zoho). Clicking the button opens Zoho’s approval page in a new tab — approve there, then copy the “code” value and paste it below immediately. Codes are single-use; the CRM redirection flow documents a one-minute validity, while Self Client codes can have a configured validity.', 'build4u-zoho-leads' ); ?></p>
				<ol>
					<li><?php esc_html_e( 'In Zoho, open API Console (developer console) for your data centre and create/select a Self Client. Add the Redirect URI above and generate a code with scopes ZohoCRM.modules.ALL and ZohoCRM.settings.fields.READ.', 'build4u-zoho-leads' ); ?></li>
					<li><?php esc_html_e( 'Save this page first (Client ID + Client Secret + data centre + Redirect URI).', 'build4u-zoho-leads' ); ?></li>
					<li><?php esc_html_e( 'Paste the generated grant code here immediately — within the validity shown in Zoho. Grant codes work only once; the CRM redirection flow documents a one-minute validity. The plugin exchanges it server-side and stores the Refresh Token for you; the token is never shown.', 'build4u-zoho-leads' ); ?></li>
				</ol>
				<p>
					<label for="b4lz-grant-code"><?php esc_html_e( 'Grant code', 'build4u-zoho-leads' ); ?></label>
					<input type="text" id="b4lz-grant-code" class="regular-text code" autocomplete="off">
					<button type="button" class="button button-primary" id="b4lz-exchange-btn"><?php esc_html_e( 'Exchange & save Refresh Token', 'build4u-zoho-leads' ); ?></button>
					<span id="b4lz-exchange-status" class="b4lz-ajax-status" aria-live="polite"></span>
				</p>
			</div>

			<h2 class="b4lz-section-title"><?php esc_html_e( 'Zoho app setup help', 'build4u-zoho-leads' ); ?></h2>
			<p class="b4lz-section-desc"><?php esc_html_e( 'Use a Server-based Application for Connect with Zoho. The Self Client instructions below are only for the optional legacy grant-code exchanger.', 'build4u-zoho-leads' ); ?></p>
			<div class="b4lz-card">
				<ol>
					<li><?php esc_html_e( 'Go to Zoho API Console for your data centre (e.g. accounts.zoho.in for India) and create a Server-based Application. Register the One-click Redirect URI shown in section 3, then save its Client ID and Client Secret in section 3.', 'build4u-zoho-leads' ); ?></li>
					<li><?php esc_html_e( 'Click Connect with Zoho and approve access. The Refresh Token is saved automatically; no token needs to be pasted.', 'build4u-zoho-leads' ); ?></li>
					<li><?php esc_html_e( 'For the optional legacy helper only, create/select a Self Client, register the separate Redirect URI above, and generate a code with scopes ZohoCRM.modules.ALL (Leads, Contacts, Accounts, Deals and custom modules) plus ZohoCRM.settings.fields.READ (field fetcher).', 'build4u-zoho-leads' ); ?></li>
					<li><?php esc_html_e( 'Pick your module in section 4, map fields (fetch suggestions first), save, then Test connection.', 'build4u-zoho-leads' ); ?></li>
				</ol>
				<p>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . B4LZ_Leads::POST_TYPE ) ); ?>" class="button"><?php esc_html_e( 'View stored leads', 'build4u-zoho-leads' ); ?></a>
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=b4lz_export_leads' ), 'b4lz_export_leads' ) ); ?>" class="button"><?php esc_html_e( 'Export leads (CSV)', 'build4u-zoho-leads' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'Security: all API credentials stay in the WordPress database on your server. They are never printed on the frontend, never sent to the visitor’s browser, and are stripped from stored Zoho error messages.', 'build4u-zoho-leads' ); ?></p>
			</div>
		</div>
		<?php
	}
}

endif;
