<?php
/** Lifecycle and service composition. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function activate( bool $network_wide = false ): void {
		try {
			if ( $network_wide || is_multisite() ) {
				throw new \RuntimeException( 'WordPress Multisite is unsupported in this release.' );
			}
			Crypto::assert_available();
			Schema::install();
			Identity::install();
			Permissions::install();
			self::schedule();
			Logger::record( 'plugin_activated' );
		} catch ( \Throwable $error ) {
			wp_die( esc_html( $error->getMessage() ), esc_html__( 'Environment Sync activation failed', 'wordpress-environment-sync' ), array( 'back_link' => true ) );
		}
	}

	public static function boot(): void {
		try {
			if ( is_multisite() ) {
				throw new \RuntimeException( 'Environment Sync is disabled: Multisite is unsupported.' );
			}
			Crypto::assert_available();
			if ( Schema::VERSION !== get_option( 'wes_schema_version' ) ) {
				Schema::install();
			}
			add_action( 'wes_housekeeping', array( Schema::class, 'cleanup' ) );
			add_action( 'wes_database_worker', array( Db_Worker::class, 'run' ) );
			add_filter( 'pre_get_ready_cron_jobs', array( Db_Maintenance::class, 'cron_filter' ) );
			self::schedule();
			new Rest_API();
			if ( is_admin() ) {
				new Admin();
			}
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				CLI::register();
			}
		} catch ( \Throwable $error ) {
			$message = $error->getMessage();
			add_action( 'admin_notices', static function () use ( $message ) {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				}
			} );
		}
	}

	private static function schedule(): void {
		if ( ! wp_next_scheduled( 'wes_housekeeping' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'wes_housekeeping' );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'wes_housekeeping' );
		wp_unschedule_hook( 'wes_database_worker' );
	}
}
