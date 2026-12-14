<?php
/**
 * Settings, capabilities, encryption and date helpers.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default settings.
 *
 * @return array
 */
function altmsa_default_settings() {
	return array(
		'auth_mode'         => 'demo', // demo | connect | service | oauth.
		'client_id'         => '',
		'client_secret'     => '', // Encrypted.
		'service_json'      => '', // Encrypted.
		'cache_minutes'     => 60,
		'default_range'     => 28,
		'view_roles'        => array( 'administrator' ),
		'digest_enabled'    => 0,
		'digest_recipients' => '',
		'digest_day'        => 'monday',
		'psi_key'           => '', // Encrypted, optional.
		'client_reports'    => array(), // See altmsa_cr_settings().
	);
}

/**
 * Read all settings, merged over defaults.
 *
 * @return array
 */
function altmsa_settings() {
	$saved = get_option( 'altmsa_settings', array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), altmsa_default_settings() );
}

/**
 * Read one setting.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Fallback.
 * @return mixed
 */
function altmsa_get_setting( $key, $default = null ) {
	$all = altmsa_settings();
	return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
}

/**
 * Write several settings at once.
 *
 * @param array $changes Key => value.
 */
function altmsa_update_settings( $changes ) {
	$all = array_merge( altmsa_settings(), $changes );
	update_option( 'altmsa_settings', $all, false );
}

/**
 * True while the plugin is showing generated sample data.
 *
 * @return bool
 */
function altmsa_is_demo() {
	return 'demo' === altmsa_get_setting( 'auth_mode' );
}

/* -------------------------------------------------------------------------
 * Capabilities
 * ---------------------------------------------------------------------- */

/**
 * Give the view capability to the roles chosen in settings, and the manage
 * capability to administrators only.
 */
function altmsa_sync_role_caps() {
	$view_roles = (array) altmsa_get_setting( 'view_roles', array( 'administrator' ) );
	$view_roles[] = 'administrator';

	foreach ( wp_roles()->role_objects as $name => $role ) {
		if ( in_array( $name, $view_roles, true ) ) {
			$role->add_cap( ALTMSA_CAP_VIEW );
		} else {
			$role->remove_cap( ALTMSA_CAP_VIEW );
		}

		if ( 'administrator' === $name ) {
			$role->add_cap( ALTMSA_CAP_MANAGE );
		}
	}
}

/**
 * Super admins on multisite always qualify even without role caps.
 *
 * @param string $cap Capability.
 * @return bool
 */
function altmsa_user_can( $cap ) {
	return current_user_can( $cap ) || ( is_multisite() && is_super_admin() );
}

/* -------------------------------------------------------------------------
 * Encryption for stored secrets (refresh token, client secret, service key).
 * Uses libsodium, which WordPress bundles a polyfill for since 5.2.
 * ---------------------------------------------------------------------- */

/**
 * 32-byte key derived from this site's auth salt.
 *
 * @return string
 */
function altmsa_crypto_key() {
	return sodium_crypto_generichash( wp_salt( 'auth' ) . '|msa-v1', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}

/**
 * Encrypt a string. Empty input stays empty.
 *
 * @param string $plain Plain text.
 * @return string Base64 cipher text.
 */
function altmsa_encrypt( $plain ) {
	if ( '' === (string) $plain ) {
		return '';
	}
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return 'msa1:' . base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, altmsa_crypto_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
}

/**
 * Decrypt a string from altmsa_encrypt(). Returns '' if it cannot be read
 * (for example after the site's salts were rotated).
 *
 * @param string $cipher Cipher text.
 * @return string
 */
function altmsa_decrypt( $cipher ) {
	if ( 0 !== strpos( (string) $cipher, 'msa1:' ) ) {
		return '';
	}
	$raw = base64_decode( substr( $cipher, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return '';
	}
	$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	$plain = sodium_crypto_secretbox_open( $box, $nonce, altmsa_crypto_key() );
	return false === $plain ? '' : $plain;
}

/* -------------------------------------------------------------------------
 * Date ranges
 * ---------------------------------------------------------------------- */

/**
 * Allowed preset ranges, in days.
 *
 * @return int[]
 */
function altmsa_range_presets() {
	return array( 7, 28, 90, 365 );
}

/**
 * Build the current and comparison periods. Periods end yesterday so a
 * half-finished day never reads as a drop.
 *
 * @param int    $days    Length in days.
 * @param string $compare 'previous' or 'yoy'.
 * @param string $start   Optional custom start (Y-m-d).
 * @param string $end     Optional custom end (Y-m-d).
 * @return array { current: {start,end}, previous: {start,end}, days, compare }
 */
function altmsa_build_range( $days = 28, $compare = 'previous', $start = '', $end = '' ) {
	$tz = wp_timezone();

	$valid = static function ( $d ) {
		return is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );
	};

	if ( $valid( $start ) && $valid( $end ) && $start <= $end ) {
		$cur_start = new DateTimeImmutable( $start, $tz );
		$cur_end   = new DateTimeImmutable( $end, $tz );
		$days      = (int) $cur_start->diff( $cur_end )->days + 1;
	} else {
		$days      = in_array( (int) $days, altmsa_range_presets(), true ) ? (int) $days : 28;
		$cur_end   = ( new DateTimeImmutable( 'yesterday', $tz ) );
		$cur_start = $cur_end->modify( '-' . ( $days - 1 ) . ' days' );
	}

	$days = max( 1, min( 730, $days ) );

	if ( 'yoy' === $compare ) {
		$prev_start = $cur_start->modify( '-1 year' );
		$prev_end   = $cur_end->modify( '-1 year' );
	} else {
		$compare    = 'previous';
		$prev_end   = $cur_start->modify( '-1 day' );
		$prev_start = $prev_end->modify( '-' . ( $days - 1 ) . ' days' );
	}

	return array(
		'days'     => $days,
		'compare'  => $compare,
		'current'  => array(
			'start' => $cur_start->format( 'Y-m-d' ),
			'end'   => $cur_end->format( 'Y-m-d' ),
		),
		'previous' => array(
			'start' => $prev_start->format( 'Y-m-d' ),
			'end'   => $prev_end->format( 'Y-m-d' ),
		),
	);
}

/**
 * Percentage change, or null when there is no baseline.
 *
 * @param float $now  Current value.
 * @param float $then Previous value.
 * @return float|null
 */
function altmsa_pct_change( $now, $then ) {
	$then = (float) $then;
	if ( $then <= 0 ) {
		return null;
	}
	return ( (float) $now - $then ) / $then * 100;
}

/**
 * Short human number: 1,234 / 12.3k / 1.2M.
 *
 * @param float $n Number.
 * @return string
 */
function altmsa_short_number( $n ) {
	$n = (float) $n;
	if ( abs( $n ) >= 1000000 ) {
		return number_format_i18n( $n / 1000000, 1 ) . 'M';
	}
	if ( abs( $n ) >= 10000 ) {
		return number_format_i18n( $n / 1000, 1 ) . 'k';
	}
	return number_format_i18n( round( $n ) );
}

/**
 * Signed percentage text, e.g. "+12%" or "−8%".
 *
 * @param float|null $pct Percentage.
 * @return string
 */
function altmsa_pct_text( $pct ) {
	if ( null === $pct ) {
		return '—';
	}
	$r = round( $pct );
	return ( $r > 0 ? '+' : ( $r < 0 ? '−' : '' ) ) . number_format_i18n( abs( $r ) ) . '%';
}

/**
 * Unsigned percentage for headlines that already say "up" or "down".
 *
 * @param float|null $pct Percentage.
 * @return string
 */
function altmsa_pct_plain( $pct ) {
	return null === $pct ? '—' : number_format_i18n( abs( round( $pct ) ) ) . '%';
}
