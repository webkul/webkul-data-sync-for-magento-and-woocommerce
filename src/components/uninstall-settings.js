/** Opt-in removal of site-local connector data when WordPress deletes the plugin. */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CheckboxControl,
	Notice,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default function UninstallSettings() {
	const { uninstall, restUrl, nonce } = window.wkmcAdmin;
	const [ removeData, setRemoveData ] = useState( uninstall.removeData );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setNotice( null );
		try {
			const saved = await apiFetch( {
				url: restUrl + 'settings/uninstall',
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: { removeData },
			} );
			uninstall.removeData = saved.removeData;
			setRemoveData( saved.removeData );
			setNotice( {
				status: 'success',
				message: __(
					'Uninstall preference saved.',
					'webkul-data-sync-for-magento-and-woocommerce'
				),
			} );
		} catch ( error ) {
			setNotice( { status: 'error', message: error.message } );
		} finally {
			setSaving( false );
		}
	}

	return (
		<Card className="wkmc-card">
			<CardBody>
				<h2>
					{ __(
						'Data on uninstall',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</h2>
				<p>
					{ __(
						'By default, WordPress keeps your connector data for reinstallation. Deactivating the plugin always keeps your data.',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</p>
				<form onSubmit={ save }>
					<CheckboxControl
						label={ __(
							'Permanently remove connector data from this site when I delete the plugin',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						help={ __(
							'This removes the Lite credentials, settings, links, sync blocks, logs and jobs, including shared history used by Pro. Store content, media files and separate Pro storage are kept. Reconnecting may create duplicates.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
						checked={ removeData }
						disabled={ saving }
						onChange={ ( checked ) => {
							setRemoveData( checked );
							setNotice( null );
						} }
					/>
					<Button
						variant="primary"
						type="submit"
						disabled={
							saving || removeData === uninstall.removeData
						}
						isBusy={ saving }
					>
						{ __(
							'Save changes',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
					{ notice && (
						<Notice
							status={ notice.status }
							isDismissible={ false }
							style={ { marginTop: '16px' } }
						>
							{ notice.message }
						</Notice>
					) }
				</form>
			</CardBody>
		</Card>
	);
}
