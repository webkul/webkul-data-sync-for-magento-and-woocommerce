<?php
/** Exact, read-only attribute matching when no saved pair exists. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

final class Attribute_Auto {
	private static function eligible( array $attribute ) {
		return Attribute_Mapping::supported( $attribute ) && false !== ( $attribute['is_user_defined'] ?? true ) && ! in_array( $attribute['attribute_code'], array( 'custom_design', 'page_layout', 'custom_layout', 'gift_message_available', 'gift_wrapping_available', 'msrp_enabled' ), true );
	}

	private static function failure( $name ) {
		/* translators: %s: WooCommerce attribute name or Magento attribute set label. */
		return Attribute_Mapping::error( sprintf( __( 'Attribute "%s" has no unique automatic match. Create matching attributes in both stores or save an explicit Attribute Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ), $name ) );
	}

	/** Import only supported custom fields present on this product, excluding variation axes. */
	public static function import_rows( array $raw, array $config, $client, array &$skipped = array() ) {
		$rows     = $config['product_attributes'] ?? array();
		$custom   = array_column( $raw['custom_attributes'] ?? array(), 'value', 'attribute_code' );
		$unmapped = array_filter(
			array_keys( $custom ),
			static function ( $code ) use ( $config ) {
				return ! Attribute_Mapping::find( $config, 'magento_code', $code ) && Attribute_Mapping::supported(
					array(
						'attribute_code' => $code,
						'frontend_input' => 'select',
					)
				);
			}
		);
		if ( ! $unmapped ) {
			return $rows; }
		$catalog = $client->request( 'GET', '/V1/products/attribute-sets/' . (int) ( $raw['attribute_set_id'] ?? 0 ) . '/attributes' );
		if ( is_wp_error( $catalog ) ) {
			return $catalog; }
		if ( ! is_array( $catalog ) ) {
			return self::failure( __( 'Magento attribute set', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$axes = array_map( 'strval', array_column( $raw['extension_attributes']['configurable_product_options'] ?? array(), 'attribute_id' ) );
		$used = array_column( $rows, 'woocommerce_id' );
		$candidates = array();
		$local_attributes = wc_get_attribute_taxonomies();
		foreach ( $catalog as $attribute ) {
			if ( ! is_array( $attribute ) || ! self::eligible( $attribute ) || ! in_array( $attribute['attribute_code'], $unmapped, true ) || in_array( (string) ( $attribute['attribute_id'] ?? '' ), $axes, true ) ) {
				continue; }
			$matches = array_values(
				array_filter(
					$local_attributes,
					static function ( $local ) use ( $attribute ) {
						return $local->attribute_name === $attribute['attribute_code'] || $local->attribute_label === ( $attribute['default_frontend_label'] ?? $attribute['attribute_code'] );
					}
				)
			);
			if ( count( $matches ) !== 1 || in_array( (int) $matches[0]->attribute_id, $used, true ) ) {
				$skipped[] = $attribute['attribute_code'];
				continue;
			}
			$candidates[ (int) $matches[0]->attribute_id ][] = $attribute['attribute_code'];
		}
		// Never let Magento catalog order decide which field owns a shared destination.
		foreach ( $candidates as $id => $codes ) {
			$row = array(
				'woocommerce_id' => $id,
				'magento_code'   => $codes[0],
				'options'        => array(),
			);
			if ( count( $codes ) !== 1 || ! Attribute_Mapping::taxonomy( $row ) ) {
				$skipped = array_merge( $skipped, $codes );
				continue;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/** Match current global attributes; include previous source baselines to clear removed attributes. */
	public static function export_rows( $product, array $config, array $catalog, array $previous ) {
		$rows       = $config['product_attributes'] ?? array();
		$used       = array_column( $rows, 'magento_code' );
		$attributes = $product->get_attributes();
		$names      = array_unique( array_merge( array_keys( $attributes ), array_keys( array_filter( $previous ) ) ) );
		foreach ( $names as $name ) {
			$attribute = $attributes[ $name ] ?? null;
			if ( $attribute && $attribute->get_variation() ) {
				continue; }
			$id = $attribute ? (int) $attribute->get_id() : (int) wc_attribute_taxonomy_id_by_name( $name );
			if ( ! $id ) {
				if ( $attribute ) {
					/* translators: %s: Name of the product-specific WooCommerce attribute. */
					return Attribute_Mapping::error( sprintf( __( 'Attribute "%s" is product-specific. Use an existing WooCommerce global attribute for ordinary attribute synchronization.', 'webkul-data-sync-for-magento-and-woocommerce' ), $attribute->get_name() ) );
				}
				continue;
			}
			if ( Attribute_Mapping::find( $config, 'woocommerce_id', $id ) ) {
				continue; }
			$local = wc_get_attribute( $id );
			if ( ! $local ) {
				return self::failure( $name ); }
			$slug    = wc_attribute_taxonomy_slug( $local->slug );
			$matches = array_values(
				array_filter(
					$catalog,
					static function ( $remote ) use ( $slug, $local ) {
						return is_array( $remote ) && self::eligible( $remote ) && ( $remote['attribute_code'] === $slug || ( $remote['default_frontend_label'] ?? '' ) === $local->name );
					}
				)
			);
			if ( count( $matches ) !== 1 || in_array( $matches[0]['attribute_code'], $used, true ) ) {
				return self::failure( $local->name ); }
			$code   = $matches[0]['attribute_code'];
			$rows[] = array(
				'woocommerce_id' => $id,
				'magento_code'   => $code,
				'options'        => array(),
			);
			$used[] = $code;
		}
		return $rows;
	}
}
