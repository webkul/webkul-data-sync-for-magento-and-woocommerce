<?php
/** Fail-closed price transformation bridge. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
final class Product_Pricing {
	const API_VERSION = 1;
	public static function unavailable() { return new \WP_Error( 'wkmc_pricing_provider', __( 'The saved pricing rule provider is unavailable or invalid.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) ); }
	public static function validate( $rules ) {
		return array() === $rules ? true : apply_filters( 'wkmc_validate_pricing_rules', self::unavailable(), $rules );
	}
	public static function apply( $fields, $config, $direction ) {
		$rules = $config['pricing_rules'] ?? array();
		if ( array() === $rules ) { return $fields; }
		$valid = self::validate( $rules );
		if ( true !== $valid ) { return is_wp_error( $valid ) ? $valid : self::unavailable(); }
		return apply_filters( 'wkmc_adjust_product_prices', self::unavailable(), $fields, $rules, $direction );
	}
}
