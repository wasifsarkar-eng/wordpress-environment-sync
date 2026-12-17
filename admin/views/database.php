<?php
/** Database workflow and restore point screens. @package WES */
defined( 'ABSPATH' ) || exit;
use WES\Admin;
use WES\Database;
use WES\Db_Import;
use WES\Db_Store;
?>
<div class="wes-callout"><strong>Local / Staging database synchronization</strong><p>Stop source editing before preparing. Stop destination requests and external writers before applying, and keep a server cron worker running during maintenance. Users and access settings are preserved. Production writes are blocked.</p></div>
<?php if ( 'wes-database' === $page ) : ?>
<section class="wes-card"><h2>Prepare a database sync</h2>
<?php if ( ! $connections ) : ?><p>Add an environment with explicitly granted database scopes first.</p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=wes-environments' ) ); ?>">Set up a connection</a>
<?php else : ?><?php Admin::form_start( 'db_prepare' ); ?>
<div class="wes-field-row"><label class="wes-field">Direction<select name="direction"><option value="push">PUSH — this installation → selected environment</option><option value="pull">PULL — selected environment → this installation</option></select></label><label class="wes-field">Remote environment<select name="connection"><?php foreach ( $connections as $connection ) : ?><option value="<?php echo esc_attr( $connection['id'] ); ?>"><?php echo esc_html( $connection['name'] . ' · ' . $connection['environment'] . ' · ' . $connection['url'] ); ?></option><?php endforeach; ?></select></label></div>
<label class="wes-field">Database selection<select name="mode"><option value="content">Content — posts, metadata, comments and taxonomy</option><option value="configuration">Configuration — explicitly allowed options only</option><option value="selected">Selected table suffixes</option></select></label>
<label class="wes-field">Table suffixes (selected mode)<input name="tables" type="text" placeholder="posts,postmeta,comments,commentmeta"><small>Use names without the table prefix. Related tables must be selected together. Existing compatible InnoDB tables only; users/usermeta and WES state are always excluded.</small></label>
<button class="button button-primary" type="submit">Prepare export & preview</button></form><?php endif; ?></section>
<?php endif; ?>
<section class="wes-card"><h2>Your database jobs</h2><p class="wes-muted" id="wes-job-message" aria-live="polite">Jobs persist on the server. This page accelerates progress while open; server cron continues when it is closed.</p>
<?php $jobs = Db_Store::listing(); ?>
<?php if ( ! $jobs ) : ?><p>No database jobs yet.</p><?php endif; ?>
<?php foreach ( $jobs as $job ) : ?>
<article class="wes-inset" <?php if ( ! in_array( $job['state'], array( 'complete','failed','cancelled','awaiting_confirmation','recovery_required','rolled_back' ), true ) ) : ?>data-wes-job="<?php echo esc_attr( $job['id'] ); ?>" data-wes-state="<?php echo esc_attr( $job['state'] ); ?>"<?php endif; ?>>
<div class="wes-section-heading"><h3><?php echo esc_html( strtoupper( $job['direction'] ?: $job['kind'] ) ); ?> <code><?php echo esc_html( $job['id'] ); ?></code></h3><span class="wes-badge" data-wes-progress><?php echo esc_html( str_replace( '_', ' ', $job['state'] ) ); ?> · <?php echo esc_html( $job['rows'] ); ?> rows</span></div>
<?php if ( $job['source'] ) : ?><p><strong>FROM:</strong> <?php echo esc_html( $job['source'] ); ?><br><strong>TO:</strong> <?php echo esc_html( $job['destination'] ); ?></p><?php endif; ?>
<?php if ( $job['error'] ) : ?><p role="alert"><?php echo esc_html( $job['error'] ); ?></p><?php endif; ?>
<?php if ( $job['backup_id'] ) : ?><p>Restore point on the destination: <code><?php echo esc_html( $job['backup_id'] ); ?></code></p><?php endif; ?>
<?php if ( 'awaiting_confirmation' === $job['state'] ) : ?>
<?php $plan = $job['plan']; ?><p><strong>FROM:</strong> <?php echo esc_html( $plan['source'] ); ?><br><strong>TO:</strong> <?php echo esc_html( $plan['destination'] ); ?></p>
<ul><?php foreach ( $plan['tables'] as $table ) : ?><li><code><?php echo esc_html( $table['suffix'] ); ?></code> — <?php echo esc_html( $table['rows'] ); ?> source rows, <?php echo esc_html( $table['pages'] ); ?> verified batches</li><?php endforeach; ?></ul>
<h4>URL replacements</h4><ul><?php foreach ( $plan['urls'] as $from => $to ) : ?><li><?php echo esc_html( $from . ' → ' . $to ); ?></li><?php endforeach; ?></ul>
<p><?php echo esc_html( $plan['options'] ); ?> Users are excluded; imported posts use destination author ID <?php echo esc_html( $plan['post_author'] ); ?>.</p>
<?php Admin::form_start( 'db_approve' ); ?><input type="hidden" name="job" value="<?php echo esc_attr( $job['id'] ); ?>"><input type="hidden" name="hash" value="<?php echo esc_attr( $plan['hash'] ); ?>">
<label class="wes-checkbox"><input type="checkbox" name="quiescent" value="1" required>I stopped and drained destination requests / external writers, and a reliable server cron worker is running.</label>
<label class="wes-field">Type IMPORT DATABASE<input type="text" name="confirmation" autocomplete="off" required></label><button class="button button-primary" type="submit">Back up & apply database</button></form>
<?php elseif ( 'failed' === $job['state'] && 'sync' === $job['kind'] ) : ?>
<?php Admin::form_start( 'db_resume' ); ?><input type="hidden" name="job" value="<?php echo esc_attr( $job['id'] ); ?>"><button class="button" type="submit">Retry from saved transfer checkpoint</button></form>
<?php elseif ( 'recovery_required' === $job['state'] && current_user_can( 'wes_rollback' ) ) : ?>
<?php Admin::form_start( 'db_recover' ); ?><input type="hidden" name="job" value="<?php echo esc_attr( $job['id'] ); ?>"><p>Restore the preceding database after interrupted cutover. Current tables are retained for inspection.</p><label class="wes-checkbox"><input type="checkbox" name="quiescent" value="1" required>I stopped and drained destination requests and external writers again.</label><label class="wes-field">Type RECOVER DATABASE<input type="text" name="confirmation" autocomplete="off" required></label><button class="button" type="submit">Recover database</button></form>
<?php endif; ?>
<?php if ( ! in_array( $job['state'], array( 'complete','cancelled','recovery_required' ), true ) ) : ?><div class="wes-actions"><?php Admin::form_start( 'db_step' ); ?><input type="hidden" name="job" value="<?php echo esc_attr( $job['id'] ); ?>"><button class="button" type="submit">Refresh / continue</button></form><?php if ( 'restore' !== $job['kind'] ) : ?><?php Admin::form_start( 'db_cancel' ); ?><input type="hidden" name="job" value="<?php echo esc_attr( $job['id'] ); ?>"><button class="button" type="submit">Cancel before apply</button></form><?php endif; ?></div><?php endif; ?>
</article>
<?php endforeach; ?></section>
<?php if ( 'wes-backups' === $page ) : ?>
<section class="wes-card"><h2>Restore points on this installation</h2><p>These database snapshots are retained in reserved database tables. Restoring creates another restore point for the displaced current database. Production restore is blocked in this release.</p>
<?php foreach ( Db_Import::backups() as $backup ) : ?><div class="wes-inset"><h3><code><?php echo esc_html( $backup['id'] ); ?></code> · <?php echo esc_html( $backup['state'] ); ?></h3><p><?php echo esc_html( $backup['created_at'] ); ?> UTC · Developer ID <?php echo esc_html( $backup['owner_id'] ); ?><br><?php echo esc_html( ( $backup['data']['source'] ?? '' ) . ' → ' . ( $backup['data']['destination'] ?? '' ) ); ?></p>
<?php if ( 'ready' === $backup['state'] ) : ?><?php Admin::form_start( 'db_restore' ); ?><input type="hidden" name="backup" value="<?php echo esc_attr( $backup['id'] ); ?>"><label class="wes-field">Stop destination writers, keep server cron running, and type RESTORE DATABASE<input type="text" name="confirmation" autocomplete="off" required></label><button class="button" type="submit">Restore database</button></form><?php endif; ?></div><?php endforeach; ?></section>
<?php elseif ( current_user_can( 'wes_manage_settings' ) ) : ?>
<?php $db_settings = get_option( 'wes_database_settings', array() ); ?>
<section class="wes-card"><h2>Environment-specific option protection</h2><p>Only allowlisted option keys are exported and merged. All other destination options remain. Credential-like names, site URLs, roles, active plugins, themes, cron and WES settings cannot be enabled for transfer.</p><?php Admin::form_start( 'db_settings' ); ?><label class="wes-field">Allowed option keys<textarea name="allowed_options" rows="6"><?php echo esc_textarea( implode( "\n", $db_settings['allowed_options'] ?? Database::OPTIONS ) ); ?></textarea></label><label class="wes-field">Additional protected keys<textarea name="protected_options" rows="4"><?php echo esc_textarea( implode( "\n", $db_settings['protected_options'] ?? array( 'wp_mail_smtp', 'woocommerce_stripe_settings' ) ) ); ?></textarea></label><button class="button button-primary" type="submit">Save option rules</button></form></section>
<?php endif; ?>
