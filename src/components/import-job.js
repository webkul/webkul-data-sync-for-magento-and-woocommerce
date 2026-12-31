/** Persistent background import controls and progress; polling never performs product writes. */
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import PublicationSummary from './publication-summary';
import ImportJobProgress from './import-job-progress';

const running = ( job ) =>
	job && [ 'queued', 'running', 'stopping' ].includes( job.status );
const separators = { newline: '\n', comma: ',', semicolon: ';' };

function parseProducts( mode, text, separator ) {
	const entries = text
		.split( separators[ separator ] )
		.map( ( value ) => value.trim() )
		.filter( Boolean );
	const values = [ ...new Set( entries ) ];
	let error = '';
	if ( values.length > 50 ) {
		error = __(
			'Enter up to 50 unique products per import.',
			'webkul-data-sync-for-magento-and-woocommerce'
		);
	} else if (
		mode === 'id' &&
		values.some(
			( id ) =>
				! /^[1-9]\d*$/.test( id ) ||
				! Number.isSafeInteger( Number( id ) )
		)
	) {
		error = __(
			'Enter positive whole Magento IDs using the selected separator.',
			'webkul-data-sync-for-magento-and-woocommerce'
		);
	} else if (
		mode === 'sku' &&
		values.some(
			( sku ) =>
				/[\r\n]/.test( sku ) ||
				[ '.', '..' ].includes( sku ) ||
				new TextEncoder().encode( sku ).length > 191
		)
	) {
		error = __(
			'Check the separator and enter valid SKUs of up to 191 bytes each.',
			'webkul-data-sync-for-magento-and-woocommerce'
		);
	}
	return {
		values: mode === 'id' ? values.map( Number ) : values,
		error,
		duplicates: entries.length !== values.length,
	};
}

function confirmationText( mode, values ) {
	if ( mode === 'all' ) {
		return __(
			'Import all supported Magento products using saved mappings?',
			'webkul-data-sync-for-magento-and-woocommerce'
		);
	}
	if ( values.length > 1 ) {
		return mode === 'sku'
			? sprintf(
					/* translators: %d: number of SKUs. */ __(
						'Import products for these %d Magento SKUs?',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					values.length
				)
			: sprintf(
					/* translators: %d: number of IDs. */ __(
						'Import products for these %d Magento IDs?',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					values.length
				);
	}
	return mode === 'sku'
		? sprintf(
				/* translators: %s: Magento SKU. */ __(
					'Import SKU “%s” from Magento into WooCommerce using your saved import fields?',
					'webkul-data-sync-for-magento-and-woocommerce'
				),
				values[ 0 ]
			)
		: sprintf(
				/* translators: %s: Magento product ID. */ __(
					'Import Magento product ID %s into WooCommerce using your saved import fields?',
					'webkul-data-sync-for-magento-and-woocommerce'
				),
				values[ 0 ]
			);
}

function request( path, method = 'GET', data, query = {} ) {
	return apiFetch( {
		url: addQueryArgs(
			`${ window.wkmcAdmin.restUrl }products/${ path }`,
			query
		),
		method,
		data,
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}

export default function ImportJob( {
	queuedJob,
	active,
	disabled,
	preparedSku,
	onChanged,
	onBusyChange,
	onReadyChange,
} ) {
	const [ context, setContext ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ contextError, setContextError ] = useState( '' );
	const [ mode, setMode ] = useState( 'sku' );
	const [ separator, setSeparator ] = useState( 'newline' );
	const [ sku, setSku ] = useState( '' );
	const [ remoteId, setRemoteId ] = useState( '' );
	const [ confirm, setConfirm ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ pollError, setPollError ] = useState( '' );
	const [ job, setJob ] = useState( null );
	const [ checked, setChecked ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ reload, setReload ] = useState( 0 );
	const [ pollVersion, setPollVersion ] = useState( 0 );
	const pending = useRef( false );
	const epoch = useRef( 0 );
	const jobRef = useRef( null );
	const changedRef = useRef( onChanged );
	const lastProgress = useRef( '' );
	changedRef.current = onChanged;
	const jobRunning = !! running( job );

	useEffect( () => {
		onBusyChange( busy || jobRunning || ! checked || !! pollError );
	}, [ busy, jobRunning, checked, pollError, onBusyChange ] );
	useEffect( () => {
		onReadyChange( !! context?.ready );
	}, [ context, onReadyChange ] );

	useEffect( () => {
		if ( ! active ) {
			return;
		}
		let current = true;
		setLoading( true );
		setContextError( '' );
		request( 'import' )
			.then( ( value ) => {
				if ( current ) {
					setContext( value );
				}
			} )
			.catch( ( failure ) => {
				if ( current ) {
					setContext( null );
					setContextError(
						failure.message ||
							__(
								'Could not load import settings.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
					);
				}
			} )
			.finally( () => {
				if ( current ) {
					setLoading( false );
				}
			} );
		return () => {
			current = false;
		};
	}, [ active, reload ] );

	function acceptJob( value ) {
		jobRef.current = value;
		setJob( value );
		setChecked( true );
		const progress = value
			? `${ value.id }:${ value.processed }:${ value.status }`
			: '';
		if ( progress !== lastProgress.current ) {
			lastProgress.current = progress;
			changedRef.current();
		}
	}

	useEffect( () => {
		if ( ! queuedJob ) {
			return;
		}
		epoch.current++;
		acceptJob( queuedJob );
		setPage( 1 );
		setPollError( '' );
		setPollVersion( ( value ) => value + 1 );
	}, [ queuedJob ] );

	useEffect( () => {
		if ( ! active ) {
			return;
		}
		let current = true;
		let timer;
		async function poll() {
			if ( pending.current ) {
				timer = setTimeout( poll, 3000 );
				return;
			}
			const revision = epoch.current;
			try {
				// Always discover the latest job, including while viewing an older details page.
				let response = await request( 'import-jobs' );
				if ( ! current || revision !== epoch.current ) {
					return;
				}
				if ( response.job?.id !== jobRef.current?.id ) {
					setPage( 1 );
				} else if ( response.job && page > 1 ) {
					response = await request(
						`import-jobs/${ response.job.id }`,
						'GET',
						undefined,
						{ page }
					);
					if ( ! current || revision !== epoch.current ) {
						return;
					}
				}
				acceptJob( response.job );
				setPollError( '' );
			} catch ( failure ) {
				if ( current && revision === epoch.current ) {
					setPollError(
						failure.message ||
							__(
								'Could not refresh import progress. The background job may still be running.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
					);
				}
			} finally {
				if ( current ) {
					timer = setTimeout(
						poll,
						running( jobRef.current ) ? 3000 : 10000
					);
				}
			}
		}
		poll();
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ active, page, pollVersion ] );

	useEffect( () => {
		if ( ! preparedSku ) {
			return;
		}
		setMode( 'sku' );
		setSeparator( 'newline' );
		setSku( preparedSku.sku );
		setConfirm( false );
		const timer = setTimeout( () => {
			const form = document.getElementById( 'wkmc-import-form' );
			form?.scrollIntoView( { block: 'start' } );
			form?.querySelector( 'textarea' )?.focus();
		}, 0 );
		return () => clearTimeout( timer );
	}, [ preparedSku ] );

	const isSku = mode === 'sku';
	const text = isSku ? sku : remoteId;
	const {
		values,
		error: inputError,
		duplicates,
	} = parseProducts( mode, mode === 'all' ? '' : text, separator );
	const batch = values.length > 1;
	let submitLabel =
		mode === 'all'
			? __( 'Import All', 'webkul-data-sync-for-magento-and-woocommerce' )
			: __( 'Import product', 'webkul-data-sync-for-magento-and-woocommerce' );
	if ( batch ) {
		submitLabel = sprintf(
			/* translators: %d: unique product count. */ __(
				'Import products (%d)',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
			values.length
		);
	}
	const validIdentity =
		mode === 'all' || ( values.length > 0 && ! inputError );
	const canStart =
		! disabled &&
		! busy &&
		! jobRunning &&
		! loading &&
		checked &&
		! pollError &&
		context?.ready &&
		validIdentity;

	async function mutate( action = '' ) {
		if ( pending.current || disabled || ( ! action && ! canStart ) ) {
			return;
		}
		pending.current = true;
		epoch.current++;
		setBusy( true );
		setConfirm( false );
		setError( '' );
		try {
			let data;
			if ( ! action ) {
				data = {
					mode,
					connection_revision: context.connection_revision,
					mapping_revision: context.mapping_revision,
				};
				if ( batch ) {
					data.identifiers = values;
				} else if ( mode !== 'all' ) {
					data[ isSku ? 'sku' : 'remote_id' ] = values[ 0 ];
				}
			}
			const response = await request(
				action ? `import-jobs/${ job.id }/${ action }` : 'import-jobs',
				'POST',
				data
			);
			acceptJob( response.job );
			setPage( 1 );
			setPollError( '' );
		} catch ( failure ) {
			setError(
				failure.message ||
					__(
						'Could not change the import job. Refresh progress before trying again.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
		} finally {
			pending.current = false;
			setBusy( false );
			setPollVersion( ( value ) => value + 1 );
		}
	}

	return (
		<>
			<Card className="wkmc-card">
				<CardBody>
					<h2>
						{ __(
							'Import Magento products',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</h2>
					<p>
						{ __(
							'Import Magento products in the background using saved mappings.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
					{ contextError && (
						<Notice status="error" isDismissible={ false }>
							{ contextError }{ ' ' }
							<Button
								variant="link"
								disabled={
									loading || busy || disabled || jobRunning
								}
								onClick={ () =>
									setReload( ( value ) => value + 1 )
								}
							>
								{ __(
									'Retry',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						</Notice>
					) }
					{ error && (
						<Notice
							status="error"
							onRemove={ () => setError( '' ) }
						>
							{ error }
						</Notice>
					) }
					{ loading && (
						<p role="status">
							<Spinner />
							{ __(
								'Loading import settings…',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</p>
					) }
					{ ! loading && context && ! context.ready && (
						<p>
							{ __(
								'Connect Magento and save Import Mapping to begin.',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</p>
					) }
					{ context && (
						<form
							id="wkmc-import-form"
							className="wkmc-import-form"
							onSubmit={ ( event ) => {
								event.preventDefault();
								if ( canStart ) {
									setConfirm( true );
								}
							} }
						>
							<fieldset
								disabled={
									disabled ||
									busy ||
									jobRunning ||
									loading ||
									! context.ready
								}
							>
								<legend className="screen-reader-text">
									{ __(
										'Product import options',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</legend>
								<SelectControl
									aria-required="true"
									label={ __(
										'Import method',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									value={ mode }
									onChange={ setMode }
									options={ [
										{
											value: 'all',
											label: __(
												'Import All',
												'webkul-data-sync-for-magento-and-woocommerce'
											),
										},
										{
											value: 'sku',
											label: __(
												'Import by SKU',
												'webkul-data-sync-for-magento-and-woocommerce'
											),
										},
										{
											value: 'id',
											label: __(
												'Import by ID',
												'webkul-data-sync-for-magento-and-woocommerce'
											),
										},
									] }
								/>
								{ mode !== 'all' && (
									<>
										<SelectControl
											label={ __(
												'Separator',
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
											value={ separator }
											onChange={ setSeparator }
											options={ [
												{
													value: 'newline',
													label: __(
														'New line',
														'webkul-data-sync-for-magento-and-woocommerce'
													),
												},
												{
													value: 'comma',
													label: __(
														'Comma (,)',
														'webkul-data-sync-for-magento-and-woocommerce'
													),
												},
												{
													value: 'semicolon',
													label: __(
														'Semicolon (;)',
														'webkul-data-sync-for-magento-and-woocommerce'
													),
												},
											] }
										/>
										<TextareaControl
											label={
												isSku
													? __(
															'Magento product SKU',
															'webkul-data-sync-for-magento-and-woocommerce'
														)
													: __(
															'Magento product ID',
															'webkul-data-sync-for-magento-and-woocommerce'
														)
											}
											value={ text }
											rows={ 3 }
											required
											onChange={
												isSku ? setSku : setRemoteId
											}
											placeholder={ ( isSku
												? [ 'SKU-001', 'SKU-002' ]
												: [ '101', '102' ]
											).join( separators[ separator ] ) }
											help={
												isSku
													? __(
															'Enter up to 50 SKUs. Choose a separator that does not appear in your SKUs.',
															'webkul-data-sync-for-magento-and-woocommerce'
														)
													: __(
															'Enter up to 50 Magento product IDs using the selected separator.',
															'webkul-data-sync-for-magento-and-woocommerce'
														)
											}
										/>
										{ inputError && (
											<Notice
												status="error"
												isDismissible={ false }
											>
												{ inputError }
											</Notice>
										) }
										{ ! inputError && duplicates && (
											<p role="status">
												{ __(
													'Duplicate entries will be imported only once.',
													'webkul-data-sync-for-magento-and-woocommerce'
												) }
											</p>
										) }
									</>
								) }
								<div className="wkmc-form-actions">
									<Button
										variant="primary"
										type="submit"
										disabled={ ! canStart }
									>
										{ submitLabel }
									</Button>
								</div>
							</fieldset>
						</form>
					) }
					{ confirm && (
						<Modal
							title={ __(
								'Confirm product import',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							onRequestClose={ () => setConfirm( false ) }
						>
							<p>{ confirmationText( mode, values ) }</p>
							{ batch && (
								<ol className="wkmc-import-identifiers">
									{ values.map( ( value ) => (
										<li key={ value }>{ value }</li>
									) ) }
								</ol>
							) }
							<p>
								{ __(
									'Linked products may be updated using Import Mapping.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</p>
							<p>
								{ mode === 'all' || batch
									? __(
											'Products in Trash are skipped. Permanently deleted products can be recreated when creation is enabled.',
											'webkul-data-sync-for-magento-and-woocommerce'
										)
									: __(
											'This import can restore the linked product from Trash or recreate it if permanently deleted.',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
							</p>
							<PublicationSummary
								policy={ context?.product_status }
								direction="import"
							/>
							<p>
								{ __(
									'Uses basic Magento stock quantities. Images follow saved settings.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</p>
							<div className="wkmc-form-actions">
								<Button
									variant="secondary"
									onClick={ () => setConfirm( false ) }
								>
									{ __(
										'Cancel',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
								<Button
									variant="primary"
									disabled={ ! canStart }
									onClick={ () => mutate() }
								>
									{ __(
										'Confirm import',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</div>
						</Modal>
					) }
				</CardBody>
			</Card>
			{ pollError && (
				<Notice status="error" onRemove={ () => setPollError( '' ) }>
					{ pollError }{ ' ' }
					<Button
						variant="link"
						onClick={ () =>
							setPollVersion( ( value ) => value + 1 )
						}
					>
						{ __(
							'Retry',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
				</Notice>
			) }
			{ ! checked && ! pollError && active && (
				<p role="status">
					<Spinner />
					{ __(
						'Checking background imports…',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</p>
			) }
			{ job && (
				<ImportJobProgress
					job={ job }
					busy={ busy || disabled }
					onAction={ mutate }
					onPageChange={ setPage }
				/>
			) }
		</>
	);
}
