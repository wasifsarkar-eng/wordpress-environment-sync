<?php
/** Outbound connections and authenticated, verified discovery. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Connections {
	public static function normalize_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || preg_match( '/[\s\\\\]/', $url ) || strlen( $url ) > 512 ) {
			throw new \InvalidArgumentException( 'Use an HTTPS WordPress installation URL on port 443 without credentials, query, or fragment.' );
		}
		$path = $parts['path'] ?? '';
		if ( preg_match( '~(?:^|/)\.\.?(?:/|$)|%|//~', $path ) ) {
			throw new \InvalidArgumentException( 'The installation URL path is not canonical.' );
		}
		return 'https://' . strtolower( $parts['host'] ) . rtrim( $path, '/' );
	}

	public static function assert_public( string $url ): void {
		if ( null !== Local_Transport::certificate( $url ) ) { return; }
		$host = wp_parse_url( self::normalize_url( $url ), PHP_URL_HOST );
		if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || str_contains( $host, ':' ) ) {
			throw new \RuntimeException( 'A public IPv4 host is required in this release.' );
		}
		$addresses = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? array( $host ) : gethostbynamel( $host );
		if ( ! $addresses ) {
			throw new \RuntimeException( 'The destination has no public IPv4 address.' );
		}
		foreach ( $addresses as $address ) {
			$parts = array_map( 'intval', explode( '.', $address ) );
			if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || ( 100 === $parts[0] && $parts[1] >= 64 && $parts[1] <= 127 ) || $parts[0] >= 224 ) {
				throw new \RuntimeException( 'Private, reserved and local destinations are not supported.' );
			}
		}
		if ( ! wp_http_validate_url( $url ) ) {
			throw new \RuntimeException( 'WordPress rejected the destination URL.' );
		}
	}

	public static function import( string $name, string $file ): int {
		Permissions::require( 'wes_manage_connections' );
		Identity::assert_ready();
		$value = Private_File::read( $file );
		$id    = Identity::get();
		foreach ( array( 'format', 'credential_id', 'secret', 'project_id', 'target_site_id', 'target_environment', 'url', 'peer_site_id', 'peer_environment', 'expires_at', 'protocol' ) as $field ) {
			if ( ! isset( $value[ $field ] ) || ! is_string( $value[ $field ] ) || strlen( $value[ $field ] ) > 512 ) {
				throw new \InvalidArgumentException( 'The credential file is incomplete or invalid.' );
			}
		}
		if ( 'wes-credential-v1' !== $value['format'] || WES_PROTOCOL !== $value['protocol'] || ! Identity::valid_id( $value['credential_id'], 'key_' ) || ! Identity::valid_id( $value['target_site_id'], 'site_' ) || $value['target_site_id'] === $id['site_id'] || $value['peer_site_id'] !== $id['site_id'] || $value['peer_environment'] !== Identity::environment() || $value['project_id'] !== $id['project_id'] || ! in_array( $value['target_environment'], array( 'local', 'staging', 'production' ), true ) ) {
			throw new \RuntimeException( 'Credential project, peer identity, environment, or protocol does not match this installation.' );
		}
		$raw = base64_decode( $value['secret'], true );
		if ( false === $raw || 32 !== strlen( $raw ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value['expires_at'] ) || $value['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) || '' === trim( $name ) || strlen( $name ) > 120 ) {
			throw new \RuntimeException( 'Credential is expired or malformed, or the connection name is invalid.' );
		}
		$url = self::normalize_url( $value['url'] );
		if ( $url === Identity::url() ) {
			throw new \RuntimeException( 'An environment cannot connect to itself.' );
		}
		$context = 'connection:' . $value['target_site_id'] . ':' . get_current_user_id();
		$record  = array(
			'name' => sanitize_text_field( $name ), 'url' => $url, 'site_id' => $value['target_site_id'], 'project_id' => $value['project_id'],
			'environment' => $value['target_environment'], 'credential_id' => $value['credential_id'], 'secret' => Crypto::encrypt( $value['secret'], $context ),
			'created_by' => get_current_user_id(), 'status' => 'untested', 'last_checked' => null, 'snapshot' => '{}',
		);
		global $wpdb;
		$table    = Schema::table( 'environments' );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE site_id = %s AND created_by = %d", $value['target_site_id'], get_current_user_id() ) );
		Logger::record( 'connection_saved', array( 'peer_site_id' => $value['target_site_id'], 'connection_id' => $existing ) );
		if ( $existing ) {
			$result = $wpdb->update( $table, $record, array( 'id' => $existing ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ), array( '%d' ) );
		} else {
			$record['created_at'] = gmdate( 'Y-m-d H:i:s' );
			$result              = $wpdb->insert( $table, $record, array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ) );
			$existing            = (int) $wpdb->insert_id;
		}
		if ( false === $result ) {
			throw new \RuntimeException( 'Connection could not be saved.' );
		}
		return $existing;
	}

	public static function listing(): array {
		Permissions::require( 'wes_manage_connections' );
		global $wpdb;
		$table = Schema::table( 'environments' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT id,name,url,site_id,project_id,environment,credential_id,status,last_checked,snapshot,created_by,created_at FROM {$table} WHERE created_by = %d ORDER BY id DESC LIMIT 100", get_current_user_id() ), ARRAY_A ) ?: array();
	}

	private static function owned( int $id ): array {
		Permissions::require( 'wes_manage_connections' );
		global $wpdb;
		$table = Schema::table( 'environments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND created_by = %d", $id, get_current_user_id() ), ARRAY_A );
		if ( ! $row ) {
			throw new \RuntimeException( 'Connection not found for this user.' );
		}
		return $row;
	}

	public static function remove( int $id ): void {
		self::owned( $id );
		Logger::record( 'connection_removed', array( 'connection_id' => $id ) );
		global $wpdb;
		if ( false === $wpdb->delete( Schema::table( 'environments' ), array( 'id' => $id, 'created_by' => get_current_user_id() ), array( '%d', '%d' ) ) ) {
			throw new \RuntimeException( 'Connection could not be removed.' );
		}
	}

	public static function test( int $connection_id ): array {
		$row       = self::owned( $connection_id );
		$operation = Logger::operation_id();
		try {
			Identity::assert_ready();
			$id = Identity::get();
			if ( $row['project_id'] !== $id['project_id'] ) {
				throw new \RuntimeException( 'Project mismatch.' );
			}
			$url = self::normalize_url( $row['url'] );
			self::assert_public( $url );
			$secret  = Crypto::decrypt( $row['secret'], 'connection:' . $row['site_id'] . ':' . $row['created_by'] );
			$route   = '/wes/v1/connect';
			$body    = '{}';
			$headers = array(
				'audience' => $url, 'project' => $id['project_id'], 'source-site' => $id['site_id'], 'source-environment' => Identity::environment(),
				'target-site' => $row['site_id'], 'target-environment' => $row['environment'], 'key' => $row['credential_id'],
				'timestamp' => (string) time(), 'nonce' => bin2hex( random_bytes( 16 ) ),
			);
			$http_headers = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-WES-Signature' => Crypto::sign( $secret, 'POST', $route, $body, $headers ) );
			foreach ( $headers as $name => $value ) {
				$http_headers[ 'X-WES-' . $name ] = $value;
			}
			// The query router also works when WordPress uses plain permalinks or a subdirectory.
			$endpoint = $url . '/?rest_route=' . rawurlencode( $route );
			$response = Local_Transport::post( $endpoint, array( 'headers' => $http_headers, 'body' => $body, 'timeout' => 15, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 32768, 'cookies' => array(), 'data_format' => 'body' ) );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				throw new \RuntimeException( 'Remote request failed.' );
			}
			$envelope = json_decode( wp_remote_retrieve_body( $response ), true, 8 );
			if ( ! is_array( $envelope ) || ! is_string( $envelope['payload'] ?? null ) || ! is_string( $envelope['signature'] ?? null ) || ! hash_equals( Crypto::response_signature( $secret, $headers['nonce'], $envelope['payload'] ), $envelope['signature'] ) ) {
				throw new \RuntimeException( 'Invalid signed response.' );
			}
			$status = json_decode( $envelope['payload'], true, 8 );
			if ( ! is_array( $status ) ) {
				throw new \RuntimeException( 'Invalid status response.' );
			}
			foreach ( array( 'site_id' => $row['site_id'], 'project_id' => $id['project_id'], 'environment' => $row['environment'], 'url' => $url, 'protocol' => WES_PROTOCOL ) as $key => $expected ) {
				if ( ( $status[ $key ] ?? null ) !== $expected ) {
					throw new \RuntimeException( 'Remote identity or protocol mismatch.' );
				}
			}
			$safe = array_intersect_key( $status, array_flip( array( 'site_id', 'project_id', 'environment', 'url', 'protocol', 'wordpress_version', 'php_version', 'plugin_version', 'database_reachable', 'phase', 'deployments_enabled', 'server_time' ) ) );
			foreach ( $safe as $value ) {
				if ( ! is_scalar( $value ) || strlen( (string) $value ) > 512 ) {
					throw new \RuntimeException( 'Malformed status field.' );
				}
			}
			Logger::record( 'connection_tested', array( 'connection_id' => $connection_id, 'result' => 'connected' ), $operation );
			self::save_status( $connection_id, 'connected', $safe );
			return $safe;
		} catch ( \Throwable $error ) {
			self::save_status( $connection_id, 'failed', array() );
			Logger::record( 'connection_failed', array( 'connection_id' => $connection_id, 'result' => 'failed' ), $operation );
			throw new \RuntimeException( 'Connection test failed. Check public HTTPS reachability, certificate, matching project/site IDs, current credential, protocol, and clocks within 90 seconds.', 0, $error );
		}
	}

	private static function save_status( int $id, string $status, array $snapshot ): void {
		global $wpdb;
		if ( false === $wpdb->update( Schema::table( 'environments' ), array( 'status' => $status, 'snapshot' => wp_json_encode( $snapshot ), 'last_checked' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id, 'created_by' => get_current_user_id() ) ) ) {
			throw new \RuntimeException( 'Connection status could not be saved.' );
		}
	}

	public static function for_user( int $id, int $user ): array {
		global $wpdb;
		if ( ! user_can( $user, 'wes_manage_connections' ) ) { throw new \RuntimeException( 'The initiating user no longer has connection access.' ); }
		$table = Schema::table( 'environments' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d AND created_by=%d", $id, $user ), ARRAY_A );
		if ( ! $row || $row['project_id'] !== Identity::get()['project_id'] ) { throw new \RuntimeException( 'Connection ownership or project mismatch.' ); }
		return $row;
	}

	public static function database_request( int $id, int $user, array $request ): array {
		$row = self::for_user( $id, $user ); Identity::assert_ready();
		$url = self::normalize_url( $row['url'] ); self::assert_public( $url );
		$secret = Crypto::decrypt( $row['secret'], 'connection:' . $row['site_id'] . ':' . $row['created_by'] );
		$local = Identity::get(); $body = wp_json_encode( $request, JSON_UNESCAPED_SLASHES ); $route = '/wes/v1/database';
		$headers = array( 'audience' => $url, 'project' => $local['project_id'], 'source-site' => $local['site_id'], 'source-environment' => Identity::environment(), 'target-site' => $row['site_id'], 'target-environment' => $row['environment'], 'key' => $row['credential_id'], 'timestamp' => (string) time(), 'nonce' => bin2hex( random_bytes( 16 ) ) );
		$http = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-WES-Signature' => Crypto::sign( $secret, 'POST', $route, $body, $headers ) );
		foreach ( $headers as $key => $value ) { $http[ 'X-WES-' . $key ] = $value; }
		$response = Local_Transport::post( $url . '/?rest_route=' . rawurlencode( $route ), array( 'headers' => $http, 'body' => $body, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 3145728, 'cookies' => array(), 'data_format' => 'body' ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { throw new \RuntimeException( 'Database peer is temporarily unavailable or has refused authentication. Retry after checking TLS, scopes and maintenance.' ); }
		$envelope = json_decode( wp_remote_retrieve_body( $response ), true, 128 );
		if ( ! is_array( $envelope ) || ! is_string( $envelope['payload'] ?? null ) || ! is_string( $envelope['signature'] ?? null ) || ! hash_equals( Crypto::response_signature( $secret, $headers['nonce'], $envelope['payload'] ), $envelope['signature'] ) ) { throw new \RuntimeException( 'Database response signature failed.' ); }
		$data = json_decode( $envelope['payload'], true, 128, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) ) { throw new \RuntimeException( 'Invalid database response.' ); }
		if ( isset( $data['error'] ) && ! isset( $data['state'] ) ) { throw new \RuntimeException( 'The peer refused this database operation. Check its scopes, route, schema compatibility and destination job.' ); }
		return $data;
	}
}
