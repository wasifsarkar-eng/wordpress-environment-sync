<?php
/**
 * Plugin Name: WordPress Environment Sync
 * Description: Secure environment connections and staged database synchronization with protected settings and restore points.
 * Version: 0.2.5
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Author: Muhammad Wasif
 * License: GPL-2.0-or-later
 * Text Domain: wordpress-environment-sync
 * Domain Path: /languages
 *
 * @package WES
 */

defined( 'ABSPATH' ) || exit;

define( 'WES_VERSION', '0.2.5' );
define( 'WES_PROTOCOL', '1' );
define( 'WES_FILE', __FILE__ );
define( 'WES_PATH', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( ! str_starts_with( $class, 'WES\\' ) ) {
			return;
		}
		$name = substr( $class, 4 );
		if ( ! preg_match( '/^[A-Za-z_]+$/D', $name ) ) {
			return;
		}
		$folder = 'Admin' === $name ? 'admin/' : 'includes/';
		$file   = WES_PATH . $folder . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'WES\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WES\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'WES\\Plugin', 'boot' ) );
