import { metadata, CacheInfo } from './listing-cache';
/** Store-scoped defaults used only when creating Magento products. */
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
	Tooltip,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

function Help( { label, text } ) {
	return (
		<Tooltip text={ text }>
			<Button
				type="button"
				variant="tertiary"
				className="wkmc-import-help"
				label={ label }
				showTooltip={ false }
			>
				<span
					className="dashicons dashicons-editor-help"
					aria-hidden="true"
				/>
			</Button>
		</Tooltip>
	);
}

export default function ExportCreationSettings( {
	value,
	onChange,
	disabled,
	connectionId,
	taxSources,
	weightUnit,
} ) {
	const [ choices, setChoices ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		setChoices( null );
		metadata( window.wkmcAdmin.restUrl + 'mapping/export-options', {}, reload > 0 ).then( ( result ) => {
				if ( ! active ) {
					return;
				}
				if ( result.connection_id !== connectionId ) {
					setError(
						__(
							'The account changed. Reload all mappings before choosing defaults.',
							'webkul-data-sync-for-magento-and-woocommerce'
						)
					);
					return;
				}
				setChoices( result );
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setError(
						failure.message ||
							__(
								'Could not load Magento choices.',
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
	}, [ connectionId, reload ] );
	const update = ( patch ) => onChange( { ...value, ...patch } );
	const options = ( items, current ) => {
		const result = [
			{
				value: '',
				label: __(
					'— Select —',
					'webkul-data-sync-for-magento-and-woocommerce'
				),
			},
			...( items || [] ).map( ( item ) => ( {
				value: String( item.id ),
				label: item.name,
			} ) ),
		];
		if (
			current !== null &&
			! result.some( ( item ) => item.value === String( current ) )
		) {
			result.push( {
				value: String( current ),
				label: sprintf(
					/* translators: %d: saved Magento identifier. */ __(
						'Saved ID %d (not in loaded choices)',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					current
				),
			} );
		}
		return result;
	};
	const sources = taxSources || [];
	const sourceOptions = sources.map( ( source ) => ( {
		value: `${ source.tax_status }:${ source.tax_class }`,
		label: source.label,
	} ) );
	const rowChange = ( index, patch ) =>
		update( {
			tax_classes: value.tax_classes.map( ( row, i ) =>
				i === index ? { ...row, ...patch } : row
			),
		} );
	return (
		<Card className="wkmc-card wkmc-export-defaults">
			<CardBody>
				<CacheInfo cache={ choices?.cache } disabled={ disabled || loading } onRefresh={ () => setReload( reload + 1 ) } />
				<div className="wkmc-import-heading">
					<h2>
						{ __(
							'New product defaults',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</h2>
					<Help
						label={ __(
							'New product defaults help',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						text={ __(
							'Defaults for new Magento products; listing overrides take priority.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					/>
				</div>
				{ loading && (
					<p role="status">
						<Spinner />
						{ __(
							'Loading Magento choices…',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
				{ error && (
					<Notice status="warning" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<fieldset disabled={ disabled }>
					<legend className="screen-reader-text">
						{ __(
							'Export creation settings',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</legend>
					<SelectControl
						label={ __(
							'Default Magento attribute set',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={
							value.attribute_set_id === null
								? ''
								: String( value.attribute_set_id )
						}
						options={ options(
							choices?.attribute_sets,
							value.attribute_set_id
						) }
						disabled={ ! choices }
						onChange={ ( id ) =>
							update( {
								attribute_set_id:
									id === '' ? null : Number( id ),
							} )
						}
					/>
					<div className="wkmc-import-heading">
						<h3>
							{ __(
								'Weight mapping',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</h3>
						<Help
							label={ __(
								'Weight mapping help',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							text={ sprintf(
								/* translators: %s: WooCommerce weight unit. */ __(
									'Convert WooCommerce weights (%s) to the selected Magento unit.',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								weightUnit
							) }
						/>
					</div>
					<SelectControl
						label={ __(
							'Weight source',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						aria-required="true"
						value={ value.weight_source }
						options={ [
							{
								value: 'woocommerce',
								label: __(
									'WooCommerce product weight',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
							},
							{
								value: 'manual',
								label: __(
									'Enter per product',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
							},
						] }
						onChange={ ( weightSource ) =>
							update( { weight_source: weightSource } )
						}
					/>
					{ value.weight_source === 'woocommerce' && (
						<SelectControl
							label={ __(
								'Magento weight unit',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							aria-required="true"
							value={ value.magento_weight_unit }
							options={ [
								{
									value: '',
									label: __(
										'— Select —',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
								{
									value: 'kg',
									label: __(
										'Kilograms (kg)',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
								{
									value: 'lbs',
									label: __(
										'Pounds (lbs)',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
							] }
							onChange={ ( magentoWeightUnit ) =>
								update( {
									magento_weight_unit: magentoWeightUnit,
								} )
							}
						/>
					) }
					<TextControl
						label={ __(
							'Default weight',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						type="number"
						min="0"
						max="99999999.9999"
						step="0.0001"
						value={ value.default_weight ?? '' }
						onChange={ ( weight ) =>
							update( { default_weight: weight === '' ? null : weight } )
						}
						help={ value.weight_source === 'woocommerce'
							? __(
									'Optional. Enter a weight in Magento units to use when both the listing and WooCommerce product weights are empty.',
									'webkul-data-sync-for-magento-and-woocommerce'
							  )
							: __(
									'Optional. Enter a weight in Magento units to use when the listing weight is empty.',
									'webkul-data-sync-for-magento-and-woocommerce'
							  ) }
					/>
					<div className="wkmc-import-heading">
						<h3>
							{ __(
								'Tax class mapping',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</h3>
						<Help
							label={ __(
								'Tax class mapping help',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							text={ __(
								'Match WooCommerce tax classes to Magento tax classes.',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						/>
					</div>
					{ value.tax_classes.map( ( row, index ) => {
						const key = `${ row.tax_status }:${ row.tax_class }`;
						const available = sourceOptions.filter(
							( source ) =>
								source.value === key ||
								! value.tax_classes.some(
									( other ) =>
										`${ other.tax_status }:${ other.tax_class }` ===
										source.value
								)
						);
						if (
							! available.some(
								( source ) => source.value === key
							)
						) {
							available.push( { value: key, label: key } );
						}
						return (
							<div className="wkmc-tax-mapping-row" key={ index }>
								<SelectControl
									label={ sprintf(
										/* translators: %d: tax mapping row number. */ __(
											'WooCommerce tax class %d',
											'webkul-data-sync-for-magento-and-woocommerce'
										),
										index + 1
									) }
									aria-required="true"
									value={ key }
									options={ available }
									onChange={ ( source ) => {
										const [ taxStatus, taxClass ] =
											source.split( ':' );
										rowChange( index, {
											tax_status: taxStatus,
											tax_class: taxClass,
										} );
									} }
								/>
								<SelectControl
									label={ sprintf(
										/* translators: %d: tax mapping row number. */ __(
											'Magento tax class %d',
											'webkul-data-sync-for-magento-and-woocommerce'
										),
										index + 1
									) }
									aria-required="true"
									value={
										row.magento_id === null
											? ''
											: String( row.magento_id )
									}
									options={ options(
										choices?.tax_classes,
										row.magento_id
									) }
									disabled={ ! choices }
									onChange={ ( id ) =>
										rowChange( index, {
											magento_id:
												id === '' ? null : Number( id ),
										} )
									}
								/>
								<Button
									variant="tertiary"
									isDestructive
									label={ sprintf(
										/* translators: %d: tax mapping row number. */ __(
											'Remove tax mapping %d',
											'webkul-data-sync-for-magento-and-woocommerce'
										),
										index + 1
									) }
									onClick={ () =>
										update( {
											tax_classes:
												value.tax_classes.filter(
													( _, i ) => i !== index
												),
										} )
									}
								>
									{ __(
										'Remove',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</div>
						);
					} ) }
					<div className="wkmc-form-actions">
						<Button
							variant="secondary"
							disabled={
								! choices ||
								value.tax_classes.length >=
									Math.min( sources.length, 100 )
							}
							onClick={ () => {
								const source = sources.find(
									( candidate ) =>
										! value.tax_classes.some(
											( row ) =>
												row.tax_status ===
													candidate.tax_status &&
												row.tax_class ===
													candidate.tax_class
										)
								);
								if ( source ) {
									update( {
										tax_classes: [
											...value.tax_classes,
											{
												tax_status: source.tax_status,
												tax_class: source.tax_class,
												magento_id: null,
											},
										],
									} );
								}
							} }
						>
							{ __(
								'Add tax mapping',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
						{ error && ( <Button
							variant="tertiary"
							disabled={ loading }
							onClick={ () => setReload( ( n ) => n + 1 ) }
						>
							{ __(
								'Retry',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button> ) }
					</div>
				</fieldset>
			</CardBody>
		</Card>
	);
}
