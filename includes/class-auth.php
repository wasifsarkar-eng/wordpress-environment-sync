<?php
/** Remote HMAC authentication; never promotes a token to a browser session. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Auth {
	public const WINDOW = 90;
	private \WeakMap $verified;

	public function __construct() {
		$this->verified = new \WeakMap();
	}

	private function rate_allowed(): bool {
		global $wpdb;
		$table = Schema::table( 'rate_limits' );
		$ip    = (string) ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' );
		$hash  = hash_hmac( 'sha256', $ip . ':' . (string) intdiv( time(), 60 ), wp_salt( 'nonce' ) );
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (bucket_hash,hits,expires_at) VALUES (%s,1,%s) ON DUPLICATE KEY UPDATE hits = hits + 1", $hash, gmdate( 'Y-m-d H:i:s', time() + 180 ) ) );
		return false !== $ok && (int) $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$table} WHERE bucket_hash = %s", $hash ) ) <= 120;
	}

	public function permission( \WP_REST_Request $request ) {
		// WordPress can invoke a permission callback more than once for the same request.
		if ( isset( $this->verified[ $request ] ) ) {
			return is_wp_error( $this->verified[ $request ] ) ? $this->verified[ $request ] : true;
		}
		$error = new \WP_Error( 'wes_unauthorized', 'Remote authentication failed. Check TLS, peer identity, credential expiry, and server clocks.', array( 'status' => 401 ) );
		try {
			Identity::assert_ready();
			if ( ! is_ssl() || 'https' !== wp_parse_url( Identity::url(), PHP_URL_SCHEME ) || ! $this->rate_allowed() ) {
				throw new \RuntimeException( 'Transport or rate limit.' );
			}
			$route = $request->get_route();
			$is_database = '/wes/v1/database' === $route;
			if ( 'POST' !== $request->get_method() || ! in_array( $route, array( '/wes/v1/status', '/wes/v1/connect', '/wes/v1/database' ), true ) || strlen( $request->get_body() ) > ( $is_database ? 2097152 : 1024 ) || ( ! $is_database && '{}' !== $request->get_body() ) ) {
				throw new \RuntimeException( 'Invalid request envelope.' );
			}
			$query = $request->get_query_params();
			if ( isset( $query['rest_route'] ) && $query['rest_route'] !== $route ) {
				throw new \RuntimeException( 'Route mismatch.' );
			}
			unset( $query['rest_route'] );
			if ( $query || $request->get_file_params() || ! str_starts_with( strtolower( $request->get_header( 'Content-Type' ) ), 'application/json' ) ) {
				throw new \RuntimeException( 'Unsupported parameters.' );
			}
			$headers = array();
			foreach ( array( 'audience', 'project', 'source-site', 'source-environment', 'target-site', 'target-environment', 'key', 'timestamp', 'nonce' ) as $name ) {
				$headers[ $name ] = $request->get_header( 'X-WES-' . $name );
				if ( strlen( $headers[ $name ] ) > 512 ) {
					throw new \RuntimeException( 'Oversized header.' );
				}
			}
			$signature = $request->get_header( 'X-WES-Signature' );
			if ( ! preg_match( '/^[0-9]{10}$/D', $headers['timestamp'] ) || abs( time() - (int) $headers['timestamp'] ) > self::WINDOW || ! preg_match( '/^[a-f0-9]{32}$/D', $headers['nonce'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) ) {
				throw new \RuntimeException( 'Invalid signature metadata.' );
			}
			$id  = Identity::get();
			$key = Credentials::get( $headers['key'] );
			if ( ! $key || $key['revoked_at'] || $key['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) || ! user_can( (int) $key['user_id'], 'wes_view' ) ) {
				throw new \RuntimeException( 'Credential is unavailable.' );
			}
			$expected = array( 'audience' => Identity::url(), 'project' => $id['project_id'], 'source-site' => $key['peer_site_id'], 'source-environment' => $key['peer_environment'], 'target-site' => $id['site_id'], 'target-environment' => Identity::environment() );
			foreach ( $expected as $field => $value ) {
				if ( ! hash_equals( $value, $headers[ $field ] ) ) {
					throw new \RuntimeException( 'Peer mismatch.' );
				}
			}
			$scope = $is_database ? Db_API::scope( $request->get_json_params() ) : basename( $route );
			if ( $key['project_id'] !== $id['project_id'] || ! in_array( $scope, explode( ',', $key['scopes'] ), true ) ) {
				throw new \RuntimeException( 'Scope mismatch.' );
			}
			$secret = Crypto::decrypt( $key['secret'], 'credential:' . $key['id'] );
			if ( ! hash_equals( Crypto::sign( $secret, 'POST', $route, $request->get_body(), $headers ), $signature ) ) {
				throw new \RuntimeException( 'Signature mismatch.' );
			}
			global $wpdb;
			$nonce = hash( 'sha256', $key['id'] . ':' . $headers['nonce'] );
			$table = Schema::table( 'nonces' );
			$old   = $wpdb->suppress_errors( true );
			try {
				$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (nonce_hash, expires_at) VALUES (%s,%s)", $nonce, gmdate( 'Y-m-d H:i:s', time() + 2 * self::WINDOW + 60 ) ) );
			} finally {
				$wpdb->suppress_errors( $old );
			}
			if ( 1 !== $inserted ) {
				throw new \RuntimeException( 'Replay or nonce storage failure.' );
			}
			Logger::record( 'remote_authenticated', array( 'credential_id' => $key['id'], 'peer_site_id' => $key['peer_site_id'] ), '', (int) $key['user_id'] );
			$this->verified[ $request ] = array( 'secret' => $secret, 'nonce' => $headers['nonce'], 'actor' => array( 'user' => (int) $key['user_id'], 'key' => $key['id'], 'peer' => $key['peer_site_id'], 'environment' => $key['peer_environment'] ) );
			return true;
		} catch ( \Throwable $exception ) {
			$this->verified[ $request ] = $error;
			return $error;
		}
	}

	public function response( \WP_REST_Request $request ) {
		$permission = $this->permission( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		try {
			$data    = $this->verified[ $request ];
			$result = '/wes/v1/database' === $request->get_route() ? Db_API::dispatch( $data['actor'], $request->get_json_params() ) : Identity::status();
			$payload = wp_json_encode( $result, JSON_UNESCAPED_SLASHES );
			return new \WP_REST_Response( array( 'payload' => $payload, 'signature' => Crypto::response_signature( $data['secret'], $data['nonce'], $payload ) ), 200, array( 'Cache-Control' => 'no-store, private' ) );
		} catch ( \Throwable $error ) {
			if ( '/wes/v1/database' === $request->get_route() && isset( $data ) ) {
				$payload = wp_json_encode( array( 'error' => $error instanceof \RuntimeException ? substr( $error->getMessage(), 0, 300 ) : 'Database request failed validation.' ) );
				return new \WP_REST_Response( array( 'payload' => $payload, 'signature' => Crypto::response_signature( $data['secret'], $data['nonce'], $payload ) ), 200, array( 'Cache-Control' => 'no-store, private' ) );
			}
			return new \WP_Error( 'wes_unavailable', 'Environment status is unavailable.', array( 'status' => 503 ) );
		}
	}
}
