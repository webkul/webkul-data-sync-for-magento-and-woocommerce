import { DeleteButton, DeletionQueue } from '../components/deletion';
import { CacheInfo, metadata } from '../components/listing-cache';
/** Versioned UI registration only; this does not authorize or scope REST requests. */
import { Component, useEffect, useState } from "@wordpress/element";
import { Notice } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { getTablePerPage, PageSizeOptions, Pagination } from "../components/import-data-table";
import { useConnection } from "../components/connection-context";

const entries = {
	mappingTabs: [],
	logTabs: [],
	mappingSections: [],
	productColumns: [],
	productActions: [],
	tabs: [],
	settingsTabs: [],
	settingsSections: [],
	applications: [],
};
const listeners = new Set();
const names = new Set();
let snapshot = { ...entries };

function register(kind, definition) {
	if (
		!definition ||
		!/^[a-z][a-z0-9-]*\/[a-z][a-z0-9-]*$/.test(definition.name || "") ||
		typeof definition.component !== "function" ||
		typeof definition.title !== "string" ||
		!definition.title.trim()
	) {
		throw new TypeError(
			"An extension needs a vendor/name, title and React component.",
		);
	}
	if (names.has(definition.name)) {
		throw new Error(`Extension already registered: ${definition.name}`);
	}
	if (
		kind === "settingsSections" &&
		!["import", "export", "logs"].includes(definition.section)
	) {
		throw new TypeError(
			"Settings sections must target import, export or logs.",
		);
	}
	if (kind === "applications" && entries.applications.length) {
		throw new Error("Only one application shell can be registered.");
	}
	const entry = Object.freeze({
		name: definition.name,
		title: definition.title,
		component: definition.component,
		...(kind === "productActions" ? { handlesDeletion: definition.handlesDeletion === true } : {}),
		...(kind === "tabs" && typeof definition.after === "string"
			? { after: definition.after }
			: {}),
		...(kind === "settingsSections" ? { section: definition.section } : {}),
	});
	names.add(entry.name);
	entries[kind] = [...entries[kind], entry];
	snapshot = { ...entries };
	listeners.forEach((listener) => listener(snapshot));
}

export const extensions = Object.freeze({
	DeleteButton,
	DeletionQueue,
	apiVersion: 1,
	listingCache: Object.freeze({ CacheInfo, metadata }),
	table: Object.freeze({ getTablePerPage, PageSizeOptions, Pagination }),
	registerLogTab: (definition) => register("logTabs", definition),
	registerMappingTab: (definition) => register("mappingTabs", definition),
	registerMappingSection: (definition) => register("mappingSections", definition),
	registerProductActions: (definition) => register("productActions", definition),
	registerProductColumn: (definition) => register("productColumns", definition),
	registerApplication: (definition) => register("applications", definition),
	registerTab: (definition) => register("tabs", definition),
	registerSettingsTab: (definition) => register("settingsTabs", definition),
	registerSettingsSection: (definition) =>
		register("settingsSections", definition),
});

// Extensions depend on the wkmc-admin script and can register before or after mount.
window.wkmcExtensions = extensions;

export function useExtensions() {
	const [value, setValue] = useState(snapshot);
	useEffect(() => {
		listeners.add(setValue);
		setValue(snapshot);
		return () => listeners.delete(setValue);
	}, []);
	return value;
}

class ExtensionBoundary extends Component {
	state = { failed: false };
	static getDerivedStateFromError() {
		return { failed: true };
	}
	render() {
		return this.state.failed ? (
			<Notice status="error" isDismissible={false}>
				{__(
					"This extension could not be displayed. Contact the extension developer.",
					"webkul-data-sync-for-magento-and-woocommerce",
				)}
			</Notice>
		) : (
			this.props.children
		);
	}
}

export function ExtensionScreen({ extension, section, ...props }) {
	const { connection, loading, busy } = useConnection();
	const Screen = extension.component;
	return (
		<ExtensionBoundary key={extension.name}>
			<Screen
				connection={connection}
				connectionId={connection?.id || ""}
				loading={loading}
				busy={busy}
				section={section}
				{...props}
			/>
		</ExtensionBoundary>
	);
}

export function SettingsExtensions({ section }) {
	const { settingsSections } = useExtensions();
	return settingsSections
		.filter((item) => item.section === section)
		.map((item) => (
			<section key={item.name} aria-label={item.title}>
				<ExtensionScreen extension={item} section={section} />
			</section>
		));
}

/** A shell can decide when to mount the core application and its data providers. */
export function ExtensionApplication({ children }) {
	const { applications } = useExtensions();
	if (!applications.length) {
		return children;
	}
	const Shell = applications[0].component;
	return (
		<ExtensionBoundary>
			<Shell>{children}</Shell>
		</ExtensionBoundary>
	);
}
