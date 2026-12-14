<?php
/**
 * Plugin Name:       Altima Multisite Analytics
 * Plugin URI:        https://altimaweb.com/multisite-analytics/
 * Description:       One dashboard for every Google Analytics 4 property you manage. Switch between sites, compare periods and read plain-English insights without logging in to each WordPress admin or Google Analytics.
 * Version:           1.5.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Altima Web
 * Author URI:        https://altimaweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       altima-multisite-analytics
 * Domain Path:       /languages
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALTMSA_VERSION', '1.5.1' );
define( 'ALTMSA_FILE', __FILE__ );
define( 'ALTMSA_DIR', plugin_dir_path( __FILE__ ) );
define( 'ALTMSA_URL', plugin_dir_url( __FILE__ ) );
define( 'ALTMSA_CAP_VIEW', 'altmsa_view_analytics' );
define( 'ALTMSA_CAP_MANAGE', 'altmsa_manage_analytics' );

require_once ALTMSA_DIR . 'includes/helpers.php';
require_once ALTMSA_DIR . 'includes/migrate.php';
require_once ALTMSA_DIR . 'includes/google-auth.php';
require_once ALTMSA_DIR . 'includes/connect.php';
require_once ALTMSA_DIR . 'includes/google-api.php';
require_once ALTMSA_DIR . 'includes/search-console.php';
require_once ALTMSA_DIR . 'includes/pagespeed.php';
require_once ALTMSA_DIR . 'includes/wp-integrations.php';
require_once ALTMSA_DIR . 'includes/sites.php';
require_once ALTMSA_DIR . 'includes/demo.php';
require_once ALTMSA_DIR . 'includes/reports.php';
require_once ALTMSA_DIR . 'includes/insights.php';
require_once ALTMSA_DIR . 'includes/rest.php';
require_once ALTMSA_DIR . 'includes/digest.php';
require_once ALTMSA_DIR . 'includes/client-reports.php';

if ( is_admin() ) {
	require_once ALTMSA_DIR . 'includes/admin/menu.php';
	require_once ALTMSA_DIR . 'includes/admin/dashboard.php';
	require_once ALTMSA_DIR . 'includes/admin/settings.php';
	require_once ALTMSA_DIR . 'includes/admin/sites.php';
}

register_activation_hook( __FILE__, 'altmsa_activate' );
register_deactivation_hook( __FILE__, 'altmsa_deactivate' );

/**
 * Activation: grant capabilities and schedule the cache warmer and digest.
 */
function altmsa_activate() {
	altmsa_migrate_from_msa();
	altmsa_sync_role_caps();

	if ( ! wp_next_scheduled( 'altmsa_daily_event' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'altmsa_daily_event' );
	}
}

/**
 * Deactivation: stop scheduled work. Data and settings are kept.
 */
function altmsa_deactivate() {
	wp_clear_scheduled_hook( 'altmsa_daily_event' );
	wp_clear_scheduled_hook( 'altmsa_report_batch_event' );
}

/**
 * "Dashboard" and "Settings" shortcuts on the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function altmsa_plugin_links( $links ) {
	array_unshift(
		$links,
		'<a href="' . esc_url( admin_url( 'admin.php?page=altmsa-dashboard' ) ) . '">' . esc_html__( 'Dashboard', 'altima-multisite-analytics' ) . '</a>',
		'<a href="' . esc_url( admin_url( 'admin.php?page=altmsa-settings' ) ) . '">' . esc_html__( 'Settings', 'altima-multisite-analytics' ) . '</a>'
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'altmsa_plugin_links' );
