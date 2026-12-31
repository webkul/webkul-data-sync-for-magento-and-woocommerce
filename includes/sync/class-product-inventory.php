<?php
/** Fail-closed MSI and inventory policy bridge. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Product_Inventory {
	const API_VERSION = 1;

	public static function unavailable() {
		return new \WP_Error(
			'wkmc_inventory_provider',
			__( 'The saved inventory rule provider is unavailable or invalid.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			array( 'status' => 409 )
		);
	}

	public static function enabled( array $config ) {
		return ! empty( $config['inventory_rules'] );
	}

	public static function validate( $rules ) {
		return array() === $rules ? true : apply_filters( 'wkmc_validate_inventory_rules', self::unavailable(), $rules );
	}

	public static function prepare_import( array $raw, array $config, $client ) {
		$rules = $config['inventory_rules'] ?? array();
		if ( array() === $rules ) {
			return $raw;
		}
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_prepare_inventory_import', self::unavailable(), $raw, $rules, $client );
	}

	public static function apply_import( $product, array $raw, array $config ) {
		$rules = $config['inventory_rules'] ?? array();
		if ( array() === $rules ) {
			return false;
		}
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_apply_inventory_import', self::unavailable(), $product, $raw, $rules );
	}

	public static function validate_export( $product, $remote, array $config ) {
		$rules = $config['inventory_rules'] ?? array();
		if ( array() === $rules ) {
			return false;
		}
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_validate_inventory_export', self::unavailable(), $product, $remote, $rules );
	}

	public static function apply_export( $product, array $remote, array $config, $client ) {
		$rules = $config['inventory_rules'] ?? array();
		if ( array() === $rules ) {
			return true;
		}
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_apply_inventory_export', self::unavailable(), $product, $remote, $rules, $client );
	}
}

