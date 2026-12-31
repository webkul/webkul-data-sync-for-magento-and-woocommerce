<?php
/**
 * Selected WooCommerce fields expressed as a sparse Magento product payload.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Feeds\Mapper;

/** Pure payload builder; no network or product writes. */
final class Export_Product {
	/**
	 * Build only selected destination fields and required creation fields.
	 *
	 * @param \WC_Product $product Local product.
	 * @param array       $profile Export mapping.
	 * @param array|null  $remote Existing product or null for creation.
	 * @param array       $input Creation details.
	 * @param string      $timezone Magento timezone.
	 * @param array       $policy Publication policy; empty uses safe defaults.
	 * @param array       $config Saved mapping configuration including pricing rules.
	 * @return array|\WP_Error
	 */
	public static function payload( $product, array $profile, $remote, array $input, $timezone, array $policy = array(), array $config = array() ) {
		$publication = Publication_Status::resolve( 'export', $product->get_status( 'edit' ), null === $remote, $policy ? $policy : Publication_Status::defaults() );
		if ( is_wp_error( $publication ) ) {
			return $publication;
		}
		$source = array();
		foreach ( array( 'sku', 'name', 'description', 'short_description', 'regular_price', 'sale_price' ) as $field ) {
			$source[ $field ] = $product->{ 'get_' . $field }( 'edit' );
		}
		if ( $product->get_manage_stock( 'edit' ) && null !== $product->get_stock_quantity( 'edit' ) ) {
			$source['stock_quantity'] = $product->get_stock_quantity( 'edit' );
		}
		$grouped = $product->is_type( 'grouped' );
		$sync_stock = ! $grouped && in_array( 'stock_quantity', $profile['selected_fields'], true );
		$parent = $product->is_type( array( 'variable', 'grouped' ) );
		if ( $parent ) { $profile['selected_fields'] = array_values( array_diff( $profile['selected_fields'], array( 'regular_price', 'sale_price', 'stock_quantity' ) ) ); }
		$fields = ( new Mapper() )->map( $source, $profile, null === $remote ? ( $parent ? 'create_parent' : 'create' ) : 'update' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$fields = Product_Pricing::apply( $fields, $config, 'export' );
		if ( is_wp_error( $fields ) ) { return $fields; }
		if ( strlen( $fields['sku'] ) > 64 || in_array( $fields['sku'], array( '.', '..' ), true ) ) {
			return Product_Export::error( 'sku', __( 'Magento export requires an exact SKU of at most 64 bytes.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$payload = array( 'sku' => $fields['sku'] );
		if ( null !== $publication ) {
			$payload['status'] = $publication;
		}
		$custom  = array();
		foreach ( array(
			'name'          => 'name',
			'regular_price' => 'price',
		) as $field => $key ) {
			if ( array_key_exists( $field, $fields ) ) {
				$payload[ $key ] = $fields[ $field ];
			}
		}
		foreach ( array( 'description', 'short_description' ) as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$custom[ $field ] = $fields[ $field ];
			}
		}
		$existing = array();
		foreach ( $remote['custom_attributes'] ?? array() as $attribute ) {
			$code = $attribute['attribute_code'] ?? '';
			if ( ! is_string( $code ) || '' === $code || array_key_exists( $code, $existing ) || ! array_key_exists( 'value', $attribute ) ) {
				return Product_Export::error( 'attributes', __( 'Magento returned ambiguous product attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$existing[ $code ] = $attribute['value'];
		}
		if ( array_key_exists( 'sale_price', $fields ) || array_key_exists( 'regular_price', $fields ) ) {
			$regular = $fields['regular_price'] ?? ( $remote['price'] ?? null );
			$sale    = $fields['sale_price'] ?? ( $existing['special_price'] ?? '' );
			if ( null !== $sale && '' !== $sale && ( ! is_numeric( $sale ) || ! is_numeric( $regular ) || (float) $sale >= (float) $regular ) ) {
				return Product_Export::error( 'price', __( 'The resulting Magento sale price must be below the regular price. Review mappings and prices.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		if ( array_key_exists( 'sale_price', $fields ) ) {
			$custom['special_price']     = '' === $fields['sale_price'] ? null : $fields['sale_price'];
			$custom['special_from_date'] = null;
			$custom['special_to_date']   = null;
			if ( '' !== $fields['sale_price'] && 'sale_price' === $profile['mapping']['sale_price'] ) {
				try {
					$zone = new \DateTimeZone( $timezone );
				} catch ( \Exception $error ) {
					return Product_Export::error( 'timezone', __( 'Magento must provide a valid timezone for sale prices.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				foreach ( array( 'from', 'to' ) as $boundary ) {
					$date = $product->{ 'get_date_on_sale_' . $boundary }( 'edit' );
					if ( ! $date ) {
						continue;
					}
					$local = ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )->setTimezone( $zone );
					if ( ( 'from' === $boundary ? '00:00:00' : '23:59:59' ) !== $local->format( 'H:i:s' ) ) {
						return Product_Export::error( 'sale_dates', __( 'Sale dates must align with Magento calendar-day boundaries. Exclude sale price or adjust the schedule before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
					}
					$custom[ 'special_' . $boundary . '_date' ] = $local->format( 'Y-m-d' ) . ' 00:00:00';
				}
				$from = $product->get_date_on_sale_from( 'edit' );
				$to   = $product->get_date_on_sale_to( 'edit' );
				if ( $from && $to && $from->getTimestamp() > $to->getTimestamp() ) {
					return Product_Export::error( 'sale_dates', __( 'The sale end must follow its start.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			}
		}
		if ( $sync_stock ) {
			if ( Product_Inventory::enabled( $config ) ) {
				$inv_valid = Product_Inventory::validate_export( $product, $remote, $config );
				if ( is_wp_error( $inv_valid ) ) { return $inv_valid; }
			} else {
				$managed = ! $parent && (bool) $product->get_manage_stock( 'edit' );
				if ( $managed && ( ! isset( $fields['stock_quantity'] ) || floor( (float) $fields['stock_quantity'] ) !== (float) $fields['stock_quantity'] || $product->backorders_allowed() ) ) {
					return Product_Export::error( 'stock', __( 'Export supports whole managed quantities without backorders. Enter a quantity or exclude inventory.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$payload['extension_attributes']['stock_item'] = array(
					'is_in_stock'             => $product->is_in_stock(),
					'manage_stock'            => $managed,
					'use_config_manage_stock' => false,
					'backorders'              => 0,
					'use_config_backorders'   => false,
				);
				if ( $managed ) { $payload['extension_attributes']['stock_item']['qty'] = (int) $fields['stock_quantity']; }
			}
		}
		if ( null === $remote ) {
			if ( empty( $input['attribute_set_id'] ) || ! is_int( $input['attribute_set_id'] ) || $input['attribute_set_id'] < 1 || ! isset( $input['tax_class_id'] ) || ! is_int( $input['tax_class_id'] ) || $input['tax_class_id'] < 0 || ( ! $grouped && ! preg_match( '/^\d{1,8}(?:\.\d{1,4})?$/D', (string) ( $input['weight'] ?? '' ) ) ) ) {
				return Product_Export::error( 'creation', __( 'New products require a Magento attribute-set ID, tax-class ID and non-negative weight in Magento units.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$payload['attribute_set_id'] = $input['attribute_set_id'];
			$payload['type_id']          = Product_Types::magento_type( $product, $config );
			if ( $parent ) {
				// Magento can require a base price even though children determine the
				// configurable or grouped selling price. Supply it on creation only.
				$payload['price'] = 0;
			}
			$payload['visibility']       = 4;
			if ( ! $grouped ) {
				$payload['weight'] = $product->is_virtual() ? 0 : $input['weight'];
			}
			$custom['tax_class_id']      = (string) $input['tax_class_id'];
			if ( ! isset( $payload['extension_attributes']['stock_item'] ) ) {
				$payload['extension_attributes']['stock_item'] = array(
					'qty'                     => 0,
					'is_in_stock'             => false,
					'manage_stock'            => true,
					'use_config_manage_stock' => false,
					'backorders'              => 0,
					'use_config_backorders'   => false,
				);
			}
			if ( $parent && ! $sync_stock ) {
				$payload['extension_attributes']['stock_item'] = array( 'is_in_stock' => true, 'manage_stock' => false, 'use_config_manage_stock' => false );
			}
		} else {
			$payload['id'] = (int) $remote['id'];
		}
		if ( $custom ) {
			$payload['custom_attributes'] = array();
			foreach ( $custom as $code => $value ) {
				$payload['custom_attributes'][] = array(
					'attribute_code' => $code,
					'value'          => $value,
				);
			}
		}
		$payload = Product_Types::export_payload( $payload, $product, $remote, $config );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		return $payload;
	}

	/**
	 * Refuse creation when the chosen set requires unsupported input.
	 *
	 * @param array         $payload New product payload.
	 * @param array         $attributes Magento set metadata.
	 * @param callable|null $resolve_attribute Optional full catalog attribute lookup.
	 * @return true|\WP_Error
	 */
	public static function required_attributes( array $payload, array $attributes, ?callable $resolve_attribute = null ) {
		if ( ! $attributes || array_values( $attributes ) !== $attributes ) {
			return Product_Export::error( 'attribute_set', __( 'Magento did not return a valid attribute set.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$values = $payload;
		foreach ( $payload['custom_attributes'] ?? array() as $attribute ) {
			$values[ $attribute['attribute_code'] ] = $attribute['value'];
		}
		foreach ( $attributes as $attribute ) {
			if ( ! is_array( $attribute ) || empty( $attribute['attribute_code'] ) || ! array_key_exists( 'is_required', $attribute ) ) {
				return Product_Export::error( 'attribute_set', __( 'Magento returned incomplete attribute metadata.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( ! empty( $attribute['apply_to'] ) && ! in_array( $payload['type_id'] ?? 'simple', $attribute['apply_to'], true ) ) {
				continue;
			}
			$code = $attribute['attribute_code'];
			// Magento populates its core creation/modification timestamps on save.
			if ( in_array( $code, array( 'created_at', 'updated_at' ), true ) && isset( $attribute['is_user_defined'] ) && in_array( $attribute['is_user_defined'], array( false, 0, '0' ), true ) ) {
				continue;
			}
			// Magento supplies defaults for omitted attributes during creation, including zero.
			$default = $attribute['default_value'] ?? null;
			if ( ! array_key_exists( $code, $values ) && ( is_string( $default ) || is_int( $default ) || is_float( $default ) ) && '' !== (string) $default ) {
				continue;
			}
			if ( ! empty( $attribute['is_required'] ) && ( ! isset( $values[ $code ] ) || '' === $values[ $code ] ) ) {
				// Set listings can omit catalog-specific applicability; fetch it before rejecting.
				if ( ! isset( $attribute['apply_to'] ) && $resolve_attribute ) {
					$full = $resolve_attribute( $code );
					if ( $full instanceof \WP_Error ) {
						return $full;
					}
					if ( ! is_array( $full ) || ( $full['attribute_code'] ?? null ) !== $code ) {
						return Product_Export::error( 'attribute_set', __( 'Magento returned incomplete attribute metadata.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
					}
					$valid = self::required_attributes( $payload, array( $full ) );
					if ( true !== $valid ) {
						return $valid;
					}
					continue;
				}
				return Product_Export::error( 'required_attribute', sprintf( /* translators: %s: required Magento attribute code. */ __( 'The chosen Magento attribute set requires "%s", which this export cannot supply. Choose a compatible set.', 'webkul-data-sync-for-magento-and-woocommerce' ), sanitize_text_field( $code ) ) );
			}
		}
		return true;
	}
}
