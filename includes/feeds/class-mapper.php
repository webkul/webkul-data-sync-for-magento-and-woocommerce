<?php
/**
 * Validate mappings and transform normalized product data without side effects.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Feeds;

defined( 'ABSPATH' ) || exit;

/** Does not fetch products, resolve identity or write WooCommerce data. */
final class Mapper {
	/**
	 * Validate a complete profile without silently dropping unsupported keys.
	 *
	 * @param mixed $profile Profile input.
	 * @return true|\WP_Error
	 */
	public static function validate_profile( $profile ) {
		$fields = Field_Sources::all();
		if ( ! is_array( $profile ) || count( $profile ) !== 2 || ! isset( $profile['mapping'], $profile['selected_fields'] ) || ! is_array( $profile['mapping'] ) || ! is_array( $profile['selected_fields'] ) ) {
			return self::invalid();
		}
		$mapping  = $profile['mapping'];
		$selected = $profile['selected_fields'];
		if ( count( $mapping ) !== count( $fields ) || array_diff( array_keys( $mapping ), array_keys( $fields ) ) || ! in_array( 'sku', $selected, true ) || count( $selected ) > count( $fields ) || array_values( $selected ) !== $selected ) {
			return self::invalid();
		}
		$seen = array();
		foreach ( $selected as $key ) {
			if ( ! is_string( $key ) || ! isset( $fields[ $key ] ) || isset( $seen[ $key ] ) ) {
				return self::invalid();
			}
			$seen[ $key ] = true;
		}
		foreach ( $fields as $key => $field ) {
			if ( ! isset( $mapping[ $key ] ) || ! in_array( $mapping[ $key ], $field['sources'], true ) ) {
				return self::invalid();
			}
		}
		return true;
	}

	/**
	 * Common translated validation error.
	 *
	 * @return \WP_Error
	 */
	private static function invalid() {
		return new \WP_Error( 'wkmc_invalid_mapping', __( 'Use supported, compatible fields and keep SKU selected as the product identifier.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
	}

	/**
	 * Return only selected, present destination fields from normalized source data.
	 *
	 * @param array  $source Normalized source (not a raw Magento REST payload).
	 * @param array  $profile Validated mapping and selection.
	 * @param string $operation Create or update.
	 * @return array|\WP_Error
	 */
	public function map( array $source, array $profile, $operation = 'update' ) {
		$valid = self::validate_profile( $profile );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( ! in_array( $operation, array( 'create', 'create_parent', 'update' ), true ) ) {
			return self::invalid();
		}
		$output = array();
		foreach ( Field_Sources::all() as $key => $field ) {
			$from = $profile['mapping'][ $key ];
			if ( ! in_array( $key, $profile['selected_fields'], true ) || ! array_key_exists( $from, $source ) ) {
				continue;
			}
			$value = $source[ $from ];
			$valid = is_string( $value ) || is_int( $value ) || is_float( $value );
			if ( $valid && 'decimal' === $field['type'] ) {
				$value = (string) $value;
				$valid = ( 'sale_price' === $key && '' === $value ) || preg_match( '/^\d{1,12}(?:\.\d{1,4})?$/D', $value );
			} elseif ( $valid ) {
				$valid = is_string( $value ) && strlen( $value ) <= ( 'html' === $field['type'] ? 100000 : 255 );
				if ( $valid ) {
					$value = 'html' === $field['type'] ? wp_kses_post( $value ) : sanitize_text_field( $value );
					$valid = 'html' === $field['type'] || '' !== $value;
					if ( 'sku' === $key && $value !== $source[ $from ] ) {
						$valid = false;
					}
				}
			}
			if ( ! $valid ) {
				return new \WP_Error( 'wkmc_invalid_product_value', sprintf( /* translators: %s: product field label. */ __( 'Enter a valid value for %s. Numbers must be non-negative with up to four decimal places.', 'webkul-data-sync-for-magento-and-woocommerce' ), $field['label'] ), array( 'status' => 400 ) );
			}
			$output[ $key ] = $value;
		}
		if ( ! isset( $output['sku'] ) || ( 'create_parent' === $operation && ! isset( $output['name'] ) ) || ( 'create' === $operation && ( ! isset( $output['name'], $output['regular_price'] ) ) ) ) {
			return new \WP_Error( 'wkmc_missing_product_fields', __( 'SKU is required. New products also require a selected, present name and regular price.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		return $output;
	}
}
