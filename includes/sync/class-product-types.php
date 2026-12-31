<?php
/** Fail-closed product type extension bridge (grouped, virtual, downloadable). @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

final class Product_Types {
	const API_VERSION = 1;

	public static function unavailable() {
		return new \WP_Error(
			'wkmc_product_types_provider',
			__( 'The saved product type provider is unavailable or invalid.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			array( 'status' => 409 )
		);
	}

	public static function enabled( array $config ) {
		return ! empty( $config['product_types'] );
	}

	public static function validate( $rules ) {
		return array() === $rules ? true : apply_filters( 'wkmc_validate_product_types', self::unavailable(), $rules );
	}

	public static function supports_import( $type, array $config ) {
		$rules = $config['product_types'] ?? array();
		if ( array() === $rules ) {
			return false;
		}
		return (bool) apply_filters( 'wkmc_supports_import_product_type', false, $type, $rules );
	}

	/** Lite queues physical products. Grouped parents also require an active adapter. */
	public static function can_queue( $product, $direction, array $config ) {
		if ( 'export' === $direction && $product->is_type( 'grouped' ) ) {
			return self::supports_export( $product, $config );
		}
		return $product->is_type( array( 'simple', 'variable' ) ) && ! $product->is_virtual() && ! $product->is_downloadable();
	}

	public static function supports_export( $product, array $config ) {
		$rules = $config['product_types'] ?? array();
		if ( array() === $rules ) {
			return false;
		}
		return (bool) apply_filters( 'wkmc_supports_export_product_type', false, $product, $rules );
	}

	public static function magento_type( $product, array $config ) {
		if ( $product->is_type( 'variable' ) ) {
			return 'configurable';
		}
		$rules = $config['product_types'] ?? array();
		if ( array() === $rules ) {
			return 'simple';
		}
		return (string) apply_filters( 'wkmc_export_magento_type', 'simple', $product, $rules );
	}

	public static function import( array $raw, array $account, array $config, $timezone, Operation_Lock $guard, $client, $update_id = 0, ?callable $import_product = null ) {
		$rules = $config['product_types'] ?? array();
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_import_product_type', self::unavailable(), $raw, $account, $config, $timezone, $guard, $client, $update_id, $import_product );
	}

	public static function export_grouped( $product, array $input, array $account, array $config, $client, callable $callback ) {
		$rules = $config['product_types'] ?? array();
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_export_grouped_product', self::unavailable(), $product, $input, $account, $config, $client, $callback );
	}

	public static function export_payload( array $payload, $product, $remote, array $config ) {
		$rules = $config['product_types'] ?? array();
		if ( array() === $rules ) {
			return $payload;
		}
		$valid = self::validate( $rules );
		if ( true !== $valid ) {
			return is_wp_error( $valid ) ? $valid : self::unavailable();
		}
		return apply_filters( 'wkmc_export_product_type_payload', $payload, $product, $remote, $rules );
	}
}

