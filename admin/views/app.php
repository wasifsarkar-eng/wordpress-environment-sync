<?php
/** Accessible server-rendered foundation workspace. @package WES */
defined( 'ABSPATH' ) || exit;

use WES\Admin;
use WES\Credentials;
use WES\Identity;
use WES\Logger;
use WES\Policy;
?>
<div class="wrap wes-app">
	<header class="wes-header">
		<div><p class="wes-eyebrow">WORDPRESS ENVIRONMENT SYNC</p><h1><?php echo esc_html( array( 'wes' => 'Your environments', 'wes-environments' => 'Connections & access', 'wes-database' => 'Database sync', 'wes-backups' => 'Database restore points', 'wes-settings' => 'Project settings', 'wes-logs' => 'Activity log' )[ $page ] ); ?></h1><p class="wes-subtitle">One project. Clear boundaries. Verified connections.</p></div>
		<div class="wes-current"><span class="wes-dot"></span><?php echo esc_html( strtoupper( Identity::environment() ) ); ?><span class="wes-muted">Current environment</span></div>
	</header>
	<?php if ( $notice && is_array( $notice ) ) : ?>
		<div class="notice notice-<?php echo 'success' === $notice['type'] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
	<?php endif; ?>
	<?php if ( $blocker ) : ?><div class="notice notice-error"><p><?php echo esc_html( $blocker ); ?></p></div><?php endif; ?>
	<nav class="wes-nav" aria-label="Environment Sync">
		<?php foreach ( array( 'wes' => array( 'Dashboard', 'wes_view' ), 'wes-environments' => array( 'Environments', 'wes_manage_connections' ), 'wes-database' => array( 'Database Sync', 'wes_manage_connections' ), 'wes-backups' => array( 'Backups', 'wes_rollback' ), 'wes-settings' => array( 'Settings', 'wes_manage_settings' ), 'wes-logs' => array( 'Activity', 'wes_manage_settings' ) ) as $slug => $link ) : ?>
			<?php if ( current_user_can( $link[1] ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" <?php if ( $slug === $page ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $link[0] ); ?></a><?php endif; ?>
		<?php endforeach; ?>
	</nav>
	<?php if ( in_array( $page, array( 'wes-database', 'wes-backups' ), true ) ) : ?>
		<?php require WES_PATH . 'admin/views/database.php'; ?>
	<?php elseif ( 'wes' === $page ) : ?>
		<section class="wes-banner"><div><span class="wes-label">DATABASE SYNC · <?php echo esc_html( WES_VERSION ); ?></span><h2>Move data with a verified way back.</h2><p>Prepare a database plan, preserve destination settings, and keep a restore point. Database writes to Production and file transfers remain disabled.</p></div><span class="wes-banner-mark" aria-hidden="true">↔</span></section>
		<div class="wes-grid wes-environment-grid">
		<?php foreach ( array( 'local', 'staging', 'production' ) as $environment ) : ?>
			<?php
			$is_current = $environment === Identity::environment();
			$peers      = array_values( array_filter( $connections, static fn( $row ) => $row['environment'] === $environment ) );
			$peer       = $peers[0] ?? null;
			$snapshot   = $peer ? json_decode( $peer['snapshot'], true ) : array();
			$badge      = $is_current ? 'This installation' : ( $peer ? ucfirst( $peer['status'] ) : 'Not connected' );
			?>
			<section class="wes-card wes-environment wes-env-<?php echo esc_attr( $environment ); ?>">
				<div class="wes-card-top"><span class="wes-env-icon dashicons <?php echo esc_attr( array( 'local' => 'dashicons-laptop', 'staging' => 'dashicons-admin-tools', 'production' => 'dashicons-admin-site-alt3' )[ $environment ] ); ?>" aria-hidden="true"></span><span class="wes-badge"><?php echo esc_html( $badge ); ?></span></div>
				<h2><?php echo esc_html( ucfirst( $environment ) ); ?></h2><p class="wes-url"><?php echo esc_html( $is_current ? Identity::url() : ( $peer['url'] ?? 'Connect an environment to get started' ) ); ?></p>
				<dl class="wes-metrics">
					<div><dt>WordPress</dt><dd><?php echo esc_html( $is_current ? get_bloginfo( 'version' ) : ( $snapshot['wordpress_version'] ?? '—' ) ); ?></dd></div>
					<div><dt>PHP</dt><dd><?php echo esc_html( $is_current ? PHP_VERSION : ( $snapshot['php_version'] ?? '—' ) ); ?></dd></div>
					<div><dt>Environment Sync</dt><dd><?php echo esc_html( $is_current ? WES_VERSION : ( $snapshot['plugin_version'] ?? '—' ) ); ?></dd></div>
					<div><dt>Last verified (UTC)</dt><dd><?php echo esc_html( $is_current ? 'Current installation' : ( ( $peer['last_checked'] ?? '' ) ?: 'Not tested' ) ); ?></dd></div>
				</dl>
				<p class="wes-card-footer"><?php echo esc_html( 'production' === $environment ? 'Production database writes remain disabled.' : ( count( $peers ) > 1 ? count( $peers ) . ' connections configured for this environment.' : 'Project identity is verified on every connection.' ) ); ?></p>
			</section>
		<?php endforeach; ?>
		</div>
		<div class="wes-grid wes-two-column">
			<section class="wes-card"><span class="wes-label">PROJECT IDENTITY</span><h2>A shared project, a unique installation.</h2><dl class="wes-identity"><dt>Project ID</dt><dd><code><?php echo esc_html( $identity['project_id'] ?? 'Not initialized' ); ?></code></dd><dt>Site ID</dt><dd><code><?php echo esc_html( $identity['site_id'] ?? 'Not initialized' ); ?></code></dd></dl><p class="wes-muted">Use the same Project ID across your project. Keep each installation’s Site ID unique.</p></section>
			<section class="wes-card"><span class="wes-label">RECOMMENDED WORKFLOW</span><h2>Local → Staging → Production</h2><p>Local → Production is disabled by default. Production → Local can refresh selected database tables with read-only source access.</p><p class="wes-muted">Database Sync shows the destination plan and progress. Backups retains database restore points on each destination.</p><?php if ( current_user_can( 'wes_manage_connections' ) ) : ?><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=wes-environments' ) ); ?>">Manage environments</a><?php endif; ?></section>
		</div>
	<?php elseif ( 'wes-environments' === $page ) : ?>
		<div class="wes-callout"><strong>Private, per-developer connections</strong><p>Set matching Project IDs, exchange Site IDs, then create a credential on the receiving site. Move its file through SFTP or your host’s private file manager and import it on the initiating site. Credentials never appear in this browser.</p></div>
		<section class="wes-card"><div class="wes-section-heading"><h2>Your environments</h2><span class="wes-badge"><?php echo esc_html( count( $connections ) ); ?> configured</span></div>
		<?php if ( ! $connections ) : ?><div class="wes-empty"><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><h3>Your first connection starts here</h3><p>Import a private credential file below, then run a connection test.</p></div><?php else : ?>
			<div class="wes-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">Environment</th><th scope="col">URL / endpoint</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
			<?php foreach ( $connections as $connection ) : ?><tr><td><strong><?php echo esc_html( $connection['name'] ); ?></strong><br><span class="wes-label"><?php echo esc_html( $connection['environment'] ); ?></span></td><td><?php echo esc_html( $connection['url'] ); ?><br><small><code><?php echo esc_html( $connection['url'] . '/?rest_route=/wes/v1/connect' ); ?></code></small></td><td><?php echo esc_html( ucfirst( $connection['status'] ) ); ?><br><small><?php echo esc_html( $connection['last_checked'] ?: 'Never tested' ); ?></small></td><td><div class="wes-actions"><?php Admin::form_start( 'test' ); ?><input type="hidden" name="id" value="<?php echo esc_attr( $connection['id'] ); ?>"><button class="button" type="submit">Test connection</button></form><?php Admin::form_start( 'disconnect' ); ?><input type="hidden" name="id" value="<?php echo esc_attr( $connection['id'] ); ?>"><button class="button" type="submit">Disconnect</button></form></div></td></tr><?php endforeach; ?>
			</tbody></table></div>
		<?php endif; ?></section>
		<div class="wes-grid wes-two-column">
			<section class="wes-card"><span class="wes-label">STEP 1 · RECEIVING SITE</span><h2>Create a connection credential</h2><p>Discovery is always included. Grant database access explicitly for the intended developer.</p><?php Admin::form_start( 'issue' ); ?>
				<label class="wes-checkbox"><input type="checkbox" name="database_read" value="1">Allow database export / pull</label>
				<label class="wes-checkbox"><input type="checkbox" name="database_write" value="1">Allow database import to this Local/Staging site</label>
				<label class="wes-field">Label<input name="label" type="text" maxlength="120" placeholder="Wasif’s local development" required></label>
				<label class="wes-field">Peer Site ID<input name="peer" type="text" pattern="site_[a-f0-9]{32}" placeholder="site_…" required></label>
				<div class="wes-field-row"><label class="wes-field">Peer environment<select name="environment"><option value="local">Local</option><option value="staging">Staging</option><option value="production">Production</option></select></label><label class="wes-field">Expires in days<input name="days" type="number" min="1" max="90" value="30" required></label></div>
				<label class="wes-field">Local developer’s WordPress user ID<input name="owner" type="number" min="1" value="<?php echo esc_attr( get_current_user_id() ); ?>" required><small>The user must have wes_view. Removing that capability revokes their discovery access.</small></label>
				<label class="wes-field">New private output file<input name="output" type="text" placeholder="/srv/private/wes-staging.json" autocomplete="off" required><small>Use an existing private directory outside all public web roots. Existing files are never overwritten.</small></label>
				<button class="button button-primary" type="submit">Create private credential file</button></form>
			</section>
			<section class="wes-card"><span class="wes-label">STEP 2 · INITIATING SITE</span><h2>Add an environment</h2><p>Import the receiving site’s credential file. Its URL, environment, Project ID, and Site ID are validated automatically.</p><?php Admin::form_start( 'import' ); ?>
				<label class="wes-field">Connection name<input name="name" type="text" maxlength="120" placeholder="Project staging" required></label>
				<label class="wes-field">Private credential file<input name="file" type="text" placeholder="/srv/private/wes-staging.json" autocomplete="off" required><small>The file must be on this server, readable by PHP, and outside the public web root. Remove the exchange file after a successful import.</small></label>
				<button class="button button-primary" type="submit">Add environment</button></form>
				<div class="wes-inset"><h3>Connection requirements</h3><ul><li>Matching Project IDs and the correct peer Site ID</li><li>Publicly reachable HTTPS on the receiving server</li><li>Valid certificate and clocks within 90 seconds</li><li>A current credential and compatible protocol</li></ul><p>A local machine can initiate a test without being publicly reachable.</p></div>
			</section>
		</div>
		<section class="wes-card"><h2>Credentials issued by this installation</h2><p class="wes-muted">Revocation ends inbound access immediately. Regeneration writes a new private file and revokes the old credential.</p>
		<?php $credentials = Credentials::listing(); ?>
		<?php if ( ! $credentials ) : ?><p>No credentials issued yet.</p><?php else : ?><div class="wes-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">Credential</th><th scope="col">Peer</th><th scope="col">User / expiry (UTC)</th><th scope="col">Actions</th></tr></thead><tbody>
		<?php foreach ( $credentials as $credential ) : ?><tr><td><strong><?php echo esc_html( $credential['label'] ); ?></strong><br><code><?php echo esc_html( $credential['id'] ); ?></code></td><td><?php echo esc_html( $credential['peer_environment'] ); ?><br><code><?php echo esc_html( $credential['peer_site_id'] ); ?></code></td><td><?php echo esc_html( $credential['user_id'] ); ?><br><?php echo esc_html( $credential['expires_at'] ); ?></td><td><?php if ( $credential['revoked_at'] ) : ?><span class="wes-badge">Revoked</span><?php else : ?><?php Admin::form_start( 'revoke' ); ?><input type="hidden" name="key_id" value="<?php echo esc_attr( $credential['id'] ); ?>"><button class="button" type="submit">Revoke access</button></form><details class="wes-rotate"><summary>Regenerate token</summary><?php Admin::form_start( 'rotate' ); ?><input type="hidden" name="key_id" value="<?php echo esc_attr( $credential['id'] ); ?>"><label class="wes-field">New private file path<input name="output" type="text" required></label><button class="button" type="submit">Regenerate & revoke old token</button></form></details><?php endif; ?></td></tr><?php endforeach; ?>
		</tbody></table></div><?php endif; ?></section>
	<?php elseif ( 'wes-settings' === $page ) : ?>
		<div class="wes-grid wes-two-column">
			<section class="wes-card"><h2>Project identity</h2><p>Copy the Project ID from your project’s first installation. Disconnect peers and revoke credentials before changing it.</p><?php Admin::form_start( 'project' ); ?><label class="wes-field">Project ID<input type="text" name="project_id" pattern="wes_[a-f0-9]{32}" value="<?php echo esc_attr( $identity['project_id'] ?? '' ); ?>" required></label><button class="button button-primary" type="submit">Save Project ID</button></form><div class="wes-inset"><h3>Environment is server controlled</h3><p>Configure <code>WP_ENVIRONMENT_TYPE</code> in <code>wp-config.php</code>. WordPress <code>development</code> maps to Local. An unspecified type defaults to Production.</p><p>Current: <strong><?php echo esc_html( Identity::environment() ); ?></strong></p></div></section>
			<section class="wes-card"><h2>Routes & audit retention</h2><p>These rules gate database synchronization on both installations. Production destinations remain blocked even when a production route is selected.</p><?php Admin::form_start( 'settings' ); ?><fieldset><legend class="screen-reader-text">Allowed routes</legend><?php foreach ( Policy::ROUTES as $route ) : ?><label class="wes-checkbox"><input type="checkbox" name="routes[]" value="<?php echo esc_attr( $route ); ?>" <?php checked( in_array( $route, $settings['routes'], true ) ); ?>><?php echo esc_html( str_replace( ':', ' → ', $route ) ); ?></label><?php endforeach; ?></fieldset><label class="wes-field">Keep activity logs for days<input type="number" name="retention" min="7" max="365" value="<?php echo esc_attr( $settings['log_retention_days'] ); ?>" required><small>Expired logs are removed in bounded hourly batches. WordPress cron must be running.</small></label><button class="button button-primary" type="submit">Save settings</button></form></section>
		</div>
		<?php if ( current_user_can( 'wes_manage_connections' ) ) : ?><section class="wes-card wes-danger"><h2>Reset a cloned or moved installation</h2><p>Generates a new Site ID, revokes all issued credentials, and removes all outbound connections. The Project ID remains unchanged. Reconnect every peer afterward.</p><?php Admin::form_start( 'reset' ); ?><label class="wes-field">Type RESET IDENTITY<input name="confirmation" type="text" autocomplete="off" required></label><button class="button" type="submit">Reset installation identity</button></form></section><?php endif; ?>
	<?php else : ?>
		<section class="wes-card"><h2>Recent activity</h2><p class="wes-muted">UTC timestamps. Each action has an operation ID and a WordPress user ID. Credentials and request bodies are excluded.</p>
		<?php $log_page = isset( $_GET['log_page'] ) ? max( 1, min( 10000, absint( $_GET['log_page'] ) ) ) : 1; $logs = Logger::recent( $log_page ); ?>
		<?php if ( ! $logs ) : ?><div class="wes-empty"><h3>No activity on this page</h3><p>Connection and access events will appear here.</p></div><?php else : ?><div class="wes-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">Time (UTC)</th><th scope="col">Event</th><th scope="col">Actor</th><th scope="col">Operation</th><th scope="col">Context</th></tr></thead><tbody><?php foreach ( $logs as $log ) : ?><tr><td><?php echo esc_html( $log['created_at'] ); ?></td><td><?php echo esc_html( str_replace( '_', ' ', $log['event'] ) ); ?></td><td><?php echo esc_html( $log['actor_id'] ); ?></td><td><code><?php echo esc_html( $log['operation_id'] ); ?></code></td><td><code><?php echo esc_html( $log['context'] ); ?></code></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
		<nav class="wes-pagination" aria-label="Activity pages"><?php if ( $log_page > 1 ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wes-logs&log_page=' . ( $log_page - 1 ) ) ); ?>">Newer</a><?php endif; ?><?php if ( 30 === count( $logs ) ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wes-logs&log_page=' . ( $log_page + 1 ) ) ); ?>">Older</a><?php endif; ?></nav></section>
	<?php endif; ?>
	<footer class="wes-footer">Environment Sync <?php echo esc_html( WES_VERSION ); ?> · Muhammad Wasif · Database sync release</footer>
</div>
