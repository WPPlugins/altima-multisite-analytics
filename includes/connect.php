<?php
/**
 * One-click "Sign in with Google" for every WordPress site, through the
 * Altima Web connection service (connect.altimaweb.com: a small service that
 * relays the Google sign-in and refreshes access tokens; it stores no data).
 *
 * The site never needs a Google Cloud project: it holds only a refresh token
 * (encrypted), and asks the connection service for short-lived access tokens.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every address the connection service answers at, in order of preference.
 *
 * The main service runs on its own (connect.altimaweb.com, a Cloudflare
 * Worker) so it does not depend on any WordPress site; the copy built into
 * this plugin on altimaweb.com is the backup. Both use the same Google app,
 * so a connection made through one keeps working through the other.
 *
 * Override in wp-config.php with ALTMSA_CONNECT_URL (one address, for example a
 * staging copy), or with the altmsa_connect_urls / altmsa_connect_url filters.
 *
 * @return string[] Each ends with a slash.
 */
function altmsa_connect_urls() {
	$urls = defined( 'ALTMSA_CONNECT_URL' ) && ALTMSA_CONNECT_URL
		? array( (string) ALTMSA_CONNECT_URL )
		: array( 'https://connect.altimaweb.com/', 'https://altimaweb.com/wp-json/msa-broker/v1/' );
	$urls = (array) apply_filters( 'altmsa_connect_urls', $urls );
	$urls = array_values( array_unique( array_filter( array_map( 'trailingslashit', array_map( 'strval', $urls ) ) ) ) );
	return $urls ? $urls : array( 'https://connect.altimaweb.com/' );
}

/**
 * The address to use right now: the last one that answered, else the first.
 *
 * @return string Always ends with a slash.
 */
function altmsa_connect_url() {
	$urls = altmsa_connect_urls();
	$last = (string) get_option( 'altmsa_connect_base', '' );
	$url  = in_array( $last, $urls, true ) ? $last : $urls[0];
	return trailingslashit( (string) apply_filters( 'altmsa_connect_url', $url ) );
}

/**
 * Addresses to try, the preferred one first.
 *
 * @return string[]
 */
function altmsa_connect_try_order() {
	return array_values( array_unique( array_merge( array( altmsa_connect_url() ), altmsa_connect_urls() ) ) );
}

/**
 * Remember which address answered, so the next call goes there first.
 *
 * @param string $base Address.
 */
function altmsa_connect_remember( $base ) {
	if ( get_option( 'altmsa_connect_base', '' ) !== $base ) {
		update_option( 'altmsa_connect_base', $base, false );
	}
}

/**
 * Where the connection service sends the admin back to.
 *
 * @return string
 */
function altmsa_connect_return_url() {
	// Carries a nonce so the return request can be verified like any admin action.
	return add_query_arg( '_wpnonce', wp_create_nonce( 'altmsa_connect_return' ), admin_url( 'admin-post.php?action=altmsa_connect_return' ) );
}

/**
 * Start link for the Settings button.
 *
 * @return string
 */
function altmsa_connect_start_url() {
	return wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_connect_start' ), 'altmsa_connect_start' );
}

/**
 * Check the connection service is answering before sending anyone to it.
 * A good answer is remembered for 10 minutes.
 *
 * Tries each address in turn and returns the first that answers.
 *
 * @return string|WP_Error Address of a working service.
 */
function altmsa_connect_service_ready() {
	$cached = (string) get_transient( 'altmsa_connect_ready' );
	if ( '' !== $cached && in_array( $cached, altmsa_connect_urls(), true ) ) {
		return $cached;
	}

	$why = array();
	foreach ( altmsa_connect_try_order() as $base ) {
		$res  = wp_remote_get( $base . 'status', array( 'timeout' => 8 ) );
		$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );

		if ( is_array( $data ) && 'msa-broker' === ( $data['service'] ?? '' ) && ! empty( $data['ok'] ) ) {
			set_transient( 'altmsa_connect_ready', $base, 10 * MINUTE_IN_SECONDS );
			altmsa_connect_remember( $base );
			return $base;
		}
		$why[] = wp_parse_url( $base, PHP_URL_HOST ) . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) );
	}

	return new WP_Error(
		'altmsa_connect_unavailable',
		__( 'Sign in with Google is not available right now: the Altima Web sign-in service is not responding. Nothing was changed. Please try again later, or use "Other ways to connect" below.', 'altima-multisite-analytics' ) . ' (' . implode( '; ', $why ) . ')'
	);
}

/**
 * Remember a sign-in that is in progress.
 *
 * Each sign-in is stored under its own state code in the user's meta (not a
 * transient), so: a second click, a link prefetch or another tab can never
 * overwrite it, and hosts whose object cache drops transients still work.
 *
 * @param string $state    State code sent through Google.
 * @param string $verifier PKCE secret for this sign-in.
 * @param string $base     Address of the service handling this sign-in.
 */
function altmsa_connect_pending_add( $state, $verifier, $base = '' ) {
	$user = get_current_user_id();
	$list = get_user_meta( $user, 'altmsa_connect_pending', true );
	$list = is_array( $list ) ? $list : array();
	$now  = time();

	// Drop expired entries and keep at most the 5 newest.
	$list = array_filter(
		$list,
		static function ( $p ) use ( $now ) {
			return is_array( $p ) && (int) ( $p['expires'] ?? 0 ) > $now;
		}
	);
	$list = array_slice( $list, -4, null, true );

	$list[ $state ] = array(
		'verifier' => $verifier,
		'base'     => $base,
		'expires'  => $now + HOUR_IN_SECONDS,
	);
	update_user_meta( $user, 'altmsa_connect_pending', $list );
}

/**
 * Take (and remove) the sign-in matching a returned state code.
 *
 * @param string $state State code returned through Google.
 * @return array|string Pending record, or a short reason code when not found.
 */
function altmsa_connect_pending_take( $state ) {
	$user = get_current_user_id();
	$list = get_user_meta( $user, 'altmsa_connect_pending', true );
	$list = is_array( $list ) ? $list : array();

	if ( '' === $state ) {
		return 'no-state';
	}
	if ( ! $list ) {
		return 'none-saved';
	}
	if ( ! isset( $list[ $state ] ) ) {
		return 'no-match-' . count( $list );
	}

	$pending = $list[ $state ];
	unset( $list[ $state ] );
	update_user_meta( $user, 'altmsa_connect_pending', $list );

	if ( (int) ( $pending['expires'] ?? 0 ) < time() ) {
		return 'expired';
	}
	return $pending;
}

/**
 * Send the admin to the connection service.
 */
function altmsa_handle_connect_start() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'altima-multisite-analytics' ), 403 );
	}
	check_admin_referer( 'altmsa_connect_start' );

	$base = altmsa_connect_service_ready();
	if ( is_wp_error( $base ) ) {
		altmsa_settings_redirect( 'error', $base->get_error_message() );
	}

	$verifier = altmsa_base64url_encode( random_bytes( 48 ) );
	$state    = wp_generate_password( 32, false );

	altmsa_connect_pending_add( $state, $verifier, $base );

	$url = add_query_arg(
		array_map(
			'rawurlencode',
			array(
				'return'    => altmsa_connect_return_url(),
				'state'     => $state,
				'challenge' => altmsa_base64url_encode( hash( 'sha256', $verifier, true ) ),
				'name'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		),
		$base . 'start'
	);

	wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- the connection service is a fixed, configured host.
	exit;
}
add_action( 'admin_post_altmsa_connect_start', 'altmsa_handle_connect_start' );

/**
 * The admin comes back from the connection service.
 */
function altmsa_handle_connect_return() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'altima-multisite-analytics' ), 403 );
	}

	$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'altmsa_connect_return' ) ) {
		altmsa_settings_redirect( 'error', __( 'The sign-in link expired. Please click "Sign in with Google" again.', 'altima-multisite-analytics' ) );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above; the state token is checked below too.
	$state   = isset( $_GET['msa_state'] ) ? sanitize_text_field( wp_unslash( $_GET['msa_state'] ) ) : '';
	$handoff = isset( $_GET['msa_handoff'] ) ? sanitize_text_field( wp_unslash( $_GET['msa_handoff'] ) ) : '';
	$error   = isset( $_GET['msa_error'] ) ? sanitize_key( wp_unslash( $_GET['msa_error'] ) ) : '';
	// phpcs:enable

	$pending = altmsa_connect_pending_take( $state );

	if ( ! is_array( $pending ) ) {
		altmsa_settings_redirect( 'error', __( 'The sign-in expired or was started somewhere else. Please click "Sign in with Google" again.', 'altima-multisite-analytics' ) . ' (' . $pending . ')' );
	}

	if ( $error ) {
		$messages = array(
			'access_denied' => __( 'Sign-in was cancelled on the Google screen. Nothing was changed.', 'altima-multisite-analytics' ),
			'scope_denied'  => __( 'Google Analytics access was not ticked on the Google screen. Please sign in again and allow "See and download your Google Analytics data".', 'altima-multisite-analytics' ),
		);
		altmsa_settings_redirect( 'error', $messages[ $error ] ?? __( 'Google sign-in did not complete. Please try again.', 'altima-multisite-analytics' ) );
	}

	// The tokens are waiting at the service that handled this sign-in.
	$base = in_array( (string) ( $pending['base'] ?? '' ), altmsa_connect_urls(), true ) ? $pending['base'] : altmsa_connect_url();
	$res  = wp_remote_post(
		$base . 'exchange',
		array(
			'timeout' => 20,
			'body'    => array(
				'handoff'  => $handoff,
				'verifier' => $pending['verifier'],
			),
		)
	);
	$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );

	if ( ! is_array( $data ) || empty( $data['refresh_token'] ) || empty( $data['access_token'] ) ) {
		$why = is_wp_error( $res ) ? $res->get_error_message() : ( is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : '' );
		altmsa_settings_redirect( 'error', trim( __( 'Signed in, but this site could not collect the connection.', 'altima-multisite-analytics' ) . ' ' . $why ) );
	}

	$email = '';
	if ( ! empty( $data['id_token'] ) ) {
		$parts  = explode( '.', $data['id_token'] );
		$claims = isset( $parts[1] ) ? json_decode( altmsa_base64url_decode( $parts[1] ), true ) : null;
		$email  = is_array( $claims ) && ! empty( $claims['email'] ) ? sanitize_email( $claims['email'] ) : '';
	}

	// Replace any earlier connection.
	$old = get_option( 'altmsa_oauth_tokens', array() );
	if ( ! empty( $old['refresh'] ) ) {
		altmsa_revoke_token( altmsa_decrypt( $old['refresh'] ) );
	}

	update_option(
		'altmsa_oauth_tokens',
		array(
			'refresh'   => altmsa_encrypt( $data['refresh_token'] ),
			'email'     => $email,
			'connected' => time(),
			'via'       => 'connect',
			'scopes'    => (string) ( $data['scope'] ?? '' ),
		),
		false
	);
	altmsa_update_settings( array( 'auth_mode' => 'connect' ) );
	altmsa_flush_cache();

	set_transient(
		'altmsa_access_token',
		array(
			'mode'  => 'connect',
			'token' => $data['access_token'],
		),
		max( 60, (int) $data['expires_in'] - 120 )
	);

	$found = altmsa_sync_properties();
	if ( is_wp_error( $found ) ) {
		altmsa_settings_redirect( 'error', __( 'Connected, but the list of sites could not be loaded: ', 'altima-multisite-analytics' ) . $found->get_error_message() );
	}
	if ( 0 === $found ) {
		altmsa_settings_redirect( 'warning', __( 'Connected, but this Google account cannot see any Google Analytics 4 properties. Sign in with the account you use for Google Analytics, or ask the site owner to give it access.', 'altima-multisite-analytics' ) );
	}

	/* translators: 1: number of sites, 2: Google account email. */
	altmsa_settings_redirect( 'success', sprintf( _n( 'Connected as %2$s. %1$d site found — untick any you do not want on the dashboard.', 'Connected as %2$s. %1$d sites found — untick any you do not want on the dashboard.', $found, 'altima-multisite-analytics' ), $found, $email ? $email : __( 'your Google account', 'altima-multisite-analytics' ) ), 'altmsa-sites' );
}
add_action( 'admin_post_altmsa_connect_return', 'altmsa_handle_connect_return' );

/**
 * Fresh access token from the connection service.
 *
 * @return array|WP_Error { access_token, expires_in }
 */
function altmsa_connect_refresh() {
	$tokens  = get_option( 'altmsa_oauth_tokens', array() );
	$refresh = isset( $tokens['refresh'] ) ? altmsa_decrypt( $tokens['refresh'] ) : '';
	if ( '' === $refresh ) {
		return new WP_Error( 'altmsa_not_connected', __( 'Google is not connected. Go to Analytics → Settings and click "Sign in with Google".', 'altima-multisite-analytics' ) );
	}

	// Try each address: if one is down or missing, the next one takes over.
	$why = array();
	foreach ( altmsa_connect_try_order() as $base ) {
		$host = (string) wp_parse_url( $base, PHP_URL_HOST );
		$res  = wp_remote_post(
			$base . 'refresh',
			array(
				'timeout' => 15,
				'body'    => array( 'refresh_token' => $refresh ),
			)
		);
		if ( is_wp_error( $res ) ) {
			$why[] = $host . ': ' . $res->get_error_message();
			continue;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code >= 200 && $code < 300 && is_array( $data ) && ! empty( $data['access_token'] ) ) {
			altmsa_connect_remember( $base );
			return array(
				'access_token' => $data['access_token'],
				'expires_in'   => isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600,
			);
		}
		if ( 401 === $code ) {
			// Google itself refused the connection: another address would say the same.
			return new WP_Error( 'altmsa_connect_revoked', __( 'Google access was removed or has expired. Go to Analytics → Settings and click "Sign in with Google" again.', 'altima-multisite-analytics' ) );
		}
		$why[] = $host . ': HTTP ' . $code;
	}

	return new WP_Error(
		'altmsa_connect_down',
		__( 'The Altima Web sign-in service could not be reached, so fresh Google data cannot be loaded right now. Saved numbers are still shown; try again shortly.', 'altima-multisite-analytics' ) . ' (' . implode( '; ', $why ) . ')'
	);
}

/**
 * Revoke a token at Google (best effort). Needs no client secret.
 *
 * @param string $token Refresh or access token.
 */
function altmsa_revoke_token( $token ) {
	if ( '' === (string) $token ) {
		return;
	}
	wp_remote_post(
		'https://oauth2.googleapis.com/revoke',
		array(
			'timeout'  => 10,
			'blocking' => false,
			'body'     => array( 'token' => $token ),
		)
	);
}
