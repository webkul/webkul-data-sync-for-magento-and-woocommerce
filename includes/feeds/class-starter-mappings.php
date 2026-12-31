<?php
/**
 * Defaults for manual simple-product mapping.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Feeds;

defined( 'ABSPATH' ) || exit;

/** Defaults contain no remote data and perform no writes. */
final class Starter_Mappings {
	/**
	 * Build independent import and export profiles.
	 *
	 * @return array
	 */
	public static function defaults() {
		$keys    = array_keys( Field_Sources::all() );
		$profile = array(
			'mapping'         => array_combine( $keys, $keys ),
			'selected_fields' => $keys,
		);
		return array(
			'version'         => 2,
			'field_extensions' => array(),
			'pricing_rules' => array(),
			'inventory_rules' => array(),
			'product_types' => array(),
			'product_scopes' => \Webkul\MagentoConnector\Api\Product_Scopes::defaults(),
			'direction'       => 'import',
			'create_new'      => true,
			'update_existing' => true,
			'profiles'        => array(
				'import' => $profile,
				'export' => $profile,
			),
			'operations'      => array(
				'import' => array(
					'create_new'      => true,
					'update_existing' => true,
				),
				'export' => array(
					'create_new'      => true,
					'update_existing' => true,
				),
			),
			'product_status'  => array(
				'import' => \Webkul\MagentoConnector\Sync\Publication_Status::defaults(),
				'export' => \Webkul\MagentoConnector\Sync\Publication_Status::defaults(),
			),
			'images'          => array(
				'import' => \Webkul\MagentoConnector\Sync\Media_Policy::defaults(),
				'export' => \Webkul\MagentoConnector\Sync\Media_Policy::defaults(),
			),
			'tags'            => \Webkul\MagentoConnector\Sync\Product_Tags::defaults(),
			'categories'      => array(),
			'product_attributes' => array(),
			'product_categories' => \Webkul\MagentoConnector\Sync\Category_Pairs::defaults(),
			'export_creation' => \Webkul\MagentoConnector\Sync\Export_Creation::defaults(),
		);
	}
}
