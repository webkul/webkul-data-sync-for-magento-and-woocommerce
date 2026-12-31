/** Current-store synchronization logs, following the Salesforce reference. */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
} from '@wordpress/components';
import { SyncBlocks } from '../../components/deletion';
import { DataTable, useTablePrefs } from '../../components/import-data-table';
import { LogMessage, LogStatus, logsRequest } from '../../components/log-ui';
import { ExtensionScreen, useExtensions } from '../extensions';
import { readTab, saveTab } from '../router';
import { useConnection } from '../../components/connection-context';

const initialFilters = { search: '', status: '', object: '', from: '', to: '' };

export default function Logs() {
	const { logTabs } = useExtensions();
	const syncLogs = <><SyncLogs /><SyncBlocks /></>;
	if ( ! logTabs.length ) {
		return syncLogs;
	}
	const tabs = [
		{ name: 'sync', title: __( 'Sync Logs', 'webkul-data-sync-for-magento-and-woocommerce' ) },
		...logTabs,
	];
	return (
		<TabPanel
			className="wkmc-product-tabs"
			tabs={ tabs }
			initialTabName={ readTab( 'logs_tab', tabs.map( ( tab ) => tab.name ), 'sync' ) }
			onSelect={ ( name ) => saveTab( 'logs_tab', name ) }
		>
			{ ( tab ) => tab.name === 'sync' ? syncLogs : <ExtensionScreen extension={ tab } /> }
		</TabPanel>
	);
}

function SyncLogs() {
	const { connection } = useConnection();
	const prefs = useTablePrefs( 'sync-logs' );
	const [ filters, setFilters ] = useState( initialFilters );
	const [ applied, setApplied ] = useState( initialFilters );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ confirm, setConfirm ] = useState( null );
	const [ refresh, setRefresh ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setData( null );
		setError( '' );
		logsRequest(
			'logs',
			{},
			{
				...applied,
				page,
				per_page: prefs.perPage,
			}
		)
			.then( ( result ) => {
				if ( active ) {
					setData( result );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setError( failure.message );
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
	}, [ applied, page, prefs.perPage, connection?.revision, refresh ] );
	useEffect( () => {
		setPage( 1 );
		setConfirm( null );
	}, [ connection?.revision, prefs.perPage ] );
	const set = ( key ) => ( value ) =>
		setFilters( ( current ) => ( { ...current, [ key ]: value } ) );
	const apply = ( event ) => {
		event.preventDefault();
		setPage( 1 );
		setApplied( { ...filters } );
	};
	const exportCSV = async () => {
		setBusy( true );
		setError( '' );
		try {
			const result = await logsRequest( 'logs/export', {}, applied );
			const url = URL.createObjectURL(
				new Blob( [ '\uFEFF', result.csv ], {
					type: 'text/csv;charset=utf-8;',
				} )
			);
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = result.filename;
			document.body.appendChild( link );
			link.click();
			link.remove();
			window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setBusy( false );
		}
	};
	const clear = async () => {
		setBusy( true );
		setError( '' );
		try {
			await logsRequest( 'logs', {
				method: 'DELETE',
				data: { confirm: true, connection_revision: confirm },
			} );
			setPage( 1 );
			setRefresh( ( value ) => value + 1 );
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setBusy( false );
			setConfirm( null );
		}
	};
	const columns = [
		{
			id: 'status',
			label: __( 'Status', 'webkul-data-sync-for-magento-and-woocommerce' ),
			render: ( row ) => <LogStatus status={ row.status } />,
		},
		{
			id: 'direction',
			label: __( 'Direction', 'webkul-data-sync-for-magento-and-woocommerce' ),
			render: ( row ) =>
				row.direction === 'import'
					? __( 'Import', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'Export', 'webkul-data-sync-for-magento-and-woocommerce' ),
		},
		{
			id: 'sku',
			label: __( 'SKU', 'webkul-data-sync-for-magento-and-woocommerce' ),
			render: ( row ) => row.sku || '—',
		},
		{
			id: 'product_id',
			label: __(
				'WooCommerce ID',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
			render: ( row ) => row.product_id || '—',
		},
		{
			id: 'remote_id',
			label: __(
				'Magento ID',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
			render: ( row ) => row.remote_id || '—',
		},
		{
			id: 'message',
			label: __( 'Message', 'webkul-data-sync-for-magento-and-woocommerce' ),
			render: ( row ) => <LogMessage entry={ row } />,
		},
		{
			id: 'time',
			label: __( 'Time', 'webkul-data-sync-for-magento-and-woocommerce' ),
			render: ( row ) => (
				<time title={ row.created_at }>{ row.display_time }</time>
			),
		},
	];
	return (
		<Card className="wkmc-card wkmc-logs">
			<CardHeader className="wkmc-logs-header">
				<div>
					<h2>
						{ __(
							'Sync logs',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</h2>
					{ data && (
						<p>
							{ sprintf(
								/* translators: %d: log entries. */ _n(
									'%d entry',
									'%d entries',
									data.total,
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								data.total
							) }
						</p>
					) }
				</div>
				<div className="wkmc-log-actions">
					<Button
						variant="secondary"
						disabled={ loading || busy || ! data?.total }
						onClick={ exportCSV }
					>
						{ __(
							'Export CSV',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
					<Button
						variant="tertiary"
						isDestructive
						disabled={
							loading || busy || ! connection?.id || ! data
						}
						onClick={ () => setConfirm( data.connection_revision ) }
					>
						{ __(
							'Clear all',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
				</div>
			</CardHeader>
			<CardBody>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }{ ' ' }
						<Button
							variant="link"
							disabled={ busy }
							onClick={ () =>
								setRefresh( ( value ) => value + 1 )
							}
						>
							{ __(
								'Retry',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					</Notice>
				) }
				<form onSubmit={ apply }>
					<fieldset disabled={ busy } className="wkmc-log-filters">
						<TextControl
							hideLabelFromVision
							label={ __(
								'Search logs',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							placeholder={ __(
								'Product ID, Magento ID, SKU or text',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							value={ filters.search }
							onChange={ set( 'search' ) }
						/>
						<SelectControl
							hideLabelFromVision
							label={ __(
								'Status',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							value={ filters.status }
							onChange={ set( 'status' ) }
							options={ [
								{
									value: '',
									label: __(
										'All statuses',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
								{
									value: 'success',
									label: __(
										'Success',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
								{
									value: 'error',
									label: __(
										'Error',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
							] }
						/>
						<SelectControl
							hideLabelFromVision
							label={ __(
								'Object',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							value={ filters.object }
							onChange={ set( 'object' ) }
							options={ [
								{
									value: '',
									label: __(
										'All objects',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
								{
									value: 'product',
									label: __(
										'Product',
										'webkul-data-sync-for-magento-and-woocommerce'
									),
								},
							] }
						/>
						<TextControl
							type="date"
							label={ __(
								'From',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							value={ filters.from }
							onChange={ set( 'from' ) }
						/>
						<TextControl
							type="date"
							label={ __(
								'To',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							value={ filters.to }
							onChange={ set( 'to' ) }
						/>
						<Button
							type="submit"
							variant="secondary"
							disabled={ loading || busy }
						>
							{ __(
								'Filter',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					</fieldset>
				</form>
				{ loading && <Spinner /> }
				{ data && (
					<DataTable
						id="sync-logs"
						prefs={ prefs }
						columns={ columns }
						rows={ data.items }
						total={ data.total }
						page={ page }
						onPageChange={ setPage }
						empty={
							<div className="wkmc-log-empty">
								<h3>
									{ __(
										'No log entries',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</h3>
								<p>
									{ __(
										'Entries appear when products are imported or exported.',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</p>
							</div>
						}
					/>
				) }
			</CardBody>
			{ confirm !== null && (
				<Modal
					title={ __(
						'Clear all logs?',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
					onRequestClose={ () => {
						if ( ! busy ) {
							setConfirm( null );
						}
					} }
				>
					<p>
						{ __(
							'Delete all logs for the current Magento store, including entries hidden by filters? Dashboard activity will also be cleared. Products and product links are kept.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
					<div className="wkmc-log-actions">
						<Button
							variant="secondary"
							disabled={ busy }
							onClick={ () => setConfirm( null ) }
						>
							{ __(
								'Cancel',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							disabled={ busy }
							isBusy={ busy }
							onClick={ clear }
						>
							{ __(
								'Clear logs',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					</div>
				</Modal>
			) }
		</Card>
	);
}
