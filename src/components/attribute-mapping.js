import { metadata, CacheInfo } from './listing-cache';
/** One reversible mapping for ordinary and variation attributes. */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, ComboboxControl, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './product-category-mapping.scss';
import './attribute-mapping.scss';

const empty = () => ( { woocommerce_id: 0, magento_code: '', options: [] } );
const emptyOption = () => ( { woocommerce_id: 0, magento_id: '' } );
function choices( items, selected ) {
	const values = items.map( ( item ) => ( { value: String( item.id ), label: `${ item.name } (${ item.id })` } ) );
	if ( selected && ! values.some( ( item ) => item.value === String( selected ) ) ) values.push( { value: String( selected ), label: sprintf( __( 'Saved selection: %s (reload to verify)', 'webkul-data-sync-for-magento-and-woocommerce' ), selected ) } );
	return values;
}
function Row( { row, index, catalog, disabled, connectionId, revision, onChange, onRemove, onRetry } ) {
	const lastRevision = useRef( revision );
	const [ options, setOptions ] = useState( { woocommerce: [], magento: [] } );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let active = true;
		setOptions( { woocommerce: [], magento: [] } ); setError( '' ); setLoading( false );
		if ( ! row.woocommerce_id && ! row.magento_code ) return;
		setLoading( true );
		const force = revision !== lastRevision.current;
		lastRevision.current = revision;
		metadata( window.wkmcAdmin.restUrl + 'mapping/product-attributes', { ...( row.woocommerce_id ? { woocommerce_id: row.woocommerce_id } : {} ), ...( row.magento_code ? { magento_code: row.magento_code } : {} ) }, force ).then( ( value ) => {
			if ( value.connection_id !== connectionId ) throw new Error( __( 'The connection changed. Reload mappings.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			if ( active ) setOptions( value );
		} ).catch( ( failure ) => { if ( active ) setError( failure.message ); } ).finally( () => { if ( active ) setLoading( false ); } );
		return () => { active = false; };
	}, [ row.woocommerce_id, row.magento_code, connectionId, revision ] );
	const pairs = row.options.length ? row.options : [ emptyOption() ];
	const changeOption = ( position, next ) => onChange( { ...row, options: pairs.map( ( option, i ) => i === position ? { ...option, ...next } : option ) } );
	return <fieldset className="wkmc-category-pair wkmc-attribute-pair" disabled={ disabled }>
		<legend className="screen-reader-text">{ sprintf( __( 'Attribute mapping %d', 'webkul-data-sync-for-magento-and-woocommerce' ), index + 1 ) }</legend>
		{ options.cache?.stale && <CacheInfo cache={ options.cache } /> }
		<div className="wkmc-category-pair-grid">
			<span className="wkmc-category-number" aria-hidden="true">{ index + 1 }</span>
			<ComboboxControl label={ __( 'WooCommerce attribute', 'webkul-data-sync-for-magento-and-woocommerce' ) } value={ row.woocommerce_id ? String( row.woocommerce_id ) : null } options={ choices( catalog.woocommerce, row.woocommerce_id ) } onChange={ ( value ) => onChange( { ...row, woocommerce_id: Number( value || 0 ), options: [] } ) } />
			<span className="wkmc-category-link" aria-hidden="true">↔</span>
			<ComboboxControl label={ __( 'Magento attribute', 'webkul-data-sync-for-magento-and-woocommerce' ) } value={ row.magento_code || null } options={ choices( catalog.magento, row.magento_code ) } onChange={ ( value ) => onChange( { ...row, magento_code: value || '', options: [] } ) } />
			{ index > 0 && <Button className="wkmc-category-remove" variant="tertiary" isDestructive onClick={ onRemove }>{ __( 'Remove', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
		</div>
		{ loading && <p role="status"><Spinner />{ __( 'Loading attribute options…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		{ error && <Notice status="error" isDismissible={ false }>{ error } <Button variant="link" disabled={ disabled || loading } onClick={ onRetry }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button></Notice> }
		{ !! row.woocommerce_id && !! row.magento_code && <>
			{ pairs.map( ( option, i ) => <div className="wkmc-category-pair-grid wkmc-attribute-options" key={ i }>
				<span aria-hidden="true" />
				<ComboboxControl disabled={ disabled || loading || !! error } label={ sprintf( __( 'WooCommerce option %d', 'webkul-data-sync-for-magento-and-woocommerce' ), i + 1 ) } value={ option.woocommerce_id ? String( option.woocommerce_id ) : null } options={ choices( options.woocommerce, option.woocommerce_id ) } onChange={ ( value ) => changeOption( i, { woocommerce_id: Number( value || 0 ) } ) } />
				<span className="wkmc-category-link" aria-hidden="true">↔</span>
				<ComboboxControl disabled={ disabled || loading || !! error } label={ sprintf( __( 'Magento option %d', 'webkul-data-sync-for-magento-and-woocommerce' ), i + 1 ) } value={ option.magento_id || null } options={ choices( options.magento, option.magento_id ) } onChange={ ( value ) => changeOption( i, { magento_id: value || '' } ) } />
				{ i > 0 && <Button aria-label={ __( 'Remove option', 'webkul-data-sync-for-magento-and-woocommerce' ) } className="wkmc-category-remove" variant="tertiary" isDestructive onClick={ () => onChange( { ...row, options: pairs.filter( ( _, position ) => position !== i ) } ) }>{ __( 'Remove', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			</div> ) }
			<Button variant="secondary" disabled={ loading || !! error || pairs.length >= 1000 } onClick={ () => onChange( { ...row, options: [ ...pairs, emptyOption() ] } ) }>{ __( 'Add option mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
		</> }
	</fieldset>;
}
export default function AttributeMapping( { value = [], onChange, disabled, connectionId } ) {
	const [ catalog, setCatalog ] = useState( { woocommerce: [], magento: [] } );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true; setLoading( true ); setError( '' );
		metadata( window.wkmcAdmin.restUrl + 'mapping/product-attributes', {}, reload > 0 ).then( ( result ) => {
			if ( result.connection_id !== connectionId ) throw new Error( __( 'The connection changed. Reload mappings.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			if ( active ) setCatalog( result );
		} ).catch( ( failure ) => { if ( active ) setError( failure.message ); } ).finally( () => { if ( active ) setLoading( false ); } );
		return () => { active = false; };
	}, [ connectionId, reload ] );
	const rows = value.length ? value : [ empty() ];
	return <section className="wkmc-product-category-mapping wkmc-attribute-mapping">
		<div className="wkmc-category-title"><div>
		<h2>{ __( 'Product attribute mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h2>
		<p>{ __( 'Matching names sync automatically. Add mappings for different names or options.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
		</div>
		<CacheInfo cache={ catalog.cache } disabled={ disabled || loading } onRefresh={ () => setReload( reload + 1 ) } />
		{ error && ( <Button variant="secondary" disabled={ disabled || loading } onClick={ () => setReload( reload + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> ) }
		</div>
		{ loading && <p role="status"><Spinner />{ __( 'Loading attributes…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		{ rows.map( ( row, i ) => <Row key={ i } row={ row } index={ i } catalog={ catalog } connectionId={ connectionId } revision={ reload } onRetry={ () => setReload( ( n ) => n + 1 ) } disabled={ disabled || loading || !! error } onChange={ ( next ) => onChange( rows.map( ( old, index ) => index === i ? next : old ) ) } onRemove={ () => onChange( rows.filter( ( _, index ) => index !== i ) ) } /> ) }
		<div className="wkmc-form-actions">
			<Button variant="secondary" disabled={ disabled || loading || rows.length >= 100 } onClick={ () => onChange( [ ...rows, empty() ] ) }>{ __( 'Add attribute mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
		</div>
	</section>;
}
