/** Check the selected row before queuing an export using its saved listing. */
import { __, sprintf } from '@wordpress/i18n';

const domain = 'webkul-data-sync-for-magento-and-woocommerce';

export default function validateExportRow( product ) {
	if ( ! product.supported || ! product.sku ) {
		return __( 'Choose a supported product with a SKU to export.', domain );
	}
	if ( ! product.connection_revision || ! product.mapping_revision ) {
		return __( 'Verify the connection, save Export Mapping and reload the product list before exporting.', domain );
	}
	if ( [ 'exported', 'needs_review' ].includes( product.status ) ) {
		return '';
	}

	const labels = {
		attribute_set_id: __( 'Magento attribute set', domain ),
		tax_class_id: __( 'Magento tax class', domain ),
	};
	if ( product.type !== 'grouped' ) {
		labels.weight = __( 'product weight', domain );
	}
	const missing = Object.keys( labels ).filter( ( field ) => {
		const value = product.listing?.[ field ] ?? product.creation_defaults?.values?.[ field ];
		return value === '' || value === null || value === undefined;
	} );
	if ( ! missing.length ) {
		return '';
	}
	return sprintf(
		/* translators: %s: missing export fields. */
		__( 'Missing: %s. Complete Edit listing or Export Mapping before exporting.', domain ),
		missing.map( ( field ) => labels[ field ] ).join( ', ' )
	);
}
