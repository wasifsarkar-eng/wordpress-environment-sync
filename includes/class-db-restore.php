<?php
/** Restores a verified destination snapshot while retaining a new restore point. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Restore {
	public static function create( string $backup_id, string $confirmation ): array {
		Permissions::require( 'wes_rollback' ); Identity::assert_ready(); Database::assert_server();
		if ( 'production' === Identity::environment() || 'RESTORE DATABASE' !== $confirmation ) { throw new \RuntimeException( 'Restore requires RESTORE DATABASE and a local or staging destination.' ); }
		global $wpdb;
		$table = Schema::table( 'db_backups' );
		$backup = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%s AND state='ready'", $backup_id ), ARRAY_A );
		if ( ! $backup ) { throw new \RuntimeException( 'A ready restore point is required.' ); }
		$source = json_decode( $backup['data'], true, 128, JSON_THROW_ON_ERROR );
		if ( $source['site_id'] !== Identity::get()['site_id'] || $source['environment'] !== Identity::environment() ) { throw new \RuntimeException( 'This restore point belongs to another installation or environment.' ); }
		Database::capacity( array_column( $source['manifest']['tables'], 'suffix' ), (int) $source['manifest']['bytes'] );
		$id = Db_Store::id(); Db_Store::reserve( $id );
		try {
			$map = array();
			foreach ( $source['map'] as $index => $entry ) {
				$descriptor = $source['manifest']['tables'][ $index ];
				if ( Database::describe( $entry['previous'] )['schema'] !== $descriptor['schema'] || Database::describe( $entry['live'] )['schema'] !== $descriptor['schema'] ) { throw new \RuntimeException( 'Restore point or destination schema changed. Restoration was refused.' ); }
				$map[] = array( 'live' => $entry['live'], 'stage' => Database::temporary( $id, $index, 's' ), 'copy' => Database::temporary( $id, $index, 'b' ), 'previous' => Database::temporary( $id, $index, 'r' ), 'failed' => Database::temporary( $id, $index, 'f' ) );
			}
			$job = Db_Store::create( $id, 'restore', 'restore_copy', Db_Store::actor(), array( 'manifest' => $source['manifest'], 'restore_from' => $source['map'], 'map' => $map, 'plan' => array( 'source' => 'Restore point ' . $backup_id, 'destination' => Identity::url() ), 'table_index' => 0, 'cursor' => array(), 'digest' => '', 'rows' => 0, 'backup_digests' => array(), 'backup_id' => $id ) );
			foreach ( $map as $entry ) { Database::query( 'CREATE TABLE ' . Database::quote( $entry['stage'] ) . ' LIKE ' . Database::quote( $entry['live'] ) ); }
			return Db_Store::summary( $job );
		} catch ( \Throwable $error ) {
			if ( isset( $job ) ) { $job['state'] = 'failed'; $job['error'] = 'Restore staging failed. Live tables were not replaced.'; Db_Store::save( $job ); }
			Db_Store::release( $id ); throw $error;
		}
	}

	public static function copy_step( array $job ): void {
		$data = &$job['data']; $index = $data['table_index'];
		if ( $index >= count( $data['map'] ) ) { $data['table_index'] = 0; $data['cursor'] = array(); $job['state'] = 'backing_up'; Db_Store::save( $job ); return; }
		$page = Database::page( $data['restore_from'][ $index ]['previous'], $data['manifest']['tables'][ $index ], $data['cursor'] );
		Db_Store::transaction( static function () use ( &$job, &$data, $page, $index ) {
			foreach ( $page['rows'] as $row ) { Database::insert( $data['map'][ $index ]['stage'], $row ); ++$data['rows']; }
			$data['cursor'] = $page['cursor'];
			if ( $page['done'] ) { ++$data['table_index']; $data['cursor'] = array(); }
			Db_Store::save( $job );
		} );
	}
}
