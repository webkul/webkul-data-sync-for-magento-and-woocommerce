<?php
/** Normalized image manifests and non-destructive assignment rules. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Media_Manifest {

	public static function import( $entries, array $policy, $variation = false ) {
		if ( ! $policy['enabled'] || ( $variation && ! $policy['variations'] ) ) { return array(); }
		if ( ! is_array( $entries ) || array_values( $entries ) !== $entries ) { return self::invalid(); }
		$images = array();
		$seen = array();
		$main = null;
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) || isset( $seen[ $entry['id'] ] ) ) { return self::invalid(); }
			$seen[ $entry['id'] ] = true;
			if ( 'image' !== ( $entry['media_type'] ?? '' ) ) { return Media_Policy::error( 'format', __( 'This product contains unsupported media. Only JPEG, PNG and GIF images can be transferred.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( ! is_string( $entry['file'] ?? null ) || ! is_array( $entry['types'] ?? null ) || ! is_numeric( $entry['position'] ?? null ) || ! is_bool( $entry['disabled'] ?? null ) || ! is_scalar( $entry['label'] ?? '' ) ) { return self::invalid(); }
			$row = array( 'key' => (string) $entry['id'], 'file' => $entry['file'], 'label' => (string) ( $entry['label'] ?? '' ), 'position' => (int) $entry['position'], 'role' => 'gallery' );
			if ( in_array( 'image', $entry['types'], true ) ) {
				if ( null !== $main ) { return self::invalid(); }
				$main = $row;
			}
			if ( ! $entry['disabled'] ) { $images[] = $row; }
		}
		usort( $images, static function ( $a, $b ) { return ( $a['position'] <=> $b['position'] ) ?: ( (int) $a['key'] <=> (int) $b['key'] ); } );
		$main = $main ?? ( $images[0] ?? null );
		$result = array();
		if ( $main && ( $variation || $policy['featured'] ) ) { $main['role'] = 'featured'; $result[] = $main; }
		if ( ! $variation && $policy['gallery'] ) {
			foreach ( $images as $row ) {
				if ( $main && $policy['featured'] && $row['key'] === $main['key'] ) { continue; }
				$result[] = $row;
			}
		}
		return count( $result ) > 50 ? Media_Policy::error( 'limit', __( 'Image transfer supports up to 50 images per product.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) : $result;
	}

	public static function export( $product, array $policy ) {
		$variation = $product->is_type( 'variation' );
		if ( ! $policy['enabled'] || ( $variation && ! $policy['variations'] ) ) { return array(); }
		$ids = array();
		$main = (int) $product->get_image_id( 'edit' );
		if ( $main && ( $variation || $policy['featured'] ) ) { $ids[ $main ] = 'featured'; }
		if ( ! $variation && $policy['gallery'] ) {
			foreach ( $product->get_gallery_image_ids( 'edit' ) as $id ) { if ( ! isset( $ids[ $id ] ) ) { $ids[ $id ] = 'gallery'; } }
		}
		if ( count( $ids ) > 50 ) { return Media_Policy::error( 'limit', __( 'Image transfer supports up to 50 images per product.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$result = array();
		foreach ( $ids as $id => $role ) {
			$result[] = array( 'key' => (string) $id, 'file' => (string) get_attached_file( $id ), 'label' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ), 'position' => count( $result ) + 1, 'role' => $role );
		}
		return $result;
	}

	/** Missing desired keys mean excluded/absent source, never clearing. */
	public static function assign( array $current, array $previous, array $desired, $variation ) {
		$result = $current + array( 'featured' => 0, 'gallery' => array() );
		$result['conflicts'] = 0;
		$result['gallery_owned'] = $previous['gallery'] ?? array();
		$incoming_main = 0;
		if ( ! empty( $desired['featured'] ) ) {
			if ( ( ! $result['featured'] && empty( $previous['featured'] ) ) || $result['featured'] === ( $previous['featured'] ?? 0 ) || $result['featured'] === $desired['featured'] ) { $result['featured'] = $desired['featured']; }
			else { ++$result['conflicts']; $incoming_main = $desired['featured']; }
		}
		if ( ! $variation && isset( $desired['gallery'] ) ) {
			$old = $previous['gallery'] ?? array();
			$managed = array_values( array_intersect( $result['gallery'], $old ) );
			if ( $managed !== $old ) {
				++$result['conflicts']; // A user removed/reordered managed gallery entries.
			} else {
				$manual = array_values( array_diff( $result['gallery'], $old ) );
				$result['gallery'] = array_values( array_unique( array_merge( $manual, $desired['gallery'], $incoming_main ? array( $incoming_main ) : array() ) ) );
				$result['gallery_owned'] = array_values( array_unique( array_merge( $desired['gallery'], $incoming_main ? array( $incoming_main ) : array() ) ) );
			}
		}
		return $result;
	}

	public static function signature( array $manifest ) { return hash( 'sha256', json_encode( $manifest ) ); }

	private static function invalid() { return Media_Policy::error( 'manifest', __( 'Magento returned ambiguous or invalid image metadata.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
}
