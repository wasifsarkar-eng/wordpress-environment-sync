<?php
/** Retain audit/connection data unless deletion was explicitly configured. @package WES */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'WES_DELETE_DATA_ON_UNINSTALL' ) || true !== WES_DELETE_DATA_ON_UNINSTALL || is_multisite() ) {
	return;
}

global $wpdb;
wp_clear_scheduled_hook( 'wes_housekeeping' );
wp_unschedule_hook( 'wes_database_worker' );
$wes_reserved = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wes_t_' ) . '%' ) );
foreach ( $wes_reserved as $wes_table ) {
	if ( preg_match( '/^' . preg_quote( $wpdb->prefix, '/' ) . 'wes_t_[a-f0-9]{16}_[0-9]+[sbrf]$/D', $wes_table ) && preg_match( '/^[A-Za-z0-9_]+$/D', $wes_table ) ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$wes_table}`" );
	}
}
foreach ( array( 'environments', 'credentials', 'nonces', 'rate_limits', 'deployment_logs', 'db_jobs', 'db_chunks', 'db_backups', 'db_locks' ) as $name ) {
	$table = $wpdb->prefix . 'wes_' . $name;
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // Fixed table allowlist, no request-supplied identifier.
}
foreach ( array( 'wes_schema_version', 'wes_identity', 'wes_settings', 'wes_capabilities_installed', 'wes_database_settings' ) as $option ) {
	delete_option( $option );
}
$caps = array( 'wes_view', 'wes_pull', 'wes_push_staging', 'wes_push_production', 'wes_manage_connections', 'wes_manage_settings', 'wes_rollback', 'wes_rollback_production' );
foreach ( wp_roles()->role_objects as $role ) {
	foreach ( $caps as $capability ) {
		$role->remove_cap( $capability );
	}
}
// Keep role assignments and any additional capabilities administrators gave these roles.
// No filesystem recursion: private exchange files are managed by their operator.
