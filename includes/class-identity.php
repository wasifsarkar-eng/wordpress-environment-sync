<?php
/** Installation identity is distinct from shared project identity. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Identity {
	public static function environment(): string {
		$type = wp_get_environment_type();
		return 'development' === $type ? 'local' : $type;
	}

	public static function valid_id( string $id, string $prefix ): bool {
		return 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '[a-f0-9]{32}$/D', $id );
	}

	public static function install(): void {
		add_option( 'wes_identity', array( 'site_id' => 'site_' . bin2hex( random_bytes( 16 ) ), 'project_id' => 'wes_' . bin2hex( random_bytes( 16 ) ), 'url' => self::url() ), '', false );
	}

	public static function url(): string {
		return untrailingslashit( site_url() );
	}

	public static function get(): array {
		$value = get_option( 'wes_identity', array() );
		return is_array( $value ) ? $value : array();
	}

	public static function assert_ready(): void {
		$id = self::get();
		if ( is_multisite() ) {
			throw new \RuntimeException( 'WordPress Multisite is unsupported in this release.' );
		}
		if ( ! self::valid_id( (string) ( $id['site_id'] ?? '' ), 'site_' ) || ! self::valid_id( (string) ( $id['project_id'] ?? '' ), 'wes_' ) ) {
			throw new \RuntimeException( 'Environment identity is missing or invalid. Activate the plugin to initialize it.' );
		}
		if ( ( $id['url'] ?? '' ) !== self::url() ) {
			throw new \RuntimeException( 'The site URL changed. Reset this installation identity and reconnect its peers.' );
		}
		if ( ! in_array( self::environment(), array( 'local', 'staging', 'production' ), true ) ) {
			throw new \RuntimeException( 'Unsupported environment type.' );
		}
	}

	public static function set_project( string $project ): void {
		Permissions::require( 'wes_manage_settings' );
		self::assert_ready();
		if ( ! self::valid_id( $project, 'wes_' ) ) {
			throw new \InvalidArgumentException( 'Project IDs must start with wes_ followed by 32 lowercase hexadecimal characters.' );
		}
		$id = self::get();
		if ( $id['project_id'] === $project ) {
			return;
		}
		global $wpdb;
		$peers = Schema::table( 'environments' );
		$keys  = Schema::table( 'credentials' );
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$peers}" ) || (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$keys} WHERE revoked_at IS NULL" ) ) {
			throw new \RuntimeException( 'Disconnect all peers and revoke all credentials before changing the project.' );
		}
		Logger::record( 'project_changed' );
		$id['project_id'] = $project;
		update_option( 'wes_identity', $id, false );
	}

	public static function reset(): void {
		Permissions::require( 'wes_manage_settings' );
		Permissions::require( 'wes_manage_connections' );
		global $wpdb;
		Logger::record( 'identity_reset' );
		$table = Schema::table( 'credentials' );
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET revoked_at = %s WHERE revoked_at IS NULL", gmdate( 'Y-m-d H:i:s' ) ) ) ) {
			throw new \RuntimeException( 'Could not revoke inherited credentials.' );
		}
		$table = Schema::table( 'environments' );
		if ( false === $wpdb->query( "DELETE FROM {$table}" ) ) {
			throw new \RuntimeException( 'Could not clear inherited connections.' );
		}
		$id            = self::get();
		$id['site_id'] = 'site_' . bin2hex( random_bytes( 16 ) );
		$id['url']     = self::url();
		update_option( 'wes_identity', $id, false );
	}

	public static function status(): array {
		global $wp_version, $wpdb;
		self::assert_ready();
		$id = self::get();
		return array(
			'site_id' => $id['site_id'], 'project_id' => $id['project_id'], 'environment' => self::environment(),
			'url' => self::url(), 'home' => untrailingslashit( home_url() ), 'endpoint' => rest_url( 'wes/v1/status' ),
			'wordpress_version' => $wp_version, 'php_version' => PHP_VERSION, 'plugin_version' => WES_VERSION, 'protocol' => WES_PROTOCOL,
			'phase' => 2, 'deployments_enabled' => false, 'database_sync' => 'production' !== self::environment(), 'database_protocol' => 1, 'database_reachable' => '1' === (string) $wpdb->get_var( 'SELECT 1' ),
			'https' => 'https' === wp_parse_url( self::url(), PHP_URL_SCHEME ), 'server_time' => gmdate( 'c' ),
		);
	}
}
