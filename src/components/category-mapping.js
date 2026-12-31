/** Draft category pairs; Magento IDs are never presented as remotely verified. */
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

export default function CategoryMapping( { rows, onChange, disabled } ) {
	const [ terms, setTerms ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const selected = rows
		.map( ( row ) => Number( row.woocommerce_id ) )
		.filter( Boolean )
		.join( ',' );
	useEffect( () => {
		let active = true;
		setLoading( true );
		setError( '' );
		const url = `${ window.wkmcAdmin.restUrl }mapping/categories`;
		const headers = { 'X-WP-Nonce': window.wkmcAdmin.nonce };
		const includeURL = new URL( url );
		selected
			.split( ',' )
			.filter( Boolean )
			.forEach( ( id ) =>
				includeURL.searchParams.append( 'include[]', id )
			);
		Promise.all( [
			apiFetch( {
				url,
				headers,
			} ),
			selected
				? apiFetch( { url: includeURL.toString(), headers } )
				: Promise.resolve( [] ),
		] )
			.then( ( [ found, saved ] ) => {
				if ( active ) {
					setTerms( [
						...new Map(
							[ ...found, ...saved ].map( ( item ) => [
								item.id,
								item,
							] )
						).values(),
					] );
				}
			} )
			.catch( ( failure ) => {
				if ( active ) {
					setError(
						failure.message ||
							__(
								'Could not load WooCommerce categories.',
								'webkul-data-sync-for-magento-and-woocommerce'
							)
					);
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
	}, [ selected ] );
	function update( index, key, value ) {
		onChange(
			rows.map( ( row, i ) =>
				i === index ? { ...row, [ key ]: value } : row
			)
		);
	}
	return (
		<>
			<h2>
				{ __(
					'Category image mapping',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</h2>
			<p>
				{ __(
					'Match Magento category IDs with WooCommerce categories to import their images.',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</p>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ rows.map( ( row, index ) => (
				<div className="wkmc-category-row" key={ index }>
					<TextControl
						label={ sprintf(
							/* translators: %d: category row number. */ __(
								'Magento category ID %d',
								'webkul-data-sync-for-magento-and-woocommerce'
							),
							index + 1
						) }
						type="number"
						min="1"
						max="2147483647"
						step="1"
						aria-required="true"
						value={ String( row.magento_id ) }
						onChange={ ( value ) =>
							update( index, 'magento_id', value )
						}
						disabled={ disabled }
					/>
					<SelectControl
						label={ sprintf(
							/* translators: %d: category row number. */ __(
								'WooCommerce category %d',
								'webkul-data-sync-for-magento-and-woocommerce'
							),
							index + 1
						) }
						aria-required="true"
						value={ String( row.woocommerce_id ) }
						options={ [
							{
								label: __(
									'Choose a category',
									'webkul-data-sync-for-magento-and-woocommerce'
								),
								value: '',
							},
							...terms.map( ( term ) => ( {
								label: `${ term.name } (#${ term.id })`,
								value: String( term.id ),
							} ) ),
							...( row.woocommerce_id &&
							! terms.some(
								( term ) =>
									term.id === Number( row.woocommerce_id )
							)
								? [
										{
											label: sprintf(
												/* translators: %d: saved WooCommerce category ID. */ __(
													'Category #%d (not loaded)',
													'webkul-data-sync-for-magento-and-woocommerce'
												),
												row.woocommerce_id
											),
											value: String( row.woocommerce_id ),
										},
									]
								: [] ),
						] }
						onChange={ ( value ) =>
							update( index, 'woocommerce_id', value )
						}
						disabled={ disabled || loading }
					/>
					<Button
						variant="tertiary"
						isDestructive
						disabled={ disabled }
						onClick={ () =>
							onChange( rows.filter( ( _, i ) => i !== index ) )
						}
						aria-label={ sprintf(
							/* translators: %d: category row number. */ __(
								'Remove category mapping %d',
								'webkul-data-sync-for-magento-and-woocommerce'
							),
							index + 1
						) }
					>
						{ __(
							'Remove',
							'webkul-data-sync-for-magento-and-woocommerce'
						) }
					</Button>
				</div>
			) ) }
			<Button
				variant="secondary"
				disabled={ disabled || rows.length >= 100 }
				onClick={ () =>
					onChange( [
						...rows,
						{ magento_id: '', woocommerce_id: '' },
					] )
				}
			>
				{ __(
					'Add category mapping',
					'webkul-data-sync-for-magento-and-woocommerce'
				) }
			</Button>
		</>
	);
}
