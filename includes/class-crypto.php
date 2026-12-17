<?php
/** Versioned authenticated encryption and deterministic request signing. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Crypto {
	public static function assert_available(): void {
		if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			throw new \RuntimeException( 'OpenSSL with AES-256-GCM is required.' );
		}
	}

	private static function key(): string {
		self::assert_available();
		if ( defined( 'WES_ENCRYPTION_KEY' ) ) {
			$key = base64_decode( WES_ENCRYPTION_KEY, true );
			if ( false === $key || 32 !== strlen( $key ) ) {
				throw new \RuntimeException( 'WES_ENCRYPTION_KEY must be a base64-encoded 32-byte key.' );
			}
			return $key;
		}
		return hash_hkdf( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), 32, 'wes-secret-storage-v1' );
	}

	public static function encrypt( string $plaintext, string $context ): string {
		$nonce = random_bytes( 12 );
		$tag   = '';
		$data  = openssl_encrypt( $plaintext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, $context, 16 );
		if ( false === $data ) {
			throw new \RuntimeException( 'Credential encryption failed.' );
		}
		return 'v1.' . base64_encode( $nonce . $tag . $data );
	}

	public static function decrypt( string $envelope, string $context ): string {
		if ( ! str_starts_with( $envelope, 'v1.' ) ) {
			throw new \RuntimeException( 'Unsupported credential envelope.' );
		}
		$raw = base64_decode( substr( $envelope, 3 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			throw new \RuntimeException( 'Invalid credential envelope.' );
		}
		$data = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $context );
		if ( false === $data ) {
			throw new \RuntimeException( 'Cannot decrypt credential. Restore the encryption key or provision a replacement credential.' );
		}
		return $data;
	}

	public static function canonical( string $method, string $route, string $body, array $headers ): string {
		$values = array( 'WES1', strtoupper( $method ), $route );
		foreach ( array( 'audience', 'project', 'source-site', 'source-environment', 'target-site', 'target-environment', 'key', 'timestamp', 'nonce' ) as $field ) {
			$value = (string) ( $headers[ $field ] ?? '' );
			if ( '' === $value || preg_match( '/[\r\n]/', $value ) ) {
				throw new \InvalidArgumentException( 'Malformed signing header.' );
			}
			$values[] = $value;
		}
		$values[] = hash( 'sha256', $body );
		return implode( "\n", $values );
	}

	public static function sign( string $secret, string $method, string $route, string $body, array $headers ): string {
		$key = base64_decode( $secret, true );
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new \InvalidArgumentException( 'Invalid signing secret.' );
		}
		return hash_hmac( 'sha256', self::canonical( $method, $route, $body, $headers ), $key );
	}

	public static function response_signature( string $secret, string $nonce, string $payload ): string {
		$key = base64_decode( $secret, true );
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new \InvalidArgumentException( 'Invalid response signing secret.' );
		}
		return hash_hmac( 'sha256', "WES1-RESPONSE\n" . $nonce . "\n" . hash( 'sha256', $payload ), $key );
	}
}
