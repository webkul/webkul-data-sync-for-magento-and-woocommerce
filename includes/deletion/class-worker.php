<?php
/** One confirmed identity group per Action Scheduler action. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Deletion;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Core\Listing_Cache;
use Webkul\MagentoConnector\Core\Operation_Lock;

defined( 'ABSPATH' ) || exit;

final class Worker {
	const HOOK = 'wkmc_deletion_step';

	public static function register() {
		add_action( 'rest_api_init', array( new Controller(), 'register_routes' ) );
		add_filter( 'wkmc_product_sync_allowed', array( Store::class, 'product_allowed' ), 99, 4 );
		add_action( self::HOOK, array( self::class, 'step' ) );
		add_action( 'init', array( self::class, 'watch' ), 20 );
	}

	public static function queued() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dispatch must observe newly queued and stopped runs immediately.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status='queued' ORDER BY id LIMIT 1", Store::runs() ), ARRAY_A );
	}

	private static function next_item( $run_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Recheck pending work under the lock before and after each operation.
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE run_id=%d AND status='pending' ORDER BY local_id LIMIT 1", Store::items(), $run_id ),
			ARRAY_A
		);
	}

	/** Restart after deactivation or a crashed PHP worker. */
	public static function watch() {
		if ( get_option( 'wkmc_delete_schema' ) && function_exists( 'as_has_scheduled_action' ) && self::queued() && ! as_has_scheduled_action( self::HOOK, array(), 'wkmc-delete' ) ) {
			self::schedule();
		}
	}

	public static function schedule( $delay = 0 ) {
		$id = $delay ? as_schedule_single_action( time() + $delay, self::HOOK, array(), 'wkmc-delete' ) : as_enqueue_async_action( self::HOOK, array(), 'wkmc-delete' );
		if ( ! $id ) { throw new \RuntimeException(); }
	}

	public static function step() {
		global $wpdb;
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) { self::schedule( 10 ); return; }
		$previous = get_current_user_id();
		try {
			$run = self::queued();
			if ( ! $run ) { return; }
			wp_set_current_user( (int) $run['owner_id'] );
			$account = ( new Account_Repository() )->get();
			if ( ! Controller::matches( $run, $account ) || ! Links::permitted( $run['entity'] ) ) {
				Store::status( $run['id'], 'stopped' );
			} else {
				$item = self::next_item( $run['id'] );
				if ( $wpdb->last_error ) { throw new \RuntimeException(); }
				if ( $item ) {
					try {
						self::execute( $run, $item, $account, $guard );
						Store::save( $item, array( 'status' => 'done', 'message' => '', 'stage' => 'complete' ) );
					} catch ( \Throwable $error ) {
						if ( ! $guard->owned() ) { throw $error; }
						$message = $error instanceof \DomainException ? Store::issue_message( $error ) : __( 'Operation interrupted. Check both stores before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' );
						if ( 'both' === $run['target'] && in_array( $item['stage'], array( 'remote_done', 'changing', 'unlinking' ), true ) ) {
							$message = __( 'Magento deletion succeeded. Review the local step.', 'webkul-data-sync-for-magento-and-woocommerce' ) . ' ' . $message;
						}
						Store::save( $item, array( 'status' => 'failed', 'message' => mb_substr( $message, 0, 500 ) ) );
					}
					Listing_Cache::invalidate( 'pages' === $run['entity'] ? 'cms' : $run['entity'] );
				}
				if ( ! self::next_item( $run['id'] ) && ! $wpdb->last_error ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Choose the final state from the failures actually persisted.
					$failed = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE run_id=%d AND status='failed' LIMIT 1", Store::items(), $run['id'] ) );
					Store::status( $run['id'], $failed ? 'review' : 'completed' );
				}
			}
			if ( self::queued() ) { self::schedule(); }
		} finally {
			wp_set_current_user( $previous );
			$guard->release();
		}
	}

	private static function checkpoint( &$item, $guard, $stage ) {
		if ( ! $guard->owned() ) { throw new \RuntimeException(); }
		Store::save( $item, array( 'stage' => $stage ) );
		$item['stage'] = $stage;
	}

	private static function execute( $run, &$item, $account, $guard ) {
		$root = (int) $item['root_id'];
		if ( in_array( $item['stage'], array( 'sending', 'changing', 'unlinking' ), true ) ) {
			throw new \DomainException( esc_html__( 'An earlier write is unconfirmed. Inspect both stores before explicitly retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$plan = Links::inspect( $run, $item, $account );
		$remote = in_array( $run['target'], array( 'remote', 'both', 'cancel' ), true );
		if ( $remote && 'remote_done' !== $item['stage'] ) {
			self::remote( $run, $item, $account, $guard, $plan['members'][ $root ]['key'] );
		}
		// A cancellation retains the order link and does not propagate to WooCommerce.
		if ( 'cancel' === $run['target'] ) { return; }
		if ( Links::local( $run ) ) {
			if ( $remote ) { Links::inspect( $run, $item, $account ); }
			self::checkpoint( $item, $guard, 'changing' );
			self::remove_local( $run, $root, $plan['members'] );
		}
		self::checkpoint( $item, $guard, 'unlinking' );
		Links::unlink( $run, $account, $plan['members'] );
	}

	private static function remove_local( $run, $root, $members ) {
		$force = (bool) $run['permanent'];
		if ( 'customers' === $run['entity'] ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			$ok = $force && wp_delete_user( $root, get_current_user_id() ) && ! get_userdata( $root );
		} elseif ( 'orders' === $run['entity'] ) {
			$order = wc_get_order( $root );
			$order->delete( $force );
			$current = wc_get_order( $root );
			$ok = $force ? ! $current : ( $current && 'trash' === $current->get_status() );
		} else {
			$ok = $force ? wp_delete_post( $root, true ) : wp_trash_post( $root );
			foreach ( array_keys( $members ) as $id ) {
				$ok = $ok && ( $force ? ! get_post( $id ) : 'trash' === get_post_status( $id ) );
			}
		}
		if ( ! $ok ) { throw new \DomainException( esc_html__( 'Local deletion was not confirmed. Inspect the record before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
	}

	private static function read( $client, $path, $args = array() ) {
		$data = $client->request( 'GET', $path, $args );
		if ( is_wp_error( $data ) ) { throw new \DomainException( esc_html( $data->get_error_message() ) ); }
		return $data;
	}

	private static function remote( $run, &$item, $account, $guard, $key ) {
		$client = \Webkul\MagentoConnector\Api\Client::from_account( $account );
		if ( is_wp_error( $client ) ) { throw new \DomainException( esc_html( $client->get_error_message() ) ); }
		$entity = $run['entity'];
		$id = (int) $item['remote_id'];
		$path = '/V1/' . $entity . '/' . $id;
		$method = 'DELETE';
		$valid = false;
		if ( 'products' === $entity ) {
			if ( in_array( $key, array( '.', '..' ), true ) || preg_match( '~[/\\\\%]~', $key ) ) {
				throw new \DomainException( esc_html__( 'This SKU cannot be safely addressed for deletion.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$path = '/V1/products/' . rawurlencode( $key );
			$data = self::read( $client, $path );
			$valid = (int) ( $data['id'] ?? 0 ) === $id && ( $data['sku'] ?? null ) === $key;
		} else {
			$store = null;
			foreach ( self::read( $client, '/V1/store/storeConfigs' ) as $view ) {
				if ( ( $view['code'] ?? '' ) === $account['store_code'] ) { $store = $view; }
			}
			if ( empty( $store['id'] ) || empty( $store['website_id'] ) ) { throw new \DomainException( esc_html__( 'Cannot verify the Magento store view.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$data = self::read( $client, $path );
			if ( 'orders' === $entity && 'cancel' === $run['target'] ) {
				$valid = (int) ( $data['entity_id'] ?? 0 ) === $id && (int) ( $data['store_id'] ?? 0 ) === (int) $store['id'] && 'new' === ( $data['state'] ?? '' ) && 'pending' === ( $data['status'] ?? '' ) && empty( (float) ( $data['total_paid'] ?? 0 ) );
				$method = 'POST';
				$path .= '/cancel';
			} elseif ( 'customers' === $entity ) {
				$valid = (int) ( $data['id'] ?? 0 ) === $id && (int) ( $data['website_id'] ?? 0 ) === (int) $store['website_id'] && 0 === strcasecmp( $key, $data['email'] ?? '' );
				$history = self::read( $client, '/V1/orders', array( 'searchCriteria[filter_groups][0][filters][0][field]' => 'customer_id', 'searchCriteria[filter_groups][0][filters][0][value]' => $id, 'searchCriteria[pageSize]' => 1 ) );
				$valid = $valid && 0 === ( $history['total_count'] ?? null ) && array() === ( $history['items'] ?? null );
			} elseif ( 'coupons' === $entity && ! empty( $data['rule_id'] ) ) {
				$rule = self::read( $client, '/V1/salesRules/' . (int) $data['rule_id'] );
				$valid = (int) ( $data['coupon_id'] ?? 0 ) === $id && 0 === strcasecmp( $key, $data['code'] ?? '' ) && (int) ( $rule['rule_id'] ?? 0 ) === (int) $data['rule_id'] && in_array( (int) $store['website_id'], array_map( 'intval', $rule['website_ids'] ?? array() ), true );
			}
		}
		if ( ! $valid ) { throw new \DomainException( esc_html__( 'Magento identity, store, order history or cancellation eligibility could not be verified.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		Links::inspect( $run, $item, $account );
		self::checkpoint( $item, $guard, 'sending' );
		$response = $client->request( $method, $path, array(), $guard );
		if ( true !== $response ) {
			throw new \DomainException( esc_html__( 'Magento did not confirm the operation. Verify its current state before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		self::checkpoint( $item, $guard, 'remote_done' );
	}
}
