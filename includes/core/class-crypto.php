<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Core;

defined( 'ABSPATH' ) || exit;

/** Authenticated, site-specific credential encryption. */
final class Crypto {
	/**
	 * Derive a site-specific key; changing auth salts requires reconnection.
	 *
	 * @return string
	 */
	private function key() {
		return hash( 'sha256', 'wkmc:credentials:v1:' . get_current_blog_id() . ':' . wp_salt( 'auth' ), true );
	}

	/**
	 * Encrypt without a plaintext fallback.
	 *
	 * @param string $plaintext Secret value.
	 * @return string|\WP_Error
	 */
	public function encrypt( $plaintext ) {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return new \WP_Error( 'wkmc_crypto_unavailable', __( 'Credential storage requires the PHP Sodium extension.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
		}
		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes authenticated ciphertext, not executable content.
			return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, $this->key() ) );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'wkmc_crypto_failed', __( 'Credentials could not be encrypted. Nothing was saved.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
		}
	}

	/**
	 * Decrypt a versioned secret envelope.
	 *
	 * @param string $envelope Stored ciphertext.
	 * @return string|\WP_Error
	 */
	public function decrypt( $envelope ) {
		if ( function_exists( 'sodium_crypto_secretbox_open' ) && 0 === strpos( $envelope, 'v1:' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the encrypted credential envelope.
			$bytes = base64_decode( substr( $envelope, 3 ), true );
			if ( false !== $bytes && strlen( $bytes ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
				try {
					$value = sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );
					if ( false !== $value ) {
						return $value;
					}
				} catch ( \Throwable $error ) {
					// Fall through to a safe error without exposing corrupted bytes.
					$value = false;
				}
			}
		}
		return new \WP_Error( 'wkmc_credentials_unreadable', __( 'Saved credentials cannot be read. Re-enter all four credentials and save again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
	}
}
