<?php
/** Destination staging, verified backups, atomic cutover, and safe restoration. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Db_Import {
	private static function authorize( array $actor, string $source_environment ): void {
		if ( 'production' === Identity::environment() ) { throw new \RuntimeException( 'Production database writes are disabled in Phase 2.' ); }
		Db_Store::authorize( $actor, 'local' === Identity::environment() ? 'wes_pull' : 'wes_push_staging', 'database_write' );
		if ( ! in_array( $source_environment . ':' . Identity::environment(), Policy::settings()['routes'], true ) ) { throw new \RuntimeException( 'The destination route policy blocks this database import.' ); }
	}

	public static function plan( array $actor, array $manifest ): array {
		Identity::assert_ready();
		Database::assert_server();
		$source = $manifest['source'] ?? array();
		if ( ( $manifest['format'] ?? null ) !== 1 || ( $manifest['users'] ?? '' ) !== 'excluded' || ! is_array( $source ) || ! is_array( $manifest['tables'] ?? null ) || ! $manifest['tables'] || count( $manifest['tables'] ) > 32 || ! preg_match( '/^[A-Za-z0-9_]{1,50}$/D', $manifest['prefix'] ?? '' ) || ( $source['project_id'] ?? '' ) !== Identity::get()['project_id'] || ! Identity::valid_id( $source['site_id'] ?? '', 'site_' ) || $source['site_id'] === Identity::get()['site_id'] ) {
			throw new \RuntimeException( 'The database manifest has invalid project, source, prefix, or selection metadata.' );
		}
		self::authorize( $actor, (string) ( $source['environment'] ?? '' ) );
		if ( $actor['key'] && ( $source['site_id'] !== $actor['peer'] || $source['environment'] !== $actor['environment'] ) ) { throw new \RuntimeException( 'The manifest does not belong to the authenticated source.' ); }
		foreach ( array( 'url', 'home' ) as $field ) {
			if ( ! is_string( $source[ $field ] ?? null ) || strlen( $source[ $field ] ) > 512 || ! in_array( wp_parse_url( $source[ $field ], PHP_URL_SCHEME ), array( 'http', 'https' ), true ) || ! wp_parse_url( $source[ $field ], PHP_URL_HOST ) ) { throw new \RuntimeException( 'The source URL metadata is invalid.' ); }
		}
		$tables = array(); $suffixes = array();
		foreach ( $manifest['tables'] as $descriptor ) {
			if ( ! is_array( $descriptor ) || ! is_string( $descriptor['suffix'] ?? null ) || in_array( $descriptor['suffix'], $suffixes, true ) || ! is_int( $descriptor['pages'] ?? null ) || $descriptor['pages'] < 0 || $descriptor['pages'] > 1000000 || ! is_int( $descriptor['rows'] ?? null ) || $descriptor['rows'] < 0 || ! is_string( $descriptor['digest'] ?? null ) || ( '' !== $descriptor['digest'] && ! preg_match( '/^[a-f0-9]{64}$/D', $descriptor['digest'] ) ) ) { throw new \RuntimeException( 'Invalid table summary in the database manifest.' ); }
			$local = Database::describe( Database::table( $descriptor['suffix'] ) );
			if ( ( $descriptor['schema'] ?? '' ) !== $local['schema'] || ( $descriptor['columns'] ?? null ) !== $local['columns'] || ( $descriptor['primary'] ?? null ) !== $local['primary'] ) { throw new \RuntimeException( 'Source and destination schemas differ. Install matching WordPress/plugin migrations first.' ); }
			$tables[] = array( 'suffix' => $descriptor['suffix'], 'rows' => $descriptor['rows'], 'pages' => $descriptor['pages'] );
			$suffixes[] = $descriptor['suffix'];
		}
		Database::capacity( $suffixes, (int) ( $manifest['bytes'] ?? 0 ) );
		$settings = get_option( 'wes_database_settings', array() );
		$plan = array( 'source' => $source['environment'] . ' · ' . $source['url'], 'destination' => Identity::environment() . ' · ' . Identity::url(), 'target_site' => Identity::get()['site_id'], 'target_environment' => Identity::environment(), 'tables' => $tables, 'urls' => array( $source['url'] => Identity::url(), $source['home'] => untrailingslashit( home_url() ) ), 'users' => 'excluded', 'post_author' => (int) $actor['user'], 'options' => 'Only explicitly allowed non-secret options are merged. All other destination settings are retained.', 'protected_options' => $settings['protected_options'] ?? array(), 'allowed_options' => $settings['allowed_options'] ?? Database::OPTIONS, 'manifest_hash' => hash( 'sha256', wp_json_encode( $manifest ) ) );
		$plan['hash'] = hash( 'sha256', wp_json_encode( $plan ) );
		return $plan;
	}

	public static function create( array $actor, array $manifest, string $hash, string $confirmation, bool $quiescent, string $id ): array {
		$plan = self::plan( $actor, $manifest );
		if ( 'IMPORT DATABASE' !== $confirmation || ! $quiescent || ! hash_equals( $plan['hash'], $hash ) ) { throw new \RuntimeException( 'Confirm the current plan with IMPORT DATABASE and stop destination writers before applying.' ); }
		global $wpdb;
		$table = Schema::table( 'db_jobs' );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id=%s", $id ) ) ) {
			$job = Db_Store::get( $id, $actor );
			if ( 'import' !== $job['kind'] || $job['data']['plan']['hash'] !== $hash ) { throw new \RuntimeException( 'Import idempotency parameters do not match.' ); }
			return Db_Store::summary( $job );
		}
		Db_Store::reserve( $id );
		try {
			$map = array();
			foreach ( $manifest['tables'] as $index => $descriptor ) {
				$map[] = array( 'live' => Database::table( $descriptor['suffix'] ), 'stage' => Database::temporary( $id, $index, 's' ), 'copy' => Database::temporary( $id, $index, 'b' ), 'previous' => Database::temporary( $id, $index, 'r' ), 'failed' => Database::temporary( $id, $index, 'f' ) );
			}
			$job = Db_Store::create( $id, 'import', 'receiving', $actor, array( 'manifest' => $manifest, 'plan' => $plan, 'map' => $map, 'receive_table' => 0, 'receive_page' => 0, 'receive_digest' => '', 'received_rows' => 0, 'rows' => 0, 'table_index' => 0, 'cursor' => array(), 'digest' => '', 'backup_digests' => array(), 'backup_id' => $id ) );
			Logger::record( 'database_started', array( 'job_id' => $id ), $job['data']['operation'], (int) $actor['user'] );
			foreach ( $map as $entry ) {
				foreach ( array( 'stage', 'copy', 'previous', 'failed' ) as $name ) { if ( Database::exists( $entry[ $name ] ) ) { throw new \RuntimeException( 'A staging table name is already in use.' ); } }
				Database::query( 'CREATE TABLE ' . Database::quote( $entry['stage'] ) . ' LIKE ' . Database::quote( $entry['live'] ) );
			}
			return Db_Store::summary( $job );
		} catch ( \Throwable $error ) {
			if ( isset( $job ) ) { $job['state'] = 'failed'; $job['error'] = 'Staging table creation failed. Live tables were not replaced.'; Db_Store::save( $job ); }
			Db_Store::release( $id ); throw $error;
		}
	}

	public static function receive( array $actor, string $id, int $table, int $sequence, string $payload, string $checksum ): array {
		$result = Db_Store::exclusive( $id, static function () use ( $actor, $id, $table, $sequence, $payload, $checksum ) {
			$job = Db_Store::get( $id, $actor ); $data = &$job['data'];
			self::authorize( $actor, $data['manifest']['source']['environment'] ); Db_Store::assert_lock( $id );
			if ( 'import' !== $job['kind'] || 'receiving' !== $job['state'] || strlen( $payload ) > 1572864 || ! hash_equals( hash( 'sha256', $payload ), $checksum ) ) { throw new \RuntimeException( 'Database chunk checksum, job, or size is invalid.' ); }
			$previous = Db_Store::chunk( $id, $table, $sequence );
			if ( $previous ) {
				if ( $previous['checksum'] !== $checksum ) { throw new \RuntimeException( 'A repeated chunk has different contents.' ); }
				return Db_Store::summary( $job );
			}
			self::advance_empty( $data );
			if ( $table !== $data['receive_table'] || $sequence !== $data['receive_page'] ) { throw new \RuntimeException( 'Database chunks must arrive in manifest order.' ); }
			$descriptor = $data['manifest']['tables'][ $table ];
			$rows = json_decode( $payload, true, 32, JSON_THROW_ON_ERROR );
			if ( ! is_array( $rows ) || ! array_is_list( $rows ) || ! $rows || count( $rows ) > 50 ) { throw new \RuntimeException( 'Invalid database row batch.' ); }
			Db_Store::transaction( static function () use ( &$job, &$data, $descriptor, $rows, $table, $sequence, $payload, $id ) {
				foreach ( $rows as $packed ) {
					if ( ! is_array( $packed ) ) { throw new \RuntimeException( 'Invalid database row.' ); }
					$row = Database::unpack( $packed, $descriptor );
					$data['receive_digest'] = Database::digest( $data['receive_digest'], $row );
					++$data['received_rows']; ++$data['rows'];
					if ( 'options' === $descriptor['suffix'] && ! Database::option_allowed( $row['option_name'] ) ) { continue; }
					foreach ( $row as $column => $value ) {
						if ( null !== $value && ! in_array( $column, $descriptor['primary'], true ) ) { $row[ $column ] = Search_Replace::value( $value, $data['plan']['urls'] ); }
					}
					if ( 'options' === $descriptor['suffix'] ) {
						$row['option_name'] = Search_Replace::prefix_key( $row['option_name'], $data['manifest']['prefix'], $GLOBALS['wpdb']->prefix ); unset( $row['option_id'] );
					}
					if ( 'posts' === $descriptor['suffix'] ) { $row['post_author'] = (string) $job['owner_id']; }
					if ( 'comments' === $descriptor['suffix'] ) { $row['user_id'] = '0'; }
					Database::insert( $data['map'][ $table ]['stage'], $row );
				}
				Db_Store::put_chunk( $id, $table, $sequence, $payload );
				++$data['receive_page'];
				if ( $data['receive_page'] === $descriptor['pages'] ) {
					if ( $data['received_rows'] !== $descriptor['rows'] || ! hash_equals( $descriptor['digest'], $data['receive_digest'] ) ) { throw new \RuntimeException( 'The received table digest or row count does not match the verified export.' ); }
					++$data['receive_table']; $data['receive_page'] = 0; $data['receive_digest'] = ''; $data['received_rows'] = 0;
				}
				Db_Store::save( $job );
			} );
			return Db_Store::summary( $job );
		} );
		if ( null === $result ) { throw new \RuntimeException( 'Database worker is busy; retry this same chunk.' ); }
		return $result;
	}

	private static function advance_empty( array &$data ): void {
		while ( isset( $data['manifest']['tables'][ $data['receive_table'] ] ) && 0 === $data['manifest']['tables'][ $data['receive_table'] ]['pages'] ) {
			$table = $data['manifest']['tables'][ $data['receive_table'] ];
			if ( 0 !== $table['rows'] || '' !== $table['digest'] ) { throw new \RuntimeException( 'Invalid empty-table manifest.' ); }
			++$data['receive_table'];
		}
	}

	public static function finish( array $actor, string $id ): array {
		$result = Db_Store::exclusive( $id, static function () use ( $actor, $id ) {
			$job = Db_Store::get( $id, $actor );
			self::authorize( $actor, $job['data']['manifest']['source']['environment'] );
			if ( 'receiving' === $job['state'] ) {
				self::advance_empty( $job['data'] );
				if ( count( $job['data']['manifest']['tables'] ) !== $job['data']['receive_table'] ) { throw new \RuntimeException( 'All verified database chunks must arrive before applying.' ); }
				Db_Store::assert_lock( $id ); $job['state'] = 'backing_up'; Db_Store::save( $job ); Db_Store::schedule( $id );
			}
			return Db_Store::summary( $job );
		} );
		if ( null === $result ) { throw new \RuntimeException( 'Database worker is busy.' ); }
		return $result;
	}

	public static function step( array $job ): void {
		if ( 'receiving' === $job['state'] ) { return; }
		$data = &$job['data'];
		if ( 'restore' === $job['kind'] ) {
			Db_Store::authorize( $data['actor'], 'wes_rollback' );
			if ( 'production' === Identity::environment() ) { throw new \RuntimeException( 'Production database restoration is disabled in Phase 2.' ); }
		} else { self::authorize( $data['actor'], $data['manifest']['source']['environment'] ); }
		Db_Store::assert_lock( $job['id'] );
		if ( empty( $data['maintenance_started'] ) ) {
			Db_Maintenance::begin( $job['id'] ); $data['maintenance_started'] = time(); Db_Store::save( $job );
		} else { Db_Maintenance::refresh( $job['id'] ); }
		if ( 'restore_copy' === $job['state'] ) { Db_Restore::copy_step( $job ); return; }
		if ( in_array( $job['state'], array( 'backing_up', 'verifying_backup', 'preserving_options' ), true ) ) { self::backup_step( $job ); return; }
		if ( 'cutover' === $job['state'] ) { self::cutover( $job ); return; }
		if ( 'validating' === $job['state'] ) {
			foreach ( $data['map'] as $index => $entry ) {
				if ( ! Database::exists( $entry['previous'] ) || Database::describe( $entry['live'] )['schema'] !== $data['manifest']['tables'][ $index ]['schema'] ) { throw new \RuntimeException( 'Post-import schema or backup validation failed.' ); }
			}
			wp_cache_flush();
			if ( Identity::url() !== $data['manifest_target_url'] || get_option( 'home' ) !== $data['manifest_target_home'] || ! get_userdata( (int) $job['owner_id'] ) ) { throw new \RuntimeException( 'Destination URLs or account validation failed.' ); }
			self::backup_record( $job, 'ready' );
			Logger::record( 'database_complete', array( 'job_id' => $job['id'] ), $data['operation'], (int) $job['owner_id'] );
			$job['state'] = 'complete'; Db_Store::save( $job ); Db_Maintenance::end( $job['id'] ); Db_Store::release( $job['id'] );
			// Housekeeping or an extension hook must never roll back a committed deployment.
			try {
				foreach ( $data['map'] as $entry ) { Database::query( 'DROP TABLE IF EXISTS ' . Database::quote( $entry['copy'] ) ); }
				if ( 'restore' === $job['kind'] ) { do_action( 'wes_after_rollback', $job['id'] ); }
				do_action( 'wes_after_database_import', $job['id'] );
			} catch ( \Throwable $error ) {
				$job['error'] = 'Database completed; an extension hook or temporary-table cleanup needs administrator attention.'; Db_Store::save( $job );
			}
		}
	}

	private static function backup_step( array $job ): void {
		$data = &$job['data']; $index = $data['table_index'];
		if ( $index >= count( $data['map'] ) ) {
			$data['manifest_target_url'] = Identity::url(); $data['manifest_target_home'] = get_option( 'home' );
			$job['state'] = 'cutover'; self::backup_record( $job, 'verified' ); Db_Store::save( $job ); return;
		}
		$entry = $data['map'][ $index ]; $descriptor = $data['manifest']['tables'][ $index ];
		if ( 'backing_up' === $job['state'] && ! Database::exists( $entry['copy'] ) ) { Database::query( 'CREATE TABLE ' . Database::quote( $entry['copy'] ) . ' LIKE ' . Database::quote( $entry['live'] ) ); }
		$table = 'backing_up' === $job['state'] ? $entry['live'] : $entry['copy'];
		$page = Database::page( $table, $descriptor, $data['cursor'] );
		Db_Store::transaction( static function () use ( &$job, &$data, $page, $descriptor, $entry, $index ) {
			foreach ( $page['rows'] as $row ) {
				if ( 'preserving_options' === $job['state'] ) {
					global $wpdb;
					$stage = Database::quote( $entry['stage'] );
					if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$stage} WHERE option_name=%s", $row['option_name'] ) ) ) { unset( $row['option_id'] ); Database::insert( $entry['stage'], $row ); }
				} else {
					$data['digest'] = Database::digest( $data['digest'], $row );
					if ( 'backing_up' === $job['state'] ) { Database::insert( $entry['copy'], $row ); }
				}
			}
			$data['cursor'] = $page['cursor'];
			if ( $page['done'] ) {
				if ( 'backing_up' === $job['state'] ) {
					$data['backup_digests'][ $index ] = $data['digest']; $job['state'] = 'verifying_backup';
				} elseif ( 'verifying_backup' === $job['state'] ) {
					if ( $data['digest'] !== $data['backup_digests'][ $index ] ) { throw new \RuntimeException( 'Destination backup verification failed. No live table was replaced.' ); }
					$preserve = 'options' === $descriptor['suffix'] && 'restore' !== $job['kind'];
					$job['state'] = $preserve ? 'preserving_options' : 'backing_up';
					if ( ! $preserve ) { ++$data['table_index']; }
				} else { ++$data['table_index']; $job['state'] = 'backing_up'; }
				$data['cursor'] = array(); $data['digest'] = '';
			}
			Db_Store::save( $job );
		} );
	}

	private static function preserve_runtime_options( array $map ): void {
		global $wpdb;
		foreach ( $map as $entry ) {
			if ( $entry['live'] !== $wpdb->options ) { continue; }
			$live = Database::quote( $entry['live'] ); $stage = Database::quote( $entry['stage'] );
			$keys = array( 'siteurl','home','cron','active_plugins','template','stylesheet','admin_email', $wpdb->prefix . 'user_roles' );
			$where = 'option_name IN (' . implode( ',', array_map( static fn( $key ) => $wpdb->prepare( '%s', $key ), $keys ) ) . ") OR option_name LIKE 'wes\\_%'";
			Database::query( "DELETE FROM {$stage} WHERE {$where}" );
			Database::query( "INSERT INTO {$stage} (option_name,option_value,autoload) SELECT option_name,option_value,autoload FROM {$live} WHERE {$where}" );
		}
	}

	private static function cutover( array $job ): void {
		$data = &$job['data']; $before = 0; $after = 0;
		foreach ( $data['map'] as $entry ) {
			if ( Database::exists( $entry['stage'] ) && ! Database::exists( $entry['previous'] ) ) { ++$before; }
			if ( ! Database::exists( $entry['stage'] ) && Database::exists( $entry['previous'] ) ) { ++$after; }
		}
		if ( $before === count( $data['map'] ) ) {
			foreach ( $data['map'] as $index => $entry ) {
				if ( Database::describe( $entry['live'] )['schema'] !== $data['manifest']['tables'][ $index ]['schema'] ) { throw new \RuntimeException( 'The destination schema changed after approval.' ); }
			}
			self::preserve_runtime_options( $data['map'] );
			$pairs = array();
			foreach ( $data['map'] as $entry ) { $pairs[] = Database::quote( $entry['live'] ) . ' TO ' . Database::quote( $entry['previous'] ); $pairs[] = Database::quote( $entry['stage'] ) . ' TO ' . Database::quote( $entry['live'] ); }
			Database::query( 'SET SESSION lock_wait_timeout = 5' );
			Database::query( 'RENAME TABLE ' . implode( ',', $pairs ) );
		} elseif ( $after !== count( $data['map'] ) ) { throw new \RuntimeException( 'Cutover state is inconsistent; keep the restore tables and request recovery.' ); }
		$job['state'] = 'validating'; Db_Store::save( $job ); wp_cache_flush();
	}

	private static function backup_record( array $job, string $state ): void {
		global $wpdb;
		$data = array( 'map' => $job['data']['map'], 'manifest' => $job['data']['manifest'], 'site_id' => Identity::get()['site_id'], 'environment' => Identity::environment(), 'source' => $job['data']['plan']['source'], 'destination' => $job['data']['plan']['destination'] );
		$table = Schema::table( 'db_backups' );
		$record = array( 'state' => $state, 'data' => wp_json_encode( $data ) );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id=%s", $job['id'] ) ) ) { $result = $wpdb->update( $table, $record, array( 'id' => $job['id'] ), array( '%s','%s' ), array( '%s' ) ); }
		else { $record = array_merge( array( 'id' => $job['id'], 'job_id' => $job['id'], 'owner_id' => $job['owner_id'] ), $record, array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ); $result = $wpdb->insert( $table, $record, array( '%s','%s','%d','%s','%s','%s' ) ); }
		if ( false === $result ) { throw new \RuntimeException( 'Could not record the verified restore point.' ); }
	}

	public static function fail( array $job, string $message ): void {
		if ( 'complete' === $job['state'] ) { return; }
		$data = $job['data'];
		if ( $data['site_id'] !== Identity::get()['site_id'] || $data['environment'] !== Identity::environment() || 'production' === Identity::environment() ) {
			$job['state'] = 'recovery_required'; $job['error'] = 'Installation identity or environment changed. Database reversal was blocked; restore the expected non-production configuration before recovery.'; Db_Store::save( $job ); return;
		}
		$restored = false;
		try {
			$previous = array_filter( $data['map'] ?? array(), static fn( $entry ) => Database::exists( $entry['previous'] ) );
			if ( $previous ) {
				if ( count( $previous ) !== count( $data['map'] ) ) { throw new \RuntimeException( 'Manual recovery is required.' ); }
				Db_Store::assert_lock( $job['id'] ); Db_Maintenance::refresh( $job['id'] );
				$pairs = array();
				foreach ( $data['map'] as $entry ) { $pairs[] = Database::quote( $entry['live'] ) . ' TO ' . Database::quote( $entry['failed'] ); $pairs[] = Database::quote( $entry['previous'] ) . ' TO ' . Database::quote( $entry['live'] ); }
				Database::query( 'RENAME TABLE ' . implode( ',', $pairs ) ); $restored = true; wp_cache_flush();
			}
			$job['state'] = 'failed'; $job['error'] = $message . ( $restored ? ' The preceding database was restored automatically.' : ' Live tables were not replaced.' );
			Db_Store::save( $job ); Db_Maintenance::end( $job['id'] ); Db_Store::release( $job['id'] );
		} catch ( \Throwable $error ) { $job['state'] = 'recovery_required'; $job['error'] = 'Automatic recovery could not finish. Preserve all restore tables and inspect this job before allowing writes.'; Db_Store::save( $job ); }
	}

	public static function backups(): array {
		Permissions::require( 'wes_rollback' );
		global $wpdb;
		$table = Schema::table( 'db_backups' );
		$rows = $wpdb->get_results( "SELECT id,job_id,owner_id,state,data,created_at FROM {$table} ORDER BY created_at DESC LIMIT 50", ARRAY_A ) ?: array();
		foreach ( $rows as &$row ) { $row['data'] = json_decode( $row['data'], true ); unset( $row['data']['map'], $row['data']['manifest'] ); }
		return $rows;
	}
}
