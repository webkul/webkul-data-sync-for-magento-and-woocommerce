<?php
/** Explicit directional category hierarchy contracts. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Mapping {
	public static function defaults() { return array( 'import' => array(), 'export' => array() ); }
	public static function error( $message ) { return new \WP_Error( 'wkmc_category_mapping', $message, array( 'status' => 400 ) ); }
	public static function id( $value, $zero = false ) {
		return ( is_int( $value ) || is_string( $value ) ) && preg_match( $zero ? '/^(0|[1-9][0-9]*)$/D' : '/^[1-9][0-9]*$/D', (string) $value ) && (int) $value <= 2147483647;
	}
	public static function validate( $config ) {
		if ( ! is_array( $config ) || array_diff( array_keys( $config ), array( 'import', 'export' ) ) || count( $config ) !== 2 ) { return self::error( __( 'Use separate import and export category mappings.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		foreach ( $config as $rows ) {
			if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 100 ) { return self::error( __( 'Use at most 100 category mappings per direction.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$by_id = array(); $destinations = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || count( $row ) !== 4 || ! isset( $row['source_id'], $row['destination_id'], $row['parent_id'], $row['name'] ) || ! is_int( $row['source_id'] ) || ! self::id( $row['source_id'] ) || ! is_int( $row['destination_id'] ) || ! self::id( $row['destination_id'], true ) || ! is_int( $row['parent_id'] ) || ! self::id( $row['parent_id'], true ) || ! is_string( $row['name'] ) || strlen( $row['name'] ) > 200 || sanitize_text_field( $row['name'] ) !== $row['name'] || ( ! $row['destination_id'] && '' === $row['name'] ) || isset( $by_id[ $row['source_id'] ] ) || ( $row['destination_id'] && isset( $destinations[ $row['destination_id'] ] ) ) ) {
					return self::error( __( 'Use unique category IDs, a destination name when creating, and a valid mapped parent.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				foreach ( $by_id as $other ) {
					if ( ! $row['destination_id'] && ! $other['destination_id'] && $row['parent_id'] === $other['parent_id'] && $row['name'] === $other['name'] ) { return self::error( __( 'Two source categories cannot create the same destination path.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				}
				$by_id[ $row['source_id'] ] = $row;
				if ( $row['destination_id'] ) { $destinations[ $row['destination_id'] ] = true; }
			}
			foreach ( $by_id as $id => $row ) {
				$seen = array();
				while ( $id ) {
					if ( isset( $seen[ $id ] ) || ! isset( $by_id[ $id ] ) ) { return self::error( __( 'Every parent must be mapped, and category mappings must not contain cycles.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
					$seen[ $id ] = true; $id = $by_id[ $id ]['parent_id'];
				}
			}
		}
		return $config;
	}
}
