<?php
/** Mapped product values and scoped connector ownership. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Attribute_Sync {
	public static function values( $value ) {
		if ( null === $value || '' === $value || array() === $value ) { return array(); }
		$values = is_array( $value ) ? $value : ( is_scalar( $value ) ? explode( ',', (string) $value ) : null );
		if ( null === $values ) { return Attribute_Mapping::error( __( 'Attribute values must contain option IDs.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$out = array();
		foreach ( $values as $id ) {
			if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) ) { return Attribute_Mapping::error( __( 'An attribute contains an invalid option ID.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$out[] = (string) $id;
		}
		return array_values( array_unique( $out ) );
	}

	private static function previous( $product, $direction, $scope ) {
		$previous = $product->get_meta( '_wkmc_attributes_' . $direction, true );
		return is_array( $previous ) && ( $previous['scope'] ?? '' ) === $scope ? $previous['values'] : array();
	}

	/** Preserve manual values and claim only values added by this connector. */
	public static function merge( array $current, array $desired, array $previous ) {
		$current = array_map( 'strval', $current );
		$desired = array_map( 'strval', $desired );
		$manual = array_diff( $current, array_map( 'strval', $previous ) );
		return array( 'values' => array_values( array_unique( array_merge( $manual, $desired ) ) ), 'owned' => array_values( array_diff( $desired, $manual ) ) );
	}

	/** Read-only preparation, before any WooCommerce writes. */
	public static function prepare_import( array $raw, array $config, $client, array &$skipped = array() ) {
		$custom = array_column( $raw['custom_attributes'] ?? array(), 'value', 'attribute_code' );
		$axes = array_column( $raw['extension_attributes']['configurable_product_options'] ?? array(), 'attribute_id' );
		$out = array();
		$rows = Attribute_Auto::import_rows( $raw, $config, $client, $skipped );
		if ( is_wp_error( $rows ) ) { return $rows; }
		foreach ( $rows as $row ) {
			if ( ! array_key_exists( $row['magento_code'], $custom ) ) { continue; }
			$metadata = $client->request( 'GET', '/V1/products/attributes/' . $row['magento_code'] );
			if ( is_wp_error( $metadata ) ) { return $metadata; }
			$valid = Attribute_Mapping::metadata( $row, $metadata );
			if ( is_wp_error( $valid ) ) { return $valid; }
			if ( in_array( (string) ( $metadata['attribute_id'] ?? '' ), array_map( 'strval', $axes ), true ) ) { continue; }
			$values = self::values( $custom[ $row['magento_code'] ] );
			if ( is_wp_error( $values ) ) { return $values; }
			if ( 'select' === $metadata['frontend_input'] && count( $values ) > 1 ) { return Attribute_Mapping::error( __( 'A dropdown attribute cannot contain multiple options.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$terms = array();
			foreach ( $values as $value ) {
				$term = Attribute_Mapping::option( $row, 'import', $value, $metadata );
				if ( is_wp_error( $term ) ) {
					// A partial multiselect would remove previously synced terms. Preserve the entire field.
					$skipped[] = $row['magento_code'];
					continue 2;
				}
				$terms[] = $term;
			}
			$out[] = array( 'row' => $row, 'terms' => $terms, 'source' => $values );
		}
		return $out;
	}

	/** Report attribute codes only, never source values or raw API errors. */
	public static function skipped_message( array $codes ) {
		$codes = array_unique( preg_grep( '/^[a-z][a-z0-9_]{0,63}$/D', $codes ) );
		if ( ! $codes ) {
			return '';
		}
		$names = implode( ', ', array_slice( $codes, 0, 10 ) );
		if ( count( $codes ) > 10 ) {
			/* translators: %d: number of additional skipped attributes. */
			$names .= ' ' . sprintf( __( 'and %d more', 'webkul-data-sync-for-magento-and-woocommerce' ), count( $codes ) - 10 );
		}
		/* translators: %s: Magento attribute codes. */
		return sprintf( __( 'Skipped %s because the attribute or its options had no unique match. Review Attribute Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ), $names );
	}

	/** Mutates only the in-memory product; caller performs guarded save. */
	public static function apply_import( $product, array $prepared, $scope, $identity, $guard ) {
		$attributes = $product->get_attributes();
		$owned = self::previous( $product, 'import', $scope );
		$key = 'wkmc_attribute_pending_' . hash( 'sha256', $identity );
		$pending = get_option( $key, array() );
		foreach ( $pending['owned'] ?? array() as $tax => $values ) { $owned[ $tax ] = array_values( array_unique( array_merge( $owned[ $tax ] ?? array(), $values ) ) ); }
		$prior = $owned;
		$reverse = self::previous( $product, 'export', $scope );
		if ( $pending ) { $reverse = array_replace( $reverse, $pending['reverse'] ?? array() ); }
		foreach ( $prepared as $entry ) {
			$row = $entry['row']; $tax = Attribute_Mapping::taxonomy( $row );
			$attribute = $attributes[ $tax ] ?? null;
			if ( $attribute && $attribute->get_variation() ) { continue; }
			$current = $attribute ? $attribute->get_options() : array();
			$merged = self::merge( $current, $entry['terms'], $owned[ $tax ] ?? array() );
			$owned[ $tax ] = $merged['owned'];
			// A confirmed source value is the baseline for reversing this same mapping.
			$reverse[ $row['magento_code'] ] = $entry['source'];
			if ( ! $merged['values'] ) { unset( $attributes[ $tax ] ); continue; }
			$attribute = $attribute ? clone $attribute : new \WC_Product_Attribute();
			$attribute->set_id( $row['woocommerce_id'] );
			$attribute->set_name( $tax );
			$attribute->set_options( array_map( 'intval', $merged['values'] ) );
			$attribute->set_visible( true );
			$attribute->set_variation( false );
			$attributes[ $tax ] = $attribute;
		}
		$product->set_attributes( $attributes );
		if ( $prepared || $pending ) {
			if ( ! $guard->owned() ) { return Attribute_Mapping::error( __( 'Attribute import ownership was lost. Retry the import.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$recovery = $prior;
			foreach ( $owned as $tax => $values ) { $recovery[ $tax ] = array_values( array_unique( array_merge( $recovery[ $tax ] ?? array(), $values ) ) ); }
			$recovery = array( 'owned' => $recovery, 'reverse' => $reverse );
			update_option( $key, $recovery, false );
			if ( get_option( $key ) !== $recovery ) { return Attribute_Mapping::error( __( 'Attribute recovery could not be saved. No product write was started.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$product->update_meta_data( '_wkmc_attributes_import', array( 'scope' => $scope, 'values' => $owned ) );
			$product->update_meta_data( '_wkmc_attributes_export', array( 'scope' => $scope, 'values' => $reverse ) );
			return true;
		}
		return false;
	}

	public static function confirm_import( $product, $identity, $guard ) {
		$expected = $product->get_meta( '_wkmc_attributes_import', true );
		if ( get_post_meta( $product->get_id(), '_wkmc_attributes_import', true ) !== $expected || get_post_meta( $product->get_id(), '_wkmc_attributes_export', true ) !== $product->get_meta( '_wkmc_attributes_export', true ) || ! $guard->owned() ) {
			return Attribute_Mapping::error( __( 'The product was saved but attribute ownership is pending. Retry the import to recover it.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$key = 'wkmc_attribute_pending_' . hash( 'sha256', $identity );
		delete_option( $key );
		return false === get_option( $key, false ) ? true : Attribute_Mapping::error( __( 'Attribute recovery cleanup is pending. Retry the import.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}

	/** Validate, merge and return Magento payload plus ownership for its write intent. */
	public static function prepare_export( $product, $remote, array $payload, array $config, $client, $scope ) {
		$owned = self::previous( $product, 'export', $scope );
		$reverse = self::previous( $product, 'import', $scope );
		$custom = array_column( $remote['custom_attributes'] ?? array(), 'value', 'attribute_code' );
		$attributes = $product->get_attributes();
		$updates = array(); $catalog = null;
		$rows = $config['product_attributes'] ?? array();
		$ordinary = array_filter( $attributes, static function ( $attribute ) { return ! $attribute->get_variation(); } );
		if ( $ordinary || array_filter( $reverse ) ) {
			$set = (int) ( $remote['attribute_set_id'] ?? $payload['attribute_set_id'] ?? 0 );
			$catalog = $client->request( 'GET', '/V1/products/attribute-sets/' . $set . '/attributes' );
			if ( is_wp_error( $catalog ) ) { return $catalog; }
			if ( ! is_array( $catalog ) ) { return Attribute_Mapping::error( __( 'Magento returned an invalid attribute set.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$rows = Attribute_Auto::export_rows( $product, $config, $catalog, $reverse );
			if ( is_wp_error( $rows ) ) { return $rows; }
		}
		foreach ( $rows as $row ) {
			$tax = Attribute_Mapping::taxonomy( $row ); $code = $row['magento_code'];
			$attribute = $attributes[ $tax ] ?? null;
			if ( $attribute && $attribute->get_variation() ) { continue; }
			// An absent local attribute clears values only if this connector previously managed them.
			if ( ! $attribute && empty( $owned[ $code ] ) ) { continue; }
			if ( null === $catalog ) {
				$set = (int) ( $remote['attribute_set_id'] ?? $payload['attribute_set_id'] ?? 0 );
				$catalog = $client->request( 'GET', '/V1/products/attribute-sets/' . $set . '/attributes' );
				if ( is_wp_error( $catalog ) ) { return $catalog; }
			}
			if ( ! in_array( $code, array_column( $catalog, 'attribute_code' ), true ) ) {
				/* translators: %s: Mapped Magento attribute code. */
				return Attribute_Mapping::error( sprintf( __( 'Mapped attribute "%s" is not in the Magento product attribute set.', 'webkul-data-sync-for-magento-and-woocommerce' ), $code ) );
			}
			$metadata = $client->request( 'GET', '/V1/products/attributes/' . $code );
			if ( is_wp_error( $metadata ) ) { return $metadata; }
			$valid = Attribute_Mapping::metadata( $row, $metadata );
			if ( is_wp_error( $valid ) ) { return $valid; }
			$desired = array();
			foreach ( $attribute ? $attribute->get_options() : array() as $term ) {
				$value = Attribute_Mapping::option( $row, 'export', $term, $metadata );
				if ( is_wp_error( $value ) ) { return $value; }
				$desired[] = $value;
			}
			$current = self::values( $custom[ $code ] ?? null );
			if ( is_wp_error( $current ) ) { return $current; }
			$merged = self::merge( $current, $desired, $owned[ $code ] ?? array() );
			if ( ( 'select' === $metadata['frontend_input'] && count( $merged['values'] ) > 1 ) || ( ! empty( $metadata['is_required'] ) && ! $merged['values'] ) ) {
				/* translators: %s: Magento attribute code. */
				return Attribute_Mapping::error( sprintf( __( 'Attribute "%s" cannot be cleared or replaced without conflicting with its required setting or manual destination value.', 'webkul-data-sync-for-magento-and-woocommerce' ), $code ) );
			}
			$updates[ $code ] = implode( ',', $merged['values'] );
			$owned[ $code ] = $merged['owned'];
			$reverse[ $tax ] = array_map( 'strval', $attribute ? $attribute->get_options() : array() );
		}
		if ( $updates ) {
			$values = array_column( $payload['custom_attributes'] ?? array(), 'value', 'attribute_code' );
			$payload['custom_attributes'] = array();
			foreach ( array_replace( $values, $updates ) as $code => $value ) { $payload['custom_attributes'][] = array( 'attribute_code' => $code, 'value' => $value ); }
		}
		return array( 'payload' => $payload, 'ownership' => array( 'scope' => $scope, 'values' => $owned ), 'import_ownership' => array( 'scope' => $scope, 'values' => $reverse ) );
	}
}
