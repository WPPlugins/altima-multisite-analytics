<?php
/**
 * Sites screen: choose which GA4 properties appear on the dashboard, and give
 * each a friendly name, client group and website URL.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Sites page.
 */
function altmsa_render_sites_page() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to view this page.', 'altima-multisite-analytics' ), 403 );
	}

	$demo  = altmsa_is_demo();
	$sites = altmsa_all_sites();
	$altmsa_gsc_list = altmsa_gsc_sites();
	$last  = (int) get_option( 'altmsa_last_sync', 0 );
	?>
	<div class="wrap altmsa-wrap">
		<?php altmsa_render_topbar( 'altmsa-sites' ); ?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Sites', 'altima-multisite-analytics' ); ?></h1>
		<?php if ( ! $demo && altmsa_is_connected() ) : ?>
			<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_sync' ), 'altmsa_sync' ) ); ?>"><?php esc_html_e( 'Refresh property list from Google', 'altima-multisite-analytics' ); ?></a>
		<?php endif; ?>
		<hr class="wp-header-end">

		<?php if ( $demo ) : ?>
			<div class="altmsa-card"><p><?php esc_html_e( 'Demo mode lists six invented sites. Connect Google Analytics in Settings and your real properties will appear here.', 'altima-multisite-analytics' ); ?></p></div>
		<?php elseif ( ! altmsa_is_connected() ) : ?>
			<div class="altmsa-card altmsa-empty">
				<h2><?php esc_html_e( 'Connect Google Analytics first', 'altima-multisite-analytics' ); ?></h2>
				<p><?php esc_html_e( 'Once connected, every GA4 property your Google account or service account can see is listed here.', 'altima-multisite-analytics' ); ?></p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=altmsa-settings' ) ); ?>"><?php esc_html_e( 'Go to Settings', 'altima-multisite-analytics' ); ?></a>
			</div>
		<?php endif; ?>

		<?php if ( $sites ) : ?>
			<p class="description">
				<?php esc_html_e( 'Ticked properties appear on everyone\'s dashboard. Each viewer can still pin or hide sites for themselves.', 'altima-multisite-analytics' ); ?>
				<?php if ( $last && ! $demo ) : ?>
					<?php /* translators: %s: time ago. */ ?>
					<?php echo esc_html( sprintf( __( 'List refreshed %s ago.', 'altima-multisite-analytics' ), human_time_diff( $last ) ) ); ?>
				<?php endif; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="altmsa_save_sites">
				<?php wp_nonce_field( 'altmsa_save_sites' ); ?>

				<div class="altmsa-table-tools">
					<label class="screen-reader-text" for="altmsa-site-filter"><?php esc_html_e( 'Filter properties', 'altima-multisite-analytics' ); ?></label>
					<input type="search" id="altmsa-site-filter" placeholder="<?php esc_attr_e( 'Filter properties…', 'altima-multisite-analytics' ); ?>">
					<button type="button" class="button" data-altmsa-check="1"><?php esc_html_e( 'Tick all shown', 'altima-multisite-analytics' ); ?></button>
					<button type="button" class="button" data-altmsa-check="0"><?php esc_html_e( 'Untick all shown', 'altima-multisite-analytics' ); ?></button>
				</div>

				<table class="widefat striped altmsa-sites-table">
					<thead>
						<tr>
							<th class="check-column" scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Show', 'altima-multisite-analytics' ); ?></span></th>
							<th scope="col"><?php esc_html_e( 'GA4 property', 'altima-multisite-analytics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Display name', 'altima-multisite-analytics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Client / group', 'altima-multisite-analytics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Website URL', 'altima-multisite-analytics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Search Console', 'altima-multisite-analytics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Client report', 'altima-multisite-analytics' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $sites as $id => $site ) : ?>
							<tr data-search="<?php echo esc_attr( strtolower( $site['name'] . ' ' . $site['label'] . ' ' . $site['group'] . ' ' . $site['account_name'] . ' ' . $id ) ); ?>">
								<th class="check-column" scope="row">
									<input type="checkbox" name="sites[<?php echo esc_attr( $id ); ?>][enabled]" value="1" <?php checked( ! empty( $site['enabled'] ) ); ?> <?php disabled( $demo ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: property name. */ __( 'Show %s on the dashboard', 'altima-multisite-analytics' ), $site['name'] ) ); ?>">
								</th>
								<td>
									<strong><?php echo esc_html( $site['name'] ); ?></strong>
									<?php if ( ! empty( $site['missing'] ) ) : ?>
										<span class="altmsa-pill is-bad"><?php esc_html_e( 'No longer accessible', 'altima-multisite-analytics' ); ?></span>
									<?php endif; ?>
									<br><span class="altmsa-muted"><?php echo esc_html( $site['account_name'] . ' · ' . $id ); ?></span>
								</td>
								<td><input type="text" name="sites[<?php echo esc_attr( $id ); ?>][label]" value="<?php echo esc_attr( $site['label'] ); ?>" placeholder="<?php echo esc_attr( $site['name'] ); ?>" <?php disabled( $demo ); ?> aria-label="<?php esc_attr_e( 'Display name', 'altima-multisite-analytics' ); ?>"></td>
								<td><input type="text" name="sites[<?php echo esc_attr( $id ); ?>][group]" value="<?php echo esc_attr( $site['group'] ); ?>" list="altmsa-groups" <?php disabled( $demo ); ?> aria-label="<?php esc_attr_e( 'Client or group', 'altima-multisite-analytics' ); ?>"></td>
								<td><input type="url" name="sites[<?php echo esc_attr( $id ); ?>][url]" value="<?php echo esc_attr( $site['url'] ); ?>" placeholder="https://" <?php disabled( $demo ); ?> aria-label="<?php esc_attr_e( 'Website URL', 'altima-multisite-analytics' ); ?>"></td>
								<td>
									<?php
									$altmsa_gsc      = (string) ( $site['gsc'] ?? '' );
									$altmsa_gsc_auto = ! isset( $site['gsc_auto'] ) || $site['gsc_auto'];
									?>
									<select name="sites[<?php echo esc_attr( $id ); ?>][gsc]" <?php disabled( $demo || ! $altmsa_gsc_list ); ?> aria-label="<?php esc_attr_e( 'Search Console property', 'altima-multisite-analytics' ); ?>">
										<option value="__auto" <?php selected( $altmsa_gsc_auto ); ?>>
											<?php
											/* translators: %s: matched Search Console property, or "none found". */
											echo esc_html( sprintf( __( 'Automatic (%s)', 'altima-multisite-analytics' ), $altmsa_gsc_auto && '' !== $altmsa_gsc ? $altmsa_gsc : __( 'none found', 'altima-multisite-analytics' ) ) );
											?>
										</option>
										<option value="" <?php selected( ! $altmsa_gsc_auto && '' === $altmsa_gsc ); ?>><?php esc_html_e( 'Off for this site', 'altima-multisite-analytics' ); ?></option>
										<?php foreach ( $altmsa_gsc_list as $altmsa_entry ) : ?>
											<option value="<?php echo esc_attr( $altmsa_entry['url'] ); ?>" <?php selected( ! $altmsa_gsc_auto && $altmsa_gsc === $altmsa_entry['url'] ); ?>><?php echo esc_html( $altmsa_entry['url'] ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td class="altmsa-report-cell">
									<?php $altmsa_links = altmsa_cr_links( (string) $id ); ?>
									<input type="text" name="sites[<?php echo esc_attr( $id ); ?>][report_to]" value="<?php echo esc_attr( (string) ( $site['report_to'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'client@example.com', 'altima-multisite-analytics' ); ?>" <?php disabled( $demo ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: site name. */ __( 'Client report email for %s', 'altima-multisite-analytics' ), altmsa_site_name( $site ) ) ); ?>">
									<span class="altmsa-report-links">
										<a href="<?php echo esc_url( $altmsa_links['preview'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'altima-multisite-analytics' ); ?></a>
										·
										<a href="<?php echo esc_url( $altmsa_links['test'] ); ?>"><?php esc_html_e( 'Send test to me', 'altima-multisite-analytics' ); ?></a>
									</span>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<datalist id="altmsa-groups">
					<?php foreach ( altmsa_site_groups() as $g ) : ?>
						<option value="<?php echo esc_attr( $g ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<?php if ( ! $demo ) : ?>
					<?php submit_button( __( 'Save sites', 'altima-multisite-analytics' ) ); ?>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Save the Sites table.
 */
function altmsa_handle_save_sites() {
	altmsa_settings_guard( 'altmsa_save_sites' );
	if ( altmsa_is_demo() ) {
		altmsa_settings_redirect( 'info', __( 'Demo sites cannot be edited.', 'altima-multisite-analytics' ), 'altmsa-sites' );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in altmsa_settings_guard().
	$posted = isset( $_POST['sites'] ) && is_array( $_POST['sites'] ) ? map_deep( wp_unslash( $_POST['sites'] ), 'sanitize_text_field' ) : array();
	// phpcs:enable

	$sites = altmsa_all_sites();
	foreach ( $sites as $id => $site ) {
		$row                     = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? $posted[ $id ] : array();
		$sites[ $id ]['enabled'] = empty( $row['enabled'] ) ? 0 : 1;
		$sites[ $id ]['label']   = isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : $site['label'];
		$sites[ $id ]['group']   = isset( $row['group'] ) ? sanitize_text_field( $row['group'] ) : $site['group'];
		$sites[ $id ]['url']     = isset( $row['url'] ) ? esc_url_raw( $row['url'] ) : $site['url'];
		if ( isset( $row['report_to'] ) ) {
			$sites[ $id ]['report_to'] = implode( ', ', altmsa_cr_parse_emails( (string) $row['report_to'] ) );
		}

		if ( isset( $row['gsc'] ) ) {
			$choice = (string) $row['gsc'];
			if ( '__auto' === $choice ) {
				$sites[ $id ]['gsc_auto'] = 1;
				$sites[ $id ]['gsc']      = altmsa_gsc_match( $sites[ $id ]['url'], altmsa_gsc_sites() );
			} else {
				$valid                    = wp_list_pluck( altmsa_gsc_sites(), 'url' );
				$sites[ $id ]['gsc_auto'] = 0;
				$sites[ $id ]['gsc']      = in_array( $choice, $valid, true ) ? $choice : '';
			}
		}
	}
	altmsa_save_sites( $sites );

	$count = count( altmsa_enabled_sites() );
	/* translators: %d: number of sites. */
	altmsa_settings_redirect( 'success', sprintf( _n( 'Saved. %d site is on the dashboard.', 'Saved. %d sites are on the dashboard.', $count, 'altima-multisite-analytics' ), $count ), 'altmsa-sites' );
}
add_action( 'admin_post_altmsa_save_sites', 'altmsa_handle_save_sites' );

/**
 * Re-read the property list from Google.
 */
function altmsa_handle_sync() {
	altmsa_settings_guard( 'altmsa_sync' );
	$found = altmsa_sync_properties();
	if ( is_wp_error( $found ) ) {
		altmsa_settings_redirect( 'error', $found->get_error_message(), 'altmsa-sites' );
	}
	/* translators: %d: number of properties. */
	altmsa_settings_redirect( 'success', sprintf( _n( '%d property found.', '%d properties found.', $found, 'altima-multisite-analytics' ), $found ), 'altmsa-sites' );
}
add_action( 'admin_post_altmsa_sync', 'altmsa_handle_sync' );
