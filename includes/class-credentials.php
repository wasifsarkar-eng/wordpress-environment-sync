<?php
/** Per-user, expiring credentials with explicit discovery/database scopes. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Credentials {
	public static function issue( string $label, string $peer, string $environment, int $user_id, string $output, int $days = 30, string $replace = '', array $scopes = array() ): array {
		Permissions::require( 'wes_manage_connections' );
		Identity::assert_ready();
		$id = Identity::get();
		if ( ! Identity::valid_id( $peer, 'site_' ) || $peer === $id['site_id'] || ! in_array( $environment, array( 'local', 'staging', 'production' ), true ) ) {
			throw new \InvalidArgumentException( 'Provide a different peer Site ID and a valid peer environment.' );
		}
		if ( ! user_can( $user_id, 'wes_view' ) || $days < 1 || $days > 90 || '' === trim( $label ) || strlen( $label ) > 120 ) {
			throw new \InvalidArgumentException( 'Choose a user with wes_view, a label of at most 120 bytes, and an expiry of 1–90 days.' );
		}
		$url = Connections::normalize_url( Identity::url() );
		if ( array_diff( $scopes, array( 'database_read', 'database_write' ) ) ) { throw new \RuntimeException( 'Unknown credential scope.' ); }
		if ( in_array( 'database_read', $scopes, true ) && ! user_can( $user_id, 'wes_pull' ) ) { throw new \RuntimeException( 'Database read scope requires wes_pull for the receiving user.' ); }
		if ( in_array( 'database_write', $scopes, true ) && ( 'production' === Identity::environment() || ! user_can( $user_id, 'local' === Identity::environment() ? 'wes_pull' : 'wes_push_staging' ) ) ) { throw new \RuntimeException( 'Database write scope is available only to authorized users on Local/Staging.' ); }
		if ( $replace ) {
			$previous = self::get( $replace );
			if ( ! $previous || $previous['revoked_at'] ) {
				throw new \RuntimeException( 'An active credential is required for rotation.' );
			}
		}
		$key    = 'key_' . bin2hex( random_bytes( 16 ) );
		$secret = base64_encode( random_bytes( 32 ) );
		$expiry = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		$record = array(
			'id' => $key, 'label' => sanitize_text_field( $label ), 'secret' => Crypto::encrypt( $secret, 'credential:' . $key ),
			'user_id' => $user_id, 'peer_site_id' => $peer, 'peer_environment' => $environment,
			'project_id' => $id['project_id'], 'scopes' => implode( ',', array_unique( array_merge( array( 'status', 'connect' ), $scopes ) ) ), 'expires_at' => $expiry, 'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		Logger::record( 'credential_created', array( 'credential_id' => $key, 'subject_user_id' => $user_id, 'peer_site_id' => $peer ) );
		$path = Private_File::write( $output, array(
			'format' => 'wes-credential-v1', 'credential_id' => $key, 'secret' => $secret, 'project_id' => $id['project_id'],
			'target_site_id' => $id['site_id'], 'target_environment' => Identity::environment(), 'url' => $url,
			'peer_site_id' => $peer, 'peer_environment' => $environment, 'expires_at' => $expiry, 'protocol' => WES_PROTOCOL,
		) );
		global $wpdb;
		if ( false === $wpdb->insert( Schema::table( 'credentials' ), $record ) ) {
			unlink( $path );
			throw new \RuntimeException( 'Credential storage failed. No credential was enabled.' );
		}
		if ( $replace ) {
			try {
				self::revoke( $replace );
			} catch ( \Throwable $error ) {
				$wpdb->delete( Schema::table( 'credentials' ), array( 'id' => $key ), array( '%s' ) );
				unlink( $path );
				throw $error;
			}
		}
		return array( 'credential_id' => $key, 'path' => $path );
	}

	public static function get( string $id ): ?array {
		global $wpdb;
		if ( ! Identity::valid_id( $id, 'key_' ) ) {
			return null;
		}
		$table = Schema::table( 'credentials' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A ) ?: null;
	}

	public static function listing(): array {
		Permissions::require( 'wes_manage_connections' );
		global $wpdb;
		$table = Schema::table( 'credentials' );
		return $wpdb->get_results( "SELECT id, label, user_id, peer_site_id, peer_environment, scopes, expires_at, revoked_at, created_at FROM {$table} ORDER BY created_at DESC LIMIT 100", ARRAY_A ) ?: array();
	}

	public static function revoke( string $id ): void {
		Permissions::require( 'wes_manage_connections' );
		if ( ! self::get( $id ) ) {
			throw new \RuntimeException( 'Credential not found.' );
		}
		Logger::record( 'credential_revoked', array( 'credential_id' => $id ) );
		global $wpdb;
		if ( false === $wpdb->update( Schema::table( 'credentials' ), array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ), array( '%s' ), array( '%s' ) ) ) {
			throw new \RuntimeException( 'Credential revocation failed.' );
		}
	}
}
