<?php
/** Durable job/chunk state and mutually exclusive worker leases. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Store {
	public const TERMINAL = array( 'complete', 'ready', 'failed', 'cancelled', 'rolled_back' );

	public static function id(): string { return 'db_' . bin2hex( random_bytes( 16 ) ); }

	public static function actor(): array {
		return array( 'user' => get_current_user_id(), 'key' => '', 'peer' => Identity::get()['site_id'], 'environment' => Identity::environment() );
	}

	public static function authorize( array $actor, string $capability, string $scope = '' ): void {
		Identity::assert_ready();
		if ( ! user_can( (int) $actor['user'], $capability ) ) { throw new \RuntimeException( 'The job owner no longer has the required capability.' ); }
		if ( $actor['key'] ) {
			$key = Credentials::get( $actor['key'] );
			if ( ! $key || $key['revoked_at'] || $key['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) || (int) $key['user_id'] !== (int) $actor['user'] || $key['peer_site_id'] !== $actor['peer'] || $key['project_id'] !== Identity::get()['project_id'] || ( $scope && ! in_array( $scope, explode( ',', $key['scopes'] ), true ) ) ) {
				throw new \RuntimeException( 'The database credential is revoked, expired, or does not have the required scope.' );
			}
		}
	}

	public static function get( string $id, ?array $actor = null ): array {
		global $wpdb;
		if ( ! preg_match( '/^db_[a-f0-9]{32}$/D', $id ) ) { throw new \RuntimeException( 'Invalid database job ID.' ); }
		$table = Schema::table( 'db_jobs' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
		if ( ! $row || ( $actor && ( (int) $row['owner_id'] !== (int) $actor['user'] || $row['owner_key'] !== $actor['key'] ) ) ) {
			throw new \RuntimeException( 'Database job not found for this user or credential.' );
		}
		$row['data'] = json_decode( $row['data'], true, 128, JSON_THROW_ON_ERROR );
		return $row;
	}

	public static function create( string $id, string $kind, string $state, array $actor, array $data ): array {
		global $wpdb;
		if ( ! preg_match( '/^db_[a-f0-9]{32}$/D', $id ) ) { throw new \RuntimeException( 'Invalid database job ID.' ); }
		$data['actor'] = $actor;
		$data['site_id'] = Identity::get()['site_id'];
		$data['environment'] = Identity::environment();
		$data['operation'] = Logger::operation_id();
		$now = gmdate( 'Y-m-d H:i:s' );
		$record = array( 'id' => $id, 'kind' => $kind, 'state' => $state, 'owner_id' => $actor['user'], 'owner_key' => $actor['key'], 'data' => wp_json_encode( $data ), 'created_at' => $now, 'updated_at' => $now );
		if ( false === $wpdb->insert( Schema::table( 'db_jobs' ), $record, array( '%s','%s','%s','%d','%s','%s','%s','%s' ) ) ) {
			throw new \RuntimeException( 'Could not persist the database job.' );
		}
		self::schedule( $id );
		return self::get( $id, $actor );
	}

	public static function save( array $job ): void {
		global $wpdb;
		if ( false === $wpdb->update( Schema::table( 'db_jobs' ), array( 'state' => $job['state'], 'data' => wp_json_encode( $job['data'] ), 'error' => $job['error'] ?? '', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $job['id'] ), array( '%s','%s','%s','%s' ), array( '%s' ) ) ) {
			throw new \RuntimeException( 'Could not persist database progress.' );
		}
	}

	public static function schedule( string $id ): void {
		if ( ! wp_next_scheduled( 'wes_database_worker', array( $id ) ) ) { wp_schedule_single_event( time() + 5, 'wes_database_worker', array( $id ) ); }
	}

	public static function exclusive( string $id, callable $callback ) {
		global $wpdb;
		$key = 'wes-' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix . $id ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) { return null; }
		try { return $callback(); } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); }
	}

	public static function reserve( string $id ): void {
		global $wpdb;
		if ( ! preg_match( '/^db_[a-f0-9]{32}$/D', $id ) ) { throw new \RuntimeException( 'Invalid database job ID.' ); }
		$table = Schema::table( 'db_locks' );
		Database::query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (resource,job_id,heartbeat) VALUES ('database',%s,%s)", $id, gmdate( 'Y-m-d H:i:s' ) ) );
		if ( $id !== $wpdb->get_var( "SELECT job_id FROM {$table} WHERE resource = 'database'" ) ) { throw new \RuntimeException( 'Another database job owns this destination. Resume or cancel that job first.' ); }
	}

	public static function assert_lock( string $id ): void {
		global $wpdb;
		$table = Schema::table( 'db_locks' );
		if ( $id !== $wpdb->get_var( "SELECT job_id FROM {$table} WHERE resource = 'database'" ) ) { throw new \RuntimeException( 'Database lock ownership was lost.' ); }
		$wpdb->update( $table, array( 'heartbeat' => gmdate( 'Y-m-d H:i:s' ) ), array( 'resource' => 'database', 'job_id' => $id ), array( '%s' ), array( '%s','%s' ) );
	}

	public static function release( string $id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'db_locks' ), array( 'resource' => 'database', 'job_id' => $id ), array( '%s','%s' ) );
	}

	public static function chunk( string $job, int $table, int $sequence ): ?array {
		global $wpdb;
		$name = Schema::table( 'db_chunks' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT checksum,payload FROM {$name} WHERE job_id=%s AND table_no=%d AND sequence_no=%d", $job, $table, $sequence ), ARRAY_A );
		if ( ! $row ) { return null; }
		$plain = Crypto::decrypt( $row['payload'], 'chunk:' . $job . ':' . $table . ':' . $sequence );
		if ( ! hash_equals( $row['checksum'], hash( 'sha256', $plain ) ) ) { throw new \RuntimeException( 'Stored database chunk checksum failed.' ); }
		return array( 'payload' => $plain, 'checksum' => $row['checksum'] );
	}

	public static function put_chunk( string $job, int $table, int $sequence, string $payload ): void {
		global $wpdb;
		$row = array( 'job_id' => $job, 'table_no' => $table, 'sequence_no' => $sequence, 'checksum' => hash( 'sha256', $payload ), 'payload' => Crypto::encrypt( $payload, 'chunk:' . $job . ':' . $table . ':' . $sequence ) );
		if ( false === $wpdb->insert( Schema::table( 'db_chunks' ), $row, array( '%s','%d','%d','%s','%s' ) ) ) { throw new \RuntimeException( 'Could not store a verified database chunk.' ); }
	}

	public static function transaction( callable $callback ) {
		Database::query( 'START TRANSACTION' );
		try { $result = $callback(); Database::query( 'COMMIT' ); return $result; }
		catch ( \Throwable $error ) { Database::query( 'ROLLBACK' ); throw $error; }
	}

	public static function summary( array $job ): array {
		$data = $job['data'];
		return array( 'id' => $job['id'], 'kind' => $job['kind'], 'state' => $job['state'], 'error' => $job['error'], 'created_at' => $job['created_at'], 'updated_at' => $job['updated_at'], 'plan' => $data['plan'] ?? null, 'manifest' => 'ready' === $job['state'] ? ( $data['manifest'] ?? null ) : null, 'rows' => $data['rows'] ?? 0, 'table_index' => $data['table_index'] ?? 0, 'backup_id' => $data['backup_id'] ?? null, 'direction' => $data['direction'] ?? '', 'source' => $data['source'] ?? '', 'destination' => $data['destination'] ?? '' );
	}

	public static function listing(): array {
		Permissions::require( 'wes_view' );
		global $wpdb;
		$table = Schema::table( 'db_jobs' );
		$where = current_user_can( 'wes_manage_settings' ) && current_user_can( 'wes_manage_connections' ) ? '1=1' : $wpdb->prepare( "owner_id=%d AND owner_key=''", get_current_user_id() );
		$ids = $wpdb->get_col( "SELECT id FROM {$table} WHERE {$where} AND kind IN ('sync','restore','import') ORDER BY created_at DESC LIMIT 30" );
		return array_map( static fn( $id ) => self::summary( self::get( $id ) ), $ids );
	}

	public static function local_job( string $id ): array {
		Permissions::require( 'wes_view' );
		$job = self::get( $id );
		if ( ( (int) $job['owner_id'] !== get_current_user_id() || '' !== $job['owner_key'] ) && ! ( current_user_can( 'wes_manage_settings' ) && current_user_can( 'wes_manage_connections' ) ) ) {
			throw new \RuntimeException( 'This database job is not available to the current local user.' );
		}
		return $job;
	}

	public static function cleanup(): void {
		global $wpdb;
		$jobs = Schema::table( 'db_jobs' ); $chunks = Schema::table( 'db_chunks' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$jobs} WHERE (kind='export' AND state NOT IN ('failed','cancelled') AND created_at<%s) OR (state IN ('complete','failed','cancelled') AND updated_at<%s AND EXISTS (SELECT 1 FROM {$chunks} WHERE job_id={$jobs}.id)) ORDER BY updated_at ASC LIMIT 10", $cutoff, $cutoff ) );
		foreach ( $ids as $id ) {
			self::exclusive( $id, static function () use ( $id, $chunks ) {
				global $wpdb;
				$job = self::get( $id );
				if ( 'export' === $job['kind'] && ! in_array( $job['state'], array( 'cancelled', 'failed' ), true ) ) {
					$job['state'] = 'cancelled'; $job['error'] = 'Export expired after 24 hours.'; self::save( $job );
				}
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$chunks} WHERE job_id=%s LIMIT 100", $id ) );
			} );
		}
	}
}
