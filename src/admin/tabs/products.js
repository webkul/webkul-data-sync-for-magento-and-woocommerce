/** Product imports and exports, with persistent background import progress. */
import { readTab, saveTab } from '../router';
import { useCallback, useRef, useState } from '@wordpress/element';
import { Notice, TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import ExportProducts from '../../components/export-products';
import ImportedProducts from '../../components/imported-products';
import ImportJob from '../../components/import-job';

function ProductImport( { active } ) {
	const [ listVersion, setListVersion ] = useState( 0 );
	const [ updateNotice, setUpdateNotice ] = useState( null );
	const [ updatingId, setUpdatingId ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ jobBusy, setJobBusy ] = useState( true );
	const [ queuedJob, setQueuedJob ] = useState( null );
	const [ ready, setReady ] = useState( false );
	const [ preparedSku, setPreparedSku ] = useState( null );
	const updatePending = useRef( false );
	const refresh = useCallback( () => setListVersion( ( value ) => value + 1 ), [] );
	async function updateProduct( product ) {
		if ( busy || jobBusy || updatePending.current ) return;
		updatePending.current = true;
		setBusy( true );
		setUpdatingId( product.id );
		setUpdateNotice( null );
		try {
			const updated = await apiFetch( {
				url: `${ window.wkmcAdmin.restUrl }products/import-jobs`,
				method: 'POST',
				headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
				data: {
					mode: 'sku',
					product_id: product.id,
					sku: product.sku,
					connection_revision: product.connection_revision,
					mapping_revision: product.mapping_revision,
				},
			} );
			setJobBusy( true );
			setQueuedJob( updated.job );
			setUpdateNotice( {
				status: 'success',
				name: product.name,
				message: __( 'Product update queued. Follow import progress above; you can leave this page.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			} );
		} catch ( failure ) {
			setUpdateNotice( {
				status: 'error',
				name: product.name,
				message: failure.message || __( 'Could not update this product. Reload the list and try again.', 'webkul-data-sync-for-magento-and-woocommerce' ),
			} );
		} finally {
			updatePending.current = false;
			setUpdatingId( null );
			setBusy( false );
			setListVersion( ( value ) => value + 1 );
		}
	}
	return (
		<>
			<ImportJob queuedJob={ queuedJob } active={ active } disabled={ busy } preparedSku={ preparedSku } onChanged={ refresh } onBusyChange={ setJobBusy } onReadyChange={ setReady } />
			<ImportedProducts
				onQueued={setQueuedJob}
				active={ active }
				refreshKey={ listVersion }
				onUpdate={ updateProduct }
				updatingId={ updatingId }
				importNotice={ updateNotice && (
					<div role="status">
						<Notice status={ updateNotice.status } onRemove={ () => setUpdateNotice( null ) }>
							<strong>{ updateNotice.name }: </strong>{ updateNotice.message }
						</Notice>
					</div>
				) }
				disabled={ busy || jobBusy || ! ready }
				onPrepareImport={ ( value ) => setPreparedSku( { sku: value } ) }
			/>
		</>
	);
}

export default function Products() {
	return (
		<TabPanel
			className="wkmc-product-tabs"
			initialTabName={ readTab( 'products_tab', [ 'import', 'export' ], 'import' ) }
			onSelect={ ( name ) => saveTab( 'products_tab', name ) }
			tabs={ [
				{
					name: 'import',
					title: __(
						'Import Products',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
				},
				{
					name: 'export',
					title: __(
						'Export Products',
						'webkul-data-sync-for-magento-and-woocommerce'
					),
				},
			] }
		>
			{ ( tab ) => (
				<>
					<div hidden={ tab.name !== 'import' }>
						<ProductImport active={ tab.name === 'import' } />
					</div>
					<div hidden={ tab.name !== 'export' }>
						<ExportProducts active={ tab.name === 'export' } />
					</div>
				</>
			) }
		</TabPanel>
	);
}
