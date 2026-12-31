<?php
/** Resolve exact linked records independently of which extensions are running. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Deletion;

defined( 'ABSPATH' ) || exit;

final class Links {
	const CAPS = array(
		'products' => 'delete_products',
		'pages' => 'delete_pages',
		'orders' => 'delete_shop_orders',
		'customers' => 'delete_users',
		'coupons' => 'delete_shop_coupons',
	);

	public static function permitted( $entity ) {
		return is_string( $entity ) && isset( self::CAPS[ $entity ] ) && current_user_can( 'manage_woocommerce' ) && current_user_can( self::CAPS[ $entity ] );
	}

	private static function catalog( $entity ) {
		return in_array( $entity, array( 'products', 'pages' ), true );
	}

	private static function table( $entity ) {
		global $wpdb;
		return $wpdb->prefix . ( self::catalog( $entity ) ? 'wkmc_object_map' : 'wkmc_pro_entity_links' );
	}

	/** Bind the two scope columns and their values for the selected link table. */
	private static function scope_args( $account, $entity ) {
		if ( self::catalog( $entity ) ) {
			return array( self::table( $entity ), $account['id'], 'entity_type', rtrim( $entity, 's' ), 'scope_key', $account['store_code'] );
		}
		return array( self::table( $entity ), $account['id'], 'entity', $entity, 'state', 'ready' );
	}

	public static function available( $entity ) {
		return self::catalog( $entity ) || get_option( 'wkmc_pro_commerce_schema' );
	}

	public static function listing( $account, $entity, $search, $page ) {
		global $wpdb;
		if ( ! self::available( $entity ) ) {
			return array( 'items' => array(), 'total' => 0 );
		}
		$local = ctype_digit( $search ) ? $search : 0;
		$offset = 20 * ( $page - 1 );
		$items = array();
		if ( self::catalog( $entity ) ) {
			$type = rtrim( $entity, 's' );
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count current top-level links for the deletion preview.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i m JOIN %i p ON p.ID=m.local_id AND p.post_type=%s
					 WHERE m.connection_id=%s AND m.entity_type=%s AND m.scope_key=%s AND m.local_id>0 AND m.remote_id>0
					 AND (%s='' OR m.local_id=%d OR m.remote_id=%s OR m.sku LIKE %s OR p.post_title LIKE %s)",
					self::table( $entity ), $wpdb->posts, $type, $account['id'], $type, $account['store_code'], $search, $local, $search, $like, $like
				)
			);
			if ( $total ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Join live post titles to the scoped connector links.
				$items = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.local_id,m.remote_id,p.post_title AS label,m.sku FROM %i m JOIN %i p ON p.ID=m.local_id AND p.post_type=%s
						 WHERE m.connection_id=%s AND m.entity_type=%s AND m.scope_key=%s AND m.local_id>0 AND m.remote_id>0
						 AND (%s='' OR m.local_id=%d OR m.remote_id=%s OR m.sku LIKE %s OR p.post_title LIKE %s)
						 ORDER BY m.local_id DESC LIMIT 20 OFFSET %d",
						self::table( $entity ), $wpdb->posts, $type, $account['id'], $type, $account['store_code'], $search, $local, $search, $like, $like, $offset
					),
					ARRAY_A
				);
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count only commerce links that are still ready.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i m WHERE m.connection_id=%s AND m.entity=%s AND m.state='ready'
					 AND m.local_id>0 AND m.remote_id>0 AND (%s='' OR m.local_id=%d OR m.remote_id=%s)",
					self::table( $entity ), $account['id'], $entity, $search, $local, $search
				)
			);
			if ( $total ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- List current eligible links from the commerce table.
				$items = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.local_id,m.remote_id FROM %i m WHERE m.connection_id=%s AND m.entity=%s AND m.state='ready'
						 AND m.local_id>0 AND m.remote_id>0 AND (%s='' OR m.local_id=%d OR m.remote_id=%s)
						 ORDER BY m.local_id DESC LIMIT 20 OFFSET %d",
						self::table( $entity ), $account['id'], $entity, $search, $local, $search, $offset
					),
					ARRAY_A
				);
			}
		}
		if ( $wpdb->last_error ) { throw new \RuntimeException(); }
		return compact( 'items', 'total' );
	}

	/** Freeze the reviewed set in one statement. Explicit IDs always take precedence over search. */
	public static function freeze( $run_id, $account, $entity, $search, $ids ) {
		global $wpdb;
		$search = $ids ? '' : $search;
		$local = ctype_digit( $search ) ? $search : 0;
		// The all-pages case skips the ID predicate but still needs a nonempty IN list.
		$explicit = (int) (bool) $ids;
		$ids = $ids ? array_values( $ids ) : array( 0 );
		if ( self::catalog( $entity ) ) {
			$type = rtrim( $entity, 's' );
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$args = array_merge(
				array( Store::items(), $run_id, self::table( $entity ), $wpdb->posts, $type, $account['id'], $type, $account['store_code'], $search, $local, $search, $like, $like, $explicit ),
				$ids
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Freeze all matching catalog identities in one insert.
			return $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (run_id,root_id,local_id,remote_id)
					 SELECT %d,m.local_id,m.local_id,m.remote_id FROM %i m JOIN %i p ON p.ID=m.local_id AND p.post_type=%s
					 WHERE m.connection_id=%s AND m.entity_type=%s AND m.scope_key=%s AND m.local_id>0 AND m.remote_id>0
					 AND (%s='' OR m.local_id=%d OR m.remote_id=%s OR m.sku LIKE %s OR p.post_title LIKE %s)
					 AND (%d=0 OR m.local_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . '))',
					$args
				)
			);
		}
		$args = array_merge( array( Store::items(), $run_id, self::table( $entity ), $account['id'], $entity, $search, $local, $search, $explicit ), $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Freeze ready commerce identities in one insert.
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (run_id,root_id,local_id,remote_id)
				 SELECT %d,m.local_id,m.local_id,m.remote_id FROM %i m WHERE m.connection_id=%s AND m.entity=%s AND m.state='ready'
				 AND m.local_id>0 AND m.remote_id>0 AND (%s='' OR m.local_id=%d OR m.remote_id=%s)
				 AND (%d=0 OR m.local_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . '))',
				$args
			)
		);
	}

	public static function local( $run ) {
		return in_array( $run['target'], array( 'local', 'both' ), true );
	}

	/** Check the authoritative order store without filtering out trash or custom statuses. */
	private static function has_orders( $id ) {
		global $wpdb;
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Deletion must check the authoritative order table across all statuses.
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE customer_id=%d LIMIT 1', $wpdb->prefix . 'wc_orders', $id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Include legacy order history regardless of post status.
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key='_customer_user' AND meta_value=%s LIMIT 1", $wpdb->postmeta, (string) $id ) );
		}
		return $wpdb->last_error || (bool) $found;
	}

	/** Verify ownership, object capabilities, and the complete native WooCommerce cascade. */
	public static function inspect( $run, $item, $account ) {
		global $wpdb;
		$entity = $run['entity'];
		$root = (int) $item['local_id'];
		$invalid = __( 'The record, permissions or ownership changed. Review its link.', 'webkul-data-sync-for-magento-and-woocommerce' );
		if ( ! self::permitted( $entity ) ) { throw new \DomainException( esc_html( $invalid ) ); }
		if ( self::local( $run ) && ! $run['permanent'] && ! EMPTY_TRASH_DAYS ) {
			throw new \DomainException( esc_html__( 'Trash is disabled. Permanent deletion requires separate confirmation.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$ids = array( $root );
		if ( 'products' === $entity ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the complete variation cascade including trashed children.
			$children = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='product_variation' AND post_parent=%d ORDER BY ID", $wpdb->posts, $root ) );
			if ( $wpdb->last_error ) { throw new \RuntimeException(); }
			$ids = array_merge( $ids, array_map( 'intval', $children ) );
		}
		$args = array_merge( self::scope_args( $account, $entity ), $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the current scoped identities before any destructive action.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.* FROM %i m WHERE m.connection_id=%s AND m.%i=%s AND m.%i=%s
				 AND m.local_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY m.local_id',
				$args
			),
			ARRAY_A
		);
		if ( count( $rows ) !== count( $ids ) || count( $rows ) !== count( array_unique( array_column( $rows, 'local_id' ) ) ) ) {
			throw new \DomainException( esc_html__( 'Missing or ambiguous link, or an unlinked variation.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$members = array();
		foreach ( $rows as $link ) {
			$id = (int) $link['local_id'];
			$remote = (int) $link['remote_id'];
			if ( $remote < 1 || (string) $remote !== $link['remote_id'] || ( $id === $root && $remote !== (int) $item['remote_id'] ) ) { throw new \DomainException( esc_html( $invalid ) ); }
			if ( Store::blocked( $account, $entity, $id, $remote, $run['id'] ) ) {
				throw new \DomainException( esc_html__( 'Already queued or blocked from syncing. Check Manage sync blocks under Logs.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
			if ( 'customers' === $entity ) {
				$user = get_userdata( $id );
				if ( ! $user || is_multisite() || get_current_user_id() === $id || ! current_user_can( 'delete_user', $id ) || array( 'customer' ) !== array_values( $user->roles ) || user_can( $user, 'manage_woocommerce' ) || user_can( $user, 'manage_options' ) ) {
					throw new \DomainException( esc_html__( 'Only ordinary single-site customer accounts are eligible.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Any authored post in any status must block customer removal.
				if ( 'unlink' !== $run['target'] && ( self::has_orders( $id ) || $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_author=%d LIMIT 1', $wpdb->posts, $id ) ) || $wpdb->last_error ) ) {
					throw new \DomainException( esc_html__( 'This customer has order history or authored content. Use unlink only.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$key = $user->user_email;
				$version = $user->user_registered;
			} elseif ( 'orders' === $entity ) {
				$order = wc_get_order( $id );
				if ( ! $order || 'shop_order' !== $order->get_type() || 'trash' === $order->get_status() || ! current_user_can( 'delete_shop_order', $id ) ) { throw new \DomainException( esc_html( $invalid ) ); }
				if ( 'unlink' !== $run['target'] && $order->get_refunds() ) {
					throw new \DomainException( esc_html__( 'Orders with refunds must be reviewed separately.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
				$key = $order->get_order_key();
				$version = array( $order->get_status(), (string) $order->get_date_modified(), $order->get_total() );
			} else {
				$post = get_post( $id );
				$type = 'products' === $entity ? ( $root === $id ? 'product' : 'product_variation' ) : ( 'pages' === $entity ? 'page' : 'shop_coupon' );
				if ( ! $post || $type !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'delete_post', $root ) ) { throw new \DomainException( esc_html( $invalid ) ); }
				$key = $post->post_title;
				$version = array( $post->post_modified_gmt, $post->post_status );
				if ( self::catalog( $entity ) ) {
					$owner = $account['id'] . ':' . $account['store_code'] . ':' . ( 'pages' === $entity ? 'page:' : '' ) . $remote;
					if ( $owner !== get_post_meta( $id, '_wkmc_import_identity', true ) || get_post_meta( $id, '_wkmc_export_intent', true ) || get_post_meta( $id, '_wkmc_import_group_pending', true ) ||
						( $owner !== get_post_meta( $id, '_wkmc_import_scope', true ) && ( 'pages' === $entity || $owner !== get_post_meta( $id, '_wkmc_export_scope', true ) ) ) ) { throw new \DomainException( esc_html( $invalid ) ); }
					if ( 'products' === $entity ) {
						$key = get_post_meta( $id, '_sku', true );
						if ( '' === $key || $key !== $link['sku'] ) { throw new \DomainException( esc_html( $invalid ) ); }
					}
				}
			}
			$members[ $id ] = array( 'link' => $link, 'key' => $key, 'version' => $version );
		}
		$fingerprint = hash( 'sha256', serialize( $members ) );
		if ( $item['fingerprint'] && $item['fingerprint'] !== $fingerprint ) { throw new \DomainException( esc_html( $invalid ) ); }
		return compact( 'fingerprint', 'members' );
	}

	public static function unlink( $run, $account, $members ) {
		global $wpdb;
		$entity = $run['entity'];
		$ids = array_map( static function ( $member ) { return (int) $member['link']['id']; }, $members );
		if ( ! $ids ) { throw new \RuntimeException(); }
		$args = array_merge( self::scope_args( $account, $entity ), array_values( $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove the verified link group in one scope-checked write.
		$count = $wpdb->query(
			$wpdb->prepare(
				'DELETE m FROM %i m WHERE m.connection_id=%s AND m.%i=%s AND m.%i=%s
				 AND m.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				$args
			)
		);
		if ( count( $members ) !== $count ) { throw new \RuntimeException(); }
		if ( self::catalog( $entity ) ) {
			foreach ( $members as $id => $member ) {
				$owner = $account['id'] . ':' . $account['store_code'] . ':' . ( 'pages' === $entity ? 'page:' : '' ) . $member['link']['remote_id'];
				foreach ( array( '_wkmc_import_identity', '_wkmc_import_scope', '_wkmc_export_scope' ) as $meta ) {
					delete_post_meta( $id, $meta, $owner );
				}
			}
		}
	}
}
