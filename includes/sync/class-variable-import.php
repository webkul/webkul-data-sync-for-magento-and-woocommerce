<?php
/**
 * Configurable-product imports with independently tracked variation identities.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Operation_Lock;

/** A group is complete only after all of its explicit combinations are saved. */
final class Variable_Import {
	/** Fetch metadata without mutating either store. */
	public function fetch_and_import( array $raw, array $account, array $config, $timezone, Operation_Lock $guard, Client $client, $update_id = 0 ) {
		if ( in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true ) ) {
			$raw = $client->import_stock( $raw );
			if ( is_wp_error( $raw ) ) { return $raw; }
		}
		$children = $client->request( 'GET', '/V1/configurable-products/' . rawurlencode( $raw['sku'] ) . '/children' );
		if ( is_wp_error( $children ) ) {
			return $children;
		}
		if ( ! is_array( $children ) || ! $children || count( $children ) > 100 || array_values( $children ) !== $children ) {
			return self::error( 'shape', __( 'A configurable product must have between 1 and 100 supported variations.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$links = $raw['extension_attributes']['configurable_product_links'] ?? null;
		foreach ( is_array( $links ) ? $links : array() as $link ) {
			if ( ! is_int( $link ) || $link < 1 ) {
				return self::error( 'incomplete', __( 'Magento returned invalid variation links.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		$child_ids = array_column( $children, 'id' );
		if ( ! is_array( $links ) || count( $links ) !== count( $children ) || count( array_unique( $links ) ) !== count( $links ) || array_diff( $links, $child_ids ) || array_diff( $child_ids, $links ) ) {
			return self::error( 'incomplete', __( 'Magento returned an incomplete set of variations. No products were changed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$metadata = $client->request( 'GET', '/V1/products/attribute-sets/' . (int) ( $raw['attribute_set_id'] ?? 0 ) . '/attributes' );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		foreach ( $children as $index => $child ) {
			if ( ! is_array( $child ) || ! isset( $child['id'] ) ) {
				return self::error( 'shape', __( 'Magento returned an invalid variation.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			// The children endpoint omits stock extensions; hydrate each exact product.
			$full = $client->product( $child['sku'] ?? '' );
			if ( is_wp_error( $full ) ) {
				return $full;
			}
			if ( ( $full['id'] ?? null ) !== $child['id'] ) {
				return self::error( 'identity', __( 'A variation identity changed while loading the group. No products were changed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true ) ) {
				$full = Product_Inventory::enabled( $config ) ? Product_Inventory::prepare_import( $full, $config, $client ) : $client->import_stock( $full );
				if ( is_wp_error( $full ) ) { return $full; }
			}
			$children[ $index ] = $full;
			$parents = $client->configurable_parents( $child['id'] );
			if ( is_wp_error( $parents ) ) {
				return $parents;
			}
			if ( 1 !== count( $parents ) || (int) $parents[0]['id'] !== (int) $raw['id'] ) {
				return self::error( 'shared', __( 'A variation must belong to exactly one configurable parent. Shared Magento children cannot be imported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		return $this->import_group( $raw, $children, $metadata, $account, $config, $timezone, $guard, $update_id );
	}

	/** Validate explicit source combinations before any local mutation. */
	public static function combinations( array $raw, array $children, array $metadata ) {
		$identity = $raw;
		$identity['type_id'] = 'simple';
		if ( is_wp_error( Magento_Product::normalize( $identity ) ) ) {
			return self::error( 'identity', __( 'Magento returned an invalid configurable parent identity.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$options = $raw['extension_attributes']['configurable_product_options'] ?? null;
		if ( 'configurable' !== ( $raw['type_id'] ?? '' ) || ! is_array( $options ) || ! $options || ! $children || count( $children ) > 100 || array_values( $children ) !== $children || array_values( $metadata ) !== $metadata ) {
			return self::error( 'shape', __( 'Magento returned incomplete configurable options or more than 100 variations.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$attributes = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || empty( $option['attribute_id'] ) ) {
				return self::error( 'attribute', __( 'Magento returned an invalid configurable attribute.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$matches = array_values( array_filter( $metadata, static function ( $entry ) use ( $option ) {
				return is_array( $entry ) && (string) ( $entry['attribute_id'] ?? '' ) === (string) $option['attribute_id'];
			} ) );
			if ( 1 !== count( $matches ) ) {
				return self::error( 'attribute', __( 'Each configurable attribute must have unique metadata in its attribute set.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$entry = $matches[0];
			$code = $entry['attribute_code'] ?? '';
			if ( ! is_string( $code ) || ! preg_match( '/^[a-z][a-z0-9_]*$/D', $code ) || isset( $attributes[ $code ] ) || 'select' !== ( $entry['frontend_input'] ?? '' ) || ! is_array( $entry['options'] ?? null ) ) {
				return self::error( 'attribute', __( 'Only unique dropdown configurable attributes are supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$values = array();
			foreach ( $entry['options'] as $value ) {
				if ( ! is_array( $value ) || ! is_scalar( $value['value'] ?? null ) || ! is_string( $value['label'] ?? null ) ) {
					return self::error( 'attribute', __( 'Magento returned invalid attribute options.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				if ( '' === (string) $value['value'] ) {
					continue; // Magento's empty "Choose an option" entry.
				}
				$label = sanitize_text_field( $value['label'] );
				if ( '' === $label || isset( $values[ (string) $value['value'] ] ) || in_array( sanitize_title( $label ), array_map( 'sanitize_title', $values ), true ) ) {
					return self::error( 'attribute', __( 'Variation option labels must be non-empty and unique after normalization.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$values[ (string) $value['value'] ] = $label;
			}
			$attributes[ $code ] = $values;
		}
		$combinations = array();
		$seen = array();
		$identities = array( (string) ( $raw['id'] ?? '' ) => true );
		$skus = array( (string) ( $raw['sku'] ?? '' ) => true );
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) || is_wp_error( Magento_Product::normalize( $child ) ) || strlen( $child['sku'] ) > 191 || ! in_array( $child['status'] ?? null, array( 1, 2 ), true ) || isset( $identities[ (string) $child['id'] ] ) || isset( $skus[ $child['sku'] ] ) ) {
				return self::error( 'identity', __( 'Variations must be simple products with distinct IDs and SKUs.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$identities[ (string) $child['id'] ] = true;
			$skus[ $child['sku'] ] = true;
			$custom = array_column( $child['custom_attributes'] ?? array(), 'value', 'attribute_code' );
			$combination = array();
			foreach ( $attributes as $code => $values ) {
				$value = $custom[ $code ] ?? null;
				if ( ! is_scalar( $value ) || ! isset( $values[ (string) $value ] ) ) {
					return self::error( 'combination', __( 'Every variation must specify a known value for each configurable attribute.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$combination[ $code ] = $values[ (string) $value ];
			}
			$key = wp_json_encode( $combination );
			if ( isset( $seen[ $key ] ) ) {
				return self::error( 'combination', __( 'Duplicate variation combinations cannot be imported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$seen[ $key ] = true;
			$combinations[ $child['id'] ] = $combination;
		}
		return $combinations;
	}

	/** Import a validated group. Failed children remain retryable through their scoped IDs. */
	public function import_group( array $raw, array $children, array $metadata, array $account, array $config, $timezone, Operation_Lock $guard, $update_id = 0 ) {
		$eligibility = Product_Sync_Policy::check( $account, 'import', array( 'remote_id' => (int) ( $raw['id'] ?? 0 ), 'local_id' => (int) $update_id ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		if ( $update_id ) {
			$config['product_status']['import']['update_existing'] = true;
		}
		$combinations = self::combinations( $raw, $children, $metadata );
		if ( is_wp_error( $combinations ) ) {
			return $combinations;
		}
		$mapped_axes = array();
		foreach ( $raw['extension_attributes']['configurable_product_options'] ?? array() as $option ) {
			foreach ( $metadata as $entry ) {
				if ( (string) ( $entry['attribute_id'] ?? '' ) !== (string) $option['attribute_id'] ) { continue; }
				$row = Attribute_Mapping::find( $config, 'magento_code', $entry['attribute_code'] );
				if ( ! $row ) { continue; }
				$valid = Attribute_Mapping::metadata( $row, $entry );
				if ( is_wp_error( $valid ) ) { return $valid; }
				$tax = Attribute_Mapping::taxonomy( $row );
				$mapped_axes[ $tax ] = $row;
				foreach ( $children as $child ) {
					$custom = array_column( $child['custom_attributes'] ?? array(), 'value', 'attribute_code' );
					$term_id = Attribute_Mapping::option( $row, 'import', $custom[ $row['magento_code'] ] ?? '', $entry );
					if ( is_wp_error( $term_id ) ) { return $term_id; }
					$term = get_term( $term_id, $tax );
					unset( $combinations[ $child['id'] ][ $row['magento_code'] ] );
					if ( isset( $combinations[ $child['id'] ][ $tax ] ) ) { return self::error( 'axes', __( 'Mapped variation attributes overlap. Review Attribute Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
					$combinations[ $child['id'] ][ $tax ] = $term->slug;
				}
			}
		}
		$map = new Object_Map();
		$id = $map->find( $account, $raw['id'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$existing = $id ? wc_get_product( $id ) : false;
		if ( $existing && ! $existing->is_type( 'variable' ) ) {
			return self::error( 'identity', __( 'The linked WooCommerce product is not a variable product. No type conversion was made.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( $existing ) {
			$final_combinations = $combinations;
			$prefix = $account['id'] . ':' . $account['store_code'] . ':';
			foreach ( $existing->get_children() as $child_id ) {
				$local_child = wc_get_product( $child_id );
				if ( ! $local_child ) {
					continue;
				}
				$identity = $local_child->get_meta( '_wkmc_import_identity', true );
				$remote_id = is_string( $identity ) && 0 === strpos( $identity, $prefix ) ? substr( $identity, strlen( $prefix ) ) : '';
				$current_combination = $local_child->get_attributes();
				ksort( $current_combination );
				foreach ( $combinations as $incoming_id => $incoming_combination ) {
					ksort( $incoming_combination );
					if ( (string) $incoming_id !== (string) $remote_id && $incoming_combination === $current_combination ) {
						return self::error( 'occupied_combination', __( 'A variation combination is already occupied by another WooCommerce variation. Reconcile combination changes before importing; no variations were changed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
					}
				}
				if ( isset( $combinations[ $remote_id ] ) && $config['update_existing'] ) {
					continue;
				}
				if ( isset( $combinations[ $remote_id ] ) ) {
					unset( $final_combinations[ $remote_id ] );
				}
				$final_combinations[ 'local-' . $child_id ] = $local_child->get_attributes();
			}
			$seen = array();
			$axis_names = array_keys( reset( $combinations ) );
			foreach ( $final_combinations as $combination ) {
				if ( count( $combination ) !== count( $axis_names ) || array_diff( $axis_names, array_keys( $combination ) ) || in_array( '', $combination, true ) ) {
					return self::error( 'retained_combination', __( 'An existing variation has incompatible or wildcard attributes. Reconcile it before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				ksort( $combination );
				$key = wp_json_encode( $combination );
				if ( isset( $seen[ $key ] ) ) {
					return self::error( 'retained_combination', __( 'An incoming combination conflicts with a retained WooCommerce variation. Reconcile the old variation before importing; none were deleted.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$seen[ $key ] = true;
			}
		}
		$attributes = $existing ? $existing->get_attributes() : array();
		$values = array();
		foreach ( $combinations as $combination ) {
			foreach ( $combination as $code => $label ) {
				$values[ $code ][] = $label;
			}
		}
		// Keep options used by absent children, but never silently change the variation axes.
		if ( $existing && $existing->is_type( 'variable' ) ) {
			$axes = array_keys( array_filter( $attributes, static function ( $attribute ) { return $attribute->get_variation(); } ) );
			if ( array_diff( $axes, array_keys( $values ) ) || array_diff( array_keys( $values ), $axes ) ) {
				return self::error( 'axes', __( 'The configurable attributes changed. Reconcile the existing variation attributes before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		foreach ( $values as $code => $labels ) {
			$attribute = isset( $attributes[ $code ] ) ? clone $attributes[ $code ] : new \WC_Product_Attribute();
			if ( $attribute->is_taxonomy() && ! isset( $mapped_axes[ $code ] ) ) {
				return self::error( 'attribute', __( 'Existing taxonomy attributes cannot be replaced by imported variation attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( isset( $mapped_axes[ $code ] ) ) {
				$attribute->set_id( $mapped_axes[ $code ]['woocommerce_id'] );
				$labels = array_map( static function ( $slug ) use ( $code ) { return (int) get_term_by( 'slug', $slug, $code )->term_id; }, $labels );
			}
			$attribute->set_name( $code );
			$attribute->set_options( array_values( array_unique( array_merge( $attribute->get_options(), $labels ) ) ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$attributes[ $code ] = $attribute;
		}
		$sync = new Product_Sync();
		$result = $sync->import_product( $raw, $account, $config, $timezone, $guard, $update_id, array( 'type' => 'variable', 'attributes' => $attributes, 'media_resume' => $existing && ( $existing->get_meta( '_wkmc_import_group_pending', true ) || $existing->get_meta( '_wkmc_import_group_progress', true ) ) ) );
		if ( is_wp_error( $result ) ) {
			if ( 'wkmc_import_operation_disabled' !== $result->get_error_code() || ! $existing || 'trash' === $existing->get_status( 'edit' ) ) {
				return $result;
			}
			if ( $config['create_new'] && $guard->owned() ) {
				// Creating children may extend structural options without changing mapped parent fields.
				$existing->set_attributes( $attributes );
				$existing->save();
			}
			$result = array( 'outcome' => 'skipped', 'product_id' => $id, 'remote_id' => $raw['id'], 'sku' => $raw['sku'], 'status' => $existing->get_status(), 'edit_url' => get_edit_post_link( $id, 'raw' ) );
		}
		$id = $result['product_id'];
		$counts = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 );
		$items = array();
		$progress = wc_get_product( $id )->get_meta( '_wkmc_import_group_progress', true );
		$progress = is_array( $progress ) ? $progress : array();
		foreach ( $children as $child ) {
			$fingerprint = hash( 'sha256', wp_json_encode( array( $account['id'], $account['store_code'], $child, $config, $combinations[ $child['id'] ] ) ) );
			$saved = $progress[ $child['id'] ] ?? array();
			$saved_id = $map->find( $account, $child['id'] );
			$saved_product = ! is_wp_error( $saved_id ) && $saved_id ? wc_get_product( $saved_id ) : false;
			if ( ( $saved['fingerprint'] ?? '' ) === $fingerprint && $saved_product && $saved_product->is_type( 'variation' ) && $saved_product->get_parent_id() === $id && $saved_product->get_sku() === $child['sku'] && 'trash' !== $saved_product->get_status() && $saved_product->get_meta( '_wkmc_import_identity', true ) === $account['id'] . ':' . $account['store_code'] . ':' . $child['id'] ) {
				++$counts['skipped'];
				$items[] = array( 'sku' => $child['sku'], 'outcome' => 'recovered', 'product_id' => $saved_id );
				continue;
			}
			// Attributes cannot change while updates to an existing parent are disabled.
			$parent = wc_get_product( $id );
			$parent_attributes = $parent->get_attributes();
			$allowed = true;
			foreach ( $combinations[ $child['id'] ] as $code => $label ) {
				$option_value = $label;
				if ( isset( $mapped_axes[ $code ] ) ) { $term = get_term_by( 'slug', $label, $code ); $option_value = $term ? (int) $term->term_id : 0; }
				if ( ! isset( $parent_attributes[ $code ] ) || ! in_array( $option_value, $parent_attributes[ $code ]->get_options(), true ) ) {
					$allowed = false;
				}
			}
			$child_result = $allowed ? $sync->import_product( $child, $account, $config, $timezone, $guard, 0, array( 'type' => 'variation', 'parent_id' => $id, 'attributes' => $combinations[ $child['id'] ] ) ) : self::error( 'parent_update', __( 'Enable updates to add new options to the existing parent.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			if ( is_wp_error( $child_result ) ) {
				$skipped = 'wkmc_import_operation_disabled' === $child_result->get_error_code();
				++$counts[ $skipped ? 'skipped' : 'failed' ];
				$items[] = array( 'sku' => $child['sku'], 'outcome' => $skipped ? 'skipped' : 'failed', 'message' => $child_result->get_error_message() );
			} else {
				++$counts[ 'created' === $child_result['outcome'] ? 'created' : 'updated' ];
				$items[] = $child_result;
				$progress[ $child['id'] ] = array( 'fingerprint' => $fingerprint );
				if ( $guard->owned() ) {
					$parent->update_meta_data( '_wkmc_import_group_progress', $progress );
					$parent->save_meta_data();
				}
			}
		}
		if ( ! $guard->owned() ) {
			return self::error( 'lock_lost', __( 'Import ownership was lost. Retry the group to finish safely.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		\WC_Product_Variable::sync( $id );
		$parent = wc_get_product( $id );
		$incomplete = $counts['failed'] > 0;
		foreach ( $children as $child ) {
			$child_id = $map->find( $account, $child['id'] );
			if ( is_wp_error( $child_id ) || ! $child_id ) {
				$incomplete = true;
			}
		}
		if ( ! $incomplete && $parent->get_meta( '_wkmc_import_group_pending', true ) ) {
			$publication = Publication_Status::resolve( 'import', $raw['status'] ?? null, true, $config['product_status']['import'] ?? Publication_Status::defaults() );
			if ( is_wp_error( $publication ) ) {
				return $publication;
			}
			if ( 'publish' === $publication && ! current_user_can( 'publish_products' ) ) {
				return self::error( 'publish_forbidden', __( 'You cannot publish this variable product.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$parent->set_status( in_array( $publication, array( 'publish', 'draft' ), true ) ? $publication : 'draft' );
			$parent->delete_meta_data( '_wkmc_import_group_pending' );
			$parent->delete_meta_data( '_wkmc_import_group_publication' );
			$parent->save();
		}
		$message = sprintf( /* translators: 1: created variations, 2: updated, 3: skipped, 4: failed. */ __( 'Variations: %1$d created, %2$d updated, %3$d skipped, %4$d failed.', 'webkul-data-sync-for-magento-and-woocommerce' ), $counts['created'], $counts['updated'], $counts['skipped'], $counts['failed'] );
		if ( $incomplete ) {
			foreach ( $items as $item ) {
				if ( 'failed' === ( $item['outcome'] ?? '' ) && isset( $item['message'] ) ) {
					$message .= ' ' . $item['sku'] . ': ' . $item['message'];
					break;
				}
			}
			return new \WP_Error( 'wkmc_import_variable_partial', $message . ' ' . __( 'The group is incomplete. Correct the failed variations and retry the parent.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409, 'product_id' => $id, 'variations' => $counts, 'items' => $items ) );
		}
		$parent->delete_meta_data( '_wkmc_import_group_progress' );
		$parent->save_meta_data();
		$stock_flag = $raw['extension_attributes']['stock_item']['is_in_stock'] ?? null;
		if ( 'skipped' !== $result['outcome'] && in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true ) && in_array( $stock_flag, array( true, false, 0, 1 ), true ) ) {
			$preserve_stock = static function ( $saving ) use ( $parent, $stock_flag ) {
				if ( $saving === $parent ) {
					$saving->set_manage_stock( false );
					$saving->set_stock_status( $stock_flag ? 'instock' : 'outofstock' );
				}
			};
			add_action( 'woocommerce_before_product_object_save', $preserve_stock, 100 );
			try {
				$parent->save();
			} finally {
				remove_action( 'woocommerce_before_product_object_save', $preserve_stock, 100 );
			}
		}
		$result['status'] = $parent->get_status();
		$result['variations'] = $counts;
		$result['items'] = $items;
		$result['message'] = $message;
		return $result;
	}

	private static function error( $code, $message ) {
		return new \WP_Error( 'wkmc_import_variable_' . $code, $message, array( 'status' => 409 ) );
	}
}
