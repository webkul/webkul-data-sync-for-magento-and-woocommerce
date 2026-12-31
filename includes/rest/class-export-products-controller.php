<?php
/**
 * WooCommerce export catalogue and listing settings.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Sync\Export_List;
use Webkul\MagentoConnector\Sync\Product_Export;
use Webkul\MagentoConnector\Core\Operation_Lock;

/** Read connector-owned product links without contacting Magento. */
final class Export_Products_Controller {
	/** Register a bounded, authenticated listing. */
	public function register_routes() {
		register_rest_route(
			'wkmc/v1',
			'/products/export-list',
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
						'enum'    => array( '', 'exported', 'not_exported', 'needs_review' ),
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/products/export-list/(?P<id>\\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'permissions' ),
				'args'                => array(
					'id'                  => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'connection_revision' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 64,
					),
					'mapping_revision'    => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 64,
					),
					'attribute_set_id'    => array(
						'type'    => array( 'integer', 'null' ),
						'minimum' => 1,
					),
					'tax_class_id'        => array(
						'type'    => array( 'integer', 'null' ),
						'minimum' => 0,
					),
					'weight'              => array(
						'type'    => array( 'string', 'null' ),
						'pattern' => '^\\d{1,8}(?:\\.\\d{1,4})?$',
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
		return current_user_can( 'edit_products' ) && current_user_can( 'edit_others_products' ) && current_user_can( 'read_private_products' ) ? true : new \WP_Error( 'wkmc_products_forbidden', __( 'You do not have permission to view products.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
	}

	/**
	 * List current-store products with no remote requests or product mutations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( $request ) {
		$account = ( new Account_Repository() )->get();
		$data    = ( new Export_List() )->products( is_array( $account ) ? $account : array(), $request['page'], $request['per_page'], sanitize_text_field( $request['search'] ), $request['status'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
	/**
	 * Save creation values locally under the connection mutation guard.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function save( $request ) {
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return Product_Export::error( 'busy', __( 'Another product operation is running. Retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		try {
			$account = ( new Account_Repository() )->get();
			if ( empty( $account['id'] ) || empty( $account['store_code'] ) || ( $account['revision'] ?? '' ) !== $request['connection_revision'] ) {
				return Product_Export::error( 'stale', __( 'Reload the product listing for the current store before saving.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$settings = ( new \Webkul\MagentoConnector\Core\Settings() )->get();
			if ( $request['mapping_revision'] !== $settings['revision'] || $settings['scope_changed'] ) {
				return Product_Export::error( 'stale_mapping', __( 'Export mappings changed. Reload the product listing before saving.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$product = wc_get_product( $request['id'] );
			if ( ! $product || 'product' !== get_post_type( $product->get_id() ) || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
				return Product_Export::error( 'forbidden', __( 'You cannot edit this product listing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
			}
			if ( ! Export_List::is_native( $product ) ) {
				return Product_Export::error( 'origin', __( 'This product is imported or its original direction is unknown.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$values = Export_List::listing( $product, $account );
			foreach ( array( 'attribute_set_id', 'tax_class_id', 'weight' ) as $field ) {
				if ( ! $request->has_param( $field ) ) {
					continue; }
				if ( null !== $request[ $field ] ) {
					$values[ $field ] = $request[ $field ];
				} else {
					unset( $values[ $field ] );
				}
			}
			$saved = array(
				'scope'  => $account['id'] . ':' . $account['store_code'],
				'values' => $values,
			);
			$product->update_meta_data( '_wkmc_export_listing', $saved );
			$product->save_meta_data();
			if ( ! $guard->owned() || get_post_meta( $product->get_id(), '_wkmc_export_listing', true ) !== $saved ) {
				return Product_Export::error( 'save', __( 'Listing could not be saved. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
			}
			return array( 'listing' => $values );
		} finally {
			$guard->release();
		}
	}
}
