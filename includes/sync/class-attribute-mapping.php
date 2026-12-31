<?php
/** Shared, reversible attribute and option identities. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Attribute_Mapping {
	/** System fields have dedicated sync policies and must never be overwritten here. */
	public static function supported( array $attribute ) {
		$code = $attribute['attribute_code'] ?? '';
		return is_string( $code ) && preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $code ) && ! in_array( $code, array( 'sku', 'name', 'price', 'special_price', 'special_from_date', 'special_to_date', 'description', 'short_description', 'weight', 'status', 'visibility', 'tax_class_id', 'category_ids', 'quantity_and_stock_status', 'url_key', 'url_path', 'image', 'small_image', 'thumbnail', 'media_gallery', 'options_container', 'required_options', 'has_options', 'tags' ), true ) && in_array( $attribute['frontend_input'] ?? '', array( 'select', 'multiselect' ), true );
	}

	public static function error( $message ) {
		return new \WP_Error( 'wkmc_attribute_mapping', $message, array( 'status' => 400 ) );
	}

	public static function taxonomy( array $row ) {
		$name = wc_attribute_taxonomy_name_by_id( $row['woocommerce_id'] );
		return $name && taxonomy_exists( $name ) ? $name : '';
	}

	public static function validate( $rows ) {
		if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 100 ) { return self::error( __( 'Use up to 100 attribute mapping pairs.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$woo = $magento = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== 3 || ! is_int( $row['woocommerce_id'] ?? null ) || $row['woocommerce_id'] < 1 || ! self::supported( array( 'attribute_code' => $row['magento_code'] ?? '', 'frontend_input' => 'select' ) ) || ! is_array( $row['options'] ?? null ) || array_values( $row['options'] ) !== $row['options'] || count( $row['options'] ) > 1000 || ! self::taxonomy( $row ) || isset( $woo[ $row['woocommerce_id'] ] ) || isset( $magento[ $row['magento_code'] ] ) ) {
				return self::error( __( 'Map each existing WooCommerce attribute and supported Magento attribute only once.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$woo[ $row['woocommerce_id'] ] = $magento[ $row['magento_code'] ] = true;
			$local = $remote = array();
			foreach ( $row['options'] as $option ) {
				if ( ! is_array( $option ) || count( $option ) !== 2 || ! is_int( $option['woocommerce_id'] ?? null ) || ! is_string( $option['magento_id'] ?? null ) || ! preg_match( '/^[1-9][0-9]{0,9}$/D', $option['magento_id'] ) || ! term_exists( $option['woocommerce_id'], self::taxonomy( $row ) ) || isset( $local[ $option['woocommerce_id'] ] ) || isset( $remote[ $option['magento_id'] ] ) ) {
					return self::error( __( 'Map each existing attribute option only once on each side.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$local[ $option['woocommerce_id'] ] = $remote[ $option['magento_id'] ] = true;
			}
		}
		return $rows;
	}

	public static function find( array $config, $key, $value ) {
		foreach ( $config['product_attributes'] ?? array() as $row ) {
			if ( $row[ $key ] === $value ) { return $row; }
		}
		return null;
	}

	/** Validate current metadata; stale saved options must not be silently reinterpreted. */
	public static function metadata( array $row, array $attribute, $variation = false ) {
		if ( ( $attribute['attribute_code'] ?? '' ) !== $row['magento_code'] || ! self::supported( $attribute ) || ( $variation && ( 'select' !== $attribute['frontend_input'] || 'global' !== ( $attribute['scope'] ?? '' ) ) ) ) {
			/* translators: %s: Magento attribute code. */
			return self::error( sprintf( __( 'Attribute "%s" is missing or has an incompatible type or scope.', 'webkul-data-sync-for-magento-and-woocommerce' ), $row['magento_code'] ) );
		}
		$ids = array_column( $attribute['options'] ?? array(), 'value' );
		foreach ( $row['options'] as $option ) {
			if ( ! in_array( $option['magento_id'], array_map( 'strval', $ids ), true ) || ! term_exists( $option['woocommerce_id'], self::taxonomy( $row ) ) ) {
				/* translators: %s: Magento attribute code. */
				return self::error( sprintf( __( 'Options for "%s" changed. Reload Attribute Mapping and save valid option pairs.', 'webkul-data-sync-for-magento-and-woocommerce' ), $row['magento_code'] ) );
			}
		}
		return true;
	}

	public static function option( array $row, $direction, $value, array $metadata = array() ) {
		foreach ( $row['options'] as $option ) {
			if ( (string) $option[ 'import' === $direction ? 'magento_id' : 'woocommerce_id' ] === (string) $value ) {
				return $option[ 'import' === $direction ? 'woocommerce_id' : 'magento_id' ];
			}
		}
		$display = (string) $value;
		if ( $metadata ) {
			$tax = self::taxonomy( $row );
			$terms = $tax ? get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 1001 ) ) : array();
			if ( is_wp_error( $terms ) ) { return $terms; }
			if ( count( $terms ) > 1000 ) { return self::error( __( 'This attribute exceeds the supported 1,000-option limit.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$options = array_values( array_filter( $metadata['options'] ?? array(), static function ( $option ) { return isset( $option['value'], $option['label'] ) && preg_match( '/^[1-9][0-9]*$/D', (string) $option['value'] ); } ) );
			$matches = array();
			if ( 'import' === $direction ) {
				$source = array_values( array_filter( $options, static function ( $option ) use ( $value ) { return (string) $option['value'] === (string) $value; } ) );
				if ( count( $source ) === 1 ) {
					$display = $source[0]['label'];
					$same_label = array_filter( $options, static function ( $option ) use ( $display ) { return $option['label'] === $display; } );
					if ( count( $same_label ) !== 1 ) {
						/* translators: %s: Magento attribute option label. */
						return self::error( sprintf( __( 'Option label "%s" is ambiguous in Magento. Add explicit option pairs in Attribute Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ), $display ) );
					}
					foreach ( $terms as $term ) { if ( $term->name === $source[0]['label'] ) { $matches[] = (int) $term->term_id; } }
				}
				$reserved = array_column( $row['options'], 'woocommerce_id' );
			} else {
				$source = array_values( array_filter( $terms, static function ( $term ) use ( $value ) { return (int) $term->term_id === (int) $value; } ) );
				if ( count( $source ) === 1 ) {
					$display = $source[0]->name;
					$same_label = array_filter( $terms, static function ( $term ) use ( $display ) { return $term->name === $display; } );
					if ( count( $same_label ) !== 1 ) {
						/* translators: %s: WooCommerce attribute term name. */
						return self::error( sprintf( __( 'Option label "%s" is ambiguous in WooCommerce. Add explicit option pairs in Attribute Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ), $display ) );
					}
					foreach ( $options as $option ) { if ( $option['label'] === $source[0]->name ) { $matches[] = (string) $option['value']; } }
				}
				$reserved = array_column( $row['options'], 'magento_id' );
			}
			if ( count( $matches ) === 1 && ! in_array( $matches[0], $reserved, true ) ) { return $matches[0]; }
		}
		/* translators: 1: Source option label or ID, 2: Magento attribute code. */
		return self::error( sprintf( __( 'Option "%1$s" for attribute "%2$s" has no unique available label match. Add an option pair in Attribute Mapping before synchronizing.', 'webkul-data-sync-for-magento-and-woocommerce' ), $display, $row['magento_code'] ) );
	}
}
