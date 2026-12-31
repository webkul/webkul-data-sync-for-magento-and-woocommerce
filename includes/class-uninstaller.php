<?php
/**
 * Site-specific connector data removal.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector;

defined( 'ABSPATH' ) || exit;

/** Only WordPress plugin deletion can invoke the cleanup policy. */
final class Uninstaller {
	const OPTION = 'wkmc_remove_data_on_uninstall';

	/** Missing or unrecognized values always preserve data. */
	public static function enabled() {
		return 'yes' === get_option( self::OPTION, 'no' );
	}

	/** Plugin files are deleted network-wide, but each site chooses independently. */
	public static function run() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return;
		}
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}

		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( $id );
				try {
					self::clean_site();
				} finally {
					restore_current_blog();
				}
			}
			$offset += count( $ids );
		} while ( 100 === count( $ids ) );
	}

	/** Leave store content, media files, and independently owned Pro storage intact. */
	private static function clean_site() {
		global $wpdb;
		if ( ! self::enabled() ) {
			return;
		}

		Installer::deactivate();
		foreach ( array_keys( Core\Listing_Cache::DEFAULTS ) as $group ) {
			$name  = 'wkmc_list_' . $group;
			$index = get_option( $name, array() );
			foreach ( (array) ( $index['keys'] ?? array() ) as $key ) {
				if ( is_string( $key ) && preg_match( '/^wkmc_l_[a-f0-9]{64}$/D', $key ) ) {
					delete_transient( $key );
				}
			}
			delete_option( $name );
			delete_option( $name . '_lock' );
		}
		self::delete_recovery_options();

		$options = array(
			Accounts\Account_Repository::OPTION,
			Core\Settings::OPTION,
			Core\Listing_Cache::OPTION,
			Logs\Log_Settings::OPTION,
			Sync\Category_Registry::OPTION,
			Accounts\Account_Repository::LOCK,
			'wkmc_log_settings_lock',
			'wkmc_schema_lock',
			'wkmc_delete_schema',
			'wkmc_db_version',
		);
		foreach ( $options as $name ) {
			delete_option( $name );
		}

		$meta_keys = array(
			'_wkmc_import_identity', '_wkmc_import_scope', '_wkmc_imported_at', '_wkmc_cms_warnings',
			'_wkmc_import_group_pending', '_wkmc_import_group_progress', '_wkmc_import_group_publication',
			'_wkmc_export_scope', '_wkmc_export_listing', '_wkmc_export_publication', '_wkmc_export_intent',
			'_wkmc_variable_export_pending', '_wkmc_variable_export_progress',
			'_wkmc_attributes_import', '_wkmc_attributes_export', '_wkmc_categories_import', '_wkmc_categories_export',
			'_wkmc_media_pending_import', '_wkmc_media_pending_export',
			'_wkmc_media_confirmation_import', '_wkmc_media_confirmation_export',
		);
		foreach ( $meta_keys as $key ) {
			delete_post_meta_by_key( $key );
		}

		$tables   = array_keys( Migration\Schema_Upgrader::definitions() );
		$tables[] = 'delete_items';
		$tables[] = 'delete_runs';
		foreach ( $tables as $suffix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Drop only tables installed by this connector on this site.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wkmc_' . $suffix ) );
		}
		delete_option( self::OPTION );
	}

	/** Page through per-connection and per-attribute recovery records without a broad prefix delete. */
	private static function delete_recovery_options() {
		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The Options API cannot list generated keys.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT option_id, option_name FROM %i
					WHERE option_id > %d AND (option_name LIKE %s OR option_name LIKE %s)
					ORDER BY option_id LIMIT 200',
					$wpdb->options,
					$after,
					$wpdb->esc_like( 'wkmc_import_store_' ) . '%',
					$wpdb->esc_like( 'wkmc_attribute_pending_' ) . '%'
				)
			);
			foreach ( $rows as $row ) {
				$after = (int) $row->option_id;
				if ( preg_match( '/^wkmc_(?:import_store_[a-f0-9-]{36}|attribute_pending_[a-f0-9]{64})$/D', $row->option_name ) ) {
					delete_option( $row->option_name );
				}
			}
		} while ( 200 === count( $rows ) );
	}
}
