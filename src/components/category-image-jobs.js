import { ResultButton, ResultToolbar, resultMessage, useQueueResults } from './queue-results';
/** Explicit category image jobs; only active jobs poll for progress. */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CheckboxControl, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import apiFetch from '@wordpress/api-fetch';

const running = ( job ) => [ 'queued', 'running', 'stopping' ].includes( job?.status );
function request( suffix = '', method = 'GET', data, query = {} ) {
	return apiFetch( {
		url: addQueryArgs( `${ window.wkmcAdmin.restUrl }category-image-jobs${ suffix }`, query ),
		method, data, headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
	} );
}
export default function CategoryImageJobs( { snapshot, disabled, dirty } ) {
	const [ job, setJob ] = useState( null );
	const [ context, setContext ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ replace, setReplace ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ reload, setReload ] = useState( 0 );
	const sequence = useRef( 0 );
	const pending = useRef( false );
	const alive = useRef( true );
	const latest = useRef( null );
	useEffect( () => { alive.current = true; return () => { alive.current = false; sequence.current += 1; }; }, [] );
	function receive( value ) {
		latest.current = value.job;
		setJob( value.job );
		setContext( value.context );
	}
	useEffect( () => {
		let current = true;
		const version = ++sequence.current;
		setLoading( true );
		request().then( ( value ) => {
			if ( current && version === sequence.current ) { receive( value ); setError( '' ); setPage( 1 ); }
		} ).catch( ( failure ) => {
			if ( current && version === sequence.current ) setError( failure.message || __( 'Could not load category image progress.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		} ).finally( () => { if ( current ) setLoading( false ); } );
		return () => { current = false; };
	}, [ reload, snapshot.revision ] );
	useEffect( () => {
		if ( loading || ( ! running( latest.current ) && ( ! latest.current || page === latest.current.page ) ) ) return;
		let current = true;
		let timer;
		async function poll() {
			const version = sequence.current;
			if ( ! pending.current ) {
				try {
					const value = await request( '', 'GET', undefined, { id: latest.current.id, page } );
					if ( current && version === sequence.current ) { receive( value ); setError( '' ); }
				} catch ( failure ) {
					if ( current && version === sequence.current ) setError( failure.message || __( 'Could not refresh category image progress.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
				}
			}
			if ( current && running( latest.current ) ) timer = setTimeout( poll, 3000 );
		}
		// Delay active polling so enqueue and refresh do not immediately duplicate a read.
		if ( running( latest.current ) ) timer = setTimeout( poll, 3000 ); else poll();
		return () => { current = false; clearTimeout( timer ); };
	}, [ loading, page, job?.id, running( job ) ] );
	async function action( operation ) {
		if ( pending.current ) return;
		pending.current = true;
		sequence.current += 1;
		setBusy( true ); setError( '' );
		try {
			const value = operation === 'start'
				? await request( '', 'POST', { direction: 'import', replace, connection_revision: context.connection_revision, mapping_revision: snapshot.revision } )
				: await request( `/${ job.id }/${ operation }`, 'POST' );
			if ( alive.current ) { receive( value ); setPage( 1 ); }
		} catch ( failure ) {
			if ( alive.current ) setError( failure.message || __( 'Could not change the category image queue. Refresh progress before trying again.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
		} finally { pending.current = false; if ( alive.current ) setBusy( false ); }
	}
	const blocked = loading || busy || disabled;
	const log = useQueueResults( job, 'category-image-jobs', setPage );
	const badge = { completed: job?.failed ? 'failed' : 'completed', queued: 'queued', running: 'processing' }[ job?.status ];
	const countLabels = {
		completed: __( 'Updated', 'webkul-data-sync-for-magento-and-woocommerce' ),
		skipped: __( 'Skipped', 'webkul-data-sync-for-magento-and-woocommerce' ),
		failed: __( 'Failed', 'webkul-data-sync-for-magento-and-woocommerce' ),
		processing: __( 'Processing', 'webkul-data-sync-for-magento-and-woocommerce' ),
		queued: __( 'Queued', 'webkul-data-sync-for-magento-and-woocommerce' ),
	};
	const startDisabled = blocked || dirty || running( job ) || !! error || ! context?.ready || context.mapping_revision !== snapshot.revision;
	const statuses = {
		queued: __( 'Queued', 'webkul-data-sync-for-magento-and-woocommerce' ), running: __( 'Processing', 'webkul-data-sync-for-magento-and-woocommerce' ), stopping: __( 'Stopping', 'webkul-data-sync-for-magento-and-woocommerce' ),
		paused: __( 'Paused', 'webkul-data-sync-for-magento-and-woocommerce' ), stopped: __( 'Stopped', 'webkul-data-sync-for-magento-and-woocommerce' ),
		completed: job?.failed ? __( 'Completed with errors', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Completed', 'webkul-data-sync-for-magento-and-woocommerce' ),
	};
	return <Card className="wkmc-card"><CardBody>
		<h2>{ __( 'Category image synchronization', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h2>
		<p>{ __( 'Import images for saved category mappings in the background.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
		{ dirty && <Notice status="warning" isDismissible={ false }>{ __( 'Save the category mapping before starting image synchronization.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Notice> }
		{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		{ ! loading && ! context?.ready && ! error && <p>{ __( 'Connect Magento and save at least one category pair to begin.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		<CheckboxControl label={ __( 'Replace existing destination category images', 'webkul-data-sync-for-magento-and-woocommerce' ) } checked={ replace } onChange={ setReplace } disabled={ blocked || running( job ) } />
		<div className="wkmc-form-actions">
			<Button variant="primary" disabled={ startDisabled } onClick={ () => action( 'start' ) }>{ __( 'Import category images', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
			{ error && ( <Button variant="secondary" disabled={ blocked } onClick={ () => setReload( ( value ) => value + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> ) }
		</div>
		{ ( loading || busy ) && <p role="status"><Spinner />{ loading ? __( 'Loading category image progress…', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Saving queue request…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		{ job && <div className="wkmc-category-image-progress" aria-busy={ running( job ) }>
			<h3>{ __( 'Category image import', 'webkul-data-sync-for-magento-and-woocommerce' ) }: { badge ? <ResultButton label={ statuses[ job.status ] } selected={ log.filter === badge }
				onClick={ () => log.select( log.filter === badge ? '' : badge ) } /> : statuses[ job.status ] || job.status }</h3>
			{ job.message && <Notice status="warning" isDismissible={ false }>{ job.message }</Notice> }
			<p role="status">{ running( job ) && <Spinner /> }{ sprintf( /* translators: 1: processed categories, 2: total categories. */ __( 'Processed %1$d of %2$d categories.', 'webkul-data-sync-for-magento-and-woocommerce' ), job.processed, job.total ) }</p>
			<progress aria-label={ __( 'Category image progress', 'webkul-data-sync-for-magento-and-woocommerce' ) } value={ job.processed } max={ Math.max( 1, job.total ) } style={ { width: '100%' } } />
			<div className="wkmc-form-actions">
				{ Object.entries( countLabels ).map( ( [ key, label ] ) => <ResultButton key={ key } label={ label }
					count={ key === 'completed' ? ( job.updated || 0 ) + ( job.recovered || 0 ) : Number( job[ key ] ) || 0 } selected={ log.filter === key }
					onClick={ () => log.select( log.filter === key ? '' : key ) } /> ) }
			</div>
			<div className="wkmc-form-actions">
				{ ( running( job ) || job.status === 'paused' ) && <Button variant="secondary" disabled={ blocked || job.status === 'stopping' } onClick={ () => action( 'stop' ) }>{ __( 'Stop', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_resume && <Button variant="secondary" disabled={ blocked } onClick={ () => action( 'resume' ) }>{ __( 'Resume', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_retry && <Button variant="secondary" disabled={ blocked } onClick={ () => action( 'retry' ) }>{ __( 'Retry failed', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ [ 'completed', 'stopped' ].includes( job.status ) && <Button variant="tertiary" disabled={ blocked } onClick={ () => action( 'clear' ) }>{ __( 'Clear finished', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			</div>
			<ResultToolbar label={ countLabels[ log.filter ] } clear={ () => log.select( '' ) } error={ log.error } retry={ log.retry } />
			<table className="widefat striped"><thead><tr><th>{ __( 'Category', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th>{ __( 'Result', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th>{ __( 'Details', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th></tr></thead>
				<tbody>{ log.rows.map( ( item ) => <tr key={ item.id }><td>{ item.name }</td><td>{ item.outcome || item.status }</td><td>{ resultMessage( item ) }</td></tr> ) }
					{ log.filter && ! log.rows.length && ! log.error && <tr><td colSpan={ 3 }>{ log.loading ? <Spinner /> : __( 'No records match this status.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</td></tr> }
				</tbody>
			</table>
			{ log.pages > 1 && <div className="wkmc-form-actions">
				<Button variant="secondary" disabled={ blocked || log.page <= 1 } onClick={ () => log.navigate( log.page - 1 ) }>{ __( 'Previous', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
				<span>{ sprintf( /* translators: 1: page number, 2: total pages. */ __( 'Page %1$d of %2$d', 'webkul-data-sync-for-magento-and-woocommerce' ), log.page, log.pages ) }</span>
				<Button variant="secondary" disabled={ blocked || log.page >= log.pages } onClick={ () => log.navigate( log.page + 1 ) }>{ __( 'Next', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
			</div> }
		</div> }
	</CardBody></Card>;
}
