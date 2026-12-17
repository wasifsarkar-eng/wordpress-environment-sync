<?php
/** Owned, expiring WordPress maintenance with cron-only continuation. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Maintenance {
	private static function path(): string {
		return ( defined( 'WES_TEST_MAINTENANCE_DIR' ) ? WES_TEST_MAINTENANCE_DIR : ABSPATH ) . '/.maintenance';
	}

	public static function begin( string $id ): void {
		$file = self::path();
		if ( file_exists( $file ) ) { self::refresh( $id ); return; }
		$handle = @fopen( $file, 'x+b' );
		if ( ! $handle ) { throw new \RuntimeException( 'Cannot create the destination maintenance file. Import is blocked.' ); }
		try { self::write( $handle, $id ); } finally { fclose( $handle ); }
	}

	private static function write( $handle, string $id ): void {
		if ( ! preg_match( '/^db_[a-f0-9]{32}$/D', $id ) ) { throw new \RuntimeException( 'Invalid maintenance owner.' ); }
		$content = "<?php\n// WES owner: " . $id . "\n";
		$content .= '$upgrading = ' . time() . ";\n";
		$content .= 'unset($_REQUEST["wp_scrape_key"], $_REQUEST["wp_scrape_nonce"]);' . "\n";
		$content .= 'if ((defined("DOING_CRON") && DOING_CRON) || (defined("WP_CLI") && WP_CLI)) { $upgrading = 0; }' . "\n";
		if ( ! flock( $handle, LOCK_EX ) || ! ftruncate( $handle, 0 ) || ! rewind( $handle ) || strlen( $content ) !== fwrite( $handle, $content ) || ! fflush( $handle ) ) { throw new \RuntimeException( 'Could not persist maintenance mode.' ); }
		flock( $handle, LOCK_UN );
	}

	public static function refresh( string $id ): void {
		$file = self::path();
		$content = is_file( $file ) && ! is_link( $file ) ? file_get_contents( $file ) : '';
		if ( ! str_contains( $content, '// WES owner: ' . $id . "\n" ) || ! preg_match( '/\$upgrading = ([0-9]+);/', $content, $match ) || time() - (int) $match[1] >= 570 ) {
			throw new \RuntimeException( 'Maintenance ownership or freshness could not be verified. Import cannot continue.' );
		}
		$handle = @fopen( $file, 'r+b' );
		if ( ! $handle ) { throw new \RuntimeException( 'Maintenance mode cannot be renewed.' ); }
		try { self::write( $handle, $id ); } finally { fclose( $handle ); }
	}

	public static function end( string $id ): void {
		$file = self::path();
		if ( is_file( $file ) && ! is_link( $file ) && str_contains( (string) file_get_contents( $file ), '// WES owner: ' . $id . "\n" ) ) { unlink( $file ); }
	}

	public static function cron_filter( $pre ) {
		$file = self::path();
		if ( ! is_file( $file ) || ! str_contains( (string) file_get_contents( $file ), '// WES owner: db_' ) ) { return $pre; }
		$ready = array();
		foreach ( _get_cron_array() as $timestamp => $events ) {
			if ( $timestamp <= time() && isset( $events['wes_database_worker'] ) ) { $ready[ $timestamp ] = array( 'wes_database_worker' => $events['wes_database_worker'] ); }
		}
		return $ready;
	}
}
