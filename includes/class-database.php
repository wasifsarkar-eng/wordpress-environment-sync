<?php
/** Bounded, schema-aware database primitives; never accepts executable SQL. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Database {
	public const MAX_CELL = 524288;
	public const MAX_BATCH = 786432;
	public const CONTENT = array( 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' );
	public const OPTIONS = array( 'blogname', 'blogdescription', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'start_of_week', 'permalink_structure', 'category_base', 'tag_base', 'posts_per_page', 'posts_per_rss', 'rss_use_excerpt', 'show_on_front', 'page_on_front', 'page_for_posts' );

	public static function quote( string $identifier ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $identifier ) ) {
			throw new \RuntimeException( 'Unsupported database identifier.' );
		}
		return '`' . $identifier . '`';
	}

	public static function query( string $sql ): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$result = $wpdb->query( $sql );
			if ( false === $result ) {
				throw new \RuntimeException( 'Database operation failed. Check capacity, privileges, and schema compatibility.' );
			}
			return (int) $result;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public static function table( string $suffix ): string {
		global $wpdb;
		if ( ! preg_match( '/^[a-z0-9_]{1,40}$/D', $suffix ) || str_starts_with( $suffix, 'wes_' ) || in_array( $suffix, array( 'users', 'usermeta' ), true ) ) {
			throw new \RuntimeException( 'Users, environment state, and unrelated tables cannot be synchronized.' );
		}
		$table = $wpdb->prefix . $suffix;
		self::quote( $table );
		return $table;
	}

	public static function exists( string $table ): bool {
		global $wpdb;
		self::quote( $table );
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function assert_server(): void {
		global $wpdb;
		$version = (string) $wpdb->get_var( 'SELECT VERSION()' );
		preg_match( '/([0-9]+\.[0-9]+\.[0-9]+)/', $version, $match );
		$minimum = str_contains( $version, 'MariaDB' ) ? '10.6.1' : '8.0.0';
		if ( empty( $match[1] ) || version_compare( $match[1], $minimum, '<' ) ) {
			throw new \RuntimeException( 'Database synchronization requires MySQL 8.0+ or MariaDB 10.6.1+ for atomic table cutover.' );
		}
	}

	public static function describe( string $table ): array {
		global $wpdb;
		$q = self::quote( $table );
		$meta = $wpdb->get_row( $wpdb->prepare( 'SELECT ENGINE,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ), ARRAY_A );
		if ( ! $meta || 'InnoDB' !== $meta['ENGINE'] || 'BASE TABLE' !== $meta['TABLE_TYPE'] ) {
			throw new \RuntimeException( 'Only existing InnoDB base tables are supported.' );
		}
		$dependencies = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_NAME IS NOT NULL AND ((TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s) OR (REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = %s))', $table, $table ) );
		$triggers = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = %s', $table ) );
		if ( null === $dependencies || null === $triggers || (int) $dependencies || (int) $triggers ) {
			throw new \RuntimeException( 'Tables with foreign keys or triggers need a migration adapter and are refused.' );
		}
		$raw = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$q}", ARRAY_A );
		$columns = array();
		foreach ( $raw as $column ) {
			self::quote( $column['Field'] );
			if ( str_contains( strtoupper( $column['Extra'] ), 'GENERATED' ) ) {
				throw new \RuntimeException( 'Generated columns are not supported.' );
			}
			$columns[] = array( 'name' => $column['Field'], 'type' => $column['Type'], 'null' => $column['Null'], 'default' => $column['Default'], 'extra' => $column['Extra'], 'collation' => $column['Collation'] );
		}
		$indices = $wpdb->get_results( "SHOW INDEX FROM {$q}", ARRAY_A );
		$primary = array();
		$signature = array();
		foreach ( $indices as $index ) {
			if ( 'PRIMARY' === $index['Key_name'] ) {
				$primary[ (int) $index['Seq_in_index'] ] = $index['Column_name'];
			}
			$signature[] = array( $index['Key_name'], $index['Non_unique'], $index['Seq_in_index'], $index['Column_name'], $index['Sub_part'] );
		}
		ksort( $primary );
		if ( ! $primary || ! $columns ) {
			throw new \RuntimeException( 'A primary key is required for bounded, resumable database synchronization.' );
		}
		return array( 'columns' => $columns, 'primary' => array_values( $primary ), 'schema' => hash( 'sha256', wp_json_encode( array( $columns, $signature ) ) ) );
	}

	public static function option_allowed( string $key ): bool {
		$settings = get_option( 'wes_database_settings', array() );
		$allowed = is_array( $settings['allowed_options'] ?? null ) ? $settings['allowed_options'] : self::OPTIONS;
		$protected = is_array( $settings['protected_options'] ?? null ) ? $settings['protected_options'] : array();
		if ( preg_match( '/(?:secret|password|passwd|token|credential|api.?key|smtp|payment|stripe|paypal|oauth|salt|^wes_|^_transient|^_site_transient|user_roles|active_plugins|template|stylesheet|^cron$|^home$|^siteurl$|admin_email|session)/i', $key ) ) {
			return false;
		}
		return in_array( $key, $allowed, true ) && ! in_array( $key, $protected, true );
	}

	public static function selection( string $mode, array $selected = array() ): array {
		$tables = 'content' === $mode ? self::CONTENT : ( 'configuration' === $mode ? array( 'options' ) : $selected );
		if ( ! in_array( $mode, array( 'content', 'configuration', 'selected' ), true ) || ! $tables || count( $tables ) > 32 || array_filter( $tables, static fn( $value ) => ! is_string( $value ) ) ) {
			throw new \RuntimeException( 'Choose content, configuration, or 1–32 explicit table suffixes.' );
		}
		return array_values( array_unique( $tables ) );
	}

	public static function page( string $table, array $descriptor, array $cursor = array(), bool $options_only = false ): array {
		global $wpdb;
		$q = self::quote( $table );
		$pk = $descriptor['primary'];
		$clauses = array();
		if ( $cursor ) {
			foreach ( $pk as $i => $key ) {
				$part = array();
				for ( $j = 0; $j < $i; ++$j ) {
					$part[] = $wpdb->prepare( self::quote( $pk[ $j ] ) . ' = %s', $cursor[ $pk[ $j ] ] );
				}
				$part[] = $wpdb->prepare( self::quote( $key ) . ' > %s', $cursor[ $key ] );
				$clauses[] = '(' . implode( ' AND ', $part ) . ')';
			}
		}
		$where = $clauses ? '(' . implode( ' OR ', $clauses ) . ')' : '1=1';
		if ( $options_only ) {
			$settings = get_option( 'wes_database_settings', array() );
			$names = array_values( array_filter( $settings['allowed_options'] ?? self::OPTIONS, array( self::class, 'option_allowed' ) ) );
			$where .= $names ? ' AND option_name IN (' . implode( ',', array_map( static fn( $name ) => $wpdb->prepare( '%s', $name ), $names ) ) . ')' : ' AND 1=0';
		}
		$order = implode( ',', array_map( array( self::class, 'quote' ), $pk ) );
		$sizes = implode( '+', array_map( static fn( $column ) => 'COALESCE(OCTET_LENGTH(' . self::quote( $column['name'] ) . '),0)', $descriptor['columns'] ) );
		$keys = $wpdb->get_results( "SELECT {$order},({$sizes}) AS wes_row_bytes FROM {$q} WHERE {$where} ORDER BY {$order} LIMIT 50", ARRAY_A );
		if ( null === $keys || $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the next database batch.' );
		}
		$rows = array(); $bytes = 0; $next = $cursor;
		foreach ( $keys as $key ) {
			if ( (int) $key['wes_row_bytes'] > self::MAX_CELL ) {
				throw new \RuntimeException( 'A row exceeds 512 KB. Use a dedicated migration adapter for oversized records.' );
			}
			if ( $rows && $bytes + (int) $key['wes_row_bytes'] * 2 + 4096 > self::MAX_BATCH ) { break; }
			$match = array();
			foreach ( $pk as $column ) { $match[] = $wpdb->prepare( self::quote( $column ) . ' = %s', $key[ $column ] ); }
			$row = $wpdb->get_row( "SELECT * FROM {$q} WHERE " . implode( ' AND ', $match ), ARRAY_A );
			if ( ! $row ) { throw new \RuntimeException( 'The source changed while reading. Prepare a new export.' ); }
			$rows[] = $row;
			$bytes += strlen( wp_json_encode( self::pack( $row ) ) );
			$next = array_intersect_key( $row, array_flip( $pk ) );
		}
		return array( 'rows' => $rows, 'cursor' => $next, 'done' => empty( $keys ) );
	}

	public static function pack( array $row ): array {
		return array_map( static fn( $value ) => null === $value ? null : base64_encode( (string) $value ), $row );
	}

	public static function unpack( array $row, array $descriptor ): array {
		if ( array_keys( $row ) !== array_column( $descriptor['columns'], 'name' ) ) {
			throw new \RuntimeException( 'Chunk columns do not match the approved schema.' );
		}
		foreach ( $row as &$value ) {
			if ( null === $value ) { continue; }
			if ( ! is_string( $value ) || strlen( $value ) > self::MAX_BATCH ) { throw new \RuntimeException( 'Invalid encoded database cell.' ); }
			$value = base64_decode( $value, true );
			if ( false === $value || strlen( $value ) > self::MAX_CELL ) { throw new \RuntimeException( 'Invalid encoded database value.' ); }
		}
		unset( $value );
		return $row;
	}

	public static function digest( string $previous, array $row ): string {
		return hash( 'sha256', $previous . wp_json_encode( self::pack( $row ) ) );
	}

	public static function insert( string $table, array $row ): void {
		global $wpdb;
		$columns = implode( ',', array_map( array( self::class, 'quote' ), array_keys( $row ) ) );
		// UNHEX returns bytes as strings, preserving binary and decimal numeric input.
		$values = implode( ',', array_map( static fn( $value ) => null === $value ? 'NULL' : "UNHEX('" . bin2hex( (string) $value ) . "')", $row ) );
		self::query( 'INSERT INTO ' . self::quote( $table ) . " ({$columns}) VALUES ({$values})" );
		if ( $wpdb->get_var( 'SHOW COUNT(*) WARNINGS' ) ) {
			throw new \RuntimeException( 'Database coercion or truncation was detected; the live database was not replaced.' );
		}
	}

	public static function temporary( string $job, int $index, string $kind ): string {
		global $wpdb;
		if ( ! in_array( $kind, array( 's', 'b', 'r', 'f' ), true ) ) { throw new \RuntimeException( 'Unknown temporary table type.' ); }
		$name = $wpdb->prefix . 'wes_t_' . substr( hash( 'sha256', $job ), 0, 16 ) . '_' . $index . $kind;
		self::quote( $name );
		return $name;
	}

	public static function capacity( array $suffixes, int $incoming ): void {
		global $wpdb;
		$bytes = $incoming;
		foreach ( $suffixes as $suffix ) {
			$bytes += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(DATA_LENGTH,0)+COALESCE(INDEX_LENGTH,0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', self::table( $suffix ) ) );
		}
		$required = $bytes * 4 + 16777216;
		$directory = (string) $wpdb->get_var( 'SELECT @@datadir' );
		$available = $directory ? @disk_free_space( $directory ) : false;
		if ( defined( 'WES_DATABASE_FREE_BYTES' ) ) { $available = min( false === $available ? PHP_INT_MAX : $available, (int) WES_DATABASE_FREE_BYTES ); }
		if ( false === $available || $available < $required ) { throw new \RuntimeException( 'Database free space is insufficient or cannot be verified. For remote database hosting, configure WES_DATABASE_FREE_BYTES from the confirmed available quota.' ); }
	}
}
