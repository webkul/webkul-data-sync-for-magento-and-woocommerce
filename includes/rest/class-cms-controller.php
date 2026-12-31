<?php
/**
 * Magento CMS discovery and persistent import controls.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Listing_Cache;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;
use Webkul\MagentoConnector\Sync\CMS_Catalog;
use Webkul\MagentoConnector\Sync\CMS_Job;
use Webkul\MagentoConnector\Sync\CMS_Sync;
use Webkul\MagentoConnector\Sync\Queue;

/** CMS endpoints require page-edit permission as well as the connector nonce/capability. */
final class CMS_Controller {
	public function register_routes() {
		$permissions = array( $this, 'permissions' );
		register_rest_route(
			'wkmc/v1',
			'/cms/pages',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'pages' ),
				'permission_callback' => $permissions,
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
						'maxLength' => 191,
						'default'   => '',
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/cms/import-jobs',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'status' ),
					'permission_callback' => $permissions,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $permissions,
					'args'                => array(
						'mode'                => array(
							'type'     => 'string',
							'enum'     => array( 'all', 'selected', 'update' ),
							'required' => true,
						),
						'ids'                 => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems'    => 1,
							'maxItems'    => 100,
							'uniqueItems' => true,
						),
						'page_id'             => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'connection_revision' => array(
							'type'      => 'string',
							'maxLength' => 64,
							'required'  => true,
						),
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/cms/import-jobs/(?P<id>\d+)',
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
						'maximum' => 100000,
						'default' => 1,
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/cms/import-jobs/(?P<id>\d+)/(?P<operation>stop|resume|retry|clear)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'control' ),
				'permission_callback' => $permissions,
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	public function permissions( $request ) {
		$allowed = ( new Accounts_Controller() )->permissions( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'edit_pages' ) ) {
			return new \WP_Error( 'wkmc_cms_forbidden', __( 'You do not have permission to import WordPress pages.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return Schema_Upgrader::upgrade();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public function pages( $request ) {
		$account = ( new Account_Repository() )->get();
		$context = CMS_Job::context( array( 'connection_revision' => $account['revision'] ?? '' ) );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$client = CMS_Job::client( $account );
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$result = Listing_Cache::fetch(
			'cms',
			$account,
			array( $request['page'], $request['per_page'], $request['search'] ),
			$request['refresh'],
			static function () use ( $client, $account, $request ) {
				return ( new CMS_Catalog( $client, $account ) )->search( $request['page'], $request['per_page'], $request['search'] );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$items = array();
		foreach ( $result['items'] as $page ) {
			$state = ( new CMS_Sync() )->listing_state( $account, $page['id'] );
			if ( is_wp_error( $state ) ) {
				// Keep other pages discoverable, but the importer still blocks this conflicting identity.
				$state = array(
					'page_id'            => 0,
					'imported'           => false,
					'publication_status' => '',
					'edit_url'           => '',
					'warnings'           => array( $state->get_error_message() ),
					'blocked'            => true,
				);
			}
			$items[] = array_merge( $page, $state );
		}
		return $this->response(
			array(
				'cache'               => $result['cache'] ?? null,
				'items'               => $items,
				'total'               => $result['total_count'],
				'page'                => $request['page'],
				'per_page'            => $request['per_page'],
				'connection_revision' => $account['revision'],
			)
		);
	}

	public function start( $request ) {
		$input = array();
		foreach ( array( 'mode', 'ids', 'page_id', 'connection_revision' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request[ $key ];
			}
		}
		return $this->response( ( new Queue( 'page' ) )->start( $input ) );
	}

	public function status( $request ) {
		return $this->response( ( new Queue( 'page' ) )->status( $request['id'] ?? 0, $request['page'] ?? 1, $request['result_filter'] ?? '' ) );
	}

	public function control( $request ) {
		return $this->response( ( new Queue( 'page' ) )->control( $request['id'], $request['operation'] ) );
	}

	private function response( $value ) {
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		$response = new \WP_REST_Response( $value );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
