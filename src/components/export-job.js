/** Persistent bulk export controls; polling never performs product writes. */
import { useEffect, useRef, useState } from "@wordpress/element";
import {
	Button,
	Card,
	CardBody,
	Modal,
	Notice,
	Spinner,
} from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import apiFetch from "@wordpress/api-fetch";
import { addQueryArgs } from "@wordpress/url";
import ImportJobProgress from "./import-job-progress";
import PublicationSummary from "./publication-summary";

const running = (job) =>
	["queued", "running", "stopping"].includes(job?.status);
function request(path, method = "GET", data, query = {}) {
	return apiFetch({
		url: addQueryArgs(`${window.wkmcAdmin.restUrl}products/${path}`, query),
		method,
		data,
		headers: { "X-WP-Nonce": window.wkmcAdmin.nonce },
	});
}
export default function ExportJob({
	queuedJob,
	active,
	disabled,
	onChanged,
	onBusyChange,
}) {
	const [context, setContext] = useState(null);
	const [job, setJob] = useState(null);
	const [loading, setLoading] = useState(true);
	const [busy, setBusy] = useState(false);
	const [error, setError] = useState("");
	const [progressError, setProgressError] = useState("");
	const [confirm, setConfirm] = useState(false);
	const [page, setPage] = useState(1);
	const [reload, setReload] = useState(0);
	const pending = useRef(false);
	const jobRef = useRef(null);
	const sequence = useRef(0);
	const changed = useRef("");
	const changedCallback = useRef(onChanged);
	changedCallback.current = onChanged;
	function receive(value) {
		jobRef.current = value;
		setJob(value);
		const key = value ? `${value.id}:${value.status}:${value.processed}` : "";
		if (changed.current !== key) {
			changed.current = key;
			changedCallback.current();
		}
	}
	useEffect(() => {
		if (!queuedJob) return;
		sequence.current += 1;
		receive(queuedJob);
		setPage(1);
		setProgressError("");
	}, [queuedJob]);
	useEffect(() => {
		onBusyChange(loading || busy || running(job));
	}, [loading, busy, job?.status, onBusyChange]);
	useEffect(() => {
		if (!active) return;
		let alive = true;
		const version = sequence.current;
		setLoading(true);
		Promise.all([request("export"), request("export-jobs")])
			.then(([settings, state]) => {
				if (!alive || version !== sequence.current) return;
				setContext(settings);
				receive(state.job);
				setError("");
				setProgressError("");
			})
			.catch((failure) => {
				if (alive && version === sequence.current) {
					setContext(null);
					setError(
						failure.message ||
							__(
								"Could not load export progress.",
								"webkul-data-sync-for-magento-and-woocommerce",
							),
					);
				}
			})
			.finally(() => {
				if (alive) setLoading(false);
			});
		return () => {
			alive = false;
		};
	}, [active, reload]);
	useEffect(() => {
		if (!active || loading) return;
		// Finished results need a read only when the user changes their page.
		if (!running(jobRef.current) && (!jobRef.current || page === jobRef.current.page)) return;
		let alive = true;
		let timer;
		async function poll() {
			const version = sequence.current;
			if (!pending.current) {
				try {
					const state = await request("export-jobs", "GET", undefined, { page });
					if (alive && version === sequence.current) {
						receive(state.job);
						setProgressError("");
					}
				} catch (failure) {
					if (alive && version === sequence.current)
						setProgressError(
							failure.message ||
								__(
									"Could not refresh export progress.",
									"webkul-data-sync-for-magento-and-woocommerce",
								),
						);
				}
			}
			if (alive && running(jobRef.current)) timer = setTimeout(poll, 3000);
		}
		poll();
		return () => {
			alive = false;
			clearTimeout(timer);
		};
	}, [active, loading, page, job?.id, running(job)]);
	async function action(operation) {
		if (pending.current) return;
		pending.current = true;
		sequence.current += 1;
		setBusy(true);
		setError("");
		setConfirm(false);
		try {
			const state =
				operation === "start"
					? await request("export-jobs", "POST", {
							connection_revision: context.connection_revision,
							mapping_revision: context.mapping_revision,
							price_acknowledged: true,
						})
					: await request(`export-jobs/${job.id}/${operation}`, "POST");
			receive(state.job);
			setPage(1);
		} catch (failure) {
			setError(
				failure.message ||
					__(
						"Could not change the export queue. Refresh progress before trying again.",
						"webkul-data-sync-for-magento-and-woocommerce",
					),
			);
		} finally {
			pending.current = false;
			setBusy(false);
		}
	}
	return (
		<Card>
			<CardBody>
				<h2>
					{__(
						"Export/update products",
						"webkul-data-sync-for-magento-and-woocommerce",
					)}
				</h2>
				<p>
					{__(
						"Export or update all eligible WooCommerce products in the background. Search and filters do not limit this action.",
						"webkul-data-sync-for-magento-and-woocommerce",
					)}
				</p>
				{loading && (
					<p role="status">
						<Spinner />
						{__(
							"Loading export settings and progress…",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
					</p>
				)}
				{(error || progressError) && (
					<Notice status="error" isDismissible={false}>
						{error || progressError}{' '}
						<Button variant="link" disabled={loading || busy} onClick={() => setReload((value) => value + 1)}>
							{__("Retry", "webkul-data-sync-for-magento-and-woocommerce")}
						</Button>
					</Notice>
				)}
				{!loading && context && !context.ready && (
					<Notice status="warning" isDismissible={false}>
						{__(
							"Verify the connection and save Export Mapping before starting.",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
					</Notice>
				)}

				<div className="wkmc-form-actions">
					<Button
						variant="primary"
						isBusy={busy}
						disabled={
							loading ||
							busy ||
							disabled ||
							running(job) ||
							!context?.ready ||
							!!error || !!progressError
						}
						onClick={() => setConfirm(true)}
					>
						{__(
							"Export/update products",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
					</Button>
				</div>
				{busy && (
					<p role="status">
						<Spinner />
						{__(
							"Saving export queue request…",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
					</p>
				)}
				{job && (
					<ImportJobProgress
						job={job}
						direction="export"
						busy={busy || disabled}
						onAction={action}
						onPageChange={setPage}
					/>
				)}
				{confirm && (
					<Modal
						title={__(
							"Confirm export/update products",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
						onRequestClose={() => setConfirm(false)}
					>
						<p>
							{__(
								"Export or update all eligible products in Magento using saved mappings?",
								"webkul-data-sync-for-magento-and-woocommerce",
							)}
						</p>
						<p>
							{__(
								"Prices are not converted. Confirm both stores use matching currency and tax conventions.",
								"webkul-data-sync-for-magento-and-woocommerce",
							)}
						</p>
						<PublicationSummary
							policy={context?.product_status}
							direction="export"
						/>
						<div className="wkmc-form-actions">
							<Button variant="secondary" onClick={() => setConfirm(false)}>
								{__("Cancel", "webkul-data-sync-for-magento-and-woocommerce")}
							</Button>
							<Button
								variant="primary"
								onClick={() => action("start")}
								disabled={busy}
							>
								{__(
									"Start export/update",
									"webkul-data-sync-for-magento-and-woocommerce",
								)}
							</Button>
						</div>
					</Modal>
				)}
			</CardBody>
		</Card>
	);
}
