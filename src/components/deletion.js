import { ResultButton, ResultToolbar } from './queue-results';
/** Shared Lite/Pro deletion review, sync blocks and background progress. */
import { createContext, useContext, useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, SelectControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { useConnection } from './connection-context';
import { logsRequest } from './log-ui';
import './deletion.scss';
import './import-job.scss';

const QueueContext = createContext( null );

const domain = 'webkul-data-sync-for-magento-and-woocommerce';
const entities = {
	products: __( 'Products', domain ),
	orders: __( 'Orders', domain ),
	customers: __( 'Customers', domain ),
	coupons: __( 'Coupons', domain ),
	pages: __( 'CMS pages', domain ),
};
const targets = {
	local: __( 'WooCommerce only', domain ),
	remote: __( 'Magento only', domain ),
	both: __( 'Both stores', domain ),
	unlink: __( 'Unlink only — keep both records', domain ),
	cancel: __( 'Cancel pending order in Magento', domain ),
};
const controls = {
	stop: __( 'Stop deletion', domain ),
	resume: __( 'Resume deletion', domain ),
	retry: __( 'Retry failed', domain ),
	dismiss: __( 'Dismiss remaining work', domain ),
	release: __( 'Allow sync again', domain ),
};
const post = ( revision, action, params ) => logsRequest( 'deletions', { method: 'POST', data: { revision, action, ...params } } );
const pair = ( row ) => sprintf( __( 'Local #%1$d ↔ Magento #%2$d', domain ), row.local_id, row.remote_id );

function Issues( { job } ) {
	return job.issues?.map( ( row ) => <p key={ row.local_id }>
		<strong>{ pair( row ) }</strong> · { row.status } — { row.message }
	</p> );
}

export function DeleteButton( { entity, ids = [], bulk, label, disabled, onQueued, all = false, search = '', total } ) {
	const [ open, setOpen ] = useState( false );
	const queue = useContext( QueueContext );
	const { connection } = useConnection();
	return <>
		<Button isDestructive variant={ bulk ? 'secondary' : 'link' } disabled={ disabled || ! connection?.revision || ( ! all && ! ids.length ) }
			onClick={ () => setOpen( { entity, ids: all ? [] : ids.map( Number ), all, search, total, revision: connection.revision } ) }>
			{ label || ( bulk ? __( 'Delete selected', domain ) : __( 'Delete', domain ) ) }
		</Button>
		{ open && <Review selection={ open } close={ () => setOpen( false ) } onQueued={ ( job ) => {
			setOpen( false );
			queue?.( job );
			onQueued?.( job );
		} } /> }
	</>;
}

function Review( { selection, close, onQueued } ) {
	const { entity, ids, all, search, total, revision } = selection;
	const [ target, setTarget ] = useState( 'local' );
	const [ force, setForce ] = useState( false );
	const [ prevent, setPrevent ] = useState( true );
	const [ blocked, setBlocked ] = useState( null );
	const submitting = useRef( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ accept, setAccept ] = useState( false );
	const local = [ 'local', 'both' ].includes( target );
	const remote = [ 'remote', 'both' ].includes( target );
	const permanent = local && ( entity === 'customers' || force );
	const irreversible = permanent || remote || target === 'cancel';
	const options = [ 'local', ...( entity === 'orders' ? [ 'cancel' ] : entity === 'pages' ? [] : [ 'remote', 'both' ] ), 'unlink' ];
	const startLabel = target === 'unlink' ? __( 'Unlink selected', domain )
		: target === 'cancel' ? __( 'Cancel selected orders', domain ) : __( 'Start deletion', domain );

	function resetWarnings() {
		setAccept( false );
		setBlocked( null );
		setError( '' );
	}

	async function submit() {
		if ( submitting.current || ( irreversible && ! accept ) ) { return; }
		submitting.current = true;
		setBusy( true );
		setError( '' );
		setBlocked( null );
		try {
			// One user decision. Keep the server's frozen selection and bounded eligibility checks.
			let plan = await post( revision, 'preview', { entity, ids, all, search, total, target, permanent, prevent } );
			while ( plan.counts.unchecked ) {
				plan = await post( revision, 'check', { id: plan.id, token: plan.token } );
			}
			if ( ! plan.counts.pending ) {
				setBlocked( plan );
				return;
			}
			const job = await post( revision, 'confirm', { id: plan.id, token: plan.token, confirmed: true, irreversible: irreversible && accept } );
			onQueued( job );
		} catch ( failure ) {
			setError( failure.message || __( 'Could not start the deletion job. Check the queue before trying again.', domain ) );
		} finally {
			submitting.current = false;
			setBusy( false );
		}
	}
	function finish() {
		if ( ! busy ) { close(); }
	}
	return <Modal title={ __( 'Review deletion', domain ) } onRequestClose={ finish } isDismissible={ ! busy }>
		<div className="wkmc-delete-review">
			<p><strong>{ entities[ entity ] }</strong> · { sprintf( __( '%d selected', domain ), all ? total : ids.length ) }{ all && search && ' · ' + search }</p>
			<SelectControl label={ __( 'Delete from', domain ) } disabled={ busy } options={ options.map( ( value ) => ( { value, label: value === 'local' && entity === 'pages' ? __( 'WordPress only', domain ) : targets[ value ] } ) ) } value={ target } onChange={ ( value ) => { setTarget( value ); setForce( false ); resetWarnings(); } } />
			{ local && entity !== 'customers' && <CheckboxControl checked={ force } disabled={ busy } onChange={ ( value ) => { setForce( value ); resetWarnings(); } } label={ __( 'Permanently delete locally instead of moving to Trash', domain ) } /> }
			{ target !== 'cancel' && <CheckboxControl checked={ prevent } disabled={ busy } onChange={ setPrevent } label={ __( 'Prevent these records from syncing again', domain ) } help={ __( 'You can allow sync again under Logs → Manage sync blocks. Successful deletions also remove the link.', domain ) } /> }
			{ remote && <p>{ __( 'Magento deletion is permanent and can affect other store views. The worker verifies the remote identity before making changes.', domain ) }</p> }
			{ entity === 'products' && local && <p>{ __( 'Local removal includes all linked variations.', domain ) }</p> }
			{ entity === 'products' && remote && <p>{ __( 'Magento keeps the child SKUs when a variable product is deleted.', domain ) }</p> }
			{ entity === 'coupons' && remote && <p>{ __( 'Only the Magento coupon code is deleted. Its cart price rule remains.', domain ) }</p> }
			{ entity === 'customers' && local && <p>{ __( 'This permanently removes the WordPress customer account. Customers with orders or authored content are protected.', domain ) }</p> }
			{ target === 'cancel' && <p>{ __( 'Only unpaid pending orders are eligible. WooCommerce orders and links stay in place.', domain ) }</p> }
			{ irreversible && <CheckboxControl disabled={ busy } checked={ accept } onChange={ setAccept } label={ __( 'I understand that this action cannot be undone.', domain ) } /> }
			{ blocked && <Notice status="warning" isDismissible={ false }>
				{ __( 'No eligible records were found. Nothing was queued.', domain ) }
				<Issues job={ blocked } />
			</Notice> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="wkmc-form-actions">
				<Button variant="secondary" disabled={ busy } onClick={ finish }>{ __( 'Cancel', domain ) }</Button>
				<Button variant="primary" isDestructive isBusy={ busy } disabled={ busy || ( irreversible && ! accept ) } onClick={ submit }>
					{ busy ? __( 'Starting…', domain ) : startLabel }
				</Button>
			</div>
		</div>
	</Modal>;
}

function Pager( { page, more, setPage } ) {
	if ( page === 1 && ! more ) { return null; }
	return <div className="wkmc-form-actions">
		<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ __( 'Previous', domain ) }</Button>
		{ sprintf( __( 'Page %d', domain ), page ) }
		<Button variant="secondary" disabled={ ! more } onClick={ () => setPage( page + 1 ) }>{ __( 'Next', domain ) }</Button>
	</div>;
}

const results = {
	pending: __( 'Pending', domain ),
	done: __( 'Completed', domain ),
	skipped: __( 'Skipped', domain ),
	failed: __( 'Failed', domain ),
};

function resultMessage( job, item ) {
	if ( item.message ) { return item.message; }
	if ( item.status === 'pending' ) {
		return job.status === 'stopped' ? __( 'Stopped before processing.', domain ) : __( 'Waiting for processing.', domain );
	}
	if ( item.status !== 'done' ) { return '—'; }
	if ( job.target === 'unlink' ) { return __( 'Link removed. Both records were kept.', domain ); }
	if ( job.target === 'cancel' ) { return __( 'Order canceled in Magento.', domain ); }
	const variation = item.root_id !== item.local_id;
	const local = Number( job.permanent ) ? __( 'Permanently deleted locally.', domain ) : __( 'Moved to Trash.', domain );
	if ( job.target === 'local' ) { return local; }
	const remote = variation ? __( 'Child SKU kept in Magento.', domain ) : __( 'Deleted from Magento.', domain );
	return job.target === 'both' ? remote + ' ' + local : remote;
}

function JobRecords( { job, target, filter } ) {
	const { connection } = useConnection();
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setError( '' );
		logsRequest( 'deletions', {}, { revision: connection.revision, page, job: job.id, result_filter: filter } )
			.then( ( result ) => { if ( active ) { setData( { page, ...result } ); if ( result.page && result.page !== page ) { setPage( result.page ); } } } )
			.catch( ( failure ) => { if ( active ) { setError( failure.message ); } } );
		return () => { active = false; };
	}, [ connection.revision, page, filter, job.id, job.status, job.counts.pending, job.counts.done, job.counts.failed, job.counts.skipped, reload ] );
	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error } <Button variant="link" onClick={ () => setReload( ( n ) => n + 1 ) }>{ __( 'Retry', domain ) }</Button></Notice>;
	}
	if ( data?.page !== page ) { return <Spinner />; }
	return <>
		<div className="wkmc-import-job__table-wrap" tabIndex="0" role="region" aria-label={ __( 'Deletion item details', domain ) }>
			<table className="widefat striped">
				<thead><tr>
					<th scope="col">{ [ 'pages', 'customers' ].includes( job.entity ) ? __( 'WordPress ID', domain ) : __( 'WooCommerce ID', domain ) }</th>
					<th scope="col">{ __( 'Magento ID', domain ) }</th>
					<th scope="col">{ __( 'Action', domain ) }</th>
					<th scope="col">{ __( 'Result', domain ) }</th>
					<th scope="col">{ __( 'Details', domain ) }</th>
				</tr></thead>
				<tbody>
					{ data.items.map( ( item ) => <tr key={ item.local_id }>
						<td>{ item.local_id }{ item.root_id !== item.local_id && sprintf( __( ' (variation of #%d)', domain ), item.root_id ) }</td>
						<td>{ item.remote_id }</td>
						<td>{ target }</td>
						<td>{ results[ item.status ] || item.status }</td>
						<td>{ resultMessage( job, item ) }</td>
					</tr> ) }
					{ ! data.items.length && <tr><td colSpan={ 5 }>{ filter ? __( 'No records match this status.', domain ) : __( 'No records found.', domain ) }</td></tr> }
				</tbody>
			</table>
		</div>
		<Pager page={ page } more={ data.more } setPage={ setPage } />
	</>;
}

const statuses = {
	queued: __( 'Queued', domain ),
	running: __( 'Running', domain ),
	completed: __( 'Completed', domain ),
	review: __( 'Needs review', domain ),
	stopped: __( 'Stopped', domain ),
};

function Progress( { job, busy, control, clear, holds } ) {
	const [ show, setShow ] = useState( false );
	const [ filter, setFilter ] = useState( '' );
	function select( value ) {
		setFilter( value === filter ? '' : value );
		setShow( true );
	}
	const [ confirm, setConfirm ] = useState( '' );
	function requestAction( action ) {
		if ( [ 'retry', 'release', 'dismiss' ].includes( action ) ) {
			setConfirm( action );
			return;
		}
		control( action, job.id );
	}
	const detailsId = ( holds ? 'wkmc-held-' : 'wkmc-deletion-' ) + job.id + '-details';
	const { done = 0, failed = 0, pending = 0, skipped = 0 } = job.counts;
	const processed = done + failed + skipped;
	const total = processed + pending;
	const active = job.status === 'queued';
	const target = job.entity === 'pages' && job.target === 'local' ? __( 'WordPress only', domain ) : targets[ job.target ];
	const description = <>#{ job.id } · { entities[ job.entity ] } · { target } { Number( job.permanent ) ? __( '(permanent)', domain ) : '' }</>;
	const actions = [];
	if ( active ) { actions.push( 'stop' ); }
	if ( job.status === 'stopped' && job.mine ) { actions.push( 'resume' ); }
	if ( job.status === 'review' && job.mine ) { actions.push( 'retry' ); }
	if ( [ 'review', 'stopped' ].includes( job.status ) ) { actions.push( 'dismiss' ); }
	if ( holds || ( job.status === 'completed' && Number( job.prevent ) && done ) ) { actions.push( 'release' ); }
	const buttons = <>
		<div className="wkmc-form-actions">
			<Button variant="secondary" aria-expanded={ show } aria-controls={ detailsId } onClick={ () => { setFilter( '' ); setShow( ! show ); } }>
				{ show ? __( 'Hide details', domain ) : __( 'View details', domain ) }
			</Button>
			{ actions.map( ( action ) => <Button key={ action } variant="secondary" disabled={ busy || !! confirm } onClick={ () => requestAction( action ) }>{ controls[ action ] }</Button> ) }
			{ ! holds && job.status === 'completed' && <Button variant="secondary" disabled={ busy } onClick={ clear }>{ __( 'Clear finished', domain ) }</Button> }
		</div>
		{ confirm && <Notice status="warning" isDismissible={ false }>
			<p>{ confirm === 'retry' ? __( 'Verify any unconfirmed writes in both stores first. Only failed records will be retried.', domain )
				: confirm === 'release' ? __( 'Manual or scheduled sync may recreate these records. Existing deletions will remain in effect.', domain )
					: __( 'Stop all remaining work permanently. Completed changes will stay in place.', domain ) }</p>
			<div className="wkmc-form-actions">
				<Button variant="secondary" onClick={ () => setConfirm( '' ) }>{ __( 'Cancel', domain ) }</Button>
				<Button variant="primary" disabled={ busy } onClick={ () => { setConfirm( '' ); control( confirm, job.id, true ); } }>{ controls[ confirm ] }</Button>
			</div>
		</Notice> }
	</>;
	const details = <div id={ detailsId } hidden={ ! show }>
		<ResultToolbar label={ results[ filter ] } clear={ () => setFilter( '' ) } />
		{ show && <JobRecords key={ filter } job={ job } target={ target } filter={ filter } /> }
	</div>;
	if ( holds ) {
		return <div className="wkmc-import-job"><div className="wkmc-delete-row"><span>{ description }</span>{ buttons }</div>{ details }</div>;
	}
	const counts = { done, skipped, failed, pending };
	const badge = job.status === 'completed' ? 'done' : job.status === 'review' ? 'failed' : 'pending';
	const status = active && done + failed > 0 ? 'running' : job.status;
	return <section className="wkmc-import-job" aria-label={ __( 'Background deletion progress', domain ) }>
		<div className="wkmc-import-job__heading">
			<h2>{ __( 'Background deletion', domain ) }</h2>
			<button type="button" className={ 'wkmc-import-job__status is-' + status } aria-pressed={ filter === badge } aria-controls={ detailsId } onClick={ () => select( badge ) }>{ active && <Spinner /> }{ statuses[ status ] }</button>
		</div>
		<p>{ description }</p>
		<p role="status" aria-live="polite">{ sprintf( __( 'Processed %1$d of %2$d records.', domain ), processed, total ) }</p>
		<progress aria-label={ __( 'Deletion progress', domain ) } max="100" value={ total ? Math.round( processed * 100 / total ) : 0 } />
		<ul className="wkmc-import-job__counts" aria-label={ __( 'Deletion results', domain ) }>
			{ Object.entries( counts ).map( ( [ key, value ] ) => <li key={ key }><ResultButton label={ results[ key ] } count={ value } selected={ filter === key } controls={ detailsId } onClick={ () => select( key ) } /></li> ) }
		</ul>
		{ active && <p className="wkmc-list-muted">{ __( 'You can leave or reload this page. Deletion continues in the background.', domain ) }</p> }
		{ job.status === 'completed' && Number( job.prevent ) > 0 && <p>{ __( 'Sync prevention is active for completed records.', domain ) }</p> }
		{ buttons }
		{ details }
	</section>;
}

function savedResult( key ) {
	try { return window.localStorage.getItem( key ); } catch { return null; }
}

/** One shared queue per record type. Only the visible listing polls. */
export function DeletionQueue( { entity, children, active = true, onChanged, holds = false } ) {
	const { connection } = useConnection();
	const revision = connection?.status === 'connected' ? connection.revision : '';
	const storageKey = [ window.wkmcAdmin.tablePrefsKey, 'deletion-cleared', connection?.id, connection?.store_code, entity ].join( '-' );
	const [ cleared, setCleared ] = useState( () => savedResult( storageKey ) );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ refresh, setRefresh ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ pollError, setPollError ] = useState( '' );
	const last = useRef( [] );
	const panel = useRef( null );
	const changed = useRef( onChanged );
	changed.current = onChanged;
	const reload = () => setRefresh( ( n ) => n + 1 );
	useEffect( () => {
		setData( null );
		setPollError( '' );
		setPage( 1 );
		setCleared( savedResult( storageKey ) );
		setError( '' );
		last.current = [];
	}, [ revision, storageKey ] );
	useEffect( () => {
		if ( ! active || ! revision || busy ) { return; }
		let current = true;
		let timer;
		async function poll() {
			try {
				const result = await logsRequest( 'deletions', {}, { revision, queue: entity, page, ...( holds ? { holds: 1 } : {} ) } );
				if ( ! current ) { return; }
				const jobs = result.jobs || [];
				const finished = last.current.some( ( previous ) => previous.status === 'queued' &&
					! jobs.some( ( job ) => job.id === previous.id && job.status === 'queued' ) );
				last.current = jobs;
				setData( result );
				setPollError( '' );
				if ( finished && ! holds ) { changed.current?.(); }
				if ( jobs.some( ( job ) => job.status === 'queued' ) ) { timer = setTimeout( poll, 2500 ); }
			} catch ( failure ) {
				if ( ! current ) { return; }
				setPollError( failure.message || __( 'Could not refresh deletion progress.', domain ) );
				if ( last.current.some( ( job ) => job.status === 'queued' ) ) { timer = setTimeout( poll, 5000 ); }
			}
		}
		poll();
		return () => { current = false; clearTimeout( timer ); };
	}, [ active, revision, entity, page, refresh, busy, holds ] );

	function queued( job ) {
		// Show the confirmed job immediately. The next poll restores any other outstanding jobs.
		last.current = [ job ];
		setData( { jobs: last.current } );
		setPage( 1 );
		setError( '' );
		reload();
		window.requestAnimationFrame( () => panel.current?.scrollIntoView( { block: 'nearest' } ) );
	}

	async function control( action, id, confirmed = false ) {
		setBusy( true );
		setError( '' );
		try {
			const result = await post( revision, action, { id, confirmed } );
			if ( result.status === 'queued' ) { queued( result ); }
			if ( action === 'release' || action === 'dismiss' ) { changed.current?.(); }
			setPage( 1 );
		} catch ( failure ) { setError( failure.message ); }
		finally { setBusy( false ); }
	}
	function clear( id ) {
		try { window.localStorage.setItem( storageKey, String( id ) ); } catch { /* Hide for this visit. */ }
		setCleared( String( id ) );
	}
	const jobs = ( data?.jobs || [] ).filter( ( job ) => holds || job.status !== 'completed' || String( job.id ) !== cleared );
	return <QueueContext.Provider value={ queued }>
		{ active && revision && <div ref={ panel }>
			{ ( error || pollError ) && <Notice status="error" onRemove={ () => { setError( '' ); setPollError( '' ); } }>{ error || pollError } <Button variant="link" onClick={ () => { setError( '' ); reload(); } }>{ __( 'Refresh', domain ) }</Button></Notice> }
			{ holds && data && jobs.length === 0 && page === 1 && <p>{ __( 'No active sync blocks from finished jobs.', domain ) }</p> }
			{ jobs.map( ( job ) => <Progress job={ job } key={ job.id } busy={ busy } control={ control } clear={ () => clear( job.id ) } holds={ holds } /> ) }
			<Pager page={ page } more={ data?.more } setPage={ setPage } />
		</div> }
		{ children }
	</QueueContext.Provider>;
}

/** Keep sync blocks accessible after a deletion result is cleared. */
export function SyncBlocks() {
	const { connection } = useConnection();
	const [ expanded, setExpanded ] = useState( false );
	const [ entity, setEntity ] = useState( 'products' );
	if ( connection?.status !== 'connected' ) { return null; }
	return <section className="wkmc-delete-center">
		<details onToggle={ ( event ) => setExpanded( event.currentTarget.open ) }>
			<summary>{ __( 'Manage sync blocks', domain ) }</summary>
			{ expanded && <>
				<SelectControl label={ __( 'Record type', domain ) } options={ Object.entries( entities ).map( ( [ value, label ] ) => ( { value, label } ) ) } value={ entity } onChange={ setEntity } />
				<DeletionQueue key={ connection.revision + entity } entity={ entity } holds />
			</> }
		</details>
	</section>;
}
