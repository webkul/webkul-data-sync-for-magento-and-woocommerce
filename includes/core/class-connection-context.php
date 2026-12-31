<?php
/** Explicit, request-local storage context for connector extensions. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Core;
defined( 'ABSPATH' ) || exit;

final class Connection_Context {
	const API_VERSION = 1;
	private static $storage = null;

	/** Default Lite storage remains unchanged when no explicit scope is entered. */
	public static function storage() {
		return self::$storage ?: array( 'connection_id' => '', 'account' => 'wkmc_connection', 'mapping' => 'wkmc_mapping', 'lock' => 'wkmc_connection_lock' );
	}

	/** Trusted providers resolve durable identities; never derive option keys from HTTP input here. */
	public static function resolve( $id ) {
		$default = Option_Lock::read( 'wkmc_connection' );
		if ( is_string( $id ) && '' !== $id && ( $default['id'] ?? '' ) === $id ) {
			return array( 'connection_id' => $id, 'account' => 'wkmc_connection', 'mapping' => 'wkmc_mapping', 'lock' => 'wkmc_connection_lock' );
		}
		$value = apply_filters( 'wkmc_connection_storage', null, $id );
		if ( ! self::valid( $value ) || $value['connection_id'] !== $id ) {
			return new \WP_Error( 'wkmc_context_unavailable', __( 'This connection is unavailable. Restore its provider or reconnect the account before resuming work.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 404 ) );
		}
		return $value;
	}

	private static function valid( $value ) {
		if ( ! is_array( $value ) || ! is_string( $value['connection_id'] ?? null ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $value['connection_id'] ) ) { return false; }
		foreach ( array( 'account', 'mapping', 'lock' ) as $key ) {
			if ( ! is_string( $value[ $key ] ?? null ) || ! preg_match( '/^[a-z0-9_-]{1,180}$/D', $value[ $key ] ) ) { return false; }
		}
		return count( array_unique( array( $value['account'], $value['mapping'], $value['lock'] ) ) ) === 3;
	}

	/** Enter an explicit scope; returned token must be restored in finally. */
	public static function enter( $id ) {
		$value = self::resolve( $id );
		if ( is_wp_error( $value ) ) { return $value; }
		$token = array( 'previous' => self::$storage );
		self::$storage = $value;
		return $token;
	}

	public static function leave( $token ) {
		if ( is_array( $token ) && array_key_exists( 'previous', $token ) ) { self::$storage = $token['previous']; }
	}

	public static function run( $id, callable $callback ) {
		$token = self::enter( $id );
		if ( is_wp_error( $token ) ) { return $token; }
		try { return $callback(); } finally { self::leave( $token ); }
	}
}
