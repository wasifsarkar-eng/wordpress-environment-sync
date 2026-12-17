<?php
/** Bounded persisted jobs, resumable after a cron/request interruption. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Worker {
	public static function run( string $id, float $seconds = 4.0 ): void {
		Db_Store::exclusive( $id, static function () use ( $id, $seconds ) {
			$started = microtime( true );
			do {
				$job = Db_Store::get( $id );
				if ( in_array( $job['state'], array_merge( Db_Store::TERMINAL, array( 'awaiting_confirmation', 'recovery_required', 'receiving' ) ), true ) ) { return; }
				try {
					if ( $job['data']['site_id'] !== Identity::get()['site_id'] || $job['data']['environment'] !== Identity::environment() ) { throw new \RuntimeException( 'The installation identity changed during the database job.' ); }
					if ( 'export' === $job['kind'] ) { Db_Export::step( $job ); }
					elseif ( 'sync' === $job['kind'] ) { Db_Sync::step( $job ); Db_Store::schedule( $id ); return; }
					else { Db_Import::step( $job ); }
				} catch ( \Throwable $error ) {
					$job = Db_Store::get( $id );
					$message = $error instanceof \RuntimeException ? substr( $error->getMessage(), 0, 240 ) : 'Database job failed validation. No unverified data will be applied.';
					if ( in_array( $job['kind'], array( 'import', 'restore' ), true ) ) { Db_Import::fail( $job, $message ); }
					else { $job['state'] = 'failed'; $job['error'] = $message; Db_Store::save( $job ); }
					return;
				}
			} while ( microtime( true ) - $started < $seconds );
			Db_Store::schedule( $id );
		} );
	}

	public static function cancel( string $id ): void {
		$actor = Db_Store::actor();
		Db_Store::authorize( $actor, 'wes_manage_connections' );
		Db_Store::exclusive( $id, static function () use ( $id, $actor ) {
			$job = Db_Store::local_job( $id );
			if ( in_array( $job['state'], array( 'cutover', 'validating', 'recovery_required', 'complete' ), true ) ) { throw new \RuntimeException( 'This job requires completion or a restore operation; it cannot be discarded.' ); }
			if ( 'sync' === $job['kind'] && ! empty( $job['data']['import_started'] ) ) { throw new \RuntimeException( 'An import has started. Monitor or cancel it on the destination before abandoning the coordinator.' ); }
			$job['state'] = 'cancelled'; Db_Store::save( $job ); Db_Maintenance::end( $id ); Db_Store::release( $id );
		} );
	}

	public static function resume( string $id ): void {
		$job = Db_Store::get( $id, Db_Store::actor() );
		if ( 'sync' !== $job['kind'] || 'failed' !== $job['state'] ) { throw new \RuntimeException( 'Only interrupted transfer coordinators can be resumed. Prepare a fresh export after data validation failures.' ); }
		$job['state'] = $job['data']['resume_state'] ?? 'exporting_source'; $job['error'] = ''; Db_Store::save( $job ); Db_Store::schedule( $id );
	}

	public static function recover( string $id, string $confirmation, bool $quiescent ): void {
		Permissions::require( 'wes_rollback' );
		Identity::assert_ready();
		if ( 'RECOVER DATABASE' !== $confirmation || ! $quiescent || 'production' === Identity::environment() ) { throw new \RuntimeException( 'Recovery requires RECOVER DATABASE, stopped writers, and a non-production destination.' ); }
		$result = Db_Store::exclusive( $id, static function () use ( $id ) {
			$job = Db_Store::local_job( $id );
			if ( 'recovery_required' !== $job['state'] || ! in_array( $job['kind'], array( 'import', 'restore' ), true ) || $job['data']['site_id'] !== Identity::get()['site_id'] || $job['data']['environment'] !== Identity::environment() ) { throw new \RuntimeException( 'This job is not eligible for destination recovery.' ); }
			Db_Store::assert_lock( $id ); Db_Maintenance::end( $id ); Db_Maintenance::begin( $id );
			Db_Import::fail( $job, 'An administrator requested recovery.' );
			if ( 'recovery_required' === Db_Store::get( $id )['state'] ) { throw new \RuntimeException( 'Recovery remains blocked. Preserve the backup tables and inspect database permissions and schema.' ); }
			return true;
		} );
		if ( null === $result ) { throw new \RuntimeException( 'Database worker is busy; retry recovery.' ); }
	}
}
