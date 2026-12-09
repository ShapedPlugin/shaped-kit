import { runOauthDiscoveryTest } from './api';
import {
	DISCOVERY_EVENT,
	clearDiscoveryPass,
	discoveryPass,
	guidance,
	runDiscovery,
	testDiscovery,
} from './discoveryTest';

jest.mock( './api', () => ( { runOauthDiscoveryTest: jest.fn() } ) );

const CREDENTIAL = 'skdiscover_' + 'a'.repeat( 32 );

const product = {
	slug: 'demo',
	name: 'Demo',
	canonical_url: 'https://site.example/wp-json/demo/mcp',
	protected_resource_url:
		'https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/demo',
	path_inserted_resource_url:
		'https://site.example/.well-known/oauth-protected-resource/wp-json/demo/mcp',
	authorization_server_url:
		'https://site.example/wp-json/shaped-kit/v1/oauth/.well-known/openid-configuration',
	issuer: 'https://site.example/wp-json/shaped-kit/v1/oauth',
	expected_resource: 'https://site.example/wp-json/demo/mcp',
};

// A response as fetch() gives it; header names are matched without case, as Headers does.
const response = ( status, body, headers = {} ) => ( {
	status,
	headers: {
		get: ( name ) =>
			Object.entries( headers ).find(
				( [ key ] ) => key.toLowerCase() === name.toLowerCase()
			)?.[ 1 ] || null,
	},
	json: () =>
		body === null
			? Promise.reject( new Error( 'not JSON' ) )
			: Promise.resolve( body ),
} );

const FRESH = { 'Cache-Control': 'no-store' };

// The site as it answers while OAuth is off; `override` replaces one URL's answer.
const site = ( override = {} ) =>
	jest.fn( ( url ) => {
		if ( override[ url ] ) {
			return override[ url ]();
		}
		if ( url === product.canonical_url ) {
			return Promise.resolve(
				response(
					401,
					{},
					{
						...FRESH,
						'WWW-Authenticate': `Bearer scope="mcp", resource_metadata="${ product.protected_resource_url }"`,
					}
				)
			);
		}
		if ( url === product.authorization_server_url ) {
			return Promise.resolve(
				response(
					200,
					{
						issuer: product.issuer,
						authorization_endpoint:
							'https://site.example/wp-admin/admin.php?page=shaped-kit-authorize',
						token_endpoint:
							'https://site.example/wp-json/shaped-kit/v1/oauth/token',
					},
					FRESH
				)
			);
		}
		return Promise.resolve(
			response( 200, { resource: product.expected_resource }, FRESH )
		);
	} );

const failures = ( result ) =>
	Object.fromEntries(
		result.steps.map( ( item ) => [ item.key, item.guidanceKey ] )
	);

describe( 'testDiscovery', () => {
	test( 'walks the chain without cookies, with the credential as a header only', async () => {
		const fetchImpl = site();
		const result = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
			mustBeFresh: true,
		} );

		expect( result.passed ).toBe( true );
		expect( result.steps.map( ( item ) => item.key ) ).toEqual( [
			'challenge',
			'protected_resource_header',
			'protected_resource_path',
			'authorization_server',
		] );
		for ( const [ url, options ] of fetchImpl.mock.calls ) {
			expect( options.credentials ).toBe( 'omit' );
			expect( options.headers[ 'X-Shaped-Kit-Browser-Discovery' ] ).toBe(
				CREDENTIAL
			);
			expect( url ).not.toContain( CREDENTIAL );
		}
	} );

	test( 'follows the metadata URL the challenge names, and refuses a different one', async () => {
		const elsewhere = 'https://cdn.example/metadata';
		const fetchImpl = site( {
			[ product.canonical_url ]: () =>
				Promise.resolve(
					response(
						401,
						{},
						{
							...FRESH,
							'WWW-Authenticate': `Bearer resource_metadata="${ elsewhere }"`,
						}
					)
				),
		} );
		const result = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
		} );

		expect( failures( result ).challenge ).toBe( 'wrong_metadata_url' );
		expect( fetchImpl.mock.calls.map( ( [ url ] ) => url ) ).toContain(
			elsewhere
		);
	} );

	test( 'the issuer must match exactly and the endpoints must share its origin', async () => {
		const answer = ( body ) =>
			site( {
				[ product.authorization_server_url ]: () =>
					Promise.resolve( response( 200, body, FRESH ) ),
			} );
		const good = {
			issuer: product.issuer,
			authorization_endpoint:
				'https://site.example/wp-admin/admin.php?page=shaped-kit-authorize',
			token_endpoint:
				'https://site.example/wp-json/shaped-kit/v1/oauth/token',
		};
		const run = async ( body ) =>
			failures(
				await testDiscovery( product, CREDENTIAL, {
					fetchImpl: answer( body ),
				} )
			).authorization_server;

		expect( await run( good ) ).toBe( null );
		// Same origin, other issuer string: the client would reject the document (MCP spec).
		expect( await run( { ...good, issuer: 'https://site.example' } ) ).toBe(
			'wrong_issuer'
		);
		expect(
			await run( {
				...good,
				token_endpoint:
					'https://other.example/wp-json/shaped-kit/v1/oauth/token',
			} )
		).toBe( 'wrong_issuer' );
		expect(
			await run( {
				...good,
				authorization_endpoint:
					'https://other.example/wp-admin/admin.php',
			} )
		).toBe( 'wrong_issuer' );

		const broken = { ...product, issuer: 'not a url' };
		const unparsable = await testDiscovery( broken, CREDENTIAL, {
			fetchImpl: answer( {
				issuer: 'not a url',
				authorization_endpoint: 'nope',
				token_endpoint: 'nope',
			} ),
		} );
		expect( failures( unparsable ).authorization_server ).toBe(
			'wrong_issuer'
		);
	} );

	test( 'a 401 without the header, a wrong resource and a wrong issuer each say so', async () => {
		const fetchImpl = site( {
			[ product.canonical_url ]: () =>
				Promise.resolve( response( 401, {}, FRESH ) ),
			[ product.path_inserted_resource_url ]: () =>
				Promise.resolve(
					response(
						200,
						{ resource: 'https://other.example/mcp' },
						FRESH
					)
				),
			[ product.authorization_server_url ]: () =>
				Promise.resolve(
					response(
						200,
						{
							issuer: 'http://site.example',
							authorization_endpoint: 'http://site.example/a',
							token_endpoint: 'http://site.example/t',
						},
						FRESH
					)
				),
		} );
		const result = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
			mustBeFresh: true,
		} );

		expect( failures( result ) ).toEqual( {
			challenge: 'missing_challenge',
			protected_resource_header: null,
			protected_resource_path: 'wrong_resource',
			authorization_server: 'wrong_issuer',
		} );
		// One sentence per failure, and the one that matches its cause.
		const path = result.steps.find(
			( item ) => item.key === 'protected_resource_path'
		);
		expect( path.message ).toBe( guidance.wrong_resource );
	} );

	test( 'a blocked or non-JSON document is "blocked", not "wrong resource"', async () => {
		const fetchImpl = site( {
			[ product.path_inserted_resource_url ]: () =>
				Promise.resolve( response( 403, null ) ),
		} );
		const result = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
		} );
		const path = result.steps.find(
			( item ) => item.key === 'protected_resource_path'
		);

		expect( path.guidanceKey ).toBe( 'metadata_blocked' );
		expect( path.message ).toBe( guidance.metadata_blocked );
	} );

	test( 'while OAuth is off, a cached answer fails; while on, the normal max-age passes', async () => {
		const cachedAnswer = () =>
			Promise.resolve(
				response(
					200,
					{ resource: product.expected_resource },
					{ 'Cache-Control': 'max-age=300' }
				)
			);
		const fetchImpl = site( {
			[ product.path_inserted_resource_url ]: cachedAnswer,
		} );

		const off = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
			mustBeFresh: true,
		} );
		expect( failures( off ).protected_resource_path ).toBe(
			'cached_answer'
		);

		const on = await testDiscovery( product, CREDENTIAL, { fetchImpl } );
		expect( on.passed ).toBe( true );

		const aged = site( {
			[ product.authorization_server_url ]: () =>
				Promise.resolve(
					response(
						200,
						{
							issuer: product.issuer,
							authorization_endpoint: `${ product.issuer }/a`,
							token_endpoint: `${ product.issuer }/t`,
						},
						{ ...FRESH, Age: '42' }
					)
				),
		} );
		const withAge = await testDiscovery( product, CREDENTIAL, {
			fetchImpl: aged,
		} );
		expect( failures( withAge ).authorization_server ).toBe(
			'cached_answer'
		);
	} );

	test( 'a timeout and a network error are reported without rejecting', async () => {
		const fetchImpl = site( {
			[ product.canonical_url ]: () =>
				Promise.reject(
					Object.assign( new Error( 'slow' ), { name: 'AbortError' } )
				),
			[ product.authorization_server_url ]: () =>
				Promise.reject( new TypeError( 'Failed to fetch' ) ),
		} );
		const result = await testDiscovery( product, CREDENTIAL, {
			fetchImpl,
		} );

		expect( failures( result ).challenge ).toBe( 'timeout' );
		// The test page runs on another origin, where a failed read is inconclusive, never "passed".
		expect( failures( result ).authorization_server ).toBe(
			'cross_origin_unreadable'
		);

		const local = {
			...product,
			authorization_server_url: `${ window.location.origin }/wp-json/shaped-kit/v1/oauth/.well-known/openid-configuration`,
		};
		const sameOrigin = await testDiscovery( local, CREDENTIAL, {
			fetchImpl: site( {
				[ local.authorization_server_url ]: () =>
					Promise.reject( new TypeError( 'Failed to fetch' ) ),
			} ),
		} );
		expect( failures( sameOrigin ).authorization_server ).toBe(
			'blocked_before_wordpress'
		);
	} );
} );

describe( 'runDiscovery', () => {
	const second = {
		...product,
		slug: 'second',
		canonical_url: 'https://site.example/wp-json/second/mcp',
		expected_resource: 'https://site.example/wp-json/second/mcp',
		protected_resource_url:
			'https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/second',
		path_inserted_resource_url:
			'https://site.example/.well-known/oauth-protected-resource/wp-json/second/mcp',
	};

	// Both products answered correctly; records the order requests start and end in.
	const twoProducts = () => {
		const log = [];
		const fetchImpl = jest.fn( ( url ) => {
			const target = url.includes( 'second' ) ? second : product;
			log.push( `start ${ url }` );
			let answer;
			if ( url === target.canonical_url ) {
				answer = response(
					401,
					{},
					{
						...FRESH,
						'WWW-Authenticate': `Bearer resource_metadata="${ target.protected_resource_url }"`,
					}
				);
			} else if ( url === product.authorization_server_url ) {
				answer = response(
					200,
					{
						issuer: product.issuer,
						authorization_endpoint: `${ product.issuer }/a`,
						token_endpoint: `${ product.issuer }/t`,
					},
					FRESH
				);
			} else {
				answer = response(
					200,
					{ resource: target.expected_resource },
					FRESH
				);
			}
			return new Promise( ( resolve ) =>
				setTimeout( () => {
					log.push( `end ${ url }` );
					resolve( answer );
				}, 1 )
			);
		} );
		return { log, fetchImpl };
	};

	afterEach( () => {
		clearDiscoveryPass();
		jest.clearAllMocks();
	} );

	test( 'tests products one after another, never two requests at once (E346)', async () => {
		runOauthDiscoveryTest.mockResolvedValue( {
			credential: CREDENTIAL,
			expires_in: 120,
			oauth_enabled: false,
			products: [ product, second ],
		} );
		const { log, fetchImpl } = twoProducts();
		const result = await runDiscovery( { fetchImpl } );

		expect( result.passed ).toBe( true );
		for ( let i = 0; i < log.length; i += 2 ) {
			expect( log[ i ] ).toMatch( /^start / );
			expect( log[ i + 1 ] ).toBe( log[ i ].replace( 'start', 'end' ) );
		}
	} );

	test( 'a full pass is kept, announced, and expires before the credential', async () => {
		const listener = jest.fn();
		window.addEventListener( DISCOVERY_EVENT, listener );
		runOauthDiscoveryTest.mockResolvedValue( {
			credential: CREDENTIAL,
			expires_in: 120,
			oauth_enabled: false,
			products: [ product ],
		} );
		const now = jest.spyOn( Date, 'now' ).mockReturnValue( 1000000 );

		await runDiscovery( { fetchImpl: site() } );
		expect( discoveryPass() ).toBe( CREDENTIAL );
		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( window.shapedKitBrowserDiscovery ).toBeUndefined();

		now.mockReturnValue( 1000000 + 115 * 1000 );
		expect( discoveryPass() ).toBe( '' );
		now.mockRestore();
		window.removeEventListener( DISCOVERY_EVENT, listener );
	} );

	test( 'while OAuth is off it requires uncached answers; while on, the normal cache headers pass', async () => {
		const cachedSite = site( {
			[ product.path_inserted_resource_url ]: () =>
				Promise.resolve(
					response(
						200,
						{ resource: product.expected_resource },
						{ 'Cache-Control': 'max-age=300' }
					)
				),
		} );
		const answer = {
			credential: CREDENTIAL,
			expires_in: 120,
			products: [ product ],
		};

		runOauthDiscoveryTest.mockResolvedValueOnce( {
			...answer,
			oauth_enabled: false,
		} );
		expect(
			( await runDiscovery( { fetchImpl: cachedSite } ) ).passed
		).toBe( false );

		runOauthDiscoveryTest.mockResolvedValueOnce( {
			...answer,
			oauth_enabled: true,
		} );
		expect(
			( await runDiscovery( { fetchImpl: cachedSite } ) ).passed
		).toBe( true );
	} );

	test( 'a partial pass is not kept', async () => {
		runOauthDiscoveryTest.mockResolvedValue( {
			credential: CREDENTIAL,
			expires_in: 120,
			oauth_enabled: false,
			products: [ product ],
		} );
		const result = await runDiscovery( {
			fetchImpl: site( {
				[ product.canonical_url ]: () =>
					Promise.resolve( response( 401, {}, FRESH ) ),
			} ),
		} );

		expect( result.passed ).toBe( false );
		expect( discoveryPass() ).toBe( '' );
	} );

	test( 'with no switched-on product it says so instead of never passing silently', async () => {
		runOauthDiscoveryTest.mockResolvedValue( {
			credential: CREDENTIAL,
			expires_in: 120,
			products: [],
		} );
		const result = await runDiscovery( { fetchImpl: site() } );

		expect( result ).toEqual( {
			passed: false,
			results: [],
			guidanceKey: 'no_product',
		} );
	} );
} );
