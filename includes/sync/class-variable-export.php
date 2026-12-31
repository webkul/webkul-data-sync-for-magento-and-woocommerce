<?php
/** Configurable export orchestration. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Variable_Export {
	/** Resolve exact existing labels; never create Magento attributes/options. */
	public static function match( $name, $label, array $attributes ) {
		$matches = array_values( array_filter( $attributes, static function ( $a ) use ( $name ) { return ( $a['attribute_code'] ?? null ) === $name || ( $a['default_frontend_label'] ?? null ) === $name; } ) );
		if ( '' === $label || count( $matches ) !== 1 ) { return self::error(); }
		$a = $matches[0];
		if ( empty( $a['attribute_id'] ) || 'select' !== ( $a['frontend_input'] ?? '' ) || 'global' !== ( $a['scope'] ?? '' ) ) { return self::error(); }
		$options = array_values( array_filter( $a['options'] ?? array(), static function ( $o ) use ( $label ) { return ( $o['label'] ?? null ) === $label && isset( $o['value'] ) && ctype_digit( (string) $o['value'] ) && (int) $o['value'] > 0; } ) );
		if ( count( $options ) !== 1 ) {
			return Product_Export::error( 'variable_option', sprintf(
				/* translators: 1: attribute code, 2: WooCommerce label, 3: Magento label. */
				__( 'Variation attribute "%1$s", WooCommerce option "%2$s": Magento must contain exactly one option labelled "%3$s". Use identical option labels in both stores.', 'webkul-data-sync-for-magento-and-woocommerce' ),
				$a['attribute_code'], $label, $label
			) );
		}
		return array( 'code' => $a['attribute_code'], 'id' => (int) $a['attribute_id'], 'value' => (string) $options[0]['value'], 'label' => $a['default_frontend_label'] ?? $name );
	}

	/** Preflight every record before staging the parent and writing children. */
	public static function run( $parent, array $input, array $account, array $config, $client, callable $write, ?array $verified_parent = null ) {
		if ( $parent->get_manage_stock( 'edit' ) && in_array( 'stock_quantity', $config['profiles']['export']['selected_fields'] ?? array(), true ) ) {
			return Product_Export::error( 'shared_stock', __( 'Shared parent inventory cannot be split between Magento variations. Exclude stock quantity from Export Mapping or manage stock separately on each WooCommerce variation.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$scope = $account['id'] . ':' . $account['store_code'];
		$progress = $parent->get_meta( '_wkmc_variable_export_progress', true );
		if ( $progress && ( ! is_array( $progress ) || ( $progress['scope'] ?? '' ) !== $scope || ( $progress['sku'] ?? '' ) !== $parent->get_sku() ) ) { return self::error(); }
		$media_resume = (bool) $progress || (bool) $parent->get_meta( '_wkmc_variable_export_pending', true );
		$progress = $progress ?: array( 'scope' => $scope, 'sku' => $parent->get_sku(), 'children' => array() );
		$remote = $verified_parent ?? $client->product( $parent->get_sku() );
		if ( is_wp_error( $remote ) && 'wkmc_http_404' !== $remote->get_error_code() ) { return $remote; }
		$overrides = array_merge( Export_List::listing( $parent, $account ), array_intersect_key( $input, array_flip( array( 'attribute_set_id', 'tax_class_id', 'weight' ) ) ) );
		$set = is_wp_error( $remote ) ? ( $overrides['attribute_set_id'] ?? $config['export_creation']['attribute_set_id'] ) : ( $remote['attribute_set_id'] ?? 0 );
		if ( ! $set ) { return self::error(); }
		$axes = array();
		foreach ( $parent->get_attributes() as $attribute ) {
			if ( $attribute->get_variation() ) { $axes[ sanitize_title( $attribute->get_name() ) ] = $attribute; }
		}
		if ( ! $axes || ! $parent->get_children() || count( $parent->get_children() ) > 100 ) { return self::error(); }
		$catalog = $client->request( 'GET', '/V1/products/attribute-sets/' . (int) $set . '/attributes' );
		if ( is_wp_error( $catalog ) ) { return $catalog; }
		if ( ! is_array( $catalog ) || array_values( $catalog ) !== $catalog ) { return self::error(); }
		$selected = array();
		foreach ( $axes as $name => $axis ) {
			$match_name = $axis->is_taxonomy() ? substr( $name, 3 ) : $axis->get_name();
			$explicit = $axis->is_taxonomy() ? Attribute_Mapping::find( $config, 'woocommerce_id', (int) $axis->get_id() ) : null;
			if ( $explicit ) { $match_name = $explicit['magento_code']; }
			$matches = array_values( array_filter( $catalog, static function ( $attribute ) use ( $match_name, $explicit ) {
				return is_array( $attribute ) && ( ( $attribute['attribute_code'] ?? null ) === $match_name || ( ! $explicit && ( $attribute['default_frontend_label'] ?? null ) === $match_name ) );
			} ) );
			if ( 1 !== count( $matches ) ) {
				return Product_Export::error( 'variable_attribute', sprintf(
					/* translators: 1: Magento attribute set ID, 2: variation attribute name. */
					__( 'Magento attribute set %1$d must contain one matching attribute for "%2$s". Choose an attribute set containing all variation attributes, or add the missing attribute in Magento.', 'webkul-data-sync-for-magento-and-woocommerce' ),
					$set,
					$match_name
				) );
			}
			$code = $matches[0]['attribute_code'] ?? '';
			if ( ! is_string( $code ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $code ) || isset( $selected[ $code ] ) ) { return self::error(); }
			if ( ! $explicit && Attribute_Mapping::find( $config, 'magento_code', $code ) ) { return Product_Export::error( 'variable_attribute', __( 'This Magento variation attribute has an explicit mapping to a different WooCommerce attribute. Use that mapped attribute.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$selected[ $code ] = true;
		}
		// Fetch full options/scope only for axes used by this product. Required creation
		// fields are validated independently by each guarded product preflight.
		$attributes = array();
		foreach ( array_keys( $selected ) as $code ) {
			$full = $client->request( 'GET', '/V1/products/attributes/' . $code );
			if ( is_wp_error( $full ) ) { return $full; }
			if ( ( $full['attribute_code'] ?? '' ) !== $code ) { return self::error(); }
			$attributes[] = $full;
		}

		$records = array(); $skus = array( $parent->get_sku() => true ); $combinations = array(); $options = array();
		$renamed = array();
		foreach ( $parent->get_children() as $id ) {
			$child = wc_get_product( $id );
			if ( ! $child || ! $child->is_type( 'variation' ) || $child->get_parent_id() !== $parent->get_id() || ! current_user_can( 'edit_post', $id ) || $child->is_virtual() || $child->is_downloadable() || '' === $child->get_sku() || isset( $skus[ $child->get_sku() ] ) ) { return self::error(); }
			$skus[ $child->get_sku() ] = true; $custom = array(); $combination = array();
			$values = $child->get_attributes();
			if ( count( $values ) !== count( $axes ) ) { return self::error(); }
			foreach ( $axes as $name => $axis ) {
				$value = $values[ $name ] ?? '';
				if ( '' === $value ) { return self::error(); }
				$label = $value;
				if ( $axis->is_taxonomy() ) {
					$term = get_term_by( 'slug', $value, $name );
					if ( ! $term || ! in_array( $term->term_id, $axis->get_options(), true ) ) { return self::error(); }
					$label = $term->name;
				} elseif ( ! in_array( $value, $axis->get_options(), true ) ) { return self::error(); }
				$explicit = $axis->is_taxonomy() ? Attribute_Mapping::find( $config, 'woocommerce_id', (int) $axis->get_id() ) : null;
				if ( $explicit ) {
					$matches = array_values( array_filter( $attributes, static function ( $a ) use ( $explicit ) { return $a['attribute_code'] === $explicit['magento_code']; } ) );
					if ( count( $matches ) !== 1 ) { return self::error(); }
					$a = $matches[0];
					$valid = Attribute_Mapping::metadata( $explicit, $a, true );
					if ( is_wp_error( $valid ) ) { return $valid; }
					$option = Attribute_Mapping::option( $explicit, 'export', (int) $term->term_id, $a );
					if ( is_wp_error( $option ) ) { return $option; }
					$match = array( 'code' => $a['attribute_code'], 'id' => (int) $a['attribute_id'], 'value' => $option, 'label' => $a['default_frontend_label'] ?? $a['attribute_code'] );
				} else {
					$match = self::match( $axis->is_taxonomy() ? substr( $name, 3 ) : $axis->get_name(), $label, $attributes );
				}
				if ( is_wp_error( $match ) ) { return $match; }
				if ( isset( $combination[ $match['code'] ] ) ) { return self::error(); }
				$combination[ $match['code'] ] = $match['value'];
				$custom[] = array( 'attribute_code' => $match['code'], 'value' => $match['value'] );
				$options[ $match['id'] ]['attribute_id'] = (string) $match['id'];
				$options[ $match['id'] ]['label'] = $match['label'];
				$options[ $match['id'] ]['values'][ $match['value'] ] = array( 'value_index' => (int) $match['value'] );
			}
			$child_input = array_merge( $input, $overrides, array( 'sku' => $child->get_sku(), 'attribute_set_id' => (int) $set ) );
			unset( $child_input['product_id'], $child_input['update_only'] );
			$context = array( 'row_update' => true === ( $input['update_only'] ?? false ), 'payload' => array( 'visibility' => 1, 'custom_attributes' => $custom ), 'preflight' => true );
			$check = $write( $child_input, $context );
			if ( is_wp_error( $check ) ) { return $check; }
			if ( ! $check['creating'] ) {
				if ( isset( $check['remote']['sku'] ) && $check['remote']['sku'] !== $child->get_sku() ) {
					$renamed[ $check['remote']['id'] ] = $child->get_sku();
				}
				$parents = $client->configurable_parents( (int) $check['remote']['id'] );
				if ( is_wp_error( $parents ) ) { return $parents; }
				foreach ( $parents as $owner ) {
					if ( is_wp_error( $remote ) || (int) $owner['id'] !== (int) $remote['id'] ) { return self::error(); }
				}
			}
			if ( ! $check['creating'] && (int) ( $check['remote']['attribute_set_id'] ?? 0 ) !== (int) $set ) { return self::error(); }
			if ( 'skipped' === ( $check['outcome'] ?? '' ) && ! $check['creating'] ) {
				$effective = array_column( $check['remote']['custom_attributes'] ?? array(), 'value', 'attribute_code' );
				foreach ( $combination as $code => $value ) {
					if ( ! isset( $effective[ $code ] ) || '' === (string) $effective[ $code ] ) { return self::error(); }
					$combination[ $code ] = (string) $effective[ $code ];
				}
			}
			if ( 'skipped' !== ( $check['outcome'] ?? '' ) || ! $check['creating'] ) {
				ksort( $combination ); $key = wp_json_encode( $combination );
				if ( isset( $combinations[ $key ] ) ) { return self::error(); }
				$combinations[ $key ] = $child->get_sku();
			}
			if ( 'skipped' === ( $check['outcome'] ?? '' ) ) { $records[] = array( 'skipped' => $check ); continue; }
			$source = $child->get_data(); unset( $source['meta_data'] );
			$fingerprint = hash( 'sha256', wp_json_encode( array( $source, $child_input, $config, $custom ) ) );
			$done = $progress['children'][ $id ] ?? null;
			if ( $done && ! $check['creating'] && $done['fingerprint'] === $fingerprint && (int) $done['result']['remote_id'] === (int) $check['remote']['id'] ) {
				$records[] = array( 'completed' => $done['result'] ); continue;
			}
			$context['preflight'] = false; $records[] = array( $child_input, $context, 'id' => $id, 'fingerprint' => $fingerprint );
		}
		if ( ! is_wp_error( $remote ) && ! empty( $remote['extension_attributes']['configurable_product_links'] ) ) {
			$retained = $client->request( 'GET', '/V1/configurable-products/' . rawurlencode( $remote['sku'] ?? $parent->get_sku() ) . '/children' );
			if ( is_wp_error( $retained ) ) { return $retained; }
			if ( ! is_array( $retained ) || array_values( $retained ) !== $retained || count( $retained ) > 100 ) { return self::error(); }
			$expected = array_map( 'intval', $remote['extension_attributes']['configurable_product_links'] );
			$actual = array_map( 'intval', array_column( $retained, 'id' ) ); sort( $expected ); sort( $actual );
			if ( $expected !== $actual || count( array_unique( $actual ) ) !== count( $actual ) ) { return self::error(); }
			foreach ( $retained as $child ) {
				// The child still has its original Magento SKU during preflight.
				if ( isset( $renamed[ $child['id'] ] ) ) {
					$child['sku'] = $renamed[ $child['id'] ];
				}
				$values = array_column( $child['custom_attributes'] ?? array(), 'value', 'attribute_code' ); $combination = array();
				foreach ( $options as $option ) {
					foreach ( $attributes as $attribute ) {
						if ( (string) $attribute['attribute_id'] === $option['attribute_id'] ) {
							$code = $attribute['attribute_code'];
							if ( ! isset( $values[ $code ] ) ) { return self::error(); }
							$combination[ $code ] = (string) $values[ $code ];
						}
					}
				}
				ksort( $combination ); $key = wp_json_encode( $combination );
				if ( isset( $combinations[ $key ] ) && $combinations[ $key ] !== ( $child['sku'] ?? '' ) ) { return self::error(); }
				if ( ! isset( $skus[ $child['sku'] ?? '' ] ) ) { $combinations[ $key ] = $child['sku'] ?? ''; }
			}
		}
		foreach ( is_wp_error( $remote ) ? array() : ( $remote['extension_attributes']['configurable_product_options'] ?? array() ) as $existing ) {
			$aid = $existing['attribute_id'] ?? '';
			if ( ! isset( $options[ $aid ] ) ) { return self::error(); }
			if ( isset( $existing['id'] ) ) { $options[ $aid ]['id'] = $existing['id']; }
			foreach ( $existing['values'] ?? array() as $value ) { $options[ $aid ]['values'][ $value['value_index'] ] = $value; }
		}
		foreach ( $options as &$option ) { $option['values'] = array_values( $option['values'] ); } unset( $option );
		$pending = $parent->get_meta( '_wkmc_variable_export_pending', true );
		$scope = $account['id'] . ':' . $account['store_code'];
		if ( $pending && ( ! is_array( $pending ) || ( $pending['scope'] ?? '' ) !== $scope || ( $pending['sku'] ?? '' ) !== $parent->get_sku() ) ) { return self::error(); }
		$stage = is_wp_error( $remote ) || $pending;
		$context = array( 'media_resume' => $media_resume, 'preflight' => true, 'payload' => $stage ? array( 'status' => 2 ) : array() );
		$check = $write( $input, $context );
		if ( is_wp_error( $check ) ) { return $check; }
		if ( ! empty( $check['creating'] ) && 'skipped' === ( $check['outcome'] ?? '' ) ) { return Product_Export::error( 'operation_disabled', __( 'This variable product has no Magento parent and new product creation is disabled in Export Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$creating = $check['creating'];
		$policy = Publication_Status::resolve( 'export', $parent->get_status( 'edit' ), $creating || (bool) $pending, $config['product_status']['export'] );
		if ( is_wp_error( $policy ) ) { return $policy; }
		if ( $creating ) {
			$pending = array( 'scope' => $scope, 'sku' => $parent->get_sku(), 'status' => $policy );
			$parent->update_meta_data( '_wkmc_variable_export_pending', $pending ); $parent->save_meta_data();
			if ( get_post_meta( $parent->get_id(), '_wkmc_variable_export_pending', true ) !== $pending ) { return self::error(); }
		}
		$context['preflight'] = false;
		// Persist the group identity before the first write, including existing parents.
		// A first-child failure must be able to reuse the parent's confirmed image work.
		$parent->update_meta_data( '_wkmc_variable_export_progress', $progress ); $parent->save_meta_data();
		if ( get_post_meta( $parent->get_id(), '_wkmc_variable_export_progress', true ) !== $progress ) { return self::error(); }
		$result = $write( $input, $context );
		if ( is_wp_error( $result ) ) { return $result; }
		$links = is_wp_error( $remote ) ? array() : ( $remote['extension_attributes']['configurable_product_links'] ?? array() );
		$outcomes = array(); $incomplete = false;
		foreach ( $records as $record ) {
			if ( isset( $record['completed'] ) ) { $r = $record['completed']; $r['outcome'] = 'recovered'; $links[] = $r['remote_id']; $outcomes[] = $r; continue; }
			if ( isset( $record['skipped'] ) ) { $outcomes[] = $record['skipped']; if ( ! $record['skipped']['creating'] ) { $links[] = $record['skipped']['remote_id']; } $incomplete = $incomplete || $record['skipped']['creating']; continue; }
			$r = $write( $record[0], $record[1] );
			if ( is_wp_error( $r ) ) { $data = $r->get_error_data(); $r->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'product_id' => $parent->get_id(), 'children' => $outcomes, 'partial' => true ) ) ); return $r; }
			$links[] = $r['remote_id']; $outcomes[] = $r;
			$progress['children'][ $record['id'] ] = array( 'fingerprint' => $record['fingerprint'], 'result' => $r );
			$parent->update_meta_data( '_wkmc_variable_export_progress', $progress ); $parent->save_meta_data();
			if ( get_post_meta( $parent->get_id(), '_wkmc_variable_export_progress', true ) !== $progress ) { return self::error(); }
		}

		if ( $incomplete ) {
			$parent->update_meta_data( '_wkmc_variable_export_progress', $progress ); $parent->save_meta_data();
			return new \WP_Error( 'wkmc_export_partial', __( 'Variable export is incomplete: missing variations were skipped because creation is disabled. Enable new product creation in Export Mapping and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409, 'product_id' => $parent->get_id(), 'children' => $outcomes, 'partial' => true ) );
		}
		$payload = array( 'extension_attributes' => array( 'configurable_product_options' => array_values( $options ), 'configurable_product_links' => array_values( array_unique( $links ) ) ) );
		$payload['status'] = null === $policy ? ( is_wp_error( $remote ) ? 2 : (int) $remote['status'] ) : $policy;
		if ( ! $stage && ! $config['update_existing'] && ! array_filter( $outcomes, static function ( $outcome ) { return 'skipped' !== ( $outcome['outcome'] ?? '' ); } ) ) { $result['children'] = $outcomes; $result['message'] = __( 'Existing records were skipped because export updates are disabled.', 'webkul-data-sync-for-magento-and-woocommerce' ); return $result; }
		$structure_only = ! $config['update_existing'] && ! $stage;
		if ( $structure_only ) { unset( $payload['status'] ); }
		$result = $write( $input, array( 'media_skip' => true, 'payload' => $payload, 'finish_created' => $creating || (bool) $pending, 'structure_only' => $structure_only ) );
		if ( ! is_wp_error( $result ) ) { $result['children'] = $outcomes; $result['partial'] = false; $result['message'] = __( 'Variable export completed. See individual variation outcomes for skipped records.', 'webkul-data-sync-for-magento-and-woocommerce' ); if ( $creating ) { $result['outcome'] = 'created'; } { $parent->delete_meta_data( '_wkmc_variable_export_pending' ); $parent->delete_meta_data( '_wkmc_variable_export_progress' ); $parent->save_meta_data(); } }
		return $result;
	}
	private static function error() { return Product_Export::error( 'variable', __( 'Variable export requires unique physical variation SKUs, explicit unique combinations, and unambiguous existing global select attributes and option labels in the Magento attribute set.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
}
