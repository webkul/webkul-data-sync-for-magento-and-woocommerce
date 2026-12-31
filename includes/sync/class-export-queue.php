<?php
/** Durable background export/update jobs. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

final class Export_Queue {
	const HOOK = 'wkmc_export_job_step';
	const WATCHDOG = 'wkmc_export_job_watchdog';
	const GROUP = 'wkmc-export';
	private function repository( ?Operation_Lock $guard = null ) { return new Import_Job_Repository( $guard, 'product', 'export' ); }
	public function register() {
		add_action( self::HOOK, array( $this, 'run' ), 10, 1 );
		add_action( self::WATCHDOG, array( $this, 'watchdog' ) );
		add_action( 'init', array( $this, 'ensure_watchdog' ), 20 );
		add_action( 'action_scheduler_ensure_recurring_actions', array( $this, 'ensure_watchdog' ) );
	}
	public function ensure_watchdog() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::WATCHDOG, array(), self::GROUP ) ) { as_schedule_recurring_action( time() + 60, 60, self::WATCHDOG, array(), self::GROUP, true ); }
	}
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) { as_unschedule_all_actions( self::HOOK, null, self::GROUP ); as_unschedule_all_actions( self::WATCHDOG, array(), self::GROUP ); }
	}
	private function schedule( $id ) { return as_enqueue_async_action( self::HOOK, array( (int) $id ), self::GROUP ); }
	public function watchdog() {
		if ( get_option( 'wkmc_db_version' ) !== Schema_Upgrader::VERSION ) { return; }
		foreach ( $this->repository()->active_ids() as $id ) {
			if ( ! as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP ) ) { $this->schedule( $id ); }
		}
	}
	private function context( array $input, $connection_id = null, $scope = null ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) { return self::error( 'permission', __( 'The initiating user no longer has permission to export products.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 ); }
		$a = ( new Account_Repository() )->get(); $s = ( new Settings() )->get();
		if ( 'connected' !== ( $a['status'] ?? '' ) || empty( $a['encrypted_credentials'] ) ) { return self::error( 'connection', __( 'Verify the Magento connection before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( ( $input['connection_revision'] ?? '' ) !== $a['revision'] || ( $input['mapping_revision'] ?? '' ) !== $s['revision'] || empty( $s['revision'] ) || $s['scope_changed'] || ( null !== $connection_id && ( $connection_id !== $a['id'] || $scope !== $a['store_code'] ) ) ) { return self::error( 'stale', __( 'The connection or export mapping changed. Stop this queue and start a new export with the current settings.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
		$valid = ( new Settings() )->validate( $s['config'] );
		if ( is_wp_error( $valid ) ) { return $valid; }
		if ( true !== ( $input['price_acknowledged'] ?? false ) ) { return self::error( 'acknowledgement', __( 'Confirm matching currency and price conventions before exporting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return array( 'account' => $a, 'config' => $valid );
	}
	public function start( array $input ) {
		if ( isset( $input['product_ids'] ) && 'selected' !== ( $input['mode'] ?? '' ) ) { return Product_Selection::error(); }
		if ( ! function_exists( 'as_enqueue_async_action' ) ) { return self::error( 'scheduler', __( 'WooCommerce background scheduling is not available.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 ); }
		$ready = Schema_Upgrader::upgrade(); if ( is_wp_error( $ready ) ) { return $ready; }
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return self::busy(); }
		try {
			$context = $this->context( $input ); if ( is_wp_error( $context ) ) { return $context; }
			$repo = $this->repository( $guard );
			if ( $repo->active( ( new Account_Repository() )->get() ) ) { return self::error( 'active', __( 'An export is already queued or running.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
			$mode = $input['mode'] ?? 'all';
			if ( ! in_array( $mode, array( 'all', 'single', 'selected' ), true ) || ( 'all' === $mode && array_intersect( array_keys( $input ), array( 'product_id', 'sku', 'update_only', 'attribute_set_id', 'tax_class_id', 'weight' ) ) ) ) {
				return self::error( 'selection', __( 'Choose a single product or the entire catalogue explicitly.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			$selection = 'selected' === $mode ? Product_Selection::resolve( $input['product_ids'] ?? null, $context['account'], 'export', $context['config'] ) : array();
			if ( is_wp_error( $selection ) ) { return $selection; }
			$product = null;
			if ( 'single' === $mode ) {
				$sku = $input['sku'] ?? '';
				if ( ! is_string( $sku ) || '' === $sku || strlen( $sku ) > 191 || sanitize_text_field( $sku ) !== $sku ) { return self::error( 'selection', __( 'Choose a product with an exact SKU.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				$product = wc_get_product( $input['product_id'] ?? wc_get_product_id_by_sku( $sku ) );
				if ( ! $product || ! Export_List::is_native( $product ) || ! Product_Types::can_queue( $product, 'export', $context['config'] ) || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) || $product->get_sku() !== $sku || ! current_user_can( 'edit_post', $product->get_id() ) ) {
					return self::error( 'selection', __( 'This product is unavailable, unsupported, or its SKU changed. Reload the product list.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				if ( ( isset( $input['update_only'] ) && ! is_bool( $input['update_only'] ) ) || ( isset( $input['attribute_set_id'] ) && ! Export_Creation::id( $input['attribute_set_id'], 1 ) ) || ( isset( $input['tax_class_id'] ) && ! Export_Creation::id( $input['tax_class_id'], 0 ) ) || ( isset( $input['weight'] ) && ( ! is_string( $input['weight'] ) || ! preg_match( '/^\d{1,8}(?:\.\d{1,4})?$/D', $input['weight'] ) ) ) ) {
					return self::error( 'selection', __( 'Use valid export listing values.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Freeze the current upper product ID at the start of the run.
			$upper = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM %i WHERE post_type='product'", $wpdb->posts ) );
			if ( $wpdb->last_error ) { throw new \RuntimeException( 'Export discovery failed.' ); }
			$snapshot = array_intersect_key( $input, array_flip( array( 'connection_revision', 'mapping_revision', 'price_acknowledged' ) ) );
			$snapshot['selections'] = $selection;
			$snapshot['mode'] = $mode; $snapshot['upper_id'] = $upper;
			if ( $product ) {
				$snapshot = array_merge( $snapshot, array_intersect_key( $input, array_flip( array( 'update_only', 'attribute_set_id', 'tax_class_id', 'weight' ) ) ) );
				$snapshot['selection'] = array( 'id' => $product->get_id(), 'sku' => $product->get_sku(), 'name' => $product->get_name(), 'type_id' => $product->get_type() );
			}
			$id = $repo->create( $context['account'], $snapshot ); $this->ensure_watchdog();
			if ( $product || $selection ) { $this->discover( $repo, $repo->get( $id ), $context['config'] ); }
			if ( ! $this->schedule( $id ) ) { $this->pause( $repo, $repo->get( $id ), __( 'Export saved but could not be scheduled. Resume to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			return array( 'job' => $repo->view( $repo->get( $id ) ) );
		} catch ( \Throwable $error ) { return self::error( 'storage', __( 'The export queue could not be saved. Refresh progress before trying again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 ); }
		finally { $guard->release(); }
	}
	/** Scope every job read/control to the connected Magento account and store view. */
	public function status( $id = 0, $page = 1, $filter = '' ) {
		$repository = $this->repository();
		$account = ( new Account_Repository() )->get();
		$run = $id ? $repository->get( $id ) : $repository->latest( $account );
		if ( $run && ( $run['connection_id'] !== ( $account['id'] ?? '' ) || $run['scope_key'] !== ( $account['store_code'] ?? '' ) ) ) {
			$run = null;
		}
		if ( $id && ! $run ) {
			return self::error( 'missing', __( 'This export job is not available for the current Magento store.', 'webkul-data-sync-for-magento-and-woocommerce' ), 404 );
		}
		return array( 'job' => $run ? $repository->view( $run, $page, $filter ) : null );
	}

	public function control( $id, $action ) {
		if ( 'stop' === $action ) {
			$visible = $this->status( $id );
			if ( is_wp_error( $visible ) ) {
				return $visible;
			}
			try {
				$this->repository()->request_stop( $id );
				// If idle, finish the stop immediately; otherwise the active worker observes the signal.
				$this->run( $id );
				return $this->status( $id );
			} catch ( \Throwable $error ) {
				return self::error( 'storage', __( 'The stop request could not be saved. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
			}
		}
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return self::busy();
		}
		try {
			$visible = $this->status( $id );
			if ( is_wp_error( $visible ) ) {
				return $visible;
			}
			$repository = $this->repository( $guard );
			$run = $repository->get( $id );
			if ( 'clear' === $action ) {
				if ( ! in_array( $run['status'], array( 'completed', 'stopped' ), true ) ) {
					return self::error( 'state', __( 'Only a finished or stopped export can be cleared.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
				}
				$cursor = $run['cursor'];
				$cursor['dismissed'] = true;
				$repository->save( $id, array( 'cursor' => $cursor ) );
				return $this->status();
			}
			if ( $repository->active( ( new Account_Repository() )->get() ) ) {
				return self::error( 'active', __( 'Stop the active export before resuming or retrying another job.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			// Recheck the original user's rights as well as the caller's REST permissions.
			$previous_user = get_current_user_id();
			try {
				wp_set_current_user( (int) $run['requested_by'] );
				$context = $this->context( $run['snapshot'], $run['connection_id'], $run['scope_key'] );
			} finally {
				wp_set_current_user( $previous_user );
			}
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			if ( 'retry' === $action && $visible['job']['can_retry'] ) {
				$repository->retry( $id );
			} elseif ( 'resume' !== $action || ! $visible['job']['can_resume'] ) {
				return self::error( 'state', __( 'This action is not available for the current export job.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$cursor = $run['cursor'];
			$cursor['message'] = '';
			$cursor['dismissed'] = false;
			$repository->save( $id, array( 'status' => 'queued', 'cursor' => $cursor, 'finished_at' => null, 'stop_requested' => 0 ) );
			$this->ensure_watchdog();
			if ( ! $this->schedule( $id ) ) {
				$this->pause( $repository, $repository->get( $id ), __( 'The export could not be scheduled. Resume it to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			return $this->status( $id );
		} catch ( \Throwable $error ) {
			return self::error( 'storage', __( 'The job could not be changed. Reload its status and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
		} finally {
			$guard->release();
		}
	}


	/** Process one durable product/group or discover one local page per callback. */
	public function run( $id ) {
		$scope_token = null;
		$guard = new Operation_Lock(); if ( ! $guard->acquire() ) { return; }
		$repo = $this->repository( $guard ); $previous = get_current_user_id(); $run = null;
		try {
			$run = $repo->get( $id ); if ( ! $run || ! in_array( $run['status'], array( 'queued', 'running' ), true ) ) { return; }
			if ( $run['stop_requested'] ) { $repo->save( $id, array( 'status' => 'stopped' ) ); return; }
			$scope_token = \Webkul\MagentoConnector\Core\Connection_Context::enter( $run['connection_id'] );
			if ( is_wp_error( $scope_token ) ) { $this->pause( $repo, $run, $scope_token->get_error_message() ); return; }
			wp_set_current_user( (int) $run['requested_by'] );
			$context = $this->context( $run['snapshot'], $run['connection_id'], $run['scope_key'] );
			if ( is_wp_error( $context ) ) { $this->pause( $repo, $run, $context->get_error_message() ); return; }
			$repo->save( $id, array( 'status' => 'running', 'started_at' => $run['started_at'] ?: gmdate( 'Y-m-d H:i:s' ) ) );
			$item = $repo->next_item( $id );
			if ( $item ) { $this->process( $repo, $run, $item, $guard ); }
			elseif ( empty( $run['cursor']['discovery_done'] ) ) { $this->discover( $repo, $run, $context['config'] ); }
			else { $repo->save( $id, array( 'status' => 'completed', 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ) ); }
		} catch ( \Throwable $error ) {
			if ( $run && $guard->owned() ) {
				try { $this->pause( $repo, $repo->get( $id ), __( 'Export processing was interrupted. Review the details and resume the queue.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } catch ( \Throwable $ignored ) { /* Watchdog will recover the durable claim. */ }
			}
		} finally {
			\Webkul\MagentoConnector\Core\Connection_Context::leave( $scope_token );
			try {
				if ( $guard->owned() ) { $latest = $repo->get( $id ); if ( $latest && $latest['stop_requested'] && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) { $repo->save( $id, array( 'status' => 'stopped' ) ); } }
			} finally { wp_set_current_user( $previous ); $guard->release(); }
			$latest = $repo->get( $id );
			if ( $latest && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) { $this->schedule( $id ); }
		}
	}
	private function discover( Import_Job_Repository $repo, array $run, array $config ) {
		global $wpdb;
		$cursor = $run['cursor'];
		if ( 'selected' === $run['snapshot']['mode'] ) {
			foreach ( $run['snapshot']['selections'] as $source ) { $repo->add_item( $run['id'], $source ); }
			$cursor['discovery_done'] = true;
			$repo->save( $run['id'], array( 'cursor' => $cursor ) );
			return;
		}
		if ( 'single' === $run['snapshot']['mode'] ) {
			$repo->add_item( $run['id'], $run['snapshot']['selection'] );
			$cursor['discovery_done'] = true;
			$repo->save( $run['id'], array( 'cursor' => $cursor ) );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Keyset pagination must respect both persisted product ID bounds.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='product' AND post_status NOT IN ('trash','auto-draft') AND ID>%d AND ID<=%d ORDER BY ID LIMIT 30", $wpdb->posts, $cursor['last_id'], $run['snapshot']['upper_id'] ) );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Export discovery failed.' ); }
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( $p && Export_List::is_native( $p ) && Product_Types::can_queue( $p, 'export', $config ) && '' !== $p->get_sku() && current_user_can( 'edit_post', $id ) ) {
				$repo->add_item( $run['id'], array( 'id' => (int) $id, 'sku' => $p->get_sku(), 'name' => $p->get_name(), 'type_id' => $p->get_type() ) );
			}
			$cursor['last_id'] = (int) $id;
		}
		$cursor['discovery_done'] = count( $ids ) < 30;
		$repo->save( $run['id'], array( 'cursor' => $cursor ) );
	}
	private function process( Import_Job_Repository $repo, array $run, array $item, Operation_Lock $guard ) {
		if ( 'processing' === $item['status'] ) {
			$repo->save_item( $item['id'], array( 'status' => 'failed', 'error_code' => 'wkmc_export_job_interrupted', 'message' => __( 'The worker was interrupted after claiming this product. Check its Magento state before a new export; this queue will not repeat the write.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
			return;
		}
		$repo->save_item( $item['id'], array( 'status' => 'processing', 'attempts' => (int) $item['attempts'] + 1, 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$input = $run['snapshot'];
		$input['sku'] = $item['sku']; $input['product_id'] = (int) $item['source_id'];
		$input['_media_run_id'] = (int) $run['id']; $input['_media_item_id'] = (int) $item['id'];
		$result = ( new Product_Export() )->export_locked( $input, $guard );
		if ( ! $guard->owned() ) { return; }
		if ( is_wp_error( $result ) ) {
			$repo->save_item( $item['id'], array( 'status' => Product_Sync_Policy::skippable( $result ) ? 'skipped' : 'failed', 'outcome' => Product_Sync_Policy::skippable( $result ) ? 'excluded' : '', 'error_code' => substr( sanitize_key( $result->get_error_code() ), 0, 64 ), 'message' => sanitize_text_field( $result->get_error_message() ) ) );
		} else {
			$repo->save_item( $item['id'], array( 'status' => 'done', 'outcome' => $result['outcome'], 'local_id' => (int) $result['remote_id'], 'message' => sanitize_text_field( $result['message'] ?? '' ), 'error_code' => '' ) );
		}
		( new \Webkul\MagentoConnector\Logs\Log_Repository() )->record( ( new Account_Repository() )->get(), 'export', $result, array( 'sku' => $item['sku'], 'product_id' => (int) $item['source_id'] ) );
	}
	private function pause( Import_Job_Repository $repo, array $run, $message ) {
		$cursor = $run['cursor']; $cursor['message'] = $message;
		$repo->save( $run['id'], array( 'status' => 'paused', 'cursor' => $cursor ) );
	}
	private static function busy() { return self::error( 'busy', __( 'Another connector operation is running. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 ); }
	private static function error( $code, $message, $status = 400 ) { return new \WP_Error( 'wkmc_export_queue_' . $code, $message, array( 'status' => $status ) ); }
}
