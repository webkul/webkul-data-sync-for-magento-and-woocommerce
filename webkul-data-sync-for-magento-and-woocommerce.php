<?php
/**
 * Plugin Name: Webkul Data Sync for Magento and WooCommerce
 * Description: Import Magento products and CMS pages, export WooCommerce products, and update linked records.
 * Version: 1.0.0
 * Author: Webkul
 * Author URI: https://webkul.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: webkul-data-sync-for-magento-and-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC tested up to: 11.4
 *
 * @package Webkul\MagentoConnector
 */

defined( 'ABSPATH' ) || exit;

define( 'WKMC_VERSION', '1.0.0' );
define( 'WKMC_FILE', __FILE__ );
define( 'WKMC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WKMC_URL', plugin_dir_url( __FILE__ ) );

require_once WKMC_DIR . 'includes/autoload.php';

// WordPress matches dependencies by folder, including sites upgraded in place.
add_filter(
	'wp_plugin_dependencies_slug',
	static function ( $slug ) {
		return 'webkul-data-sync-for-magento-and-woocommerce' === $slug ? dirname( plugin_basename( WKMC_FILE ) ) : $slug;
	}
);

register_activation_hook( __FILE__, array( \Webkul\MagentoConnector\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Webkul\MagentoConnector\Installer::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'init', array( \Webkul\MagentoConnector\Plugin::class, 'boot' ) );
