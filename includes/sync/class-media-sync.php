<?php
/** Product-bound image work and authorized recovery. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;

final class Media_Sync {
	public static function prepare( $direction, $product, array $raw, array $account, array $config, Operation_Lock $guard, $resume_group = false ) {

		$eligibility = Product_Sync_Policy::check( $account, $direction, array( 'local_id' => $product->get_id(), 'remote_id' => (int) ( $raw['id'] ?? 0 ) ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		$policy = $config['images'][ $direction ] ?? Media_Policy::defaults();
		$repo = new Media_Repository( $guard );
		$existing = $repo->pending( $account, $direction, $product->get_sku() );
		if ( $existing ) {
			$manifest = 'import' === $direction ? Media_Manifest::import( $raw['media_gallery_entries'] ?? array(), $policy, $product->is_type( 'variation' ) ) : Media_Manifest::export( $product, $policy );
			$settings = ( new Settings() )->get();
			if ( $resume_group && ! Media_Repository::unresolved( $existing ) && ! empty( $existing['data']['confirmed'] ) && $existing['connection_id'] === $account['id'] && (int) $existing['local_id'] === $product->get_id() && (int) $existing['remote_id'] === (int) ( $raw['id'] ?? 0 ) && $existing['data']['policy'] === $policy && $existing['data']['connection_revision'] === $account['revision'] && $existing['data']['mapping_revision'] === $settings['revision'] && ! is_wp_error( $manifest ) && $existing['data']['manifest'] === $manifest ) { return $existing; }
			return Media_Policy::error( 'active', __( 'Resolve, retry or cancel the existing image operation before starting another product operation.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ! $policy['enabled'] || ( $product->is_type( 'variation' ) && ! $policy['variations'] ) ) { return null; }
		if ( 'import' === $direction && ! current_user_can( 'upload_files' ) ) { return Media_Policy::error( 'permission', __( 'Image imports require permission to upload files.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$settings = ( new Settings() )->get(); $repo = new Media_Repository( $guard );
		$job = $repo->prepare( $account, $direction, $product->get_sku(), (int) ( $raw['id'] ?? 0 ), $product->get_id(), $config, $settings['revision'] );
		if ( is_wp_error( $job ) ) { return $job; }
		$manifest = 'import' === $direction ? Media_Manifest::import( $raw['media_gallery_entries'] ?? array(), $policy, $product->is_type( 'variation' ) ) : Media_Manifest::export( $product, $policy );
		$job['data']['variation'] = $product->is_type( 'variation' );
		$job['data']['group_id'] = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$job['data']['initial_assignments'] = array( 'featured' => (int) $product->get_image_id( 'edit' ), 'gallery' => array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) );
		if ( is_wp_error( $manifest ) ) { $job['data']['manifest_error'] = $manifest->get_error_message(); $manifest = array(); }
		$job['data']['manifest'] = $manifest;
		$job['data']['items'] = array_map( static function ( $row ) { return array( 'source' => $row, 'state' => 'queued' ); }, $manifest );
		$job['data']['stage'] = 'transfer';
		$job = $repo->save( $job, array( 'data' => $job['data'] ) );
		$product->update_meta_data( '_wkmc_media_pending_' . $direction, array( 'id' => (int) $job['id'], 'token' => $job['data']['token'] ) );
		return $job;
	}

	/** Activate only after both product and object-map persistence succeeded. */
	public static function confirm( $product, array $account, $remote_id, $direction, Operation_Lock $guard ) {
		$pending = $product->get_meta( '_wkmc_media_pending_' . $direction, true );
		if ( ! is_array( $pending ) || empty( $pending['id'] ) ) { return null; }
		$repo = new Media_Repository( $guard ); $job = $repo->get( $pending['id'] );
		if ( ! $job || 'waiting_product' !== $job['status'] || $job['connection_id'] !== $account['id'] || $job['scope_key'] !== $account['store_code'] || $job['sku'] !== $product->get_sku() || $job['data']['token'] !== $pending['token'] ) { return $job ? self::view( $job ) : null; }
		$product->update_meta_data( '_wkmc_media_confirmation_' . $direction, $pending['token'] ); $product->save_meta_data();
		if ( get_post_meta( $product->get_id(), '_wkmc_media_confirmation_' . $direction, true ) !== $pending['token'] ) { return Media_Policy::error( 'confirmation', __( 'Product saved; image confirmation is pending recovery.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$job['data']['confirmed'] = true;
		if ( empty( $job['data']['group_id'] ) ) { $job['data']['group_id'] = $product->get_id(); }
		$job = $repo->save( $job, array( 'local_id' => $product->get_id(), 'remote_id' => $remote_id, 'status' => empty( $job['data']['manifest_error'] ) ? 'queued' : 'incomplete', 'message' => $job['data']['manifest_error'] ?? '', 'data' => $job['data'] ) );
		Media_Queue::schedule( $job['id'] ); return self::view( $job );
	}

	public static function source( array $job, $client ) {
		$product = wc_get_product( $job['local_id'] );
		if ( ! $product || $product->get_sku() !== $job['sku'] ) { return self::stale(); }
		$raw = $client->product( $job['sku'] ); if ( is_wp_error( $raw ) ) { return $raw; }
		if ( (int) ( $raw['id'] ?? 0 ) !== (int) $job['remote_id'] || ( $raw['sku'] ?? '' ) !== $job['sku'] ) { return self::stale(); }
		if ( 'import' === $job['direction'] ) {
			$entries = $client->request( 'GET', '/V1/products/' . rawurlencode( $job['sku'] ) . '/media' ); if ( is_wp_error( $entries ) ) { return $entries; }
			$manifest = Media_Manifest::import( $entries, $job['data']['policy'], $job['data']['variation'] );
		} else { $manifest = Media_Manifest::export( $product, $job['data']['policy'] ); }
		if ( is_wp_error( $manifest ) ) { return $manifest; }
		return Media_Manifest::signature( $manifest ) === Media_Manifest::signature( $job['data']['manifest'] ) ? $manifest : self::stale();
	}

	public static function file( array $job, array $row, $client ) {
		if ( 'export' === $job['direction'] ) { return Media_File::inspect( $row['file'] ); }
		$store = $client->store_config(); if ( is_wp_error( $store ) ) { return $store; }
		$url = Media_File::url( $store['secure_base_media_url'] ?? '', $row['file'] );
		return is_wp_error( $url ) ? $url : Media_File::download( $url );
	}
	public static function stale() { return Media_Policy::error( 'stale', __( 'The source images or product identity changed. Restart images under the current source and saved mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
	public static function fail( array $job, Media_Repository $repo, $error ) {
		$job['data']['error_code'] = $error->get_error_code();
		$paused = in_array( $error->get_error_code(), array( 'wkmc_product_excluded', 'wkmc_media_stale', 'wkmc_media_permission', 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429' ), true );
		$repo->save( $job, array( 'status' => Media_Repository::unresolved( $job ) ? 'uncertain' : ( $paused ? 'paused' : 'incomplete' ), 'message' => sanitize_text_field( $error->get_error_message() ), 'data' => $job['data'] ) );
		return $error;
	}

	public static function view( array $job ) {
		$done = 0; foreach ( $job['data']['items'] as $item ) { if ( in_array( $item['state'], array( 'staged', 'done' ), true ) ) { ++$done; } }
		$terminal = in_array( $job['status'], array( 'completed', 'cancelled' ), true ); $unresolved = Media_Repository::unresolved( $job );
		return array( 'id' => (int) $job['id'], 'product_id' => (int) $job['local_id'], 'group_id' => (int) ( $job['data']['group_id'] ?? 0 ), 'sku' => $job['sku'], 'direction' => $job['direction'], 'state' => $job['status'], 'completed' => $done, 'total' => count( $job['data']['items'] ), 'failed' => in_array( $job['status'], array( 'incomplete', 'uncertain', 'paused' ), true ) ? max( 1, count( $job['data']['items'] ) - $done ) : 0, 'conflicts' => (int) ( $job['data']['conflicts'] ?? 0 ), 'message' => $job['message'] ?: ( $terminal ? __( 'Images complete.', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Product saved; images pending.', 'webkul-data-sync-for-magento-and-woocommerce' ) ), 'can_retry' => in_array( $job['status'], array( 'incomplete', 'uncertain', 'paused' ), true ), 'can_restart' => ! $unresolved && ! in_array( $job['status'], array( 'queued', 'processing', 'reconciling', 'waiting_product' ), true ), 'can_cancel' => ! $terminal && ! $unresolved );
	}

	private static function context( array $job, $allow_stale = false ) {
		$account = ( new Account_Repository() )->get(); $settings = ( new Settings() )->get();
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) || ( $job['local_id'] && ! current_user_can( 'edit_post', (int) $job['local_id'] ) ) || ( 'import' === $job['direction'] && ! current_user_can( 'upload_files' ) ) ) { return Media_Policy::error( 'permission', __( 'The initiating user no longer has permission to transfer these images.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( ( $account['status'] ?? '' ) !== 'connected' || $job['connection_id'] !== ( $account['id'] ?? '' ) || $job['scope_key'] !== ( $account['store_code'] ?? '' ) || $job['data']['base_url'] !== ( $account['base_url'] ?? '' ) ) { return self::stale(); }
		if ( ! $allow_stale && ( $settings['revision'] !== $job['data']['mapping_revision'] || $account['revision'] !== $job['data']['connection_revision'] ) ) { return self::stale(); }

		$eligibility = Product_Sync_Policy::check( $account, $job['direction'], array( 'local_id' => (int) $job['local_id'], 'remote_id' => (int) $job['remote_id'] ) );
		if ( is_wp_error( $eligibility ) ) { return $eligibility; }
		$client = Client::from_account( $account );
		return is_wp_error( $client ) ? $client : array( $account, $settings, $client );
	}

	public static function run( $id ) {
		$scope_token = null;
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return; }
		$repo = new Media_Repository( $guard ); $previous = get_current_user_id(); $job = null;
		try {
			$job = $repo->get( $id );
			if ( ! $job || ! in_array( $job['status'], array( 'queued', 'processing', 'reconciling', 'waiting_product' ), true ) ) { return; }
			$scope_token = \Webkul\MagentoConnector\Core\Connection_Context::enter( $job['connection_id'] );
			if ( is_wp_error( $scope_token ) ) { self::fail( $job, $repo, $scope_token ); return; }
			wp_set_current_user( (int) $job['requested_by'] );
			$context = self::context( $job, Media_Repository::unresolved( $job ) );
			if ( is_wp_error( $context ) ) { self::fail( $job, $repo, $context ); return; }
			list( $account, $settings, $client ) = $context;
			// Reconcile interrupted work against its original store view, even after a mapping edit.
			$client = $client->for_product_scope( $job['data']['product_scope'] ?? '' );
			if ( is_wp_error( $client ) ) {
				self::fail( $job, $repo, $client );
				return;
			}
			$product = wc_get_product( $job['local_id'] ?: wc_get_product_id_by_sku( $job['sku'] ) );
			if ( ! $product || $product->get_sku() !== $job['sku'] || ! current_user_can( 'edit_post', $product->get_id() ) ) { self::fail( $job, $repo, self::stale() ); return; }
			$map = ( new Object_Map() )->for_local( $account, $product->get_id() );
			if ( is_wp_error( $map ) || ! $map || $map['sku'] !== $job['sku'] || ( $job['remote_id'] && (int) $map['remote_id'] !== (int) $job['remote_id'] ) ) { self::fail( $job, $repo, self::stale() ); return; }
			if ( 'waiting_product' === $job['status'] ) {
				$token = $product->get_meta( '_wkmc_media_confirmation_' . $job['direction'], true ); $pending = $product->get_meta( '_wkmc_media_pending_' . $job['direction'], true );
				if ( $job['data']['token'] !== $token && ! ( 'import' === $job['direction'] && ( $pending['token'] ?? '' ) === $job['data']['token'] ) ) { self::fail( $job, $repo, Media_Policy::error( 'confirmation', __( 'Product completion is unconfirmed. Recover the product operation before retrying images.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); return; }
				self::confirm( $product, $account, (int) $map['remote_id'], $job['direction'], $guard ); return;
			}
			if ( $product->get_meta( '_wkmc_import_identity', true ) !== $account['id'] . ':' . $account['store_code'] . ':' . $job['remote_id'] ) { self::fail( $job, $repo, self::stale() ); return; }
			if ( 'export' === $job['direction'] && Media_Repository::unresolved( $job ) ) {
				$remote = $client->product( $job['sku'] );
				if ( is_wp_error( $remote ) || (int) ( $remote['id'] ?? 0 ) !== (int) $job['remote_id'] ) { self::fail( $job, $repo, self::stale() ); return; }
			}
			if ( 'import' === $job['direction'] ) { Media_Import::step( $job, $repo, $client, $guard ); } else { Media_Export::step( $job, $repo, $client, $guard ); }
		} catch ( \Throwable $error ) {
			if ( $job && $guard->owned() ) { self::fail( $repo->get( $job['id'] ), $repo, Media_Policy::error( 'interrupted', __( 'Image processing was interrupted. Retry images to reconcile saved work.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
		} finally { \Webkul\MagentoConnector\Core\Connection_Context::leave( $scope_token ); wp_set_current_user( $previous ); $guard->release(); }
		if ( $job ) { $latest = $repo->get( $job['id'] ); if ( in_array( $latest['status'], array( 'queued', 'processing', 'reconciling' ), true ) ) { Media_Queue::schedule( $job['id'] ); } }
	}

	public static function control( $id, $action ) {
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return Media_Policy::error( 'busy', __( 'Another connector operation is running. Retry shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		try {
			$repo = new Media_Repository( $guard ); $job = $repo->get( $id ); if ( ! $job ) { return self::stale(); }
			$context = self::context( $job, 'restart' === $action || 'cancel' === $action || Media_Repository::unresolved( $job ) ); if ( is_wp_error( $context ) ) { return $context; }
			list( $account, $settings, $client ) = $context;
			if ( ! empty( $job['data']['assignment_intent'] ) ) {
				$product = wc_get_product( $job['local_id'] );
				if ( ! $product || $product->get_meta( '_wkmc_import_identity', true ) !== $account['id'] . ':' . $account['store_code'] . ':' . $job['remote_id'] ) { return self::stale(); }
				$job = Media_Import::recover_assignment( $job, $repo ); if ( is_wp_error( $job ) ) { return $job; }
			}
			if ( 'cancel' === $action ) { $result = $repo->finish( $job, 'cancelled', __( 'Image work cancelled. Confirmed images were retained.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); return is_wp_error( $result ) ? $result : self::view( $result ); }
			if ( 'restart' === $action ) {
				$client = $client->for_product_scope( $settings['config']['product_scopes'][ $job['direction'] ] ?? '' );
				if ( is_wp_error( $client ) ) { return $client; }
				if ( Media_Repository::unresolved( $job ) || in_array( $job['status'], array( 'queued', 'processing', 'reconciling', 'waiting_product' ), true ) ) { return Media_Policy::error( 'active', __( 'Resolve or cancel active image work before restarting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$product = wc_get_product( $job['local_id'] ); $raw = $client->product( $job['sku'] ); if ( is_wp_error( $raw ) ) { return $raw; }
				if ( ! $product || $product->get_sku() !== $job['sku'] || (int) ( $raw['id'] ?? 0 ) !== (int) $job['remote_id'] || $product->get_meta( '_wkmc_import_identity', true ) !== $account['id'] . ':' . $account['store_code'] . ':' . $job['remote_id'] ) { return self::stale(); }
				$config = ( new Settings() )->validate( $settings['config'] ); if ( is_wp_error( $config ) ) { return $config; }
				if ( ! $config['images'][ $job['direction'] ]['enabled'] ) { return Media_Policy::error( 'disabled', __( 'Enable images in the saved mapping before restarting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$repo->finish( $job, 'cancelled', __( 'Replaced by an explicit image restart.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				$config['_media_run_id'] = (int) $job['run_id']; $config['_media_item_id'] = (int) $job['item_id'];
				$new = self::prepare( $job['direction'], $product, $raw, $account, $config, $guard ); if ( is_wp_error( $new ) ) { return $new; }
				return self::confirm( $product, $account, (int) $raw['id'], $job['direction'], $guard );
			}
			if ( 'retry' !== $action || ! self::view( $job )['can_retry'] ) { return Media_Policy::error( 'action', __( 'This image action is not available.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( ! empty( $job['data']['manifest_error'] ) || ! empty( $job['data']['conflicts'] ) ) { return Media_Policy::error( 'restart', __( 'Review the source or manual image conflicts, then restart images.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$job['data']['verify_index'] = 0;
			$job = $repo->save( $job, array( 'status' => empty( $job['data']['confirmed'] ) ? 'waiting_product' : 'queued', 'data' => $job['data'], 'message' => '' ) ); Media_Queue::schedule( $id ); return self::view( $job );
		} finally { $guard->release(); }
	}
}
