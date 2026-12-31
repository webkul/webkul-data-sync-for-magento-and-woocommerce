/** Seven-day activity chart, following the Salesforce connector dashboard. */
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody, CardHeader } from '@wordpress/components';

export default function DashboardActivity( {
	daily,
	timezone,
	loading,
	onRefresh,
	error,
} ) {
	const max = Math.max(
		1,
		...daily.map( ( day ) => day.success + day.error )
	);
	return (
		<Card className="wkmc-card">
			<CardHeader className="wkmc-activity-header">
				<div>
					<h2>
						{ __(
							'Last 7 days',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</h2>
					<p title={ timezone }>
						{ __(
							'Sync attempts per day',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				</div>
				{ error && ( <Button
					variant="secondary"
					disabled={ loading }
					onClick={ onRefresh }
				>
					{ __(
						'Retry',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button> ) }
			</CardHeader>
			{ daily.length > 0 && (
				<CardBody>
					<div
						className="wkmc-activity"
						role="list"
						aria-label={ __(
							'Sync attempts per day',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					>
						{ daily.map( ( day ) => {
							const summary = sprintf(
								/* translators: 1: date, 2: synced count, 3: failed count. */
								__(
									'%1$s: %2$d synced, %3$d failed',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								day.date,
								day.success,
								day.error
							);
							return (
								<div
									key={ day.date }
									className="wkmc-activity__day"
									role="listitem"
									tabIndex={ 0 }
									aria-label={ summary }
									title={ summary }
								>
									<div
										className="wkmc-activity__bar"
										aria-hidden="true"
									>
										<span
											className="is-success"
											style={ {
												height: `${ ( day.success / max ) * 100 }%`,
											} }
										/>
										<span
											className="is-error"
											style={ {
												height: `${ ( day.error / max ) * 100 }%`,
											} }
										/>
									</div>
									<span
										className="wkmc-activity__label"
										aria-hidden="true"
									>
										{ day.label }
									</span>
								</div>
							);
						} ) }
					</div>
					<div className="wkmc-legend">
						<span className="is-success">
							{ __(
								'Synced',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</span>
						<span className="is-error">
							{ __(
								'Failed',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</span>
					</div>
				</CardBody>
			) }
		</Card>
	);
}
