<?php
/**
 * Google Search Console: list the user's verified sites, match each one to a
 * GA4 property by its website address, and fetch search performance (clicks,
 * impressions, CTR, average position, top queries, top pages, devices).
 *
 * Needs the webmasters.readonly permission. Connections made before Search
 * Console support simply show a "Connect Search Console" prompt instead.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALTMSA_GSC_API', 'https://www.googleapis.com/webmasters/v3/' );

/**
 * Normalise a host for matching: lower case, no "www.".
 *
 * @param string $host Host.
 * @return string
 */
function altmsa_gsc_host( $host ) {
	return preg_replace( '/^www\./', '', strtolower( trim( (string) $host ) ) );
}

/**
 * Search Console sites the connection can read, from Google.
 *
 * @return array|WP_Error List of { url, permission }.
 */
function altmsa_gsc_list_sites() {
	$res = altmsa_google_request( 'GET', ALTMSA_GSC_API . 'sites' );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$out = array();
	foreach ( (array) ( $res['siteEntry'] ?? array() ) as $entry ) {
		$level = (string) ( $entry['permissionLevel'] ?? '' );
		if ( 'siteUnverifiedUser' === $level || empty( $entry['siteUrl'] ) ) {
			continue;
		}
		$out[] = array(
			'url'        => (string) $entry['siteUrl'],
			'permission' => $level,
		);
	}
	usort(
		$out,
		static function ( $a, $b ) {
			return strcasecmp( $a['url'], $b['url'] );
		}
	);
	return $out;
}

/**
 * Cached list of Search Console sites (refreshed by altmsa_gsc_sync()).
 *
 * @return array
 */
function altmsa_gsc_sites() {
	if ( altmsa_is_demo() ) {
		$out = array();
		foreach ( altmsa_demo_sites() as $site ) {
			$out[] = array(
				'url'        => 'sc-domain:' . altmsa_gsc_host( wp_parse_url( $site['url'], PHP_URL_HOST ) ),
				'permission' => 'siteOwner',
			);
		}
		return $out;
	}
	$list = get_option( 'altmsa_gsc_sites', array() );
	return is_array( $list ) ? $list : array();
}

/**
 * Best Search Console property for a website address: a Domain property
 * (sc-domain:) first, then a URL-prefix property on the same host,
 * preferring https.
 *
 * @param string $url       Website URL.
 * @param array  $gsc_sites From altmsa_gsc_sites().
 * @return string Search Console site URL, or ''.
 */
function altmsa_gsc_match( $url, $gsc_sites ) {
	$host = altmsa_gsc_host( wp_parse_url( (string) $url, PHP_URL_HOST ) );
	if ( '' === $host ) {
		return '';
	}

	$best  = '';
	$score = 0;
	foreach ( $gsc_sites as $entry ) {
		$candidate = $entry['url'];
		if ( 0 === strpos( $candidate, 'sc-domain:' ) ) {
			$domain = altmsa_gsc_host( substr( $candidate, 10 ) );
			// The domain itself, or a parent domain of the site's host.
			if ( $domain === $host || ( strlen( $host ) > strlen( $domain ) && substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) ) {
				$s = $domain === $host ? 100 : 80;
			} else {
				continue;
			}
		} else {
			$parts = wp_parse_url( $candidate );
			if ( empty( $parts['host'] ) || altmsa_gsc_host( $parts['host'] ) !== $host ) {
				continue;
			}
			$s  = 'https' === ( $parts['scheme'] ?? '' ) ? 60 : 50;
			$s -= ( isset( $parts['path'] ) && '/' !== $parts['path'] ) ? 20 : 0; // Sub-folder properties rank lower.
		}
		if ( $s > $score ) {
			$score = $s;
			$best  = $candidate;
		}
	}
	return $best;
}

/**
 * Refresh the Search Console list and auto-match sites that have no manual
 * choice. A site the admin set by hand (gsc_auto = 0) is never changed.
 *
 * @return int|WP_Error Number of Search Console sites found.
 */
function altmsa_gsc_sync() {
	if ( altmsa_is_demo() || ! altmsa_has_gsc_scope() ) {
		return 0;
	}
	$list = altmsa_gsc_list_sites();
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	update_option( 'altmsa_gsc_sites', $list, false );

	$sites = get_option( 'altmsa_sites', array() );
	if ( is_array( $sites ) ) {
		foreach ( $sites as $id => $site ) {
			$manual = isset( $site['gsc_auto'] ) && ! $site['gsc_auto'];
			if ( ! $manual ) {
				$sites[ $id ]['gsc']      = altmsa_gsc_match( $site['url'] ?? '', $list );
				$sites[ $id ]['gsc_auto'] = 1;
			}
		}
		altmsa_save_sites( $sites );
	}
	return count( $list );
}

/**
 * Run one Search Analytics query.
 *
 * @param string $property Search Console site URL (sc-domain:… or https://…/).
 * @param array  $body     Query body.
 * @return array|WP_Error Rows.
 */
function altmsa_gsc_query( $property, $body ) {
	$res = altmsa_google_request(
		'POST',
		ALTMSA_GSC_API . 'sites/' . rawurlencode( $property ) . '/searchAnalytics/query',
		array_merge( array( 'dataState' => 'all' ), $body )
	);
	if ( is_wp_error( $res ) ) {
		$data = $res->get_error_data();
		if ( is_array( $data ) && 403 === (int) ( $data['status'] ?? 0 ) ) {
			return new WP_Error( 'altmsa_gsc_403', __( 'The connected Google account cannot read this Search Console property. Add it as a user in Search Console (Settings → Users and permissions), or pick a different property on the Sites screen.', 'altima-multisite-analytics' ) );
		}
		return $res;
	}
	return (array) ( $res['rows'] ?? array() );
}

/**
 * Empty search totals.
 *
 * @return array
 */
function altmsa_gsc_empty_totals() {
	return array(
		'clicks'      => 0,
		'impressions' => 0,
		'ctr'         => 0,
		'position'    => 0,
	);
}

/**
 * Totals from rows: sums for clicks and impressions, CTR from those, and an
 * impression-weighted average position (how Search Console itself averages).
 *
 * @param array $rows Rows with clicks, impressions, position.
 * @return array
 */
function altmsa_gsc_totals( $rows ) {
	$t   = altmsa_gsc_empty_totals();
	$pos = 0;
	foreach ( $rows as $r ) {
		$t['clicks']      += (float) ( $r['clicks'] ?? 0 );
		$t['impressions'] += (float) ( $r['impressions'] ?? 0 );
		$pos              += (float) ( $r['position'] ?? 0 ) * (float) ( $r['impressions'] ?? 0 );
	}
	$t['ctr']      = $t['impressions'] > 0 ? $t['clicks'] / $t['impressions'] : 0;
	$t['position'] = $t['impressions'] > 0 ? $pos / $t['impressions'] : 0;
	return $t;
}

/**
 * Turn current and previous rows keyed by one dimension into
 * [ { name, cur{}, prev{} } ], sorted by current clicks then impressions.
 *
 * @param array $cur  Current rows.
 * @param array $prev Previous rows.
 * @param int   $keep Rows to keep.
 * @return array
 */
function altmsa_gsc_merge( $cur, $prev, $keep ) {
	$rows = array();
	foreach ( array( 'cur' => $cur, 'prev' => $prev ) as $which => $list ) {
		foreach ( $list as $r ) {
			$name = (string) ( $r['keys'][0] ?? '' );
			if ( ! isset( $rows[ $name ] ) ) {
				$rows[ $name ] = array(
					'name' => $name,
					'cur'  => altmsa_gsc_empty_totals(),
					'prev' => altmsa_gsc_empty_totals(),
				);
			}
			$rows[ $name ][ $which ] = array(
				'clicks'      => (float) ( $r['clicks'] ?? 0 ),
				'impressions' => (float) ( $r['impressions'] ?? 0 ),
				'ctr'         => (float) ( $r['ctr'] ?? 0 ),
				'position'    => (float) ( $r['position'] ?? 0 ),
			);
		}
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return array( $b['cur']['clicks'], $b['cur']['impressions'] ) <=> array( $a['cur']['clicks'], $a['cur']['impressions'] );
		}
	);
	return array_slice( array_values( $rows ), 0, $keep );
}

/**
 * Daily series aligned by day offset, like the Analytics series.
 *
 * @param array  $rows  Rows with keys[0] = Y-m-d.
 * @param string $start Range start (Y-m-d).
 * @param int    $days  Days in range.
 * @return array { clicks[], impressions[] }
 */
function altmsa_gsc_daily( $rows, $start, $days ) {
	$out = array(
		'clicks'      => array_fill( 0, $days, 0 ),
		'impressions' => array_fill( 0, $days, 0 ),
	);
	$t0  = strtotime( $start . ' 00:00:00 UTC' );
	foreach ( $rows as $r ) {
		$idx = (int) round( ( strtotime( (string) ( $r['keys'][0] ?? '' ) . ' 00:00:00 UTC' ) - $t0 ) / DAY_IN_SECONDS );
		if ( $idx >= 0 && $idx < $days ) {
			$out['clicks'][ $idx ]      = (float) ( $r['clicks'] ?? 0 );
			$out['impressions'][ $idx ] = (float) ( $r['impressions'] ?? 0 );
		}
	}
	return $out;
}

/**
 * Search performance for one site.
 *
 * @param array  $site  Site (needs 'gsc').
 * @param string $type  'summary' or 'detail'.
 * @param array  $range Range.
 * @return array|WP_Error
 */
function altmsa_gsc_report( $site, $type, $range ) {
	$property = (string) ( $site['gsc'] ?? '' );
	$days     = (int) $range['days'];
	$q        = static function ( $which, $dims, $limit ) use ( $property, $range ) {
		$body = array(
			'startDate' => $range[ $which ]['start'],
			'endDate'   => $range[ $which ]['end'],
			'rowLimit'  => $limit,
		);
		if ( $dims ) {
			$body['dimensions'] = $dims;
		}
		return altmsa_gsc_query( $property, $body );
	};

	$cur_daily  = $q( 'current', array( 'date' ), 1000 );
	if ( is_wp_error( $cur_daily ) ) {
		return $cur_daily;
	}
	$prev_daily = $q( 'previous', array( 'date' ), 1000 );
	if ( is_wp_error( $prev_daily ) ) {
		return $prev_daily;
	}

	$out = array(
		'property' => $property,
		'totals'   => array(
			'current'  => altmsa_gsc_totals( $cur_daily ),
			'previous' => altmsa_gsc_totals( $prev_daily ),
		),
		'daily'    => array(
			'current'  => altmsa_gsc_daily( $cur_daily, $range['current']['start'], $days ),
			'previous' => altmsa_gsc_daily( $prev_daily, $range['previous']['start'], $days ),
		),
	);

	if ( 'detail' === $type ) {
		foreach ( array( 'queries' => 'query', 'pages' => 'page' ) as $key => $dim ) {
			$c = $q( 'current', array( $dim ), 250 );
			$p = $q( 'previous', array( $dim ), 250 );
			$out[ $key ] = ( is_wp_error( $c ) || is_wp_error( $p ) ) ? array() : altmsa_gsc_merge( $c, $p, 'queries' === $key ? 50 : 25 );
		}
		$dev            = $q( 'current', array( 'device' ), 10 );
		$out['devices'] = is_wp_error( $dev ) ? array() : altmsa_gsc_merge( $dev, array(), 5 );
	}

	return $out;
}

/**
 * Add search data (or the reason it is missing) to a report.
 *
 * @param array  $report Report.
 * @param array  $site   Site.
 * @param string $type   Report type.
 * @param array  $range  Range.
 * @return array
 */
function altmsa_attach_search( $report, $site, $type, $range ) {
	if ( altmsa_is_demo() ) {
		$report['search'] = altmsa_demo_search( $site, $type, $range );
		return $report;
	}
	if ( ! altmsa_has_gsc_scope() ) {
		$report['search'] = array( 'status' => 'no-scope' );
		return $report;
	}
	if ( '' === (string) ( $site['gsc'] ?? '' ) ) {
		$report['search'] = array( 'status' => 'not-mapped' );
		return $report;
	}
	$search = altmsa_gsc_report( $site, $type, $range );
	$report['search'] = is_wp_error( $search )
		? array(
			'status'  => 'error',
			'message' => $search->get_error_message(),
		)
		: array_merge( array( 'status' => 'ok' ), $search );
	return $report;
}
