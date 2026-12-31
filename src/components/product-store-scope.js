import { metadata, CacheInfo } from './listing-cache';
import { useEffect, useState } from '@wordpress/element';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const domain = 'webkul-data-sync-for-magento-and-woocommerce';

export function useStoreViews( connectionId, connected ) {
	const [ state, setState ] = useState( {} );
	const [ refresh, setRefresh ] = useState( 0 );
	useEffect( () => {
		if ( ! connected ) {
			setState( {} );
			return;
		}
		let active = true;
		setState( { loading: true } );
		metadata( window.wkmcAdmin.restUrl + 'mapping/store-views', {}, refresh > 0 ).then( ( result ) => {
			if ( ! active ) return;
			if ( result.connection_id !== connectionId || result.connected !== connected || ! Array.isArray( result.views ) ) {
				throw new Error( __( 'The connected store changed. Reload Mapping.', domain ) );
			}
			setState( { views: result.views, cache: result.cache } );
		} ).catch( ( error ) => {
			if ( active ) setState( { error: error.message || __( 'Could not load Magento store views.', domain ) } );
		} );
		return () => { active = false; };
	}, [ connectionId, connected, refresh ] );
	return { ...state, retry: () => setRefresh( refresh + 1 ) };
}

export default function ProductStoreScope( { direction, connected, catalog, value, onChange, disabled } ) {
	const importing = direction === 'import';
	const views = catalog.views || [];
	const current = views.find( ( view ) => view.code === connected );
	const label = ( view ) => view.name === view.code ? view.name : `${ view.name } (${ view.code })`;
	const options = [
		{
			value: '',
			label: connected
				? sprintf( /* translators: %s: Magento store view. */ __( '%s — connected view', domain ), current ? label( current ) : connected )
				: __( 'Connected store view', domain ),
		},
		{ value: 'all', label: __( 'All Store Views', domain ) },
		...views.filter( ( view ) => view.code !== connected ).map( ( view ) => ( { value: view.code, label: label( view ) } ) ),
	];
	const missing = ! options.some( ( option ) => option.value === value );
	if ( missing ) options.push( { value, label: value, disabled: true } );
	const help = ! connected
		? __( 'Connect Magento in Account to choose a store view.', domain )
		: value === 'all'
			? importing
				? __( 'Read shared product values without store view overrides.', domain )
				: __( 'Write shared product values. Store views with their own overrides may still show different values.', domain )
			: importing
				? __( 'Read product values from this view, including inherited defaults.', domain )
				: __( 'Write product values to this view. Magento controls which fields are shared.', domain );
	return <div className="wkmc-store-scope">
		<SelectControl
			label={ importing ? __( 'Import Store Scope', domain ) : __( 'Export Store Scope', domain ) }
			value={ value } options={ options } help={ help }
			onChange={ onChange } disabled={ disabled || ! connected }
		/>
		<CacheInfo cache={ catalog.cache } disabled={ disabled } onRefresh={ catalog.retry } />
		{ catalog.loading && <span role="status"><Spinner />{ __( 'Loading store views…', domain ) }</span> }
		{ ( catalog.error || ( missing && catalog.views ) ) && <div role="alert">
			{ catalog.error || __( 'This saved view is unavailable. Choose an active view before syncing.', domain ) }
			{ ' ' }<Button variant="link" disabled={ disabled } onClick={ catalog.retry }>{ __( 'Reload store views', domain ) }</Button>
		</div> }
	</div>;
}
