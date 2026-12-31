<?php
/** Bounded category paths for the mapping editor. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Catalog {
	public static function flatten( array $tree, $root ) {
		if ( (int) ( $tree['id'] ?? 0 ) !== $root ) { return self::error(); }
		$items = array(); $seen = array( $root => true );
		$visit = static function ( $nodes, $parent, $path, $depth ) use ( &$visit, &$items, &$seen, $root ) {
			if ( ! is_array( $nodes ) || $depth > 100 ) { return false; }
			foreach ( $nodes as $node ) {
				$id = $node['id'] ?? null; $name = $node['name'] ?? null;
				if ( ! Category_Mapping::id( $id ) || isset( $seen[ $id ] ) || (int) ( $node['parent_id'] ?? -1 ) !== $parent || ! is_string( $name ) || '' === $name || count( $items ) >= 1000 ) { return false; }
				$seen[ $id ] = true; $label = $path ? $path . ' → ' . $name : $name;
				$items[] = array( 'id' => (int) $id, 'name' => $name, 'parent_id' => $parent === $root ? 0 : $parent, 'path' => $label );
				if ( ! $visit( $node['children_data'] ?? null, (int) $id, $label, $depth + 1 ) ) { return false; }
			}
			return true;
		};
		return $visit( $tree['children_data'] ?? null, $root, '', 0 ) ? $items : self::error();
	}
	private static function error() { return Category_Mapping::error( __( 'The category catalog is incomplete, invalid, or exceeds 1,000 categories. Narrow the connected store catalog before loading mappings.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
	public static function fetch( array $account, $client ) {
		$service = new Category_Sync( $account, $client, null );
		$root = $service->root(); if ( is_wp_error( $root ) ) { return $root; }
		$tree = $client->request( 'GET', '/V1/categories', array( 'rootCategoryId' => $root ) );
		if ( is_wp_error( $tree ) ) { return $tree; }
		$remote = is_array( $tree ) ? self::flatten( $tree, $root ) : self::error();
		if ( is_wp_error( $remote ) ) { return $remote; }
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 1001 ) );
		if ( is_wp_error( $terms ) ) { return $terms; }
		if ( count( $terms ) > 1000 ) { return self::error(); }
		$by_id = array(); foreach ( $terms as $term ) { $by_id[ $term->term_id ] = $term; }
		$local = array();
		foreach ( $terms as $term ) {
			$path = array(); $seen = array(); $id = (int) $term->term_id;
			while ( $id ) {
				if ( isset( $seen[ $id ] ) || ! isset( $by_id[ $id ] ) || count( $seen ) > 100 ) { return self::error(); }
				$seen[ $id ] = true; array_unshift( $path, wp_specialchars_decode( $by_id[ $id ]->name, ENT_QUOTES ) ); $id = (int) $by_id[ $id ]->parent;
			}
			$local[] = array( 'id' => (int) $term->term_id, 'parent_id' => (int) $term->parent, 'name' => wp_specialchars_decode( $term->name, ENT_QUOTES ), 'path' => implode( ' → ', $path ) );
		}
		return array( 'magento' => $remote, 'woocommerce' => $local, 'magento_root_id' => $root );
	}
}
