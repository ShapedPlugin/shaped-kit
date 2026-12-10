/**
 * Tests for the OAuth consent screen, mounted for real with apiFetch mocked.
 *
 * Risks covered: app-supplied text turned into markup or a remote image, the wrong product or pending id
 * sent, a double click sending two decisions, a non-http address followed, and a final error leaving the
 * buttons live.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { readFileSync } from 'fs';
import path from 'path';
import ConsentScreen, {
	isNavigable,
	PRIVATE_USE_REDIRECTS,
} from './ConsentScreen';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

global.IS_REACT_ACT_ENVIRONMENT = true;

const DEMO = 'https://site.example/wp-json/demo/mcp';
const TWO = 'https://site.example/wp-json/two/mcp';

let container;
let root;
let originalLocation;

const view = ( changes = {} ) => ( {
	type: 'consent',
	pendingId: 'a'.repeat( 32 ),
	clientName: 'App',
	clientType: 'dcr',
	publisherHost: '',
	redirectHost: 'xn--pple-43d.example',
	loopback: false,
	resource: DEMO,
	products: [
		{ name: 'Demo', resource: DEMO },
		{ name: 'Two', resource: TWO },
	],
	userName: 'Ada',
	userRoles: [ 'Administrator' ],
	switchAccountUrl: 'https://site.example/wp-login.php?action=logout',
	decisionPath: '/shaped-kit/v1/oauth/authorize/decision',
	...changes,
} );

const render = async ( props ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <ConsentScreen view={ props } /> );
	} );
};

const button = ( label ) =>
	Array.from( container.querySelectorAll( 'button' ) ).find(
		( item ) => item.textContent === label
	);

const click = async ( element ) => {
	await act( async () => {
		element.click();
	} );
};

beforeEach( () => {
	apiFetch.mockReset();
	originalLocation = window.location;
	delete window.location;
	window.location = { assign: jest.fn() };
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	window.location = originalLocation;
} );

test( 'app text is shown as text, and nothing remote is loaded', async () => {
	await render(
		view( {
			clientName: '<img src="https://evil.example/x.png">',
			userName: '<b>Ada</b>',
		} )
	);

	expect( container.querySelector( 'img, b, script, iframe' ) ).toBeNull();
	expect( container.textContent ).toContain(
		'<img src="https://evil.example/x.png"> wants to connect'
	);
	expect( container.textContent ).toContain(
		'If someone sent you this link, click Deny.'
	);
	expect( container.textContent ).toContain( 'xn--pple-43d.example' );
	expect(
		container.querySelector( '.shaped-kit-authorize__publisher' )
	).toBeNull();
	expect( container.textContent ).toContain(
		"Demo's AI tools with your permissions"
	);
	expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
		'https://site.example/wp-login.php?action=logout'
	);
	expect( container.textContent ).not.toContain(
		'runs on your own computer'
	);
} );

test( 'a CIMD client shows its publisher separately from the redirect host', async () => {
	await render(
		view( {
			clientType: 'cimd',
			publisherHost: 'publisher.example',
			redirectHost: 'redirect.example',
		} )
	);

	expect(
		container.querySelector( '.shaped-kit-authorize__host' ).textContent
	).toBe( 'redirect.example' );
	expect(
		container.querySelector( '.shaped-kit-authorize__publisher' )
			.textContent
	).toBe( 'publisher.example' );
} );

test( 'a loopback redirect gets the warning', async () => {
	await render( view( { loopback: true, redirectHost: '127.0.0.1' } ) );

	expect( container.textContent ).toContain( 'runs on your own computer' );
} );

test( 'Allow sends the pending id once and follows the redirect', async () => {
	let finish;
	apiFetch.mockReturnValue(
		new Promise( ( resolve ) => {
			finish = resolve;
		} )
	);
	await render( view() );

	await click( button( 'Allow' ) );
	expect( button( 'Allow' ).disabled ).toBe( true );
	expect( button( 'Deny' ).disabled ).toBe( true );
	await click( button( 'Allow' ) );
	await click( button( 'Deny' ) );

	await act( async () => {
		finish( { redirect: 'https://app.example/cb?code=c&state=s' } );
	} );

	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( apiFetch ).toHaveBeenCalledWith( {
		path: '/shaped-kit/v1/oauth/authorize/decision',
		method: 'POST',
		data: { pending_id: 'a'.repeat( 32 ), allow: true, resource: '' },
	} );
	expect( window.location.assign ).toHaveBeenCalledWith(
		'https://app.example/cb?code=c&state=s'
	);
	expect( button( 'Allow' ).disabled ).toBe( true );
} );

test( 'Deny sends allow false', async () => {
	apiFetch.mockResolvedValue( {
		redirect: 'https://app.example/cb?error=access_denied',
	} );
	await render( view() );

	await click( button( 'Deny' ) );

	expect( apiFetch.mock.calls[ 0 ][ 0 ].data.allow ).toBe( false );
	expect( window.location.assign ).toHaveBeenCalledWith(
		'https://app.example/cb?error=access_denied'
	);
} );

test( 'with several products the user picks one, and only that is sent', async () => {
	apiFetch.mockResolvedValue( { redirect: 'https://app.example/cb?code=c' } );
	await render( view( { resource: '' } ) );

	expect( button( 'Allow' ).disabled ).toBe( true );
	expect( container.querySelectorAll( 'input[type=radio]' ) ).toHaveLength(
		2
	);

	await click( container.querySelector( `input[value="${ TWO }"]` ) );
	expect( button( 'Allow' ).disabled ).toBe( false );
	await click( button( 'Allow' ) );

	expect( apiFetch.mock.calls[ 0 ][ 0 ].data.resource ).toBe( TWO );
} );

test( 'an answer that is not an http(s) address is not followed', async () => {
	for ( const redirect of [
		'javascript:alert(1)',
		'data:text/html,x',
		'//app.example/cb',
		'',
		undefined,
	] ) {
		apiFetch.mockResolvedValueOnce( { redirect } );
		await render( view() );
		await click( button( 'Allow' ) );

		expect( window.location.assign ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain(
			'could not record your answer'
		);
		expect( button( 'Allow' ).disabled ).toBe( false );

		act( () => root.unmount() );
		container.remove();
	}

	await render( view() );
} );

test( 'a final error locks the buttons; a passing one lets the user retry', async () => {
	apiFetch.mockRejectedValueOnce( {
		code: 'already_decided',
		message: 'This request was already answered.',
		data: { status: 400 },
	} );
	await render( view() );
	await click( button( 'Allow' ) );

	expect( container.textContent ).toContain(
		'This request was already answered.'
	);
	expect( button( 'Allow' ).disabled ).toBe( true );
	expect( button( 'Deny' ).disabled ).toBe( true );

	act( () => root.unmount() );
	container.remove();

	apiFetch.mockRejectedValueOnce( {
		code: 'fetch_error',
		message: 'You are probably offline.',
	} );
	await render( view() );
	await click( button( 'Allow' ) );

	expect( container.textContent ).toContain( 'You are probably offline.' );
	expect( button( 'Allow' ).disabled ).toBe( false );
} );

test( 'a signed-out answer asks for a reload, not a capability message', async () => {
	apiFetch.mockRejectedValueOnce( {
		code: 'rest_forbidden',
		message: 'Your account cannot connect AI apps on this site.',
		data: { status: 401 },
		host_config_hint: 'Authorization header stripped',
	} );
	await render( view() );
	await click( button( 'Allow' ) );

	expect( container.textContent ).toContain( 'Reload this page' );
	expect( container.textContent ).not.toContain( 'Authorization header' );
} );

test( 'an error view shows its message and no buttons', async () => {
	await render( {
		type: 'error',
		code: 'not_allowed',
		message: 'Your account cannot connect AI apps on this site.',
	} );

	expect( container.querySelector( '[role=alert]' ).textContent ).toBe(
		'Your account cannot connect AI apps on this site.'
	);
	expect( container.querySelector( 'button' ) ).toBeNull();
} );

test( 'isNavigable accepts only http and https', () => {
	expect( isNavigable( 'https://a.example/cb' ) ).toBe( true );
	expect( isNavigable( 'http://127.0.0.1:3000/cb' ) ).toBe( true );
	expect( isNavigable( 'JAVASCRIPT:alert(1)' ) ).toBe( false );
	expect( isNavigable( 'not a url' ) ).toBe( false );
	expect( isNavigable( null ) ).toBe( false );
	// new URL() would turn an array into its string and accept it.
	expect( isNavigable( [ 'https://a.example/cb' ] ) ).toBe( false );
} );

test( 'isNavigable follows a listed private-use callback with its answer, and nothing else of that scheme', () => {
	const callback = 'cursor://anysphere.cursor-mcp/oauth/callback';

	expect( isNavigable( callback ) ).toBe( true );
	expect(
		isNavigable( `${ callback }?code=abc&state=s&iss=https%3A%2F%2Fa.test` )
	).toBe( true );

	[
		'cursor://anysphere.cursor-mcp/oauth/other?code=abc',
		'cursor://evil.example/oauth/callback?code=abc',
		`${ callback }/x?code=abc`,
		`${ callback }.evil.example?code=abc`,
		`${ callback }#code=abc`,
		`CURSOR://anysphere.cursor-mcp/oauth/callback?code=abc`,
		` ${ callback }?code=abc`,
		'cursor://',
		'myapp://callback?code=abc',
	].forEach( ( url ) => expect( isNavigable( url ) ).toBe( false ) );
} );

test( 'the private-use list matches the server list exactly', () => {
	const source = readFileSync(
		path.join( __dirname, '../../../src/Oauth/Params.php' ),
		'utf8'
	);
	const match = source.match( /PRIVATE_USE_REDIRECTS = array\(([^)]*)\);/ );
	const server = [ ...match[ 1 ].matchAll( /'([^']+)'/g ) ].map(
		( found ) => found[ 1 ]
	);

	expect( server.length ).toBeGreaterThan( 0 );
	expect( PRIVATE_USE_REDIRECTS ).toEqual( server );
} );
