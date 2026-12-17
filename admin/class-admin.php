<?php
/** Admin navigation and nonce-protected form adapters. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Admin {
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_wes_action', array( $this, 'handle' ) );
	}

	public function menu(): void {
		add_menu_page( __( 'Environment Sync', 'wordpress-environment-sync' ), __( 'Environment Sync', 'wordpress-environment-sync' ), 'wes_view', 'wes', array( $this, 'render' ), 'dashicons-update-alt', 81 );
		foreach ( array( 'wes' => array( 'Dashboard', 'wes_view' ), 'wes-environments' => array( 'Environments', 'wes_manage_connections' ), 'wes-database' => array( 'Database Sync', 'wes_manage_connections' ), 'wes-backups' => array( 'Backups', 'wes_rollback' ), 'wes-settings' => array( 'Settings', 'wes_manage_settings' ), 'wes-logs' => array( 'Activity', 'wes_manage_settings' ) ) as $slug => $item ) {
			add_submenu_page( 'wes', $item[0], $item[0], $item[1], $slug, array( $this, 'render' ) );
		}
	}

	public function assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'toplevel_page_wes', 'environment-sync_page_wes-environments', 'environment-sync_page_wes-settings', 'environment-sync_page_wes-logs' ), true ) && ! str_contains( $hook, '_page_wes-' ) ) {
			return;
		}
		wp_enqueue_style( 'wes-admin', plugins_url( 'admin/css/admin.css', WES_FILE ), array(), WES_VERSION );
		if ( str_contains( $hook, 'wes-database' ) || str_contains( $hook, 'wes-backups' ) ) {
			wp_enqueue_script( 'wes-database', plugins_url( 'admin/js/database.js', WES_FILE ), array(), WES_VERSION, true );
			wp_add_inline_script( 'wes-database', 'window.wesDatabase=' . wp_json_encode( array( 'endpoint' => rest_url( 'wes/v1/admin/database/jobs/' ), 'nonce' => wp_create_nonce( 'wp_rest' ) ) ) . ';', 'before' );
		}
	}

	public static function form_start( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wes_action"><input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
		wp_nonce_field( 'wes_' . $task );
	}

	private static function input( string $key ): string {
		$value = $_POST[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified at entry.
		return is_string( $value ) ? trim( wp_unslash( $value ) ) : '';
	}

	public function handle(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( 'POST required.', '', array( 'response' => 405 ) );
		}
		$task = self::input( 'task' );
		$caps = array( 'import' => 'wes_manage_connections', 'test' => 'wes_manage_connections', 'disconnect' => 'wes_manage_connections', 'issue' => 'wes_manage_connections', 'rotate' => 'wes_manage_connections', 'revoke' => 'wes_manage_connections', 'project' => 'wes_manage_settings', 'settings' => 'wes_manage_settings', 'reset' => 'wes_manage_settings' );
		$caps = array_merge( $caps, array( 'db_prepare' => 'wes_manage_connections', 'db_approve' => 'wes_manage_connections', 'db_step' => 'wes_view', 'db_cancel' => 'wes_manage_connections', 'db_resume' => 'wes_manage_connections', 'db_restore' => 'wes_rollback', 'db_settings' => 'wes_manage_settings' ) );
		$caps['db_recover'] = 'wes_rollback';
		if ( ! isset( $caps[ $task ] ) || ! current_user_can( $caps[ $task ] ) ) {
			wp_die( 'Permission denied.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wes_' . $task );
		$page    = in_array( $task, array( 'project', 'settings', 'reset' ), true ) ? 'wes-settings' : 'wes-environments';
		if ( str_starts_with( $task, 'db_' ) ) { $page = in_array( $task, array( 'db_restore', 'db_recover' ), true ) || ! current_user_can( 'wes_manage_connections' ) ? 'wes-backups' : 'wes-database'; }
		$message = 'Saved successfully.';
		$type    = 'success';
		try {
			switch ( $task ) {
				case 'db_prepare':
					$tables = array_values( array_filter( array_map( 'trim', explode( ',', self::input( 'tables' ) ) ) ) );
					Db_Sync::create( (int) self::input( 'connection' ), self::input( 'direction' ), self::input( 'mode' ), $tables );
					$message = 'Preparing the source export and destination plan. No live tables have been changed.';
					break;
				case 'db_approve':
					Db_Sync::approve( self::input( 'job' ), self::input( 'hash' ), self::input( 'confirmation' ), '1' === self::input( 'quiescent' ) );
					$message = 'Database job approved. The destination will create a verified restore point before applying.';
					break;
				case 'db_step':
					Db_Store::local_job( self::input( 'job' ) ); Db_Worker::run( self::input( 'job' ), 2.0 );
					$message = 'Database progress refreshed.'; break;
				case 'db_recover': Db_Worker::recover( self::input( 'job' ), self::input( 'confirmation' ), '1' === self::input( 'quiescent' ) ); $message = 'Destination recovery completed.'; break;
				case 'db_cancel': Db_Worker::cancel( self::input( 'job' ) ); $message = 'Job cancelled before cutover.'; break;
				case 'db_resume': Db_Worker::resume( self::input( 'job' ) ); $message = 'Transfer rescheduled from its durable checkpoint.'; break;
				case 'db_restore': Db_Restore::create( self::input( 'backup' ), self::input( 'confirmation' ) ); $message = 'Database restoration scheduled; the current tables will also be retained as a restore point.'; break;
				case 'db_settings':
					$allowed = preg_split( '/[\s,]+/', self::input( 'allowed_options' ), -1, PREG_SPLIT_NO_EMPTY );
					$protected = preg_split( '/[\s,]+/', self::input( 'protected_options' ), -1, PREG_SPLIT_NO_EMPTY );
					if ( count( $allowed ) > 100 || count( $protected ) > 100 ) { throw new \RuntimeException( 'Limit each option list to 100 explicit keys.' ); }
					foreach ( array_merge( $allowed, $protected ) as $key ) { if ( ! preg_match( '/^[A-Za-z0-9_.-]{1,180}$/D', $key ) ) { throw new \RuntimeException( 'Use explicit valid option keys, separated by commas or newlines.' ); } }
					Logger::record( 'settings_changed' ); update_option( 'wes_database_settings', array( 'allowed_options' => $allowed, 'protected_options' => $protected ), false );
					$message = 'Database option rules saved. Credential-like and access-related options remain protected.'; break;
				case 'import':
					Connections::import( self::input( 'name' ), self::input( 'file' ) );
					$message = 'Connection saved. Test it before use; remove the private exchange file after import.';
					break;
				case 'test':
					Connections::test( (int) self::input( 'id' ) );
					$message = 'Connection verified with a fresh signed response.';
					break;
				case 'disconnect':
					Connections::remove( (int) self::input( 'id' ) );
					$message = 'Connection removed. Revoke the credential on the receiver to end its access.';
					break;
				case 'issue':
					$scopes = array();
					foreach ( array( 'database_read', 'database_write' ) as $scope ) { if ( '1' === self::input( $scope ) ) { $scopes[] = $scope; } }
					Credentials::issue( self::input( 'label' ), self::input( 'peer' ), self::input( 'environment' ), (int) self::input( 'owner' ), self::input( 'output' ), (int) self::input( 'days' ), '', $scopes );
					$message = 'Credential written to the private path you supplied. Transfer that file securely to the peer.';
					break;
				case 'rotate':
					$credential = Credentials::get( self::input( 'key_id' ) );
					if ( ! $credential ) {
						throw new \RuntimeException( 'Credential not found.' );
					}
					Credentials::issue( $credential['label'], $credential['peer_site_id'], $credential['peer_environment'], (int) $credential['user_id'], self::input( 'output' ), 30, $credential['id'], array_values( array_intersect( explode( ',', $credential['scopes'] ), array( 'database_read', 'database_write' ) ) ) );
					$message = 'Credential regenerated into the new private file. The old credential is revoked; reimport the new file on the peer.';
					break;
				case 'revoke':
					Credentials::revoke( self::input( 'key_id' ) );
					$message = 'Credential revoked immediately.';
					break;
				case 'project':
					Identity::set_project( self::input( 'project_id' ) );
					break;
				case 'settings':
					$routes = isset( $_POST['routes'] ) && is_array( $_POST['routes'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['routes'] ) ) : array();
					Policy::save( $routes, (int) self::input( 'retention' ) );
					break;
				case 'reset':
					if ( 'RESET IDENTITY' !== self::input( 'confirmation' ) ) {
						throw new \RuntimeException( 'Type RESET IDENTITY exactly to revoke keys and remove inherited connections.' );
					}
					Identity::reset();
					$message = 'Site identity reset. Project ID preserved; reconnect every peer.';
					break;
			}
		} catch ( \Throwable $error ) {
			$message = $error instanceof \RuntimeException || $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Operation failed. Check your environment configuration.';
			$type    = 'error';
		}
		set_transient( 'wes_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	public function render(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'wes'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$caps = array( 'wes' => 'wes_view', 'wes-environments' => 'wes_manage_connections', 'wes-database' => 'wes_manage_connections', 'wes-backups' => 'wes_rollback', 'wes-settings' => 'wes_manage_settings', 'wes-logs' => 'wes_manage_settings' );
		if ( ! isset( $caps[ $page ] ) || ! current_user_can( $caps[ $page ] ) ) {
			wp_die( 'Permission denied.', '', array( 'response' => 403 ) );
		}
		$notice = get_transient( 'wes_notice_' . get_current_user_id() );
		delete_transient( 'wes_notice_' . get_current_user_id() );
		$identity = Identity::get();
		$blocker  = '';
		try {
			Identity::assert_ready();
		} catch ( \Throwable $error ) {
			$blocker = $error->getMessage();
		}
		$connections = current_user_can( 'wes_manage_connections' ) ? Connections::listing() : array();
		$settings    = Policy::settings();
		require WES_PATH . 'admin/views/app.php';
	}
}
