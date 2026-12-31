/** Shared log presentation and authenticated requests. */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

export function logsRequest( path, options = {}, query = {} ) {
	return apiFetch( {
		url: addQueryArgs( `${ window.wkmcAdmin.restUrl }${ path }`, query ),
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
		...options,
	} );
}

export function LogStatus( { status } ) {
	return (
		<span
			className={ `wkmc-status ${ status === 'success' ? 'is-connected' : 'is-disconnected' }` }
		>
			{ status === 'success'
				? __( 'Success', 'webkul-data-sync-for-magento-and-woocommerce' )
				: __( 'Error', 'webkul-data-sync-for-magento-and-woocommerce' ) }
		</span>
	);
}

export function LogMessage( { entry } ) {
	return (
		<>
			<span>{ entry.message }</span>
			{ entry.error_code && (
				<small className="wkmc-log-code">{ entry.error_code }</small>
			) }
		</>
	);
}
