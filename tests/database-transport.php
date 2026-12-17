<?php
/** Signed database protocol/coordinator tests with HTTP intercepted in a disposable DB. */
defined( 'WES_TEST_MAINTENANCE_DIR' ) || exit;

fixture_identity( 'staging', 'https://8.8.8.8', $target_site );
$discovery_file = WES\Credentials::issue( 'Discovery scope fixture', $source_site, 'local', 1, $wes_temp . '/discovery-db.json' );
$read_file = WES\Credentials::issue( 'Read scope fixture', $source_site, 'local', 1, $wes_temp . '/read-db.json', 30, '', array( 'database_read' ) );
$write_file = WES\Credentials::issue( 'Database transport fixture', $source_site, 'local', 1, $wes_temp . '/write-db.json', 30, '', array( 'database_read', 'database_write' ) );
$discovery_key = WES\Private_File::read( $discovery_file['path'] ); $read_key = WES\Private_File::read( $read_file['path'] );
$db_key = WES\Private_File::read( $write_file['path'] );
WES\Database::query( 'DELETE FROM ' . WES\Schema::table( 'rate_limits' ) );
check( 'Discovery keys cannot call database RPC; read-only keys cannot request a write plan', static function () use ( $discovery_key, $read_key ) {
	$body = wp_json_encode( array( 'operation' => 'export', 'id' => WES\Db_Store::id(), 'mode' => 'selected', 'tables' => array( 'migration_fixture' ) ) );
	ensure( 401 === rest_do_request( request_for( $discovery_key, array(), $body, '/wes/v1/database' ) )->get_status() );
	$body = wp_json_encode( array( 'operation' => 'plan', 'manifest' => array() ) );
	ensure( 401 === rest_do_request( request_for( $read_key, array(), $body, '/wes/v1/database' ) )->get_status() );
} );
check( 'Signed database RPC binds export ownership to the exact credential', static function () use ( $read_key, $db_key ) {
	$id = WES\Db_Store::id(); $body = wp_json_encode( array( 'operation' => 'export', 'id' => $id, 'mode' => 'selected', 'tables' => array( 'migration_fixture' ) ) );
	$request = request_for( $read_key, array(), $body, '/wes/v1/database' ); $response = rest_do_request( $request ); $envelope = $response->get_data();
	ensure( 200 === $response->get_status() && isset( $envelope['signature'] ) );
	ensure( hash_equals( WES\Crypto::response_signature( $read_key['secret'], $request->get_header( 'X-WES-Nonce' ), $envelope['payload'] ), $envelope['signature'] ) );
	ensure( 'exporting' === json_decode( $envelope['payload'], true )['state'] );
	$body = wp_json_encode( array( 'operation' => 'export_status', 'id' => $id ) );
	$other = rest_do_request( request_for( $db_key, array(), $body, '/wes/v1/database' ) )->get_data();
	ensure( isset( json_decode( $other['payload'], true )['error'] ) );
	WES\Credentials::revoke( $read_key['credential_id'] ); WES\Db_Worker::run( $id ); ensure( 'failed' === WES\Db_Store::get( $id )['state'] );
} );

fixture_identity( 'local', 'https://source.example', $source_site );
$db_connection = WES\Connections::import( 'Database transport fixture', $write_file['path'] );
$drop_response = true;
$database_http = static function ( $pre, $args, $url ) use ( $source_site, $target_site, &$drop_response ) {
	if ( ! str_starts_with( $url, 'https://8.8.8.8/?rest_route=' ) ) { return $pre; }
	$initiator = WES\Identity::get(); $home = get_option( 'home' ); $environment = WES\Identity::environment();
	try {
		fixture_identity( 'staging', 'https://8.8.8.8', $target_site );
		$request = new WP_REST_Request( 'POST', '/wes/v1/database' );
		foreach ( $args['headers'] as $name => $value ) { $request->set_header( $name, $value ); }
		$request->set_body( $args['body'] ); $request->set_query_params( array( 'rest_route' => '/wes/v1/database' ) );
		$response = rest_do_request( $request );
		if ( $drop_response && 'receive' === json_decode( $args['body'], true )['operation'] ) { $drop_response = false; return new WP_Error( 'test_interrupted', 'Response lost after committed chunk receipt.' ); }
		return array( 'response' => array( 'code' => $response->get_status() ), 'body' => wp_json_encode( $response->get_data() ), 'headers' => array() );
	} finally {
		fixture_identity( $environment, $initiator['url'], $initiator['site_id'] ); update_option( 'home', $home );
	}
};
add_filter( 'pre_http_request', $database_http, 25, 3 );
check( 'Push coordinator resumes a lost signed chunk response without duplicate rows', static function () use ( $db_connection, $fixture, &$drop_response ) {
	WES\Database::query( 'DELETE FROM ' . WES\Database::quote( $fixture ) );
	WES\Database::insert( $fixture, array( 'id' => '7', 'value' => 'https://source.example/push-fixture', 'binary_value' => null ) );
	$start = WES\Db_Sync::create( $db_connection, 'push', 'selected', array( 'migration_fixture' ) ); $id = $start['id']; $prepared = database_job( $id );
	ensure( 'awaiting_confirmation' === $prepared['state'] );
	WES\Db_Sync::approve( $id, $prepared['data']['plan']['hash'], 'IMPORT DATABASE', true );
	for ( $i = 0; $i < 30 && 'failed' !== WES\Db_Store::get( $id )['state']; ++$i ) { WES\Db_Worker::run( $id ); }
	ensure( ! $drop_response && 'failed' === WES\Db_Store::get( $id )['state'] );
	WES\Db_Worker::resume( $id ); $job = database_job( $id ); ensure( 'complete' === $job['state'] && 1 === $job['data']['rows'] );
	global $wpdb; ensure( 'https://8.8.8.8/push-fixture' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=7' ) );
} );
check( 'Pull coordinator reads a signed remote snapshot and imports into Local', static function () use ( $db_connection, $fixture ) {
	$start = WES\Db_Sync::create( $db_connection, 'pull', 'selected', array( 'migration_fixture' ) ); $id = $start['id']; $prepared = database_job( $id );
	ensure( 'awaiting_confirmation' === $prepared['state'] ); WES\Db_Sync::approve( $id, $prepared['data']['plan']['hash'], 'IMPORT DATABASE', true );
	$job = database_job( $id ); ensure( 'complete' === $job['state'] && ! empty( $job['data']['backup_id'] ) );
	global $wpdb; ensure( 'https://source.example/push-fixture' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=7' ) );
} );
remove_filter( 'pre_http_request', $database_http, 25 );
fixture_identity( 'staging', 'https://target.example', $target_site );
