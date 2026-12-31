<?php
/**
 * Service registration for the Webkul Data Sync for Magento and WooCommerce.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector;

defined( 'ABSPATH' ) || exit;

/** Plugin bootstrap. */
final class Plugin {
	/**
	 * Initialize after translations are available, once per request.
	 *
	 * @return void
	 */
	public static function boot() {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;
		if ( Requirements::check() ) {
			add_action( 'admin_notices', array( Requirements::class, 'notice' ) );
			return;
		}
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
			add_action( $hook, array( Core\Listing_Cache::class, 'term_changed' ), 10, 3 );
		}
		foreach ( array( 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted' ) as $hook ) {
			add_action( $hook, static function () { Core\Listing_Cache::invalidate( 'attributes' ); } );
		}
		( new Rest\Rest_Bootstrap() )->register();
		Deletion\Worker::register();
		( new Logs\Log_Retention() )->register();
		( new Sync\Queue() )->register();
		( new Sync\Export_Queue() )->register();
		( new Sync\Media_Queue() )->register();
		( new Sync\Category_Image_Queue() )->register();
		( new Sync\Queue( 'page' ) )->register();
		if ( is_admin() ) {
			add_action( 'admin_init', array( Installer::class, 'maybe_upgrade' ) );
			( new Admin\Admin_Bootstrap() )->register();
		}
		/** Fires after Lite requirements pass and its services register. Not a multi-account sync API. */
		do_action( 'wkmc_ready' );
	}
}
