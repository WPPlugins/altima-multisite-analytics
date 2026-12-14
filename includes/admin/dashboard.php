<?php
/**
 * Dashboard screen. The page is a shell; assets/js/dashboard.js fills it from
 * the altmsa/v1 REST routes so many sites load in parallel without timeouts.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the dashboard shell.
 */
function altmsa_render_dashboard() {
	if ( ! altmsa_user_can( ALTMSA_CAP_VIEW ) ) {
		wp_die( esc_html__( 'You are not allowed to view this page.', 'altima-multisite-analytics' ), 403 );
	}

	$ready = altmsa_is_demo() || altmsa_is_connected();
	?>
	<div class="wrap altmsa-wrap">
		<?php altmsa_render_topbar( 'altmsa-dashboard' ); ?>
		<h1 class="screen-reader-text"><?php esc_html_e( 'Analytics dashboard', 'altima-multisite-analytics' ); ?></h1>

		<?php if ( ! $ready ) : ?>
			<div class="altmsa-card altmsa-empty">
				<h2><?php esc_html_e( 'Connect Google Analytics to get started', 'altima-multisite-analytics' ); ?></h2>
				<p><?php esc_html_e( 'Once connected, every GA4 property you manage appears here in one place, with insights for each.', 'altima-multisite-analytics' ); ?></p>
				<?php if ( altmsa_user_can( ALTMSA_CAP_MANAGE ) ) : ?>
					<a class="altmsa-google-btn" href="<?php echo esc_url( altmsa_connect_start_url() ); ?>"><?php esc_html_e( 'Sign in with Google', 'altima-multisite-analytics' ); ?></a>
				<?php else : ?>
					<p><?php esc_html_e( 'Ask an administrator to connect Google Analytics.', 'altima-multisite-analytics' ); ?></p>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<div class="altmsa-toolbar" role="toolbar" aria-label="<?php esc_attr_e( 'Dashboard filters', 'altima-multisite-analytics' ); ?>">
				<label class="altmsa-field altmsa-field-site">
					<span><?php esc_html_e( 'Site', 'altima-multisite-analytics' ); ?></span>
					<select id="altmsa-site"><option value=""><?php esc_html_e( 'All sites (overview)', 'altima-multisite-analytics' ); ?></option></select>
				</label>
				<label class="altmsa-field" id="altmsa-group-wrap" hidden>
					<span><?php esc_html_e( 'Group', 'altima-multisite-analytics' ); ?></span>
					<select id="altmsa-group"><option value=""><?php esc_html_e( 'All groups', 'altima-multisite-analytics' ); ?></option></select>
				</label>
				<label class="altmsa-field">
					<span><?php esc_html_e( 'Period', 'altima-multisite-analytics' ); ?></span>
					<select id="altmsa-days">
						<option value="7"><?php esc_html_e( 'Last 7 days', 'altima-multisite-analytics' ); ?></option>
						<option value="28"><?php esc_html_e( 'Last 28 days', 'altima-multisite-analytics' ); ?></option>
						<option value="90"><?php esc_html_e( 'Last 90 days', 'altima-multisite-analytics' ); ?></option>
						<option value="365"><?php esc_html_e( 'Last 12 months', 'altima-multisite-analytics' ); ?></option>
						<option value="custom"><?php esc_html_e( 'Custom range…', 'altima-multisite-analytics' ); ?></option>
					</select>
				</label>
				<span class="altmsa-custom-range" id="altmsa-custom" hidden>
					<label class="altmsa-field"><span><?php esc_html_e( 'From', 'altima-multisite-analytics' ); ?></span><input type="date" id="altmsa-start"></label>
					<label class="altmsa-field"><span><?php esc_html_e( 'To', 'altima-multisite-analytics' ); ?></span><input type="date" id="altmsa-end"></label>
					<button type="button" class="button" id="altmsa-apply-range"><?php esc_html_e( 'Apply', 'altima-multisite-analytics' ); ?></button>
				</span>
				<label class="altmsa-field">
					<span><?php esc_html_e( 'Compare with', 'altima-multisite-analytics' ); ?></span>
					<select id="altmsa-compare">
						<option value="previous"><?php esc_html_e( 'Previous period', 'altima-multisite-analytics' ); ?></option>
						<option value="yoy"><?php esc_html_e( 'Same period last year', 'altima-multisite-analytics' ); ?></option>
					</select>
				</label>
				<span class="altmsa-toolbar-spacer"></span>
				<button type="button" class="button" id="altmsa-export"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Export CSV', 'altima-multisite-analytics' ); ?></button>
				<?php if ( altmsa_user_can( ALTMSA_CAP_MANAGE ) ) : ?>
					<button type="button" class="button" id="altmsa-refresh" title="<?php esc_attr_e( 'Fetch fresh numbers from Google, ignoring the cache', 'altima-multisite-analytics' ); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Refresh', 'altima-multisite-analytics' ); ?></button>
				<?php endif; ?>
			</div>
			<div id="altmsa-period" class="altmsa-period" aria-live="polite"></div>
			<div id="altmsa-app" class="altmsa-app" aria-live="polite">
				<div class="altmsa-card altmsa-loading"><?php esc_html_e( 'Loading sites…', 'altima-multisite-analytics' ); ?></div>
			</div>
			<noscript><div class="notice notice-error"><p><?php esc_html_e( 'The analytics dashboard needs JavaScript.', 'altima-multisite-analytics' ); ?></p></div></noscript>
		<?php endif; ?>
	</div>
	<?php
}
