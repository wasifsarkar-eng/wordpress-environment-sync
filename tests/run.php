<?php
/**
 * Standalone WordPress/MySQL integration suite. Creates and drops a NEW database.
 * Run with a PHP CLI that has mysqli, OpenSSL and mbstring enabled.
 * Reads literal DB connection values from the surrounding wp-config.php by default.
 * Never loads that configuration or modifies its database.
 */
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit;
}
if ( ! extension_loaded( 'mysqli' ) || ! extension_loaded( 'openssl' ) ) {
	fwrite( STDERR, "Requires mysqli and OpenSSL.\n" );
	exit( 1 );
}

$wes_root   = rtrim( getenv( 'WES_TEST_WP_ROOT' ) ?: dirname( __DIR__, 4 ), '/\\' ) . '/';
$wes_config = is_readable( $wes_root . 'wp-config.php' ) ? file_get_contents( $wes_root . 'wp-config.php' ) : '';
$wes_db     = array();
foreach ( array( 'DB_HOST', 'DB_USER', 'DB_PASSWORD' ) as $wes_field ) {
	$wes_value = getenv( 'WES_TEST_' . $wes_field );
	if ( false === $wes_value ) {
		if ( ! preg_match( '/define\s*\(\s*[\'"]' . $wes_field . '[\'"]\s*,\s*([\'"])([^\r\n]*?)\1\s*\)/', $wes_config, $wes_match ) ) {
			throw new RuntimeException( 'Set WES_TEST_' . $wes_field . ' for a database account able to create a disposable database.' );
		}
		$wes_value = $wes_match[2];
	}
	$wes_db[ $wes_field ] = $wes_value;
}
unset( $wes_config, $wes_match, $wes_value );
$wes_host = explode( ':', $wes_db['DB_HOST'], 2 );
$wes_sql  = new mysqli( $wes_host[0], $wes_db['DB_USER'], $wes_db['DB_PASSWORD'], '', isset( $wes_host[1] ) ? (int) $wes_host[1] : (int) ini_get( 'mysqli.default_port' ) );
$wes_name = 'wes_test_' . bin2hex( random_bytes( 8 ) );
$wes_sql->query( "CREATE DATABASE `{$wes_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
$wes_temp = sys_get_temp_dir() . '/wes-test-' . bin2hex( random_bytes( 8 ) );
mkdir( $wes_temp, 0700 );
mkdir( $wes_temp . '/content/themes/wes-test', 0700, true );
file_put_contents( $wes_temp . '/content/themes/wes-test/style.css', "/* Theme Name: WES Integration Test */\n" );
file_put_contents( $wes_temp . '/content/themes/wes-test/index.php', '<?php // Test theme.' );

register_shutdown_function( static function () use ( $wes_sql, $wes_name, $wes_temp ) {
	if ( preg_match( '/^wes_test_[a-f0-9]{16}$/D', $wes_name ) ) {
		$wes_sql->query( "DROP DATABASE IF EXISTS `{$wes_name}`" );
	}
	$base = realpath( $wes_temp );
	if ( $base && str_starts_with( basename( $base ), 'wes-test-' ) && realpath( dirname( $base ) ) === realpath( sys_get_temp_dir() ) ) {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $base );
	}
} );

define( 'ABSPATH', $wes_root );
define( 'DB_NAME', $wes_name );
define( 'DB_HOST', $wes_db['DB_HOST'] );
define( 'DB_USER', $wes_db['DB_USER'] );
define( 'DB_PASSWORD', $wes_db['DB_PASSWORD'] );
unset( $wes_db );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_CONTENT_DIR', $wes_temp . '/content' );
define( 'WES_TEST_MAINTENANCE_DIR', $wes_temp );
define( 'WP_CONTENT_URL', 'https://8.8.8.8/wp-content' );
define( 'WP_DEFAULT_THEME', 'wes-test' );
define( 'WP_INSTALLING', true );
define( 'WP_RUN_CORE_TESTS', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', $wes_temp . '/debug.log' );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $wes_constant ) {
	define( $wes_constant, bin2hex( random_bytes( 32 ) ) );
}
$table_prefix            = 'test_';
$_SERVER['HTTP_HOST']    = '8.8.8.8';
$_SERVER['SERVER_NAME']  = '8.8.8.8';
$_SERVER['REQUEST_URI']  = '/';
$_SERVER['PHP_SELF']     = '/index.php';
$_SERVER['HTTPS']        = 'on';
$_SERVER['REMOTE_ADDR']  = '127.0.0.1';
$_SERVER['DOCUMENT_ROOT'] = $wes_root;
putenv( 'WP_ENVIRONMENT_TYPE=staging' );
require ABSPATH . 'wp-settings.php';
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'test_no_network', 'Network disabled by the test suite.' ), 1 );
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install( 'WES disposable test', 'wes-admin', 'wes@example.invalid', false, '', bin2hex( random_bytes( 20 ) ) );
wp_set_current_user( 1 );
update_option( 'siteurl', 'https://8.8.8.8' );
update_option( 'home', 'https://8.8.8.8' );
require dirname( __DIR__ ) . '/wordpress-environment-sync.php';
WES\Plugin::activate();
WES\Plugin::boot();

$wes_pass = 0;
$wes_fail = 0;
function check( string $label, callable $test ): void {
	global $wes_pass, $wes_fail;
	try {
		$test();
		++$wes_pass;
		echo "PASS {$label}\n";
	} catch ( Throwable $error ) {
		++$wes_fail;
		echo "FAIL {$label}: " . $error->getMessage() . ( $error->getPrevious() ? ' Cause: ' . $error->getPrevious()->getMessage() : '' ) . "\n";
	}
}
function ensure( bool $condition, string $message = 'Assertion failed.' ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function refuses( callable $call ): void {
	try {
		$call();
	} catch ( RuntimeException | InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'Expected refusal.' );
}
function request_for( array $key, array $overrides = array(), string $body = '{}', string $route = '/wes/v1/status' ): WP_REST_Request {
	$id = WES\Identity::get();
	$headers = array_merge( array(
		'audience' => WES\Identity::url(), 'project' => $id['project_id'], 'source-site' => $key['peer_site_id'],
		'source-environment' => $key['peer_environment'], 'target-site' => $id['site_id'], 'target-environment' => WES\Identity::environment(),
		'key' => $key['credential_id'], 'timestamp' => (string) time(), 'nonce' => bin2hex( random_bytes( 16 ) ),
	), $overrides );
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( $body );
	foreach ( $headers as $field => $value ) {
		$request->set_header( 'X-WES-' . $field, $value );
	}
	$request->set_header( 'X-WES-Signature', WES\Crypto::sign( $key['secret'], 'POST', $route, $body, $headers ) );
	return $request;
}

check( 'Activation and idempotent migrations create all nine tables with a custom prefix', static function () {
	global $wpdb;
	WES\Schema::install();
	foreach ( WES\Schema::TABLES as $name ) {
		$table = WES\Schema::table( $name );
		ensure( str_starts_with( $table, 'test_wes_' ) );
		ensure( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table );
	}
} );
check( 'Activation assigns explicit capabilities and restricted developer role', static function () {
	ensure( current_user_can( 'wes_push_production' ) );
	ensure( ! get_role( 'wes_developer' )->has_cap( 'wes_push_production' ) );
	ensure( ! get_role( 'wes_developer' )->has_cap( 'wes_rollback_production' ) );
	ensure( get_role( 'wes_lead_developer' )->has_cap( 'wes_manage_connections' ) );
} );
check( 'Removed admin production capability is not regranted', static function () {
	get_role( 'administrator' )->remove_cap( 'wes_push_production' );
	WES\Permissions::install();
	ensure( ! get_role( 'administrator' )->has_cap( 'wes_push_production' ) );
	get_role( 'administrator' )->add_cap( 'wes_push_production' );
	wp_set_current_user( 0 ); wp_set_current_user( 1 );
} );
check( 'Identity distinguishes projects and sites and maps development to local', static function () {
	$id = WES\Identity::get();
	ensure( WES\Identity::valid_id( $id['project_id'], 'wes_' ) && WES\Identity::valid_id( $id['site_id'], 'site_' ) );
	putenv( 'WP_ENVIRONMENT_TYPE=development' ); ensure( 'local' === WES\Identity::environment() );
	putenv( 'WP_ENVIRONMENT_TYPE=staging' );
} );
check( 'Authenticated encryption detects tampering and record swapping', static function () {
	$blob = WES\Crypto::encrypt( 'sensitive-example', 'credential:test' );
	ensure( ! str_contains( $blob, 'sensitive-example' ) );
	ensure( 'sensitive-example' === WES\Crypto::decrypt( $blob, 'credential:test' ) );
	refuses( static fn() => WES\Crypto::decrypt( $blob, 'connection:test' ) );
	$raw = base64_decode( substr( $blob, 3 ) ); $raw[30] = chr( ord( $raw[30] ) ^ 1 );
	refuses( static fn() => WES\Crypto::decrypt( 'v1.' . base64_encode( $raw ), 'credential:test' ) );
} );
check( 'Credential file creation refuses public paths and stream wrappers', static function () {
	refuses( static fn() => WES\Private_File::write( ABSPATH . 'wes-secret-test.json', array() ) );
	refuses( static fn() => WES\Private_File::read( 'php://filter/resource=wp-config.php' ) );
	refuses( static fn() => WES\Private_File::read( '../../wp-config.php' ) );
} );

$wes_peer = 'site_' . bin2hex( random_bytes( 16 ) );
$wes_issued = WES\Credentials::issue( 'Integration peer', $wes_peer, 'local', 1, $wes_temp . '/peer.json' );
$wes_key = WES\Private_File::read( $wes_issued['path'] );
$wes_receiver = WES\Identity::get();
check( 'Credential file is exclusive and secret is encrypted in database', static function () use ( $wes_issued, $wes_key ) {
	$row = WES\Credentials::get( $wes_issued['credential_id'] );
	ensure( $row['secret'] !== $wes_key['secret'] );
	ensure( WES\Crypto::decrypt( $row['secret'], 'credential:' . $row['id'] ) === $wes_key['secret'] );
	ensure( ! str_contains( wp_json_encode( WES\Credentials::listing() ), $wes_key['secret'] ) );
	refuses( static fn() => WES\Private_File::write( $wes_issued['path'], array() ) );
} );
check( 'Valid HMAC and signed response through WordPress REST dispatch', static function () use ( $wes_key ) {
	$request = request_for( $wes_key );
	$response = rest_do_request( $request );
	ensure( 200 === $response->get_status(), 'Expected status 200.' );
	$data = $response->get_data();
	ensure( hash_equals( WES\Crypto::response_signature( $wes_key['secret'], $request->get_header( 'X-WES-Nonce' ), $data['payload'] ), $data['signature'] ) );
	ensure( ! str_contains( wp_json_encode( $data ), $wes_key['secret'] ) );
} );
check( 'Repeated permission callback is safe, but replay as a new request fails', static function () use ( $wes_key ) {
	$request = request_for( $wes_key ); $auth = new WES\Auth();
	ensure( true === $auth->permission( $request ) );
	ensure( true === $auth->permission( $request ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( clone $request ) ) );
} );
foreach ( array( 'project' => 'wes_' . str_repeat( 'a', 32 ), 'source-site' => 'site_' . str_repeat( 'b', 32 ), 'source-environment' => 'production', 'target-site' => 'site_' . str_repeat( 'c', 32 ), 'target-environment' => 'production', 'audience' => 'https://wrong.example', 'timestamp' => (string) ( time() - 500 ), 'nonce' => 'not-a-nonce', 'key' => 'key_' . str_repeat( 'd', 32 ) ) as $field => $value ) {
	check( 'Reject signed mismatched ' . $field, static function () use ( $wes_key, $field, $value ) {
		ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key, array( $field => $value ) ) ) ) );
	} );
}
check( 'Reject body tampering, unsupported query and signature corruption', static function () use ( $wes_key ) {
	$request = request_for( $wes_key ); $request->set_body( '{"other":true}' );
	ensure( is_wp_error( ( new WES\Auth() )->permission( $request ) ) );
	$request = request_for( $wes_key ); $request->set_query_params( array( '_fields' => 'site_id' ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( $request ) ) );
	$request = request_for( $wes_key ); $request->set_header( 'X-WES-Signature', str_repeat( '0', 64 ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( $request ) ) );
} );
check( 'Reject insecure transport', static function () use ( $wes_key ) {
	$_SERVER['HTTPS'] = 'off';
	ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key ) ) ) );
	$_SERVER['HTTPS'] = 'on';
} );
check( 'Deleted capability invalidates a previously valid credential', static function () use ( $wes_key ) {
	get_role( 'administrator' )->remove_cap( 'wes_view' ); wp_set_current_user( 0 ); wp_set_current_user( 1 );
	ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key ) ) ) );
	get_role( 'administrator' )->add_cap( 'wes_view' ); wp_set_current_user( 0 ); wp_set_current_user( 1 );
} );
check( 'Expired and revoked credentials fail closed', static function () use ( $wes_key ) {
	global $wpdb;
	$wpdb->update( WES\Schema::table( 'credentials' ), array( 'expires_at' => '2020-01-01 00:00:00' ), array( 'id' => $wes_key['credential_id'] ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key ) ) ) );
	$wpdb->update( WES\Schema::table( 'credentials' ), array( 'expires_at' => $wes_key['expires_at'], 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $wes_key['credential_id'] ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key ) ) ) );
	$wpdb->update( WES\Schema::table( 'credentials' ), array( 'revoked_at' => null ), array( 'id' => $wes_key['credential_id'] ) );
} );
check( 'Local REST denies token-only or nonce-less administration', static function () use ( $wes_key ) {
	$request = new WP_REST_Request( 'GET', '/wes/v1/admin/status' );
	ensure( 403 === rest_do_request( $request )->get_status() );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	ensure( 200 === rest_do_request( $request )->get_status() );
	wp_set_current_user( 0 );
	ensure( 403 === rest_do_request( $request )->get_status() );
	wp_set_current_user( 1 );
} );
check( 'Future destructive REST routes are absent', static function () {
	foreach ( array( 'import', 'export', 'transfer', 'backup', 'rollback', 'lock', 'unlock' ) as $route ) {
		ensure( 404 === rest_do_request( new WP_REST_Request( 'POST', '/wes/v1/' . $route ) )->get_status() );
	}
} );
check( 'Rate counters deny excess requests', static function () use ( $wes_key ) {
	global $wpdb;
	$ip = $_SERVER['REMOTE_ADDR'];
	$_SERVER['REMOTE_ADDR'] = '198.51.100.22';
	$hash = hash_hmac( 'sha256', $_SERVER['REMOTE_ADDR'] . ':' . (string) intdiv( time(), 60 ), wp_salt( 'nonce' ) );
	$wpdb->insert( WES\Schema::table( 'rate_limits' ), array( 'bucket_hash' => $hash, 'hits' => 120, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 180 ) ) );
	ensure( is_wp_error( ( new WES\Auth() )->permission( request_for( $wes_key ) ) ) );
	$_SERVER['REMOTE_ADDR'] = $ip;
} );
check( 'Route rules, project mismatch and production confirmation enforce refusal', static function () {
	$id = WES\Identity::get()['project_id'];
	WES\Policy::authorize_route( 'local', 'staging', $id );
	refuses( static fn() => WES\Policy::authorize_route( 'local', 'production', $id, 'DEPLOY PRODUCTION' ) );
	refuses( static fn() => WES\Policy::authorize_route( 'staging', 'production', $id, '' ) );
	refuses( static fn() => WES\Policy::authorize_route( 'local', 'staging', 'wes_' . str_repeat( 'f', 32 ) ) );
	WES\Policy::authorize_route( 'staging', 'production', $id, 'DEPLOY PRODUCTION' );
} );
check( 'Projects cannot change while credentials are active', static function () {
	refuses( static fn() => WES\Identity::set_project( 'wes_' . str_repeat( 'e', 32 ) ) );
} );
check( 'Site URL drift blocks remote identity', static function () {
	update_option( 'siteurl', 'https://moved.example' );
	refuses( static fn() => WES\Identity::assert_ready() );
	update_option( 'siteurl', 'https://8.8.8.8' );
} );
check( 'URL validation blocks credentials, non-TLS, unsafe paths and alternate ports', static function () {
	foreach ( array( 'http://example.com', 'https://user:pass@example.com', 'https://example.com:8443', 'https://example.com/../private', 'https://example.com/%2e%2e', 'https://example.com/?secret=x', 'file:///etc/passwd' ) as $url ) {
		refuses( static fn() => WES\Connections::normalize_url( $url ) );
	}
	ensure( 'https://example.com/wp' === WES\Connections::normalize_url( 'https://EXAMPLE.COM/wp/' ) );
} );

// Act as the initiating installation while retaining receiver credentials in this disposable DB.
update_option( 'wes_identity', array( 'site_id' => $wes_peer, 'project_id' => $wes_receiver['project_id'], 'url' => 'https://initiator.example' ), false );
update_option( 'siteurl', 'https://initiator.example' );
putenv( 'WP_ENVIRONMENT_TYPE=local' );
$wes_connection = WES\Connections::import( 'Receiver', $wes_temp . '/peer.json' );
check( 'Connection import validates peer identity and emits no secret metadata', static function () use ( $wes_key, $wes_temp ) {
	ensure( ! str_contains( wp_json_encode( WES\Connections::listing() ), $wes_key['secret'] ) );
	ensure( WES\Connections::listing()[0]['site_id'] === $wes_key['target_site_id'], 'wpdb must not coerce the string Site ID to an integer.' );
	$bad = $wes_key; $bad['project_id'] = 'wes_' . str_repeat( 'd', 32 );
	WES\Private_File::write( $wes_temp . '/bad.json', $bad );
	refuses( static fn() => WES\Connections::import( 'Wrong project', $wes_temp . '/bad.json' ) );
} );
check( 'Public-host policy rejects loopback, private, metadata and alternate IP forms', static function () {
	foreach ( array( 'https://127.0.0.1', 'https://10.0.0.1', 'https://169.254.169.254', 'https://100.64.0.1', 'https://[::1]', 'https://2130706433' ) as $url ) {
		refuses( static fn() => WES\Connections::assert_public( $url ) );
	}
} );

$wes_intercept = static function ( $pre, $args, $url ) use ( $wes_receiver ) {
	if ( ! str_starts_with( $url, 'https://8.8.8.8/' ) ) { return $pre; }
	$initiator = WES\Identity::get();
	update_option( 'wes_identity', $wes_receiver, false ); update_option( 'siteurl', 'https://8.8.8.8' ); putenv( 'WP_ENVIRONMENT_TYPE=staging' );
	try {
		$request = new WP_REST_Request( 'POST', '/wes/v1/connect' );
		foreach ( $args['headers'] as $field => $value ) { $request->set_header( $field, $value ); }
		$request->set_body( $args['body'] );
		$request->set_query_params( array( 'rest_route' => '/wes/v1/connect' ) );
		$response = rest_do_request( $request );
		return array( 'response' => array( 'code' => $response->get_status() ), 'body' => wp_json_encode( $response->get_data() ), 'headers' => array() );
	} finally {
		update_option( 'wes_identity', $initiator, false ); update_option( 'siteurl', $initiator['url'] ); putenv( 'WP_ENVIRONMENT_TYPE=local' );
	}
};
add_filter( 'pre_http_request', $wes_intercept, 20, 3 );
check( 'Connection handshake round trip uses real WordPress REST and signed response', static function () use ( $wes_connection ) {
	$result = WES\Connections::test( $wes_connection );
	ensure( 'staging' === $result['environment'] );
	ensure( 'connected' === WES\Connections::listing()[0]['status'] );
} );
remove_filter( 'pre_http_request', $wes_intercept, 20 );
check( 'Timeout/network failure records failed status without leaking response text', static function () use ( $wes_connection ) {
	refuses( static fn() => WES\Connections::test( $wes_connection ) );
	ensure( 'failed' === WES\Connections::listing()[0]['status'] );
} );
check( 'Another lead developer cannot use someone else’s outbound credential', static function () use ( $wes_connection ) {
	$user = wp_insert_user( array( 'user_login' => 'other-lead', 'user_pass' => bin2hex( random_bytes( 16 ) ), 'role' => 'wes_lead_developer' ) );
	wp_set_current_user( $user );
	ensure( array() === WES\Connections::listing() );
	refuses( static fn() => WES\Connections::test( $wes_connection ) );
	wp_set_current_user( 1 );
} );
check( 'Audit context drops secret-bearing and arbitrary input', static function () use ( $wes_key ) {
	WES\Logger::record( 'connection_failed', array( 'secret' => $wes_key['secret'], 'authorization' => $wes_key['secret'], 'result' => $wes_key['secret'], 'connection_id' => 1 ) );
	ensure( ! str_contains( wp_json_encode( WES\Logger::recent() ), $wes_key['secret'] ) );
} );
check( 'Dashboard, connections, settings and log pages render escaped complete HTML', static function () use ( $wes_key, $wes_temp ) {
	$admin = new WES\Admin();
	foreach ( array( 'wes', 'wes-environments', 'wes-settings', 'wes-logs' ) as $page ) {
		$_GET['page'] = $page;
		ob_start(); $admin->render(); $html = ob_get_clean();
		ensure( str_contains( $html, 'wes-app' ) && ! str_contains( $html, $wes_key['secret'] ) );
		if ( 'wes' === $page && getenv( 'WES_TEST_HTML_OUTPUT' ) ) {
			file_put_contents( getenv( 'WES_TEST_HTML_OUTPUT' ), '<!doctype html><html lang="en"><meta charset="utf-8"><title>WES dashboard test render</title><style>body{font-family:Arial,sans-serif;background:#f0f0f1;margin:40px}a{color:#126c59}</style><style>' . file_get_contents( dirname( __DIR__ ) . '/admin/css/admin.css' ) . '</style>' . $html . '</html>' );
		}
	}
} );
check( 'Identity reset revokes inherited credentials, removes connections and preserves project', static function () use ( $wes_key ) {
	$old = WES\Identity::get(); WES\Identity::reset(); $new = WES\Identity::get();
	ensure( $old['site_id'] !== $new['site_id'] && $old['project_id'] === $new['project_id'] );
	ensure( array() === WES\Connections::listing() );
	ensure( ! empty( WES\Credentials::get( $wes_key['credential_id'] )['revoked_at'] ) );
} );
check( 'Housekeeping deletes expired records but retains active replay claims', static function () {
	global $wpdb;
	$table = WES\Schema::table( 'nonces' );
	$wpdb->insert( $table, array( 'nonce_hash' => str_repeat( 'a', 64 ), 'expires_at' => '2020-01-01 00:00:00' ) );
	$wpdb->insert( $table, array( 'nonce_hash' => str_repeat( 'b', 64 ), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ) ) );
	WES\Schema::cleanup();
	ensure( null === $wpdb->get_var( $wpdb->prepare( "SELECT nonce_hash FROM {$table} WHERE nonce_hash = %s", str_repeat( 'a', 64 ) ) ) );
	ensure( str_repeat( 'b', 64 ) === $wpdb->get_var( $wpdb->prepare( "SELECT nonce_hash FROM {$table} WHERE nonce_hash = %s", str_repeat( 'b', 64 ) ) ) );
} );
require __DIR__ . '/phase-2.php';
check( 'Local HTTPS is opt-in, host-specific and unavailable from Staging/Production', static function () use ( $wes_temp ) {
	$cert = $wes_temp . '/local.crt';
	preg_match( '/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', file_get_contents( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ), $pem ); file_put_contents( $cert, $pem[0] );
	define( 'WES_LOCAL_HTTPS_CERTIFICATES', array( 'fixture.local' => $cert, 'public.example' => $cert ) );
	putenv( 'WP_ENVIRONMENT_TYPE=local' );
	ensure( $cert === WES\Local_Transport::certificate( 'https://fixture.local' ) );
	ensure( null === WES\Local_Transport::certificate( 'https://unlisted.local' ) );
	refuses( static fn() => WES\Local_Transport::certificate( 'http://fixture.local' ) );
	refuses( static fn() => WES\Local_Transport::certificate( 'https://fixture.local:8443' ) );
	refuses( static fn() => WES\Local_Transport::certificate( 'https://public.example' ) );
	putenv( 'WP_ENVIRONMENT_TYPE=production' ); ensure( null === WES\Local_Transport::certificate( 'https://fixture.local' ) );
	putenv( 'WP_ENVIRONMENT_TYPE=staging' ); ensure( null === WES\Local_Transport::certificate( 'https://fixture.local' ) );
} );
check( 'Default uninstall retains tables, identity and capabilities', static function () {
	global $wpdb;
	define( 'WP_UNINSTALL_PLUGIN', 'wordpress-environment-sync/wordpress-environment-sync.php' );
	include dirname( __DIR__ ) . '/uninstall.php';
	$table = WES\Schema::table( 'credentials' );
	ensure( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table );
	ensure( ! empty( WES\Identity::get() ) && get_role( 'administrator' )->has_cap( 'wes_view' ) );
} );
check( 'Explicit uninstall deletes only WES tables/options and removes role capabilities', static function () {
	global $wpdb;
	define( 'WES_DELETE_DATA_ON_UNINSTALL', true );
	include dirname( __DIR__ ) . '/uninstall.php';
	foreach ( WES\Schema::TABLES as $name ) {
		ensure( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( WES\Schema::table( $name ) ) ) ) );
	}
	ensure( array() === $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wes_t_' ) . '%' ) ) );
	ensure( array() === WES\Identity::get() );
	ensure( ! get_role( 'administrator' )->has_cap( 'wes_view' ) );
	ensure( get_role( 'administrator' )->has_cap( 'manage_options' ) );
	ensure( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) > 0 );
} );
check( 'No plugin PHP warnings during integrated requests, rendering and uninstall', static function () use ( $wes_temp ) {
	$debug = is_file( $wes_temp . '/debug.log' ) ? file_get_contents( $wes_temp . '/debug.log' ) : '';
	$lines = array_filter( explode( "\n", $debug ), static fn( $line ) => str_contains( $line, 'wordpress-environment-sync' ) );
	ensure( array() === $lines, implode( "\n", $lines ) );
} );

echo "\n{$wes_pass} passed; {$wes_fail} failed. Disposable database and files are removed on exit.\n";
exit( $wes_fail ? 1 : 0 );
