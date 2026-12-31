<?php
/** Reconcile product identities on a subsequent export. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

/** An SKU by itself never establishes ownership of an existing Magento product. */
final class Export_Recovery {
	/** Null means an exact ID search proved absence. An HTTP failure never authorizes a replacement. */
	public static function linked_product( $client, array $link, $sku, $type, $allow_missing = false ) {
		$id = (int) $link['remote_id'];
		$remote = $client->product_by_id( $id );
		if ( is_wp_error( $remote ) ) {
			if ( $allow_missing && 'wkmc_product_id_missing' === $remote->get_error_code() ) {
				return null;
			}
			if ( 'wkmc_product_id_missing' === $remote->get_error_code() ) {
				return Product_Export::error( 'identity', sprintf(
					/* translators: %d: previously linked Magento product ID. */
					__( 'Linked Magento product #%d is missing. To create a replacement, enable Allow new products in Export Mapping and use Export.', 'webkul-data-sync-for-magento-and-woocommerce' ), $id
				), 409 );
			}
			if ( 'wkmc_http_404' === $remote->get_error_code() ) {
				return Product_Export::error( 'identity', sprintf(
					/* translators: %d: previously linked Magento product ID. */
					__( 'Magento returned HTTP 404 while checking product #%d. The connector could not verify that the product is missing. The original link was kept.', 'webkul-data-sync-for-magento-and-woocommerce' ), $id
				), 409 );
			}
			return $remote;
		}
		if ( $id !== ( $remote['id'] ?? null ) || $type !== ( $remote['type_id'] ?? null )
			|| ! in_array( $remote['sku'] ?? null, array( $link['sku'], $sku ), true ) ) {
			return Product_Export::error( 'identity', __( 'The linked Magento product has a different SKU or product type. Review the link before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $remote['sku'] === $sku ) {
			return $remote;
		}

		$available = self::available_sku( $client, $sku );
		return is_wp_error( $available ) ? $available : $remote;
	}

	/** Both the exact SKU endpoint and a scoped search must agree on absence. */
	public static function available_sku( $client, $sku ) {
		$target = $client->product( $sku );
		if ( is_wp_error( $target ) && 'wkmc_http_404' !== $target->get_error_code() ) {
			return $target;
		}
		if ( is_wp_error( $target ) ) {
			$page = self::search_sku( $client, $sku );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			if ( self::empty_search( $page ) ) {
				return true;
			}
		}
		return Product_Export::error( 'sku_conflict', sprintf(
			/* translators: %s: requested WooCommerce SKU. */
			__( 'Magento could not confirm that SKU "%s" is available. Check for another product with this SKU.', 'webkul-data-sync-for-magento-and-woocommerce' ), $sku
		), 409 );
	}

	/** Magento can explicitly return null for an empty filtered list. */
	private static function empty_search( $page ) {
		return in_array( $page['total_count'] ?? null, array( 0, '0' ), true )
			&& array_key_exists( 'items', $page ) && array() === ( $page['items'] ?? array() );
	}

	/** Stable creation fields. The API can return numeric strings as JSON numbers. */
	public static function identity( array $row ) {
		$data = array();
		foreach ( array( 'sku', 'type_id', 'name' ) as $field ) {
			if ( empty( $row[ $field ] ) || ! is_string( $row[ $field ] ) ) { return ''; }
			$data[ $field ] = $row[ $field ];
		}
		foreach ( array( 'attribute_set_id', 'price', 'weight', 'visibility', 'status' ) as $field ) {
			if ( 'weight' === $field && 'grouped' === $data['type_id'] ) {
				continue;
			}
			if ( ! is_numeric( $row[ $field ] ?? null ) ) { return ''; }
			$data[ $field ] = (string) (float) $row[ $field ];
		}
		return hash( 'sha256', wp_json_encode( $data ) );
	}

	/** Search independently of the exact Magento product endpoint. */
	private static function search_sku( $client, $sku ) {
		return $client->request(
			'GET',
			'/V1/products',
			array(
				'searchCriteria[filter_groups][0][filters][0][field]' => 'sku',
				'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
				'searchCriteria[filter_groups][0][filters][0][value]' => $sku,
				'searchCriteria[pageSize]' => 2,
				'fields' => 'items[id,sku,type_id],total_count',
			)
		);
	}

	/** An existing SKU must match the recorded creation before restoring ownership. */
	public static function verify( $client, array $intent, $remote, $type ) {
		$page = self::search_sku( $client, $intent['sku'] );
		if ( is_wp_error( $page ) ) { return $page; }
		$count = $page['total_count'] ?? null;
		$rows = $page['items'] ?? array();
		if ( is_wp_error( $remote ) ) {
			if ( 'wkmc_http_404' === $remote->get_error_code() && self::empty_search( $page ) ) {
				return true;
			}
			return Product_Export::error( 'uncertain', __( 'Magento could not verify that this SKU is missing. The pending export was kept. Check the store view and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}

		$match = $rows[0] ?? array();
		if ( ! in_array( $count, array( 1, '1' ), true ) || ! is_array( $rows ) || 1 !== count( $rows )
			|| ! is_int( $remote['id'] ?? null ) || $remote['id'] < 1 || ( $match['id'] ?? null ) !== $remote['id']
			|| ( $match['sku'] ?? null ) !== $intent['sku'] || ( $remote['sku'] ?? null ) !== $intent['sku']
			|| ( $match['type_id'] ?? null ) !== $type || ( $remote['type_id'] ?? null ) !== $type
			|| empty( $intent['identity'] ) || $intent['identity'] !== self::identity( $remote ) ) {
			return Product_Export::error( 'uncertain', __( 'Magento has this SKU, but the original creation could not be verified. Review the product in Magento. No link or product was changed.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		return true;
	}

	/** Retire only the unused image job belonging to the verified previous attempt. */
	public static function release_images( $product, $account, $guard, $sku, $remote_id ) {
		$repo = new Media_Repository( $guard );
		$job = $repo->pending( $account, 'export', $sku );
		if ( ! $job ) { return true; }
		$pending = $product->get_meta( '_wkmc_media_pending_export', true );
		if ( 'waiting_product' !== $job['status'] || ! empty( $job['data']['confirmed'] ) || (int) $job['remote_id'] !== $remote_id
			|| $job['connection_id'] !== $account['id'] || (int) $job['local_id'] !== $product->get_id()
			|| (int) $job['id'] !== ( $pending['id'] ?? 0 ) || empty( $pending['token'] ) || $job['data']['token'] !== $pending['token'] ) {
			return Product_Export::error( 'uncertain', __( 'Review the pending image operation before retrying this product.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$result = $repo->finish( $job, 'cancelled', __( 'The previous product operation was reconciled. A new export will prepare its images.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		if ( is_wp_error( $result ) ) { return $result; }
		$product->delete_meta_data( '_wkmc_media_pending_export' );
		return true;
	}
}
