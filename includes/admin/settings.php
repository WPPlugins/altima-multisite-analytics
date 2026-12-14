<?php
/**
 * Settings screen: Google connection, dashboard defaults, access, digest.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guard for every settings action.
 *
 * @param string $nonce Nonce action.
 */
function altmsa_settings_guard( $nonce ) {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'altima-multisite-analytics' ), 403 );
	}
	check_admin_referer( $nonce );
}

/**
 * Render the settings page.
 */
function altmsa_render_settings() {
	if ( ! altmsa_user_can( ALTMSA_CAP_MANAGE ) ) {
		wp_die( esc_html__( 'You are not allowed to view this page.', 'altima-multisite-analytics' ), 403 );
	}

	$s         = altmsa_settings();
	$mode      = $s['auth_mode'];
	$connected = altmsa_is_connected();
	$who       = altmsa_connection_label();
	$sa        = altmsa_service_account();
	$roles     = wp_roles()->get_names();
	$days      = array(
		'monday'    => __( 'Monday', 'altima-multisite-analytics' ),
		'tuesday'   => __( 'Tuesday', 'altima-multisite-analytics' ),
		'wednesday' => __( 'Wednesday', 'altima-multisite-analytics' ),
		'thursday'  => __( 'Thursday', 'altima-multisite-analytics' ),
		'friday'    => __( 'Friday', 'altima-multisite-analytics' ),
		'saturday'  => __( 'Saturday', 'altima-multisite-analytics' ),
		'sunday'    => __( 'Sunday', 'altima-multisite-analytics' ),
	);
	?>
	<div class="wrap altmsa-wrap">
		<?php altmsa_render_topbar( 'altmsa-settings' ); ?>
		<h1><?php esc_html_e( 'Settings', 'altima-multisite-analytics' ); ?></h1>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="altmsa_save_settings">
			<?php wp_nonce_field( 'altmsa_save_settings' ); ?>

			<div class="altmsa-card altmsa-connect-card">
				<h2><?php esc_html_e( 'Google Analytics connection', 'altima-multisite-analytics' ); ?></h2>

				<?php if ( 'demo' !== $mode && $connected ) : ?>
					<p class="altmsa-status is-good">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<?php
						echo esc_html(
							'service' === $mode
								/* translators: %s: service-account email. */
								? sprintf( __( 'Connected with service account %s', 'altima-multisite-analytics' ), $who )
								/* translators: %s: Google account email. */
								: sprintf( __( 'Connected as %s', 'altima-multisite-analytics' ), $who ? $who : __( 'your Google account', 'altima-multisite-analytics' ) )
						);
						?>
					</p>
					<p class="altmsa-actions-row">
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=altmsa-sites' ) ); ?>"><?php esc_html_e( 'Choose sites', 'altima-multisite-analytics' ); ?></a>
						<?php if ( 'connect' === $mode ) : ?>
							<a class="button" href="<?php echo esc_url( altmsa_connect_start_url() ); ?>"><?php esc_html_e( 'Use a different Google account', 'altima-multisite-analytics' ); ?></a>
						<?php endif; ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_test_connection' ), 'altmsa_test_connection' ) ); ?>"><?php esc_html_e( 'Test connection', 'altima-multisite-analytics' ); ?></a>
						<a class="button altmsa-link-danger" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_disconnect' ), 'altmsa_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'altima-multisite-analytics' ); ?></a>
					</p>
				<?php else : ?>
					<div class="altmsa-connect-hero">
						<p class="altmsa-connect-lead"><?php esc_html_e( 'Sign in with the Google account you use for Google Analytics. Every website that account can see will appear on your dashboard.', 'altima-multisite-analytics' ); ?></p>
						<a class="altmsa-google-btn" href="<?php echo esc_url( altmsa_connect_start_url() ); ?>">
							<svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.6 5.4 2.7 13.3l7.9 6.1C12.5 13.6 17.8 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.6 5.9c4.4-4.1 7-10.1 7-17.6z"/><path fill="#FBBC05" d="M10.6 28.6c-.5-1.4-.8-3-.8-4.6s.3-3.2.8-4.6l-7.9-6.1C1 16.6 0 20.2 0 24s1 7.4 2.7 10.7l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.6-5.9c-2.1 1.4-4.9 2.3-8.3 2.3-6.2 0-11.5-4.1-13.4-9.9l-7.9 6.1C6.6 42.6 14.6 48 24 48z"/></svg>
							<span><?php esc_html_e( 'Sign in with Google', 'altima-multisite-analytics' ); ?></span>
						</a>
						<p class="altmsa-muted"><?php esc_html_e( 'Read-only. Nothing in Google Analytics is changed, and you can disconnect at any time.', 'altima-multisite-analytics' ); ?></p>
					</div>
				<?php endif; ?>

				<details class="altmsa-advanced" <?php echo in_array( $mode, array( 'service', 'oauth' ), true ) ? 'open' : ''; ?>>
					<summary><?php esc_html_e( 'Other ways to connect (advanced)', 'altima-multisite-analytics' ); ?></summary>

					<fieldset class="altmsa-modes">
						<legend class="screen-reader-text"><?php esc_html_e( 'Connection method', 'altima-multisite-analytics' ); ?></legend>
						<label class="altmsa-mode">
							<input type="radio" name="auth_mode" value="connect" <?php checked( $mode, 'connect' ); ?>>
							<span><strong><?php esc_html_e( 'Sign in with Google', 'altima-multisite-analytics' ); ?></strong><br>
							<?php esc_html_e( 'The button above. Easiest — no Google Cloud setup.', 'altima-multisite-analytics' ); ?></span>
						</label>
						<label class="altmsa-mode">
							<input type="radio" name="auth_mode" value="service" <?php checked( $mode, 'service' ); ?>>
							<span><strong><?php esc_html_e( 'Service account', 'altima-multisite-analytics' ); ?></strong><br>
							<?php esc_html_e( 'For agencies with their own Google Cloud project. A robot account you add as Viewer to each property.', 'altima-multisite-analytics' ); ?></span>
						</label>
						<label class="altmsa-mode">
							<input type="radio" name="auth_mode" value="oauth" <?php checked( $mode, 'oauth' ); ?>>
							<span><strong><?php esc_html_e( 'Your own Google Cloud app', 'altima-multisite-analytics' ); ?></strong><br>
							<?php esc_html_e( 'Sign in through an OAuth client you create yourself.', 'altima-multisite-analytics' ); ?></span>
						</label>
						<label class="altmsa-mode">
							<input type="radio" name="auth_mode" value="demo" <?php checked( $mode, 'demo' ); ?>>
							<span><strong><?php esc_html_e( 'Demo data', 'altima-multisite-analytics' ); ?></strong><br>
							<?php esc_html_e( 'Six invented sites, to explore the dashboard.', 'altima-multisite-analytics' ); ?></span>
						</label>
					</fieldset>

				<div class="altmsa-mode-panel" data-mode="service">
					<h3><?php esc_html_e( 'Service-account key', 'altima-multisite-analytics' ); ?></h3>
					<?php if ( $sa ) : ?>
						<p>
							<?php esc_html_e( 'Saved key for:', 'altima-multisite-analytics' ); ?>
							<code class="altmsa-copy" title="<?php esc_attr_e( 'Add this email as a Viewer on every GA4 property', 'altima-multisite-analytics' ); ?>"><?php echo esc_html( $sa['client_email'] ); ?></code>
						</p>
					<?php endif; ?>
					<label for="altmsa-sa-json" class="screen-reader-text"><?php esc_html_e( 'Service-account JSON key', 'altima-multisite-analytics' ); ?></label>
					<textarea id="altmsa-sa-json" name="service_json" rows="5" class="large-text code" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( $sa ? __( 'Leave empty to keep the saved key. Paste a new key to replace it.', 'altima-multisite-analytics' ) : '{ "type": "service_account", ... }' ); ?>"></textarea>
					<details class="altmsa-help">
						<summary><?php esc_html_e( 'How to create a service account (5 minutes)', 'altima-multisite-analytics' ); ?></summary>
						<ol>
							<li><?php echo wp_kses_post( __( 'Open <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a> and create (or pick) a project.', 'altima-multisite-analytics' ) ); ?></li>
							<li><?php esc_html_e( 'APIs & Services → Library: enable "Google Analytics Data API" and "Google Analytics Admin API".', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'IAM & Admin → Service accounts → Create service account. No roles are needed.', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'Open it → Keys → Add key → JSON. Paste the downloaded file\'s contents above.', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'In Google Analytics, for each property (or once at account level): Admin → Access management → add the service-account email as Viewer.', 'altima-multisite-analytics' ); ?></li>
						</ol>
					</details>
				</div>

				<div class="altmsa-mode-panel" data-mode="oauth">
					<h3><?php esc_html_e( 'OAuth client', 'altima-multisite-analytics' ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="altmsa-client-id"><?php esc_html_e( 'Client ID', 'altima-multisite-analytics' ); ?></label></th>
							<td><input id="altmsa-client-id" type="text" class="regular-text code" name="client_id" value="<?php echo esc_attr( $s['client_id'] ); ?>" autocomplete="off"></td>
						</tr>
						<tr>
							<th scope="row"><label for="altmsa-client-secret"><?php esc_html_e( 'Client secret', 'altima-multisite-analytics' ); ?></label></th>
							<td><input id="altmsa-client-secret" type="password" class="regular-text code" name="client_secret" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['client_secret'] ? __( 'Saved — leave empty to keep', 'altima-multisite-analytics' ) : '' ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Authorised redirect URI', 'altima-multisite-analytics' ); ?></th>
							<td><code class="altmsa-copy"><?php echo esc_html( altmsa_oauth_redirect_uri() ); ?></code>
							<p class="description"><?php esc_html_e( 'Copy this exactly into the OAuth client in Google Cloud.', 'altima-multisite-analytics' ); ?></p></td>
						</tr>
					</table>
					<details class="altmsa-help">
						<summary><?php esc_html_e( 'How to create an OAuth client', 'altima-multisite-analytics' ); ?></summary>
						<ol>
							<li><?php esc_html_e( 'In Google Cloud Console, enable "Google Analytics Data API" and "Google Analytics Admin API".', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'APIs & Services → OAuth consent screen: set it up (Internal if you use Google Workspace, otherwise External and add yourself as a test user).', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'Credentials → Create credentials → OAuth client ID → Web application. Add the redirect URI above.', 'altima-multisite-analytics' ); ?></li>
							<li><?php esc_html_e( 'Paste the client ID and secret here, save, then click Connect.', 'altima-multisite-analytics' ); ?></li>
						</ol>
					</details>
				</div>

					<p class="altmsa-actions-row">
						<?php submit_button( __( 'Save connection method', 'altima-multisite-analytics' ), 'secondary', 'submit', false ); ?>
						<?php if ( 'oauth' === $mode && $s['client_id'] && ! $connected ) : ?>
							<a class="button" href="<?php echo esc_url( altmsa_oauth_start_url() ); ?>"><?php esc_html_e( 'Connect Google account', 'altima-multisite-analytics' ); ?></a>
						<?php endif; ?>
					</p>
				</details>
			</div>

			<div class="altmsa-card">
				<h2><?php esc_html_e( 'Dashboard', 'altima-multisite-analytics' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="altmsa-range"><?php esc_html_e( 'Default date range', 'altima-multisite-analytics' ); ?></label></th>
						<td>
							<select id="altmsa-range" name="default_range">
								<?php foreach ( altmsa_range_presets() as $d ) : ?>
									<?php /* translators: %d: number of days. */ ?>
									<option value="<?php echo esc_attr( $d ); ?>" <?php selected( (int) $s['default_range'], $d ); ?>><?php echo esc_html( sprintf( __( 'Last %d days', 'altima-multisite-analytics' ), $d ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="altmsa-cache"><?php esc_html_e( 'Cache reports for', 'altima-multisite-analytics' ); ?></label></th>
						<td>
							<input id="altmsa-cache" type="number" min="5" max="1440" step="5" name="cache_minutes" value="<?php echo esc_attr( (int) $s['cache_minutes'] ); ?>" class="small-text"> <?php esc_html_e( 'minutes', 'altima-multisite-analytics' ); ?>
							<p class="description"><?php esc_html_e( 'Google limits how many reports each property can run per hour. 60 minutes suits most agencies.', 'altima-multisite-analytics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="altmsa-psi-key"><?php esc_html_e( 'PageSpeed API key', 'altima-multisite-analytics' ); ?></label></th>
						<td>
							<input id="altmsa-psi-key" type="password" class="regular-text code" name="psi_key" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['psi_key'] ? __( 'Saved. Leave empty to keep it.', 'altima-multisite-analytics' ) : __( 'Optional', 'altima-multisite-analytics' ) ); ?>">
							<p class="description"><?php echo wp_kses_post( __( 'Speed tests work without a key, but Google limits how many can run. A free key from <a href="https://developers.google.com/speed/docs/insights/v5/get-started#APIKey" target="_blank" rel="noopener">Google</a> removes that limit for most agencies.', 'altima-multisite-analytics' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can view the dashboard', 'altima-multisite-analytics' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $roles as $role => $label ) : ?>
									<label class="altmsa-inline">
										<input type="checkbox" name="view_roles[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, (array) $s['view_roles'], true ) || 'administrator' === $role ); ?> <?php disabled( 'administrator', $role ); ?>>
										<?php echo esc_html( translate_user_role( $label ) ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Viewers can switch sites, pin and hide sites for themselves, and read insights. Only administrators can change settings and which sites are listed.', 'altima-multisite-analytics' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="altmsa-card">
				<h2><?php esc_html_e( 'Weekly email digest', 'altima-multisite-analytics' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Digest', 'altima-multisite-analytics' ); ?></th>
						<td><label><input type="checkbox" name="digest_enabled" value="1" <?php checked( (int) $s['digest_enabled'], 1 ); ?>> <?php esc_html_e( 'Email a summary of every site, worst first, once a week', 'altima-multisite-analytics' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="altmsa-recipients"><?php esc_html_e( 'Send to', 'altima-multisite-analytics' ); ?></label></th>
						<td>
							<input id="altmsa-recipients" type="text" class="regular-text" name="digest_recipients" value="<?php echo esc_attr( $s['digest_recipients'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Separate several addresses with commas. Empty = the site admin email.', 'altima-multisite-analytics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="altmsa-day"><?php esc_html_e( 'Day', 'altima-multisite-analytics' ); ?></label></th>
						<td>
							<select id="altmsa-day" name="digest_day">
								<?php foreach ( $days as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['digest_day'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=altmsa_test_digest' ), 'altmsa_test_digest' ) ); ?>"><?php esc_html_e( 'Send a test digest now', 'altima-multisite-analytics' ); ?></a>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'altima-multisite-analytics' ) ); ?>
			</div>

			<?php altmsa_cr_render_settings(); ?>
		</form>
	</div>
	<?php
}

/**
 * Save settings.
 */
function altmsa_handle_save_settings() {
	altmsa_settings_guard( 'altmsa_save_settings' );

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in altmsa_settings_guard().
	$post = wp_unslash( $_POST );
	// phpcs:enable

	$old     = altmsa_settings();
	$changes = array();

	$mode                 = isset( $post['auth_mode'] ) ? sanitize_key( $post['auth_mode'] ) : 'demo';
	$changes['auth_mode'] = in_array( $mode, array( 'demo', 'connect', 'oauth', 'service' ), true ) ? $mode : 'demo';

	$changes['client_id'] = isset( $post['client_id'] ) ? sanitize_text_field( $post['client_id'] ) : $old['client_id'];
	if ( ! empty( $post['client_secret'] ) ) {
		$changes['client_secret'] = altmsa_encrypt( sanitize_text_field( $post['client_secret'] ) );
	}

	$json = isset( $post['service_json'] ) ? trim( (string) $post['service_json'] ) : '';
	if ( '' !== $json ) {
		$valid = altmsa_validate_service_json( $json );
		if ( is_wp_error( $valid ) ) {
			altmsa_settings_redirect( 'error', $valid->get_error_message() );
		}
		$changes['service_json'] = altmsa_encrypt( $json );
	}

	$range                    = isset( $post['default_range'] ) ? absint( $post['default_range'] ) : 28;
	$changes['default_range'] = in_array( $range, altmsa_range_presets(), true ) ? $range : 28;
	$changes['cache_minutes'] = isset( $post['cache_minutes'] ) ? max( 5, min( 1440, absint( $post['cache_minutes'] ) ) ) : 60;
	if ( ! empty( $post['psi_key'] ) ) {
		$changes['psi_key'] = altmsa_encrypt( sanitize_text_field( $post['psi_key'] ) );
	}

	$all_roles             = array_keys( wp_roles()->get_names() );
	$roles                 = isset( $post['view_roles'] ) ? array_map( 'sanitize_key', (array) $post['view_roles'] ) : array();
	$changes['view_roles'] = array_values( array_intersect( array_merge( $roles, array( 'administrator' ) ), $all_roles ) );

	$changes['client_reports']    = altmsa_cr_settings_from_post( $post );
	$changes['digest_enabled']    = empty( $post['digest_enabled'] ) ? 0 : 1;
	$changes['digest_recipients'] = isset( $post['digest_recipients'] ) ? implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) $post['digest_recipients'] ) ) ) ) : '';
	$day                          = isset( $post['digest_day'] ) ? sanitize_key( $post['digest_day'] ) : 'monday';
	$changes['digest_day']        = in_array( $day, array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), true ) ? $day : 'monday';

	$mode_changed = $changes['auth_mode'] !== $old['auth_mode'];
	$key_changed  = isset( $changes['service_json'] ) || isset( $changes['client_secret'] ) || $changes['client_id'] !== $old['client_id'];


	altmsa_update_settings( $changes );
	altmsa_sync_role_caps();

	if ( $mode_changed || $key_changed ) {
		altmsa_forget_access_token();
		altmsa_flush_cache();
	}

	// A new service-account key: load its properties straight away.
	if ( 'service' === $changes['auth_mode'] && ( isset( $changes['service_json'] ) || $mode_changed ) && altmsa_is_connected() ) {
		$synced = altmsa_sync_properties();
		if ( is_wp_error( $synced ) ) {
			altmsa_settings_redirect( 'error', __( 'The key was saved, but it could not be used yet. ', 'altima-multisite-analytics' ) . $synced->get_error_message() );
		}
		/* translators: %d: number of properties. */
		altmsa_settings_redirect( 'success', sprintf( _n( 'Connected. %d property found — choose which to show.', 'Connected. %d properties found — choose which to show.', $synced, 'altima-multisite-analytics' ), $synced ), 'altmsa-sites' );
	}

	wp_safe_redirect( admin_url( 'admin.php?page=altmsa-settings&altmsa_notice=saved' ) );
	exit;
}
add_action( 'admin_post_altmsa_save_settings', 'altmsa_handle_save_settings' );

/**
 * Disconnect Google.
 */
function altmsa_handle_disconnect() {
	altmsa_settings_guard( 'altmsa_disconnect' );

	if ( in_array( altmsa_get_setting( 'auth_mode' ), array( 'oauth', 'connect' ), true ) ) {
		altmsa_oauth_disconnect();
	} else {
		altmsa_update_settings( array( 'service_json' => '' ) );
		altmsa_forget_access_token();
	}
	altmsa_flush_cache();
	altmsa_settings_redirect( 'success', __( 'Disconnected from Google. Your site list and labels are kept for when you reconnect.', 'altima-multisite-analytics' ) );
}
add_action( 'admin_post_altmsa_disconnect', 'altmsa_handle_disconnect' );

/**
 * Test the connection by listing properties.
 */
function altmsa_handle_test_connection() {
	altmsa_settings_guard( 'altmsa_test_connection' );
	altmsa_forget_access_token();

	$props = altmsa_google_list_properties();
	if ( is_wp_error( $props ) ) {
		altmsa_settings_redirect( 'error', $props->get_error_message() );
	}
	/* translators: %d: number of properties. */
	altmsa_settings_redirect( 'success', sprintf( _n( 'Connection works. %d GA4 property is visible.', 'Connection works. %d GA4 properties are visible.', count( $props ), 'altima-multisite-analytics' ), count( $props ) ) );
}
add_action( 'admin_post_altmsa_test_connection', 'altmsa_handle_test_connection' );

/**
 * Send a test digest.
 */
function altmsa_handle_test_digest() {
	altmsa_settings_guard( 'altmsa_test_digest' );
	$sent = altmsa_send_digest();
	if ( is_wp_error( $sent ) ) {
		altmsa_settings_redirect( 'error', $sent->get_error_message() );
	}
	/* translators: %s: email addresses. */
	altmsa_settings_redirect( 'success', sprintf( __( 'Test digest sent to %s.', 'altima-multisite-analytics' ), implode( ', ', altmsa_digest_recipients() ) ) );
}
add_action( 'admin_post_altmsa_test_digest', 'altmsa_handle_test_digest' );
