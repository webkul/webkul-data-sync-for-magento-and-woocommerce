<?php
/** Read-only attribute choices for the shared mapping editor. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

final class Attribute_Catalog {
	public static function fetch( $client, $code = '', $local_id = 0 ) {
		if ( $code || $local_id ) {
			$result = array(
				'woocommerce' => array(),
				'magento'     => array(),
			);
			if ( $local_id ) {
				$tax = Attribute_Mapping::taxonomy( array( 'woocommerce_id' => $local_id ) );
				if ( ! $tax ) {
					return Attribute_Mapping::error( __( 'The WooCommerce attribute no longer exists.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$terms = get_terms(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => false,
						'number'     => 1001,
					)
				);
				if ( is_wp_error( $terms ) ) {
					return $terms; }
				if ( count( $terms ) > 1000 ) {
					return Attribute_Mapping::error( __( 'This attribute exceeds the supported 1,000-option limit.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				foreach ( $terms as $term ) {
					$result['woocommerce'][] = array(
						'id'   => (int) $term->term_id,
						'name' => $term->name,
					); }
			}
			if ( $code ) {
				$attribute = $client->request( 'GET', '/V1/products/attributes/' . $code );
				if ( is_wp_error( $attribute ) ) {
					return $attribute; }
				if ( ! Attribute_Mapping::supported( $attribute ) || ( $attribute['attribute_code'] ?? '' ) !== $code ) {
					return Attribute_Mapping::error( __( 'Choose a supported dropdown or multiselect Magento attribute.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				foreach ( $attribute['options'] ?? array() as $option ) {
					if ( preg_match( '/^[1-9][0-9]*$/D', (string) ( $option['value'] ?? '' ) ) ) {
						$result['magento'][] = array(
							'id'   => (string) $option['value'],
							'name' => sanitize_text_field( $option['label'] ?? '' ),
						); }
				}
				if ( count( $result['magento'] ) > 1000 ) {
					return Attribute_Mapping::error( __( 'This attribute exceeds the supported 1,000-option limit.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			}
			return $result;
		}
		$woo = $remote = array();
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$woo[] = array(
				'id'   => (int) $attribute->attribute_id,
				'name' => $attribute->attribute_label,
			); }
		for ( $page = 1; $page <= 10; $page++ ) {
			$data = $client->request(
				'GET',
				'/V1/products/attributes',
				array(
					'searchCriteria[pageSize]'             => 100,
					'searchCriteria[currentPage]'          => $page,
					'searchCriteria[sortOrders][0][field]' => 'attribute_id',
					'searchCriteria[sortOrders][0][direction]' => 'ASC',
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data; }
			if ( ! is_array( $data['items'] ?? null ) || ! isset( $data['total_count'] ) || $data['total_count'] > 1000 ) {
				return Attribute_Mapping::error( __( 'Magento returned an incomplete attribute catalog or more than 1,000 attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			foreach ( $data['items'] as $attribute ) {
				if ( Attribute_Mapping::supported( $attribute ) ) {
					$remote[] = array(
						'id'   => $attribute['attribute_code'],
						'name' => sanitize_text_field( $attribute['default_frontend_label'] ?? $attribute['attribute_code'] ),
						'type' => $attribute['frontend_input'],
					); }
			}
			if ( $page * 100 >= $data['total_count'] ) {
				return array(
					'woocommerce' => $woo,
					'magento'     => $remote,
				); }
			if ( count( $data['items'] ) !== 100 ) {
				break; }
		}
		return Attribute_Mapping::error( __( 'Magento returned an incomplete attribute catalog. Reload and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
}
