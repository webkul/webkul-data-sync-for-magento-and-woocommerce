<?php
/** Validate and freeze an explicit selection before creating a job. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
final class Product_Selection {
	const API_VERSION = 1;
	public static function resolve( $ids, array $account, $direction, array $config = array() ) {
		if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 100 || count( array_unique( $ids, SORT_REGULAR ) ) !== count( $ids ) ) { return self::error(); }
		$rows = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || ! current_user_can( 'edit_post', $id ) ) { return self::error(); }
			$p = wc_get_product( $id );
			if ( ! $p || ! Product_Types::can_queue( $p, $direction, $config ) || '' === $p->get_sku() || in_array( $p->get_status(), array( 'trash', 'auto-draft' ), true ) ) { return self::error(); }
			$source = $id;
			if ( 'export' === $direction ) {
				if ( ! Export_List::is_native( $p ) ) { return self::error(); }
			} else {
				$link = ( new Object_Map() )->for_local( $account, $id );
				if ( is_wp_error( $link ) ) { return $link; }
				$owner = $account['id'] . ':' . $account['store_code'] . ':' . ( $link['remote_id'] ?? '' );
				if ( ! $link || $p->get_meta( '_wkmc_import_identity', true ) !== $owner || $p->get_meta( '_wkmc_import_scope', true ) !== $owner || $link['sku'] !== $p->get_sku() ) { return self::error(); }
				$source = (int) $link['remote_id'];
			}
			$rows[] = array( 'id' => $source, 'local_id' => $id, 'sku' => $p->get_sku(), 'name' => $p->get_name(), 'type_id' => 'import' === $direction && $p->is_type( 'variable' ) ? 'configurable' : $p->get_type() );
		}
		return $rows;
	}
	public static function error() { return new \WP_Error( 'wkmc_product_selection', __( 'Select 1–100 distinct, supported products that you can edit. Reload the list if a product changed.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) ); }
}
