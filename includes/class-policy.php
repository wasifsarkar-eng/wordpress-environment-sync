<?php
/** Route rules apply on the server, independent of the UI. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Policy {
	public const ROUTES = array( 'local:staging', 'local:production', 'staging:local', 'staging:production', 'production:local', 'production:staging' );
	public const DEFAULT_ROUTES = array( 'local:staging', 'staging:local', 'staging:production', 'production:local', 'production:staging' );

	public static function settings(): array {
		$raw = get_option( 'wes_settings', array() );
		return array(
			'routes' => array_values( array_intersect( self::ROUTES, is_array( $raw['routes'] ?? null ) ? $raw['routes'] : self::DEFAULT_ROUTES ) ),
			'log_retention_days' => max( 7, min( 365, (int) ( $raw['log_retention_days'] ?? 90 ) ) ),
		);
	}

	public static function save( array $routes, int $days ): void {
		Permissions::require( 'wes_manage_settings' );
		if ( array_diff( $routes, self::ROUTES ) || $days < 7 || $days > 365 ) {
			throw new \InvalidArgumentException( 'Choose valid routes and a log retention between 7 and 365 days.' );
		}
		Logger::record( 'settings_changed' );
		update_option( 'wes_settings', array( 'routes' => array_values( array_unique( $routes ) ), 'log_retention_days' => $days ), false );
	}

	public static function authorize_route( string $source, string $destination, string $project, string $confirmation = '' ): void {
		Identity::assert_ready();
		if ( ! hash_equals( Identity::get()['project_id'], $project ) ) {
			throw new \RuntimeException( 'Project mismatch. Operation blocked.' );
		}
		if ( ! in_array( $source . ':' . $destination, self::settings()['routes'], true ) ) {
			throw new \RuntimeException( 'This environment route is disabled.' );
		}
		if ( 'production' === $destination ) {
			Permissions::require( 'wes_push_production' );
			if ( 'DEPLOY PRODUCTION' !== $confirmation ) {
				throw new \RuntimeException( 'Production requires the exact typed confirmation.' );
			}
		} else {
			Permissions::require( 'local' === $destination ? 'wes_pull' : 'wes_push_staging' );
		}
	}
}
