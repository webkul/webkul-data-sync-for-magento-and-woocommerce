<?php
/** Durable category identities and remote creation intents. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Registry {
	const OPTION = 'wkmc_category_registry';
	public static function get( $key ) { $all = get_option( self::OPTION, array() ); return $all[ $key ] ?? null; }
	public static function put( $key, array $record, $guard ) {
		if ( ! $guard->owned() ) { return Category_Mapping::error( __( 'Category operation ownership was lost. Retry the product sync.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$all = get_option( self::OPTION, array() );
		$all[ $key ] = $record;
		update_option( self::OPTION, $all, false );
		return self::get( $key ) === $record ? true : Category_Mapping::error( __( 'The category identity could not be saved. Retry to reconcile it.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
	public static function forget( $key, $guard ) {
		if ( ! $guard->owned() ) { return Category_Mapping::error( __( 'Category operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$all = get_option( self::OPTION, array() );
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
		return null === self::get( $key ) ? true : Category_Mapping::error( __( 'Category recovery is pending. Retry the product import.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
}
