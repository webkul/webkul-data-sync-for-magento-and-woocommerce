/** Connector preferences and extension settings. */
import PerformanceSettings from '../../components/performance-settings';
import UninstallSettings from '../../components/uninstall-settings';
import { __ } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardHeader,
	CardBody,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
	TabPanel,
} from '@wordpress/components';
import {
	useExtensions,
	ExtensionScreen,
	SettingsExtensions,
} from '../extensions';
import SyncSettings from '../../components/sync-settings';
import { readTab, saveTab } from '../router';
import { logsRequest } from '../../components/log-ui';

function LogSettings() {
	const [ settings, setSettings ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ saved, setSaved ] = useState( false );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		setSettings( null );
		setSaved( false );
		logsRequest( 'logs/settings' )
			.then( ( data ) => {
				if ( active ) {
					setSettings( data );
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
	}, [ reload ] );
	const update = ( key, value ) => {
		setSettings( ( current ) => ( { ...current, [ key ]: value } ) );
		setSaved( false );
	};
	const save = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		setError( '' );
		setSaved( false );
		try {
			const data = await logsRequest( 'logs/settings', {
				method: 'POST',
				data: {
					...settings,
					retention_days: Number( settings.retention_days ),
				},
			} );
			setSettings( data );
			setSaved( true );
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setSaving( false );
		}
	};
	return (
		<Card className="wkmc-card wkmc-settings-panel">
			<CardHeader>
				<h2>
					{ __(
						'Logs & debugging',
						'webkul-data-sync-for-magento-and-woocommerce'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				{ loading && <Spinner /> }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }{ ' ' }
						<Button
							variant="link"
							disabled={ saving }
							onClick={ () => setReload( ( n ) => n + 1 ) }
						>
							{ __(
								'Retry',
								'webkul-data-sync-for-magento-and-woocommerce'
							) }
						</Button>
					</Notice>
				) }
				{ saved && (
					<Notice status="success" isDismissible={ false }>
						{ __(
							'Logging settings saved.',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Notice>
				) }
				{ settings && (
					<form onSubmit={ save } className="wkmc-log-settings">
						<fieldset disabled={ saving }>
							<TextControl
								type="number"
								min="0"
								max="3650"
								step="1"
								required
								value={ settings.retention_days }
								onChange={ ( value ) =>
									update( 'retention_days', value )
								}
								label={ __(
									'Keep logs for (days)',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								help={ __(
									'0 keeps logs forever.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							/>
							<ToggleControl
								checked={ settings.log_successful }
								onChange={ ( value ) =>
									update( 'log_successful', value )
								}
								label={ __(
									'Log successful syncs',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								help={ __(
									'Errors are always logged.',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							/>
							<ToggleControl
								checked={ settings.debug_mode }
								onChange={ ( value ) =>
									update( 'debug_mode', value )
								}
								label={ __(
									'Debug mode',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
								help={ __(
									'Also writes every sync to WooCommerce → Status → Logs (source "webkul-data-sync-for-magento-and-woocommerce").',
									'webkul-data-sync-for-magento-and-woocommerce'
								) }
							/>
							<div className="wkmc-settings-save-bar">
								<Button
									type="submit"
									variant="primary"
									disabled={ saving }
									isBusy={ saving }
								>
									{ __(
										'Save settings',
										'webkul-data-sync-for-magento-and-woocommerce'
									) }
								</Button>
							</div>
						</fieldset>
					</form>
				) }
			</CardBody>
		</Card>
	);
}

export default function Settings() {
	const { settingsTabs } = useExtensions();
	const tabs = [
		{
			name: 'import',
			title: __(
				'Import settings',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
		},
		{
			name: 'export',
			title: __(
				'Export settings',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
		},
		{
			name: 'logs',
			title: __(
				'Logs & debugging',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
		},
		{
			name: 'performance',
			title: __(
				'Performance',
				'webkul-data-sync-for-magento-and-woocommerce'
			),
			component: PerformanceSettings,
		},
		...settingsTabs,
	];
	if ( window.wkmcAdmin.uninstall ) {
		tabs.push( {
			name: 'uninstall',
			title: __( 'Uninstall', 'webkul-data-sync-for-magento-and-woocommerce' ),
			component: UninstallSettings,
		} );
	}
	return (
		<TabPanel
			className="wkmc-product-tabs"
			initialTabName={ readTab(
				'settings_tab',
				tabs.map( ( tab ) => tab.name ),
				'import'
			) }
			onSelect={ ( name ) => saveTab( 'settings_tab', name ) }
			tabs={ tabs }
		>
			{ ( tab ) =>
				tab.component ? (
					<ExtensionScreen extension={ tab } section={ tab.name } />
				) : (
					<>
						{ tab.name === 'logs' ? (
							<LogSettings />
						) : (
							<SyncSettings
								key={ tab.name }
								section={ tab.name }
							/>
						) }
						<SettingsExtensions section={ tab.name } />
					</>
				)
			}
		</TabPanel>
	);
}
