<?php
/** Bounded credential-free raster downloads. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Api\Client;

final class Media_File {
	const MAX_BYTES = 10485760;
	const MAX_PIXELS = 40000000;

	public static function public_address( $address ) {
		$octets = array_map( 'intval', explode( '.', $address ) );
		return count( $octets ) === 4 && $octets[0] < 224 && ! ( 100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127 ) && false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	public static function url( $base, $file ) {
		$p = is_string( $base ) ? wp_parse_url( $base ) : false;
		if ( ! $p || 'https' !== ( $p['scheme'] ?? '' ) || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/Di', $p['host'] ?? '' ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) || ( isset( $p['port'] ) && 443 !== $p['port'] ) || ! preg_match( '#^/[a-zA-Z0-9/_-]*$#D', $p['path'] ?? '/' ) || ! is_string( $file ) || strlen( $file ) > 1024 || ! preg_match( '#^/?[^/][^\\\\%?\#:\x00-\x1f]*$#D', $file ) ) {
			return self::error( 'url', __( 'The store image URL or file path is not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$segments = explode( '/', ltrim( $file, '/' ) );
		foreach ( $segments as $segment ) { if ( '' === $segment || '.' === $segment || '..' === $segment ) { return self::error( 'path', __( 'The store image path is unsafe.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } }
		return rtrim( $base, '/' ) . '/catalog/product/' . implode( '/', array_map( 'rawurlencode', $segments ) );
	}

	public static function inspect( $path ) {
		if ( ! is_string( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) { return self::error( 'file', __( 'The image must be available as a readable local file.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		clearstatcache( true, $path );
		$size = filesize( $path );
		$limit = function_exists( 'wp_max_upload_size' ) ? min( self::MAX_BYTES, wp_max_upload_size() ) : self::MAX_BYTES;
		if ( ! $size || $size > $limit ) { return self::error( 'size', __( 'The image exceeds the upload limit (at most 10 MiB).', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$info = @getimagesize( $path ); // Malformed external image bytes must become a controlled error.
		$extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif' );
		if ( ! $info || ! isset( $extensions[ $info['mime'] ?? '' ] ) || $info[0] < 1 || $info[1] < 1 || (float) $info[0] * $info[1] > self::MAX_PIXELS ) { return self::error( 'format', __( 'Use a valid JPEG, PNG or GIF image of at most 40 megapixels.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$hash = hash_file( 'sha256', $path );
		if ( ! $hash ) { return self::error( 'file', __( 'The image could not be read.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return array( 'path' => $path, 'hash' => $hash, 'mime' => $info['mime'], 'extension' => $extensions[ $info['mime'] ], 'size' => $size );
	}

	/** Only internally resolved store media URLs reach this method. */
	public static function download( $url ) {
		$p = wp_parse_url( $url );
		if ( ! $p || 'https' !== ( $p['scheme'] ?? '' ) || ( isset( $p['user'] ) || isset( $p['pass'] ) ) || isset( $p['query'] ) || isset( $p['fragment'] ) || ( isset( $p['port'] ) && 443 !== $p['port'] ) || ! extension_loaded( 'curl' ) || ! defined( 'CURLOPT_RESOLVE' ) || ( defined( 'WP_PROXY_HOST' ) && WP_PROXY_HOST ) ) { return self::error( 'transport', __( 'Image downloads require a direct public HTTPS connection with PHP cURL.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$host = $p['host'];
		$addresses = gethostbynamel( $host );
		if ( ! $addresses ) { return self::error( 'dns', __( 'The image hostname could not be resolved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		foreach ( $addresses as $address ) { if ( ! self::public_address( $address ) ) { return self::error( 'address', __( 'Private or reserved image addresses are not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } }
		if ( ! wp_http_validate_url( $url ) ) { return self::error( 'url', __( 'WordPress rejected the image URL.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		// Cron and REST workers do not load the WordPress admin file helpers.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'wkmc-image' );
		if ( ! $tmp ) { return self::error( 'temp', __( 'An image temporary file could not be created.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$force = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $url ) { if ( $url === $request_url ) { $options['transport'] = \WpOrg\Requests\Transport\Curl::class; } };
		$pin = static function ( $handle, $args, $request_url ) use ( $url, $host, $addresses ) {
			if ( $url === $request_url ) {
				Client::pin_transport( $handle, $host, $addresses[0] );
			}
		};
		add_action( 'requests-requests.before_request', $force, PHP_INT_MAX, 5 );
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		try {
			$response = wp_safe_remote_get( $url, array( 'timeout' => 30, 'redirection' => 0, 'sslverify' => true, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => self::MAX_BYTES + 1, 'cookies' => array(), 'headers' => array( 'Accept' => 'image/jpeg,image/png,image/gif' ) ) );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return self::error( 'download', __( 'The image download failed. Check that the store media file is publicly accessible.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$result = self::inspect( $tmp );
			if ( is_wp_error( $result ) ) { return $result; }
			$result['temporary'] = true;
			$keep = true;
			return $result;
		} catch ( \Throwable $error ) { return self::error( 'download', __( 'The image download was interrupted.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		finally {
			remove_action( 'requests-requests.before_request', $force, PHP_INT_MAX );
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
			if ( empty( $keep ) ) { wp_delete_file( $tmp ); }
		}
	}

	private static function error( $code, $message ) { return Media_Policy::error( $code, $message ); }
}
