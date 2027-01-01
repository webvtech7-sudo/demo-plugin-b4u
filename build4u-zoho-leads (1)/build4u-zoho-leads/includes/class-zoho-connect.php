<?php
/**
 * Build4U Zoho Leads — one-click Zoho CRM connection.
 *
 * Replaces the manual Refresh Token input with a Connect with Zoho button.
 * The authorization-code exchange is delegated to B4LZ_Zoho so the existing
 * token cache and settings behaviour remain in one place.
 *
 * Security:
 * - Client Secret and tokens never enter the browser.
 * - A random, per-user, short-lived state value protects the callback.
 * - Connect and Disconnect require manage_options and a WordPress nonce.
 * - All inbound values are sanitised and all outbound values are escaped.
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

final class B4LZ_Zoho_Connect {

	const STATE_KEY  = 'b4lz_zoho_oauth_state_';
	const RETURN_KEY = 'b4lz_zoho_oauth_return_';
	const TTL        = 600; // 10 minutes.

	const START_ARG      = 'b4lz_oauth_start';
	const CALLBACK_ARG   = 'b4lz_oauth_callback';
	const DISCONNECT_ARG = 'b4lz_oauth_disconnect';

	/**
	 * Register the connection flow.
	 *
	 * The callback uses init() so it runs before admin page routing. The
	 * start/disconnect actions remain admin-only.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'handle_start' ) );
		add_action( 'init', array( __CLASS__, 'handle_callback' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Whether a Refresh Token is stored.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== trim( (string) B4LZ_Settings::get( 'zoho_refresh_token' ) );
	}

	/**
	 * Dedicated Redirect URI used only by this one-click flow.
	 *
	 * The existing zoho_redirect_uri setting remains untouched for the legacy
	 * grant-code exchanger. A stable WordPress admin callback avoids relying on
	 * a frontend route that may not exist.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return add_query_arg( self::CALLBACK_ARG, '1', self::settings_url() );
	}

	/**
	 * Nonced URL that starts the OAuth flow.
	 *
	 * @return string
	 */
	public static function connect_url() {
		return wp_nonce_url(
			add_query_arg( self::START_ARG, '1', self::settings_url() ),
			'b4lz_start_oauth',
			'b4lz_oauth_nonce'
		);
	}

	/**
	 * Nonced URL that disconnects the plugin's stored tokens.
	 *
	 * @return string
	 */
	public static function disconnect_url() {
		return wp_nonce_url(
			add_query_arg( self::DISCONNECT_ARG, '1', self::settings_url() ),
			'b4lz_disconnect_oauth',
			'b4lz_oauth_nonce'
		);
	}

	/**
	 * Step 1: redirect the administrator to Zoho's authorization endpoint.
	 */
	public static function handle_start() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET[ self::START_ARG ] ) ) {
			return;
		}

		$nonce = self::query_string( 'b4lz_oauth_nonce' );
		if ( ! wp_verify_nonce( $nonce, 'b4lz_start_oauth' ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'build4u-zoho-leads' ) );
		}

		self::remember_return();

		$client_id     = trim( (string) B4LZ_Settings::get( 'zoho_client_id' ) );
		$client_secret = trim( (string) B4LZ_Settings::get( 'zoho_client_secret' ) );
		if ( '' === $client_id || '' === $client_secret ) {
			self::redirect_back_with_error( __( 'Please save your Zoho Client ID and Client Secret first.', 'build4u-zoho-leads' ) );
			return;
		}

		$state = wp_hash( wp_rand() . '|' . get_current_user_id() . '|' . microtime( true ), 'auth' );
		set_transient( self::state_key(), $state, self::TTL );

		$params = array(
			'response_type' => 'code',
			'client_id'     => $client_id,
			'redirect_uri'  => self::redirect_uri(),
			'scope'         => apply_filters( 'b4lz_oauth_scopes', 'ZohoCRM.modules.ALL,ZohoCRM.settings.fields.READ' ),
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state,
		);

		wp_redirect( add_query_arg( $params, B4LZ_Settings::accounts_url() . '/oauth/v2/auth' ) );
		exit;
	}

	/**
	 * Step 2: verify the callback and exchange the one-time code.
	 */
	public static function handle_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$expected = get_transient( self::state_key() );
		$is_callback = isset( $_GET[ self::CALLBACK_ARG ] )
			|| ( isset( $_GET['state'] ) && $expected );

		if ( ! $is_callback ) {
			return;
		}

		$state = self::query_string( 'state' );
		delete_transient( self::state_key() );

		if ( ! is_string( $expected ) || '' === $expected || ! is_string( $state ) || ! hash_equals( $expected, $state ) ) {
			self::redirect_back_with_error( __( 'Zoho security check failed. Please try again.', 'build4u-zoho-leads' ) );
			return;
		}

		if ( isset( $_GET['error'] ) ) {
			self::redirect_back_with_error( self::describe_error( self::query_string( 'error' ) ) );
			return;
		}

		$code = self::query_string( 'code' );
		if ( '' === $code ) {
			self::redirect_back_with_error( __( 'Zoho did not return an authorization code.', 'build4u-zoho-leads' ) );
			return;
		}

		// Do not let a token from the previous connection win the cache race.
		delete_transient( B4LZ_Zoho::TOKEN_TRANSIENT );
		delete_transient( B4LZ_Zoho::LOCK_TRANSIENT );

		// Reuse the plugin's existing exchange, settings write and access-token
		// transient cache. It returns a safe message or WP_Error.
		$result = B4LZ_Zoho::exchange_grant_code( $code, self::redirect_uri() );
		if ( is_wp_error( $result ) ) {
			self::redirect_back_with_error( $result->get_error_message() );
			return;
		}

		// An optional manually saved Access Token would otherwise take priority
		// over the fresh transient created by exchange_grant_code().
		self::clear_secret( 'zoho_access_token' );

		self::redirect_back_with_success( __( 'Zoho CRM connected — the Refresh Token was saved automatically.', 'build4u-zoho-leads' ) );
	}

	/**
	 * Disconnect locally. This does not revoke the grant in Zoho.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET[ self::DISCONNECT_ARG ] ) ) {
			return;
		}

		$nonce = self::query_string( 'b4lz_oauth_nonce' );
		if ( ! wp_verify_nonce( $nonce, 'b4lz_disconnect_oauth' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'build4u-zoho-leads' ) );
		}

		self::remember_return();
		self::clear_secret( 'zoho_refresh_token' );
		self::clear_secret( 'zoho_access_token' );
		delete_transient( B4LZ_Zoho::TOKEN_TRANSIENT );
		delete_transient( B4LZ_Zoho::LOCK_TRANSIENT );

		self::redirect_back_with_success( __( 'Disconnected from Zoho CRM.', 'build4u-zoho-leads' ) );
	}

	/**
	 * Render the panel in place of the manual Refresh Token input.
	 */
	public static function render_connect_field() {
		$redirect  = self::redirect_uri();
		$connected = self::is_connected();
		?>
		<div class="b4lz-connect-box b4lz-card">
			<p class="b4lz-section-desc">
				<?php esc_html_e( 'One-click setup: click the button, approve access in Zoho, and the Refresh Token is saved automatically. No grant code or token to paste.', 'build4u-zoho-leads' ); ?>
			</p>
			<p class="b4lz-connect-redirect">
				<label for="b4lz-redirect-uri-display"><?php esc_html_e( 'One-click Redirect URI — register this exact URL in your Zoho Server-based Application:', 'build4u-zoho-leads' ); ?></label><br>
				<input id="b4lz-redirect-uri-display" type="text" class="regular-text" value="<?php echo esc_attr( $redirect ); ?>" readonly>
				<button type="button" class="button b4lz-copy-btn" data-copy-text="<?php echo esc_attr( $redirect ); ?>"><?php esc_html_e( 'Copy', 'build4u-zoho-leads' ); ?></button>
				<span class="b4lz-copy-status"></span>
			</p>
			<p class="b4lz-connect-actions">
				<?php if ( $connected ) : ?>
					<span class="b4lz-pill b4lz-pill--ok"><?php esc_html_e( 'Connected', 'build4u-zoho-leads' ); ?></span>
				<?php else : ?>
					<span class="b4lz-pill b4lz-pill--warn"><?php esc_html_e( 'Not connected', 'build4u-zoho-leads' ); ?></span>
				<?php endif; ?>
				<a class="button button-primary" href="<?php echo esc_url( self::connect_url() ); ?>"><?php esc_html_e( 'Connect with Zoho', 'build4u-zoho-leads' ); ?></a>
				<?php if ( $connected ) : ?>
					<a class="button" href="<?php echo esc_url( self::disconnect_url() ); ?>"><?php esc_html_e( 'Disconnect', 'build4u-zoho-leads' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Show a sanitised success/error notice after the OAuth redirect.
	 */
	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$type    = self::query_string( 'b4lz_oauth_notice' );
		$message = self::query_string( 'b4lz_oauth_message' );
		if ( '' === $type || '' === $message ) {
			return;
		}
		$type = sanitize_key( $type );
		$class = ( 'success' === $type ) ? 'success' : 'error';
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $message )
		);
	}

	/**
	 * Actual settings screen URL used by this plugin.
	 *
	 * @return string
	 */
	private static function settings_url() {
		return add_query_arg(
			array(
				'post_type' => B4LZ_Leads::POST_TYPE,
				'page'      => 'b4lz-settings',
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Read a scalar query value safely.
	 *
	 * @param string $key Query key.
	 * @return string
	 */
	private static function query_string( $key ) {
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * Per-user state transient key.
	 *
	 * @return string
	 */
	private static function state_key() {
		return self::STATE_KEY . get_current_user_id();
	}

	/**
	 * Per-user return URL transient key.
	 *
	 * @return string
	 */
	private static function return_key() {
		return self::RETURN_KEY . get_current_user_id();
	}

	/**
	 * Remember the settings screen for the post-OAuth redirect.
	 */
	private static function remember_return() {
		$return = wp_get_referer();
		if ( ! $return ) {
			$return = self::settings_url();
		}
		set_transient( self::return_key(), $return, self::TTL );
	}

	/**
	 * Redirect back with a notice.
	 *
	 * @param string $notice  success or error.
	 * @param string $message Notice text.
	 */
	private static function redirect_back( $notice, $message ) {
		$return = get_transient( self::return_key() );
		if ( ! $return ) {
			$return = self::settings_url();
		}
		if ( 'success' === $notice ) {
			delete_transient( self::return_key() );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'b4lz_oauth_notice'  => $notice,
					'b4lz_oauth_message' => $message,
				),
				$return
			)
		);
		exit;
	}

	/**
	 * @param string $message Error message.
	 */
	private static function redirect_back_with_error( $message ) {
		self::redirect_back( 'error', $message );
	}

	/**
	 * @param string $message Success message.
	 */
	private static function redirect_back_with_success( $message ) {
		self::redirect_back( 'success', $message );
	}

	/**
	 * Clear a secret despite the settings form's blank-secret preservation rule.
	 *
	 * This is used only for explicit OAuth disconnect and for removing an old
	 * optional Access Token after a successful one-click exchange. The settings
	 * array comes from B4LZ_Settings::get(), so all other values stay intact.
	 *
	 * @param string $key zoho_refresh_token or zoho_access_token.
	 */
	private static function clear_secret( $key ) {
		if ( ! in_array( $key, array( 'zoho_refresh_token', 'zoho_access_token' ), true ) ) {
			return;
		}

		// Use the settings class's explicit programmatic-write path. This keeps
		// unrelated form values intact and allows an intentional blank secret.
		B4LZ_Settings::clear_key( $key );
	}

	/**
	 * Friendly callback error messages.
	 *
	 * @param string $code Zoho error code.
	 * @return string
	 */
	private static function describe_error( $code ) {
		$map = array(
			'access_denied'        => __( 'Zoho access was denied. Please try again and approve the connection.', 'build4u-zoho-leads' ),
			'invalid_client'       => __( 'The Client ID or data centre is incorrect.', 'build4u-zoho-leads' ),
			'invalid_redirect_uri' => __( 'The Redirect URI does not match the one registered in the Zoho console.', 'build4u-zoho-leads' ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : sprintf(
			/* translators: %s: error code returned by Zoho. */
			__( 'Zoho refused the connection (%s). Please try again.', 'build4u-zoho-leads' ),
			$code
		);
	}
}
