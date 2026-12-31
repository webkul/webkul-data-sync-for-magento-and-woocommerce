<?php
/** Authorized image progress and recovery controls. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Rest;
defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Sync\Media_Repository;
use Webkul\MagentoConnector\Sync\Media_Sync;

final class Media_Controller {
	public function register_routes() {
		register_rest_route( 'wkmc/v1', '/media', array( 'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => array( $this, 'permissions' ), 'args' => array( 'product_id' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ), 'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1 ) ) ) );
		register_rest_route( 'wkmc/v1', '/media/(?P<id>\d+)/(?P<action>retry|restart|cancel)', array( 'methods' => 'POST', 'callback' => array( $this, 'control' ), 'permission_callback' => array( $this, 'permissions' ), 'args' => array( 'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ) ) ) );
	}
	public function permissions( $request ) { return ( new Import_Jobs_Controller() )->permissions( $request ); }
	public function status( $request ) {
		$account = ( new Account_Repository() )->get();
		$jobs = ( new Media_Repository() )->latest( $account, (int) ( $request['product_id'] ?? 0 ), 30, (int) ( $request['page'] ?? 1 ) );
		$visible = array();
		foreach ( $jobs as $job ) { if ( ! $job['local_id'] || current_user_can( 'edit_post', (int) $job['local_id'] ) ) { $visible[] = Media_Sync::view( $job ); } }
		return $this->response( array( 'jobs' => $visible, 'page' => (int) ( $request['page'] ?? 1 ), 'has_more' => count( $jobs ) === 30 ) );
	}
	public function control( $request ) { return $this->response( Media_Sync::control( (int) $request['id'], $request['action'] ) ); }
	private function response( $result ) { if ( is_wp_error( $result ) ) { return $result; } $response = new \WP_REST_Response( $result ); $response->header( 'Cache-Control', 'no-store, private' ); return $response; }
}
