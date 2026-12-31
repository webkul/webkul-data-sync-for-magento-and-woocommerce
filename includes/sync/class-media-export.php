<?php
/** Single-image Magento writes with durable intent and verified readback. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

final class Media_Export {
	public static function snapshot( array $entry ) {
		$types = $entry['types'] ?? array(); sort( $types );
		return array( 'id' => (int) ( $entry['id'] ?? 0 ), 'file' => $entry['file'] ?? '', 'label' => (string) ( $entry['label'] ?? '' ), 'position' => (int) ( $entry['position'] ?? 0 ), 'disabled' => (bool) ( $entry['disabled'] ?? false ), 'types' => $types );
	}

	public static function step( array $job, Media_Repository $repo, $client, $guard ) {
		// Reconcile intent before source/settings changes can make a new write tempting.
		foreach ( $job['data']['items'] as $index => $item ) {
			if ( ! empty( $item['intent'] ) ) { return self::reconcile( $job, $index, $repo, $client ); }
		}
		$source = Media_Sync::source( $job, $client );
		if ( is_wp_error( $source ) ) { return Media_Sync::fail( $job, $repo, $source ); }
		$links = $repo->links( $job );
		$path = '/V1/products/' . rawurlencode( $job['sku'] ) . '/media';
		foreach ( $job['data']['items'] as $index => $item ) {
			if ( empty( $item['superseded'] ) ) { continue; }
			$old = $item['superseded'];
			$entry = $client->request( 'GET', $path . '/' . $old['remote_id'] );
			if ( is_wp_error( $entry ) ) { return Media_Sync::fail( $job, $repo, $entry ); }
			$expected = $old['snapshot'];
			$roles = $links[ $item['source']['key'] ]['snapshot']['types'] ?? array();
			$without_roles = $expected; $without_roles['types'] = array_values( array_diff( $expected['types'], $roles ) );
			if ( self::snapshot( $entry ) !== $expected && self::snapshot( $entry ) !== $without_roles ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'The superseded Magento image was edited; it was retained without changes.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
			$old_file = self::remote_file( $entry, $client );
			if ( is_wp_error( $old_file ) ) { return Media_Sync::fail( $job, $repo, $old_file ); }
			$hash = $old_file['hash']; wp_delete_file( $old_file['path'] );
			if ( $hash !== $old['destination_hash'] ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'The superseded Magento image bytes changed; it was preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
			$desired = array_merge( $without_roles, array( 'disabled' => true, 'media_type' => 'image' ) );
			$job['data']['items'][ $index ]['intent'] = array( 'kind' => 'disable', 'desired' => $desired, 'hash' => $hash );
			$job = $repo->save( $job, array( 'status' => 'processing', 'data' => $job['data'] ) );
			if ( ! $guard->owned() ) { return Media_Policy::error( 'lock', __( 'Image operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$client->request( 'PUT', $path . '/' . $old['remote_id'], array( 'entry' => $desired ) );
			return $repo->save( $job, array( 'status' => 'reconciling' ) );
		}
		foreach ( $job['data']['items'] as $index => $item ) {
			if ( 'queued' !== $item['state'] ) { continue; }
			$file = Media_File::inspect( $item['source']['file'] );
			if ( is_wp_error( $file ) ) { return Media_Sync::fail( $job, $repo, $file ); }
			$entries = $client->request( 'GET', $path );
			if ( is_wp_error( $entries ) ) { return Media_Sync::fail( $job, $repo, $entries ); }
			if ( ! self::valid_entries( $entries ) ) { return Media_Sync::fail( $job, $repo, Media_Sync::stale() ); }
			$link = $links[ $item['source']['key'] ] ?? array();
			$existing = null;
			foreach ( $entries as $entry ) { if ( ! empty( $link['remote_id'] ) && (int) $entry['id'] === (int) $link['remote_id'] ) { $existing = $entry; } }
			if ( $link ) {
				if ( ! $existing || self::snapshot( $existing ) !== ( $link['snapshot'] ?? null ) ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'A previously exported image was edited or removed in Magento. Its destination edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
				$remote_file = self::remote_file( $existing, $client );
				if ( is_wp_error( $remote_file ) ) { return Media_Sync::fail( $job, $repo, $remote_file ); }
				$remote_hash = $remote_file['hash']; wp_delete_file( $remote_file['path'] );
				if ( $remote_hash !== ( $link['destination_hash'] ?? '' ) ) { return Media_Sync::fail( $job, $repo, Media_Policy::error( 'conflict', __( 'The destination image file changed. Its edits were preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
			}
			$types = array(); $conflict = false;
			if ( 'featured' === $item['source']['role'] ) {
				foreach ( array( 'image', 'small_image', 'thumbnail' ) as $type ) {
					$available = true;
					foreach ( $entries as $entry ) { if ( in_array( $type, $entry['types'], true ) && ( ! $existing || (int) $entry['id'] !== (int) $existing['id'] ) ) { $available = false; } }
					if ( $available ) { $types[] = $type; } else { $conflict = true; }
				}
			}
			// Owned images stay after manual entries; never renumber the manual entries.
			$managed_ids = array();
			foreach ( $links as $owned ) { if ( ! empty( $owned['remote_id'] ) ) { $managed_ids[] = (int) $owned['remote_id']; } foreach ( $owned['history'] ?? array() as $old ) { $managed_ids[] = (int) $old; } }
			$offset = 0;
			foreach ( $entries as $entry ) { if ( ! in_array( (int) $entry['id'], $managed_ids, true ) ) { $offset = max( $offset, (int) $entry['position'] ); } }
			$desired = array( 'media_type' => 'image', 'label' => sanitize_text_field( $item['source']['label'] ), 'position' => $offset + $index + 1, 'disabled' => false, 'types' => $types );
			$unchanged = $existing && $file['hash'] === ( $link['hash'] ?? '' );
			if ( $unchanged ) {
				$desired['id'] = (int) $existing['id']; $desired['file'] = $existing['file'];
				if ( self::snapshot( $desired ) === self::snapshot( $existing ) ) {
					$job['data']['items'][ $index ] = array_merge( $item, array( 'state' => 'done', 'hash' => $file['hash'], 'remote_id' => $existing['id'], 'conflict' => $conflict ) );
					return $repo->save( $job, array( 'data' => $job['data'] ) );
				}
			}
			$name = 'wkmc-' . str_replace( '-', '', $job['data']['token'] ) . '-' . $index . '-' . substr( $file['hash'], 0, 16 ) . '.' . $file['extension'];
			$bytes = $unchanged ? null : file_get_contents( $file['path'] );
			if ( ! $unchanged && ( false === $bytes || strlen( $bytes ) > Media_File::MAX_BYTES || hash( 'sha256', $bytes ) !== $file['hash'] ) ) { return Media_Sync::fail( $job, $repo, Media_Sync::stale() ); }
			$intent = array( 'kind' => $unchanged ? 'update' : 'upload', 'name' => $name, 'desired' => $desired, 'before_ids' => array_map( 'intval', array_column( $entries, 'id' ) ), 'hash' => $file['hash'], 'prior_link' => $link );
			$job['data']['items'][ $index ] = array_merge( $item, array( 'state' => 'processing', 'hash' => $file['hash'], 'intent' => $intent, 'conflict' => $conflict ) );
			$job = $repo->save( $job, array( 'status' => 'processing', 'data' => $job['data'] ) );
			if ( ! $guard->owned() ) { return Media_Policy::error( 'lock', __( 'Image operation ownership was lost.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
			$body = $desired;
			if ( ! $unchanged ) { $body['content'] = array( 'base64_encoded_data' => base64_encode( $bytes ), 'type' => $file['mime'], 'name' => $name ); }
			$response = $client->request( $unchanged ? 'PUT' : 'POST', $path . ( $unchanged ? '/' . $existing['id'] : '' ), array( 'entry' => $body ) );
			if ( is_wp_error( $response ) && in_array( $response->get_error_code(), array( 'wkmc_http_401', 'wkmc_http_403', 'wkmc_http_429' ), true ) ) {
				$job['data']['items'][ $index ]['intent'] = null;
				$job['data']['items'][ $index ]['state'] = 'queued';
				$job = $repo->save( $job, array( 'data' => $job['data'] ) );
				return Media_Sync::fail( $job, $repo, $response );
			}
			if ( ! is_wp_error( $response ) && ! $unchanged && is_int( $response ) && $response > 0 ) { $job['data']['items'][ $index ]['intent']['ack_id'] = $response; }
			return $repo->save( $job, array( 'status' => 'reconciling', 'data' => $job['data'], 'message' => __( 'Checking the Magento image write before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) );
		}
		$verify = (int) ( $job['data']['verify_index'] ?? 0 );
		if ( isset( $job['data']['items'][ $verify ] ) ) {
			$item = $job['data']['items'][ $verify ]; $file = Media_File::inspect( $item['source']['file'] );
			if ( is_wp_error( $file ) || $file['hash'] !== $item['hash'] ) { return Media_Sync::fail( $job, $repo, Media_Sync::stale() ); }
			$job['data']['verify_index'] = $verify + 1;
			return $repo->save( $job, array( 'status' => 'queued', 'data' => $job['data'] ) );
		}
		$conflicts = count( array_filter( $job['data']['items'], static function ( $item ) { return ! empty( $item['conflict'] ); } ) );
		$job['data']['conflicts'] = $conflicts;
		$job = $repo->save( $job, array( 'data' => $job['data'] ) );
		if ( $conflicts ) { return $repo->save( $job, array( 'status' => 'incomplete', 'message' => __( 'Images transferred; existing Magento image roles were preserved. Review conflicts before restarting images.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }
		return $repo->finish( $job, 'completed', __( 'Images complete. Images removed from the source are retained at the destination.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
	}

	private static function reconcile( array $job, $index, Media_Repository $repo, $client ) {
		$item = $job['data']['items'][ $index ]; $intent = $item['intent'];
		$entries = $client->request( 'GET', '/V1/products/' . rawurlencode( $job['sku'] ) . '/media' );
		if ( is_wp_error( $entries ) ) { return Media_Sync::fail( $job, $repo, $entries ); }
		$matches = array();
		if ( self::valid_entries( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( 'update' === $intent['kind'] || 'disable' === $intent['kind'] ) { $match = (int) $entry['id'] === (int) $intent['desired']['id']; }
				else { $match = ! in_array( (int) $entry['id'], $intent['before_ids'], true ) && basename( $entry['file'] ) === $intent['name'] && ( empty( $intent['ack_id'] ) || (int) $entry['id'] === $intent['ack_id'] ); }
				if ( $match ) { $matches[] = $entry; }
			}
		}
		if ( 1 !== count( $matches ) ) { return self::uncertain( $job, $repo ); }
		$entry = $matches[0];
		$expected = $intent['desired'] + array( 'id' => $entry['id'], 'file' => $entry['file'] );
		if ( self::snapshot( $entry ) !== self::snapshot( $expected ) ) { return self::uncertain( $job, $repo ); }
		$file = self::remote_file( $entry, $client );
		if ( is_wp_error( $file ) ) { return self::uncertain( $job, $repo ); }
		$hash = $file['hash']; wp_delete_file( $file['path'] );
		if ( $hash !== $intent['hash'] ) { return self::uncertain( $job, $repo ); }
		if ( 'disable' === $intent['kind'] ) {
			$item['intent'] = null; unset( $item['superseded'] );
			$job['data']['items'][ $index ] = $item;
			return $repo->save( $job, array( 'status' => 'queued', 'data' => $job['data'] ) );
		}
		$link = array( 'remote_id' => (int) $entry['id'], 'hash' => $intent['hash'], 'destination_hash' => $hash, 'snapshot' => self::snapshot( $entry ), 'history' => $intent['prior_link']['history'] ?? array() );
		if ( ! empty( $intent['prior_link']['remote_id'] ) && (int) $intent['prior_link']['remote_id'] !== (int) $entry['id'] ) {
			$link['history'][] = (int) $intent['prior_link']['remote_id'];
			// Superseded files are retained; disabling is a separate durable mutation below.
			$item['superseded'] = $intent['prior_link'];
		}
		$repo->save_link( $job, $item['source']['key'], $link );
		$item['state'] = 'done'; $item['remote_id'] = (int) $entry['id']; $item['intent'] = null;
		$job['data']['items'][ $index ] = $item;
		return $repo->save( $job, array( 'status' => 'queued', 'data' => $job['data'], 'message' => '' ) );
	}

	private static function uncertain( array $job, Media_Repository $repo ) { return $repo->save( $job, array( 'status' => 'uncertain', 'message' => __( 'Magento image write is unconfirmed. Retry images performs read-only reconciliation; no upload will be repeated.', 'webkul-data-sync-for-magento-and-woocommerce' ) ) ); }

	private static function remote_file( array $entry, $client ) {
		$store = $client->store_config(); if ( is_wp_error( $store ) ) { return $store; }
		$url = Media_File::url( $store['secure_base_media_url'] ?? '', $entry['file'] );
		return is_wp_error( $url ) ? $url : Media_File::download( $url );
	}

	private static function valid_entries( $entries ) {
		if ( ! is_array( $entries ) || array_values( $entries ) !== $entries || count( $entries ) > 500 ) { return false; }
		$seen = array();
		foreach ( $entries as $entry ) { if ( ! is_array( $entry ) || ! is_int( $entry['id'] ?? null ) || $entry['id'] < 1 || isset( $seen[ $entry['id'] ] ) || ! is_string( $entry['file'] ?? null ) || ! is_array( $entry['types'] ?? null ) || ! is_numeric( $entry['position'] ?? null ) ) { return false; } $seen[ $entry['id'] ] = true; }
		return true;
	}
}
