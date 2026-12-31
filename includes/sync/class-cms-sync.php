<?php
/** Owned WordPress page imports. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
use Webkul\MagentoConnector\Core\Operation_Lock;

/** Caller holds the shared operation lock throughout the write. */
final class Cms_Sync {
	public function import_page( array $raw, array $account, Operation_Lock $guard, $update_id = 0 ) {
		if ( \Webkul\MagentoConnector\Deletion\Store::blocked( $account, 'pages', $update_id, $raw['id'] ?? 0 ) ) {
			return $this->error( 'excluded', __( 'Sync blocked by a deletion job. Check Manage sync blocks under Logs.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ! Cms_Catalog::valid_identity( $raw ) || ! isset( $raw['content'] ) || ! is_string( $raw['content'] ) || empty( $account['id'] ) || empty( $account['store_code'] ) ) {
			return $this->error( 'source', __( 'Magento returned an invalid CMS page.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		if ( ! current_user_can( 'edit_pages' ) ) {
			return $this->error( 'permission', __( 'You do not have permission to edit pages.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		$state = $this->resolve( $account, $raw['id'], true );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$id = $state['page_id'];
		if ( $update_id && ( $state['recovered'] || $id !== (int) $update_id ) ) {
			return $this->error( 'changed', __( 'The imported page link changed. Reload the list before updating.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$post = $id ? get_post( $id ) : null;
		if ( $post && ( ! current_user_can( 'edit_post', $id ) || ( in_array( $post->post_status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( 'publish_pages' ) ) ) ) {
			return $this->error( 'permission', __( 'You do not have permission to update this page in its current publication status.', 'webkul-data-sync-for-magento-and-woocommerce' ), 403 );
		}
		$content = Cms_Content::sanitize( $raw );
		$owner = $this->owner( $account, $raw['id'] );
		$data = array(
			'post_type' => 'page',
			'post_title' => sanitize_text_field( $raw['title'] ),
			'post_content' => $content['content'],
			'meta_input' => array(
				'_wkmc_import_identity' => $owner,
				'_wkmc_import_scope' => $owner,
				'_wkmc_cms_warnings' => $content['warnings'],
				'_wkmc_imported_at' => gmdate( 'Y-m-d H:i:s' ),
			),
		);
		if ( $post ) {
			$data['ID'] = $id;
			$data['post_status'] = $post->post_status;
			$data['post_name'] = $post->post_name;
		} else {
			$data['post_status'] = 'draft';
			$data['post_name'] = sanitize_title( $raw['identifier'] );
		}
		if ( ! $guard->owned() ) {
			return $this->error( 'lock', __( 'Import ownership was lost. Reload and retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		// Merge existing post fields through WordPress so passwords, hierarchy,
		// authorship and scheduled publication dates survive a content refresh.
		$id = $post ? wp_update_post( wp_slash( $data ), true ) : wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return $this->error( 'save', __( 'WordPress could not save this page. Retry to recover any interrupted import.', 'webkul-data-sync-for-magento-and-woocommerce' ), 500 );
		}
		if ( ! $guard->owned() ) {
			return $this->error( 'lock', __( 'Import ownership was lost after saving. Retry to recover the page link.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$saved = $this->save_map( $account, $raw['id'], $id, $raw['identifier'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		\Webkul\MagentoConnector\Core\Listing_Cache::invalidate( 'cms' );
		return array( 'outcome' => $state['recovered'] ? 'recovered' : ( $post ? 'updated' : 'created' ), 'page_id' => $id, 'remote_id' => $raw['id'], 'status' => get_post_status( $id ), 'warnings' => $content['warnings'], 'edit_url' => get_edit_post_link( $id, 'raw' ) );
	}

	public function listing_state( array $account, $remote_id ) {
		$state = $this->resolve( $account, $remote_id, false );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$id = $state['page_id'];
		$warnings = $id ? get_post_meta( $id, '_wkmc_cms_warnings', true ) : array();
		return array( 'page_id' => $id, 'imported' => (bool) $id, 'publication_status' => $id ? get_post_status( $id ) : '', 'edit_url' => $id ? get_edit_post_link( $id, 'raw' ) : '', 'preview_url' => $id && current_user_can( 'edit_post', $id ) ? get_preview_post_link( $id ) : '', 'warnings' => is_array( $warnings ) ? array_values( array_filter( $warnings, 'is_string' ) ) : array() );
	}

	private function owner( array $account, $remote_id ) {
		return $account['id'] . ':' . $account['store_code'] . ':page:' . $remote_id;
	}

	private function resolve( array $account, $remote_id, $recover ) {
		global $wpdb;
		$id = $this->mapped_id( $account, $remote_id );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$owner = $this->owner( $account, $remote_id );
		$recovered = false;
		if ( ! $id && $recover ) {
			// Search all post types/statuses: a moved or trashed owned page must block recreation.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Recovery must detect duplicate owners even on moved or trashed posts.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM %i WHERE meta_key = '_wkmc_import_identity' AND meta_value = %s LIMIT 2", $wpdb->postmeta, $owner ) );
			if ( $wpdb->last_error || count( $ids ) > 1 ) {
				return $this->identity_error();
			}
			$id = $ids ? (int) $ids[0] : 0;
			$recovered = (bool) $id;
		}
		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post || 'page' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || get_post_meta( $id, '_wkmc_import_identity', true ) !== $owner || get_post_meta( $id, '_wkmc_import_scope', true ) !== $owner ) {
				return $this->identity_error();
			}
		}
		return array( 'page_id' => $id, 'recovered' => $recovered );
	}

	private function mapped_id( array $account, $remote_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the live mapping before creating or adopting a page.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE connection_id = %s AND entity_type = 'page' AND scope_key = %s AND remote_id = %s", $wpdb->prefix . 'wkmc_object_map', $account['id'], $account['store_code'], (string) $remote_id ) );
		return $wpdb->last_error ? $this->identity_error() : (int) $value;
	}

	private function save_map( array $account, $remote_id, $id, $identifier ) {
		global $wpdb;
		$existing = $this->mapped_id( $account, $remote_id );
		if ( is_wp_error( $existing ) || ( $existing && $existing !== $id ) ) {
			return $this->identity_error();
		}
		if ( $existing ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Persist the unique page identity in the connector map.
		$result = $wpdb->insert( $wpdb->prefix . 'wkmc_object_map', array( 'connection_id' => $account['id'], 'entity_type' => 'page', 'scope_key' => $account['store_code'], 'remote_id' => (string) $remote_id, 'local_id' => $id, 'sku' => substr( $identifier, 0, 191 ), 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		return false === $result ? $this->identity_error() : true;
	}

	private function identity_error() {
		return $this->error( 'identity', __( 'The page link is missing, conflicting, trashed or no longer owned by this connector. Resolve its ownership before importing; no unrelated page will be adopted.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
	}

	private function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'wkmc_cms_' . $code, $message, array( 'status' => $status ) );
	}
}
