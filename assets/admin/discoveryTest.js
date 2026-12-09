/**
 * Test the public discovery chain from the owner's browser, as a hosted AI client walks it: the MCP
 * endpoint's 401 challenge, the protected-resource document the challenge names (and its path-inserted
 * form), and the authorization server metadata at the host root.
 *
 * Requests omit cookies and carry only the short-lived discovery credential (header only, never in a URL).
 * A pass cannot prove that a firewall or CDN lets a hosted client's own address or user agent through: the
 * owner's browser has neither.
 *
 * The server records which answers it served under the credential and accepts "Turn on anyway" only when
 * every one was served; this file checks what the browser received. A pass is kept in this module, not on
 * `window`, until the credential expires.
 */
import { __ } from '@wordpress/i18n';
import { runOauthDiscoveryTest } from './api';

const TIMEOUT_MS = 5000;

/** Event the OAuth panel listens for; it carries no data. */
export const DISCOVERY_EVENT = 'shaped-kit:browser-discovery';

export const guidance = {
	blocked_before_wordpress: __(
		'The browser could not get an answer. Check the address, certificate, firewall and proxy in front of WordPress.',
		'shaped-kit'
	),
	cross_origin_unreadable: __(
		'The browser could not read this answer from another origin, so the test is inconclusive. Run it from an admin page on the site’s own address.',
		'shaped-kit'
	),
	timeout: __(
		'The server did not answer in time. Check the host, reverse proxy and firewall.',
		'shaped-kit'
	),
	missing_challenge: __(
		'The MCP address did not return the OAuth challenge. Check that the product is on and that a proxy is not replacing the 401 response or removing its WWW-Authenticate header.',
		'shaped-kit'
	),
	wrong_metadata_url: __(
		'The OAuth challenge names a different metadata address than this site expects. Check the site address (home URL) and any proxy that rewrites headers.',
		'shaped-kit'
	),
	wrong_resource: __(
		'The metadata names a different MCP address. Paste the canonical URL shown here, and check the site address (home URL).',
		'shaped-kit'
	),
	wrong_issuer: __(
		'The authorization metadata names a different issuer or endpoint. Check the stored site address and the reverse proxy’s HTTPS settings.',
		'shaped-kit'
	),
	metadata_blocked: __(
		'The discovery document could not be read. A firewall, proxy or security rule may be blocking /.well-known/ or replacing the response.',
		'shaped-kit'
	),
	cached_answer: __(
		'A cache answered instead of WordPress. Exclude /wp-json/ and /.well-known/ from page caching and the CDN cache.',
		'shaped-kit'
	),
	no_product: __(
		'Switch on MCP for at least one product first: the test needs a product endpoint to call.',
		'shaped-kit'
	),
	ai_bot_limitation: __(
		'This browser test cannot detect AI-bot or IP blocking. Allow the client’s user agent and address range for /wp-json/ and /.well-known/.',
		'shaped-kit'
	),
};

const OK_TEXT = {
	challenge: __(
		'The MCP endpoint returned the OAuth challenge.',
		'shaped-kit'
	),
	protected_resource_header: __(
		'The metadata named in the challenge names the canonical MCP address.',
		'shaped-kit'
	),
	protected_resource_path: __(
		'The /.well-known/ form of the metadata names the canonical MCP address.',
		'shaped-kit'
	),
	authorization_server: __(
		'The authorization metadata has the expected issuer and site endpoints.',
		'shaped-kit'
	),
};

const step = ( key, failure = null ) => ( {
	key,
	ok: ! failure,
	message: failure ? guidance[ failure ] : OK_TEXT[ key ],
	guidanceKey: failure,
} );

const isCrossOrigin = ( url ) => {
	try {
		return new URL( url ).origin !== window.location.origin;
	} catch ( e ) {
		return false;
	}
};

const originOf = ( value ) => {
	try {
		return new URL( value ).origin;
	} catch ( e ) {
		return '';
	}
};

const header = ( response, name ) => response.headers?.get( name ) || '';

// While OAuth is off, the server sends every answer with no-store; anything else came from a cache.
const cached = ( response, mustBeFresh ) =>
	Number( header( response, 'Age' ) ) > 0 ||
	( mustBeFresh &&
		! /no-store/i.test( header( response, 'Cache-Control' ) ) );

const request = async ( url, credential, fetchImpl, timeout ) => {
	const controller = new AbortController();
	const timer = setTimeout( () => controller.abort(), timeout );

	try {
		const response = await fetchImpl( url, {
			method: 'GET',
			credentials: 'omit',
			cache: 'no-store',
			headers: { 'X-Shaped-Kit-Browser-Discovery': credential },
			signal: controller.signal,
		} );
		let body = null;
		try {
			body = await response.json();
		} catch ( e ) {
			body = null;
		}
		return { response, body };
	} catch ( error ) {
		return { error };
	} finally {
		clearTimeout( timer );
	}
};

const requestFailure = ( url, error ) => {
	if ( error?.name === 'AbortError' ) {
		return 'timeout';
	}
	return isCrossOrigin( url )
		? 'cross_origin_unreadable'
		: 'blocked_before_wordpress';
};

const metadataStep = async ( key, url, product, context ) => {
	const answer = await request(
		url,
		context.credential,
		context.fetchImpl,
		context.timeout
	);
	if ( answer.error ) {
		return step( key, requestFailure( url, answer.error ) );
	}
	if ( answer.response.status !== 200 || ! answer.body ) {
		return step( key, 'metadata_blocked' );
	}
	if ( cached( answer.response, context.mustBeFresh ) ) {
		return step( key, 'cached_answer' );
	}
	return step(
		key,
		answer.body.resource === product.expected_resource
			? null
			: 'wrong_resource'
	);
};

/**
 * Run the discovery chain for one switched-on product.
 *
 * @param {Object}   product                            Targets from the discovery-test route.
 * @param {string}   product.canonical_url              Canonical MCP endpoint.
 * @param {string}   product.protected_resource_url     Metadata URL the challenge must name.
 * @param {string}   product.path_inserted_resource_url Metadata URL in its /.well-known/ form.
 * @param {string}   product.authorization_server_url   Authorization server metadata URL.
 * @param {string}   product.issuer                     Expected issuer, a URL with a path.
 * @param {string}   product.expected_resource          Expected resource.
 * @param {string}   credential                         Browser discovery credential.
 * @param {Object}   options                            Options.
 * @param {boolean}  options.mustBeFresh                OAuth is off, so every answer must be uncached.
 * @param {Function} options.fetchImpl                  Fetch implementation (tests).
 * @param {number}   options.timeout                    Per-request timeout.
 * @return {Promise<{passed: boolean, steps: Object[]}>} One step per request.
 */
export const testDiscovery = async (
	product,
	credential,
	{ mustBeFresh = false, fetchImpl, timeout = TIMEOUT_MS } = {}
) => {
	const context = {
		credential,
		mustBeFresh,
		fetchImpl: fetchImpl || window.fetch.bind( window ),
		timeout,
	};
	const steps = [];

	// A hosted client follows the URL in the challenge, so that is the one fetched next.
	let named = '';
	const challenge = await request(
		product.canonical_url,
		credential,
		context.fetchImpl,
		timeout
	);
	if ( challenge.error ) {
		steps.push(
			step(
				'challenge',
				requestFailure( product.canonical_url, challenge.error )
			)
		);
	} else {
		const match = /resource_metadata\s*=\s*"([^"]+)"/.exec(
			header( challenge.response, 'WWW-Authenticate' )
		);
		named = match ? match[ 1 ] : '';
		let failure = null;
		if ( challenge.response.status !== 401 || ! named ) {
			failure = 'missing_challenge';
		} else if ( named !== product.protected_resource_url ) {
			failure = 'wrong_metadata_url';
		} else if ( Number( header( challenge.response, 'Age' ) ) > 0 ) {
			failure = 'cached_answer';
		}
		steps.push( step( 'challenge', failure ) );
	}

	steps.push(
		await metadataStep(
			'protected_resource_header',
			named || product.protected_resource_url,
			product,
			context
		)
	);
	steps.push(
		await metadataStep(
			'protected_resource_path',
			product.path_inserted_resource_url,
			product,
			context
		)
	);

	const server = await request(
		product.authorization_server_url,
		credential,
		context.fetchImpl,
		timeout
	);
	let serverFailure = null;
	if ( server.error ) {
		serverFailure = requestFailure(
			product.authorization_server_url,
			server.error
		);
	} else if ( server.response.status !== 200 || ! server.body ) {
		serverFailure = 'metadata_blocked';
	} else if ( cached( server.response, mustBeFresh ) ) {
		serverFailure = 'cached_answer';
	} else if (
		// The issuer has a path (`…/wp-json/shaped-kit/v1/oauth`), so it must match exactly and the
		// endpoints only need the issuer's origin.
		server.body.issuer !== product.issuer ||
		! originOf( product.issuer ) ||
		! [
			server.body.authorization_endpoint,
			server.body.token_endpoint,
		].every(
			( endpoint ) => originOf( endpoint ) === originOf( product.issuer )
		)
	) {
		serverFailure = 'wrong_issuer';
	}
	steps.push( step( 'authorization_server', serverFailure ) );

	return { passed: steps.every( ( item ) => item.ok ), steps };
};

// The last full pass: { credential, expiresAt }. Module scope, so no other script on the page reads it.
let pass = null;

/**
 * The credential of a full pass that has not expired, or ''.
 *
 * @return {string} Credential.
 */
export const discoveryPass = () =>
	pass && pass.expiresAt > Date.now() ? pass.credential : '';

/**
 * Forget the pass (after it has turned OAuth on).
 */
export const clearDiscoveryPass = () => {
	pass = null;
};

/**
 * Ask the server for a credential, then test every switched-on product one after another.
 *
 * @param {Object} options Options passed to testDiscovery (tests).
 * @return {Promise<{passed: boolean, results: Object[], guidanceKey: ?string}>} Per-product results.
 */
export const runDiscovery = async ( options = {} ) => {
	const answer = await runOauthDiscoveryTest();
	const targets = Array.isArray( answer?.products ) ? answer.products : [];
	if ( targets.length === 0 ) {
		return { passed: false, results: [], guidanceKey: 'no_product' };
	}

	const results = [];
	for ( const target of targets ) {
		const result = await testDiscovery( target, answer.credential, {
			...options,
			mustBeFresh: ! answer.oauth_enabled,
		} );
		results.push( { ...result, slug: target.slug, name: target.name } );
	}

	const passed = results.every( ( result ) => result.passed );
	if ( passed ) {
		// A little under the server's lifetime, so the button never outlives the credential.
		pass = {
			credential: answer.credential,
			expiresAt:
				Date.now() +
				Math.max( Number( answer.expires_in ) - 5, 0 ) * 1000,
		};
		window.dispatchEvent( new Event( DISCOVERY_EVENT ) );
	}

	return { passed, results, guidanceKey: null };
};

export { TIMEOUT_MS };
