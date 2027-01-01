<?php
/**
 * Frontend lead form: shortcode rendering, AJAX + no-JS submission,
 * server-side validation, honeypot, rate limiting and duplicate guard.
 *
 * The visitor never receives any API credential, Zoho error detail or
 * internal message — only generic success/validation text.
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'B4LZ_Form' ) ) :

class B4LZ_Form {

	/**
	 * Rendered form counter (unique element IDs when used more than once).
	 *
	 * @var int
	 */
	private static $instance = 0;

	/**
	 * Whether assets have been enqueued for this request.
	 *
	 * @var bool
	 */
	private static $assets_enqueued = false;

	/**
	 * Register hooks and shortcodes.
	 */
	public static function init() {
		add_shortcode( 'build4u_lead_form', array( __CLASS__, 'render' ) );
		add_shortcode( 'b4u_lead_form', array( __CLASS__, 'render' ) );
		add_shortcode( 'b4lz_lead_form', array( __CLASS__, 'render' ) );
		add_action( 'wp_ajax_b4lz_submit', array( __CLASS__, 'ajax_submit' ) );
		add_action( 'wp_ajax_nopriv_b4lz_submit', array( __CLASS__, 'ajax_submit' ) );
		add_action( 'admin_post_b4lz_submit', array( __CLASS__, 'fallback_submit' ) );
		add_action( 'admin_post_nopriv_b4lz_submit', array( __CLASS__, 'fallback_submit' ) );
	}

	/**
	 * Enqueue form CSS/JS (+ reCAPTCHA) once per request.
	 */
	private static function enqueue_assets() {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;
		b4lz_enqueue_fonts();
		wp_register_style( 'b4lz-lead-form', B4LZ_URL . 'assets/css/b4lz-lead-form.css', array(), B4LZ_VERSION );
		wp_enqueue_style( 'b4lz-lead-form' );
		// reCAPTCHA first so window.grecaptcha exists for the v3 execute() flow.
		B4LZ_Captcha::enqueue();
		wp_register_script( 'b4lz-lead-form', B4LZ_URL . 'assets/js/b4lz-lead-form.js', array(), B4LZ_VERSION, true );
		wp_enqueue_script( 'b4lz-lead-form' );
		wp_localize_script(
			'b4lz-lead-form',
			'b4lzForm',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'sending'     => __( 'Sending…', 'build4u-zoho-leads' ),
					'genericError' => __( 'Something went wrong. Please try again in a moment.', 'build4u-zoho-leads' ),
					'networkError' => __( 'We could not send your enquiry. Check your connection and try again.', 'build4u-zoho-leads' ),
				),
			)
		);
	}

	/**
	 * Premium service-card metadata: short descriptor + inline icon per service.
	 * Keys must exactly match B4LZ_Leads::service_options() values.
	 *
	 * @return array<string,array{desc:string,icon:string}>
	 */
	private static function service_meta() {
		$stroke = 'fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"';
		return array(
			'Website Development'    => array(
				'desc' => __( 'Design & build your website', 'build4u-zoho-leads' ),
				'icon' => '<rect x="3" y="4" width="18" height="13" rx="2" ' . $stroke . '/><path d="M8 20h8M12 17v3" ' . $stroke . '/><path d="m9.5 8.5-2 2 2 2M14.5 8.5l2 2-2 2" ' . $stroke . '/>',
			),
			'WhatsApp Business API'  => array(
				'desc' => __( 'Business messaging setup', 'build4u-zoho-leads' ),
				// Official filled WhatsApp glyph (site owner's icon), coloured via
				// currentColor so it follows the plugin's brand-blue tile.
				'icon' => '<path fill="currentColor" stroke="none" d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2zm0 18.15c-1.48 0-2.93-.4-4.2-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.18 8.18 0 0 1-1.26-4.38c0-4.54 3.7-8.24 8.24-8.24 2.2 0 4.27.86 5.82 2.42a8.18 8.18 0 0 1 2.41 5.83c.01 4.54-3.68 8.23-8.22 8.23zm4.52-6.17c-.25-.12-1.47-.72-1.7-.81-.23-.08-.39-.12-.56.12-.17.25-.64.81-.79.97-.14.17-.29.19-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.47-1.38-1.72-.14-.25-.02-.38.11-.51.11-.11.25-.29.37-.43.12-.15.17-.25.25-.42.08-.17.04-.31-.02-.43s-.56-1.34-.76-1.84c-.2-.48-.41-.42-.56-.43h-.48c-.17 0-.43.06-.66.31-.22.25-.86.84-.86 2.05s.88 2.38 1 2.54c.12.17 1.74 2.65 4.21 3.72.59.25 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.68-1.18.21-.58.21-1.07.15-1.18-.07-.12-.23-.19-.48-.31z"/>',
			),
			'SEO'                    => array(
				'desc' => __( 'Rank higher on Google', 'build4u-zoho-leads' ),
				'icon' => '<circle cx="10.5" cy="10.5" r="6.5" ' . $stroke . '/><path d="m15.5 15.5 5 5M7.5 11.5l2-2.5 2 1.5 3-3.5" ' . $stroke . '/>',
			),
			'Social Media Marketing' => array(
				'desc' => __( 'Content & audience growth', 'build4u-zoho-leads' ),
				'icon' => '<circle cx="6" cy="12" r="2.6" ' . $stroke . '/><circle cx="17.5" cy="5.5" r="2.6" ' . $stroke . '/><circle cx="17.5" cy="18.5" r="2.6" ' . $stroke . '/><path d="m8.3 10.8 6.7-4M8.3 13.2l6.7 4" ' . $stroke . '/>',
			),
			'Email Marketing'        => array(
				'desc' => __( 'Campaigns that convert', 'build4u-zoho-leads' ),
				'icon' => '<rect x="3" y="5" width="18" height="14" rx="2.5" ' . $stroke . '/><path d="m4 7 8 6 8-6" ' . $stroke . '/>',
			),
			'Not Sure Yet'           => array(
				'desc' => __( 'Help me choose the right fit', 'build4u-zoho-leads' ),
				'icon' => '<circle cx="12" cy="12" r="8.5" ' . $stroke . '/><path d="m15.5 8.5-2.2 4.8-4.8 2.2 2.2-4.8Z" ' . $stroke . '/><circle cx="12" cy="12" r="1" fill="currentColor"/>',
			),
		);
	}

	/**
	 * Shortcode: [build4u_lead_form title="..." intro="..." button="..." class="..."]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		self::$instance++;
		$instance = self::$instance;
		$s        = B4LZ_Settings::get();
		$atts     = shortcode_atts(
			array(
				'title'  => '',
				'intro'  => '',
				'button' => '',
				'class'  => '',
				'id'     => 'lead-form',
			),
			is_array( $atts ) ? $atts : array(),
			'build4u_lead_form'
		);
		self::enqueue_assets();

		$title  = '' !== trim( (string) $atts['title'] ) ? (string) $atts['title'] : (string) $s['form_title'];
		$intro  = '' !== trim( (string) $atts['intro'] ) ? (string) $atts['intro'] : (string) $s['form_intro'];
		$button = '' !== trim( (string) $atts['button'] ) ? (string) $atts['button'] : (string) $s['button_text'];
		$form_id = sanitize_key( (string) $atts['id'] );
		if ( '' === $form_id ) {
			$form_id = 'lead-form';
		}
		$prefix = 'bzldf-' . $instance . '-';
		// Services-picker IDs use their own unique namespace (b4lzsvc-) so they
		// can never collide with theme/plugin IDs on the same page.
		$svc_prefix = 'b4lzsvc-' . $instance . '-';

		// No-JS fallback state: one-time transients written by fallback_submit().
		$old       = array();
		$old_key   = isset( $_GET['b4lz_old'] ) ? sanitize_key( wp_unslash( $_GET['b4lz_old'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- transient key issued by this plugin.
		$status    = isset( $_GET['b4lz_status'] ) ? sanitize_key( wp_unslash( $_GET['b4lz_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- whitelist display only.
		$status_key = isset( $_GET['b4lz_key'] ) ? sanitize_key( wp_unslash( $_GET['b4lz_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- transient key issued by this plugin.
		if ( '' !== $old_key && preg_match( '/^[a-f0-9]{16}$/', $old_key ) ) {
			$stored = get_transient( 'b4lz_old_' . $old_key );
			if ( is_array( $stored ) ) {
				$old = $stored;
				delete_transient( 'b4lz_old_' . $old_key );
			}
		}
		$fallback_message = '';
		$fallback_error   = false;
		if ( '' !== $status_key && preg_match( '/^[a-f0-9]{16}$/', $status_key ) ) {
			$stored = get_transient( 'b4lz_msg_' . $status_key );
			if ( is_array( $stored ) && isset( $stored['message'] ) ) {
				$fallback_message = (string) $stored['message'];
				$fallback_error   = ! empty( $stored['error'] );
				delete_transient( 'b4lz_msg_' . $status_key );
			}
		} elseif ( 'ok' === $status ) {
			// Legacy/simple flag only counts when a valid transient also exists (handled above).
			$fallback_message = '';
		}
		$field_errors = isset( $old['errors'] ) && is_array( $old['errors'] ) ? $old['errors'] : array();
		$values       = isset( $old['values'] ) && is_array( $old['values'] ) ? $old['values'] : array();
		$checked_services = isset( $values['services'] ) && is_array( $values['services'] ) ? $values['services'] : array();

		$val = static function ( $key ) use ( $values ) {
			return isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
		};
		$err = static function ( $key ) use ( $field_errors ) {
			return isset( $field_errors[ $key ] ) ? (string) $field_errors[ $key ] : '';
		};

		ob_start();
		?>
		<div class="bzldf-wrap <?php echo esc_attr( $atts['class'] ); ?>" id="bzldf-wrap-<?php echo esc_attr( $instance ); ?>">
			<div class="bzldf-card">
				<?php if ( '' !== trim( $title ) ) : ?>
					<h3 class="bzldf-title"><?php echo esc_html( $title ); ?></h3>
				<?php endif; ?>
				<?php if ( '' !== trim( $intro ) ) : ?>
					<p class="bzldf-intro"><?php echo esc_html( $intro ); ?></p>
				<?php endif; ?>

				<div class="bzldf-status<?php echo '' !== $fallback_message ? ( $fallback_error ? ' bzldf-is-error bzldf-is-visible' : ' bzldf-is-success bzldf-is-visible' ) : ''; ?>" role="status" aria-live="polite" <?php echo '' === $fallback_message ? 'hidden' : ''; ?>>
					<?php echo esc_html( $fallback_message ); ?>
				</div>

				<form class="bzldf-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					data-bzldf-captcha-version="<?php echo esc_attr( B4LZ_Captcha::is_enabled() ? B4LZ_Captcha::version() : '' ); ?>"
					data-bzldf-sitekey="<?php echo esc_attr( B4LZ_Captcha::is_enabled() ? (string) $s['captcha_site_key'] : '' ); ?>"
					novalidate>
					<?php wp_nonce_field( 'b4lz_submit', 'b4lz_nonce' ); ?>
					<input type="hidden" name="action" value="b4lz_submit">
					<input type="hidden" name="b4lz_form_id" value="<?php echo esc_attr( $form_id ); ?>">
					<input type="hidden" name="b4lz_instance" value="<?php echo esc_attr( $instance ); ?>">

					<div class="bzldf-hp" aria-hidden="true">
						<label for="<?php echo esc_attr( $prefix ); ?>hp">Leave this field empty</label>
						<input type="text" id="<?php echo esc_attr( $prefix ); ?>hp" name="b4lz_confirm_email" value="" tabindex="-1" autocomplete="off">
					</div>

					<div class="bzldf-field">
						<label for="<?php echo esc_attr( $prefix ); ?>full_name"><?php esc_html_e( 'Full Name', 'build4u-zoho-leads' ); ?> <i>*</i></label>
						<input type="text" class="bzldf-control" id="<?php echo esc_attr( $prefix ); ?>full_name" name="b4lz_full_name" autocomplete="name" placeholder="e.g. Priya Sharma" required maxlength="100" value="<?php echo esc_attr( $val( 'full_name' ) ); ?>" <?php echo '' !== $err( 'full_name' ) ? 'aria-invalid="true"' : ''; ?>>
						<span class="bzldf-field-error" data-error-for="full_name" <?php echo '' !== $err( 'full_name' ) ? '' : 'hidden'; ?>><?php echo esc_html( $err( 'full_name' ) ); ?></span>
					</div>

					<div class="bzldf-field">
						<label for="<?php echo esc_attr( $prefix ); ?>phone"><?php esc_html_e( 'Phone / WhatsApp Number', 'build4u-zoho-leads' ); ?> <i>*</i></label>
						<input type="tel" class="bzldf-control" id="<?php echo esc_attr( $prefix ); ?>phone" name="b4lz_phone" autocomplete="tel" placeholder="e.g. 98XXX XXXXX" required value="<?php echo esc_attr( $val( 'phone' ) ); ?>" <?php echo '' !== $err( 'phone' ) ? 'aria-invalid="true"' : ''; ?>>
						<span class="bzldf-field-error" data-error-for="phone" <?php echo '' !== $err( 'phone' ) ? '' : 'hidden'; ?>><?php echo esc_html( $err( 'phone' ) ); ?></span>
					</div>

					<div class="bzldf-field">
						<label for="<?php echo esc_attr( $prefix ); ?>email"><?php esc_html_e( 'Email Address', 'build4u-zoho-leads' ); ?></label>
						<input type="email" class="bzldf-control" id="<?php echo esc_attr( $prefix ); ?>email" name="b4lz_email" autocomplete="email" placeholder="you@company.com" maxlength="254" value="<?php echo esc_attr( $val( 'email' ) ); ?>" <?php echo '' !== $err( 'email' ) ? 'aria-invalid="true"' : ''; ?>>
						<span class="bzldf-field-error" data-error-for="email" <?php echo '' !== $err( 'email' ) ? '' : 'hidden'; ?>><?php echo esc_html( $err( 'email' ) ); ?></span>
					</div>

					<div class="bzldf-field">
						<label for="<?php echo esc_attr( $prefix ); ?>company"><?php esc_html_e( 'Business / Company Name', 'build4u-zoho-leads' ); ?></label>
						<input type="text" class="bzldf-control" id="<?php echo esc_attr( $prefix ); ?>company" name="b4lz_company" autocomplete="organization" placeholder="e.g. Acme Technologies" maxlength="150" value="<?php echo esc_attr( $val( 'company' ) ); ?>">
					</div>

					<div class="bzldf-field bzldf-field--wide b4lzsvc-wrap<?php echo '' !== $err( 'services' ) ? ' b4lzsvc-is-invalid' : ''; ?><?php echo ! empty( $checked_services ) ? ' b4lzsvc-has-selection' : ''; ?>">
						<div class="b4lzsvc-head">
							<span class="bzldf-label" id="<?php echo esc_attr( $svc_prefix ); ?>services-label"><?php esc_html_e( 'Which services are you interested in?', 'build4u-zoho-leads' ); ?> <i>*</i></span>
							<span class="b4lzsvc-meta">
								<span class="b4lzsvc-hint"><?php esc_html_e( 'Select all that apply', 'build4u-zoho-leads' ); ?></span>
								<span class="b4lzsvc-count" data-b4lzsvc-count aria-live="polite"><?php echo esc_html( 0 === count( $checked_services ) ? __( '0 selected', 'build4u-zoho-leads' ) : sprintf( _n( '%s selected', '%s selected', count( $checked_services ), 'build4u-zoho-leads' ), count( $checked_services ) ) ); ?></span>
							</span>
						</div>
						<div class="b4lzsvc-grid" role="group" aria-labelledby="<?php echo esc_attr( $svc_prefix ); ?>services-label">
							<?php foreach ( B4LZ_Leads::service_options() as $index => $service ) : ?>
								<?php
								$checked    = in_array( $service, $checked_services, true );
								$meta       = self::service_meta();
								$desc       = isset( $meta[ $service ] ) ? (string) $meta[ $service ]['desc'] : '';
								$icon       = isset( $meta[ $service ] ) ? (string) $meta[ $service ]['icon'] : '';
								?>
								<label class="b4lzsvc-option<?php echo $checked ? ' b4lzsvc-is-selected' : ''; ?>">
									<span class="b4lzsvc-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" focusable="false"><?php echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed inline SVG defined in service_meta(). ?></svg></span>
									<span class="b4lzsvc-text">
										<span class="b4lzsvc-name"><?php echo esc_html( $service ); ?></span>
										<?php if ( '' !== $desc ) : ?><span class="b4lzsvc-desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
									</span>
									<input type="checkbox" class="b4lzsvc-checkbox" name="b4lz_services[]" value="<?php echo esc_attr( $service ); ?>" <?php checked( $checked ); ?>>
								</label>
							<?php endforeach; ?>
						</div>
						<span class="bzldf-field-error" data-error-for="services" <?php echo '' !== $err( 'services' ) ? '' : 'hidden'; ?>><?php echo esc_html( $err( 'services' ) ); ?></span>
					</div>

					<div class="bzldf-field bzldf-field--wide">
						<label for="<?php echo esc_attr( $prefix ); ?>requirements"><?php esc_html_e( 'Tell Us Your Requirements', 'build4u-zoho-leads' ); ?></label>
						<textarea class="bzldf-control" id="<?php echo esc_attr( $prefix ); ?>requirements" name="b4lz_requirements" rows="4" maxlength="2000" placeholder="Tell us about your business, current website (if any) and what you want to achieve…"><?php echo esc_textarea( $val( 'requirements' ) ); ?></textarea>
						<span class="bzldf-field-error" data-error-for="requirements" <?php echo '' !== $err( 'requirements' ) ? '' : 'hidden'; ?>><?php echo esc_html( $err( 'requirements' ) ); ?></span>
					</div>

					<?php echo B4LZ_Captcha::render( $instance ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- widget markup built with escaped site key inside B4LZ_Captcha. ?>

					<div class="bzldf-submit">
						<button type="submit" class="bzldf-btn">
							<span class="bzldf-btn-label"><?php echo esc_html( $button ); ?></span>
							<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" focusable="false"><path d="M5 12h14M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>
					</div>
				</form>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Visitor IP for rate limiting / reCAPTCHA. Normal hosting values only;
	 * proxy headers are intentionally not trusted.
	 *
	 * @return string
	 */
	private static function visitor_ip() {
		$ip = '';
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * One-way hash of an IP (never store the raw IP on a lead).
	 *
	 * @param string $ip Visitor IP.
	 * @return string
	 */
	private static function ip_hash( $ip ) {
		if ( '' === $ip ) {
			return '';
		}
		return hash( 'sha256', $ip . '|' . wp_salt() );
	}

	/**
	 * Validate + sanitise a submission (shared by AJAX and no-JS paths).
	 *
	 * @param array $post Unslashed POST data.
	 * @return array{success:bool,errors:array,message:string,lead_id:int,values:array,dropped:bool}
	 */
	private static function process( $post ) {
		$s = B4LZ_Settings::get();
		$result = array(
			'success' => false,
			'errors'  => array(),
			'message' => (string) $s['success_message'],
			'lead_id' => 0,
			'values'  => array(),
			'dropped' => false,
		);

		// Nonce (works for logged-out visitors: uid 0 + tick).
		if ( empty( $post['b4lz_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $post['b4lz_nonce'] ), 'b4lz_submit' ) ) {
			$result['message'] = __( 'Your session expired. Please reload the page and submit again.', 'build4u-zoho-leads' );
			$result['errors']['_'] = $result['message'];
			return $result;
		}

		// Honeypot: humans never see/fill this. Pretend success, store nothing.
		if ( ! empty( $post['b4lz_confirm_email'] ) && '' !== trim( (string) $post['b4lz_confirm_email'] ) ) {
			$result['success'] = true;
			$result['dropped'] = true;
			return $result;
		}

		$ip = self::visitor_ip();

		// Rate limit per IP (10 attempts/hour). Counted after nonce+honeypot.
		$rl_key = 'b4lz_rl_' . md5( self::ip_hash( $ip ) . '|' . $ip );
		$count  = (int) get_transient( $rl_key );
		if ( $count >= 10 ) {
			$result['message'] = __( 'Too many submissions from your connection. Please try again after some time.', 'build4u-zoho-leads' );
			$result['errors']['_'] = $result['message'];
			return $result;
		}
		set_transient( $rl_key, $count + 1, HOUR_IN_SECONDS );

		// ---- Sanitise -------------------------------------------------
		$full_name = isset( $post['b4lz_full_name'] ) ? sanitize_text_field( $post['b4lz_full_name'] ) : '';
		$full_name = trim( preg_replace( '/\s+/', ' ', $full_name ) );
		$phone_raw = isset( $post['b4lz_phone'] ) ? sanitize_text_field( $post['b4lz_phone'] ) : '';
		$phone_raw = trim( $phone_raw );
		$email_input = isset( $post['b4lz_email'] ) && is_scalar( $post['b4lz_email'] ) ? trim( sanitize_text_field( (string) $post['b4lz_email'] ) ) : '';
		$email     = sanitize_email( $email_input );
		$company   = isset( $post['b4lz_company'] ) ? sanitize_text_field( $post['b4lz_company'] ) : '';
		$require   = isset( $post['b4lz_requirements'] ) ? sanitize_textarea_field( $post['b4lz_requirements'] ) : '';
		$form_id   = isset( $post['b4lz_form_id'] ) && is_scalar( $post['b4lz_form_id'] ) ? sanitize_key( (string) $post['b4lz_form_id'] ) : 'lead-form';

		$services_in = isset( $post['b4lz_services'] ) ? $post['b4lz_services'] : array();
		if ( ! is_array( $services_in ) ) {
			$services_in = array( $services_in );
		}
		$services = array();
		foreach ( $services_in as $candidate ) {
			$candidate = sanitize_text_field( (string) $candidate );
			if ( in_array( $candidate, B4LZ_Leads::service_options(), true ) && ! in_array( $candidate, $services, true ) ) {
				$services[] = $candidate;
			}
		}

		// "Not Sure Yet" is exclusive: specific services always win (the JS also
		// prevents selecting it together with others; this covers no-JS/raw posts).
		if ( count( $services ) > 1 && in_array( 'Not Sure Yet', $services, true ) ) {
			$services = array_values( array_diff( $services, array( 'Not Sure Yet' ) ) );
		}

		// Normalised phone: spaces/dashes/parentheses removed, optional leading +.
		$phone_clean = preg_replace( '/[\s\-()]/', '', $phone_raw );

		$values = array(
			'full_name'    => $full_name,
			'phone'        => $phone_raw,
			'email'        => $email,
			'company'      => $company,
			'services'     => $services,
			'requirements' => $require,
		);
		$result['values'] = $values;

		// ---- Validate -------------------------------------------------
		$errors = array();
		if ( '' === $full_name || ! preg_match( '/\p{L}/u', $full_name ) ) {
			$errors['full_name'] = __( 'Please enter your full name.', 'build4u-zoho-leads' );
		} elseif ( strlen( $full_name ) > 100 ) {
			$errors['full_name'] = __( 'Your name is too long.', 'build4u-zoho-leads' );
		}
		if ( '' === $phone_clean || ! preg_match( '/^\+?[0-9]{7,15}$/', $phone_clean ) ) {
			$errors['phone'] = __( 'Please enter a valid phone / WhatsApp number.', 'build4u-zoho-leads' );
		}
		if ( '' !== $email_input && ( '' === $email || ! is_email( $email ) ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'build4u-zoho-leads' );
			$email = '';
			$values['email'] = $email_input;
			$result['values'] = $values;
		}
		if ( strlen( $company ) > 150 ) {
			$errors['company'] = __( 'Company name is too long.', 'build4u-zoho-leads' );
		}
		if ( empty( $services ) ) {
			$errors['services'] = __( 'Please select at least one service.', 'build4u-zoho-leads' );
		}
		if ( strlen( $require ) > 2000 ) {
			$errors['requirements'] = __( 'Your requirements text is too long (max 2000 characters).', 'build4u-zoho-leads' );
		}

		if ( ! empty( $errors ) ) {
			$result['errors'] = $errors;
			$first = reset( $errors );
			$result['message'] = $first ? (string) $first : __( 'Please check the form and try again.', 'build4u-zoho-leads' );
			return $result;
		}

		// ---- reCAPTCHA ------------------------------------------------
		$captcha_token = isset( $post['g-recaptcha-response'] ) ? sanitize_text_field( $post['g-recaptcha-response'] ) : '';
		if ( B4LZ_Captcha::is_enabled() && ! B4LZ_Captcha::verify( $captcha_token, $ip ) ) {
			$result['errors']['captcha'] = __( 'reCAPTCHA verification failed. Please try again.', 'build4u-zoho-leads' );
			$result['message'] = $result['errors']['captcha'];
			return $result;
		}

		// ---- Duplicate guard (double-click / retry within 30s) ---------
		$dup_key = 'b4lz_dup_' . md5( strtolower( $full_name ) . '|' . $phone_clean . '|' . $email . '|' . implode( ',', $services ) . '|' . md5( $require ) );
		if ( get_transient( $dup_key ) ) {
			$result['success'] = true;
			$result['dropped'] = true;
			return $result;
		}

		// ---- Store lead in WordPress first -----------------------------
		$lead_data = array(
			'full_name'    => $full_name,
			'phone'        => $phone_clean,
			'email'        => $email,
			'company'      => $company,
			'services'     => $services,
			'requirements' => $require,
			'source_url'   => self::source_url(),
			'form_id'      => $form_id,
			'ip_hash'      => self::ip_hash( $ip ),
			'user_agent'   => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 250 ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on this line.
		);
		$lead_id = B4LZ_Leads::save_lead( $lead_data );
		if ( is_wp_error( $lead_id ) ) {
			$result['errors']['_'] = __( 'We could not save your enquiry. Please try again.', 'build4u-zoho-leads' );
			$result['message'] = $result['errors']['_'];
			return $result;
		}
		set_transient( $dup_key, 1, 30 );

		// ---- Sync to Zoho (failure never blocks the visitor) ----------
		B4LZ_Zoho::sync_lead( (int) $lead_id );

		// ---- Optional admin email notification ------------------------
		self::notify_admin( (int) $lead_id );

		$result['success'] = true;
		$result['lead_id'] = (int) $lead_id;
		return $result;
	}

	/**
	 * Best-effort source page URL (referer), sanitised.
	 *
	 * @return string
	 */
	private static function source_url() {
		$referer = wp_get_referer();
		if ( ! $referer ) {
			$referer = home_url( '/' );
		}
		return esc_url_raw( $referer );
	}

	/**
	 * Email the admin about a new lead. Any failure is silently ignored —
	 * lead storage + Zoho sync are the source of truth.
	 *
	 * @param int $lead_id Lead post ID.
	 */
	private static function notify_admin( $lead_id ) {
		$s = B4LZ_Settings::get();
		if ( empty( $s['notify_enabled'] ) ) {
			return;
		}
		$lead = B4LZ_Leads::get_lead( $lead_id );
		if ( ! $lead ) {
			return;
		}
		$to = '' !== trim( (string) $s['notify_email'] ) ? (string) $s['notify_email'] : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$subject = sprintf( __( 'New lead from %s — Build4U website', 'build4u-zoho-leads' ), $lead['full_name'] );
		$lines   = array(
			'Name: ' . $lead['full_name'],
			'Phone / WhatsApp: ' . $lead['phone'],
			'Email: ' . ( '' !== $lead['email'] ? $lead['email'] : '—' ),
			'Company: ' . ( '' !== $lead['company'] ? $lead['company'] : '—' ),
			'Services: ' . implode( ', ', $lead['services'] ),
			'Requirements: ' . ( '' !== $lead['requirements'] ? $lead['requirements'] : '—' ),
			'Zoho status: ' . $lead['zoho_status'],
			'',
			'View in WordPress: ' . admin_url( 'post.php?action=edit&post=' . $lead_id ),
		);
		wp_mail( $to, $subject, implode( "\n", $lines ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- result intentionally ignored.
	}

	/**
	 * AJAX submission handler. Generic JSON only — no Zoho/internal details.
	 */
	public static function ajax_submit() {
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified inside process().
		$result = self::process( is_array( $post ) ? $post : array() );
		if ( $result['success'] ) {
			wp_send_json_success(
				array(
					'message' => $result['message'],
					'errors'  => array(),
				),
				200
			);
		}
		wp_send_json_error(
			array(
				'message' => $result['message'],
				'errors'  => $result['errors'],
			),
			422
		);
	}

	/**
	 * No-JS fallback: process then redirect back with one-time transient state.
	 */
	public static function fallback_submit() {
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified inside process().
		$result = self::process( is_array( $post ) ? $post : array() );
		$target = wp_get_referer();
		if ( ! $target ) {
			$target = home_url( '/' );
		}
		$key = substr( wp_generate_password( 16, false ), 0, 16 );
		// wp_generate_password may include non-hex chars; normalise to hex for the URL key.
		$key = md5( $key . wp_unique_id() );
		$key = substr( $key, 0, 16 );

		if ( $result['success'] ) {
			set_transient( 'b4lz_msg_' . $key, array( 'message' => $result['message'], 'error' => false ), 120 );
			$url = add_query_arg( array( 'b4lz_status' => 'ok', 'b4lz_key' => $key ), $target );
		} else {
			set_transient( 'b4lz_msg_' . $key, array( 'message' => $result['message'], 'error' => true ), 120 );
			$old_key = substr( md5( wp_generate_password( 16, false ) . wp_unique_id() ), 0, 16 );
			set_transient(
				'b4lz_old_' . $old_key,
				array(
					'values' => isset( $result['values'] ) ? $result['values'] : array(),
					'errors' => isset( $result['errors'] ) ? $result['errors'] : array(),
				),
				120
			);
			$url = add_query_arg( array( 'b4lz_status' => 'error', 'b4lz_key' => $key, 'b4lz_old' => $old_key ), $target );
		}
		wp_safe_redirect( $url );
		exit;
	}
}

endif;
