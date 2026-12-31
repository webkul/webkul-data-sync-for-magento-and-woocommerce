import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const domain = 'webkul-data-sync-for-magento-and-woocommerce';
const catalogs = new Map();

export function clearCatalogs() {
	catalogs.clear();
}

// Reauthorize each read in WordPress. Only reuse a tab's copy when the server
// confirms its token still matches this account, user and generation.
export async function metadata( url, query = {}, refresh = false, post = false ) {
	const key = addQueryArgs( url, query );
	const previous = catalogs.get( key );
	const params = refresh ? { refresh: 1 } : previous ? { listing_token: previous.cache.token } : {};
	const result = await apiFetch( {
		url: post ? key : addQueryArgs( key, params ),
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
		...( post ? { method: 'POST', data: params } : {} ),
	} );
	const value = result.unchanged ? { ...previous, cache: result.cache } : result;
	catalogs.delete( key );
	if ( value.cache?.token && value.cache.expires * 1000 > Date.now() ) {
		if ( catalogs.size >= 32 ) catalogs.delete( catalogs.keys().next().value );
		catalogs.set( key, value );
	}
	return value;
}

export function CacheInfo( { cache, onRefresh, disabled } ) {
	if ( ! cache ) return null;
	return <div className="wkmc-cache-info">
		{ cache.stale && <Notice status="warning" isDismissible={ false }>
			{ __( 'Magento is temporarily unavailable. Showing previously saved data.', domain ) }
		</Notice> }
		<small role="status">{ sprintf( /* translators: %s: date and time. */ __( 'Last updated %s', domain ), new Date( cache.updated * 1000 ).toLocaleString() ) }</small>
		{ onRefresh && <Button variant="secondary" disabled={ disabled } onClick={ onRefresh }>{ __( 'Refresh from Magento', domain ) }</Button> }
	</div>;
}
