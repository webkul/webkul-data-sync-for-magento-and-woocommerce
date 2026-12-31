<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Accounts;

defined( 'ABSPATH' ) || exit;

/** Magento 2 OAuth 1.0a integration request signing. */
final class OAuth {
	/**
	 * Sign a request with RFC 5849 normalization and HMAC-SHA256.
	 *
	 * @param string $method HTTP method.
	 * @param string $url URL without query parameters.
	 * @param array  $query Flat query parameters.
	 * @param array  $credentials Four integration credentials.
	 * @param string $nonce Optional deterministic nonce for signature verification.
	 * @param int    $timestamp Optional timestamp for signature verification.
	 * @return string
	 */
	public static function header( $method, $url, array $query, array $credentials, $nonce = null, $timestamp = null ) {
		$oauth = array(
			'oauth_consumer_key'     => $credentials['consumer_key'],
			'oauth_token'            => $credentials['access_token'],
			'oauth_nonce'            => null === $nonce ? bin2hex( random_bytes( 16 ) ) : $nonce,
			'oauth_timestamp'        => (string) ( null === $timestamp ? time() : $timestamp ),
			'oauth_signature_method' => 'HMAC-SHA256',
			'oauth_version'          => '1.0',
		);
		$pairs = array();
		foreach ( array_merge( $query, $oauth ) as $key => $value ) {
			$pairs[] = rawurlencode( $key ) . '=' . rawurlencode( (string) $value );
		}
		sort( $pairs, SORT_STRING );
		$base = strtoupper( $method ) . '&' . rawurlencode( $url ) . '&' . rawurlencode( implode( '&', $pairs ) );
		$key  = rawurlencode( $credentials['consumer_secret'] ) . '&' . rawurlencode( $credentials['access_token_secret'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- OAuth requires a base64-encoded HMAC signature.
		$oauth['oauth_signature'] = base64_encode( hash_hmac( 'sha256', $base, $key, true ) );
		$header                   = array();
		foreach ( $oauth as $name => $value ) {
			$header[] = rawurlencode( $name ) . '="' . rawurlencode( $value ) . '"';
		}
		return 'OAuth ' . implode( ', ', $header );
	}
}
