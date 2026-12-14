<?php
/**
 * Google authentication.
 *
 * Two ways to connect, both read-only (analytics.readonly scope):
 *
 *  1. OAuth: an admin signs in with the Google account that can see the
 *     properties. A refresh token is stored encrypted.
 *  2. Service account: paste a JSON key and add the service account's email
 *     as a Viewer on each GA4 property. Best for agencies, because access
 *     does not depend on one person's Google login.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALTMSA_SCOPE', 'https://www.googleapis.com/auth/analytics.readonly' );
define( 'ALTMSA_SCOPE_GSC', 'https://www.googleapis.com/auth/webmasters.readonly' );

/**
 * Every permission the plugin asks Google for, space separated.
 * Analytics is required; Search Console is optional (users can untick it).
 *
 * @param bool $with_identity Add "openid email" so we can show who is connected.
 * @return string
 */
function altmsa_scope_string( $with_identity = true ) {
	return ALTMSA_SCOPE . ' ' . ALTMSA_SCOPE_GSC . ( $with_identity ? ' openid email' : '' );
}

/**
 * Did the connected account grant Search Console access?
 *
 * Service accounts always request it (access then depends on the property's
 * Search Console users). OAuth connections record what Google granted; older
 * connections made before Search Console support return false.
 *
 * @return bool
 */
function altmsa_has_gsc_scope() {
	if ( altmsa_is_demo() ) {
		return true;
	}
	$mode = altmsa_get_setting( 'auth_mode' );
	if ( 'service' === $mode ) {
		return true;
	}
	$tokens = get_option( 'altmsa_oauth_tokens', array() );
	return is_array( $tokens ) && false !== strpos( (string) ( $tokens['scopes'] ?? '' ), ALTMSA_SCOPE_GSC );
}
define( 'ALTMSA_TOKEN_URL', 'https://oauth2.googleapis.com/token' );

/**
 * The exact redirect URI to register in Google Cloud.
 *
 * @return string
 */
function altmsa_oauth_redirect_uri() {
	return admin_url( 'admin-post.php?action=altmsa_oauth' );
}

/**
 * Is a usable connection configured (ignoring demo mode)?
 *
 * @return bool
 */
function altmsa_is_connected() {
	$mode = altmsa_get_setting( 'auth_mode' );

	if ( 'oauth' === $mode || 'connect' === $mode ) {
		$tokens = get_option( 'altmsa_oauth_tokens', array() );
		return ! empty( $tokens['refresh'] ) && '' !== altmsa_decrypt( $tokens['refresh'] );
	}
	if ( 'service' === $mode ) {
		return null !== altmsa_service_account();
	}
	return false;
}

/**
 * Who the connection belongs to, for display.
 *
 * @return string
 */
function altmsa_connection_label() {
	$mode = altmsa_get_setting( 'auth_mode' );
	if ( 'oauth' === $mode || 'connect' === $mode ) {
		$tokens = get_option( 'altmsa_oauth_tokens', array() );
		return isset( $tokens['email'] ) ? (string) $tokens['email'] : '';
	}
	if ( 'service' === $mode ) {
		$sa = altmsa_service_account();
		return $sa ? $sa['client_email'] : '';
	}
	return '';
}

/**
 * Parsed service-account key, or null.
 *
 * @return array|null
 */
function altmsa_service_account() {
	$json = altmsa_decrypt( altmsa_get_setting( 'service_json', '' ) );
	if ( '' === $json ) {
		return null;
	}
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
		return null;
	}
	if ( empty( $data['token_uri'] ) ) {
		$data['token_uri'] = ALTMSA_TOKEN_URL;
	}
	return $data;
}

/**
 * Validate a pasted service-account JSON key.
 *
 * @param string $json Raw JSON.
 * @return true|WP_Error
 */
function altmsa_validate_service_json( $json ) {
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'altmsa_bad_json', __( 'That is not valid JSON. Paste the whole key file you downloaded from Google Cloud.', 'altima-multisite-analytics' ) );
	}
	if ( ( $data['type'] ?? '' ) !== 'service_account' || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
		return new WP_Error( 'altmsa_not_sa', __( 'This JSON is not a service-account key (it needs type "service_account", client_email and private_key).', 'altima-multisite-analytics' ) );
	}
	if ( ! function_exists( 'openssl_sign' ) || false === openssl_pkey_get_private( $data['private_key'] ) ) {
		return new WP_Error( 'altmsa_bad_key', __( 'The private key could not be read. Check that the OpenSSL PHP extension is enabled and the key was pasted unchanged.', 'altima-multisite-analytics' ) );
	}
	return true;
}

/**
 * Get a valid access token, refreshing when needed. Cached for its lifetime.
 *
 * @return string|WP_Error
 */
function altmsa_access_token() {
	$cached = get_transient( 'altmsa_access_token' );
	if ( is_array( $cached ) && ( $cached['mode'] ?? '' ) === altmsa_get_setting( 'auth_mode' ) && ! empty( $cached['token'] ) ) {
		return $cached['token'];
	}

	$mode = altmsa_get_setting( 'auth_mode' );
	if ( 'connect' === $mode ) {
		$result = altmsa_connect_refresh();
	} elseif ( 'oauth' === $mode ) {
		$result = altmsa_oauth_refresh();
	} elseif ( 'service' === $mode ) {
		$result = altmsa_service_account_token();
	} else {
		return new WP_Error( 'altmsa_not_connected', __( 'No Google connection is configured.', 'altima-multisite-analytics' ) );
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	set_transient(
		'altmsa_access_token',
		array(
			'mode'  => $mode,
			'token' => $result['access_token'],
		),
		max( 60, (int) $result['expires_in'] - 120 )
	);

	return $result['access_token'];
}

/**
 * Forget the cached access token.
 */
function altmsa_forget_access_token() {
	delete_transient( 'altmsa_access_token' );
}

/**
 * POST to Google's token endpoint.
 *
 * @param string $url  Token URL.
 * @param array  $body Form fields.
 * @return array|WP_Error Decoded response with access_token and expires_in.
 */
function altmsa_token_request( $url, $body ) {
	$res = wp_remote_post(
		$url,
		array(
			'timeout' => 20,
			'body'    => $body,
		)
	);

	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
		$msg = is_array( $data ) ? ( $data['error_description'] ?? ( $data['error'] ?? '' ) ) : '';
		return new WP_Error(
			'altmsa_token_failed',
			/* translators: %s: Google error message. */
			sprintf( __( 'Google refused the sign-in: %s', 'altima-multisite-analytics' ), $msg ? $msg : wp_remote_retrieve_response_code( $res ) )
		);
	}

	$data['expires_in'] = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600;
	return $data;
}

/* -------------------------------------------------------------------------
 * OAuth
 * ---------------------------------------------------------------------- */

/**
 * URL that starts the Google consent screen.
 *
 * @return string
 */
function altmsa_oauth_start_url() {
	return wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_oauth_start' ), 'altmsa_oauth_start' );
}

/**
 * Redirect the admin to Google's consent screen.
 */
function altmsa_handle_oauth_start() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'altima-multisite-analytics' ), 403 );
	}
	check_admin_referer( 'altmsa_oauth_start' );

	$client_id = trim( (string) altmsa_get_setting( 'client_id' ) );
	if ( '' === $client_id ) {
		altmsa_settings_redirect( 'error', __( 'Enter your OAuth client ID and secret first, then click Connect.', 'altima-multisite-analytics' ) );
	}

	// Random code plus a WordPress nonce, checked when Google sends the user back.
	$state = wp_generate_password( 32, false ) . '.' . wp_create_nonce( 'altmsa_oauth_callback' );
	set_transient( 'altmsa_oauth_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );

	$url = add_query_arg(
		array(
			'client_id'              => rawurlencode( $client_id ),
			'redirect_uri'           => rawurlencode( altmsa_oauth_redirect_uri() ),
			'response_type'          => 'code',
			'scope'                  => rawurlencode( altmsa_scope_string() ),
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
			'state'                  => $state,
		),
		'https://accounts.google.com/o/oauth2/v2/auth'
	);

	wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Google's fixed consent URL.
	exit;
}
add_action( 'admin_post_altmsa_oauth_start', 'altmsa_handle_oauth_start' );

/**
 * Google sends the admin back here with ?code=…&state=….
 */
function altmsa_handle_oauth_callback() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'altima-multisite-analytics' ), 403 );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state carries a nonce, verified below with wp_verify_nonce().
	$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
	$code     = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
	$g_error  = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
	// phpcs:enable

	$expected = get_transient( 'altmsa_oauth_state_' . get_current_user_id() );
	delete_transient( 'altmsa_oauth_state_' . get_current_user_id() );

	if ( $g_error ) {
		/* translators: %s: error code from Google. */
		altmsa_settings_redirect( 'error', sprintf( __( 'Google did not connect: %s', 'altima-multisite-analytics' ), $g_error ) );
	}
	$state_nonce = (string) substr( (string) strrchr( $state, '.' ), 1 );
	if ( ! $expected || ! hash_equals( (string) $expected, $state ) || ! wp_verify_nonce( $state_nonce, 'altmsa_oauth_callback' ) || '' === $code ) {
		altmsa_settings_redirect( 'error', __( 'The sign-in link expired or was not started from this site. Please click Connect again.', 'altima-multisite-analytics' ) );
	}

	$data = altmsa_token_request(
		ALTMSA_TOKEN_URL,
		array(
			'code'          => $code,
			'client_id'     => trim( (string) altmsa_get_setting( 'client_id' ) ),
			'client_secret' => altmsa_decrypt( altmsa_get_setting( 'client_secret' ) ),
			'redirect_uri'  => altmsa_oauth_redirect_uri(),
			'grant_type'    => 'authorization_code',
		)
	);

	if ( is_wp_error( $data ) ) {
		altmsa_settings_redirect( 'error', $data->get_error_message() );
	}
	if ( empty( $data['refresh_token'] ) ) {
		altmsa_settings_redirect( 'error', __( 'Google did not return a refresh token. Remove this app from your Google account permissions and connect again.', 'altima-multisite-analytics' ) );
	}

	$email = '';
	if ( ! empty( $data['id_token'] ) ) {
		$parts = explode( '.', $data['id_token'] );
		if ( isset( $parts[1] ) ) {
			$claims = json_decode( altmsa_base64url_decode( $parts[1] ), true );
			$email  = is_array( $claims ) && ! empty( $claims['email'] ) ? sanitize_email( $claims['email'] ) : '';
		}
	}

	update_option(
		'altmsa_oauth_tokens',
		array(
			'refresh'   => altmsa_encrypt( $data['refresh_token'] ),
			'email'     => $email,
			'connected' => time(),
			'scopes'    => (string) ( $data['scope'] ?? '' ),
		),
		false
	);

	set_transient(
		'altmsa_access_token',
		array(
			'mode'  => 'oauth',
			'token' => $data['access_token'],
		),
		max( 60, (int) $data['expires_in'] - 120 )
	);

	$synced = altmsa_sync_properties();
	if ( is_wp_error( $synced ) ) {
		altmsa_settings_redirect( 'error', __( 'Connected, but the property list could not be loaded: ', 'altima-multisite-analytics' ) . $synced->get_error_message() );
	}

	wp_safe_redirect( admin_url( 'admin.php?page=altmsa-sites&altmsa_notice=connected' ) );
	exit;
}
add_action( 'admin_post_altmsa_oauth', 'altmsa_handle_oauth_callback' );

/**
 * Exchange the stored refresh token for an access token.
 *
 * @return array|WP_Error
 */
function altmsa_oauth_refresh() {
	$tokens  = get_option( 'altmsa_oauth_tokens', array() );
	$refresh = isset( $tokens['refresh'] ) ? altmsa_decrypt( $tokens['refresh'] ) : '';

	if ( '' === $refresh ) {
		return new WP_Error( 'altmsa_not_connected', __( 'Google is not connected. Go to Analytics → Settings and click Connect.', 'altima-multisite-analytics' ) );
	}

	return altmsa_token_request(
		ALTMSA_TOKEN_URL,
		array(
			'refresh_token' => $refresh,
			'client_id'     => trim( (string) altmsa_get_setting( 'client_id' ) ),
			'client_secret' => altmsa_decrypt( altmsa_get_setting( 'client_secret' ) ),
			'grant_type'    => 'refresh_token',
		)
	);
}

/**
 * Disconnect: revoke at Google (best effort) and forget the tokens.
 */
function altmsa_oauth_disconnect() {
	$tokens  = get_option( 'altmsa_oauth_tokens', array() );
	$refresh = isset( $tokens['refresh'] ) ? altmsa_decrypt( $tokens['refresh'] ) : '';

	altmsa_revoke_token( $refresh );

	delete_option( 'altmsa_oauth_tokens' );
	altmsa_forget_access_token();
}

/* -------------------------------------------------------------------------
 * Service account (signed JWT)
 * ---------------------------------------------------------------------- */

/**
 * Base64url encode.
 *
 * @param string $data Raw.
 * @return string
 */
function altmsa_base64url_encode( $data ) {
	return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
}

/**
 * Base64url decode.
 *
 * @param string $data Encoded.
 * @return string
 */
function altmsa_base64url_decode( $data ) {
	$data = strtr( $data, '-_', '+/' );
	$pad  = strlen( $data ) % 4;
	if ( $pad ) {
		$data .= str_repeat( '=', 4 - $pad );
	}
	return (string) base64_decode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
}

/**
 * Sign a JWT with the service account key and trade it for an access token.
 *
 * @return array|WP_Error
 */
function altmsa_service_account_token() {
	$sa = altmsa_service_account();
	if ( ! $sa ) {
		return new WP_Error( 'altmsa_not_connected', __( 'No service-account key is saved.', 'altima-multisite-analytics' ) );
	}
	if ( ! function_exists( 'openssl_sign' ) ) {
		return new WP_Error( 'altmsa_no_openssl', __( 'The OpenSSL PHP extension is required for service-account sign-in.', 'altima-multisite-analytics' ) );
	}

	$now    = time();
	$header = altmsa_base64url_encode( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
	$claims = altmsa_base64url_encode(
		wp_json_encode(
			array(
				'iss'   => $sa['client_email'],
				'scope' => altmsa_scope_string( false ),
				'aud'   => $sa['token_uri'],
				'iat'   => $now,
				'exp'   => $now + 3600,
			)
		)
	);

	$signature = '';
	$key       = openssl_pkey_get_private( $sa['private_key'] );
	if ( false === $key || ! openssl_sign( $header . '.' . $claims, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
		return new WP_Error( 'altmsa_sign_failed', __( 'Could not sign the request with the service-account key.', 'altima-multisite-analytics' ) );
	}

	return altmsa_token_request(
		$sa['token_uri'],
		array(
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion'  => $header . '.' . $claims . '.' . altmsa_base64url_encode( $signature ),
		)
	);
}
