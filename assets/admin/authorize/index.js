import { createRoot } from '@wordpress/element';
import ConsentScreen from './ConsentScreen';

/**
 * Entry point of the OAuth consent page. It mounts into the element `AuthorizePage::render_page()` prints,
 * with the view `AuthorizePage::enqueue()` puts in `shapedKitAuthorize` before this script.
 */
const mount = document.getElementById( 'shaped-kit-authorize' );

if ( mount ) {
	createRoot( mount ).render(
		<ConsentScreen view={ window.shapedKitAuthorize } />
	);
}
