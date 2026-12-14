<?php
/**
 * Thin client for the Google Analytics Admin API (property discovery) and
 * Data API (reports). Requires both APIs enabled in the Google Cloud project.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALTMSA_ADMIN_API', 'https://analyticsadmin.googleapis.com/v1beta/' );
define( 'ALTMSA_DATA_API', 'https://analyticsdata.googleapis.com/v1beta/' );

/**
 * Call a Google API with the current access token. Retries once with a fresh
 * token on 401.
 *
 * @param string     $method GET or POST.
 * @param string     $url    Full URL.
 * @param array|null $body   JSON body for POST.
 * @param bool       $retry  Internal.
 * @return array|WP_Error Decoded JSON.
 */
function altmsa_google_request( $method, $url, $body = null, $retry = true, $timeout = 0 ) {
	$token = altmsa_access_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}

	$args = array(
		'method'  => $method,
		'timeout' => $timeout > 0 ? $timeout : altmsa_google_timeout(),
		'headers' => array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode( $body );
	}

	$res = wp_remote_request( $url, $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );

	if ( 401 === $code && $retry ) {
		altmsa_forget_access_token();
		return altmsa_google_request( $method, $url, $body, false, $timeout );
	}

	if ( $code < 200 || $code >= 300 ) {
		return altmsa_google_error( $code, $data );
	}

	return is_array( $data ) ? $data : array();
}

/**
 * Turn a Google error response into a WP_Error with advice a human can act on.
 *
 * @param int        $code HTTP status.
 * @param array|null $data Decoded body.
 * @return WP_Error
 */
function altmsa_google_error( $code, $data ) {
	$message = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
	$status  = is_array( $data ) && isset( $data['error']['status'] ) ? (string) $data['error']['status'] : '';

	if ( 403 === $code && false !== stripos( $message, 'has not been used' ) ) {
		$advice = __( 'Enable the "Google Analytics Data API" and "Google Analytics Admin API" in your Google Cloud project, wait a few minutes, then try again.', 'altima-multisite-analytics' );
	} elseif ( 403 === $code ) {
		$advice = 'service' === altmsa_get_setting( 'auth_mode' )
			? __( 'The service account cannot read this property. In Google Analytics go to Admin → Property access management and add the service-account email as a Viewer.', 'altima-multisite-analytics' )
			: __( 'The connected Google account cannot read this property.', 'altima-multisite-analytics' );
	} elseif ( 429 === $code || 'RESOURCE_EXHAUSTED' === $status ) {
		$advice = __( 'Google\'s hourly quota for this property is used up. Cached data will be shown; try again later or raise the cache time in Settings.', 'altima-multisite-analytics' );
	} else {
		$advice = '';
	}

	$text = trim( $advice . ( $message ? ' (' . $message . ')' : '' ) );
	if ( '' === $text ) {
		/* translators: %d: HTTP status code. */
		$text = sprintf( __( 'Google Analytics returned HTTP %d.', 'altima-multisite-analytics' ), $code );
	}

	return new WP_Error( 'altmsa_google_' . $code, $text, array( 'status' => $code ) );
}

/**
 * Every GA4 property the connection can see, grouped by account.
 *
 * @return array|WP_Error List of { id, name, account, account_name }.
 */
function altmsa_google_list_properties() {
	$out   = array();
	$token = '';
	$guard = 0;

	do {
		$url = ALTMSA_ADMIN_API . 'accountSummaries?pageSize=200' . ( $token ? '&pageToken=' . rawurlencode( $token ) : '' );
		$res = altmsa_google_request( 'GET', $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		foreach ( (array) ( $res['accountSummaries'] ?? array() ) as $account ) {
			foreach ( (array) ( $account['propertySummaries'] ?? array() ) as $prop ) {
				$id = preg_replace( '/\D/', '', (string) ( $prop['property'] ?? '' ) );
				if ( '' === $id ) {
					continue;
				}
				$out[] = array(
					'id'           => $id,
					'name'         => (string) ( $prop['displayName'] ?? $id ),
					'account'      => preg_replace( '/\D/', '', (string) ( $account['account'] ?? '' ) ),
					'account_name' => (string) ( $account['displayName'] ?? '' ),
				);
			}
		}

		$token = (string) ( $res['nextPageToken'] ?? '' );
	} while ( '' !== $token && ++$guard < 20 );

	return $out;
}

/**
 * Website URL of a property's first web data stream ('' if none).
 *
 * @param string $property_id Numeric property id.
 * @return string
 */
function altmsa_google_property_url( $property_id ) {
	$res = altmsa_google_request( 'GET', ALTMSA_ADMIN_API . 'properties/' . rawurlencode( $property_id ) . '/dataStreams?pageSize=50' );
	if ( is_wp_error( $res ) ) {
		return '';
	}
	foreach ( (array) ( $res['dataStreams'] ?? array() ) as $stream ) {
		if ( ! empty( $stream['webStreamData']['defaultUri'] ) ) {
			return esc_url_raw( $stream['webStreamData']['defaultUri'] );
		}
	}
	return '';
}

/**
 * Seconds to wait for Google before giving up. Some busy GA4 properties take
 * well over 30 seconds to answer a report.
 *
 * @return int
 */
function altmsa_google_timeout() {
	// Browser requests pass through proxies such as Cloudflare that give up
	// after 100 seconds; background jobs have no such limit.
	$seconds = wp_doing_cron() ? 180 : 60;
	return max( 15, (int) apply_filters( 'altmsa_google_timeout', $seconds ) );
}

/**
 * Run several reports for one property, one after another, through the
 * WordPress HTTP API (so proxies and HTTP filters configured on the site apply).
 *
 * Some GA4 properties answer slowly. A browser request shares one time budget
 * across all the reports, kept under the 100 seconds that proxies such as
 * Cloudflare allow; when it runs out the caller gets a "timed out" error, shows
 * the last saved numbers and fetches fresh ones in the background, where the
 * budget is larger.
 *
 * @param string $property_id Numeric property id.
 * @param array  $requests    RunReportRequest bodies.
 * @return array|WP_Error List of RunReportResponse, in the same order.
 */
function altmsa_google_batch_reports( $property_id, $requests ) {
	$url      = ALTMSA_DATA_API . 'properties/' . rawurlencode( $property_id ) . ':runReport';
	$budget   = (int) apply_filters( 'altmsa_google_time_budget', wp_doing_cron() ? 280 : 85 );
	$deadline = microtime( true ) + max( 15, $budget );
	$out      = array();

	foreach ( array_values( $requests ) as $body ) {
		$left = (int) floor( $deadline - microtime( true ) );
		if ( $left < 5 ) {
			return new WP_Error( 'http_request_failed', __( 'Google timed out: this property is answering slowly right now.', 'altima-multisite-analytics' ) );
		}
		$res = altmsa_google_request( 'POST', $url, $body, true, min( altmsa_google_timeout(), $left ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out[] = $res;
	}
	return $out;
}

/**
 * Users active in the last 30 minutes.
 *
 * @param string $property_id Numeric property id.
 * @return int|WP_Error
 */
function altmsa_google_realtime_users( $property_id ) {
	$res = altmsa_google_request(
		'POST',
		ALTMSA_DATA_API . 'properties/' . rawurlencode( $property_id ) . ':runRealtimeReport',
		array( 'metrics' => array( array( 'name' => 'activeUsers' ) ) )
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return (int) ( $res['rows'][0]['metricValues'][0]['value'] ?? 0 );
}
