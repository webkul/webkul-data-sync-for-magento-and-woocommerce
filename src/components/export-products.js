/** Paginated WooCommerce catalogue with a product-specific export editor. */
import { useCallback, useRef, useState } from '@wordpress/element';
import { Modal, Notice, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import ProductList from './imported-products';
import ProductExport from './product-export';
import ExportJob from './export-job';
import validateExportRow from './export-row-action';

export default function ExportProducts( { active } ) {
	const [ product, setProduct ] = useState( null );
	const [ version, setVersion ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ queueBusy, setQueueBusy ] = useState( true );
	const [ queuedJob, setQueuedJob ] = useState( null );
	const queued = useCallback( ( job ) => {
		setQueueBusy( true );
		setBusy( false );
		setQueuedJob( job );
		setProduct( null );
	}, [] );
	const refresh = useCallback(
		() => setVersion( ( value ) => value + 1 ),
		[]
	);
	const pending = useRef( false );
	const [ updatingId, setUpdatingId ] = useState( null );
	const [ updateNotice, setUpdateNotice ] = useState( null );
	async function exportOrUpdate( row ) {
		if ( busy || queueBusy || pending.current ) return;
		const update = row.status === 'exported';
		const error = update ? '' : validateExportRow( row );
		if ( error ) {
			setUpdateNotice( { status: 'error', name: row.name, message: error } );
			return;
		}
		setUpdateNotice( null );
		pending.current = true;
		setUpdatingId( row.id );
		try {
			const result = await apiFetch( {
				url: `${ window.wkmcAdmin.restUrl }products/export-jobs`,
				method: 'POST',
				headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
				data: {
					mode: 'single',
					product_id: row.id,
					...( update ? { update_only: true } : {} ),
					price_acknowledged: true,
					sku: row.sku,
					connection_revision: row.connection_revision,
					mapping_revision: row.mapping_revision,
				},
			} );
			queued( result.job );
			setUpdateNotice( {
				status: 'success',
				name: row.name,
				message: update
					? __( 'Product update queued. Follow export progress above; you can leave this page.', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'Product export queued. Follow export progress above; you can leave this page.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			} );
		} catch ( failure ) {
			setUpdateNotice( { status: 'error', name: row.name, message: failure.message || __( 'Could not queue this product for export.', 'webkul-data-sync-for-magento-and-woocommerce' ) } );
		} finally {
			pending.current = false;
			setUpdatingId( null );
			refresh();
		}
	}
	return (
		<>
			<ExportJob queuedJob={ queuedJob } active={ active } disabled={ busy || !! product || !! updatingId } onChanged={ refresh } onBusyChange={ setQueueBusy } />
			<ProductList
				onQueued={queued}
				active={ active }
				mode="export"
				refreshKey={ version }
				onPrepareImport={ setProduct }
				disabled={ busy || queueBusy || !! updatingId }
				updatingId={ updatingId }
				onExport={ exportOrUpdate }
				exportNotice={
					updatingId ? <p role="status"><Spinner />{ __( 'Queuing product…', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p> : updateNotice ? (
						<Notice status={ updateNotice.status } onRemove={ () => setUpdateNotice( null ) }><strong>{ updateNotice.name }: </strong>{ updateNotice.message }</Notice>
					) : null
				}
			/>
			{ product && (
				<Modal
					title={ __(
						'Edit listing',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
					className="wkmc-export-listing-modal"
					onRequestClose={ () => {
						if ( ! busy ) setProduct( null );
					} }
					isDismissible={ ! busy }
					shouldCloseOnClickOutside={ ! busy }
					shouldCloseOnEsc={ ! busy }
				>
					<ProductExport
						key={ product.id }
						onQueued={ queued }
						product={ product }
						onBusyChange={ setBusy }
						onChanged={ refresh }
					/>
				</Modal>
			) }
		</>
	);
}
