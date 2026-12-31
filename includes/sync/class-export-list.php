<?php
/**
 * Local export catalogue and per-product listing values.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Reads never contact Magento. */
final class Export_List {
	/**
	 * Exclude confirmed imports and historical links without export provenance.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function is_native( $product ) {
		$account = ( new \Webkul\MagentoConnector\Accounts\Account_Repository() )->get();
		$scope = $product->get_meta( '_wkmc_export_scope', true );
		$prefix = ( $account['id'] ?? '' ) . ':' . ( $account['store_code'] ?? '' ) . ':';
		if ( $scope && ( ! is_string( $scope ) || 0 !== strpos( $scope, $prefix ) ) ) { return false; }
		$owner = $product->get_meta( '_wkmc_import_identity', true );
		return ! $product->get_meta( '_wkmc_import_scope', true ) && ( ! $owner || $owner === $product->get_meta( '_wkmc_export_scope', true ) );
	}

	/**
	 * Read values only for their saved store.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $account Connection.
	 * @return array
	 */
	public static function listing( $product, array $account ) {
		$saved = $product->get_meta( '_wkmc_export_listing', true );
		return is_array( $saved ) && ( $saved['scope'] ?? '' ) === ( $account['id'] ?? '' ) . ':' . ( $account['store_code'] ?? '' ) && is_array( $saved['values'] ?? null ) ? $saved['values'] : array();
	}

	/**
	 * Paginate local WooCommerce-origin products with confirmed scoped status.
	 *
	 * @param array  $account Connection.
	 * @param int    $page Page.
	 * @param int    $per_page Page size.
	 * @param string $search Name or SKU.
	 * @param string $status Status filter.
	 * @return array|\WP_Error
	 */
	public function products( array $account, $page, $per_page, $search, $status ) {
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$scope = ( $account['id'] ?? '' ) . ':' . ( $account['store_code'] ?? '' ) . ':';

		// As in WP_Query, count the full filtered result before applying the page limit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Export status spans live product metadata and connector links.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT SQL_CALC_FOUND_ROWS catalogue.ID, catalogue.status
				FROM (
					SELECT p.ID, CASE
						WHEN EXISTS (
							SELECT 1 FROM %i i WHERE i.post_id = p.ID
							AND i.meta_key IN ('_wkmc_export_intent', '_wkmc_variable_export_pending', '_wkmc_variable_export_progress')
							AND i.meta_value <> ''
						) THEN 'needs_review'
						WHEN EXISTS (
							SELECT 1 FROM %i m INNER JOIN %i e ON e.post_id = m.local_id
							AND e.meta_key = '_wkmc_export_scope'
							AND e.meta_value = CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id)
							WHERE m.local_id = p.ID AND m.connection_id = %s AND m.scope_key = %s AND m.entity_type = 'product'
						) THEN 'exported'
						ELSE 'not_exported'
					END AS status
					FROM %i p
					WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
					AND NOT EXISTS (
						SELECT 1 FROM %i i WHERE i.post_id = p.ID AND i.meta_key = '_wkmc_import_scope' AND i.meta_value <> ''
					)
					AND NOT EXISTS (
						SELECT 1 FROM %i o WHERE o.post_id = p.ID AND o.meta_key = '_wkmc_import_identity' AND o.meta_value <> ''
						AND NOT EXISTS (
							SELECT 1 FROM %i e WHERE e.post_id = p.ID AND e.meta_key = '_wkmc_export_scope' AND e.meta_value = o.meta_value
						)
					)
					AND NOT EXISTS (
						SELECT 1 FROM %i x WHERE x.post_id = p.ID AND x.meta_key = '_wkmc_export_scope'
						AND x.meta_value <> '' AND x.meta_value NOT LIKE %s
					)
					AND ( %s = '' OR p.post_title LIKE %s OR EXISTS (
						SELECT 1 FROM %i s WHERE s.post_id = p.ID AND s.meta_key = '_sku' AND s.meta_value LIKE %s
					) )
				) AS catalogue
				WHERE ( %s = '' OR catalogue.status = %s )
				ORDER BY catalogue.ID DESC LIMIT %d OFFSET %d",
				$wpdb->postmeta,
				$wpdb->prefix . 'wkmc_object_map',
				$wpdb->postmeta,
				$account['id'] ?? '',
				$account['store_code'] ?? '',
				$wpdb->posts,
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->esc_like( $scope ) . '%',
				$search,
				$like,
				$wpdb->postmeta,
				$like,
				$status,
				$status,
				$per_page,
				( $page - 1 ) * $per_page
			),
			ARRAY_A
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This must immediately follow the paginated query on the same connection.
		$total = $wpdb->last_error ? null : $wpdb->get_var( 'SELECT FOUND_ROWS()' );
		if ( null === $total || $wpdb->last_error ) {
			return Product_Export::error( 'list', __( 'Could not load products. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		$settings = ( new \Webkul\MagentoConnector\Core\Settings() )->get();
		$creation = $settings['config']['export_creation'];
		$items    = array();
		foreach ( $rows as $row ) {
			$product = wc_get_product( $row['ID'] );
			if ( ! $product || ! current_user_can( 'edit_post', $product->get_id() ) ) {
				continue;
			}
			$supported = ( ( $product->is_type( array( 'simple', 'variable' ) ) && ! $product->is_virtual() && ! $product->is_downloadable() ) || Product_Types::supports_export( $product, $settings['config'] ) ) && '' !== $product->get_sku();
			$observation = $product->get_meta( '_wkmc_export_publication', true );
			$owner = $product->get_meta( '_wkmc_export_scope', true );
			$prefix = ( $account['id'] ?? '' ) . ':' . ( $account['store_code'] ?? '' ) . ':';
			$observed = is_string( $owner ) && is_array( $observation ) && ( $observation['scope'] ?? '' ) === $owner && 0 === strpos( $owner, $prefix );
			$items[]   = apply_filters( 'wkmc_product_list_item', array(
				'id'                  => $product->get_id(),
				'connection_revision' => $account['revision'] ?? '',
				'publication_status'  => $product->get_status(),
				'magento_publication_status' => $observed ? ( $observation['status'] ?? null ) : null,
				'magento_status_checked_at' => $observed ? ( $observation['checked_at'] ?? null ) : null,
				'name'                => $product->get_name(),
				'type'                => $product->get_type(),
				'sku'                 => $product->get_sku(),
				'price'               => $product->get_price(),
				'status'              => $row['status'],
				'supported'           => $supported,
				'listing'             => self::listing( $product, $account ),
				'creation_defaults'   => Export_Creation::inspect( $product, $creation ),
				'mapping_revision'    => $settings['revision'],
				'edit_url'            => get_edit_post_link( $product->get_id(), 'raw' ),
			), $account, 'export', $product );
		}
		return array(
			'items'    => $items,
			'total'    => (int) $total,
			'currency' => get_woocommerce_currency(),
		);
	}
}
