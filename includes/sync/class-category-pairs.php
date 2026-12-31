<?php
/** One hierarchy mapping shared by product import and export. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Pairs {
	public static function defaults() { return array( 'version' => 2, 'pairs' => array() ); }

	/** Translate the previous directional schema without dropping conflicting rows. */
	public static function upgrade( $config ) {
		if ( ! is_array( $config ) || isset( $config['version'] ) ) { return $config; }
		if ( is_wp_error( Category_Mapping::validate( $config ) ) ) { return $config; }
		$result = self::defaults();
		foreach ( array( 'import', 'export' ) as $direction ) {
			$by_id = array_column( $config[ $direction ], null, 'source_id' );
			foreach ( $by_id as $id => $row ) {
				$pair = array( 'woocommerce' => array(), 'magento' => array() );
				while ( $id ) {
					$node = $by_id[ $id ];
					$source = array( 'id' => $id, 'name' => '' );
					$destination = array( 'id' => $node['destination_id'], 'name' => $node['name'] );
					array_unshift( $pair['woocommerce'], 'import' === $direction ? $destination : $source );
					array_unshift( $pair['magento'], 'import' === $direction ? $source : $destination );
					$id = $node['parent_id'];
				}
				$result['pairs'][] = $pair;
			}
		}
		// A longer path already declares its parent mappings. Collapse reciprocal copies.
		$unique = array();
		foreach ( $result['pairs'] as $pair ) {
			$key = self::path_key( $pair );
			if ( ! isset( $unique[ $key ] ) ) { $unique[ $key ] = $pair; }
		}
		foreach ( $unique as $key => $pair ) {
			foreach ( $unique as $other_key => $other ) {
				$depth = count( $pair['woocommerce'] );
				if ( count( $other['woocommerce'] ) > $depth && self::path_key( self::prefix( $other, $depth ) ) === $key ) { unset( $unique[ $key ] ); break; }
			}
		}
		$result['pairs'] = array_values( $unique );
		return $result;
	}

	private static function prefix( array $pair, $length ) {
		return array( 'woocommerce' => array_slice( $pair['woocommerce'], 0, $length ), 'magento' => array_slice( $pair['magento'], 0, $length ) );
	}
	private static function path_key( array $pair ) {
		$identity = array();
		foreach ( array( 'woocommerce', 'magento' ) as $side ) {
			$identity[ $side ] = array_map( static function ( $node ) { return $node['id'] && empty( $node['create'] ) ? array( 'id', $node['id'] ) : array( 'name', $node['name'] ); }, $pair[ $side ] );
		}
		return json_encode( $identity );
	}
	private static function key( array $account, array $pair ) {
		return hash( 'sha256', implode( '|', array( 'category-pair', $account['id'], $account['base_url'] ?? '', $account['store_code'], self::path_key( $pair ) ) ) );
	}
	private static function error() { return Category_Mapping::error( __( 'Map matching hierarchy levels on both sides. Use each category with only one counterpart, and choose an existing category on at least one side of each level.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }

	public static function validate( $config ) {
		if ( ! is_array( $config ) || count( $config ) !== 2 || 2 !== ( $config['version'] ?? null ) || ! is_array( $config['pairs'] ?? null ) || array_values( $config['pairs'] ) !== $config['pairs'] || count( $config['pairs'] ) > 100 ) { return self::error(); }
		$links = array( 'woocommerce' => array(), 'magento' => array() );
		$parents = $links;
		foreach ( $config['pairs'] as $pair ) {
			if ( ! is_array( $pair ) || count( $pair ) !== 2 || ! is_array( $pair['woocommerce'] ?? null ) || ! is_array( $pair['magento'] ?? null ) || ! $pair['woocommerce'] || count( $pair['woocommerce'] ) !== count( $pair['magento'] ) || count( $pair['woocommerce'] ) > 20 ) { return self::error(); }
			$previous = array( 'woocommerce' => '', 'magento' => '' );
			$seen = array( 'woocommerce' => array(), 'magento' => array() );
			foreach ( $pair['woocommerce'] as $level => $unused ) {
				$tokens = array();
				foreach ( array( 'woocommerce', 'magento' ) as $side ) {
					if ( array_values( $pair[ $side ] ) !== $pair[ $side ] ) { return self::error(); }
					$node = $pair[ $side ][ $level ];
					if ( ! is_array( $node ) || ( count( $node ) !== 2 && count( $node ) !== 3 ) || array_diff( array_keys( $node ), array( 'id', 'name', 'create' ) ) || ( array_key_exists( 'create', $node ) && true !== $node['create'] ) || ! is_int( $node['id'] ?? null ) || ! Category_Mapping::id( $node['id'], true ) || ! is_string( $node['name'] ?? null ) || strlen( $node['name'] ) > 200 || sanitize_text_field( $node['name'] ) !== $node['name'] || ( ( ! $node['id'] || ! empty( $node['create'] ) ) && '' === $node['name'] ) ) { return self::error(); }
					$token = $node['id'] ? 'id:' . $node['id'] : $previous[ $side ] . '/name:' . $node['name'];
					if ( isset( $seen[ $side ][ $token ] ) || ( isset( $parents[ $side ][ $token ] ) && $parents[ $side ][ $token ] !== $previous[ $side ] ) ) { return self::error(); }
					$seen[ $side ][ $token ] = true;
					$parents[ $side ][ $token ] = $previous[ $side ];
					$tokens[ $side ] = $token;
				}
				if ( ! $pair['woocommerce'][ $level ]['id'] && ! $pair['magento'][ $level ]['id'] ) { return self::error(); }
				foreach ( array( 'woocommerce' => 'magento', 'magento' => 'woocommerce' ) as $side => $other ) {
					if ( isset( $links[ $side ][ $tokens[ $side ] ] ) && $links[ $side ][ $tokens[ $side ] ] !== $tokens[ $other ] ) { return self::error(); }
					$links[ $side ][ $tokens[ $side ] ] = $tokens[ $other ];
				}
				$previous = $tokens;
			}
		}
		return count( $links['woocommerce'] ) <= 100 ? $config : self::error();
	}

	/** Read committed shared identities; no catalog writes or configuration saves. */
	public static function hydrate( $config, array $account ) {
		$config = self::upgrade( $config );
		if ( is_wp_error( self::validate( $config ) ) ) { return $config; }
		foreach ( $config['pairs'] as &$pair ) {
			$original = $pair;
			foreach ( $pair['woocommerce'] as $level => $unused ) {
				$record = Category_Registry::get( self::key( $account, self::prefix( $original, $level + 1 ) ) );
				foreach ( array( 'woocommerce', 'magento' ) as $side ) {
					if ( ! $pair[ $side ][ $level ]['id'] && Category_Mapping::id( $record[ $side ] ?? null ) ) { $pair[ $side ][ $level ]['id'] = (int) $record[ $side ]; $pair[ $side ][ $level ]['create'] = true; }
				}
			}
		}
		unset( $pair );
		return $config;
	}

	/** Compile the same shared paths for either existing directional resolver. */
	public static function rows( $config, array $account, $direction ) {
		$config = self::hydrate( $config, $account );
		$valid = self::validate( $config );
		if ( is_wp_error( $valid ) ) { return $valid; }
		$source = 'import' === $direction ? 'magento' : 'woocommerce';
		$destination = 'import' === $direction ? 'woocommerce' : 'magento';
		$rows = array();
		foreach ( $config['pairs'] as $pair ) {
			$parent = 0;
			foreach ( $pair[ $source ] as $level => $node ) {
				if ( ! $node['id'] ) { break; }
				$target = $pair[ $destination ][ $level ];
				$rows[ $node['id'] ] = array( 'source_id' => $node['id'], 'destination_id' => ! empty( $target['create'] ) ? 0 : $target['id'], 'name' => $target['name'], 'parent_id' => $parent );
				$parent = $node['id'];
			}
		}
		return array_values( $rows );
	}

	/** Resolve and remember both sides so deferred creation also works in reverse. */
	public static function resolve( Category_Sync $service, array $account, $direction, $config, array $selected, $preflight = false ) {
		$original = self::upgrade( $config );
		$effective = self::hydrate( $original, $account );
		$rows = self::rows( $original, $account, $direction );
		if ( is_wp_error( $rows ) ) { return $rows; }
		$result = $service->resolve( $direction, $rows, $selected, $preflight );
		if ( is_wp_error( $result ) || $preflight ) { return $result; }
		$resolved = $service->resolved();
		$source = 'import' === $direction ? 'magento' : 'woocommerce';
		$destination = 'import' === $direction ? 'woocommerce' : 'magento';
		foreach ( $effective['pairs'] as $index => $pair ) {
			foreach ( $pair[ $source ] as $level => $node ) {
				if ( ! isset( $resolved[ $node['id'] ] ) ) { continue; }
				$record = array( $source => $node['id'], $destination => $resolved[ $node['id'] ] );
				$saved = $service->remember_pair( self::key( $account, self::prefix( $original['pairs'][ $index ], $level + 1 ) ), $record );
				if ( is_wp_error( $saved ) ) { return $saved; }
			}
		}
		return $result;
	}
}
