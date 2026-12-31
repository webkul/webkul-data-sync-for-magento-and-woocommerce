<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

/** Authenticated admin REST endpoints for one connection. */
final class Accounts_Controller {
	/** Register REST route schemas and callbacks. */
	public function register_routes() {
		$permissions = array( $this, 'permissions' );
		$revision    = array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => 64,
		);
		register_rest_route(
			'wkmc/v1',
			'/connection',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $permissions,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => $permissions,
					'args'                => array(
						'revision'    => $revision,
						'base_url'    => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 2048,
						),
						'store_code'  => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 32,
						),
						'credentials' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array_fill_keys(
								array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ),
								array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => 512,
								)
							),
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'disconnect' ),
					'permission_callback' => $permissions,
					'args'                => array( 'revision' => $revision ),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/connection/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'verify' ),
				'permission_callback' => $permissions,
				'args'                => array( 'revision' => $revision ),
			)
		);
	}

	/**
	 * Require both store-management capability and the admin REST nonce.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions( $request ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new \WP_Error( 'wkmc_forbidden', __( 'You are not authorized to manage this connection. Reload the page and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Return a non-cacheable, redacted snapshot.
	 *
	 * @return \WP_REST_Response
	 */
	public function read() {
		$response = new \WP_REST_Response( ( new Account_Repository() )->get_public() );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Save a draft or a complete credential replacement.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function save( $request ) {
		$ready = Schema_Upgrader::upgrade();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$input = array(
			'base_url'   => $request['base_url'],
			'store_code' => $request['store_code'],
			'revision'   => $request['revision'],
		);
		if ( $request->has_param( 'credentials' ) ) {
			$input['credentials'] = $request['credentials'];
		}
		return ( new Account_Repository() )->save( $input );
	}

	/**
	 * Test the saved connection, never unsaved browser credentials.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function verify( $request ) {
		return ( new Account_Repository() )->verify( $request['revision'] );
	}

	/**
	 * Disconnect without deleting imported store data.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function disconnect( $request ) {
		return ( new Account_Repository() )->disconnect( $request['revision'] );
	}
}
