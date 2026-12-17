<?php
/** Narrow, explicitly scoped database RPC commands over signed HTTPS. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_API {
	public static function scope( $request ): string {
		$read = array( 'export', 'export_status', 'chunk' );
		$write = array( 'plan', 'import', 'receive', 'finish', 'import_status' );
		if ( ! is_array( $request ) || ! is_string( $request['operation'] ?? null ) ) { throw new \RuntimeException( 'A database operation is required.' ); }
		if ( in_array( $request['operation'], $read, true ) ) { return 'database_read'; }
		if ( in_array( $request['operation'], $write, true ) ) { return 'database_write'; }
		throw new \RuntimeException( 'Unknown database operation.' );
	}

	public static function dispatch( array $actor, array $request ): array {
		$scope = self::scope( $request );
		Db_Store::authorize( $actor, 'database_read' === $scope ? 'wes_pull' : ( 'local' === Identity::environment() ? 'wes_pull' : 'wes_push_staging' ), $scope );
		$id = (string) ( $request['id'] ?? '' );
		switch ( $request['operation'] ) {
			case 'export': return Db_Export::create( $actor, (string) ( $request['mode'] ?? '' ), (array) ( $request['tables'] ?? array() ), $id );
			case 'export_status':
			case 'import_status':
				$job = Db_Store::get( $id, $actor );
				if ( ( 'export_status' === $request['operation'] ? 'export' : 'import' ) !== $job['kind'] ) { throw new \RuntimeException( 'Job scope mismatch.' ); }
				Db_Worker::run( $id, 1.0 ); return Db_Store::summary( Db_Store::get( $id, $actor ) );
			case 'chunk': return Db_Export::chunk( $actor, $id, (int) ( $request['table'] ?? -1 ), (int) ( $request['sequence'] ?? -1 ) );
			case 'plan': return Db_Import::plan( $actor, (array) ( $request['manifest'] ?? array() ) );
			case 'import': return Db_Import::create( $actor, (array) ( $request['manifest'] ?? array() ), (string) ( $request['hash'] ?? '' ), (string) ( $request['confirmation'] ?? '' ), true === ( $request['quiescent'] ?? false ), $id );
			case 'receive': return Db_Import::receive( $actor, $id, (int) ( $request['table'] ?? -1 ), (int) ( $request['sequence'] ?? -1 ), (string) ( $request['payload'] ?? '' ), (string) ( $request['checksum'] ?? '' ) );
			case 'finish': return Db_Import::finish( $actor, $id );
		}
		throw new \RuntimeException( 'Unsupported database request.' );
	}
}
