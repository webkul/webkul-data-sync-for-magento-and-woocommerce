<?php
/**
 * Persistent, single-product background import steps using Action Scheduler.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Logs\Log_Repository;
use Webkul\MagentoConnector\Migration\Schema_Upgrader;

/** Browser requests enqueue/read jobs; only the scheduled worker imports products. */
final class Queue {
	const HOOK = 'wkmc_import_job_step';
	const WATCHDOG = 'wkmc_import_job_watchdog';
	const GROUP = 'wkmc-import';

	private $entity;

	/** Product remains the default for existing callers and scheduled callbacks. */
	public function __construct( $entity = 'product' ) {
		if ( ! in_array( $entity, array( 'product', 'page' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported import entity.' );
		}
		$this->entity = $entity;
	}

	private function repository( ?Operation_Lock $guard = null ) {
		return new Import_Job_Repository( $guard, $this->entity );
	}

	private function hook() {
		return 'page' === $this->entity ? 'wkmc_cms_import_job_step' : self::HOOK;
	}

	private function watchdog_hook() {
		return 'page' === $this->entity ? 'wkmc_cms_import_job_watchdog' : self::WATCHDOG;
	}

	private function group() {
		return 'page' === $this->entity ? 'wkmc-cms-import' : self::GROUP;
	}

	public function register() {
		add_action( $this->hook(), array( $this, 'run' ), 10, 1 );
		add_action( $this->watchdog_hook(), array( $this, 'watchdog' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( $this, 'ensure_watchdog' ) );
		add_action( 'init', array( $this, 'ensure_watchdog' ), 20 );
	}

	public function ensure_watchdog() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( $this->watchdog_hook(), array(), $this->group() ) ) {
			as_schedule_recurring_action( time() + 60, 60, $this->watchdog_hook(), array(), $this->group(), true );
		}
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'product', 'page' ) as $entity ) {
				$queue = new self( $entity );
				as_unschedule_all_actions( $queue->hook(), null, $queue->group() );
				as_unschedule_all_actions( $queue->watchdog_hook(), array(), $queue->group() );
			}
		}
	}

	/** Recover a lost dispatch without relying on an open browser. */
	public function watchdog() {
		if ( get_option( 'wkmc_db_version' ) !== Schema_Upgrader::VERSION ) {
			return;
		}
		foreach ( $this->repository()->active_ids() as $id ) {
			if ( ! as_has_scheduled_action( $this->hook(), array( $id ), $this->group() ) ) { $this->schedule( $id ); }
		}
	}

	private function schedule( $id ) {
		// Not unique: the currently executing step has the same arguments as its successor.
		return as_enqueue_async_action( $this->hook(), array( (int) $id ), $this->group() );
	}

	/** Verify both the original initiating user and saved store/mapping context. */
	private function context( array $input, $connection_id = null, $store_code = null ) {
		if ( 'page' === $this->entity ) {
			return CMS_Job::context( $input, $connection_id, $store_code );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
			return self::error( 'permission', __( 'The initiating user no longer has permission to import products.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		$account = ( new Account_Repository() )->get();
		$settings = ( new Settings() )->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return self::error( 'connection', __( 'Verify the Magento connection before importing.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ( null !== $connection_id && $connection_id !== $account['id'] ) || ( null !== $store_code && $store_code !== $account['store_code'] ) || ( $input['connection_revision'] ?? '' ) !== $account['revision'] || ( $input['mapping_revision'] ?? '' ) !== $settings['revision'] || '' === $settings['revision'] || $settings['scope_changed'] ) {
			return self::error( 'stale', __( 'The connection or mappings changed. Start a new import using the current settings.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$config = ( new Settings() )->validate( $settings['config'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		return array( 'account' => $account, 'config' => Settings::for_direction( $config, 'import' ) );
	}

	/** Validate exact text SKUs and integer Magento IDs before saving any work. */
	private function batch_identifiers( array $input ) {
		$values = $input['identifiers'];
		if ( ! in_array( $input['mode'] ?? '', array( 'sku', 'id' ), true )
			|| isset( $input['sku'] ) || isset( $input['remote_id'] ) || isset( $input['product_id'] )
			|| ! is_array( $values ) || ! $values || count( $values ) > 50 || array_values( $values ) !== $values ) {
			return self::error( 'input', __( 'Provide a list of up to 50 Magento SKUs or IDs.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		foreach ( $values as $index => $value ) {
			if ( 'id' === $input['mode'] ) {
				if ( ! is_int( $value ) || $value < 1 ) {
					return self::error( 'input', __( 'Each Magento product ID must be a positive integer.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			} else {
				$sku = is_string( $value ) ? trim( $value ) : '';
				if ( '' === $sku || strlen( $sku ) > 191 || in_array( $sku, array( '.', '..' ), true ) || sanitize_text_field( $sku ) !== $sku ) {
					return self::error( 'input', __( 'Enter valid Magento SKUs of up to 191 bytes each.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$values[ $index ] = $sku;
			}
		}
		return array_values( array_unique( $values ) );
	}

	/** Seed the complete list locally. A repeated step uses the same keys after interruption. */
	private function seed_batch( Import_Job_Repository $repository, $id, array $snapshot, array $cursor ) {
		$by_id = 'id' === $snapshot['mode'];
		foreach ( $snapshot['identifiers'] as $index => $value ) {
			$repository->add_item( $id, array(
				'id'      => $by_id ? $value : '',
				'sku'     => $by_id ? '' : $value,
				'type_id' => '',
			), 'lookup:' . $index );
		}
		$cursor['discovery_done'] = true;
		$repository->save( $id, array( 'cursor' => $cursor, 'total' => count( $snapshot['identifiers'] ) ) );
	}

	public function start( array $input ) {
		if ( isset( $input['product_ids'] ) && 'selected' !== ( $input['mode'] ?? '' ) ) { return Product_Selection::error(); }
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return self::error( 'scheduler', __( 'WooCommerce background scheduling is not available.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
		}
		if ( 'page' === $this->entity ) {
			$valid = CMS_Job::validate( $input );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		} elseif ( array_key_exists( 'identifiers', $input ) ) {
			$values = $this->batch_identifiers( $input );
			if ( is_wp_error( $values ) ) { return $values; }
			$input['identifiers'] = $values;
		} else {
			if ( ! in_array( $input['mode'] ?? '', array( 'all', 'sku', 'id', 'selected' ), true ) || ( 'sku' === $input['mode'] && ( ! is_string( $input['sku'] ?? null ) || '' === $input['sku'] || strlen( $input['sku'] ) > 191 || sanitize_text_field( $input['sku'] ) !== $input['sku'] ) ) || ( 'id' === $input['mode'] && ( ! is_int( $input['remote_id'] ?? null ) || $input['remote_id'] < 1 ) ) ) {
				return self::error( 'input', __( 'Choose an import mode and provide its SKU or Magento ID when required.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		if ( 'product' === $this->entity && isset( $input['product_id'] ) && ( 'sku' !== $input['mode'] || ! is_int( $input['product_id'] ) || $input['product_id'] < 1 ) ) {
			return self::error( 'input', __( 'Product updates require a valid WooCommerce product ID and Magento SKU.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$ready = Schema_Upgrader::upgrade();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return self::busy();
		}
		try {
			$context = $this->context( $input );
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			if ( 'product' === $this->entity && ! empty( $input['product_id'] ) ) {
				$target = wc_get_product( $input['product_id'] );
				if ( ! $target || ! current_user_can( 'edit_post', $input['product_id'] ) ) {
					return self::error( 'update_forbidden', __( 'This imported product is missing or you cannot edit it.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
				}
				$scope = $target->get_meta( '_wkmc_import_scope', true );
				$prefix = $context['account']['id'] . ':' . $context['account']['store_code'] . ':';
				if ( ! is_string( $scope ) || 0 !== strpos( $scope, $prefix ) || $scope !== $target->get_meta( '_wkmc_import_identity', true ) || $target->get_sku() !== $input['sku'] ) {
					return self::error( 'update_identity', __( 'This product is not a confirmed import for the current store. Reload the product list.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
				}
			}
			$repository = $this->repository( $guard );
			if ( $repository->active( ( new Account_Repository() )->get() ) ) {
				return self::error( 'active', __( 'An import is already queued or running. Wait for it to finish or stop it first.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$selection = 'product' === $this->entity && 'selected' === $input['mode'] ? Product_Selection::resolve( $input['product_ids'] ?? null, $context['account'], 'import' ) : array();
			if ( is_wp_error( $selection ) ) { return $selection; }
			$snapshot = array_intersect_key( $input, array_flip( ( 'page' === $this->entity ? array( 'mode', 'ids', 'page_id', 'connection_revision', 'modified_since' ) : array( 'mode', 'sku', 'remote_id', 'identifiers', 'product_id', 'connection_revision', 'mapping_revision' ) ) ) );
			if ( $selection ) { $snapshot['selections'] = $selection; }
			$id = $repository->create( $context['account'], $snapshot );
			if ( isset( $snapshot['identifiers'] ) ) {
				$this->seed_batch( $repository, $id, $snapshot, $repository->get( $id )['cursor'] );
			} elseif ( $selection ) {
				foreach ( $selection as $source ) { $repository->add_item( $id, $source ); }
				$cursor = $repository->get( $id )['cursor']; $cursor['discovery_done'] = true;
				$repository->save( $id, array( 'cursor' => $cursor, 'total' => count( $selection ) ) );
			}
			$this->ensure_watchdog();
			if ( ! $this->schedule( $id ) ) {
				$this->pause( $repository, $repository->get( $id ), __( 'The import was saved but could not be scheduled. Resume it to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			return array( 'job' => $repository->view( $repository->get( $id ) ) );
		} catch ( \Throwable $error ) {
			return self::error( 'storage', __( 'The import job could not be saved or scheduled. Reload to check its status before trying again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
		} finally {
			$guard->release();
		}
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
			return self::error( 'missing', __( 'This import job is not available for the current Magento store.', 'webkul-data-sync-for-magento-and-woocommerce' ), 404 );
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
					return self::error( 'state', __( 'Only a finished or stopped import can be cleared.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
				}
				$cursor = $run['cursor'];
				$cursor['dismissed'] = true;
				$repository->save( $id, array( 'cursor' => $cursor ) );
				return $this->status();
			}
			if ( $repository->active( ( new Account_Repository() )->get() ) ) {
				return self::error( 'active', __( 'Stop the active import before resuming or retrying another job.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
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
				return self::error( 'state', __( 'This action is not available for the current import job.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			}
			$cursor = $run['cursor'];
			$cursor['message'] = '';
			$cursor['dismissed'] = false;
			$repository->save( $id, array( 'status' => 'queued', 'cursor' => $cursor, 'finished_at' => null, 'stop_requested' => 0 ) );
			$this->ensure_watchdog();
			if ( ! $this->schedule( $id ) ) {
				$this->pause( $repository, $repository->get( $id ), __( 'The import could not be scheduled. Resume it to try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			return $this->status( $id );
		} catch ( \Throwable $error ) {
			return self::error( 'storage', __( 'The job could not be changed. Reload its status and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ), 503 );
		} finally {
			$guard->release();
		}
	}

	/** One bounded step. The session lock also excludes all manual product/connection writes. */
	public function run( $id ) {
		$scope_token = null;
		$guard = new Operation_Lock();
		if ( ! $guard->acquire() ) {
			return; // The recurring watchdog dispatches this durable job again.
		}
		$previous_user = get_current_user_id();
		$repository = $this->repository( $guard );
		$run = null;
		try {
			$run = $repository->get( $id );
			if ( ! $run || ! in_array( $run['status'], array( 'queued', 'running' ), true ) ) {
				return;
			}
			if ( ! empty( $run['stop_requested'] ) ) {
				$repository->save( $id, array( 'status' => 'stopped' ) );
				return;
			}
			$scope_token = \Webkul\MagentoConnector\Core\Connection_Context::enter( $run['connection_id'] );
			if ( is_wp_error( $scope_token ) ) { $this->pause( $repository, $run, $scope_token->get_error_message() ); return; }
			wp_set_current_user( (int) $run['requested_by'] );
			$context = $this->context( $run['snapshot'], $run['connection_id'], $run['scope_key'] );
			if ( is_wp_error( $context ) ) {
				$this->pause( $repository, $run, $context->get_error_message() );
				return;
			}
			$client = Client::from_account( $context['account'] );
			if ( 'product' === $this->entity && ! is_wp_error( $client ) ) {
				$client = $client->for_product_scope( $context['config']['product_scopes']['import'] );
			}
			if ( is_wp_error( $client ) ) {
				$this->pause( $repository, $run, $client->get_error_message() );
				return;
			}
			$repository->save( $id, array( 'status' => 'running', 'started_at' => $run['started_at'] ?: gmdate( 'Y-m-d H:i:s' ) ) );
			$item = $repository->next_item( $id );
			if ( $item ) {
				$this->process_item( $repository, $run, $item, $client, $context, $guard );
			} elseif ( empty( $run['cursor']['discovery_done'] ) ) {
				$this->discover( $repository, $run, $client );
			} else {
				$repository->save( $id, array( 'status' => 'completed', 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			}
		} catch ( \Throwable $error ) {
			if ( $run && $guard->owned() ) {
				try {
					$this->pause( $repository, $repository->get( $id ), __( 'Import processing was interrupted. Review the item details and resume the job.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				} catch ( \Throwable $storage_error ) {
					// Durable processing claims are recovered on the next watchdog step.
				}
			}
		} finally {
			\Webkul\MagentoConnector\Core\Connection_Context::leave( $scope_token );
			try {
				if ( $guard->owned() ) {
					$latest = $repository->get( $id );
					if ( $latest && ! empty( $latest['stop_requested'] ) && in_array( $latest['status'], array( 'queued', 'running' ), true ) ) {
						$repository->save( $id, array( 'status' => 'stopped' ) );
					}
				}
			} finally {
				wp_set_current_user( $previous_user );
				$guard->release();
			}
			$current = $repository->get( $id );
			if ( $current && in_array( $current['status'], array( 'queued', 'running' ), true ) ) {
				$this->schedule( $id );
			}
		}
	}

	private function discover( Import_Job_Repository $repository, array $run, Client $client ) {
		if ( 'page' === $this->entity ) {
			$result = CMS_Job::discover( $repository, $run, $client );
			if ( is_wp_error( $result ) ) {
				$this->pause( $repository, $run, $result->get_error_message() );
			}
			return;
		}
		$cursor = $run['cursor'];
		$mode = $run['snapshot']['mode'];
		if ( isset( $run['snapshot']['identifiers'] ) ) {
			$this->seed_batch( $repository, $run['id'], $run['snapshot'], $cursor );
			return;
		}
		if ( 'selected' === $mode ) {
			foreach ( $run['snapshot']['selections'] as $source ) { $repository->add_item( $run['id'], $source ); }
			$cursor['discovery_done'] = true;
			$repository->save( $run['id'], array( 'cursor' => $cursor, 'total' => count( $run['snapshot']['selections'] ) ) );
			return;
		}
		if ( 'all' !== $mode ) {
			$source = 'id' === $mode ? $client->product_by_id( $run['snapshot']['remote_id'] ) : $client->product( $run['snapshot']['sku'] );
			if ( is_wp_error( $source ) ) {
				$this->pause( $repository, $run, $source->get_error_message() );
				return;
			}
			if ( ! isset( $source['id'], $source['sku'], $source['type_id'] ) || ! is_int( $source['id'] ) || $source['id'] < 1 || ! is_string( $source['type_id'] ) || '' === $source['type_id'] ) {
				$this->pause( $repository, $run, __( 'Magento returned an invalid product identity.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				return;
			}
			$repository->add_item( $run['id'], $source );
			$cursor['discovery_done'] = true;
			$repository->save( $run['id'], array( 'cursor' => $cursor, 'total' => 1 ) );
			return;
		}
		if ( null === $cursor['upper_id'] ) {
			$last = $client->product_page( 0, 0, 1, true );
			if ( is_wp_error( $last ) ) {
				$this->pause( $repository, $run, $last->get_error_message() );
				return;
			}
			$cursor['upper_id'] = empty( $last['items'] ) ? 0 : $last['items'][0]['id'];
			$cursor['discovery_done'] = 0 === $cursor['upper_id'];
			$repository->save( $run['id'], array( 'cursor' => $cursor, 'total' => $last['total_count'] ) );
			return;
		}
		$page = $client->product_page( $cursor['last_id'], $cursor['upper_id'] );
		if ( is_wp_error( $page ) ) {
			$this->pause( $repository, $run, $page->get_error_message() );
			return;
		}
		foreach ( $page['items'] as $source ) {
			$repository->add_item( $run['id'], $source );
			$cursor['last_id'] = $source['id'];
		}
		$cursor['discovery_done'] = count( $page['items'] ) < 50 || $cursor['last_id'] >= $cursor['upper_id'];
		$repository->save( $run['id'], array( 'cursor' => $cursor ) );
	}

	private function process_item( Import_Job_Repository $repository, array $run, array $item, Client $client, array $context, Operation_Lock $guard ) {
		if ( 'page' === $this->entity ) {
			$result = CMS_Job::process( $repository, $run, $item, $client, $context, $guard );
			if ( is_wp_error( $result ) ) {
				$this->pause( $repository, $run, $result->get_error_message() );
			}
			return;
		}
		if ( 'processing' === $item['status'] ) {
			$repository->save_item( $item['id'], array( 'status' => 'failed', 'error_code' => 'interrupted', 'message' => __( 'The previous worker stopped before confirming this item. Review it and use Retry failed; saved identity prevents duplicate products.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
			return;
		}
		$batch = isset( $run['snapshot']['identifiers'] );
		$raw = null;
		if ( $batch && '' === $item['product_type'] ) {
			// Resolve one entry per worker. Pin both identifiers before any write so retries
			// cannot silently follow a SKU that has moved to a different product.
			$raw = 'id' === $run['snapshot']['mode'] ? $client->product_by_id( (int) $item['source_id'] ) : $client->product( $item['sku'] );
			if ( ! is_wp_error( $raw ) && ( ! is_int( $raw['id'] ?? null ) || $raw['id'] < 1 || ! is_string( $raw['type_id'] ?? null ) || '' === $raw['type_id'] ) ) {
				$raw = self::error( 'identity', __( 'Magento returned an invalid product identity.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( is_wp_error( $raw ) ) {
				$this->fail_item( $repository, $run, $item, $raw );
				( new Log_Repository() )->record( $context['account'], 'import', $raw, array( 'sku' => $item['sku'] ) );
				return;
			}
			$identity = array(
				'source_id'    => (string) $raw['id'],
				'sku'          => $raw['sku'],
				'name'         => mb_substr( sanitize_text_field( $raw['name'] ?? '' ), 0, 255 ),
				'product_type' => substr( sanitize_key( $raw['type_id'] ), 0, 32 ),
			);
			$repository->save_item( $item['id'], $identity );
			$item = $identity + $item;
		}
		$eligibility = Product_Sync_Policy::check( $context['account'], 'import', array( 'remote_id' => (int) $item['source_id'] ) );
		if ( is_wp_error( $eligibility ) ) {
			$excluded = 'wkmc_product_excluded' === $eligibility->get_error_code();
			$repository->save_item( $item['id'], array( 'status' => $excluded ? 'skipped' : 'failed', 'outcome' => $excluded ? 'excluded' : '', 'error_code' => $eligibility->get_error_code(), 'message' => sanitize_text_field( $eligibility->get_error_message() ) ) );
			if ( ! $excluded ) { $this->pause( $repository, $run, $eligibility->get_error_message() ); }
			return;
		}
		$repository->save_item( $item['id'], array( 'status' => 'processing', 'attempts' => (int) $item['attempts'] + 1, 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		if ( ! in_array( $item['product_type'], array( 'simple', 'configurable' ), true ) ) {
			$this->skip( $repository, $item['id'], $item['product_type'] );
			return;
		}
		if ( 'selected' === $run['snapshot']['mode'] ) {
			foreach ( $run['snapshot']['selections'] as $source ) {
				if ( (int) $source['id'] === (int) $item['source_id'] ) { $run['snapshot']['product_id'] = (int) $source['local_id']; break; }
			}
		}
		$raw = $raw ?? $client->product( $item['sku'] );
		if ( ! is_wp_error( $raw ) && ( $raw['id'] ?? null ) !== (int) $item['source_id'] ) {
			$raw = self::error( 'identity', __( 'The Magento product identity changed after it was queued. No product was imported.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		if ( ! is_wp_error( $raw ) && isset( $raw['type_id'] ) && ! in_array( $raw['type_id'], array( 'simple', 'configurable' ), true ) ) {
			$this->skip( $repository, $item['id'], $raw['type_id'] );
			return;
		}
		if ( ! is_wp_error( $raw ) && 'simple' === ( $raw['type_id'] ?? '' ) ) {
			$parents = $client->configurable_parents( $raw['id'] );
			if ( is_wp_error( $parents ) ) {
				$raw = $parents;
			} elseif ( count( $parents ) > 1 ) {
				$raw = self::error( 'shared_child', __( 'This Magento child belongs to multiple configurable parents and cannot be imported safely.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
			} elseif ( $parents ) {
				$repository->save_item( $item['id'], array(
					'status' => 'skipped', 'outcome' => 'parent_managed', 'error_code' => '',
					'message' => sprintf( /* translators: %s: Magento parent SKU. */ __( 'This child is imported through configurable parent "%s". Import that parent to create or update its variation.', 'webkul-data-sync-for-magento-and-woocommerce' ), $parents[0]['sku'] ),
				) );
				return;
			}
		}
		$result = $raw;
		if ( ! is_wp_error( $result ) ) {
			$store = $client->store_config();
			if ( is_wp_error( $store ) ) {
				$result = $store;
			} elseif ( ( $store['base_currency_code'] ?? '' ) !== get_woocommerce_currency() ) {
				$result = self::error( 'currency', __( 'Magento base currency must match WooCommerce currency. No currency conversion is performed.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			} else {
				$context['config']['_media_run_id'] = (int) $run['id'];
				$context['config']['_media_item_id'] = (int) $item['id'];
				if ( ! $batch && empty( $run['snapshot']['product_id'] ) && in_array( $run['snapshot']['mode'], array( 'sku', 'id' ), true ) ) {
					$context['config']['_restore_remote_id'] = (int) $item['source_id'];
				}
				$result = ( new Product_Sync() )->import_source( $raw, $context['account'], $context['config'], $store['timezone'] ?? '', $guard, $client, (int) ( $run['snapshot']['product_id'] ?? 0 ) );
			}
		}
		if ( is_wp_error( $result ) ) {
			if ( ( $batch || 'all' === $run['snapshot']['mode'] ) && 'wkmc_import_trashed' === $result->get_error_code() ) {
				$repository->save_item( $item['id'], array( 'status' => 'skipped', 'outcome' => 'trashed', 'error_code' => '', 'message' => $result->get_error_message() ) );
				return;
			}
			$this->fail_item( $repository, $run, $item, $result );
		} else {
			$repository->save_item( $item['id'], array( 'status' => 'done', 'outcome' => $result['outcome'], 'local_id' => $result['product_id'], 'error_code' => '', 'message' => sanitize_text_field( $result['message'] ?? __( 'Product imported successfully.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ) );
		}
		( new Log_Repository() )->record( $context['account'], 'import', $result, array( 'sku' => $item['sku'] ) );
	}

	private function fail_item( Import_Job_Repository $repository, array $run, array $item, \WP_Error $result ) {
		$skipped = Product_Sync_Policy::skippable( $result );
		$repository->save_item( $item['id'], array(
			'status'     => $skipped ? 'skipped' : 'failed',
			'outcome'    => $skipped ? 'excluded' : '',
			'local_id'   => absint( $result->get_error_data()['product_id'] ?? 0 ),
			'error_code' => substr( sanitize_key( $result->get_error_code() ), 0, 64 ),
			'message'    => sanitize_text_field( $result->get_error_message() ),
		) );
		if ( in_array( $result->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429', 'wkmc_queue_currency', 'wkmc_import_forbidden', 'wkmc_import_publish_forbidden' ), true ) ) {
			$this->pause( $repository, $run, $result->get_error_message() );
		}
	}

	private function skip( Import_Job_Repository $repository, $id, $type ) {
		$repository->save_item( $id, array(
			'status' => 'skipped', 'outcome' => 'unsupported', 'error_code' => 'unsupported_type',
			'message' => sprintf( /* translators: %s: Magento product type. */ __( 'Product type "%s" is not supported. Only simple and configurable products can be imported.', 'webkul-data-sync-for-magento-and-woocommerce' ), sanitize_key( $type ) ),
		) );
	}

	private function pause( Import_Job_Repository $repository, array $run, $message ) {
		$cursor = $run['cursor'];
		$cursor['message'] = sanitize_text_field( $message );
		$repository->save( $run['id'], array( 'status' => 'paused', 'cursor' => $cursor ) );
	}

	private static function busy() {
		return self::error( 'busy', __( 'A product or connection operation is in progress. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
	}

	private static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'wkmc_queue_' . $code, $message, array( 'status' => $status ) );
	}
}
