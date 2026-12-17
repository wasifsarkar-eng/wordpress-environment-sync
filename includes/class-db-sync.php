<?php
/** Initiator-driven Push/Pull orchestration; local sites need no inbound callback. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Sync {
	private static function check( array $data ): array {
		$actor = $data['actor'];
		Db_Store::authorize( $actor, 'wes_manage_connections' );
		$row = Connections::for_user( (int) $data['connection'], (int) $actor['user'] );
		$source = 'push' === $data['direction'] ? Identity::environment() : $row['environment'];
		$target = 'push' === $data['direction'] ? $row['environment'] : Identity::environment();
		if ( 'production' === $target || ! in_array( $source . ':' . $target, Policy::settings()['routes'], true ) ) { throw new \RuntimeException( 'This route is disabled. Phase 2 cannot write to production.' ); }
		Db_Store::authorize( $actor, 'push' === $data['direction'] ? 'wes_push_staging' : 'wes_pull' );
		return $row;
	}

	public static function create( int $connection, string $direction, string $mode, array $tables ): array {
		if ( ! in_array( $direction, array( 'push', 'pull' ), true ) ) { throw new \RuntimeException( 'Choose an explicit Push or Pull direction.' ); }
		$data = array( 'actor' => Db_Store::actor(), 'connection' => $connection, 'direction' => $direction, 'mode' => $mode, 'tables' => Database::selection( $mode, $tables ), 'table_index' => 0, 'sequence' => 0, 'rows' => 0 );
		$row = self::check( $data );
		$data['source'] = 'push' === $direction ? Identity::url() : $row['url'];
		$data['destination'] = 'push' === $direction ? $row['url'] : Identity::url();
		$data['export_id'] = Db_Store::id(); $data['import_id'] = Db_Store::id();
		return Db_Store::summary( Db_Store::create( Db_Store::id(), 'sync', 'starting_export', $data['actor'], $data ) );
	}

	private static function remote( array $job, array $request ): array {
		return Connections::database_request( (int) $job['data']['connection'], (int) $job['owner_id'], $request );
	}

	public static function approve( string $id, string $hash, string $confirmation, bool $quiescent ): void {
		Db_Store::exclusive( $id, static function () use ( $id, $hash, $confirmation, $quiescent ) {
			$job = Db_Store::get( $id, Db_Store::actor() ); self::check( $job['data'] );
			if ( 'sync' !== $job['kind'] || 'awaiting_confirmation' !== $job['state'] || 'IMPORT DATABASE' !== $confirmation || ! $quiescent || ! hash_equals( $job['data']['plan']['hash'], $hash ) ) { throw new \RuntimeException( 'Approve the displayed current plan with IMPORT DATABASE and confirm writers are stopped and server cron is running.' ); }
			$job['state'] = 'starting_import'; Db_Store::save( $job ); Db_Store::schedule( $id );
		} );
	}

	public static function step( array $job ): void {
		$data = &$job['data']; $row = self::check( $data ); $push = 'push' === $data['direction'];
		$data['resume_state'] = $job['state']; Db_Store::save( $job );
		switch ( $job['state'] ) {
			case 'starting_export':
				if ( $push ) { Db_Export::create( $data['actor'], $data['mode'], $data['tables'], $data['export_id'] ); }
				else { self::remote( $job, array( 'operation' => 'export', 'id' => $data['export_id'], 'mode' => $data['mode'], 'tables' => $data['tables'] ) ); }
				$job['state'] = 'exporting_source'; break;
			case 'exporting_source':
				if ( $push ) { Db_Worker::run( $data['export_id'], 1.0 ); $result = Db_Store::summary( Db_Store::get( $data['export_id'], $data['actor'] ) ); }
				else { $result = self::remote( $job, array( 'operation' => 'export_status', 'id' => $data['export_id'] ) ); }
				if ( in_array( $result['state'], array( 'failed', 'cancelled' ), true ) ) { throw new \RuntimeException( 'Source export failed. Review the source job and prepare again.' ); }
				if ( 'ready' === $result['state'] ) {
					$data['manifest'] = $result['manifest'];
					if ( ! $push && ( $data['manifest']['source']['site_id'] !== $row['site_id'] || $data['manifest']['source']['environment'] !== $row['environment'] || $data['manifest']['source']['url'] !== $row['url'] ) ) { throw new \RuntimeException( 'The source export identity differs from the saved peer.' ); }
					$job['state'] = 'planning';
				}
				break;
			case 'planning':
				$data['plan'] = $push ? self::remote( $job, array( 'operation' => 'plan', 'manifest' => $data['manifest'] ) ) : Db_Import::plan( $data['actor'], $data['manifest'] );
				$expected_site = $push ? $row['site_id'] : Identity::get()['site_id'];
				if ( ( $data['plan']['target_site'] ?? '' ) !== $expected_site || ! preg_match( '/^[a-f0-9]{64}$/D', $data['plan']['hash'] ?? '' ) ) { throw new \RuntimeException( 'The destination plan identity is invalid.' ); }
				$job['state'] = 'awaiting_confirmation'; break;
			case 'starting_import':
				if ( $push ) { self::remote( $job, array( 'operation' => 'import', 'id' => $data['import_id'], 'manifest' => $data['manifest'], 'hash' => $data['plan']['hash'], 'confirmation' => 'IMPORT DATABASE', 'quiescent' => true ) ); }
				else { Db_Import::create( $data['actor'], $data['manifest'], $data['plan']['hash'], 'IMPORT DATABASE', true, $data['import_id'] ); }
				$data['import_started'] = true; $job['state'] = 'transferring'; break;
			case 'transferring':
				while ( isset( $data['manifest']['tables'][ $data['table_index'] ] ) && $data['sequence'] >= $data['manifest']['tables'][ $data['table_index'] ]['pages'] ) { ++$data['table_index']; $data['sequence'] = 0; }
				if ( $data['table_index'] >= count( $data['manifest']['tables'] ) ) { $job['state'] = 'finishing_transfer'; break; }
				$chunk = $push ? Db_Export::chunk( $data['actor'], $data['export_id'], $data['table_index'], $data['sequence'] ) : self::remote( $job, array( 'operation' => 'chunk', 'id' => $data['export_id'], 'table' => $data['table_index'], 'sequence' => $data['sequence'] ) );
				if ( $push ) { self::remote( $job, array_merge( array( 'operation' => 'receive', 'id' => $data['import_id'], 'table' => $data['table_index'], 'sequence' => $data['sequence'] ), $chunk ) ); }
				else { Db_Import::receive( $data['actor'], $data['import_id'], $data['table_index'], $data['sequence'], $chunk['payload'], $chunk['checksum'] ); }
				$data['rows'] += count( json_decode( $chunk['payload'], true ) ); ++$data['sequence']; break;
			case 'finishing_transfer':
				if ( $push ) { self::remote( $job, array( 'operation' => 'finish', 'id' => $data['import_id'] ) ); }
				else { Db_Import::finish( $data['actor'], $data['import_id'] ); }
				$data['apply_started'] = time(); $job['state'] = 'applying'; break;
			case 'applying':
				try {
					if ( $push ) { $result = self::remote( $job, array( 'operation' => 'import_status', 'id' => $data['import_id'] ) ); }
					else { Db_Worker::run( $data['import_id'], 1.0 ); $result = Db_Store::summary( Db_Store::get( $data['import_id'], $data['actor'] ) ); }
				} catch ( \RuntimeException $error ) {
					if ( $push && time() - $data['apply_started'] < 3600 ) { break; }
					throw $error;
				}
				if ( in_array( $result['state'], array( 'failed', 'recovery_required', 'cancelled' ), true ) ) { throw new \RuntimeException( 'Destination import needs attention. Review the destination job and its restore point.' ); }
				if ( 'complete' === $result['state'] ) { $job['state'] = 'complete'; $data['backup_id'] = $result['backup_id']; }
				break;
		}
		Db_Store::save( $job );
	}
}
