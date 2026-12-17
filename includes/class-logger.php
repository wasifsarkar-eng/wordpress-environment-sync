<?php
/** Structured, append-only through application APIs, secret-free audit events. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Logger {
	public const EVENTS = array( 'plugin_activated', 'project_changed', 'identity_reset', 'settings_changed', 'credential_created', 'credential_revoked', 'connection_saved', 'connection_removed', 'connection_tested', 'connection_failed', 'remote_authenticated', 'database_started', 'database_complete' );

	public static function operation_id(): string {
		return 'wes_' . gmdate( 'Ymd' ) . '_' . bin2hex( random_bytes( 12 ) );
	}

	public static function record( string $event, array $context = array(), string $operation = '', ?int $actor = null ): void {
		global $wpdb;
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown audit event.' );
		}
		$safe = array();
		foreach ( array( 'connection_id', 'subject_user_id' ) as $key ) {
			if ( isset( $context[ $key ] ) ) {
				$safe[ $key ] = absint( $context[ $key ] );
			}
		}
		foreach ( array( 'credential_id' => '/^key_[a-f0-9]{32}$/D', 'peer_site_id' => '/^site_[a-f0-9]{32}$/D', 'job_id' => '/^db_[a-f0-9]{32}$/D' ) as $key => $pattern ) {
			if ( isset( $context[ $key ] ) && is_string( $context[ $key ] ) && preg_match( $pattern, $context[ $key ] ) ) {
				$safe[ $key ] = $context[ $key ];
			}
		}
		if ( isset( $context['result'] ) && in_array( $context['result'], array( 'connected', 'failed', 'revoked', 'saved' ), true ) ) {
			$safe['result'] = $context['result'];
		}
		if ( $operation && ! preg_match( '/^wes_[0-9]{8}_[a-f0-9]{24}$/D', $operation ) ) {
			throw new \InvalidArgumentException( 'Invalid operation identifier.' );
		}
		$ok = $wpdb->insert( Schema::table( 'deployment_logs' ), array(
			'operation_id' => $operation ?: self::operation_id(), 'event' => $event,
			'level' => 'connection_failed' === $event ? 'warning' : 'info',
			'actor_id' => $actor ?? get_current_user_id(), 'context' => wp_json_encode( $safe ), 'created_at' => gmdate( 'Y-m-d H:i:s' ),
		), array( '%s', '%s', '%s', '%d', '%s', '%s' ) );
		if ( false === $ok ) {
			throw new \RuntimeException( 'The audit log could not be written. Operation refused.' );
		}
	}

	public static function recent( int $page = 1, int $limit = 30 ): array {
		Permissions::require( 'wes_manage_settings' );
		global $wpdb;
		$table = Schema::table( 'deployment_logs' );
		$limit = max( 1, min( 100, $limit ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, operation_id, event, level, actor_id, context, created_at FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, ( max( 1, min( 10000, $page ) ) - 1 ) * $limit ), ARRAY_A ) ?: array();
	}
}
