<?php
/**
 * Webkul Data Sync for Magento and WooCommerce connection services.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Accounts;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Crypto;
use Webkul\MagentoConnector\Core\Option_Lock;
use Webkul\MagentoConnector\Api\Client;

/** Single-store repository with revision checks and serialized mutations. */
final class Account_Repository {
	/** Option name. */
	const OPTION = 'wkmc_connection';
	/** Mutation lock. */
	const LOCK = 'wkmc_connection_lock';

	/** Storage keys are captured per instance, never written into global options. */
	private $storage;
	public function __construct() {
		$this->storage = \Webkul\MagentoConnector\Core\Connection_Context::storage();
	}

	/**
	 * Active mutation lease.
	 *
	 * @var Option_Lock
	 */
	private $lock;

	/**
	 * Expected record for atomic compare-and-swap writes.
	 *
	 * @var array|null
	 */
	private $snapshot;

	/**
	 * Server-only metadata; never return directly through REST.
	 *
	 * @return array
	 */
	public function get() {
		$value = Option_Lock::read( $this->storage['account'] );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Expose only a fixed list of safe connection properties.
	 *
	 * @return array
	 */
	public function get_public() {
		$value  = $this->get();
		$masked = array();
		if ( ! empty( $value['encrypted_credentials'] ) ) {
			$plaintext = ( new Crypto() )->decrypt( $value['encrypted_credentials'] );
			$secrets   = is_wp_error( $plaintext ) ? array() : json_decode( $plaintext, true );
			foreach ( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ) as $key ) {
				$secret         = is_array( $secrets ) ? ( $secrets[ $key ] ?? '' ) : '';
				$masked[ $key ] = is_string( $secret ) && strlen( $secret ) > 8 ? substr( $secret, 0, 4 ) . str_repeat( '*', 24 ) : str_repeat( '*', 24 );
			}
		}
		return array(
			'id'              => $value['id'] ?? '',
			'revision'        => $value['revision'] ?? '',
			'base_url'        => $value['base_url'] ?? '',
			'store_code'      => $value['store_code'] ?? 'default',
			'auth_type'       => 'oauth1',
			'status'          => $value['status'] ?? 'not_connected',
			'has_credentials' => ! empty( $value['encrypted_credentials'] ),
			'masked_credentials' => $masked,
			'verified_at'     => $value['verified_at'] ?? '',
		);
	}

	/**
	 * Persist connection metadata without autoloading secrets.
	 *
	 * @param array $value Connection record.
	 * @return array|\WP_Error
	 */
	private function persist( array $value ) {
		$value['revision'] = wp_generate_uuid4();
		if ( ! $this->lock->write( $this->storage['account'], $this->snapshot, $value ) ) {
			return new \WP_Error( 'wkmc_save_failed', __( 'The connection could not be saved. Please try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
		}
		$this->snapshot = $value;
		return $this->get_public();
	}

	/**
	 * Guard a bounded mutation with a 120-second lease and optimistic revision.
	 *
	 * @param string   $revision Client's last loaded revision.
	 * @param callable $callback Mutation callback.
	 * @return array|\WP_Error
	 */
	private function mutate( $revision, $callback ) {
		$guard = new \Webkul\MagentoConnector\Core\Operation_Lock();
		if ( ! $guard->acquire() ) {
			return new \WP_Error( 'wkmc_operation_busy', __( 'Another import or connection operation is running. Please retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		$this->lock = new Option_Lock( $this->storage['lock'] );
		if ( ! $this->lock->acquire() ) {
			$guard->release();
			return new \WP_Error( 'wkmc_connection_busy', __( 'Another connection operation is running. Please wait and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			$this->snapshot = Option_Lock::read( $this->storage['account'] );
			$current        = is_array( $this->snapshot ) ? $this->snapshot : array();
			if ( ! is_string( $revision ) || ( $current['revision'] ?? '' ) !== $revision ) {
				return new \WP_Error( 'wkmc_stale_connection', __( 'The connection changed in another request. Reload it before trying again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
			}
			return $callback( $current );
		} finally {
			$this->lock->release();
			$guard->release();
		}
	}

	/**
	 * Save an unverified draft or replace a complete set of credentials.
	 *
	 * @param array $input Explicit connection fields.
	 * @return array|\WP_Error
	 */
	public function save( array $input ) {
		return $this->mutate(
			$input['revision'] ?? null,
			function ( $current ) use ( $input ) {
				$url   = Client::normalize_url( $input['base_url'] ?? '' );
				$store = $input['store_code'] ?? '';
				if ( is_wp_error( $url ) ) {
					return $url;
				}
				if ( ! is_string( $store ) || ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,31}$/D', $store ) || in_array( $store, array( 'all', 'admin' ), true ) ) {
					return new \WP_Error( 'wkmc_invalid_store', __( 'Enter an explicit store-view code of up to 32 letters, digits or underscores, starting with a letter. The all and admin scopes are not supported.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
				}
				if ( $current && ( $url !== $current['base_url'] || $store !== $current['store_code'] ) ) {
					return new \WP_Error( 'wkmc_store_replacement', __( 'Disconnect the current store before changing its URL or store-view code.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
				}
				$encrypted = $current['encrypted_credentials'] ?? '';
				if ( isset( $input['credentials'] ) ) {
					$credentials = $input['credentials'];
					$keys        = array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' );
					if ( ! is_array( $credentials ) || count( $credentials ) !== count( $keys ) ) {
						return new \WP_Error( 'wkmc_invalid_credentials', __( 'Provide all four integration credentials together.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
					}
					foreach ( $keys as $key ) {
						if ( ! isset( $credentials[ $key ] ) || ! is_string( $credentials[ $key ] ) || ! preg_match( '/^[\x21-\x7E]{1,512}$/D', $credentials[ $key ] ) ) {
							return new \WP_Error( 'wkmc_invalid_credentials', __( 'Each integration credential must be present, at most 512 characters, and contain no whitespace or control characters.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
						}
					}
					$encrypted = ( new Crypto() )->encrypt( wp_json_encode( $credentials ) );
					if ( is_wp_error( $encrypted ) ) {
						return $encrypted;
					}
				}
				return $this->persist(
					array(
						'id'                    => $current['id'] ?? ( $this->storage['connection_id'] ?: wp_generate_uuid4() ),
						'base_url'              => $url,
						'store_code'            => $store,
						'auth_type'             => 'oauth1',
						'encrypted_credentials' => $encrypted,
						'status'                => 'not_connected',
						'verified_at'           => '',
					)
				);
			}
		);
	}

	/**
	 * Verify only saved credentials; clear any previous success before probing.
	 *
	 * @param string $revision Loaded revision.
	 * @return array|\WP_Error
	 */
	public function verify( $revision ) {
		return $this->mutate(
			$revision,
			function ( $current ) {
				if ( empty( $current['encrypted_credentials'] ) ) {
					return new \WP_Error( 'wkmc_missing_credentials', __( 'Save all four integration credentials before testing the connection.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
				}
				$current['status']      = 'not_connected';
				$current['verified_at'] = '';
				$saved                  = $this->persist( $current );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				$decrypted = ( new Crypto() )->decrypt( $current['encrypted_credentials'] );
				if ( is_wp_error( $decrypted ) ) {
					return $decrypted;
				}
				$credentials = json_decode( $decrypted, true );
				if ( ! is_array( $credentials ) || count( $credentials ) !== 4 ) {
					return new \WP_Error( 'wkmc_invalid_saved_credentials', __( 'Re-enter the integration credentials before testing.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
				}
				$result = ( new Client( $current, $credentials ) )->verify();
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$current['status']      = 'connected';
				$current['verified_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
				return $this->persist( $current );
			}
		);
	}

	/** Retain only a digest of the normalized endpoint and store view, never credentials. */
	private static function store_key( array $account ) {
		return hash( 'sha256', $account['base_url'] . '|' . $account['store_code'] );
	}

	/** Only a verified connection can recover imports from a known prior endpoint. */
	public static function matches_previous_store( array $account, $previous_id ) {
		return 'connected' === ( $account['status'] ?? '' )
			&& ! empty( $account['base_url'] ) && ! empty( $account['store_code'] )
			&& $account['id'] !== $previous_id && wp_is_uuid( $previous_id )
			&& self::store_key( $account ) === Option_Lock::read( 'wkmc_import_store_' . $previous_id );
	}

	/**
	 * Forget this connection, retaining previously imported business data.
	 *
	 * @param string $revision Loaded revision.
	 * @return array|\WP_Error
	 */
	public function disconnect( $revision ) {
		return $this->mutate(
			$revision,
			function ( $current ) {
				if ( 'connected' === ( $current['status'] ?? '' ) && ! empty( $current['base_url'] ) && ! empty( $current['store_code'] ) && ! empty( $current['id'] ) ) {
					// Keep the old connection ID isolated from new settings, jobs and credentials.
					$key = 'wkmc_import_store_' . $current['id'];
					$this->lock->write( $key, null, self::store_key( $current ) );
				}
				if ( null !== $this->snapshot && ! $this->lock->write( $this->storage['account'], $this->snapshot, null ) ) {
					return new \WP_Error( 'wkmc_disconnect_failed', __( 'The connection could not be removed. Please try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
				}
				$mapping = Option_Lock::read( $this->storage['mapping'] );
				// Retain only a generation marker, so an old offline tab cannot restore cleared mappings.
				$cleared = array(
					'revision'      => wp_generate_uuid4(),
					'connection_id' => '',
				);
				if ( ! $this->lock->write( $this->storage['mapping'], $mapping, $cleared ) ) {
					return new \WP_Error( 'wkmc_mapping_cleanup_failed', __( 'The connection was removed, but its mapping could not be cleared. Reload and retry disconnecting.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
				}
				return $this->get_public();
			}
		);
	}
}
