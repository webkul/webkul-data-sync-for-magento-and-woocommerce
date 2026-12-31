<?php
/**
 * CMS-specific work performed by the shared persistent import queue.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Crypto;
use Webkul\MagentoConnector\Core\Operation_Lock;

/** CMS imports have their own permission and connection scope, independent of product mappings. */
final class CMS_Job {
	const MODIFIED_SINCE = true;

	public static function validate( array $input ) {
		$mode = $input['mode'] ?? '';
		if ( ! in_array( $mode, array( 'all', 'selected', 'update' ), true ) ) {
			return self::error( 'input', __( 'Choose Import All or select CMS pages to import.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( 'all' !== $mode ) {
			$ids = $input['ids'] ?? array();
			if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 100 || count( array_unique( $ids, SORT_REGULAR ) ) !== count( $ids ) ) {
				return self::error( 'input', __( 'Select between 1 and 100 distinct Magento CMS pages.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					return self::error( 'input', __( 'CMS page IDs must be positive integers.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			}
			if ( 'update' === $mode && ( 1 !== count( $ids ) || ! is_int( $input['page_id'] ?? null ) || $input['page_id'] < 1 ) ) {
				return self::error( 'input', __( 'Choose one linked WordPress page to update.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		return true;
	}

	public static function context( array $input, $connection_id = null, $store_code = null ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_pages' ) ) {
			return self::error( 'permission', __( 'The initiating user no longer has permission to import WordPress pages.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		$account = ( new Account_Repository() )->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return self::error( 'connection', __( 'Verify the Magento connection before importing CMS pages.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ( $input['connection_revision'] ?? '' ) !== $account['revision'] || ( null !== $connection_id && $connection_id !== $account['id'] ) || ( null !== $store_code && $store_code !== $account['store_code'] ) ) {
			return self::error( 'stale', __( 'The Magento connection changed. Reload CMS pages and start a new import.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		return array( 'account' => $account, 'config' => array() );
	}

	/** Create the read client without exposing credentials to job state or REST responses. */
	public static function client( array $account ) {
		$secret = ( new Crypto() )->decrypt( $account['encrypted_credentials'] );
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		$values = json_decode( $secret, true );
		if ( ! is_array( $values ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $values ) ) ) {
			return self::error( 'credentials', __( 'Re-enter the Magento integration credentials in Account.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		return new Client( $account, $values );
	}

	private static function account( array $run ) {
		return array( 'id' => $run['connection_id'], 'store_code' => $run['scope_key'] );
	}

	/** Discover one page of identities, or seed explicitly selected IDs without remote writes. */
	public static function discover( Import_Job_Repository $repository, array $run, Client $client ) {
		$cursor = $run['cursor'];
		if ( 'all' !== $run['snapshot']['mode'] ) {
			foreach ( $run['snapshot']['ids'] as $id ) {
				$repository->add_item( $run['id'], array( 'id' => $id, 'sku' => '', 'name' => sprintf( /* translators: %d: Magento CMS page ID. */ __( 'CMS page #%d', 'webkul-data-sync-for-magento-and-woocommerce' ), $id ), 'type_id' => 'page' ) );
			}
			$cursor['discovery_done'] = true;
			$repository->save( $run['id'], array( 'cursor' => $cursor, 'total' => count( $run['snapshot']['ids'] ) ) );
			return true;
		}
		$catalog = new CMS_Catalog( $client, self::account( $run ) );
		$since = (int) ( $run['snapshot']['modified_since'] ?? 0 );
		if ( null === $cursor['upper_id'] ) {
			$last = $catalog->batch( 1, 0, 0, true, '', $since );
			if ( is_wp_error( $last ) ) {
				return $last;
			}
			$cursor['upper_id'] = empty( $last['items'] ) ? 0 : $last['items'][0]['id'];
			$cursor['discovery_done'] = 0 === $cursor['upper_id'];
			$repository->save( $run['id'], array( 'cursor' => $cursor, 'total' => 0 ) );
			return true;
		}
		$result = $catalog->batch( 50, $cursor['last_id'], $cursor['upper_id'], false, '', $since );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $result['items'] as $page ) {
			$repository->add_item( $run['id'], array( 'id' => $page['id'], 'sku' => mb_substr( $page['identifier'], 0, 191 ), 'name' => $page['title'], 'type_id' => 'page' ) );
			$cursor['last_id'] = $page['id'];
		}
		$cursor['discovery_done'] = count( $result['items'] ) < 50 || $cursor['last_id'] >= $cursor['upper_id'];
		$repository->save( $run['id'], array( 'cursor' => $cursor ) );
		return true;
	}

	/** Process exactly one page, preserving existing publication and slug on updates. */
	public static function process( Import_Job_Repository $repository, array $run, array $item, Client $client, array $context, Operation_Lock $guard ) {
		if ( 'processing' === $item['status'] ) {
			$repository->save_item( $item['id'], array( 'status' => 'failed', 'error_code' => 'interrupted', 'message' => __( 'The previous worker stopped before confirming this page. Review it and use Retry failed; saved ownership prevents duplicate pages.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
			return true;
		}
		$repository->save_item( $item['id'], array( 'status' => 'processing', 'attempts' => (int) $item['attempts'] + 1, 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		if ( \Webkul\MagentoConnector\Deletion\Store::blocked( $context['account'], 'pages', 0, $item['source_id'] ) ) {
			$repository->save_item( $item['id'], array( 'status' => 'skipped', 'outcome' => 'excluded', 'message' => __( 'Sync blocked by a deletion job. Check Manage sync blocks under Logs.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
			return true;
		}
		$raw = ( new CMS_Catalog( $client, $context['account'] ) )->page( (int) $item['source_id'] );
		$result = $raw;
		if ( ! is_wp_error( $raw ) ) {
			$repository->save_item( $item['id'], array( 'sku' => mb_substr( $raw['identifier'], 0, 191 ), 'name' => mb_substr( sanitize_text_field( $raw['title'] ), 0, 255 ) ) );
			$update_id = 'update' === $run['snapshot']['mode'] ? (int) $run['snapshot']['page_id'] : 0;
			$result = ( new CMS_Sync() )->import_page( $raw, $context['account'], $guard, $update_id );
		}
		if ( is_wp_error( $result ) ) {
			$repository->save_item( $item['id'], array( 'status' => 'failed', 'error_code' => substr( sanitize_key( $result->get_error_code() ), 0, 64 ), 'message' => sanitize_text_field( $result->get_error_message() ) ) );
			if ( in_array( $result->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429' ), true ) || 403 === ( $result->get_error_data()['status'] ?? 0 ) ) {
				return $result;
			}
			return true;
		}
		$message = 'created' === $result['outcome']
			? __( 'Created a WordPress draft.', 'webkul-data-sync-for-magento-and-woocommerce' )
			: __( 'Updated the linked WordPress page; its publication status was preserved.', 'webkul-data-sync-for-magento-and-woocommerce' );
		if ( ! empty( $result['warnings'] ) ) {
			$message .= ' ' . __( 'Review required:', 'webkul-data-sync-for-magento-and-woocommerce' ) . ' ' . implode( ' ', $result['warnings'] );
		}
		$repository->save_item( $item['id'], array( 'status' => 'done', 'outcome' => $result['outcome'], 'local_id' => $result['page_id'], 'error_code' => '', 'message' => sanitize_text_field( $message ) ) );
		return true;
	}

	private static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'wkmc_cms_' . $code, $message, array( 'status' => $status ) );
	}
}
