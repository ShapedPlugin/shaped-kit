/**
 * Tests for wizard step 3.
 *
 * Risks covered: a "connected" claim from a call made before the step opened or by another product,
 * polling that goes on after the step closes, a timeout with no way to try again, and help that
 * hides once a product is still silent.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import ConfirmStep, { HELP_AFTER_MS } from './ConfirmStep';
import { fetchLogs } from './api';
import { LIMIT_MS, POLL_MS } from './firstCall';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	fetchLogs: jest.fn(),
} ) );

const mockSuccess = jest.fn();
jest.mock( './Toast', () => ( {
	useToast: () => ( { toast: { success: mockSuccess } } ),
} ) );

let container;
let root;

const WEATHER = { slug: 'location-weather', name: 'Location Weather' };
const REVIEWS = { slug: 'real-testimonials', name: 'Real Testimonials' };

const row = ( id, product, extra = {} ) => ( {
	id,
	product,
	ability: `${ product }/get-context`,
	outcome: 'ok',
	app_password_name: '',
	...extra,
} );

// Log answers per product, in order; the last one repeats.
const answers = {};
const logsFor = ( slug, ...items ) => {
	answers[ slug ] = items;
};

const render = async ( props ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <ConfirmStep onBack={ jest.fn() } { ...props } /> );
	} );
};

// Advance the clock, then let the log answers that were started settle into the screen.
const tick = async ( ms ) => {
	await act( async () => {
		jest.advanceTimersByTime( ms );
	} );
	await act( async () => {} );
};
const card = ( index = 0 ) =>
	container.querySelectorAll( '.shaped-kit-first-call-card' )[ index ];
const button = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		pattern.test( b.textContent )
	);

beforeEach( () => {
	jest.useFakeTimers();
	mockSuccess.mockReset();
	Object.keys( answers ).forEach( ( key ) => delete answers[ key ] );
	fetchLogs.mockReset();
	fetchLogs.mockImplementation( ( { product } ) => {
		const list = answers[ product ] || [ [] ];
		const items = list.length > 1 ? list.shift() : list[ 0 ];
		return Promise.resolve( { items } );
	} );
} );

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = null;
	}
	jest.useRealTimers();
} );

test( 'shows the read-only prompt per product', async () => {
	await render( { products: [ WEATHER, REVIEWS ] } );

	const prompts = [ ...container.querySelectorAll( 'pre code' ) ].map(
		( node ) => node.textContent
	);
	expect( prompts[ 0 ] ).toContain( 'location-weather-get-context' );
	expect( prompts[ 1 ] ).toContain( 'real-testimonials-get-context' );
} );

test( 'a call already in the log does not count; a newer one turns the card green once', async () => {
	logsFor(
		WEATHER.slug,
		[ row( 7, WEATHER.slug ) ],
		[ row( 7, WEATHER.slug ) ],
		[ row( 8, WEATHER.slug, { app_password_name: 'Cursor' } ) ]
	);
	await render( { products: [ WEATHER ] } );

	expect( card().className ).toContain( 'is-waiting' );
	await tick( POLL_MS );
	expect( card().className ).toContain( 'is-waiting' );
	expect( mockSuccess ).not.toHaveBeenCalled();

	await tick( POLL_MS );
	expect( card().className ).toContain( 'is-connected' );
	expect( card().textContent ).toBe(
		'Location Weather received its first call: location-weather/get-context (ok) from Cursor.'
	);
	expect( card().parentElement.getAttribute( 'role' ) ).toBe( 'status' );
	expect( mockSuccess ).toHaveBeenCalledTimes( 1 );
	expect( mockSuccess ).toHaveBeenCalledWith(
		'Location Weather is connected.'
	);

	await tick( POLL_MS * 5 );
	expect( mockSuccess ).toHaveBeenCalledTimes( 1 );
} );

test( 'each product waits for its own call', async () => {
	logsFor( REVIEWS.slug, [], [ row( 3, REVIEWS.slug ) ] );
	await render( { products: [ WEATHER, REVIEWS ] } );

	await tick( POLL_MS );
	expect( card( 0 ).className ).toContain( 'is-waiting' );
	expect( card( 1 ).className ).toContain( 'is-connected' );
	expect( fetchLogs ).toHaveBeenCalledWith( {
		product: 'location-weather',
		per_page: 1,
	} );
} );

test( 'polling stops when the step closes', async () => {
	await render( { products: [ WEATHER ] } );
	await tick( POLL_MS );
	const calls = fetchLogs.mock.calls.length;

	act( () => root.unmount() );
	container.remove();
	root = null;

	await act( async () => jest.advanceTimersByTime( POLL_MS * 10 ) );
	expect( fetchLogs.mock.calls.length ).toBe( calls );
} );

test( 'after the time limit the card says so, and Wait again starts a new watch', async () => {
	await render( { products: [ WEATHER ] } );

	for ( let waited = 0; waited <= LIMIT_MS; waited += POLL_MS ) {
		await tick( POLL_MS );
	}
	expect( card().className ).toContain( 'is-timeout' );
	const calls = fetchLogs.mock.calls.length;

	await act( async () => button( /Wait again/ ).click() );
	expect( card().className ).toContain( 'is-waiting' );
	expect( fetchLogs.mock.calls.length ).toBe( calls + 1 );
} );

test( 'a failed read is shown once and the watch goes on', async () => {
	fetchLogs.mockRejectedValueOnce( new Error( 'offline' ) );
	await render( { products: [ WEATHER ] } );

	expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
		'described: offline'
	);
	await tick( POLL_MS );
	expect( fetchLogs ).toHaveBeenCalledTimes( 2 );
} );

test( 'help appears after a minute while a product is silent, not before, not once all are connected', async () => {
	const onBack = jest.fn();
	const onNavigateTab = jest.fn();
	await render( { products: [ WEATHER ], onBack, onNavigateTab } );

	await tick( HELP_AFTER_MS - POLL_MS );
	expect( container.textContent ).not.toContain( 'Nothing after a minute?' );
	await tick( POLL_MS );
	expect( container.textContent ).toContain( 'Nothing after a minute?' );

	await act( async () => button( /Back to Test connection/ ).click() );
	await act( async () => button( /Open Diagnostics/ ).click() );
	expect( onBack ).toHaveBeenCalledTimes( 1 );
	expect( onNavigateTab ).toHaveBeenCalledWith( 'settings' );

	act( () => root.unmount() );
	container.remove();

	logsFor( WEATHER.slug, [], [ row( 1, WEATHER.slug ) ] );
	await render( { products: [ WEATHER ] } );
	await tick( HELP_AFTER_MS );
	expect( card().className ).toContain( 'is-connected' );
	expect( container.textContent ).not.toContain( 'Nothing after a minute?' );
} );

test( 'a call already logged after the Step-2 baseline turns the card green at once', async () => {
	logsFor(
		REVIEWS.slug,
		[ row( 12, REVIEWS.slug, { app_password_name: 'OAuth: Claude' } ) ]
	);
	await render( {
		products: [ REVIEWS ],
		baselines: { [ REVIEWS.slug ]: Promise.resolve( 11 ) },
	} );
	await tick( 0 );

	expect( card().className ).toContain( 'is-connected' );
	expect( card().textContent ).toBe(
		'Real Testimonials received its first call: real-testimonials/get-context (ok) from OAuth: Claude.'
	);
	expect( mockSuccess ).toHaveBeenCalledTimes( 1 );
} );
