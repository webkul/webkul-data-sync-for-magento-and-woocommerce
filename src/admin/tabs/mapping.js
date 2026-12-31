import { useExtensions, ExtensionScreen } from "../extensions";
import AttributeMapping from '../../components/attribute-mapping';
import ProductCategoryMapping from '../../components/product-category-mapping';
import { readTab, saveTab } from '../router';
/** Save import, export and category mapping settings. */
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CheckboxControl,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import CategoryMapping from '../../components/category-mapping';
import CategoryImageJobs from '../../components/category-image-jobs';
import ExportCreationSettings from '../../components/export-creation-settings';
import ProductStoreScope, { useStoreViews } from '../../components/product-store-scope';

function request( suffix = '', method = 'GET', data ) {
	return apiFetch( {
		url: `${ window.wkmcAdmin.restUrl }mapping${ suffix }`,
		method,
		data,
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}

export default function Mapping() {
	const { mappingTabs, mappingSections } = useExtensions();
	const [ section, setSection ] = useState( () => readTab( 'mapping_tab', [ 'import', 'export', 'categories', 'attributes', ...mappingTabs.map((entry)=>entry.name) ], 'import' ) );
	const [ snapshot, setSnapshot ] = useState( null );
	const [ config, setConfig ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ message, setMessage ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const catalog = useStoreViews( snapshot?.connection_id, snapshot?.connected_view );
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
					setSnapshot( null );
					setConfig( null );
					setError(
						failure.message ||
							__(
								'Could not load mappings.',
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
	}, [ reload ] );
	function change( next ) {
		setConfig( next );
		setMessage( '' );
	}
	// A direction save must preserve other providers and unsaved edits on the other tab.
	function sectionFields( settings ) {
		const fields = { ...snapshot.config.field_extensions };
		for ( const { name } of mappingSections ) {
			const rules = { ...fields[ name ] };
			const value = settings.field_extensions?.[ name ]?.[ section ];
			if ( value ) rules[ section ] = value;
			else delete rules[ section ];
			if ( Object.keys( rules ).length ) fields[ name ] = rules;
			else delete fields[ name ];
		}
		return Object.keys( fields ).length ? fields : [];
	}
	function payload() {
		if ( section === 'attributes' ) { return { ...snapshot.config, product_attributes: ( config.product_attributes || [] ).filter( ( row ) => row.woocommerce_id || row.magento_code ).map( ( row ) => ( { ...row, options: row.options.filter( ( option ) => option.woocommerce_id || option.magento_id ) } ) ) }; }
		if ( section === 'categories' ) {
			return {
				...snapshot.config,
				product_categories: {
					version: 2,
					// An untouched empty row is a UI placeholder, not a saved mapping.
					pairs: ( config.product_categories?.pairs || [] ).filter( ( pair ) => pair.woocommerce.length || pair.magento.length ),
				},
				categories: config.categories.map( ( row ) => ( {
					magento_id: Number( row.magento_id ),
					woocommerce_id: Number( row.woocommerce_id ),
				} ) ),
			};
		}
		return {
			...snapshot.config,
			direction: section,
			product_scopes: {
				import: '', export: '', ...snapshot.config.product_scopes,
				[ section ]: config.product_scopes?.[ section ] ?? '',
			},
			field_extensions: sectionFields( config ),
			export_creation:
				section === 'export'
					? config.export_creation
					: snapshot.config.export_creation,
			profiles: {
				...snapshot.config.profiles,
				[ section ]: config.profiles[ section ],
			},
			operations: {
				...snapshot.config.operations,
				[ section ]: config.operations[ section ],
			},
		};
	}

	async function save() {
		setBusy( true );
		setError( '' );
		setMessage( '' );
		try {
			const value = await request( '', 'POST', {
				revision: snapshot.revision,
				connection_id: snapshot.connection_id,
				config: payload(),
			} );
			setSnapshot( { ...snapshot, ...value } );
			setConfig( ( current ) =>
				section === 'attributes' ? { ...current, product_attributes: value.config.product_attributes } : section === 'categories'
					? { ...current, categories: value.config.categories, product_categories: value.config.product_categories }
					: {
							...current,
							product_scopes: { ...current.product_scopes, [ section ]: value.config.product_scopes?.[ section ] ?? '' },
							tags: { ...current.tags, [ section ]: value.config.tags[ section ] },
							images: { ...current.images, [ section ]: value.config.images[ section ] },
							product_status: { ...current.product_status, [ section ]: value.config.product_status[ section ] },
							export_creation:
								section === 'export'
									? value.config.export_creation
									: current.export_creation,
							profiles: {
								...current.profiles,
								[ section ]: value.config.profiles[ section ],
							},
							operations: {
								...current.operations,
								[ section ]: value.config.operations[ section ],
							},
						}
			);
			setMessage(
				__(
					'Mappings saved. No products or categories were changed.',
					'webkul-data-sync-for-magento-and-woocommerce'
				)
			);
		} catch ( failure ) {
			setError(
				failure.message ||
					__(
						'Could not save mappings.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
		} finally {
			setBusy( false );
		}
	}
	if ( loading ) {
		return (
			<p role="status">
				<Spinner />
				{ __(
					'Loading mappings…',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</p>
		);
	}
	if ( ! config ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error }{ ' ' }
				<Button
					variant="secondary"
					onClick={ () => setReload( reload + 1 ) }
				>
					{ __(
						'Retry loading mappings',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button>
			</Notice>
		);
	}
	const fields = snapshot.fields;
	const profile = config.profiles[ section ];
	function changeProfile( next ) {
		change( {
			...config,
			profiles: { ...config.profiles, [ section ]: next },
		} );
	}
	const dirty = section === 'attributes' ? JSON.stringify( config.product_attributes ) !== JSON.stringify( snapshot.config.product_attributes ) :
		section === 'categories'
			? JSON.stringify( [ config.categories, config.product_categories ] ) !==
				JSON.stringify( [ snapshot.config.categories, snapshot.config.product_categories ] )
			: JSON.stringify( [
					section === 'export' ? config.export_creation : null,
					sectionFields( config ),
					config.product_scopes?.[ section ] ?? '',
					config.tags?.[ section ],
					config.profiles[ section ],
					config.operations[ section ],
				] ) !==
				JSON.stringify( [
					section === 'export'
						? snapshot.config.export_creation
						: null,
					sectionFields( snapshot.config ),
					snapshot.config.product_scopes?.[ section ] ?? '',
					snapshot.config.tags?.[ section ],
					snapshot.config.profiles[ section ],
					snapshot.config.operations[ section ],
				] );
	const labels = {
		attributes: __( 'Save Attribute Mapping', 'webkul-data-sync-for-magento-and-woocommerce' ),
		import: __(
			'Save Import Mapping',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		export: __(
			'Save Export Mapping',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		categories: __(
			'Save Category Mapping',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
	};
	const categoryActions = (
		<div className="wkmc-mapping-actions" style={ { marginTop: '20px' } }>
			<Button variant="primary" disabled={ busy } onClick={ save }>{ __( 'Save Mappings', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
			<Button variant="secondary" disabled={ busy } onClick={ () => { setConfig( snapshot.config ); setMessage( '' ); } }>{ __( 'Cancel', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
		</div>
	);
	const mappingActions = (
		<div className="wkmc-mapping-actions" style={ section === 'categories' ? { marginTop: '20px' } : undefined }>
			<Button
				variant="primary"
				onClick={ save }
				disabled={ busy }
			>
				{ labels[ section ] }
			</Button>
			{ section === 'attributes' && <Button variant="secondary" disabled={ busy } onClick={ () => { change( { ...config, product_attributes: snapshot.config.product_attributes } ); } }>{ __( 'Cancel', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			{ error && ( <Button
				variant="secondary"
				onClick={ () => setReload( reload + 1 ) }
				disabled={ busy }
			>
				{ __(
					'Retry',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</Button> ) }
			{ dirty && <span>{ __( 'Unsaved changes in this tab.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span> }
		</div>
	);
	return (
		<TabPanel
			className="wkmc-product-tabs"
			initialTabName={ section }
			onSelect={ ( next ) => {
				setSection( next );
				saveTab( 'mapping_tab', next );
				setMessage( '' );
				setError( '' );
			} }
			tabs={ [
				...mappingTabs.map((entry)=>({name:entry.name,title:entry.title,disabled:busy})),
				{
					name: 'import',
					title: __(
						'Import Mapping',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					disabled: busy,
				},
				{
					name: 'export',
					title: __(
						'Export Mapping',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					disabled: busy,
				},
				{
					name: 'categories',
					title: __(
						'Category Mapping',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
					disabled: busy,
				},

				{ name: 'attributes', title: __( 'Attribute Mapping', 'webkul-data-sync-for-magento-and-woocommerce' ), disabled: busy },
			] }
		>
			{ () => mappingTabs.some((entry)=>entry.name === section) ? <ExtensionScreen extension={mappingTabs.find((entry)=>entry.name===section)} /> : (
				<div className="wkmc-mapping">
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
					{ snapshot.scope_changed && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Store changed. Review and save the default mappings.',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Notice>
					) }
					{ [ 'import', 'export' ].includes( section ) && (
						<Card className="wkmc-card">
							<CardBody>
								<h2>
									{ __(
										'Product field mapping',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</h2>
								<fieldset disabled={ busy }>
									<legend className="screen-reader-text">
										{ __(
											'Product mapping settings',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
									</legend>
									<ProductStoreScope
										direction={ section }
										connected={ snapshot.connected_view }
										catalog={ catalog }
										value={ config.product_scopes?.[ section ] ?? '' }
										onChange={ ( code ) => change( { ...config, product_scopes: { ...config.product_scopes, [ section ]: code } } ) }
										disabled={ busy }
									/>
									<div className="wkmc-mapping-table">
										{ Object.entries( fields ).map(
											( [ key, field ] ) => (
												<div
													className="wkmc-mapping-row"
													key={ key }
												>
													<CheckboxControl
														aria-required={ key === 'sku' || ( profile.create_new && [ 'name', 'regular_price' ].includes( key ) ) }
														label={ sprintf(
															/* translators: %s: destination field label. */ __(
																'Include %s',
																'webkul-data-sync-for-magento-and-woocommerce'
															),
															field.label
														) }
														checked={ profile.selected_fields.includes(
															key
														) }
														disabled={
															key === 'sku'
														}
														onChange={ (
															checked
														) =>
															changeProfile( {
																...profile,
																selected_fields:
																	checked
																		? [
																				...profile.selected_fields,
																				key,
																			]
																		: profile.selected_fields.filter(
																				(
																					value
																				) =>
																					value !==
																					key
																			),
															} )
														}
													/>
													<SelectControl
														aria-required={ profile.selected_fields.includes( key ) }
														label={ sprintf(
															/* translators: %s: destination field label. */ __(
																'Source for %s',
																'webkul-data-sync-for-magento-and-woocommerce'
															),
															field.label
														) }
														value={
															profile.mapping[
																key
															]
														}
														options={ field.sources.map(
															( source ) => ( {
																label: fields[
																	source
																].label,
																value: source,
															} )
														) }
														disabled={
															key === 'sku' ||
															! profile.selected_fields.includes(
																key
															)
														}
														onChange={ ( source ) =>
															changeProfile( {
																...profile,
																mapping: {
																	...profile.mapping,
																	[ key ]:
																		source,
																},
															} )
														}
													/>
												</div>
											)
										) }
									</div>
									<p>
										{ __(
											'Stock safeguards apply when included. Prices are copied without conversion.',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
									</p>
								</fieldset>
							</CardBody>
						</Card>
					) }
					{ [ 'import', 'export' ].includes( section ) && mappingSections.map( ( entry ) => (
						<ExtensionScreen
							key={ entry.name }
							extension={ entry }
							section={ section }
							disabled={ busy }
							value={ config.field_extensions?.[ entry.name ]?.[ section ] }
							onChange={ ( value ) => change( {
								...config,
								field_extensions: {
									...config.field_extensions,
									[ entry.name ]: { ...config.field_extensions?.[ entry.name ], [ section ]: value },
								},
							} ) }
						/>
					) ) }
					{ section === 'attributes' && <Card className="wkmc-card"><CardBody><AttributeMapping value={ config.product_attributes } onChange={ ( product_attributes ) => change( { ...config, product_attributes } ) } disabled={ busy } connectionId={ snapshot.connection_id } /></CardBody></Card> }
					{ section === 'categories' && (
						<>
							<Card className="wkmc-card"><CardBody>
								<ProductCategoryMapping value={ config.product_categories } onChange={ ( product_categories ) => change( { ...config, product_categories } ) } disabled={ busy } connectionId={ snapshot.connection_id } />
								{ categoryActions }
							</CardBody></Card>
							<Card className="wkmc-card"><CardBody>
								<CategoryMapping rows={ config.categories } onChange={ ( categories ) => change( { ...config, categories } ) } disabled={ busy } />
								{ mappingActions }
							</CardBody></Card>
						</>
					) }
					{ section === 'export' && (
						<ExportCreationSettings
							value={ config.export_creation }
							onChange={ ( exportCreation ) =>
								change( {
									...config,
									export_creation: exportCreation,
								} )
							}
							disabled={ busy }
							connectionId={ snapshot.connection_id }
							taxSources={ snapshot.tax_sources }
							weightUnit={ snapshot.weight_unit }
						/>
					) }

					{ section !== 'categories' && mappingActions }
					{ section === 'categories' && <CategoryImageJobs snapshot={ snapshot } disabled={ busy } dirty={ dirty } /> }
				</div>
			) }
		</TabPanel>
	);
}
