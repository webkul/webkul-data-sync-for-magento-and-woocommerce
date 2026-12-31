<?php
/**
 * Bounded daily cleanup of connector logs.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Logs;

defined( 'ABSPATH' ) || exit;

/** WordPress cron owns the schedule; deactivation removes it. */
final class Log_Retention {
	const HOOK = 'wkmc_purge_logs';

	/** Register callback and schedule once, including on already-active installs. */
	public function register() {
		add_action( self::HOOK, array( $this, 'purge' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/** Delete at most 10,000 expired rows per run; zero means keep forever. */
	public function purge() {
		global $wpdb;
		$days = (int) Log_Settings::get()['retention_days'];
		if ( $days > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded deletion from connector-owned logs only.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s ORDER BY id LIMIT 10000', $wpdb->prefix . 'wkmc_logs', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}
}
