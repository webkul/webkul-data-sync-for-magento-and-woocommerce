/** Single-store account card, following the Salesforce dashboard layout. */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useConnection } from './connection-context';
import { ReactComponent as ConnectorLogo } from './connector-logo.svg';

export default function AccountsCard() {
	const { connection, loading, error, reload } = useConnection();
	const connected = connection?.status === 'connected';
	return (
		<Card className="wkmc-card wkmc-accounts-card">
			<CardHeader>
				<h2>
					{ __(
						'Magento accounts',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</h2>
				<Button variant="secondary" href={ window.wkmcAdmin.manageUrl }>
					{ __(
						'Manage',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button>
			</CardHeader>
			<CardBody>
				{ loading && (
					<p role="status">
						<Spinner />
						{ __(
							'Loading account…',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
				{ ! loading && error && (
					<Notice status="error" isDismissible={ false }>
						{ error }{ ' ' }
						<Button variant="secondary" onClick={ reload }>
							{ __(
								'Retry loading',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					</Notice>
				) }
				{ ! loading && ! error && (
					<div className="wkmc-account-empty">
						<ConnectorLogo className="wkmc-account-logo" />
						<h3>
							{ connected
								? __(
										'Your Magento store',
										'webkul-data-sync-for-magento-and-woocommerce'
									)
								: __(
										'Connect your Magento store',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
						</h3>
						{ connection?.id && (
							<>
								<p className="wkmc-account-url">
									{ connection.base_url }
								</p>
								<p>{ connection.store_code }</p>
							</>
						) }
						<p
							className={ `wkmc-status ${ connected ? 'is-connected' : 'is-disconnected' }` }
						>
							{ connected
								? __(
										'Connected',
										'webkul-data-sync-for-magento-and-woocommerce'
									)
								: __(
										'Not Connected',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
						</p>
						{ ! connected && (
							<Button
								variant="primary"
								href={ window.wkmcAdmin.wizardUrl }
							>
								{ connection?.id
									? __(
											'Resume setup',
											'webkul-data-sync-for-magento-and-woocommerce'
										)
									: __(
											'Start setup',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
							</Button>
						) }
						{ connected && (
							<Button
								variant="primary"
								href={ window.wkmcAdmin.manageUrl }
							>
								{ __(
									'Manage connection',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						) }
					</div>
				) }
			</CardBody>
		</Card>
	);
}
