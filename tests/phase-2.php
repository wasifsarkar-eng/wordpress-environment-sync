<?php
/** Runs inside the isolated WordPress/MySQL harness in run.php. */
defined( 'WES_TEST_MAINTENANCE_DIR' ) || exit;

function database_job( string $id ): array {
	for ( $step = 0; $step < 2000; ++$step ) {
		$job = WES\Db_Store::get( $id );
		if ( in_array( $job['state'], array_merge( WES\Db_Store::TERMINAL, array( 'recovery_required', 'awaiting_confirmation' ) ), true ) ) {
			if ( in_array( $job['state'], array( 'failed', 'recovery_required' ), true ) ) { throw new RuntimeException( $job['error'] ); }
			return $job;
		}
		WES\Db_Worker::run( $id, 0.01 );
	}
	throw new RuntimeException( 'Job exceeded bounded test steps.' );
}
function fixture_identity( string $environment, string $url, string $site ): void {
	$identity = WES\Identity::get(); $identity['site_id'] = $site; $identity['url'] = $url;
	update_option( 'siteurl', $url ); update_option( 'home', $url ); update_option( 'wes_identity', $identity, false ); putenv( 'WP_ENVIRONMENT_TYPE=' . $environment );
}
check( 'Serialized arrays, object properties and nested values keep byte lengths', static function () {
	$original = array( 'url' => 'https://source.example/é', 'nested' => serialize( array( 'url' => 'https://source.example/a' ) ) );
	$rewritten = WES\Search_Replace::value( serialize( $original ), array( 'https://source.example' => 'http://local.test' ) );
	$value = unserialize( $rewritten, array( 'allowed_classes' => false ) );
	ensure( $value['url'] === 'http://local.test/é' );
	ensure( unserialize( $value['nested'], array( 'allowed_classes' => false ) )['url'] === 'http://local.test/a' );
	$object = new stdClass(); $object->url = 'https://source.example/object';
	$result = WES\Search_Replace::value( serialize( $object ), array( 'https://source.example' => 'http://local.test' ) );
	ensure( str_contains( $result, 'http://local.test/object' ) && str_starts_with( $result, 'O:8:"stdClass"' ) );
} );
check( 'Serialized references and JSON escaped URLs survive replacement', static function () {
	$value = 'https://source.example/ref'; $data = array( &$value, &$value );
	$rewritten = WES\Search_Replace::value( serialize( $data ), array( 'https://source.example' => 'http://local.test' ) );
	$decoded = unserialize( $rewritten, array( 'allowed_classes' => false ) ); $decoded[0] = 'changed'; ensure( 'changed' === $decoded[1] );
	$json = wp_json_encode( array( 'url' => 'https://source.example/a', 'count' => 123 ) );
	ensure( json_decode( WES\Search_Replace::value( $json, array( 'https://source.example' => 'http://local.test' ) ), true )['url'] === 'http://local.test/a' );
} );
check( 'Malformed serialization and custom serializers fail closed', static function () {
	refuses( static fn() => WES\Search_Replace::value( 's:20:"short";', array() ) );
	refuses( static fn() => WES\Search_Replace::value( 'C:4:"Evil":0:{}', array() ) );
	ensure( WES\Search_Replace::prefix_key( 'src_capabilities', 'src_', 'dst_' ) === 'dst_capabilities' );
	ensure( WES\Search_Replace::prefix_key( 'third_party', 'src_', 'dst_' ) === 'third_party' );
} );
check( 'Users, internal tables, foreign keys, and unsafe identifiers are refused', static function () {
	foreach ( array( 'users', 'usermeta', 'USERS', 'Options', 'wes_identity', '../options', 'options;DROP' ) as $table ) { refuses( static fn() => WES\Database::table( $table ) ); }
} );

$source_site = 'site_' . str_repeat( '1', 32 ); $target_site = 'site_' . str_repeat( '2', 32 );
fixture_identity( 'local', 'https://source.example', $source_site );
$fixture = $wpdb->prefix . 'migration_fixture';
WES\Database::query( 'CREATE TABLE ' . WES\Database::quote( $fixture ) . ' (id bigint unsigned NOT NULL, value longtext, binary_value blob, PRIMARY KEY(id)) ENGINE=InnoDB' );
for ( $i = 1; $i <= 125; ++$i ) { WES\Database::insert( $fixture, array( 'id' => (string) $i, 'value' => serialize( array( 'url' => 'https://source.example/item/' . $i ) ), 'binary_value' => $i % 2 ? "binary\0\xff" : null ) ); }
$actor_source = WES\Db_Store::actor(); $export_id = WES\Db_Store::id(); $export = null;
check( 'Exports span bounded encrypted pages and complete a source verification pass', static function () use ( $actor_source, $export_id, &$export ) {
	WES\Db_Export::create( $actor_source, 'selected', array( 'migration_fixture' ), $export_id );
	$export = database_job( $export_id );
	ensure( 125 === $export['data']['manifest']['tables'][0]['rows'] ); ensure( 3 === $export['data']['manifest']['tables'][0]['pages'] );
	global $wpdb; $table = WES\Schema::table( 'db_chunks' );
	$payload = $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$table} WHERE job_id=%s LIMIT 1", $export_id ) );
	ensure( str_starts_with( $payload, 'v1.' ) && ! str_contains( $payload, 'source.example' ) );
} );
if ( $export ) {
	$manifest = $export['data']['manifest']; $chunks = array();
	for ( $i = 0; $i < $manifest['tables'][0]['pages']; ++$i ) { $chunks[] = WES\Db_Export::chunk( $actor_source, $export_id, 0, $i ); }
	fixture_identity( 'staging', 'https://target.example', $target_site );
	WES\Database::query( 'DELETE FROM ' . WES\Database::quote( $fixture ) );
	WES\Database::insert( $fixture, array( 'id' => '999', 'value' => 'destination before import', 'binary_value' => null ) );
	$actor_target = WES\Db_Store::actor(); $import_id = WES\Db_Store::id(); $plan = WES\Db_Import::plan( $actor_target, $manifest );
	check( 'Destination plans map source URLs and require exact confirmation', static function () use ( $actor_target, $manifest, $plan ) {
		ensure( $plan['urls']['https://source.example'] === 'https://target.example' );
		refuses( static fn() => WES\Db_Import::create( $actor_target, $manifest, $plan['hash'], 'yes', true, WES\Db_Store::id() ) );
		refuses( static fn() => WES\Db_Import::create( $actor_target, $manifest, $plan['hash'], 'IMPORT DATABASE', false, WES\Db_Store::id() ) );
	} );
	check( 'Destination lock prevents a second developer or job from starting', static function () use ( $actor_target, $manifest, $plan, $import_id ) {
		WES\Db_Import::create( $actor_target, $manifest, $plan['hash'], 'IMPORT DATABASE', true, $import_id );
		refuses( static fn() => WES\Db_Import::create( $actor_target, $manifest, $plan['hash'], 'IMPORT DATABASE', true, WES\Db_Store::id() ) );
	} );
	check( 'Staged chunks are idempotent and do not change live data', static function () use ( $actor_target, $import_id, $chunks, $fixture ) {
		global $wpdb;
		refuses( static fn() => WES\Db_Import::receive( $actor_target, $import_id, 0, 0, $chunks[0]['payload'] . ' ', $chunks[0]['checksum'] ) );
		refuses( static fn() => WES\Db_Import::receive( $actor_target, $import_id, 0, 1, $chunks[1]['payload'], $chunks[1]['checksum'] ) );
		foreach ( $chunks as $index => $chunk ) { WES\Db_Import::receive( $actor_target, $import_id, 0, $index, $chunk['payload'], $chunk['checksum'] ); }
		WES\Db_Import::receive( $actor_target, $import_id, 0, 0, $chunks[0]['payload'], $chunks[0]['checksum'] );
		ensure( 'destination before import' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=999' ) );
	} );
	check( 'Verified backup precedes atomic cutover; binary/null and URLs survive', static function () use ( $actor_target, $import_id, $fixture ) {
		WES\Db_Import::finish( $actor_target, $import_id ); $job = database_job( $import_id );
		global $wpdb;
		ensure( 'complete' === $job['state'] );
		$row = $wpdb->get_row( 'SELECT * FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=1', ARRAY_A );
		ensure( unserialize( $row['value'], array( 'allowed_classes' => false ) )['url'] === 'https://target.example/item/1' );
		ensure( "binary\0\xff" === $row['binary_value'] );
		ensure( null === $wpdb->get_var( 'SELECT binary_value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=2' ) );
		ensure( WES\Database::exists( $job['data']['map'][0]['previous'] ) );
		ensure( ! is_file( WES_TEST_MAINTENANCE_DIR . '/.maintenance' ) );
	} );
	check( 'Rollback restores the prior table and retains a new restore point', static function () use ( $import_id, $fixture ) {
		$restore = WES\Db_Restore::create( $import_id, 'RESTORE DATABASE' );
		$job = database_job( $restore['id'] );
		global $wpdb;
		ensure( 'destination before import' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=999' ) );
		ensure( WES\Database::exists( $job['data']['map'][0]['previous'] ) );
	} );
}
check( 'Production destination refuses database planning and restore', static function () use ( $export_id ) {
	putenv( 'WP_ENVIRONMENT_TYPE=production' );
	$manifest = WES\Db_Store::get( $export_id )['data']['manifest'];
	refuses( static fn() => WES\Db_Import::plan( WES\Db_Store::actor(), $manifest ) );
	refuses( static fn() => WES\Db_Restore::create( $export_id, 'RESTORE DATABASE' ) );
	putenv( 'WP_ENVIRONMENT_TYPE=staging' );
} );
check( 'Secret-like options and WES/access options never become transferable', static function () {
	update_option( 'wes_database_settings', array( 'allowed_options' => array( 'blogname', 'wp_mail_smtp', 'api_key', 'active_plugins', 'siteurl', 'wes_identity', 'custom_builder' ), 'protected_options' => array( 'custom_builder' ) ), false );
	ensure( WES\Database::option_allowed( 'blogname' ) );
	foreach ( array( 'wp_mail_smtp','api_key','active_plugins','siteurl','wes_identity','custom_builder' ) as $key ) { ensure( ! WES\Database::option_allowed( $key ) ); }
	delete_option( 'wes_database_settings' );
} );

function import_fixture( array $manifest, array $chunks ): string {
	$actor = WES\Db_Store::actor(); $id = WES\Db_Store::id(); $plan = WES\Db_Import::plan( $actor, $manifest );
	WES\Db_Import::create( $actor, $manifest, $plan['hash'], 'IMPORT DATABASE', true, $id );
	foreach ( $chunks as $index => $chunk ) { WES\Db_Import::receive( $actor, $id, 0, $index, $chunk['payload'], $chunk['checksum'] ); }
	WES\Db_Import::finish( $actor, $id );
	return $id;
}
function import_until( string $id, string $state ): array {
	for ( $i = 0; $i < 200; ++$i ) {
		$job = WES\Db_Store::get( $id );
		if ( $state === $job['state'] ) { return $job; }
		WES\Db_Import::step( $job );
	}
	throw new RuntimeException( 'Expected import checkpoint was not reached.' );
}
if ( $export ) {
	check( 'Restart after atomic RENAME recognizes the committed cutover checkpoint', static function () use ( $manifest, $chunks, $fixture ) {
		$id = import_fixture( $manifest, $chunks ); $job = import_until( $id, 'cutover' );
		$pairs = array();
		foreach ( $job['data']['map'] as $entry ) { $pairs[] = WES\Database::quote( $entry['live'] ) . ' TO ' . WES\Database::quote( $entry['previous'] ); $pairs[] = WES\Database::quote( $entry['stage'] ) . ' TO ' . WES\Database::quote( $entry['live'] ); }
		WES\Database::query( 'RENAME TABLE ' . implode( ',', $pairs ) );
		// Simulate process death after RENAME but before the validating checkpoint.
		ensure( 'cutover' === WES\Db_Store::get( $id )['state'] ); ensure( 'complete' === database_job( $id )['state'] );
		global $wpdb; ensure( '125' === $wpdb->get_var( 'SELECT COUNT(*) FROM ' . WES\Database::quote( $fixture ) ) );
	} );
	check( 'Post-cutover validation failure atomically restores the preceding tables', static function () use ( $manifest, $chunks, $fixture ) {
		global $wpdb;
		WES\Database::query( 'DELETE FROM ' . WES\Database::quote( $fixture ) ); WES\Database::insert( $fixture, array( 'id' => '999', 'value' => 'recovery baseline', 'binary_value' => null ) );
		$id = import_fixture( $manifest, $chunks ); $job = import_until( $id, 'validating' );
		$job['data']['manifest_target_home'] = 'https://incorrect.invalid'; WES\Db_Store::save( $job );
		WES\Db_Worker::run( $id ); $failed = WES\Db_Store::get( $id );
		ensure( 'failed' === $failed['state'] && str_contains( $failed['error'], 'restored automatically' ) );
		ensure( 'recovery baseline' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=999' ) );
		ensure( WES\Database::exists( $job['data']['map'][0]['failed'] ) );
	} );
	check( 'Expired maintenance after cutover needs explicit recovery and retains displaced data', static function () use ( $manifest, $chunks, $fixture ) {
		$id = import_fixture( $manifest, $chunks ); import_until( $id, 'validating' );
		$file = WES_TEST_MAINTENANCE_DIR . '/.maintenance'; $contents = file_get_contents( $file );
		file_put_contents( $file, preg_replace( '/\$upgrading = [0-9]+;/', '\$upgrading = 1;', $contents ) );
		WES\Db_Worker::run( $id ); ensure( 'recovery_required' === WES\Db_Store::get( $id )['state'] );
		refuses( static fn() => WES\Db_Worker::recover( $id, 'RECOVER DATABASE', false ) );
		WES\Db_Worker::recover( $id, 'RECOVER DATABASE', true );
		ensure( 'failed' === WES\Db_Store::get( $id )['state'] && ! is_file( $file ) );
		global $wpdb; ensure( 'recovery baseline' === $wpdb->get_var( 'SELECT value FROM ' . WES\Database::quote( $fixture ) . ' WHERE id=999' ) );
	} );
	check( 'Extension hook errors cannot undo a completed database import', static function () use ( $manifest, $chunks ) {
		$hook = static function () { throw new RuntimeException( 'Fixture extension failure.' ); };
		add_action( 'wes_after_database_import', $hook );
		try {
			$id = import_fixture( $manifest, $chunks ); $job = database_job( $id );
			ensure( 'complete' === $job['state'] && str_contains( $job['error'], 'extension hook' ) );
		} finally { remove_action( 'wes_after_database_import', $hook ); }
	} );
	check( 'Changing the destination to Production blocks worker reversal until explicit recovery', static function () use ( $manifest, $chunks, $fixture ) {
		$id = import_fixture( $manifest, $chunks ); $job = import_until( $id, 'validating' );
		putenv( 'WP_ENVIRONMENT_TYPE=production' );
		try {
			WES\Db_Worker::run( $id ); ensure( 'recovery_required' === WES\Db_Store::get( $id )['state'] );
			ensure( WES\Database::exists( $job['data']['map'][0]['previous'] ) );
			refuses( static fn() => WES\Db_Worker::recover( $id, 'RECOVER DATABASE', true ) );
		} finally { putenv( 'WP_ENVIRONMENT_TYPE=staging' ); }
		WES\Db_Worker::recover( $id, 'RECOVER DATABASE', true ); ensure( 'failed' === WES\Db_Store::get( $id )['state'] );
	} );
}
check( 'Malformed job IDs cannot create jobs or orphan a destination lock', static function () {
	foreach ( array( 'bad', 'db_' . str_repeat( 'a', 100 ) ) as $id ) {
		refuses( static fn() => WES\Db_Store::reserve( $id ) );
		refuses( static fn() => WES\Db_Store::create( $id, 'export', 'exporting', WES\Db_Store::actor(), array() ) );
	}
	global $wpdb; $table = WES\Schema::table( 'db_locks' ); ensure( '0' === $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
} );
check( 'Source changes during verification fail the export', static function () use ( $fixture ) {
	$id = WES\Db_Store::id(); WES\Db_Export::create( WES\Db_Store::actor(), 'selected', array( 'migration_fixture' ), $id );
	for ( $i = 0; $i < 20; ++$i ) {
		$job = WES\Db_Store::get( $id ); if ( 'verifying_export' === $job['state'] ) { break; } WES\Db_Export::step( $job );
	}
	global $wpdb; $wpdb->update( $fixture, array( 'value' => 'source changed' ), array( 'id' => 1 ) );
	for ( $i = 0; $i < 20 && 'failed' !== WES\Db_Store::get( $id )['state']; ++$i ) { WES\Db_Worker::run( $id, 0.01 ); }
	ensure( 'failed' === WES\Db_Store::get( $id )['state'] );
} );
check( 'Foreign keys, generated columns and missing primary keys are refused', static function () use ( $fixture ) {
	global $wpdb; $q = WES\Database::quote( $wpdb->prefix . 'fk_fixture' );
	WES\Database::query( "CREATE TABLE {$q} (id bigint unsigned NOT NULL PRIMARY KEY, parent bigint unsigned, FOREIGN KEY(parent) REFERENCES " . WES\Database::quote( $fixture ) . '(id)) ENGINE=InnoDB' );
	refuses( static fn() => WES\Database::describe( $fixture ) ); refuses( static fn() => WES\Database::describe( $wpdb->prefix . 'fk_fixture' ) ); WES\Database::query( "DROP TABLE {$q}" );
	WES\Database::query( "CREATE TABLE {$q} (id bigint PRIMARY KEY, computed_value bigint GENERATED ALWAYS AS (id+1) STORED) ENGINE=InnoDB" );
	refuses( static fn() => WES\Database::describe( $wpdb->prefix . 'fk_fixture' ) ); WES\Database::query( "DROP TABLE {$q}" );
	WES\Database::query( "CREATE TABLE {$q} (id bigint) ENGINE=InnoDB" );
	refuses( static fn() => WES\Database::describe( $wpdb->prefix . 'fk_fixture' ) ); WES\Database::query( "DROP TABLE {$q}" );
} );
check( 'Options import and restore preserve destination secrets, identity, accounts and runtime configuration', static function () use ( $source_site, $target_site ) {
	global $wpdb;
	fixture_identity( 'local', 'https://source.example', $source_site ); update_option( 'blogname', 'Source blog title' );
	update_option( 'site_api_key', 'source-private-value' ); update_option( 'unknown_plugin_settings', 'source-private-setting' );
	$id = WES\Db_Store::id(); $actor = WES\Db_Store::actor(); WES\Db_Export::create( $actor, 'configuration', array(), $id ); $export = database_job( $id );
	$pages = array(); for ( $i = 0; $i < $export['data']['manifest']['tables'][0]['pages']; ++$i ) { $pages[] = WES\Db_Export::chunk( $actor, $id, 0, $i ); }
	ensure( ! str_contains( wp_json_encode( $pages ), base64_encode( 'source-private-value' ) ) );
	fixture_identity( 'staging', 'https://target.example', $target_site );
	update_option( 'blogname', 'Destination blog title' ); update_option( 'site_api_key', 'destination-secret' ); update_option( 'unknown_plugin_settings', 'destination-config' );
	$roles = get_option( $wpdb->prefix . 'user_roles' ); $plugins = get_option( 'active_plugins' ); $identity = WES\Identity::get(); $password = $wpdb->get_var( "SELECT user_pass FROM {$wpdb->users} WHERE ID=1" );
	$job_id = import_fixture( $export['data']['manifest'], $pages ); database_job( $job_id );
	ensure( 'Source blog title' === get_option( 'blogname' ) ); ensure( 'destination-secret' === get_option( 'site_api_key' ) ); ensure( 'destination-config' === get_option( 'unknown_plugin_settings' ) );
	ensure( 'https://target.example' === get_option( 'siteurl' ) && 'https://target.example' === get_option( 'home' ) );
	ensure( $roles === get_option( $wpdb->prefix . 'user_roles' ) && $plugins === get_option( 'active_plugins' ) && $identity === WES\Identity::get() );
	ensure( $password === $wpdb->get_var( "SELECT user_pass FROM {$wpdb->users} WHERE ID=1" ) );
	$restore = WES\Db_Restore::create( $job_id, 'RESTORE DATABASE' ); database_job( $restore['id'] );
	ensure( 'Destination blog title' === get_option( 'blogname' ) && $identity === WES\Identity::get() );
} );
require __DIR__ . '/database-transport.php';
check( 'Database and backup admin pages render without raw export data', static function () {
	$admin = new WES\Admin();
	foreach ( array( 'wes-database', 'wes-backups' ) as $page ) { $_GET['page'] = $page; ob_start(); $admin->render(); $html = ob_get_clean(); ensure( str_contains( $html, 'wes-app' ) && ! str_contains( $html, 'destination-secret' ) ); }
} );
check( 'Expired snapshots cannot be fetched and encrypted chunk cleanup preserves restore points', static function () use ( $export_id, $actor_source ) {
	global $wpdb; $table = WES\Schema::table( 'db_jobs' ); $chunks = WES\Schema::table( 'db_chunks' );
	$wpdb->update( $table, array( 'created_at' => '2020-01-01 00:00:00' ), array( 'id' => $export_id ) );
	refuses( static fn() => WES\Db_Export::chunk( $actor_source, $export_id, 0, 0 ) );
	WES\Schema::cleanup(); ensure( 'cancelled' === WES\Db_Store::get( $export_id )['state'] );
	ensure( '0' === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$chunks} WHERE job_id=%s", $export_id ) ) );
	$backups = WES\Db_Import::backups(); ensure( count( $backups ) > 1 );
} );
