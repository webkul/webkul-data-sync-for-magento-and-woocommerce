import { DeleteButton, DeletionQueue } from '../../components/deletion';
import { CacheInfo } from '../../components/listing-cache';
/** Scoped Magento CMS listing and durable WordPress page imports. */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, Spinner, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { DataTable, useTablePrefs } from '../../components/import-data-table';
import ImportJobProgress from '../../components/import-job-progress';
import '../../components/imported-products.scss';

const running = ( job ) => job && [ 'queued', 'running', 'stopping' ].includes( job.status );
const statusLabels = {
	publish: __( 'Published', 'webkul-data-sync-for-magento-and-woocommerce' ),
	draft: __( 'Draft', 'webkul-data-sync-for-magento-and-woocommerce' ),
	pending: __( 'Pending review', 'webkul-data-sync-for-magento-and-woocommerce' ),
	private: __( 'Private', 'webkul-data-sync-for-magento-and-woocommerce' ),
	future: __( 'Scheduled', 'webkul-data-sync-for-magento-and-woocommerce' ),
	trash: __( 'Trash', 'webkul-data-sync-for-magento-and-woocommerce' ),
};
function request( path, method = 'GET', data, query = {} ) {
	return apiFetch( { url: addQueryArgs( `${ window.wkmcAdmin.restUrl }cms/${ path }`, query ), method, data, headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce } } );
}
function editLink( value ) {
	try {
		const url = new URL( value, window.location.href );
		return value && [ 'https:', 'http:' ].includes( url.protocol ) && url.origin === window.location.origin ? url.href : null;
	} catch { return null; }
}
export default function CMSPages() {
	const prefs = useTablePrefs( 'cms-pages' );
	const [ data, setData ] = useState( null );
	const [ page, setPage ] = useState( 1 );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ listError, setListError ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ pollError, setPollError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const [ job, setJob ] = useState( null );
	const [ checked, setChecked ] = useState( false );
	const [ jobPage, setJobPage ] = useState( 1 );
	const [ pollVersion, setPollVersion ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ confirm, setConfirm ] = useState( null );
	const pending = useRef( false );
	const epoch = useRef( 0 );
	const mounted = useRef( true );
	const jobRef = useRef( null );
	const force = useRef( false );
	const progressRef = useRef( '' );
	useEffect( () => { mounted.current = true; return () => { mounted.current = false; epoch.current++; }; }, [] );
	useEffect( () => {
		let current = true;
		setLoading( true );
		setListError( '' );
		setSelected( [] );
		setConfirm( null );
		const refresh = force.current;
		force.current = false;
		request( 'pages', 'GET', undefined, { ...( refresh ? { refresh: 1 } : {} ), page, per_page: prefs.perPage, search: query } ).then( ( value ) => {
			if ( ! current ) return;
			setData( value );
			const last = Math.max( 1, Math.ceil( value.total / prefs.perPage ) );
			if ( page > last ) setPage( last );
		} ).catch( ( failure ) => {
			if ( current ) { setData( null ); setListError( failure.message || __( 'Could not load Magento CMS pages.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); }
		} ).finally( () => { if ( current ) setLoading( false ); } );
		return () => { current = false; };
	}, [ page, query, reload, prefs.perPage ] );
	function acceptJob( value ) {
		jobRef.current = value;
		setJob( value );
		setChecked( true );
		const progress = value ? `${ value.id }:${ value.processed }:${ value.status }` : '';
		if ( progressRef.current !== progress ) { progressRef.current = progress; setReload( ( n ) => n + 1 ); }
	}
	useEffect( () => {
		let current = true;
		let timer;
		async function poll() {
			if ( pending.current ) { timer = setTimeout( poll, 3000 ); return; }
			const revision = epoch.current;
			try {
				let response = await request( 'import-jobs' );
				if ( ! current || revision !== epoch.current ) return;
				if ( response.job?.id !== jobRef.current?.id ) setJobPage( 1 );
				else if ( response.job && jobPage > 1 ) {
					response = await request( `import-jobs/${ response.job.id }`, 'GET', undefined, { page: jobPage } );
					if ( ! current || revision !== epoch.current ) return;
				}
				acceptJob( response.job ); setPollError( '' );
			} catch ( failure ) {
				if ( current && revision === epoch.current ) setPollError( failure.message || __( 'Could not refresh page import progress. Background processing may still be running.', 'webkul-data-sync-for-magento-and-woocommerce' ) );
			} finally { if ( current ) timer = setTimeout( poll, running( jobRef.current ) ? 3000 : 10000 ); }
		}
		poll();
		return () => { current = false; clearTimeout( timer ); };
	}, [ jobPage, pollVersion ] );
	const canStart = ! busy && ! running( job ) && checked && ! pollError && ! loading && !! data?.connection_revision;
	async function mutate( action = '' ) {
		if ( pending.current || ( ! action && ( ! canStart || ! confirm ) ) || ( action && ! job ) ) return;
		pending.current = true; epoch.current++; setBusy( true ); setError( '' );
		const payload = confirm;
		setConfirm( null );
		try {
			const response = await request( action ? `import-jobs/${ job.id }/${ action }` : 'import-jobs', 'POST', action ? undefined : payload );
			if ( ! mounted.current ) return;
			acceptJob( response.job ); setJobPage( 1 ); setPollError( '' ); setSelected( [] );
		} catch ( failure ) {
			if ( mounted.current ) { setError( failure.message || __( 'Could not change the page import job. Refresh and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ) ); setReload( ( n ) => n + 1 ); }
		} finally {
			pending.current = false;
			if ( mounted.current ) { setBusy( false ); setPollVersion( ( n ) => n + 1 ); }
		}
	}
	function prepare( mode, ids = [], pageId ) {
		if ( ! canStart || pending.current ) return;
		setConfirm( { mode, ids, ...( mode === 'update' ? { page_id: pageId } : {} ), connection_revision: data.connection_revision } );
	}
	const items = data?.items || [];
	const columns = [
		{ id: 'select', label: __( 'Select pages', 'webkul-data-sync-for-magento-and-woocommerce' ), hideable: false, header: <CheckboxControl label={ <span className="screen-reader-text">{ __( 'Select all pages on this screen', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span> } checked={ items.some( ( item ) => ! item.blocked ) && selected.length === items.filter( ( item ) => ! item.blocked ).length } disabled={ ! canStart || ! items.some( ( item ) => ! item.blocked ) } onChange={ ( value ) => setSelected( value ? items.filter( ( item ) => ! item.blocked ).map( ( item ) => item.id ) : [] ) } />, render: ( item ) => <><CheckboxControl label={ <span className="screen-reader-text">{ sprintf( /* translators: %s: page title. */ __( 'Select %s', 'webkul-data-sync-for-magento-and-woocommerce' ), item.title ) }</span> } checked={ selected.includes( item.id ) } disabled={ ! canStart || item.blocked } onChange={ ( value ) => setSelected( ( ids ) => value ? [ ...ids, item.id ] : ids.filter( ( id ) => id !== item.id ) ) } /></> },
		{ id: 'title', label: __( 'Title', 'webkul-data-sync-for-magento-and-woocommerce' ), hideable: false, render: ( item ) => <><strong>{ item.title }</strong>{ editLink( item.edit_url ) && <div className="wkmc-cms-row-actions"><a href={ editLink( item.edit_url ) }>{ __( 'Edit', 'webkul-data-sync-for-magento-and-woocommerce' ) }</a>{ editLink( item.preview_url ) && <><span aria-hidden="true"> | </span><a href={ editLink( item.preview_url ) } target="_blank" rel="noopener noreferrer">{ __( 'Preview', 'webkul-data-sync-for-magento-and-woocommerce' ) }</a></> }</div> }{ item.blocked && ( item.warnings || [] ).map( ( warning, index ) => <p className="wkmc-list-muted" key={ index }>{ warning }</p> ) }</> },
		{ id: 'magento_id', label: __( 'Magento ID', 'webkul-data-sync-for-magento-and-woocommerce' ), render: ( item ) => <>{ item.id }</> },
		{ id: 'identifier', label: __( 'Identifier', 'webkul-data-sync-for-magento-and-woocommerce' ), render: ( item ) => <>{ item.identifier }</> },
		{ id: 'magento_status', label: __( 'Magento status', 'webkul-data-sync-for-magento-and-woocommerce' ), render: ( item ) => <>{ item.is_active === true || Number( item.is_active ) === 1 ? __( 'Active', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Inactive', 'webkul-data-sync-for-magento-and-woocommerce' ) }</> },
		{ id: 'import_status', label: __( 'Import status', 'webkul-data-sync-for-magento-and-woocommerce' ), render: ( item ) => <>{ item.imported ? __( 'Imported', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Not imported', 'webkul-data-sync-for-magento-and-woocommerce' ) }</> },
		{ id: 'wordpress_status', label: __( 'WordPress status', 'webkul-data-sync-for-magento-and-woocommerce' ), render: ( item ) => <>{ statusLabels[ item.publication_status ] || item.publication_status || '—' }</> },
		{ id: 'actions', label: __( 'Actions', 'webkul-data-sync-for-magento-and-woocommerce' ), hideable: false, render: ( item ) => <Button variant="secondary" disabled={ ! canStart || item.blocked || ( item.imported && ! item.page_id ) } onClick={ () => prepare( item.imported ? 'update' : 'selected', [ item.id ], item.page_id ) }>{ item.imported ? __( 'Update', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Import', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> },
	];
	return <div className="wkmc-imported-products wkmc-cms-pages">
		{ pollError && <Notice status="error" isDismissible={ false }>{ pollError } <Button variant="link" onClick={ () => setPollVersion( ( n ) => n + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button></Notice> }
		{ ! checked && ! pollError && <p role="status"><Spinner />{ __( 'Checking page imports…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
		{ job && <ImportJobProgress entityType="page" job={ job } busy={ busy } onAction={ mutate } onPageChange={ setJobPage } /> }
		<DeletionQueue entity="pages" onChanged={ () => setReload( ( value ) => value + 1 ) }>
		<section className="wkmc-list-card" aria-label={ __( 'Magento CMS pages', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
			<header className="wkmc-list-card__header"><h2>{ __( 'Magento CMS pages', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h2></header>
			<div className="wkmc-list-card__body">
				<p>{ __( 'Import CMS pages from your connected Magento store as WordPress drafts. Updates replace the linked page’s title and content while preserving its slug and publication status.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
				<p className="wkmc-list-muted">{ __( 'Magento widgets, layout instructions and media directives are not converted. Review content and compatibility warnings before publishing.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
				<CacheInfo cache={ data?.cache } disabled={ busy || loading } onRefresh={ () => { force.current = true; setReload( ( n ) => n + 1 ); } } />
				<form className="wkmc-list-toolbar" onSubmit={ ( event ) => { event.preventDefault(); setPage( 1 ); setQuery( search.trim() ); setReload( ( n ) => n + 1 ); } }>
					<TextControl label={ __( 'Search CMS pages', 'webkul-data-sync-for-magento-and-woocommerce' ) } value={ search } onChange={ setSearch } />
					<Button type="submit" variant="secondary" disabled={ busy }>{ __( 'Search', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
					{ listError && ( <Button variant="secondary" disabled={ loading || busy } onClick={ () => setReload( ( n ) => n + 1 ) }>{ __( 'Retry', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> ) }
				</form>
				{ listError && <Notice status="error" isDismissible={ false }>{ listError }</Notice> }
				{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
				<div className="wkmc-form-actions">
					<Button variant="primary" className="wkmc-import-action" disabled={ ! canStart || ! selected.length } onClick={ () => prepare( 'selected', selected ) }>{ __( 'Import selected', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
					<DeleteButton entity="pages" ids={ items.filter( ( item ) => selected.includes( item.id ) && item.imported && item.page_id ).map( ( item ) => item.page_id ) } bulk disabled={ ! canStart } onQueued={ () => setSelected( [] ) } />
					<Button variant="primary" className="wkmc-import-action" disabled={ ! canStart } onClick={ () => prepare( 'all' ) }>{ __( 'Import All', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
				</div>
				{ loading ? <p role="status"><Spinner />{ __( 'Loading CMS pages…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> : data && <>
					<div role="region" aria-label={ __( 'CMS page listing', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
						<DataTable id="cms-pages" prefs={ prefs } columns={ columns } rows={ items } total={ data.total } page={ page } onPageChange={ ( next ) => { if ( ! busy ) setPage( next ); } } empty={ <p>{ __( 'No CMS pages found.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> } />
					</div>
				</> }
			</div>
		</section>
		</DeletionQueue>
		{ confirm && <Modal title={ __( 'Confirm CMS page import', 'webkul-data-sync-for-magento-and-woocommerce' ) } onRequestClose={ () => setConfirm( null ) }>
			<p>{ confirm.mode === 'all' ? __( 'Import all CMS pages accessible in the connected store? Search filters do not limit Import All.', 'webkul-data-sync-for-magento-and-woocommerce' ) : sprintf( /* translators: %d: selected pages. */ __( 'Import or update %d selected CMS pages?', 'webkul-data-sync-for-magento-and-woocommerce' ), confirm.ids.length ) }</p>
			<p>{ __( 'New WordPress pages are created as drafts. Existing linked pages keep their publication status and slug, but their title and content may be replaced. Review any local edits before continuing.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
			<p>{ __( 'Unsupported Magento widgets, media and layout instructions require manual review. This import does not download images.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
			<div className="wkmc-form-actions"><Button variant="secondary" onClick={ () => setConfirm( null ) }>{ __( 'Cancel', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button><Button variant="primary" disabled={ ! canStart } onClick={ () => mutate() }>{ __( 'Confirm import', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button></div>
		</Modal> }
	</div>;
}
