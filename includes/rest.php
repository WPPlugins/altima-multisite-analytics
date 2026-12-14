<?php
/**
 * REST API used by the dashboard (namespace altmsa/v1). Every route requires a
 * logged-in user with the view capability; the dashboard sends a wp_rest nonce.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Permission check for read routes.
 *
 * @return bool
 */
function altmsa_rest_can_view() {
	return altmsa_user_can( ALTMSA_CAP_VIEW );
}

/**
 * Permission check for cache refresh.
 *
 * @return bool
 */
function altmsa_rest_can_manage() {
	return altmsa_user_can( ALTMSA_CAP_MANAGE );
}

/**
 * Register routes.
 */
function altmsa_register_rest_routes() {
	register_rest_route(
		'altmsa/v1',
		'/sites',
		array(
			'methods'             => 'GET',
			'callback'            => 'altmsa_rest_sites',
			'permission_callback' => 'altmsa_rest_can_view',
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/report/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'callback'            => 'altmsa_rest_report',
			'permission_callback' => 'altmsa_rest_can_view',
			'args'                => array(
				'type'    => array(
					'default' => 'summary',
					'enum'    => array( 'summary', 'detail' ),
				),
				'days'    => array(
					'default'           => 28,
					'sanitize_callback' => 'absint',
				),
				'compare' => array(
					'default' => 'previous',
					'enum'    => array( 'previous', 'yoy' ),
				),
				'start'   => array(
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'end'     => array(
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'force'   => array(
					'default' => false,
					'type'    => 'boolean',
				),
			),
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/realtime/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'callback'            => 'altmsa_rest_realtime',
			'permission_callback' => 'altmsa_rest_can_view',
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/speed/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'callback'            => 'altmsa_rest_speed',
			'permission_callback' => 'altmsa_rest_can_view',
			'args'                => array(
				'strategy' => array(
					'default' => 'mobile',
					'enum'    => array( 'mobile', 'desktop' ),
				),
				'force'    => array(
					'default' => false,
					'type'    => 'boolean',
				),
			),
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/page/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'callback'            => 'altmsa_rest_page',
			'permission_callback' => 'altmsa_rest_can_view',
			'args'                => array(
				'path' => array(
					'default'           => '/',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/prefs',
		array(
			'methods'             => 'POST',
			'callback'            => 'altmsa_rest_prefs',
			'permission_callback' => 'altmsa_rest_can_view',
		)
	);

	register_rest_route(
		'altmsa/v1',
		'/flush',
		array(
			'methods'             => 'POST',
			'callback'            => 'altmsa_rest_flush',
			'permission_callback' => 'altmsa_rest_can_manage',
		)
	);
}
add_action( 'rest_api_init', 'altmsa_register_rest_routes' );

/**
 * GET /sites — the sites this user can toggle between.
 *
 * @return WP_REST_Response
 */
function altmsa_rest_sites() {
	return rest_ensure_response(
		array(
			'sites'     => altmsa_sites_for_user(),
			'groups'    => altmsa_site_groups(),
			'demo'      => altmsa_is_demo(),
			'connected' => altmsa_is_demo() || altmsa_is_connected(),
		)
	);
}

/**
 * GET /report/{id}.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response|WP_Error
 */
function altmsa_rest_report( $req ) {
	$id = (string) $req['id'];
	if ( ! isset( altmsa_enabled_sites()[ $id ] ) ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}

	$range = altmsa_build_range( (int) $req['days'], (string) $req['compare'], (string) $req['start'], (string) $req['end'] );
	$force = (bool) $req['force'] && altmsa_rest_can_manage();

	$report = altmsa_get_report( $id, (string) $req['type'], $range, $force );
	if ( is_wp_error( $report ) ) {
		$data = $report->get_error_data();
		return new WP_Error( $report->get_error_code(), $report->get_error_message(), array( 'status' => altmsa_rest_error_status( $data ) ) );
	}
	return rest_ensure_response( $report );
}

/**
 * GET /realtime/{id}.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response|WP_Error
 */
function altmsa_rest_realtime( $req ) {
	$id = (string) $req['id'];
	if ( ! isset( altmsa_enabled_sites()[ $id ] ) ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}
	$users = altmsa_get_realtime( $id );
	if ( is_wp_error( $users ) ) {
		return new WP_Error( $users->get_error_code(), $users->get_error_message(), array( 'status' => 424 ) );
	}
	return rest_ensure_response( array( 'users' => $users ) );
}

/**
 * POST /prefs — { pinned: [], hidden: [] }.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response
 */
function altmsa_rest_prefs( $req ) {
	$body = $req->get_json_params();
	return rest_ensure_response( altmsa_save_user_prefs( is_array( $body ) ? $body : array() ) );
}

/**
 * POST /flush — clear cached reports.
 *
 * @return WP_REST_Response
 */
function altmsa_rest_flush() {
	altmsa_flush_cache();
	return rest_ensure_response( array( 'flushed' => true ) );
}

/**
 * GET /speed/{id} — PageSpeed and Core Web Vitals for the site's home page.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response|WP_Error
 */
function altmsa_rest_speed( $req ) {
	$id = (string) $req['id'];
	if ( ! isset( altmsa_enabled_sites()[ $id ] ) ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}
	$force  = (bool) $req['force'] && altmsa_rest_can_manage();
	$result = altmsa_get_speed( $id, (string) $req['strategy'], $force );
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => altmsa_rest_error_status( $data ) ) );
	}
	return rest_ensure_response( $result );
}

/**
 * GET /page/{id}?path=/about/ — numbers for one page (admin-bar panel).
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response|WP_Error
 */
function altmsa_rest_page( $req ) {
	$id = (string) $req['id'];
	if ( ! isset( altmsa_enabled_sites()[ $id ] ) ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}
	$result = altmsa_get_page_stats( $id, (string) $req['path'] );
	if ( is_wp_error( $result ) ) {
		return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 424 ) );
	}
	return rest_ensure_response( $result );
}

/**
 * HTTP status for an upstream (Google) error. 5xx codes become 424, because
 * proxies such as Cloudflare replace 502/504 responses with their own error
 * page and the real message would be lost.
 *
 * @param mixed $data WP_Error data.
 * @return int
 */
function altmsa_rest_error_status( $data ) {
	$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 424;
	return ( $status >= 500 || $status < 400 ) ? 424 : $status;
}
