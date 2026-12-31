<?php
/** UI extension contract. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Core;
defined( 'ABSPATH' ) || exit;

/** PHP hooks for the JavaScript tab and settings registry. */
final class Extension_Registry {
	const ADMIN_API_VERSION = 1;

	/** Version of the admin UI extension contract. */
	public static function admin_api_version() {
		return self::ADMIN_API_VERSION;
	}

	/**
	 * Let trusted extensions enqueue assets on the authorized management screen.
	 * Their scripts must depend on the supplied Lite admin handle.
	 *
	 * @param string $handle Enqueued Lite admin script handle.
	 */
	public static function enqueue_admin_assets( $handle ) {
		do_action( 'wkmc_admin_enqueue_extensions', $handle, self::ADMIN_API_VERSION );
	}
}
