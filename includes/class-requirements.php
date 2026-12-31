<?php
/**
 * Runtime requirements for the Webkul Data Sync for Magento and WooCommerce.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector;

defined( 'ABSPATH' ) || exit;

/** Runtime dependency checks shared with activation. */
final class Requirements {
	/**
	 * Return translated unmet dependency messages.
	 *
	 * @return string[]
	 */
	public static function check() {
		global $wp_version;
		$errors = array();
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			$errors[] = __( 'Webkul Data Sync for Magento and WooCommerce requires PHP 7.4 or later.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		if ( version_compare( (string) $wp_version, '6.6', '<' ) ) {
			$errors[] = __( 'Webkul Data Sync for Magento and WooCommerce requires WordPress 6.6 or later.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '9.0', '<' ) ) {
			$errors[] = __( 'Webkul Data Sync for Magento and WooCommerce requires WooCommerce 9.0 or later to be active.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		return $errors;
	}

	/** Display unmet dependencies only to plugin administrators. */
	public static function notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		foreach ( self::check() as $message ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}
