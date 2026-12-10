/**
 * Tests for the Dashboard sidebar.
 *
 * Risks covered: an endpoint shown for a product that is off, a long list that hides products for good,
 * an activity read that keeps polling, and a failed read that
 * looks like "no calls".
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import DashboardSidebar, { SHOWN } from './DashboardSidebar';
import { fetchLogs } from './api';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	fetchLogs: jest.fn(),
} ) );

let container;
let root;

const product = ( slug, overrides = {} ) => ( {
	slug,
	name: `Name ${ slug }`,
	enabled: true,
	endpoint_url: `https://site.test/wp-json/${ slug }/mcp`,
	...overrides,
} );

const render = async ( props ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <DashboardSidebar { ...props } /> );
	} );
};

const button = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		pattern.test( b.textContent )
	);
const endpoints = () =>
	[
		...container.querySelectorAll( '.shaped-kit-sidebar-endpoint code' ),
	].map( ( node ) => node.textContent );
const activity = () =>
	[ ...container.querySelectorAll( '.shaped-kit-sidebar-activity li' ) ].map(
		( node ) => node.textContent
	);

beforeEach( () => {
	fetchLogs.mockReset();
	fetchLogs.mockResolvedValue( { items: [] } );
} );

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = null;
	}
} );

test( 'lists endpoints of switched-on products only, and Copy copies the exact URL', async () => {
	const writeText = jest.fn().mockResolvedValue();
	Object.assign( navigator, { clipboard: { writeText } } );
	await render( {
		products: [
			product( 'weather' ),
			product( 'off', { enabled: false } ),
			product( 'nourl', { endpoint_url: '' } ),
		],
	} );

	expect( endpoints() ).toEqual( [
		'https://site.test/wp-json/weather/mcp',
	] );
	await act( async () => button( /^Copy$/ ).click() );
	expect( writeText ).toHaveBeenCalledWith(
		'https://site.test/wp-json/weather/mcp'
	);
	expect( button( /^Copy$/ ) ).toBeUndefined();
	expect(
		container
			.querySelector( '.shaped-kit-sidebar-endpoint button' )
			.getAttribute( 'aria-label' )
	).toBe( 'Copy the Name weather endpoint' );
} );

test( 'with no product on it says so', async () => {
	await render( { products: [ product( 'off', { enabled: false } ) ] } );

	expect( endpoints() ).toEqual( [] );
	expect( container.textContent ).toContain( 'No product is on yet.' );
} );

test( 'shows the first few endpoints, and Show all reveals the rest', async () => {
	const many = Array.from( { length: SHOWN + 2 }, ( _, i ) =>
		product( `p${ i }` )
	);
	await render( { products: many } );

	expect( endpoints() ).toHaveLength( SHOWN );
	await act( async () => button( /Show all 7 products/ ).click() );
	expect( endpoints() ).toHaveLength( SHOWN + 2 );
	expect( button( /Show all/ ) ).toBeUndefined();
} );

test( 'no Show all when everything already fits', async () => {
	await render( {
		products: Array.from( { length: SHOWN }, ( _, i ) =>
			product( `p${ i }` )
		),
	} );

	expect( button( /Show all/ ) ).toBeUndefined();
} );

test( 'reads the last calls once, with product names, and never polls', async () => {
	jest.useFakeTimers();
	fetchLogs.mockResolvedValue( {
		items: [
			{
				id: 9,
				product: 'weather',
				ability: 'weather/get-context',
				outcome: 'ok',
				created_at: '2026-12-10 10:00:00',
			},
			{
				id: 8,
				product: 'gone',
				ability: 'gone/list',
				outcome: 'error',
				created_at: '2026-12-10 09:00:00',
			},
		],
	} );
	await render( { products: [ product( 'weather' ) ] } );

	expect( fetchLogs ).toHaveBeenCalledWith( { per_page: SHOWN } );
	expect( activity() ).toEqual( [
		'weather/get-contextName weather · ok · 2026-12-10 10:00:00',
		'gone/listgone · error · 2026-12-10 09:00:00',
	] );

	await act( async () => jest.advanceTimersByTime( 10 * 60 * 1000 ) );
	expect( fetchLogs ).toHaveBeenCalledTimes( 1 );
	jest.useRealTimers();
} );

test( 'a server that sends more rows than asked still shows only the last few', async () => {
	fetchLogs.mockResolvedValue( {
		items: Array.from( { length: SHOWN + 3 }, ( _, i ) => ( {
			id: i + 1,
			product: 'weather',
			ability: 'weather/get-context',
			outcome: 'ok',
			created_at: '2026-12-10 10:00:00',
		} ) ),
	} );
	await render( { products: [ product( 'weather' ) ] } );

	expect( activity() ).toHaveLength( SHOWN );
} );

test( 'no calls yet, and a failed read, read differently', async () => {
	await render( { products: [] } );
	expect( container.textContent ).toContain( 'No calls from AI apps yet.' );

	act( () => root.unmount() );
	container.remove();

	fetchLogs.mockRejectedValue( new Error( 'offline' ) );
	await render( { products: [] } );
	expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
		'described: offline'
	);
	expect( container.textContent ).not.toContain(
		'No calls from AI apps yet.'
	);
} );

test( 'the links open the right tabs', async () => {
	const onNavigateTab = jest.fn();
	await render( { products: [], onNavigateTab } );

	for ( const [ label, tab ] of [
		[ /Open Activity/, 'activity' ],
		[ /Diagnostics and troubleshooting/, 'settings' ],
		[ /Sign-in and connected apps/, 'connections' ],
		[ /Tools and sample prompts/, 'tools' ],
	] ) {
		await act( async () => button( label ).click() );
		expect( onNavigateTab ).toHaveBeenLastCalledWith( tab );
	}
} );
