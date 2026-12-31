<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Core;

defined( 'ABSPATH' ) || exit;

/** Insert-only leases and atomically fenced writes for connector-owned options. */
final class Option_Lock {
	/**
	 * Lock option name.
	 *
	 * @var string
	 */
	private $name;
	/**
	 * Exact owner and database-clock expiry.
	 *
	 * @var string
	 */
	private $token = '';
	/**
	 * Expiry, based on the database clock.
	 *
	 * @var int
	 */
	private $expires = 0;

	/**
	 * Construct a connector mutation lease.
	 *
	 * @param string $name Internal option name.
	 */
	public function __construct( $name ) {
		$this->name = $name;
	}

	/**
	 * Acquire an insert-only lease; add_option permits concurrent replacement.
	 *
	 * @return bool
	 */
	public function acquire() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Atomic leases cannot use the Options API or object cache.
		$now = (int) $wpdb->get_var( 'SELECT UNIX_TIMESTAMP()' );
		if ( ! $now ) {
			return false;
		}
		$this->expires = $now + 120;
		$this->token   = wp_generate_uuid4() . ':' . $this->expires;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) <= UNIX_TIMESTAMP()", $wpdb->options, $this->name ) );
		return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $this->name, $this->token ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** Release only our exact owner, even if a newer request acquired the lease. */
	public function release() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact-owner release must be atomic and bypass stale option caches.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $this->name, $this->token ) );
	}

	/**
	 * Read connector state directly for compare-and-swap operations.
	 *
	 * @param string $name Connector option.
	 * @return mixed Null when absent.
	 */
	public static function read( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Security state must not come from a stale persistent object cache.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		return null === $value ? null : maybe_unserialize( $value );
	}

	/**
	 * Atomically persist only under the live lease and expected previous value.
	 *
	 * Null expected means insert only; null value means delete only.
	 *
	 * @param string $name Connector option.
	 * @param mixed  $expected Previously read value.
	 * @param mixed  $value New value, or null to delete.
	 * @return bool
	 */
	public function write( $name, $expected, $value ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CAS and lease fencing must be a single SQL statement.
		if ( null === $expected && null !== $value ) {
			$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, %s, 'off' FROM %i WHERE option_name = %s AND BINARY option_value = %s AND UNIX_TIMESTAMP() < %d", $wpdb->options, $name, maybe_serialize( $value ), $wpdb->options, $this->name, $this->token, $this->expires ) );
		} elseif ( null === $value ) {
			$changed = $wpdb->query( $wpdb->prepare( 'DELETE target FROM %i AS target INNER JOIN %i AS lease ON lease.option_name = %s WHERE target.option_name = %s AND BINARY target.option_value = %s AND BINARY lease.option_value = %s AND UNIX_TIMESTAMP() < %d', $wpdb->options, $wpdb->options, $this->name, $name, maybe_serialize( $expected ), $this->token, $this->expires ) );
		} else {
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE %i AS target INNER JOIN %i AS lease ON lease.option_name = %s SET target.option_value = %s, target.autoload = 'off' WHERE target.option_name = %s AND BINARY target.option_value = %s AND BINARY lease.option_value = %s AND UNIX_TIMESTAMP() < %d", $wpdb->options, $wpdb->options, $this->name, maybe_serialize( $value ), $name, maybe_serialize( $expected ), $this->token, $this->expires ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $changed;
	}
}
