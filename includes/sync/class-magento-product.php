<?php
/**
 * Normalize Magento simple-product REST payloads.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Explicit adapter; missing stock and attributes stay missing. */
final class Magento_Product {
	/**
	 * Normalize supported fields without applying a mapping.
	 *
	 * @param array $product Magento response.
	 * @return array|\WP_Error
	 */
	public static function normalize( array $product ) {
		if ( 'simple' !== ( $product['type_id'] ?? '' ) || ! isset( $product['id'], $product['sku'] ) || ! is_int( $product['id'] ) || $product['id'] < 1 || ! is_string( $product['sku'] ) || '' === $product['sku'] ) {
			return new \WP_Error( 'wkmc_unsupported_product', __( 'Only valid Magento simple products can be imported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( ( isset( $product['custom_attributes'] ) && ! is_array( $product['custom_attributes'] ) ) || ( isset( $product['extension_attributes'] ) && ! is_array( $product['extension_attributes'] ) ) ) {
			return new \WP_Error( 'wkmc_invalid_product_shape', __( 'Magento returned malformed product attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		$out = array( 'sku' => $product['sku'] );
		foreach ( array(
			'name'  => 'name',
			'price' => 'regular_price',
		) as $remote => $local ) {
			if ( array_key_exists( $remote, $product ) ) {
				$out[ $local ] = $product[ $remote ];
			}
		}
		$seen = array();
		foreach ( $product['custom_attributes'] ?? array() as $attribute ) {
			if ( ! is_array( $attribute ) || ! isset( $attribute['attribute_code'] ) || ! is_string( $attribute['attribute_code'] ) || ! array_key_exists( 'value', $attribute ) || isset( $seen[ $attribute['attribute_code'] ] ) ) {
				return new \WP_Error( 'wkmc_invalid_attributes', __( 'Magento returned malformed or duplicate product attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
			}
			$key          = $attribute['attribute_code'];
			$seen[ $key ] = true;
			if ( in_array( $key, array( 'description', 'short_description', 'special_from_date', 'special_to_date' ), true ) ) {
				$out[ $key ] = $attribute['value'];
			} elseif ( 'special_price' === $key ) {
				$out['sale_price'] = null === $attribute['value'] ? '' : $attribute['value'];
			}
		}
		$stock = $product['extension_attributes']['stock_item'] ?? array();
		if ( is_array( $stock ) && array_key_exists( 'qty', $stock ) ) {
			$out['stock_quantity'] = $stock['qty'];
		}
		return $out;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- Internal exceptions are caught and returned as WP_Error.
	/**
	 * Interpret Magento date attributes in the source store timezone.
	 *
	 * @param array  $source Normalized fields.
	 * @param string $timezone Magento store timezone.
	 * @return array|\WP_Error
	 */
	public static function sale_dates( array $source, $timezone ) {
		try {
			$zone = new \DateTimeZone( $timezone );
			$out  = array(
				'from' => null,
				'to'   => null,
			);
			foreach ( array(
				'special_from_date' => 'from',
				'special_to_date'   => 'to',
			) as $key => $target ) {
				$value = $source[ $key ] ?? '';
				if ( '' === $value ) {
					continue;
				}
				if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}(?: 00:00:00)?$/D', $value ) ) {
					throw new \RuntimeException();
				}
				$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $value, 0, 10 ), $zone );
				if ( ! $date || $date->format( 'Y-m-d' ) !== substr( $value, 0, 10 ) ) {
					throw new \RuntimeException();
				}
				$out[ $target ] = ( 'to' === $target ? $date->setTime( 23, 59, 59 ) : $date )->getTimestamp();
			}
			if ( null !== $out['from'] && null !== $out['to'] && $out['from'] > $out['to'] ) {
				throw new \RuntimeException();
			}
			return $out;
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'wkmc_invalid_sale_dates', __( 'The Magento sale dates or store timezone could not be interpreted safely. Correct them or exclude sale price from import.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
	}
}
