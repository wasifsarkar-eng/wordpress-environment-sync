<?php
/** Explicit capability installation and enforcement. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Permissions {
	public const CAPS = array( 'wes_view', 'wes_pull', 'wes_push_staging', 'wes_push_production', 'wes_manage_connections', 'wes_manage_settings', 'wes_rollback', 'wes_rollback_production' );

	public static function install(): void {
		$developer = array_fill_keys( array( 'read', 'wes_view', 'wes_pull', 'wes_push_staging' ), true );
		add_role( 'wes_developer', __( 'Environment Developer', 'wordpress-environment-sync' ), $developer );
		add_role( 'wes_lead_developer', __( 'Environment Lead Developer', 'wordpress-environment-sync' ), array_merge( array( 'read' => true ), array_fill_keys( self::CAPS, true ) ) );
		$admin = get_role( 'administrator' );
		if ( $admin && ! get_option( 'wes_capabilities_installed' ) ) {
			foreach ( self::CAPS as $capability ) {
				$admin->add_cap( $capability );
			}
			add_option( 'wes_capabilities_installed', 1, '', false );
		}
		wp_get_current_user()->get_role_caps();
	}

	public static function require( string $capability ): void {
		if ( ! current_user_can( $capability ) ) {
			throw new \RuntimeException( 'You do not have permission for this operation.' );
		}
	}

	public static function local_rest( \WP_REST_Request $request, string $capability ) {
		if ( ! is_user_logged_in() || ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) || ! current_user_can( $capability ) ) {
			return new \WP_Error( 'wes_forbidden', 'A signed-in user, valid REST nonce, and the required capability are necessary.', array( 'status' => 403 ) );
		}
		return true;
	}
}
