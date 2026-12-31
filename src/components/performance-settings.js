import { useEffect, useState } from '@wordpress/element';
import { Button, Card, CardBody, Notice, Spinner, TextControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { clearCatalogs } from './listing-cache';

const domain = 'webkul-data-sync-for-magento-and-woocommerce';
const labels = {
	orders: __( 'Orders', domain ),
	customers: __( 'Customers', domain ),
	coupons: __( 'Coupons', domain ),
	cms: __( 'CMS pages', domain ),
	categories: __( 'Category mapping', domain ),
	attributes: __( 'Attributes and options', domain ),
	advanced: __( 'Advanced product fields', domain ),
	inventory: __( 'MSI sources and stocks', domain ),
	views: __( 'Store views', domain ),
	defaults: __( 'Attribute sets and tax classes', domain ),
};

export default function PerformanceSettings() {
	const [ minutes, setMinutes ] = useState( null );
	const [ busy, setBusy ] = useState( true );
	const [ notice, setNotice ] = useState( null );
	async function run( action ) {
		setBusy( true );
		setNotice( null );
		try {
			const result = await apiFetch( {
				url: window.wkmcAdmin.restUrl + 'performance' + ( action === 'clear' ? '/clear' : '' ),
				headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
				method: action === 'load' ? 'GET' : 'POST',
				...( action === 'save' ? { data: { minutes: Object.fromEntries( Object.entries( minutes ).map( ( [ key, value ] ) => [ key, Number( value ) ] ) ) } } : {} ),
			} );
			if ( result.minutes ) setMinutes( result.minutes );
			if ( action !== 'load' ) {
				clearCatalogs();
				setNotice( { status: 'success', message: action === 'clear' ? __( 'Connector cache cleared.', domain ) : __( 'Cache durations saved.', domain ) } );
			}
		} catch ( error ) {
			setNotice( { status: 'error', message: error.message } );
		} finally {
			setBusy( false );
		}
	}
	useEffect( () => { run( 'load' ); }, [] );
	return <Card className="wkmc-card"><CardBody>
		<h2>{ __( 'Magento listing cache', domain ) }</h2>
		<p>{ __( 'Set how long to reuse each list in minutes. Enter 0 to always load fresh data. Synchronization and validation always use live data.', domain ) }</p>
		<p>{ __( 'These settings apply to all connector accounts. During temporary outages, lists may be shown for up to 15 minutes after expiry.', domain ) }</p>
		{ notice && <Notice status={ notice.status } isDismissible={ false }>{ notice.message }</Notice> }
		{ busy && <Spinner /> }
		{ ! minutes && ! busy && <Button variant="secondary" onClick={ () => run( 'load' ) }>{ __( 'Retry', domain ) }</Button> }
		{ minutes && <form onSubmit={ ( event ) => { event.preventDefault(); run( 'save' ); } }>
			<div style={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(min(100%,230px),1fr))', gap: '12px 24px', maxWidth: '840px', marginBlock: '20px' } }>
				{ Object.keys( labels ).filter( ( key ) => minutes[ key ] !== undefined ).map( ( key ) =>
					<TextControl key={ key } type="number" min="0" max="1440" step="1" required disabled={ busy }
						label={ labels[ key ] } value={ minutes[ key ] } onChange={ ( value ) => setMinutes( { ...minutes, [ key ]: value } ) } />
				) }
			</div>
			<Button variant="primary" type="submit" disabled={ busy }>{ __( 'Save changes', domain ) }</Button>
			{ ' ' }<Button variant="secondary" type="button" disabled={ busy } onClick={ () => run( 'clear' ) }>{ __( 'Clear All Cache', domain ) }</Button>
		</form> }
	</CardBody></Card>;
}
