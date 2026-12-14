<?php
/**
 * Insights engine. Plain rules over the normalised report, each one written
 * to say what changed, why it matters, and what to do next. Every rule has a
 * minimum-volume guard so a handful of visits never produces a scary "-50%".
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimum previous-period sessions before percentage rules fire.
 */
define( 'ALTMSA_MIN_VOLUME', 50 );

/**
 * Build one insight.
 *
 * @param string $id     Stable id.
 * @param string $level  critical | warning | good | info.
 * @param string $title  Headline.
 * @param string $detail What happened.
 * @param string $action What to do.
 * @return array
 */
function altmsa_insight( $id, $level, $title, $detail, $action = '' ) {
	return array(
		'id'     => $id,
		'level'  => $level,
		'title'  => $title,
		'detail' => $detail,
		'action' => $action,
	);
}

/**
 * Number of trailing zero-user days in the current period, when earlier days
 * had data. A sudden run of zeros nearly always means the tag was removed.
 *
 * @param array $report Report.
 * @return int
 */
function altmsa_tracking_gap_days( $report ) {
	$users = (array) ( $report['daily']['current']['users'] ?? array() );
	$gap   = 0;
	for ( $i = count( $users ) - 1; $i >= 0; $i-- ) {
		if ( (float) $users[ $i ] > 0 ) {
			break;
		}
		++$gap;
	}
	if ( $gap < 2 ) {
		return 0;
	}

	// Typical daily visitors before the gap (this period's earlier days plus the
	// comparison period). Quiet days are normal on small sites, so only flag a
	// run of zeros where zero would be very unlikely: 5+ a day for a 2-day gap,
	// 3+ a day for a gap of 3 days or more.
	$before = array_slice( $users, 0, count( $users ) - $gap );
	$prev   = array_map( 'floatval', (array) ( $report['daily']['previous']['users'] ?? array() ) );
	$days   = count( $before ) + count( $prev );
	$avg    = $days > 0 ? ( array_sum( $before ) + array_sum( $prev ) ) / $days : 0;

	if ( $avg >= 5 || ( $avg >= 3 && $gap >= 3 ) ) {
		return $gap;
	}
	return 0;
}

/**
 * Generate all insights for a report, most urgent first.
 *
 * @param array $report Report.
 * @return array
 */
function altmsa_build_insights( $report ) {
	$cur  = $report['totals']['current'];
	$prev = $report['totals']['previous'];
	$out  = array();
	$vs   = 'yoy' === ( $report['range']['compare'] ?? '' ) ? __( 'the same period last year', 'altima-multisite-analytics' ) : __( 'the previous period', 'altima-multisite-analytics' );

	// 1. Tracking gap.
	$gap = altmsa_tracking_gap_days( $report );
	if ( $gap > 0 ) {
		$out[] = altmsa_insight(
			'tracking-gap',
			'critical',
			/* translators: %d: number of days. */
			sprintf( _n( 'No data recorded for the last %d day', 'No data recorded for the last %d days', $gap, 'altima-multisite-analytics' ), $gap ),
			__( 'The site had visitors before, then recording stopped completely. Real traffic almost never drops to zero overnight; this usually means the Google tag was removed or blocked.', 'altima-multisite-analytics' ),
			__( 'Open the site, check the Google tag is still installed (a theme change, caching or cookie plugin are the usual causes), then use Tag Assistant to confirm it fires.', 'altima-multisite-analytics' )
		);
	}

	$has_volume = $prev['sessions'] >= ALTMSA_MIN_VOLUME;

	// 2. Traffic change.
	$users_pct = altmsa_pct_change( $cur['users'], $prev['users'] );
	if ( $has_volume && null !== $users_pct && ! $gap ) {
		if ( $users_pct >= 15 ) {
			$out[] = altmsa_insight(
				'traffic-up',
				'good',
				/* translators: %s: percentage like +24%. */
				sprintf( __( 'Visitors up %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $users_pct ) ),
				/* translators: 1: current users, 2: previous users, 3: comparison period. */
				sprintf( __( '%1$s visitors, compared with %2$s in %3$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['users'] ), number_format_i18n( $prev['users'] ), $vs ),
				__( 'Check which channel and pages drove the growth below, and do more of it.', 'altima-multisite-analytics' )
			);
		} elseif ( $users_pct <= -15 ) {
			$out[] = altmsa_insight(
				'traffic-down',
				$users_pct <= -35 ? 'critical' : 'warning',
				/* translators: %s: percentage like -24%. */
				sprintf( __( 'Visitors down %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $users_pct ) ),
				/* translators: 1: current users, 2: previous users, 3: comparison period. */
				sprintf( __( '%1$s visitors, compared with %2$s in %3$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['users'] ), number_format_i18n( $prev['users'] ), $vs ),
				__( 'Look at the channel breakdown to see where the drop came from. A fall in organic search points to SEO; a fall in paid or social points to a paused campaign.', 'altima-multisite-analytics' )
			);
		}
	}

	// 3. Engagement rate.
	if ( $has_volume && ! $gap ) {
		$eng_diff = ( $cur['engagementRate'] - $prev['engagementRate'] ) * 100;
		if ( $eng_diff <= -5 ) {
			$out[] = altmsa_insight(
				'engagement-down',
				'warning',
				/* translators: %s: number of percentage points. */
				sprintf( __( 'Engagement fell %s points', 'altima-multisite-analytics' ), number_format_i18n( abs( $eng_diff ), 1 ) ),
				/* translators: 1: current rate, 2: previous rate. */
				sprintf( __( 'Engaged sessions went from %2$s%% to %1$s%%. More visitors are leaving within 10 seconds without interacting.', 'altima-multisite-analytics' ), number_format_i18n( $cur['engagementRate'] * 100, 1 ), number_format_i18n( $prev['engagementRate'] * 100, 1 ) ),
				__( 'Check page speed on mobile and whether a new traffic source (often a referral or ad) is sending the wrong visitors.', 'altima-multisite-analytics' )
			);
		} elseif ( $eng_diff >= 5 ) {
			$out[] = altmsa_insight(
				'engagement-up',
				'good',
				/* translators: %s: number of percentage points. */
				sprintf( __( 'Engagement improved %s points', 'altima-multisite-analytics' ), number_format_i18n( $eng_diff, 1 ) ),
				/* translators: %s: current rate. */
				sprintf( __( '%s%% of sessions are now engaged.', 'altima-multisite-analytics' ), number_format_i18n( $cur['engagementRate'] * 100, 1 ) ),
				''
			);
		}
	}

	// 4. Low engagement overall.
	if ( $cur['sessions'] >= ALTMSA_MIN_VOLUME && $cur['engagementRate'] > 0 && $cur['engagementRate'] < 0.4 ) {
		$out[] = altmsa_insight(
			'engagement-low',
			'warning',
			/* translators: %s: rate. */
			sprintf( __( 'Only %s%% of sessions are engaged', 'altima-multisite-analytics' ), number_format_i18n( $cur['engagementRate'] * 100, 0 ) ),
			__( 'Most sites sit between 55% and 70%. Below 40% usually means slow pages, a confusing first screen, or low-quality traffic.', 'altima-multisite-analytics' ),
			__( 'Run the home page and top landing pages through PageSpeed Insights, and make the main call to action visible without scrolling.', 'altima-multisite-analytics' )
		);
	}

	// 5. Key events (leads, purchases, sign-ups).
	$ke_pct = altmsa_pct_change( $cur['keyEvents'], $prev['keyEvents'] );
	if ( $cur['keyEvents'] <= 0 && $prev['keyEvents'] <= 0 && $cur['sessions'] >= 100 ) {
		$out[] = altmsa_insight(
			'no-key-events',
			'info',
			__( 'No key events are being tracked', 'altima-multisite-analytics' ),
			__( 'Traffic is recorded, but no action is marked as a key event, so you cannot see which visits turn into enquiries or sales.', 'altima-multisite-analytics' ),
			__( 'In Google Analytics go to Admin → Events and mark your form submission, phone click or purchase event as a key event.', 'altima-multisite-analytics' )
		);
	} elseif ( $prev['keyEvents'] >= 10 && null !== $ke_pct && ! $gap ) {
		$conv_now  = $cur['sessions'] > 0 ? $cur['keyEvents'] / $cur['sessions'] : 0;
		$conv_then = $prev['sessions'] > 0 ? $prev['keyEvents'] / $prev['sessions'] : 0;

		if ( $ke_pct <= -20 && null !== $users_pct && $users_pct > -5 ) {
			$out[] = altmsa_insight(
				'conversions-down',
				'critical',
				/* translators: %s: percentage. */
				sprintf( __( 'Key events down %s while traffic held up', 'altima-multisite-analytics' ), altmsa_pct_plain( $ke_pct ) ),
				/* translators: 1: current conversion rate, 2: previous conversion rate. */
				sprintf( __( 'Conversion rate fell from %2$s%% to %1$s%%. The same number of people are visiting but fewer are acting.', 'altima-multisite-analytics' ), number_format_i18n( $conv_now * 100, 2 ), number_format_i18n( $conv_then * 100, 2 ) ),
				__( 'Test the contact form, checkout or booking flow end to end. A broken form or payment step is the most common cause.', 'altima-multisite-analytics' )
			);
		} elseif ( $ke_pct <= -20 ) {
			$out[] = altmsa_insight(
				'key-events-down',
				'warning',
				/* translators: %s: percentage. */
				sprintf( __( 'Key events down %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $ke_pct ) ),
				/* translators: 1: current count, 2: previous count. */
				sprintf( __( '%1$s key events, compared with %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['keyEvents'] ), number_format_i18n( $prev['keyEvents'] ) ),
				__( 'Most of this follows the traffic drop. Recover the lost channel first.', 'altima-multisite-analytics' )
			);
		} elseif ( $ke_pct >= 20 ) {
			$out[] = altmsa_insight(
				'key-events-up',
				'good',
				/* translators: %s: percentage. */
				sprintf( __( 'Key events up %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $ke_pct ) ),
				/* translators: 1: current count, 2: previous count. */
				sprintf( __( '%1$s key events, compared with %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['keyEvents'] ), number_format_i18n( $prev['keyEvents'] ) ),
				''
			);
		}
	}

	// 6. Revenue.
	$rev_pct = altmsa_pct_change( $cur['revenue'], $prev['revenue'] );
	if ( $prev['revenue'] > 0 && null !== $rev_pct && abs( $rev_pct ) >= 15 && ! $gap ) {
		$out[] = altmsa_insight(
			$rev_pct > 0 ? 'revenue-up' : 'revenue-down',
			$rev_pct > 0 ? 'good' : 'warning',
			/* translators: %s: percentage. */
			sprintf( $rev_pct > 0 ? __( 'Revenue up %s', 'altima-multisite-analytics' ) : __( 'Revenue down %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $rev_pct ) ),
			/* translators: 1: current revenue, 2: previous revenue. */
			sprintf( __( '%1$s in revenue, compared with %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['revenue'], 2 ), number_format_i18n( $prev['revenue'], 2 ) ),
			$rev_pct > 0 ? '' : __( 'Compare purchases by device and channel to find where buyers dropped off.', 'altima-multisite-analytics' )
		);
	}

	// 7. Traffic spike day.
	$spike = altmsa_find_spike( $report );
	if ( $spike ) {
		$out[] = altmsa_insight(
			'spike',
			'info',
			/* translators: %s: date. */
			sprintf( __( 'Traffic spike on %s', 'altima-multisite-analytics' ), date_i18n( get_option( 'date_format' ), strtotime( $spike['date'] ) ) ),
			/* translators: 1: users that day, 2: typical daily users. */
			sprintf( __( '%1$s visitors that day against a typical %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $spike['value'] ), number_format_i18n( $spike['typical'] ) ),
			__( 'Find out what caused it (a post shared, a newsletter, press) so it can be repeated. If engagement was very low that day, it may have been bot traffic.', 'altima-multisite-analytics' )
		);
	}

	if ( 'detail' === ( $report['type'] ?? '' ) ) {
		$out = array_merge( $out, altmsa_detail_insights( $report, $gap ) );
	}

	$out = array_merge( $out, altmsa_search_insights( $report ) );

	$order = array(
		'critical' => 0,
		'warning'  => 1,
		'good'     => 2,
		'info'     => 3,
	);
	usort(
		$out,
		static function ( $a, $b ) use ( $order ) {
			return $order[ $a['level'] ] <=> $order[ $b['level'] ];
		}
	);

	/**
	 * Filter the insights for a site report. Add your own rules here.
	 *
	 * @param array $out    Insights.
	 * @param array $report Report.
	 */
	return apply_filters( 'altmsa_insights', $out, $report );
}

/**
 * The one day far above normal, if any.
 *
 * @param array $report Report.
 * @return array|null { date, value, typical }
 */
function altmsa_find_spike( $report ) {
	$users = array_map( 'floatval', (array) ( $report['daily']['current']['users'] ?? array() ) );
	$n     = count( $users );
	if ( $n < 7 ) {
		return null;
	}
	$sorted = $users;
	sort( $sorted );
	$median = $sorted[ (int) floor( $n / 2 ) ];
	if ( $median < 20 ) {
		return null;
	}
	$mean = array_sum( $users ) / $n;
	$var  = 0;
	foreach ( $users as $u ) {
		$var += ( $u - $mean ) ** 2;
	}
	$sd = sqrt( $var / $n );

	$max = max( $users );
	$idx = array_search( $max, $users, true );
	if ( $max > $mean + 3 * $sd && $max > 2 * $median ) {
		return array(
			'date'    => $report['daily']['dates'][ $idx ],
			'value'   => $max,
			'typical' => $median,
		);
	}
	return null;
}

/**
 * Rules that need the channel, page, device and source breakdowns.
 *
 * @param array $report Report.
 * @param int   $gap    Tracking gap days.
 * @return array
 */
function altmsa_detail_insights( $report, $gap ) {
	$out = array();
	if ( $gap ) {
		return $out;
	}

	$total_sessions = max( 1, (float) $report['totals']['current']['sessions'] );

	// Channel shifts, organic search first because it is the slowest to recover.
	$biggest_loss = null;
	$biggest_gain = null;
	foreach ( (array) ( $report['channels'] ?? array() ) as $ch ) {
		$diff = $ch['cur']['sessions'] - $ch['prev']['sessions'];
		$pct  = altmsa_pct_change( $ch['cur']['sessions'], $ch['prev']['sessions'] );
		if ( $ch['prev']['sessions'] < 30 || null === $pct ) {
			continue;
		}
		if ( 'Organic Search' === $ch['name'] && $pct <= -20 ) {
			$out[] = altmsa_insight(
				'organic-down',
				'warning',
				/* translators: %s: percentage. */
				sprintf( __( 'Organic search traffic down %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $pct ) ),
				/* translators: 1: current sessions, 2: previous sessions. */
				sprintf( __( '%1$s sessions from Google and other search engines, down from %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $ch['cur']['sessions'] ), number_format_i18n( $ch['prev']['sessions'] ) ),
				__( 'Check Google Search Console for lost rankings or indexing errors, and check that no important page was changed, moved or set to noindex.', 'altima-multisite-analytics' )
			);
			continue;
		}
		if ( $pct <= -25 && ( null === $biggest_loss || $diff < $biggest_loss['diff'] ) ) {
			$biggest_loss = array( 'name' => $ch['name'], 'diff' => $diff, 'pct' => $pct );
		}
		if ( $pct >= 25 && ( null === $biggest_gain || $diff > $biggest_gain['diff'] ) ) {
			$biggest_gain = array( 'name' => $ch['name'], 'diff' => $diff, 'pct' => $pct );
		}
	}
	if ( $biggest_loss ) {
		$out[] = altmsa_insight(
			'channel-down',
			'warning',
			/* translators: 1: channel name, 2: percentage. */
			sprintf( __( '%1$s traffic down %2$s', 'altima-multisite-analytics' ), $biggest_loss['name'], altmsa_pct_plain( $biggest_loss['pct'] ) ),
			/* translators: %s: number of sessions. */
			sprintf( __( '%s fewer sessions from this channel than before.', 'altima-multisite-analytics' ), number_format_i18n( abs( $biggest_loss['diff'] ) ) ),
			__( 'Check whether a campaign, post schedule or link that sent this traffic has stopped.', 'altima-multisite-analytics' )
		);
	}
	if ( $biggest_gain ) {
		$out[] = altmsa_insight(
			'channel-up',
			'good',
			/* translators: 1: channel name, 2: percentage. */
			sprintf( __( '%1$s traffic up %2$s', 'altima-multisite-analytics' ), $biggest_gain['name'], altmsa_pct_plain( $biggest_gain['pct'] ) ),
			/* translators: %s: number of sessions. */
			sprintf( __( '%s more sessions from this channel than before.', 'altima-multisite-analytics' ), number_format_i18n( $biggest_gain['diff'] ) ),
			''
		);
	}

	// Channel concentration.
	$channels = (array) ( $report['channels'] ?? array() );
	if ( $channels && $total_sessions >= 200 ) {
		$top   = $channels[0];
		$share = $top['cur']['sessions'] / $total_sessions;
		if ( $share >= 0.6 ) {
			$out[] = altmsa_insight(
				'channel-concentration',
				'info',
				/* translators: 1: percentage, 2: channel name. */
				sprintf( __( '%1$s%% of traffic comes from %2$s', 'altima-multisite-analytics' ), number_format_i18n( $share * 100, 0 ), $top['name'] ),
				__( 'Relying on one channel means one algorithm change or paused campaign can halve the site\'s traffic.', 'altima-multisite-analytics' ),
				__( 'Build a second channel: an email list, Google Business Profile posts, or regular social content.', 'altima-multisite-analytics' )
			);
		}
	}

	// Page that lost or gained the most.
	$loser  = null;
	$winner = null;
	foreach ( (array) ( $report['pages'] ?? array() ) as $pg ) {
		$diff = $pg['cur']['views'] - $pg['prev']['views'];
		if ( max( $pg['cur']['views'], $pg['prev']['views'] ) < 50 ) {
			continue;
		}
		$pct = altmsa_pct_change( $pg['cur']['views'], $pg['prev']['views'] );
		if ( null !== $pct && $pct <= -30 && ( null === $loser || $diff < $loser['diff'] ) ) {
			$loser = array( 'name' => $pg['name'], 'diff' => $diff, 'pct' => $pct );
		}
		if ( ( null === $pct || $pct >= 40 ) && $diff > 0 && ( null === $winner || $diff > $winner['diff'] ) ) {
			$winner = array( 'name' => $pg['name'], 'diff' => $diff, 'pct' => $pct );
		}
	}
	if ( $loser ) {
		$out[] = altmsa_insight(
			'page-down',
			'warning',
			/* translators: 1: page path, 2: percentage. */
			sprintf( __( '%1$s lost %2$s of its views', 'altima-multisite-analytics' ), $loser['name'], altmsa_pct_plain( $loser['pct'] ) ),
			/* translators: %s: number of views. */
			sprintf( __( '%s fewer page views than the comparison period.', 'altima-multisite-analytics' ), number_format_i18n( abs( $loser['diff'] ) ) ),
			__( 'Open the page and confirm it still loads, still ranks for its main search term, and that menu links to it were not removed.', 'altima-multisite-analytics' )
		);
	}
	if ( $winner ) {
		$out[] = altmsa_insight(
			'page-up',
			'good',
			/* translators: %s: page path. */
			sprintf( __( '%s is gaining traction', 'altima-multisite-analytics' ), $winner['name'] ),
			/* translators: %s: number of views. */
			sprintf( __( '%s more views than the comparison period.', 'altima-multisite-analytics' ), number_format_i18n( $winner['diff'] ) ),
			__( 'Make sure this page has a clear call to action, and link to it from the home page while it is popular.', 'altima-multisite-analytics' )
		);
	}

	// Mobile engagement gap.
	$devices = array();
	foreach ( (array) ( $report['devices'] ?? array() ) as $d ) {
		$devices[ strtolower( $d['name'] ) ] = $d['cur'];
	}
	if ( isset( $devices['mobile'], $devices['desktop'] ) && $devices['mobile']['sessions'] >= ALTMSA_MIN_VOLUME && $devices['desktop']['sessions'] >= 20 ) {
		$m_share = $devices['mobile']['sessions'] / $total_sessions;
		$gap_pts = ( $devices['desktop']['engagementRate'] - $devices['mobile']['engagementRate'] ) * 100;
		if ( $m_share >= 0.5 && $gap_pts >= 10 ) {
			$out[] = altmsa_insight(
				'mobile-gap',
				'warning',
				__( 'Mobile visitors engage much less than desktop', 'altima-multisite-analytics' ),
				/* translators: 1: mobile share, 2: mobile engagement, 3: desktop engagement. */
				sprintf( __( '%1$s%% of sessions are on mobile, but only %2$s%% of them engage, against %3$s%% on desktop.', 'altima-multisite-analytics' ), number_format_i18n( $m_share * 100, 0 ), number_format_i18n( $devices['mobile']['engagementRate'] * 100, 0 ), number_format_i18n( $devices['desktop']['engagementRate'] * 100, 0 ) ),
				__( 'Open the site on a phone: check load time, pop-ups covering content, tap-target size and whether the phone number is one tap away.', 'altima-multisite-analytics' )
			);
		}
	}

	// Spam / bot referrals.
	foreach ( (array) ( $report['sources'] ?? array() ) as $src ) {
		$share = $src['cur']['sessions'] / $total_sessions;
		if ( $share >= 0.05 && $src['cur']['sessions'] >= 30 && $src['cur']['engagementRate'] < 0.1 ) {
			$out[] = altmsa_insight(
				'spam-' . sanitize_title( $src['name'] ),
				'warning',
				/* translators: %s: source / medium. */
				sprintf( __( 'Likely bot traffic from %s', 'altima-multisite-analytics' ), $src['name'] ),
				/* translators: 1: sessions, 2: engagement rate. */
				sprintf( __( '%1$s sessions with only %2$s%% engaged. Real visitors do not behave like this.', 'altima-multisite-analytics' ), number_format_i18n( $src['cur']['sessions'] ), number_format_i18n( $src['cur']['engagementRate'] * 100, 0 ) ),
				__( 'Exclude it in Google Analytics (Admin → Data streams → Configure tag settings → List unwanted referrals) so it stops distorting your numbers.', 'altima-multisite-analytics' )
			);
			break;
		}
	}

	return $out;
}

/**
 * Health score 0–100 with a label. Weighted: visitor trend 40, engagement 30,
 * key-event trend 20, data recording 10. A tracking gap caps it at 25.
 *
 * @param array $report Report.
 * @return array { score, label, level }
 */
function altmsa_health_score( $report ) {
	$cur  = $report['totals']['current'];
	$prev = $report['totals']['previous'];

	if ( $cur['sessions'] <= 0 && $prev['sessions'] <= 0 ) {
		return array(
			'score' => null,
			'label' => __( 'No data', 'altima-multisite-analytics' ),
			'level' => 'none',
		);
	}

	// Too few visits for the trend and engagement figures to mean anything,
	// unless recording has clearly stopped.
	if ( max( $cur['sessions'], $prev['sessions'] ) < ALTMSA_MIN_VOLUME && ! altmsa_tracking_gap_days( $report ) ) {
		return array(
			'score' => null,
			'label' => __( 'Low traffic', 'altima-multisite-analytics' ),
			'level' => 'none',
		);
	}

	$clamp = static function ( $v, $lo, $hi ) {
		return max( $lo, min( $hi, $v ) );
	};

	$users_pct = altmsa_pct_change( $cur['users'], $prev['users'] );
	$trend     = null === $users_pct ? 20 : 20 + $clamp( $users_pct, -50, 50 ) * 0.4;
	$eng       = $clamp( ( $cur['engagementRate'] - 0.3 ) / 0.4, 0, 1 ) * 30;

	if ( $cur['keyEvents'] <= 0 && $prev['keyEvents'] <= 0 ) {
		$ke = 10;
	} else {
		$ke_pct = altmsa_pct_change( $cur['keyEvents'], $prev['keyEvents'] );
		$ke     = null === $ke_pct ? 15 : 10 + $clamp( $ke_pct, -50, 50 ) * 0.2;
	}

	$gap   = altmsa_tracking_gap_days( $report );
	$score = (int) round( $trend + $eng + $ke + ( $gap ? 0 : 10 ) );
	if ( $gap ) {
		$score = min( 25, $score );
	}
	$score = $clamp( $score, 0, 100 );

	if ( $score >= 70 ) {
		return array( 'score' => $score, 'label' => __( 'Healthy', 'altima-multisite-analytics' ), 'level' => 'good' );
	}
	if ( $score >= 45 ) {
		return array( 'score' => $score, 'label' => __( 'Watch', 'altima-multisite-analytics' ), 'level' => 'warning' );
	}
	return array( 'score' => $score, 'label' => __( 'At risk', 'altima-multisite-analytics' ), 'level' => 'critical' );
}

/**
 * Insights from Search Console data (when connected and mapped).
 *
 * @param array $report Report.
 * @return array
 */
function altmsa_search_insights( $report ) {
	$search = $report['search'] ?? array();
	$out    = array();
	if ( 'ok' !== ( $search['status'] ?? '' ) ) {
		return $out;
	}
	$cur  = $search['totals']['current'];
	$prev = $search['totals']['previous'];

	// Clicks from Google search.
	$pct = altmsa_pct_change( $cur['clicks'], $prev['clicks'] );
	if ( $prev['clicks'] >= 30 && null !== $pct && abs( $pct ) >= 20 ) {
		$up    = $pct > 0;
		$out[] = altmsa_insight(
			$up ? 'search-clicks-up' : 'search-clicks-down',
			$up ? 'good' : 'warning',
			/* translators: %s: percentage. */
			sprintf( $up ? __( 'Clicks from Google search up %s', 'altima-multisite-analytics' ) : __( 'Clicks from Google search down %s', 'altima-multisite-analytics' ), altmsa_pct_plain( $pct ) ),
			/* translators: 1: current clicks, 2: previous clicks. */
			sprintf( __( '%1$s clicks from Google search results, compared with %2$s.', 'altima-multisite-analytics' ), number_format_i18n( $cur['clicks'] ), number_format_i18n( $prev['clicks'] ) ),
			$up ? '' : __( 'Check the Search tab for the queries and pages that lost clicks, and Search Console for indexing problems.', 'altima-multisite-analytics' )
		);
	}

	// Average ranking position (lower is better).
	if ( $cur['impressions'] >= 200 && $prev['impressions'] >= 200 && $cur['position'] > 0 && $prev['position'] > 0 ) {
		$diff = $cur['position'] - $prev['position'];
		if ( abs( $diff ) >= 2 ) {
			$better = $diff < 0;
			$out[]  = altmsa_insight(
				$better ? 'search-position-up' : 'search-position-down',
				$better ? 'good' : 'warning',
				$better ? __( 'Ranking higher in Google', 'altima-multisite-analytics' ) : __( 'Ranking lower in Google', 'altima-multisite-analytics' ),
				/* translators: 1: previous position, 2: current position. */
				sprintf( __( 'Average position moved from %1$s to %2$s (1 is the top result).', 'altima-multisite-analytics' ), number_format_i18n( $prev['position'], 1 ), number_format_i18n( $cur['position'], 1 ) ),
				$better ? '' : __( 'Look for queries that slipped on the Search tab; refresh those pages with up-to-date, more complete content.', 'altima-multisite-analytics' )
			);
		}
	}

	if ( 'detail' !== ( $report['type'] ?? '' ) ) {
		return $out;
	}

	// "Striking distance": queries on page 2 or the bottom of page 1.
	$near = array();
	foreach ( (array) ( $search['queries'] ?? array() ) as $q ) {
		if ( $q['cur']['position'] >= 8 && $q['cur']['position'] <= 20 && $q['cur']['impressions'] >= 50 ) {
			$near[] = $q;
		}
	}
	if ( $near ) {
		usort(
			$near,
			static function ( $a, $b ) {
				return $b['cur']['impressions'] <=> $a['cur']['impressions'];
			}
		);
		$names = array_map(
			static function ( $q ) {
				/* translators: 1: search query, 2: position. */
				return sprintf( __( '"%1$s" (position %2$s)', 'altima-multisite-analytics' ), $q['name'], number_format_i18n( $q['cur']['position'], 0 ) );
			},
			array_slice( $near, 0, 3 )
		);
		$out[] = altmsa_insight(
			'search-near-page-one',
			'info',
			/* translators: %d: number of queries. */
			sprintf( _n( '%d search term is close to page 1', '%d search terms are close to page 1', count( $near ), 'altima-multisite-analytics' ), count( $near ) ),
			/* translators: %s: list of queries. */
			sprintf( __( 'People search for these and see the site, but it ranks just below the top results: %s.', 'altima-multisite-analytics' ), implode( ', ', $names ) ),
			__( 'Improve the page that ranks for each one: answer the search directly near the top, add a section with more detail, and link to it from other pages on the site.', 'altima-multisite-analytics' )
		);
	}

	// Seen often in Google but rarely clicked.
	$low = null;
	foreach ( (array) ( $search['pages'] ?? array() ) as $pg ) {
		if ( $pg['cur']['impressions'] >= 200 && $pg['cur']['position'] > 0 && $pg['cur']['position'] <= 10 && $pg['cur']['ctr'] < 0.02 && ( null === $low || $pg['cur']['impressions'] > $low['cur']['impressions'] ) ) {
			$low = $pg;
		}
	}
	if ( $low ) {
		$path  = (string) wp_parse_url( $low['name'], PHP_URL_PATH );
		$out[] = altmsa_insight(
			'search-low-ctr',
			'warning',
			/* translators: %s: page path. */
			sprintf( __( '%s is seen in Google but rarely clicked', 'altima-multisite-analytics' ), '' !== $path ? $path : $low['name'] ),
			/* translators: 1: impressions, 2: click-through rate, 3: position. */
			sprintf( __( '%1$s impressions on page 1 (average position %3$s), but only %2$s%% of searchers click.', 'altima-multisite-analytics' ), number_format_i18n( $low['cur']['impressions'] ), number_format_i18n( $low['cur']['ctr'] * 100, 1 ), number_format_i18n( $low['cur']['position'], 1 ) ),
			__( 'Rewrite its SEO title and meta description so they match what people search for and give a reason to click (a price, a benefit, a location).', 'altima-multisite-analytics' )
		);
	}

	// Biggest lost search term.
	$lost = null;
	foreach ( (array) ( $search['queries'] ?? array() ) as $q ) {
		$drop = $q['prev']['clicks'] - $q['cur']['clicks'];
		if ( $q['prev']['clicks'] >= 10 && $drop >= $q['prev']['clicks'] * 0.5 && ( null === $lost || $drop > $lost['drop'] ) ) {
			$lost         = $q;
			$lost['drop'] = $drop;
		}
	}
	if ( $lost ) {
		$out[] = altmsa_insight(
			'search-query-lost',
			'warning',
			/* translators: %s: search query. */
			sprintf( __( 'Losing clicks for "%s"', 'altima-multisite-analytics' ), $lost['name'] ),
			/* translators: 1: current clicks, 2: previous clicks, 3: previous position, 4: current position. */
			sprintf( __( '%1$s clicks, down from %2$s; average position went from %3$s to %4$s.', 'altima-multisite-analytics' ), number_format_i18n( $lost['cur']['clicks'] ), number_format_i18n( $lost['prev']['clicks'] ), number_format_i18n( $lost['prev']['position'], 1 ), number_format_i18n( $lost['cur']['position'], 1 ) ),
			__( 'Search for it yourself to see who now outranks the site, then update the page that used to rank so it answers the search better.', 'altima-multisite-analytics' )
		);
	}

	return $out;
}
