/** Guided Magento setup using the sibling Salesforce wizard layout. */
import domReady from '@wordpress/dom-ready';
import { createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	ConnectionProvider,
	useConnection,
} from '../components/connection-context';
import AccountForm from '../components/account-form';
import { ReactComponent as ConnectorLogo } from '../components/connector-logo.svg';
import './wizard.scss';

const steps = [
	{
		label: __( 'Welcome', 'webkul-data-sync-for-magento-and-woocommerce' ),
		title: __(
			"Let's connect your store",
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		text: __(
			'Connect your Magento store with WooCommerce using a securely saved integration.',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
	},
	{
		label: __( 'Account', 'webkul-data-sync-for-magento-and-woocommerce' ),
		title: __(
			'Add your Magento store',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		text: __(
			'Enter the public HTTPS root URL and the exact store-view code. Lite supports one store connection.',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
	},
	{
		label: __( 'Authorize', 'webkul-data-sync-for-magento-and-woocommerce' ),
		title: __(
			'Authorize your integration',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		text: __(
			'Enter your integration credentials, then save and verify access to your store view and product catalog.',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
	},
	{
		label: __( 'Done', 'webkul-data-sync-for-magento-and-woocommerce' ),
		title: __(
			'Your connection is ready',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
		text: __(
			'Your integration passed its store-view and catalog-read checks. Manage or disconnect it at any time.',
			'webkul-data-sync-for-magento-and-woocommerce'
		),
	},
];
const illustrations = [
	null,
	'M25 25a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm-13 17a13 13 0 0 1 26 0',
	'M15 22v-6a10 10 0 0 1 20 0v6M11 22h28v20H11zM25 30v5',
	'M25 6l5 11 12 1-9 8 3 12-11-6-11 6 3-12-9-8 12-1z',
];
function Wizard() {
	const { connection, loading, error, busy, reload } = useConnection();
	const [ step, setStep ] = useState( 0 );
	const [ actionsTarget, setActionsTarget ] = useState( null );
	const [ help, setHelp ] = useState( null );
	const initialized = useRef( false );
	const heading = useRef( null );
	useEffect( () => {
		if ( connection && ! initialized.current ) {
			initialized.current = true;
			if ( connection.status === 'connected' ) {
				setStep( 3 );
			} else if ( connection.id || connection.has_credentials ) {
				setStep( 2 );
			}
		}
	}, [ connection ] );
	useEffect( () => {
		heading.current?.focus();
	}, [ step, loading ] );
	return (
		<div className="wkmc-wizard">
			<header className="wkmc-wizard__header">
				<a
					className="wkmc-wizard__brand"
					href={ window.wkmcAdmin.dashboardUrl }
				>
					<ConnectorLogo className="wkmc-wizard__logo" />
					<span>
						{ __(
							'Webkul Data Sync for Magento and WooCommerce',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</span>
				</a>
				<ol
					className="wkmc-stepper"
					aria-label={ __(
						'Setup progress',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
					style={ { '--wkmc-progress': step / ( steps.length - 1 ) } }
				>
					{ steps.map( ( item, index ) => (
						<li
							key={ item.label }
							className={ [
								index < step && 'is-done',
								index === step && 'is-current',
							]
								.filter( Boolean )
								.join( ' ' ) }
							aria-current={ index === step ? 'step' : undefined }
						>
							<span
								className="wkmc-stepper__dot"
								aria-hidden="true"
							>
								{ index < step ? '✓' : index + 1 }
							</span>
							<span className="wkmc-stepper__label">
								{ item.label }
							</span>
						</li>
					) ) }
				</ol>
				<Button
					variant="tertiary"
					href={ window.wkmcAdmin.dashboardUrl }
					disabled={ busy }
				>
					{ __( 'Exit', 'webkul-data-sync-for-magento-and-woocommerce' ) }
				</Button>
			</header>
			<main className="wkmc-wizard__stage">
				{ loading && (
					<p role="status">
						<Spinner />
						{ __(
							'Loading your connection…',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</p>
				) }
				{ ! loading && ! connection && (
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
				{ ! loading && connection && (
					<div className="wkmc-wizard__card">
						<aside className="wkmc-wizard__left">
							<div
								className="wkmc-wizard__art"
								aria-hidden="true"
							>
								{ step === 0 ? (
									<ConnectorLogo width="76" />
								) : (
									<svg
										viewBox="0 0 50 50"
										width="64"
										height="64"
										fill="none"
										stroke="currentColor"
										strokeWidth="2.2"
										strokeLinecap="round"
										strokeLinejoin="round"
									>
										<path d={ illustrations[ step ] } />
									</svg>
								) }
							</div>
							<h2>
								{ step === 0
									? __(
											'Webkul Data Sync for Magento and WooCommerce',
											'webkul-data-sync-for-magento-and-woocommerce'
										)
									: steps[ step ].label }
							</h2>
							<hr />
							<p>{ steps[ step ].text }</p>
							<div className="wkmc-wizard__links">
								<Button
									variant="link"
									onClick={ () => setHelp( 'guide' ) }
								>
									{ __(
										'User guide',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
								<span>·</span>
								<Button
									variant="link"
									onClick={ () => setHelp( 'support' ) }
								>
									{ __(
										'Get support',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</div>
							<svg
								className="wkmc-wizard__wave"
								viewBox="0 0 400 120"
								preserveAspectRatio="none"
								aria-hidden="true"
							>
								<path
									d="M0 60 C 100 20, 200 100, 400 50 L400 120 L0 120 Z"
									fill="#ffe5d3"
								/>
								<path
									d="M0 85 C 120 50, 260 120, 400 80 L400 120 L0 120 Z"
									fill="#f9cfb2"
								/>
							</svg>
						</aside>
						<section
							className="wkmc-wizard__right"
							aria-label={ steps[ step ].label }
						>
							<div className="wkmc-wizard__body">
								<h1
									className="wkmc-wizard__title"
									ref={ heading }
									tabIndex={ -1 }
								>
									{ steps[ step ].title }
								</h1>
								{ step === 0 && (
									<>
										<p className="wkmc-wizard__sub">
											{ __(
												'You need Magento admin access. You can save a draft and add credentials later.',
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
										</p>
										<ul className="wkmc-wizard__features">
											<li>
												<strong>
													{ __(
														'Connect',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</strong>
												<span>
													{ __(
														'Add your Magento store URL and store-view code. Lite supports one store.',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</span>
											</li>
											<li>
												<strong>
													{ __(
														'Authorize & validate',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</strong>
												<span>
													{ __(
														'Add your integration credentials; we check the connection right away.',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</span>
											</li>
											<li>
												<strong>
													{ __(
														'Ready',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</strong>
												<span>
													{ __(
														'Review your connection summary and open the dashboard to configure synchronization.',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</span>
											</li>
										</ul>
									</>
								) }
								{ step === 1 && (
									<>
										<p className="wkmc-wizard__sub">
											{ steps[ 1 ].text }
										</p>
										<AccountForm
											key="store"
											stage="store"
											formId="wkmc-store-form"
											actionsTarget={ actionsTarget }
											onSaved={ () => setStep( 2 ) }
										/>
									</>
								) }
								{ step === 2 && (
									<>
										<p className="wkmc-wizard__sub">
											{ __(
												'In Magento Admin, open System → Extensions → Integrations. Add an integration with permission to read store views and catalog products, save it, and activate it. Copy all four credentials below.',
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
										</p>
										<AccountForm
											key="credentials"
											stage="credentials"
											formId="wkmc-credentials-form"
											verifyOnSave
											actionsTarget={ actionsTarget }
											onSaved={ () => setStep( 3 ) }
										/>
									</>
								) }
								{ step >= 3 && (
									<>
										<p className="wkmc-wizard__sub">
											{ steps[ step ].text }
										</p>
										{ error && (
											<Notice
												status="error"
												isDismissible={ false }
											>
												{ error }
											</Notice>
										) }
										<ul
											className={
												connection.status ===
												'connected'
													? 'wkmc-wizard__summary'
													: 'wkmc-wizard__features'
											}
										>
											<li className="wkmc-wizard__url">
												<strong>
													{ __(
														'Magento store:',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</strong>{ ' ' }
												{ connection.base_url }
											</li>
											<li>
												<strong>
													{ __(
														'Store view:',
														'webkul-data-sync-for-magento-and-woocommerce'
													) }
												</strong>{ ' ' }
												{ connection.store_code }
											</li>
										</ul>
										{ step === 3 && (
											<p>
												{ __(
													'Connection setup does not start an import. Review Settings and Mapping, then use the Products tab to import or export products.',
													'webkul-data-sync-for-magento-and-woocommerce'
												) }
											</p>
										) }
										{ busy && (
											<p role="status">
												<Spinner />
												{ __(
													'Checking connection…',
													'webkul-data-sync-for-magento-and-woocommerce'
												) }
											</p>
										) }
									</>
								) }
							</div>
							<footer className="wkmc-wizard__actions">
								{ step === 0 && (
									<>
										<Button
											variant="tertiary"
											href={
												window.wkmcAdmin.dashboardUrl
											}
										>
											{ __(
												'Skip setup',
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
										</Button>
										<Button
											variant="primary"
											onClick={ () => setStep( 1 ) }
										>
											{ __(
												"Let's go →",
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
										</Button>
									</>
								) }
								{ step > 0 && step < 3 && (
									<Button
										variant="tertiary"
										onClick={ () => setStep( step - 1 ) }
										disabled={ busy }
									>
										{ __(
											'Back',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
									</Button>
								) }
								{ ( step === 1 || step === 2 ) && (
									<div ref={ setActionsTarget } />
								) }
								{ step === 3 && (
									<Button
										variant="primary"
										href={ window.wkmcAdmin.dashboardUrl }
									>
										{ __(
											'Go to dashboard',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
									</Button>
								) }
							</footer>
						</section>
					</div>
				) }
			</main>
			{ help && (
				<Modal
					title={
						help === 'guide'
							? __(
									'User guide',
									'webkul-data-sync-for-magento-and-woocommerce'
								)
							: __(
									'Get support',
									'webkul-data-sync-for-magento-and-woocommerce'
								)
					}
					onRequestClose={ () => setHelp( null ) }
				>
					<p>
						{ help === 'guide'
							? __(
									'Start with your public HTTPS Magento URL and store-view code. Save these details, then create and activate an integration in Magento Admin under System → Extensions → Integrations. Enter all four credentials and verify your connection.',
									'webkul-data-sync-for-magento-and-woocommerce'
								)
							: __(
									'For connection issues, check your Magento integration permissions and store-view code with your store administrator. Never share integration secrets in a support request.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
					</p>
					<Button
						variant="secondary"
						onClick={ () => setHelp( null ) }
					>
						{ __(
							'Close',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
				</Modal>
			) }
		</div>
	);
}
domReady( () => {
	const root = document.getElementById( 'wkmc-wizard-root' );
	if ( root ) {
		createRoot( root ).render(
			<ConnectionProvider>
				<Wizard />
			</ConnectionProvider>
		);
	}
} );
