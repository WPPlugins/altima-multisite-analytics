<?php
/**
 * Report building, parsing and caching. Everything the dashboard shows goes
 * through altmsa_get_report(), which returns one normalised shape whether the
 * data came from Google, the cache or demo mode.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GA4 metric API name => our key, for the totals and daily reports.
 *
 * @return array
 */
function altmsa_metric_map() {
	return array(
		'activeUsers'            => 'users',
		'newUsers'               => 'newUsers',
		'sessions'               => 'sessions',
		'screenPageViews'        => 'views',
		'engagementRate'         => 'engagementRate',
		'averageSessionDuration' => 'avgDuration',
		'keyEvents'              => 'keyEvents',
		'bounceRate'             => 'bounceRate',
		'totalRevenue'           => 'revenue',
	);
}

/**
 * Zeroed totals.
 *
 * @return array
 */
function altmsa_empty_totals() {
	return array_fill_keys( array_values( altmsa_metric_map() ), 0 );
}

/**
 * Version of the report's data shape. Bump only when the shape changes, so
 * plugin updates keep saved reports (keying by plugin version threw them all
 * away on every update).
 */
define( 'ALTMSA_REPORT_SCHEMA', '2' );

/**
 * Did a Google request time out? Some GA4 properties take over a minute.
 *
 * @param WP_Error $err Error.
 * @return bool
 */
function altmsa_is_timeout( $err ) {
	return is_wp_error( $err ) && false !== stripos( $err->get_error_message(), 'timed out' );
}

/**
 * Queue a background fetch of one report (no browser time limit there).
 * WordPress ignores a duplicate of the same event queued within 10 minutes.
 *
 * @param string $site_id Property id.
 * @param string $type    'summary' or 'detail'.
 * @param array  $range   Range.
 */
function altmsa_queue_report_refresh( $site_id, $type, $range ) {
	$args = array( (string) $site_id, (string) $type, $range );
	if ( ! wp_next_scheduled( 'altmsa_refresh_report', $args ) ) {
		wp_schedule_single_event( time(), 'altmsa_refresh_report', $args );
	}
}

/**
 * Background job: fetch a report and save it.
 *
 * @param string $site_id Property id.
 * @param string $type    'summary' or 'detail'.
 * @param array  $range   Range.
 */
function altmsa_run_report_refresh( $site_id, $type, $range ) {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- not allowed on some hosts.
	}
	altmsa_get_report( (string) $site_id, (string) $type, (array) $range, true, true );
}
add_action( 'altmsa_refresh_report', 'altmsa_run_report_refresh', 10, 3 );

/**
 * Get a report for one property, cached.
 *
 * When the saved copy is out of date, the dashboard gets it straight away and
 * a fresh one is fetched in the background, so a slow Google property never
 * holds the page up.
 *
 * @param string $site_id    Property id.
 * @param string $type       'summary' or 'detail'.
 * @param array  $range      From altmsa_build_range().
 * @param bool   $force      Skip the cache.
 * @param bool   $background Called from the background job.
 * @return array|WP_Error
 */
function altmsa_get_report( $site_id, $type, $range, $force = false, $background = false ) {
	$site = altmsa_get_site( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}

	$type = 'detail' === $type ? 'detail' : 'summary';

	if ( altmsa_is_demo() ) {
		$report = altmsa_demo_report( $site, $type, $range );
		$report = altmsa_attach_search( $report, $site, $type, $range );
		return altmsa_finish_report( $report, $site, $type, $range );
	}

	// The plugin version is part of the key so an update never serves reports
	// in an older shape.
	$key   = 'altmsa_r_' . md5( $site_id . '|' . $type . '|' . wp_json_encode( $range ) . '|' . altmsa_cache_gen( $site_id ) . '|' . ALTMSA_REPORT_SCHEMA );
	$stale = 'altmsa_s_' . md5( $site_id . '|' . $type . '|' . wp_json_encode( $range ) . '|' . ALTMSA_REPORT_SCHEMA );

	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			$cached['cached'] = true;
			return $cached;
		}
		// Out of date but we have a copy: show it now, refresh in the background.
		$old = get_transient( $stale );
		if ( is_array( $old ) && ! $background ) {
			altmsa_queue_report_refresh( $site_id, $type, $range );
			$old['cached']     = true;
			$old['refreshing'] = true;
			return $old;
		}
	}

	$report = altmsa_fetch_report( $site_id, $type, $range );

	if ( is_wp_error( $report ) ) {
		if ( altmsa_is_timeout( $report ) && ! $background ) {
			altmsa_queue_report_refresh( $site_id, $type, $range );
		}
		// Serve the last good copy rather than a blank card.
		$old = get_transient( $stale );
		if ( is_array( $old ) ) {
			$old['cached']  = true;
			$old['warning'] = $report->get_error_message();
			return $old;
		}
		if ( altmsa_is_timeout( $report ) ) {
			return new WP_Error(
				'altmsa_google_slow',
				__( 'Google is taking longer than usual to prepare this site\'s report. It is being fetched in the background; refresh the page in a minute or two.', 'altima-multisite-analytics' ),
				array( 'status' => 424 )
			);
		}
		return $report;
	}

	$report = altmsa_attach_search( $report, $site, $type, $range );
	$report = altmsa_finish_report( $report, $site, $type, $range );

	$ttl = max( 5, (int) altmsa_get_setting( 'cache_minutes', 60 ) ) * MINUTE_IN_SECONDS;
	set_transient( $key, $report, $ttl );
	set_transient( $stale, $report, 7 * DAY_IN_SECONDS );

	return $report;
}

/**
 * Add metadata, insights and the health score to a raw report.
 *
 * @param array  $report Raw report.
 * @param array  $site   Site.
 * @param string $type   Report type.
 * @param array  $range  Range.
 * @return array
 */
function altmsa_finish_report( $report, $site, $type, $range ) {
	$report['site']     = array(
		'id'   => (string) $site['id'],
		'name' => altmsa_site_name( $site ),
		'url'  => (string) ( $site['url'] ?? '' ),
	);
	$report['type']     = $type;
	$report['range']    = $range;
	$report['fetched']  = time();
	$report['cached']   = false;
	$report['demo']     = altmsa_is_demo();
	$report['insights'] = altmsa_build_insights( $report );
	$report['health']   = altmsa_health_score( $report );
	return $report;
}

/**
 * Forget cached reports. Keys include a generation number per site and a
 * global one, so bumping it invalidates everything at once and works with
 * persistent object caches too. Stale fallback copies are kept.
 *
 * @param string $site_id Property id, or '' for all sites.
 */
function altmsa_flush_cache( $site_id = '' ) {
	$gens = get_option( 'altmsa_cache_gen', array() );
	$gens = is_array( $gens ) ? $gens : array();
	$slot = '' === $site_id ? '_all' : (string) $site_id;

	$gens[ $slot ] = (int) ( $gens[ $slot ] ?? 0 ) + 1;
	update_option( 'altmsa_cache_gen', $gens, false );
}

/**
 * Cache generation for a site.
 *
 * @param string $site_id Property id.
 * @return string
 */
function altmsa_cache_gen( $site_id ) {
	$gens = get_option( 'altmsa_cache_gen', array() );
	$gens = is_array( $gens ) ? $gens : array();
	return (int) ( $gens['_all'] ?? 0 ) . '.' . (int) ( $gens[ (string) $site_id ] ?? 0 );
}

/**
 * The two named date ranges for a request.
 *
 * @param array $range Range.
 * @return array
 */
function altmsa_date_ranges( $range ) {
	return array(
		array(
			'startDate' => $range['current']['start'],
			'endDate'   => $range['current']['end'],
			'name'      => 'current',
		),
		array(
			'startDate' => $range['previous']['start'],
			'endDate'   => $range['previous']['end'],
			'name'      => 'previous',
		),
	);
}

/**
 * Metric list for a request.
 *
 * @param string[] $names API names.
 * @return array
 */
function altmsa_metrics( $names ) {
	return array_map(
		static function ( $n ) {
			return array( 'name' => $n );
		},
		$names
	);
}

/**
 * A breakdown request by one dimension.
 *
 * @param array    $range     Range.
 * @param string   $dimension Dimension name.
 * @param string[] $metrics   Metric names; the first is the sort key.
 * @param int      $limit     Row limit.
 * @return array
 */
function altmsa_breakdown_request( $range, $dimension, $metrics, $limit ) {
	return array(
		'dateRanges' => altmsa_date_ranges( $range ),
		'dimensions' => array( array( 'name' => $dimension ) ),
		'metrics'    => altmsa_metrics( $metrics ),
		'orderBys'   => array(
			array(
				'metric' => array( 'metricName' => $metrics[0] ),
				'desc'   => true,
			),
		),
		'limit'      => $limit,
	);
}

/**
 * Fetch and normalise a report from Google.
 *
 * @param string $site_id Property id.
 * @param string $type    'summary' or 'detail'.
 * @param array  $range   Range.
 * @return array|WP_Error
 */
function altmsa_fetch_report( $site_id, $type, $range ) {
	$map = altmsa_metric_map();

	$batch = array(
		'totals' => array(
			'dateRanges' => altmsa_date_ranges( $range ),
			'metrics'    => altmsa_metrics( array_keys( $map ) ),
		),
		'daily'  => array(
			'dateRanges'    => altmsa_date_ranges( $range ),
			'dimensions'    => array( array( 'name' => 'date' ) ),
			'metrics'       => altmsa_metrics( array( 'activeUsers', 'sessions', 'screenPageViews', 'keyEvents', 'engagementRate' ) ),
			'keepEmptyRows' => true,
			'limit'         => 2000,
		),
	);

	if ( 'detail' === $type ) {
		$batch['channels'] = altmsa_breakdown_request( $range, 'sessionDefaultChannelGroup', array( 'sessions', 'keyEvents', 'engagementRate', 'activeUsers' ), 40 );
		$batch['pages']    = altmsa_breakdown_request( $range, 'pagePath', array( 'screenPageViews', 'activeUsers', 'engagementRate', 'averageSessionDuration' ), 200 );
		// Page titles alongside paths, like Site Kit's "Top content".
		$batch['pages']['dimensions'][] = array( 'name' => 'pageTitle' );
		$batch['devices']  = altmsa_breakdown_request( $range, 'deviceCategory', array( 'sessions', 'activeUsers', 'engagementRate', 'keyEvents' ), 20 );
		// All sent at once (see altmsa_google_batch_reports), so they cost the time of the slowest.
		$batch['countries'] = altmsa_breakdown_request( $range, 'country', array( 'activeUsers', 'sessions', 'engagementRate', 'keyEvents' ), 120 );
		// ISO country code alongside the name, for the map.
		$batch['countries']['dimensions'][] = array( 'name' => 'countryId' );
		$batch['sources']   = altmsa_breakdown_request( $range, 'sessionSourceMedium', array( 'sessions', 'engagementRate', 'keyEvents' ), 80 );
		$batch['landing']   = altmsa_breakdown_request( $range, 'landingPage', array( 'sessions', 'engagementRate', 'keyEvents', 'newUsers' ), 60 );
		$batch['events']    = altmsa_breakdown_request( $range, 'eventName', array( 'eventCount', 'keyEvents' ), 40 );
		$batch['visitors']  = altmsa_breakdown_request( $range, 'newVsReturning', array( 'activeUsers', 'engagementRate', 'keyEvents', 'sessions' ), 10 );
	}

	$keys    = array_keys( $batch );
	$reports = altmsa_google_batch_reports( $site_id, $batch );
	if ( is_wp_error( $reports ) ) {
		return $reports;
	}
	$named = array();
	foreach ( $keys as $i => $k ) {
		$named[ $k ] = isset( $reports[ $i ] ) ? $reports[ $i ] : array();
	}

	if ( 'detail' === $type ) {
		// Nice-to-have breakdowns: a failure here never blocks the report.
		$extra = array(
			'cities'   => altmsa_breakdown_request( $range, 'city', array( 'activeUsers', 'sessions' ), 60 ),
			'regions'  => altmsa_breakdown_request( $range, 'region', array( 'activeUsers', 'sessions' ), 150 ),
			'browsers' => altmsa_breakdown_request( $range, 'browser', array( 'sessions', 'activeUsers', 'engagementRate' ), 20 ),
			'os'       => altmsa_breakdown_request( $range, 'operatingSystem', array( 'sessions', 'activeUsers', 'engagementRate' ), 20 ),
			// When visitors come: day of week x hour, this period only.
			'hours'    => array(
				'dateRanges' => array( altmsa_date_ranges( $range )[0] ),
				'dimensions' => array( array( 'name' => 'dayOfWeek' ), array( 'name' => 'hour' ) ),
				'metrics'    => altmsa_metrics( array( 'sessions' ) ),
				'limit'      => 200,
			),
		);
		$extra['cities']['dimensions'][]  = array( 'name' => 'countryId' );
		$extra['regions']['dimensions'][] = array( 'name' => 'countryId' );
		$third = altmsa_google_batch_reports( $site_id, $extra );
		foreach ( array_keys( $extra ) as $i => $k ) {
			$named[ $k ] = is_wp_error( $third ) ? array() : ( $third[ $i ] ?? array() );
		}
	}

	return altmsa_parse_reports( $named, $range );
}

/**
 * Rows of a RunReportResponse as [ dims[], metrics{name=>value}, range ].
 *
 * @param array $resp Response.
 * @return array
 */
function altmsa_rows( $resp ) {
	$dims    = array();
	$metrics = array();
	foreach ( (array) ( $resp['dimensionHeaders'] ?? array() ) as $h ) {
		$dims[] = $h['name'];
	}
	foreach ( (array) ( $resp['metricHeaders'] ?? array() ) as $h ) {
		$metrics[] = $h['name'];
	}

	$range_idx = array_search( 'dateRange', $dims, true );
	$out       = array();

	foreach ( (array) ( $resp['rows'] ?? array() ) as $row ) {
		$dv = array();
		foreach ( (array) ( $row['dimensionValues'] ?? array() ) as $i => $v ) {
			$dv[ $dims[ $i ] ?? $i ] = (string) ( $v['value'] ?? '' );
		}
		$mv = array();
		foreach ( (array) ( $row['metricValues'] ?? array() ) as $i => $v ) {
			$mv[ $metrics[ $i ] ?? $i ] = (float) ( $v['value'] ?? 0 );
		}
		$out[] = array(
			'dims'    => $dv,
			'metrics' => $mv,
			'range'   => false !== $range_idx ? ( $dv['dateRange'] ?? 'current' ) : 'current',
		);
	}
	return $out;
}

/**
 * Normalise raw responses into the dashboard shape.
 *
 * @param array $named Responses keyed by report name.
 * @param array $range Range.
 * @return array
 */
function altmsa_parse_reports( $named, $range ) {
	$map = altmsa_metric_map();

	$totals = array(
		'current'  => altmsa_empty_totals(),
		'previous' => altmsa_empty_totals(),
	);
	foreach ( altmsa_rows( $named['totals'] ?? array() ) as $row ) {
		$which = 'previous' === $row['range'] ? 'previous' : 'current';
		foreach ( $map as $api => $ours ) {
			$totals[ $which ][ $ours ] = (float) ( $row['metrics'][ $api ] ?? 0 );
		}
	}

	// Daily series aligned by day offset, so the previous period overlays.
	$days   = (int) $range['days'];
	$series = array();
	foreach ( array( 'current', 'previous' ) as $which ) {
		$series[ $which ] = array(
			'users'          => array_fill( 0, $days, 0 ),
			'sessions'       => array_fill( 0, $days, 0 ),
			'views'          => array_fill( 0, $days, 0 ),
			'keyEvents'      => array_fill( 0, $days, 0 ),
			'engagementRate' => array_fill( 0, $days, 0 ),
		);
	}
	$starts = array(
		'current'  => strtotime( $range['current']['start'] . ' 00:00:00 UTC' ),
		'previous' => strtotime( $range['previous']['start'] . ' 00:00:00 UTC' ),
	);
	foreach ( altmsa_rows( $named['daily'] ?? array() ) as $row ) {
		$which = 'previous' === $row['range'] ? 'previous' : 'current';
		$d     = (string) ( $row['dims']['date'] ?? '' );
		if ( 8 !== strlen( $d ) ) {
			continue;
		}
		$ts  = strtotime( substr( $d, 0, 4 ) . '-' . substr( $d, 4, 2 ) . '-' . substr( $d, 6, 2 ) . ' 00:00:00 UTC' );
		$idx = (int) round( ( $ts - $starts[ $which ] ) / DAY_IN_SECONDS );
		if ( $idx < 0 || $idx >= $days ) {
			continue;
		}
		$series[ $which ]['users'][ $idx ]          = (float) ( $row['metrics']['activeUsers'] ?? 0 );
		$series[ $which ]['sessions'][ $idx ]       = (float) ( $row['metrics']['sessions'] ?? 0 );
		$series[ $which ]['views'][ $idx ]          = (float) ( $row['metrics']['screenPageViews'] ?? 0 );
		$series[ $which ]['keyEvents'][ $idx ]      = (float) ( $row['metrics']['keyEvents'] ?? 0 );
		$series[ $which ]['engagementRate'][ $idx ] = (float) ( $row['metrics']['engagementRate'] ?? 0 );
	}

	$dates = array();
	for ( $i = 0; $i < $days; $i++ ) {
		$dates[] = gmdate( 'Y-m-d', $starts['current'] + $i * DAY_IN_SECONDS );
	}

	$report = array(
		'totals' => $totals,
		'daily'  => array(
			'dates'    => $dates,
			'current'  => $series['current'],
			'previous' => $series['previous'],
		),
	);

	if ( isset( $named['channels'] ) ) {
		$report['channels']  = altmsa_parse_breakdown( $named['channels'], 'sessionDefaultChannelGroup', array( 'sessions', 'keyEvents', 'engagementRate', 'activeUsers' ), 12 );
		$report['pages']     = altmsa_parse_breakdown( $named['pages'], 'pagePath', array( 'screenPageViews', 'activeUsers', 'engagementRate', 'averageSessionDuration' ), 20, 'pageTitle' );
		$report['devices']   = altmsa_parse_breakdown( $named['devices'], 'deviceCategory', array( 'sessions', 'activeUsers', 'engagementRate', 'keyEvents' ), 5 );
		$report['countries'] = altmsa_parse_breakdown( $named['countries'] ?? array(), 'country', array( 'activeUsers', 'sessions', 'engagementRate', 'keyEvents' ), 120, 'countryId' );
		$report['sources']   = altmsa_parse_breakdown( $named['sources'] ?? array(), 'sessionSourceMedium', array( 'sessions', 'engagementRate', 'keyEvents' ), 15 );
		$report['landing']   = altmsa_parse_breakdown( $named['landing'] ?? array(), 'landingPage', array( 'sessions', 'engagementRate', 'keyEvents', 'newUsers' ), 15 );
		$report['events']    = altmsa_parse_breakdown( $named['events'] ?? array(), 'eventName', array( 'eventCount', 'keyEvents' ), 20 );
		$report['visitors']  = altmsa_parse_breakdown( $named['visitors'] ?? array(), 'newVsReturning', array( 'activeUsers', 'engagementRate', 'keyEvents', 'sessions' ), 5 );
		$report['cities']    = altmsa_parse_breakdown( $named['cities'] ?? array(), 'city', array( 'activeUsers', 'sessions' ), 25, 'countryId' );
		$report['regions']   = altmsa_parse_breakdown( $named['regions'] ?? array(), 'region', array( 'activeUsers', 'sessions' ), 150, 'countryId' );
		$report['browsers']  = altmsa_parse_breakdown( $named['browsers'] ?? array(), 'browser', array( 'sessions', 'activeUsers', 'engagementRate' ), 10 );
		$report['os']        = altmsa_parse_breakdown( $named['os'] ?? array(), 'operatingSystem', array( 'sessions', 'activeUsers', 'engagementRate' ), 10 );
		$report['hours']     = altmsa_parse_hours( $named['hours'] ?? array() );
	}

	return $report;
}

/**
 * Sessions by day of week (0 = Sunday) and hour, as a 7 x 24 grid.
 *
 * @param array $resp Response.
 * @return array
 */
function altmsa_parse_hours( $resp ) {
	$grid = array_fill( 0, 7, array_fill( 0, 24, 0 ) );
	$any  = false;
	foreach ( altmsa_rows( $resp ) as $row ) {
		$d = (int) ( $row['dims']['dayOfWeek'] ?? -1 );
		$h = (int) ( $row['dims']['hour'] ?? -1 );
		if ( $d >= 0 && $d < 7 && $h >= 0 && $h < 24 ) {
			$grid[ $d ][ $h ] += (float) ( $row['metrics']['sessions'] ?? 0 );
			$any               = true;
		}
	}
	return $any ? $grid : array();
}

/**
 * Collapse a two-range breakdown into rows of { name, cur{}, prev{} },
 * sorted by the first metric in the current period.
 *
 * @param array    $resp      Response.
 * @param string   $dimension Dimension name.
 * @param string[] $metrics   Metric names.
 * @param int      $keep      Rows to keep.
 * @return array
 */
function altmsa_parse_breakdown( $resp, $dimension, $metrics, $keep, $label_dim = '' ) {
	$short = array(
		'screenPageViews' => 'views',
		'activeUsers'     => 'users',
	);
	$rows  = array();

	foreach ( altmsa_rows( $resp ) as $row ) {
		$name = (string) ( $row['dims'][ $dimension ] ?? '' );
		if ( '' === $name ) {
			$name = '(not set)';
		}
		if ( ! isset( $rows[ $name ] ) ) {
			$blank         = array();
			foreach ( $metrics as $m ) {
				$blank[ $short[ $m ] ?? $m ] = 0;
			}
			$rows[ $name ] = array(
				'name' => $name,
				'cur'  => $blank,
				'prev' => $blank,
			);
		}
		$which = 'previous' === $row['range'] ? 'prev' : 'cur';
		if ( '' !== $label_dim && empty( $rows[ $name ]['label'] ) && ! empty( $row['dims'][ $label_dim ] ) && '(not set)' !== $row['dims'][ $label_dim ] ) {
			$rows[ $name ]['label'] = (string) $row['dims'][ $label_dim ];
		}
		// A path can appear once per title; add up counts, keep the rates of
		// the busiest row (rows arrive sorted by the first metric).
		$seen = ! empty( $rows[ $name ]['_seen'][ $which ] );
		foreach ( $metrics as $m ) {
			$k   = $short[ $m ] ?? $m;
			$val = (float) ( $row['metrics'][ $m ] ?? 0 );
			$is_rate = in_array( $m, array( 'engagementRate', 'averageSessionDuration', 'bounceRate' ), true );
			if ( ! $seen ) {
				$rows[ $name ][ $which ][ $k ] = $val;
			} elseif ( ! $is_rate ) {
				$rows[ $name ][ $which ][ $k ] += $val;
			}
		}
		$rows[ $name ]['_seen'][ $which ] = true;
	}

	foreach ( $rows as $n => $r ) {
		unset( $rows[ $n ]['_seen'] );
	}

	$sort = $short[ $metrics[0] ] ?? $metrics[0];
	usort(
		$rows,
		static function ( $a, $b ) use ( $sort ) {
			return $b['cur'][ $sort ] <=> $a['cur'][ $sort ];
		}
	);

	return array_slice( array_values( $rows ), 0, $keep );
}

/**
 * Realtime users, cached for one minute.
 *
 * @param string $site_id Property id.
 * @return int|WP_Error
 */
function altmsa_get_realtime( $site_id ) {
	$site = altmsa_get_site( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'altmsa_unknown_site', __( 'That site is not on the dashboard.', 'altima-multisite-analytics' ), array( 'status' => 404 ) );
	}
	if ( altmsa_is_demo() ) {
		return altmsa_demo_realtime( $site );
	}

	$key    = 'altmsa_rt_' . $site_id;
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return (int) $cached;
	}
	$users = altmsa_google_realtime_users( $site_id );
	if ( ! is_wp_error( $users ) ) {
		set_transient( $key, $users, MINUTE_IN_SECONDS );
	}
	return $users;
}
