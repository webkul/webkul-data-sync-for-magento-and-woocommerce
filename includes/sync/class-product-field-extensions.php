<?php
/** Fail-closed extension hooks for additional product fields. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
final class Product_Field_Extensions {
	const API_VERSION = 1;
	public static function unavailable() { return new \WP_Error( 'wkmc_field_extension', __( 'The saved advanced field provider is unavailable or its configuration is invalid.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) ); }
	public static function validate( array $config ) {
		$fields = $config['field_extensions'] ?? array();
		if ( array() === $fields ) { return true; }
		if ( ! is_array( $fields ) ) { return self::unavailable(); }
		return apply_filters( 'wkmc_validate_product_fields', self::unavailable(), $fields, $config );
	}
	public static function prepare_import( $raw, $config, $account ) {
		if ( empty( $config['field_extensions'] ) ) { return array(); }
		return apply_filters( 'wkmc_prepare_product_fields_import', self::unavailable(), $raw, $config, $account );
	}
	public static function apply_import( $product, $plan ) {
		if ( ! $plan ) { return false; }
		return apply_filters( 'wkmc_apply_product_fields_import', self::unavailable(), $product, $plan );
	}
	public static function export( $payload, $product, $remote, $config, $client ) {
		if ( empty( $config['field_extensions'] ) ) { return $payload; }
		return apply_filters( 'wkmc_product_fields_export', self::unavailable(), $payload, $product, $remote, $config, $client );
	}
}
