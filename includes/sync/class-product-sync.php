<?php
/**
 * Manual product imports via WooCommerce CRUD.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Feeds\Mapper;

/** One bounded explicit import; no scheduler or automatic product matching. */
final class Product_Sync {
	/**
	 * Import using saved connection and mapping revisions from the requesting UI.
	 *
	 * @param array $input SKU and revision snapshot.
	 * @return array|\WP_Error
	 */
	public function import( array $input ) {
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return $this->error( 'busy', __( 'Another import or connection operation is running. Please retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		try {
			$account  = ( new Account_Repository() )->get();
			$settings = ( new Settings() )->get();
			if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
				return $this->error( 'connection', __( 'Verify your Magento connection before importing products.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( ( $input['connection_revision'] ?? null ) !== $account['revision'] || ( $input['mapping_revision'] ?? null ) !== $settings['revision'] || $settings['scope_changed'] || '' === $settings['revision'] ) {
				return $this->error( 'stale', __( 'Save mappings for this store and reload the import settings before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$config = ( new Settings() )->validate( $settings['config'] );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			$config = Settings::for_direction( $config, 'import' );
			$product_id = isset( $input['product_id'] ) ? (int) $input['product_id'] : 0;
			if ( $product_id ) {
				$target = wc_get_product( $product_id );
				if ( ! $target || ! current_user_can( 'edit_post', $product_id ) ) {
					return $this->error( 'update_forbidden', __( 'This imported product is missing or you cannot edit it.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
				}
				$scope = $target->get_meta( '_wkmc_import_scope', true );
				$prefix = $account['id'] . ':' . $account['store_code'] . ':';
				if ( ! is_string( $scope ) || 0 !== strpos( $scope, $prefix ) || $scope !== $target->get_meta( '_wkmc_import_identity', true ) || $target->get_sku() !== ( $input['sku'] ?? '' ) ) {
					return $this->error( 'update_identity', __( 'This product is not a confirmed import for the current store. Reload the product list.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
				}
			}
			if ( ! $product_id && true !== ( $input['price_acknowledged'] ?? false ) ) {
				return $this->error( 'settings', __( 'Confirm the source and destination price conventions before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$client = Client::from_account( $account );
			if ( ! is_wp_error( $client ) ) {
				$client = $client->for_product_scope( $config['product_scopes']['import'] );
			}
			if ( is_wp_error( $client ) ) {
				return $client;
			}
			$raw    = $client->product( $input['sku'] ?? '' );
			if ( is_wp_error( $raw ) ) {
				return $raw;
			}
			$store = $client->store_config();
			if ( is_wp_error( $store ) ) {
				return $store;
			}
			if ( ( $store['base_currency_code'] ?? '' ) !== get_woocommerce_currency() ) {
				return $this->error( 'currency', __( 'Magento base currency must match the WooCommerce currency. Currency conversion is not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( ! $guard->owned() ) {
				return $this->error( 'lock_lost', __( 'Import ownership was lost. No product write was started; reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( ! $product_id ) {
				$config['_restore_remote_id'] = (int) ( $raw['id'] ?? 0 );
			}
			return $this->import_source( $raw, $account, $config, $store['timezone'] ?? '', $guard, $client, $product_id );
		} catch ( \Throwable $error ) {
			return $this->error( 'failed', __( 'Import could not finish. Check the WooCommerce product list, then retry the same SKU. No raw API or credential details are exposed.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		} finally {
			$guard->release();
		}
	}

	/** Route a fetched source through the same service for manual and queued imports. */
	public function import_source( array $raw, array $account, array $config, $timezone, Operation_Lock $guard, Client $client, $update_id = 0 ) {
		$eligibility = Product_Sync_Policy::check( $account, 'import', array( 'remote_id' => (int) ( $raw['id'] ?? 0 ), 'local_id' => (int) $update_id ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		$config['_field_client'] = $client;
		$config['_category_service'] = new Category_Sync( $account, $client, $guard );
		$skipped = array();
		$config['_attribute_values'] = Attribute_Sync::prepare_import( $raw, $config, $client, $skipped );
		if ( is_wp_error( $config['_attribute_values'] ) ) { return $config['_attribute_values']; }
		$result = $this->import_prepared( $raw, $account, $config, $timezone, $guard, $client, $update_id );
		if ( $skipped && ! is_wp_error( $result ) ) {
			$result['skipped_attributes'] = array_values( array_unique( $skipped ) );
			$result['message'] = trim( ( $result['message'] ?? '' ) . ' ' . Attribute_Sync::skipped_message( $result['skipped_attributes'] ) );
		}
		return $result;
	}

	private function import_prepared( array $raw, array $account, array $config, $timezone, Operation_Lock $guard, Client $client, $update_id ) {
		if ( Product_Tags::enabled( $config, 'import' ) && in_array( $raw['type_id'] ?? '', array( 'simple', 'configurable' ), true ) ) {
			$config['_tag_labels'] = Product_Tags::import_labels( $raw, $client );
			if ( is_wp_error( $config['_tag_labels'] ) ) { return $config['_tag_labels']; }
		}
		if ( in_array( $raw['type_id'] ?? '', array( 'virtual', 'downloadable', 'grouped' ), true ) && Product_Types::supports_import( $raw['type_id'], $config ) ) {
			return Product_Types::import( $raw, $account, $config, $timezone, $guard, $client, $update_id, array( $this, 'import_product' ) );
		}
		if ( 'configurable' === ( $raw['type_id'] ?? '' ) ) {
			return ( new Variable_Import() )->fetch_and_import( $raw, $account, $config, $timezone, $guard, $client, $update_id );
		}
		if ( 'simple' === ( $raw['type_id'] ?? '' ) ) {
			$parents = $client->configurable_parents( $raw['id'] ?? 0 );
			if ( is_wp_error( $parents ) ) {
				return $parents;
			}
			if ( $parents ) {
				return $this->error( 'variation_parent', __( 'This Magento product is a variation. Import its configurable parent instead.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		if ( 'simple' === ( $raw['type_id'] ?? '' ) && in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true ) ) {
			$raw = Product_Inventory::enabled( $config ) ? Product_Inventory::prepare_import( $raw, $config, $client ) : $client->import_stock( $raw );
			if ( is_wp_error( $raw ) ) { return $raw; }
		}
		return $this->import_product( $raw, $account, $config, $timezone, $guard, $update_id );
	}

	/**
	 * Apply normalized selected fields. Caller owns the live site mutation guard.
	 *
	 * @param array          $raw Magento product.
	 * @param array          $account Connection.
	 * @param array          $config Validated mapping settings.
	 * @param string         $timezone Source store timezone.
	 * @param Operation_Lock $guard Live operation guard.
	 * @param int            $update_id Pinned imported product for a direct row update; zero for regular imports.
	 * @param array          $context Internal variable/variation context; never accepted from REST input.
	 * @return array|\WP_Error
	 */
	public function import_product( array $raw, array $account, array $config, $timezone, Operation_Lock $guard, $update_id = 0, array $context = array() ) {
		$eligibility = Product_Sync_Policy::check( $account, 'import', array( 'remote_id' => (int) ( $raw['id'] ?? 0 ), 'local_id' => (int) $update_id, 'parent_id' => (int) ( $context['parent_id'] ?? 0 ) ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		$field_plan = Product_Field_Extensions::prepare_import( $raw, $config, $account );
		if ( is_wp_error( $field_plan ) ) { return $field_plan; }
		$type = $context['type'] ?? 'simple';
		$normalized = $raw;
		if ( ( in_array( $type, array( 'variable', 'grouped' ), true ) && in_array( $raw['type_id'] ?? '', array( 'configurable', 'grouped' ), true ) ) || ( ! empty( $context['virtual'] ) && in_array( $raw['type_id'] ?? '', array( 'virtual', 'downloadable' ), true ) ) ) {
			$normalized['type_id'] = 'simple';
		}
		$source = Magento_Product::normalize( $normalized );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$map      = new Object_Map();
		$local_id = $map->find( $account, $raw['id'] );
		if ( is_wp_error( $local_id ) ) {
			return $local_id;
		}
		$owner     = $account['id'] . ':' . $account['store_code'] . ':' . $raw['id'];
		$sku_id    = wc_get_product_id_by_sku( $source['sku'] );
		$orphan_id = 0;
		$deleted_id = 0;
		if ( $local_id && ! $update_id && ! get_post( $local_id ) ) {
			$link = $map->for_local( $account, $local_id );
			if ( is_wp_error( $link ) ) {
				return $link;
			}
			if ( ! $link || (string) $raw['id'] !== $link['remote_id'] || $source['sku'] !== $link['sku'] ) {
				return $this->error( 'identity_conflict', __( 'The deleted product link no longer matches the Magento ID and SKU. Review the mapping before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			// A prior replacement may already have been saved before its mapping write failed.
			$deleted_id = $local_id;
			$local_id = 0;
		}
		if ( ! $local_id ) {
			$owners = get_posts(
				array(
					'post_type'   => array( 'product', 'product_variation' ),
					'post_status' => array_values( get_post_stati() ),
					'numberposts' => 2,
					'fields'      => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded recovery lookup only when the indexed connector identity is absent.
					'meta_key'    => '_wkmc_import_identity',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact ownership recovery prevents duplicate imports after interrupted persistence.
					'meta_value'  => $owner,
				)
			);
			if ( count( $owners ) > 1 ) {
				return $this->error( 'ambiguous_identity', __( 'Multiple WooCommerce products claim this Magento identity. Resolve the duplicate ownership before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$orphan_id = $owners ? (int) $owners[0] : 0;
		}
		$target_id = $local_id;
		if ( ! $target_id ) {
			$target_id = $orphan_id ? $orphan_id : $sku_id;
		}
		$product = $target_id ? wc_get_product( $target_id ) : false;
		$matches_owner = ! $product || $owner === $product->get_meta( '_wkmc_import_identity', true );
		if ( ! $matches_owner && ! $local_id && ! $orphan_id && ! $deleted_id && ! $update_id && $sku_id
			&& $map->can_relink_import( $account, $product, $raw['id'], $source['sku'] ) ) {
			// No writes here. The normal update path checks permissions, policy and mappings before saving.
			$eligibility = Product_Sync_Policy::check( $account, 'import', array( 'remote_id' => (int) $raw['id'], 'local_id' => $sku_id, 'parent_id' => (int) ( $context['parent_id'] ?? 0 ) ) );
			if ( is_wp_error( $eligibility ) ) {
				return $eligibility;
			}
			$matches_owner = true;
		}
		if ( ( $target_id && ! $product ) || ( $product && ( ! $product->is_type( $type ) || ( 'variation' === $type && $product->get_parent_id() !== ( $context['parent_id'] ?? 0 ) ) || ! $matches_owner || $product->get_sku() !== $source['sku'] || ( $sku_id && $sku_id !== $product->get_id() ) ) ) ) {
			return $this->error( 'identity_conflict', __( 'The SKU or remote identity conflicts with an existing, deleted, renamed or unsupported WooCommerce product. No product was changed.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ! current_user_can( 'edit_products' ) || ( $product && ! current_user_can( 'edit_post', $product->get_id() ) ) ) {
			return $this->error( 'forbidden', __( 'You do not have permission to edit this product.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		$restore = $product && 'trash' === $product->get_status( 'edit' );
		if ( $restore ) {
			if ( $update_id || ! $local_id || $owner !== $product->get_meta( '_wkmc_import_scope', true ) || ( $config['_restore_remote_id'] ?? 0 ) !== (int) $raw['id'] ) {
				return $this->error( 'trashed', __( 'The linked product is in Trash. Restore it in WooCommerce or import it individually by SKU or Magento ID.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( ! current_user_can( 'delete_post', $local_id ) ) {
				return $this->error( 'forbidden', __( 'You do not have permission to restore this product.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
			}
		}
		if ( $update_id ) {
			if ( ! $product || (int) $local_id !== (int) $update_id || $product->get_id() !== (int) $update_id || $product->get_meta( '_wkmc_import_scope', true ) !== $owner ) {
				return $this->error( 'update_identity', __( 'The imported product link changed. Reload the list before updating; no new product was created.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			// An explicit row Update matches status without changing the saved mapping preference.
			$config['product_status']['import'] = $config['product_status']['import'] ?? Publication_Status::defaults();
			$config['product_status']['import']['update_existing'] = true;
		}
		$export_intent = $product ? $product->get_meta( '_wkmc_export_intent', true ) : null;
		if ( is_array( $export_intent ) && ( isset( $export_intent['attributes'] ) || isset( $export_intent['attributes_import'] ) ) ) {
			return $this->error( 'attribute_recovery', __( 'This product has an unfinished attribute export. Recover or resolve its export before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $orphan_id ) {
			if ( ! $guard->owned() ) {
				return $this->error( 'lock_lost', __( 'Import ownership was lost. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$field_changes = Product_Field_Extensions::apply_import( $product, $field_plan );
			if ( is_wp_error( $field_changes ) ) { return $field_changes; }
			if ( $field_changes ) { $product->save(); }
			if ( 'variation' !== $type && Product_Tags::enabled( $config, 'import' ) ) {
				if ( ! isset( $config['_tag_labels'] ) || ! is_array( $config['_tag_labels'] ) ) { return $this->error( 'tags', __( 'Product tag options must be resolved before import.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$previous_tags = $product->get_tag_ids( 'edit' );
				$tags = Product_Tags::assign( $product, $config['_tag_labels'], $guard );
				if ( is_wp_error( $tags ) ) { return $tags; }
				if ( $previous_tags !== $product->get_tag_ids( 'edit' ) ) { $product->save(); }
			}
			$categories = $this->categories( $product, $raw, $config );
			if ( is_wp_error( $categories ) ) { return $categories; }
			if ( true === $categories ) {
				$product->save();
				$confirmed = $config['_category_service']->confirm_import( $product );
				if ( is_wp_error( $confirmed ) ) { return $confirmed; }
			}
			if ( 'variation' !== $type ) {
				$attribute_changes = Attribute_Sync::apply_import( $product, $config['_attribute_values'] ?? array(), $account['id'] . ':' . $account['store_code'], $owner, $guard );
				if ( is_wp_error( $attribute_changes ) ) { return $attribute_changes; }
				if ( $attribute_changes ) {
					$product->save();
					$confirmed = Attribute_Sync::confirm_import( $product, $owner, $guard );
					if ( is_wp_error( $confirmed ) ) { return $confirmed; }
				}
			}
			$recovered = $map->save( $account, $raw['id'], $orphan_id, $source['sku'], $deleted_id );
			if ( ! is_wp_error( $recovered ) ) { Media_Sync::confirm( $product, $account, $raw['id'], 'import', $guard ); }
			return is_wp_error( $recovered ) ? $recovered : array(
				'outcome'    => 'recovered',
				'product_id' => $orphan_id,
				'remote_id'  => (int) $raw['id'],
				'sku'        => $product->get_sku(),
				'status'     => $product->get_status(),
				'edit_url'   => get_edit_post_link( $orphan_id, 'raw' ),
			);
		}

		$creating = ! $product;
		if ( ! $config[ $creating ? 'create_new' : 'update_existing' ] ) {
			return $this->error( 'operation_disabled', __( 'This import requires product creation or updates that are disabled in Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}

		$publication = Publication_Status::resolve( 'import', $raw['status'] ?? null, $creating, $config['product_status']['import'] ?? Publication_Status::defaults() );
		if ( is_wp_error( $publication ) ) {
			return $publication;
		}
		if ( $restore && null === $publication ) {
			$previous = get_post_meta( $local_id, '_wp_trash_meta_status', true );
			$publication = in_array( $previous, array( 'publish', 'private', 'pending', 'future' ), true ) ? $previous : 'draft';
		}
		if ( 'publish' === $publication && ! current_user_can( 'publish_products' ) ) {
			return $this->error( 'publish_forbidden', __( 'You do not have permission to publish products. Choose Create for review or ask an administrator.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		if ( in_array( $type, array( 'variable', 'grouped' ), true ) ) {
			$config['profiles']['import']['selected_fields'] = array_values( array_diff( $config['profiles']['import']['selected_fields'], array( 'regular_price', 'sale_price', 'stock_quantity' ) ) );
		}
		$fields = ( new Mapper() )->map( $source, $config['profiles']['import'], $creating ? ( 'variable' === $type ? 'create_parent' : 'create' ) : 'update' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$fields = Product_Pricing::apply( $fields, $config, 'import' );
		if ( is_wp_error( $fields ) ) { return $fields; }
		if ( array_key_exists( 'regular_price', $fields ) || array_key_exists( 'sale_price', $fields ) ) {
			$regular = $fields['regular_price'] ?? ( $product ? $product->get_regular_price( 'edit' ) : '' );
			$sale    = $fields['sale_price'] ?? ( $product ? $product->get_sale_price( 'edit' ) : '' );
			if ( '' !== $sale && ( '' === $regular || (float) $sale >= (float) $regular ) ) {
				return $this->error( 'price_conflict', __( 'The resulting sale price must be below the regular price. Adjust the source prices or mappings; no product was changed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		$msi_stock = Product_Inventory::enabled( $config ) && 'variable' !== $type && in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true );
		$stock = $raw['extension_attributes']['stock_item'] ?? array();
		$sync_stock = ! $msi_stock && 'variable' !== $type && in_array( 'stock_quantity', $config['profiles']['import']['selected_fields'], true ) && isset( $stock['is_in_stock'] );
		$manage_stock = $stock['manage_stock'] ?? true;
		if ( $sync_stock ) {
			if ( ! in_array( $manage_stock, array( true, false, 0, 1 ), true ) || ! in_array( $stock['is_in_stock'], array( true, false, 0, 1 ), true ) || ( $manage_stock && ( ! isset( $fields['stock_quantity'] ) || (float) wc_stock_amount( $fields['stock_quantity'] ) !== (float) $fields['stock_quantity'] ) ) ) {
				return $this->error( 'stock_conflict', __( 'Magento inventory must contain a valid stock status and a supported whole quantity when stock is managed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}

		$dates = array(
			'from' => null,
			'to'   => null,
		);
		if ( isset( $fields['sale_price'] ) && '' !== $fields['sale_price'] && 'sale_price' === $config['profiles']['import']['mapping']['sale_price'] ) {
			$dates = Magento_Product::sale_dates( $source, $timezone );
			if ( is_wp_error( $dates ) ) {
				return $dates;
			}
		}
		if ( $creating ) {
			$product = 'variable' === $type ? new \WC_Product_Variable() : ( 'grouped' === $type ? new \WC_Product_Grouped() : ( 'variation' === $type ? new \WC_Product_Variation() : new \WC_Product_Simple() ) );
			$product->set_sku( $fields['sku'] );
			$product->set_stock_status( 'outofstock' );
		}
		if ( 'variation' === $type ) {
			$product->set_parent_id( $context['parent_id'] );
			if ( $creating ) {
				$publication = 1 === ( $raw['status'] ?? null ) ? 'publish' : 'private';
			} elseif ( 'draft' === $publication ) {
				$publication = 'private';
			}
		}
		if ( isset( $context['attributes'] ) ) {
			$product->set_attributes( $context['attributes'] );
		}
		if ( 'grouped' === $type && isset( $context['children'] ) && is_array( $context['children'] ) ) {
			$product->set_children( $context['children'] );
		}
		if ( isset( $context['virtual'] ) ) {
			$product->set_virtual( (bool) $context['virtual'] );
		}
		if ( isset( $context['downloadable'] ) ) {
			$product->set_downloadable( (bool) $context['downloadable'] );
			if ( isset( $context['downloads'] ) && is_array( $context['downloads'] ) ) {
				$product->set_downloads( $context['downloads'] );
			}
			if ( isset( $context['download_limit'] ) ) {
				$product->set_download_limit( (int) $context['download_limit'] );
			}
			if ( isset( $context['download_expiry'] ) ) {
				$product->set_download_expiry( (int) $context['download_expiry'] );
			}
		}
		$field_changes = Product_Field_Extensions::apply_import( $product, $field_plan );
		if ( is_wp_error( $field_changes ) ) { return $field_changes; }
		$attribute_changes = 'variation' !== $type ? Attribute_Sync::apply_import( $product, $config['_attribute_values'] ?? array(), $account['id'] . ':' . $account['store_code'], $owner, $guard ) : false;
		if ( is_wp_error( $attribute_changes ) ) { return $attribute_changes; }
		if ( 'variable' === $type && ( $creating || $product->get_meta( '_wkmc_import_group_pending', true ) ) ) {
			$product->update_meta_data( '_wkmc_import_group_pending', true );
			$desired = Publication_Status::resolve( 'import', $raw['status'] ?? null, true, $config['product_status']['import'] ?? Publication_Status::defaults() );
			if ( is_wp_error( $desired ) ) {
				return $desired;
			}
			$product->update_meta_data( '_wkmc_import_group_publication', $desired );
			$publication = 'draft';
		}
		if ( null !== $publication ) {
			$product->set_status( $publication );
			// Matching an enabled source publishes now, including previously scheduled products.
			$published_at = $product->get_date_created( 'edit' );
			if ( 'publish' === $publication && $published_at && $published_at->getTimestamp() > time() ) {
				$product->set_date_created( time() );
			}
		}
		foreach ( array( 'name', 'description', 'short_description', 'regular_price', 'sale_price' ) as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$product->{ 'set_' . $field }( $fields[ $field ] );
			}
		}
		if ( array_key_exists( 'sale_price', $fields ) ) {
			$product->set_date_on_sale_from( $dates['from'] );
			$product->set_date_on_sale_to( $dates['to'] );
		}
		if ( array_key_exists( 'regular_price', $fields ) || array_key_exists( 'sale_price', $fields ) ) {
			$product->set_price( $product->is_on_sale( 'edit' ) ? $product->get_sale_price( 'edit' ) : $product->get_regular_price( 'edit' ) );
		}
		if ( $msi_stock ) {
			$inv_result = Product_Inventory::apply_import( $product, $raw, $config );
			if ( is_wp_error( $inv_result ) ) { return $inv_result; }
		} elseif ( $sync_stock ) {
			$product->set_manage_stock( (bool) $manage_stock );
			$product->set_stock_quantity( $manage_stock ? $fields['stock_quantity'] : null );
			$product->set_backorders( 'no' );
			$product->set_stock_status( $stock['is_in_stock'] ? 'instock' : 'outofstock' );
		}
		$product->update_meta_data( '_wkmc_import_identity', $owner );
		$product->update_meta_data( '_wkmc_import_scope', $owner );
		$product->update_meta_data( '_wkmc_imported_at', gmdate( 'Y-m-d H:i:s' ) );
		if ( ! $guard->owned() ) {
			return $this->error( 'lock_lost', __( 'Import ownership was lost. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( 'variation' !== $type && Product_Tags::enabled( $config, 'import' ) ) {
			if ( ! isset( $config['_tag_labels'] ) || ! is_array( $config['_tag_labels'] ) ) { return $this->error( 'tags', __( 'Product tag options must be resolved before import.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$tags = Product_Tags::assign( $product, $config['_tag_labels'], $guard );
			if ( is_wp_error( $tags ) ) { return $tags; }
		}
		$categories = $this->categories( $product, $raw, $config );
		if ( is_wp_error( $categories ) ) { return $categories; }
		$media_job = Media_Sync::prepare( 'import', $product, $raw, $account, $config, $guard, ! empty( $context['media_resume'] ) );
		if ( is_wp_error( $media_job ) ) { return $media_job; }
		if ( $restore ) {
			$restored = $this->restore_product( $product, $owner, $source['sku'], $guard );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
		}
		// WooCommerce recalculates managed availability in validate_props(). Keep
		// the explicit source status (or excluded existing status) for this save.
		$stock_status = $product->get_stock_status( 'edit' );
		$preserve_stock = static function ( $saving ) use ( $product, $stock_status, $type ) {
			if ( $saving === $product && 'variable' !== $type ) { $saving->set_stock_status( $stock_status ); }
		};
		add_action( 'woocommerce_before_product_object_save', $preserve_stock, 100 );
		try {
			$id = $product->save();
		} finally {
			remove_action( 'woocommerce_before_product_object_save', $preserve_stock, 100 );
		}
		if ( ! $id ) {
			return $this->error( 'save_failed', __( 'WooCommerce could not save this product.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		if ( true === $categories ) {
			$confirmed = $config['_category_service']->confirm_import( $product );
			if ( is_wp_error( $confirmed ) ) { return $confirmed; }
		}
		if ( $attribute_changes ) { $confirmed = Attribute_Sync::confirm_import( $product, $owner, $guard ); if ( is_wp_error( $confirmed ) ) { return $confirmed; } }
		$recorded = $map->save( $account, $raw['id'], $id, $source['sku'], $deleted_id );
		if ( is_wp_error( $recorded ) ) {
			return $recorded;
		}
		$media = $media_job ? Media_Sync::confirm( $product, $account, $raw['id'], 'import', $guard ) : null;
		return array(
			'media'      => is_wp_error( $media ) ? array( 'state' => 'incomplete', 'message' => $media->get_error_message() ) : $media,
			'outcome'    => $creating ? 'created' : 'updated',
			'product_id' => $id,
			'remote_id'  => (int) $raw['id'],
			'sku'        => $product->get_sku(),
			'status'     => $product->get_status(),
			'edit_url'   => get_edit_post_link( $id, 'raw' ),
		);
	}

	/** Run normal WooCommerce restoration hooks without publishing the old content before save. */
	private function restore_product( $product, $owner, $sku, Operation_Lock $guard ) {
		$id = $product->get_id();
		if ( ! $guard->owned() || 'trash' !== get_post_status( $id ) || $owner !== get_post_meta( $id, '_wkmc_import_identity', true ) || $sku !== get_post_meta( $id, '_sku', true ) || wc_get_product_id_by_sku( $sku ) ) {
			return $this->error( 'restore_conflict', __( 'The product or SKU changed before restoration. Review the product in Trash.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$draft = static function ( $status, $post_id ) use ( $id ) {
			return $id === $post_id ? 'draft' : $status;
		};
		add_filter( 'wp_untrash_post_status', $draft, PHP_INT_MAX, 2 );
		try {
			$restored = wp_untrash_post( $id );
		} finally {
			remove_filter( 'wp_untrash_post_status', $draft, PHP_INT_MAX );
		}
		if ( ! $restored || 'draft' !== get_post_status( $id ) || $sku !== get_post_meta( $id, '_sku', true ) ) {
			return $this->error( 'restore_failed', __( 'WooCommerce could not restore the linked product with the original SKU. Check the product before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ! isset( $product->get_changes()['slug'] ) ) {
			$product->set_slug( get_post_field( 'post_name', $id, 'raw' ) );
		}
		return true;
	}

	/**
	 * Build a safe translated service error.
	 *
	 * @param string $code Internal suffix.
	 * @param string $message Translated message.
	 * @param int    $status HTTP status.
	 * @return \WP_Error
	 */
	private function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'wkmc_import_' . $code, $message, array( 'status' => $status ) );
	}
	/** Resolve only explicitly mapped selections; empty mappings still clear owned assignments. */
	private function categories( $product, array $raw, array $config ) {
		if ( $product->is_type( 'variation' ) ) { return null; }
		$pairs = Category_Pairs::upgrade( $config['product_categories'] ?? Category_Pairs::defaults() );
		$valid = Category_Pairs::validate( $pairs );
		if ( is_wp_error( $valid ) ) { return $valid; }
		$rows = ! empty( $pairs['pairs'] );
		$service = $config['_category_service'] ?? null;
		if ( ! $rows && ( ! $service || ! $service->previous( $product, 'import' ) ) ) { return null; }
		if ( ! $service ) { return Category_Mapping::error( __( 'Category metadata must be resolved before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$selected = $rows ? Category_Sync::remote_ids( $raw ) : array();
		if ( is_wp_error( $selected ) ) { return $selected; }
		$desired = $service->resolve_pairs( 'import', $pairs, $selected );
		return is_wp_error( $desired ) ? $desired : $service->import_assign( $product, $desired );
	}

}
