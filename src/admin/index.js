/** Webkul Data Sync for Magento and WooCommerce management screen. */
import domReady from "@wordpress/dom-ready";
import { createRoot } from "@wordpress/element";
import { __ } from "@wordpress/i18n";
import { TabPanel } from "@wordpress/components";
import Dashboard from "./tabs/dashboard";
import Products from "./tabs/products";
import Mapping from "./tabs/mapping";
import CMSPages from "./tabs/cms-pages";
import Logs from "./tabs/logs";
import Settings from "./tabs/settings";
import Account from "./tabs/account";
import "./admin.scss";
import { readTab, saveTab } from "./router";
import {
	useExtensions,
	ExtensionScreen,
	ExtensionApplication,
} from "./extensions";
import { ConnectionProvider } from "../components/connection-context";
import { ReactComponent as ConnectorLogo } from '../components/connector-logo.svg';

const coreTabs = [
	{
		name: "dashboard",
		title: __("Dashboard", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Dashboard,
	},
	{
		name: "account",
		title: __("Account", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Account,
	},
	{
		name: "products",
		title: __("Products", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Products,
	},
	{
		name: "mapping",
		title: __("Mapping", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Mapping,
	},
	{
		name: "cms-pages",
		title: __("CMS Pages", "webkul-data-sync-for-magento-and-woocommerce"),
		component: CMSPages,
	},
	{
		name: "logs",
		title: __("Logs", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Logs,
	},
	{
		name: "settings",
		title: __("Settings", "webkul-data-sync-for-magento-and-woocommerce"),
		component: Settings,
	},
];

function App() {
	const { tabs: extensionTabs } = useExtensions();
	const tabs = coreTabs.flatMap((core) => [
		core,
		...extensionTabs.filter((tab) => tab.after === core.name),
	]);
	// Keep unpositioned extensions and unknown targets at the end.
	tabs.push(
		...extensionTabs.filter((tab) => !coreTabs.some((core) => core.name === tab.after)),
	);
	const initialTab = readTab(
		"tab",
		tabs.map((tab) => tab.name),
		"dashboard",
	);
	return (
		<div className="wkmc-app">
			<div className="wkmc-app__top">
				<header className="wkmc-app__header">
					<div className="wkmc-app__brand">
						<ConnectorLogo className="wkmc-app__logo" />
						<h1>
							{__(
								"Webkul Data Sync for Magento and WooCommerce",
								"webkul-data-sync-for-magento-and-woocommerce",
							)}
						</h1>
						<span className="wkmc-badge">
							{window.wkmcPro
								? __("Pro", "webkul-data-sync-for-magento-and-woocommerce")
								: __("Lite", "webkul-data-sync-for-magento-and-woocommerce")}
						</span>
					</div>
					<p className="wkmc-app__direction">
						{__(
							"Magento ⇄ WooCommerce",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
					</p>
				</header>
			</div>
			<TabPanel
				className="wkmc-tabs"
				tabs={tabs}
				initialTabName={initialTab}
				onSelect={(name) => saveTab("tab", name)}
			>
				{(tab) => {
					const Screen = tab.component;
					return (
						<div className="wkmc-content">
							{extensionTabs.some((item) => item.name === tab.name) ? (
								<ExtensionScreen extension={tab} />
							) : (
								<Screen />
							)}
						</div>
					);
				}}
			</TabPanel>
		</div>
	);
}

domReady(() => {
	const root = document.getElementById("wkmc-admin-root");
	if (root) {
		createRoot(root).render(
			<ExtensionApplication>
				<ConnectionProvider>
					<App />
				</ConnectionProvider>
			</ExtensionApplication>,
		);
	}
});
