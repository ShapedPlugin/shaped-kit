/**
 * Tests for the connect panel, mounted for real with the REST client mocked.
 *
 * Risks covered: text that does not match what was typed or created, a snippet for a product that is
 * off, a button that tries to create a password where WordPress will not, a failure that looks like
 * success, and a self-signed-certificate setting switched on for a real site. Sign-in first: a password
 * leaking into a sign-in setup, sign-in offered to an app that cannot complete it here, a local-site
 * warning on an app that runs on this computer, and a first-call watch that polls without being asked
 * or outlives the panel.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import ConnectPanel, {
	hostMessage,
	isLocalSite,
	isPrivateHost,
	utcText,
} from './ConnectPanel';
import {
	createAppPassword,
	fetchOauthSettings,
	revokeAppPasswords,
} from './api';
import { testConnection } from './connectionTest';
import { watchFirstCall } from './firstCall';
import { savePassword, storageKeyFor } from './passwordStore';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	createAppPassword: jest.fn(),
	revokeAppPasswords: jest.fn(),
	fetchOauthSettings: jest.fn(),
} ) );

jest.mock( './discoveryTest', () => ( {
	guidance: {
		no_product: 'Switch on a product first.',
		ai_bot_limitation: 'This browser test cannot detect AI-bot or IP blocking.',
	},
	runDiscovery: jest.fn(),
} ) );

import { runDiscovery } from './discoveryTest';

// The watcher has its own tests; here only its wiring is checked. The prompt stays real.
jest.mock( './firstCall', () => ( {
	...jest.requireActual( './firstCall' ),
	watchFirstCall: jest.fn(),
} ) );

// Only the network call is replaced; the pure helpers (tone, header summary) stay real.
jest.mock( './connectionTest', () => ( {
	...jest.requireActual( './connectionTest' ),
	testConnection: jest.fn(),
} ) );

// The tool tester has its own tests. Here it only has to be given the right things.
jest.mock( './ToolTester', () => {
	const { createElement } = require( 'react' );

	return {
		__esModule: true,
		default: ( props ) =>
			createElement( 'div', {
				'data-testid': 'tool-tester',
				'data-products': props.products
					.map( ( p ) => p.slug )
					.join( ',' ),
				'data-username': props.username,
				'data-password': props.password,
			} ),
	};
} );

let container;
let root;

const product = ( overrides = {} ) => ( {
	slug: 'location-weather',
	name: 'Location Weather',
	enabled: true,
	endpoint_url: 'https://site.test/wp-json/location-weather/mcp',
	...overrides,
} );

const overview = ( overrides = {} ) => ( {
	products: [ product() ],
	app_password: {
		available: true,
		reason: '',
		user_login: 'admin',
		manage_url: 'https://site.test/wp-admin/profile.php',
	},
	...overrides,
} );

const render = async ( data, props = {} ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <ConnectPanel overview={ data } { ...props } /> );
	} );
};

const settle = async () => act( async () => {} );
const button = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		pattern.test( b.textContent )
	);
const snippet = () => container.querySelector( 'pre code' )?.textContent;
const passwordInput = () =>
	container.querySelector( '.shaped-kit-password input' );
const usernameInput = () =>
	container.querySelector( '.shaped-kit-credentials input' );

/** Type into a controlled React input. */
const type = async ( input, value ) => {
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
};

const HOUR = 60 * 60 * 1000;

beforeEach( () => {
	window.localStorage.clear();
	window.sessionStorage.clear();
	createAppPassword.mockReset();
	revokeAppPasswords.mockReset();
	fetchOauthSettings.mockReset();
	// The password setups below run with sign-in off, as a site starts.
	fetchOauthSettings.mockResolvedValue( { enabled: false, products: {} } );
	runDiscovery.mockReset();
	testConnection.mockReset();
	watchFirstCall.mockReset();
} );

describe( 'hosted OAuth clients', () => {
	// The server's canonical address differs from the product's own one here, as it can on a real site.
	const CANONICAL = 'https://home.example.com/wp-json/location-weather/mcp';
	const settings = ( enabled = true, canonical = CANONICAL ) => ( {
		enabled,
		products: {
			'location-weather': {
				name: 'Location Weather',
				canonical_url: canonical,
			},
		},
	} );
	const openTab = async ( label ) => {
		const tab = [ ...container.querySelectorAll( '[role="tab"]' ) ].find(
			( node ) => label.test( node.textContent )
		);
		await act( async () => tab.click() );
		await settle();
	};

	test( 'show only the canonical URL, no password controls, and the Claude address range', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );

		await openTab( /Claude \(web and mobile\)/ );
		expect( container.querySelector( '.shaped-kit-credentials' ) ).toBeNull();
		expect( snippet() ).toContain( `URL: ${ CANONICAL }` );
		expect( snippet() ).not.toContain( product().endpoint_url );
		expect( container.textContent ).toContain( '160.79.104.0/21' );
		expect( container.textContent ).toContain( 'Claude-User' );
		expect( container.textContent ).not.toContain( 'OAuth is off' );
		expect( container.textContent ).not.toContain( 'local or private' );

		await openTab( /ChatGPT/ );
		expect( snippet() ).toContain( `URL: ${ CANONICAL }` );
		expect( container.textContent ).not.toContain( '160.79.104.0/21' );
	} );

	// E354: a host firewall can drop Claude's sign-in agent before WordPress runs; the tab must name it
	// and lead to a client that connects from the owner's own computer.
	test( 'name both Claude user agents and offer Claude Desktop when a host blocks Claude', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );

		await openTab( /Claude \(web and mobile\)/ );
		expect( container.textContent ).toContain( 'python-httpx' );
		expect( container.textContent ).toContain( 'Claude-User' );
		expect( container.textContent ).toContain( 'Couldn’t register' );
		expect( container.textContent ).toContain(
			'allow both user agents for /wp-json/.'
		);
		expect( container.textContent ).not.toContain(
			'If your CDN blocks AI bots'
		);

		await act( async () => button( /Set up Claude Desktop/ ).click() );
		const selected = container.querySelector(
			'[role="tab"][aria-selected="true"]'
		);
		expect( selected.textContent ).toBe( 'Claude Desktop' );
		expect(
			container.querySelector( '.shaped-kit-credentials' )
		).not.toBeNull();
		expect( button( /Set up Claude Desktop/ ) ).toBeUndefined();
	} );

	test( 'keep the Claude names and the Desktop fallback out of the ChatGPT tab', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );

		await openTab( /ChatGPT/ );
		expect( container.textContent ).not.toContain( 'python-httpx' );
		expect( container.textContent ).not.toContain( 'Claude-User' );
		expect( container.textContent ).toContain(
			'If your CDN blocks AI bots'
		);
		expect( button( /Set up Claude Desktop/ ) ).toBeUndefined();
	} );

	test( 'still open the Claude Desktop tab when application passwords are unavailable', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render(
			overview( {
				app_password: {
					available: false,
					reason: 'site_disabled',
					user_login: 'admin',
					manage_url: 'https://site.test/wp-admin/profile.php',
				},
			} )
		);

		await openTab( /Claude \(web and mobile\)/ );
		await act( async () => button( /Set up Claude Desktop/ ).click() );
		const selected = container.querySelector(
			'[role="tab"][aria-selected="true"]'
		);
		expect( selected.textContent ).toBe( 'Claude Desktop' );
		expect( button( /Create application password/ ).disabled ).toBe( true );
	} );

	// E354, plan O4.11e: the server's record of Claude's last sign-in, the stop it concludes, and the host message.
	describe( 'last Claude sign-in attempt', () => {
		const NOW = Math.floor( Date.now() / 1000 );
		const traced = ( steps, stop = '', since = null, enabled = true ) => ( {
			...settings( enabled ),
			claude_trace: {
				steps: {
					challenge: null,
					resource: null,
					server: null,
					token: null,
					tool: null,
					...steps,
				},
				stop,
				since,
			},
		} );
		const rows = () =>
			[ ...container.querySelectorAll( '.shaped-kit-result' ) ].map(
				( row ) =>
					row.className.replace(
						'shaped-kit-result shaped-kit-result-',
						''
					)
			);
		const hostText = () =>
			[ ...container.querySelectorAll( '.shaped-kit-snippet' ) ]
				.find( ( node ) =>
					node.textContent.includes( 'Message for your host' )
				)
				?.querySelector( 'pre code' )?.textContent;

		test( 'mark the missing sign-in step, warn, and copy the host message', async () => {
			const writeText = jest.fn().mockResolvedValue();
			Object.assign( navigator, { clipboard: { writeText } } );
			fetchOauthSettings.mockResolvedValue(
				traced(
					{ challenge: NOW - 121, resource: NOW - 120 },
					'server',
					NOW - 120
				)
			);
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );

			expect( container.textContent ).toContain(
				'Last Claude sign-in attempt'
			);
			expect( rows() ).toEqual( [ 'good', 'good', 'bad', 'off', 'off' ] );
			const alert = [
				...container.querySelectorAll( '[role="alert"]' ),
			].find( ( node ) =>
				node.textContent.includes(
					'stopped before reading the sign-in settings'
				)
			);
			expect( alert.textContent ).toContain( 'python-httpx' );

			const text = hostText();
			expect( text ).toBe(
				hostMessage( 'home.example.com', 'server', NOW - 120 )
			);
			expect( text ).toContain( 'home.example.com' );
			expect( text ).toContain( 'Blocked user agent: python-httpx' );
			expect( text ).toContain( utcText( NOW - 120 ) );
			// Every request the AI app's servers send lands under /wp-json/ (plan O4.12), so that is all to ask for.
			expect( text ).toContain( 'Path to allow: /wp-json/*\n' );
			expect( text ).not.toContain( '.well-known' );
			expect( text ).not.toContain( 'rest_route' );
			expect( alert.textContent ).toContain( 'on /wp-json/' );

			await act( async () => button( /Copy message/ ).click() );
			expect( writeText ).toHaveBeenCalledWith( text );
			expect( button( /^Copied$/ ) ).toBeDefined();
		} );

		test( 'name the tool-call agent when tool calls never arrived', async () => {
			fetchOauthSettings.mockResolvedValue(
				traced(
					{
						challenge: NOW - 400,
						resource: NOW - 399,
						server: NOW - 398,
						token: NOW - 300,
					},
					'tool',
					NOW - 300
				)
			);
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );

			expect( rows() ).toEqual( [
				'good',
				'good',
				'good',
				'good',
				'bad',
			] );
			expect( container.textContent ).toContain(
				'tool calls never reached WordPress'
			);
			expect( hostText() ).toContain( 'Blocked user agent: Claude-User' );
		} );

		test( 'show a quiet timeline, no warning and no message, when nothing stopped', async () => {
			fetchOauthSettings.mockResolvedValue(
				traced( {
					challenge: NOW - 50,
					resource: NOW - 49,
					server: NOW - 48,
					token: NOW - 40,
					tool: NOW - 39,
				} )
			);
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );

			expect( rows() ).toEqual( [
				'good',
				'good',
				'good',
				'good',
				'good',
			] );
			expect( container.textContent ).not.toContain(
				'probably blocking'
			);
			expect( hostText() ).toBeUndefined();
			expect( button( /Copy message/ ) ).toBeUndefined();
		} );

		test( 'say that nothing arrived when no step was recorded', async () => {
			fetchOauthSettings.mockResolvedValue( traced( {} ) );
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );

			expect( container.textContent ).toContain(
				'No Claude sign-in reached this site'
			);
			expect( rows() ).toEqual( [] );
			expect( hostText() ).toBeUndefined();
		} );

		test( 'never show the trace in the ChatGPT tab or while OAuth is off', async () => {
			fetchOauthSettings.mockResolvedValue(
				traced( { resource: NOW - 120 }, 'server', NOW - 120 )
			);
			await render( overview() );
			await openTab( /ChatGPT/ );
			expect( container.textContent ).not.toContain(
				'Last Claude sign-in attempt'
			);
			expect( hostText() ).toBeUndefined();

			act( () => root.unmount() );
			container.remove();
			fetchOauthSettings.mockResolvedValue(
				traced( { resource: NOW - 120 }, 'server', NOW - 120, false )
			);
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );
			expect( container.textContent ).not.toContain(
				'Last Claude sign-in attempt'
			);
		} );

		test( 'Check again reads the record from the server again', async () => {
			fetchOauthSettings
				.mockResolvedValueOnce( traced( {} ) )
				.mockResolvedValueOnce(
					traced( { resource: NOW - 120 }, 'server', NOW - 120 )
				);
			await render( overview() );
			await openTab( /Claude \(web and mobile\)/ );
			expect( container.textContent ).toContain(
				'No Claude sign-in reached this site'
			);

			await act( async () => button( /Check again/ ).click() );
			await settle();

			expect( fetchOauthSettings ).toHaveBeenCalledTimes( 2 );
			expect( rows() ).toEqual( [ 'off', 'good', 'bad', 'off', 'off' ] );
		} );

		test( 'write the time of the stop in UTC', () => {
			expect( utcText( 1796787877 ) ).toBe( '2026-12-09 03:44:37 UTC' );
		} );
	} );

	test( 'warn that a local or private site address can never be reached, and keep the test', async () => {
		fetchOauthSettings.mockResolvedValue(
			settings( true, 'https://smart-store.local/wp-json/location-weather/mcp' )
		);
		await render( overview() );
		await openTab( /ChatGPT/ );

		const alert = [ ...container.querySelectorAll( '[role="alert"]' ) ].find(
			( node ) => node.textContent.includes( 'local or private' )
		);
		expect( alert ).toBeDefined();
		expect( button( /Test discovery/ ) ).toBeDefined();
	} );

	test( 'never fall back to the product URL when the canonical one cannot be read', async () => {
		fetchOauthSettings.mockRejectedValue( new Error( 'offline' ) );
		await render( overview() );
		await openTab( /Claude \(web and mobile\)/ );

		expect( container.textContent ).toContain( 'described: offline' );
		expect( container.textContent ).not.toContain( product().endpoint_url );
	} );

	test( 'say when OAuth is off, offer OAuth navigation, and keep the discovery test next to Copy URL', async () => {
		fetchOauthSettings.mockResolvedValue( settings( false ) );
		const onNavigateTab = jest.fn();
		await render( overview(), { onNavigateTab } );
		await openTab( /Claude \(web and mobile\)/ );

		expect( container.textContent ).toContain( 'OAuth is off' );
		expect( button( /Test discovery/ ) ).toBeDefined();
		expect(
			container
				.querySelector( '.shaped-kit-snippet-actions' )
				.textContent
		).toContain( 'Test discovery' );

		await act( async () => button( /Open OAuth settings/ ).click() );
		expect( onNavigateTab ).toHaveBeenCalledWith( 'oauth' );
	} );

	test( 'run the discovery test and show each step once', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		runDiscovery.mockResolvedValue( {
			passed: false,
			guidanceKey: null,
			results: [
				{
					slug: 'location-weather',
					name: 'Location Weather',
					passed: false,
					steps: [
						{ key: 'challenge', ok: true, message: 'Challenge fine.' },
						{
							key: 'authorization_server',
							ok: false,
							message: 'Metadata blocked.',
							guidanceKey: 'metadata_blocked',
						},
					],
				},
			],
		} );
		await render( overview() );
		await openTab( /Claude \(web and mobile\)/ );
		await act( async () => button( /Test discovery/ ).click() );
		await settle();

		expect( runDiscovery ).toHaveBeenCalledTimes( 1 );
		expect( container.textContent.split( 'Metadata blocked.' ) ).toHaveLength( 2 );
		expect( container.textContent ).not.toContain( 'Discovery passed' );
		expect( window.shapedKitBrowserDiscovery ).toBeUndefined();
	} );

	test( 'explain a run with no switched-on product', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		runDiscovery.mockResolvedValue( {
			passed: false,
			guidanceKey: 'no_product',
			results: [],
		} );
		await render( overview() );
		await openTab( /Claude \(web and mobile\)/ );
		await act( async () => button( /Test discovery/ ).click() );
		await settle();

		expect( container.textContent ).toContain( 'Switch on a product first.' );
	} );
} );

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = undefined;
	}
} );

describe( 'isPrivateHost', () => {
	test.each( [
		[ 'https://smart-store.local/wp-json/x', true ],
		[ 'http://localhost:10003/x', true ],
		[ 'https://app.localhost/x', true ],
		[ 'https://site.test/x', true ],
		[ 'https://site.example/x', true ],
		[ 'https://site.invalid/x', true ],
		[ 'https://wp.internal/x', true ],
		[ 'https://nas.home.arpa/x', true ],
		[ 'https://intranet/x', true ],
		[ 'https://site.local./x', true ],
		[ 'http://127.0.0.1/x', true ],
		[ 'http://0x7f.1/x', true ],
		[ 'http://0.0.0.0/x', true ],
		[ 'http://10.1.2.3/x', true ],
		[ 'http://100.64.0.1/x', true ],
		[ 'http://100.127.255.255/x', true ],
		[ 'http://169.254.1.1/x', true ],
		[ 'http://172.16.0.1/x', true ],
		[ 'http://172.31.255.255/x', true ],
		[ 'http://192.168.1.10/x', true ],
		[ 'http://[::1]/x', true ],
		[ 'http://[::]/x', true ],
		[ 'http://[fd12:3456::1]/x', true ],
		[ 'http://[fc00::1]/x', true ],
		[ 'http://[fe80::1]/x', true ],
		[ 'https://example.com/x', false ],
		[ 'https://mahbubs.example.com/x', false ],
		[ 'https://local.example.com/x', false ],
		[ 'https://test.example.com/x', false ],
		[ 'https://notlocalhost.com/x', false ],
		[ 'https://mylocal/x', true ],
		[ 'http://8.8.8.8/x', false ],
		[ 'http://100.63.255.255/x', false ],
		[ 'http://100.128.0.1/x', false ],
		[ 'http://172.15.255.255/x', false ],
		[ 'http://172.32.0.1/x', false ],
		[ 'http://169.253.1.1/x', false ],
		[ 'http://192.169.1.1/x', false ],
		[ 'http://11.0.0.1/x', false ],
		[ 'http://[2001:db8::1]/x', false ],
		[ 'http://[fe00::1]/x', false ],
		[ 'not a url', false ],
	] )( '%s → %s', ( url, expected ) => {
		expect( isPrivateHost( url ) ).toBe( expected );
	} );
} );

describe( 'isLocalSite', () => {
	test.each( [
		[ 'http://localhost:10003/wp-json/x', false ],
		[ 'https://localhost:10003/wp-json/x', true ],
		[ 'https://127.0.0.1/x', true ],
		[ 'http://127.0.0.1/x', false ],
		[ 'https://mysite.test/x', true ],
		[ 'http://mysite.test/x', false ],
		[ 'https://shop.local/x', true ],
		[ 'http://shop.local/x', false ],
		[ 'https://example.com/x', false ],
		[ 'https://notlocalhost.com/x', false ],
		[ 'https://test.example.com/x', false ],
		[ 'not a url', false ],
		[ '', false ],
	] )( '%s is local: %s', ( url, expected ) => {
		expect( isLocalSite( url ) ).toBe( expected );
	} );
} );

test( 'it starts with the signed-in username, placeholders for the password, and the Claude Code text', async () => {
	await render( overview() );

	expect( usernameInput().value ).toBe( 'admin' );
	expect( passwordInput().value ).toBe( '' );
	expect( passwordInput().type ).toBe( 'password' );
	expect( snippet() ).toContain( 'claude mcp add' );
	expect( snippet() ).toContain( '<your-application-password>' );
} );

test( 'typing a password fills the text in, and Show reveals the field', async () => {
	await render( overview() );

	await type( passwordInput(), 'abcd efgh ijkl mnop qrst uvwx' );

	expect( snippet() ).not.toContain( '<your-application-password>' );
	expect( snippet() ).toContain( 'abcdefghijklmnopqrstuvwx' );

	await act( async () => button( /Show/ ).click() );
	expect( passwordInput().type ).toBe( 'text' );
} );

test( 'creating a password fills both fields, says it is shown once, and the text matches', async () => {
	createAppPassword.mockResolvedValueOnce( {
		username: 'admin',
		password: 'abcd efgh ijkl mnop qrst uvwx',
		name: 'Shaped Kit MCP',
		uuid: 'u',
	} );
	await render( overview() );

	await act( async () => button( /Create application password/ ).click() );
	await settle();

	expect( passwordInput().value ).toBe( 'abcd efgh ijkl mnop qrst uvwx' );
	expect(
		container.querySelector( '[role="status"]' ).textContent
	).toContain( 'only once' );
	expect( snippet() ).toContain( 'abcdefghijklmnopqrstuvwx' );
} );

test( 'a failed create shows the sentence and fills nothing', async () => {
	createAppPassword.mockRejectedValueOnce( new Error( 'refused' ) );
	await render( overview() );

	await act( async () => button( /Create application password/ ).click() );
	await settle();

	expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
		'described: refused'
	);
	expect( passwordInput().value ).toBe( '' );
	expect( container.querySelector( '[role="status"]' ) ).toBeNull();
	expect( button( /Create application password/ ).disabled ).toBe( false );
} );

test( 'where WordPress will not make one, the button is off, the reason is given and nothing is called', async () => {
	await render(
		overview( {
			app_password: {
				available: false,
				reason: 'site_disabled',
				user_login: 'admin',
				manage_url: 'https://site.test/wp-admin/profile.php',
			},
		} )
	);

	const create = button( /Create application password/ );
	expect( create.disabled ).toBe( true );
	expect( container.textContent ).toContain( 'needs HTTPS' );

	await act( async () => create.click() );
	expect( createAppPassword ).not.toHaveBeenCalled();
	expect(
		[ ...container.querySelectorAll( 'a' ) ].find( ( a ) =>
			/Manage passwords/.test( a.textContent )
		).href
	).toBe( 'https://site.test/wp-admin/profile.php' );
} );

test( 'only products that are on go into the text', async () => {
	await render(
		overview( {
			products: [
				product(),
				product( {
					slug: 'real-testimonials',
					name: 'Real Testimonials',
					enabled: false,
					endpoint_url:
						'https://site.test/wp-json/real-testimonials/mcp',
				} ),
			],
		} )
	);

	expect( snippet() ).toContain( 'location-weather' );
	expect( snippet() ).not.toContain( 'real-testimonials' );
} );

test( 'with nothing switched on there is no snippet and no copy button', async () => {
	await render( overview( { products: [ product( { enabled: false } ) ] } ) );

	expect( snippet() ).toBeUndefined();
	expect( button( /Copy snippet/ ) ).toBeUndefined();
	expect( container.textContent ).toContain( 'Turn on a product above' );
} );

test( 'choosing a client changes the text, and Copy puts exactly that text on the clipboard', async () => {
	const writeText = jest.fn( () => Promise.resolve() );
	Object.assign( navigator, { clipboard: { writeText } } );
	await render( overview() );

	const cursorTab = [ ...container.querySelectorAll( '[role="tab"]' ) ].find(
		( tab ) => /Cursor/.test( tab.textContent )
	);
	await act( async () => cursorTab.click() );
	expect( snippet() ).toContain( '"mcpServers"' );
	expect( snippet() ).toContain( '"type": "http"' );

	await act( async () => button( /Copy snippet/ ).click() );

	expect( writeText ).toHaveBeenCalledWith( snippet() );
	expect( container.textContent ).toContain( 'Copied' );
} );

test( 'a file-based client downloads a Kit-named file and is told to merge it and delete it', async () => {
	jest.useFakeTimers();
	const createObjectURL = jest.fn( () => 'blob:mock-url' );
	const revokeObjectURL = jest.fn();
	window.URL.createObjectURL = createObjectURL;
	window.URL.revokeObjectURL = revokeObjectURL;
	let downloaded = '';
	const clickSpy = jest
		.spyOn( HTMLAnchorElement.prototype, 'click' )
		.mockImplementation( function () {
			downloaded = this.download;
		} );

	await render( overview() );

	// The default client is set up by command: no file to download.
	expect( button( /Download as file/ ) ).toBeUndefined();

	// A client with a configuration file.
	const desktopTab = [ ...container.querySelectorAll( '[role="tab"]' ) ].find(
		( tab ) => /Claude Desktop/.test( tab.textContent )
	);
	await act( async () => desktopTab.click() );
	const download = button( /Download as file/ );
	expect( download ).toBeDefined();
	const note = container.querySelector( '.shaped-kit-download-note' ).textContent;
	expect( note ).toMatch( /Merge them into/ );
	expect( note ).toMatch( /delete it once merged/ );

	await act( async () => download.click() );

	expect( createObjectURL ).toHaveBeenCalled();
	expect( downloaded ).toMatch( /^shaped-kit-[a-z-]+-mcp\.json$/ );
	expect( revokeObjectURL ).not.toHaveBeenCalled();
	jest.advanceTimersByTime( 1000 );
	expect( revokeObjectURL ).toHaveBeenCalledWith( 'blob:mock-url' );

	clickSpy.mockRestore();
	jest.useRealTimers();
} );

test( 'on a local HTTPS site the self-signed option is already ticked, on plain HTTP or a real site it is not', async () => {
	const desktop = () =>
		[ ...container.querySelectorAll( '[role="tab"]' ) ].find( ( t ) =>
			/Claude Desktop/.test( t.textContent )
		);

	// Local HTTPS: ticked by default.
	await render(
		overview( {
			products: [
				product( { endpoint_url: 'https://localhost:10003/m' } ),
			],
		} )
	);
	await act( async () => desktop().click() );
	expect( container.querySelector( '.shaped-kit-check input' ).checked ).toBe(
		true
	);
	expect( snippet() ).toContain( 'NODE_TLS_REJECT_UNAUTHORIZED' );

	act( () => root.unmount() );
	container.remove();

	// Local plain HTTP: not ticked (no TLS certificate to bypass).
	await render(
		overview( {
			products: [
				product( { endpoint_url: 'http://localhost:10003/m' } ),
			],
		} )
	);
	await act( async () => desktop().click() );
	expect( container.querySelector( '.shaped-kit-check input' ).checked ).toBe(
		false
	);
	expect( snippet() ).not.toContain( 'NODE_TLS_REJECT_UNAUTHORIZED' );

	act( () => root.unmount() );
	container.remove();

	// Remote HTTPS site: not ticked.
	await render(
		overview( {
			products: [
				product( { endpoint_url: 'https://example.com/wp-json/m' } ),
			],
		} )
	);
	await act( async () => desktop().click() );
	expect( container.querySelector( '.shaped-kit-check input' ).checked ).toBe(
		false
	);
	expect( snippet() ).not.toContain( 'NODE_TLS_REJECT_UNAUTHORIZED' );
} );

test( 'the self-signed option is offered only for the clients that have it', async () => {
	await render( overview() );

	expect( container.querySelector( '.shaped-kit-check' ) ).toBeNull();

	const gemini = [ ...container.querySelectorAll( '[role="tab"]' ) ].find(
		( t ) => /Gemini CLI/.test( t.textContent )
	);
	await act( async () => gemini.click() );
	expect( container.querySelector( '.shaped-kit-check' ) ).not.toBeNull();
} );

test( 'a second try that fails does not leave the first try\'s "created" notice beside the error', async () => {
	createAppPassword
		.mockResolvedValueOnce( {
			username: 'admin',
			password: 'abcd efgh ijkl mnop qrst uvwx',
			name: 'Shaped Kit MCP',
			uuid: 'u',
		} )
		.mockRejectedValueOnce( new Error( 'refused' ) );
	await render( overview() );

	await act( async () => button( /Create application password/ ).click() );
	await settle();
	expect( container.querySelector( '[role="status"]' ) ).not.toBeNull();

	await act( async () => button( /Create application password/ ).click() );
	await settle();

	expect( container.querySelector( '[role="status"]' ) ).toBeNull();
	expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
} );

test( 'the password field asks the browser not to fill in a saved login', async () => {
	await render( overview() );

	expect( passwordInput().getAttribute( 'autocomplete' ) ).toBe(
		'new-password'
	);
} );

describe( 'Test connection', () => {
	const result = ( product, state, message ) => ( {
		slug: product.slug,
		name: product.name,
		state,
		message,
	} );

	const twoProducts = () =>
		overview( {
			products: [
				product(),
				product( {
					slug: 'real-testimonials',
					name: 'Real Testimonials',
					endpoint_url:
						'https://site.test/wp-json/real-testimonials/mcp',
				} ),
			],
		} );

	test( 'it tests every product that is on with what was typed, and lists each answer in its tone', async () => {
		testConnection.mockImplementation( ( item ) =>
			Promise.resolve(
				item.slug === 'location-weather'
					? result( item, 'ok', 'Connected.' )
					: result( item, 'rejected', 'Not accepted.' )
			)
		);
		await render( twoProducts() );
		await type( passwordInput(), 'abcd efgh ijkl mnop qrst uvwx' );

		await act( async () => button( /Test connection/ ).click() );
		await settle();

		expect( testConnection ).toHaveBeenCalledTimes( 2 );
		expect( testConnection.mock.calls[ 0 ][ 1 ] ).toEqual( {
			username: 'admin',
			password: 'abcd efgh ijkl mnop qrst uvwx',
		} );
		const rows = [ ...container.querySelectorAll( '.shaped-kit-result' ) ];
		expect( rows.map( ( row ) => row.textContent ) ).toEqual( [
			'Location WeatherConnected.',
			'Real TestimonialsNot accepted.',
		] );
		expect( rows[ 0 ].className ).toContain( 'shaped-kit-result-good' );
		expect( rows[ 1 ].className ).toContain( 'shaped-kit-result-bad' );
	} );

	test( 'a "type something first" answer is drawn as a warning, not a failure', async () => {
		testConnection.mockImplementation( ( item ) =>
			Promise.resolve( result( item, 'incomplete', 'Type it first.' ) )
		);
		await render( overview() );

		await act( async () => button( /Test connection/ ).click() );
		await settle();

		expect(
			container.querySelector( '.shaped-kit-result' ).className
		).toContain( 'shaped-kit-result-warn' );
	} );

	test( 'the button is locked while a test runs', async () => {
		let finish;
		testConnection.mockImplementation(
			( item ) =>
				new Promise( ( resolve ) => {
					finish = () =>
						resolve( result( item, 'ok', 'Connected.' ) );
				} )
		);
		await render( overview() );

		await act( async () => button( /Test connection/ ).click() );

		expect( button( /Testing/ ).disabled ).toBe( true );

		await act( async () => finish() );
		await settle();
		expect( button( /Test connection/ ).disabled ).toBe( false );
	} );

	test( 'changing the password clears the old answer', async () => {
		testConnection.mockImplementation( ( item ) =>
			Promise.resolve( result( item, 'ok', 'Connected.' ) )
		);
		await render( overview() );
		await act( async () => button( /Test connection/ ).click() );
		await settle();
		expect(
			container.querySelector( '.shaped-kit-result' )
		).not.toBeNull();

		await type( passwordInput(), 'something else' );

		expect( container.querySelector( '.shaped-kit-result' ) ).toBeNull();
	} );

	test( 'an answer that arrives after the password changed is dropped, and the button is not left locked', async () => {
		let finish;
		testConnection.mockImplementation(
			( item ) =>
				new Promise( ( resolve ) => {
					finish = () =>
						resolve( result( item, 'ok', 'Connected.' ) );
				} )
		);
		await render( overview() );
		await act( async () => button( /Test connection/ ).click() );

		await type( passwordInput(), 'changed meanwhile' );
		await act( async () => finish() );
		await settle();

		expect( container.querySelector( '.shaped-kit-result' ) ).toBeNull();
		expect( button( /Test connection/ ).disabled ).toBe( false );
	} );

	test( 'with nothing switched on there is nothing to test', async () => {
		await render(
			overview( { products: [ product( { enabled: false } ) ] } )
		);

		expect( button( /Test connection/ ) ).toBeUndefined();
	} );

	test( 'renders diagnostic title badge and fix action hint when present', async () => {
		testConnection.mockImplementation( ( item ) =>
			Promise.resolve( {
				slug: item.slug,
				name: item.name,
				state: 'rejected',
				title: 'Invalid or Revoked Credentials',
				message:
					'The username or application password was not accepted.',
				actionHint:
					'Click "Create application password" above to get a fresh password.',
			} )
		);
		await render( overview() );
		await type( passwordInput(), 'wrong-pass' );

		await act( async () => button( /Test connection/ ).click() );
		await settle();

		const badge = container.querySelector( '.shaped-kit-result-badge' );
		expect( badge ).not.toBeNull();
		expect( badge.textContent ).toBe( 'Invalid or Revoked Credentials' );

		const action = container.querySelector( '.shaped-kit-result-action' );
		expect( action ).not.toBeNull();
		expect( action.textContent ).toContain(
			'Click "Create application password" above'
		);
	} );
} );

describe( 'troubleshooting and proactive client tips', () => {
	test( 'shows proactive tip for Claude Code by default, and updates when switching tabs', async () => {
		await render( overview() );

		const tip = container.querySelector( '.shaped-kit-client-tip' );
		expect( tip ).not.toBeNull();
		expect( tip.textContent ).toContain( 'claude mcp remove' );

		// Switch to a client that has no tip
		const codexTab = [
			...container.querySelectorAll( '[role="tab"]' ),
		].find( ( t ) => /Codex/.test( t.textContent ) );
		await act( async () => codexTab.click() );
		expect(
			container.querySelector( '.shaped-kit-client-tip' )
		).toBeNull();

		// Switch to the desktop client, which has a restart tip
		const desktopTab = [
			...container.querySelectorAll( '[role="tab"]' ),
		].find( ( t ) => /Claude Desktop/.test( t.textContent ) );
		await act( async () => desktopTab.click() );
		expect(
			container.querySelector( '.shaped-kit-client-tip' ).textContent
		).toContain( 'Restart required' );
	} );

	test( 'renders the diagnostics banner with link to Diagnostics tab', async () => {
		const onNavigateTab = jest.fn();
		await render( overview(), { onNavigateTab } );

		const banner = container.querySelector(
			'.shaped-kit-diagnostics-banner'
		);
		expect( banner ).not.toBeNull();
		expect( banner.textContent ).toContain(
			'Trouble connecting or got a 401 Unauthorized error?'
		);
		expect( banner.textContent ).toContain(
			'Review web server configuration recipes'
		);

		const btn = banner.querySelector( 'button' );
		expect( btn ).not.toBeNull();
		await act( async () => btn.click() );
		expect( onNavigateTab ).toHaveBeenCalledWith( 'diagnostics' );
	} );
} );

describe( 'Try a tool', () => {
	const tester = () =>
		container.querySelector( '[data-testid="tool-tester"]' );

	test( 'it sits under the connect panel and gets the products that are on, and the typed login', async () => {
		await render(
			overview( {
				products: [
					product(),
					product( {
						slug: 'real-testimonials',
						name: 'Real Testimonials',
						enabled: false,
						endpoint_url:
							'https://site.test/wp-json/real-testimonials/mcp',
					} ),
				],
			} )
		);

		expect( tester() ).not.toBeNull();
		expect(
			container
				.querySelector( '.shaped-kit-connect' )
				.compareDocumentPosition( tester() ) &
				Node.DOCUMENT_POSITION_FOLLOWING
		).toBeTruthy();
		expect( tester().dataset.products ).toBe( 'location-weather' );
		expect( tester().dataset.username ).toBe( 'admin' );
		expect( tester().dataset.password ).toBe( '' );

		await type( passwordInput(), 'abcd efgh ijkl mnop qrst uvwx' );

		expect( tester().dataset.password ).toBe(
			'abcd efgh ijkl mnop qrst uvwx'
		);
	} );

	test( 'with nothing switched on it is given no products', async () => {
		await render(
			overview( { products: [ product( { enabled: false } ) ] } )
		);

		expect( tester().dataset.products ).toBe( '' );
	} );
} );

describe( 'password persistence and cleanup', () => {
	const KEY = 'shaped_kit_app_pass_admin';
	const keep = ( password, msFromNow = HOUR ) =>
		window.localStorage.setItem(
			KEY,
			JSON.stringify( { p: password, e: Date.now() + msFromNow } )
		);
	const stored = () => JSON.parse( window.localStorage.getItem( KEY ) );

	test( 'a refresh keeps the password: it is restored from storage', async () => {
		keep( 'saved-pass-1234' );

		await render( overview() );

		expect( passwordInput().value ).toBe( 'saved-pass-1234' );
		expect( snippet() ).toContain( 'saved-pass-1234' );
		expect( container.textContent ).toContain(
			'Saved in this browser for up to 8 hours'
		);
	} );

	test( 'a saved password that has expired is not restored and is removed', async () => {
		keep( 'too-old', -1000 );

		await render( overview() );

		expect( passwordInput().value ).toBe( '' );
		expect( window.localStorage.getItem( KEY ) ).toBeNull();
		expect( container.textContent ).not.toContain(
			'Saved in this browser'
		);
	} );

	test( 'an old plain-text value from before the time limit is dropped, not trusted', async () => {
		window.localStorage.setItem( KEY, 'plain-old-value' );

		await render( overview() );

		expect( passwordInput().value ).toBe( '' );
		expect( window.localStorage.getItem( KEY ) ).toBeNull();
	} );

	test( 'typing saves it with an expiry no more than 8 hours ahead, and Clear removes it', async () => {
		await render( overview() );

		await type( passwordInput(), 'typed-pass-5678' );
		expect( stored().p ).toBe( 'typed-pass-5678' );
		expect( stored().e - Date.now() ).toBeLessThanOrEqual( 8 * HOUR );
		expect( stored().e - Date.now() ).toBeGreaterThan( 7 * HOUR );

		const clearBtn = button( /Clear/ );
		expect( clearBtn ).toBeDefined();
		await act( async () => clearBtn.click() );

		expect( passwordInput().value ).toBe( '' );
		expect( window.localStorage.getItem( KEY ) ).toBeNull();
		expect( container.textContent ).not.toContain(
			'Saved in this browser'
		);
	} );

	test( 'when the time is up the page forgets it too, without a refresh', async () => {
		jest.useFakeTimers();
		try {
			keep( 'about-to-expire', 1000 );

			await render( overview() );
			expect( passwordInput().value ).toBe( 'about-to-expire' );

			await act( async () => {
				jest.advanceTimersByTime( 1500 );
			} );

			expect( passwordInput().value ).toBe( '' );
			expect( window.localStorage.getItem( KEY ) ).toBeNull();
		} finally {
			jest.useRealTimers();
		}
	} );

	// A client that is already set up holds the password it was given. Making another must leave that one
	// alone (found 2026-10-16: one click revoked the passwords of two set-up clients, and both
	// answered 401). So the call carries a name and nothing else: a second argument would ask for a revoke.
	test( 'creating a password saves it and never asks for the earlier ones to be revoked', async () => {
		createAppPassword.mockResolvedValueOnce( {
			username: 'admin',
			password: 'new-pass-9999',
			name: 'Shaped Kit MCP - Claude Code',
			uuid: 'uuid-1',
			revoked: 0,
		} );

		await render( overview() );

		await act( async () =>
			button( /Create application password/ ).click()
		);
		await settle();

		expect( createAppPassword ).toHaveBeenCalledTimes( 1 );
		expect( createAppPassword ).toHaveBeenCalledWith(
			'Shaped Kit MCP - Claude Code'
		);
		expect( passwordInput().value ).toBe( 'new-pass-9999' );
		expect( stored().p ).toBe( 'new-pass-9999' );
		expect( container.textContent ).not.toContain( 'It replaced' );
	} );

	test( 'the password is named for the client that is selected', async () => {
		createAppPassword.mockResolvedValue( {
			username: 'admin',
			password: 'desk-pass',
			name: 'Shaped Kit MCP - Claude Desktop',
			uuid: 'uuid-2',
			revoked: 0,
		} );

		await render( overview() );
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => /Claude Desktop/.test( tab.textContent ) )
				.click()
		);
		await act( async () =>
			button( /Create application password/ ).click()
		);
		await settle();

		expect( createAppPassword ).toHaveBeenCalledWith(
			'Shaped Kit MCP - Claude Desktop'
		);
	} );

	test( 'the panel says up front that earlier passwords keep working', async () => {
		await render( overview() );

		expect( container.textContent ).toContain(
			'stays valid until you revoke it, so clients you already set up keep working'
		);
		expect( container.textContent ).not.toContain(
			'replaces your earlier Shaped Kit passwords'
		);
	} );

	test( 'revoking calls the route, clears the saved password and says what happened', async () => {
		keep( 'to-be-revoked' );
		revokeAppPasswords.mockResolvedValueOnce( {
			revoked: 5,
			message: '5 Shaped Kit application passwords revoked.',
		} );

		await render( overview() );
		expect( passwordInput().value ).toBe( 'to-be-revoked' );

		const revokeBtn = button( /Revoke all Shaped Kit passwords/ );
		expect( revokeBtn ).toBeDefined();
		await act( async () => revokeBtn.click() );
		await settle();

		expect( revokeAppPasswords ).toHaveBeenCalled();
		expect( passwordInput().value ).toBe( '' );
		expect( window.localStorage.getItem( KEY ) ).toBeNull();
		expect(
			container.querySelector( '[role="status"]' ).textContent
		).toContain( '5 Shaped Kit application passwords revoked.' );
	} );

	test( 'with browser storage blocked the password still works until the page closes', async () => {
		const blocked = jest
			.spyOn( Storage.prototype, 'setItem' )
			.mockImplementation( () => {
				throw new Error( 'blocked' );
			} );
		try {
			await render( overview() );
			await type( passwordInput(), 'memory-only' );

			expect( passwordInput().value ).toBe( 'memory-only' );
			expect( snippet() ).toContain( 'memory-only' );
			expect( container.textContent ).not.toContain(
				'Saved in this browser'
			);
		} finally {
			blocked.mockRestore();
		}
	} );

	test( 'renders Environment & Server Diagnostics with local environment and HTTP', async () => {
		await render(
			overview( {
				environment: {
					type: 'local',
					is_ssl: false,
					app_passwords_available: true,
				},
			} )
		);

		const envSection = container.querySelector(
			'.shaped-kit-environment-check'
		);
		expect( envSection ).not.toBeNull();
		expect( envSection.textContent ).toContain(
			'Environment & Server Diagnostics'
		);
		expect( envSection.textContent ).toContain( 'local' );
		expect( envSection.textContent ).toContain( 'Inactive (HTTP)' );
		expect( envSection.textContent ).toContain( 'Available' );
		expect( envSection.textContent ).toContain( 'Probe via Doctor' );
	} );

	test( 'renders Environment & Server Diagnostics with production HTTPS and disabled passwords', async () => {
		await render(
			overview( {
				environment: {
					type: 'production',
					is_ssl: false,
					app_passwords_available: false,
				},
				app_password: {
					available: false,
					reason: 'site_disabled',
					user_login: 'admin',
				},
			} )
		);

		const envSection = container.querySelector(
			'.shaped-kit-environment-check'
		);
		expect( envSection.textContent ).toContain( 'production' );
		expect( envSection.textContent ).toContain( 'Disabled' );
	} );

	describe( 'Authorization header tile state mapping and aggregation', () => {
		const authTile = () =>
			[ ...container.querySelectorAll( '.shaped-kit-env-item' ) ].find(
				( el ) => el.textContent.includes( 'Authorization Header' )
			);

		test( 'shows Probe via Doctor initially before any test is run', async () => {
			await render( overview() );
			const tile = authTile();
			expect( tile.textContent ).toContain( 'Probe via Doctor' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-neutral' )
			).not.toBeNull();
		} );

		test( 'maps headerStatus passed to Passed to PHP good badge', async () => {
			testConnection.mockResolvedValueOnce( {
				slug: 'location-weather',
				state: 'ok',
				headerStatus: 'passed',
			} );
			await render( overview() );
			await type( passwordInput(), 'valid-pass' );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			const tile = authTile();
			expect( tile.textContent ).toContain( 'Passed to PHP' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-good' )
			).not.toBeNull();
			expect( tile.textContent ).toContain(
				'Web server forwarded credentials to PHP successfully.'
			);
		} );

		test( 'maps host_blocked to Blocked by Host bad badge and blames host config', async () => {
			testConnection.mockResolvedValueOnce( {
				slug: 'location-weather',
				state: 'rejected',
				headerStatus: 'host_blocked',
			} );
			await render( overview() );
			await type( passwordInput(), 'test-pass' );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			const tile = authTile();
			expect( tile.textContent ).toContain( 'Blocked by Host' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-bad' )
			).not.toBeNull();
			expect( tile.textContent ).toContain(
				'Host stripped the header. Fix via .htaccess or nginx config.'
			);
		} );

		test( 'maps intercepted to Blocked Upstream warn badge without blaming host', async () => {
			testConnection.mockResolvedValueOnce( {
				slug: 'location-weather',
				state: 'rejected',
				headerStatus: 'intercepted',
			} );
			await render( overview() );
			await type( passwordInput(), 'test-pass' );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			const tile = authTile();
			expect( tile.textContent ).toContain( 'Blocked Upstream' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-warn' )
			).not.toBeNull();
			expect( tile.textContent ).toContain(
				'Blocked before reaching WordPress'
			);
			expect( tile.textContent ).not.toContain(
				'Host stripped the header'
			);
		} );

		test( 'takes the worst state across multiple products instead of only the last result', async () => {
			const products = [
				product( { slug: 'product-ok', name: 'Product OK' } ),
				product( { slug: 'product-bad', name: 'Product Bad' } ),
			];

			// Product 1 passes, Product 2 is blocked by host -> shows Blocked by Host
			testConnection
				.mockResolvedValueOnce( {
					slug: 'product-ok',
					state: 'ok',
					headerStatus: 'passed',
				} )
				.mockResolvedValueOnce( {
					slug: 'product-bad',
					state: 'rejected',
					headerStatus: 'host_blocked',
				} );

			await render( overview( { products } ) );
			await type( passwordInput(), 'multi-pass' );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			let tile = authTile();
			expect( tile.textContent ).toContain( 'Blocked by Host' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-bad' )
			).not.toBeNull();

			// Reverse order: Product 1 is blocked by host, Product 2 passes -> still shows Blocked by Host
			testConnection
				.mockResolvedValueOnce( {
					slug: 'product-ok',
					state: 'rejected',
					headerStatus: 'host_blocked',
				} )
				.mockResolvedValueOnce( {
					slug: 'product-bad',
					state: 'ok',
					headerStatus: 'passed',
				} );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			tile = authTile();
			expect( tile.textContent ).toContain( 'Blocked by Host' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-bad' )
			).not.toBeNull();

			// Passed + Intercepted -> shows Blocked Upstream
			testConnection
				.mockResolvedValueOnce( {
					slug: 'product-ok',
					state: 'ok',
					headerStatus: 'passed',
				} )
				.mockResolvedValueOnce( {
					slug: 'product-bad',
					state: 'rejected',
					headerStatus: 'intercepted',
				} );

			await act( async () => button( /Test connection/ ).click() );
			await settle();

			tile = authTile();
			expect( tile.textContent ).toContain( 'Blocked Upstream' );
			expect(
				tile.querySelector( '.shaped-kit-env-badge-warn' )
			).not.toBeNull();
		} );
	} );
} );

describe( 'sign-in first', () => {
	const CANONICAL = 'https://home.example.com/wp-json/location-weather/mcp';
	const settings = ( overrides = {} ) => ( {
		enabled: true,
		open_registration: false,
		products: {
			'location-weather': {
				name: 'Location Weather',
				canonical_url: overrides.canonical || CANONICAL,
			},
		},
		...overrides,
	} );
	const openTab = async ( label ) => {
		const tab = [ ...container.querySelectorAll( '[role="tab"]' ) ].find(
			( node ) => label.test( node.textContent )
		);
		await act( async () => tab.click() );
		await settle();
	};
	const credentials = () =>
		container.querySelector( '.shaped-kit-credentials' );
	const privateWarning = () =>
		container.textContent.includes( 'local or private' );

	test( 'Claude Code signs in first, with no password anywhere, and falls back to the password setup', async () => {
		savePassword(
			storageKeyFor( 'admin' ),
			'abcd efgh ijkl mnop qrst uvwx'
		);
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );
		await settle();

		expect( snippet() ).toBe(
			`claude mcp add --scope user --transport http 'location-weather' '${ CANONICAL }'`
		);
		expect( credentials() ).toBeNull();
		expect( button( /Create application password/ ) ).toBeUndefined();
		expect( container.textContent ).toContain( 'no password is needed' );
		expect( container.textContent ).not.toContain(
			'abcdefghijklmnopqrstuvwx'
		);
		expect( container.textContent ).toContain( 'This app signs in' );
		expect( container.textContent ).not.toContain(
			'One application password works for all of them'
		);

		await act( async () =>
			button( /Use an application password instead/ ).click()
		);
		expect( credentials() ).not.toBeNull();
		expect( snippet() ).toContain( '--transport stdio' );
		expect( snippet() ).toContain( 'abcdefghijklmnopqrstuvwx' );
		expect( container.textContent ).toContain(
			'tools appear under MCP servers'
		);
		expect( container.textContent ).toContain(
			'One application password works for all of them'
		);
		expect( container.textContent ).not.toContain(
			'no password is needed'
		);

		await act( async () => button( /Use sign-in instead/ ).click() );
		expect( credentials() ).toBeNull();
		expect( snippet() ).not.toContain( 'abcdefghijklmnopqrstuvwx' );
	} );

	test( 'another tab starts again from sign-in', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );
		await settle();

		await act( async () =>
			button( /Use an application password instead/ ).click()
		);
		await openTab( /GitHub Copilot/ );

		expect( credentials() ).toBeNull();
		expect( JSON.parse( snippet() ) ).toEqual( {
			servers: {
				'location-weather': { type: 'http', url: CANONICAL },
			},
		} );
		expect( button( /^Copy$/ ) ).toBeDefined();
	} );

	test( 'with sign-in off, or its settings unreadable, the password setup is shown as before', async () => {
		fetchOauthSettings.mockResolvedValue( settings( { enabled: false } ) );
		await render( overview() );
		await settle();
		expect( credentials() ).not.toBeNull();
		expect( snippet() ).toContain( '--transport stdio' );
		expect(
			button( /Use an application password instead/ )
		).toBeUndefined();
		expect( container.textContent ).not.toContain( 'not supported yet' );
		await openTab( /Codex/ );
		expect( container.textContent ).not.toContain( 'not supported yet' );

		act( () => root.unmount() );
		container.remove();
		fetchOauthSettings.mockRejectedValue( new Error( 'offline' ) );
		await render( overview() );
		await settle();
		expect( credentials() ).not.toBeNull();
		expect( snippet() ).toContain( '--transport stdio' );
	} );

	test( 'Cursor signs in only with open registration on, and otherwise says why and where to turn it on', async () => {
		const onNavigateTab = jest.fn();
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview(), { onNavigateTab } );
		await openTab( /Cursor/ );

		expect( credentials() ).not.toBeNull();
		expect( snippet() ).toContain( 'Authorization' );
		expect( container.textContent ).toContain(
			'Sign-in for Cursor needs open registration'
		);
		expect(
			button( /Use an application password instead/ )
		).toBeUndefined();
		await act( async () => button( /Open OAuth settings/ ).click() );
		expect( onNavigateTab ).toHaveBeenCalledWith( 'oauth' );

		act( () => root.unmount() );
		container.remove();
		fetchOauthSettings.mockResolvedValue(
			settings( { open_registration: true } )
		);
		await render( overview() );
		await openTab( /Cursor/ );

		expect( credentials() ).toBeNull();
		expect( JSON.parse( snippet() ) ).toEqual( {
			mcpServers: { 'location-weather': { url: CANONICAL } },
		} );
		expect( container.textContent ).not.toContain(
			'needs open registration'
		);
	} );

	test( 'an app without sign-in keeps its password setup and says sign-in is not supported yet', async () => {
		fetchOauthSettings.mockResolvedValue( settings() );
		await render( overview() );
		await openTab( /Codex/ );

		expect( credentials() ).not.toBeNull();
		expect( snippet() ).toContain( 'Header value: Basic' );
		expect( container.textContent ).toContain(
			'Sign-in for this app is not supported yet'
		);
		expect(
			button( /Use an application password instead/ )
		).toBeUndefined();
	} );

	test( 'on a local address only apps signing in from their own servers get the unreachable warning', async () => {
		fetchOauthSettings.mockResolvedValue(
			settings( {
				canonical:
					'https://smart-store.local/wp-json/location-weather/mcp',
				open_registration: true,
			} )
		);
		await render( overview() );
		await settle();
		expect( privateWarning() ).toBe( false );

		await openTab( /GitHub Copilot/ );
		expect( privateWarning() ).toBe( false );
		await openTab( /Cursor/ );
		expect( privateWarning() ).toBe( false );

		await openTab( /Claude Desktop/ );
		expect( snippet() ).toContain(
			'URL: https://smart-store.local/wp-json/location-weather/mcp'
		);
		expect( credentials() ).toBeNull();
		expect( privateWarning() ).toBe( true );
		expect( button( /Copy URL/ ) ).toBeDefined();
	} );

	describe( 'first call', () => {
		test( 'nothing is watched until asked; then the prompt shows and a call turns it connected', async () => {
			const stop = jest.fn();
			watchFirstCall.mockReturnValue( stop );
			fetchOauthSettings.mockResolvedValue( settings() );
			await render( overview() );
			await settle();

			expect( watchFirstCall ).not.toHaveBeenCalled();

			await act( async () =>
				button( /wait for the first call/ ).click()
			);
			expect( watchFirstCall ).toHaveBeenCalledTimes( 1 );
			expect( watchFirstCall.mock.calls[ 0 ][ 0 ] ).toBe(
				'location-weather'
			);
			expect( container.textContent ).toContain(
				'location-weather-get-context'
			);
			expect( button( /Waiting for the first call/ ).disabled ).toBe(
				true
			);

			const onChange = watchFirstCall.mock.calls[ 0 ][ 1 ];
			await act( async () =>
				onChange( { state: 'connected', row: { id: 2 } } )
			);
			expect( container.textContent ).toContain(
				'Connected: Location Weather received its first call'
			);
		} );

		test( 'a failure is shown, a timeout offers another wait, and leaving stops the watch', async () => {
			const stop = jest.fn();
			watchFirstCall.mockReturnValue( stop );
			fetchOauthSettings.mockResolvedValue( settings() );
			await render( overview() );
			await settle();

			await act( async () =>
				button( /wait for the first call/ ).click()
			);
			const onChange = watchFirstCall.mock.calls[ 0 ][ 1 ];
			await act( async () =>
				onChange( { state: 'error', message: 'Could not reach.' } )
			);
			expect(
				[ ...container.querySelectorAll( '[role="alert"]' ) ].some(
					( node ) => node.textContent === 'Could not reach.'
				)
			).toBe( true );

			await act( async () => onChange( { state: 'timeout' } ) );
			expect( container.textContent ).toContain(
				'No call arrived in 10 minutes'
			);
			expect( button( /wait for the first call/ ).disabled ).toBe(
				false
			);

			expect( stop ).not.toHaveBeenCalled();
			await act( async () =>
				button( /Use an application password instead/ ).click()
			);
			expect( stop ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'with sign-in off nothing offers to wait', async () => {
			fetchOauthSettings.mockResolvedValue(
				settings( { enabled: false } )
			);
			await render( overview() );
			await openTab( /ChatGPT/ );

			expect( button( /wait for the first call/ ) ).toBeUndefined();
		} );
	} );
} );
