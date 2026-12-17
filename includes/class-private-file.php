<?php
/** Small credential files must live outside the HTTP document root. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Private_File {
	private static function resolve( string $path ): string {
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '://' ) || ! preg_match( '~^(?:[A-Za-z]:[\\\\/]|/)~', $path ) ) {
			throw new \InvalidArgumentException( 'Use an absolute filesystem path for the private credential file.' );
		}
		$parent = realpath( dirname( $path ) );
		if ( false === $parent || ! is_dir( $parent ) || is_link( $path ) ) {
			throw new \RuntimeException( 'The private directory must already exist; symbolic-link files are not allowed.' );
		}
		$resolved = wp_normalize_path( $parent . '/' . basename( $path ) );
		foreach ( array_filter( array( realpath( ABSPATH ), realpath( WP_CONTENT_DIR ), isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false ) ) as $root ) {
			$root = rtrim( wp_normalize_path( $root ), '/' );
			if ( 0 === strcasecmp( $resolved, $root ) || 0 === strncasecmp( $resolved, $root . '/', strlen( $root ) + 1 ) ) {
				throw new \RuntimeException( 'Credential files cannot be stored in WordPress or a known public document root.' );
			}
		}
		return $resolved;
	}

	public static function read( string $path ): array {
		$file = self::resolve( $path );
		if ( ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > 16384 ) {
			throw new \RuntimeException( 'The credential file must be readable and at most 16 KB.' );
		}
		if ( '\\' !== DIRECTORY_SEPARATOR && ( fileperms( $file ) & 0077 ) ) {
			throw new \RuntimeException( 'Credential files must have private permissions (chmod 600).' );
		}
		$value = json_decode( (string) file_get_contents( $file ), true, 8 );
		if ( ! is_array( $value ) ) {
			throw new \RuntimeException( 'Invalid credential file.' );
		}
		return $value;
	}

	public static function write( string $path, array $data ): string {
		$file = self::resolve( $path );
		$mask = umask( 0077 );
		try {
			$handle = @fopen( $file, 'x+b' ); // Exclusive creation prevents overwriting an existing secret or file.
		} finally {
			umask( $mask );
		}
		if ( false === $handle ) {
			throw new \RuntimeException( 'Cannot create private credential file. Choose a new filename in a writable private directory.' );
		}
		try {
			if ( '\\' !== DIRECTORY_SEPARATOR && ! chmod( $file, 0600 ) ) {
				throw new \RuntimeException( 'Cannot protect credential file permissions.' );
			}
			$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json || strlen( $json ) !== fwrite( $handle, $json ) || ! fflush( $handle ) ) {
				throw new \RuntimeException( 'Could not write the complete credential file.' );
			}
		} catch ( \Throwable $error ) {
			fclose( $handle );
			unlink( $file );
			throw $error;
		}
		fclose( $handle );
		return $file;
	}
}
