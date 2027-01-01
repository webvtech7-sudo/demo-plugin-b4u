<?php
/**
 * Plugin Name:       Build4U Zoho Leads
 * Plugin URI:        https://build4u.in/
 * Description:       Independent lead form shortcode with WordPress admin lead storage, field mapping, reCAPTCHA (v2/v3) and Zoho CRM sync. Does not depend on any theme.
 * Version:           1.0.3
 * Author:            Build4U
 * Author URI:        https://build4u.in/
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Text Domain:       build4u-zoho-leads
 * Domain Path:       /languages
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

define( 'B4LZ_VERSION', '1.0.3' );
define( 'B4LZ_DIR', plugin_dir_path( __FILE__ ) );
define( 'B4LZ_URL', plugin_dir_url( __FILE__ ) );
define( 'B4LZ_OPTION', 'b4lz_settings' );

require_once B4LZ_DIR . 'includes/class-settings.php';
require_once B4LZ_DIR . 'includes/class-captcha.php';
require_once B4LZ_DIR . 'includes/class-leads.php';
require_once B4LZ_DIR . 'includes/class-zoho.php';
require_once B4LZ_DIR . 'includes/class-zoho-connect.php';
require_once B4LZ_DIR . 'includes/class-form.php';

/**
 * Enqueue the plugin's brand fonts: IBM Plex Serif for headings, Inter for body text.
 * If the font CDN is unreachable the CSS font stack falls back to system fonts.
 */
function b4lz_enqueue_fonts() {
	wp_enqueue_style(
		'b4lz-fonts',
		'https://fonts.googleapis.com/css2?family=IBM+Plex+Serif:wght@500;600;700&family=Inter:wght@400;500;600;700&display=swap',
		array(),
		null
	);
}

/**
 * Plugin activation: store defaults, schedule the Zoho retry cron, flush rewrites.
 */
function b4lz_activate() {
	B4LZ_Settings::activate_defaults();
	if ( ! wp_next_scheduled( 'b4lz_retry_pending_leads' ) ) {
		wp_schedule_event( time() + 600, 'b4lz_ten_minutes', 'b4lz_retry_pending_leads' );
	}
	B4LZ_Leads::register_post_type();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'b4lz_activate' );

/**
 * Plugin deactivation: stop the retry cron only. Leads and settings are kept.
 */
function b4lz_deactivate() {
	wp_clear_scheduled_hook( 'b4lz_retry_pending_leads' );
}
register_deactivation_hook( __FILE__, 'b4lz_deactivate' );

add_action( 'plugins_loaded', 'b4lz_load_textdomain' );
/**
 * Load plugin translations (no-op if no translation files exist).
 */
function b4lz_load_textdomain() {
	load_plugin_textdomain( 'build4u-zoho-leads', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}

add_filter( 'cron_schedules', 'b4lz_add_cron_schedules' );
/**
 * Add a 10-minute schedule for retrying unsynced leads.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function b4lz_add_cron_schedules( $schedules ) {
	if ( ! isset( $schedules['b4lz_ten_minutes'] ) ) {
		$schedules['b4lz_ten_minutes'] = array(
			'interval' => 600,
			'display'  => __( 'Every 10 minutes (Build4U Zoho Leads)', 'build4u-zoho-leads' ),
		);
	}
	return $schedules;
}

add_action( 'b4lz_retry_pending_leads', array( 'B4LZ_Leads', 'retry_pending_leads' ) );

// Boot the feature classes. Every class only hooks WordPress core APIs, never theme functions.
B4LZ_Settings::init();
B4LZ_Leads::init();
B4LZ_Form::init();
B4LZ_Zoho_Connect::init();
