<?php
/** Stage imported images before applying product assignments. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Media_Import {
	public static function step( array $job, Media_Repository $repo, $client, $guard ) {
		if ( ! empty( $job['data']['assignment_intent'] ) ) { return self::recover_assignment( $job, $repo ); }
		$source = Media_Sync::source( $job, $client );
		if ( is_wp_error( $source ) ) { return Media_Sync::fail( $job, $repo, $source ); }
		$links = $repo->links( $job );
		foreach ( $job['data']['items'] as $index => $item ) {
			if ( 'queued' !== $item['state'] ) { continue; }
			$file = Media_Sync::file( $job, $item['source'], $client );
			if ( is_wp_error( $file ) ) { return Media_Sync::fail( $job, $repo, $file ); }
			try {
				$link = $links[ $item['source']['key'] ] ?? array();
				$id = 0;
				if ( ! empty( $link['attachment_id'] ) ) {
					$existing = Media_File::inspect( wp_get_original_image_path( $link['attachment_id'] ) ?: get_attached_file( $link['attachment_id'] ) );
					if ( is_wp_error( $existing ) || $existing['hash'] !== ( $link['destination_hash'] ?? '' ) || (string) get_post_meta( $link['attachment_id'], '_wp_attachment_image_alt', true ) !== ( $link['label'] ?? '' ) ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'A previously imported image was edited or removed. Its destination edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
					if ( $file['hash'] === ( $link['hash'] ?? '' ) ) { $id = (int) $link['attachment_id']; }
				}
				$marker = 'wkmc-media:' . hash( 'sha256', $job['connection_id'] . ':' . $job['scope_key'] . ':' . $job['remote_id'] . ':' . $item['source']['key'] . ':' . $file['hash'] );
				if ( ! $id ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query cannot match the exact staging marker in post_content_filtered.
					$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='attachment' AND post_content_filtered=%s LIMIT 2", $wpdb->posts, $marker ) );
					if ( count( $ids ) > 1 ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'Image recovery found more than one matching attachment.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
					if ( $ids ) {
						$id = (int) $ids[0];
						$recovered = Media_File::inspect( wp_get_original_image_path( $id ) ?: get_attached_file( $id ) );
						if ( is_wp_error( $recovered ) || $file['hash'] !== $recovered['hash'] ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'The staged attachment changed before it could be recovered.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
					}
				}
				if ( ! $guard->owned() ) { return Media_Policy::error( 'lock', __( 'Image operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				if ( ! $id ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
					require_once ABSPATH . 'wp-admin/includes/media.php';
					require_once ABSPATH . 'wp-admin/includes/image.php';
					$id = media_handle_sideload( array( 'name' => 'product-' . substr( $file['hash'], 0, 24 ) . '.' . $file['extension'], 'tmp_name' => $file['path'] ), (int) $job['local_id'], null, array( 'post_content_filtered' => $marker ) );
					if ( is_wp_error( $id ) ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'attachment', __( 'WordPress could not save the downloaded image.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
				}
				update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $item['source']['label'] ) );
				$destination = Media_File::inspect( wp_get_original_image_path( $id ) ?: get_attached_file( $id ) );
				if ( is_wp_error( $destination ) ) { return Media_Sync::fail( $job, $repo, $destination ); }
				$record = array( 'attachment_id' => (int) $id, 'hash' => $file['hash'], 'destination_hash' => $destination['hash'], 'label' => sanitize_text_field( $item['source']['label'] ), 'role' => $item['source']['role'], 'history' => $link['history'] ?? array() );
				if ( ! empty( $link['attachment_id'] ) && (int) $link['attachment_id'] !== (int) $id ) { $record['history'][] = (int) $link['attachment_id']; }
				$repo->save_link( $job, $item['source']['key'], $record );
				$job['data']['items'][ $index ] = array_merge( $item, array( 'state' => 'staged', 'attachment_id' => (int) $id, 'hash' => $file['hash'], 'destination_hash' => $destination['hash'] ) );
				return $repo->save( $job, array( 'status' => 'queued', 'data' => $job['data'] ) );
			} finally { if ( is_file( $file['path'] ) ) { wp_delete_file( $file['path'] ); } }
		}
		// Each verification is another bounded download; no gallery is assigned from mixed revisions.
		$verify = (int) ( $job['data']['verify_index'] ?? 0 );
		if ( isset( $job['data']['items'][ $verify ] ) ) {
			$item = $job['data']['items'][ $verify ];
			$file = Media_Sync::file( $job, $item['source'], $client );
			if ( is_wp_error( $file ) ) { return Media_Sync::fail( $job, $repo, $file ); }
			try {
				if ( $file['hash'] !== $item['hash'] ) { return Media_Sync::fail( $job, $repo, Media_Sync::stale() ); }
				$existing = Media_File::inspect( wp_get_original_image_path( $item['attachment_id'] ) ?: get_attached_file( $item['attachment_id'] ) );
				if ( is_wp_error( $existing ) || $existing['hash'] !== $item['destination_hash'] || (string) get_post_meta( $item['attachment_id'], '_wp_attachment_image_alt', true ) !== sanitize_text_field( $item['source']['label'] ) ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'A staged image was edited. Destination edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
				$job['data']['verify_index'] = $verify + 1;
				return $repo->save( $job, array( 'data' => $job['data'] ) );
			} finally { wp_delete_file( $file['path'] ); }
		}
		$product = wc_get_product( $job['local_id'] );
		$previous = $links['_assignment'] ?? array( 'featured' => 0, 'gallery' => array() );
		$current = array( 'featured' => (int) $product->get_image_id( 'edit' ), 'gallery' => array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) );
		$desired = array();
		foreach ( $job['data']['items'] as $item ) {
			if ( 'featured' === $item['source']['role'] ) { $desired['featured'] = $item['attachment_id']; }
			else { $desired['gallery'][] = $item['attachment_id']; }
		}
		if ( $job['data']['policy']['gallery'] && ! $job['data']['variation'] && $job['data']['items'] ) {
			$desired['gallery'] = $desired['gallery'] ?? array();
			// Retain removed source images and excluded categories; never delete automatically.
			$keys = array_column( $job['data']['manifest'], 'key' );
			foreach ( $links as $key => $link ) { if ( '_assignment' !== $key && ! in_array( (string) $key, $keys, true ) && ! empty( $link['attachment_id'] ) && in_array( (int) $link['attachment_id'], $previous['gallery'] ?? array(), true ) ) { $desired['gallery'][] = (int) $link['attachment_id']; } }
		}
		$assignment = Media_Manifest::assign( $current, $previous, $desired, $job['data']['variation'] );
		$owned = array( 'featured' => $previous['featured'] ?? 0, 'gallery' => $previous['gallery'] ?? array() );
		if ( isset( $desired['featured'] ) && $assignment['featured'] === $desired['featured'] ) { $owned['featured'] = $desired['featured']; }
		if ( isset( $desired['gallery'] ) ) { $owned['gallery'] = $assignment['gallery_owned']; }
		$job['data']['assignment_intent'] = array( 'before' => $current, 'assignment' => $assignment, 'owned' => $owned );
		$job = $repo->save( $job, array( 'data' => $job['data'] ) );
		if ( ! $guard->owned() ) { return Media_Policy::error( 'lock', __( 'Image operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$product->set_image_id( $assignment['featured'] );
		if ( ! $job['data']['variation'] ) { $product->set_gallery_image_ids( $assignment['gallery'] ); }
		$stock_status = $product->get_stock_status( 'edit' );
		$keep_stock = static function ( $saving ) use ( $product, $stock_status ) { if ( $saving === $product ) { $saving->set_stock_status( $stock_status ); } };
		add_action( 'woocommerce_before_product_object_save', $keep_stock, 100 );
		try { $product->save(); } finally { remove_action( 'woocommerce_before_product_object_save', $keep_stock, 100 ); }
		$repo->save_link( $job, '_assignment', $owned );
		$job['data']['conflicts'] = $assignment['conflicts'];
		unset( $job['data']['assignment_intent'] );
		foreach ( $job['data']['items'] as &$item ) { $item['state'] = 'done'; } unset( $item );
		$job = $repo->save( $job, array( 'data' => $job['data'] ) );
		if ( $assignment['conflicts'] ) { return $repo->save( $job, array( 'status' => 'incomplete', 'message' => __( 'Product saved; manual image assignments were preserved. Review conflicts before restarting images.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
		return $repo->finish( $job, 'completed', __( 'Images complete. Images removed from the source are retained at the destination.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}
	/** Reconcile local acknowledgement before source revisions or controls are evaluated. */
	public static function recover_assignment( array $job, Media_Repository $repo ) {
		$intent = $job['data']['assignment_intent'] ?? null;
		if ( ! $intent ) { return $job; }
		$product = wc_get_product( $job['local_id'] );
		if ( ! $product || $product->get_sku() !== $job['sku'] ) { return Media_Sync::fail( $job, $repo, Media_Sync::stale() ); }
		$current = array( 'featured' => (int) $product->get_image_id( 'edit' ), 'gallery' => array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) );
		$applied = array( 'featured' => $intent['assignment']['featured'], 'gallery' => $intent['assignment']['gallery'] );
		if ( $current === $applied ) {
			$repo->save_link( $job, '_assignment', $intent['owned'] );
		} elseif ( $current !== $intent['before'] ) {
			return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'Image assignments changed during recovery. Manual edits were preserved; resolve the assignments before cancelling or restarting.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
		}
		unset( $job['data']['assignment_intent'] );
		return $repo->save( $job, array( 'data' => $job['data'] ) );
	}

}
