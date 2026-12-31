/** Latest retained import and export records for the dashboard. */
import { __ } from '@wordpress/i18n';
import { Button, Card, CardHeader, CardBody } from '@wordpress/components';
import { LogStatus } from './log-ui';

export default function RecentActivity( { entries = [] } ) {
	return (
		<Card className="wkmc-card wkmc-recent-activity">
			<CardHeader>
				<h2>
					{ __(
						'Recent activity',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</h2>
				<Button
					variant="secondary"
					href={ `${ window.wkmcAdmin.dashboardUrl }&tab=logs` }
				>
					{ __(
						'All logs',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button>
			</CardHeader>
			<CardBody>
				{ entries.length ? (
					<ul className="wkmc-recent-list">
						{ entries.map( ( entry ) => (
							<li key={ entry.id }>
								<LogStatus status={ entry.status } />
								<div className="wkmc-recent-list__content">
									<div className="wkmc-recent-list__summary">
										<strong>{ entry.direction === 'import' ? __( 'Import', 'webkul-data-sync-for-magento-and-woocommerce' ) : __( 'Export', 'webkul-data-sync-for-magento-and-woocommerce' ) }</strong>
										{ entry.sku && <span className="wkmc-recent-list__sku"><span className="wkmc-recent-list__label">{ __( 'SKU', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span> { entry.sku }</span> }
									</div>
									<p className="wkmc-recent-list__message">{ entry.message }</p>
									{ entry.error_code && <div className="wkmc-recent-list__error"><span>{ __( 'Error code:', 'webkul-data-sync-for-magento-and-woocommerce' ) }</span> <code>{ entry.error_code }</code></div> }
								</div>
								<time className="wkmc-recent-list__time" title={ entry.created_at }>
									{ entry.display_time }
								</time>
							</li>
						) ) }
					</ul>
				) : (
					<p>
						{ __(
							'No activity yet. Entries appear after products are imported or exported.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
			</CardBody>
		</Card>
	);
}
