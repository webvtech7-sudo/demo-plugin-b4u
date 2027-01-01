<?php
/**
 * Zoho CRM API v8 client.
 *
 * Auth flow (server-to-server, nothing secret ever reaches the browser):
 *  1. Admin connects a Server-based Application with Connect with Zoho, or
 *     uses the existing legacy Self Client grant-code helper.
 *  2. The plugin exchanges the authorization code/Refresh Token for a 1-hour Access Token at
 *     {accounts_url}/oauth/v2/token and caches it in a transient.
 *  3. Records are created with POST {api_domain}/crm/v8/{Module}
 *     and header "Authorization: Zoho-oauthtoken {access_token}".
 *
 * Every remote call is timeout-bounded and wrapped so a Zoho outage can never
 * fatal the site: leads stay "pending"/"failed" in wp-admin and retry on cron.
 *
 * @package Build4U_Zoho_Leads
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'B4LZ_Zoho' ) ) :

class B4LZ_Zoho {

	const TOKEN_TRANSIENT = 'b4lz_z_at';
	const LOCK_TRANSIENT  = 'b4lz_z_lock';

	/**
	 * Remove any saved secret / token-shaped string from a message before it
	 * is stored on a lead or shown to an admin. Defence in depth: Zoho error
	 * responses should never contain our credentials, but strip them anyway.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	public static function redact( $message ) {
		$message = (string) $message;
		$s       = B4LZ_Settings::get();
		foreach ( B4LZ_Settings::secret_keys() as $key ) {
			if ( ! empty( $s[ $key ] ) ) {
				$message = str_replace( (string) $s[ $key ], '[redacted]', $message );
			}
		}
		// A cached access token is also a secret.
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			$message = str_replace( $cached, '[redacted]', $message );
		}
		$message = preg_replace( '/(Zoho-oauthtoken|Bearer)\s+\S+/i', '$1 [redacted]', $message );
		$message = preg_replace( '/(access_token|refresh_token|client_secret)["\'\s:=]+[A-Za-z0-9._\-]+/i', '$1=[redacted]', $message );
		return is_string( $message ) ? $message : '';
	}

	/**
	 * Short, safe error text for storage/display.
	 *
	 * @param string $message Raw message.
	 * @param int    $limit   Max characters.
	 * @return string
	 */
	private static function safe_message( $message, $limit = 300 ) {
		$message = wp_strip_all_tags( self::redact( $message ) );
		$message = trim( preg_replace( '/\s+/', ' ', $message ) );
		if ( strlen( $message ) > $limit ) {
			$message = substr( $message, 0, $limit );
		}
		return $message;
	}

	/**
	 * Whether minimum credentials exist for a refresh-token exchange.
	 *
	 * @return bool
	 */
	private static function has_refresh_credentials() {
		$s = B4LZ_Settings::get();
		return '' !== trim( (string) $s['zoho_client_id'] )
			&& '' !== trim( (string) $s['zoho_client_secret'] )
			&& '' !== trim( (string) $s['zoho_refresh_token'] );
	}

	/**
	 * Get a Zoho access token: manual token → transient cache → refresh exchange.
	 *
	 * @param bool $force Refresh from Zoho even if a cached/manual token exists.
	 * @return string|WP_Error
	 */
	public static function get_access_token( $force = false ) {
		$s = B4LZ_Settings::get();

		if ( ! $force && '' !== trim( (string) $s['zoho_access_token'] ) ) {
			return trim( (string) $s['zoho_access_token'] );
		}
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}
		if ( ! self::has_refresh_credentials() ) {
			return new WP_Error( 'b4lz_zoho_no_creds', __( 'Zoho credentials are incomplete. Save the Client ID and Client Secret, then use Connect with Zoho or the legacy grant-code helper.', 'build4u-zoho-leads' ) );
		}

		// Simple lock so parallel lead submissions do not stampede the token endpoint.
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
			return new WP_Error( 'b4lz_zoho_busy', __( 'Zoho token is being refreshed. The lead will retry automatically.', 'build4u-zoho-leads' ) );
		}
		set_transient( self::LOCK_TRANSIENT, 1, 20 );

		try {
			$response = wp_remote_post(
				B4LZ_Settings::accounts_url() . '/oauth/v2/token',
				array(
					'timeout'   => 20,
					'sslverify' => true,
					'body'      => array(
						'grant_type'    => 'refresh_token',
						'client_id'     => trim( (string) $s['zoho_client_id'] ),
						'client_secret' => trim( (string) $s['zoho_client_secret'] ),
						'refresh_token' => trim( (string) $s['zoho_refresh_token'] ),
					),
				)
			);
		} finally {
			delete_transient( self::LOCK_TRANSIENT );
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'b4lz_zoho_token_http', self::safe_message( $response->get_error_message() ) );
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || empty( $decoded['access_token'] ) ) {
			$detail = '';
			if ( is_array( $decoded ) ) {
				if ( ! empty( $decoded['error_description'] ) ) {
					$detail = (string) $decoded['error_description'];
				} elseif ( ! empty( $decoded['error'] ) ) {
					$detail = (string) $decoded['error'];
				}
			}
			$message = '' !== $detail
				? sprintf( __( 'Zoho rejected the Refresh Token: %s Check the data centre, Client ID/Secret and Refresh Token.', 'build4u-zoho-leads' ), self::safe_message( $detail, 160 ) )
				: __( 'Zoho did not return an access token. Check the data centre, Client ID/Secret and Refresh Token.', 'build4u-zoho-leads' );
			return new WP_Error( 'b4lz_zoho_token_rejected', $message );
		}
		$expires = isset( $decoded['expires_in'] ) ? absint( $decoded['expires_in'] ) : 3600;
		$ttl     = max( 60, $expires - 300 );
		set_transient( self::TOKEN_TRANSIENT, (string) $decoded['access_token'], $ttl );
		return (string) $decoded['access_token'];
	}

	/**
	 * Exchange a one-time Zoho grant code for a Refresh Token and store it.
	 * The refresh token is written server-side only and never returned.
	 *
	 * @param string $code         Grant code from Zoho API Console.
	 * @param string $redirect_uri Redirect URI registered for this Zoho application.
	 * @return string|WP_Error Success message or error.
	 */
	public static function exchange_grant_code( $code, $redirect_uri ) {
		$s = B4LZ_Settings::get();
		if ( '' === trim( (string) $s['zoho_client_id'] ) || '' === trim( (string) $s['zoho_client_secret'] ) ) {
			return new WP_Error( 'b4lz_zoho_no_client', __( 'Save your Client ID and Client Secret in the settings first, then exchange the grant code.', 'build4u-zoho-leads' ) );
		}
		$response = wp_remote_post(
			B4LZ_Settings::accounts_url() . '/oauth/v2/token',
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'body'      => array(
					'grant_type'    => 'authorization_code',
					'client_id'     => trim( (string) $s['zoho_client_id'] ),
					'client_secret' => trim( (string) $s['zoho_client_secret'] ),
					'redirect_uri'  => trim( (string) $redirect_uri ),
					'code'          => trim( (string) $code ),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'b4lz_zoho_exchange_http', self::safe_message( $response->get_error_message() ) );
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || empty( $decoded['refresh_token'] ) ) {
			$detail = '';
			if ( is_array( $decoded ) && ! empty( $decoded['error_description'] ) ) {
				$detail = (string) $decoded['error_description'];
			} elseif ( is_array( $decoded ) && ! empty( $decoded['error'] ) ) {
				$detail = (string) $decoded['error'];
			}
			$message = '' !== $detail
				? sprintf( __( 'Zoho rejected the grant code: %s Grant codes are single-use. The CRM redirection flow documents a one-minute validity — generate a fresh code and exchange it immediately.', 'build4u-zoho-leads' ), self::safe_message( $detail, 160 ) )
				: __( 'Zoho did not return a Refresh Token. Generate a fresh grant code and exchange it immediately; grant codes are single-use (the CRM redirection flow documents a one-minute validity).', 'build4u-zoho-leads' );
			return new WP_Error( 'b4lz_zoho_exchange_rejected', $message );
		}
		$refresh_token = trim( (string) $decoded['refresh_token'] );
		B4LZ_Settings::update_key( 'zoho_refresh_token', $refresh_token );
		if ( $refresh_token !== trim( (string) B4LZ_Settings::get( 'zoho_refresh_token' ) ) ) {
			return new WP_Error( 'b4lz_zoho_token_save', __( 'Zoho returned a Refresh Token, but WordPress could not save it. Check your database write permissions and try again.', 'build4u-zoho-leads' ) );
		}
		if ( ! empty( $decoded['access_token'] ) ) {
			$expires = isset( $decoded['expires_in'] ) ? absint( $decoded['expires_in'] ) : 3600;
			set_transient( self::TOKEN_TRANSIENT, (string) $decoded['access_token'], max( 60, $expires - 300 ) );
		}
		return __( 'Refresh Token saved securely. Zoho sync is now configured — run Test connection to verify.', 'build4u-zoho-leads' );
	}

	/**
	 * Split a full name into first / last parts for Zoho First_Name/Last_Name.
	 * A one-word name goes entirely to Last_Name (Zoho requires Last_Name).
	 *
	 * @param string $full_name Full name.
	 * @return array{first:string,last:string}
	 */
	public static function split_name( $full_name ) {
		$parts = preg_split( '/\s+/', trim( (string) $full_name ) );
		if ( ! is_array( $parts ) || 0 === count( $parts ) ) {
			return array( 'first' => '', 'last' => trim( (string) $full_name ) );
		}
		$parts = array_values( array_filter( $parts, 'strlen' ) );
		if ( 1 === count( $parts ) ) {
			return array( 'first' => '', 'last' => $parts[0] );
		}
		$first = $parts[0];
		array_shift( $parts );
		return array( 'first' => $first, 'last' => implode( ' ', $parts ) );
	}

	/**
	 * Truncate a value to a safe length for a Zoho single-line / text field.
	 *
	 * @param string $value Value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private static function limit_text( $value, $limit ) {
		$value = (string) $value;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $limit );
		}
		return substr( $value, 0, $limit );
	}

	/**
	 * Build the Zoho record payload from a stored lead using admin mappings.
	 *
	 * @param array $lead Normalised lead (see B4LZ_Leads::get_lead()).
	 * @return array Zoho record (API name => value).
	 */
	public static function build_record( $lead ) {
		$s          = B4LZ_Settings::get();
		$module     = B4LZ_Settings::module();
		$full_name  = isset( $lead['full_name'] ) ? (string) $lead['full_name'] : '';
		$company    = isset( $lead['company'] ) ? (string) $lead['company'] : '';
		$services   = isset( $lead['services'] ) && is_array( $lead['services'] ) ? $lead['services'] : array();
		$require    = isset( $lead['requirements'] ) ? (string) $lead['requirements'] : '';
		$services_t = implode( ', ', $services );
		$name       = self::split_name( $full_name );
		$record     = array();

		// Primary required name field (Last_Name for Leads/Contacts,
		// Account_Name for Accounts, Deal_Name for Deals).
		$primary_api = isset( $s['map_last_name'] ) ? (string) $s['map_last_name'] : '';
		if ( '' !== $primary_api ) {
			if ( 'Accounts' === $module ) {
				$primary_value = '' !== $company ? $company : $full_name;
			} elseif ( 'Deals' === $module ) {
				$primary_value = '' !== $company ? $company . ' — ' . $full_name : $full_name;
			} else {
				$primary_value = '' !== $name['last'] ? $name['last'] : $full_name;
			}
			$record[ $primary_api ] = self::limit_text( $primary_value, 255 );
		}

		// First name (Leads/Contacts presets). Never duplicate the primary API key.
		if ( ! empty( $s['map_first_name'] ) && $s['map_first_name'] !== $primary_api && '' !== $name['first'] ) {
			$record[ $s['map_first_name'] ] = self::limit_text( $name['first'], 100 );
		}

		if ( ! empty( $s['map_phone'] ) && ! empty( $lead['phone'] ) ) {
			$record[ $s['map_phone'] ] = self::limit_text( (string) $lead['phone'], 50 );
		}
		if ( ! empty( $s['map_email'] ) && ! empty( $lead['email'] ) ) {
			$record[ $s['map_email'] ] = self::limit_text( (string) $lead['email'], 255 );
		}
		if ( ! empty( $s['map_company'] ) && '' !== $company && $s['map_company'] !== $primary_api ) {
			$record[ $s['map_company'] ] = self::limit_text( $company, 255 );
		}

		// Services + requirements. Guarantee neither is lost:
		//  - services mapped to their own field → services there, requirements to its field;
		//  - services unmapped → appended to the requirements/description text;
		//  - both unmapped on a standard module → combined text into Description.
		$services_api = ! empty( $s['map_services'] ) ? (string) $s['map_services'] : '';
		$require_api  = ! empty( $s['map_requirements'] ) ? (string) $s['map_requirements'] : '';
		$summary_parts = array();
		if ( '' !== $services_t ) {
			$summary_parts[] = 'Interested in: ' . $services_t;
		}
		if ( '' !== trim( $require ) ) {
			$summary_parts[] = trim( $require );
		}
		if ( ! empty( $lead['source_url'] ) && ! empty( $s['map_source_url'] ) && $s['map_source_url'] !== $services_api && $s['map_source_url'] !== $require_api ) {
			$record[ $s['map_source_url'] ] = self::limit_text( (string) $lead['source_url'], 255 );
		}
		if ( 'Custom' !== $s['zoho_module'] && empty( $s['map_source_url'] ) && ! empty( $lead['source_url'] ) ) {
			// Only append the source page when it is not stored in its own field,
			// and only on standard modules with a Description field.
			$summary_parts[] = 'Source: ' . (string) $lead['source_url'];
		}

		$summary = implode( "\n\n", $summary_parts );
		if ( '' !== $services_api ) {
			if ( $require_api === $services_api ) {
				// Both form fields mapped to the same Zoho field: send the combined summary once.
				if ( '' !== $summary ) {
					$record[ $services_api ] = self::limit_text( $summary, 2000 );
				}
			} else {
				$value = $services_t;
				if ( '' === $require_api && '' !== trim( $require ) ) {
					$value = trim( $value . "\n" . trim( $require ) );
				}
				if ( '' !== $value ) {
					$record[ $services_api ] = self::limit_text( $value, 2000 );
				}
			}
		}
		if ( '' !== $require_api && $require_api !== $services_api ) {
			$value = trim( $require );
			if ( '' === $services_api && '' !== $summary ) {
				$value = trim( $summary );
			}
			if ( '' !== $value ) {
				$record[ $require_api ] = self::limit_text( $value, 2000 );
			}
		}
		if ( '' === $services_api && '' === $require_api && '' !== $summary && in_array( $module, array( 'Leads', 'Contacts', 'Accounts', 'Deals' ), true ) ) {
			$record['Description'] = self::limit_text( $summary, 2000 );
		}

		// Optional static picklist-style fields (sent only when fully configured).
		if ( ! empty( $s['lead_source_api'] ) && '' !== trim( (string) $s['lead_source_value'] ) && ! isset( $record[ $s['lead_source_api'] ] ) ) {
			$record[ $s['lead_source_api'] ] = self::limit_text( trim( (string) $s['lead_source_value'] ), 255 );
		}
		if ( ! empty( $s['lead_status_api'] ) && '' !== trim( (string) $s['lead_status_value'] ) && ! isset( $record[ $s['lead_status_api'] ] ) ) {
			$record[ $s['lead_status_api'] ] = self::limit_text( trim( (string) $s['lead_status_value'] ), 255 );
		}

		// Admin-defined extra static fields: Api_Name|value per line.
		if ( ! empty( $s['extra_fields'] ) ) {
			foreach ( explode( "\n", (string) $s['extra_fields'] ) as $line ) {
				$parts = explode( '|', trim( $line ), 2 );
				if ( 2 !== count( $parts ) ) {
					continue;
				}
				$api = B4LZ_Settings::sanitize_api_name( $parts[0] );
				$val = trim( $parts[1] );
				if ( '' !== $api && '' !== $val && ! isset( $record[ $api ] ) ) {
					$record[ $api ] = self::limit_text( $val, 255 );
				}
			}
		}

		// Drop empty values so Zoho placeholders never send blank mandatory-style keys.
		return array_filter( $record, static function ( $value ) {
			return '' !== $value && null !== $value;
		} );
	}

	/**
	 * Create one record in Zoho. Retries once with a forced token refresh on 401.
	 *
	 * @param array $record Zoho record payload.
	 * @return string|WP_Error Zoho record ID or error.
	 */
	private static function create_record( $record ) {
		$module = B4LZ_Settings::module();
		$url    = B4LZ_Settings::api_domain() . '/crm/v8/' . rawurlencode( $module );
		$body   = wp_json_encode( array( 'data' => array( $record ) ) );
		if ( false === $body ) {
			return new WP_Error( 'b4lz_zoho_encode', __( 'Could not prepare the Zoho request.', 'build4u-zoho-leads' ) );
		}

		$token = self::get_access_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$response = wp_remote_post(
				$url,
				array(
					'timeout'   => 25,
					'sslverify' => true,
					'headers'   => array(
						'Authorization' => 'Zoho-oauthtoken ' . $token,
						'Content-Type'  => 'application/json',
					),
					'body'      => $body,
				)
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'b4lz_zoho_http', self::safe_message( $response->get_error_message() ) );
			}
			$code     = wp_remote_retrieve_response_code( $response );
			$decoded  = json_decode( wp_remote_retrieve_body( $response ), true );
			$first    = ( is_array( $decoded ) && isset( $decoded['data'][0] ) && is_array( $decoded['data'][0] ) ) ? $decoded['data'][0] : array();
			$zoho_code = isset( $first['code'] ) ? (string) $first['code'] : '';

			if ( 401 === $code || 'INVALID_TOKEN' === $zoho_code || 'INVALID_OAUTHTOKEN' === $zoho_code ) {
				delete_transient( self::TOKEN_TRANSIENT );
				if ( 0 === $attempt && self::has_refresh_credentials() ) {
					$fresh = self::get_access_token( true );
					if ( is_wp_error( $fresh ) ) {
						return $fresh;
					}
					$token = $fresh;
					continue;
				}
				return new WP_Error( 'b4lz_zoho_401', __( 'Zoho rejected the access token (401). Check the data centre and Refresh Token, then resend the lead.', 'build4u-zoho-leads' ) );
			}

			if ( 200 === $code || 201 === $code ) {
				if ( 'SUCCESS' === $zoho_code ) {
					$details_id = isset( $first['details']['id'] ) ? (string) $first['details']['id'] : '';
					return '' !== $details_id ? $details_id : 'created';
				}
				$detail = '';
				if ( ! empty( $first['message'] ) ) {
					$detail = (string) $first['message'];
				}
				if ( ! empty( $first['details'] ) && is_array( $first['details'] ) ) {
					foreach ( array( 'api_name', 'json_path' ) as $k ) {
						if ( ! empty( $first['details'][ $k ] ) ) {
							$detail .= ' (' . $k . ': ' . (string) $first['details'][ $k ] . ')';
						}
					}
				}
				$label = '' !== $zoho_code ? $zoho_code : 'UNKNOWN_ERROR';
				return new WP_Error( 'b4lz_zoho_rejected', self::safe_message( $label . ': ' . $detail, 400 ) );
			}

			$detail = '';
			if ( is_array( $decoded ) && ! empty( $decoded['message'] ) ) {
				$detail = (string) $decoded['message'];
			}
			if ( '' === $detail ) {
				$detail = wp_remote_retrieve_response_message( $response );
			}
			return new WP_Error( 'b4lz_zoho_http_' . $code, self::safe_message( trim( $code . ' ' . $detail ), 300 ) );
		}
		return new WP_Error( 'b4lz_zoho_failed', __( 'Zoho sync failed. The lead is saved in WordPress and will retry automatically.', 'build4u-zoho-leads' ) );
	}

	/**
	 * Sync one stored lead to Zoho, updating its meta. Never throws.
	 *
	 * @param int  $post_id Lead post ID.
	 * @param bool $force   Sync even if already marked synced.
	 * @return bool True when Zoho has the record.
	 */
	public static function sync_lead( $post_id, $force = false ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}
		$lead = B4LZ_Leads::get_lead( $post_id );
		if ( ! $lead ) {
			return false;
		}
		if ( ! $force && 'synced' === $lead['zoho_status'] && '' !== $lead['zoho_id'] ) {
			return true;
		}
		try {
			$attempts = (int) $lead['zoho_attempts'] + 1;
			update_post_meta( $post_id, '_b4lz_zoho_attempts', $attempts );

			if ( empty( B4LZ_Settings::get( 'zoho_enabled' ) ) ) {
				update_post_meta( $post_id, '_b4lz_zoho_status', 'disabled' );
				update_post_meta( $post_id, '_b4lz_zoho_error', __( 'Zoho sync is disabled in plugin settings.', 'build4u-zoho-leads' ) );
				return false;
			}
			$record = self::build_record( $lead );
			if ( empty( $record ) ) {
				update_post_meta( $post_id, '_b4lz_zoho_status', 'failed' );
				update_post_meta( $post_id, '_b4lz_zoho_error', __( 'No Zoho fields are mapped. Configure the field mapping in plugin settings.', 'build4u-zoho-leads' ) );
				return false;
			}
			$result = self::create_record( $record );
			if ( is_wp_error( $result ) ) {
				update_post_meta( $post_id, '_b4lz_zoho_status', 'failed' );
				update_post_meta( $post_id, '_b4lz_zoho_error', substr( self::safe_message( $result->get_error_message(), 500 ), 0, 500 ) );
				return false;
			}
			update_post_meta( $post_id, '_b4lz_zoho_status', 'synced' );
			update_post_meta( $post_id, '_b4lz_zoho_id', (string) $result );
			update_post_meta( $post_id, '_b4lz_zoho_synced_at', current_time( 'mysql' ) );
			update_post_meta( $post_id, '_b4lz_zoho_module', B4LZ_Settings::module() );
			update_post_meta( $post_id, '_b4lz_zoho_error', '' );
			return true;
		} catch ( Throwable $e ) {
			// A Zoho problem must never break the form submission or wp-admin.
			update_post_meta( $post_id, '_b4lz_zoho_status', 'failed' );
			update_post_meta( $post_id, '_b4lz_zoho_error', substr( self::safe_message( $e->getMessage(), 500 ), 0, 500 ) );
			return false;
		}
	}

	/**
	 * Test the connection with a harmless list read on the target module.
	 *
	 * @return string|WP_Error Generic success message or error (no secrets, no record data).
	 */
	public static function test_connection() {
		if ( empty( B4LZ_Settings::get( 'zoho_enabled' ) ) ) {
			return new WP_Error( 'b4lz_zoho_disabled', __( 'Zoho sync is disabled. Enable it above, save, and test again.', 'build4u-zoho-leads' ) );
		}
		$token = self::get_access_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$module = B4LZ_Settings::module();
		$url    = B4LZ_Settings::api_domain() . '/crm/v8/' . rawurlencode( $module ) . '?page=1&per_page=1';
		$response = null;
		$code     = 0;
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 20,
					'sslverify' => true,
					'headers'   => array( 'Authorization' => 'Zoho-oauthtoken ' . $token ),
				)
			);
			if ( is_wp_error( $response ) ) {
				if ( 0 === $attempt && self::has_refresh_credentials() ) {
					delete_transient( self::TOKEN_TRANSIENT );
					$fresh = self::get_access_token( true );
					if ( ! is_wp_error( $fresh ) ) {
						$token = $fresh;
						continue;
					}
					return $fresh;
				}
				return new WP_Error( 'b4lz_zoho_test_http', self::safe_message( $response->get_error_message() ) );
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( 401 === $code && 0 === $attempt && self::has_refresh_credentials() ) {
				// Expired cached token: refresh once and retry the read.
				delete_transient( self::TOKEN_TRANSIENT );
				$fresh = self::get_access_token( true );
				if ( ! is_wp_error( $fresh ) ) {
					$token = $fresh;
					continue;
				}
				return $fresh;
			}
			break;
		}
		if ( 401 === $code ) {
			delete_transient( self::TOKEN_TRANSIENT );
			return new WP_Error( 'b4lz_zoho_test_401', __( 'Zoho rejected the token (401). Check the data centre matches your Client/Refresh Token, then test again.', 'build4u-zoho-leads' ) );
		}
		if ( 200 === $code ) {
			return sprintf(
				/* translators: %s module API name. */
				__( 'Connected to Zoho CRM. The %s module responded successfully.', 'build4u-zoho-leads' ),
				$module
			);
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$detail  = ( is_array( $decoded ) && ! empty( $decoded['message'] ) ) ? (string) $decoded['message'] : wp_remote_retrieve_response_message( $response );
		return new WP_Error( 'b4lz_zoho_test_failed', self::safe_message( trim( $code . ' ' . $detail ), 300 ) );
	}

	/**
	 * Fetch field API names for a module (powers the mapping suggestions).
	 * Requires the ZohoCRM.settings.fields.READ scope.
	 *
	 * @param string $module Module API name.
	 * @return array|WP_Error List of {api_name,label,mandatory} or error.
	 */
	public static function fetch_fields( $module ) {
		$module = B4LZ_Settings::sanitize_api_name( $module );
		if ( '' === $module ) {
			return new WP_Error( 'b4lz_no_module', __( 'Select a valid Zoho module first.', 'build4u-zoho-leads' ) );
		}
		$token = self::get_access_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$url      = B4LZ_Settings::api_domain() . '/crm/v8/settings/fields?module=' . rawurlencode( $module );
		$response = null;
		$code     = 0;

		// Field metadata uses the same token cache as record creation. If a
		// cached token has just expired, refresh once and retry the read.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 25,
					'sslverify' => true,
					'headers'   => array( 'Authorization' => 'Zoho-oauthtoken ' . $token ),
				)
			);
			if ( is_wp_error( $response ) ) {
				if ( 0 === $attempt && self::has_refresh_credentials() ) {
					delete_transient( self::TOKEN_TRANSIENT );
					$fresh = self::get_access_token( true );
					if ( ! is_wp_error( $fresh ) ) {
						$token = $fresh;
						continue;
					}
					return $fresh;
				}
				return new WP_Error( 'b4lz_fields_http', self::safe_message( $response->get_error_message() ) );
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( 401 === $code && 0 === $attempt && self::has_refresh_credentials() ) {
				delete_transient( self::TOKEN_TRANSIENT );
				$fresh = self::get_access_token( true );
				if ( ! is_wp_error( $fresh ) ) {
					$token = $fresh;
					continue;
				}
				return $fresh;
			}
			break;
		}

		if ( 401 === $code ) {
			delete_transient( self::TOKEN_TRANSIENT );
			return new WP_Error( 'b4lz_fields_401', __( 'Zoho rejected the token for field metadata (401). Ensure your Zoho application scope includes ZohoCRM.settings.fields.READ and the data centre matches.', 'build4u-zoho-leads' ) );
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $decoded ) || ! isset( $decoded['fields'] ) || ! is_array( $decoded['fields'] ) ) {
			$detail = ( is_array( $decoded ) && ! empty( $decoded['message'] ) ) ? (string) $decoded['message'] : wp_remote_retrieve_response_message( $response );
			return new WP_Error( 'b4lz_fields_failed', self::safe_message( trim( $code . ' ' . $detail ), 300 ) );
		}
		$out = array();
		foreach ( $decoded['fields'] as $field ) {
			if ( ! is_array( $field ) || empty( $field['api_name'] ) ) {
				continue;
			}
			$api_name = B4LZ_Settings::sanitize_api_name( (string) $field['api_name'] );
			if ( '' === $api_name ) {
				continue;
			}
			$out[] = array(
				'api_name'  => $api_name,
				'label'     => isset( $field['field_label'] ) ? self::safe_message( (string) $field['field_label'], 80 ) : $api_name,
				'mandatory' => ! empty( $field['system_mandatory'] ) || ! empty( $field['required'] ),
			);
			if ( count( $out ) >= 250 ) {
				break;
			}
		}
		return $out;
	}
}

endif;
