<?php
/**
 * Explicit single-product exports with durable remote-write intent.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;

/** Coordinates one explicit export; never retries a remote mutation. */
final class Product_Export {
	/**
	 * Export a local simple or variable product with saved mapping revisions.
	 *
	 * @param array $input SKU, revisions and creation details.
	 * @return array|\WP_Error
	 */
	public function export( array $input ) {
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return self::error( 'busy', __( 'Another product or connection operation is running. Retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		try {
			return $this->run( $input, $guard );
		} catch ( \Throwable $error ) {
			return self::error( 'failed', __( 'Export could not finish. Review the Magento product before retrying. Any uncertain write remains blocked to prevent accidental repetition.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		} finally {
			$guard->release();
		}
	}

	/** Run one queue item under its existing session guard. */
	public function export_locked( array $input, Operation_Lock $guard ) {
		if ( ! $guard->owned() ) {
			return self::error( 'busy', __( 'Export queue ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
		return $this->run( $input, $guard );
	}

	/**
	 * Execute while holding the shared mutation guard.
	 *
	 * @param array          $input Validated request.
	 * @param Operation_Lock $guard Mutation guard.
	 * @return array|\WP_Error
	 */
	private function run( array $input, Operation_Lock $guard, array $group = array(), ?Client $shared_client = null ) {
		$account  = ( new Account_Repository() )->get();
		$settings = ( new Settings() )->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return self::error( 'connection', __( 'Verify the Magento connection before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ( $input['connection_revision'] ?? null ) !== $account['revision'] || ( $input['mapping_revision'] ?? null ) !== $settings['revision'] || $settings['scope_changed'] || '' === $settings['revision'] ) {
			return self::error( 'stale', __( 'Save mappings for this store and reload export settings before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$config = ( new Settings() )->validate( $settings['config'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$config                   = Settings::for_direction( $config, 'export' );
		$config['_media_run_id']  = (int) ( $input['_media_run_id'] ?? 0 );
		$config['_media_item_id'] = (int) ( $input['_media_item_id'] ?? 0 );
		$updating                 = true === ( $input['update_only'] ?? false );
		if ( ! $updating && empty( $group['row_update'] ) && true !== ( $input['price_acknowledged'] ?? false ) ) {
			return self::error( 'settings', __( 'Confirm matching price conventions.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$id      = wc_get_product_id_by_sku( $input['sku'] ?? '' );
		$product = $id ? wc_get_product( $id ) : false;
		$lite_types = $group ? array( 'variable', 'variation' ) : array( 'simple', 'variable' );
		if ( ! empty( $group['child'] ) ) {
			$lite_types = array( 'simple' );
		}
		$lite_supported = $product && $product->is_type( $lite_types ) && ! $product->is_virtual() && ! $product->is_downloadable();
		if ( ! $product || $product->get_sku() !== ( $input['sku'] ?? '' ) || ( ! $lite_supported && ! Product_Types::supports_export( $product, $config ) ) || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) ) {
			return self::error( 'product', __( 'Enter the exact SKU of an existing supported WooCommerce product.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) || ! current_user_can( 'edit_post', $id ) ) {
			return self::error( 'forbidden', __( 'You do not have permission to export this product.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		if ( isset( $input['product_id'] ) && ( (int) $input['product_id'] !== $id || ! Export_List::is_native( $product ) ) ) {
			return self::error( 'listing_changed', __( 'This product listing changed or is imported from Magento. Reload the export list.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}

		$eligibility = Product_Sync_Policy::check( $account, 'export', array( 'local_id' => $id ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		$map   = new Object_Map();
		$link  = $map->for_local( $account, $id );
		$scope = $account['id'] . ':' . $account['store_code'];
		if ( is_wp_error( $link ) ) {
			return $link;
		}
		$import_identity = $product->get_meta( '_wkmc_import_identity', true );
		if ( is_string( $import_identity ) && 0 === strpos( $import_identity, $scope . ':' ) && false !== get_option( 'wkmc_attribute_pending_' . hash( 'sha256', $import_identity ), false ) ) {
			return self::error( 'attribute_recovery', __( 'This product has an unfinished attribute import. Retry its import before exporting so saved attribute ownership can recover.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$intent = $product->get_meta( '_wkmc_export_intent', true );
		$pending = is_array( $intent ) && 'pending' === ( $intent['state'] ?? '' );
		$product_scope = $config['product_scopes']['export'];
		// Keep the previous mapping until both a replacement and its new ID have been confirmed.
		$replacement = $intent['replaces'] ?? null;
		$renaming = $link && $link['sku'] !== $product->get_sku() && ! ( $replacement && ! $pending );
		$reconcile = $renaming || ( $pending && $link );
		$can_replace = $link && ! $updating && empty( $group['row_update'] ) && $config['create_new'] && ( ! $intent || $pending );
		$owner = $link ? $scope . ':' . $link['remote_id'] : '';
		$matches_old_sku = $pending && $renaming && ! isset( $intent['previous_sku'] ) && ( $intent['sku'] ?? '' ) === $link['sku'];
		if ( $intent && ( ! is_array( $intent ) || ( $intent['scope'] ?? '' ) !== $scope
			|| ( ! $matches_old_sku && ( $intent['sku'] ?? '' ) !== $product->get_sku() )
			|| ( $intent['local_id'] ?? $id ) !== $id || ( $intent['product_scope'] ?? $product_scope ) !== $product_scope
			|| ( ! $pending && 'confirmed' !== ( $intent['state'] ?? '' ) ) ) ) {
			return self::error( 'uncertain', __( 'The saved export no longer matches this product or store view. Review the previous export before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $replacement && ( ! is_array( $replacement ) || ! isset( $replacement['remote_id'], $replacement['sku'] )
			|| 'create' !== ( $intent['operation'] ?? '' ) || ( $pending && $link !== $replacement ) ) ) {
			return self::error( 'identity', __( 'The original product link changed during replacement. Review the link before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $reconcile || $can_replace ) {
			// Only a fresh request for this row may supersede an unconfirmed same-SKU update.
			if ( $pending && ! $replacement && ! $renaming && ( $updating || (int) ( $input['product_id'] ?? 0 ) !== $id || 'single' !== ( $input['mode'] ?? 'single' ) || ! empty( $group['child'] ) ) ) {
				return self::error( 'uncertain', __( 'Review the previous update and export this product individually to verify its Magento link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			// Legacy updates recorded only scope, SKU and state. Require both independent ownership markers.
			if ( '' === $link['sku'] || (int) $link['remote_id'] < 1 || $owner !== $import_identity
				|| $owner !== $product->get_meta( '_wkmc_export_scope', true ) || $product->get_meta( '_wkmc_import_scope', true )
				|| ( $intent && ! isset( $intent['product_scope'] ) && ! in_array( $product_scope, array( '', $account['store_code'] ), true ) )
				|| ( ! $replacement && ( $intent['operation'] ?? 'update' ) !== 'update' )
				|| ( $intent['remote_id'] ?? (int) $link['remote_id'] ) !== (int) $link['remote_id']
				|| ( $intent['previous_sku'] ?? $link['sku'] ) !== $link['sku'] ) {
				return self::error( 'identity', __( 'The original WooCommerce and Magento product link could not be verified. Review the linked product before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$allowed = Product_Sync_Policy::check( $account, 'export', array( 'local_id' => $id, 'remote_id' => (int) $link['remote_id'] ) );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}
		// An unlinked creation must have no prior ownership markers.
		if ( $pending && ! $reconcile && ( $updating || $import_identity || $product->get_meta( '_wkmc_export_scope', true )
			|| $product->get_meta( '_wkmc_import_scope', true ) || ! empty( $intent['remote_id'] ) || 'create' !== ( $intent['operation'] ?? 'create' ) ) ) {
			return self::error( 'uncertain', __( 'A previous update was not confirmed. Review the linked Magento product before updating it again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $updating ) {
			if ( ! $link || (int) ( $input['product_id'] ?? 0 ) !== $id || ( $intent && ! $reconcile ) || $owner !== $product->get_meta( '_wkmc_export_scope', true ) || $owner !== $import_identity ) {
				return self::error( 'identity', __( 'This product no longer has a confirmed export link. Reload the export list and review its status.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$config['product_status']['export']['update_existing'] = true;
		}
		if ( ! empty( $group['row_update'] ) ) {
			$config['product_status']['export']['update_existing'] = true; }
		$client = $shared_client;
		if ( null === $client ) {
			// Share stable metadata across preflight and writes, but recheck every SKU.
			$client = Client::from_account( $account, $product->is_type( array( 'variable', 'grouped' ) ) );
			if ( ! is_wp_error( $client ) ) {
				$client = $client->for_product_scope( $config['product_scopes']['export'] );
			}
			if ( is_wp_error( $client ) ) {
				return $client;
			}
		}
		if ( $product->is_type( 'variable' ) && ! $group ) {
			$parent = $renaming ? Export_Recovery::linked_product( $client, $link, $product->get_sku(), 'configurable', $can_replace ) : null;
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			return Variable_Export::run(
				$product,
				$input,
				$account,
				$config,
				$client,
				function ( $record_input, $context ) use ( $guard, $client ) {
					return $this->run( $record_input, $guard, $context, $client );
				},
				$parent
			);
		}
		if ( $product->is_type( 'grouped' ) && ! $group ) {
			return Product_Types::export_grouped(
				$product,
				$input,
				$account,
				$config,
				$client,
				function ( $record_input, $context ) use ( $guard, $client ) {
					return $this->run( $record_input, $guard, $context, $client );
				}
			);
		}
		$type   = Product_Types::magento_type( $product, $config );
		if ( $pending && isset( $intent['type_id'] ) && $intent['type_id'] !== $type ) {
			return self::error( 'identity', __( 'This product type changed after the previous export. Review its Magento identity first.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$remote = $reconcile ? null : $client->product( $product->get_sku() );
		if ( $can_replace && is_wp_error( $remote ) && 'wkmc_http_404' === $remote->get_error_code() ) {
			// A missing SKU alone is insufficient: the same ID may now use a different SKU.
			$reconcile = true;
		}
		$replacing = false;
		if ( $reconcile ) {
			$remote = Export_Recovery::linked_product( $client, $link, $product->get_sku(), $type, $can_replace );
			if ( is_wp_error( $remote ) ) {
				return $remote;
			}
			$replacing = null === $remote;
			if ( $replacement && ! $replacing ) {
				return self::error( 'identity', __( 'The original Magento product exists again. Review both products before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( $renaming && ! $replacing && ! $config['update_existing'] ) {
				return self::error( 'operation_disabled', __( 'Enable updates in Export Mapping before changing a linked Magento SKU.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( $replacing && $renaming ) {
				$available = Export_Recovery::available_sku( $client, $link['sku'] );
				if ( is_wp_error( $available ) ) {
					return $available;
				}
			}
			if ( $replacing && $replacement ) {
				// The previous POST may have succeeded. Verify its saved identity below.
				$remote = $client->product( $product->get_sku() );
			} elseif ( $replacing ) {
				$available = Export_Recovery::available_sku( $client, $product->get_sku() );
				if ( is_wp_error( $available ) ) {
					return $available;
				}
			}
		}
		if ( is_wp_error( $remote ) && 'wkmc_http_404' !== $remote->get_error_code() ) {
			return $remote;
		}
		$creating = null === $remote || is_wp_error( $remote );
		if ( $reconcile && ( ! $guard->owned() || get_post_meta( $id, '_wkmc_export_intent', true ) !== $intent || get_post_meta( $id, '_sku', true ) !== $product->get_sku() ) ) {
			return self::error( 'lock_lost', __( 'The product changed during verification. Refresh the product and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $pending && $reconcile && ! $replacement ) {
			// A lost rename response can be recovered without another write when the ID already has the requested SKU.
			if ( ! $creating && ! empty( $intent['rename_requested'] ) && isset( $intent['previous_sku'] ) && $remote['sku'] === $intent['sku'] ) {
				if ( ! empty( $group['preflight'] ) ) {
					return array( 'creating' => false, 'remote' => $remote );
				}
				return $this->confirm( $product, $account, $remote, $guard, $intent, 'recovered' );
			}
		} elseif ( $pending ) {
			$verified = Export_Recovery::verify( $client, $intent, $remote, $type );
			if ( is_wp_error( $verified ) ) { return $verified; }
			if ( ! $guard->owned() || get_post_meta( $id, '_wkmc_export_intent', true ) !== $intent ) {
				return self::error( 'lock_lost', __( 'The export changed during verification. Refresh the product and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( ! $creating ) {
				$existing = $map->find( $account, $remote['id'] );
				if ( is_wp_error( $existing ) ) { return $existing; }
				if ( $existing ) { return self::error( 'identity', __( 'This Magento product already has a WooCommerce link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
				$allowed = Product_Sync_Policy::check( $account, 'export', array( 'local_id' => $id, 'remote_id' => $remote['id'] ) );
				if ( is_wp_error( $allowed ) ) { return $allowed; }
				if ( ! empty( $group['preflight'] ) ) { return array( 'creating' => false, 'remote' => $remote ); }
				return $this->confirm( $product, $account, $remote, $guard, $intent, 'recovered' );
			}
			// Replace the old intent only when all normal create checks have succeeded.
		} elseif ( $intent ) {
			if ( $creating || (int) ( $remote['id'] ?? 0 ) !== (int) $intent['remote_id'] || $type !== ( $remote['type_id'] ?? '' ) ) {
				return self::error( 'identity', __( 'The confirmed Magento product no longer matches the saved identity.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			if ( ! empty( $group['preflight'] ) ) {
				return array(
					'creating' => false,
					'remote'   => $remote,
				); }
			return $this->record( $product, $account, $remote, $guard, 'recovered' );
		}
		$owner     = $product->get_meta( '_wkmc_import_identity', true );
		$remote_id = $creating ? 0 : (int) ( $remote['id'] ?? 0 );
		if ( ( $link && ! $replacing && ( $creating || (int) $link['remote_id'] !== $remote_id || $scope . ':' . $link['remote_id'] !== $owner ) ) || ( ! $link && ( ! $creating || $owner ) ) || ( ! $creating && ( $type !== ( $remote['type_id'] ?? '' ) || empty( $remote['id'] ) ) ) ) {
			return self::error( 'identity', __( 'This SKU conflicts with an unlinked, renamed, deleted or unsupported Magento product. Export only creates a new SKU or updates an existing connector link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ! $config[ $creating ? 'create_new' : 'update_existing' ] && empty( $group['finish_created'] ) && empty( $group['structure_only'] ) ) {
			if ( $group ) {
				return array(
					'outcome'    => 'skipped',
					'creating'   => $creating,
					'remote'     => $remote,
					'remote_id'  => $remote_id,
					'product_id' => $id,
					'sku'        => $product->get_sku(),
				); }
			return self::error( 'operation_disabled', __( 'This export requires creation or updates that are disabled in Mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$store = $client->store_config();
		if ( is_wp_error( $store ) ) {
			return $store;
		}
		if ( ( $store['base_currency_code'] ?? '' ) !== get_woocommerce_currency() ) {
			return self::error( 'currency', __( 'Magento base currency must match WooCommerce currency. No currency conversion is performed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( $creating ) {
			$overrides = Export_List::listing( $product, $account );
			foreach ( array( 'attribute_set_id', 'tax_class_id', 'weight' ) as $field ) {
				if ( array_key_exists( $field, $input ) ) {
					$overrides[ $field ] = $input[ $field ]; }
			}
			$creation = Export_Creation::resolve( $product, $config['export_creation'], $overrides );
			if ( is_wp_error( $creation ) ) {
				return $creation; }
			$input = array_merge( $input, $creation );
			if ( $input['tax_class_id'] > 0 ) {
				$tax = $client->request( 'GET', '/V1/taxClasses/' . $input['tax_class_id'] );
				if ( is_wp_error( $tax ) ) {
					return $tax; }
				if ( 'PRODUCT' !== ( $tax['class_type'] ?? '' ) || (int) ( $tax['class_id'] ?? -1 ) !== $input['tax_class_id'] ) {
					return self::error( 'tax_class', __( 'Choose an existing Magento product tax class in Export Mapping or Edit listing.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			}
		}
		$payload = Export_Product::payload( $product, $config['profiles']['export'], $creating ? null : $remote, $input, $store['timezone'] ?? '', $config['product_status']['export'], $config );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$extra = $group['payload'] ?? array();
		if ( ! empty( $group['structure_only'] ) ) {
			$payload = array(
				'sku' => $product->get_sku(),
				'id'  => $remote_id,
			); }
		if ( isset( $extra['custom_attributes'] ) ) {
			$custom = array_column( $payload['custom_attributes'] ?? array(), 'value', 'attribute_code' );
			foreach ( $extra['custom_attributes'] as $attribute ) {
				$custom[ $attribute['attribute_code'] ] = $attribute['value']; }
			$payload['custom_attributes'] = array();
			foreach ( $custom as $code => $value ) {
				$payload['custom_attributes'][] = array(
					'attribute_code' => $code,
					'value'          => $value,
				); }
			unset( $extra['custom_attributes'] );
		}
		if ( 'grouped' === $type && ! $creating && isset( $extra['product_links'] ) ) {
			// Keep related, upsell and cross-sell links when replacing group membership.
			foreach ( $remote['product_links'] ?? array() as $existing_link ) {
				if ( 'associated' !== ( $existing_link['link_type'] ?? '' ) ) {
					$extra['product_links'][] = $existing_link;
				}
			}
		}
		$payload = array_replace_recursive( $payload, $extra );
		if ( empty( $group['structure_only'] ) && Product_Tags::enabled( $config, 'export' ) ) {
			$payload = Product_Tags::export_payload( $product, $creating ? null : $remote, $payload, $client );
			if ( is_wp_error( $payload ) ) {
				return $payload; }
		}
		$attribute_ownership = null;
		if ( ! $product->is_type( 'variation' ) && empty( $group['structure_only'] ) ) {
			$mapped_attributes = Attribute_Sync::prepare_export( $product, $creating ? null : $remote, $payload, $config, $client, $scope );
			if ( is_wp_error( $mapped_attributes ) ) {
				return $mapped_attributes; }
			$payload             = $mapped_attributes['payload'];
			$attribute_ownership = $mapped_attributes['ownership'];
		}
		if ( empty( $group['structure_only'] ) ) {
			$payload = Product_Field_Extensions::export( $payload, $product, $creating ? null : $remote, $config, $client );
			if ( is_wp_error( $payload ) ) { return $payload; }
		}
		if ( $creating ) {
			$attributes = $client->request( 'GET', '/V1/products/attribute-sets/' . $payload['attribute_set_id'] . '/attributes' );
			if ( is_wp_error( $attributes ) ) {
				return $attributes;
			}
			$valid = Export_Product::required_attributes(
				$payload,
				$attributes,
				static function ( $code ) use ( $client ) {
					if ( ! is_string( $code ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $code ) ) {
						return self::error( 'attribute_set', __( 'Magento returned incomplete attribute metadata.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
					}
					$attribute = $client->request( 'GET', '/V1/products/attributes/' . $code );
					if ( is_wp_error( $attribute ) && 'wkmc_http_403' === $attribute->get_error_code() ) {
						return self::error( 'attribute_permission', __( 'Enable Stores > Attributes > Product in the Magento integration API permissions, then reauthorize the integration and update its credentials.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
					}
					return $attribute;
				}
			);
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		$category_service = new Category_Sync( $account, $client, $guard );
		$category_config  = Category_Pairs::upgrade( $config['product_categories'] ?? Category_Pairs::defaults() );
		$category_rows    = ! empty( $category_config['pairs'] );
		$sync_categories  = ! $product->is_type( 'variation' ) && empty( $group['structure_only'] ) && ( $category_rows || $category_service->previous( $product, 'export' ) );
		if ( $sync_categories ) {
			$category_check = $category_service->resolve_pairs( 'export', $category_config, $product->get_category_ids( 'edit' ), true );
			if ( is_wp_error( $category_check ) ) {
				return $category_check; }
			if ( ! $creating ) {
				$category_check = Category_Sync::remote_ids( $remote );
				if ( is_wp_error( $category_check ) ) {
					return $category_check; }
			}
		}
		if ( ! empty( $group['preflight'] ) ) {
			return array(
				'creating' => $creating,
				'remote'   => $remote,
			); }
		if ( ! $guard->owned() ) {
			return self::error( 'lock_lost', __( 'Export ownership was lost before writing. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $reconcile && ( ( $payload['id'] ?? null ) !== ( $replacing ? null : $remote_id ) || ( $payload['sku'] ?? null ) !== $product->get_sku()
			|| $map->for_local( $account, $id ) !== $link || get_post_meta( $id, '_sku', true ) !== $product->get_sku()
			|| get_post_meta( $id, '_wkmc_export_scope', true ) !== $owner || get_post_meta( $id, '_wkmc_import_identity', true ) !== $owner
			|| get_post_meta( $id, '_wkmc_export_intent', true ) !== $intent ) ) {
			return self::error( 'identity', __( 'The linked product changed before the update. Reload the product list and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( $pending ) {
			$image_id = $replacing && ! $replacement ? (int) $link['remote_id'] : $remote_id;
			$released = Export_Recovery::release_images( $product, $account, $guard, $intent['sku'], $image_id );
			if ( is_wp_error( $released ) ) { return $released; }
		}
		$media_job = empty( $group['media_skip'] ) ? Media_Sync::prepare( 'export', $product, $creating ? array() : $remote, $account, $config, $guard, ! empty( $group['media_resume'] ) ) : null;
		if ( is_wp_error( $media_job ) ) {
			return $media_job; }
		$category_ownership = null;
		if ( $sync_categories ) {
			$desired = $category_service->resolve_pairs( 'export', $category_config, $product->get_category_ids( 'edit' ) );
			if ( is_wp_error( $desired ) ) {
				return $desired; }
			$categories = $category_service->export_payload( $product, $creating ? null : $remote, $payload, $desired );
			if ( is_wp_error( $categories ) ) {
				return $categories; }
			$payload            = $categories['payload'];
			$category_ownership = $categories['ownership'];
		}
		$previous_intent = $intent;
		$intent = array(
			'scope' => $scope,
			'sku'   => $product->get_sku(),
			'state' => 'pending',
			'operation' => $creating ? 'create' : 'update',
			'type_id' => $type,
			'product_scope' => $product_scope,
			'local_id' => $id,
		);
		if ( $creating ) {
			$intent['identity'] = Export_Recovery::identity( $payload );
			if ( $replacing ) {
				$intent['replaces'] = $link;
			}
		} else {
			$intent['remote_id'] = $remote_id;
			if ( $renaming ) {
				$intent['previous_sku'] = $link['sku'];
				$intent['rename_requested'] = $remote['sku'] !== $product->get_sku();
			}
		}
		if ( null !== $attribute_ownership ) {
			$intent['attributes']        = $attribute_ownership;
			$intent['attributes_import'] = $mapped_attributes['import_ownership']; }
		if ( null !== $category_ownership ) {
			$intent['categories'] = $category_ownership; }
		$product->update_meta_data( '_wkmc_export_intent', $intent );
		$product->save_meta_data();
		if ( get_post_meta( $id, '_wkmc_export_intent', true ) !== $intent || ! $guard->owned() ) {
			return self::error( 'intent', __( 'The export intent could not be saved. No Magento write was started.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		$result = $client->request( $creating ? 'POST' : 'PUT', '/V1/products' . ( $creating ? '' : '/' . rawurlencode( $product->get_sku() ) ), array( 'product' => $payload ) );
		if ( is_wp_error( $result ) ) {
			if ( in_array( $result->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429' ), true ) ) {
				if ( $media_job ) {
					( new Media_Repository( $guard ) )->finish( $media_job, 'cancelled', __( 'The product write was rejected; images were not transferred.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				if ( $previous_intent && $reconcile ) {
					$product->update_meta_data( '_wkmc_export_intent', $previous_intent );
				} else {
					$product->delete_meta_data( '_wkmc_export_intent' );
				}
				$product->save_meta_data();
				return $result;
			}
			// Preserve the warning and the original diagnostics without repeating the write.
			$details = (array) $result->get_error_data();
			$message = __( 'Magento did not confirm the write. It may have saved the product. A new export will check the SKU before retrying creation. Unconfirmed updates require review.', 'webkul-data-sync-for-magento-and-woocommerce' );
			$summary = Client::failure_summary( $details );
			if ( '' !== $summary ) {
				$message .= ' ' . $summary;
			}
			return new \WP_Error( 'wkmc_export_uncertain', $message, array( 'status' => 409 ) + $details );
		}
		if ( empty( $result['id'] ) || ! is_int( $result['id'] ) || $result['id'] < 1 || ( $result['sku'] ?? '' ) !== $product->get_sku() || $type !== ( $result['type_id'] ?? '' ) || ( ! $creating && $result['id'] !== (int) $link['remote_id'] ) || ( $replacing && $result['id'] === (int) $link['remote_id'] ) || ! $guard->owned() ) {
			return self::error( 'uncertain', __( 'Magento returned an unexpected product identity. Review the saved export intent before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$recorded = $this->confirm( $product, $account, $result, $guard, $intent, $creating ? 'created' : 'updated' );
		if ( is_wp_error( $recorded ) ) {
			return $recorded;
		}
		if ( empty( $group['structure_only'] ) && ! $product->is_type( array( 'variable', 'grouped' ) ) && in_array( 'stock_quantity', $config['profiles']['export']['selected_fields'], true ) && Product_Inventory::enabled( $config ) ) {
			$inv_result = Product_Inventory::apply_export( $product, $result, $config, $client );
			if ( is_wp_error( $inv_result ) ) {
				return $inv_result;
			}
		}
		return $recorded;
	}

	/** Persist confirmation before attempting local linkage, including after a lost response. */
	private function confirm( $product, $account, $result, $guard, $intent, $outcome ) {
		if ( ! $guard->owned() ) { return self::error( 'lock_lost', __( 'Export ownership was lost during confirmation.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
		$intent['state']     = 'confirmed';
		$intent['remote_id'] = $result['id'];
		$product->update_meta_data( '_wkmc_export_intent', $intent );
		$product->save_meta_data();
		if ( get_post_meta( $product->get_id(), '_wkmc_export_intent', true ) !== $intent ) {
			return self::error( 'uncertain', __( 'Magento confirmed the write, but its confirmation could not be saved locally. Review the saved export intent before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		return $this->record( $product, $account, $result, $guard, $outcome );
	}

	/**
	 * Record confirmed identity without another remote write.
	 *
	 * @param \WC_Product    $product Local product.
	 * @param array          $account Connection.
	 * @param array          $remote Confirmed remote product.
	 * @param Operation_Lock $guard Mutation guard.
	 * @param string         $outcome Result type.
	 * @return array|\WP_Error
	 */
	private function record( $product, array $account, array $remote, Operation_Lock $guard, $outcome ) {
		if ( ! $guard->owned() ) {
			return self::error( 'lock_lost', __( 'Magento confirmed the export but the local link is pending. Reload and retry to repair the link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$intent = $product->get_meta( '_wkmc_export_intent', true );
		$map = new Object_Map();
		$previous = $intent['replaces'] ?? null;
		if ( isset( $intent['previous_sku'] ) ) {
			$previous = array( 'remote_id' => $remote['id'], 'sku' => $intent['previous_sku'] );
		}
		$saved = $previous
			? $map->revise_export( $account, $remote['id'], $product->get_id(), $previous, $product->get_sku() )
			: $map->save( $account, $remote['id'], $product->get_id(), $product->get_sku() );
		if ( is_wp_error( $saved ) ) {
			return self::error( 'link_pending', __( 'Magento confirmed the export, but its link could not be recorded. Retry to repair the link without another Magento write.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		$owner = $account['id'] . ':' . $account['store_code'] . ':' . $remote['id'];
		$product->update_meta_data( '_wkmc_import_identity', $owner );
		$product->update_meta_data( '_wkmc_export_scope', $owner );
		if ( is_array( $intent ) && isset( $intent['attributes_import'] ) ) {
			$product->update_meta_data( '_wkmc_attributes_import', $intent['attributes_import'] ); }
		if ( is_array( $intent ) && isset( $intent['attributes'] ) ) {
			$product->update_meta_data( '_wkmc_attributes_export', $intent['attributes'] ); }
		if ( is_array( $intent ) && isset( $intent['categories'] ) ) {
			$product->update_meta_data( '_wkmc_categories_export', $intent['categories'] );
		}
		$product->update_meta_data(
			'_wkmc_export_publication',
			array(
				'scope'      => $owner,
				'status'     => in_array( $remote['status'] ?? null, array( 1, 2 ), true ) ? $remote['status'] : null,
				'checked_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$product->save_meta_data();
		if ( get_post_meta( $product->get_id(), '_wkmc_import_identity', true ) !== $owner || get_post_meta( $product->get_id(), '_wkmc_export_scope', true ) !== $owner ) {
			return self::error( 'link_pending', __( 'Magento confirmed the export, but local ownership could not be saved. Retry to repair the link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		if ( isset( $intent['categories'] ) && get_post_meta( $product->get_id(), '_wkmc_categories_export', true ) !== $intent['categories'] ) {
			return self::error( 'link_pending', __( 'Magento confirmed the export, but category ownership could not be saved. Retry to recover without another Magento write.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		if ( isset( $intent['attributes'] ) && get_post_meta( $product->get_id(), '_wkmc_attributes_export', true ) !== $intent['attributes'] ) {
			return self::error( 'link_pending', __( 'Attribute ownership could not be saved. Retry to recover without another Magento write.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 ); }
		if ( isset( $intent['attributes_import'] ) && get_post_meta( $product->get_id(), '_wkmc_attributes_import', true ) !== $intent['attributes_import'] ) {
			return self::error( 'link_pending', __( 'Attribute source baseline could not be saved. Retry to recover without another Magento write.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 ); }
		$media = Media_Sync::confirm( $product, $account, $remote['id'], 'export', $guard );
		$product->delete_meta_data( '_wkmc_export_intent' );
		$product->save_meta_data();
		return array(
			'media'              => is_wp_error( $media ) ? array(
				'state'   => 'incomplete',
				'message' => $media->get_error_message(),
			) : $media,
			'publication_status' => in_array( $remote['status'] ?? null, array( 1, 2 ), true ) ? $remote['status'] : null,
			'outcome'            => $outcome,
			'product_id'         => $product->get_id(),
			'remote_id'          => $remote['id'],
			'sku'                => $product->get_sku(),
			'edit_url'           => get_edit_post_link( $product->get_id(), 'raw' ),
		);
	}

	/**
	 * Safe service error.
	 *
	 * @param string $code Error suffix.
	 * @param string $message Translated message.
	 * @param int    $status HTTP status.
	 * @return \WP_Error
	 */
	public static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'wkmc_export_' . $code, $message, array( 'status' => $status ) );
	}
}
