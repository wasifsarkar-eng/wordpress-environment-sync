<?php
/** Separate remote and browser REST surfaces. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Rest_API {
	private Auth $auth;

	public function __construct() {
		$this->auth = new Auth();
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	public function register(): void {
		foreach ( array( 'status', 'connect', 'database' ) as $route ) {
			register_rest_route( 'wes/v1', '/' . $route, array( 'methods' => 'POST', 'callback' => array( $this->auth, 'response' ), 'permission_callback' => array( $this->auth, 'permission' ) ) );
		}
		$this->local( '/admin/status', 'GET', 'wes_view', static fn() => Identity::status() );
		$this->local( '/admin/environments', 'GET', 'wes_manage_connections', static fn() => Connections::listing() );
		$this->local( '/admin/environments/(?P<id>[1-9][0-9]{0,9})/test', 'POST', 'wes_manage_connections', static fn( $request ) => Connections::test( (int) $request['id'] ) );
		$this->local( '/admin/environments/(?P<id>[1-9][0-9]{0,9})', 'DELETE', 'wes_manage_connections', static function ( $request ) {
			Connections::remove( (int) $request['id'] );
			return array( 'disconnected' => true );
		} );
		$this->local( '/admin/logs', 'GET', 'wes_manage_settings', static fn( $request ) => Logger::recent( (int) $request->get_param( 'page' ) ) );
		$this->local( '/admin/database/jobs/(?P<id>db_[a-f0-9]{32})/step', 'POST', 'wes_view', static function ( $request ) {
			Db_Store::local_job( $request['id'] ); Db_Worker::run( $request['id'], 2.0 ); return Db_Store::summary( Db_Store::local_job( $request['id'] ) );
		} );
	}

	private function local( string $route, string $method, string $capability, callable $callback ): void {
		register_rest_route( 'wes/v1', $route, array(
			'methods' => $method,
			'permission_callback' => static fn( $request ) => Permissions::local_rest( $request, $capability ),
			'callback' => static function ( $request ) use ( $callback ) {
				try {
					return new \WP_REST_Response( $callback( $request ), 200, array( 'Cache-Control' => 'no-store, private' ) );
				} catch ( \Throwable $error ) {
					return new \WP_Error( 'wes_operation_failed', 'The operation could not be completed. Check the Environment Sync admin screen and configuration.', array( 'status' => 400 ) );
				}
			},
		) );
	}
}
