<?php
/**
 * PageSpeed Insights and Core Web Vitals for each site's home page:
 * Google's performance score, lab metrics, real-visitor (field) data from
 * the Chrome UX Report, and the biggest fixes. Results are cached for a day
 * because each test takes 10–40 seconds.
 *
 * Works without a key; an optional API key (Settings) raises Google's limits.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speed report for a site, cached for 24 hours.
 *
 * @param string $site_id  Property id.
 * @param string $strategy 'mobile' or 'desktop'.
 * @param bool   $force    Re-test now.
 * @return array|WP_Error
 */
function altmsa_get_speed( $site_id, $strategy = 'mobile', $force = false ) {
	$site = altmsa_get_site( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}
	$strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
	$url      = (string) ( $site['url'] ?? '' );
	if ( '' === $url ) {
		return new WP_Error( 'altmsa_no_url', __( 'Add this site\'s website address on the Sites screen to test its speed.', 'altima-multisite-analytics' ), array( 'status' => 400 ) );
	}

	if ( altmsa_is_demo() ) {
		return altmsa_demo_speed( $site, $strategy );
	}

	$key = 'altmsa_psi_' . md5( $url . '|' . $strategy . '|' . ALTMSA_VERSION );
	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	$result = altmsa_psi_run( $url, $strategy );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	set_transient( $key, $result, DAY_IN_SECONDS );
	return $result;
}

/**
 * Call the PageSpeed Insights API and normalise the answer.
 *
 * @param string $url      Page to test.
 * @param string $strategy mobile | desktop.
 * @return array|WP_Error
 */
function altmsa_psi_run( $url, $strategy ) {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- Google PageSpeed can take up to 90 s (request timeout below); some hosts disallow raising the limit.
	}
	$args = array(
		'url'      => $url,
		'strategy' => $strategy,
		'category' => 'performance',
	);
	$api_key = altmsa_decrypt( (string) altmsa_get_setting( 'psi_key', '' ) );
	if ( '' !== $api_key ) {
		$args['key'] = $api_key;
	}

	$endpoint = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );

	// Google no longer runs anonymous tests (instant "quota exceeded"), so
	// identify the request: with the saved API key if there is one, otherwise
	// with the site's existing Google sign-in (the openid permission is enough).
	$headers = array();
	if ( '' === $api_key ) {
		$token = altmsa_access_token();
		if ( ! is_wp_error( $token ) ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
	}

	$res = wp_remote_get(
		$endpoint,
		array(
			'timeout' => 90,
			'headers' => $headers,
		)
	);
	// If Google rejects the sign-in for this API, try once without it.
	if ( ! is_wp_error( $res ) && $headers && in_array( (int) wp_remote_retrieve_response_code( $res ), array( 401, 403 ), true ) ) {
		$res = wp_remote_get( $endpoint, array( 'timeout' => 90 ) );
	}
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'altmsa_psi_failed', __( 'The speed test did not finish in time. Try again; slow or busy sites can take more than a minute.', 'altima-multisite-analytics' ) . ' (' . $res->get_error_message() . ')' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code || ! is_array( $data ) || empty( $data['lighthouseResult'] ) ) {
		$msg = is_array( $data ) && isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
		if ( 429 === $code ) {
			$msg = __( 'Google\'s free speed-test limit is used up for now. Add a free PageSpeed API key in Settings, or try again later.', 'altima-multisite-analytics' );
		}
		return new WP_Error( 'altmsa_psi_failed', $msg );
	}

	return altmsa_psi_normalise( $data, $url, $strategy );
}

/**
 * Normalise a PageSpeed Insights v5 response.
 *
 * @param array  $data     Response.
 * @param string $url      Tested URL.
 * @param string $strategy Strategy.
 * @return array
 */
function altmsa_psi_normalise( $data, $url, $strategy ) {
	$lh     = $data['lighthouseResult'];
	$audits = (array) ( $lh['audits'] ?? array() );

	$lab = array();
	foreach ( array(
		'first-contentful-paint'   => 'FCP',
		'largest-contentful-paint' => 'LCP',
		'total-blocking-time'      => 'TBT',
		'cumulative-layout-shift'  => 'CLS',
		'speed-index'              => 'SI',
	) as $audit => $short ) {
		if ( isset( $audits[ $audit ] ) ) {
			$lab[ $short ] = array(
				'value'   => (float) ( $audits[ $audit ]['numericValue'] ?? 0 ),
				'display' => (string) ( $audits[ $audit ]['displayValue'] ?? '' ),
				'score'   => isset( $audits[ $audit ]['score'] ) ? (float) $audits[ $audit ]['score'] : null,
			);
		}
	}

	$field = altmsa_psi_field( $data['loadingExperience'] ?? array() );
	$scope = 'page';
	if ( ! $field ) {
		$field = altmsa_psi_field( $data['originLoadingExperience'] ?? array() );
		$scope = $field ? 'origin' : '';
	}

	$fixes = array();
	foreach ( $audits as $audit ) {
		$savings = (float) ( $audit['details']['overallSavingsMs'] ?? 0 );
		if ( 'opportunity' === ( $audit['details']['type'] ?? '' ) && $savings >= 100 ) {
			$fixes[] = array(
				'title'   => wp_strip_all_tags( (string) ( $audit['title'] ?? '' ) ),
				'savings' => $savings,
			);
		}
	}
	usort(
		$fixes,
		static function ( $a, $b ) {
			return $b['savings'] <=> $a['savings'];
		}
	);

	$score  = isset( $lh['categories']['performance']['score'] ) ? (int) round( (float) $lh['categories']['performance']['score'] * 100 ) : null;
	$report = array(
		'url'        => $url,
		'strategy'   => $strategy,
		'score'      => $score,
		'lab'        => $lab,
		'field'      => $field,
		'fieldScope' => $scope,
		'fixes'      => array_slice( $fixes, 0, 6 ),
		'tested'     => time(),
	);
	$report['insights'] = altmsa_speed_insights( $report );
	return $report;
}

/**
 * Real-visitor Core Web Vitals from a loadingExperience block.
 *
 * @param array $exp loadingExperience or originLoadingExperience.
 * @return array Metric => { value, category } (FAST | AVERAGE | SLOW).
 */
function altmsa_psi_field( $exp ) {
	$map = array(
		'LARGEST_CONTENTFUL_PAINT_MS'      => 'LCP',
		'INTERACTION_TO_NEXT_PAINT'        => 'INP',
		'CUMULATIVE_LAYOUT_SHIFT_SCORE'    => 'CLS',
		'FIRST_CONTENTFUL_PAINT_MS'        => 'FCP',
		'EXPERIMENTAL_TIME_TO_FIRST_BYTE'  => 'TTFB',
	);
	$out = array();
	foreach ( $map as $api => $short ) {
		if ( isset( $exp['metrics'][ $api ]['percentile'] ) ) {
			$value = (float) $exp['metrics'][ $api ]['percentile'];
			if ( 'CLS' === $short ) {
				$value = $value / 100; // The API reports CLS × 100.
			}
			$out[ $short ] = array(
				'value'    => $value,
				'category' => (string) ( $exp['metrics'][ $api ]['category'] ?? '' ),
			);
		}
	}
	return $out;
}

/**
 * Plain-English speed insights.
 *
 * @param array $r Normalised speed report.
 * @return array
 */
function altmsa_speed_insights( $r ) {
	$out    = array();
	$device = 'mobile' === $r['strategy'] ? __( 'mobile', 'altima-multisite-analytics' ) : __( 'desktop', 'altima-multisite-analytics' );

	if ( null !== $r['score'] && $r['score'] < 50 ) {
		$out[] = altmsa_insight(
			'speed-score-low',
			'warning',
			/* translators: 1: score, 2: device. */
			sprintf( __( 'Slow on %2$s: speed score %1$d / 100', 'altima-multisite-analytics' ), $r['score'], $device ),
			__( 'Slow pages lose visitors before they see anything, and speed is part of how Google ranks pages.', 'altima-multisite-analytics' ),
			$r['fixes'] ? sprintf(
				/* translators: %s: the biggest fix. */
				__( 'Start with Google\'s biggest suggested fix: %s.', 'altima-multisite-analytics' ),
				$r['fixes'][0]['title']
			) : __( 'Compress large images, remove unused plugins, and use a caching plugin.', 'altima-multisite-analytics' )
		);
	} elseif ( null !== $r['score'] && $r['score'] >= 90 ) {
		$out[] = altmsa_insight(
			'speed-score-good',
			'good',
			/* translators: 1: score, 2: device. */
			sprintf( __( 'Fast on %2$s: speed score %1$d / 100', 'altima-multisite-analytics' ), $r['score'], $device ),
			__( 'The home page loads quickly in Google\'s test.', 'altima-multisite-analytics' ),
			''
		);
	}

	$names = array(
		'LCP' => __( 'main content loads slowly (LCP)', 'altima-multisite-analytics' ),
		'INP' => __( 'the page reacts slowly to taps and clicks (INP)', 'altima-multisite-analytics' ),
		'CLS' => __( 'the layout jumps while loading (CLS)', 'altima-multisite-analytics' ),
	);
	$bad   = array();
	foreach ( $names as $metric => $label ) {
		if ( isset( $r['field'][ $metric ] ) && 'SLOW' === $r['field'][ $metric ]['category'] ) {
			$bad[] = $label;
		}
	}
	if ( $bad ) {
		$out[] = altmsa_insight(
			'speed-cwv-fail',
			'warning',
			/* translators: %s: device. */
			sprintf( __( 'Real %s visitors get a poor experience', 'altima-multisite-analytics' ), $device ),
			/* translators: %s: list of problems. */
			sprintf( __( 'Chrome data from real visits shows: %s. Google uses these Core Web Vitals in rankings.', 'altima-multisite-analytics' ), implode( '; ', $bad ) ),
			__( 'Fix these before cosmetic changes: they affect every visitor and search ranking.', 'altima-multisite-analytics' )
		);
	}
	return $out;
}

/**
 * Demo speed data.
 *
 * @param array  $site     Site.
 * @param string $strategy Strategy.
 * @return array
 */
function altmsa_demo_speed( $site, $strategy ) {
	$id     = (string) $site['id'];
	$mobile = 'mobile' === $strategy;
	$base   = array(
		'100000001' => 58,
		'100000002' => 83,
		'100000003' => 71,
		'100000004' => 36,
		'100000005' => 96,
		'100000006' => 64,
	);
	$score  = max( 5, min( 100, ( $base[ $id ] ?? 70 ) + ( $mobile ? 0 : 22 ) ) );
	$lcp    = ( 1.1 + ( 100 - $score ) * 0.06 ) * 1000;
	$cls    = '100000004' === $id ? 0.31 : 0.04;
	$inp    = '100000004' === $id && $mobile ? 540 : 160;
	$cat    = static function ( $v, $good, $poor ) {
		return $v <= $good ? 'FAST' : ( $v > $poor ? 'SLOW' : 'AVERAGE' );
	};
	$report = array(
		'url'        => $site['url'],
		'strategy'   => $strategy,
		'score'      => $score,
		'lab'        => array(
			'FCP' => array( 'value' => $lcp * 0.55, 'display' => number_format_i18n( $lcp * 0.55 / 1000, 1 ) . ' s', 'score' => $score / 100 ),
			'LCP' => array( 'value' => $lcp, 'display' => number_format_i18n( $lcp / 1000, 1 ) . ' s', 'score' => $lcp <= 2500 ? 0.95 : ( $lcp > 4000 ? 0.3 : 0.6 ) ),
			'TBT' => array( 'value' => ( 100 - $score ) * 9, 'display' => number_format_i18n( ( 100 - $score ) * 9 ) . ' ms', 'score' => $score / 100 ),
			'CLS' => array( 'value' => $cls, 'display' => number_format_i18n( $cls, 2 ), 'score' => $cls <= 0.1 ? 1 : 0.4 ),
			'SI'  => array( 'value' => $lcp * 0.9, 'display' => number_format_i18n( $lcp * 0.9 / 1000, 1 ) . ' s', 'score' => $score / 100 ),
		),
		'field'      => array(
			'LCP'  => array( 'value' => $lcp * 0.8, 'category' => $cat( $lcp * 0.8, 2500, 4000 ) ),
			'INP'  => array( 'value' => $inp, 'category' => $cat( $inp, 200, 500 ) ),
			'CLS'  => array( 'value' => $cls, 'category' => $cat( $cls, 0.1, 0.25 ) ),
			'FCP'  => array( 'value' => $lcp * 0.5, 'category' => $cat( $lcp * 0.5, 1800, 3000 ) ),
			'TTFB' => array( 'value' => 620, 'category' => 'AVERAGE' ),
		),
		'fieldScope' => 'origin',
		'fixes'      => $score >= 90 ? array() : array(
			array( 'title' => 'Properly size images', 'savings' => ( 100 - $score ) * 32 ),
			array( 'title' => 'Eliminate render-blocking resources', 'savings' => ( 100 - $score ) * 18 ),
			array( 'title' => 'Reduce unused JavaScript', 'savings' => ( 100 - $score ) * 12 ),
			array( 'title' => 'Serve images in next-gen formats', 'savings' => ( 100 - $score ) * 9 ),
		),
		'tested'     => time() - HOUR_IN_SECONDS * 3,
	);
	$report['insights'] = altmsa_speed_insights( $report );
	return $report;
}
