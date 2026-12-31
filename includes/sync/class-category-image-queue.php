<?php
/** Durable category-image jobs for saved category pairs. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Crypto;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

final class Category_Image_Queue {
	const HOOK = 'wkmc_category_image_job_step';
	const WATCHDOG = 'wkmc_category_image_job_watchdog';
	const GROUP = 'wkmc-category-images';

	private function repository( $direction, ?Operation_Lock $guard = null ) {
		return new Import_Job_Repository( $guard, 'category', $direction );
	}
	public function register() {
		add_action( self::HOOK, array( $this, 'run' ), 10, 1 );
		add_action( self::WATCHDOG, array( $this, 'watchdog' ) );
		add_action( 'init', array( $this, 'ensure_watchdog' ), 20 );
		add_action( 'action_scheduler_ensure_recurring_actions', array( $this, 'ensure_watchdog' ) );
	}
	public function ensure_watchdog() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::WATCHDOG, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, self::WATCHDOG, array(), self::GROUP, true );
		}
	}
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, null, self::GROUP );
			as_unschedule_all_actions( self::WATCHDOG, array(), self::GROUP );
		}
	}
	private function schedule( $id ) { return as_enqueue_async_action( self::HOOK, array( (int) $id ), self::GROUP ); }
	public function watchdog() {
		if ( get_option( 'wkmc_db_version' ) !== Schema_Upgrader::VERSION || ! function_exists( 'as_has_scheduled_action' ) ) { return; }
		// Legacy export runs are scheduled only so run() can retire them safely.
		foreach ( array( 'import', 'export' ) as $direction ) {
			foreach ( $this->repository( $direction )->active_ids() as $id ) {
				if ( ! as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP ) ) { $this->schedule( $id ); }
			}
		}
	}
	private function active() {
		return $this->repository( 'import' )->active( ( new Account_Repository() )->get() );
	}
	private function find( $id ) {
		return $this->repository( 'import' )->get( $id ) ?: $this->repository( 'export' )->get( $id );
	}
	private function permitted() {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_product_terms' );
	}
	/** Validate saved pairs independently of unrelated product export settings. */
	private function context( array $input, $connection_id = null, $scope = null ) {
		$direction = $input['direction'] ?? '';
		if ( ! $this->permitted() || ( 'import' === $direction && ! current_user_can( 'upload_files' ) ) ) {
			return self::error( 'permission', __( 'The initiating user no longer has permission to synchronize category images.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		if ( 'import' !== $direction || ! is_bool( $input['replace'] ?? false ) ) {
			return self::error( 'selection', __( 'Only Magento to WooCommerce category image import is supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$account = ( new Account_Repository() )->get();
		$settings = ( new Settings() )->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) || empty( $account['store_code'] ) || in_array( $account['store_code'], array( 'admin', 'all' ), true ) ) {
			return self::error( 'connection', __( 'Verify an explicit Magento store view before synchronizing category images.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ( $input['connection_revision'] ?? '' ) !== $account['revision'] || ( $input['mapping_revision'] ?? '' ) !== $settings['revision'] || empty( $settings['revision'] ) || $settings['scope_changed'] || ( null !== $connection_id && ( $connection_id !== $account['id'] || $scope !== $account['store_code'] ) ) ) {
			return self::error( 'stale', __( 'The connection or category mapping changed. Start a new job with the saved settings.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$pairs = $settings['config']['categories'] ?? array();
		if ( ! is_array( $pairs ) || ! $pairs || count( $pairs ) > 100 || array_values( $pairs ) !== $pairs || ( isset( $input['pairs'] ) && $input['pairs'] !== $pairs ) ) {
			return self::error( 'mapping', __( 'Save valid category pairs before synchronizing images.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$remote = array(); $local = array();
		foreach ( $pairs as $pair ) {
			if ( ! is_array( $pair ) || count( $pair ) !== 2 || ! is_int( $pair['magento_id'] ?? null ) || ! is_int( $pair['woocommerce_id'] ?? null ) || $pair['magento_id'] < 2 || $pair['magento_id'] > 2147483647 || $pair['woocommerce_id'] < 1 || isset( $remote[ $pair['magento_id'] ] ) || isset( $local[ $pair['woocommerce_id'] ] ) ) {
				return self::error( 'mapping', __( 'Each saved category must occur once and use a valid category ID.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$term = get_term( $pair['woocommerce_id'], 'product_cat' );
			if ( ! $term || is_wp_error( $term ) || ! current_user_can( 'edit_term', $pair['woocommerce_id'] ) ) {
				return self::error( 'permission', __( 'A mapped product category is missing or cannot be edited by the initiating user.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
			}
			$remote[ $pair['magento_id'] ] = true; $local[ $pair['woocommerce_id'] ] = true;
		}
		return array( 'account' => $account, 'pairs' => $pairs );
	}

	public function start( array $input ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) { return self::error( 'scheduler', __( 'WooCommerce background scheduling is not available.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 ); }
		$ready = Schema_Upgrader::upgrade(); if ( is_wp_error( $ready ) ) { return $ready; }
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return self::busy(); }
		try {
			$context = $this->context( $input ); if ( is_wp_error( $context ) ) { return $context; }
			if ( $this->active() ) { return self::error( 'active', __( 'A category image job is already queued or running.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
			$snapshot = array_intersect_key( $input, array_flip( array( 'direction', 'connection_revision', 'mapping_revision' ) ) );
			$snapshot['replace'] = $input['replace'] ?? false;
			$snapshot['mode'] = 'mapped';
			$snapshot['pairs'] = $context['pairs'];
			$repo = $this->repository( $snapshot['direction'], $guard );
			$id = $repo->create( $context['account'], $snapshot );
			$this->discover( $repo, $repo->get( $id ) );
			$this->ensure_watchdog();
			if ( ! $this->schedule( $id ) ) { $this->pause( $repo, $repo->get( $id ), __( 'The job was saved but could not be scheduled. Resume to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			return $this->status( $id );
		} catch ( \Throwable $error ) {
			return self::error( 'storage', __( 'The category image job could not be saved. Refresh progress before trying again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
		} finally { $guard->release(); }
	}
	/** Read only; credentials and recovery checkpoints never leave the queue. */
	public function status( $id = 0, $page = 1, $filter = '' ) {
		if ( ! $this->permitted() ) { return self::error( 'permission', __( 'You cannot manage category image jobs.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 ); }
		$account = ( new Account_Repository() )->get(); $settings = ( new Settings() )->get();
		$run = $id ? $this->repository( 'import' )->get( $id ) : null;
		if ( ! $id ) {
			$run = $this->repository( 'import' )->latest( $account );
		}
		if ( $run && ( $run['connection_id'] !== ( $account['id'] ?? '' ) || $run['scope_key'] !== ( $account['store_code'] ?? '' ) ) ) { $run = null; }
		if ( $id && ! $run ) { return self::error( 'missing', __( 'This category image job is unavailable for the current store.', 'webkul-data-sync-for-magento-and-woocommerce' ), 404 ); }
		return array(
			'job' => $run ? $this->repository( $run['direction'] )->view( $run, $page, $filter ) : null,
			'context' => array(
				'connection_revision' => $account['revision'] ?? '', 'mapping_revision' => $settings['revision'],
				'ready' => 'connected' === ( $account['status'] ?? '' ) && ! empty( $settings['revision'] ) && ! $settings['scope_changed'] && ! empty( $settings['config']['categories'] ),
			),
		);
	}

	public function control( $id, $action ) {
		$visible = $this->status( $id ); if ( is_wp_error( $visible ) ) { return $visible; }
		if ( ! in_array( $action, array( 'stop', 'resume', 'retry', 'clear' ), true ) ) { return self::error( 'action', __( 'Unknown category image job action.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$direction = $visible['job']['direction'];
		if ( 'stop' === $action ) {
			try {
				$this->repository( $direction )->request_stop( $id );
				// Never invoke a worker from a control request. An idle job can be stopped locally.
				$guard = new Operation_Lock();
				if ( $guard->acquire() ) {
					try {
						$repo = $this->repository( $direction, $guard ); $run = $repo->get( $id );
						if ( $run && ( 'paused' === $run['status'] || ( $run['stop_requested'] && in_array( $run['status'], array( 'queued', 'running' ), true ) ) ) ) { $repo->save( $id, array( 'status' => 'stopped', 'stop_requested' => 1 ) ); }
					} finally { $guard->release(); }
				}
				return $this->status( $id );
			} catch ( \Throwable $error ) { return self::error( 'storage', __( 'The stop request could not be saved. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 ); }
		}
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return self::busy(); }
		try {
			$visible = $this->status( $id ); if ( is_wp_error( $visible ) ) { return $visible; }
			$repo = $this->repository( $direction, $guard ); $run = $repo->get( $id );
			if ( 'clear' === $action ) {
				if ( ! in_array( $run['status'], array( 'completed', 'stopped' ), true ) ) { return self::error( 'state', __( 'Only a completed or stopped job can be cleared.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
				$cursor = $run['cursor']; $cursor['dismissed'] = true;
				$repo->save( $id, array( 'cursor' => $cursor ) ); return $this->status();
			}
			if ( $this->active() ) { return self::error( 'active', __( 'Stop the active category image job before resuming or retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
			$previous = get_current_user_id();
			try {
				wp_set_current_user( (int) $run['requested_by'] );
				$context = $this->context( $run['snapshot'], $run['connection_id'], $run['scope_key'] );
			} finally { wp_set_current_user( $previous ); }
			if ( is_wp_error( $context ) ) { return $context; }
			if ( 'retry' === $action && $visible['job']['can_retry'] ) { $repo->retry( $id ); }
			elseif ( 'resume' !== $action || ! $visible['job']['can_resume'] ) { return self::error( 'state', __( 'This action is unavailable for the current job.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
			$cursor = $run['cursor']; $cursor['message'] = ''; $cursor['dismissed'] = false;
			$repo->save( $id, array( 'status' => 'queued', 'cursor' => $cursor, 'finished_at' => null, 'stop_requested' => 0 ) );
			$this->ensure_watchdog();
			if ( ! $this->schedule( $id ) ) { $this->pause( $repo, $repo->get( $id ), __( 'The job could not be scheduled. Resume to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			return $this->status( $id );
		} catch ( \Throwable $error ) { return self::error( 'storage', __( 'The job could not be changed. Reload progress and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 ); }
		finally { $guard->release(); }
	}

	/** One pair per callback. A processing claim resumes through persisted image state. */
	public function run( $id ) {
		$scope_token = null;
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return; }
		$previous = get_current_user_id(); $run = null; $repo = null;
		try {
			$run = $this->find( $id );
			if ( ! $run || ! in_array( $run['status'], array( 'queued', 'running' ), true ) ) { return; }
			$repo = $this->repository( $run['direction'], $guard );
			// Retire callbacks saved before category export was removed, without API calls.
			if ( 'import' !== $run['direction'] ) {
				$cursor = $run['cursor'];
				$cursor['message'] = __( 'Category image export is no longer supported.', 'webkul-data-sync-for-magento-and-woocommerce' );
				$repo->save( $id, array( 'status' => 'stopped', 'stop_requested' => 1, 'cursor' => $cursor ) );
				return;
			}
			if ( $run['stop_requested'] ) { $repo->save( $id, array( 'status' => 'stopped' ) ); return; }
			$scope_token = \Webkul\MagentoConnector\Core\Connection_Context::enter( $run['connection_id'] );
			if ( is_wp_error( $scope_token ) ) { $this->pause( $repo, $run, $scope_token->get_error_message() ); return; }
			wp_set_current_user( (int) $run['requested_by'] );
			$context = $this->context( $run['snapshot'], $run['connection_id'], $run['scope_key'] );
			if ( is_wp_error( $context ) ) { $this->pause( $repo, $run, $context->get_error_message() ); return; }
			$repo->save( $id, array( 'status' => 'running', 'started_at' => $run['started_at'] ?: gmdate( 'Y-m-d H:i:s' ) ) );
			if ( empty( $run['cursor']['discovery_done'] ) ) { $this->discover( $repo, $run ); $run = $repo->get( $id ); }
			$item = $repo->next_item( $id );
			if ( $item ) { $this->process( $repo, $run, $item, $context['account'], $guard ); }
			else { $repo->save( $id, array( 'status' => 'completed', 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ) ); }
		} catch ( \Throwable $error ) {
			if ( $run && $repo && $guard->owned() ) {
				try { $this->pause( $repo, $repo->get( $id ), __( 'Category image processing was interrupted. Resume to verify its saved recovery state.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } catch ( \Throwable $ignored ) { /* Durable claim remains for watchdog recovery. */ }
			}
		} finally {
			\Webkul\MagentoConnector\Core\Connection_Context::leave( $scope_token );
			try {
				if ( $repo && $guard->owned() ) {
					$latest = $repo->get( $id );
					if ( $latest && $latest['stop_requested'] && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) { $repo->save( $id, array( 'status' => 'stopped' ) ); }
				}
			} finally { wp_set_current_user( $previous ); $guard->release(); }
			if ( $repo ) {
				$latest = $repo->get( $id );
				if ( $latest && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) { $this->schedule( $id ); }
			}
		}
	}
	private function discover( Import_Job_Repository $repo, array $run ) {
		foreach ( $run['snapshot']['pairs'] as $pair ) {
			$term = get_term( $pair['woocommerce_id'], 'product_cat' );
			$source = $pair['magento_id'];
			$repo->add_item( $run['id'], array( 'id' => $source, 'sku' => '', 'name' => $term && ! is_wp_error( $term ) ? $term->name : '', 'type_id' => 'category' ) );
		}
		$cursor = $run['cursor']; $cursor['discovery_done'] = true;
		$repo->save( $run['id'], array( 'cursor' => $cursor ) );
	}
	private function process( Import_Job_Repository $repo, array $run, array $item, array $account, Operation_Lock $guard ) {
		$pair = null;
		foreach ( $run['snapshot']['pairs'] as $candidate ) {
			$source = $candidate['magento_id'];
			if ( (string) $source === (string) $item['source_id'] ) { $pair = $candidate; break; }
		}
		if ( ! $pair ) { throw new \RuntimeException( 'Category pair is missing from snapshot.' ); }
		$secret = ( new Crypto() )->decrypt( $account['encrypted_credentials'] );
		if ( is_wp_error( $secret ) ) { $this->pause( $repo, $run, __( 'Re-enter the Magento integration credentials.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); return; }
		$credentials = json_decode( $secret, true );
		if ( ! is_array( $credentials ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $credentials ) ) ) { $this->pause( $repo, $run, __( 'Re-enter the Magento integration credentials.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); return; }
		$client = new Client( $account, $credentials );
		$repo->save_item( $item['id'], array( 'status' => 'processing', 'attempts' => (int) $item['attempts'] + 1, 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$state = $run['cursor']['image_states'][ $item['source_id'] ] ?? array();
		$checkpoint = function ( array $state ) use ( $repo, $run, $item, $guard ) {
			if ( ! $guard->owned() ) { throw new \RuntimeException( 'Category image lock was lost.' ); }
			$fresh = $repo->get( $run['id'] );
			if ( ! $fresh || $fresh['stop_requested'] ) { throw new \RuntimeException( 'Category image stop requested.' ); }
			$context = $this->context( $fresh['snapshot'], $fresh['connection_id'], $fresh['scope_key'] );
			if ( is_wp_error( $context ) ) { throw new \RuntimeException( 'Category image context changed.' ); }
			$cursor = $fresh['cursor']; $cursor['image_states'][ $item['source_id'] ] = $state;
			$repo->save( $run['id'], array( 'cursor' => $cursor ) );
		};
		$result = Category_Image_Sync::sync( $account, $pair, $run['direction'], $run['snapshot']['replace'], $client, $state, $checkpoint, $guard );
		if ( ! $guard->owned() ) { return; }
		if ( is_wp_error( $result ) ) {
			$repo->save_item( $item['id'], array( 'status' => 'failed', 'error_code' => substr( sanitize_key( $result->get_error_code() ), 0, 64 ), 'message' => sanitize_text_field( $result->get_error_message() ) ) );
		} else {
			if ( isset( $result['state'] ) ) { $checkpoint( $result['state'] ); }
			$repo->save_item( $item['id'], array( 'status' => 'done', 'outcome' => $result['outcome'], 'local_id' => $pair['woocommerce_id'], 'message' => sanitize_text_field( $result['message'] ?? '' ), 'error_code' => '' ) );
		}
	}
	private function pause( Import_Job_Repository $repo, array $run, $message ) {
		$cursor = $run['cursor']; $cursor['message'] = $message;
		$repo->save( $run['id'], array( 'status' => $run['stop_requested'] ? 'stopped' : 'paused', 'cursor' => $cursor ) );
	}
	private static function busy() { return self::error( 'busy', __( 'Another connector operation is running. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
	private static function error( $code, $message, $status = 400 ) { return new \WP_Error( 'wkmc_category_image_queue_' . $code, $message, array( 'status' => $status ) ); }
}
