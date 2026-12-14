<?php
/**
 * WordPress touches: a WP Dashboard widget with every site at a glance, and
 * an "Analytics" item in the front-end admin bar showing this page's numbers
 * (views, visitors, engagement, Google search clicks and position).
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Page stats (admin bar)
 * ---------------------------------------------------------------------- */

/**
 * The registered site whose website address is this WordPress site, if any.
 *
 * @return array|null
 */
function altmsa_current_wp_site() {
	$host = altmsa_gsc_host( wp_parse_url( home_url(), PHP_URL_HOST ) );
	foreach ( altmsa_enabled_sites() as $site ) {
		if ( '' !== $host && altmsa_gsc_host( wp_parse_url( (string) ( $site['url'] ?? '' ), PHP_URL_HOST ) ) === $host ) {
			return $site;
		}
	}
	return null;
}

/**
 * Last-28-day numbers for one page, cached for an hour.
 *
 * @param string $site_id Property id.
 * @param string $path    Page path, e.g. /about/.
 * @return array|WP_Error
 */
function altmsa_get_page_stats( $site_id, $path ) {
	$site = altmsa_get_site( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ) );
	}
	$path  = '/' . ltrim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
	$range = altmsa_build_range( 28 );

	if ( altmsa_is_demo() ) {
		$seed = altmsa_demo_rand( $site_id . $path );
		return array(
			'path'   => $path,
			'range'  => $range,
			'demo'   => true,
			'ga'     => array(
				'current'  => array( 'views' => round( 200 + 900 * $seed ), 'users' => round( 140 + 600 * $seed ), 'engagementRate' => 0.5 + 0.2 * $seed, 'avgDuration' => 40 + 100 * $seed, 'keyEvents' => round( 12 * $seed ) ),
				'previous' => array( 'views' => round( 180 + 800 * $seed ), 'users' => round( 120 + 560 * $seed ), 'engagementRate' => 0.52, 'avgDuration' => 60, 'keyEvents' => round( 10 * $seed ) ),
			),
			'search' => array(
				'status'  => 'ok',
				'current' => array( 'clicks' => round( 60 * $seed ), 'impressions' => round( 2400 * $seed ), 'ctr' => 0.025, 'position' => 9.4 ),
			),
		);
	}

	$key    = 'altmsa_pg_' . md5( $site_id . '|' . $path . '|' . $range['current']['end'] . '|' . ALTMSA_VERSION );
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$res = altmsa_google_request(
		'POST',
		ALTMSA_DATA_API . 'properties/' . rawurlencode( $site_id ) . ':runReport',
		array(
			'dateRanges'      => altmsa_date_ranges( $range ),
			'metrics'         => altmsa_metrics( array( 'screenPageViews', 'activeUsers', 'engagementRate', 'averageSessionDuration', 'keyEvents' ) ),
			'dimensionFilter' => array(
				'filter' => array(
					'fieldName'    => 'pagePath',
					'stringFilter' => array(
						'matchType' => 'EXACT',
						'value'     => $path,
					),
				),
			),
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$ga = array(
		'current'  => array( 'views' => 0, 'users' => 0, 'engagementRate' => 0, 'avgDuration' => 0, 'keyEvents' => 0 ),
		'previous' => array( 'views' => 0, 'users' => 0, 'engagementRate' => 0, 'avgDuration' => 0, 'keyEvents' => 0 ),
	);
	foreach ( altmsa_rows( $res ) as $row ) {
		$which        = 'previous' === $row['range'] ? 'previous' : 'current';
		$ga[ $which ] = array(
			'views'          => (float) ( $row['metrics']['screenPageViews'] ?? 0 ),
			'users'          => (float) ( $row['metrics']['activeUsers'] ?? 0 ),
			'engagementRate' => (float) ( $row['metrics']['engagementRate'] ?? 0 ),
			'avgDuration'    => (float) ( $row['metrics']['averageSessionDuration'] ?? 0 ),
			'keyEvents'      => (float) ( $row['metrics']['keyEvents'] ?? 0 ),
		);
	}

	$search = array( 'status' => altmsa_has_gsc_scope() ? ( '' === (string) ( $site['gsc'] ?? '' ) ? 'not-mapped' : 'ok' ) : 'no-scope' );
	if ( 'ok' === $search['status'] ) {
		$rows = altmsa_gsc_query(
			$site['gsc'],
			array(
				'startDate'             => $range['current']['start'],
				'endDate'               => $range['current']['end'],
				'dimensionFilterGroups' => array(
					array(
						'filters' => array(
							array(
								'dimension'  => 'page',
								'operator'   => 'equals',
								'expression' => rtrim( (string) $site['url'], '/' ) . $path,
							),
						),
					),
				),
			)
		);
		$search = is_wp_error( $rows ) ? array( 'status' => 'error', 'message' => $rows->get_error_message() ) : array( 'status' => 'ok', 'current' => altmsa_gsc_totals( $rows ) );
	}

	$out = array(
		'path'   => $path,
		'range'  => $range,
		'ga'     => $ga,
		'search' => $search,
	);
	set_transient( $key, $out, HOUR_IN_SECONDS );
	return $out;
}

/**
 * Add the "Analytics" item to the front-end admin bar.
 *
 * @param WP_Admin_Bar $bar Admin bar.
 */
function altmsa_admin_bar( $bar ) {
	if ( is_admin() || ! is_admin_bar_showing() || ! altmsa_user_can( ALTMSA_CAP_VIEW ) ) {
		return;
	}
	if ( ! altmsa_is_demo() && ! altmsa_is_connected() ) {
		return;
	}
	$site = altmsa_current_wp_site();
	if ( ! $site && altmsa_is_demo() ) {
		$demo = altmsa_demo_sites();
		$site = reset( $demo ); // Show something to try in demo mode.
	}
	if ( ! $site ) {
		return;
	}

	$bar->add_node(
		array(
			'id'    => 'altmsa-page',
			'title' => '<span class="ab-icon dashicons dashicons-chart-area" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'Analytics', 'altima-multisite-analytics' ) . '</span>',
			'href'  => admin_url( 'admin.php?page=altmsa-dashboard#site=' . rawurlencode( $site['id'] ) ),
			'meta'  => array( 'title' => __( 'Analytics for this page', 'altima-multisite-analytics' ) ),
		)
	);
	$bar->add_node(
		array(
			'parent' => 'altmsa-page',
			'id'     => 'altmsa-page-panel',
			'title'  => '<div id="altmsa-ab-panel" data-site="' . esc_attr( $site['id'] ) . '">' . esc_html__( 'Loading this page\'s numbers…', 'altima-multisite-analytics' ) . '</div>',
		)
	);
}
add_action( 'admin_bar_menu', 'altmsa_admin_bar', 90 );

/**
 * Script and styles for the admin-bar panel (front end only).
 */
function altmsa_admin_bar_assets() {
	if ( is_admin() || ! is_admin_bar_showing() || ! altmsa_user_can( ALTMSA_CAP_VIEW ) ) {
		return;
	}
	wp_enqueue_style( 'altmsa-adminbar', ALTMSA_URL . 'assets/css/adminbar.css', array( 'dashicons' ), ALTMSA_VERSION );
	wp_enqueue_script( 'altmsa-adminbar', ALTMSA_URL . 'assets/js/adminbar.js', array(), ALTMSA_VERSION, true );
	wp_localize_script(
		'altmsa-adminbar',
		'ALTMSA_AB',
		array(
			'root'      => esc_url_raw( rest_url( 'altmsa/v1/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'dashboard' => admin_url( 'admin.php?page=altmsa-dashboard' ),
			'locale'    => str_replace( '_', '-', get_user_locale() ),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'altmsa_admin_bar_assets' );

/* -------------------------------------------------------------------------
 * WP Dashboard widget
 * ---------------------------------------------------------------------- */

/**
 * Register the dashboard widget.
 */
function altmsa_dashboard_widget_register() {
	if ( ! altmsa_user_can( ALTMSA_CAP_VIEW ) || ( ! altmsa_is_demo() && ! altmsa_is_connected() ) ) {
		return;
	}
	wp_add_dashboard_widget( 'altmsa_overview_widget', __( 'Altima Multisite Analytics — all sites', 'altima-multisite-analytics' ), 'altmsa_dashboard_widget_render' );
}
add_action( 'wp_dashboard_setup', 'altmsa_dashboard_widget_register' );

/**
 * Widget body (filled in by widget.js).
 */
function altmsa_dashboard_widget_render() {
	echo '<div id="altmsa-widget" class="altmsa-widget"><p class="altmsa-muted">' . esc_html__( 'Loading your sites…', 'altima-multisite-analytics' ) . '</p></div>';
}

/**
 * Widget assets on the WP Dashboard only.
 *
 * @param string $hook Screen hook.
 */
function altmsa_dashboard_widget_assets( $hook ) {
	if ( 'index.php' !== $hook || ! altmsa_user_can( ALTMSA_CAP_VIEW ) ) {
		return;
	}
	wp_enqueue_style( 'altmsa-admin', ALTMSA_URL . 'assets/css/admin.css', array(), ALTMSA_VERSION );
	wp_enqueue_script( 'altmsa-widget', ALTMSA_URL . 'assets/js/widget.js', array(), ALTMSA_VERSION, true );
	wp_localize_script(
		'altmsa-widget',
		'ALTMSA_W',
		array(
			'root'      => esc_url_raw( rest_url( 'altmsa/v1/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'dashboard' => admin_url( 'admin.php?page=altmsa-dashboard' ),
			'locale'    => str_replace( '_', '-', get_user_locale() ),
			'demo'      => altmsa_is_demo(),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'altmsa_dashboard_widget_assets' );
