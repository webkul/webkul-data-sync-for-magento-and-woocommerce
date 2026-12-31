<?php
/**
 * WooCommerce menu and setup screens for the connector.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Admin;

defined( 'ABSPATH' ) || exit;

/** WooCommerce submenu and React root. */
final class Admin_Menu {
	const SLUG        = 'wkmc';
	const WIZARD_SLUG = 'wkmc-setup';

	/** Register the menu after WooCommerce and position it last. */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_menu', array( $this, 'position_menu' ), PHP_INT_MAX );
		add_action( 'admin_head', array( $this, 'hide_wizard_menu' ) );
		add_filter( 'screen_settings', array( $this, 'screen_settings' ), 10, 2 );
	}

	/**
	 * Provide core's top-right Screen Options panel for the React list table.
	 *
	 * @param string     $settings Existing screen settings HTML.
	 * @param \WP_Screen $screen   Current admin screen.
	 * @return string
	 */
	public function screen_settings( $settings, $screen = null ) {
		if ( $screen && 'woocommerce_page_' . self::SLUG === $screen->id && current_user_can( 'manage_woocommerce' ) ) {
			$settings .= '<div id="wkmc-list-screen-settings"></div>';
		}
		return $settings;
	}

	/**
	 * Place our entry right after "Orders" in the WooCommerce menu. Runs last, after
	 * WooCommerce and other plugins have added their submenus.
	 */
	public function position_menu() {
		global $submenu;
		if ( empty( $submenu['woocommerce'] ) || ! is_array( $submenu['woocommerce'] ) ) {
			return;
		}
		$items = array_values( $submenu['woocommerce'] );
		$ours  = null;
		foreach ( $items as $i => $item ) {
			if ( isset( $item[2] ) && self::SLUG === $item[2] ) {
				$ours = $item;
				unset( $items[ $i ] );
				break;
			}
		}
		if ( null === $ours ) {
			return;
		}
		$items = array_values( $items );
		$after = null;
		foreach ( $items as $i => $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			// HPOS orders screen, or the legacy post-type screen.
			if ( 'wc-orders' === $slug || 'edit.php?post_type=shop_order' === $slug ) {
				$after = $i;
				break;
			}
		}
		if ( null === $after ) {
			$items[] = $ours; // Orders not found (e.g. no access): keep it in the menu.
		} else {
			array_splice( $items, $after + 1, 0, array( $ours ) );
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reordering core's submenu array is the documented way to position a submenu.
		$submenu['woocommerce'] = $items;
	}

	/** Register the management screen. */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Webkul Data Sync for Magento and WooCommerce', 'webkul-data-sync-for-magento-and-woocommerce' ),
			__( 'Magento Connector', 'webkul-data-sync-for-magento-and-woocommerce' ),
			'manage_woocommerce',
			self::SLUG,
			array( $this, 'render_dashboard' )
		);
		add_submenu_page( 'woocommerce', __( 'Magento setup', 'webkul-data-sync-for-magento-and-woocommerce' ), __( 'Magento setup', 'webkul-data-sync-for-magento-and-woocommerce' ), 'manage_woocommerce', self::WIZARD_SLUG, array( $this, 'render_wizard' ) );
	}

	/** Render only for authorized store managers. */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this connector.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		echo '<div class="wrap wkmc-wrap"><div id="wkmc-admin-root">';
		if ( ! Assets::available() ) {
			echo '<h1>' . esc_html__( 'Webkul Data Sync for Magento and WooCommerce', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'The connector interface files are missing. Please reinstall a complete plugin package.', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p></div>';
		} else {
			echo '<p role="status">' . esc_html__( 'Loading Webkul Data Sync for Magento and WooCommerce…', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p><noscript><p>' . esc_html__( 'Enable JavaScript to use the connector interface.', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p></noscript>';
		}
		echo '</div></div>';
	}
	/** Keep the setup route accessible without adding a second sidebar item. */
	public function hide_wizard_menu() {
		remove_submenu_page( 'woocommerce', self::WIZARD_SLUG );
	}

	/** Render the capability-protected setup wizard root. */
	public function render_wizard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this connector.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		echo '<div id="wkmc-wizard-root" class="wkmc-wizard-root">';
		if ( Assets::available( 'wizard' ) ) {
			echo '<p role="status">' . esc_html__( 'Loading Magento setup…', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p><noscript><p>' . esc_html__( 'Enable JavaScript to use the setup wizard.', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p></noscript>';
		} else {
			echo '<h1>' . esc_html__( 'Magento setup', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</h1><p>' . esc_html__( 'The setup interface files are missing. Please reinstall a complete plugin package.', 'webkul-data-sync-for-magento-and-woocommerce' ) . '</p>';
		}
		echo '</div>';
	}
}
