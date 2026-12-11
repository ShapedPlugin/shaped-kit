/**
 * Tests for the OAuth sign-in setup step.
 *
 * Risks covered: a one-click link that installs a server which cannot sign in (OAuth off, Cursor without
 * open registration), a link for a site the app's servers cannot reach, an external link without
 * noopener or a desktop-app link forced into a new tab, Copy URL copying prose or several URLs at once
 * into a field that takes one, a credential reaching any link, troubleshooting that hides a failure the
 * server saw, and a duplicate first-call watcher in step 2.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import { HostedSetup } from './HostedSetup';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './discoveryTest', () => ( {
	guidance: { ai_bot_limitation: 'Bot limitation note' },
	runDiscovery: jest.fn(),
} ) );

let container;
let root;
let writeText;

const products = [
	{
		slug: 'real-testimonials',
		name: 'Real Testimonials',
		endpoint_url: 'https://example.com/wp-json/real-testimonials/mcp',
	},
	{
		slug: 'location-weather',
		name: 'Location Weather',
		endpoint_url: 'https://example.com/wp-json/location-weather/mcp',
	},
];

const oauthFor = ( overrides = {} ) => ( {
	enabled: true,
	open_registration: false,
	products: {
		'real-testimonials': {
			canonical_url: 'https://example.com/wp-json/real-testimonials/mcp',
		},
		'location-weather': {
			canonical_url: 'https://example.com/wp-json/location-weather/mcp',
		},
	},
	...overrides,
} );

const local = oauthFor( {
	products: {
		'real-testimonials': {
			canonical_url:
				'https://smart-store.local/wp-json/real-testimonials/mcp',
		},
	},
} );

const render = async ( props ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<HostedSetup
				client="claude-web"
				products={ [ products[ 0 ] ] }
				oauth={ oauthFor() }
				onCheckAgain={ jest.fn().mockResolvedValue() }
				{ ...props }
			/>
		);
	} );
};

const rerender = async ( props ) => {
	act( () => root.unmount() );
	container.remove();
	await render( props );
};

const buttons = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].filter( ( b ) =>
		pattern.test( b.textContent )
	);
const button = ( pattern ) => buttons( pattern )[ 0 ];

const links = ( pattern ) =>
	[ ...container.querySelectorAll( 'a' ) ].filter( ( a ) =>
		pattern.test( a.textContent )
	);
const link = ( pattern ) => links( pattern )[ 0 ];

const help = () => button( /^Connection failing\?$/ );

beforeEach( () => {
	writeText = jest.fn().mockResolvedValue();
	Object.assign( navigator, { clipboard: { writeText } } );
} );

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = null;
	}
} );

test( 'Claude web: one-click opens the add-connector form in a new tab, with the canonical URL', async () => {
	await render( { client: 'claude-web' } );

	const claude = link( /^Connect to Claude \(1-click\)$/ );
	const href = new URL( claude.getAttribute( 'href' ) );
	expect( href.origin + href.pathname ).toBe(
		'https://claude.ai/customize/connectors'
	);
	expect( href.searchParams.get( 'connectorUrl' ) ).toBe(
		'https://example.com/wp-json/real-testimonials/mcp'
	);
	expect( claude.getAttribute( 'target' ) ).toBe( '_blank' );
	expect( claude.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
	expect( link( /^Open Settings$/ ).getAttribute( 'rel' ) ).toBe(
		'noopener noreferrer'
	);
} );

test( 'the link uses the canonical URL from the sign-in settings, not the product URL', async () => {
	await render( {
		client: 'claude-web',
		products: [
			{
				...products[ 0 ],
				endpoint_url: 'https://other.example/wp-json/x/mcp',
			},
		],
	} );

	const href = link( /1-click/ ).getAttribute( 'href' );
	expect( decodeURIComponent( href ) ).toContain(
		'https://example.com/wp-json/real-testimonials/mcp'
	);
	expect( decodeURIComponent( href ) ).not.toContain( 'other.example' );
} );

test( 'Cursor and VS Code: button only, the desktop link is not forced into a new tab', async () => {
	await render( {
		client: 'cursor',
		oauth: oauthFor( { open_registration: true } ),
	} );
	const cursor = link( /^Add to Cursor \(1-click\)$/ );
	expect(
		cursor
			.getAttribute( 'href' )
			.startsWith( 'cursor://anysphere.cursor-deeplink/mcp/install?' )
	).toBe( true );
	expect( cursor.hasAttribute( 'target' ) ).toBe( false );
	expect( container.querySelector( 'ol' ) ).toBeNull();

	await rerender( { client: 'copilot' } );
	const vscode = link( /^Install in VS Code \(1-click\)$/ );
	expect( vscode.getAttribute( 'target' ) ).toBe( '_blank' );
	expect( vscode.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
	expect( container.querySelector( 'ol' ) ).toBeNull();
} );

test( 'no one-click link while sign-in is off, or for Cursor without open registration', async () => {
	await render( {
		client: 'claude-web',
		oauth: oauthFor( { enabled: false } ),
	} );
	expect( link( /1-click/ ) ).toBeUndefined();
	expect( container.textContent ).toContain( 'Sign-in is off' );

	await rerender( { client: 'cursor' } );
	expect( link( /1-click/ ) ).toBeUndefined();

	await rerender( { client: 'copilot', oauth: null } );
	expect( link( /1-click/ ) ).toBeUndefined();
} );

test( 'ChatGPT opens its Plugins page with noopener and lists the steps with the URL', async () => {
	await render( { client: 'chatgpt' } );

	const chatgpt = link( /^Connect to ChatGPT$/ );
	expect( chatgpt.getAttribute( 'href' ) ).toBe(
		'https://chatgpt.com/plugins'
	);
	expect( chatgpt.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
	expect( container.querySelectorAll( 'ol > li' ) ).toHaveLength( 7 );
	expect( link( /1-click/ ) ).toBeUndefined();
} );

test( 'local or private hosts hide every hosted link and show the unreachable warning', async () => {
	await render( { client: 'claude-web', oauth: local } );
	expect( container.textContent ).toContain( 'local or private' );
	expect( container.querySelectorAll( 'a' ) ).toHaveLength( 0 );

	await rerender( { client: 'chatgpt', oauth: local } );
	expect( container.querySelectorAll( 'a' ) ).toHaveLength( 0 );
} );

test( 'a local host does not block apps that run on this computer', async () => {
	await render( { client: 'copilot', oauth: local } );

	expect( container.textContent ).not.toContain( 'local or private' );
	expect( link( /^Install in VS Code/ ) ).toBeDefined();
} );

test( 'several products: one button and one Copy URL each, each copying one raw URL', async () => {
	await render( { client: 'claude-web', products } );

	expect( links( /^Connect to Claude \(1-click\): / ) ).toHaveLength( 2 );
	const copies = buttons( /^Copy URL$/ );
	expect( copies ).toHaveLength( 2 );

	await act( async () => copies[ 1 ].click() );
	expect( writeText ).toHaveBeenCalledWith(
		'https://example.com/wp-json/location-weather/mcp'
	);
	expect( copies[ 1 ].textContent ).toBe( 'Copied' );
	expect( copies[ 0 ].textContent ).toBe( 'Copy URL' );
} );

test( 'Claude Desktop gets the steps and Copy URL but no link', async () => {
	await render( { client: 'claude-desktop' } );

	expect( container.querySelectorAll( 'a' ) ).toHaveLength( 0 );
	await act( async () => button( /^Copy URL$/ ).click() );
	expect( writeText ).toHaveBeenCalledWith(
		'https://example.com/wp-json/real-testimonials/mcp'
	);
} );

test( 'Claude Code: Copy copies the sign-in command', async () => {
	await render( { client: 'claude-code' } );

	await act( async () => button( /^Copy$/ ).click() );
	expect( writeText ).toHaveBeenCalledWith(
		"claude mcp add --scope user --transport http 'real-testimonials' 'https://example.com/wp-json/real-testimonials/mcp'"
	);
} );

test( 'no link or text carries a credential', async () => {
	localStorage.setItem( 'shaped-kit-password', 'secretpass' );
	for ( const client of [ 'claude-web', 'cursor', 'copilot', 'chatgpt' ] ) {
		await ( root ? rerender : render )( {
			client,
			oauth: oauthFor( { open_registration: true } ),
		} );
		const hrefs = [ ...container.querySelectorAll( '[href]' ) ]
			.map( ( el ) => decodeURIComponent( el.getAttribute( 'href' ) ) )
			.join( ' ' );
		expect( hrefs ).not.toMatch(
			/secretpass|Authorization|Basic|headers/i
		);
		expect( container.textContent ).not.toContain( 'secretpass' );
	}
	localStorage.removeItem( 'shaped-kit-password' );
} );

test( 'troubleshooting is folded away until opened', async () => {
	await render( {
		client: 'claude-web',
		oauth: oauthFor( {
			claude_trace: { steps: { challenge: 100 }, stop: '' },
		} ),
	} );

	expect( help().getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	expect( button( /^Test discovery$/ ) ).toBeUndefined();
	expect( container.textContent ).not.toContain(
		'Last Claude sign-in attempt'
	);

	await act( async () => help().click() );
	expect( help().getAttribute( 'aria-expanded' ) ).toBe( 'true' );
	expect( button( /^Test discovery$/ ) ).toBeDefined();
	expect( container.textContent ).toContain( 'Last Claude sign-in attempt' );
	expect( button( /^Set up Claude Desktop$/ ) ).toBeUndefined();
} );

test( 'a failure the server saw opens the troubleshooting with the host message', async () => {
	await render( {
		client: 'claude-web',
		oauth: oauthFor( {
			claude_trace: {
				steps: { challenge: 100, resource: 101 },
				stop: 'server',
				since: 101,
			},
		} ),
		onPickClient: jest.fn(),
	} );

	expect( help().getAttribute( 'aria-expanded' ) ).toBe( 'true' );
	expect( container.textContent ).toContain( 'python-httpx' );
	expect( button( /^Copy message$/ ) ).toBeDefined();
	expect( button( /^Set up Claude Desktop$/ ) ).toBeDefined();
} );

test( 'the Claude Desktop fallback is offered from Claude web only', async () => {
	await render( { client: 'chatgpt', onPickClient: jest.fn() } );
	await act( async () => help().click() );

	expect( button( /^Set up Claude Desktop$/ ) ).toBeUndefined();
} );

test( 'step 2 does not render a duplicate first-call watcher button', async () => {
	await render( { client: 'claude-web' } );

	expect( button( /wait for the first call/i ) ).toBeUndefined();
} );
