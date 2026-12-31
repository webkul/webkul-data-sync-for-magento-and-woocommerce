<?php
/**
 * Versioned, connection-scoped mapping configuration.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Core;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Product_Scopes;
use Webkul\MagentoConnector\Feeds\Starter_Mappings;
use Webkul\MagentoConnector\Feeds\Mapper;

/** Stores configuration only, never starts synchronization. */
final class Settings {
	/** Non-autoloaded configuration option, cleared by disconnect. */
	const OPTION = 'wkmc_mapping';

	private $storage;
	private $account;
	public function __construct() {
		$this->storage = Connection_Context::storage();
		$this->account = new Account_Repository();
	}

	/** Keep saved extension rules dormant while their providers are absent. */
	private static function inactive_rules( array $config ) {
		$providers = array(
			'inventory_rules'  => 'wkmc_validate_inventory_rules',
			'pricing_rules'    => 'wkmc_validate_pricing_rules',
			'product_types'    => 'wkmc_validate_product_types',
			'field_extensions' => 'wkmc_validate_product_fields',
		);
		$inactive = array();
		foreach ( $providers as $key => $hook ) {
			if ( ! empty( $config[ $key ] ) && ! has_filter( $hook ) ) {
				$inactive[ $key ] = $config[ $key ];
			}
		}
		return $inactive;
	}

	/**
	 * Read a scoped snapshot; a new store never inherits another store's IDs.
	 *
	 * @return array
	 */
	public function get() {
		$saved   = Option_Lock::read( $this->storage['mapping'] );
		$account = $this->account->get();
		$id      = $account['id'] ?? '';
		$changed = is_array( $saved ) && ( $saved['connection_id'] ?? '' ) !== $id;
		$config = ! $changed && isset( $saved['config'] ) ? self::upgrade( $saved['config'] ) : Starter_Mappings::defaults();
		foreach ( self::inactive_rules( $config ) as $key => $rules ) {
			$config[ $key ] = array();
		}
		$config['product_categories'] = \Webkul\MagentoConnector\Sync\Category_Pairs::hydrate( $config['product_categories'], $account );
		return array(
			'revision'      => $saved['revision'] ?? '',
			'connection_id' => $id,
			'scope_changed' => $changed,
			'config'        => $config,
		);
	}

	/**
	 * Upgrade shared operation preferences without writing or changing revisions.
	 *
	 * @param mixed $config Stored configuration.
	 * @return mixed
	 */
	public static function upgrade( $config ) {
		if ( is_array( $config ) && 1 === ( $config['version'] ?? null ) && ! array_key_exists( 'operations', $config ) ) {
			$operations           = array(
				'create_new'      => $config['create_new'] ?? null,
				'update_existing' => $config['update_existing'] ?? null,
			);
			$config['version']    = 2;
			$config['operations'] = array(
				'import' => $operations,
				'export' => $operations,
			);
		}
		if ( is_array( $config ) && 2 === ( $config['version'] ?? null ) && ! array_key_exists( 'export_creation', $config ) ) {
			$config['export_creation'] = \Webkul\MagentoConnector\Sync\Export_Creation::defaults();
		}
		if ( is_array( $config['export_creation'] ?? null ) ) {
			$config['export_creation'] += array( 'default_weight' => null );
		}
		if ( is_array( $config ) && 2 === ( $config['version'] ?? null ) && ! array_key_exists( 'product_status', $config ) ) {
			$config['product_status'] = array(
				'import' => \Webkul\MagentoConnector\Sync\Publication_Status::defaults(),
				'export' => \Webkul\MagentoConnector\Sync\Publication_Status::defaults(),
			);
		}
		if ( is_array( $config ) && 2 === ( $config['version'] ?? null ) && ! array_key_exists( 'images', $config ) ) {
			$config['images'] = array( 'import' => \Webkul\MagentoConnector\Sync\Media_Policy::defaults(), 'export' => \Webkul\MagentoConnector\Sync\Media_Policy::defaults() );
		}
		if ( is_array( $config ) && 2 === ( $config['version'] ?? null ) && ! array_key_exists( 'tags', $config ) ) {
			$config['tags'] = \Webkul\MagentoConnector\Sync\Product_Tags::defaults();
		}
		if ( is_array( $config ) && ! array_key_exists( 'product_categories', $config ) ) {
			$config['product_categories'] = \Webkul\MagentoConnector\Sync\Category_Pairs::defaults();
		}
		if ( is_array( $config ) && isset( $config['product_categories'] ) ) {
			$config['product_categories'] = \Webkul\MagentoConnector\Sync\Category_Pairs::upgrade( $config['product_categories'] );
		}
		if ( is_array( $config ) && ! array_key_exists( 'product_attributes', $config ) ) { $config['product_attributes'] = array(); }
		if ( is_array( $config ) && ! array_key_exists( 'field_extensions', $config ) ) { $config['field_extensions'] = array(); }
		if ( is_array( $config ) && ! array_key_exists( 'pricing_rules', $config ) ) { $config['pricing_rules'] = array(); }
		if ( is_array( $config ) && ! array_key_exists( 'inventory_rules', $config ) ) { $config['inventory_rules'] = array(); }
		if ( is_array( $config ) && ! array_key_exists( 'product_types', $config ) ) { $config['product_types'] = array(); }
		if ( is_array( $config ) && ! array_key_exists( 'product_scopes', $config ) ) { $config['product_scopes'] = Product_Scopes::defaults(); }
		// Ignore retired option aliases in existing settings and older browser payloads.
		if ( is_array( $config ) ) { unset( $config['variation_options'] ); }
		return $config;
	}

	/**
	 * Adapt validated settings for a specific product operation.
	 *
	 * @param array  $config Validated settings.
	 * @param string $direction Import or export.
	 * @return array
	 */
	public static function for_direction( array $config, $direction ) {
		$config                    = self::upgrade( $config );
		$config['direction']       = $direction;
		$config['create_new']      = $config['operations'][ $direction ]['create_new'];
		$config['update_existing'] = $config['operations'][ $direction ]['update_existing'];
		return $config;
	}

	/**
	 * Strictly validate the entire versioned configuration.
	 *
	 * @param mixed $config Configuration input.
	 * @return array|\WP_Error
	 */
	public function validate( $config ) {
		$config  = self::upgrade( $config );
		$default = Starter_Mappings::defaults();
		if ( ! is_array( $config ) || count( $config ) !== count( $default ) || array_diff( array_keys( $config ), array_keys( $default ) ) || 2 !== $config['version'] || ! in_array( $config['direction'], array( 'import', 'export' ), true ) || ! is_bool( $config['create_new'] ) || ! is_bool( $config['update_existing'] ) || ( ! $config['create_new'] && ! $config['update_existing'] ) || ! is_array( $config['profiles'] ) || count( $config['profiles'] ) !== 2 ) {
			return $this->invalid();
		}
		if ( ! is_array( $config['operations'] ) || count( $config['operations'] ) !== 2 ) {
			return $this->invalid();
		}
		if ( ! is_array( $config['product_status'] ) || count( $config['product_status'] ) !== 2 ) {
			return $this->invalid();
		}
		if ( ! is_array( $config['product_scopes'] ) || count( $config['product_scopes'] ) !== 2 ) {
			return $this->invalid();
		}
		foreach ( array( 'import', 'export' ) as $direction ) {
			if ( ! Product_Scopes::valid( $config['product_scopes'][ $direction ] ?? null ) ) {
				return Product_Scopes::unavailable();
			}
			if ( ! is_array( $config['images'] ) || count( $config['images'] ) !== 2 || ! \Webkul\MagentoConnector\Sync\Media_Policy::valid( $config['images'][ $direction ] ?? null ) ) {
				return $this->invalid();
			}
			if ( ! \Webkul\MagentoConnector\Sync\Publication_Status::valid( $config['product_status'][ $direction ] ?? null ) ) {
				return $this->invalid();
			}
			$operations = $config['operations'][ $direction ] ?? null;
			if ( ! is_array( $operations ) || count( $operations ) !== 2 || ! isset( $operations['create_new'], $operations['update_existing'] ) || ! is_bool( $operations['create_new'] ) || ! is_bool( $operations['update_existing'] ) || ( ! $operations['create_new'] && ! $operations['update_existing'] ) ) {
				return $this->invalid();
			}
			$result = Mapper::validate_profile( $config['profiles'][ $direction ] ?? null );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( ! \Webkul\MagentoConnector\Sync\Product_Tags::valid( $config['tags'] ) ) { return $this->invalid(); }
		$creation = \Webkul\MagentoConnector\Sync\Export_Creation::validate( $config['export_creation'] );
		if ( is_wp_error( $creation ) ) {
			return $creation;
		}
		$category_config = \Webkul\MagentoConnector\Sync\Category_Pairs::validate( $config['product_categories'] );
		if ( is_wp_error( $category_config ) ) { return $category_config; }
		$pricing = \Webkul\MagentoConnector\Sync\Product_Pricing::validate( $config['pricing_rules'] );
		if ( true !== $pricing ) { return is_wp_error( $pricing ) ? $pricing : $this->invalid(); }
		$inventory = \Webkul\MagentoConnector\Sync\Product_Inventory::validate( $config['inventory_rules'] );
		if ( true !== $inventory ) { return is_wp_error( $inventory ) ? $inventory : $this->invalid(); }
		$types = \Webkul\MagentoConnector\Sync\Product_Types::validate( $config['product_types'] );
		if ( true !== $types ) { return is_wp_error( $types ) ? $types : $this->invalid(); }
		$fields = \Webkul\MagentoConnector\Sync\Product_Field_Extensions::validate( $config );
		if ( true !== $fields ) { return is_wp_error( $fields ) ? $fields : $this->invalid(); }
		$attribute_config = \Webkul\MagentoConnector\Sync\Attribute_Mapping::validate( $config['product_attributes'] );
		if ( is_wp_error( $attribute_config ) ) { return $attribute_config; }
		$rows = $config['categories'];
		if ( ! is_array( $rows ) || count( $rows ) > 100 || array_values( $rows ) !== $rows ) {
			return $this->invalid();
		}
		$magento = array();
		$woo     = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== 2 || ! isset( $row['magento_id'], $row['woocommerce_id'] ) || ! is_int( $row['magento_id'] ) || ! is_int( $row['woocommerce_id'] ) || $row['magento_id'] < 1 || $row['magento_id'] > 2147483647 || $row['woocommerce_id'] < 1 || isset( $magento[ $row['magento_id'] ] ) || isset( $woo[ $row['woocommerce_id'] ] ) || ! term_exists( $row['woocommerce_id'], 'product_cat' ) ) {
				return new \WP_Error( 'wkmc_invalid_categories', __( 'Use unique positive Magento category IDs and existing WooCommerce categories. Each category can appear only once; up to 100 pairs are supported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
			}
			$magento[ $row['magento_id'] ] = true;
			$woo[ $row['woocommerce_id'] ] = true;
		}
		return $config;
	}

	/**
	 * Configuration validation error.
	 *
	 * @return \WP_Error
	 */
	private function invalid() {
		return new \WP_Error( 'wkmc_invalid_settings', __( 'Use supported mapping settings and allow creation, updates, or both.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
	}

	/**
	 * Serialize saves with connection/disconnect and reject stale clients.
	 *
	 * @param array $input Revision, connection ID and config.
	 * @return array|\WP_Error
	 */
	public function save( array $input ) {
		$guard = new \Webkul\MagentoConnector\Core\Operation_Lock();
		if ( ! $guard->acquire() ) {
			return new \WP_Error( 'wkmc_operation_busy', __( 'Another import or connection operation is running. Please retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		$lock = new Option_Lock( $this->storage['lock'] );
		if ( ! $lock->acquire() ) {
			$guard->release();
			return new \WP_Error( 'wkmc_mapping_busy', __( 'Another connection or mapping operation is running. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			$saved   = Option_Lock::read( $this->storage['mapping'] );
			$account = $this->account->get();
			$id      = $account['id'] ?? '';
			if ( ( isset( $input['connection_revision'] ) && $input['connection_revision'] !== ( $account['revision'] ?? '' ) ) || ( $input['revision'] ?? null ) !== ( $saved['revision'] ?? '' ) || ( $input['connection_id'] ?? null ) !== $id ) {
				return new \WP_Error( 'wkmc_stale_mapping', __( 'The connection or mapping changed. Reload mappings before saving again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
			}
			// A client that predates the selectors must not silently reset saved scopes.
			if ( is_array( $input['config'] ?? null ) && ! array_key_exists( 'product_scopes', $input['config'] ) && ( $saved['connection_id'] ?? null ) === $id ) {
				$input['config']['product_scopes'] = $saved['config']['product_scopes'] ?? Product_Scopes::defaults();
			}
			$config = $this->validate( $input['config'] ?? null );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			$record = array(
				'revision'      => wp_generate_uuid4(),
				'connection_id' => $id,
				'config'        => $config,
			);
			// Preserve only this connection's stored rules, never unvalidated client values.
			$stored = $record;
			if ( ( $saved['connection_id'] ?? null ) === $id ) {
				$stored['config'] = self::inactive_rules( $saved['config'] ?? array() ) + $config;
			}
			if ( ! $lock->write( $this->storage['mapping'], $saved, $stored ) ) {
				return new \WP_Error( 'wkmc_mapping_save_failed', __( 'Mappings could not be saved. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
			}
			return array_merge( $record, array( 'scope_changed' => false ) );
		} finally {
			$lock->release();
			$guard->release();
		}
	}
}
