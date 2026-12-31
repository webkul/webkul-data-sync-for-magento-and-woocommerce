<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

/** Register REST independently of the admin-screen lifecycle. */
final class Rest_Bootstrap {
	/** Attach route registration to the REST initialization hook. */
	public function register() {
		add_action( 'rest_api_init', array( new Logs_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Dashboard_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Accounts_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Settings_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Sync_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Import_Jobs_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Export_Jobs_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Media_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Category_Images_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new CMS_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Imported_Products_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Export_Products_Controller(), 'register_routes' ) );
	}
}
