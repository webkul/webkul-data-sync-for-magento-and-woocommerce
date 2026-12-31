<?php
/**
 * Non-expiring database-session guard for product and connection mutations.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Core;

defined( 'ABSPATH' ) || exit;

/** Serialize short explicit mutations on this site's database connection. */
final class Operation_Lock {
	/**
	 * Advisory name.
	 *
	 * @var string
	 */
	private $name = '';
	/**
	 * Owning SQL connection.
	 *
	 * @var int
	 */
	private $owner = 0;

	/**
	 * Acquire without waiting; the database releases it if this session dies.
	 *
	 * @return bool
	 */
	public function acquire() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Session locks cannot use the Options API.
		$this->name = 'wkmc_' . hash( 'sha224', $wpdb->get_var( 'SELECT DATABASE()' ) . ':' . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $this->name ) ) ) {
			return false;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0) AS acquired, CONNECTION_ID() AS owner', $this->name ), ARRAY_A );
		if ( ! $row || '1' !== (string) $row['acquired'] ) {
			return false;
		}
		$this->owner = (int) $row['owner'];
		return true;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Refuse writes after a lost/replaced SQL session.
	 *
	 * @return bool
	 */
	public function owned() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the live SQL session, not cached state.
		return $this->owner && '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d', $this->name, $this->owner ) );
	}

	/** Release only this owner's guard. */
	public function release() {
		global $wpdb;
		if ( $this->owned() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Session lock release.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
		}
		$this->owner = 0;
	}
}
