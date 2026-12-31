/** Current-store dashboard with recorded manual sync activity. */
import { __ } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
} from '@wordpress/components';
import AccountsCard from '../../components/accounts-card';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import DashboardActivity from '../../components/dashboard-activity';
import RecentActivity from '../../components/recent-activity';
import { useConnection } from '../../components/connection-context';

function Stat( { label, value, hint, tone = '' } ) {
	return (
		<div className={ `wkmc-stat ${ tone ? `is-${ tone }` : '' }` }>
			<span className="wkmc-stat__label">{ label }</span>
			<strong className="wkmc-stat__value">{ value }</strong>
			{ hint && <span className="wkmc-stat__hint">{ hint }</span> }
		</div>
	);
}

export default function Dashboard() {
	const { connection } = useConnection();
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ refresh, setRefresh ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		setData( null );
		apiFetch( {
			url: `${ window.wkmcAdmin.restUrl }dashboard`,
			headers: { 'X-WP-Nonce': window.wkmcAdmin.nonce },
		} )
			.then( ( result ) => {
				if ( active ) {
					setData( result );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setError(
						failure.message ||
							__(
								'Could not load dashboard activity.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
					);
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
	}, [ connection?.revision, refresh ] );

	return (
		<>
			{ loading && (
				<p role="status">
					<Spinner />
					{ __(
						'Loading activity…',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</p>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ data && (
				<div className="wkmc-stats">
					<Stat
						label={ __(
							'Connected accounts',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={ `${ data.accounts.connected } / ${ data.accounts.total }` }
						tone={ data.accounts.connected ? 'good' : 'warn' }
					/>
					<Stat
						label={ __(
							'Imports (7 days)',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={ data.totals.import }
					/>
					<Stat
						label={ __(
							'Exports (7 days)',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={ data.totals.export }
					/>
					<Stat
						label={ __(
							'Synced (7 days)',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={ data.totals.success }
						tone="good"
					/>
					<Stat
						label={ __(
							'Errors (7 days)',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						value={ data.totals.error }
						tone={ data.totals.error ? 'bad' : '' }
					/>
				</div>
			) }
			<div className="wkmc-card-grid">
				<div>
					<DashboardActivity
						daily={ data?.daily || [] }
						timezone={ data?.timezone }
						loading={ loading }
						error={ error }
						onRefresh={ () => setRefresh( ( value ) => value + 1 ) }
					/>
					{ data && <RecentActivity entries={ data.recent } /> }
				</div>
				<div className="wkmc-dashboard-sidebar">
					<AccountsCard />
					<Card className="wkmc-card wkmc-quick-actions">
						<CardHeader>
							<h2>
								{ __(
									'Quick actions',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</h2>
						</CardHeader>
						<CardBody>
							<Button
								variant="secondary"
								href={ `${ window.wkmcAdmin.dashboardUrl }&tab=products` }
							>
								{ __(
									'Product sync',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
							<Button
								variant="secondary"
								href={ `${ window.wkmcAdmin.dashboardUrl }&tab=mapping` }
							>
								{ __(
									'Mapping',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
							<Button
								variant="secondary"
								href={ window.wkmcAdmin.wizardUrl }
							>
								{ __(
									'Setup wizard',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						</CardBody>
					</Card>
				</div>
			</div>
		</>
	);
}
