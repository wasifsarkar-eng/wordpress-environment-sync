<?php
/** Identity, connection and database command adapters. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class CLI {
	public static function register(): void {
		$commands = array(
			'database prepare' => static function ( $args, $assoc ) {
				$job = Db_Sync::create( (int) ( $args[0] ?? 0 ), (string) ( $assoc['direction'] ?? 'pull' ), (string) ( $assoc['mode'] ?? 'content' ), array_values( array_filter( explode( ',', $assoc['tables'] ?? '' ) ) ) );
				\WP_CLI::success( 'Database preparation job: ' . $job['id'] );
			},
			'database approve' => static function ( $args, $assoc ) {
				Db_Sync::approve( (string) ( $args[0] ?? '' ), (string) ( $assoc['hash'] ?? '' ), (string) ( $assoc['confirm'] ?? '' ), isset( $assoc['writers-stopped'] ) );
				\WP_CLI::success( 'Approved the database plan.' );
			},
			'database work' => static function ( $args ) {
				$id = (string) ( $args[0] ?? '' ); Db_Store::local_job( $id ); Db_Worker::run( $id, 4.0 );
				\WP_CLI::line( wp_json_encode( Db_Store::summary( Db_Store::local_job( $id ) ), JSON_PRETTY_PRINT ) );
			},
			'database jobs' => static function () { \WP_CLI::line( wp_json_encode( Db_Store::listing(), JSON_PRETTY_PRINT ) ); },
			'database backups' => static function () { \WP_CLI::line( wp_json_encode( Db_Import::backups(), JSON_PRETTY_PRINT ) ); },
			'database restore' => static function ( $args, $assoc ) {
				$job = Db_Restore::create( (string) ( $args[0] ?? '' ), (string) ( $assoc['confirm'] ?? '' ) ); \WP_CLI::success( 'Database restoration job: ' . $job['id'] );
			},
			'database recover' => static function ( $args, $assoc ) { Db_Worker::recover( (string) ( $args[0] ?? '' ), (string) ( $assoc['confirm'] ?? '' ), isset( $assoc['writers-stopped'] ) ); \WP_CLI::success( 'Destination recovery completed.' ); },
			'database cancel' => static function ( $args ) { Db_Worker::cancel( (string) ( $args[0] ?? '' ) ); \WP_CLI::success( 'Job cancelled.' ); },
			'database resume' => static function ( $args ) { Db_Worker::resume( (string) ( $args[0] ?? '' ) ); \WP_CLI::success( 'Coordinator rescheduled.' ); },
			'status' => static function () {
				Permissions::require( 'wes_view' );
				\WP_CLI::line( wp_json_encode( Identity::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			},
			'environments' => static function () {
				\WP_CLI\Utils\format_items( 'table', Connections::listing(), array( 'id', 'name', 'environment', 'url', 'status', 'last_checked' ) );
			},
			'project set' => static function ( $args ) {
				Identity::set_project( (string) ( $args[0] ?? '' ) );
				\WP_CLI::success( 'Project identity saved.' );
			},
			'identity reset' => static function ( $args, $assoc ) {
				if ( ( $assoc['confirm'] ?? '' ) !== 'RESET IDENTITY' ) {
					throw new \RuntimeException( 'Use --confirm="RESET IDENTITY". This revokes inherited keys and removes connections.' );
				}
				Identity::reset();
				\WP_CLI::success( 'Installation identity reset. Reconnect every peer.' );
			},
			'credentials list' => static function () {
				\WP_CLI\Utils\format_items( 'table', Credentials::listing(), array( 'id', 'label', 'user_id', 'peer_environment', 'expires_at', 'revoked_at' ) );
			},
			'credentials issue' => static function ( $args, $assoc ) {
				$scopes = array(); foreach ( array( 'database_read' => 'database-read', 'database_write' => 'database-write' ) as $scope => $flag ) { if ( isset( $assoc[ $flag ] ) ) { $scopes[] = $scope; } }
				$result = Credentials::issue( (string) ( $assoc['label'] ?? '' ), (string) ( $assoc['peer'] ?? '' ), (string) ( $assoc['environment'] ?? '' ), get_current_user_id(), (string) ( $assoc['output'] ?? '' ), (int) ( $assoc['days'] ?? 30 ), '', $scopes );
				\WP_CLI::success( 'Credential ' . $result['credential_id'] . ' saved to ' . $result['path'] . '. Transfer it privately and remove the exchange file after import.' );
			},
			'credentials revoke' => static function ( $args ) {
				Credentials::revoke( (string) ( $args[0] ?? '' ) );
				\WP_CLI::success( 'Credential revoked.' );
			},
			'credentials rotate' => static function ( $args, $assoc ) {
				Permissions::require( 'wes_manage_connections' );
				$record = Credentials::get( (string) ( $args[0] ?? '' ) );
				if ( ! $record ) {
					throw new \RuntimeException( 'Credential not found.' );
				}
				$result = Credentials::issue( $record['label'], $record['peer_site_id'], $record['peer_environment'], (int) $record['user_id'], (string) ( $assoc['output'] ?? '' ), (int) ( $assoc['days'] ?? 30 ), $record['id'], array_values( array_intersect( explode( ',', $record['scopes'] ), array( 'database_read', 'database_write' ) ) ) );
				\WP_CLI::success( 'Old credential revoked. Import the new private file: ' . $result['path'] );
			},
			'connection import' => static function ( $args, $assoc ) {
				$id = Connections::import( (string) ( $assoc['name'] ?? '' ), (string) ( $args[0] ?? '' ) );
				\WP_CLI::success( 'Connection saved. ID: ' . $id );
			},
			'connection test' => static function ( $args ) {
				Connections::test( (int) ( $args[0] ?? 0 ) );
				\WP_CLI::success( 'Authenticated connection verified.' );
			},
			'connection disconnect' => static function ( $args ) {
				Connections::remove( (int) ( $args[0] ?? 0 ) );
				\WP_CLI::success( 'Connection removed. Revoke its credential on the receiver if access must also end.' );
			},
			'logs' => static function ( $args, $assoc ) {
				\WP_CLI\Utils\format_items( 'table', Logger::recent( (int) ( $assoc['page'] ?? 1 ) ), array( 'id', 'operation_id', 'event', 'actor_id', 'created_at' ) );
			},
		);
		foreach ( $commands as $name => $callback ) {
			\WP_CLI::add_command( 'wes ' . $name, static function ( $args, $assoc ) use ( $callback ) {
				try {
					$callback( $args, $assoc );
				} catch ( \Throwable $error ) {
					\WP_CLI::error( $error instanceof \RuntimeException || $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Environment Sync command failed.' );
				}
			}, array( 'shortdesc' => 'Environment Sync: ' . $name . '. Use --user=<authorized-user>.' ) );
		}
	}
}
