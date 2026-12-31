/** Independent publication preferences for each mapping direction. */
import { ToggleControl, SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export const defaultPublicationPolicy = { new_products: 'review', update_existing: false };

export default function PublicationSettings( { direction, value = defaultPublicationPolicy, onChange } ) {
	return (
		<div className="wkmc-publication-settings">
			<h3>{ __( 'Product status', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h3>
			<SelectControl
				aria-required="true"
				label={ __( 'New product publication status', 'webkul-data-sync-for-magento-and-woocommerce' ) }
				value={ value.new_products }
				onChange={ ( new_products ) => onChange( { ...value, new_products } ) }
				options={ [
					{ value: 'review', label: __( 'Create for review (default)', 'webkul-data-sync-for-magento-and-woocommerce' ) },
					{ value: 'match_source', label: __( 'Match source status', 'webkul-data-sync-for-magento-and-woocommerce' ) },
				] }
				help={ direction === 'import'
					? __( 'Save as drafts or match Magento status.', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'Create disabled products or match WooCommerce status.', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			/>
			<ToggleControl
				className="wkmc-setting-toggle"
				label={ __( 'Update publication status during synchronization', 'webkul-data-sync-for-magento-and-woocommerce' ) }
				checked={ value.update_existing }
				onChange={ ( update_existing ) => onChange( { ...value, update_existing } ) }
				help={ __( 'Turn on to match source status; off to keep current status.', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			/>
		</div>
	);
}
