<?php
/** Authenticated linked-record selection, review and job controls. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Deletion;

use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Core\Operation_Lock;
use Webkul\MagentoConnector\Rest\Accounts_Controller;

defined( 'ABSPATH' ) || exit;

final class Controller {
	public function register_routes() {
		register_rest_route( 'wkmc/v1', '/deletions', array(
			'methods' => 'GET,POST',
			'permission_callback' => array( new Accounts_Controller(), 'permissions' ),
			'callback' => array( $this, 'handle' ),
		) );
	}

	public static function matches( $run, $account ) {
		return 'connected' === ( $account['status'] ?? '' ) && $run['connection_id'] === $account['id'] && $run['scope_key'] === $account['store_code'] && $run['revision'] === $account['revision'];
	}

	private function error( $message = '' ) {
		return new \WP_Error( 'wkmc_deletion', $message ?: __( 'Invalid or expired deletion request. Refresh and review the selection again.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 409 ) );
	}

	public function handle( $request ) {
		$guard = new Operation_Lock();
		try {
			$read = 'GET' === $request->get_method();
			if ( ! $read && ! $guard->acquire() ) { return $this->error( __( 'A connector operation is running. Try again shortly.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$input = $read ? $request->get_query_params() : $request->get_json_params();
			$account = ( new Account_Repository() )->get();
			if ( 'connected' !== ( $account['status'] ?? '' ) || ( $input['revision'] ?? null ) !== $account['revision'] ) { return $this->error(); }
			// Opening a listing only reads existing job state. Do not install tables on first view.
			if ( $read && isset( $input['queue'] ) && ! get_option( 'wkmc_delete_schema' ) ) {
				return new \WP_REST_Response( array( 'jobs' => array(), 'more' => false ), 200, array( 'Cache-Control' => 'no-store, private' ) );
			}
			Store::install();
			$result = $read ? $this->listing( $input, $account ) : $this->mutate( $input, $account );
			return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200, array( 'Cache-Control' => 'no-store, private' ) );
		} catch ( \Throwable $error ) {
			return $this->error( __( 'Could not save or load the deletion job. Check the background deletion queue before retrying.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		} finally {
			$guard->release();
		}
	}

	private function listing( $input, $account ) {
		global $wpdb;
		$page = max( 1, (int) ( $input['page'] ?? 1 ) );
		if ( ! empty( $input['job'] ) ) {
			$run = Store::run( $input['job'] );
			if ( ! $run || 'draft' === $run['status'] || ! Links::permitted( $run['entity'] ) || $run['connection_id'] !== $account['id'] || $run['scope_key'] !== $account['store_code'] ) { return $this->error(); }
			// Variations follow their parent's result. Filter the whole group before pagination.
			$filter = $input['result_filter'] ?? '';
			if ( ! in_array( $filter, array( 'done', 'pending', 'failed', 'skipped' ), true ) ) {
				$filter = '';
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count current results using the parent status for each group.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i i JOIN %i p ON p.run_id=i.run_id AND p.local_id=i.root_id
					 WHERE i.run_id=%d AND (%s='' OR p.status=%s)",
					Store::items(), Store::items(), $run['id'], $filter, $filter
				)
			);
			$page = min( $page, max( 1, (int) ceil( $total / 20 ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read live parent outcomes for the selected page of identities.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.local_id,i.remote_id,i.root_id,p.status,p.message
					 FROM %i i JOIN %i p ON p.run_id=i.run_id AND p.local_id=i.root_id
					 WHERE i.run_id=%d AND (%s='' OR p.status=%s)
					 ORDER BY i.root_id,i.local_id LIMIT 20 OFFSET %d",
					Store::items(), Store::items(), $run['id'], $filter, $filter, ( $page - 1 ) * 20
				),
				ARRAY_A
			);
			return array( 'items' => $rows, 'page' => $page, 'more' => $page * 20 < $total );
		}
		if ( ! empty( $input['entity'] ) ) {
			if ( ! Links::permitted( $input['entity'] ) ) { return $this->error( __( 'You cannot delete these records.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			return Links::listing( $account, $input['entity'], sanitize_text_field( $input['search'] ?? '' ), $page );
		}
		$offset = 10 * ( $page - 1 );
		if ( ! isset( $input['queue'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Show the latest persisted deletion runs for this store.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE connection_id=%s AND scope_key=%s AND status<>'draft' ORDER BY id DESC LIMIT 11 OFFSET %d",
					Store::runs(), $account['id'], $account['store_code'], $offset
				),
				ARRAY_A
			);
		} else {
			$entity = $input['queue'];
			if ( ! Links::permitted( $entity ) ) { return array( 'jobs' => array(), 'more' => false ); }
			if ( ! empty( $input['holds'] ) ) {
				// Cleared progress must never make existing sync blocks impossible to release.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Join current prevention flags to completed and interrupted items.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM %i r WHERE connection_id=%s AND scope_key=%s AND entity=%s
						 AND status IN ('completed','dismissed') AND EXISTS
						 (SELECT 1 FROM %i i WHERE i.run_id=r.id AND ((i.status='done' AND r.prevent=1) OR (i.status='failed' AND i.stage<>'')))
						 ORDER BY id DESC LIMIT 11 OFFSET %d",
						Store::runs(), $account['id'], $account['store_code'], $entity, Store::items(), $offset
					),
					ARRAY_A
				);
			} else {
				// Keep unfinished jobs actionable and retain only the latest result on the listing.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Select unfinished runs and the latest outcome in one snapshot.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE connection_id=%s AND scope_key=%s AND entity=%s
						 AND (status IN ('queued','stopped','review') OR (status='completed' AND id=(
						 SELECT MAX(id) FROM %i WHERE connection_id=%s AND scope_key=%s AND entity=%s AND status<>'draft')))
						 ORDER BY (status='queued') DESC, id DESC LIMIT 11 OFFSET %d",
						Store::runs(), $account['id'], $account['store_code'], $entity,
						Store::runs(), $account['id'], $account['store_code'], $entity, $offset
					),
					ARRAY_A
				);
			}
		}
		if ( $wpdb->last_error ) { throw new \RuntimeException(); }
		$jobs = array();
		foreach ( array_slice( $rows, 0, 10 ) as $run ) {
			if ( Links::permitted( $run['entity'] ) ) {
				$jobs[] = Store::summary( $run, max( 1, (int) ( $input[ 'issues_' . $run['id'] ] ?? 1 ) ) );
			}
		}
		return array( 'jobs' => $jobs, 'more' => count( $rows ) > 10 );
	}

	private function mutate( $input, $account ) {
		global $wpdb;
		$action = $input['action'] ?? '';
		if ( 'preview' === $action ) { return $this->preview( $input, $account ); }
		$run = Store::run( $input['id'] ?? 0 );
		if ( ! $run || ! Links::permitted( $run['entity'] ) || $run['connection_id'] !== $account['id'] || $run['scope_key'] !== $account['store_code'] ) { return $this->error(); }
		$id = $run['id'];
		$state = $run['status'];
		if ( 'stop' === $action && 'queued' === $state ) {
			Store::status( $id, 'stopped' );
		} elseif ( 'dismiss' === $action && in_array( $state, array( 'review', 'stopped' ), true ) ) {
			Store::status( $id, 'dismissed' );
		} elseif ( 'release' === $action && in_array( $state, array( 'completed', 'dismissed' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the hold and change run state atomically.
			Store::require_write( $wpdb->update( Store::runs(), array( 'prevent' => 0, 'status' => 'released' ), array( 'id' => $id ) ) );
		} elseif ( get_current_user_id() !== (int) $run['owner_id'] || ! self::matches( $run, $account ) ) {
			return $this->error();
		} elseif ( 'draft' === $state && hash_equals( $run['token'], $input['token'] ?? '' ) && strtotime( $run['created_at'] . ' UTC' ) > time() - HOUR_IN_SECONDS ) {
			if ( 'check' === $action ) { return $this->check( $run, $account ); }
			$summary = Store::summary( $run );
			if ( 'confirm' !== $action || empty( $summary['counts']['pending'] ) || ! empty( $summary['counts']['unchecked'] ) || true !== ( $input['confirmed'] ?? null ) ) { return $this->error(); }
			if ( ( $run['permanent'] || in_array( $run['target'], array( 'remote', 'both', 'cancel' ), true ) ) && true !== ( $input['irreversible'] ?? null ) ) { return $this->error(); }
			if ( Store::overlaps( $run ) ) { return $this->error( __( 'One of these records is already in a deletion job. Review the selection again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$this->start( $id );
		} elseif ( 'resume' === $action && 'stopped' === $state ) {
			$this->start( $id );
		} elseif ( 'retry' === $action && 'review' === $state && true === ( $input['confirmed'] ?? null ) ) {
			// A failed local step after a confirmed remote mutation must never replay the remote call.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reset eligible items without replaying confirmed remote writes.
			Store::require_write( $wpdb->query( $wpdb->prepare(
				"UPDATE %i SET status='pending', message='', stage=CASE WHEN stage IN ('changing','remote_done','unlinking') AND %s IN ('remote','both','cancel') THEN 'remote_done' ELSE '' END WHERE run_id=%d AND status='failed'",
				Store::items(), $run['target'], $id
			) ) );
			$this->start( $id );
		} else {
			return $this->error();
		}
		return Store::summary( Store::run( $id ) );
	}

	private function start( $id ) {
		Store::status( $id, 'queued' );
		try {
			if ( ! as_has_scheduled_action( Worker::HOOK, array(), 'wkmc-delete' ) ) { Worker::schedule(); }
		} catch ( \Throwable $error ) {
			Store::status( $id, 'stopped' );
			throw $error;
		}
	}

	private function preview( $input, $account ) {
		global $wpdb;
		$entity = $input['entity'] ?? '';
		$target = $input['target'] ?? '';
		$force = $input['permanent'] ?? false;
		$prevent = $input['prevent'] ?? true;
		$ids = $input['ids'] ?? array();
		$all = true === ( $input['all'] ?? false );
		$targets = array( 'unlink', 'local' );
		if ( 'orders' === $entity ) { $targets[] = 'cancel'; }
		if ( in_array( $entity, array( 'products', 'coupons', 'customers' ), true ) ) { $targets = array_merge( $targets, array( 'remote', 'both' ) ); }
		if ( ! Links::permitted( $entity ) || ! in_array( $target, $targets, true ) || ! is_bool( $force ) || ! is_bool( $prevent ) || ! is_array( $ids ) || $all === (bool) $ids || count( $ids ) > 5000 ) { return $this->error(); }
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) { return $this->error(); }
		}
		$local = in_array( $target, array( 'local', 'both' ), true );
		if ( ( $force && ! $local ) || ( $local && 'customers' === $entity && ! $force ) ) { return $this->error(); }
		if ( $all && ! is_string( $input['search'] ?? null ) ) { return $this->error(); }
		if ( ! Links::available( $entity ) ) { return $this->error(); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Expire only old drafts and their items in one statement.
		$wpdb->query( $wpdb->prepare( "DELETE r,i FROM %i r LEFT JOIN %i i ON i.run_id=r.id WHERE r.status='draft' AND r.created_at<%s", Store::runs(), Store::items(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Store the immutable selection settings for this preview.
		Store::require_write( $wpdb->insert( Store::runs(), array(
			'connection_id' => $account['id'], 'revision' => $account['revision'], 'scope_key' => $account['store_code'],
			'owner_id' => get_current_user_id(), 'entity' => $entity, 'target' => $target, 'status' => 'draft',
			'permanent' => (int) $force, 'prevent' => (int) ( 'cancel' !== $target && $prevent ),
			'token' => wp_generate_uuid4(), 'created_at' => gmdate( 'Y-m-d H:i:s' ),
		) ) );
		$id = $wpdb->insert_id;
		// Freeze even an all-pages selection before review. Later arrivals cannot join a confirmed job.
		$count = Links::freeze( $id, $account, $entity, $all ? sanitize_text_field( $input['search'] ) : '', $ids );
		if ( ! $count || ( $all && isset( $input['total'] ) && (int) $input['total'] !== $count ) || ( ! $all && count( $ids ) !== $count ) ) { return $this->error( __( 'Some links changed or are unavailable. Reload the records and select again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return $this->check( Store::run( $id ), $account );
	}

	/** Bound preview work per request. No connector or native records change during review. */
	private function check( $run, $account ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Review only the next unchecked batch from the current draft.
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id=%d AND status='unchecked' ORDER BY local_id LIMIT 25", Store::items(), $run['id'] ), ARRAY_A );
		foreach ( $items as $item ) {
			try {
				$plan = Links::inspect( $run, $item, $account );
				foreach ( $plan['members'] as $id => $member ) {
					if ( (int) $item['root_id'] !== $id ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist the variation under its parent in the deletion plan.
						Store::require_write( $wpdb->replace( Store::items(), array( 'run_id' => $run['id'], 'root_id' => $item['root_id'], 'local_id' => $id, 'remote_id' => $member['link']['remote_id'], 'status' => 'variation' ) ) );
					}
				}
				Store::save( $item, array( 'status' => 'pending', 'fingerprint' => $plan['fingerprint'] ) );
			} catch ( \DomainException $error ) {
				Store::save( $item, array( 'status' => 'skipped', 'message' => Store::issue_message( $error ) ) );
			}
		}
		return Store::summary( $run );
	}
}
