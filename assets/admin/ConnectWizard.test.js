/**
 * Tests for the connect wizard.
 *
 * Risks covered: a sign-in-only app offered a password path that cannot work, a password path hidden
 * when sign-in is not ready, text built for a product the owner unticked or that is off, a password
 * that leaks into a link, and a failed OAuth read that blocks the password path.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import ConnectWizard from './ConnectWizard';
import { fetchOauthSettings } from './api';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	createAppPassword: jest.fn(),
	revokeAppPasswords: jest.fn(),
	fetchOauthSettings: jest.fn(),
} ) );

jest.mock( './discoveryTest', () => ( {
	guidance: {},
	runDiscovery: jest.fn(),
} ) );

jest.mock( './firstCall', () => ( {
	...jest.requireActual( './firstCall' ),
	watchFirstCall: jest.fn(),
} ) );

// Step 3 has its own tests; here it only has to get the right products and a way back.
jest.mock( './ConfirmStep', () => {
	const { createElement } = require( 'react' );

	return {
		__esModule: true,
		default: ( props ) =>
			createElement(
				'button',
				{
					type: 'button',
					'data-testid': 'confirm-step',
					'data-products': props.products
						.map( ( p ) => p.slug )
						.join( ',' ),
					onClick: props.onBack,
				},
				'confirm stub back'
			),
	};
} );

let container;
let root;

const product = ( slug, overrides = {} ) => ( {
	slug,
	name: slug,
	enabled: true,
	endpoint_url: `https://site.test/wp-json/${ slug }/mcp`,
	...overrides,
} );

const overview = ( products ) => ( {
	products,
	app_password: { available: true, user_login: 'admin' },
	environment: { type: 'production', is_ssl: true },
} );

const settings = ( enabled = true, extra = {} ) => ( {
	enabled,
	products: {
		weather: { canonical_url: 'https://site.test/wp-json/weather/mcp' },
		reviews: { canonical_url: 'https://site.test/wp-json/reviews/mcp' },
	},
	...extra,
} );

const render = async ( data, props = {} ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <ConnectWizard overview={ data } { ...props } /> );
	} );
};

const button = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		pattern.test( b.textContent )
	);
const tile = ( name ) =>
	[ ...container.querySelectorAll( '.shaped-kit-client-tile' ) ].find(
		( b ) =>
			b.querySelector( '.shaped-kit-client-name' ).textContent === name
	);
const pick = async ( name ) => {
	if ( ! tile( name ) && button( /Show all/ ) ) {
		await act( async () => button( /Show all/ ).click() );
	}
	await act( async () => tile( name ).click() );
};
const snippet = () => container.querySelector( 'pre code' )?.textContent || '';
const current = () =>
	container.querySelector( '[aria-current="step"]' )?.textContent;
const passwordFields = () =>
	container.querySelector( '.shaped-kit-credentials' );
const boxes = () => [
	...container.querySelectorAll( '.shaped-kit-wizard-products input' ),
];

beforeEach( () => {
	window.localStorage.clear();
	fetchOauthSettings.mockReset();
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

test( 'picking an app moves to step 2, and Back returns with the app still chosen', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ) ] ) );

	expect( current() ).toBe( 'Choose an app' );
	await pick( 'Cursor' );
	expect( current() ).toBe( 'Add this site' );
	expect( container.querySelector( 'h3' ).textContent ).toBe( 'Cursor' );

	await act( async () => button( /Back/ ).click() );
	expect( current() ).toBe( 'Choose an app' );
	expect( tile( 'Cursor' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
} );

test( 'a sign-in-only app never gets a password path, whatever the OAuth state', async () => {
	for ( const enabled of [ true, false ] ) {
		fetchOauthSettings.mockResolvedValue( settings( enabled ) );
		await render( overview( [ product( 'weather' ) ] ) );
		await pick( 'ChatGPT' );

		expect( passwordFields() ).toBeNull();
		expect( button( /application password/ ) ).toBeUndefined();

		act( () => root.unmount() );
		container.remove();
	}
	// afterEach unmounts once more.
	await render( overview( [] ) );
} );

test( 'with sign-in ready, sign-in comes first and the password sits behind a disclosure', async () => {
	fetchOauthSettings.mockResolvedValue( settings( true ) );
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Claude Desktop' );

	expect( passwordFields() ).toBeNull();
	const toggle = button( /Use an application password instead/ );
	expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );

	await act( async () => toggle.click() );
	expect( passwordFields() ).not.toBeNull();
	expect(
		button( /Use sign-in instead/ ).getAttribute( 'aria-expanded' )
	).toBe( 'true' );
} );

test( 'with OAuth off, or its settings unreadable, a password app goes straight to the password', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Claude Desktop' );
	expect( passwordFields() ).not.toBeNull();
	expect( button( /Use sign-in instead/ ) ).toBeUndefined();

	act( () => root.unmount() );
	container.remove();

	fetchOauthSettings.mockRejectedValue( new Error( 'down' ) );
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Cursor' );
	expect( passwordFields() ).not.toBeNull();
} );

test( 'Cursor while open registration is off says why and offers the password', async () => {
	fetchOauthSettings.mockResolvedValue(
		settings( true, { open_registration: false } )
	);
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Cursor' );

	expect( container.textContent ).toContain( 'needs open registration' );
	expect( passwordFields() ).not.toBeNull();
} );

test( 'only switched-on products are listed, all ticked, and an unticked one leaves the text', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render(
		overview( [
			product( 'weather' ),
			product( 'reviews' ),
			product( 'carousel', { enabled: false } ),
		] )
	);
	await pick( 'Cursor' );

	expect( boxes().map( ( box ) => box.checked ) ).toEqual( [ true, true ] );
	expect( snippet() ).toContain( '/weather/mcp' );
	expect( snippet() ).toContain( '/reviews/mcp' );
	expect( snippet() ).not.toContain( 'carousel' );

	await act( async () => boxes()[ 1 ].click() );
	expect( snippet() ).toContain( '/weather/mcp' );
	expect( snippet() ).not.toContain( '/reviews/mcp' );

	await act( async () => boxes()[ 0 ].click() );
	expect( snippet() ).toBe( '' );
	expect( container.textContent ).toContain( 'Tick at least one product.' );
} );

test( 'a product named in the link starts alone; an unknown one ticks every product', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	const both = overview( [ product( 'weather' ), product( 'reviews' ) ] );

	await render( both, { productSlug: 'reviews' } );
	await pick( 'Cursor' );
	expect( boxes().map( ( box ) => box.checked ) ).toEqual( [ false, true ] );

	act( () => root.unmount() );
	container.remove();

	await render( both, { productSlug: 'nope' } );
	await pick( 'Cursor' );
	expect( boxes().map( ( box ) => box.checked ) ).toEqual( [ true, true ] );
} );

test( 'with no product on, step 2 says to turn one on', async () => {
	fetchOauthSettings.mockResolvedValue( settings( true ) );
	await render( overview( [ product( 'weather', { enabled: false } ) ] ) );
	await pick( 'Claude Desktop' );

	expect( boxes() ).toHaveLength( 0 );
	expect( container.textContent ).toContain( 'Turn on a product' );
	expect( snippet() ).toBe( '' );
} );

test( 'a typed password reaches the text but never a link', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Cursor' );

	const input = container.querySelector( '.shaped-kit-password input' );
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( input, 'secretpass' );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );

	expect( snippet() ).toContain( btoa( 'admin:secretpass' ) );
	expect(
		[ ...container.querySelectorAll( '[href]' ) ].some( ( el ) =>
			el.getAttribute( 'href' ).includes( 'secretpass' )
		)
	).toBe( false );
} );

test( 'an app with no sign-in gets the password without the open-registration note', async () => {
	fetchOauthSettings.mockResolvedValue(
		settings( true, { open_registration: false } )
	);
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Codex' );

	expect( passwordFields() ).not.toBeNull();
	expect( container.textContent ).not.toContain( 'needs open registration' );
} );

const confirmStep = () =>
	container.querySelector( '[data-testid="confirm-step"]' );
const stepStates = () =>
	[ ...container.querySelectorAll( '.shaped-kit-step' ) ].map( ( node ) =>
		node.className.replace( 'shaped-kit-step ', '' )
	);

test( 'Next opens step 3 for the ticked products only, and the stepper follows', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ), product( 'reviews' ) ] ) );
	await pick( 'Cursor' );
	expect( stepStates() ).toEqual( [ 'is-done', 'is-current', 'is-next' ] );

	await act( async () => boxes()[ 0 ].click() );
	await act( async () => button( /Next: confirm it works/ ).click() );

	expect( current() ).toBe( 'Confirm it works' );
	expect( stepStates() ).toEqual( [ 'is-done', 'is-done', 'is-current' ] );
	expect( confirmStep().getAttribute( 'data-products' ) ).toBe( 'reviews' );
	expect( passwordFields() ).toBeNull();
} );

test( 'no Next while there is nothing to confirm', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ) ] ) );
	await pick( 'Cursor' );

	await act( async () => boxes()[ 0 ].click() );
	expect( button( /Next: confirm it works/ ) ).toBeUndefined();

	act( () => root.unmount() );
	container.remove();

	await render( overview( [ product( 'weather', { enabled: false } ) ] ) );
	await pick( 'Cursor' );
	expect( button( /Next: confirm it works/ ) ).toBeUndefined();
} );

test( 'both ways back from step 3 return to step 2 with the ticks and the typed password kept', async () => {
	fetchOauthSettings.mockResolvedValue( settings( false ) );
	await render( overview( [ product( 'weather' ), product( 'reviews' ) ] ) );
	await pick( 'Cursor' );
	await act( async () => boxes()[ 1 ].click() );

	const input = container.querySelector( '.shaped-kit-password input' );
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( input, 'keptpass' );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );

	for ( const back of [ () => button( /← Back/ ), confirmStep ] ) {
		await act( async () => button( /Next: confirm it works/ ).click() );
		expect( current() ).toBe( 'Confirm it works' );

		await act( async () => back().click() );
		expect( current() ).toBe( 'Add this site' );
		expect( boxes().map( ( box ) => box.checked ) ).toEqual( [
			true,
			false,
		] );
		expect(
			container.querySelector( '.shaped-kit-password input' ).value
		).toBe( 'keptpass' );
	}
} );
