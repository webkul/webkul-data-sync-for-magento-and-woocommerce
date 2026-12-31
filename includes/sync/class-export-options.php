<?php
/**
 * Named Magento choices for export creation settings.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Bounded read-only metadata lookup. */
final class Export_Options {
	/**
	 * Load tax classes and product attribute sets using the authenticated client.
	 *
	 * @param \Webkul\MagentoConnector\Api\Client $client Authenticated client.
	 * @return array|\WP_Error
	 */
	public static function fetch( $client ) {
		$taxes = self::pages(
			$client,
			'/V1/taxClasses/search',
			array(
				'searchCriteria[filterGroups][0][filters][0][field]' => 'class_type',
				'searchCriteria[filterGroups][0][filters][0][value]' => 'PRODUCT',
				'searchCriteria[filterGroups][0][filters][0][conditionType]' => 'eq',
			)
		);
		if ( is_wp_error( $taxes ) ) {
			return $taxes;
		}
		$sets = self::pages( $client, '/V1/products/attribute-sets/sets/list', array() );
		if ( is_wp_error( $sets ) ) {
			return $sets;
		}
		$result = array(
			'tax_classes'    => array(
				array(
					'id'   => 0,
					'name' => __( 'None', 'webkul-data-sync-for-magento-and-woocommerce' ),
				),
			),
			'attribute_sets' => array(),
		);
		foreach ( $taxes as $tax ) {
			if ( 'PRODUCT' !== ( $tax['class_type'] ?? '' ) || ! self::valid( $tax, 'class_id', 'class_name' ) ) {
				return self::invalid();
			}
			$result['tax_classes'][] = array(
				'id'   => (int) $tax['class_id'],
				'name' => $tax['class_name'],
			);
		}
		foreach ( $sets as $set ) {
			if ( ! self::valid( $set, 'attribute_set_id', 'attribute_set_name' ) ) {
				return self::invalid();
			}
			$result['attribute_sets'][] = array(
				'id'   => (int) $set['attribute_set_id'],
				'name' => $set['attribute_set_name'],
			);
		}
		return $result;
	}

	/**
	 * Validate named metadata before exposing it to the editor.
	 *
	 * @param mixed  $row Metadata row.
	 * @param string $id Identifier field.
	 * @param string $name Name field.
	 * @return bool
	 */
	private static function valid( $row, $id, $name ) {
		return is_array( $row ) && isset( $row[ $id ], $row[ $name ] ) && ctype_digit( (string) $row[ $id ] ) && (int) $row[ $id ] > 0 && (int) $row[ $id ] <= 2147483647 && is_string( $row[ $name ] ) && '' !== trim( $row[ $name ] );
	}

	/**
	 * Read at most 1,000 choices; never silently return a truncated selection.
	 *
	 * @param \Webkul\MagentoConnector\Api\Client $client Authenticated client.
	 * @param string                              $path Metadata endpoint.
	 * @param array                               $query Search criteria.
	 * @return array|\WP_Error
	 */
	private static function pages( $client, $path, array $query ) {
		$items = array();
		for ( $page = 1; $page <= 10; ++$page ) {
			$data = $client->request(
				'GET',
				$path,
				array_merge(
					$query,
					array(
						'searchCriteria[pageSize]'    => 100,
						'searchCriteria[currentPage]' => $page,
					)
				)
			);
			if ( is_wp_error( $data ) ) {
				if ( in_array( $data->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403' ), true ) ) {
					$message = '/V1/taxClasses/search' === $path
						? __( 'Magento denied access to product tax classes. A successful account connection does not verify this permission. Check the integration API permission Magento_Tax::manage_tax. If access is already allowed, test the connection again in Account.', 'webkul-data-sync-for-magento-and-woocommerce' )
						: __( 'Magento denied access to product attribute sets. A successful account connection does not verify this permission. Check the integration API permission Magento_Catalog::sets. If access is already allowed, test the connection again in Account.', 'webkul-data-sync-for-magento-and-woocommerce' );
					return new \WP_Error( $data->get_error_code(), $message, array( 'status' => 502 ) );
				}
				return $data;
			}
			if ( ! isset( $data['items'], $data['total_count'] ) || ! is_array( $data['items'] ) || ! is_numeric( $data['total_count'] ) || $data['total_count'] < 0 || $data['total_count'] > 1000 || count( $data['items'] ) > 100 ) {
				return self::invalid();
			}
			$items = array_merge( $items, $data['items'] );
			if ( count( $items ) === (int) $data['total_count'] ) {
				return $items;
			}
			if ( ! $data['items'] || count( $items ) > (int) $data['total_count'] ) {
				return self::invalid();
			}
		}
		return self::invalid();
	}

	/** Do not guess IDs from malformed or oversized metadata. */
	private static function invalid() {
		return Product_Export::error( 'metadata', __( 'Magento returned incomplete or too many export choices. Check the integration permissions and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
}
