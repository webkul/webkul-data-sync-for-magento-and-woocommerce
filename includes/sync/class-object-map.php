<?php
/**
 * Persistent remote product identity, scoped to one connection/store view.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** Caller holds the site mutation guard. */
final class Object_Map {
	/**
	 * Look up an exact remote identity.
	 *
	 * @param array $account Connection.
	 * @param int   $remote_id Magento ID.
	 * @return int|\WP_Error Local ID, or zero when not mapped.
	 */
	public function find( array $account, $remote_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connector identity repository.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE connection_id = %s AND entity_type = 'product' AND scope_key = %s AND remote_id = %s", $wpdb->prefix . 'wkmc_object_map', $account['id'], $account['store_code'], (string) $remote_id ) );
		if ( $wpdb->last_error ) {
			return self::error();
		}
		return (int) $value;
	}

	/**
	 * Resolve the unique remote identity for a local product.
	 *
	 * @param array $account Connection.
	 * @param int   $local_id WooCommerce ID.
	 * @return array|null|\WP_Error
	 */
	public function for_local( array $account, $local_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connector identity repository.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT remote_id, sku FROM %i WHERE connection_id = %s AND entity_type = 'product' AND scope_key = %s AND local_id = %d LIMIT 2", $wpdb->prefix . 'wkmc_object_map', $account['id'], $account['store_code'], $local_id ), ARRAY_A );
		if ( $wpdb->last_error || count( $rows ) > 1 ) {
			return self::error();
		}
		return $rows ? $rows[0] : null;
	}

	/** Swap the verified link in one write, keeping the original until Magento confirms success. */
	public function revise_export( array $account, $remote_id, $local_id, array $previous, $sku ) {
		global $wpdb;
		$existing = $this->find( $account, $remote_id );
		if ( is_wp_error( $existing ) || ( $existing && $existing !== $local_id ) ) {
			return self::error();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Match the exact previous identity in the same write.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET remote_id = %s, sku = %s, source_hash = '', updated_at = %s
				WHERE entity_type = 'product' AND connection_id = %s AND scope_key = %s
				AND remote_id = %s AND local_id = %d AND BINARY sku = %s",
				$wpdb->prefix . 'wkmc_object_map', (string) $remote_id, $sku, gmdate( 'Y-m-d H:i:s' ),
				$account['id'], $account['store_code'], (string) $previous['remote_id'], $local_id, $previous['sku']
			)
		);
		if ( 1 === $updated ) {
			return true;
		}
		// A previous confirmation may have saved the map before local metadata failed.
		$current = $this->for_local( $account, $local_id );
		return is_array( $current ) && $current['remote_id'] === (string) $remote_id && $current['sku'] === $sku ? true : self::error();
	}

	/** Verify the original import and both scoped links before a normal update can rebind it. */
	public function can_relink_import( array $account, $product, $remote_id, $sku ) {
		$identity = $product->get_meta( '_wkmc_import_identity', true );
		if ( ! is_string( $identity ) || ! $identity || $product->get_meta( '_wkmc_import_scope', true ) !== $identity
			|| $product->get_meta( '_wkmc_export_scope', true ) || $product->get_meta( '_wkmc_export_intent', true )
			|| in_array( $product->get_status( 'edit' ), array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		$previous = explode( ':', $identity, 2 )[0];
		if ( $identity !== $previous . ':' . $account['store_code'] . ':' . $remote_id
			|| ! \Webkul\MagentoConnector\Accounts\Account_Repository::matches_previous_store( $account, $previous ) ) {
			return false;
		}
		$id = $product->get_id();
		if ( null !== $this->for_local( $account, $id ) ) {
			return false;
		}
		$old  = array( 'id' => $previous, 'store_code' => $account['store_code'] );
		$link = $this->for_local( $old, $id );
		return is_array( $link ) && $link['remote_id'] === (string) $remote_id && $link['sku'] === $sku
			&& $this->find( $old, $remote_id ) === $id;
	}

	/**
	 * Record identity after successful WooCommerce save.
	 *
	 * @param array  $account Connection.
	 * @param int    $remote_id Magento ID.
	 * @param int    $local_id WooCommerce ID.
	 * @param string $sku SKU.
	 * @param int    $deleted_id Previous WooCommerce ID, only for a verified reimport.
	 * @return true|\WP_Error
	 */
	public function save( array $account, $remote_id, $local_id, $sku, $deleted_id = 0 ) {
		global $wpdb;
		if ( $deleted_id ) {
			// Replace only the original link, after the product save. Never release it between attempts.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare the scoped mapping and missing post in one write.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET local_id = %d, updated_at = %s
					WHERE entity_type = 'product' AND connection_id = %s AND scope_key = %s
					AND remote_id = %s AND local_id = %d AND BINARY sku = %s
					AND NOT EXISTS (SELECT 1 FROM %i WHERE ID = %d)",
					$wpdb->prefix . 'wkmc_object_map', $local_id, gmdate( 'Y-m-d H:i:s' ),
					$account['id'], $account['store_code'], (string) $remote_id, $deleted_id, $sku,
					$wpdb->posts, $deleted_id
				)
			);
			return 1 === $updated ? true : self::error();
		}
		$existing = $this->find( $account, $remote_id );
		if ( is_wp_error( $existing ) || ( $existing && $existing !== $local_id ) ) {
			return self::error();
		}
		if ( $existing ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Insert the connector-owned identity only.
		$result = $wpdb->insert(
			$wpdb->prefix . 'wkmc_object_map',
			array(
				'connection_id' => $account['id'],
				'entity_type'   => 'product',
				'scope_key'     => $account['store_code'],
				'remote_id'     => (string) $remote_id,
				'local_id'      => $local_id,
				'sku'           => $sku,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return false === $result ? self::error() : true;
	}

	/**
	 * Paginate imports and legacy links for the current store only.
	 *
	 * @param array  $account Current connection.
	 * @param int    $page Page number.
	 * @param int    $per_page Bounded page size.
	 * @param string $search Product name or SKU.
	 * @param string $status Imported, unknown, or all.
	 * @return array|\WP_Error
	 */
	public function imported_products( array $account, $page, $per_page, $search, $status ) {
		global $wpdb;
		$empty = array(
			'items'    => array(),
			'total'    => 0,
			'stats'    => array(
				'imported' => 0,
				'unknown'  => 0,
			),
			'currency' => get_woocommerce_currency(),
		);
		if ( empty( $account['id'] ) || empty( $account['store_code'] ) ) {
			return $empty;
		}
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count current ownership across the mapping table and product metadata.
		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, COALESCE(SUM(imported), 0) AS imported FROM (
				 SELECT EXISTS (SELECT 1 FROM %i mi WHERE mi.post_id=p.ID AND mi.meta_key='_wkmc_import_scope'
				         AND mi.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id)) AS imported,
				 EXISTS (SELECT 1 FROM %i me WHERE me.post_id=p.ID AND me.meta_key='_wkmc_export_scope'
				         AND me.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id)) AS exported
				 FROM %i m INNER JOIN %i p ON p.ID=m.local_id
				 WHERE m.connection_id=%s AND m.scope_key=%s AND m.entity_type='product'
				 AND p.post_type='product' AND p.post_status NOT IN ('trash','auto-draft')
				 AND EXISTS (SELECT 1 FROM %i mo WHERE mo.post_id=p.ID AND mo.meta_key='_wkmc_import_identity'
				             AND mo.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id))
				 AND (%s='' OR p.post_title LIKE %s OR m.sku LIKE %s)
				 ) AS links WHERE (imported=1 OR exported=0)",
				$wpdb->postmeta, $wpdb->postmeta, $wpdb->prefix . 'wkmc_object_map', $wpdb->posts,
				$account['id'], $account['store_code'], $wpdb->postmeta, $search, $like, $like
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! $stats ) {
			return self::list_error();
		}
		$unknown = (int) $stats['total'] - (int) $stats['imported'];
		$total   = 'imported' === $status ? (int) $stats['imported'] : ( 'unknown' === $status ? $unknown : (int) $stats['total'] );
		$filter = 'imported' === $status ? 1 : ( 'unknown' === $status ? 0 : -1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Filter the same live ownership set before paginating.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT local_id, remote_id, sku, imported, imported_at FROM (
				 SELECT m.id, m.local_id, m.remote_id, m.sku,
				 (SELECT MAX(mt.meta_value) FROM %i mt WHERE mt.post_id=p.ID AND mt.meta_key='_wkmc_imported_at') AS imported_at,
				 EXISTS (SELECT 1 FROM %i mi WHERE mi.post_id=p.ID AND mi.meta_key='_wkmc_import_scope'
				         AND mi.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id)) AS imported,
				 EXISTS (SELECT 1 FROM %i me WHERE me.post_id=p.ID AND me.meta_key='_wkmc_export_scope'
				         AND me.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id)) AS exported
				 FROM %i m INNER JOIN %i p ON p.ID=m.local_id
				 WHERE m.connection_id=%s AND m.scope_key=%s AND m.entity_type='product'
				 AND p.post_type='product' AND p.post_status NOT IN ('trash','auto-draft')
				 AND EXISTS (SELECT 1 FROM %i mo WHERE mo.post_id=p.ID AND mo.meta_key='_wkmc_import_identity'
				             AND mo.meta_value=CONCAT(m.connection_id, ':', m.scope_key, ':', m.remote_id))
				 AND (%s='' OR p.post_title LIKE %s OR m.sku LIKE %s)
				 ) AS links WHERE (imported=1 OR exported=0)
				 AND (%d=-1 OR imported=%d) ORDER BY id DESC LIMIT %d OFFSET %d",
				$wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta, $wpdb->prefix . 'wkmc_object_map', $wpdb->posts,
				$account['id'], $account['store_code'], $wpdb->postmeta, $search, $like, $like,
				$filter, $filter, $per_page, ( $page - 1 ) * $per_page
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			return self::list_error();
		}
		$settings = ( new \Webkul\MagentoConnector\Core\Settings() )->get();
		$items = array();
		foreach ( $rows as $row ) {
			$product = wc_get_product( $row['local_id'] );
			if ( ! $product || ! current_user_can( 'edit_post', $product->get_id() ) ) {
				continue;
			}
			$items[] = apply_filters( 'wkmc_product_list_item', array(
				'connection_revision' => $account['revision'] ?? '',
				'mapping_revision' => $settings['revision'],
				'id'          => $product->get_id(),
				'publication_status' => $product->get_status(),
				'name'        => $product->get_name(),
				'type'        => $product->get_type(),
				'sku'         => $row['sku'],
				'price'       => $product->get_price(),
				'status'      => $row['imported'] ? 'imported' : 'unknown',
				'magento_id'  => $row['remote_id'],
				'imported_at' => $row['imported'] ? $row['imported_at'] : null,
				'edit_url'    => get_edit_post_link( $product->get_id(), 'raw' ),
			), $account, 'import', $product );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'stats'    => array(
				'imported' => (int) $stats['imported'],
				'unknown'  => $unknown,
			),
			'currency' => get_woocommerce_currency(),
		);
	}

	/**
	 * Return a redacted list failure.
	 *
	 * @return \WP_Error
	 */
	private static function list_error() {
		return new \WP_Error( 'wkmc_product_list_failed', __( 'Could not load imported products. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
	}

	/**
	 * Safe repository failure.
	 *
	 * @return \WP_Error
	 */
	private static function error() {
		return new \WP_Error( 'wkmc_identity_failed', __( 'The product identity could not be recorded. If a product was saved, retrying the same SKU will recover it without taking over another product.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
	}
}
