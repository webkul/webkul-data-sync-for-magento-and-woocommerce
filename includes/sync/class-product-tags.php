<?php
/** Additive product tag synchronization. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Product_Tags {
	const LIMIT = 100;
	public static function defaults() { return array( 'import' => array( 'enabled' => false ), 'export' => array( 'enabled' => false ) ); }
	public static function enabled( array $config, $direction ) { return true === ( $config['tags'][ $direction ]['enabled'] ?? false ); }
	public static function valid( $policy ) {
		if ( ! is_array( $policy ) || count( $policy ) !== 2 ) { return false; }
		foreach ( array( 'import', 'export' ) as $direction ) {
			$row = $policy[ $direction ] ?? null;
			if ( ! is_array( $row ) || count( $row ) !== 1 || ! isset( $row['enabled'] ) || ! is_bool( $row['enabled'] ) ) { return false; }
		}
		return true;
	}
	private static function error( $message ) { return new \WP_Error( 'wkmc_product_tags', $message, array( 'status' => 400 ) ); }
	private static function ids( array $product ) {
		$value = ''; $seen = false;
		$attributes = $product['custom_attributes'] ?? array();
		if ( ! is_array( $attributes ) || array_values( $attributes ) !== $attributes ) { return self::error( __( 'Magento returned invalid product attributes for tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		foreach ( $attributes as $attribute ) {
			if ( ! is_array( $attribute ) ) { return self::error( __( 'Magento returned invalid product attributes for tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( 'tags' !== ( $attribute['attribute_code'] ?? '' ) ) { continue; }
			if ( $seen ) { return self::error( __( 'Magento returned duplicate tags attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$seen = true; $value = $attribute['value'] ?? '';
		}
		if ( null === $value || '' === $value || array() === $value ) { return array(); }
		if ( is_string( $value ) ) { $value = explode( ',', $value ); }
		if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > self::LIMIT ) { return self::error( __( 'Magento returned invalid product tags or more than 100 tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$result = array();
		foreach ( $value as $id ) {
			if ( ( ! is_string( $id ) && ! is_int( $id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) ) { return self::error( __( 'Magento returned an invalid tag option ID.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$result[] = (string) $id;
		}
		return array_values( array_unique( $result ) );
	}
	/** Read current scoped option metadata and verify set membership before touching products. */
	private static function options( array $product, $client ) {
		$set = $product['attribute_set_id'] ?? 0;
		if ( ! is_numeric( $set ) || (int) $set < 1 || (string) (int) $set !== (string) $set ) { return self::error( __( 'A valid Magento attribute set is required for product tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$attributes = $client->request( 'GET', '/V1/products/attribute-sets/' . (int) $set . '/attributes' );
		if ( is_wp_error( $attributes ) ) { return $attributes; }
		$matches = array_values( array_filter( is_array( $attributes ) ? $attributes : array(), static function ( $row ) { return is_array( $row ) && 'tags' === ( $row['attribute_code'] ?? '' ); } ) );
		if ( count( $matches ) !== 1 ) { return self::error( __( 'Add the Magento tags attribute to this product attribute set before synchronizing tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$attribute = $client->request( 'GET', '/V1/products/attributes/tags' );
		if ( is_wp_error( $attribute ) ) {
			return 'wkmc_http_404' === $attribute->get_error_code() ? self::error( __( 'Create a Multiple Select product attribute with code tags in Magento before synchronizing tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) : $attribute;
		}
		if ( ! is_array( $attribute ) || 'tags' !== ( $attribute['attribute_code'] ?? '' ) || 'multiselect' !== ( $attribute['frontend_input'] ?? '' ) || ! is_array( $attribute['options'] ?? null ) ) { return self::error( __( 'Magento tags must be a Multiple Select product attribute.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( ! empty( $attribute['apply_to'] ) && ( ! is_array( $attribute['apply_to'] ) || ! in_array( $product['type_id'] ?? '', $attribute['apply_to'], true ) ) ) { return self::error( __( 'The Magento tags attribute does not support this product type.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$options = array();
		foreach ( $attribute['options'] as $row ) {
			if ( ! is_array( $row ) ) { return self::error( __( 'Magento returned invalid tag options.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( is_array( $row ) && '' === ( $row['value'] ?? null ) ) { continue; }
			$id = $row['value'] ?? null; $label = $row['label'] ?? null;
			if ( ( ! is_string( $id ) && ! is_int( $id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) || ! is_string( $label ) || '' === trim( $label ) || strlen( $label ) > 200 || sanitize_text_field( $label ) !== $label || isset( $options[ $id ] ) ) { return self::error( __( 'Magento returned invalid or duplicate tag options.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$options[ (string) $id ] = $label;
		}
		return $options;
	}
	public static function import_labels( array $raw, $client ) {
		$ids = self::ids( $raw );
		if ( is_wp_error( $ids ) || ! $ids ) { return $ids; }
		$options = self::options( $raw, $client );
		if ( is_wp_error( $options ) ) { return $options; }
		$labels = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $options[ $id ] ) || count( array_keys( $options, $options[ $id ], true ) ) !== 1 ) { return self::error( __( 'A Magento tag option is missing or its label is ambiguous.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$labels[] = $options[ $id ];
		}
		return $labels;
	}
	/** Set WooCommerce tag IDs on the product before its existing guarded save. */
	public static function assign( $product, array $labels, $guard ) {
		if ( ! $labels ) { return true; }
		if ( count( $labels ) > self::LIMIT || ! current_user_can( 'assign_product_terms' ) || ! $guard->owned() ) { return self::error( __( 'Product tag assignment permission or operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$ids = $product->get_tag_ids( 'edit' );
		foreach ( $labels as $label ) {
			if ( ! is_string( $label ) || '' === trim( $label ) || strlen( $label ) > 200 || sanitize_text_field( $label ) !== $label ) { return self::error( __( 'Invalid product tag label.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$term = term_exists( $label, 'product_tag' );
			if ( ! $term ) {
				if ( ! $guard->owned() || ! current_user_can( 'manage_product_terms' ) ) { return self::error( __( 'You do not have permission to create product tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$term = wp_insert_term( $label, 'product_tag' );
				if ( is_wp_error( $term ) && 'term_exists' === $term->get_error_code() ) { $term = array( 'term_id' => $term->get_error_data() ); }
			}
			if ( is_wp_error( $term ) ) { return $term; }
			$found = get_term( (int) ( $term['term_id'] ?? 0 ), 'product_tag' );
			if ( ! $found || is_wp_error( $found ) || wp_specialchars_decode( $found->name, ENT_QUOTES ) !== $label ) { return self::error( __( 'A WooCommerce tag has a conflicting label or slug. Match the tag names before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$ids[] = (int) $found->term_id;
		}
		if ( ! $guard->owned() ) { return self::error( __( 'Product tag operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$product->set_tag_ids( array_values( array_unique( $ids ) ) );
		return true;
	}
	/** Merge tags into the existing product write; never create Magento attribute options. */
	public static function export_payload( $product, ?array $remote, array $payload, $client ) {
		if ( $product->is_type( 'variation' ) ) { return $payload; }
		$tag_ids = $product->get_tag_ids( 'edit' );
		if ( ! $tag_ids ) { return $payload; }
		if ( count( $tag_ids ) > self::LIMIT ) { return self::error( __( 'A product can synchronize up to 100 tags.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$identity = $remote ?? $payload;
		$options = self::options( $identity, $client );
		if ( is_wp_error( $options ) ) { return $options; }
		$ids = $remote ? self::ids( $remote ) : array();
		if ( is_wp_error( $ids ) ) { return $ids; }
		foreach ( $ids as $id ) { if ( ! isset( $options[ $id ] ) ) { return self::error( __( 'Magento has an unknown destination tag option. Review the product before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } }
		foreach ( $tag_ids as $id ) {
			$term = get_term( $id, 'product_tag' );
			if ( ! $term || is_wp_error( $term ) ) { return self::error( __( 'A WooCommerce product tag could not be read.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$matches = array_keys( $options, wp_specialchars_decode( $term->name, ENT_QUOTES ), true );
			if ( count( $matches ) !== 1 ) { return self::error( sprintf( /* translators: %s: tag name. */ __( 'Magento tags must contain exactly one option named "%s". Add or correct it before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ), $term->name ) ); }
			$ids[] = (string) $matches[0];
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::LIMIT ) { return self::error( __( 'The combined destination tags exceed 100 options.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$custom = $payload['custom_attributes'] ?? array();
		$custom = array_values( array_filter( $custom, static function ( $row ) { return 'tags' !== ( $row['attribute_code'] ?? '' ); } ) );
		$custom[] = array( 'attribute_code' => 'tags', 'value' => implode( ',', $ids ) );
		$payload['custom_attributes'] = $custom;
		return $payload;
	}
}
