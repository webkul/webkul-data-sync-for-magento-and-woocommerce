/** Filter the log independently of job-wide progress, controls and retry eligibility. */
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { logsRequest } from './log-ui';

const domain = 'webkul-data-sync-for-magento-and-woocommerce';

export function ResultButton( { label, count, selected, onClick, controls } ) {
	return <button type="button" className="wkmc-result-filter" aria-pressed={ selected } aria-controls={ controls } onClick={ onClick }>
		<span>{ label }</span>{ count !== undefined && <strong>{ count }</strong> }
	</button>;
}

export function ResultToolbar( { label, clear, error, retry } ) {
	if ( ! label ) { return null; }
	return <>
		<div className="wkmc-form-actions">
			<strong aria-live="polite">{ label }</strong>
			<Button variant="link" onClick={ clear }>{ __( 'Show all results', domain ) }</Button>
		</div>
		{ error && <Notice status="error" isDismissible={ false }>{ error } <Button variant="link" onClick={ retry }>{ __( 'Retry', domain ) }</Button></Notice> }
	</>;
}

export function resultMessage( item ) {
	if ( item.message ) { return item.message; }
	switch ( item.status ) {
		case 'queued': return __( 'Waiting for processing.', domain );
		case 'processing': return __( 'Processing this record.', domain );
		case 'images_pending': return __( 'Images pending.', domain );
		case 'images_completed': return __( 'Images complete.', domain );
		case 'images_incomplete': return __( 'Image transfer incomplete.', domain );
		default: return '—';
	}
}

function matches( item, filter ) {
	const key = item.status === 'done' ? item.outcome : item.status;
	return filter === 'completed' ? [ 'created', 'updated', 'recovered' ].includes( key ) : key === filter;
}

export function useQueueResults( job, path, onPageChange ) {
	const [ selection, setSelection ] = useState( null );
	const [ result, setResult ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	const id = job?.id;
	const filter = id && selection?.id === id ? selection.filter : '';
	const page = selection?.page || 1;
	const items = job?.items || [];
	// A complete single-page job can be filtered without another request.
	const remote = !! filter && ( filter.startsWith( 'images_' ) || job.items_total > items.length || job.page > 1 );
	const key = JSON.stringify( [ path, id, filter, page ] );
	const version = JSON.stringify( [ job?.status, job?.processed, job?.queued, job?.processing, job?.items_total, job?.media ] );
	useEffect( () => {
		if ( ! remote ) { return; }
		let current = true;
		logsRequest( path, {}, { id, page, result_filter: filter } ).then( ( response ) => {
			if ( ! current ) { return; }
			if ( response.job?.id !== id ) { throw new Error( __( 'The queue has changed. Refresh the log.', domain ) ); }
			setResult( { key, job: response.job } );
		} ).catch( ( error ) => {
			if ( current ) { setResult( { key, error: error.message } ); }
		} );
		return () => { current = false; };
	}, [ remote, path, id, filter, page, key, version, reload ] );

	function select( value ) {
		setResult( null );
		setSelection( { id, filter: value, page: 1 } );
		if ( job?.page > 1 && ! value ) { onPageChange( 1 ); }
	}
	const current = remote && result?.key === key ? result : null;
	const rows = ! filter ? items : remote ? current?.job?.items || [] : items.filter( ( item ) => matches( item, filter ) );
	const visible = ! filter ? job : current?.job;
	return {
		filter, select, rows,
		loading: remote && ! current,
		error: current?.error,
		retry: () => setReload( ( n ) => n + 1 ),
		page: visible?.page || 1,
		pages: Math.ceil( ( visible?.items_total ?? rows.length ) / ( job?.per_page || 20 ) ),
		navigate: ( next ) => filter ? setSelection( { id, filter, page: next } ) : onPageChange( next ),
	};
}
