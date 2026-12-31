<?php
/**
 * Run the per-site uninstall policy when WordPress deletes the plugin.
 *
 * @package Webkul\MagentoConnector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

defined( 'WKMC_DIR' ) || define( 'WKMC_DIR', __DIR__ . '/' );
require_once __DIR__ . '/includes/autoload.php';

\Webkul\MagentoConnector\Uninstaller::run();
