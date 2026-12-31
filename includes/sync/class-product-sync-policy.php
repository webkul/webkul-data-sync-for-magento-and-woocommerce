<?php
/** Optional product eligibility policy shared by all workers. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
final class Product_Sync_Policy {
	const API_VERSION = 1;
	/** A partially written group must remain reviewable, not terminal skipped. */
	public static function skippable( $error ) {
		return is_wp_error( $error ) && 'wkmc_product_excluded' === $error->get_error_code() && empty( $error->get_error_data()['partial'] );
	}
	public static function check( array $account, $direction, array $identity ) {
		$allowed = apply_filters( 'wkmc_product_sync_allowed', true, $account, $direction, $identity );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		return true === $allowed ? true : new \WP_Error( 'wkmc_product_excluded', __( 'Product excluded from synchronization for this account and direction.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
	}
}
