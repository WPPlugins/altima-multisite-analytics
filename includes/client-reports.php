<?php
/**
 * Client reports: a branded, plain-English email report for each site, sent
 * automatically to that site's client every month (or week).
 *
 * Each site gets its own recipients on the Sites screen. Reports cover the
 * last full calendar month (or Monday–Sunday week) compared with the one
 * before, and are sent once per period. A failed send is retried on the next
 * daily run while the period is still recent.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Settings and recipients
 * ---------------------------------------------------------------------- */

/**
 * Client report settings, merged over defaults.
 *
 * @return array { enabled, frequency, from_name, reply_to, intro, copy_me }
 */
function altmsa_cr_settings() {
	$saved = altmsa_get_setting( 'client_reports', array() );
	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array(
			'enabled'   => 0,
			'frequency' => 'monthly', // monthly | weekly.
			'from_name' => '',
			'reply_to'  => '',
			'intro'     => '',
			'copy_me'   => 0,
		)
	);
}

/**
 * Agency name shown on reports.
 *
 * @return string
 */
function altmsa_cr_agency_name() {
	$name = trim( (string) altmsa_cr_settings()['from_name'] );
	return '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
}

/**
 * Reply-to address for reports.
 *
 * @return string
 */
function altmsa_cr_reply_to() {
	$email = sanitize_email( (string) altmsa_cr_settings()['reply_to'] );
	return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
}

/**
 * Parse a list of email addresses.
 *
 * @param string $raw Comma, space or semicolon separated.
 * @return string[]
 */
function altmsa_cr_parse_emails( $raw ) {
	$list = array();
	foreach ( preg_split( '/[\s,;]+/', (string) $raw ) as $part ) {
		$email = sanitize_email( $part );
		if ( is_email( $email ) ) {
			$list[] = strtolower( $email );
		}
	}
	return array_values( array_unique( $list ) );
}

/**
 * Recipients for one site.
 *
 * @param array $site Site.
 * @return string[]
 */
function altmsa_cr_recipients( $site ) {
	return altmsa_cr_parse_emails( (string) ( $site['report_to'] ?? '' ) );
}

/* -------------------------------------------------------------------------
 * Periods
 * ---------------------------------------------------------------------- */

/**
 * The most recent complete period, and the one before it.
 *
 * @param string                 $frequency monthly | weekly.
 * @param DateTimeImmutable|null $today     For testing.
 * @return array { key, label, range } where range has the altmsa_build_range() shape.
 */
function altmsa_cr_period( $frequency, $today = null ) {
	$tz    = wp_timezone();
	$today = $today ? $today : new DateTimeImmutable( 'today', $tz );

	if ( 'weekly' === $frequency ) {
		$cur_start  = $today->modify( 'monday this week' )->modify( '-7 days' );
		$cur_end    = $cur_start->modify( '+6 days' );
		$prev_start = $cur_start->modify( '-7 days' );
		$prev_end   = $cur_start->modify( '-1 day' );
		$key        = $cur_start->format( 'o-\WW' );
		/* translators: 1: start date, 2: end date. */
		$label = sprintf( __( 'Week of %1$s – %2$s', 'altima-multisite-analytics' ), wp_date( 'j M', $cur_start->getTimestamp(), $tz ), wp_date( 'j M Y', $cur_end->getTimestamp(), $tz ) );
	} else {
		$cur_start  = $today->modify( 'first day of last month' );
		$cur_end    = $cur_start->modify( 'last day of this month' );
		$prev_start = $cur_start->modify( 'first day of last month' );
		$prev_end   = $prev_start->modify( 'last day of this month' );
		$key        = $cur_start->format( 'Y-m' );
		$label      = wp_date( 'F Y', $cur_start->getTimestamp(), $tz );
	}

	return array(
		'key'        => $key,
		'label'      => $label,
		'prev_label' => 'weekly' === $frequency ? __( 'the week before', 'altima-multisite-analytics' ) : wp_date( 'F', $prev_start->getTimestamp(), $tz ),
		'range'      => array(
			'days'     => (int) $cur_start->diff( $cur_end )->days + 1,
			'compare'  => 'previous',
			'current'  => array(
				'start' => $cur_start->format( 'Y-m-d' ),
				'end'   => $cur_end->format( 'Y-m-d' ),
			),
			'previous' => array(
				'start' => $prev_start->format( 'Y-m-d' ),
				'end'   => $prev_end->format( 'Y-m-d' ),
			),
		),
	);
}

/* -------------------------------------------------------------------------
 * Building the email
 * ---------------------------------------------------------------------- */

/**
 * Format a number for the report.
 *
 * @param float  $value Value.
 * @param string $kind  int | pct | dur | pos.
 * @return string
 */
function altmsa_cr_num( $value, $kind = 'int' ) {
	$value = (float) $value;
	switch ( $kind ) {
		case 'pct':
			return number_format_i18n( $value * 100, 1 ) . '%';
		case 'dur':
			return sprintf( '%dm %02ds', floor( $value / 60 ), (int) $value % 60 );
		case 'pos':
			return number_format_i18n( $value, 1 );
		default:
			return number_format_i18n( round( $value ) );
	}
}

/**
 * Change badge (green up / red down), as inline-styled HTML.
 *
 * @param float $cur     Current.
 * @param float $prev    Previous.
 * @param bool  $lower   True when lower is better (e.g. search position).
 * @return string
 */
function altmsa_cr_change( $cur, $prev, $lower = false ) {
	if ( $lower ) {
		if ( ! $prev || ! $cur ) {
			return '';
		}
		$diff = (float) $prev - (float) $cur; // Positive = moved up the results.
		if ( abs( $diff ) < 0.1 ) {
			return '<span style="color:#646970">' . esc_html__( 'no change', 'altima-multisite-analytics' ) . '</span>';
		}
		$good = $diff > 0;
		/* translators: %s: number of places. */
		$text = sprintf( $good ? __( '▲ %s places', 'altima-multisite-analytics' ) : __( '▼ %s places', 'altima-multisite-analytics' ), number_format_i18n( abs( $diff ), 1 ) );
		return '<span style="color:' . ( $good ? '#1a7f37' : '#c62828' ) . '">' . esc_html( $text ) . '</span>';
	}
	if ( ! (float) $cur && ! (float) $prev ) {
		return '<span style="color:#646970">' . esc_html__( 'no change', 'altima-multisite-analytics' ) . '</span>';
	}
	$pct = altmsa_pct_change( $cur, $prev );
	if ( null === $pct ) {
		return '<span style="color:#646970">' . esc_html__( 'new', 'altima-multisite-analytics' ) . '</span>';
	}
	if ( abs( $pct ) < 0.5 ) {
		return '<span style="color:#646970">' . esc_html__( 'no change', 'altima-multisite-analytics' ) . '</span>';
	}
	$up = $pct > 0;
	return '<span style="color:' . ( $up ? '#1a7f37' : '#c62828' ) . '">' . ( $up ? '▲ ' : '▼ ' ) . esc_html( number_format_i18n( abs( $pct ), 0 ) ) . '%</span>';
}

/**
 * Change of a rate (0–1) in percentage points: "▲ 9.5 pts".
 *
 * @param float $cur        Current rate.
 * @param float $prev       Previous rate.
 * @param float $prev_base  Previous sessions; with none, the change is "new".
 * @return string
 */
function altmsa_cr_change_pts( $cur, $prev, $prev_base = 1 ) {
	if ( ! (float) $prev_base ) {
		return '<span style="color:#646970">' . esc_html__( 'new', 'altima-multisite-analytics' ) . '</span>';
	}
	$diff = ( (float) $cur - (float) $prev ) * 100;
	if ( abs( $diff ) < 0.5 ) {
		return '<span style="color:#646970">' . esc_html__( 'no change', 'altima-multisite-analytics' ) . '</span>';
	}
	/* translators: %s: number of percentage points. */
	$text = sprintf( __( '%s pts', 'altima-multisite-analytics' ), number_format_i18n( abs( $diff ), 1 ) );
	return '<span style="color:' . ( $diff > 0 ? '#1a7f37' : '#c62828' ) . '">' . ( $diff > 0 ? '▲ ' : '▼ ' ) . esc_html( $text ) . '</span>';
}

/**
 * One plain-English summary sentence for the top of the report.
 *
 * @param array $report Report.
 * @param array $period Period.
 * @return string
 */
function altmsa_cr_summary( $report, $period ) {
	$cur  = $report['totals']['current'];
	$prev = $report['totals']['previous'];
	$out  = array();

	$pct = altmsa_pct_change( $cur['users'], $prev['users'] );
	if ( null === $pct || abs( $pct ) < 1 ) {
		/* translators: 1: visitors, 2: previous period name. */
		$out[] = sprintf( __( 'The website had %1$s visitors, about the same as %2$s.', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['users'] ), $period['prev_label'] );
	} elseif ( $pct > 0 ) {
		/* translators: 1: percent, 2: visitors, 3: previous period name. */
		$out[] = sprintf( __( 'Visitors were up %1$s%% to %2$s compared with %3$s.', 'altima-multisite-analytics' ), number_format_i18n( $pct, 0 ), altmsa_cr_num( $cur['users'] ), $period['prev_label'] );
	} else {
		/* translators: 1: percent, 2: visitors, 3: previous period name. */
		$out[] = sprintf( __( 'Visitors were down %1$s%% to %2$s compared with %3$s.', 'altima-multisite-analytics' ), number_format_i18n( abs( $pct ), 0 ), altmsa_cr_num( $cur['users'] ), $period['prev_label'] );
	}

	if ( $cur['keyEvents'] > 0 || $prev['keyEvents'] > 0 ) {
		$kpct = altmsa_pct_change( $cur['keyEvents'], $prev['keyEvents'] );
		if ( null !== $kpct && abs( $kpct ) >= 1 ) {
			$out[] = sprintf(
				/* translators: 1: "rose" or "fell", 2: percent, 3: count. */
				__( 'Key events (enquiries, sales and other goals) %1$s %2$s%% to %3$s.', 'altima-multisite-analytics' ),
				$kpct > 0 ? __( 'rose', 'altima-multisite-analytics' ) : __( 'fell', 'altima-multisite-analytics' ),
				number_format_i18n( abs( $kpct ), 0 ),
				altmsa_cr_num( $cur['keyEvents'] )
			);
		} else {
			/* translators: %s: count. */
			$out[] = sprintf( __( 'There were %s key events (enquiries, sales and other goals).', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['keyEvents'] ) );
		}
	}

	if ( 'ok' === ( $report['search']['status'] ?? '' ) ) {
		$s = $report['search']['totals'];
		$clicks = (int) round( (float) $s['current']['clicks'] );
		$out[]  = sprintf(
			/* translators: 1: clicks, 2: appearances in search results. */
			_n( 'People clicked through from Google search %1$s time, from %2$s appearances in search results.', 'People clicked through from Google search %1$s times, from %2$s appearances in search results.', $clicks, 'altima-multisite-analytics' ),
			altmsa_cr_num( $clicks ),
			altmsa_cr_num( $s['current']['impressions'] )
		);
	}

	return implode( ' ', $out );
}

/**
 * A report date (Y-m-d) as "1 Oct", read in the site's timezone.
 *
 * @param string $ymd Date.
 * @return string
 */
function altmsa_cr_day( $ymd ) {
	$tz = wp_timezone();
	return wp_date( 'j M', ( new DateTimeImmutable( (string) $ymd, $tz ) )->getTimestamp(), $tz );
}

/**
 * Show web addresses readably: "/caf%C3%A9/" becomes "/café/".
 *
 * @param string $text Text that may contain percent-encoded addresses.
 * @return string
 */
function altmsa_cr_text( $text ) {
	$text = (string) $text;
	if ( false === strpos( $text, '%' ) ) {
		return $text;
	}
	$decoded = preg_replace_callback(
		'/(?:%[0-9A-Fa-f]{2})+/',
		static function ( $m ) {
			$d = rawurldecode( $m[0] );
			return function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $d, 'UTF-8' ) ? $m[0] : $d;
		},
		$text
	);
	return is_string( $decoded ) ? $decoded : $text;
}

/**
 * Page title without the site name ("Home | Bella Cucina" → "Home").
 *
 * @param string $title Page title.
 * @param string $site  Site name.
 * @return string
 */
function altmsa_cr_page_title( $title, $site ) {
	$sep   = '\s*[|–—•·:-]\s*';
	$q     = preg_quote( $site, '/' );
	$clean = preg_replace( array( '/' . $sep . $q . '\s*$/iu', '/^\s*' . $q . $sep . '/iu' ), '', $title );
	return '' !== trim( (string) $clean ) ? trim( (string) $clean ) : $title;
}

/**
 * A simple bar chart of daily visitors, built from table cells so it shows
 * in every email app.
 *
 * @param array $values Daily values.
 * @return string
 */
function altmsa_cr_bars( $values ) {
	$values = array_map( 'floatval', (array) $values );
	if ( count( $values ) < 2 || max( $values ) <= 0 ) {
		return '';
	}
	$max  = max( $values );
	$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;table-layout:fixed"><tr style="vertical-align:bottom">';
	foreach ( $values as $v ) {
		$h     = max( 2, (int) round( 70 * $v / $max ) );
		$html .= '<td style="padding:0 1px;height:72px;vertical-align:bottom"><div style="height:' . $h . 'px;background:#e24343;border-radius:2px 2px 0 0;font-size:0;line-height:0">&nbsp;</div></td>';
	}
	return $html . '</tr></table>';
}

/**
 * The report email for one site.
 *
 * @param array $site    Site.
 * @param array $report  Detail report for the period.
 * @param array $period  Period from altmsa_cr_period().
 * @return array { subject, html }
 */
function altmsa_cr_build( $site, $report, $period ) {
	$s       = altmsa_cr_settings();
	$agency  = altmsa_cr_agency_name();
	$name    = altmsa_site_name( $site );
	$cur     = $report['totals']['current'];
	$prev    = $report['totals']['previous'];
	$search  = 'ok' === ( $report['search']['status'] ?? '' ) ? $report['search'] : null;
	$monthly = 'weekly' !== $s['frequency'];

	$title = $monthly ? __( 'Monthly website report', 'altima-multisite-analytics' ) : __( 'Weekly website report', 'altima-multisite-analytics' );

	/* translators: 1: site name, 2: period, e.g. October 2026. */
	$subject = sprintf( __( '%1$s: website report for %2$s', 'altima-multisite-analytics' ), $name, $period['label'] );

	$card = 'background:#ffffff;border:1px solid #e6e7e9;border-radius:10px;padding:20px 22px;margin:0 0 14px';
	$h2   = 'margin:0 0 12px;font-size:16px;color:#1d2327';
	$th   = 'text-align:left;font-size:12px;color:#646970;font-weight:600;padding:0 0 6px;border-bottom:1px solid #eceef0';
	$td   = 'padding:8px 0;border-bottom:1px solid #f1f2f3;font-size:14px;color:#1d2327;vertical-align:top';

	$html  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>';
	$html .= '<body style="margin:0;padding:0;background:#f3f4f6"><div style="background:#f3f4f6;padding:24px 12px;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1d2327">';
	$html .= '<div style="max-width:620px;margin:0 auto">';

	// Header.
	$html .= '<div style="background:#16181c;border-radius:10px 10px 0 0;padding:22px 24px;color:#ffffff">';
	$html .= '<div style="font-size:13px;color:#b8bec8;margin-bottom:6px">' . esc_html( $agency ) . ' · ' . esc_html( $title ) . '</div>';
	$html .= '<div style="font-size:22px;font-weight:700;line-height:1.25">' . esc_html( $name ) . '</div>';
	$html .= '<div style="font-size:14px;color:#d6d9de;margin-top:4px">' . esc_html( $period['label'] ) . ( ! empty( $site['url'] ) ? ' · ' . esc_html( preg_replace( '#^https?://#', '', untrailingslashit( $site['url'] ) ) ) : '' ) . '</div>';
	$html .= '</div><div style="height:4px;background:#e24343;margin:0 0 14px"></div>';

	if ( altmsa_cr_no_data( $report ) ) {
		$html .= '<div style="' . $card . ';background:#fdecea;border-color:#f1b0aa;font-size:13px;color:#8a1f17">' . esc_html__( 'Google Analytics recorded no visits for this site in this period, so this report is not sent automatically. Check that the site\'s Google Analytics tracking code is installed and sending data to this property.', 'altima-multisite-analytics' ) . '</div>';
	}
	if ( ! empty( $report['demo'] ) ) {
		$html .= '<div style="' . $card . ';background:#fff8e5;border-color:#f0d58c;font-size:13px;color:#6b4e00">' . esc_html__( 'Sample report: these are demo numbers, not real website data.', 'altima-multisite-analytics' ) . '</div>';
	}

	// Summary.
	$html .= '<div style="' . $card . '">';
	if ( '' !== trim( (string) $s['intro'] ) ) {
		$html .= '<p style="margin:0 0 12px;font-size:15px;line-height:1.55;color:#1d2327">' . nl2br( esc_html( trim( (string) $s['intro'] ) ) ) . '</p>';
	}
	$html .= '<p style="margin:0;font-size:15px;line-height:1.55;color:#1d2327">' . esc_html( altmsa_cr_summary( $report, $period ) ) . '</p>';
	$html .= '</div>';

	// Key numbers.
	$tiles = array(
		array( __( 'Visitors', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['users'] ), altmsa_cr_change( $cur['users'], $prev['users'] ) ),
		array( __( 'Visits', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['sessions'] ), altmsa_cr_change( $cur['sessions'], $prev['sessions'] ) ),
		array( __( 'Key events', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['keyEvents'] ), altmsa_cr_change( $cur['keyEvents'], $prev['keyEvents'] ) ),
		array( __( 'Page views', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['views'] ), altmsa_cr_change( $cur['views'], $prev['views'] ) ),
	);
	if ( $search ) {
		$tiles[] = array( __( 'Clicks from Google', 'altima-multisite-analytics' ), altmsa_cr_num( $search['totals']['current']['clicks'] ), altmsa_cr_change( $search['totals']['current']['clicks'], $search['totals']['previous']['clicks'] ) );
		$tiles[] = array( __( 'Average Google position', 'altima-multisite-analytics' ), altmsa_cr_num( $search['totals']['current']['position'], 'pos' ), altmsa_cr_change( $search['totals']['current']['position'], $search['totals']['previous']['position'], true ) );
	} else {
		$tiles[] = array( __( 'Engaged visits', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['engagementRate'], 'pct' ), altmsa_cr_change_pts( $cur['engagementRate'], $prev['engagementRate'], $prev['sessions'] ) );
		$tiles[] = array( __( 'Average visit', 'altima-multisite-analytics' ), altmsa_cr_num( $cur['avgDuration'], 'dur' ), altmsa_cr_change( $cur['avgDuration'], $prev['avgDuration'] ) );
	}

	$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:0 0;margin:0 0 14px"><tr>';
	foreach ( $tiles as $i => $t ) {
		if ( $i > 0 && 0 === $i % 3 ) {
			$html .= '</tr><tr>';
		}
		$html .= '<td width="33%" style="padding:' . ( $i >= 3 ? '10px' : '0' ) . ' ' . ( 2 === $i % 3 ? '0' : '10px' ) . ' 0 0;vertical-align:top">';
		$html .= '<div style="background:#ffffff;border:1px solid #e6e7e9;border-radius:10px;padding:14px 14px 12px">';
		$html .= '<div style="font-size:12px;color:#646970;margin-bottom:4px">' . esc_html( $t[0] ) . '</div>';
		$html .= '<div style="font-size:22px;font-weight:700;color:#1d2327;line-height:1.2">' . esc_html( $t[1] ) . '</div>';
		$html .= '<div style="font-size:12px;margin-top:4px">' . $t[2] . '</div>'; // Built from escaped parts.
		$html .= '</div></td>';
	}
	$html .= '</tr></table>';
	/* translators: %s: previous period name. */
	$html .= '<p style="margin:-6px 0 14px;font-size:12px;color:#646970">' . esc_html( sprintf( __( 'Changes are compared with %s.', 'altima-multisite-analytics' ), $period['prev_label'] ) ) . '</p>';

	// Daily visitors.
	$bars = altmsa_cr_bars( $report['daily']['current']['users'] ?? array() );
	if ( $bars ) {
		$html .= '<div style="' . $card . '"><h2 style="' . $h2 . '">' . esc_html__( 'Visitors each day', 'altima-multisite-analytics' ) . '</h2>' . $bars;
		$dates = $report['daily']['dates'] ?? array();
		if ( $dates ) {
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="font-size:11px;color:#8c8f94;padding-top:4px">' . esc_html( altmsa_cr_day( $dates[0] ) ) . '</td><td style="font-size:11px;color:#8c8f94;padding-top:4px;text-align:right">' . esc_html( altmsa_cr_day( end( $dates ) ) ) . '</td></tr></table>';
		}
		$html .= '</div>';
	}

	// Highlights and recommendations.
	$wins = array();
	$todo = array();
	// The summary already covers overall visitors and key events.
	$skip = array( 'traffic-up', 'traffic-down', 'key-events-up', 'key-events-down' );
	foreach ( (array) ( $report['insights'] ?? array() ) as $ins ) {
		if ( in_array( $ins['id'] ?? '', $skip, true ) ) {
			continue;
		}
		if ( 'good' === $ins['level'] && count( $wins ) < 3 ) {
			$wins[] = $ins;
		} elseif ( in_array( $ins['level'], array( 'warning', 'critical' ), true ) && count( $todo ) < 3 ) {
			$todo[] = $ins;
		}
	}
	if ( $wins || $todo ) {
		$html .= '<div style="' . $card . '">';
		if ( $wins ) {
			$html .= '<h2 style="' . $h2 . '">' . esc_html__( 'Highlights', 'altima-multisite-analytics' ) . '</h2>';
			foreach ( $wins as $w ) {
				$html .= '<p style="margin:0 0 10px;font-size:14px;line-height:1.5"><span style="color:#1a7f37;font-weight:700">✓</span> <strong>' . esc_html( altmsa_cr_text( $w['title'] ) ) . '</strong><br><span style="color:#50575e">' . esc_html( altmsa_cr_text( $w['detail'] ) ) . '</span></p>';
			}
		}
		if ( $todo ) {
			$html .= '<h2 style="' . $h2 . ( $wins ? ';margin-top:18px' : '' ) . '">' . esc_html__( 'Worth a look', 'altima-multisite-analytics' ) . '</h2>';
			foreach ( $todo as $t ) {
				$html .= '<p style="margin:0 0 12px;font-size:14px;line-height:1.5"><span style="color:#b26a00;font-weight:700">→</span> <strong>' . esc_html( altmsa_cr_text( $t['title'] ) ) . '</strong><br><span style="color:#50575e">' . esc_html( altmsa_cr_text( $t['detail'] ) ) . '</span>';
				if ( ! empty( $t['action'] ) ) {
					$html .= '<br><span style="color:#1d2327"><em>' . esc_html__( 'Next step:', 'altima-multisite-analytics' ) . '</em> ' . esc_html( altmsa_cr_text( $t['action'] ) ) . '</span>';
				}
				$html .= '</p>';
			}
		}
		$html .= '</div>';
	}

	// Top pages.
	$pages = array_slice( (array) ( $report['pages'] ?? array() ), 0, 5 );
	if ( $pages ) {
		$html .= '<div style="' . $card . '"><h2 style="' . $h2 . '">' . esc_html__( 'Most visited pages', 'altima-multisite-analytics' ) . '</h2>';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse"><tr><th style="' . $th . '">' . esc_html__( 'Page', 'altima-multisite-analytics' ) . '</th><th style="' . $th . ';text-align:right">' . esc_html__( 'Views', 'altima-multisite-analytics' ) . '</th><th style="' . $th . ';text-align:right;width:70px">' . esc_html__( 'Change', 'altima-multisite-analytics' ) . '</th></tr>';
		foreach ( $pages as $p ) {
			$label = ! empty( $p['label'] ) ? altmsa_cr_page_title( (string) $p['label'], $name ) : altmsa_cr_text( (string) $p['name'] );
			$html .= '<tr><td style="' . $td . '">' . esc_html( wp_html_excerpt( $label, 60, '…' ) ) . '<br><span style="font-size:12px;color:#8c8f94">' . esc_html( wp_html_excerpt( altmsa_cr_text( (string) $p['name'] ), 60, '…' ) ) . '</span></td>';
			$html .= '<td style="' . $td . ';text-align:right">' . esc_html( altmsa_cr_num( $p['cur']['views'] ?? 0 ) ) . '</td>';
			$html .= '<td style="' . $td . ';text-align:right;font-size:12px">' . altmsa_cr_change( $p['cur']['views'] ?? 0, $p['prev']['views'] ?? 0 ) . '</td></tr>';
		}
		$html .= '</table></div>';
	}

	// Top searches.
	if ( $search && ! empty( $search['queries'] ) ) {
		$html .= '<div style="' . $card . '"><h2 style="' . $h2 . '">' . esc_html__( 'What people searched on Google to find the site', 'altima-multisite-analytics' ) . '</h2>';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse"><tr><th style="' . $th . '">' . esc_html__( 'Search', 'altima-multisite-analytics' ) . '</th><th style="' . $th . ';text-align:right">' . esc_html__( 'Clicks', 'altima-multisite-analytics' ) . '</th><th style="' . $th . ';text-align:right;width:80px">' . esc_html__( 'Position', 'altima-multisite-analytics' ) . '</th></tr>';
		foreach ( array_slice( $search['queries'], 0, 5 ) as $q ) {
			$html .= '<tr><td style="' . $td . '">' . esc_html( wp_html_excerpt( (string) $q['name'], 60, '…' ) ) . '</td>';
			$html .= '<td style="' . $td . ';text-align:right">' . esc_html( altmsa_cr_num( $q['cur']['clicks'] ?? 0 ) ) . '</td>';
			$html .= '<td style="' . $td . ';text-align:right">' . esc_html( altmsa_cr_num( $q['cur']['position'] ?? 0, 'pos' ) ) . '</td></tr>';
		}
		$html .= '</table><p style="margin:10px 0 0;font-size:12px;color:#646970">' . esc_html__( 'Position is the average spot in Google results; 1 is the top.', 'altima-multisite-analytics' ) . '</p></div>';
	}

	// Where visitors came from.
	$channels = array_slice( (array) ( $report['channels'] ?? array() ), 0, 5 );
	$total    = array_sum(
		array_map(
			static function ( $c ) {
				return (float) ( $c['cur']['sessions'] ?? 0 );
			},
			(array) ( $report['channels'] ?? array() )
		)
	);
	if ( $channels && $total > 0 ) {
		$html .= '<div style="' . $card . '"><h2 style="' . $h2 . '">' . esc_html__( 'Where visitors came from', 'altima-multisite-analytics' ) . '</h2>';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse">';
		foreach ( $channels as $c ) {
			$share = (float) ( $c['cur']['sessions'] ?? 0 ) / $total;
			$html .= '<tr><td style="padding:6px 10px 6px 0;font-size:14px;width:38%">' . esc_html( (string) $c['name'] ) . '</td>';
			$html .= '<td style="padding:6px 0"><div style="background:#f1f2f3;border-radius:4px;height:10px"><div style="width:' . max( 1, (int) round( $share * 100 ) ) . '%;background:#e24343;height:10px;border-radius:4px;font-size:0;line-height:0">&nbsp;</div></div></td>';
			$html .= '<td style="padding:6px 0 6px 10px;font-size:13px;color:#50575e;text-align:right;width:50px">' . esc_html( number_format_i18n( $share * 100, 0 ) ) . '%</td></tr>';
		}
		$html .= '</table></div>';
	}

	// Footer.
	$html .= '<p style="margin:18px 4px 6px;font-size:13px;color:#50575e;line-height:1.5">' . esc_html__( 'Questions about this report? Just reply to this email.', 'altima-multisite-analytics' ) . '</p>';
	/* translators: 1: agency name. */
	$html .= '<p style="margin:0 4px;font-size:12px;color:#8c8f94">' . esc_html( sprintf( __( 'Prepared by %s from Google Analytics and Google Search Console data.', 'altima-multisite-analytics' ), $agency ) ) . '</p>';
	$html .= '</div></div></body></html>';

	return array(
		'subject' => $subject,
		'html'    => $html,
	);
}

/* -------------------------------------------------------------------------
 * Sending
 * ---------------------------------------------------------------------- */

/**
 * True when Google Analytics recorded nothing in either period, which almost
 * always means tracking is missing, not that the site had no visitors.
 *
 * @param array $report Report.
 * @return bool
 */
function altmsa_cr_no_data( $report ) {
	return empty( $report['demo'] )
		&& ! (float) ( $report['totals']['current']['sessions'] ?? 0 )
		&& ! (float) ( $report['totals']['previous']['sessions'] ?? 0 );
}

/**
 * Build and email one site's report.
 *
 * @param string     $site_id Property id.
 * @param string[]   $to      Recipients.
 * @param array|null $period  Period; defaults to the latest complete one.
 * @param bool       $test    Test send (no copy to the agency, subject marked).
 * @return true|WP_Error
 */
function altmsa_cr_send( $site_id, $to, $period = null, $test = false ) {
	$site = altmsa_get_site( $site_id );
	if ( ! $site ) {
		return new WP_Error( 'altmsa_no_site', __( 'That site was not found.', 'altima-multisite-analytics' ) );
	}
	$to = array_values( array_filter( (array) $to, 'is_email' ) );
	if ( ! $to ) {
		return new WP_Error( 'altmsa_no_recipients', __( 'No valid email address to send to.', 'altima-multisite-analytics' ) );
	}

	$period = $period ? $period : altmsa_cr_period( altmsa_cr_settings()['frequency'] );
	$report = altmsa_get_report( (string) $site_id, 'detail', $period['range'] );
	if ( is_wp_error( $report ) ) {
		return $report;
	}

	if ( ! $test && altmsa_cr_no_data( $report ) ) {
		return new WP_Error( 'altmsa_cr_no_data', __( 'Not sent: Google Analytics recorded no visits for this period. Check the site\'s tracking code.', 'altima-multisite-analytics' ) );
	}

	$mail    = altmsa_cr_build( $site, $report, $period );
	$subject = $test ? '[' . __( 'Test', 'altima-multisite-analytics' ) . '] ' . $mail['subject'] : $mail['subject'];
	$headers = array(
		'Content-Type: text/html; charset=UTF-8',
		'Reply-To: ' . altmsa_cr_agency_name() . ' <' . altmsa_cr_reply_to() . '>',
	);
	if ( ! $test && altmsa_cr_settings()['copy_me'] && ! in_array( strtolower( altmsa_cr_reply_to() ), $to, true ) ) {
		$headers[] = 'Bcc: ' . altmsa_cr_reply_to();
	}

	// Show the agency's name as the sender (the address stays the site's own,
	// so SPF/DKIM keep passing).
	$from_name = static function () {
		return altmsa_cr_agency_name();
	};
	add_filter( 'wp_mail_from_name', $from_name, 20 );
	$sent = wp_mail( $to, $subject, $mail['html'], $headers );
	remove_filter( 'wp_mail_from_name', $from_name, 20 );

	return $sent ? true : new WP_Error( 'altmsa_mail_failed', __( 'WordPress could not send the email. Check your mail settings or SMTP plugin.', 'altima-multisite-analytics' ) );
}

/**
 * Add an entry to the send log (newest first, last 60 kept).
 *
 * @param array $entry { site, name, to, period, ok, error }.
 */
function altmsa_cr_log( $entry ) {
	$log = get_option( 'altmsa_report_log', array() );
	$log = is_array( $log ) ? $log : array();
	array_unshift( $log, array_merge( $entry, array( 'time' => time() ) ) );
	update_option( 'altmsa_report_log', array_slice( $log, 0, 60 ), false );
}

/**
 * Which period each site was last sent for: { site_id: period_key }.
 *
 * @return array
 */
function altmsa_cr_sent() {
	$sent = get_option( 'altmsa_report_sent', array() );
	return is_array( $sent ) ? $sent : array();
}

/**
 * Is the latest period still recent enough to send (or retry)?
 * Monthly: the first 7 days of the month. Weekly: Monday to Wednesday.
 *
 * @param string $frequency monthly | weekly.
 * @return bool
 */
function altmsa_cr_in_window( $frequency ) {
	if ( 'weekly' === $frequency ) {
		return (int) wp_date( 'N' ) <= 3;
	}
	return (int) wp_date( 'j' ) <= 7;
}

/**
 * Send any reports that are due. Runs from the daily job, and continues in
 * small batches so large agencies don't hit PHP time limits.
 *
 * @return int Reports attempted in this batch.
 */
function altmsa_cr_run() {
	$s = altmsa_cr_settings();
	$ready = (bool) apply_filters( 'altmsa_client_reports_ready', ! altmsa_is_demo() && altmsa_is_connected() );
	if ( empty( $s['enabled'] ) || ! $ready || ! altmsa_cr_in_window( $s['frequency'] ) ) {
		return 0;
	}

	$period  = altmsa_cr_period( $s['frequency'] );
	$sent    = altmsa_cr_sent();
	$tried   = get_transient( 'altmsa_report_tried' );
	$tried   = is_array( $tried ) && ( $tried['period'] ?? '' ) === $period['key'] ? $tried : array(
		'period' => $period['key'],
		'sites'  => array(),
	);
	$batch   = max( 1, (int) apply_filters( 'altmsa_client_report_batch', 5 ) );
	$count   = 0;
	$pending = false;

	foreach ( (array) apply_filters( 'altmsa_client_report_sites', altmsa_enabled_sites() ) as $id => $site ) {
		$to = altmsa_cr_recipients( $site );
		if ( ! $to || ( $sent[ $id ] ?? '' ) === $period['key'] || in_array( (string) $id, $tried['sites'], true ) ) {
			continue;
		}
		if ( $count >= $batch ) {
			$pending = true;
			break;
		}
		++$count;
		$tried['sites'][] = (string) $id;

		$result = altmsa_cr_send( (string) $id, $to, $period );
		if ( true === $result ) {
			$sent[ $id ] = $period['key'];
			update_option( 'altmsa_report_sent', $sent, false );
		}
		altmsa_cr_log(
			array(
				'site'   => (string) $id,
				'name'   => altmsa_site_name( $site ),
				'to'     => implode( ', ', $to ),
				'period' => $period['label'],
				'ok'     => true === $result,
				'error'  => is_wp_error( $result ) ? $result->get_error_message() : '',
			)
		);
	}

	// Sites that failed today are retried tomorrow, not again in this run.
	set_transient( 'altmsa_report_tried', $tried, 20 * HOUR_IN_SECONDS );

	if ( $pending && ! wp_next_scheduled( 'altmsa_report_batch_event' ) ) {
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'altmsa_report_batch_event' );
	}
	return $count;
}
add_action( 'altmsa_report_batch_event', 'altmsa_cr_run' );

/**
 * Run from the daily job.
 */
function altmsa_cr_daily() {
	altmsa_cr_run();
}
add_action( 'altmsa_daily_event', 'altmsa_cr_daily', 20 );

/* -------------------------------------------------------------------------
 * Admin actions: preview and test send
 * ---------------------------------------------------------------------- */

/**
 * Show a site's report in the browser.
 */
function altmsa_handle_report_preview() {
	altmsa_settings_guard( 'altmsa_report_preview' );
	$id   = isset( $_GET['site'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_GET['site'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- nonce checked in guard; digits only.
	$site = altmsa_get_site( $id );
	if ( ! $site ) {
		wp_die( esc_html__( 'That site was not found.', 'altima-multisite-analytics' ), 404 );
	}
	$period = altmsa_cr_period( altmsa_cr_settings()['frequency'] );
	$report = altmsa_get_report( $id, 'detail', $period['range'] );
	if ( is_wp_error( $report ) ) {
		wp_die( esc_html( $report->get_error_message() ) );
	}
	$mail = altmsa_cr_build( $site, $report, $period );
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $mail['html']; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts in altmsa_cr_build().
	exit;
}
add_action( 'admin_post_altmsa_report_preview', 'altmsa_handle_report_preview' );

/**
 * Email a site's report to the current user only.
 */
function altmsa_handle_report_test() {
	altmsa_settings_guard( 'altmsa_report_test' );
	$id   = isset( $_GET['site'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_GET['site'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- nonce checked in guard; digits only.
	$me   = wp_get_current_user()->user_email;
	$sent = altmsa_cr_send( $id, array( $me ), null, true );
	if ( is_wp_error( $sent ) ) {
		altmsa_settings_redirect( 'error', $sent->get_error_message(), 'altmsa-sites' );
	}
	/* translators: %s: email address. */
	altmsa_settings_redirect( 'success', sprintf( __( 'Test report sent to %s.', 'altima-multisite-analytics' ), $me ), 'altmsa-sites' );
}
add_action( 'admin_post_altmsa_report_test', 'altmsa_handle_report_test' );

/* -------------------------------------------------------------------------
 * Settings screen
 * ---------------------------------------------------------------------- */

/**
 * "Client reports" card on the Settings screen.
 */
function altmsa_cr_render_settings() {
	$s       = altmsa_cr_settings();
	$with    = array_filter(
		altmsa_enabled_sites(),
		static function ( $site ) {
			return (bool) altmsa_cr_recipients( $site );
		}
	);
	$log     = array_slice( (array) get_option( 'altmsa_report_log', array() ), 0, 8 );
	?>
	<div class="altmsa-card" id="altmsa-client-reports">
		<h2><?php esc_html_e( 'Client reports', 'altima-multisite-analytics' ); ?></h2>
		<p class="altmsa-muted"><?php esc_html_e( 'A branded, plain-English report for each site, emailed to its client automatically: key numbers and changes, a visitors chart, highlights and next steps, top pages, top Google searches and where visitors came from.', 'altima-multisite-analytics' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic reports', 'altima-multisite-analytics' ); ?></th>
				<td>
					<label><input type="checkbox" name="cr_enabled" value="1" <?php checked( (int) $s['enabled'], 1 ); ?>> <?php esc_html_e( 'Email each client their site\'s report', 'altima-multisite-analytics' ); ?></label>
					<p class="description">
						<?php
						/* translators: %d: number of sites. */
						echo esc_html( sprintf( _n( '%d site has a client email set.', '%d sites have a client email set.', count( $with ), 'altima-multisite-analytics' ), count( $with ) ) );
						?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=altmsa-sites' ) ); ?>"><?php esc_html_e( 'Set client emails on the Sites screen', 'altima-multisite-analytics' ); ?></a>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="altmsa-cr-frequency"><?php esc_html_e( 'How often', 'altima-multisite-analytics' ); ?></label></th>
				<td>
					<select id="altmsa-cr-frequency" name="cr_frequency">
						<option value="monthly" <?php selected( $s['frequency'], 'monthly' ); ?>><?php esc_html_e( 'Monthly, early on the 1st (covers the previous month)', 'altima-multisite-analytics' ); ?></option>
						<option value="weekly" <?php selected( $s['frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly, on Mondays (covers the previous Monday to Sunday)', 'altima-multisite-analytics' ); ?></option>
					</select>
					<p class="description">
						<?php
						/* translators: %s: period, e.g. October 2026. */
						echo esc_html( sprintf( __( 'The next reports cover %s.', 'altima-multisite-analytics' ), altmsa_cr_period( $s['frequency'], ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( 'weekly' === $s['frequency'] ? '+7 days' : 'first day of next month' ) )['label'] ) );
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="altmsa-cr-from"><?php esc_html_e( 'Your business name', 'altima-multisite-analytics' ); ?></label></th>
				<td>
					<input id="altmsa-cr-from" type="text" class="regular-text" name="cr_from_name" value="<?php echo esc_attr( $s['from_name'] ); ?>" placeholder="<?php echo esc_attr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>">
					<p class="description"><?php esc_html_e( 'Shown as the sender and on the report.', 'altima-multisite-analytics' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="altmsa-cr-reply"><?php esc_html_e( 'Replies go to', 'altima-multisite-analytics' ); ?></label></th>
				<td>
					<input id="altmsa-cr-reply" type="email" class="regular-text" name="cr_reply_to" value="<?php echo esc_attr( $s['reply_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
					<label class="altmsa-inline" style="margin-left:8px"><input type="checkbox" name="cr_copy_me" value="1" <?php checked( (int) $s['copy_me'], 1 ); ?>> <?php esc_html_e( 'Send me a copy (BCC)', 'altima-multisite-analytics' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="altmsa-cr-intro"><?php esc_html_e( 'Personal note', 'altima-multisite-analytics' ); ?></label></th>
				<td>
					<textarea id="altmsa-cr-intro" name="cr_intro" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'Optional. For example: Here is your website report for last month. Get in touch if you have any questions.', 'altima-multisite-analytics' ); ?>"><?php echo esc_textarea( $s['intro'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Shown at the top of every report. Use Preview or Send test on the Sites screen to see a report first.', 'altima-multisite-analytics' ); ?></p>
				</td>
			</tr>
		</table>

		<?php if ( $log ) : ?>
			<h3><?php esc_html_e( 'Recently sent', 'altima-multisite-analytics' ); ?></h3>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Site', 'altima-multisite-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Period', 'altima-multisite-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'To', 'altima-multisite-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'altima-multisite-analytics' ); ?></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $log as $row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['period'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['to'] ?? '' ) ); ?></td>
							<td>
								<?php if ( ! empty( $row['ok'] ) ) : ?>
									<span class="altmsa-pill is-good"><?php esc_html_e( 'Sent', 'altima-multisite-analytics' ); ?></span>
								<?php else : ?>
									<span class="altmsa-pill is-bad"><?php esc_html_e( 'Failed', 'altima-multisite-analytics' ); ?></span>
									<span class="altmsa-muted"><?php echo esc_html( (string) ( $row['error'] ?? '' ) ); ?></span>
								<?php endif; ?>
								<span class="altmsa-muted"><?php echo esc_html( wp_date( 'j M, H:i', (int) ( $row['time'] ?? 0 ) ) ); ?></span>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php submit_button( __( 'Save settings', 'altima-multisite-analytics' ) ); ?>
	</div>
	<?php
}

/**
 * Read the "Client reports" fields from the Settings form.
 *
 * @param array $post Unslashed $_POST.
 * @return array Value for the client_reports setting.
 */
function altmsa_cr_settings_from_post( $post ) {
	$reply = sanitize_email( (string) ( $post['cr_reply_to'] ?? '' ) );
	return array(
		'enabled'   => empty( $post['cr_enabled'] ) ? 0 : 1,
		'frequency' => ( $post['cr_frequency'] ?? '' ) === 'weekly' ? 'weekly' : 'monthly',
		'from_name' => sanitize_text_field( (string) ( $post['cr_from_name'] ?? '' ) ),
		'reply_to'  => is_email( $reply ) ? $reply : '',
		'intro'     => sanitize_textarea_field( (string) ( $post['cr_intro'] ?? '' ) ),
		'copy_me'   => empty( $post['cr_copy_me'] ) ? 0 : 1,
	);
}

/**
 * Preview and test links for one site.
 *
 * @param string $id Property id.
 * @return array { preview, test }
 */
function altmsa_cr_links( $id ) {
	return array(
		'preview' => wp_nonce_url( add_query_arg( array( 'action' => 'altmsa_report_preview', 'site' => $id ), admin_url( 'admin-post.php' ) ), 'altmsa_report_preview' ),
		'test'    => wp_nonce_url( add_query_arg( array( 'action' => 'altmsa_report_test', 'site' => $id ), admin_url( 'admin-post.php' ) ), 'altmsa_report_test' ),
	);
}
