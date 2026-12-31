<?php
/** Authenticated category-image job controls and read-only progress. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Sync\Category_Image_Queue;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

final class Category_Images_Controller {
	public function register_routes() {
		$permissions = array( $this, 'permissions' );
		register_rest_route(
			'wkmc/v1',
			'/category-image-jobs',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'status' ),
					'permission_callback' => $permissions,
					'args'                => array(
						'id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 1000000,
							'default' => 1,
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $permissions,
					'args'                => array(
						'direction'           => array(
							'type'     => 'string',
							'enum'     => array( 'import' ),
							'required' => true,
						),
						'replace'             => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'connection_revision' => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
							'required'  => true,
						),
						'mapping_revision'    => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
							'required'  => true,
						),
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/category-image-jobs/(?P<id>\d+)/(?P<action>stop|resume|retry|clear)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'control' ),
				'permission_callback' => $permissions,
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);
	}
	public function permissions( $request ) {
		$allowed = ( new Accounts_Controller() )->permissions( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed; }
		if ( ! current_user_can( 'edit_product_terms' ) ) {
			return new \WP_Error( 'wkmc_category_images_forbidden', __( 'You do not have permission to manage product category images.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return Schema_Upgrader::upgrade(); } finally {
			$wpdb->suppress_errors( $previous ); }
	}
	public function status( $request ) {
		return $this->response( ( new Category_Image_Queue() )->status( $request['id'] ?? 0, $request['page'] ?? 1, $request['result_filter'] ?? '' ) );
	}
	public function start( $request ) {
		$input = array();
		foreach ( array( 'direction', 'replace', 'connection_revision', 'mapping_revision' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request[ $key ]; }
		}
		return $this->response( ( new Category_Image_Queue() )->start( $input ) );
	}
	public function control( $request ) {
		return $this->response( ( new Category_Image_Queue() )->control( $request['id'], $request['action'] ) );
	}
	private function response( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result; }
		$response = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
