/** Compact image status and recovery within a product row. */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const pendingStates = [ 'waiting_product', 'queued', 'processing', 'reconciling' ];
export default function MediaStatus( { active = true, direction, productId, refreshKey } ) {
	const [ jobs, setJobs ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ hasMore, setHasMore ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ refresh, setRefresh ] = useState( 0 );
	const pending = useRef( false );
	useEffect( () => {
		if ( ! active || ! productId ) return;
		let current = true;
		let timer;
		async function poll() {
			try {
				const result = await apiFetch( {
					url: addQueryArgs( `${ window.wkmcAdmin.restUrl }media`, { product_id: productId, page } ),
					headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
				} );
				if ( ! current || pending.current ) return;
				const seen = new Set();
				const visible = result.jobs.filter( ( job ) => {
					if ( job.direction !== direction || ( job.product_id !== productId && job.group_id !== productId ) || seen.has( job.product_id ) ) return false;
					seen.add( job.product_id );
					return job.state !== 'cancelled';
				} );
				setJobs( visible ); setHasMore( result.has_more ); setError( '' );
				if ( visible.some( ( job ) => pendingStates.includes( job.state ) ) ) timer = setTimeout( poll, 5000 );
			} catch ( failure ) {
				if ( current && ! pending.current ) setError( failure.message || __( 'Could not load image status.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			}
		}
		poll();
		return () => { current = false; clearTimeout( timer ); };
	}, [ active, productId, direction, page, refresh, refreshKey ] );
	async function control( id, action ) {
		if ( pending.current ) return;
		pending.current = true; setBusy( true ); setError( '' );
		try {
			const job = await apiFetch( { url: `${ window.wkmcAdmin.restUrl }media/${ id }/${ action }`, method: 'POST', headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce } } );
			setJobs( ( values ) => values.map( ( value ) => value.id === id ? job : value ).filter( ( value ) => value.state !== 'cancelled' ) );
			setRefresh( ( value ) => value + 1 );
		} catch ( failure ) { setError( failure.message || __( 'Could not change image work.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		finally { pending.current = false; setBusy( false ); }
	}
	if ( ! jobs.length && ! error && ! hasMore && page === 1 ) return null;
	const failed = jobs.some( ( job ) => [ 'incomplete', 'uncertain', 'paused' ].includes( job.state ) );
	const processing = jobs.some( ( job ) => pendingStates.includes( job.state ) );
	return <div className="wkmc-media-row">
		<span role="status">{ processing && <Spinner /> }{ failed ? __( 'Images incomplete', 'webkul-data-sync-for-magento-and-woocommerce' ) : processing ? __( 'Images pending', 'webkul-data-sync-for-magento-and-woocommerce' ) : jobs.length ? __( 'Images complete', 'webkul-data-sync-for-magento-and-woocommerce' ) : '' }</span>
		{ jobs.length === 1 && jobs[ 0 ].can_retry && <Button variant="link" disabled={ busy } onClick={ () => control( jobs[ 0 ].id, 'retry' ) }>{ __( 'Retry images', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
		{ error && <div role="alert">{ error } <Button variant="link" disabled={ busy } onClick={ () => setRefresh( ( value ) => value + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button></div> }
		{ ( failed || processing || hasMore || page > 1 ) && <details>
			<summary>{ __( 'Image details', 'webkul-data-sync-for-magento-and-woocommerce' ) }</summary>
			{ jobs.map( ( job ) => <div key={ job.id } className="wkmc-media-row__details">
				{ jobs.length > 1 && <strong>{ job.sku }: </strong> }{ job.message } { sprintf( __( '%1$d of %2$d images processed', 'webkul-data-sync-for-magento-and-woocommerce' ), job.completed, job.total ) }
				<div>{ jobs.length > 1 && job.can_retry && <Button variant="link" disabled={ busy } onClick={ () => control( job.id, 'retry' ) }>{ __( 'Retry images', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_restart && <Button variant="link" disabled={ busy } onClick={ () => control( job.id, 'restart' ) }>{ __( 'Restart images', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_cancel && <Button variant="link" disabled={ busy } onClick={ () => control( job.id, 'cancel' ) }>{ __( 'Cancel images', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }</div>
			</div> ) }
			{ page > 1 && <Button variant="link" onClick={ () => setPage( page - 1 ) }>{ __( 'Previous image jobs', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			{ hasMore && <Button variant="link" onClick={ () => setPage( page + 1 ) }>{ __( 'Next image jobs', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
		</details> }
	</div>;
}
