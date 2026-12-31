/** Independent tag preferences for each mapping direction. */
import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function TagSettings( { value = { enabled: false }, onChange, disabled } ) {
	return <div className="wkmc-tag-settings">
		<h3>{ __( 'Product tags', 'webkul-data-sync-for-magento-and-woocommerce' ) }</h3>
		<ToggleControl label={ __( 'Synchronize product tags', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			checked={ value.enabled } disabled={ disabled } onChange={ ( enabled ) => onChange( { enabled } ) } />
		<p>{ __( 'Match Magento’s tags attribute with WooCommerce tags. Existing tags are preserved.', 'webkul-data-sync-for-magento-and-woocommerce' ) }</p>
	</div>;
}
