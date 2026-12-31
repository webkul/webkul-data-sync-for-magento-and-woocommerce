<?php
/**
 * Local imported-product list.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Sync\Object_Map;

/** Read connector-owned product links without contacting Magento. */
final class Imported_Products_Controller {
	/** Register a bounded, authenticated listing. */
	public function register_routes() {
		register_rest_route(
			'wkmc/v1',
			'/products/imported',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'read' ),
				'permission_callback' => array( $this, 'permissions' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100000,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
					'search'   => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
					'status'   => array(
						'type'    => 'string',
						'enum'    => array( '', 'imported', 'unknown' ),
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Require store management, product access and a nonce.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions( $request ) {
		$allowed = ( new Accounts_Controller() )->permissions( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return current_user_can( 'edit_products' ) && current_user_can( 'edit_others_products' ) && current_user_can( 'read_private_products' ) ? true : new \WP_Error( 'wkmc_products_forbidden', __( 'You do not have permission to view imported products.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
	}

	/**
	 * List current-store products with no remote requests or product mutations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( $request ) {
		$account = ( new Account_Repository() )->get();
		$data    = ( new Object_Map() )->imported_products( is_array( $account ) ? $account : array(), $request['page'], $request['per_page'], sanitize_text_field( $request['search'] ), $request['status'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
