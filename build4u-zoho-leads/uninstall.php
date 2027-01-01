<?php
/**
 * Uninstall Build4U Zoho Leads.
 *
 * Removes all plugin credentials/settings, transients and the retry cron.
 * Stored leads (private posts) are intentionally kept so no lead data is
 * lost accidentally — delete the "Build4U Leads" posts manually if needed.
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'b4lz_settings' );
delete_transient( 'b4lz_z_at' );
delete_transient( 'b4lz_z_lock' );
wp_clear_scheduled_hook( 'b4lz_retry_pending_leads' );
