<?php
/** Store-scoped Magento CMS reads. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Api\Client;

/** CMS repositories require an explicit store filter, even on store-code REST URLs. */
final class Cms_Catalog {
	private $client;
	private $account;
	private $store_id;

	public function __construct( Client $client, array $account ) {
		$this->client = $client;
		$this->account = $account;
	}

	/** Merge before pagination so all-store pages and multiply assigned pages count once. */
	public function search( $page = 1, $per_page = 20, $search = '' ) {
		$items = array();
		$after = 0;
		do {
			$result = $this->batch( 50, $after, 0, false, $search );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $result['items'] as $item ) {
				$items[] = $item;
				$after = $item['id'];
			}
		} while ( count( $result['items'] ) === 50 );
		$size = min( 100, max( 1, (int) $per_page ) );
		return array( 'items' => array_slice( $items, ( max( 1, (int) $page ) - 1 ) * $size, $size ), 'total_count' => count( $items ) );
	}

	/** Bounded keyset window for queue discovery and exact scope checks. */
	public function batch( $limit = 50, $after = 0, $upper = 0, $descending = false, $search = '', $since = 0 ) {
		$store = $this->store_id();
		if ( is_wp_error( $store ) ) {
			return $store;
		}
		$limit = min( 50, max( 1, (int) $limit ) );
		$items = array();
		foreach ( array( $store, 0 ) as $scope ) {
			$result = $this->scoped_search( $scope, $limit, $search, $after, $upper, $descending, $since );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $result['items'] as $item ) {
				$items[ $item['id'] ] = $item;
			}
		}
		$descending ? krsort( $items, SORT_NUMERIC ) : ksort( $items, SORT_NUMERIC );
		return array( 'items' => array_slice( array_values( $items ), 0, $limit ) );
	}

	private function scoped_search( $store, $per_page, $search, $after, $upper, $descending, $since ) {
		$args = array(
			'searchCriteria[pageSize]' => min( 50, max( 1, (int) $per_page ) ),
			'searchCriteria[currentPage]' => 1,
			'searchCriteria[sortOrders][0][field]' => 'page_id',
			'searchCriteria[sortOrders][0][direction]' => $descending ? 'DESC' : 'ASC',
			'fields' => 'items[id,title,identifier,active],total_count',
			'searchCriteria[filter_groups][0][filters][0][field]' => 'store_id',
			'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'in',
			// REST Filter::value is scalar, even though the collection accepts arrays.
			'searchCriteria[filter_groups][0][filters][0][value]' => (string) $store,
		);
		$this->filter( $args, 1, 0, 'page_id', 'gt', max( 0, (int) $after ) );
		if ( $upper ) {
			$this->filter( $args, 2, 0, 'page_id', 'lteq', (int) $upper );
		}
		if ( '' !== $search ) {
			if ( ! is_string( $search ) || strlen( $search ) > 200 ) {
				return $this->error();
			}
			$this->filter( $args, 3, 0, 'title', 'like', '%' . $search . '%' );
			$this->filter( $args, 3, 1, 'identifier', 'like', '%' . $search . '%' );
		}
		if ( $since > 0 ) {
			$group = '' !== $search ? 4 : ( $upper ? 3 : 2 );
			$this->filter( $args, $group, 0, 'update_time', 'gteq', gmdate( 'Y-m-d H:i:s', $since ) );
		}
		$result = $this->request( '/V1/cmsPage/search', $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Magento's fields projection serializes an empty item collection as null.
		if ( isset( $result['total_count'] ) && 0 === $result['total_count'] && array_key_exists( 'items', $result ) && null === $result['items'] ) {
			$result['items'] = array();
		}
		if ( ! isset( $result['items'], $result['total_count'] ) || ! is_array( $result['items'] ) || ! is_int( $result['total_count'] ) || $result['total_count'] < count( $result['items'] ) || count( $result['items'] ) > $args['searchCriteria[pageSize]'] ) {
			return $this->error();
		}
		$previous = $descending ? PHP_INT_MAX : (int) $after;
		foreach ( $result['items'] as $index => $item ) {
			$item = $this->normalize( $item );
			$result['items'][ $index ] = $item;
			if ( ! self::valid_identity( $item ) || $item['id'] <= $after || ( $upper && $item['id'] > $upper ) || ( $descending ? $item['id'] >= $previous : $item['id'] <= $previous ) ) {
				return $this->error();
			}
			$previous = $item['id'];
		}
		if ( ! $result['items'] && $result['total_count'] > ( $args['searchCriteria[currentPage]'] - 1 ) * $args['searchCriteria[pageSize]'] ) {
			return $this->error();
		}
		return $result;
	}

	public function page( $id ) {
		if ( ! is_int( $id ) || $id < 1 ) {
			return $this->error();
		}
		$scoped = $this->batch( 1, $id - 1, $id );
		if ( is_wp_error( $scoped ) ) {
			return $scoped;
		}
		if ( 1 !== count( $scoped['items'] ) || $scoped['items'][0]['id'] !== $id ) {
			return new \WP_Error( 'wkmc_cms_missing', __( 'This CMS page is missing or is not assigned to the connected Magento store view.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 404 ) );
		}
		$raw = $this->request( '/V1/cmsPage/' . $id );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$raw = $this->normalize( $raw );
		return self::valid_identity( $raw ) && $raw['id'] === $id && isset( $raw['content'] ) && is_string( $raw['content'] ) ? $raw : $this->error();
	}

	/** Magento serializes PageInterface::isActive() as active, not is_active. */
	private function normalize( $item ) {
		if ( is_array( $item ) && array_key_exists( 'active', $item ) ) {
			$item['is_active'] = $item['active'];
			unset( $item['active'] );
		}
		return $item;
	}

	public static function valid_identity( $item ) {
		return is_array( $item ) && isset( $item['id'], $item['title'], $item['identifier'], $item['is_active'] ) && is_int( $item['id'] ) && $item['id'] > 0 && is_string( $item['title'] ) && is_string( $item['identifier'] ) && '' !== $item['identifier'] && strlen( $item['identifier'] ) <= 255 && in_array( $item['is_active'], array( true, false, 0, 1 ), true );
	}

	private function store_id() {
		if ( null !== $this->store_id ) {
			return $this->store_id;
		}
		$views = $this->request( '/V1/store/storeViews' );
		if ( is_wp_error( $views ) ) {
			return $views;
		}
		foreach ( $views as $view ) {
			if ( is_array( $view ) && ( $view['code'] ?? '' ) === ( $this->account['store_code'] ?? '' ) && isset( $view['id'] ) && is_int( $view['id'] ) && $view['id'] > 0 && ! empty( $view['is_active'] ) ) {
				$this->store_id = $view['id'];
				return $this->store_id;
			}
		}
		return new \WP_Error( 'wkmc_cms_store', __( 'The connected Magento store view is missing or inactive. Verify the connection before importing CMS pages.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
	}

	private function filter( &$args, $group, $index, $field, $condition, $value ) {
		$prefix = 'searchCriteria[filter_groups][' . $group . '][filters][' . $index . ']';
		$args[ $prefix . '[field]' ] = $field;
		$args[ $prefix . '[condition_type]' ] = $condition;
		$args[ $prefix . '[value]' ] = $value;
	}

	private function request( $path, array $args = array() ) {
		$result = $this->client->request( 'GET', $path, $args );
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403' ), true ) ) {
			return new \WP_Error( 'wkmc_cms_permissions', __( 'Magento denied CMS access. Enable Content > Pages and store-view read permissions for the integration, reactivate it if necessary, and verify the connection.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	private function error() {
		return new \WP_Error( 'wkmc_cms_invalid', __( 'Magento returned an invalid CMS page list or identity. No pages were imported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
	}
}
