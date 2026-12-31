<?php
/**
 * Admin assets for the Webkul Data Sync for Magento and WooCommerce.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Admin;

defined( 'ABSPATH' ) || exit;

/** Screen-scoped compiled WordPress assets. */
final class Assets {
	/** Register the enqueue callback. */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Check the complete admin bundle before exposing it.
	 *
	 * @param string $entry Bundle name.
	 * @return bool
	 */
	public static function available( $entry = 'admin' ) {
		if ( ! in_array( $entry, array( 'admin', 'wizard' ), true ) ) {
			return false;
		}
		return is_readable( WKMC_DIR . 'build/' . $entry . '.asset.php' ) && is_readable( WKMC_DIR . 'build/' . $entry . '.js' ) && is_readable( WKMC_DIR . 'build/' . $entry . '.css' );
	}

	/**
	 * Enqueue only on the connector management screen.
	 *
	 * @param string $hook_suffix Current screen hook.
	 */
	public function enqueue( $hook_suffix ) {
		$screens = array(
			'woocommerce_page_wkmc'       => 'admin',
			'woocommerce_page_wkmc-setup' => 'wizard',
		);
		$entry   = $screens[ $hook_suffix ] ?? '';
		if ( ! $entry || ! current_user_can( 'manage_woocommerce' ) || ! self::available( $entry ) ) {
			return;
		}
		$handle = 'wkmc-' . $entry;
		$asset  = require WKMC_DIR . 'build/' . $entry . '.asset.php';
		wp_enqueue_script( $handle, WKMC_URL . 'build/' . $entry . '.js', $asset['dependencies'], $asset['version'], true );
		wp_localize_script(
			$handle,
			'wkmcAdmin',
			apply_filters( 'wkmc_admin_config', array(
				'restUrl'       => esc_url_raw( rest_url( 'wkmc/v1/' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'uninstall'     => current_user_can( 'manage_options' ) ? array(
					'removeData' => \Webkul\MagentoConnector\Uninstaller::enabled(),
				) : null,
				'tablePrefsKey' => 'wkmc-tables-' . get_current_blog_id() . '-' . get_current_user_id(),
				'dashboardUrl'  => admin_url( 'admin.php?page=wkmc' ),
				'manageUrl'     => admin_url( 'admin.php?page=wkmc&tab=account' ),
				'wizardUrl'     => admin_url( 'admin.php?page=wkmc-setup' ),
			), $entry )
		);
		wp_set_script_translations( $handle, 'webkul-data-sync-for-magento-and-woocommerce', WKMC_DIR . 'languages' );
		wp_enqueue_style( $handle, WKMC_URL . 'build/' . $entry . '.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( $handle, 'rtl', 'replace' );
		if ( 'admin' === $entry ) {
			\Webkul\MagentoConnector\Core\Extension_Registry::enqueue_admin_assets( $handle );
		}
	}
}
