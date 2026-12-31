/** Explicit image preferences within each mapping direction. */
import { CheckboxControl, ToggleControl } from "@wordpress/components";
import { __ } from "@wordpress/i18n";

export const defaultImagePolicy = {
	enabled: false,
	featured: true,
	gallery: true,
	variations: true,
};

export default function ImageSettings({
	value = defaultImagePolicy,
	onChange,
	disabled,
	direction,
}) {
	return (
		<div className="wkmc-image-settings">
			<h3>{__("Product images", "webkul-data-sync-for-magento-and-woocommerce")}</h3>
			<ToggleControl
				label={__(
					"Transfer product images",
					"webkul-data-sync-for-magento-and-woocommerce",
				)}
				checked={value.enabled}
				disabled={disabled}
				onChange={(enabled) => onChange({ ...value, enabled })}
			/>
			{value.enabled && (
				<>
					<CheckboxControl
						label={__(
							"Featured images",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
						checked={value.featured}
						disabled={disabled}
						onChange={(featured) => onChange({ ...value, featured })}
					/>
					<CheckboxControl
						label={__(
							"Gallery images",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
						checked={value.gallery}
						disabled={disabled}
						onChange={(gallery) => onChange({ ...value, gallery })}
					/>
					<CheckboxControl
						label={__(
							"Variation images",
							"webkul-data-sync-for-magento-and-woocommerce",
						)}
						checked={value.variations}
						disabled={disabled}
						onChange={(variations) => onChange({ ...value, variations })}
					/>
				</>
			)}
			<p>
				{__(
					"Transfer selected images in the background; existing manual images are preserved.",
					"webkul-data-sync-for-magento-and-woocommerce",
				)}
			</p>
			{direction === "export" && (
				<p>
					{__(
						"Exported images may appear in all Magento store views.",
						"webkul-data-sync-for-magento-and-woocommerce",
					)}
				</p>
			)}
		</div>
	);
}
