/** Single-store integration form; secrets are never read back from the server. */
import { createPortal, useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useConnection } from './connection-context';

const emptyCredentials = {
	consumer_key: '',
	consumer_secret: '',
	access_token: '',
	access_token_secret: '',
};
const fields = [
	[
		'consumer_key',
		__( 'Consumer key', 'webkul-data-sync-for-magento-and-woocommerce' ),
	],
	[
		'consumer_secret',
		__( 'Consumer secret', 'webkul-data-sync-for-magento-and-woocommerce' ),
	],
	[
		'access_token',
		__( 'Access token', 'webkul-data-sync-for-magento-and-woocommerce' ),
	],
	[
		'access_token_secret',
		__( 'Access token secret', 'webkul-data-sync-for-magento-and-woocommerce' ),
	],
];

export default function AccountForm( {
	stage = 'manage',
	onSaved,
	actionsTarget,
	formId,
	verifyOnSave = false,
} ) {
	const { connection, loading, busy, error, reload, mutate } =
		useConnection();
	const [ baseURL, setBaseURL ] = useState( '' );
	const [ storeCode, setStoreCode ] = useState( 'default' );
	const [ credentials, setCredentials ] = useState( emptyCredentials );
	const [ replacing, setReplacing ] = useState( false );
	const [ confirm, setConfirm ] = useState( false );
	const [ message, setMessage ] = useState( '' );

	useEffect( () => {
		if ( connection ) {
			setBaseURL( connection.base_url );
			setStoreCode( connection.store_code );
			setCredentials( emptyCredentials );
			setReplacing( false );
		}
	}, [ connection ] );

	if ( loading ) {
		return (
			<p role="status">
				<Spinner />
				{ __(
					'Loading connection…',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</p>
		);
	}
	if ( ! connection ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error }{ ' ' }
				<Button variant="secondary" onClick={ reload }>
					{ __(
						'Retry loading',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</Button>
			</Notice>
		);
	}

	const showSaved = connection.has_credentials && ! replacing;
	const hasInput = Object.values( credentials ).some( Boolean );
	const complete = Object.values( credentials ).every( Boolean );
	const dirty =
		hasInput ||
		baseURL !== connection.base_url ||
		storeCode !== connection.store_code;

	async function save( event ) {
		event.preventDefault();
		setMessage( '' );
		const data = {
			base_url: baseURL,
			store_code: storeCode,
			revision: connection.revision,
		};
		if ( hasInput && stage !== 'store' ) {
			data.credentials = credentials;
		}
		const success = await mutate( 'POST', data, '', { verify: verifyOnSave } );
		setCredentials( emptyCredentials );
		if ( success ) {
			onSaved?.();
			setMessage(
				verifyOnSave
					? __( 'Connection verified.', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'Saved. Test the saved connection to verify access.', 'webkul-data-sync-for-magento-and-woocommerce' )
			);
		}
	}

	async function test() {
		setMessage( '' );
		if (
			await mutate( 'POST', { revision: connection.revision }, '/test' )
		) {
			setMessage(
				__(
					'Connection verified for store-view and catalog reads. Synchronization permissions will be checked in later phases.',
					'webkul-data-sync-for-magento-and-woocommerce'
				)
			);
		}
	}

	async function disconnect() {
		setMessage( '' );
		setConfirm( false );
		if ( await mutate( 'DELETE', { revision: connection.revision } ) ) {
			setMessage(
				__(
					'Disconnected. Saved credentials were removed from WordPress.',
					'webkul-data-sync-for-magento-and-woocommerce'
				)
			);
		}
	}

	const actions = (
		<div className="wkmc-form-actions">
			<Button
				variant="primary"
				type="submit"
				form={ formId }
				disabled={
					busy ||
					! baseURL ||
					! storeCode ||
					( stage === 'credentials' &&
						! connection.has_credentials &&
						! complete ) ||
					( stage !== 'store' && hasInput && ! complete )
				}
			>
				{ verifyOnSave
					? __( 'Save & verify connection', 'webkul-data-sync-for-magento-and-woocommerce' )
					: stage === 'manage'
					? __(
							'Save connection',
							'webkul-data-sync-for-magento-and-woocommerce'
						)
					: __(
							'Save and continue',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
			</Button>
			{ stage === 'manage' && (
				<>
					<Button
						variant="secondary"
						onClick={ test }
						disabled={
							busy || dirty || ! connection.has_credentials
						}
					>
						{ __(
							'Test connection',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
					{ connection.id && (
						<Button
							variant="tertiary"
							isDestructive
							onClick={ () => setConfirm( true ) }
							disabled={ busy }
						>
							{ __(
								'Disconnect',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					) }
				</>
			) }
		</div>
	);

	return (
		<Card className="wkmc-card">
			<CardBody>
				{ stage === 'manage' && (
					<>
						<div className="wkmc-connection-heading">
							<h2>
								{ __(
									'Magento store connection',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</h2>
							<p
								className={ `wkmc-status ${ connection.status === 'connected' ? 'is-connected' : 'is-disconnected' }` }
								role="status"
							>
								{ connection.status === 'connected'
									? __(
											'Connected',
											'webkul-data-sync-for-magento-and-woocommerce'
										)
									: __(
											'Not Connected',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
							</p>
						</div>
						{ connection.verified_at && (
							<p>
								{ __(
									'Last successful test (UTC):',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }{ ' ' }
								{ connection.verified_at }
							</p>
						) }
					</>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ message && (
					<Notice status="success" isDismissible={ false }>
						{ message }
					</Notice>
				) }
				<form
					id={ formId }
					onSubmit={ save }
					className="wkmc-connection-form"
					aria-busy={ busy }
				>
					<fieldset disabled={ busy }>
						<legend className="screen-reader-text">
							{ __(
								'Connection details',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</legend>
						{ stage !== 'credentials' && (
							<>
								<TextControl
									label={ __(
										'Magento root URL',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									type="url"
									value={ baseURL }
									onChange={ setBaseURL }
									readOnly={
										stage === 'store' &&
										Boolean( connection.id )
									}
									required
									maxLength={ 2048 }
									help={ __(
										'Public HTTPS store URL, without /rest. Example: https://store.example.com',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								/>
								<TextControl
									label={ __(
										'Store-view code',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
									value={ storeCode }
									onChange={ setStoreCode }
									readOnly={
										stage === 'store' &&
										Boolean( connection.id )
									}
									required
									maxLength={ 32 }
									help={ __(
										'Use the exact store-view code, such as default. Disconnect before changing stores.',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								/>
							</>
						) }
						{ stage === 'store' && connection.id && (
							<p>
								{ __(
									'To change saved store details, open Manage and disconnect the current store first.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }{ ' ' }
								<Button
									variant="link"
									href={ window.wkmcAdmin.manageUrl }
								>
									{ __(
										'Manage saved store',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</p>
						) }
						{ stage !== 'store' && (
							<>
								<p>
									{ connection.has_credentials
										? __(
												'Saved credentials are shown with their prefix and the remaining characters hidden. Choose Replace credentials to enter new values.',
												'webkul-data-sync-for-magento-and-woocommerce'
											)
										: __(
												'All four credentials are required to connect to Magento. You can save store details as a draft and add credentials later.',
												'webkul-data-sync-for-magento-and-woocommerce'
											) }
								</p>
								{ fields.map( ( [ key, label ] ) => (
									<TextControl
										key={ key }
										label={ label }
										type={ showSaved ? 'text' : 'password' }
										readOnly={ showSaved }
										aria-required="true"
										required={ hasInput || ( stage === 'credentials' && ! connection.has_credentials ) }
										autoComplete="new-password"
										value={ showSaved ? ( connection.masked_credentials?.[ key ] || '************************' ) : credentials[ key ] }
										maxLength={ 512 }
										onChange={ ( value ) =>
											setCredentials( ( previous ) => ( {
												...previous,
												[ key ]: value,
											} ) )
										}
									/>
								) ) }
								{ connection.has_credentials && (
									<Button variant="secondary" onClick={ () => {
										setReplacing( ! replacing );
										setCredentials( emptyCredentials );
									} }>
										{ replacing
											? __( 'Cancel replacement', 'webkul-data-sync-for-magento-and-woocommerce' )
											: __( 'Replace credentials', 'webkul-data-sync-for-magento-and-woocommerce' ) }
									</Button>
								) }
								{ hasInput && ! complete && (
									<p role="status">
										{ __(
											'Enter all four integration credentials to save a replacement.',
											'webkul-data-sync-for-magento-and-woocommerce'
										) }
									</p>
								) }
							</>
						) }
						{ actionsTarget
							? createPortal( actions, actionsTarget )
							: actions }
						{ dirty && connection.has_credentials && ! verifyOnSave && (
							<p>
								{ __(
									'Save your changes before testing.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</p>
						) }
						{ busy && (
							<p role="status">
								<Spinner />
								{ __(
									'Processing connection request…',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</p>
						) }
					</fieldset>
				</form>
				{ confirm && (
					<Modal
						title={ __(
							'Disconnect this store?',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						onRequestClose={ () => setConfirm( false ) }
					>
						<p>
							{ __(
								'This removes the saved credentials and current field mapping from WordPress. Imported products, pages and historical records stay intact. To revoke remote access, disable the integration in Magento as well.',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</p>
						<div className="wkmc-form-actions">
							<Button
								variant="secondary"
								onClick={ () => setConfirm( false ) }
							>
								{ __(
									'Cancel',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
							<Button
								variant="primary"
								isDestructive
								onClick={ disconnect }
							>
								{ __(
									'Confirm disconnect',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							</Button>
						</div>
					</Modal>
				) }
			</CardBody>
		</Card>
	);
}
