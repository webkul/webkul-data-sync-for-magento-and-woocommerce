/** Adapted from Webkul Salesforce Connector (GPL-2.0-or-later). */
/**
 * DataTable: a list table with WordPress-style pagination and "Screen Options"
 * (column visibility + items per page), stored locally per site/user.
 *
 * Exposed as `wkmc-list.components.DataTable` so extensions get the same table UI.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	createPortal,
	useEffect,
	useMemo,
	useRef,
	useState,
	useCallback,
} from '@wordpress/element';
import { Button, CheckboxControl } from '@wordpress/components';

const DEFAULT_PER_PAGE = 20;

const preferenceKey = () =>
	window.wkmcAdmin.tablePrefsKey || 'wkmc-table-preview';
const store = () => {
	const data = window.wkmcAdmin;
	if ( ! data.screenOptions ) {
		try {
			data.screenOptions = JSON.parse(
				window.localStorage.getItem( preferenceKey() ) || '{}'
			);
		} catch {
			data.screenOptions = {};
		}
		if ( ! data.screenOptions || typeof data.screenOptions !== 'object' ) {
			data.screenOptions = {};
		}
	}
	return data.screenOptions;
};

export const maxPerPage = () =>
	parseInt( ( window.wkmcAdmin || {} ).maxPerPage, 10 ) || 100;

const clampPerPage = ( n ) =>
	Math.min( maxPerPage(), Math.max( 1, parseInt( n, 10 ) || 1 ) );

// Extensions need the saved size before requesting the first page.
export function getTablePerPage( id, fallback = DEFAULT_PER_PAGE ) {
	return clampPerPage( store()[ id ]?.per_page || fallback );
}

/**
 * Per-user preferences for one table.
 *
 * `hidden` is null until the user saves something, so a table can apply its
 * `defaultHidden` columns. Column changes are debounced. Apply saves page size immediately.
 *
 * @param {string} id                Table id (lowercase, a-z0-9_-).
 * @param {Object} [options]         Options.
 * @param {number} [options.perPage] Default items per page.
 * @return {{hidden: (string[]|null), perPage: number, setHidden: Function, setPerPage: Function}} Prefs.
 */
export function useTablePrefs( id, { perPage: defaultPerPage } = {} ) {
	const saved = store()[ id ];
	const [ prefs, setPrefs ] = useState( () => ( {
		hidden: Array.isArray( saved?.hidden )
			? saved.hidden.filter( ( value ) => typeof value === 'string' )
			: null,
		perPage: getTablePerPage( id, defaultPerPage ),
	} ) );
	const timer = useRef();

	const persist = useCallback(
		( next, immediate ) => {
			store()[ id ] = {
				hidden: next.hidden,
				per_page: next.perPage,
			};
			window.clearTimeout( timer.current );
			const save = () => {
				try {
					window.localStorage.setItem(
						preferenceKey(),
						JSON.stringify( store() )
					);
				} catch {
					/* Preferences remain available in memory. */
				}
			};
			if ( immediate ) {
				save();
			} else {
				timer.current = window.setTimeout( save, 400 );
			}
		},
		[ id ]
	);

	useEffect( () => () => window.clearTimeout( timer.current ), [] );

	const latest = useRef( prefs );
	latest.current = prefs;

	const update = ( patch ) => {
		const next = { ...latest.current, ...patch };
		latest.current = next;
		setPrefs( next );
		persist( next, patch.perPage !== undefined );
	};

	return {
		hidden: prefs.hidden,
		perPage: prefs.perPage,
		setHidden: ( hidden ) => update( { hidden } ),
		setPerPage: ( n ) => update( { perPage: clampPerPage( n ) } ),
	};
}

/**
 * WordPress-style pagination: « ‹ [page] of N › ».
 *
 * @param {Object}   props
 * @param {number}   props.page     Current page (1-based).
 * @param {number}   props.pages    Total pages.
 * @param {Function} props.onChange Called with the new page.
 */
export function Pagination( { page, pages, onChange, disabled: busy = false } ) {
	const [ draft, setDraft ] = useState( String( page ) );
	useEffect( () => setDraft( String( page ) ), [ page ] );

	const go = ( n ) => {
		if ( busy ) return;
		const target = Math.min( pages, Math.max( 1, parseInt( n, 10 ) || 1 ) );
		setDraft( String( target ) );
		if ( target !== page ) {
			onChange( target );
		}
	};

	const nav = ( label, symbol, target, disabled ) => (
		<Button
			className="wkmc-list-pager__btn"
			variant="secondary"
			size="compact"
			label={ label }
			showTooltip={ false }
			disabled={ disabled || busy }
			accessibleWhenDisabled
			onClick={ () => go( target ) }
		>
			<span aria-hidden="true">{ symbol }</span>
		</Button>
	);

	return (
		<span className="wkmc-list-pager">
			{ nav(
				__( 'First page', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'«',
				1,
				page <= 1
			) }
			{ nav(
				__(
					'Previous page',
					'webkul-data-sync-for-magento-and-woocommerce'
				),
				'‹',
				page - 1,
				page <= 1
			) }
			<span className="wkmc-list-pager__current">
				<input
					type="text"
					inputMode="numeric"
					className="wkmc-list-pager__input"
					disabled={ busy }
					aria-label={ __(
						'Current page',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
					value={ draft }
					size={ Math.max( 1, String( pages ).length ) }
					onChange={ ( e ) =>
						setDraft( e.target.value.replace( /[^0-9]/g, '' ) )
					}
					onKeyDown={ ( e ) => e.key === 'Enter' && go( draft ) }
					onBlur={ () => go( draft ) }
				/>
				<span className="wkmc-list-pager__total">
					{ sprintf(
						/* translators: %s: total number of pages. */
						__(
							'of %s',
							'webkul-data-sync-for-magento-and-woocommerce'
						),
						pages
					) }
				</span>
			</span>
			{ nav(
				__( 'Next page', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'›',
				page + 1,
				page >= pages
			) }
			{ nav(
				__( 'Last page', 'webkul-data-sync-for-magento-and-woocommerce' ),
				'»',
				pages,
				page >= pages
			) }
		</span>
	);
}

/**
 * Screen Options panel: column checkboxes + items per page.
 *
 * @param {Object}   props
 * @param {Array}    props.columns   Hideable columns ({id, label}).
 * @param {string[]} props.hidden    Hidden column ids.
 * @param {Function} props.onToggle  Called with (id, visible).
 * @param {number}   props.perPage   Items per page.
 * @param {Function} props.onPerPage Called with the new value.
 * @param {string}   props.id        DOM id.
 * @param {boolean}  props.paginated Show the items-per-page field.
 */
function ScreenOptionsPanel( {
	columns,
	hidden,
	onToggle,
	perPage,
	onPerPage,
	id,
	paginated,
	disabled = false,
} ) {
	const [ draft, setDraft ] = useState( String( perPage ) );
	useEffect( () => setDraft( String( perPage ) ), [ perPage ] );
	const max = maxPerPage();

	const apply = ( e ) => {
		e.preventDefault();
		onPerPage( draft );
	};

	return (
		<div className="wkmc-list-screen-options" id={ id }>
			{ columns.length > 0 && (
				<fieldset className="wkmc-list-screen-options__group">
					<legend>
						{ __(
							'Columns',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</legend>
					<div className="wkmc-list-screen-options__columns">
						{ columns.map( ( col ) => (
							<CheckboxControl
								key={ col.id }
								__nextHasNoMarginBottom
								label={ col.optionLabel || col.label }
								checked={ ! hidden.includes( col.id ) }
								onChange={ ( on ) => onToggle( col.id, on ) }
							/>
						) ) }
					</div>
				</fieldset>
			) }
			{ paginated && (
				<form
					className="wkmc-list-screen-options__group"
					onSubmit={ apply }
				>
					<fieldset disabled={ disabled }>
						<legend>
							{ __(
								'Pagination',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</legend>
						<div className="wkmc-list-screen-options__perpage">
							<label htmlFor={ `${ id }-per-page` }>
								{ __(
									'Number of items per page:',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</label>
							<input
								id={ `${ id }-per-page` }
								type="number"
								min="1"
								max={ max }
								step="1"
								value={ draft }
								onChange={ ( e ) => setDraft( e.target.value ) }
							/>
							<Button
								variant="primary"
								size="compact"
								type="submit"
							>
								{ __(
									'Apply',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						</div>
						<p className="wkmc-list-screen-options__hint">
							{ sprintf(
								/* translators: %d: maximum items per page. */
								__(
									'Up to %d.',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								max
							) }
						</p>
					</fieldset>
				</form>
			) }
		</div>
	);
}

/**
 * Screen Options in core's own panel (WordPress markup and classes), used on the dashboard
 * app where core renders the "Screen Options" tab.
 *
 * @param {Object}   props
 * @param {Array}    props.columns   Hideable columns ({id, label}).
 * @param {string[]} props.hidden    Hidden column ids.
 * @param {Function} props.onToggle  Called with (id, visible).
 * @param {number}   props.perPage   Items per page.
 * @param {Function} props.onPerPage Called with the new value.
 * @param {string}   props.id        DOM id prefix.
 * @param {boolean}  props.paginated Show the items-per-page field.
 */
function CoreScreenOptions( {
	columns,
	hidden,
	onToggle,
	perPage,
	onPerPage,
	id,
	paginated,
	disabled = false,
} ) {
	const [ draft, setDraft ] = useState( String( perPage ) );
	useEffect( () => setDraft( String( perPage ) ), [ perPage ] );
	const apply = () => onPerPage( draft );

	return (
		<>
			{ columns.length > 0 && (
				<fieldset className="metabox-prefs">
					<legend>
						{ __(
							'Columns',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</legend>
					{ columns.map( ( col ) => (
						<label
							key={ col.id }
							htmlFor={ `${ id }-col-${ col.id }` }
						>
							<input
								id={ `${ id }-col-${ col.id }` }
								type="checkbox"
								checked={ ! hidden.includes( col.id ) }
								onChange={ ( e ) =>
									onToggle( col.id, e.target.checked )
								}
							/>
							{ col.optionLabel || col.label }
						</label>
					) ) }
				</fieldset>
			) }
			{ paginated && (
				<>
					<fieldset className="screen-options" disabled={ disabled }>
						<legend>
							{ __(
								'Pagination',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</legend>
						<label htmlFor={ `${ id }-per-page` }>
							{ __(
								'Number of items per page:',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</label>
						<input
							id={ `${ id }-per-page` }
							type="number"
							step="1"
							min="1"
							max={ maxPerPage() }
							maxLength="3"
							className="screen-per-page"
							value={ draft }
							onChange={ ( e ) => setDraft( e.target.value ) }
							onKeyDown={ ( e ) => {
								// Enter would submit core's #adv-settings form and reload the page.
								if ( e.key === 'Enter' ) {
									e.preventDefault();
									apply();
								}
							} }
						/>
					</fieldset>
					<p className="submit">
						<input
							type="button"
							disabled={ disabled }
							className="button button-primary"
							value={ __(
								'Apply',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
							onClick={ apply }
						/>
					</p>
				</>
			) }
		</>
	);
}

/**
 * Close core's Screen Options panel if it is open (e.g. when its table goes away).
 */
function closeCoreScreenOptions() {
	const link = document.getElementById( 'show-settings-link' );
	if ( link && link.getAttribute( 'aria-expanded' ) === 'true' ) {
		link.click();
	}
}

/**
 * Mount each table's options in core's shared panel. The tab is hidden when no
 * tables remain mounted.
 *
 * @param {string} id Table id.
 * @return {Element|null} Container, or null when unavailable.
 */
function useCoreScreenOptions( id, active ) {
	const [ slot, setSlot ] = useState( null );
	useEffect( () => {
		const el = document.getElementById( 'wkmc-list-screen-settings' );
		if ( ! el || ! active ) {
			return undefined;
		}
		const section = document.createElement( 'div' );
		section.dataset.table = id;
		el.appendChild( section );
		document.body.classList.add( 'wkmc-list-has-screen-options' );
		setSlot( section );
		return () => {
			section.remove();
			if ( ! el.children.length ) {
				closeCoreScreenOptions();
				document.body.classList.remove(
					'wkmc-list-has-screen-options'
				);
			}
		};
	}, [ id, active ] );
	return active ? slot : null;
}

// For extension lists that render their own rows and use server pagination.
export function PageSizeOptions( { id, onApply, disabled } ) {
	const prefs = useTablePrefs( id );
	const slot = useCoreScreenOptions( id, true );
	const props = {
		id: `wkmc-list-screen-options-${ id }`,
		columns: [],
		paginated: true,
		disabled,
		perPage: prefs.perPage,
		onPerPage: ( value ) => {
			if ( disabled ) return;
			prefs.setPerPage( value );
			onApply();
		},
	};
	if ( slot ) return createPortal( <CoreScreenOptions { ...props } />, slot );
	return (
		<details>
			<summary>{ __( 'Screen Options', 'webkul-data-sync-for-magento-and-woocommerce' ) }</summary>
			<ScreenOptionsPanel { ...props } />
		</details>
	);
}

/**
 * List table with Screen Options and pagination.
 *
 * Column shape: { id, label, render(row, index), hideable = true, defaultHidden,
 * header (custom header node), optionLabel, className }.
 *
 * Server pagination: pass `total`, `page` and `onPageChange`, and fetch
 * `prefs.perPage` rows per page. Without `onPageChange` the table paginates
 * `rows` itself.
 *
 * @param {Object}   props
 * @param {string}   props.id             Table id used to save preferences.
 * @param {Array}    props.columns        Column definitions.
 * @param {Array}    props.rows           Rows (current page in server mode).
 * @param {string}   [props.rowKey]       Row key property.
 * @param {Object}   [props.prefs]        Result of useTablePrefs( id ) when the parent fetches pages.
 * @param {number}   [props.total]        Total rows (server mode).
 * @param {number}   [props.page]         Current page (server mode).
 * @param {Function} [props.onPageChange] Page change handler (server mode).
 * @param {Function} [props.rowClassName] Row class callback.
 * @param {boolean}  [props.paginate]     Set false to hide pagination (still has column options).
 * @param {*}        [props.empty]        Node rendered when there are no rows.
 */
export function DataTable( {
	id,
	screenOptionsActive = true,
	columns,
	rows,
	rowKey = 'id',
	prefs: externalPrefs,
	total: serverTotal,
	page: serverPage,
	onPageChange,
	rowClassName,
	paginate = true,
	empty = null,
} ) {
	const ownPrefs = useTablePrefs( id );
	const prefs = externalPrefs || ownPrefs;
	const [ open, setOpen ] = useState( false );
	const [ localPage, setLocalPage ] = useState( 1 );
	const slot = useCoreScreenOptions( id, screenOptionsActive );
	const isServer = typeof onPageChange === 'function';
	const list = rows || [];

	const hidden = useMemo(
		() =>
			prefs.hidden === null
				? columns
						.filter( ( c ) => c.defaultHidden )
						.map( ( c ) => c.id )
				: prefs.hidden,
		[ prefs.hidden, columns ]
	);
	const hideable = columns.filter( ( c ) => c.hideable !== false );
	const visible = columns.filter(
		( c ) => c.hideable === false || ! hidden.includes( c.id )
	);

	const total = isServer ? serverTotal || 0 : list.length;
	const perPage = prefs.perPage;
	const pages = paginate ? Math.max( 1, Math.ceil( total / perPage ) ) : 1;
	const page = isServer ? serverPage || 1 : Math.min( localPage, pages );

	useEffect( () => {
		if ( ! isServer && localPage > pages ) {
			setLocalPage( pages );
		}
	}, [ isServer, localPage, pages ] );

	const pageRows =
		isServer || ! paginate
			? list
			: list.slice( ( page - 1 ) * perPage, page * perPage );

	const setPage = ( n ) =>
		isServer ? onPageChange( n ) : setLocalPage( n );

	const toggle = ( colId, on ) =>
		prefs.setHidden(
			on ? hidden.filter( ( h ) => h !== colId ) : [ ...hidden, colId ]
		);

	const changePerPage = ( n ) => {
		prefs.setPerPage( n );
		setPage( 1 );
	};

	const panelId = `wkmc-list-screen-options-${ id }`;
	const count = (
		<span className="wkmc-list-tablenav__count">
			{ sprintf(
				/* translators: %s: number of items. */
				_n(
					'%s item',
					'%s items',
					total,
					'webkul-data-sync-for-magento-and-woocommerce'
				),
				total.toLocaleString()
			) }
		</span>
	);
	const pager = paginate && pages > 1 && (
		<Pagination page={ page } pages={ pages } onChange={ setPage } />
	);

	const toggleButton = (
		<Button
			className="wkmc-list-screen-options-toggle"
			variant="tertiary"
			size="compact"
			aria-expanded={ open }
			aria-controls={ panelId }
			onClick={ () => setOpen( ! open ) }
		>
			{ __(
				'Screen Options',
				'webkul-data-sync-for-magento-and-woocommerce'
			) }
			<span
				className={ `wkmc-list-caret${ open ? ' is-open' : '' }` }
				aria-hidden="true"
			/>
		</Button>
	);
	const panelProps = {
		id: panelId,
		columns: hideable,
		hidden,
		onToggle: toggle,
		perPage,
		onPerPage: changePerPage,
		paginated: paginate,
	};
	const panel = open && <ScreenOptionsPanel { ...panelProps } />;
	// On the dashboard app, options live in core's Screen Options panel at the top of the
	// page, exactly like core list tables; elsewhere (no container) they stay above the table.
	const screenMeta =
		slot && createPortal( <CoreScreenOptions { ...panelProps } />, slot );

	if ( list.length === 0 && total === 0 ) {
		return (
			<div className="wkmc-list-datatable is-empty" data-table={ id }>
				{ screenMeta }
				{ empty }
			</div>
		);
	}

	return (
		<div className="wkmc-list-datatable" data-table={ id }>
			{ screenMeta }
			<div className="wkmc-list-tablenav is-top">
				{ ! slot && toggleButton }
				<div className="wkmc-list-tablenav__pages">
					{ count }
					{ pager }
				</div>
			</div>
			{ ! slot && panel }
			{ list.length === 0 ? (
				empty
			) : (
				<div className="wkmc-list-table-wrap">
					<table className="wkmc-list-table">
						<thead>
							<tr>
								{ visible.map( ( col ) => (
									<th
										key={ col.id }
										scope="col"
										className={ col.className }
									>
										{ col.header !== undefined
											? col.header
											: col.label }
									</th>
								) ) }
							</tr>
						</thead>
						<tbody>
							{ pageRows.map( ( row, i ) => (
								<tr
									key={ row[ rowKey ] ?? i }
									className={
										rowClassName
											? rowClassName( row )
											: undefined
									}
								>
									{ visible.map( ( col ) => (
										<td
											key={ col.id }
											className={ col.className }
											data-colname={
												typeof col.label === 'string'
													? col.label
													: undefined
											}
										>
											{ col.render
												? col.render( row, i )
												: ( row[ col.id ] ?? '—' ) }
										</td>
									) ) }
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ pager && list.length > 0 && (
				<div className="wkmc-list-tablenav is-bottom">
					<div className="wkmc-list-tablenav__pages">
						{ count }
						{ pager }
					</div>
				</div>
			) }
		</div>
	);
}
