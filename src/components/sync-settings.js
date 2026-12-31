/** Synchronization preferences stored with the existing mapping configuration. */
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	Notice,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import TagSettings from './tag-settings';
import ImageSettings from './image-settings';
import PublicationSettings from './publication-settings';

function request( method = 'GET', data ) {
	return apiFetch( {
		url: `${ window.wkmcAdmin.restUrl }mapping`,
		method,
		data,
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}

export default function SyncSettings( { section } ) {
	const [ snapshot, setSnapshot ] = useState( null );
	const [ config, setConfig ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ message, setMessage ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		setMessage( '' );
		request()
			.then( ( value ) => {
				if ( active ) {
					setSnapshot( value );
					setConfig( value.config );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setConfig( null );
					setError( failure.message );
				}
			} )
			.finally( () => {
				if ( active ) setLoading( false );
			} );
		return () => {
			active = false;
		};
	}, [ reload ] );
	function change( next ) {
		setConfig( next );
		setMessage( '' );
	}
	function changeOperations( next ) {
		change( {
			...config,
			operations: {
				...config.operations,
				[ section ]: { ...config.operations[ section ], ...next },
			},
		} );
	}
	async function save( event ) {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		setMessage( '' );
		const next = { ...snapshot.config };
		for ( const key of [
			'operations',
			'images',
			'tags',
			'product_status',
		] ) {
			next[ key ] = {
				...next[ key ],
				[ section ]: config[ key ][ section ],
			};
		}
		try {
			const value = await request( 'POST', {
				revision: snapshot.revision,
				connection_id: snapshot.connection_id,
				config: next,
			} );
			setSnapshot( { ...snapshot, ...value } );
			setConfig( value.config );
			setMessage(
				__(
					'Settings saved.',
					'webkul-data-sync-for-magento-and-woocommerce'
				)
			);
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setBusy( false );
		}
	}
	return (
		<Card className="wkmc-card wkmc-settings-panel">
			<CardBody>
				{ loading && <Spinner /> }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ message && (
					<Notice status="success" isDismissible={ false }>
						{ message }
					</Notice>
				) }
				{ ! loading && config && (
					<form onSubmit={ save }>
						{ snapshot.scope_changed && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'Store changed. Review settings and mappings before synchronizing products.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Notice>
						) }
						<fieldset disabled={ busy }>
							<legend>
								<h3>
									{ __(
										'Product synchronization',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</h3>
							</legend>
							<div className="wkmc-mapping-options">
								<ToggleControl
									className="wkmc-setting-toggle"
									label={ __(
										'Allow new products',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									checked={
										config.operations[ section ].create_new
									}
									onChange={ ( value ) =>
										changeOperations( {
											create_new: value,
										} )
									}
								/>
								<ToggleControl
									className="wkmc-setting-toggle"
									label={ __(
										'Allow updates to existing products',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									checked={
										config.operations[ section ]
											.update_existing
									}
									onChange={ ( value ) =>
										changeOperations( {
											update_existing: value,
										} )
									}
								/>
							</div>
							<ImageSettings
								direction={ section }
								value={ config.images?.[ section ] }
								disabled={ busy }
								onChange={ ( policy ) =>
									change( {
										...config,
										images: {
											...config.images,
											[ section ]: policy,
										},
									} )
								}
							/>
							<TagSettings
								value={ config.tags?.[ section ] }
								disabled={ busy }
								onChange={ ( tags ) =>
									change( {
										...config,
										tags: {
											...config.tags,
											[ section ]: tags,
										},
									} )
								}
							/>
							<PublicationSettings
								direction={ section }
								value={ config.product_status?.[ section ] }
								onChange={ ( policy ) =>
									change( {
										...config,
										product_status: {
											...config.product_status,
											[ section ]: policy,
										},
									} )
								}
							/>
							<div className="wkmc-settings-save-bar">
								<Button
									type="submit"
									variant="primary"
									disabled={ busy }
									isBusy={ busy }
								>
									{ __(
										'Save settings',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</div>
						</fieldset>
					</form>
				) }
				{ error && ( <Button
					variant="secondary"
					disabled={ busy || loading }
					onClick={ () => setReload( ( value ) => value + 1 ) }
				>
					{ __(
						'Retry',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button> ) }
			</CardBody>
		</Card>
	);
}
