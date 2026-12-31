<?php
/** Durable bounded image work and independent ownership links. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Operation_Lock;

final class Media_Repository {
	private $guard;
	private $jobs;
	private $links_table;

	public function __construct( ?Operation_Lock $guard = null ) {
		global $wpdb;
		$this->guard = $guard;
		$this->jobs = $wpdb->prefix . 'wkmc_media_jobs';
		$this->links_table = $wpdb->prefix . 'wkmc_media_links';
	}

	private function writable() { if ( ! $this->guard || ! $this->guard->owned() ) { throw new \RuntimeException( 'Media operation ownership lost.' ); } }
	private function checked( $result ) { if ( false === $result ) { throw new \RuntimeException( 'Media storage failed.' ); } return $result; }
	private function decode( $row ) {
		if ( $row ) { $row['data'] = json_decode( $row['payload'], true ); unset( $row['payload'] ); if ( ! is_array( $row['data'] ) ) { throw new \RuntimeException( 'Invalid media state.' ); } }
		return $row;
	}

	public function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Workers reload the latest image checkpoint after each write.
		return $this->decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', $this->jobs, $id ), ARRAY_A ) );
	}

	public static function target( array $account, $direction, $sku ) { return hash( 'sha256', strtolower( rtrim( $account['base_url'], '/' ) ) . ':' . $account['store_code'] . ':' . $direction . ':' . $sku ); }
	public function pending( array $account, $direction, $sku ) {
		global $wpdb;
		if ( empty( $account['base_url'] ) ) { return null; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An active image intent can change between worker requests.
		return $this->decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE active_key=%s', $this->jobs, self::target( $account, $direction, $sku ) ), ARRAY_A ) );
	}
	private static function owner( array $job ) { return hash( 'sha256', $job['connection_id'] . ':' . $job['scope_key'] . ':' . $job['direction'] . ':' . $job['local_id'] . ':' . $job['remote_id'] ); }

	public function prepare( array $account, $direction, $sku, $remote_id, $local_id, array $config, $mapping_revision ) {
		global $wpdb;
		$this->writable();
		$key = self::target( $account, $direction, $sku );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the live unique key before reserving a media job.
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE active_key=%s', $this->jobs, $key ) ) ) { return Media_Policy::error( 'active', __( 'Resolve, retry or cancel the existing image operation before starting another product operation.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$data = array( 'policy' => $config['images'][ $direction ], 'connection_revision' => $account['revision'], 'mapping_revision' => $mapping_revision, 'base_url' => $account['base_url'], 'items' => array(), 'stage' => 'discover', 'token' => wp_generate_uuid4(), 'confirmed' => false, 'conflicts' => 0 );
		$data['product_scope'] = $config['product_scopes'][ $direction ] ?? '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist the media intent before mutating a product.
		$this->checked( $wpdb->insert( $this->jobs, array( 'run_id' => (int) ( $config['_media_run_id'] ?? 0 ), 'item_id' => (int) ( $config['_media_item_id'] ?? 0 ), 'active_key' => $key, 'target_key' => $key, 'connection_id' => $account['id'], 'scope_key' => $account['store_code'], 'direction' => $direction, 'sku' => $sku, 'local_id' => $local_id, 'remote_id' => $remote_id, 'requested_by' => get_current_user_id(), 'status' => 'waiting_product', 'payload' => wp_json_encode( $data ), 'message' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ) );
		return $this->get( $wpdb->insert_id );
	}

	public function save( array $job, array $fields ) {
		global $wpdb;
		$this->writable();
		if ( isset( $fields['data'] ) ) { $fields['payload'] = wp_json_encode( $fields['data'] ); unset( $fields['data'] ); }
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checkpoint the guarded job in the connector table.
		$this->checked( $wpdb->update( $this->jobs, $fields, array( 'id' => $job['id'] ) ) );
		return $this->get( $job['id'] );
	}

	public static function unresolved( array $job ) {
		if ( ! empty( $job['data']['assignment_intent'] ) ) { return true; }
		foreach ( $job['data']['items'] ?? array() as $item ) { if ( ! empty( $item['intent'] ) ) { return true; } }
		return false;
	}

	public function finish( array $job, $status, $message = '' ) {
		$job = $this->get( $job['id'] );
		if ( self::unresolved( $job ) ) { return Media_Policy::error( 'uncertain', __( 'An image write has an uncertain outcome. Reconcile it before cancelling or restarting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return $this->save( $job, array( 'status' => $status, 'message' => $message, 'active_key' => null ) );
	}

	public function active( $limit = 20 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dispatch only jobs that are still active.
		return $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('queued','processing','reconciling','waiting_product') ORDER BY updated_at,id LIMIT %d", $this->jobs, $limit ) );
	}

	/** Group by the source product and discard cancellations only after selecting the latest job. */
	public function summary( $run_id, $direction = 'import' ) {
		global $wpdb;
		$result = array( 'total' => 0, 'pending' => 0, 'completed' => 0, 'incomplete' => 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Aggregate the latest job per product while workers advance.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT CASE WHEN status='completed' THEN 'completed'
				             WHEN status IN ('incomplete','uncertain','paused') THEN 'incomplete'
				             ELSE 'pending' END AS bucket, COUNT(*) AS amount
				 FROM %i WHERE id IN (SELECT MAX(id) FROM %i WHERE run_id=%d AND direction=%s GROUP BY %i)
				 AND status <> 'cancelled' GROUP BY bucket",
				$this->jobs, $this->jobs, $run_id, $direction, 'export' === $direction ? 'local_id' : 'remote_id'
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$result[ $row['bucket'] ] = (int) $row['amount'];
			$result['total'] += (int) $row['amount'];
		}
		return $result;
	}

	public function results( $run_id, $direction, $bucket, $page ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Paginate current image results for the selected run.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,sku,remote_id,local_id AS product_id,message
				 FROM %i WHERE id IN (SELECT MAX(id) FROM %i WHERE run_id=%d AND direction=%s GROUP BY %i)
				 AND status <> 'cancelled'
				 AND (CASE WHEN status='completed' THEN 'completed'
				           WHEN status IN ('incomplete','uncertain','paused') THEN 'incomplete'
				           ELSE 'pending' END)=%s ORDER BY id LIMIT 20 OFFSET %d",
				$this->jobs, $this->jobs, $run_id, $direction, 'export' === $direction ? 'local_id' : 'remote_id',
				$bucket, ( $page - 1 ) * 20
			),
			ARRAY_A
		);
		foreach ( $rows as &$row ) {
			$row['status'] = 'images_' . $bucket;
		}
		return $rows;
	}

	public function latest( array $account, $local_id = 0, $limit = 30, $page = 1 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Active work must sort ahead of completed jobs immediately.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE connection_id=%s AND scope_key=%s
				 AND (%d=0 OR local_id=%d OR local_id IN (SELECT ID FROM %i WHERE post_parent=%d AND post_type='product_variation'))
				 ORDER BY (active_key IS NOT NULL) DESC,id DESC LIMIT %d OFFSET %d",
				$this->jobs, $account['id'] ?? '', $account['store_code'] ?? '',
				(int) (bool) $local_id, $local_id, $wpdb->posts, $local_id, $limit, ( max( 1, $page ) - 1 ) * $limit
			),
			ARRAY_A
		);
		return array_map( array( $this, 'decode' ), $rows );
	}

	public function links( array $job ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read current image ownership before changing assignments.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_key,payload FROM %i WHERE owner_key=%s', $this->links_table, self::owner( $job ) ), ARRAY_A );
		$result = array();
		foreach ( $rows as $row ) { $value = json_decode( $row['payload'], true ); if ( is_array( $value ) ) { $result[ $row['source_key'] ] = $value; } }
		return $result;
	}

	public function save_link( array $job, $source, array $data ) {
		global $wpdb;
		$this->writable();
		$owner = self::owner( $job );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Upsert image ownership atomically on the connector key.
		$this->checked( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (link_key,owner_key,source_key,payload,updated_at) VALUES (%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_at=VALUES(updated_at)', $this->links_table, hash( 'sha256', $owner . ':' . $source ), $owner, (string) $source, wp_json_encode( $data ), gmdate( 'Y-m-d H:i:s' ) ) ) );
	}
}
