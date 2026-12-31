<?php
/** Magento store views available to the two product mapping directions. */
namespace Webkul\MagentoConnector\Api;

defined( 'ABSPATH' ) || exit;

final class Product_Scopes {
	/** An empty selection keeps the connected store view, including for legacy mappings. */
	public static function defaults() {
		return array( 'import' => '', 'export' => '' );
	}

	public static function valid( $code ) {
		return is_string( $code ) && ( '' === $code || 'all' === $code || (
			preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,31}$/D', $code ) && ! in_array( strtolower( $code ), array( 'admin', 'all' ), true )
		) );
	}

	public static function unavailable() {
		return new \WP_Error( 'wkmc_product_scope', __( 'Choose an active Magento store view or All Store Views in product mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
	}

	/** Return only names and codes. Reserve Magento's special admin scope for All Store Views. */
	public static function views( Client $client ) {
		$rows = $client->request( 'GET', '/V1/store/storeViews' );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$views = array();
		foreach ( $rows as $row ) {
			$code = $row['code'] ?? '';
			if ( ! self::valid( $code ) || '' === $code || 'all' === $code || ! in_array( $row['is_active'] ?? null, array( true, 1, '1' ), true ) ) {
				continue;
			}
			if ( isset( $views[ $code ] ) ) {
				return self::unavailable();
			}
			$name = is_string( $row['name'] ?? null ) ? sanitize_text_field( $row['name'] ) : '';
			$views[ $code ] = array( 'code' => $code, 'name' => '' === $name ? $code : $name );
		}
		return $views ?: self::unavailable();
	}

	public static function catalog( array $account ) {
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return new \WP_Error( 'wkmc_scope_connection', __( 'Connect Magento in Account to load store views.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		$client = Client::from_account( $account );
		return is_wp_error( $client ) ? $client : self::views( $client );
	}
}
