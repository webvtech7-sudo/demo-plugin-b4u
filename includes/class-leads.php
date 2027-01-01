<?php
/**
 * Lead storage in wp-admin.
 *
 * Leads are stored as a private custom post type (show_in_rest = false, no
 * public archive, excluded from search) so they are visible only to users who
 * can manage_options in wp-admin. The raw visitor IP is never stored — only a
 * salted hash (used for rate limiting).
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'B4LZ_Leads' ) ) :

class B4LZ_Leads {

	const POST_TYPE = 'b4u_lead';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'render_list_summary' ) );
		add_action( 'admin_post_b4lz_resend_lead', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_b4lz_export_leads', array( __CLASS__, 'handle_export' ) );
	}

	/**
	 * Register the private Leads post type.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => array(
					'name'               => __( 'Build4U Leads', 'build4u-zoho-leads' ),
					'singular_name'      => __( 'Lead', 'build4u-zoho-leads' ),
					'menu_name'          => __( 'Build4U Leads', 'build4u-zoho-leads' ),
					'all_items'          => __( 'All Leads', 'build4u-zoho-leads' ),
					'edit_item'          => __( 'Lead details', 'build4u-zoho-leads' ),
					'view_item'          => __( 'View Lead', 'build4u-zoho-leads' ),
					'search_items'       => __( 'Search Leads', 'build4u-zoho-leads' ),
					'not_found'          => __( 'No leads found.', 'build4u-zoho-leads' ),
				),
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'show_in_rest'       => false,
				'exclude_from_search' => true,
				'has_archive'        => false,
				'rewrite'            => false,
				'query_var'          => false,
				'menu_icon'          => 'dashicons-email-alt',
				'menu_position'      => 58,
				'capability_type'    => 'post',
				'map_meta_cap'       => true,
				'supports'           => array( 'title' ),
			)
		);
	}

	/**
	 * Allowed service values (single source of truth for form + storage).
	 *
	 * @return array
	 */
	public static function service_options() {
		return array(
			'Website Development',
			'WhatsApp Business API',
			'SEO',
			'Social Media Marketing',
			'Email Marketing',
			'Not Sure Yet',
		);
	}

	/**
	 * Store a validated lead.
	 *
	 * @param array $data Sanitised lead data (full_name, phone, email, company, services[], requirements, source_url, form_id, ip_hash, user_agent).
	 * @return int|WP_Error Post ID or error.
	 */
	public static function save_lead( $data ) {
		$full_name = isset( $data['full_name'] ) ? (string) $data['full_name'] : '';
		if ( '' === trim( $full_name ) ) {
			return new WP_Error( 'b4lz_no_name', __( 'Lead has no name.', 'build4u-zoho-leads' ) );
		}
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'post_title'  => $full_name,
				'post_author' => 0,
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$zoho_enabled = ! empty( B4LZ_Settings::get( 'zoho_enabled' ) );
		$meta         = array(
			'_b4lz_full_name'     => $full_name,
			'_b4lz_phone'         => isset( $data['phone'] ) ? (string) $data['phone'] : '',
			'_b4lz_email'         => isset( $data['email'] ) ? (string) $data['email'] : '',
			'_b4lz_company'       => isset( $data['company'] ) ? (string) $data['company'] : '',
			'_b4lz_services'      => isset( $data['services'] ) && is_array( $data['services'] ) ? array_values( $data['services'] ) : array(),
			'_b4lz_requirements'  => isset( $data['requirements'] ) ? (string) $data['requirements'] : '',
			'_b4lz_source_url'    => isset( $data['source_url'] ) ? (string) $data['source_url'] : '',
			'_b4lz_form_id'       => isset( $data['form_id'] ) ? (string) $data['form_id'] : '',
			'_b4lz_ip_hash'       => isset( $data['ip_hash'] ) ? (string) $data['ip_hash'] : '',
			'_b4lz_user_agent'    => isset( $data['user_agent'] ) ? (string) $data['user_agent'] : '',
			'_b4lz_zoho_status'   => $zoho_enabled ? 'pending' : 'disabled',
			'_b4lz_zoho_module'   => B4LZ_Settings::module(),
			'_b4lz_zoho_attempts' => 0,
			'_b4lz_zoho_id'       => '',
			'_b4lz_zoho_error'    => '',
			'_b4lz_zoho_synced_at' => '',
		);
		foreach ( $meta as $meta_key => $meta_value ) {
			update_post_meta( $post_id, $meta_key, $meta_value );
		}
		return (int) $post_id;
	}

	/**
	 * Read a stored lead in a normalised shape.
	 *
	 * @param int $post_id Lead post ID.
	 * @return array|null
	 */
	public static function get_lead( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$services = get_post_meta( $post_id, '_b4lz_services', true );
		return array(
			'id'           => (int) $post_id,
			'created_at'   => $post->post_date,
			'full_name'    => (string) get_post_meta( $post_id, '_b4lz_full_name', true ),
			'phone'        => (string) get_post_meta( $post_id, '_b4lz_phone', true ),
			'email'        => (string) get_post_meta( $post_id, '_b4lz_email', true ),
			'company'      => (string) get_post_meta( $post_id, '_b4lz_company', true ),
			'services'     => is_array( $services ) ? $services : array(),
			'requirements' => (string) get_post_meta( $post_id, '_b4lz_requirements', true ),
			'source_url'   => (string) get_post_meta( $post_id, '_b4lz_source_url', true ),
			'form_id'      => (string) get_post_meta( $post_id, '_b4lz_form_id', true ),
			'ip_hash'      => (string) get_post_meta( $post_id, '_b4lz_ip_hash', true ),
			'user_agent'   => (string) get_post_meta( $post_id, '_b4lz_user_agent', true ),
			'zoho_status'  => (string) get_post_meta( $post_id, '_b4lz_zoho_status', true ),
			'zoho_module'  => (string) get_post_meta( $post_id, '_b4lz_zoho_module', true ),
			'zoho_attempts' => (int) get_post_meta( $post_id, '_b4lz_zoho_attempts', true ),
			'zoho_id'      => (string) get_post_meta( $post_id, '_b4lz_zoho_id', true ),
			'zoho_error'   => (string) get_post_meta( $post_id, '_b4lz_zoho_error', true ),
			'zoho_synced_at' => (string) get_post_meta( $post_id, '_b4lz_zoho_synced_at', true ),
		);
	}

	/**
	 * Count leads by Zoho status (for the settings summary).
	 *
	 * @param string $status pending|synced|failed|disabled.
	 * @return int
	 */
	public static function count_by_status( $status ) {
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'meta_key'       => '_b4lz_zoho_status',
				'meta_value'     => $status,
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Informative summary strip on the Leads list screen: live sync counts.
	 */
	public static function render_list_summary() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( 'edit-' . self::POST_TYPE ) !== $screen->id || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$synced  = self::count_by_status( 'synced' );
		$pending = self::count_by_status( 'pending' );
		$failed  = self::count_by_status( 'failed' );
		$total   = $synced + $pending + $failed + self::count_by_status( 'disabled' );
		$message = sprintf(
			/* translators: 1: total leads, 2: synced, 3: pending, 4: failed. */
			__( '%1$s leads stored in WordPress · %2$s synced to Zoho · %3$s pending · %4$s failed. Pending and failed leads retry to Zoho automatically every 10 minutes.', 'build4u-zoho-leads' ),
			number_format_i18n( $total ),
			number_format_i18n( $synced ),
			number_format_i18n( $pending ),
			number_format_i18n( $failed )
		);
		printf(
			'<div class="notice notice-info is-dismissible b4lz-leads-summary"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Build4U Leads overview:', 'build4u-zoho-leads' ),
			esc_html( $message )
		);
	}

	/**
	 * Cron handler: retry pending/failed leads (bounded attempts, bounded batch).
	 */
	public static function retry_pending_leads() {
		// Never run heavy work without the Zoho class available.
		if ( ! class_exists( 'B4LZ_Zoho' ) ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 20,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_b4lz_zoho_status',
						'value'   => array( 'pending', 'failed' ),
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $query->posts as $lead_id ) {
			$lead = self::get_lead( (int) $lead_id );
			if ( ! $lead ) {
				continue;
			}
			// Stop hammering Zoho after 10 automatic attempts; manual resend stays available.
			if ( $lead['zoho_attempts'] >= 10 && 'failed' === $lead['zoho_status'] ) {
				continue;
			}
			B4LZ_Zoho::sync_lead( (int) $lead_id );
		}
	}

	/**
	 * Register read-only meta boxes on the lead edit screen.
	 */
	public static function add_meta_boxes() {
		add_meta_box( 'b4lz-lead-details', __( 'Lead details', 'build4u-zoho-leads' ), array( __CLASS__, 'render_details_box' ), self::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'b4lz-zoho-sync', __( 'Zoho sync', 'build4u-zoho-leads' ), array( __CLASS__, 'render_sync_box' ), self::POST_TYPE, 'side', 'high' );
	}

	/**
	 * Lead details meta box (read-only; values escaped).
	 *
	 * @param WP_Post $post Lead post.
	 */
	public static function render_details_box( $post ) {
		$lead = self::get_lead( $post->ID );
		if ( ! $lead ) {
			return;
		}
		$rows = array(
			__( 'Full Name', 'build4u-zoho-leads' )                  => $lead['full_name'],
			__( 'Phone / WhatsApp Number', 'build4u-zoho-leads' )    => $lead['phone'],
			__( 'Email Address', 'build4u-zoho-leads' )              => $lead['email'],
			__( 'Business / Company Name', 'build4u-zoho-leads' )    => $lead['company'],
			__( 'Services interested in', 'build4u-zoho-leads' )      => implode( ', ', $lead['services'] ),
			__( 'Requirements', 'build4u-zoho-leads' )               => $lead['requirements'],
			__( 'Submitted', 'build4u-zoho-leads' )                  => $lead['created_at'],
			__( 'Form page', 'build4u-zoho-leads' )                  => $lead['source_url'],
			__( 'Form ID', 'build4u-zoho-leads' )                    => $lead['form_id'],
		);
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row" style="width:220px;text-align:left;">' . esc_html( $label ) . '</th><td>';
			if ( __( 'Requirements', 'build4u-zoho-leads' ) === $label ) {
				echo esc_html( $value ) !== '' ? nl2br( esc_html( $value ) ) : '—';
			} elseif ( __( 'Form page', 'build4u-zoho-leads' ) === $label && '' !== $value ) {
				echo '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $value ) . '</a>';
			} else {
				echo '' !== $value ? esc_html( $value ) : '—';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'This lead is stored privately in WordPress. Only users with the manage_options capability can view leads. The visitor IP is stored only as a one-way hash.', 'build4u-zoho-leads' ) . '</p>';
	}

	/**
	 * Zoho sync meta box with resend action.
	 *
	 * @param WP_Post $post Lead post.
	 */
	public static function render_sync_box( $post ) {
		$lead = self::get_lead( $post->ID );
		if ( ! $lead ) {
			return;
		}
		if ( isset( $_GET['b4lz_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- whitelist-only display flag.
			$notice = sanitize_key( wp_unslash( $_GET['b4lz_notice'] ) );
			if ( 'synced' === $notice ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Lead synced to Zoho CRM.', 'build4u-zoho-leads' ) . '</p></div>';
			} elseif ( 'failed' === $notice ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Zoho sync failed. See the error below, fix the mapping or credentials, then resend.', 'build4u-zoho-leads' ) . '</p></div>';
			}
		}
		$labels = array(
			'synced'   => __( 'Synced', 'build4u-zoho-leads' ),
			'pending'  => __( 'Pending', 'build4u-zoho-leads' ),
			'failed'   => __( 'Failed', 'build4u-zoho-leads' ),
			'disabled' => __( 'Sync disabled', 'build4u-zoho-leads' ),
		);
		$label  = isset( $labels[ $lead['zoho_status'] ] ) ? $labels[ $lead['zoho_status'] ] : $lead['zoho_status'];
		echo '<p><strong>' . esc_html__( 'Status:', 'build4u-zoho-leads' ) . '</strong> ' . esc_html( $label ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Module:', 'build4u-zoho-leads' ) . '</strong> ' . esc_html( $lead['zoho_module'] !== '' ? $lead['zoho_module'] : B4LZ_Settings::module() ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Attempts:', 'build4u-zoho-leads' ) . '</strong> ' . esc_html( $lead['zoho_attempts'] ) . '</p>';
		if ( '' !== $lead['zoho_id'] ) {
			echo '<p><strong>' . esc_html__( 'Zoho record ID:', 'build4u-zoho-leads' ) . '</strong> <code>' . esc_html( $lead['zoho_id'] ) . '</code></p>';
		}
		if ( '' !== $lead['zoho_synced_at'] ) {
			echo '<p><strong>' . esc_html__( 'Synced at:', 'build4u-zoho-leads' ) . '</strong> ' . esc_html( $lead['zoho_synced_at'] ) . '</p>';
		}
		if ( '' !== $lead['zoho_error'] ) {
			echo '<p><strong>' . esc_html__( 'Last error:', 'build4u-zoho-leads' ) . '</strong></p><p><code>' . esc_html( $lead['zoho_error'] ) . '</code></p>';
		}
		if ( 'synced' !== $lead['zoho_status'] ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=b4lz_resend_lead&lead_id=' . $lead['id'] ), 'b4lz_resend_lead_' . $lead['id'] );
			echo '<p><a href="' . esc_url( $url ) . '" class="button button-primary">' . esc_html__( 'Resend to Zoho', 'build4u-zoho-leads' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Failed or pending leads also retry automatically every 10 minutes (up to 10 automatic attempts).', 'build4u-zoho-leads' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'This lead exists in Zoho. Editing it here does not update Zoho.', 'build4u-zoho-leads' ) . '</p>';
		}
	}

	/**
	 * Admin list columns.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		return array(
			'cb'            => isset( $columns['cb'] ) ? $columns['cb'] : '<input type="checkbox">',
			'title'         => __( 'Name', 'build4u-zoho-leads' ),
			'b4lz_phone'    => __( 'Phone / WhatsApp', 'build4u-zoho-leads' ),
			'b4lz_email'    => __( 'Email', 'build4u-zoho-leads' ),
			'b4lz_company'  => __( 'Company', 'build4u-zoho-leads' ),
			'b4lz_services' => __( 'Services', 'build4u-zoho-leads' ),
			'b4lz_zoho'     => __( 'Zoho', 'build4u-zoho-leads' ),
			'date'          => __( 'Date', 'build4u-zoho-leads' ),
		);
	}

	/**
	 * Render custom list columns.
	 *
	 * @param string $column    Column key.
	 * @param int    $post_id   Lead post ID.
	 */
	public static function render_column( $column, $post_id ) {
		$lead = self::get_lead( $post_id );
		if ( ! $lead ) {
			return;
		}
		switch ( $column ) {
			case 'b4lz_phone':
				echo esc_html( $lead['phone'] );
				break;
			case 'b4lz_email':
				echo '' !== $lead['email'] ? esc_html( $lead['email'] ) : '—';
				break;
			case 'b4lz_company':
				echo '' !== $lead['company'] ? esc_html( $lead['company'] ) : '—';
				break;
			case 'b4lz_services':
				echo '' !== implode( ', ', $lead['services'] ) ? esc_html( implode( ', ', $lead['services'] ) ) : '—';
				break;
			case 'b4lz_zoho':
				$map = array(
					'synced'   => '<span class="b4lz-pill b4lz-pill--ok">' . esc_html__( 'Synced', 'build4u-zoho-leads' ) . '</span>',
					'pending'  => '<span class="b4lz-pill b4lz-pill--warn">' . esc_html__( 'Pending', 'build4u-zoho-leads' ) . '</span>',
					'failed'   => '<span class="b4lz-pill b4lz-pill--err">' . esc_html__( 'Failed', 'build4u-zoho-leads' ) . '</span>',
					'disabled' => '<span class="b4lz-pill">' . esc_html__( 'Disabled', 'build4u-zoho-leads' ) . '</span>',
				);
				echo isset( $map[ $lead['zoho_status'] ] ) ? $map[ $lead['zoho_status'] ] : esc_html( $lead['zoho_status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed whitelist markup above.
				break;
		}
	}

	/**
	 * Handle “Resend to Zoho” (capability + nonce protected, GET link from meta box).
	 */
	public static function handle_resend() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'build4u-zoho-leads' ) );
		}
		$lead_id = isset( $_REQUEST['lead_id'] ) ? absint( $_REQUEST['lead_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified just below.
		if ( ! $lead_id || ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'b4lz_resend_lead_' . $lead_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'build4u-zoho-leads' ) );
		}
		$ok      = B4LZ_Zoho::sync_lead( $lead_id, true );
		$redirect = add_query_arg( 'b4lz_notice', $ok ? 'synced' : 'failed', admin_url( 'post.php?action=edit&post=' . $lead_id ) );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Export leads as CSV (capability + nonce protected).
	 * Cells are escaped against spreadsheet formula injection.
	 */
	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'build4u-zoho-leads' ) );
		}
		if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'b4lz_export_leads' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'build4u-zoho-leads' ) );
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 5000,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="build4u-leads-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			exit;
		}
		fputcsv( $out, array( 'Submitted', 'Full Name', 'Phone / WhatsApp', 'Email', 'Company', 'Services', 'Requirements', 'Form Page', 'Zoho Status', 'Zoho Module', 'Zoho Record ID', 'Zoho Error', 'Attempts', 'Synced At' ) );
		foreach ( $query->posts as $post ) {
			$lead = self::get_lead( $post->ID );
			if ( ! $lead ) {
				continue;
			}
			$row = array(
				$lead['created_at'], $lead['full_name'], $lead['phone'], $lead['email'], $lead['company'],
				implode( ', ', $lead['services'] ), $lead['requirements'], $lead['source_url'],
				$lead['zoho_status'], $lead['zoho_module'], $lead['zoho_id'], $lead['zoho_error'],
				$lead['zoho_attempts'], $lead['zoho_synced_at'],
			);
			$row = array_map( array( __CLASS__, 'csv_cell' ), $row );
			fputcsv( $out, $row );
		}
		fclose( $out );
		exit;
	}

	/**
	 * Neutralise spreadsheet formula injection in a CSV cell.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		if ( preg_match( '/^\s*[=+\-@|%]/', $value ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}

endif;
