<?php
/**
 * Admin menu and shared admin chrome.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the Analytics menu.
 */
function altmsa_admin_menu() {
	$cap_view   = is_multisite() && is_super_admin() ? 'read' : ALTMSA_CAP_VIEW;
	$cap_manage = is_multisite() && is_super_admin() ? 'read' : ALTMSA_CAP_MANAGE;

	add_menu_page(
		__( 'Altima Multisite Analytics', 'altima-multisite-analytics' ),
		__( 'Analytics', 'altima-multisite-analytics' ),
		$cap_view,
		'altmsa-dashboard',
		'altmsa_render_dashboard',
		'dashicons-chart-area'
	);
	add_submenu_page( 'altmsa-dashboard', __( 'Analytics dashboard', 'altima-multisite-analytics' ), __( 'Dashboard', 'altima-multisite-analytics' ), $cap_view, 'altmsa-dashboard', 'altmsa_render_dashboard' );
	add_submenu_page( 'altmsa-dashboard', __( 'Sites', 'altima-multisite-analytics' ), __( 'Sites', 'altima-multisite-analytics' ), $cap_manage, 'altmsa-sites', 'altmsa_render_sites_page' );
	add_submenu_page( 'altmsa-dashboard', __( 'Analytics settings', 'altima-multisite-analytics' ), __( 'Settings', 'altima-multisite-analytics' ), $cap_manage, 'altmsa-settings', 'altmsa_render_settings' );
}
add_action( 'admin_menu', 'altmsa_admin_menu' );

/**
 * Enqueue admin assets on our screens only.
 *
 * @param string $hook Screen hook.
 */
function altmsa_admin_assets( $hook ) {
	if ( false === strpos( (string) $hook, 'altmsa-' ) ) {
		return;
	}
	wp_enqueue_style( 'altmsa-admin', ALTMSA_URL . 'assets/css/admin.css', array(), ALTMSA_VERSION );

	if ( false !== strpos( (string) $hook, 'altmsa-settings' ) || false !== strpos( (string) $hook, 'altmsa-sites' ) ) {
		wp_enqueue_script( 'altmsa-admin-pages', ALTMSA_URL . 'assets/js/admin-pages.js', array(), ALTMSA_VERSION, true );
	}

	if ( 'toplevel_page_altmsa-dashboard' === $hook ) {
		wp_enqueue_script( 'altmsa-maps', ALTMSA_URL . 'assets/js/maps.js', array(), ALTMSA_VERSION, true );
		wp_enqueue_script( 'altmsa-dashboard', ALTMSA_URL . 'assets/js/dashboard.js', array( 'altmsa-maps' ), ALTMSA_VERSION, true );
		wp_localize_script(
			'altmsa-dashboard',
			'ALTMSA',
			array(
				'root'      => esc_url_raw( rest_url( 'altmsa/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'range'     => (int) altmsa_get_setting( 'default_range', 28 ),
				'canManage' => altmsa_user_can( ALTMSA_CAP_MANAGE ),
				'demo'      => altmsa_is_demo(),
				'settings'  => admin_url( 'admin.php?page=altmsa-settings' ),
				'sitesUrl'  => admin_url( 'admin.php?page=altmsa-sites' ),
				'connectUrl' => altmsa_user_can( ALTMSA_CAP_MANAGE ) ? add_query_arg( '_wpnonce', wp_create_nonce( 'altmsa_connect_start' ), admin_url( 'admin-post.php?action=altmsa_connect_start' ) ) : '',
				'locale'    => str_replace( '_', '-', get_user_locale() ),
				'currency'  => (string) apply_filters( 'altmsa_currency', 'USD' ),
			)
		);
	}
}
add_action( 'admin_enqueue_scripts', 'altmsa_admin_assets' );

/**
 * Brand bar shown on every plugin screen.
 *
 * @param string $active Active page slug.
 */
function altmsa_render_topbar( $active ) {
	$items = array(
		'altmsa-dashboard' => array( __( 'Dashboard', 'altima-multisite-analytics' ), 'dashicons-chart-area', ALTMSA_CAP_VIEW ),
		'altmsa-sites'     => array( __( 'Sites', 'altima-multisite-analytics' ), 'dashicons-admin-site-alt3', ALTMSA_CAP_MANAGE ),
		'altmsa-settings'  => array( __( 'Settings', 'altima-multisite-analytics' ), 'dashicons-admin-generic', ALTMSA_CAP_MANAGE ),
	);
	?>
	<div class="altmsa-topbar">
		<a class="altmsa-brand" href="<?php echo esc_url( admin_url( 'admin.php?page=altmsa-dashboard' ) ); ?>">
			<span class="altmsa-brand-dot" aria-hidden="true"></span>
			<span><?php esc_html_e( 'Altima Multisite Analytics', 'altima-multisite-analytics' ); ?></span>
		</a>
		<nav class="altmsa-nav" aria-label="<?php esc_attr_e( 'Analytics sections', 'altima-multisite-analytics' ); ?>">
			<?php foreach ( $items as $slug => $item ) : ?>
				<?php if ( altmsa_user_can( $item[2] ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" class="<?php echo $slug === $active ? 'is-active' : ''; ?>"<?php echo $slug === $active ? ' aria-current="page"' : ''; ?>>
						<span class="dashicons <?php echo esc_attr( $item[1] ); ?>" aria-hidden="true"></span><?php echo esc_html( $item[0] ); ?>
					</a>
				<?php endif; ?>
			<?php endforeach; ?>
		</nav>
		<span class="altmsa-by"><?php esc_html_e( 'by Altima Web', 'altima-multisite-analytics' ); ?></span>
	</div>
	<?php if ( altmsa_is_demo() ) : ?>
		<div class="altmsa-demo-banner" role="status">
			<span class="dashicons dashicons-info" aria-hidden="true"></span>
			<span>
				<strong><?php esc_html_e( 'Demo data.', 'altima-multisite-analytics' ); ?></strong>
				<?php esc_html_e( 'These six sites and their numbers are invented so you can explore the dashboard.', 'altima-multisite-analytics' ); ?>
			</span>
			<?php if ( altmsa_user_can( ALTMSA_CAP_MANAGE ) ) : ?>
				<a class="button button-small button-primary" href="<?php echo esc_url( altmsa_connect_start_url() ); ?>"><?php esc_html_e( 'Sign in with Google to see your sites', 'altima-multisite-analytics' ); ?></a>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php
	altmsa_render_notice();
}

/**
 * Show a one-off notice passed in the URL by our own redirects.
 */
function altmsa_render_notice() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
	$key = isset( $_GET['altmsa_notice'] ) ? sanitize_key( wp_unslash( $_GET['altmsa_notice'] ) ) : '';
	// phpcs:enable
	if ( '' === $key ) {
		return;
	}
	$stored = get_transient( 'altmsa_notice_' . get_current_user_id() );
	delete_transient( 'altmsa_notice_' . get_current_user_id() );

	$fixed = array(
		'connected' => array( 'success', __( 'Google Analytics is connected. Choose which properties to show below.', 'altima-multisite-analytics' ) ),
		'saved'     => array( 'success', __( 'Settings saved.', 'altima-multisite-analytics' ) ),
	);

	if ( isset( $fixed[ $key ] ) ) {
		list( $type, $msg ) = $fixed[ $key ];
	} elseif ( is_array( $stored ) ) {
		$type = $stored['type'];
		$msg  = $stored['message'];
	} else {
		return;
	}
	printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $msg ) );
}

/**
 * Store a notice and redirect back to a plugin page.
 *
 * @param string $type    success | error | warning | info.
 * @param string $message Message.
 * @param string $page    Page slug.
 */
function altmsa_settings_redirect( $type, $message, $page = 'altmsa-settings' ) {
	set_transient(
		'altmsa_notice_' . get_current_user_id(),
		array(
			'type'    => $type,
			'message' => $message,
		),
		MINUTE_IN_SECONDS * 5
	);
	wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&altmsa_notice=msg' ) );
	exit;
}
