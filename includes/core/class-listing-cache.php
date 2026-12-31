<?php
/** Remote admin lists only. Workers and validation never read this cache. */
namespace Webkul\MagentoConnector\Core;

use Webkul\MagentoConnector\Accounts\Account_Repository;

defined( 'ABSPATH' ) || exit;

final class Listing_Cache {
	const OPTION = 'wkmc_listing_minutes';
	const DEFAULTS = array(
		'cms' => 5, 'categories' => 5, 'attributes' => 5, 'views' => 5, 'defaults' => 5,
		'orders' => 5, 'customers' => 5, 'coupons' => 5, 'advanced' => 5, 'inventory' => 5,
	);

	public static function settings( $request ) {
		$defaults = defined( 'WKMC_PRO_DIR' ) ? self::DEFAULTS : array_slice( self::DEFAULTS, 0, 5 );
		$minutes = get_option( self::OPTION, array() );
		if ( 'POST' === $request->get_method() ) {
			$input = $request['minutes'];
			if ( ! is_array( $input ) || array_diff_key( $input, $defaults ) || array_diff_key( $defaults, $input ) ) {
				return new \WP_Error( 'wkmc_listing_fields', __( 'Reload Performance and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
			}
			foreach ( $input as $value ) {
				if ( ! is_int( $value ) || $value < 0 || $value > 1440 ) {
					return new \WP_Error( 'wkmc_listing_duration', __( 'Enter whole minutes from 0 to 1440.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
				}
			}
			$changed = array_keys( array_diff_assoc( $input, $minutes + $defaults ) );
			$minutes = $input + $minutes;
			if ( $changed && ! update_option( self::OPTION, $minutes, false ) ) {
				return new \WP_Error( 'wkmc_listing_save', __( 'Could not save cache durations.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
			}
			foreach ( $changed as $group ) {
				self::invalidate( $group );
			}
		}
		return array( 'minutes' => array_intersect_key( $minutes, $defaults ) + $defaults );
	}

	public static function clear() {
		foreach ( array_keys( self::DEFAULTS ) as $group ) {
			self::invalidate( $group );
		}
		return array( 'cleared' => true );
	}

	/** Rotate first so concurrent readers cannot reuse old entries after a mutation. */
	public static function invalidate( $group ) {
		$name = 'wkmc_list_' . $group;
		$index = get_option( $name, array() );
		update_option( $name, array( 'generation' => wp_generate_uuid4(), 'keys' => array() ), false );
		foreach ( $index['keys'] ?? array() as $key ) {
			delete_transient( $key );
		}
	}

	public static function term_changed( $id, $tt_id, $taxonomy ) {
		if ( 'product_cat' === $taxonomy ) {
			self::invalidate( 'categories' );
		} elseif ( 0 === strpos( $taxonomy, 'pa_' ) ) {
			self::invalidate( 'attributes' );
		}
	}

	/** Wrap only authorized metadata endpoints. A browser copy needs a matching server token. */
	public static function endpoint( $group, $callback ) {
		return static function ( $request ) use ( $group, $callback ) {
			$account = ( new Account_Repository() )->get();
			$params = array( $request['magento_code'], $request['woocommerce_id'] );
			if ( 'advanced' === $group ) {
				$params[] = Option_Lock::read( Connection_Context::storage()['mapping'] )['revision'] ?? '';
			}
			$data = self::fetch( $group, $account, $params, $request['refresh'], static function () use ( $callback, $request ) {
				$result = call_user_func( $callback, $request );
				return is_wp_error( $result ) ? $result : $result->get_data();
			} );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! empty( $data['cache']['token'] ) && $data['cache']['token'] === $request['listing_token'] ) {
				$data = array( 'unchanged' => true, 'cache' => $data['cache'] );
			}
			return new \WP_REST_Response( $data, 200, array( 'Cache-Control' => 'no-store, private' ) );
		};
	}

	public static function fetch( $group, $account, $params, $refresh, $load ) {
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) || empty( $account['revision'] ) ) {
			return $load();
		}
		$minutes = get_option( self::OPTION, array() ) + self::DEFAULTS;
		$ttl = $minutes[ $group ] * MINUTE_IN_SECONDS;
		$name = 'wkmc_list_' . $group;
		$index = get_option( $name, array() );
		$generation = $index['generation'] ?? '';
		$scope = array( get_current_blog_id(), get_current_user_id(), wp_get_current_user()->allcaps, get_user_locale(),
			$account['id'], $account['base_url'], $account['store_code'], $account['revision'], $group, $generation, $ttl, $params );
		$key = 'wkmc_l_' . hash( 'sha256', wp_json_encode( $scope ) );
		$crypto = new Crypto();
		$stored = $ttl ? get_transient( $key ) : false;
		$plain = is_string( $stored ) ? $crypto->decrypt( $stored ) : null;
		$old = is_string( $plain ) ? json_decode( $plain, true ) : null;
		if ( $old && ! $refresh && $old['cache']['expires'] > time() ) {
			return $old;
		}
		$data = $load();
		if ( ( ( new Account_Repository() )->get()['revision'] ?? '' ) !== $account['revision'] ) {
			return new \WP_Error( 'wkmc_listing_changed', __( 'The connection changed. Reload this screen.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $data ) ) {
			// Both clients wrap Magento 401/403 in HTTP 502. Check the original code.
			if ( $old && preg_match( '/^wkmc_(transport_error|http_(408|429|5\d\d))$/D', $data->get_error_code() ) && $old['cache']['expires'] + 900 > time() ) {
				$old['cache']['stale'] = true;
				return $old;
			}
			delete_transient( $key );
			return $data;
		}
		$now = time();
		$data['cache'] = array( 'updated' => $now, 'expires' => $now + $ttl, 'stale' => false );
		if ( ! $ttl ) {
			return $data;
		}
		$data['cache']['token'] = wp_generate_uuid4();
		$json = wp_json_encode( $data );
		$cipher = $json && strlen( $json ) <= 524288 ? $crypto->encrypt( $json ) : null;
		if ( ! is_string( $cipher ) ) {
			delete_transient( $key );
			return $data;
		}
		// Bound the number of distinct pages/searches. Serialize only the short index write.
		$lock = new Option_Lock( $name . '_lock' );
		if ( $lock->acquire() ) {
			try {
				$expected = Option_Lock::read( $name );
				$index = $expected ?: array( 'generation' => '', 'keys' => array() );
				if ( $index['generation'] === $generation ) {
					$keys = array_diff( $index['keys'], array( $key ) );
					if ( count( $keys ) >= 64 ) {
						delete_transient( array_shift( $keys ) );
					}
					$keys[] = $key;
					$index['keys'] = array_values( $keys );
					// A concurrent clear or sync must win over this in-flight request.
					if ( $index === $expected || $lock->write( $name, $expected, $index ) ) {
						set_transient( $key, $cipher, $ttl + 900 );
					}
				}
			} finally {
				$lock->release();
			}
		}
		return $data;
	}
}
