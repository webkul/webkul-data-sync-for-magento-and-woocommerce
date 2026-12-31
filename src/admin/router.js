/** Keep tab selections in the current admin URL for reloads and bookmarks. */
export function readTab( parameter, allowed, fallback ) {
	const value = new URLSearchParams( window.location.search ).get( parameter );
	return allowed.includes( value ) ? value : fallback;
}

export function saveTab( parameter, value ) {
	const url = new URL( window.location.href );
	url.searchParams.set( parameter, value );
	window.history.replaceState( window.history.state, '', url.toString() );
}
