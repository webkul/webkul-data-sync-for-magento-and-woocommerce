<?php
/**
 * Explicit manual product-import endpoints.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Sync\Product_Sync;
use Webkul\MagentoConnector\Sync\Product_Export;
use Webkul\MagentoConnector\Logs\Log_Repository;

/** No import is triggered by reading the screen. */
final class Sync_Controller {
	/** Register authenticated context and mutation endpoints. */
	public function register_routes() {
		register_rest_route(
			'wkmc/v1',
			'/products/import',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'context' ),
					'permission_callback' => array( $this, 'permissions' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'permissions' ),
					'args'                => array(
						'sku'                 => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 191,
							'required'  => true,
						),
						'connection_revision' => array(
							'type'      => 'string',
							'maxLength' => 64,
							'required'  => true,
						),
						'mapping_revision'    => array(
							'type'      => 'string',
							'maxLength' => 64,
							'required'  => true,
						),
						'price_acknowledged'  => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/products/imported/(?P<id>\\d+)/update',
			array(
				'methods' => 'POST',
				'callback' => array( $this, 'update_imported' ),
				'permission_callback' => array( $this, 'permissions' ),
				'args' => array(
					'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
					'sku' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'required' => true ),
					'connection_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
					'mapping_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/products/exported/(?P<id>\\d+)/update',
			array(
				'methods' => 'POST',
				'callback' => array( $this, 'update_exported' ),
				'permission_callback' => array( $this, 'permissions' ),
				'args' => array(
					'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
					'sku' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'required' => true ),
					'connection_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
					'mapping_revision' => array( 'type' => 'string', 'maxLength' => 64, 'required' => true ),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/products/export',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'export_context' ),
					'permission_callback' => array( $this, 'permissions' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'export' ),
					'permission_callback' => array( $this, 'permissions' ),
					'args'                => array(
						'product_id'          => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'sku'                 => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
							'required'  => true,
						),
						'connection_revision' => array(
							'type'      => 'string',
							'maxLength' => 64,
							'required'  => true,
						),
						'mapping_revision'    => array(
							'type'      => 'string',
							'maxLength' => 64,
							'required'  => true,
						),
						'price_acknowledged'  => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'attribute_set_id'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'tax_class_id'        => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'weight'              => array(
							'type'    => 'string',
							'pattern' => '^\\d{1,8}(?:\\.\\d{1,4})?$',
						),
					),
				),
			)
		);
	}
	/**
	 * Require store-management and product-edit permissions plus REST nonce.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions( $request ) {
		$allowed = ( new Accounts_Controller() )->permissions( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'edit_products' ) ) {
			return new \WP_Error( 'wkmc_import_forbidden', __( 'You do not have permission to import products.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
		}
		// REST may be the first request after upgrading, before admin_init runs.
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try { return \Webkul\MagentoConnector\Migration\Schema_Upgrader::upgrade(); }
		finally { $wpdb->suppress_errors( $previous ); }
	}
	/**
	 * Return safe saved context only; no remote requests.
	 *
	 * @return \WP_REST_Response
	 */
	public function context() {
		$connection = ( new Account_Repository() )->get_public();
		$settings   = ( new Settings() )->get();
		$response   = new \WP_REST_Response(
			array(
				'connection_revision' => $connection['revision'],
				'mapping_revision'    => $settings['revision'],
				'ready'               => 'connected' === $connection['status'] && ! $settings['scope_changed'] && '' !== $settings['revision'],
				'product_status'      => $settings['config']['product_status']['import'],
				'selected_fields'     => $settings['config']['profiles']['import']['selected_fields'],
				'create_new'          => $settings['config']['operations']['import']['create_new'],
				'update_existing'     => $settings['config']['operations']['import']['update_existing'],
				'currency'            => get_woocommerce_currency(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
	/**
	 * Perform the explicitly requested import.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function import( $request ) {
		$account = ( new Account_Repository() )->get_public();
		$result  = ( new Product_Sync() )->import(
			array(
				'sku'                 => $request['sku'],
				'connection_revision' => $request['connection_revision'],
				'mapping_revision'    => $request['mapping_revision'],
				'price_acknowledged'  => $request['price_acknowledged'],
			)
		);
		( new Log_Repository() )->record( $account, 'import', $result, array( 'sku' => $request['sku'] ) );
		return $result;
	}
	/**
	 * Update one confirmed imported product and match its source publication status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function update_imported( $request ) {
		$account = ( new Account_Repository() )->get_public();
		$input = array(
			'product_id' => $request['id'],
			'sku' => $request['sku'],
			'connection_revision' => $request['connection_revision'],
			'mapping_revision' => $request['mapping_revision'],
		);
		$result = ( new Product_Sync() )->import( $input );
		( new Log_Repository() )->record( $account, 'import', $result, $input );
		return $result;
	}

	/**
	 * Update a confirmed export without creating a new remote product.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function update_exported( $request ) {
		$account = ( new Account_Repository() )->get_public();
		$input = array(
			'product_id' => $request['id'],
			'sku' => $request['sku'],
			'connection_revision' => $request['connection_revision'],
			'mapping_revision' => $request['mapping_revision'],
			'update_only' => true,
		);
		$result = ( new Product_Export() )->export( $input );
		( new Log_Repository() )->record( $account, 'export', $result, $input );
		return $result;
	}

	/**
	 * Return export context without contacting Magento.
	 *
	 * @return \WP_REST_Response
	 */
	public function export_context() {
		$connection = ( new Account_Repository() )->get_public();
		$settings   = ( new Settings() )->get();
		$response   = new \WP_REST_Response(
			array(
				'connection_revision' => $connection['revision'],
				'mapping_revision'    => $settings['revision'],
				'ready'               => 'connected' === $connection['status'] && ! $settings['scope_changed'] && '' !== $settings['revision'],
				'product_status'      => $settings['config']['product_status']['export'],
				'selected_fields'     => $settings['config']['profiles']['export']['selected_fields'],
				'create_new'          => $settings['config']['operations']['export']['create_new'],
				'update_existing'     => $settings['config']['operations']['export']['update_existing'],
				'currency'            => get_woocommerce_currency(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Export only on an explicit authenticated request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function export( $request ) {
		$input = array();
		foreach ( array( 'sku', 'product_id', 'connection_revision', 'mapping_revision', 'price_acknowledged', 'attribute_set_id', 'tax_class_id', 'weight' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request[ $key ];
			}
		}
		$account = ( new Account_Repository() )->get_public();
		$result  = ( new Product_Export() )->export( $input );
		( new Log_Repository() )->record( $account, 'export', $result, $input );
		return $result;
	}
}
