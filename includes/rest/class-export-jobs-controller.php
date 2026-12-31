<?php
/**
 * Authenticated background export controls and read-only progress.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Sync\Export_Queue;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

/** All progress and controls require the same capabilities and nonce as manual imports. */
final class Export_Jobs_Controller {
	public function register_routes() {
		$permissions = array( $this, 'permissions' );
		register_rest_route( 'wkmc/v1', '/products/export-jobs', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $permissions, 'args' => array( 'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1 ) ) ),
			array(
				'methods' => 'POST', 'callback' => array( $this, 'start' ), 'permission_callback' => $permissions,
				'args' => array(
					'mode' => array( 'type' => 'string', 'enum' => array( 'all', 'single' ), 'default' => 'all' ),
					'product_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'sku' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 191 ),
					'update_only' => array( 'type' => 'boolean' ),
					'attribute_set_id' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647 ),
					'tax_class_id' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647 ),
					'weight' => array( 'type' => 'string', 'pattern' => '^\d{1,8}(?:\.\d{1,4})?$' ),
					'price_acknowledged' => array( 'type' => 'boolean', 'required' => true ),
					'connection_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
					'mapping_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
				),
			),
		) );
		register_rest_route( 'wkmc/v1', '/products/export-jobs/(?P<id>\d+)', array(
			'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $permissions,
			'args' => array(
				'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
				'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1 ),
			),
		) );
		register_rest_route( 'wkmc/v1', '/products/export-jobs/(?P<id>\d+)/(?P<operation>stop|resume|retry|clear)', array(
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
		return $this->response( ( new Export_Queue() )->status( $request['id'] ?? 0, $request['page'] ?? 1, $request['result_filter'] ?? '' ) );
	}

	public function start( $request ) {
		$input = array();
		foreach ( array( 'mode', 'product_id', 'sku', 'update_only', 'attribute_set_id', 'tax_class_id', 'weight', 'price_acknowledged', 'connection_revision', 'mapping_revision' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request[ $key ];
			}
		}
		return $this->response( ( new Export_Queue() )->start( $input ) );
	}

	public function control( $request ) {
		return $this->response( ( new Export_Queue() )->control( $request['id'], $request['operation'] ) );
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
