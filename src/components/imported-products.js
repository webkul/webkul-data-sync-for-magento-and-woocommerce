import { DeleteButton, DeletionQueue } from './deletion';
import { useExtensions } from "../admin/extensions";
/** Product lists adapted from the GPL Webkul Salesforce product table. */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import {
    Button,
    CheckboxControl,
    Notice,
    SelectControl,
    Spinner,
    TextControl,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import MediaStatus from './media-status';
import { DataTable, useTablePrefs } from './import-data-table';
import './imported-products.scss';

function timeAgo(value) {
    if (!value) {
        return '—';
    }
    const date = new Date(value.replace(' ', 'T') + 'Z');
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    const seconds = Math.max(
        0,
        Math.round((Date.now() - date.getTime()) / 1000)
    );
    if (seconds < 60) {
        return __('just now', 'webkul-data-sync-for-magento-and-woocommerce');
    }
    if (seconds < 3600) {
        return sprintf(
			/* translators: %d: minutes. */ __(
            '%d min ago',
            'webkul-data-sync-for-magento-and-woocommerce'
        ),
            Math.round(seconds / 60)
        );
    }
    if (seconds < 86400) {
        return sprintf(
			/* translators: %d: hours. */ __(
            '%d h ago',
            'webkul-data-sync-for-magento-and-woocommerce'
        ),
            Math.round(seconds / 3600)
        );
    }
    return date.toLocaleDateString();
}

function ProductDeleteMenu({ deleteAction, count }) {
    const [action, setAction] = useState('');
    return (
        <div className="wkmc-list-toolbar">
            <SelectControl
                label={__('Bulk action', 'webkul-data-sync-for-magento-and-woocommerce')}
                value={action}
                onChange={setAction}
                options={[
                    { value: '', label: __('Choose an action', 'webkul-data-sync-for-magento-and-woocommerce') },
                    { value: 'delete', label: __('Delete selected', 'webkul-data-sync-for-magento-and-woocommerce') },
                ]}
                __next40pxDefaultSize
                __nextHasNoMarginBottom
            />
            {action === 'delete' ? deleteAction : (
                <Button variant="secondary" disabled>{__('Apply to selected', 'webkul-data-sync-for-magento-and-woocommerce')}</Button>
            )}
            <span>{sprintf(__('%d selected', 'webkul-data-sync-for-magento-and-woocommerce'), count)}</span>
        </div>
    );
}

export default function ImportedProducts({
    refreshKey,
    onPrepareImport,
    onQueued,
    onUpdate,
    updatingId,
    importNotice,
    onExport,
    exportNotice,
    disabled,
    mode = 'import',
    active = true,
}) {
    const exporting = mode === 'export';
    const { productColumns, productActions } = useExtensions();
    const [selected, setSelected] = useState([]);
    const [bulkBusy, setBulkBusy] = useState(false);
    const tableId = exporting ? 'export-products' : 'imported-products';
    const title = exporting
        ? __(
            'WooCommerce products',
            'webkul-data-sync-for-magento-and-woocommerce'
        )
        : __('Imported products', 'webkul-data-sync-for-magento-and-woocommerce');
    const statusLabels = exporting
        ? {
            exported: __(
                'Exported',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
            not_exported: __(
                'Not exported',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
            needs_review: __(
                'Needs review',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
        }
        : {
            imported: __(
                'Imported',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
            unknown: __(
                'Direction unknown',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
        };
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [status, setStatus] = useState('');
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);
    const prefs = useTablePrefs(tableId);
    useEffect(() => {
        let active = true;
        setSelected([]);
        setLoading(true);
        setError('');

        apiFetch({
            url: addQueryArgs(
                `${window.wkmcAdmin.restUrl}products/${exporting ? 'export-list' : 'imported'}`,
                { page, per_page: prefs.perPage, search: query, status: exporting ? status : '' }
            ),
            headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
        })
            .then((value) => {
                if (!active) {
                    return;
                }
                const lastPage = Math.max(
                    1,
                    Math.ceil(value.total / prefs.perPage)
                );
                if (page > lastPage) {
                    setPage(lastPage);
                }
                setData(value);
            })
            .catch((failure) => {
                if (active) {
                    setData(null);
                    setError(
                        failure.message ||
                        __(
                            'Could not load products.',
                            'webkul-data-sync-for-magento-and-woocommerce'
                        )
                    );
                }
            })
            .finally(() => {
                if (active) {
                    setLoading(false);
                }
            });
        return () => {
            active = false;
        };
    }, [page, prefs.perPage, query, status, refreshKey, reload, exporting]);
    function searchProducts(event) {
        event.preventDefault();
        setPage(1);
        setQuery(search.trim());
        setReload((value) => value + 1);
    }
    const selectable = data?.items || [];
    const selectedRows = selectable.filter((row) => selected.includes(row.id));
    const linkedIds = selectedRows.filter((row) => ['imported', 'exported'].includes(row.status)).map((row) => row.id);
    const deleteAction = (
        <>
            <DeleteButton
                entity="products"
                bulk
                label={__('Apply to selected', 'webkul-data-sync-for-magento-and-woocommerce')}
                ids={linkedIds}
                disabled={disabled || bulkBusy || loading}
                onQueued={() => setSelected([])}
            />
            {linkedIds.length < selectedRows.length && (
                <span className="wkmc-list-muted">
                    {sprintf(__('Only linked products can be deleted (%d eligible).', 'webkul-data-sync-for-magento-and-woocommerce'), linkedIds.length)}
                </span>
            )}
        </>
    );
    const columns = [
        {
            id: 'selection', className: 'is-selection', label: __('Select', 'webkul-data-sync-for-magento-and-woocommerce'), hideable: false,
            header: <CheckboxControl label={__('Select all on this page', 'webkul-data-sync-for-magento-and-woocommerce')} checked={!!selectable.length && selected.length === selectable.length} disabled={bulkBusy || loading || !selectable.length} onChange={(checked) => setSelected(checked ? selectable.map((row) => row.id) : [])} />,
            render: (product) => <CheckboxControl label={sprintf(__('Select %s', 'webkul-data-sync-for-magento-and-woocommerce'), product.name)} checked={selected.includes(product.id)} disabled={bulkBusy || loading} onChange={(checked) => setSelected((ids) => checked ? [...ids, product.id] : ids.filter((id) => id !== product.id))} />
        },
        {
            id: 'product',
            label: __('Product', 'webkul-data-sync-for-magento-and-woocommerce'),
            hideable: false,
            render: (product) => (
                <>
                    <a href={product.edit_url}>{product.name}</a>
                    <div className="wkmc-list-muted">{product.type}</div>
                    <MediaStatus productId={product.id} direction={exporting ? 'export' : 'import'} active={active} refreshKey={refreshKey} />
                </>
            ),
        },
        {
            id: 'sku',
            label: __('SKU', 'webkul-data-sync-for-magento-and-woocommerce'),
            render: (product) => product.sku || '—',
        },
        {
            id: 'price',
            label: __('Price', 'webkul-data-sync-for-magento-and-woocommerce'),
            defaultHidden: true,
            render: (product) =>
                product.price !== ''
                    ? `${product.price} ${data?.currency || ''}`
                    : '—',
        },
        {
            id: 'status',
            label: __('Sync status', 'webkul-data-sync-for-magento-and-woocommerce'),
            render: (product) => (
                <span
                    className={`wkmc-list-pill ${['imported', 'exported'].includes(product.status) ? 'is-synced' : ''}`}
                >
                    {statusLabels[product.status]}
                </span>
            ),
        },
        {
            id: 'publication_status',
            label: __('Status', 'webkul-data-sync-for-magento-and-woocommerce'),
            render: (product) => {
                const labels = {
                    publish: __('Published', 'webkul-data-sync-for-magento-and-woocommerce'),
                    draft: __('Draft', 'webkul-data-sync-for-magento-and-woocommerce'),
                    pending: __('Pending review', 'webkul-data-sync-for-magento-and-woocommerce'),
                    private: __('Private', 'webkul-data-sync-for-magento-and-woocommerce'),
                    future: __('Scheduled', 'webkul-data-sync-for-magento-and-woocommerce'),
                };
                return labels[product.publication_status] || product.publication_status || '—';
            },
        },
        {
            id: 'magento_id',
            label: __(
                'Magento ID',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
        },
        {
            id: 'imported_at',
            label: __(
                'Last import',
                'webkul-data-sync-for-magento-and-woocommerce'
            ),
            render: (product) => (
                <span
                    title={
                        product.imported_at
                            ? `${product.imported_at} UTC`
                            : undefined
                    }
                >
                    {timeAgo(product.imported_at)}
                </span>
            ),
        },
        ...productColumns.map((entry) => ({
            id: entry.name, label: entry.title, hideable: false,
            render: (product) => {
                const Column = entry.component;
                return <Column product={product} direction={exporting ? 'export' : 'import'} onChange={(patch) => setData((current) => ({ ...current, items: current.items.map((row) => row.id === product.id ? { ...row, ...patch } : row) }))} />;
            },
        })),
        {
            id: 'actions',
            label: __('Actions', 'webkul-data-sync-for-magento-and-woocommerce'),
            hideable: false,
            className: 'is-actions',
            header: (
                <span className="screen-reader-text">
                    {__(
                        'Actions',
                        'webkul-data-sync-for-magento-and-woocommerce'
                    )}
                </span>
            ),
            render: (product) => (
                <>
                    <Button
                        variant="secondary"
                        size="compact"
                        disabled={disabled || (!exporting && product.sync_allowed === false)}
                        isBusy={!exporting && updatingId === product.id}
                        title={!exporting && product.status === 'imported' ? __('Update saved import fields and match Magento publication status.', 'webkul-data-sync-for-magento-and-woocommerce') : undefined}
                        onClick={() =>
                            !exporting && product.status === 'imported' && onUpdate
                                ? onUpdate(product)
                                : onPrepareImport(exporting ? product : product.sku)
                        }
                    >
                        {exporting
                            ? __(
                                'Edit listing',
                                'webkul-data-sync-for-magento-and-woocommerce'
                            )
                            : product.status === 'imported' && onUpdate
                                ? updatingId === product.id
                                    ? __('Updating…', 'webkul-data-sync-for-magento-and-woocommerce')
                                    : __('Update', 'webkul-data-sync-for-magento-and-woocommerce')
                                : __(
                                    'Import again',
                                    'webkul-data-sync-for-magento-and-woocommerce'
                                )}
                    </Button>
                    {exporting && onExport && (
                        <Button
                            variant="secondary"
                            size="compact"
                            disabled={disabled || product.sync_allowed === false}
                            isBusy={updatingId === product.id}
                            onClick={() => onExport(product)}
                        >
                            {updatingId === product.id ? __('Queuing…', 'webkul-data-sync-for-magento-and-woocommerce') : product.status === 'exported' ? __('Update', 'webkul-data-sync-for-magento-and-woocommerce') : __('Export', 'webkul-data-sync-for-magento-and-woocommerce')}
                        </Button>
                    )}
                </>
            ),
        },
    ];
    return (
        <div className="wkmc-imported-products">
            <DeletionQueue entity="products" active={active} onChanged={() => setReload((value) => value + 1)}>
            <section className="wkmc-list-card" aria-label={title}>
                <header className="wkmc-list-card__header">
                    <div>
                        <h2 className="wkmc-list-card__title">{title}</h2>
                        {data && !exporting && (
                            <p className="wkmc-list-card__subtitle">
                                {sprintf(
									/* translators: 1: confirmed imports, 2: historical links without recorded direction. */ __(
                                    '%1$d imported',
                                    'webkul-data-sync-for-magento-and-woocommerce'
                                ),
                                    data.stats.imported,
                                    data.stats.unknown
                                )}
                            </p>
                        )}
                    </div>
                </header>
                <div className="wkmc-list-card__body">
                    {!productActions.some((entry) => entry.handlesDeletion) && (
                        <ProductDeleteMenu deleteAction={deleteAction} count={selectedRows.length} />
                    )}
                    {productActions.map((entry) => {
                        const Actions = entry.component;
                        return (
                            <Actions
                                key={entry.name}
                                direction={exporting ? 'export' : 'import'}
                                selected={selectedRows}
                                deleteAction={entry.handlesDeletion ? deleteAction : undefined}
                                disabled={disabled || loading}
                                onQueued={onQueued}
                                onBusyChange={setBulkBusy}
                                onChanged={() => { setSelected([]); setReload((value) => value + 1); }}
                            />
                        );
                    })}

                    <form
                        className="wkmc-list-toolbar"
                        onSubmit={searchProducts}
                    >
                        <TextControl
                            __nextHasNoMarginBottom
                            __next40pxDefaultSize
                            hideLabelFromVision
                            label={__(
                                'Search products',
                                'webkul-data-sync-for-magento-and-woocommerce'
                            )}
                            placeholder={__(
                                'Search products…',
                                'webkul-data-sync-for-magento-and-woocommerce'
                            )}
                            value={search}
                            onChange={setSearch}
                        />
                        {exporting && (
                            <SelectControl
                                __nextHasNoMarginBottom
                                __next40pxDefaultSize
                                hideLabelFromVision
                                label={__(
                                    'Export status',
                                    'webkul-data-sync-for-magento-and-woocommerce'
                                )}
                                value={status}
                                onChange={(value) => {
                                    setPage(1);
                                    setStatus(value);
                                }}
                                options={[
                                    {
                                        value: '',
                                        label: __(
                                            'All products',
                                            'webkul-data-sync-for-magento-and-woocommerce'
                                        ),
                                    },
                                    ...Object.entries(statusLabels).map(
                                        ([value, label]) => ({ value, label })
                                    ),
                                ]}
                            />
                        )}
                        <Button variant="secondary" type="submit">
                            {__(
                                'Search',
                                'webkul-data-sync-for-magento-and-woocommerce'
                            )}
                        </Button>
                    </form>
                    {error && (
                        <Notice status="error" isDismissible={false}>
                            {error}{' '}
                            <Button
                                variant="link"
                                onClick={() =>
                                    setReload((value) => value + 1)
                                }
                            >
                                {__(
                                    'Retry',
                                    'webkul-data-sync-for-magento-and-woocommerce'
                                )}
                            </Button>
                        </Notice>
                    )}
                    {!exporting && onUpdate && (
                        <p className="wkmc-list-muted">
                            {__('Updates use saved import fields and match Magento publication status.', 'webkul-data-sync-for-magento-and-woocommerce')}
                        </p>
                    )}
                    {exporting && onExport && <p className="wkmc-list-muted">{__('Updates use saved export fields and match WooCommerce publication status.', 'webkul-data-sync-for-magento-and-woocommerce')}</p>}
                    {exporting ? exportNotice : importNotice}
                    {loading ? (
                        <div className="wkmc-list-loading-state" role="status">
                            <Spinner />
                            {__(
                                'Loading products…',
                                'webkul-data-sync-for-magento-and-woocommerce'
                            )}
                        </div>
                    ) : (
                        data && (
                            <DataTable
                                id={tableId}
                                screenOptionsActive={active}
                                prefs={prefs}
                                columns={
                                    exporting
                                        ? columns.filter(
                                            (column) =>
                                                ![
                                                    'magento_id',
                                                    'imported_at',
                                                ].includes(column.id)
                                        )
                                        : columns
                                }
                                rows={data.items}
                                total={data.total}
                                page={page}
                                onPageChange={setPage}
                                empty={
                                    <div className="wkmc-list-empty">
                                        <h3>
                                            {__(
                                                'No products found',
                                                'webkul-data-sync-for-magento-and-woocommerce'
                                            )}
                                        </h3>
                                    </div>
                                }
                            />
                        )
                    )}
                </div>
            </section>
            </DeletionQueue>
        </div>
    );
}
