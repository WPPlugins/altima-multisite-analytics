<?php
/**
 * Daily job: warm the cache for the default view, and once a week email a
 * portfolio digest (every site, its trend, and its most urgent insight).
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily cron handler.
 */
function altmsa_run_daily() {
	if ( ! altmsa_is_demo() && ! altmsa_is_connected() ) {
		return;
	}

	$range = altmsa_build_range( (int) altmsa_get_setting( 'default_range', 28 ) );
	// Runs in the background, so slow Google properties get the long wait.
	foreach ( array_keys( altmsa_enabled_sites() ) as $id ) {
		altmsa_get_report( (string) $id, 'summary', $range, true, true );
	}

	$day = strtolower( (string) altmsa_get_setting( 'digest_day', 'monday' ) );
	if ( altmsa_get_setting( 'digest_enabled' ) && strtolower( wp_date( 'l' ) ) === $day ) {
		altmsa_send_digest();
	}
}
add_action( 'altmsa_daily_event', 'altmsa_run_daily' );

/**
 * Digest recipients.
 *
 * @return string[]
 */
function altmsa_digest_recipients() {
	$raw  = (string) altmsa_get_setting( 'digest_recipients', '' );
	$list = array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', $raw ) ) );
	if ( ! $list ) {
		$list = array( get_option( 'admin_email' ) );
	}
	return array_values( array_unique( $list ) );
}

/**
 * Build and send the weekly digest (last 7 days vs the 7 before).
 *
 * @return bool|WP_Error
 */
function altmsa_send_digest() {
	$range = altmsa_build_range( 7 );
	$rows  = array();

	foreach ( altmsa_enabled_sites() as $id => $site ) {
		$report = altmsa_get_report( (string) $id, 'summary', $range );
		if ( is_wp_error( $report ) ) {
			$rows[] = array(
				'name'  => altmsa_site_name( $site ),
				'error' => $report->get_error_message(),
			);
			continue;
		}
		$rows[] = array(
			'name'    => altmsa_site_name( $site ),
			'users'   => $report['totals']['current']['users'],
			'pct'     => altmsa_pct_change( $report['totals']['current']['users'], $report['totals']['previous']['users'] ),
			'events'  => $report['totals']['current']['keyEvents'],
			'health'  => $report['health'],
			'insight' => $report['insights'][0] ?? null,
		);
	}

	if ( ! $rows ) {
		return new WP_Error( 'altmsa_no_sites', __( 'No sites are enabled.', 'altima-multisite-analytics' ) );
	}

	// Worst first, so the email leads with what needs attention.
	usort(
		$rows,
		static function ( $a, $b ) {
			$sa = isset( $a['health']['score'] ) ? (int) $a['health']['score'] : -1;
			$sb = isset( $b['health']['score'] ) ? (int) $b['health']['score'] : -1;
			return $sa <=> $sb;
		}
	);

	$html  = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#1d2327;max-width:680px">';
	$html .= '<h2 style="margin:0 0 4px">' . esc_html__( 'Weekly analytics digest', 'altima-multisite-analytics' ) . '</h2>';
	/* translators: 1: start date, 2: end date. */
	$html .= '<p style="color:#646970;margin:0 0 16px">' . esc_html( sprintf( __( '%1$s to %2$s, compared with the week before.', 'altima-multisite-analytics' ), $range['current']['start'], $range['current']['end'] ) ) . '</p>';
	$html .= '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:14px">';
	$html .= '<tr style="background:#f6f7f7;text-align:left"><th>' . esc_html__( 'Site', 'altima-multisite-analytics' ) . '</th><th>' . esc_html__( 'Visitors', 'altima-multisite-analytics' ) . '</th><th>' . esc_html__( 'Change', 'altima-multisite-analytics' ) . '</th><th>' . esc_html__( 'Key events', 'altima-multisite-analytics' ) . '</th><th>' . esc_html__( 'Health', 'altima-multisite-analytics' ) . '</th></tr>';

	foreach ( $rows as $r ) {
		$html .= '<tr style="border-top:1px solid #e2e4e7;vertical-align:top"><td><strong>' . esc_html( $r['name'] ) . '</strong>';
		if ( isset( $r['error'] ) ) {
			$html .= '<br><span style="color:#b32d2e">' . esc_html( $r['error'] ) . '</span></td><td colspan="4"></td></tr>';
			continue;
		}
		if ( $r['insight'] ) {
			$html .= '<br><span style="color:#50575e">' . esc_html( $r['insight']['title'] ) . '</span>';
		}
		$color = null === $r['pct'] ? '#646970' : ( $r['pct'] < 0 ? '#b32d2e' : '#1a6b33' );
		$html .= '</td><td>' . esc_html( number_format_i18n( $r['users'] ) ) . '</td>';
		$html .= '<td style="color:' . esc_attr( $color ) . '">' . esc_html( altmsa_pct_text( $r['pct'] ) ) . '</td>';
		$html .= '<td>' . esc_html( number_format_i18n( $r['events'] ) ) . '</td>';
		$html .= '<td>' . esc_html( ( null === $r['health']['score'] ? '' : $r['health']['score'] . ' · ' ) . $r['health']['label'] ) . '</td></tr>';
	}

	$html .= '</table>';
	$html .= '<p style="margin-top:18px"><a href="' . esc_url( admin_url( 'admin.php?page=altmsa-dashboard' ) ) . '" style="background:#2271b1;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">' . esc_html__( 'Open the dashboard', 'altima-multisite-analytics' ) . '</a></p>';
	if ( altmsa_is_demo() ) {
		$html .= '<p style="color:#8a5a00">' . esc_html__( 'These are demo numbers. Connect Google Analytics in Settings to see your real sites.', 'altima-multisite-analytics' ) . '</p>';
	}
	$html .= '</div>';

	$subject = sprintf(
		/* translators: %s: site name. */
		__( '[%s] Weekly analytics digest', 'altima-multisite-analytics' ),
		wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
	);

	$sent = wp_mail( altmsa_digest_recipients(), $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
	return $sent ? true : new WP_Error( 'altmsa_mail_failed', __( 'WordPress could not send the email. Check your mail settings or SMTP plugin.', 'altima-multisite-analytics' ) );
}
