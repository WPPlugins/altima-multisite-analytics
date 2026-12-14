<?php
/**
 * Uninstall: remove every option, transient, user preference and capability
 * this plugin created. Google access is also revoked (best effort).
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$altmsa_tokens = get_option( 'altmsa_oauth_tokens', array() );
if ( ! empty( $altmsa_tokens['refresh'] ) ) {
	// The key needed to decrypt it may still be derivable; revoke if so.
	$altmsa_key = function_exists( 'sodium_crypto_generichash' ) ? sodium_crypto_generichash( wp_salt( 'auth' ) . '|msa-v1', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) : '';
	$altmsa_raw = 0 === strpos( $altmsa_tokens['refresh'], 'msa1:' ) ? base64_decode( substr( $altmsa_tokens['refresh'], 5 ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	if ( $altmsa_key && $altmsa_raw && strlen( $altmsa_raw ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		$altmsa_plain = sodium_crypto_secretbox_open( substr( $altmsa_raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $altmsa_raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $altmsa_key );
		if ( $altmsa_plain ) {
			wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'timeout' => 5, 'body' => array( 'token' => $altmsa_plain ) ) );
		}
	}
}

foreach ( array( 'altmsa_settings', 'altmsa_oauth_tokens', 'altmsa_sites', 'altmsa_last_sync', 'altmsa_cache_gen', 'altmsa_connect_base', 'altmsa_report_log', 'altmsa_report_sent', 'altmsa_gsc_sites', 'altmsa_migrated' ) as $altmsa_opt ) {
	delete_option( $altmsa_opt );
}

global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_altmsa\_%' OR option_name LIKE '\_transient\_timeout\_altmsa\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_metadata( 'user', 0, 'altmsa_prefs', '', true );
delete_metadata( 'user', 0, 'altmsa_connect_pending', '', true );

foreach ( wp_roles()->role_objects as $altmsa_role ) {
	$altmsa_role->remove_cap( 'altmsa_view_analytics' );
	$altmsa_role->remove_cap( 'altmsa_manage_analytics' );
}

wp_clear_scheduled_hook( 'altmsa_daily_event' );
wp_clear_scheduled_hook( 'altmsa_report_batch_event' );
