<?php
/**
 * Explicit, direction-specific product publication policy.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Resolve status without reading or changing products. */
final class Publication_Status {
	/** @return array Safe policy for either direction. */
	public static function defaults() {
		return array( 'new_products' => 'review', 'update_existing' => false );
	}

	/**
	 * Validate a complete direction policy.
	 *
	 * @param mixed $policy Policy input.
	 * @return bool
	 */
	public static function valid( $policy ) {
		return is_array( $policy ) && count( $policy ) === 2 && isset( $policy['new_products'], $policy['update_existing'] ) && in_array( $policy['new_products'], array( 'review', 'match_source' ), true ) && is_bool( $policy['update_existing'] );
	}

	/**
	 * Null means preserve the destination status; malformed source fails closed.
	 *
	 * @param string $direction Import or export.
	 * @param mixed  $source Source publication status.
	 * @param bool   $creating Whether creating a new product.
	 * @param array  $policy Validated direction policy.
	 * @return string|int|null|\WP_Error
	 */
	public static function resolve( $direction, $source, $creating, array $policy ) {
		if ( ! in_array( $direction, array( 'import', 'export' ), true ) || ! self::valid( $policy ) ) {
			return new \WP_Error( 'wkmc_publication_policy', __( 'Save valid product status settings before synchronizing.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( ! $creating && ! $policy['update_existing'] ) {
			return null;
		}
		if ( $creating && 'review' === $policy['new_products'] ) {
			return 'import' === $direction ? 'draft' : 2;
		}
		if ( 'import' === $direction && in_array( $source, array( 1, 2 ), true ) ) {
			return 1 === $source ? 'publish' : 'draft';
		}
		if ( 'export' === $direction && in_array( $source, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
			return 'publish' === $source ? 1 : 2;
		}
		return new \WP_Error( 'wkmc_publication_source', __( 'Source product status is missing or unsupported. No publication status can be matched; review the source product or use Create for review.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
	}
}
