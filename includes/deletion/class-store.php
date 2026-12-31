<?php
/** Persistent, site-local deletion plans and synchronization holds. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Deletion;

defined( 'ABSPATH' ) || exit;

final class Store {
	public static function runs() {
		global $wpdb;
		return $wpdb->prefix . 'wkmc_delete_runs';
	}

	public static function items() {
		global $wpdb;
		return $wpdb->prefix . 'wkmc_delete_items';
	}

	public static function install() {
		global $wpdb;
		if ( get_option( 'wkmc_delete_schema' ) ) { return; }
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::runs() . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			connection_id varchar(36) NOT NULL,
			scope_key varchar(32) NOT NULL,
			revision varchar(64) NOT NULL,
			owner_id bigint unsigned NOT NULL,
			entity varchar(16) NOT NULL,
			target varchar(12) NOT NULL,
			permanent tinyint unsigned NOT NULL,
			prevent tinyint unsigned NOT NULL,
			status varchar(16) NOT NULL,
			token varchar(36) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY history (connection_id,scope_key,id),
			KEY active (status,id)
		) $charset;" );
		dbDelta( 'CREATE TABLE ' . self::items() . " (
			run_id bigint unsigned NOT NULL,
			root_id bigint unsigned NOT NULL,
			local_id bigint unsigned NOT NULL,
			remote_id bigint unsigned NOT NULL,
			fingerprint char(64) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT 'unchecked',
			stage varchar(16) NOT NULL DEFAULT '',
			message varchar(512) NOT NULL DEFAULT '',
			PRIMARY KEY  (run_id,local_id),
			KEY pending (run_id,status,root_id),
			KEY remote_id (remote_id,run_id),
			KEY local_id (local_id,run_id)
		) $charset;" );
		foreach ( array( self::runs(), self::items() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify that both connector tables exist immediately after dbDelta.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				throw new \RuntimeException();
			}
		}
		update_option( 'wkmc_delete_schema', 1, false );
	}

	public static function require_write( $result ) {
		if ( ! $result ) { throw new \RuntimeException(); }
	}

	public static function run( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check current owner and status before accepting job commands.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', self::runs(), $id ), ARRAY_A );
	}

	public static function status( $id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist a deletion run transition in the connector table.
		self::require_write( $wpdb->update( self::runs(), array( 'status' => $status ), array( 'id' => $id ) ) );
	}

	/** The admin UI renders stored issues as plain text, including quotes and ampersands. */
	public static function issue_message( \DomainException $error ) {
		return wp_strip_all_tags( wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	}

	public static function save( $item, $values ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checkpoint an individual deletion before continuing.
		self::require_write( $wpdb->update( self::items(), $values, array( 'run_id' => $item['run_id'], 'local_id' => $item['local_id'] ) ) );
	}

	/** A group has one actionable parent and zero or more indexed variation identities. */
	public static function blocked( $account, $entity, $local, $remote, $except = 0 ) {
		global $wpdb;
		if ( ! get_option( 'wkmc_delete_schema' ) || ( ! $local && ! $remote ) ) { return false; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Honor newly created and released synchronization holds immediately.
		$found = $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM %i i JOIN %i r ON r.id=i.run_id JOIN %i p ON p.run_id=i.run_id AND p.local_id=i.root_id
			WHERE r.connection_id=%s AND r.scope_key=%s AND r.entity=%s AND r.id<>%d
			AND (i.local_id=%d OR i.remote_id=%d) AND r.status<>'draft'
			AND ((p.status='pending' AND r.status IN ('queued','stopped')) OR (p.status='done' AND r.prevent=1)
			OR (p.status='failed' AND ((p.stage<>'' AND r.status<>'released') OR r.status NOT IN ('dismissed','released')))) LIMIT 1",
			self::items(), self::runs(), self::items(), $account['id'], $account['store_code'], $entity, $except, $local, $remote
		) );
		return $wpdb->last_error || (bool) $found;
	}

	public static function product_allowed( $allowed, $account, $direction, $identity ) {
		if ( true !== $allowed ) { return $allowed; }
		return ! self::blocked( $account, 'products', $identity['local_id'] ?? 0, $identity['remote_id'] ?? 0 );
	}

	/** Two independently reviewed plans must not reserve the same identity. */
	public static function overlaps( $run ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check active reservations under the lock before confirming the plan.
		$found = $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM %i i JOIN %i root ON root.run_id=i.run_id AND root.local_id=i.root_id
			JOIN %i other ON (other.local_id=i.local_id OR other.remote_id=i.remote_id)
			JOIN %i parent ON parent.run_id=other.run_id AND parent.local_id=other.root_id
			JOIN %i r ON r.id=other.run_id
			WHERE i.run_id=%d AND root.status='pending' AND other.run_id<>i.run_id
			AND r.connection_id=%s AND r.scope_key=%s AND r.entity=%s
			AND r.status IN ('queued','stopped','review') AND parent.status IN ('pending','failed') LIMIT 1",
			self::items(), self::items(), self::items(), self::items(), self::runs(), $run['id'], $run['connection_id'], $run['scope_key'], $run['entity']
		) );
		return $wpdb->last_error || (bool) $found;
	}

	public static function summary( $run, $page = 1 ) {
		global $wpdb;
		$id = $run['id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read current job counts for confirmation and progress polling.
		$counts = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) AS n FROM %i WHERE run_id=%d GROUP BY status', self::items(), $id ), ARRAY_A );
		if ( ! $counts ) { throw new \RuntimeException(); }
		$info = array_intersect_key( $run, array_flip( array( 'id', 'entity', 'target', 'status', 'created_at', 'permanent', 'prevent' ) ) );
		$info['counts'] = array_map( 'intval', array_column( $counts, 'n', 'status' ) );
		$info['mine'] = get_current_user_id() === (int) $run['owner_id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Review the latest failed and skipped items for this job.
		$info['issues'] = $wpdb->get_results( $wpdb->prepare( "SELECT local_id,remote_id,status,stage,message FROM %i WHERE run_id=%d AND status IN ('failed','skipped') ORDER BY local_id LIMIT 10 OFFSET %d", self::items(), $id, 10 * ( $page - 1 ) ), ARRAY_A );
		if ( 'draft' === $run['status'] ) {
			$info['token'] = $run['token'];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only currently pending draft identities may appear in the sample.
			$info['sample'] = $wpdb->get_results( $wpdb->prepare( "SELECT local_id,remote_id FROM %i WHERE run_id=%d AND status='pending' ORDER BY local_id LIMIT 10", self::items(), $id ), ARRAY_A );
		}
		return $info;
	}
}
