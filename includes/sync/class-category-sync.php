<?php
/** Explicit mapped category creation and product assignment. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Sync {
	private $account;
	private $client;
	private $guard;
	private $root;
	private $remote = array();
	private $resolved = array();
	public function resolve_pairs( $direction, $config, array $selected, $preflight = false ) { return Category_Pairs::resolve( $this, $this->account, $direction, $config, $selected, $preflight ); }
	public function resolved() { return $this->resolved; }
	public function remember_pair( $key, array $record ) { return Category_Registry::put( $key, $record, $this->guard ); }
	public function __construct( array $account, $client, $guard ) { $this->account = $account; $this->client = $client; $this->guard = $guard; }
	private function error( $message ) { return Category_Mapping::error( $message ); }
	private function scope() { return hash( 'sha256', implode( '|', array( $this->account['id'], $this->account['base_url'] ?? '', $this->account['store_code'] ) ) ); }
	/** Resolve the configured store's root, never assume category ID 2. */
	public function root() {
		if ( $this->root ) { return $this->root; }
		$views = $this->client->request( 'GET', '/V1/store/storeViews' );
		if ( is_wp_error( $views ) ) { return $views; }
		$groups = $this->client->request( 'GET', '/V1/store/storeGroups' );
		if ( is_wp_error( $groups ) ) { return $groups; }
		$matches = array();
		foreach ( $views as $view ) {
			if ( ( $view['code'] ?? '' ) !== $this->account['store_code'] || empty( $view['is_active'] ) || 'admin' === $view['code'] ) { continue; }
			foreach ( $groups as $group ) {
				if ( (int) ( $group['id'] ?? 0 ) === (int) ( $view['store_group_id'] ?? -1 ) && Category_Mapping::id( $group['root_category_id'] ?? null ) ) { $matches[] = (int) $group['root_category_id']; }
			}
		}
		if ( count( $matches ) !== 1 ) { return $this->error( __( 'The configured Magento store must have one active category root.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$this->root = $matches[0]; return $this->root;
	}
	private function category( $id ) {
		if ( isset( $this->remote[ $id ] ) ) { return $this->remote[ $id ]; }
		$r = $this->client->request( 'GET', '/V1/categories/' . $id );
		if ( is_wp_error( $r ) ) { return $r; }
		if ( ! is_array( $r ) || (int) ( $r['id'] ?? 0 ) !== $id || ! Category_Mapping::id( $r['parent_id'] ?? null, true ) || ! is_string( $r['name'] ?? null ) ) { return $this->error( __( 'Magento returned invalid category metadata.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$this->remote[ $id ] = $r; return $r;
	}
	/** Strictly parse category links; an absent field is unknown, not an empty selection. */
	public static function remote_ids( array $raw ) {
		$links = $raw['extension_attributes']['category_links'] ?? null;
		if ( null === $links ) {
			foreach ( $raw['custom_attributes'] ?? array() as $attribute ) {
				if ( 'category_ids' === ( $attribute['attribute_code'] ?? '' ) && is_array( $attribute['value'] ?? null ) ) {
					$links = array_map( static function ( $id ) { return array( 'category_id' => $id ); }, $attribute['value'] ); break;
				}
			}
		}
		if ( ! is_array( $links ) || array_values( $links ) !== $links || count( $links ) > 1000 ) { return Category_Mapping::error( __( 'Magento did not return valid product category assignments. No assignments were changed.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$ids = array();
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) || ! Category_Mapping::id( $link['category_id'] ?? null ) ) { return Category_Mapping::error( __( 'Magento returned an invalid product category ID.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$ids[] = (int) $link['category_id'];
		}
		return array_values( array_unique( $ids ) );
	}
	/** Validate the entire selected ancestry before any writes; resolve parents first. */
	public function resolve( $direction, array $rows, array $selected, $preflight = false ) {
		$this->remote = array();
		$this->resolved = array();
		$config = Category_Mapping::defaults();
		if ( ! isset( $config[ $direction ] ) ) { return $this->error( __( 'Invalid category direction.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$config[ $direction ] = $rows;
		$valid = Category_Mapping::validate( $config ); if ( is_wp_error( $valid ) ) { return $valid; }
		if ( ! $this->guard->owned() || ! current_user_can( 'assign_product_terms' ) ) { return $this->error( __( 'Category assignment permission or operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$map = array_column( $rows, null, 'source_id' ); $order = array();
		foreach ( $selected as $id ) {
			if ( ! Category_Mapping::id( $id ) ) { return $this->error( __( 'Invalid source category ID.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( ! isset( $map[ $id ] ) ) { continue; }
			$chain = array();
			while ( $id ) { $chain[] = (int) $id; $id = $map[ $id ]['parent_id']; }
			foreach ( array_reverse( $chain ) as $ancestor ) { $order[ $ancestor ] = $map[ $ancestor ]; }
		}
		if ( ! $order ) { return array(); }
		$root = $this->root(); if ( is_wp_error( $root ) ) { return $root; }
		foreach ( $order as $id => $row ) {
			$source = 'import' === $direction ? $this->category( $id ) : get_term( $id, 'product_cat' );
			if ( is_wp_error( $source ) ) { return $source; }
			$actual = 'import' === $direction ? (int) ( $source['parent_id'] ?? -1 ) : ( $source && 'product_cat' === $source->taxonomy ? (int) $source->parent : -1 );
			$expected = $row['parent_id'] ?: ( 'import' === $direction ? $root : 0 );
			if ( $actual !== $expected || ( 'import' === $direction && $id === $root ) ) { return $this->error( __( 'The source hierarchy changed or a parent is unmapped. Map every ancestor below the store root before syncing this product.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		}
		// Prevalidate existing destinations, including those after missing ancestors.
		$resolved = array();
		foreach ( $order as $id => $row ) {
			$parent = $row['parent_id'] ? ( $resolved[ $row['parent_id'] ] ?? -1 ) : ( 'export' === $direction ? $root : 0 );
			$result = $this->destination( $direction, $row, $parent, true );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( $result > 0 && in_array( $result, $resolved, true ) ) { return $this->error( __( 'Multiple category mappings resolve to the same destination.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$resolved[ $id ] = $result;
		}
		if ( $preflight ) { return array(); }
		$resolved = array();
		foreach ( $order as $id => $row ) {
			$parent = $row['parent_id'] ? $resolved[ $row['parent_id'] ] : ( 'export' === $direction ? $root : 0 );
			$result = $this->destination( $direction, $row, $parent, false );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( in_array( $result, $resolved, true ) ) { return $this->error( __( 'Multiple category mappings resolve to the same destination.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$resolved[ $id ] = $result;
		}
		$this->resolved = $resolved;
		return array_values( array_intersect_key( $resolved, array_flip( $selected ) ) );
	}
	private function destination( $direction, array $row, $parent, $preflight ) {
		$key = hash( 'sha256', $this->scope() . '|' . $direction . '|' . json_encode( array( $row['source_id'], $row['destination_id'], $row['name'], $row['parent_id'] ) ) . '|' . $parent );
		$record = Category_Registry::get( $key );
		$id = $row['destination_id'] ?: (int) ( $record['id'] ?? 0 );
		if ( $id ) {
			$term = 'import' === $direction ? get_term( $id, 'product_cat' ) : $this->category( $id );
			if ( is_wp_error( $term ) ) { return $term; }
			$actual = 'import' === $direction ? ( $term && 'product_cat' === $term->taxonomy ? (int) $term->parent : -2 ) : (int) ( $term['parent_id'] ?? -2 );
			$name = 'import' === $direction ? ( $term ? wp_specialchars_decode( $term->name, ENT_QUOTES ) : '' ) : ( $term['name'] ?? '' );
			if ( $parent < 0 || $actual !== $parent || ( ! $row['destination_id'] && $name !== $row['name'] ) ) { return $this->error( __( 'A destination category is missing, renamed, or has a different parent. Review the category mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			return $id;
		}
		if ( 'import' === $direction && $parent >= 0 ) {
			$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $parent, 'name' => $row['name'], 'number' => 2 ) );
			if ( is_wp_error( $terms ) ) { return $terms; }
			$terms = array_values( array_filter( $terms, static function ( $term ) use ( $row ) { return wp_specialchars_decode( $term->name, ENT_QUOTES ) === $row['name']; } ) );
			if ( count( $terms ) > 1 ) { return $this->error( __( 'The destination category path is ambiguous. Select an existing category explicitly.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( $terms ) {
				$id = (int) $terms[0]->term_id;
				if ( ! $preflight ) {
					$saved = Category_Registry::put( $key, array( 'state' => 'confirmed', 'id' => $id ), $this->guard );
					if ( is_wp_error( $saved ) ) { return $saved; }
				}
				return $id;
			}
		}
		if ( 'export' === $direction && $parent >= 0 && ! $record ) {
			$found = $this->client->request( 'GET', '/V1/categories/list', array(
				'searchCriteria[filterGroups][0][filters][0][field]' => 'name',
				'searchCriteria[filterGroups][0][filters][0][value]' => $row['name'],
				'searchCriteria[filterGroups][0][filters][0][conditionType]' => 'eq',
				'searchCriteria[filterGroups][1][filters][0][field]' => 'parent_id',
				'searchCriteria[filterGroups][1][filters][0][value]' => $parent,
				'searchCriteria[filterGroups][1][filters][0][conditionType]' => 'eq',
				'searchCriteria[pageSize]' => 2,
			) );
			if ( is_wp_error( $found ) ) { return $found; }
			if ( ! is_array( $found['items'] ?? null ) || ! isset( $found['total_count'] ) || (int) $found['total_count'] !== count( $found['items'] ) || count( $found['items'] ) > 1 ) { return $this->error( __( 'The destination category path is ambiguous. Select an existing category explicitly.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( $found['items'] ) {
				$match = reset( $found['items'] );
				if ( ! Category_Mapping::id( $match['id'] ?? null ) || (int) ( $match['parent_id'] ?? -1 ) !== $parent || ( $match['name'] ?? '' ) !== $row['name'] ) { return $this->error( __( 'Magento returned a conflicting destination category. Select it explicitly by ID.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$id = (int) $match['id'];
				if ( ! $preflight ) {
					$saved = Category_Registry::put( $key, array( 'state' => 'confirmed', 'id' => $id ), $this->guard );
					if ( is_wp_error( $saved ) ) { return $saved; }
				}
				return $id;
			}
		}
		if ( ! current_user_can( 'manage_product_terms' ) ) { return $this->error( __( 'You do not have permission to create product categories.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( $preflight ) { return -1; }
		if ( ! $this->guard->owned() ) { return $this->error( __( 'Category operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( 'import' === $direction ) {
			$result = wp_insert_term( $row['name'], 'product_cat', array( 'parent' => $parent ) );
			if ( is_wp_error( $result ) ) { return $result; }
			$id = (int) $result['term_id'];
		} else {
			// A deterministic URL key identifies our own remote creation after timeout/crash.
			$url_key = 'wkmc-' . substr( $key, 0, 32 );
			$found = $this->client->request( 'GET', '/V1/categories/list', array( 'searchCriteria[filterGroups][0][filters][0][field]' => 'url_key', 'searchCriteria[filterGroups][0][filters][0][value]' => $url_key, 'searchCriteria[filterGroups][0][filters][0][conditionType]' => 'eq', 'searchCriteria[pageSize]' => 2 ) );
			if ( is_wp_error( $found ) ) { return $found; }
			if ( ! is_array( $found['items'] ?? null ) || ! isset( $found['total_count'] ) || (int) $found['total_count'] !== count( $found['items'] ) || count( $found['items'] ) > 1 ) { return $this->error( __( 'Magento returned ambiguous category recovery results.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( $found['items'] ) { $result = reset( $found['items'] ); }
			else {
				if ( $record && 'rejected' !== ( $record['state'] ?? '' ) ) { return $this->error( __( 'A previous Magento category creation is unconfirmed. Review Magento before retrying; no duplicate creation was attempted.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$saved = Category_Registry::put( $key, array( 'state' => 'pending', 'url_key' => $url_key ), $this->guard );
				if ( is_wp_error( $saved ) ) { return $saved; }
				if ( ! $this->guard->owned() ) { return $this->error( __( 'Category operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$result = $this->client->request( 'POST', '/V1/categories', array( 'category' => array( 'name' => $row['name'], 'parent_id' => $parent, 'is_active' => true, 'include_in_menu' => true, 'custom_attributes' => array( array( 'attribute_code' => 'url_key', 'value' => $url_key ) ) ) ) );
				if ( is_wp_error( $result ) ) {
					if ( in_array( $result->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429' ), true ) ) {
						$saved = Category_Registry::put( $key, array( 'state' => 'rejected', 'url_key' => $url_key ), $this->guard );
						if ( is_wp_error( $saved ) ) { return $saved; }
					}
					return $result;
				}
				\Webkul\MagentoConnector\Core\Listing_Cache::invalidate( 'categories' );
			}
			if ( ! Category_Mapping::id( $result['id'] ?? null ) || (int) ( $result['parent_id'] ?? -1 ) !== $parent || ( $result['name'] ?? '' ) !== $row['name'] ) { return $this->error( __( 'Magento category creation returned an unexpected identity. Retry to reconcile the saved intent.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$id = (int) $result['id']; unset( $this->remote[ $id ] );
		}
		$saved = Category_Registry::put( $key, array( 'state' => 'confirmed', 'id' => $id ), $this->guard );
		return is_wp_error( $saved ) ? $saved : $id;
	}
	/** Only assignments actually added by this connector become connector-owned. */
	public static function assignments( array $current, array $previous, array $desired ) {
		$manual = array_values( array_diff( $current, $previous ) );
		return array( 'ids' => array_values( array_unique( array_merge( $manual, $desired ) ) ), 'owned' => array_values( array_diff( $desired, $manual ) ) );
	}
	public function previous( $product, $direction ) {
		$record = $product->get_meta( '_wkmc_categories_' . $direction, true );
		$owned = is_array( $record ) && ( $record['scope'] ?? '' ) === $this->scope() ? ( $record['owned'] ?? array() ) : array();
		$key = 'import' === $direction ? $this->import_key( $product ) : '';
		$pending = $key ? Category_Registry::get( $key ) : null;
		if ( $pending && 'pending' === ( $pending['state'] ?? '' ) ) { $owned = array_values( array_unique( array_merge( $owned, $pending['owned'] ) ) ); }
		return $owned;
	}
	public function import_assign( $product, array $desired ) {
		if ( $product->is_type( 'variation' ) ) { return true; }
		if ( ! $this->guard->owned() || ! current_user_can( 'assign_product_terms' ) ) { return $this->error( __( 'Category assignment permission or operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$r = self::assignments( $product->get_category_ids( 'edit' ), $this->previous( $product, 'import' ), $desired );
		$key = $this->import_key( $product );
		if ( $key ) {
			$pending = array( 'state' => 'pending', 'owned' => array_values( array_unique( array_merge( $this->previous( $product, 'import' ), $r['owned'] ) ) ) );
			$saved = Category_Registry::put( $key, $pending, $this->guard );
			if ( is_wp_error( $saved ) ) { return $saved; }
		}
		$product->set_category_ids( $r['ids'] );
		$product->update_meta_data( '_wkmc_categories_import', array( 'scope' => $this->scope(), 'owned' => $r['owned'] ) );
		return true;
	}
	private function import_key( $product ) {
		$identity = $product->get_meta( '_wkmc_import_identity', true );
		return $identity ? hash( 'sha256', $this->scope() . '|import-product|' . $identity ) : '';
	}
	/** Keep the intent until the ownership metadata is durably saved with the product. */
	public function confirm_import( $product ) {
		$record = $product->get_meta( '_wkmc_categories_import', true );
		if ( get_post_meta( $product->get_id(), '_wkmc_categories_import', true ) !== $record ) {
			return $this->error( __( 'The product was saved but category ownership is pending. Retry this import to recover it.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$key = $this->import_key( $product );
		return $key ? Category_Registry::forget( $key, $this->guard ) : true;
	}
	public function export_payload( $product, $remote, array $payload, array $desired ) {
		$current = null === $remote ? array() : self::remote_ids( $remote );
		if ( is_wp_error( $current ) ) { return $current; }
		$r = self::assignments( $current, $this->previous( $product, 'export' ), $desired );
		$positions = array_column( $remote['extension_attributes']['category_links'] ?? array(), 'position', 'category_id' );
		$payload['extension_attributes']['category_links'] = array_map( static function ( $id ) use ( $positions ) { return array( 'category_id' => (string) $id, 'position' => (int) ( $positions[ $id ] ?? 0 ) ); }, $r['ids'] );
		return array( 'payload' => $payload, 'ownership' => array( 'scope' => $this->scope(), 'owned' => $r['owned'] ) );
	}
}
