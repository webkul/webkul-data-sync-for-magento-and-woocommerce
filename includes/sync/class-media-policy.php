<?php
/** Explicit image transfer preferences. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Media_Policy {

	public static function defaults() {
		return array( 'enabled' => false, 'featured' => true, 'gallery' => true, 'variations' => true );
	}

	public static function valid( $policy ) {
		if ( ! is_array( $policy ) || count( $policy ) !== 4 || array_diff( array_keys( self::defaults() ), array_keys( $policy ) ) ) {
			return false;
		}
		foreach ( $policy as $value ) {
			if ( ! is_bool( $value ) ) { return false; }
		}
		return true;
	}

	public static function error( $code, $message ) {
		return new \WP_Error( 'wkmc_media_' . $code, $message, array( 'status' => 409 ) );
	}
}
