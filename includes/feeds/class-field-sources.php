<?php
/**
 * Supported normalized simple-product fields.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Feeds;

defined( 'ABSPATH' ) || exit;

/** Fixed vocabulary shared by configuration, preview and future adapters. */
final class Field_Sources {
	/**
	 * Get field labels, types and compatible sources.
	 *
	 * @return array
	 */
	public static function all() {
		return array(
			'sku'               => array(
				'label'   => __( 'SKU', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'identity',
				'sources' => array( 'sku' ),
			),
			'name'              => array(
				'label'   => __( 'Product name', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'text',
				'sources' => array( 'name' ),
			),
			'description'       => array(
				'label'   => __( 'Description', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'html',
				'sources' => array( 'description', 'short_description' ),
			),
			'short_description' => array(
				'label'   => __( 'Short description', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'html',
				'sources' => array( 'short_description', 'description' ),
			),
			'regular_price'     => array(
				'label'   => __( 'Regular price', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'decimal',
				'sources' => array( 'regular_price', 'sale_price' ),
			),
			'sale_price'        => array(
				'label'   => __( 'Sale price', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'decimal',
				'sources' => array( 'sale_price', 'regular_price' ),
			),
			'stock_quantity'    => array(
				'label'   => __( 'Stock quantity and status', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'type'    => 'decimal',
				'sources' => array( 'stock_quantity' ),
			),
		);
	}
}
