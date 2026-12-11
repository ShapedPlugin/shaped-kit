/**
 * Tests for the Dashboard sidebar.
 *
 * Risks covered: an activity read that keeps polling, a server list that floods the sidebar, and a
 * failed read that looks like "no calls".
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
