import { metadata, CacheInfo } from './listing-cache';
/** One bidirectional category mapping, with separate inputs for each hierarchy level. */
import { useEffect, useState } from '@wordpress/element';
import { Button, ComboboxControl, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './product-category-mapping.scss';

const empty = { version: 2, pairs: [] };
const sideNames = {
	woocommerce: __( 'WooCommerce', 'webkul-data-sync-for-magento-and-woocommerce' ),
	magento: __( 'Magento', 'webkul-data-sync-for-magento-and-woocommerce' ),
};

function CategoryLevel( { label, node, items, onSelect, onName, disabled, child } ) {
	const [ search, setSearch ] = useState( '' );
	const choices = items.map( ( item ) => ( { value: String( item.id ), label: item.name } ) );
	if ( node?.id && ! items.some( ( item ) => item.id === node.id ) ) {
		choices.push( { value: String( node.id ), label: node.name || sprintf( __( 'Category #%d (unavailable)', 'webkul-data-sync-for-magento-and-woocommerce' ), node.id ) } );
	}
	choices.push( { value: 'create', label: __( '+ Create category during sync', 'webkul-data-sync-for-magento-and-woocommerce' ) } );
	const filtered = choices.filter( ( option ) => option.value === 'create' || option.label.toLowerCase().includes( search.toLowerCase() ) );
	return <div className="wkmc-category-level">
		<ComboboxControl
			label={ label }
			hideLabelFromVision
			value={ node ? ( node.id ? String( node.id ) : 'create' ) : null }
			options={ filtered }
			placeholder={ child ? __( '--Select child category--', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( '--Select category--', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			onFilterValueChange={ setSearch }
			onChange={ ( selected ) => { setSearch( '' ); onSelect( selected ); } }
			disabled={ disabled }
		/>
		{ node && ! node.id && <TextControl
			label={ sprintf( __( 'New category name for %s', 'webkul-data-sync-for-magento-and-woocommerce' ), label ) }
			hideLabelFromVision
			placeholder={ __( 'New category name', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			value={ node.name } maxLength={ 200 } onChange={ onName } disabled={ disabled }
		/> }
	</div>;
}

function CategoryPath( { side, row, path, otherPath, items, onChange, disabled } ) {
	const levels = [];
	let parent = 0;
	for ( let level = 0; level <= path.length; level++ ) {
		const children = parent === null ? [] : items.filter( ( item ) => item.parent_id === parent );
		const node = path[ level ];
		if ( ! node && level > 0 && ! children.length && otherPath.length <= level ) { break; }
		const index = level;
		const label = sprintf( __( '%1$s category, row %2$d, level %3$d', 'webkul-data-sync-for-magento-and-woocommerce' ), sideNames[ side ], row + 1, level + 1 );
		levels.push( <CategoryLevel key={ `${ level }-${ parent }` } label={ label } node={ node } items={ children } disabled={ disabled } child={ level > 0 }
			onSelect={ ( selected ) => {
				const next = path.slice( 0, index );
				if ( selected === 'create' ) { next.push( { id: 0, name: otherPath[ index ]?.name || '' } ); }
				else if ( selected ) {
					const item = children.find( ( entry ) => entry.id === Number( selected ) );
					if ( item ) { next.push( { id: item.id, name: item.name } ); }
				}
				onChange( next );
			} }
			onName={ ( name ) => onChange( path.map( ( entry, i ) => i === index ? { ...entry, name } : entry ) ) }
		/> );
		if ( ! node ) { break; }
		parent = node.id || null;
	}
	return <div className="wkmc-category-path">
		<span className="wkmc-category-mobile-label">{ sideNames[ side ] }</span>
		{ levels }
	</div>;
}

export default function ProductCategoryMapping( { value = empty, onChange, disabled, connectionId } ) {
	const [ catalog, setCatalog ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setCatalog( null ); setError( '' );
		metadata( window.wkmcAdmin.restUrl + 'mapping/product-categories', {}, reload > 0 ).then( ( result ) => {
				if ( ! active ) { return; }
				if ( result.connection_id !== connectionId ) { throw new Error( __( 'The connection changed. Reload mappings.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
				setCatalog( result );
			} )
			.catch( ( failure ) => { if ( active ) { setError( failure.message || __( 'Could not load categories.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); } } );
		return () => { active = false; };
	}, [ reload, connectionId ] );
	const pairs = value.pairs?.length ? value.pairs : [ { woocommerce: [], magento: [] } ];
	const update = ( next ) => onChange( { version: 2, pairs: next } );
	return <section className="wkmc-product-category-mapping" aria-label={ __( 'Shared product category mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
		<div className="wkmc-category-title">
			<div><h2>{ __( 'Category mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h2>
				<p>{ __( 'One mapping for import and export. Select a parent to choose its child categories below.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p></div>
			<CacheInfo cache={ catalog?.cache } disabled={ disabled } onRefresh={ () => setReload( reload + 1 ) } />
			{ error && ( <Button variant="secondary" disabled={ disabled } onClick={ () => setReload( reload + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> ) }
		</div>
		{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		{ ! catalog && ! error && <p role="status">{ __( 'Loading categories…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		<div className="wkmc-category-columns" aria-hidden="true"><span />
			<span>{ __( 'WooCommerce category', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span><span />
			<span>{ __( 'Magento category', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span><span />
		</div>
		{ pairs.map( ( pair, index ) => <div className="wkmc-category-pair" key={ index }>
			<div className="wkmc-category-pair-grid">
				<span className="wkmc-category-number" aria-hidden="true">{ index + 1 }</span>
				<CategoryPath side="woocommerce" row={ index } path={ pair.woocommerce } otherPath={ pair.magento } items={ catalog?.woocommerce || [] } disabled={ disabled || ! catalog }
					onChange={ ( path ) => update( pairs.map( ( entry, i ) => i === index ? { ...entry, woocommerce: path } : entry ) ) } />
				<span className="wkmc-category-link" aria-label={ __( 'Maps in both directions', 'webkul-data-sync-for-magento-and-woocommerce' ) }>↔</span>
				<CategoryPath side="magento" row={ index } path={ pair.magento } otherPath={ pair.woocommerce } items={ catalog?.magento || [] } disabled={ disabled || ! catalog }
					onChange={ ( path ) => update( pairs.map( ( entry, i ) => i === index ? { ...entry, magento: path } : entry ) ) } />
				{ index > 0 && <Button className="wkmc-category-remove" variant="tertiary" isDestructive disabled={ disabled }
					label={ sprintf( __( 'Remove mapping %d', 'webkul-data-sync-for-magento-and-woocommerce' ), index + 1 ) }
					onClick={ () => update( pairs.filter( ( _, i ) => i !== index ) ) }>{ __( 'Remove', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			</div>
			{ pair.woocommerce.length !== pair.magento.length && <p className="wkmc-category-pair-help">{ __( 'Select matching hierarchy levels on both sides, or choose to create the missing category.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		</div> ) }
		<Button className="wkmc-category-add" variant="secondary" disabled={ disabled || ! catalog || pairs.length >= 100 }
			onClick={ () => update( [ ...pairs, { woocommerce: [], magento: [] } ] ) }>{ __( 'Add mapping', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
		<p className="wkmc-category-note">{ __( 'Only mapped categories sync. Missing categories are created when you import or export a product, with their mapped parents.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
	</section>;
}
