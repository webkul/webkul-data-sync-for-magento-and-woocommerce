<?php
/** Durable image transfer for an existing mapped category pair. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Category_Image_Sync {
	/** The caller holds Operation_Lock, validates mapping revisions and impersonates the initiator. */
	public static function sync( array $account, array $pair, string $direction, bool $replace, $client, array $state, callable $checkpoint, $guard ) {
		if ( 'import' !== $direction ) { return self::error( 'direction', __( 'Only Magento to WooCommerce category image import is supported.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$local = (int) ( $pair['woocommerce_id'] ?? 0 );
		$remote = (int) ( $pair['magento_id'] ?? 0 );
		$term = get_term( $local, 'product_cat' );
		if ( ! $local || ! $remote || ! $term || is_wp_error( $term ) || 'product_cat' !== $term->taxonomy || ! current_user_can( 'edit_term', $local ) ) { return self::error( 'permission', __( 'The mapped product category is missing or cannot be edited.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		if ( ! $guard->owned() ) { return self::error( 'lock', __( 'Category image operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$scope = hash( 'sha256', implode( ':', array( $account['id'] ?? '', $account['base_url'] ?? '', $account['store_code'] ?? '', $remote, $local, $direction ) ) );
		if ( $state && ( $state['scope'] ?? '' ) !== $scope ) { return self::error( 'state', __( 'The saved category image operation belongs to a different mapping.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$category = self::category( $client, $account, $remote );
		if ( is_wp_error( $category ) ) { return $category; }
		$image = self::image( $category );
		if ( is_wp_error( $image ) ) { return $image; }
		$thumbnail = self::thumbnail( $local );
		if ( ! $state ) {
			if ( self::empty_image( $image ) ) { return self::result( 'skipped', __( 'No source category image; the destination was preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ), $state ); }
			if ( ! $replace && $thumbnail ) { return self::result( 'skipped', __( 'The destination category already has an image; replacement was not enabled.', 'webkul-data-sync-for-magento-and-woocommerce' ), $state ); }
			$state = array( 'scope' => $scope, 'thumbnail' => $thumbnail, 'image' => $image );
			$checkpoint( $state );
		}
		return self::import_image( $client, $account, $remote, $local, $image, $state, $checkpoint, $guard );
	}

	/** Confirm identity and ancestry against the explicit active store view. */
	private static function category( $client, array $account, $id ) {
		$views = $client->request( 'GET', '/V1/store/storeViews' );
		if ( is_wp_error( $views ) ) { return $views; }
		$group = 0;
		foreach ( is_array( $views ) ? $views : array() as $view ) {
			if ( is_array( $view ) && ( $view['code'] ?? '' ) === ( $account['store_code'] ?? '' ) && ! empty( $view['id'] ) && ! empty( $view['is_active'] ) && 'admin' !== $view['code'] ) { $group = (int) ( $view['store_group_id'] ?? 0 ); }
		}
		if ( ! $group ) { return self::error( 'store', __( 'The configured Magento store view is missing or inactive.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$groups = $client->request( 'GET', '/V1/store/storeGroups' );
		if ( is_wp_error( $groups ) ) { return $groups; }
		$root = 0;
		foreach ( is_array( $groups ) ? $groups : array() as $row ) { if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) === $group ) { $root = (int) ( $row['root_category_id'] ?? 0 ); } }
		$category = $client->request( 'GET', '/V1/categories/' . $id );
		if ( is_wp_error( $category ) ) { return $category; }
		$path = is_array( $category ) ? ( $category['path'] ?? '' ) : '';
		if ( '' === $path && is_array( $category ) ) { foreach ( $category['custom_attributes'] ?? array() as $attribute ) { if ( is_array( $attribute ) && 'path' === ( $attribute['attribute_code'] ?? '' ) ) { $path = $attribute['value'] ?? ''; } } }
		$ancestors = is_string( $path ) && preg_match( '#^[1-9][0-9]*(?:/[1-9][0-9]*)*$#D', $path ) ? array_map( 'intval', explode( '/', $path ) ) : array();
		if ( $root < 2 || ! is_array( $category ) || (int) ( $category['id'] ?? 0 ) !== $id || ! $ancestors || end( $ancestors ) !== $id || ! in_array( $root, $ancestors, true ) ) { return self::error( 'scope', __( 'The Magento category is outside this store root or its identity could not be verified.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return $category;
	}

	private static function empty_image( $image ) { return '' === $image || 'no_selection' === $image; }

	private static function image( array $category ) {
		foreach ( $category['custom_attributes'] ?? array() as $attribute ) {
			if ( is_array( $attribute ) && 'image' === ( $attribute['attribute_code'] ?? '' ) ) {
				$value = $attribute['value'] ?? '';
				if ( null === $value || '' === $value ) { return ''; }
				return is_string( $value ) ? $value : self::error( 'image', __( 'Magento returned an invalid category image.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		return '';
	}

	/** Category paths are relative to catalog/category; never accept absolute URLs. */
	private static function relative_path( $image ) {
		if ( ! is_string( $image ) || strlen( $image ) > 1024 || preg_match( '#[\\\\%?:\x00-\x20\x7f\#]#', $image ) || substr( $image, 0, 2 ) === '//' ) { return self::error( 'path', __( 'The category image path is unsafe.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$path = preg_replace( '#^/?media/catalog/category/#', '', $image );
		$path = ltrim( $path, '/' );
		foreach ( explode( '/', $path ) as $part ) { if ( '' === $part || '.' === $part || '..' === $part ) { return self::error( 'path', __( 'The category image path is unsafe.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } }
		return $path;
	}

	private static function download( $client, $image ) {
		$relative = self::relative_path( $image );
		if ( is_wp_error( $relative ) ) { return $relative; }
		$config = $client->store_config();
		if ( is_wp_error( $config ) ) { return $config; }
		$base = $config['secure_base_media_url'] ?? '';
		// Reuse the existing media-base and path validator, replacing only its fixed product segment.
		$url = Media_File::url( $base, $relative );
		if ( is_wp_error( $url ) ) { return $url; }
		$url = rtrim( $base, '/' ) . '/catalog/category/' . substr( $url, strlen( rtrim( $base, '/' ) . '/catalog/product/' ) );
		return Media_File::download( $url );
	}

	private static function local_file( $id ) {
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) { return self::error( 'attachment', __( 'The category thumbnail is not an image attachment.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		return Media_File::inspect( wp_get_original_image_path( $id ) ?: get_attached_file( $id ) );
	}

	private static function import_image( $client, $account, $remote, $local, $image, $state, $checkpoint, $guard ) {
		if ( $image !== $state['image'] ) { return self::error( 'source_changed', __( 'The Magento category image changed. Start a new operation.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		$file = self::download( $client, $image );
		if ( is_wp_error( $file ) ) { return $file; }
		try {
			if ( isset( $state['hash'] ) && $state['hash'] !== $file['hash'] ) { return self::error( 'source_changed', __( 'The Magento category image bytes changed. Start a new operation.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$state['hash'] = $file['hash'];
			$marker = 'wkmc-category-image:' . hash( 'sha256', $state['scope'] . ':' . $file['hash'] );
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query cannot match the staging marker needed to recover a sideload.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='attachment' AND post_content_filtered=%s LIMIT 2", $wpdb->posts, $marker ) );
			if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) ) { return self::error( 'database', __( 'The staged category image could not be checked. No attachment was created.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( count( $ids ) > 1 ) { return self::error( 'conflict', __( 'More than one staged category image was found. Review the media library.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$id = $ids ? (int) $ids[0] : 0;
			$current = self::thumbnail( $local );
			if ( $current !== $state['thumbnail'] && ( ! $id || $current !== $id || empty( $state['assignment_intent'] ) ) ) { return self::error( 'conflict', __( 'The category thumbnail changed. Manual edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			if ( ! $id ) {
				$checkpoint( $state ); // Marker and source hash are durable before attachment insertion.
				if ( ! $guard->owned() || ! current_user_can( 'edit_term', $local ) || ! current_user_can( 'upload_files' ) ) { return self::error( 'permission', __( 'Category image upload permission or operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				if ( ! function_exists( 'media_handle_sideload' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; require_once ABSPATH . 'wp-admin/includes/media.php'; }
				if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) { require_once ABSPATH . 'wp-admin/includes/image.php'; }
				$id = media_handle_sideload( array( 'name' => 'category-' . $file['hash'] . '.' . $file['extension'], 'tmp_name' => $file['path'] ), 0, null, array( 'post_content_filtered' => $marker ) );
				if ( is_wp_error( $id ) ) { return $id; }
				$id = (int) $id;
			}
			$destination = self::local_file( $id );
			if ( is_wp_error( $destination ) || $destination['hash'] !== $file['hash'] ) { return self::error( 'conflict', __( 'The staged category image was edited or removed. Manual edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$latest = self::category( $client, $account, $remote );
			if ( is_wp_error( $latest ) ) { return $latest; }
			if ( self::image( $latest ) !== $state['image'] ) { return self::error( 'source_changed', __( 'The Magento category image changed before assignment.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$verify = self::download( $client, $image );
			if ( is_wp_error( $verify ) ) { return $verify; }
			try { if ( $verify['hash'] !== $file['hash'] ) { return self::error( 'source_changed', __( 'The Magento category image bytes changed before assignment.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } }
			finally { self::cleanup( $verify ); }
			$state['attachment_id'] = $id;
			$state['assignment_intent'] = true;
			$checkpoint( $state );
			if ( ! $guard->owned() || ! current_user_can( 'edit_term', $local ) ) { return self::error( 'lock', __( 'Category image operation ownership or edit permission was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			// Revalidate the staged file after the durable checkpoint and any intervening hooks.
			$destination = self::local_file( $id );
			if ( is_wp_error( $destination ) || $destination['hash'] !== $state['hash'] ) { return self::error( 'conflict', __( 'The staged category image changed before assignment. Manual edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$current = self::thumbnail( $local );
			if ( $current !== $id ) {
				if ( $current !== $state['thumbnail'] ) { return self::error( 'conflict', __( 'The category thumbnail changed before assignment. Manual edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				// Use metadata compare-and-set for an existing value; unique insertion for an absent value.
				$exists = metadata_exists( 'term', $local, 'thumbnail_id' );
				$old = get_term_meta( $local, 'thumbnail_id', true );
				if ( (int) $old !== $state['thumbnail'] ) { return self::error( 'conflict', __( 'The category thumbnail changed before assignment.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				if ( ! $exists ) {
					$written = add_term_meta( $local, 'thumbnail_id', $id, true );
				} elseif ( ! empty( $old ) ) {
					$written = update_term_meta( $local, 'thumbnail_id', $id, $old );
				} else {
					// The Metadata API drops an empty previous value. Match it atomically on this indexed term.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- Single-term compare-and-set prevents overwriting a concurrent manual edit.
					$written = $wpdb->update( $wpdb->termmeta, array( 'meta_value' => $id ), array( 'term_id' => $local, 'meta_key' => 'thumbnail_id', 'meta_value' => (string) $old ), array( '%d' ), array( '%d', '%s', '%s' ) );
					wp_cache_delete( $local, 'term_meta' );
				}
				if ( is_wp_error( $written ) || ! $written || self::thumbnail( $local ) !== $id ) { return self::error( 'conflict', __( 'The category thumbnail could not be assigned safely.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			}
			return self::result( 'updated', __( 'Category image imported.', 'webkul-data-sync-for-magento-and-woocommerce' ), $state );
		} finally { self::cleanup( $file ); }
	}

	private static function thumbnail( $local ) { wp_cache_delete( $local, 'term_meta' ); return (int) get_term_meta( $local, 'thumbnail_id', true ); }
	private static function cleanup( $file ) { if ( ! empty( $file['temporary'] ) && is_file( $file['path'] ) ) { wp_delete_file( $file['path'] ); } }
	private static function result( $outcome, $message, $state ) { return array( 'outcome' => $outcome, 'message' => $message, 'state' => $state ); }
	private static function error( $code, $message ) { return new \WP_Error( 'wkmc_category_image_' . $code, $message ); }
}
