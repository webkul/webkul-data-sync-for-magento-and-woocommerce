<?php
/**
 * Connection-scoped defaults for new Magento products.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Resolve creation values without contacting or mutating either store. */
final class Export_Creation {
	/** Safe defaults: no guessed Magento IDs or weight units. */
	public static function defaults() {
		return array(
			'attribute_set_id'    => null,
			'weight_source'       => 'woocommerce',
			'magento_weight_unit' => '',
			'default_weight'      => null,
			'tax_classes'         => array(),
		);
	}

	/**
	 * Validate a complete creation configuration.
	 *
	 * @param mixed $config Configuration to validate.
	 * @return array|\WP_Error
	 */
	public static function validate( $config ) {
		$defaults = self::defaults();
		if ( ! is_array( $config ) || count( $config ) !== count( $defaults ) || array_diff_key( $defaults, $config ) || ( null !== $config['attribute_set_id'] && ! self::id( $config['attribute_set_id'], 1 ) ) || ! in_array( $config['weight_source'], array( 'woocommerce', 'manual' ), true ) || ! in_array( $config['magento_weight_unit'], array( '', 'kg', 'lbs' ), true ) || ! is_array( $config['tax_classes'] ) || count( $config['tax_classes'] ) > 100 || array_values( $config['tax_classes'] ) !== $config['tax_classes'] ) {
			return self::invalid();
		}
		if ( null !== $config['default_weight'] && ! self::valid_weight( $config['default_weight'] ) ) {
			return Product_Export::error( 'default_weight', __( 'Enter a default weight from 0 to 99999999.9999 with up to four decimal places, or leave it blank.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$seen = array();
		foreach ( $config['tax_classes'] as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== 3 || ! isset( $row['tax_status'], $row['tax_class'], $row['magento_id'] ) || ! in_array( $row['tax_status'], array( 'taxable', 'shipping', 'none' ), true ) || ! is_string( $row['tax_class'] ) || strlen( $row['tax_class'] ) > 200 || ! preg_match( '/^[a-z0-9_%\-]*$/D', $row['tax_class'] ) || ( 'taxable' !== $row['tax_status'] && '' !== $row['tax_class'] ) || ! self::id( $row['magento_id'], 0 ) ) {
				return self::invalid();
			}
			$key = $row['tax_status'] . ':' . $row['tax_class'];
			if ( isset( $seen[ $key ] ) ) {
				return self::invalid();
			}
			$seen[ $key ] = true;
		}
		return $config;
	}

	/**
	 * Bounded Magento integer identifier, preserving zero for None.
	 *
	 * @param mixed $value Identifier.
	 * @param int   $minimum Smallest allowed identifier.
	 * @return bool
	 */
	public static function id( $value, $minimum ) {
		return is_int( $value ) && $value >= $minimum && $value <= 2147483647;
	}

	/** Weights use the same decimal format as listing overrides. */
	private static function valid_weight( $weight ) {
		return is_string( $weight ) && preg_match( '/^\d{1,8}(?:\.\d{1,4})?$/D', $weight );
	}

	/**
	 * Inspect inherited values for the editor, keeping missing fields explicit.
	 *
	 * @param \WC_Product $product Source product.
	 * @param array       $config Validated creation settings.
	 * @param array       $overrides Explicit listing overrides.
	 * @return array
	 */
	public static function inspect( $product, array $config, array $overrides = array() ) {
		$values = array(
			'attribute_set_id' => $overrides['attribute_set_id'] ?? $config['attribute_set_id'],
			'tax_class_id'     => $overrides['tax_class_id'] ?? null,
			'weight'           => $overrides['weight'] ?? null,
		);
		$errors = array();
		$parent = $product instanceof \WC_Product_Variation ? wc_get_product( $product->get_parent_id() ) : false;
		if ( ! self::id( $values['attribute_set_id'], 1 ) ) {
			$errors['attribute_set_id'] = __( 'Choose a default Magento attribute set or enter a listing override.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		if ( null === $values['tax_class_id'] ) {
			$status = $product->get_tax_status( 'edit' );
			$class  = 'taxable' === $status ? $product->get_tax_class( 'edit' ) : '';
			if ( $parent && 'parent' === $class ) { $class = $parent->get_tax_class( 'edit' ); }
			foreach ( $config['tax_classes'] as $row ) {
				if ( $row['tax_status'] === $status && $row['tax_class'] === $class ) {
					$values['tax_class_id'] = $row['magento_id'];
					break;
				}
			}
		}
		if ( ! self::id( $values['tax_class_id'], 0 ) ) {
			$errors['tax_class_id'] = __( 'Map this product’s WooCommerce tax status/class or enter a tax-class override.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		if ( $product instanceof \WC_Product_Grouped ) {
			// Only the individual products ship.
			$values['weight'] = null;
			return array( 'values' => $values, 'errors' => $errors );
		}
		$weight = '';
		if ( null === $values['weight'] && 'woocommerce' === $config['weight_source'] ) {
			$weight = $product->get_weight( 'edit' );
			// Only an empty value inherits: an explicitly stored zero remains zero.
			if ( $parent && '' === $weight ) { $weight = $parent->get_weight( 'edit' ); }
			$from   = get_option( 'woocommerce_weight_unit', 'kg' );
			$to     = $config['magento_weight_unit'];
			if ( is_string( $weight ) && preg_match( '/^(?:\d+(?:\.\d*)?|\.\d+)$/D', $weight ) && in_array( $from, array( 'kg', 'g', 'lbs', 'oz' ), true ) && in_array( $to, array( 'kg', 'lbs' ), true ) ) {
				$converted = wc_get_weight( (float) $weight, $to, $from );
				if ( is_finite( $converted ) && $converted < 100000000 && ( 0.0 === (float) $weight || round( $converted, 4 ) > 0 ) ) {
					$values['weight'] = rtrim( rtrim( number_format( $converted, 4, '.', '' ), '0' ), '.' );
				}
			}
		}
		// The fallback is already in Magento units. Never mask a failed conversion.
		if ( null === $values['weight'] && '' === $weight ) {
			$values['weight'] = $config['default_weight'] ?? null;
		}
		if ( ! self::valid_weight( $values['weight'] ) ) {
			$errors['weight'] = null === $values['weight'] && '' === $weight
				? __( 'Set a default weight in Export Mapping or enter a weight in Edit listing.', 'webkul-data-sync-for-magento-and-woocommerce' )
				: __( 'Check the product weight and Magento weight unit, or enter a weight in Edit listing.', 'webkul-data-sync-for-magento-and-woocommerce' );
			$values['weight'] = null;
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Resolve required values for creation; updates do not call this method.
	 *
	 * @param \WC_Product $product Source product.
	 * @param array       $config Validated creation settings.
	 * @param array       $overrides Explicit listing overrides.
	 * @return array|\WP_Error
	 */
	public static function resolve( $product, array $config, array $overrides ) {
		$result = self::inspect( $product, $config, $overrides );
		return $result['errors'] ? Product_Export::error( 'creation', implode( ' ', $result['errors'] ) ) : $result['values'];
	}

	/** Configuration error safe for a REST response. */
	private static function invalid() {
		return Product_Export::error( 'creation_settings', __( 'Use valid export defaults, supported weight units and one mapping per WooCommerce tax status/class.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
}
