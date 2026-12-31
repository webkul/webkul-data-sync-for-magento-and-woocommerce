<?php
/**
 * Protected log settings, listing, export and clearing.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Logs\Log_Repository;
use Webkul\MagentoConnector\Logs\Log_Settings;

/** All operations require a management capability and REST nonce. */
final class Logs_Controller {
	/** Register routes and strict scalar validation. */
	public function register_routes() {
		$permission = array( new Accounts_Controller(), 'permissions' );
		$filters    = array(
			'search'    => array(
				'type'              => 'string',
				'maxLength'         => 191,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'status'    => array(
				'type'    => 'string',
				'enum'    => array( '', 'success', 'error' ),
				'default' => '',
			),
			'object'    => array(
				'type'    => 'string',
				'enum'    => array( '', 'product' ),
				'default' => '',
			),
			'direction' => array(
				'type'    => 'string',
				'enum'    => array( '', 'import', 'export' ),
				'default' => '',
			),
			'from'      => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => array( $this, 'valid_date' ),
			),
			'to'        => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => array( $this, 'valid_date' ),
			),
			'page'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100000,
				'default' => 1,
			),
			'per_page'  => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
		register_rest_route(
			'wkmc/v1',
			'/logs',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $permission,
					'args'                => $filters,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => $permission,
					'args'                => array(
						'connection_revision' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
						'confirm'             => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/logs/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $permission,
				'args'                => $filters,
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/logs/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => $permission,
					'args'                => array(
						'revision'       => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
						'retention_days' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => 3650,
							'required' => true,
						),
						'log_successful' => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'debug_mode'     => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Accept real ISO calendar dates, or an unset filter.
	 *
	 * @param mixed $value Filter value.
	 * @return bool
	 */
	public function valid_date( $value ) {
		if ( '' === $value ) {
			return true;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * List the current store's logs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( $request ) {
		if ( $request['from'] && $request['to'] && $request['from'] > $request['to'] ) {
			return new \WP_Error( 'wkmc_log_dates', __( 'From date must be on or before To date.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$account = ( new Account_Repository() )->get_public();
		$result  = ( new Log_Repository() )->query( $account, $request->get_params(), (int) $request['per_page'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['connection_revision'] = $account['revision'];
		return $this->response( $result );
	}

	/**
	 * Export all matching rows, refusing oversized exports rather than truncating.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		$request['page']     = 1;
		$request['per_page'] = 10001;
		$response            = $this->read( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( $data['total'] > 10000 || count( $data['items'] ) > 10000 ) {
			return new \WP_Error( 'wkmc_log_export_limit', __( 'Use narrower filters to export at most 10,000 logs.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$lines = array( 'ID,Status,Direction,SKU,WooCommerce ID,Magento ID,Message,Error code,Time (UTC)' );
		foreach ( $data['items'] as $row ) {
			$cells = array();
			foreach ( array( 'id', 'status', 'direction', 'sku', 'product_id', 'remote_id', 'message', 'error_code', 'created_at' ) as $key ) {
				$value = (string) $row[ $key ];
				if ( preg_match( '/^[\s\x00-\x1f]*[=+@-]|^[\t\r\n]/', $value ) ) {
					$value = "'" . $value;
				}
				$cells[] = '"' . str_replace( '"', '""', $value ) . '"';
			}
			$lines[] = implode( ',', $cells );
		}
		return $this->response(
			array(
				'filename' => 'magento-sync-logs.csv',
				'csv'      => implode( "\r\n", $lines ) . "\r\n",
			)
		);
	}

	/**
	 * Explicit clear guarded against a switched connection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function clear( $request ) {
		$lock = new Operation_Lock();
		if ( ! $lock->acquire() ) {
			return new \WP_Error( 'wkmc_logs_busy', __( 'Another store operation is running. Retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			$account = ( new Account_Repository() )->get_public();
			if ( ! $request['confirm'] || empty( $account['id'] ) || $account['revision'] !== $request['connection_revision'] ) {
				return new \WP_Error( 'wkmc_logs_stale', __( 'Reload logs and confirm clearing the current store.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
			}
			$result = ( new Log_Repository() )->clear( $account );
			return is_wp_error( $result ) ? $result : $this->response( array( 'deleted' => $result ) );
		} finally {
			$lock->release();
		}
	}

	/** Read logging settings. */
	public function settings() {
		return $this->response( Log_Settings::get() );
	}

	/**
	 * Save only the validated setting keys.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$input = array();
		foreach ( array( 'revision', 'retention_days', 'log_successful', 'debug_mode' ) as $key ) {
			$input[ $key ] = $request[ $key ];
		}
		$result = Log_Settings::save( $input );
		return is_wp_error( $result ) ? $result : $this->response( $result );
	}

	/**
	 * Disable caching of all log responses.
	 *
	 * @param array $data Safe data.
	 * @return \WP_REST_Response
	 */
	private function response( array $data ) {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
