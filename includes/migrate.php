<?php
/**
 * One-time move from the plugin's earlier name ("MultiSite Analytics",
 * prefix msa_) to Altima Multisite Analytics (prefix altmsa_), so existing
 * sites keep their settings, site list and Google connection.
 *
 * The old copies are removed afterwards, so deleting the old plugin later
 * cannot revoke the Google connection that was carried over.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Run the move once.
 */
function altmsa_migrate_from_msa() {
	if ( get_option( 'altmsa_migrated' ) ) {
		return;
	}

	$options = array( 'settings', 'oauth_tokens', 'sites', 'last_sync', 'cache_gen', 'connect_base', 'report_log', 'report_sent', 'gsc_sites' );
	$moved   = 0;
	foreach ( $options as $name ) {
		$old = get_option( 'msa_' . $name, null );
		if ( null === $old ) {
			continue;
		}
		if ( null === get_option( 'altmsa_' . $name, null ) ) {
			add_option( 'altmsa_' . $name, $old, '', false );
			++$moved;
		}
		delete_option( 'msa_' . $name );
	}

	global $wpdb;
	foreach ( array( 'prefs', 'connect_pending' ) as $meta ) {
		$wpdb->update( $wpdb->usermeta, array( 'meta_key' => 'altmsa_' . $meta ), array( 'meta_key' => 'msa_' . $meta ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- one-time key rename.
	}

	if ( function_exists( 'wp_roles' ) ) {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( 'msa_view_analytics' );
			$role->remove_cap( 'msa_manage_analytics' );
		}
	}

	foreach ( array( 'msa_daily_event', 'msa_report_batch_event', 'msa_monitor_event' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	update_option( 'altmsa_migrated', $moved ? 'from-msa' : 'fresh', false );

	if ( $moved ) {
		altmsa_sync_role_caps();
		if ( ! wp_next_scheduled( 'altmsa_daily_event' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'altmsa_daily_event' );
		}
	}
}
add_action( 'plugins_loaded', 'altmsa_migrate_from_msa', 1 );
