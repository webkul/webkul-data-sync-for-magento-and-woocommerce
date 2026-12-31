/** Consistent, accessible empty state for unfinished connector features. */
import { Card, CardBody } from '@wordpress/components';

export default function EmptyState( { title, description, children } ) {
	return (
		<Card className="wkmc-card">
			<CardBody>
				<h2>{ title }</h2>
				<p>{ description }</p>
				{ children }
			</CardBody>
		</Card>
	);
}
