<?php
/**
 * Authenticated background import controls and read-only progress.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Sync\Queue;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

/** All progress and controls require the same capabilities and nonce as manual imports. */
final class Import_Jobs_Controller {
	public function register_routes() {
		$permissions = array( $this, 'permissions' );
		register_rest_route( 'wkmc/v1', '/products/import-jobs', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $permissions ),
			array(
				'methods' => 'POST', 'callback' => array( $this, 'start' ), 'permission_callback' => $permissions,
				'args' => array(
					'mode' => array( 'type' => 'string', 'enum' => array( 'all', 'sku', 'id' ), 'required' => true ),
					'sku' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 191 ),
					'remote_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'identifiers' => array(
						'type' => 'array', 'minItems' => 1, 'maxItems' => 50,
						'items' => array( 'type' => array( 'string', 'integer' ) ),
					),
					'product_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'connection_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
					'mapping_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
				),
			),
		) );
		register_rest_route( 'wkmc/v1', '/products/import-jobs/(?P<id>\d+)', array(
			'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $permissions,
			'args' => array(
				'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
				'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1 ),
			),
		) );
		register_rest_route( 'wkmc/v1', '/products/import-jobs/(?P<id>\d+)/(?P<operation>stop|resume|retry|clear)', array(
			'methods' => 'POST', 'callback' => array( $this, 'control' ), 'permission_callback' => $permissions,
			'args' => array( 'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ) ),
		) );
	}

	/**
	 * Authorize before preparing storage, including polls from an already-open admin tab.
	 * REST requests do not execute admin_init, where normal admin upgrades run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions( $request ) {
		$allowed = ( new Sync_Controller() )->permissions( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		global $wpdb;
		// Return verified migration errors through REST instead of printing SQL into JSON.
		$previous = $wpdb->suppress_errors( true );
		try {
			return Schema_Upgrader::upgrade();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public function status( $request ) {
		return $this->response( ( new Queue() )->status( $request['id'] ?? 0, $request['page'] ?? 1, $request['result_filter'] ?? '' ) );
	}

	public function start( $request ) {
		$input = array();
		foreach ( array( 'mode', 'sku', 'remote_id', 'identifiers', 'product_id', 'connection_revision', 'mapping_revision' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request[ $key ];
			}
		}
		return $this->response( ( new Queue() )->start( $input ) );
	}

	public function control( $request ) {
		return $this->response( ( new Queue() )->control( $request['id'], $request['operation'] ) );
	}

	private function response( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
