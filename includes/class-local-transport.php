<?php
/** Explicit Local-only HTTPS transport, pinned to the workstation loopback. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Local_Transport {
	public static function certificate( string $url ): ?string {
		if ( 'local' !== Identity::environment() || ! defined( 'WES_LOCAL_HTTPS_CERTIFICATES' ) || ! is_array( WES_LOCAL_HTTPS_CERTIFICATES ) ) { return null; }
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! isset( WES_LOCAL_HTTPS_CERTIFICATES[ $host ] ) ) { return null; }
		$canonical = Connections::normalize_url( $url );
		if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+local$/D', $host ) ) { throw new \RuntimeException( 'Local transport permits explicitly configured .local hosts only.' ); }
		$file = WES_LOCAL_HTTPS_CERTIFICATES[ $host ];
		if ( ! is_string( $file ) || str_contains( $file, '://' ) || ! is_file( $file ) || ! is_readable( $file ) || is_link( $file ) || filesize( $file ) > 1048576 || ! openssl_x509_read( file_get_contents( $file ) ) ) { throw new \RuntimeException( 'Configure a readable local HTTPS certificate file.' ); }
		return $file;
	}

	public static function post( string $endpoint, array $args ) {
		$base = explode( '?', $endpoint, 2 )[0];
		$certificate = self::certificate( $base );
		if ( null === $certificate ) { return wp_safe_remote_post( $endpoint, $args ); }
		if ( ! extension_loaded( 'curl' ) ) { return new \WP_Error( 'wes_local_curl', 'Local HTTPS requires the PHP cURL extension.' ); }
		$host = wp_parse_url( $base, PHP_URL_HOST ); $body = ''; $header_bytes = 0;
		$limit = min( 3145728, (int) $args['limit_response_size'] );
		$headers = array(); foreach ( $args['headers'] as $key => $value ) { $headers[] = $key . ': ' . $value; }
		$handle = curl_init( $endpoint );
		try {
			curl_setopt_array( $handle, array(
				CURLOPT_POST => true, CURLOPT_POSTFIELDS => $args['body'], CURLOPT_HTTPHEADER => $headers,
				CURLOPT_TIMEOUT => (int) $args['timeout'], CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_PROXY => '', CURLOPT_RESOLVE => array( $host . ':443:127.0.0.1' ),
				CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CAINFO => $certificate,
				CURLOPT_HEADERFUNCTION => static function ( $curl, $data ) use ( &$header_bytes ) { $header_bytes += strlen( $data ); return $header_bytes > 32768 ? 0 : strlen( $data ); },
				CURLOPT_WRITEFUNCTION => static function ( $curl, $data ) use ( &$body, $limit ) { if ( strlen( $body ) + strlen( $data ) > $limit ) { return 0; } $body .= $data; return strlen( $data ); },
			) );
			$ok = curl_exec( $handle ); $status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
			if ( false === $ok || '127.0.0.1' !== curl_getinfo( $handle, CURLINFO_PRIMARY_IP ) || 200 !== $status ) { return new \WP_Error( 'wes_local_https', 'Local HTTPS failed. Check the running site, trusted certificate, PHP cURL and maintenance state.' ); }
			return array( 'response' => array( 'code' => $status ), 'headers' => array(), 'body' => $body, 'cookies' => array() );
		} finally { curl_close( $handle ); }
	}
}
