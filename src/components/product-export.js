/** Explicit one-product export using the saved export mapping. */
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

function request( method = 'GET', data ) {
	return apiFetch( {
		url: `${ window.wkmcAdmin.restUrl }products/${ method === 'POST' ? 'export-jobs' : 'export' }`,
		method,
		data,
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}

export default function ProductExport( {
	product,
	onChanged = () => {},
	onQueued = () => {},
	onBusyChange = () => {},
} ) {
	const [ context, setContext ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ sku, setSku ] = useState( product?.sku || '' );
	const [ attributeSet, setAttributeSet ] = useState(
		String( product?.listing?.attribute_set_id ?? '' )
	);
	const [ taxClass, setTaxClass ] = useState(
		String( product?.listing?.tax_class_id ?? '' )
	);
	const grouped = product?.type === 'grouped';
	const [ weight, setWeight ] = useState( product?.listing?.weight ?? '' );
	const [ result, setResult ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	const [ saved, setSaved ] = useState( false );
	const inherited = product?.creation_defaults?.values || {};
	const complete = [
		attributeSet || inherited.attribute_set_id,
		taxClass === '' ? inherited.tax_class_id : taxClass,
		...( grouped ? [] : [ weight === '' ? inherited.weight : weight ] ),
	].every(
		( value ) => value !== '' && value !== null && value !== undefined
	);
	const needsCreation =
		! product ||
		! [ 'exported', 'needs_review' ].includes( product.status );
	const supported = ! product || product.supported;
	useEffect( () => {
		onBusyChange( busy );
	}, [ busy, onBusyChange ] );
	async function persistListing() {
		if ( ! product ) {
			return;
		}
		await apiFetch( {
			url: `${ window.wkmcAdmin.restUrl }products/export-list/${ product.id }`,
			method: 'POST',
			headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
			data: {
				mapping_revision: context.mapping_revision,
				connection_revision: product
					? product.connection_revision
					: context.connection_revision,
				attribute_set_id:
					attributeSet === '' ? null : Number( attributeSet ),
				tax_class_id: taxClass === '' ? null : Number( taxClass ),
				...( grouped ? {} : { weight: weight === '' ? null : weight } ),
			},
		} );
		setSaved( true );
		onChanged();
	}
	async function saveListing() {
		setBusy( true );
		setError( '' );
		setSaved( false );
		try {
			await persistListing();
		} catch ( failure ) {
			setError(
				failure.message ||
					__(
						'Could not save listing.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
		} finally {
			setBusy( false );
		}
	}
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		setResult( null );
		request()
			.then( ( value ) => {
				if ( active ) {
					if (
						product &&
						product.connection_revision !==
							value.connection_revision
					) {
						setContext( null );
						setError(
							__(
								'The Magento store changed. Close this editor and reopen the product from the refreshed list.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
						);
						onChanged();
						return;
					}
					if (
						product?.mapping_revision !== undefined &&
						product.mapping_revision !== value.mapping_revision
					) {
						setContext( null );
						setError(
							__(
								'Export mappings changed. Close this editor and reopen the product from the refreshed list.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
						);
						onChanged();
						return;
					}
					setContext( value );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setContext( null );
					setError(
						failure.message ||
							__(
								'Could not load export settings.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
					);
				}
			} )
			.finally( () => {
				if ( active ) {
					setLoading( false );
				}
			} );
		return () => {
			active = false;
		};
	}, [ reload, product, onChanged ] );
	async function exportProduct() {
		if ( busy ) {
			return;
		}
		setBusy( true );
		setError( '' );
		setResult( null );
		const data = {
			mode: 'single',
			sku,
			...( product ? { product_id: product.id } : {} ),
			connection_revision: product
				? product.connection_revision
				: context.connection_revision,
			mapping_revision: context.mapping_revision,
			price_acknowledged: true,
		};
		if ( attributeSet !== '' ) {
			data.attribute_set_id = Number( attributeSet );
		}
		if ( taxClass !== '' ) {
			data.tax_class_id = Number( taxClass );
		}
		if ( ! grouped && weight !== '' ) {
			data.weight = weight;
		}
		try {
			await persistListing();
			const queued = await request( 'POST', data );
			setResult( { message: __( 'Product export queued. Follow export progress above; you can leave this page.', 'webkul-data-sync-for-magento-and-woocommerce' ) } );
			onQueued( queued.job );
		} catch ( failure ) {
			setError(
				failure.message ||
					__(
						'Export did not finish. Review the Magento product before retrying.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
		} finally {
			onChanged();
			setBusy( false );
		}
	}
	return (
		<Card className="wkmc-card">
			<CardBody>
				{ product && (
					<p>
						<strong>{ product.name }</strong>
					</p>
				) }
				{ product && ! supported && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Export supports physical simple and variable products with SKUs, excluding downloads.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Notice>
				) }
				{ saved && (
					<Notice status="success" onRemove={ () => setSaved( false ) }>
						{ __(
							'Listing saved.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Notice>
				) }
				{ loading && (
					<p role="status">
						<Spinner />
						{ __(
							'Loading export settings…',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
				{ error && (
					<Notice status="error" onRemove={ () => setError( '' ) }>
						{ error }
					</Notice>
				) }
				{ ! loading && context && ! context.ready && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Verify the connection and save Export Mapping, then reopen this export form.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Notice>
				) }
				{ ! loading && context && (
					<form
						className="wkmc-import-form"
						onSubmit={ ( event ) => {
							event.preventDefault();
							if (
								! busy &&
								context.ready &&
								sku &&
								supported &&
								( ! product || ! needsCreation || complete )
							) {
								exportProduct();
							}
						} }
					>
						<fieldset disabled={ busy || ! context.ready }>
							<legend className="screen-reader-text">
								{ __(
									'Manual product export',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</legend>
							<TextControl
								label={ __(
									'WooCommerce product SKU',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								value={ sku }
								readOnly={ !! product }
								required={ ! product }
								maxLength={ 64 }
								onChange={ ( value ) => {
									setSku( value );
									setResult( null );
								} }
							/>
							<TextControl
								label={ __(
									'Magento attribute-set ID',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								type="number"
								min="1"
								step="1"
								value={ attributeSet }
								placeholder={
									inherited.attribute_set_id === null ||
									inherited.attribute_set_id === undefined
										? __(
												'No default configured',
												'webkul-data-sync-for-magento-and-woocommerce'
											)
										: String( inherited.attribute_set_id )
								}
								aria-required={ needsCreation && ( inherited.attribute_set_id === null || inherited.attribute_set_id === undefined || inherited.attribute_set_id === '' ) }
								onChange={ ( value ) => {
									setAttributeSet( value );
									setSaved( false );
								} }
							/>
							<TextControl
								label={ __(
									'Magento tax-class ID',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								type="number"
								min="0"
								step="1"
								value={ taxClass }
								placeholder={
									inherited.tax_class_id === null ||
									inherited.tax_class_id === undefined
										? __(
												'No tax mapping',
												'webkul-data-sync-for-magento-and-woocommerce'
											)
										: String( inherited.tax_class_id )
								}
								aria-required={ needsCreation && ( inherited.tax_class_id === null || inherited.tax_class_id === undefined || inherited.tax_class_id === '' ) }
								onChange={ ( value ) => {
									setTaxClass( value );
									setSaved( false );
								} }
							/>
							{ grouped ? (
								<p>{ __( 'Each child product uses its own weight and export settings.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
							) : (
								<TextControl
									label={ __(
										'Product weight in Magento units',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									type="number"
									min="0"
									step="0.0001"
									value={ weight }
									placeholder={
										inherited.weight === null ||
										inherited.weight === undefined
											? __(
													'No inherited weight',
													'webkul-data-sync-for-magento-and-woocommerce'
												)
											: String( inherited.weight )
									}
									aria-required={ needsCreation && ( inherited.weight === null || inherited.weight === undefined || inherited.weight === '' ) }
									onChange={ ( value ) => {
										setWeight( value );
										setSaved( false );
									} }
								/>
							) }
							{ product && supported && needsCreation && ! complete && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'To export this product, fill in the fields without defaults or configure them in Export Mapping.',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Notice>
							) }
							{ product && (
								<Button
									variant="secondary"
									type="button"
									disabled={ busy }
									onClick={ ( event ) => {
										if (
											event.currentTarget
												.closest( 'form' )
												.reportValidity()
										) {
											saveListing();
										}
									} }
								>
									{ __(
										'Save listing',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							) }
							<Button
								variant="primary"
								type="submit"
								disabled={
									busy ||
									! context.ready ||
									! sku ||
									! supported ||
									( product && needsCreation && ! complete )
								}
							>
								{ __(
									'Export product',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						</fieldset>
					</form>
				) }
				<div className="wkmc-form-actions">
					{ error && ( <Button
						variant="secondary"
						disabled={ busy || loading }
						onClick={ () => setReload( reload + 1 ) }
					>
						{ __(
							'Retry',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button> ) }
				</div>
				{ busy && (
					<p role="status">
						<Spinner />
						{ __(
							'Queuing product export…',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
				{ result && (
					<Notice status="success" onRemove={ () => setResult( null ) }>
						{ result.message && <p>{ result.message }</p> }
						{ result.outcome === 'created' &&
							sprintf(
								/* translators: %d: Magento product ID. */ __(
									'Created Magento product #%d. Review its publication status, tax class, weight, inventory and website assignment in Magento.',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								result.remote_id
							) }
						{ result.outcome === 'updated' &&
							sprintf(
								/* translators: %d: Magento product ID. */ __(
									'Updated linked Magento product #%d.',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								result.remote_id
							) }
						{ result.outcome === 'recovered' &&
							__(
								'Recovered the confirmed export link without another Magento write. Export again to apply current fields.',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
					</Notice>
				) }
			</CardBody>
		</Card>
	);
}
