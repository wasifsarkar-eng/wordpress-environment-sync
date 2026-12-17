<?php
/** Immutable, encrypted, resumable logical database exports. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Export {
	public static function create( array $actor, string $mode, array $tables, string $id ): array {
		Db_Store::authorize( $actor, 'wes_pull', 'database_read' );
		Database::assert_server();
		$selection = Database::selection( $mode, $tables );
		global $wpdb;
		$job_table = Schema::table( 'db_jobs' );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$job_table} WHERE id=%s", $id ) ) ) {
			$existing = Db_Store::get( $id, $actor );
			if ( 'export' !== $existing['kind'] || $existing['data']['selection'] !== $selection ) { throw new \RuntimeException( 'Export idempotency parameters do not match.' ); }
			return Db_Store::summary( $existing );
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$job_table} WHERE owner_id=%d AND kind='export' AND state NOT IN ('failed','cancelled') AND created_at>%s", $actor['user'], gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ) >= 10 ) {
			throw new \RuntimeException( 'Remove old database exports before creating more than ten snapshots per user.' );
		}
		$manifest = array( 'format' => 1, 'source' => Identity::status(), 'prefix' => $wpdb->prefix, 'users' => 'excluded', 'tables' => array(), 'bytes' => 0 );
		foreach ( $selection as $suffix ) {
			$manifest['tables'][] = array_merge( Database::describe( Database::table( $suffix ) ), array( 'suffix' => $suffix, 'pages' => 0, 'rows' => 0, 'digest' => '' ) );
		}
		Database::capacity( $selection, 0 );
		return Db_Store::summary( Db_Store::create( $id, 'export', 'exporting', $actor, array( 'manifest' => $manifest, 'selection' => $selection, 'table_index' => 0, 'cursor' => array(), 'digest' => '', 'rows' => 0 ) ) );
	}

	public static function step( array $job ): void {
		$data = &$job['data'];
		Db_Store::authorize( $data['actor'], 'wes_pull', 'database_read' );
		if ( time() - strtotime( $job['created_at'] . ' UTC' ) > DAY_IN_SECONDS ) { throw new \RuntimeException( 'The export expired. Prepare a new snapshot.' ); }
		$index = $data['table_index'];
		if ( $index >= count( $data['manifest']['tables'] ) ) {
			$job['state'] = 'ready'; Db_Store::save( $job ); return;
		}
		$table = &$data['manifest']['tables'][ $index ];
		$page = Database::page( Database::table( $table['suffix'] ), $table, $data['cursor'], 'options' === $table['suffix'] );
		Db_Store::transaction( static function () use ( &$job, &$data, &$table, $page, $index ) {
			foreach ( $page['rows'] as $row ) { $data['digest'] = Database::digest( $data['digest'], $row ); }
			if ( 'exporting' === $job['state'] && $page['rows'] ) {
				$payload = wp_json_encode( array_map( array( Database::class, 'pack' ), $page['rows'] ) );
				Db_Store::put_chunk( $job['id'], $index, $table['pages'], $payload );
				++$table['pages']; $table['rows'] += count( $page['rows'] ); $data['rows'] += count( $page['rows'] );
				$data['manifest']['bytes'] += strlen( $payload );
				$maximum = defined( 'WES_DATABASE_MAX_BYTES' ) ? (int) WES_DATABASE_MAX_BYTES : 536870912;
				if ( $data['manifest']['bytes'] > $maximum ) { throw new \RuntimeException( 'Export exceeded the configured database budget.' ); }
			}
			$data['cursor'] = $page['cursor'];
			if ( $page['done'] ) {
				if ( 'exporting' === $job['state'] ) {
					$table['digest'] = $data['digest']; $job['state'] = 'verifying_export';
				} else {
					if ( ! hash_equals( $table['digest'], $data['digest'] ) || Database::describe( Database::table( $table['suffix'] ) )['schema'] !== $table['schema'] ) { throw new \RuntimeException( 'Source data or schema changed during export. Stop source writers and prepare again.' ); }
					++$data['table_index']; $job['state'] = 'exporting';
				}
				$data['cursor'] = array(); $data['digest'] = '';
			}
			Db_Store::save( $job );
		} );
	}

	public static function chunk( array $actor, string $id, int $table, int $sequence ): array {
		Db_Store::authorize( $actor, 'wes_pull', 'database_read' );
		$job = Db_Store::get( $id, $actor );
		if ( time() - strtotime( $job['created_at'] . ' UTC' ) >= DAY_IN_SECONDS ) { throw new \RuntimeException( 'The export expired. Prepare a new snapshot.' ); }
		if ( 'export' !== $job['kind'] || 'ready' !== $job['state'] || ! isset( $job['data']['manifest']['tables'][ $table ] ) || $sequence < 0 || $sequence >= $job['data']['manifest']['tables'][ $table ]['pages'] ) { throw new \RuntimeException( 'The requested export page is not available.' ); }
		$chunk = Db_Store::chunk( $id, $table, $sequence );
		if ( ! $chunk ) { throw new \RuntimeException( 'Export chunk is missing.' ); }
		return $chunk;
	}
}
