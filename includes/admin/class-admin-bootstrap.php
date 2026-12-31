<?php
/**
 * Admin hooks for the Webkul Data Sync for Magento and WooCommerce.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Admin;

defined( 'ABSPATH' ) || exit;

/** Register admin-only services. */
final class Admin_Bootstrap {
	/** Register the plugin row links, menu and screen-specific assets. */
	public function register() {
		add_filter( 'plugin_action_links_' . plugin_basename( WKMC_FILE ), array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		( new Admin_Menu() )->register();
		( new Assets() )->register();
	}

	/**
	 * Link store managers to the dashboard, settings and Pro add-on.
	 *
	 * @param string[] $links Existing plugin actions.
	 * @return string[]
	 */
	public function action_links( $links ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $links;
		}

		$dashboard = admin_url( 'admin.php?page=' . Admin_Menu::SLUG );
		$actions   = array(
			'wkmc_dashboard' => '<a href="' . esc_url( $dashboard ) . '">' . esc_html__( 'Dashboard', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</a>',
			'wkmc_settings'  => '<a href="' . esc_url( add_query_arg( 'tab', 'settings', $dashboard ) ) . '">' . esc_html__( 'Settings', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</a>',
		);
		$pro       = $this->pro_action();
		if ( '' !== $pro ) {
			$actions['wkmc_pro'] = $pro;
		}
		return array_merge( $actions, $links );
	}

	/** Show the appropriate action even when Pro was installed in a renamed directory. */
	private function pro_action() {
		$installed = '';
		foreach ( get_plugins() as $file => $plugin ) {
			if ( 'webkul-data-sync-for-magento-and-woocommerce-pro' !== $plugin['TextDomain'] && 'Webkul Data Sync for Magento and WooCommerce Pro' !== $plugin['Name'] ) {
				continue;
			}
			if ( is_plugin_active( $file ) ) {
				return esc_html__( 'Pro', 'webkul-data-sync-for-magento-and-woocommerce' );
			}
			$installed = $file;
		}

		if ( ! $installed ) {
			return '<a href="' . esc_url( 'https://store.webkul.com/woocommerce-plugins.html' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get Pro', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</a>';
		}
		if ( ! current_user_can( 'activate_plugin', $installed ) ) {
			return '';
		}

		$url = admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $installed ) );
		$url = wp_nonce_url( $url, 'activate-plugin_' . $installed );
		return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Activate Pro', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</a>';
	}

	/**
	 * Add the Webkul help desk only to this connector's row.
	 *
	 * @param string[] $links Existing row metadata.
	 * @param string   $file  Plugin basename.
	 * @return string[]
	 */
	public function row_meta( $links, $file ) {
		if ( plugin_basename( WKMC_FILE ) === $file ) {
			$links['wkmc_support'] = '<a href="' . esc_url( 'https://webkul.uvdesk.com/' ) . '">' . esc_html__( 'Community support', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</a>';
		}
		return $links;
	}
}
