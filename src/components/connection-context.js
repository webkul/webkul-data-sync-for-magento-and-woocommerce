/** One redacted connection snapshot shared across the admin tabs. */
import {
	createContext,
	useContext,
	useEffect,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const ConnectionContext = createContext( null );

function request( method = 'GET', data, suffix = '' ) {
	return apiFetch( {
		url: `${ window.wkmcAdmin.restUrl }connection${ suffix }`,
		method,
		data,
		headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}

export function ConnectionProvider( { children } ) {
	const [ connection, setConnection ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	async function reload() {
		setLoading( true );
		setError( '' );
		try {
			setConnection( await request() );
		} catch ( failure ) {
			setConnection( null );
			setError(
				failure.message ||
					__(
						'Could not load the connection. Please retry.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
		} finally {
			setLoading( false );
		}
	}

	useEffect( () => {
		let active = true;
		request()
			.then( ( value ) => {
				if ( active ) {
					setConnection( value );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setError(
						failure.message ||
							__(
								'Could not load the connection. Please retry.',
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
	}, [] );

	async function mutate(
		method,
		data,
		suffix = '',
		{ verify = false } = {}
	) {
		setBusy( true );
		setError( '' );
		try {
			let value = await request( method, data, suffix );
			if ( verify ) {
				value = await request(
					'POST',
					{ revision: value.revision },
					'/test'
				);
			}
			setConnection( value );
			return true;
		} catch ( failure ) {
			// A failed retest can change status/revision; never keep an old success.
			try {
				setConnection( await request() );
			} catch {
				setConnection( null );
			}
			setError(
				failure.message ||
					__(
						'The connection operation failed. Please retry.',
						'webkul-data-sync-for-magento-and-woocommerce'
					)
			);
			return false;
		} finally {
			setBusy( false );
		}
	}

	return (
		<ConnectionContext.Provider
			value={ { connection, loading, busy, error, reload, mutate } }
		>
			{ children }
		</ConnectionContext.Provider>
	);
}

export function useConnection() {
	return useContext( ConnectionContext );
}
