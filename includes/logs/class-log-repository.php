<?php
/**
 * Safe manual sync activity and dashboard totals.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Logs;

use Webkul\MagentoConnector\Api\Client;
use Webkul\MagentoConnector\Sync\Attribute_Sync;

defined( 'ABSPATH' ) || exit;

/** Stores outcomes only, never credentials or raw API data. */
final class Log_Repository {
	/**
	 * Record one completed manual attempt for its original connection.
	 *
	 * @param array  $account Original account snapshot.
	 * @param string $direction Import or export.
	 * @param mixed  $result Sync result.
	 * @param array  $input Explicit request identity only.
	 * @return bool Whether the outcome was stored.
	 */
	public function record( array $account, $direction, $result, array $input = array() ) {
		global $wpdb;
		if ( empty( $account['id'] ) || ! in_array( $direction, array( 'import', 'export' ), true ) ) {
			return false;
		}
		$failed   = is_wp_error( $result );
		$context  = array(
			'sku'        => substr( sanitize_text_field( $input['sku'] ?? ( $failed ? '' : ( $result['sku'] ?? '' ) ) ), 0, 191 ),
			'product_id' => absint( $input['product_id'] ?? ( $failed ? 0 : ( $result['product_id'] ?? 0 ) ) ),
			'remote_id'  => $failed ? 0 : absint( $result['remote_id'] ?? 0 ),
			'error_code' => $failed ? substr( sanitize_key( $result->get_error_code() ), 0, 64 ) : '',
		);
		$message  = $failed
			? __( 'Product sync failed.', 'webkul-data-sync-for-magento-and-woocommerce' )
			: __( 'Product sync completed.', 'webkul-data-sync-for-magento-and-woocommerce' );
		if ( $failed && preg_match( '/^wkmc_(?:transport_error|http_408|http_5\d\d|export_uncertain)$/D', $context['error_code'] ) ) {
			$summary = Client::failure_summary( (array) $result->get_error_data() );
			if ( '' !== $summary ) {
				$message .= ' ' . $summary;
			}
		}
		$warning = ! $failed && 'import' === $direction && ! empty( $result['skipped_attributes'] )
			? Attribute_Sync::skipped_message( $result['skipped_attributes'] )
			: '';
		if ( $warning ) {
			$message .= ' ' . $warning;
		}
		$settings = Log_Settings::get();
		if ( $settings['debug_mode'] && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log(
				$failed ? 'error' : ( $warning ? 'warning' : 'info' ),
				$message,
				array_merge(
					$context,
					array(
						'source'    => 'webkul-data-sync-for-magento-and-woocommerce',
						'direction' => $direction,
					)
				)
			);
		}
		if ( ! $failed && ! $settings['log_successful'] ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Append only allowlisted fields, never raw messages or payloads.
		return false !== $wpdb->insert(
			$wpdb->prefix . 'wkmc_logs',
			array(
				'connection_id' => $account['id'],
				'entity_type'   => 'product',
				'entity_id'     => $account['store_code'] ?? 'default',
				'level'         => $failed ? 'error' : 'success',
				'code'          => 'manual_' . $direction,
				'message'       => $message,
				'context'       => wp_json_encode( $context ),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Filter and paginate safe records for one account/store.
	 *
	 * @param array $account Redacted connection.
	 * @param array $filters Validated filters.
	 * @param int   $limit Page size (export can request up to 10001).
	 * @return array|\WP_Error
	 */
	public function query( array $account, array $filters = array(), $limit = 20 ) {
		global $wpdb;
		if ( empty( $account['id'] ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$table = $wpdb->prefix . 'wkmc_logs';
		$store = $account['store_code'] ?? 'default';
		$level = $filters['status'] ?? '';
		$code  = empty( $filters['direction'] ) ? '' : 'manual_' . $filters['direction'];
		$dates = array( 'from' => '', 'to' => '' );
		foreach ( array_keys( $dates ) as $bound ) {
			if ( ! empty( $filters[ $bound ] ) ) {
				$date = new \DateTimeImmutable( $filters[ $bound ] . ' 00:00:00', wp_timezone() );
				if ( 'to' === $bound ) {
					$date = $date->modify( '+1 day' );
				}
				$dates[ $bound ] = $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}
		$search  = ! empty( $filters['search'] );
		$message = $search ? '%' . $wpdb->esc_like( $filters['search'] ) . '%' : '';
		// Match the JSON encoding used for SKU and error references, including Unicode, slashes and quotes.
		$context = $search ? '%' . $wpdb->esc_like( substr( wp_json_encode( $filters['search'] ), 1, -1 ) ) . '%' : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count current connector logs after retention and manual clears.
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE connection_id=%s AND entity_id=%s AND entity_type='product'
				 AND code IN ('manual_import','manual_export')
				 AND (%s='' OR level=%s) AND (%s='' OR code=%s)
				 AND (%s='' OR created_at >= NULLIF(%s,'')) AND (%s='' OR created_at < NULLIF(%s,''))
				 AND (%d=0 OR message LIKE %s OR context LIKE %s)",
				$table, $account['id'], $store, $level, $level, $code, $code,
				$dates['from'], $dates['from'], $dates['to'], $dates['to'], (int) $search, $message, $context
			)
		);
		if ( $wpdb->last_error ) {
			return self::storage_error();
		}
		$offset = max( 0, ( (int) ( $filters['page'] ?? 1 ) - 1 ) * $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The filtered page and CSV export must reflect the current log table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, level, code, message, context, created_at FROM %i
				 WHERE connection_id=%s AND entity_id=%s AND entity_type='product'
				 AND code IN ('manual_import','manual_export')
				 AND (%s='' OR level=%s) AND (%s='' OR code=%s)
				 AND (%s='' OR created_at >= NULLIF(%s,'')) AND (%s='' OR created_at < NULLIF(%s,''))
				 AND (%d=0 OR message LIKE %s OR context LIKE %s)
				 ORDER BY id DESC LIMIT %d OFFSET %d",
				$table, $account['id'], $store, $level, $level, $code, $code,
				$dates['from'], $dates['from'], $dates['to'], $dates['to'], (int) $search, $message, $context, $limit, $offset
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			return self::storage_error();
		}
		return array(
			'items' => array_map( array( self::class, 'public_entry' ), $rows ),
			'total' => (int) $total,
		);
	}

	/**
	 * Return only safe references and summaries, including legacy records.
	 *
	 * @param array $row Stored row.
	 * @return array
	 */
	public static function public_entry( array $row ) {
		$context = json_decode( $row['context'] ?? '', true );
		$context = is_array( $context ) ? $context : array();
		return array(
			'id'           => (int) $row['id'],
			'status'       => $row['level'],
			'direction'    => 'manual_export' === $row['code'] ? 'export' : 'import',
			'message'      => '' !== $row['message'] ? $row['message'] : ( 'success' === $row['level'] ? __( 'Product sync completed.', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Product sync failed.', 'webkul-data-sync-for-magento-and-woocommerce' ) ),
			'sku'          => (string) ( $context['sku'] ?? '' ),
			'product_id'   => absint( $context['product_id'] ?? 0 ),
			'remote_id'    => absint( $context['remote_id'] ?? 0 ),
			'error_code'   => (string) ( $context['error_code'] ?? '' ),
			'created_at'   => $row['created_at'] . ' UTC',
			'display_time' => wp_date( 'Y-m-d H:i:s', strtotime( $row['created_at'] . ' UTC' ) ),
		);
	}

	/**
	 * Clear current store history only; product identities are untouched.
	 *
	 * @param array $account Current, revision-checked connection.
	 * @return int|\WP_Error
	 */
	public function clear( array $account ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Explicit scoped deletion confirmed in the UI.
		$result = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE connection_id = %s AND entity_id = %s AND entity_type = 'product' AND code IN ('manual_import', 'manual_export')", $wpdb->prefix . 'wkmc_logs', $account['id'], $account['store_code'] ) );
		return false === $result ? self::storage_error() : $result;
	}

	/** Safe database error without SQL or connection details. */
	private static function storage_error() {
		return new \WP_Error( 'wkmc_logs_storage', __( 'Logs could not be loaded or changed. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
	}

	/**
	 * Seven site-local calendar days, including today, scoped to the current store.
	 *
	 * @param array $account Redacted account.
	 * @return array|\WP_Error Daily totals.
	 */
	public function daily( array $account ) {
		global $wpdb;
		$today = current_datetime()->setTime( 0, 0 );
		$utc   = new \DateTimeZone( 'UTC' );
		$days  = array();
		for ( $offset = 6; $offset >= 0; --$offset ) {
			$start = $today->modify( '-' . $offset . ' days' );
			$day   = array(
				'date'    => $start->format( 'Y-m-d' ),
				'label'   => wp_date( 'D', $start->getTimestamp() ),
				'import'  => 0,
				'export'  => 0,
				'success' => 0,
				'error'   => 0,
			);
			if ( ! empty( $account['id'] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read fresh aggregate totals, never individual log payloads.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT code, level, COUNT(*) AS total FROM %i WHERE connection_id = %s AND entity_type = 'product' AND entity_id = %s AND code IN ('manual_import', 'manual_export') AND level IN ('success', 'error') AND created_at >= %s AND created_at < %s GROUP BY code, level",
						$wpdb->prefix . 'wkmc_logs',
						$account['id'],
						$account['store_code'] ?? 'default',
						$start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
						$start->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' )
					),
					ARRAY_A
				);
				if ( $wpdb->last_error ) {
					return new \WP_Error( 'wkmc_dashboard_storage', __( 'Activity could not be loaded. Please retry.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 503 ) );
				}
				foreach ( $rows as $row ) {
					$day[ $row['level'] ] += (int) $row['total'];
					if ( 'success' === $row['level'] ) {
						$day[ 'manual_import' === $row['code'] ? 'import' : 'export' ] += (int) $row['total'];
					}
				}
			}
			$days[] = $day;
		}
		return $days;
	}
}
