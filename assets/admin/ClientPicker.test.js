/**
 * Tests for the app picker, mounted for real.
 *
 * Risks covered: a tile promising sign-in where the site cannot do it (the owner pastes a URL that never
 * connects), an app with no other way in shown as if a password would do, an app left off the grid,
 * and tiles a keyboard cannot reach or choose.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import ClientPicker, { badgeFor } from './ClientPicker';
import * as snippets from './snippets';
import { clients } from './snippets';

global.IS_REACT_ACT_ENVIRONMENT = true;

let container;
let root;
let onSelect;

const render = async ( props = {} ) => {
	onSelect = jest.fn();
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<ClientPicker
				oauth={ null }
				selected=""
				onSelect={ onSelect }
				{ ...props }
			/>
		);
	} );
};

const tiles = () => [
	...container.querySelectorAll( '.shaped-kit-client-tile' ),
];
const names = () =>
	tiles().map(
		( tile ) => tile.querySelector( '.shaped-kit-client-name' ).textContent
	);
const badgeOf = ( name ) =>
	tiles()
		.find(
			( tile ) =>
				tile.querySelector( '.shaped-kit-client-name' ).textContent ===
				name
		)
		.querySelector( '.shaped-kit-client-badge' );
const key = ( el, name ) =>
	act( () =>
		el.dispatchEvent(
			new KeyboardEvent( 'keydown', {
				key: name,
				bubbles: true,
				cancelable: true,
			} )
		)
	);

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = undefined;
	}
} );

const byKey = ( k ) => clients().find( ( client ) => client.key === k );
const ON = { enabled: true, open_registration: false };
const ON_OPEN = { enabled: true, open_registration: true };
const OFF = { enabled: false, open_registration: true };

describe( 'badgeFor', () => {
	test.each( [
		// Apps whose servers sign in and have no password way in.
		[ 'claude-web', ON, 'Sign in', 'info' ],
		[ 'claude-web', OFF, 'Needs sign-in turned on', 'warn' ],
		[ 'claude-web', null, 'Needs sign-in turned on', 'warn' ],
		[ 'chatgpt', OFF, 'Needs sign-in turned on', 'warn' ],
		// Signs in, with a password setup as the fallback.
		[ 'claude-desktop', ON, 'Sign in', 'info' ],
		[ 'claude-desktop', OFF, 'Paste a config + password', 'plain' ],
		[ 'claude-code', ON, 'Paste a command, then sign in', 'info' ],
		[ 'claude-code', OFF, 'Paste a command + password', 'plain' ],
		[ 'copilot', ON, 'Paste a config, then sign in', 'info' ],
		[ 'copilot', OFF, 'Paste a config + password', 'plain' ],
		// Signs in only while open registration is on.
		[ 'cursor', ON, 'Paste a config + password', 'plain' ],
		[ 'cursor', ON_OPEN, 'Paste a config, then sign in', 'info' ],
		[ 'cursor', OFF, 'Paste a config + password', 'plain' ],
		// No sign-in at all.
		[ 'codex', ON_OPEN, 'Paste a config + password', 'plain' ],
		[ 'gemini-cli', ON_OPEN, 'Paste a config + password', 'plain' ],
		[ 'generic', ON_OPEN, 'Paste a config + password', 'plain' ],
	] )( '%s with %j: %s', ( k, oauth, label, tone ) => {
		expect( badgeFor( byKey( k ), oauth ) ).toEqual( { label, tone } );
	} );

	test( 'only a real true turns sign-in on', () => {
		expect(
			badgeFor( byKey( 'claude-web' ), { enabled: 'true' } ).label
		).toBe( 'Needs sign-in turned on' );
		expect(
			badgeFor( byKey( 'cursor' ), {
				enabled: true,
				open_registration: 1,
			} ).label
		).toBe( 'Paste a config + password' );
	} );
} );

test( 'every app shows at once, with no search box and no Show all', async () => {
	await render( { oauth: ON } );

	expect( names() ).toEqual( clients().map( ( client ) => client.label ) );
	expect( names() ).toContain( 'Other' );
	expect( container.querySelector( 'input' ) ).toBeNull();
	expect(
		[ ...container.querySelectorAll( 'button' ) ].every( ( button ) =>
			button.classList.contains( 'shaped-kit-client-tile' )
		)
	).toBe( true );
} );

test( 'tiles show the site state: sign-in apps warn while sign-in is off', async () => {
	await render( { oauth: OFF } );
	expect( badgeOf( 'ChatGPT' ).textContent ).toBe(
		'Needs sign-in turned on'
	);
	expect( badgeOf( 'ChatGPT' ).className ).toContain( 'is-warn' );

	act( () => root.unmount() );
	container.remove();
	await render( { oauth: ON } );
	expect( badgeOf( 'ChatGPT' ).textContent ).toBe( 'Sign in' );
	expect( badgeOf( 'ChatGPT' ).className ).toContain( 'is-info' );
} );

test( 'clicking a tile picks that app, and the chosen one is marked pressed', async () => {
	await render( { selected: 'cursor' } );

	expect(
		tiles()
			.filter(
				( tile ) => 'true' === tile.getAttribute( 'aria-pressed' )
			)
			.map( ( tile ) => tile.textContent )
	).toEqual( [ expect.stringContaining( 'Cursor' ) ] );

	await act( async () => tiles()[ 3 ].click() );
	expect( onSelect ).toHaveBeenCalledWith( clients()[ 3 ].key );
} );

test( 'arrow keys move between tiles, Home and End jump, and Enter picks', async () => {
	await render();
	const list = tiles();

	act( () => list[ 0 ].focus() );
	await key( list[ 0 ], 'ArrowRight' );
	expect( document.activeElement ).toBe( list[ 1 ] );
	await key( list[ 1 ], 'ArrowDown' );
	expect( document.activeElement ).toBe( list[ 2 ] );
	await key( list[ 2 ], 'ArrowLeft' );
	expect( document.activeElement ).toBe( list[ 1 ] );
	await key( list[ 1 ], 'ArrowUp' );
	expect( document.activeElement ).toBe( list[ 0 ] );
	await key( list[ 0 ], 'ArrowUp' );
	expect( document.activeElement ).toBe( list[ 0 ] );
	await key( list[ 0 ], 'End' );
	expect( document.activeElement ).toBe( list[ list.length - 1 ] );
	await key( list[ list.length - 1 ], 'ArrowRight' );
	expect( document.activeElement ).toBe( list[ list.length - 1 ] );
	await key( list[ list.length - 1 ], 'Home' );
	expect( document.activeElement ).toBe( list[ 0 ] );

	// A native button turns Enter into a click.
	await act( async () => document.activeElement.click() );
	expect( onSelect ).toHaveBeenCalledWith( clients()[ 0 ].key );
} );

test( 'other keys are left alone', async () => {
	await render();
	const first = tiles()[ 0 ];
	act( () => first.focus() );

	const tab = new KeyboardEvent( 'keydown', {
		key: 'Tab',
		bubbles: true,
		cancelable: true,
	} );
	act( () => first.dispatchEvent( tab ) );

	expect( tab.defaultPrevented ).toBe( false );
	expect( document.activeElement ).toBe( first );
} );

test( 'a longer app list is never cut short', async () => {
	const many = Array.from( { length: 12 }, ( _, i ) => ( {
		key: `app-${ i }`,
		kind: 'config',
		label: `Agent ${ i }`,
		note: '',
	} ) );
	const spy = jest.spyOn( snippets, 'clients' ).mockReturnValue( many );

	await render();
	expect( names() ).toHaveLength( 12 );

	spy.mockRestore();
} );
