<?php
/**
 * Mapping configuration and read-only preview endpoints.
 *
 * @package Webkul\MagentoConnector
 */

namespace Webkul\MagentoConnector\Rest;

defined( 'ABSPATH' ) || exit;

use Webkul\MagentoConnector\Core\Listing_Cache;
use Webkul\MagentoConnector\Core\Settings;
use Webkul\MagentoConnector\Api\Product_Scopes;
use Webkul\MagentoConnector\Accounts\Account_Repository;
use Webkul\MagentoConnector\Feeds\Field_Sources;
use Webkul\MagentoConnector\Feeds\Mapper;
use Webkul\MagentoConnector\Uninstaller;

/** Requires the same administrator authentication as connection settings. */
final class Settings_Controller {
	/** Register the authenticated mapping endpoints. */
	public function register_routes() {
		$permission = array( $this, 'permissions' );
		register_rest_route(
			'wkmc/v1',
			'/settings/uninstall',
			array(
				'methods'             => 'POST',
				'permission_callback' => function ( $request ) {
					return current_user_can( 'manage_options' ) && true === $this->permissions( $request );
				},
				'callback'            => array( $this, 'save_uninstall_preference' ),
			)
		);
		register_rest_route( 'wkmc/v1', '/performance', array(
			'methods' => 'GET,POST', 'callback' => array( Listing_Cache::class, 'settings' ), 'permission_callback' => $permission,
		) );
		register_rest_route( 'wkmc/v1', '/performance/clear', array(
			'methods' => 'POST', 'callback' => array( Listing_Cache::class, 'clear' ), 'permission_callback' => $permission,
		) );
		register_rest_route( 'wkmc/v1', '/mapping/store-views', array(
			'methods'             => 'GET',
			'callback'            => Listing_Cache::endpoint( 'views', array( $this, 'store_views' ) ),
			'permission_callback' => $permission,
		) );
		register_rest_route(
			'wkmc/v1',
			'/mapping/export-options',
			array(
				'methods'             => 'GET',
				'callback'            => Listing_Cache::endpoint( 'defaults', array( $this, 'export_options' ) ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/mapping',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => $permission,
					'args'                => array(
						'revision'      => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
						'connection_id' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
						'config'        => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			'wkmc/v1',
			'/mapping/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => $permission,
				'args'                => array(
					'config'    => array(
						'type'     => 'object',
						'required' => true,
					),
					'source'    => array(
						'type'     => 'object',
						'required' => true,
					),
					'operation' => array(
						'type'     => 'string',
						'enum'     => array( 'create', 'update' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route( 'wkmc/v1', '/mapping/product-attributes', array(
			'methods' => 'GET', 'callback' => Listing_Cache::endpoint( 'attributes', array( $this, 'product_attribute_options' ) ), 'permission_callback' => $permission,
			'args' => array(
				'magento_code' => array( 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,63}$' ),
				'woocommerce_id' => array( 'type' => 'integer', 'minimum' => 1 ),
			),
		) );
		register_rest_route( 'wkmc/v1', '/mapping/product-categories', array( 'methods' => 'GET', 'callback' => Listing_Cache::endpoint( 'categories', array( $this, 'product_category_options' ) ), 'permission_callback' => $permission ) );
		register_rest_route(
			'wkmc/v1',
			'/mapping/categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'categories' ),
				'permission_callback' => $permission,
				'args'                => array(
					'search'  => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
					'include' => array(
						'type'     => 'array',
						'maxItems' => 100,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'default'  => array(),
					),
				),
			)
		);
	}

	/** Fetch the available choices separately so offline mapping drafts remain usable. */
	public function store_views() {
		$repository = new Account_Repository();
		$account = $repository->get();
		$views = Product_Scopes::catalog( $account );
		if ( is_wp_error( $views ) ) {
			return $views;
		}
		if ( ( $repository->get()['revision'] ?? null ) !== $account['revision'] ) {
			return Product_Scopes::unavailable();
		}
		$response = new \WP_REST_Response( array(
			'connection_id' => $account['id'],
			'connected'     => $account['store_code'],
			'views'         => array_values( $views ),
		) );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/** Read attributes/options without changing either store. */
	public function product_attribute_options( $request ) {
		$repository = new \Webkul\MagentoConnector\Accounts\Account_Repository();
		$account    = $repository->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'connection', __( 'Connect and test your Magento account to load attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$secret = ( new \Webkul\MagentoConnector\Core\Crypto() )->decrypt( $account['encrypted_credentials'] );
		if ( is_wp_error( $secret ) ) {
			return $secret; }
		$credentials = json_decode( $secret, true );
		if ( ! is_array( $credentials ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $credentials ) ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'credentials', __( 'Re-enter the integration credentials in Account.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$result = \Webkul\MagentoConnector\Sync\Attribute_Catalog::fetch( new \Webkul\MagentoConnector\Api\Client( $account, $credentials ), $request['magento_code'] ?? '', (int) ( $request['woocommerce_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			return $result; }
		$current = $repository->get();
		if ( ( $current['revision'] ?? '' ) !== $account['revision'] ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'stale', __( 'The account changed. Reload mapping before choosing attributes.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$result['connection_id'] = $account['id'];
		$response                = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/** Read full category paths for explicit product mappings. */
	public function product_category_options() {
		$repository = new \Webkul\MagentoConnector\Accounts\Account_Repository();
		$account    = $repository->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'connection', __( 'Connect and test your Magento account to load category paths.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$secret = ( new \Webkul\MagentoConnector\Core\Crypto() )->decrypt( $account['encrypted_credentials'] );
		if ( is_wp_error( $secret ) ) {
			return $secret; }
		$credentials = json_decode( $secret, true );
		if ( ! is_array( $credentials ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $credentials ) ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'credentials', __( 'Re-enter the integration credentials in Account.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$result = \Webkul\MagentoConnector\Sync\Category_Catalog::fetch( $account, new \Webkul\MagentoConnector\Api\Client( $account, $credentials ) );
		if ( is_wp_error( $result ) ) {
			return $result; }
		$current = $repository->get();
		if ( ( $current['revision'] ?? '' ) !== $account['revision'] ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'stale', __( 'The account changed. Reload mapping before choosing categories.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$result['connection_id'] = $account['id'];
		$response                = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/** Read named export options without exposing credentials or writing remotely. */
	public function export_options() {
		$repository = new \Webkul\MagentoConnector\Accounts\Account_Repository();
		$account    = $repository->get();
		if ( 'connected' !== ( $account['status'] ?? '' ) || empty( $account['encrypted_credentials'] ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'connection', __( 'Connect and test your Magento account to load tax classes and attribute sets.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$secret = ( new \Webkul\MagentoConnector\Core\Crypto() )->decrypt( $account['encrypted_credentials'] );
		if ( is_wp_error( $secret ) ) {
			return $secret; }
		$credentials = json_decode( $secret, true );
		if ( ! is_array( $credentials ) || array_diff( array( 'consumer_key', 'consumer_secret', 'access_token', 'access_token_secret' ), array_keys( $credentials ) ) ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'credentials', __( 'Re-enter the integration credentials in Account.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		}
		$result = \Webkul\MagentoConnector\Sync\Export_Options::fetch( new \Webkul\MagentoConnector\Api\Client( $account, $credentials ) );
		if ( is_wp_error( $result ) ) {
			return $result; }
		$current = $repository->get();
		if ( ( $current['revision'] ?? '' ) !== $account['revision'] ) {
			return \Webkul\MagentoConnector\Sync\Product_Export::error( 'stale', __( 'The account changed. Reload mapping before choosing export defaults.', 'webkul-data-sync-for-magento-and-woocommerce' ), 409 );
		}
		$result['connection_id'] = $account['id'];
		$response                = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/** Local WooCommerce tax sources, including non-taxable statuses. */
	private function tax_sources() {
		$sources = array(
			array(
				'tax_status' => 'taxable',
				'tax_class'  => '',
				'label'      => __( 'Taxable — Standard', 'webkul-data-sync-for-magento-and-woocommerce' ),
			),
		);
		foreach ( \WC_Tax::get_tax_rate_classes() as $tax_class ) {
			$sources[] = array(
				'tax_status' => 'taxable',
				'tax_class'  => $tax_class->slug,
				'label'      => $tax_class->name,
			);
		}
		$sources[] = array(
			'tax_status' => 'shipping',
			'tax_class'  => '',
			'label'      => __( 'Shipping only', 'webkul-data-sync-for-magento-and-woocommerce' ),
		);
		$sources[] = array(
			'tax_status' => 'none',
			'tax_class'  => '',
			'label'      => __( 'Not taxable', 'webkul-data-sync-for-magento-and-woocommerce' ),
		);
		return $sources;
	}

	/**
	 * Require capability and nonce for all reads and writes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions( $request ) {
		return ( new Accounts_Controller() )->permissions( $request );
	}

	/** Change only the preference. Removal is exclusively triggered by WordPress uninstall. */
	public function save_uninstall_preference( $request ) {
		$remove = $request->get_json_params()['removeData'] ?? null;
		if ( ! is_bool( $remove ) ) {
			return new \WP_Error( 'wkmc_uninstall_invalid', __( 'Choose whether to remove connector data.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( $remove !== Uninstaller::enabled() && ! update_option( Uninstaller::OPTION, $remove ? 'yes' : 'no', false ) ) {
			return new \WP_Error( 'wkmc_uninstall_save', __( 'Could not save the uninstall preference.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 500 ) );
		}
		return array( 'removeData' => Uninstaller::enabled() );
	}

	/**
	 * Return a non-cacheable snapshot and supported fields.
	 *
	 * @return \WP_REST_Response
	 */
	public function read() {
		$account = ( new Account_Repository() )->get();
		$response = new \WP_REST_Response(
			array_merge(
				( new Settings() )->get(),
				array(
					'fields'      => Field_Sources::all(),
					'connected_view' => 'connected' === ( $account['status'] ?? '' ) ? $account['store_code'] : '',
					'tax_sources' => $this->tax_sources(),
					'weight_unit' => get_option( 'woocommerce_weight_unit', 'kg' ),
				)
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Save configuration without running synchronization.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function save( $request ) {
		$settings = new Settings();
		$input = array( 'revision' => $request['revision'], 'connection_id' => $request['connection_id'], 'config' => $request['config'] );
		$scopes = $input['config']['product_scopes'] ?? null;
		if ( is_array( $scopes ) ) {
			$before = $settings->get();
			$changed = array();
			foreach ( array( 'import', 'export' ) as $direction ) {
				$code = $scopes[ $direction ] ?? null;
				if ( ! Product_Scopes::valid( $code ) ) {
					return Product_Scopes::unavailable();
				}
				if ( $code !== $before['config']['product_scopes'][ $direction ] && '' !== $code && 'all' !== $code ) {
					$changed[] = $code;
				}
			}
			if ( $changed && $before['revision'] === $input['revision'] && $before['connection_id'] === $input['connection_id'] ) {
				$account = ( new Account_Repository() )->get();
				$views = Product_Scopes::catalog( $account );
				if ( is_wp_error( $views ) ) {
					return $views;
				}
				if ( array_diff( $changed, array_keys( $views ) ) ) {
					return Product_Scopes::unavailable();
				}
				$input['connection_revision'] = $account['revision'];
			}
		}
		return $settings->save( $input );
	}

	/**
	 * Preview normalized, explicitly supplied sample data; never fetch or write.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function preview( $request ) {
		$config = ( new Settings() )->validate( $request['config'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$config    = Settings::for_direction( $config, $config['direction'] );
		$operation = $request['operation'];
		if ( ! $config[ 'create' === $operation ? 'create_new' : 'update_existing' ] ) {
			return new \WP_Error( 'wkmc_operation_disabled', __( 'This product operation is disabled in your settings.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$source = $request['source'];
		if ( ! is_array( $source ) || array_diff( array_keys( $source ), array_keys( Field_Sources::all() ) ) || strlen( wp_json_encode( $source ) ) > 220000 ) {
			return new \WP_Error( 'wkmc_invalid_sample', __( 'Provide a sample containing only the supported product fields.', 'webkul-data-sync-for-magento-and-woocommerce' ), array( 'status' => 400 ) );
		}
		$mapped = ( new Mapper() )->map( $source, $config['profiles'][ $config['direction'] ], $operation );
		if ( is_wp_error( $mapped ) ) {
			return $mapped;
		}
		$mapped = \Webkul\MagentoConnector\Sync\Product_Pricing::apply( $mapped, $config, $config['direction'] );
		if ( is_wp_error( $mapped ) ) { return $mapped; }
		return array(
			'fields'              => $mapped,
			'omitted'             => array_values( array_diff( array_keys( Field_Sources::all() ), array_keys( $mapped ) ) ),
			'categories_verified' => false,
		);
	}

	/**
	 * Search bounded local taxonomy results; include saved selections separately.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function categories( $request ) {
		$args = array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'number'     => 100,
			'orderby'    => 'name',
			'order'      => 'ASC',
			'search'     => sanitize_text_field( $request['search'] ),
		);
		if ( ! empty( $request['include'] ) ) {
			$args['include'] = $request['include'];
			unset( $args['search'] );
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		return array_map(
			static function ( $term ) {
				return array(
					'id'   => (int) $term->term_id,
					'name' => $term->name,
				);
			},
			$terms
		);
	}
}
