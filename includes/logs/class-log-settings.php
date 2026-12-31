<?php
/**
 * Site-wide logging preferences, separate from product mappings.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Logs;

defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Core\Option_Lock;

/** Validated, revision-protected settings. */
final class Log_Settings {
	const OPTION = 'wkmc_log_settings';

	/** Read defaults for an existing installation without mutating it. */
	public static function get() {
		$saved = Option_Lock::read( self::OPTION );
		return array_merge(
			array(
				'revision'       => '',
				'retention_days' => 30,
				'log_successful' => true,
				'debug_mode'     => false,
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Persist an exact settings snapshot.
	 *
	 * @param array $input Validated settings.
	 * @return array|\WP_Error
	 */
	public static function save( array $input ) {
		$lock = new Option_Lock( 'wkmc_log_settings_lock' );
		if ( ! $lock->acquire() ) {
			return new \WP_Error( 'wkmc_logs_busy', __( 'Settings are being saved. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			$previous = Option_Lock::read( self::OPTION );
			if ( ( $previous['revision'] ?? '' ) !== $input['revision'] ) {
				return new \WP_Error( 'wkmc_logs_stale', __( 'Settings changed. Reload before saving.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
			}
			$input['revision'] = wp_generate_uuid4();
			if ( ! $lock->write( self::OPTION, $previous, $input ) ) {
				return new \WP_Error( 'wkmc_logs_save', __( 'Logging settings could not be saved.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
			}
			return $input;
		} finally {
			$lock->release();
		}
	}
}
