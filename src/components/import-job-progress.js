import { ResultButton, ResultToolbar, resultMessage, useQueueResults } from './queue-results';
/** Read-only saved import progress and explicit controls for its worker. */
import { useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './import-job.scss';

const labels = {
	images_completed: __( 'Images completed', 'webkul-data-sync-for-magento-and-woocommerce' ),
	images_pending: __( 'Images pending', 'webkul-data-sync-for-magento-and-woocommerce' ),
	images_incomplete: __( 'Images incomplete', 'webkul-data-sync-for-magento-and-woocommerce' ),
	queued: __( 'Queued', 'webkul-data-sync-for-magento-and-woocommerce' ),
	running: __( 'Running', 'webkul-data-sync-for-magento-and-woocommerce' ),
	processing: __( 'Processing', 'webkul-data-sync-for-magento-and-woocommerce' ),
	paused: __( 'Paused', 'webkul-data-sync-for-magento-and-woocommerce' ),
	stopping: __( 'Stopping…', 'webkul-data-sync-for-magento-and-woocommerce' ),
	stopped: __( 'Stopped', 'webkul-data-sync-for-magento-and-woocommerce' ),
	completed: __( 'Completed', 'webkul-data-sync-for-magento-and-woocommerce' ),
	created: __( 'Created', 'webkul-data-sync-for-magento-and-woocommerce' ),
	updated: __( 'Updated', 'webkul-data-sync-for-magento-and-woocommerce' ),
	recovered: __( 'Recovered', 'webkul-data-sync-for-magento-and-woocommerce' ),
	skipped: __( 'Skipped', 'webkul-data-sync-for-magento-and-woocommerce' ),
	failed: __( 'Failed', 'webkul-data-sync-for-magento-and-woocommerce' ),
	done: __( 'Done', 'webkul-data-sync-for-magento-and-woocommerce' ),
};

export default function ImportJobProgress( { job, busy, onAction, onPageChange, entityType = 'product', direction = 'import' } ) {
	const exporting = direction === 'export';
	const isPage = entityType === 'page';
	const [ details, setDetails ] = useState( false );
	const active = [ 'queued', 'running', 'stopping' ].includes( job.status );
	const total = Number( job.total ) || 0;
	const processed = Number( job.processed ) || 0;
	const percent = total ? Math.min( 100, Math.round( processed / total * 100 ) ) : 0;
	const detailsId = 'wkmc-import-job-' + job.id + '-details';
	const path = ( isPage ? 'cms/' : 'products/' ) + direction + '-jobs/' + job.id;
	const log = useQueueResults( job, path, onPageChange );
	const badge = { completed: 'completed', queued: 'queued', running: 'processing' }[ job.status ];
	function select( filter ) {
		log.select( log.filter === filter ? '' : filter );
		setDetails( true );
	}
	return (
		<section className="wkmc-import-job" aria-label={ exporting ? __( 'Background export progress', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Background import progress', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
			{ exporting && job.mode === 'single' && job.items?.[0] && (
				<div>
					<strong>{ job.items[0].name } ({ job.items[0].sku })</strong>
					{ job.items[0].message && <p role={ job.items[0].status === 'failed' ? 'alert' : 'status' }>{ job.items[0].message }</p> }
				</div>
			) }
			{ job.media?.total > 0 && <div className="wkmc-form-actions">
				{ [ 'completed', 'pending', 'incomplete' ].map( ( key ) => <ResultButton key={ key } label={ labels[ 'images_' + key ] }
					count={ job.media[ key ] } selected={ log.filter === 'images_' + key } controls={ detailsId } onClick={ () => select( 'images_' + key ) } /> ) }
			</div> }
			<div className="wkmc-import-job__heading">
				<h2>{ exporting ? __( 'Background export', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Background import', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h2>
				{ badge ? <button type="button" className={ 'wkmc-import-job__status is-' + job.status } aria-pressed={ log.filter === badge } aria-controls={ detailsId } onClick={ () => select( badge ) }>
					{ active && <Spinner /> }{ labels[ job.status ] }
				</button> : <span className={ 'wkmc-import-job__status is-' + job.status }>{ active && <Spinner /> }{ labels[ job.status ] || job.status }</span> }
			</div>
			<div role="status" aria-live="polite">
				<p>{ ! job.discovery_done && active
					? exporting ? __( 'Discovering WooCommerce products and processing the queue…', 'webkul-data-sync-for-magento-and-woocommerce' ) : isPage ? __( 'Discovering Magento pages and processing the queue…', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Discovering Magento products and processing the queue…', 'webkul-data-sync-for-magento-and-woocommerce' )
					: sprintf( /* translators: 1: processed count, 2: total count. */ isPage ? __( 'Processed %1$d of %2$d pages.', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Processed %1$d of %2$d products.', 'webkul-data-sync-for-magento-and-woocommerce' ), processed, total ) }</p>
				{ job.message && <p>{ job.message }</p> }
			</div>
			<progress aria-label={ exporting ? __( 'Export progress', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Import progress', 'webkul-data-sync-for-magento-and-woocommerce' ) } max="100" { ...( ! job.discovery_done && ! total && active ? {} : { value: percent } ) } />
			<ul className="wkmc-import-job__counts" aria-label={ exporting ? __( 'Export results', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Import results', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
				{ [ 'created', 'updated', 'recovered', 'skipped', 'failed', 'queued', 'processing' ].map( ( key ) => <li key={ key }><ResultButton label={ labels[ key ] } count={ Number( job[ key ] ) || 0 } selected={ log.filter === key } controls={ detailsId } onClick={ () => select( key ) } /></li> ) }
			</ul>
			{ active && <p className="wkmc-list-muted">{ isPage ? __( 'You can leave or reload this page. Processing continues in the background. Stop finishes the current page before stopping the queue.', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Runs in the background. Stop finishes the current product first.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> }
			<div className="wkmc-form-actions">
				<Button variant="secondary" aria-expanded={ details } aria-controls={ detailsId } onClick={ () => { if ( details && log.filter ) { log.select( '' ); } setDetails( ! details ); } }>{ details ? __( 'Hide details', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'View details', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
				{ active && job.status !== 'stopping' && <Button variant="secondary" disabled={ busy } onClick={ () => onAction( 'stop' ) }>{ exporting ? __( 'Stop export', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Stop import', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_resume && <Button variant="secondary" disabled={ busy } onClick={ () => onAction( 'resume' ) }>{ exporting ? __( 'Resume export', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Resume import', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ [ 'completed', 'stopped' ].includes( job.status ) && <Button variant="secondary" disabled={ busy } onClick={ () => onAction( 'clear' ) }>{ __( 'Clear finished', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
				{ job.can_retry && <Button variant="secondary" disabled={ busy } onClick={ () => onAction( 'retry' ) }>{ __( 'Retry failed', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button> }
			</div>
			<div id={ detailsId } hidden={ ! details }>
				<ResultToolbar label={ labels[ log.filter ] } clear={ () => log.select( '' ) } error={ log.error } retry={ log.retry } />
				<div className="wkmc-import-job__table-wrap" tabIndex="0" role="region" aria-label={ exporting ? __( 'Export item details', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Import item details', 'webkul-data-sync-for-magento-and-woocommerce' ) }>
					<table className="widefat striped">
						<thead><tr><th scope="col">{ isPage ? __( 'Page', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Product', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th scope="col">{ __( 'Magento ID', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th scope="col">{ isPage ? __( 'Identifier', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'SKU', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th scope="col">{ __( 'Type', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th>{ isPage && <th scope="col">{ __( 'WordPress page', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th> }<th scope="col">{ __( 'Result', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th><th scope="col">{ __( 'Details', 'webkul-data-sync-for-magento-and-woocommerce' ) }</th></tr></thead>
						<tbody>{ log.rows.map( ( item ) => <tr key={ item.id }>
							<td>{ item.name || ( item.product_id ? '#' + item.product_id : '—' ) }</td><td>{ item.remote_id || '—' }</td><td>{ item.sku || '—' }</td><td>{ item.type || '—' }</td>{ isPage && <td>{ item.product_id || '—' }</td> }<td>{ labels[ item.status === 'done' ? item.outcome : item.status ] || labels[ item.status ] || item.status }</td><td>{ resultMessage( item ) }</td>
						</tr> ) }
						{ ! log.rows.length && ! log.error && <tr><td colSpan={ isPage ? 7 : 6 }>{ log.loading ? <Spinner /> : log.filter ? __( 'No records match this status.', 'webkul-data-sync-for-magento-and-woocommerce' ) : isPage ? __( 'No pages discovered yet.', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'No products discovered yet.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</td></tr> }</tbody>
					</table>
				</div>
				{ log.pages > 1 && <div className="wkmc-form-actions">
					<Button variant="secondary" disabled={ busy || log.page <= 1 } onClick={ () => log.navigate( log.page - 1 ) }>{ __( 'Previous results', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
					<span>{ sprintf( /* translators: 1: current page, 2: total pages. */ __( 'Page %1$d of %2$d', 'webkul-data-sync-for-magento-and-woocommerce' ), log.page, log.pages ) }</span>
					<Button variant="secondary" disabled={ busy || log.page >= log.pages } onClick={ () => log.navigate( log.page + 1 ) }>{ __( 'Next results', 'webkul-data-sync-for-magento-and-woocommerce' ) }</Button>
				</div> }
			</div>
		</section>
	);
}
