<?php
/**
 * Demo mode: six invented sites with deterministic, realistic numbers so the
 * dashboard and every insight rule can be seen before Google is connected.
 * Every screen shows a "Demo data" banner while this is on.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Demo site profiles. Each one is shaped to trigger different insights.
 *
 * @return array
 */
function altmsa_demo_profiles() {
	return array(
		'100000001' => array(
			'name'   => 'Bella Cucina Restaurant',
			'url'    => 'https://bellacucina.example',
			'group'  => 'Hospitality',
			'base'   => 420,
			'growth' => 0.24,
			'mobile' => 0.74,
			'mobile_eng' => 0.42,
			'organic_shift' => 0.0,
			'broken_days'   => 0,
			'spam'   => false,
			'store'  => false,
			'conv'   => 0.035,
		),
		'100000002' => array(
			'name'   => 'Harbor Dental Group',
			'url'    => 'https://harbordental.example',
			'group'  => 'Healthcare',
			'base'   => 310,
			'growth' => -0.09,
			'mobile' => 0.55,
			'mobile_eng' => 0.61,
			'organic_shift' => -0.34,
			'broken_days'   => 0,
			'spam'   => false,
			'store'  => false,
			'conv'   => 0.05,
		),
		'100000003' => array(
			'name'   => 'Peak Fitness Studio',
			'url'    => 'https://peakfitness.example',
			'group'  => 'Health & fitness',
			'base'   => 260,
			'growth' => 0.03,
			'mobile' => 0.68,
			'mobile_eng' => 0.58,
			'organic_shift' => 0.0,
			'broken_days'   => 4,
			'spam'   => false,
			'store'  => false,
			'conv'   => 0.03,
		),
		'100000004' => array(
			'name'   => 'Northwind Outdoor Store',
			'url'    => 'https://northwind.example',
			'group'  => 'Retail',
			'base'   => 1350,
			'growth' => 0.06,
			'mobile' => 0.61,
			'mobile_eng' => 0.55,
			'organic_shift' => 0.08,
			'broken_days'   => 0,
			'spam'   => false,
			'store'  => true,
			'conv'   => 0.012,
		),
		'100000005' => array(
			'name'   => 'Altima Web',
			'url'    => 'https://altimaweb.com',
			'group'  => 'Agency',
			'base'   => 140,
			'growth' => 0.11,
			'mobile' => 0.42,
			'mobile_eng' => 0.57,
			'organic_shift' => 0.15,
			'broken_days'   => 0,
			'spam'   => true,
			'store'  => false,
			'conv'   => 0.04,
		),
		'100000006' => array(
			'name'   => 'Greenleaf Landscaping',
			'url'    => 'https://greenleaf.example',
			'group'  => 'Home services',
			'base'   => 75,
			'growth' => -0.27,
			'mobile' => 0.63,
			'mobile_eng' => 0.6,
			'organic_shift' => -0.05,
			'broken_days'   => 0,
			'spam'   => false,
			'store'  => false,
			'conv'   => 0.06,
		),
	);
}

/**
 * Demo registry in the same shape as the real one.
 *
 * @return array
 */
function altmsa_demo_sites() {
	$out = array();
	foreach ( altmsa_demo_profiles() as $id => $p ) {
		$out[ $id ] = array(
			'id'           => $id,
			'name'         => $p['name'],
			'label'        => '',
			'url'          => $p['url'],
			'group'        => $p['group'],
			'account'      => '900000001',
			'account_name' => 'Demo agency account',
			'enabled'      => 1,
			'missing'      => 0,
		);
	}
	return $out;
}

/**
 * Small deterministic random generator (0..1), seeded per site and day, so
 * the same date always shows the same number.
 *
 * @param string $seed Seed text.
 * @return float
 */
function altmsa_demo_rand( $seed ) {
	return ( hexdec( substr( md5( $seed ), 0, 8 ) ) % 100000 ) / 100000;
}

/**
 * Users for one demo site on one date.
 *
 * @param array  $p        Profile.
 * @param string $id       Site id.
 * @param string $date     Y-m-d.
 * @param float  $period   0 = previous period, 1 = current period.
 * @param int    $from_end Days before the end of the current period.
 * @return float
 */
function altmsa_demo_day_users( $p, $id, $date, $period, $from_end ) {
	if ( $period >= 1 && $from_end < $p['broken_days'] ) {
		return 0; // Tracking "breaks" for the last few days.
	}
	$ts      = strtotime( $date . ' 00:00:00 UTC' );
	$weekday = (int) gmdate( 'N', $ts );
	$week    = $weekday >= 6 ? ( $p['store'] ? 1.12 : 0.72 ) : 1.0;
	$noise   = 0.85 + 0.3 * altmsa_demo_rand( $id . $date );
	$trend   = $period >= 1 ? ( 1 + $p['growth'] ) : 1.0;
	return round( $p['base'] * $week * $noise * $trend );
}

/**
 * Build a demo report in the normalised shape.
 *
 * @param array  $site  Site.
 * @param string $type  'summary' or 'detail'.
 * @param array  $range Range.
 * @return array
 */
function altmsa_demo_report( $site, $type, $range ) {
	$id   = (string) $site['id'];
	$all  = altmsa_demo_profiles();
	$p    = $all[ $id ];
	$days = (int) $range['days'];

	$series = array();
	$totals = array();
	$dates  = array();

	foreach ( array( 'current', 'previous' ) as $which ) {
		$start = strtotime( $range[ $which ]['start'] . ' 00:00:00 UTC' );
		$s     = array(
			'users'          => array(),
			'sessions'       => array(),
			'views'          => array(),
			'keyEvents'      => array(),
			'engagementRate' => array(),
		);
		$eng_base = $p['mobile'] * $p['mobile_eng'] + ( 1 - $p['mobile'] ) * 0.66;

		for ( $i = 0; $i < $days; $i++ ) {
			$date  = gmdate( 'Y-m-d', $start + $i * DAY_IN_SECONDS );
			$users = altmsa_demo_day_users( $p, $id, $date, 'current' === $which ? 1 : 0, $days - 1 - $i );
			$sess  = round( $users * ( 1.22 + 0.1 * altmsa_demo_rand( 's' . $id . $date ) ) );
			$conv  = 'current' === $which && $p['store'] ? $p['conv'] * 0.7 : $p['conv'];

			$s['users'][]          = $users;
			$s['sessions'][]       = $sess;
			$s['views'][]          = round( $sess * ( 2.1 + 0.6 * altmsa_demo_rand( 'v' . $id . $date ) ) );
			$s['keyEvents'][]      = round( $sess * $conv * ( 0.7 + 0.6 * altmsa_demo_rand( 'k' . $id . $date ) ) );
			$s['engagementRate'][] = $users > 0 ? round( $eng_base * ( 0.92 + 0.16 * altmsa_demo_rand( 'e' . $id . $date ) ), 4 ) : 0;

			if ( 'current' === $which ) {
				$dates[] = $date;
			}
		}

		$sum_users = array_sum( $s['users'] );
		$sum_sess  = array_sum( $s['sessions'] );
		$eng       = $sum_sess > 0 ? $eng_base * ( 'current' === $which && $p['spam'] ? 0.9 : 1 ) : 0;

		$totals[ $which ] = array(
			'users'          => round( $sum_users * 0.82 ), // Users repeat across days.
			'newUsers'       => round( $sum_users * 0.66 ),
			'sessions'       => $sum_sess,
			'views'          => array_sum( $s['views'] ),
			'engagementRate' => round( $eng, 4 ),
			'avgDuration'    => $sum_sess > 0 ? round( 70 + 90 * $eng ) : 0,
			'keyEvents'      => array_sum( $s['keyEvents'] ),
			'bounceRate'     => $sum_sess > 0 ? round( 1 - $eng, 4 ) : 0,
			'revenue'        => $p['store'] ? round( array_sum( $s['keyEvents'] ) * 84.5, 2 ) : 0,
		);
		$series[ $which ] = $s;
	}

	$report = array(
		'totals' => $totals,
		'daily'  => array(
			'dates'    => $dates,
			'current'  => $series['current'],
			'previous' => $series['previous'],
		),
	);

	if ( 'detail' === $type ) {
		$report = array_merge( $report, altmsa_demo_breakdowns( $p, $id, $totals ) );
	}

	return $report;
}

/**
 * Split totals into a breakdown by share.
 *
 * @param array $shares    Name => [ current share, previous share, engagement ].
 * @param array $totals    Totals for both periods.
 * @param array $metrics   Our metric keys to fill ('sessions', 'users', 'views', 'keyEvents').
 * @param float $conv      Conversion rate per session.
 * @return array
 */
function altmsa_demo_split( $shares, $totals, $metrics, $conv ) {
	$rows = array();
	foreach ( $shares as $name => $s ) {
		$row = array(
			'name' => $name,
			'cur'  => array(),
			'prev' => array(),
		);
		foreach ( array( 'cur' => 'current', 'prev' => 'previous' ) as $short => $which ) {
			$share = 'cur' === $short ? $s[0] : $s[1];
			foreach ( $metrics as $m ) {
				$base = 'keyEvents' === $m ? $totals[ $which ]['sessions'] * $conv * ( $s[3] ?? 1 ) : $totals[ $which ][ $m ];
				$row[ $short ][ $m ] = round( $base * $share );
			}
			$row[ $short ]['engagementRate'] = $s[2];
		}
		if ( isset( $s[4] ) ) {
			$row['label'] = $s[4];
		}
		$rows[] = $row;
	}
	usort(
		$rows,
		static function ( $a, $b ) use ( $metrics ) {
			return $b['cur'][ $metrics[0] ] <=> $a['cur'][ $metrics[0] ];
		}
	);
	return $rows;
}

/**
 * Channels, pages, devices, countries and sources for a demo site.
 *
 * @param array  $p      Profile.
 * @param string $id     Site id.
 * @param array  $totals Totals.
 * @return array
 */
function altmsa_demo_breakdowns( $p, $id, $totals ) {
	$org_now  = 0.44 * ( 1 + $p['organic_shift'] );
	$channels = array(
		'Organic Search' => array( $org_now, 0.44, 0.64, 1.2 ),
		'Direct'         => array( 0.24, 0.24, 0.58, 1.1 ),
		'Organic Social' => array( $p['mobile'] > 0.7 ? 0.17 : 0.09, 0.1, 0.47, 0.5 ),
		'Referral'       => array( $p['spam'] ? 0.16 : 0.06, 0.06, $p['spam'] ? 0.21 : 0.61, 0.6 ),
		'Paid Search'    => array( $p['store'] ? 0.12 : 0.04, $p['store'] ? 0.12 : 0.05, 0.55, 1.4 ),
		'Email'          => array( 0.03, 0.03, 0.71, 1.8 ),
	);
	$devices  = array(
		'mobile'  => array( $p['mobile'], $p['mobile'] - 0.02, $p['mobile_eng'], 0.75 ),
		'desktop' => array( 0.94 - $p['mobile'], 0.96 - $p['mobile'], 0.68, 1.5 ),
		'tablet'  => array( 0.06, 0.06, 0.6, 1 ),
	);
	$countries = array(
		'United States'  => array( 0.71, 0.7, 0.62, 1.1, 'US' ),
		'Canada'         => array( 0.08, 0.08, 0.6, 1, 'CA' ),
		'United Kingdom' => array( 0.05, 0.05, 0.58, 0.9, 'GB' ),
		'India'          => array( 0.04, 0.03, 0.41, 0.3, 'IN' ),
		'Germany'        => array( 0.02, 0.02, 0.55, 0.8, 'DE' ),
		'Australia'      => array( 0.018, 0.017, 0.6, 0.9, 'AU' ),
		'Mexico'         => array( 0.014, 0.012, 0.52, 0.6, 'MX' ),
		'France'         => array( 0.012, 0.012, 0.54, 0.7, 'FR' ),
		'Brazil'         => array( 0.01, 0.009, 0.48, 0.5, 'BR' ),
		'Philippines'    => array( 0.009, 0.006, 0.39, 0.2, 'PH' ),
		'Ireland'        => array( 0.007, 0.007, 0.6, 0.9, 'IE' ),
		'Netherlands'    => array( 0.006, 0.006, 0.57, 0.8, 'NL' ),
		'Spain'          => array( 0.005, 0.005, 0.53, 0.6, 'ES' ),
		'Japan'          => array( 0.004, 0.004, 0.5, 0.5, 'JP' ),
		'South Africa'   => array( 0.003, 0.003, 0.5, 0.4, 'ZA' ),
	);

	$page_sets = array(
		'100000001' => array( '/' => 0.31, '/menu/' => 0.27, '/reservations/' => 0.14, '/private-events/' => 0.06, '/about/' => 0.04, '/blog/fall-truffle-menu/' => 0.05 ),
		'100000002' => array( '/' => 0.28, '/services/teeth-whitening/' => 0.13, '/book-appointment/' => 0.11, '/insurance/' => 0.08, '/blog/invisalign-cost/' => 0.09, '/contact/' => 0.05 ),
		'100000003' => array( '/' => 0.3, '/schedule/' => 0.24, '/memberships/' => 0.15, '/trainers/' => 0.08, '/free-trial/' => 0.07 ),
		'100000004' => array( '/' => 0.18, '/collections/tents/' => 0.12, '/collections/jackets/' => 0.11, '/cart/' => 0.07, '/products/alpine-2p-tent/' => 0.06, '/checkout/' => 0.03, '/blog/winter-camping-checklist/' => 0.05 ),
		'100000005' => array( '/' => 0.33, '/services/website-design/' => 0.15, '/work/' => 0.12, '/contact/' => 0.07, '/blog/' => 0.06 ),
		'100000006' => array( '/' => 0.36, '/services/lawn-care/' => 0.15, '/services/hardscaping/' => 0.11, '/quote/' => 0.08, '/gallery/' => 0.07 ),
	);
	$pages = array();
	$i     = 0;
	foreach ( $page_sets[ $id ] as $path => $share ) {
		$prev_share = $share;
		if ( 1 === $i && $p['organic_shift'] < -0.2 ) {
			$prev_share = $share * 1.9; // A key landing page lost rankings.
		}
		if ( 2 === $i && $p['growth'] > 0.2 ) {
			$share *= 1.6; // A page took off.
		}
		$pages[ $path ] = array( $share, $prev_share, 0.5 + 0.25 * altmsa_demo_rand( 'p' . $id . $path ) );
		++$i;
	}

	$sources = array(
		'google / organic'  => array( $org_now * 0.93, 0.41, 0.64, 1.2 ),
		'(direct) / (none)' => array( 0.24, 0.24, 0.58, 1.1 ),
		'facebook.com / referral' => array( 0.05, 0.05, 0.47, 0.5 ),
		'bing / organic'    => array( 0.03, 0.03, 0.62, 1 ),
	);
	if ( $p['spam'] ) {
		$sources['traffic-bot-seo.xyz / referral'] = array( 0.1, 0.0, 0.03, 0 );
	}
	if ( $p['store'] ) {
		$sources['google / cpc'] = array( 0.12, 0.12, 0.55, 1.4 );
	}

	$conv = $p['conv'];

	$page_rows = altmsa_demo_split( $pages, $totals, array( 'views', 'users' ), $conv );
	foreach ( $page_rows as $i => $row ) {
		$slug                       = trim( $row['name'], '/' );
		$page_rows[ $i ]['label']   = '' === $slug ? $p['name'] . ' | Home' : ucwords( str_replace( array( '-', '/' ), array( ' ', ' – ' ), $slug ) ) . ' | ' . $p['name'];
		$page_rows[ $i ]['cur']['averageSessionDuration'] = 45 + 120 * altmsa_demo_rand( 'd' . $id . $row['name'] );
	}

	$landing = array();
	foreach ( array_slice( $pages, 0, 5, true ) as $path => $sh ) {
		$landing[ $path ] = array( $sh[0] * 1.3, $sh[1] * 1.3, $sh[2], 1.1 );
	}
	$events = array(
		'page_view'         => array( 2.2, 2.1, 0, 0 ),
		'session_start'     => array( 1.0, 1.0, 0, 0 ),
		'user_engagement'   => array( 0.8, 0.8, 0, 0 ),
		'scroll'            => array( 0.45, 0.44, 0, 0 ),
		'click'             => array( 0.12, 0.12, 0, 0 ),
		$p['store'] ? 'purchase' : 'generate_lead' => array( $conv, $conv, 0, 1 ),
		'form_start'        => array( $conv * 3, $conv * 3, 0, 0 ),
	);
	$event_rows = array();
	foreach ( $events as $name => $e ) {
		$event_rows[] = array(
			'name' => $name,
			'cur'  => array( 'eventCount' => round( $totals['current']['sessions'] * $e[0] ), 'keyEvents' => $e[3] ? $totals['current']['keyEvents'] : 0 ),
			'prev' => array( 'eventCount' => round( $totals['previous']['sessions'] * $e[1] ), 'keyEvents' => $e[3] ? $totals['previous']['keyEvents'] : 0 ),
		);
	}
	$cities = array(
		'New York' => array( 0.14, 0.14, 0, 1, 'US' ), 'Boston' => array( 0.11, 0.1, 0, 1, 'US' ), 'Chicago' => array( 0.07, 0.07, 0, 1, 'US' ),
		'Los Angeles' => array( 0.06, 0.06, 0, 1, 'US' ), 'Toronto' => array( 0.05, 0.05, 0, 1, 'CA' ), 'London' => array( 0.04, 0.04, 0, 1, 'GB' ),
		'Nashua' => array( 0.035, 0.03, 0, 1, 'US' ), 'Miami' => array( 0.03, 0.03, 0, 1, 'US' ), 'Seattle' => array( 0.025, 0.024, 0, 1, 'US' ),
		'Dallas' => array( 0.022, 0.02, 0, 1, 'US' ), 'Mumbai' => array( 0.018, 0.015, 0, 1, 'IN' ), 'Sydney' => array( 0.012, 0.012, 0, 1, 'AU' ),
	);
	$state_shares = array(
		'New York' => 0.17, 'Massachusetts' => 0.14, 'California' => 0.11, 'New Hampshire' => 0.07, 'Illinois' => 0.06, 'Texas' => 0.06,
		'Florida' => 0.05, 'New Jersey' => 0.04, 'Pennsylvania' => 0.035, 'Washington' => 0.03, 'Georgia' => 0.025, 'Connecticut' => 0.025,
		'Ohio' => 0.02, 'Michigan' => 0.02, 'Virginia' => 0.02, 'North Carolina' => 0.018, 'Colorado' => 0.016, 'Arizona' => 0.014,
		'Maine' => 0.012, 'Vermont' => 0.01, 'Rhode Island' => 0.01, 'Maryland' => 0.01, 'Minnesota' => 0.009, 'Oregon' => 0.008,
		'Tennessee' => 0.008, 'Missouri' => 0.006, 'Wisconsin' => 0.006, 'Indiana' => 0.005, 'Utah' => 0.004, 'Nevada' => 0.004,
	);
	$regions = array();
	foreach ( $state_shares as $st => $sh ) {
		$regions[ $st ] = array( $sh * 0.71, $sh * 0.7 * ( 0.9 + 0.2 * altmsa_demo_rand( 'r' . $id . $st ) ), 0, 1, 'US' );
	}
	$regions['Ontario']          = array( 0.05, 0.05, 0, 1, 'CA' );
	$regions['England']          = array( 0.04, 0.04, 0, 1, 'GB' );
	$browsers = array(
		'Chrome' => array( 0.52, 0.53, 0.63 ), 'Safari' => array( 0.3, 0.29, 0.6 ), 'Edge' => array( 0.08, 0.08, 0.66 ),
		'Firefox' => array( 0.04, 0.04, 0.64 ), 'Samsung Internet' => array( 0.03, 0.03, 0.55 ), 'Android Webview' => array( 0.02, 0.02, 0.42 ),
	);
	$os = array(
		'iOS' => array( $p['mobile'] * 0.55, $p['mobile'] * 0.55, $p['mobile_eng'] ), 'Android' => array( $p['mobile'] * 0.45, $p['mobile'] * 0.45, $p['mobile_eng'] - 0.03 ),
		'Windows' => array( ( 1 - $p['mobile'] ) * 0.62, ( 1 - $p['mobile'] ) * 0.63, 0.67 ), 'Macintosh' => array( ( 1 - $p['mobile'] ) * 0.3, ( 1 - $p['mobile'] ) * 0.29, 0.69 ),
		'Linux' => array( ( 1 - $p['mobile'] ) * 0.05, ( 1 - $p['mobile'] ) * 0.05, 0.58 ), 'Chrome OS' => array( ( 1 - $p['mobile'] ) * 0.03, ( 1 - $p['mobile'] ) * 0.03, 0.6 ),
	);
	// Sessions by weekday and hour: business hours for most sites, evenings for shops.
	$hours = array();
	$total = (float) $totals['current']['sessions'];
	$wsum  = 0;
	$w     = array();
	for ( $d = 0; $d < 7; $d++ ) {
		for ( $h = 0; $h < 24; $h++ ) {
			$day  = ( 0 === $d || 6 === $d ) ? ( $p['store'] ? 1.1 : 0.55 ) : 1;
			$peak = $p['store'] ? exp( -pow( ( $h - 20 ) / 3.2, 2 ) ) * 1.2 + exp( -pow( ( $h - 12 ) / 2.5, 2 ) ) * 0.6 : exp( -pow( ( $h - 11 ) / 3.5, 2 ) ) + exp( -pow( ( $h - 19 ) / 2.5, 2 ) ) * 0.45;
			$v    = $day * ( 0.04 + $peak ) * ( 0.85 + 0.3 * altmsa_demo_rand( 'h' . $id . $d . '-' . $h ) );
			$w[ $d ][ $h ] = $v;
			$wsum         += $v;
		}
	}
	for ( $d = 0; $d < 7; $d++ ) {
		for ( $h = 0; $h < 24; $h++ ) {
			$hours[ $d ][ $h ] = round( $w[ $d ][ $h ] / $wsum * $total );
		}
	}

	return array(
		'landing'   => altmsa_demo_split( $landing, $totals, array( 'sessions', 'keyEvents', 'newUsers' ), $conv ),
		'events'    => $event_rows,
		'visitors'  => altmsa_demo_split(
			array(
				'new'       => array( 0.66, 0.68, $p['mobile_eng'] - 0.04, 0.7 ),
				'returning' => array( 0.34, 0.32, 0.72, 1.8 ),
			),
			$totals,
			array( 'users', 'keyEvents', 'sessions' ),
			$conv
		),
		'cities'    => altmsa_demo_split( $cities, $totals, array( 'users', 'sessions' ), $conv ),
		'channels'  => altmsa_demo_split( $channels, $totals, array( 'sessions', 'keyEvents', 'users' ), $conv ),
		'pages'     => $page_rows,
		'devices'   => altmsa_demo_split( $devices, $totals, array( 'sessions', 'users', 'keyEvents' ), $conv ),
		'countries' => altmsa_demo_split( $countries, $totals, array( 'users', 'sessions', 'keyEvents' ), $conv ),
		'regions'   => altmsa_demo_split( $regions, $totals, array( 'users', 'sessions' ), $conv ),
		'browsers'  => altmsa_demo_split( $browsers, $totals, array( 'sessions', 'users' ), $conv ),
		'os'        => altmsa_demo_split( $os, $totals, array( 'sessions', 'users' ), $conv ),
		'hours'     => $hours,
		'sources'   => altmsa_demo_split( $sources, $totals, array( 'sessions', 'keyEvents' ), $conv ),
	);
}

/**
 * Demo realtime users.
 *
 * @param array $site Site.
 * @return int
 */
function altmsa_demo_realtime( $site ) {
	$all = altmsa_demo_profiles();
	$p   = $all[ (string) $site['id'] ];
	if ( $p['broken_days'] > 0 ) {
		return 0;
	}
	return (int) round( $p['base'] / 60 * ( 0.6 + 0.8 * altmsa_demo_rand( $site['id'] . gmdate( 'YmdHi' ) ) ) );
}

/**
 * Demo Search Console data, consistent with the demo Analytics numbers.
 *
 * @param array  $site  Site.
 * @param string $type  'summary' or 'detail'.
 * @param array  $range Range.
 * @return array
 */
function altmsa_demo_search( $site, $type, $range ) {
	$id   = (string) $site['id'];
	$all  = altmsa_demo_profiles();
	$p    = $all[ $id ];
	$days = (int) $range['days'];

	$out = array(
		'status'   => 'ok',
		'property' => 'sc-domain:' . altmsa_gsc_host( wp_parse_url( $p['url'], PHP_URL_HOST ) ),
		'totals'   => array(),
		'daily'    => array(),
	);

	foreach ( array( 'current', 'previous' ) as $which ) {
		$start  = strtotime( $range[ $which ]['start'] . ' 00:00:00 UTC' );
		$shift  = 'current' === $which ? ( 1 + $p['organic_shift'] ) * ( 1 + $p['growth'] * 0.5 ) : 1;
		$clicks = array();
		$impr   = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$date      = gmdate( 'Y-m-d', $start + $i * DAY_IN_SECONDS );
			$c         = round( $p['base'] * 0.36 * $shift * ( 0.8 + 0.4 * altmsa_demo_rand( 'gc' . $id . $date ) ) );
			$clicks[]  = $c;
			$impr[]    = round( $c * ( 24 + 10 * altmsa_demo_rand( 'gi' . $id . $date ) ) );
		}
		$sum_c = array_sum( $clicks );
		$sum_i = array_sum( $impr );
		$out['daily'][ $which ]  = array(
			'clicks'      => $clicks,
			'impressions' => $impr,
		);
		$out['totals'][ $which ] = array(
			'clicks'      => $sum_c,
			'impressions' => $sum_i,
			'ctr'         => $sum_i > 0 ? $sum_c / $sum_i : 0,
			'position'    => round( 11.5 - 3 * $p['organic_shift'] + ( 'current' === $which ? 0 : -0.4 ), 1 ),
		);
	}

	if ( 'detail' !== $type ) {
		return $out;
	}

	$words = array(
		'100000001' => array( 'italian restaurant near me', 'bella cucina', 'best pasta downtown', 'truffle menu', 'private dining room', 'restaurant reservations tonight', 'gluten free italian', 'wine bar' ),
		'100000002' => array( 'teeth whitening cost', 'dentist near me', 'invisalign cost', 'emergency dentist', 'harbor dental', 'dental implants price', 'kids dentist', 'dentist that takes insurance' ),
		'100000003' => array( 'gym near me', 'peak fitness', 'personal trainer', 'hiit classes', 'gym membership price', 'yoga classes', 'free trial gym', '24 hour gym' ),
		'100000004' => array( '2 person tent', 'winter jacket men', 'northwind outdoor', 'camping gear store', 'hiking boots', 'winter camping checklist', 'sleeping bag -20', 'backpacking tent ultralight' ),
		'100000005' => array( 'web design agency', 'wordpress developer', 'altima web', 'small business website', 'website redesign cost', 'seo services', 'ecommerce website design', 'web design boston' ),
		'100000006' => array( 'landscaping near me', 'lawn care service', 'greenleaf landscaping', 'hardscaping cost', 'patio installation', 'garden design', 'leaf removal', 'snow removal service' ),
	);
	$tot_c = $out['totals']['current']['clicks'];
	$tot_p = $out['totals']['previous']['clicks'];
	$q     = array();
	foreach ( $words[ $id ] as $i => $term ) {
		$share  = 0.32 / ( $i + 1 );
		$pos    = 2 + $i * 1.9 + 3 * altmsa_demo_rand( 'qp' . $id . $term );
		$cur_c  = round( $tot_c * $share );
		$prev_c = round( $tot_p * $share * ( 1 === $i && $p['organic_shift'] < -0.2 ? 2.4 : 1 ) );
		$ctr    = $pos > 8 ? 0.012 : 0.06 + 0.1 / ( $i + 1 );
		$q[]    = array(
			'name' => $term,
			'cur'  => array( 'clicks' => $cur_c, 'impressions' => round( max( 1, $cur_c ) / $ctr ), 'ctr' => $ctr, 'position' => round( $pos, 1 ) ),
			'prev' => array( 'clicks' => $prev_c, 'impressions' => round( max( 1, $prev_c ) / $ctr ), 'ctr' => $ctr, 'position' => round( $pos - ( 1 === $i && $p['organic_shift'] < -0.2 ? 4 : 0.3 ), 1 ) ),
		);
	}
	$out['queries'] = $q;

	$pages = array();
	$i     = 0;
	foreach ( altmsa_demo_page_paths( $id ) as $path ) {
		$share  = 0.4 / ( $i + 1 );
		$cur_c  = round( $tot_c * $share );
		$impr   = round( max( 1, $cur_c ) / ( 2 === $i ? 0.009 : 0.05 ) ); // Third page: seen a lot, rarely clicked.
		$pages[] = array(
			'name' => rtrim( $p['url'], '/' ) . $path,
			'cur'  => array( 'clicks' => $cur_c, 'impressions' => $impr, 'ctr' => $impr ? $cur_c / $impr : 0, 'position' => round( 3 + $i * 1.4, 1 ) ),
			'prev' => array( 'clicks' => round( $tot_p * $share ), 'impressions' => $impr, 'ctr' => 0, 'position' => round( 3.2 + $i * 1.4, 1 ) ),
		);
		++$i;
	}
	$out['pages']   = $pages;
	$out['devices'] = array(
		array( 'name' => 'MOBILE', 'cur' => array( 'clicks' => round( $tot_c * $p['mobile'] ), 'impressions' => 0, 'ctr' => 0, 'position' => 0 ), 'prev' => altmsa_gsc_empty_totals() ),
		array( 'name' => 'DESKTOP', 'cur' => array( 'clicks' => round( $tot_c * ( 0.94 - $p['mobile'] ) ), 'impressions' => 0, 'ctr' => 0, 'position' => 0 ), 'prev' => altmsa_gsc_empty_totals() ),
		array( 'name' => 'TABLET', 'cur' => array( 'clicks' => round( $tot_c * 0.06 ), 'impressions' => 0, 'ctr' => 0, 'position' => 0 ), 'prev' => altmsa_gsc_empty_totals() ),
	);
	return $out;
}

/**
 * Demo page paths per site (shared by Analytics pages and Search pages).
 *
 * @param string $id Site id.
 * @return string[]
 */
function altmsa_demo_page_paths( $id ) {
	$sets = array(
		'100000001' => array( '/', '/menu/', '/reservations/', '/private-events/', '/blog/fall-truffle-menu/' ),
		'100000002' => array( '/', '/services/teeth-whitening/', '/blog/invisalign-cost/', '/book-appointment/', '/insurance/' ),
		'100000003' => array( '/', '/schedule/', '/memberships/', '/free-trial/', '/trainers/' ),
		'100000004' => array( '/', '/collections/tents/', '/blog/winter-camping-checklist/', '/collections/jackets/', '/products/alpine-2p-tent/' ),
		'100000005' => array( '/', '/services/website-design/', '/blog/website-cost/', '/work/', '/contact/' ),
		'100000006' => array( '/', '/services/lawn-care/', '/services/hardscaping/', '/quote/', '/gallery/' ),
	);
	return $sets[ $id ] ?? array( '/' );
}
