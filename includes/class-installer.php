<?php
/**
 * Installation and deactivation for the Webkul Data Sync for Magento and WooCommerce.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector;

defined( 'ABSPATH' ) || exit;

/** Prepare connector storage and stop scheduled work without deleting data. */
final class Installer {
	/**
	 * Validate before activation; then prepare the versioned connector schema.
	 *
	 * @param bool $network_wide Whether this is network activation.
	 */
	public static function activate( $network_wide ) {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate Webkul Data Sync for Magento and WooCommerce separately for each site. Network activation is not supported yet.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$errors = Requirements::check();
		if ( $errors ) {
			wp_die( esc_html( implode( ' ', $errors ) ) );
		}
		$result = Migration\Schema_Upgrader::upgrade();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
	}

	/** Upgrade an already-active installation for an authorized administrator. */
	public static function maybe_upgrade() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$result = Migration\Schema_Upgrader::upgrade();
		if ( is_wp_error( $result ) ) {
			add_action(
				'admin_notices',
				static function () use ( $result ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
				}
			);
		}
	}

	/** Preserve data and stop log cleanup and import scheduling on deactivation. */
	public static function deactivate() {
		wp_clear_scheduled_hook( Logs\Log_Retention::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Deletion\Worker::HOOK, array(), 'wkmc-delete' );
		}
		Sync\Queue::deactivate();
		Sync\Export_Queue::deactivate();
		Sync\Media_Queue::deactivate();
		Sync\Category_Image_Queue::deactivate();
	}
}
