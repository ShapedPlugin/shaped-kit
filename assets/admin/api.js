/**
 * Talks to the Kit's REST routes.
 *
 * The nonce is not handled here. WordPress puts it on every `apiFetch` request, and `apiFetch` itself
 * asks for a fresh one and retries once when the old one has expired.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * The address of a route under the overview route. WordPress gives the base as a plain address with
 * pretty permalinks (`/wp-json/shaped-kit/v1/mcp`) and as `?rest_route=/shaped-kit/v1/mcp` without them.
 * Adding to the end is right for both; adding a `?` would break the second.
 *
 * @param {string} base   The overview address from the page.
 * @param {string} suffix Path to add, such as `products/location-weather`.
 * @return {string} The full address.
 */
export const routeUrl = ( base, suffix ) =>
	`${ String( base ).replace( /\/+$/, '' ) }/${ suffix }`;

const base = () => window.shapedKitAdmin?.restUrl || '';

// The OAuth routes sit at the namespace root, beside /mcp, not under it.
const oauthBase = () => window.shapedKitAdmin?.oauthRestUrl || '';

/**
 * What the dashboard shows: adapter, products, and whether a password can be made.
 *
 * @return {Promise<Object>} The overview.
 */
export const fetchOverview = () => apiFetch( { url: base() } );

/**
 * Switch one product. Resolves with the overview read again after the switch.
 *
 * @param {string}  slug    Product slug.
 * @param {boolean} enabled The state asked for.
 * @return {Promise<Object>} The new overview.
 */
export const switchProduct = ( slug, enabled ) =>
	apiFetch( {
		url: routeUrl( base(), `products/${ encodeURIComponent( slug ) }` ),
		method: 'POST',
		data: { enabled: Boolean( enabled ) },
	} );

/**
 * Create an Application Password for the signed-in user. The password is in the answer once only.
 *
 * @param {string=} name Name to show in the profile.
 * @return {Promise<{password: string, username: string, name: string, uuid: string}>} The credential.
 */
export const createAppPassword = ( name = '', replacePrevious = false ) =>
	apiFetch( {
		url: routeUrl( base(), 'app-password' ),
		method: 'POST',
		data: {
			...( name ? { name } : {} ),
			...( replacePrevious ? { replace_previous: true } : {} ),
		},
	} );

/**
 * Revoke existing Shaped Kit application passwords for the signed-in user.
 *
 * @return {Promise<{revoked: number, message: string}>}
 */
export const revokeAppPasswords = () =>
	apiFetch( {
		url: routeUrl( base(), 'app-password' ),
		method: 'DELETE',
	} );

/**
 * Read the OAuth switch and connection capability.
 *
 * @return {Promise<Object>} OAuth settings and server checks.
 */
export const fetchOauthSettings = () =>
	apiFetch( { url: routeUrl( oauthBase(), 'settings' ) } );

/**
 * Issue the short-lived browser credential used by the discovery tester.
 *
 * @return {Promise<{credential: string, products: Array}>} Discovery inputs.
 */
export const runOauthDiscoveryTest = () =>
	apiFetch( {
		url: routeUrl( oauthBase(), 'discovery-test' ),
		method: 'POST',
		data: {},
	} );

/**
 * Save one or more OAuth settings.
 *
 * @param {Object} settings REST fields accepted by the OAuth settings route.
 * @return {Promise<Object>} The saved settings.
 */
export const saveOauthSettings = ( settings ) =>
	apiFetch( {
		url: routeUrl( oauthBase(), 'settings' ),
		method: 'POST',
		data: settings,
	} );

/**
 * Read the OAuth trust policy and apps it would affect.
 *
 * @return {Promise<Object>} Policy and affected apps.
 */
export const fetchOauthPolicy = () =>
	apiFetch( { url: routeUrl( oauthBase(), 'policy' ) } );

/**
 * Save an OAuth trust policy, optionally confirming its disclosed app list.
 *
 * @param {Object} policy Policy fields and optional confirmation fields.
 * @return {Promise<Object>} The saved policy response.
 */
export const saveOauthPolicy = ( policy ) =>
	apiFetch( {
		url: routeUrl( oauthBase(), 'policy' ),
		method: 'POST',
		data: policy,
	} );

/**
 * Read active OAuth connections.
 *
 * @return {Promise<Array>} Connected app rows.
 */
export const fetchOauthConnections = () =>
	apiFetch( { url: routeUrl( oauthBase(), 'connections' ) } );

/**
 * Disconnect one active OAuth connection.
 *
 * @param {number} id Grant id.
 * @return {Promise<Object>} Disconnection result.
 */
export const disconnectOauthConnection = ( id ) =>
	apiFetch( {
		url: routeUrl(
			oauthBase(),
			`connections/${ encodeURIComponent( id ) }`
		),
		method: 'DELETE',
	} );

/**
 * Disconnect every active OAuth connection after explicit confirmation.
 *
 * @param {boolean} confirm Confirmation supplied by the owner.
 * @return {Promise<Object>} Disconnection result or confirmation error.
 */
export const disconnectAllOauthConnections = ( confirm = false ) =>
	apiFetch( {
		url: routeUrl( oauthBase(), 'connections' ),
		method: 'DELETE',
		data: { confirm: Boolean( confirm ) },
	} );

/**
 * Fetch paginated and filtered MCP audit logs.
 *
 * @param {Object} [params={}] Filter and pagination parameters (page, per_page, product, outcome, user_id).
 * @return {Promise<{items: Array, total: number, page: number, per_page: number, total_pages: number}>}
 */
export const fetchLogs = ( params = {} ) => {
	const query = new URLSearchParams();
	Object.entries( params ).forEach( ( [ key, val ] ) => {
		if ( val !== undefined && val !== null && val !== '' ) {
			query.append( key, String( val ) );
		}
	} );

	const queryString = query.toString();
	const suffix = queryString ? `logs?${ queryString }` : 'logs';

	return apiFetch( { url: routeUrl( base(), suffix ) } );
};

const storeBase = () => window.shapedKitAdmin?.storeRestUrl || '';

/**
 * Fetch products and catalog items from the Store Track REST API.
 *
 * @param {boolean} [refresh=false] Whether to bypass cache and fetch remote catalog.
 * @return {Promise<{serial: number, expires_at: string, products: Array}>}
 */
export const fetchStoreCatalog = ( refresh = false ) => {
	const suffix = refresh ? 'catalog?refresh=1' : 'catalog';
	return apiFetch( { url: routeUrl( storeBase(), suffix ) } );
};

/**
 * Install and activate a free plugin from wordpress.org.
 *
 * @param {string} slug Plugin directory slug.
 * @return {Promise<Object>}
 */
export const installFreeProduct = ( slug ) =>
	apiFetch( {
		url: routeUrl( storeBase(), 'install' ),
		method: 'POST',
		data: { slug, activate: true },
	} );

/**
 * Activate an already installed plugin.
 *
 * @param {string} slug Plugin directory slug.
 * @return {Promise<Object>}
 */
export const activateProduct = ( slug ) =>
	apiFetch( {
		url: routeUrl( storeBase(), 'activate' ),
		method: 'POST',
		data: { slug },
	} );

/**
 * Install and activate a Pro plugin with a license key.
 *
 * @param {string} slug        Product slug.
 * @param {string} licenseKey User-supplied license key.
 * @return {Promise<Object>}
 */
export const installProProduct = ( slug, licenseKey ) =>
	apiFetch( {
		url: routeUrl( storeBase(), 'install-pro' ),
		method: 'POST',
		data: { slug, license_key: licenseKey, activate: true },
	} );

/**
 * Install a beta version of a Free or Pro product.
 *
 * @param {string} slug         Product slug.
 * @param {string} [licenseKey] Optional license key for Pro betas.
 * @return {Promise<Object>}
 */
export const installBetaProduct = ( slug, licenseKey = '' ) =>
	apiFetch( {
		url: routeUrl( storeBase(), 'install-beta' ),
		method: 'POST',
		data: { slug, license_key: licenseKey || undefined, activate: true },
	} );

/**
 * How a failed request reads to the owner. The server words its own refusals (they are plain text
 * written for this screen), so a message it sent wins, except for two cases WordPress words badly.
 *
 * @param {*} error What `apiFetch` rejected with: an object with `code`, `message` and, for REST errors, `data.status`.
 * @return {string} A sentence for the screen.
 */
export const describeError = ( error ) => {
	const code = error?.code;
	const status = error?.data?.status;
	const message = error?.message;

	if ( code === 'fetch_error' || code === 'invalid_json' ) {
		return 'Could not reach the server. Check your connection and try again.';
	}

	// The nonce is refreshed and retried once by apiFetch; this only shows if that failed too.
	if ( code === 'rest_cookie_invalid_nonce' || status === 401 ) {
		return 'Your session has expired. Reload the page and try again.';
	}

	if ( status === 403 ) {
		return 'Only an administrator can change this.';
	}

	// "No route was found" tells an owner nothing, and the real cause is a version mismatch.
	if ( code === 'rest_no_route' ) {
		return 'This version of Shaped Kit does not support that. Update the plugin and reload.';
	}

	if (
		typeof message === 'string' &&
		message.trim() !== '' &&
		status >= 400
	) {
		return message;
	}

	return 'Something went wrong. Try again.';
};
