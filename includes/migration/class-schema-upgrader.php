<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Migration;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Option_Lock;

/** Versioned, non-destructive per-site schema installation. */
final class Schema_Upgrader {
	const VERSION = '1.2.1';

	/**
	 * Return the portable dbDelta schema for this site's prefix.
	 *
	 * @return array<string,string>
	 */
	public static function definitions() {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$prefix  = $wpdb->prefix . 'wkmc_';
		return array(
			'media_jobs' => "CREATE TABLE {$prefix}media_jobs (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
run_id bigint(20) unsigned NOT NULL DEFAULT 0,
item_id bigint(20) unsigned NOT NULL DEFAULT 0,
active_key char(64) DEFAULT NULL,
target_key char(64) NOT NULL,
connection_id char(36) NOT NULL,
scope_key varchar(32) NOT NULL,
direction varchar(16) NOT NULL,
sku varchar(191) NOT NULL,
local_id bigint(20) unsigned NOT NULL DEFAULT 0,
remote_id bigint(20) unsigned NOT NULL DEFAULT 0,
requested_by bigint(20) unsigned NOT NULL,
status varchar(20) NOT NULL,
payload longtext NOT NULL,
message text,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY active_identity (active_key),
KEY import_run (run_id,local_id,id),
KEY target_history (target_key,id),
KEY status_updated (status,updated_at),
KEY local_scope (local_id,connection_id,scope_key)
) {$collate};",
			'media_links' => "CREATE TABLE {$prefix}media_links (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
link_key char(64) NOT NULL,
owner_key char(64) NOT NULL,
source_key varchar(64) NOT NULL,
payload longtext NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY image_identity (link_key),
KEY product_owner (owner_key)
) {$collate};",
			'object_map' => "CREATE TABLE {$prefix}object_map (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
connection_id char(36) NOT NULL,
entity_type varchar(24) NOT NULL,
scope_key varchar(32) NOT NULL,
remote_id varchar(64) NOT NULL,
local_id bigint(20) unsigned NOT NULL,
sku varchar(191) NOT NULL DEFAULT '',
source_hash char(64) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY remote_identity (connection_id,entity_type,scope_key,remote_id),
KEY local_entity (entity_type,local_id)
) {$collate};",
			'sync_runs'  => "CREATE TABLE {$prefix}sync_runs (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
connection_id char(36) NOT NULL,
scope_key varchar(32) NOT NULL DEFAULT '',
entity_type varchar(24) NOT NULL,
direction varchar(16) NOT NULL,
status varchar(20) NOT NULL,
requested_by bigint(20) unsigned NOT NULL,
stop_requested smallint unsigned NOT NULL DEFAULT 0,
settings_snapshot longtext NOT NULL,
sync_cursor longtext,
total bigint(20) unsigned NOT NULL DEFAULT 0,
processed bigint(20) unsigned NOT NULL DEFAULT 0,
succeeded bigint(20) unsigned NOT NULL DEFAULT 0,
failed bigint(20) unsigned NOT NULL DEFAULT 0,
skipped bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
started_at datetime,
finished_at datetime,
PRIMARY KEY  (id),
KEY status_created (status,created_at),
KEY connection_scope (connection_id,scope_key,id)
) {$collate};",
			'sync_items' => "CREATE TABLE {$prefix}sync_items (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
run_id bigint(20) unsigned NOT NULL,
item_key varchar(191) NOT NULL,
source_id varchar(64) NOT NULL,
sku varchar(191) NOT NULL DEFAULT '',
name varchar(255) NOT NULL DEFAULT '',
product_type varchar(32) NOT NULL DEFAULT '',
outcome varchar(24) NOT NULL DEFAULT '',
message text,
status varchar(20) NOT NULL,
attempts smallint unsigned NOT NULL DEFAULT 0,
local_id bigint(20) unsigned NOT NULL DEFAULT 0,
error_code varchar(64),
locked_at datetime,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY run_item (run_id,item_key),
KEY run_status (run_id,status)
) {$collate};",
			'logs'       => "CREATE TABLE {$prefix}logs (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
run_id bigint(20) unsigned,
connection_id char(36) NOT NULL,
level varchar(16) NOT NULL,
entity_type varchar(24) NOT NULL,
entity_id varchar(64) NOT NULL DEFAULT '',
code varchar(64) NOT NULL DEFAULT '',
message text NOT NULL,
context longtext,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY run_log (run_id,id),
KEY created_at (created_at)
) {$collate};",
		);
	}

	/**
	 * Install/upgrade and record the version only after verifying all objects.
	 *
	 * @return true|\WP_Error
	 */
	public static function upgrade() {
		global $wpdb;
		if ( version_compare( (string) get_option( 'wkmc_db_version', '0' ), self::VERSION, '>=' ) ) {
			return true;
		}
		$lock = new Option_Lock( 'wkmc_schema_lock' );
		if ( ! $lock->acquire() ) {
			return new \WP_Error( 'wkmc_schema_busy', __( 'Connector storage is being prepared. Please try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
		}
		$previous = Option_Lock::read( 'wkmc_db_version' );
		try {
			if ( version_compare( (string) $previous, self::VERSION, '>=' ) ) {
				return true;
			}
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			foreach ( self::definitions() as $name => $sql ) {
				dbDelta( $sql );
				$table = $wpdb->prefix . 'wkmc_' . $name;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Migration must inspect the live schema, not cached metadata.
				$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify newly created indexes directly.
				$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
				// Validate every expected column and named index, including uniqueness.
				preg_match_all( '/^([a-z_]+) (?:bigint|smallint|char|varchar|longtext|text|datetime)/m', $sql, $expected );
				if ( array_diff( $expected[1], (array) $columns ) || ! $indexes ) {
					return self::error();
				}
				preg_match_all( '/^(UNIQUE KEY|KEY|PRIMARY KEY)\s+(?:([a-z_]+) )?\(([^)]+)\)/m', $sql, $keys, PREG_SET_ORDER );
				foreach ( $keys as $key ) {
					$key_name = 'PRIMARY KEY' === $key[1] ? 'PRIMARY' : $key[2];
					$actual   = array();
					foreach ( $indexes as $index ) {
						if ( $key_name === $index['Key_name'] ) {
							if ( 'KEY' !== $key[1] && 0 !== (int) $index['Non_unique'] ) {
								return self::error();
							}
							$actual[ (int) $index['Seq_in_index'] ] = $index['Column_name'];
						}
					}
					ksort( $actual );
					if ( implode( ',', $actual ) !== $key[3] ) {
						return self::error();
					}
				}
			}
			if ( ! $lock->write( 'wkmc_db_version', $previous, self::VERSION ) ) {
				return self::error();
			}
			return true;
		} finally {
			$lock->release();
		}
	}

	/**
	 * Return a safe database failure message without SQL details.
	 *
	 * @return \WP_Error
	 */
	private static function error() {
		return new \WP_Error( 'wkmc_schema_failed', __( 'Connector storage could not be prepared. Check the database permissions and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
	}
}
