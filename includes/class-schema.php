<?php
/** Database migrations and bounded housekeeping. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Schema {
	public const VERSION = '2';
	public const TABLES  = array( 'environments', 'credentials', 'nonces', 'rate_limits', 'deployment_logs', 'db_jobs', 'db_chunks', 'db_backups', 'db_locks' );

	public static function table( string $name ): string {
		global $wpdb;
		if ( ! in_array( $name, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown WES table.' );
		}
		return $wpdb->prefix . 'wes_' . $name;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$schemas = array(
			'db_jobs' => "id varchar(40) NOT NULL,
				kind varchar(12) NOT NULL,
				state varchar(32) NOT NULL,
				owner_id bigint(20) unsigned NOT NULL,
				owner_key varchar(40) NOT NULL DEFAULT '',
				data longtext NOT NULL,
				error varchar(300) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY owner_id (owner_id),
				KEY state (state)",
			'db_chunks' => "job_id varchar(40) NOT NULL,
				table_no int(10) unsigned NOT NULL,
				sequence_no int(10) unsigned NOT NULL,
				checksum char(64) NOT NULL,
				payload longtext NOT NULL,
				PRIMARY KEY  (job_id,table_no,sequence_no)",
			'db_backups' => "id varchar(40) NOT NULL,
				job_id varchar(40) NOT NULL,
				owner_id bigint(20) unsigned NOT NULL,
				state varchar(20) NOT NULL,
				data longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY job_id (job_id)",
			'db_locks' => "resource varchar(64) NOT NULL,
				job_id varchar(40) NOT NULL,
				heartbeat datetime NOT NULL,
				PRIMARY KEY  (resource)",
			'environments' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(120) NOT NULL,
				url varchar(512) NOT NULL,
				site_id varchar(40) NOT NULL,
				project_id varchar(40) NOT NULL,
				environment varchar(12) NOT NULL,
				credential_id varchar(40) NOT NULL,
				secret longtext NOT NULL,
				created_by bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'untested',
				last_checked datetime DEFAULT NULL,
				snapshot longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY peer_owner (site_id,created_by)",
			'credentials' => "id varchar(40) NOT NULL,
				label varchar(120) NOT NULL,
				secret longtext NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				peer_site_id varchar(40) NOT NULL,
				peer_environment varchar(12) NOT NULL,
				project_id varchar(40) NOT NULL,
				scopes varchar(100) NOT NULL,
				expires_at datetime NOT NULL,
				revoked_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id)",
			'nonces' => "nonce_hash char(64) NOT NULL,
				expires_at datetime NOT NULL,
				PRIMARY KEY  (nonce_hash),
				KEY expires_at (expires_at)",
			'rate_limits' => "bucket_hash char(64) NOT NULL,
				hits int(10) unsigned NOT NULL DEFAULT 1,
				expires_at datetime NOT NULL,
				PRIMARY KEY  (bucket_hash),
				KEY expires_at (expires_at)",
			'deployment_logs' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				operation_id varchar(48) NOT NULL,
				event varchar(64) NOT NULL,
				level varchar(12) NOT NULL,
				actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
				context longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY operation_id (operation_id),
				KEY created_at (created_at)",
		);
		foreach ( $schemas as $name => $definition ) {
			$table = self::table( $name );
			dbDelta( "CREATE TABLE {$table} (\n{$definition}\n) ENGINE=InnoDB {$collate};" );
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // Trusted identifier from the fixed table allowlist.
			preg_match_all( '/^\s*([a-z_]+) (?:bigint|varchar|longtext|datetime|char|int)\b/m', $definition, $matches );
			if ( array_diff( $matches[1], $columns ) ) {
				throw new \RuntimeException( 'WES database migration failed. Check database CREATE and ALTER permissions.' );
			}
		}
		update_option( 'wes_schema_version', self::VERSION, false );
	}

	public static function cleanup(): void {
		global $wpdb;
		Db_Store::cleanup();
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'nonces', 'rate_limits' ) as $name ) {
			$table = self::table( $name );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %s LIMIT 5000", $now ) );
		}
		$days  = Policy::settings()['log_retention_days'];
		$table = self::table( 'deployment_logs' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 1000", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}
}
