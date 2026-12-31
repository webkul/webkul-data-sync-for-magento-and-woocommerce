<?php
/**
 * Durable import jobs and bounded product details.
 *
 * @package Webkul\MagentoConnector
 */
namespace Webkul\MagentoConnector\Sync;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Operation_Lock;

/** All mutations require the shared live database-session guard. */
final class Import_Job_Repository {
	private $guard;
	private $runs;
	private $items;
	private $entity;
	private $direction;

	public function __construct( ?Operation_Lock $guard = null, $entity = 'product', $direction = 'import' ) {
		global $wpdb;
		$this->guard = $guard;
		if ( ! in_array( $entity, array( 'product', 'page', 'category' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported import entity.' );
		}
		if ( ! in_array( $direction, array( 'import', 'export' ), true ) || ( 'export' === $direction && ! in_array( $entity, array( 'product', 'category' ), true ) ) ) { throw new \InvalidArgumentException( 'Unsupported job direction.' ); }
		$this->direction = $direction;
		$this->entity = $entity;
		$this->runs = $wpdb->prefix . 'wkmc_sync_runs';
		$this->items = $wpdb->prefix . 'wkmc_sync_items';
	}

	private function writable() {
		if ( ! $this->guard || ! $this->guard->owned() ) {
			throw new \RuntimeException( 'Import queue ownership lost.' );
		}
	}

	private function checked( $result ) {
		if ( false === $result ) {
			throw new \RuntimeException( 'Import queue persistence failed.' );
		}
		return $result;
	}

	public function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reload the cursor and stop flag from the live queue.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND entity_type = %s AND direction = %s", $this->runs, $id, $this->entity, $this->direction ), ARRAY_A );
		if ( $row ) {
			$row['snapshot'] = json_decode( $row['settings_snapshot'], true );
			$row['cursor'] = json_decode( $row['sync_cursor'], true );
		}
		return $row;
	}

	public function latest( array $account ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The latest run can change or be dismissed between polls.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE connection_id = %s AND scope_key = %s AND entity_type = %s AND direction = %s ORDER BY (status IN ('queued','running')) DESC, id DESC LIMIT 1", $this->runs, $account['id'] ?? '', $account['store_code'] ?? '', $this->entity, $this->direction ) );
		$run = $id ? $this->get( $id ) : null;
		// Keep the latest completed job as a tombstone so older results do not reappear.
		return $run && ! empty( $run['cursor']['dismissed'] ) ? null : $run;
	}

	public function active( $account = null ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An outdated active run could allow duplicate dispatch.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE entity_type=%s AND direction=%s AND status IN ('queued','running')
				 AND (%d=0 OR (connection_id=%s AND scope_key=%s)) ORDER BY id LIMIT 1",
				$this->runs, $this->entity, $this->direction, (int) is_array( $account ), $account['id'] ?? '', $account['store_code'] ?? ''
			)
		);
		return $id ? $this->get( $id ) : null;
	}

	/** Recover dispatch independently for each persisted connection. */
	public function active_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Recover the oldest live job per connection and scope.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT MIN(id) FROM %i WHERE entity_type = %s AND direction = %s AND status IN ('queued','running') GROUP BY connection_id, scope_key ORDER BY MIN(id) LIMIT 100", $this->runs, $this->entity, $this->direction ) ) );
	}

	public function create( array $account, array $snapshot ) {
		global $wpdb;
		$this->writable();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Store the run snapshot in the connector queue.
		$this->checked( $wpdb->insert( $this->runs, array(
			'connection_id' => $account['id'],
			'scope_key' => $account['store_code'],
			'entity_type' => $this->entity,
			'direction' => $this->direction,
			'status' => 'queued',
			'requested_by' => get_current_user_id(),
			'settings_snapshot' => wp_json_encode( $snapshot ),
			'sync_cursor' => wp_json_encode( array( 'last_id' => 0, 'upper_id' => null, 'discovery_done' => false, 'message' => '' ) ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		) ) );
		return (int) $wpdb->insert_id;
	}

	public function save( $id, array $fields ) {
		global $wpdb;
		$this->writable();
		if ( isset( $fields['cursor'] ) ) {
			$fields['sync_cursor'] = wp_json_encode( $fields['cursor'] );
			unset( $fields['cursor'] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist the guarded cursor update before scheduling more work.
		$this->checked( $wpdb->update( $this->runs, $fields, array( 'id' => $id ) ) );
	}

	/** Insert idempotently before advancing discovery; an interrupted page is safe to repeat. */
	public function add_item( $run_id, array $source, $key = null ) {
		global $wpdb;
		$this->writable();
		$key = $key ?? 'id:' . $source['id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the durable item key when replaying discovery.
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id = %d AND item_key = %s', $this->items, $run_id, $key ) );
		if ( $existing ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist the discovered item before advancing the cursor.
		$this->checked( $wpdb->insert( $this->items, array(
			'run_id' => $run_id,
			'item_key' => $key,
			'source_id' => (string) $source['id'],
			'sku' => $source['sku'],
			'name' => mb_substr( sanitize_text_field( $source['name'] ?? '' ), 0, 255 ),
			'product_type' => substr( sanitize_key( $source['type_id'] ), 0, 32 ),
			'status' => 'queued',
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		) ) );
	}

	public function next_item( $run_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Workers must resume interrupted items before picking new ones.
		$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %d AND status IN ('processing','queued') ORDER BY (status = 'processing') DESC, id ASC LIMIT 1", $this->items, $run_id ), ARRAY_A );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Queue item could not be read.' ); }
		return $item;
	}

	public function save_item( $id, array $fields ) {
		global $wpdb;
		$this->writable();
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checkpoint the item in the connector queue.
		$this->checked( $wpdb->update( $this->items, $fields, array( 'id' => $id ) ) );
	}

	/** A stop signal may be set while the worker owns the product lock; it cannot mutate products. */
	public function request_stop( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Set the stop flag atomically while the worker owns the lock.
		$this->checked( $wpdb->query( $wpdb->prepare( "UPDATE %i SET stop_requested = 1 WHERE id = %d AND status IN ('queued','running')", $this->runs, $id ) ) );
	}

	public function retry( $run_id ) {
		global $wpdb;
		$this->writable();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Requeue only eligible failures in one guarded update.
		$this->checked( $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'queued', outcome = '', error_code = '', message = '', locked_at = NULL WHERE run_id = %d AND status = 'failed' AND COALESCE(error_code,'') <> 'wkmc_export_job_interrupted'", $this->items, $run_id ) ) );
	}

	/** Public, credential-free state. Aggregate from durable items rather than fallible counters. */
	public function view( array $run, $page = 1, $filter = '' ) {
		global $wpdb;
		$counts = array_fill_keys( array( 'created', 'updated', 'recovered', 'skipped', 'failed', 'queued', 'processing' ), 0 );
		$can_retry = false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compute current progress and retry eligibility together.
		$groups = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status,outcome,COUNT(*) AS count,
				 MAX(status='failed' AND COALESCE(error_code,'') <> 'wkmc_export_job_interrupted') AS retryable
				 FROM %i WHERE run_id=%d GROUP BY status,outcome",
				$this->items, $run['id']
			),
			ARRAY_A
		);
		foreach ( $groups as $group ) {
			$can_retry = $can_retry || ! empty( $group['retryable'] );
			$key = 'done' === $group['status'] ? $group['outcome'] : $group['status'];
			if ( isset( $counts[ $key ] ) ) {
				$counts[ $key ] += (int) $group['count'];
			}
		}
		$total = array_sum( $counts );
		// Use the same status/outcome rule as the counters, before applying the page limit.
		$images = 'product' === $this->entity ? new Media_Repository() : null;
		$media = $images ? $images->summary( (int) $run['id'], $this->direction ) : null;
		$bucket = $images && in_array( $filter, array( 'images_pending', 'images_completed', 'images_incomplete' ), true ) ? substr( $filter, 7 ) : '';
		$matched = $total;
		$completed = 'completed' === $filter;
		$specific = is_string( $filter ) && isset( $counts[ $filter ] );
		if ( $bucket ) {
			$matched = $media[ $bucket ];
		} elseif ( $completed ) {
			$matched = $counts['created'] + $counts['updated'] + $counts['recovered'];
		} elseif ( $specific ) {
			$matched = $counts[ $filter ];
		}
		$page = min( max( 1, (int) $page ), max( 1, (int) ceil( $matched / 20 ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Filter current queue outcomes before pagination.
		$rows = $bucket ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE run_id=%d
				 AND (%d=0 OR (status='done' AND outcome IN ('created','updated','recovered')))
				 AND (%d=0 OR (CASE WHEN status='done' THEN outcome ELSE status END)=%s)
				 ORDER BY id ASC LIMIT 20 OFFSET %d",
				$this->items, $run['id'], (int) $completed, (int) $specific, $specific ? $filter : '', ( $page - 1 ) * 20
			),
			ARRAY_A
		);
		$items = $bucket ? $images->results( (int) $run['id'], $this->direction, $bucket, $page ) : array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'id' => (int) $row['id'], 'remote_id' => (int) ( 'export' === $this->direction ? $row['local_id'] : $row['source_id'] ),
				'sku' => $row['sku'], 'name' => $row['name'], 'type' => $row['product_type'],
				'status' => $row['status'], 'outcome' => $row['outcome'],
				'message' => $row['message'] ?? '', 'product_id' => (int) ( 'export' === $this->direction ? $row['source_id'] : $row['local_id'] ),
			);
		}
		$processed = $total - $counts['queued'] - $counts['processing'];
		return array_merge( $counts, array(
			'media' => $media,
			'entity_type' => $this->entity, 'direction' => $this->direction,
			'id' => (int) $run['id'], 'mode' => $run['snapshot']['mode'], 'status' => ! empty( $run['stop_requested'] ) && in_array( $run['status'], array( 'queued', 'running' ), true ) ? 'stopping' : $run['status'],
			'message' => $run['cursor']['message'] ?? '',
			'discovery_done' => ! empty( $run['cursor']['discovery_done'] ),
			'total' => ! empty( $run['cursor']['discovery_done'] ) ? $total : max( $total, (int) $run['total'] ),
			'processed' => $processed, 'items' => $items, 'items_total' => $matched, 'page' => $page, 'per_page' => 20,
			'can_resume' => in_array( $run['status'], array( 'paused', 'stopped' ), true ),
			'can_retry' => $can_retry && ! in_array( $run['status'], array( 'queued', 'running' ), true ),
		) );
	}
}
