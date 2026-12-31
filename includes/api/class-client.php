<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Api;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\OAuth;
use Webkul\MagentoConnector\Core\Crypto;

/** Bounded Magento REST requests through WordPress's safe HTTP API. */
final class Client {
	/**
	 * Connection metadata.
	 *
	 * @var array
	 */
	private $account;
	/**
	 * Credentials, never returned in public results.
	 *
	 * @var array
	 */
	private $credentials;

	/** @var bool Reuse stable metadata only during one export operation. */
	private $cache_metadata;

	/** @var array Successful metadata reads; never product identities or failures. */
	private $metadata_cache = array();

	/** Product requests can use a different scope without changing connection identity. */
	private $product_scope = '';

	public static function from_account( array $account, $cache_metadata = false ) {
		$secret = ( new Crypto() )->decrypt( $account['encrypted_credentials'] ?? '' );
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		$values = json_decode( $secret, true );
		if ( ! is_array( $values ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $values ) ) ) {
			return new \WP_Error( 'wkmc_credentials', __( 'Re-enter the Magento integration credentials in Account.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		return new self( $account, $values, $cache_metadata );
	}

	/** A removed view must never silently redirect product operations to another view. */
	public function for_product_scope( $scope ) {
		if ( ! Product_Scopes::valid( $scope ) ) {
			return Product_Scopes::unavailable();
		}
		if ( '' !== $scope && 'all' !== $scope && $scope !== $this->account['store_code'] ) {
			$views = Product_Scopes::views( $this );
			if ( is_wp_error( $views ) ) {
				return $views;
			}
			if ( ! isset( $views[ $scope ] ) ) {
				return Product_Scopes::unavailable();
			}
		}
		$client = clone $this;
		$client->product_scope = $scope;
		$client->metadata_cache = array();
		return $client;
	}

	/**
	 * Construct a server-side client.
	 *
	 * @param array $account Connection.
	 * @param array $credentials Decrypted credentials.
	 * @param bool  $cache_metadata Enable operation-local stable metadata caching.
	 */
	public function __construct( array $account, array $credentials, $cache_metadata = false ) {
		$this->account     = $account;
		$this->credentials = $credentials;
		$this->cache_metadata = (bool) $cache_metadata;
	}

	/**
	 * Canonicalize a public HTTPS store root, optionally in a subdirectory.
	 *
	 * @param string $url Submitted root URL.
	 * @return string|\WP_Error
	 */
	public static function normalize_url( $url ) {
		$parts = is_string( $url ) ? wp_parse_url( trim( $url ) ) : false;
		$path  = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( ! $parts || strlen( $url ) > 2048 || 'https' !== ( $parts['scheme'] ?? '' ) || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/D', $host ) || preg_match( '/\.(?:local|localhost|internal|test|invalid)$/D', $host ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || ! preg_match( '#^(?:/[a-zA-Z0-9_-]+)*$#D', $path ) || preg_match( '#/(?:rest|index\.php)(?:/|$)#i', $path ) ) {
			return new \WP_Error( 'wkmc_invalid_url', __( 'Enter a public HTTPS Magento root URL, without /rest, credentials, query parameters or a custom port.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		return 'https://' . $host . $path;
	}

	/** Pin a WordPress HTTP API request to a validated address without changing the TLS hostname. */
	public static function pin_transport( $handle, $host, $address, $connect_timeout = null ) {
		$options = array(
			CURLOPT_RESOLVE   => array( $host . ':443:' . $address ),
			CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
			CURLOPT_PROXY     => '',
		);
		if ( null !== $connect_timeout ) {
			$options[ CURLOPT_CONNECTTIMEOUT ] = $connect_timeout;
		}
		foreach ( $options as $option => $value ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The HTTP API has no DNS pinning argument. Configure only its http_api_curl handle.
			if ( ! curl_setopt( $handle, $option, $value ) ) {
				throw new \RuntimeException( 'Unable to pin the Magento transport.' );
			}
		}
	}

	/**
	 * The WordPress error object omits connection phase times. Read only the
	 * three durations used for diagnostics, never the full request details.
	 */
	private static function transport_timings( $handle ) {
		$timings = array();
		$metrics = array(
			'connect_seconds'    => CURLINFO_CONNECT_TIME,
			'tls_seconds'        => CURLINFO_APPCONNECT_TIME,
			'first_byte_seconds' => CURLINFO_STARTTRANSFER_TIME,
		);
		foreach ( $metrics as $name => $metric ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Requests throws before curl.after_request on timeout.
			$timings[ $name ] = curl_getinfo( $handle, $metric );
		}
		return $timings;
	}

	/** Scope the transport hooks to one signed HTTP API attempt, including retries. */
	private static function send_attempt( $url, $host, $address, array $args, &$timings ) {
		$handle_used = null;
		$timings     = array();
		$configure   = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $url, &$handle_used, &$timings ) {
			if ( $request_url !== $url ) {
				return;
			}
			$options['transport'] = \WpOrg\Requests\Transport\Curl::class;
			// PHP 7 closes resources before wp_safe_remote_request() returns.
			// Register on this request's hook manager only, never on unrelated requests.
			if ( PHP_VERSION_ID < 80000 ) {
				$options['hooks']->register(
					'curl.after_send',
					static function () use ( &$handle_used, &$timings ) {
						if ( is_resource( $handle_used ) ) {
							$timings = self::transport_timings( $handle_used );
						}
					}
				);
			}
		};
		$pin = static function ( $handle, $parsed_args, $request_url ) use ( $url, $host, $address, &$handle_used ) {
			if ( $url === $request_url ) {
				self::pin_transport( $handle, $host, $address, 20 );
				$handle_used = $handle;
			}
		};

		add_action( 'requests-requests.before_request', $configure, PHP_INT_MAX, 5 );
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		try {
			$response = wp_safe_remote_request( $url, $args );
			// PHP 8 retains the handle, so successful requests need no timing calls.
			if ( is_wp_error( $response ) && $handle_used instanceof \CurlHandle ) {
				$timings = self::transport_timings( $handle_used );
			}
			return $response;
		} finally {
			remove_action( 'requests-requests.before_request', $configure, PHP_INT_MAX );
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}
	}

	/** Retry only transient read failures within the original request deadline. */
	private static function retry_delay( $response, $curl_error, $attempt ) {
		if ( $attempt >= 3 ) {
			return 0;
		}
		if ( is_wp_error( $response ) ) {
			// Keep one retry for timeouts. Never retry certificate verification failures.
			if ( 28 === $curl_error ) {
				return 1 === $attempt ? 1 : 0;
			}
			return in_array( $curl_error, array( 6, 7, 16, 18, 35, 52, 55, 56, 92 ), true ) ? $attempt : 0;
		}
		if ( ! in_array( wp_remote_retrieve_response_code( $response ), array( 408, 502, 503, 504 ), true ) ) {
			return 0;
		}
		// Defer longer or date-based Retry-After instructions to a later manual attempt.
		$after = $response['headers']['retry-after'] ?? '';
		if ( ! is_scalar( $after ) || ! in_array( (string) $after, array( '', '0', '1', '2' ), true ) ) {
			return 0;
		}
		return max( $attempt, (int) $after );
	}

	/** Rebuild a log-safe summary without raw errors, query strings, headers or payloads. */
	public static function failure_summary( array $details ) {
		if ( ! in_array( $details['method'] ?? '', array( 'GET', 'POST', 'PUT', 'DELETE' ), true )
			|| ! is_string( $details['endpoint'] ?? null )
			|| ! preg_match( '#^/V1/(?:[a-zA-Z0-9._~!/-]|%[0-9A-Fa-f]{2})+$#D', $details['endpoint'] )
			|| ! isset( $details['attempts'], $details['elapsed_seconds'] ) ) {
			return '';
		}
		if ( isset( $details['http_status'] ) ) {
			$reason = sprintf( /* translators: %d: HTTP status. */ __( 'Magento returned HTTP %d.', 'webkul-data-sync-for-magento-and-woocommerce' ), (int) $details['http_status'] );
		} elseif ( isset( $details['curl_error'] ) ) {
			$number = (int) $details['curl_error'];
			switch ( $number ) {
				case 6:
					$reason = __( 'The Magento hostname could not be resolved.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 7:
					$reason = __( 'The connection to Magento failed.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 28:
					$reason = __( 'The Magento API request timed out.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 35:
					$reason = __( 'The TLS handshake with Magento failed.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 51:
				case 60:
				case 77:
					$reason = __( 'Magento TLS certificate verification failed. Check the certificate chain and trusted certificates.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 52:
					$reason = __( 'Magento closed the connection without a response.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				case 16:
				case 18:
				case 55:
				case 56:
				case 92:
					$reason = __( 'The connection was interrupted while transferring data to or from Magento.', 'webkul-data-sync-for-magento-and-woocommerce' );
					break;
				default:
					$reason = ! empty( $details['setup_failed'] )
						? __( 'WordPress could not initialize the Magento request.', 'webkul-data-sync-for-magento-and-woocommerce' )
						: __( 'WordPress could not complete the Magento request.', 'webkul-data-sync-for-magento-and-woocommerce' );
			}
			if ( $number ) {
				$reason .= ' (cURL ' . $number . ')';
			}
			$phase = $details['phase'] ?? '';
			if ( 28 === $number && in_array( $phase, array( 'connection', 'tls', 'response' ), true ) ) {
				$reason .= ' ' . sprintf( /* translators: %s: network phase. */ __( 'The timeout occurred during the %s phase.', 'webkul-data-sync-for-magento-and-woocommerce' ), $phase );
			}
		} else {
			return '';
		}
		return sprintf(
			/* translators: 1: error description, 2: HTTP method, 3: API endpoint, 4: attempts, 5: elapsed seconds. */
			__( '%1$s %2$s %3$s failed on attempt %4$d after %5$s seconds.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			$reason, $details['method'], $details['endpoint'], (int) $details['attempts'], round( (float) $details['elapsed_seconds'], 2 )
		);
	}

	/**
	 * Perform a bounded read or an explicitly supported product write.
	 *
	 * @param string $method GET, POST or PUT.
	 * @param string $path Relative V1 endpoint without query.
	 * @param array  $args Flat query parameters for GET; JSON body for writes.
	 * @param \Webkul\MagentoConnector\Core\Operation_Lock|null $guard Active lock for a deletion or cancellation.
	 * @return array|\WP_Error
	 */
	public function request( $method, $path, array $args = array(), ?\Webkul\MagentoConnector\Core\Operation_Lock $guard = null ) {
		if ( ! extension_loaded( 'curl' ) || ! defined( 'CURLOPT_RESOLVE' ) || ( defined( 'WP_PROXY_HOST' ) && WP_PROXY_HOST ) ) {
			return new \WP_Error( 'wkmc_transport_unavailable', __( 'Connection tests require PHP cURL and a direct HTTPS connection without a configured WordPress HTTP proxy.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
		}
		$base = self::normalize_url( $this->account['base_url'] );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		// Only the serialized deletion worker may use these exact, bodyless operations.
		$deletion = $guard && ! $args && $guard->owned() && (
			( 'DELETE' === $method && preg_match( '#^/V1/(?:(?:customers|coupons)/[1-9][0-9]*|products/(?!\.{1,2}$)(?:[a-zA-Z0-9._~-]|%(?!2[Ff]|5[Cc]|25)[0-9A-F]{2})+)$#D', $path ) ) ||
			( 'POST' === $method && preg_match( '#^/V1/orders/[1-9][0-9]*/cancel$#D', $path ) )
		);
		$writing = $deletion || in_array( $method, array( 'POST', 'PUT' ), true );
		$media_path = preg_match( '#^/V1/products/(?:[a-zA-Z0-9._~!-]|%[0-9A-Fa-f]{2})+/media(?:/[1-9][0-9]*)?$#D', $path );
		$media_write = $media_path && ( ( 'POST' === $method && substr( $path, -6 ) === '/media' ) || ( 'PUT' === $method && preg_match( '#/media/[1-9][0-9]*$#D', $path ) ) );
		$children_read = 'GET' === $method && preg_match( '#^/V1/configurable-products/(?:[a-zA-Z0-9._~!-]|%[0-9A-Fa-f]{2})+/children$#D', $path );
		$msi_salable_read = 'GET' === $method && preg_match( '#^/V1/inventory/(?:get-product-salable-quantity|is-product-salable)/(?:[a-zA-Z0-9._~!-]|%[0-9A-Fa-f]{2})+/[1-9][0-9]*$#D', $path );
		$msi_write = 'POST' === $method && '/V1/inventory/source-items' === $path;
		if ( ( 'GET' !== $method && ! $writing ) || ( $writing && ! $deletion && ! $media_write && ! $msi_write && ! ( ( 'POST' === $method && in_array( $path, array( '/V1/products', '/V1/categories' ), true ) ) || ( 'PUT' === $method && preg_match( '#^/V1/products/[a-zA-Z0-9._~%!-]+$#D', $path ) ) ) ) || ( ! $children_read && ! $media_path && ! $msi_salable_read && ! preg_match( '#^/V1/(?:[a-zA-Z0-9/_-]+|(?:products|stockItems)/[a-zA-Z0-9._~%!-]+)$#D', $path ) ) ) {
			return new \WP_Error( 'wkmc_invalid_request', __( 'This API operation is not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		foreach ( $writing ? array() : $args as $value ) {
			if ( ! is_scalar( $value ) ) {
				return new \WP_Error( 'wkmc_invalid_query', __( 'Invalid API query parameters.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
			}
		}
		$cacheable = $this->cache_metadata && 'GET' === $method && ! $args && preg_match( '#^/V1/(?:store/storeConfigs|taxClasses/[0-9]+|products/(?:attribute-sets/[0-9]+/attributes|attributes/[a-zA-Z0-9_]+))$#D', $path );
		if ( $cacheable && array_key_exists( $path, $this->metadata_cache ) ) {
			return $this->metadata_cache[ $path ];
		}
		$host      = wp_parse_url( $base )['host'];
		$addresses = gethostbynamel( $host );
		if ( ! $addresses ) {
			return new \WP_Error( 'wkmc_dns_failed', __( 'The Magento hostname could not be resolved to a public address.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		foreach ( $addresses as $address ) {
			$octets = array_map( 'intval', explode( '.', $address ) );
			if ( $octets[0] >= 224 || ( 100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127 ) || ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return new \WP_Error( 'wkmc_private_address', __( 'Private or reserved Magento addresses are not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
			}
		}
		// Catalog products, variations, attributes and product media share the selected scope.
		// Store discovery, category trees and inventory services retain the connected view.
		$store = $this->account['store_code'];
		if ( '' !== $this->product_scope && preg_match( '#^/V1/(?:products|configurable-products)(?:/|$)#D', $path ) ) {
			$store = $this->product_scope;
		}
		$url = $base . '/rest/' . rawurlencode( $store ) . $path;
		if ( ! wp_http_validate_url( $url ) ) {
			return new \WP_Error( 'wkmc_unsafe_url', __( 'WordPress rejected the Magento URL.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$signing_url = $url;
		if ( ! $writing && $args ) {
			$url .= '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		}
		$attempt = 0;
		$timings = array();
		$started = microtime( true );
		try {
			do {
				++$attempt;
				// Re-sign each attempt; OAuth nonces must never be reused.
				$authorization = OAuth::header( $method, $signing_url, $writing ? array() : $args, $this->credentials );
				$response = self::send_attempt(
					$url,
					$host,
					$addresses[ ( $attempt - 1 ) % count( $addresses ) ],
					array(
						'method'              => $method,
						'body'                => $writing && ! $deletion ? wp_json_encode( $args ) : null,
						'timeout'             => 1 === $attempt ? 60 : max( 0.001, 60 - ( microtime( true ) - $started ) ),
						'redirection'         => 0,
						'sslverify'           => true,
						'limit_response_size' => 1048576,
						'headers'             => array(
							'Authorization' => $authorization,
							'Accept'        => 'application/json',
							'Content-Type'  => 'application/json',
						),
					),
					$timings
				);

				$curl_error = is_wp_error( $response ) && preg_match( '/\bcURL error (\d{1,3})\b/i', $response->get_error_message(), $match ) ? (int) $match[1] : 0;
				$delay = $writing ? 0 : self::retry_delay( $response, $curl_error, $attempt );
				if ( ! $delay || microtime( true ) - $started + $delay >= 59 ) {
					break;
				}
				sleep( $delay );
				if ( microtime( true ) - $started >= 59 ) {
					break;
				}
			} while ( true );
		} catch ( \Throwable $error ) {
			$curl_error = 0;
			$response = new \WP_Error( 'wkmc_transport_setup_failed' );
		}
		$phase = empty( $timings ) ? 'unknown' : ( empty( $timings['connect_seconds'] ) ? 'connection' : ( empty( $timings['tls_seconds'] ) ? 'tls' : 'response' ) );
		$diagnostics = array_merge( $timings, array(
			'method' => $method,
			'endpoint' => $path,
			'attempts' => $attempt,
			'elapsed_seconds' => round( microtime( true ) - $started, 2 ),
			'connect_timeout' => 20,
			'timeout' => 60,
			'phase' => $phase,
		) );
		if ( is_wp_error( $response ) ) {
			$diagnostics['curl_error'] = $curl_error;
			$diagnostics['setup_failed'] = 'wkmc_transport_setup_failed' === $response->get_error_code();
			$diagnostics['status'] = 28 === $curl_error ? 504 : 502;
			return new \WP_Error( 'wkmc_transport_error', self::failure_summary( $diagnostics ), $diagnostics );
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $code, $writing ? array( 200, 201 ) : array( 200 ), true ) ) {
			if ( 408 === $code || $code >= 500 ) {
				$diagnostics['http_status'] = $code;
				$diagnostics['status'] = 502;
				return new \WP_Error( 'wkmc_http_' . $code, self::failure_summary( $diagnostics ), $diagnostics );
			}
			$messages = array(
				401 => __( 'Magento rejected the integration credentials. Check that the integration is active and all four values are correct.', 'webkul-data-sync-for-magento-and-woocommerce' ),
				404 => __( 'The requested Magento product or API endpoint was not found.', 'webkul-data-sync-for-magento-and-woocommerce' ),
				403 => __( 'The integration lacks permission for this store, catalog or product write operation.', 'webkul-data-sync-for-magento-and-woocommerce' ),
				429 => __( 'Magento is rate limiting requests. Wait before testing again.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			);
			return new \WP_Error( 'wkmc_http_' . $code, $messages[ $code ] ?? __( 'Magento returned an unexpected HTTP status. Check the root URL and API availability; redirects are not followed.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true, 64 );
		$valid = $deletion ? true === $data : is_array( $data ) || ( $media_write && ( ( 'POST' === $method && is_int( $data ) && $data > 0 ) || ( 'PUT' === $method && true === $data ) ) );
		if ( $msi_salable_read ) {
			$valid = 0 === strpos( $path, '/V1/inventory/get-product-salable-quantity/' )
				? is_numeric( $data ) && is_finite( (float) $data )
				: is_bool( $data );
		}
		if ( JSON_ERROR_NONE !== json_last_error() || ! $valid ) {
			return new \WP_Error( 'wkmc_invalid_response', __( 'Magento returned an invalid or oversized JSON response.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		if ( $cacheable ) {
			$this->metadata_cache[ $path ] = $data;
		}
		return $data;
	}

	/**
	 * Fetch an exact SKU using an encoded single path segment.
	 *
	 * @param string $sku Requested SKU.
	 * @return array|\WP_Error
	 */
	public function product( $sku ) {
		if ( ! is_string( $sku ) || '' === $sku || strlen( $sku ) > 191 || sanitize_text_field( $sku ) !== $sku || in_array( $sku, array( '.', '..' ), true ) ) {
			return new \WP_Error( 'wkmc_invalid_sku', __( 'Enter an exact SKU of up to 191 characters.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$product = $this->request( 'GET', '/V1/products/' . rawurlencode( $sku ) );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		if ( ( $product['sku'] ?? null ) !== $sku ) {
			return new \WP_Error( 'wkmc_sku_mismatch', __( 'Magento did not return the exact requested SKU.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		return $product;
	}

	/**
	 * Hydrate inventory omitted from Magento product responses for stock imports.
	 *
	 * @param array $product Exact fetched product.
	 * @return array|\WP_Error
	 */
	public function import_stock( array $product ) {
		$stock = $product['extension_attributes']['stock_item'] ?? null;
		if ( is_array( $stock ) && isset( $stock['is_in_stock'] ) && ( isset( $stock['qty'] ) || false === ( $stock['manage_stock'] ?? null ) ) ) {
			return $product;
		}
		$sku = $product['sku'] ?? null;
		if ( ! is_string( $sku ) || '' === $sku || strlen( $sku ) > 191 || sanitize_text_field( $sku ) !== $sku || in_array( $sku, array( '.', '..' ), true ) || empty( $product['id'] ) ) {
			return new \WP_Error( 'wkmc_invalid_stock_product', __( 'Cannot retrieve inventory without a valid product identity.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		$stock = $this->request( 'GET', '/V1/stockItems/' . rawurlencode( $sku ) );
		if ( is_wp_error( $stock ) ) {
			return $stock;
		}
		if ( ! isset( $stock['product_id'], $stock['qty'], $stock['is_in_stock'] ) || (string) $stock['product_id'] !== (string) $product['id'] || ! is_numeric( $stock['qty'] ) || ! in_array( $stock['is_in_stock'], array( true, false, 0, 1 ), true ) ) {
			return new \WP_Error( 'wkmc_invalid_stock_response', __( 'Magento returned missing or mismatched inventory. Stock was not updated. Check inventory API access and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		$product['extension_attributes']['stock_item'] = $stock;
		return $product;
	}

	/**
	 * Discover a bounded, stable-ID catalogue page, including unsupported types.
	 *
	 * @param int  $after Exclusive lower ID.
	 * @param int  $upper Inclusive upper ID, zero for initial high-water lookup.
	 * @param int  $limit Maximum identities to fetch.
	 * @param bool $descending Fetch highest ID first for the initial boundary.
	 * @return array|\WP_Error
	 */
	public function product_page( $after = 0, $upper = 0, $limit = 50, $descending = false ) {
		$args = array(
			'searchCriteria[pageSize]' => min( 50, max( 1, (int) $limit ) ),
			'searchCriteria[currentPage]' => 1,
			'searchCriteria[sortOrders][0][field]' => 'entity_id',
			'searchCriteria[sortOrders][0][direction]' => $descending ? 'DESC' : 'ASC',
			'fields' => 'items[id,sku,name,type_id],total_count',
			'searchCriteria[filter_groups][0][filters][0][field]' => 'entity_id',
			'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'gt',
			'searchCriteria[filter_groups][0][filters][0][value]' => (int) $after,
		);
		if ( $upper ) {
			$args['searchCriteria[filter_groups][1][filters][0][field]'] = 'entity_id';
			$args['searchCriteria[filter_groups][1][filters][0][condition_type]'] = 'lteq';
			$args['searchCriteria[filter_groups][1][filters][0][value]'] = (int) $upper;
		}
		$result = $this->request( 'GET', '/V1/products', $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Magento can return null instead of an empty list when a filtered search has no matches.
		if ( 0 === ( $result['total_count'] ?? null ) && array_key_exists( 'items', $result ) && null === $result['items'] ) {
			$result['items'] = array();
		}
		if ( ! isset( $result['items'], $result['total_count'] ) || ! is_array( $result['items'] ) || ! is_int( $result['total_count'] ) || $result['total_count'] < count( $result['items'] ) || count( $result['items'] ) > $args['searchCriteria[pageSize]'] ) {
			return $this->catalog_error();
		}
		$previous = $descending ? PHP_INT_MAX : (int) $after;
		foreach ( $result['items'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'], $item['sku'], $item['type_id'] ) || ! is_int( $item['id'] ) || $item['id'] <= $after || ( $upper && $item['id'] > $upper ) || ( $descending ? $item['id'] >= $previous : $item['id'] <= $previous ) || ! is_string( $item['sku'] ) || '' === $item['sku'] || strlen( $item['sku'] ) > 191 || ! is_string( $item['type_id'] ) || '' === $item['type_id'] ) {
				return $this->catalog_error();
			}
			$previous = $item['id'];
		}
		if ( empty( $result['items'] ) && $result['total_count'] > 0 ) {
			return $this->catalog_error();
		}
		return $result;
	}

	/** @var array|null Complete configurable linkage index for this client/store. */
	private $configurable_index = null;

	/**
	 * Resolve every configurable parent without relying on a nonstandard parent endpoint.
	 *
	 * Magento exposes child IDs on configurable catalogue extension attributes.
	 * Fail closed unless the complete bounded catalogue has been inspected.
	 *
	 * @param int $remote_id Child Magento identity.
	 * @return array|\WP_Error
	 */
	public function configurable_parents( $remote_id ) {
		$error = new \WP_Error( 'wkmc_configurable_catalog', __( 'Magento configurable parent discovery is incomplete or invalid. Verify configurable link metadata and a catalogue of at most 1,000 configurable products before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		if ( ! is_int( $remote_id ) || $remote_id < 1 ) {
			return $error;
		}
		if ( null !== $this->configurable_index ) {
			return $this->configurable_index[ $remote_id ] ?? array();
		}
		$index = array();
		$total = null;
		$seen = 0;
		$previous = 0;
		for ( $page = 1; $page <= 20; ++$page ) {
			$result = $this->request( 'GET', '/V1/products', array(
				'searchCriteria[pageSize]' => 50,
				'searchCriteria[currentPage]' => $page,
				'searchCriteria[sortOrders][0][field]' => 'entity_id',
				'searchCriteria[sortOrders][0][direction]' => 'ASC',
				'searchCriteria[filter_groups][0][filters][0][field]' => 'type_id',
				'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
				'searchCriteria[filter_groups][0][filters][0][value]' => 'configurable',
				'fields' => 'items[id,sku,type_id,extension_attributes[configurable_product_links]],total_count',
			) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! isset( $result['items'], $result['total_count'] ) || ! is_array( $result['items'] ) || ! is_int( $result['total_count'] ) || $result['total_count'] < 0 || $result['total_count'] > 1000 || ( null !== $total && $total !== $result['total_count'] ) ) {
				return $error;
			}
			$total = $result['total_count'];
			if ( count( $result['items'] ) !== min( 50, $total - $seen ) ) {
				return $error;
			}
			foreach ( $result['items'] as $parent ) {
				if ( ! is_array( $parent ) || ! isset( $parent['id'], $parent['sku'], $parent['extension_attributes']['configurable_product_links'] ) || ! is_int( $parent['id'] ) || $parent['id'] <= $previous || ! is_string( $parent['sku'] ) || '' === $parent['sku'] || strlen( $parent['sku'] ) > 191 || 'configurable' !== ( $parent['type_id'] ?? '' ) || ! is_array( $parent['extension_attributes']['configurable_product_links'] ) ) {
					return $error;
				}
				$previous = $parent['id'];
				$children = array();
				foreach ( $parent['extension_attributes']['configurable_product_links'] as $child_id ) {
					if ( ! is_int( $child_id ) || $child_id < 1 || $child_id === $parent['id'] || isset( $children[ $child_id ] ) ) {
						return $error;
					}
					$children[ $child_id ] = true;
					$index[ $child_id ][] = array( 'id' => $parent['id'], 'sku' => $parent['sku'] );
				}
				++$seen;
			}
			if ( $seen === $total ) {
				$this->configurable_index = $index;
				return $index[ $remote_id ] ?? array();
			}
		}
		return $error;
	}

	/**
	 * Resolve a Magento numeric ID, then fetch and verify the full product.
	 *
	 * @param int $id Magento product ID, never a WooCommerce ID.
	 * @return array|\WP_Error
	 */
	public function product_by_id( $id ) {
		if ( $id < 1 ) {
			return $this->catalog_error();
		}
		$result = $this->product_page( $id - 1, $id, 1 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 0 === $result['total_count'] && array() === $result['items'] ) {
			return new \WP_Error( 'wkmc_product_id_missing', __( 'No Magento product was found with this ID.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 404 ) );
		}
		if ( 1 !== $result['total_count'] || 1 !== count( $result['items'] ) || ( $result['items'][0]['id'] ?? null ) !== (int) $id ) {
			return $this->catalog_error();
		}
		$product = $this->product( $result['items'][0]['sku'] );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		return ( $product['id'] ?? null ) === (int) $id ? $product : $this->catalog_error();
	}

	/** Return a safe error for incomplete or non-progressing discovery pages. */
	private function catalog_error() {
		return new \WP_Error( 'wkmc_invalid_catalog', __( 'Magento returned an invalid product list or identity. No products from this page were queued.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
	}

	/**
	 * Read configuration for the explicit store view.
	 *
	 * @return array|\WP_Error
	 */
	public function store_config() {
		$configs = $this->request( 'GET', '/V1/store/storeConfigs' );
		if ( is_wp_error( $configs ) ) {
			return $configs;
		}
		// All Store Views has no storefront currency, timezone or media base URL.
		$code = in_array( $this->product_scope, array( '', 'all' ), true ) ? $this->account['store_code'] : $this->product_scope;
		foreach ( $configs as $config ) {
			if ( is_array( $config ) && ( $config['code'] ?? '' ) === $code ) {
				return $config;
			}
		}
		return new \WP_Error( 'wkmc_store_config_missing', __( 'Magento did not return configuration for this store view.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
	}

	/**
	 * Verify the requested store view and catalog-read access, without writes.
	 *
	 * @return true|\WP_Error
	 */
	public function verify() {
		$views = $this->request( 'GET', '/V1/store/storeViews' );
		if ( is_wp_error( $views ) ) {
			return $views;
		}
		$found = false;
		foreach ( $views as $view ) {
			if ( is_array( $view ) && ( $view['code'] ?? '' ) === $this->account['store_code'] && ! empty( $view['is_active'] ) ) {
				$found = true;
			}
		}
		if ( ! $found ) {
			return new \WP_Error( 'wkmc_store_not_found', __( 'The specified store-view code was not found or is inactive.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$products = $this->request(
			'GET',
			'/V1/products',
			array(
				'searchCriteria[pageSize]'    => 1,
				'searchCriteria[currentPage]' => 1,
				'fields'                      => 'items[sku],total_count',
			)
		);
		if ( is_wp_error( $products ) ) {
			return $products;
		}
		if ( ! isset( $products['items'], $products['total_count'] ) || ! is_array( $products['items'] ) || ! is_int( $products['total_count'] ) || $products['total_count'] < 0 ) {
			return new \WP_Error( 'wkmc_invalid_catalog', __( 'Magento did not return the expected catalog response.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 502 ) );
		}
		return true;
	}
}
