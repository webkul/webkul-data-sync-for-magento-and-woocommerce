<?php
/**
 * Read-only, current-store dashboard.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Logs\Log_Repository;

/** Dashboard data without remote API calls. */
final class Dashboard_Controller {
	/** Register using the same management capability and nonce checks as Account. */
	public function register_routes() {
		register_rest_route(
			'wkmc/v1',
			'/dashboard',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'read' ),
				'permission_callback' => array( new Accounts_Controller(), 'permissions' ),
			)
		);
	}

	/**
	 * Return totals for the current account, including zero-activity days.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read() {
		$account = ( new Account_Repository() )->get_public();
		$daily   = ( new Log_Repository() )->daily( $account );
		if ( is_wp_error( $daily ) ) {
			return $daily;
		}
		$recent = ( new Log_Repository() )->query( $account, array(), 5 );
		if ( is_wp_error( $recent ) ) {
			return $recent;
		}
		$totals = array_fill_keys( array( 'import', 'export', 'success', 'error' ), 0 );
		foreach ( $daily as $day ) {
			foreach ( $totals as $key => $value ) {
				$totals[ $key ] += $day[ $key ];
			}
		}
		$response = new \WP_REST_Response(
			array(
				'accounts' => array(
					'total'     => empty( $account['id'] ) ? 0 : 1,
					'connected' => 'connected' === $account['status'] ? 1 : 0,
				),
				'recent'   => $recent['items'],
				'daily'    => $daily,
				'totals'   => $totals,
				'timezone' => wp_timezone_string(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
