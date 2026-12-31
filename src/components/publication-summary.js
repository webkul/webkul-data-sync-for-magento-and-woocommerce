/** Describe the actual saved publication policy before a manual write. */
import { __ } from '@wordpress/i18n';

export default function PublicationSummary( { policy, direction } ) {
	const matching = policy?.new_products === 'match_source';
	return (
		<p>
			{ direction === 'import'
				? matching
					? __( 'New products: enabled Magento products will be published in WooCommerce; disabled products become drafts.', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'New products will be created as WooCommerce drafts for review.', 'webkul-data-sync-for-magento-and-woocommerce' )
				: matching
					? __( 'New products: published WooCommerce products will be enabled in Magento; other supported publication statuses become disabled.', 'webkul-data-sync-for-magento-and-woocommerce' )
					: __( 'New Magento products will be disabled for review.', 'webkul-data-sync-for-magento-and-woocommerce' ) }
			{ ' ' }
			{ policy?.update_existing
				? __( 'Existing linked products will match the source publication status and may be published or unpublished.', 'webkul-data-sync-for-magento-and-woocommerce' )
				: __( 'Existing linked products will keep their destination publication status.', 'webkul-data-sync-for-magento-and-woocommerce' ) }
		</p>
	);
}
