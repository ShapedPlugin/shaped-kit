/**
 * Tests for the toast notifications, mounted for real with fake timers.
 *
 * Risks covered: a failure that vanishes before it is read, markup or an error object from the server
 * rendered as HTML, a flood of copies from repeated clicks, a toast closing under the pointer or the
 * keyboard, timers left running after unmount, and an error not announced at once.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import { DEDUPE_MS, MAX_TOASTS, ToastProvider, useToast } from './Toast';

global.IS_REACT_ACT_ENVIRONMENT = true;

let container;
let root;
let toast;

const Probe = () => {
	toast = useToast().toast;
	return null;
};

const mount = async ( withProvider = true ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			withProvider ? (
				<ToastProvider>
					<Probe />
				</ToastProvider>
			) : (
				<Probe />
			)
		);
	} );
};

const items = () => [ ...container.querySelectorAll( '.shaped-kit-toast' ) ];
const texts = () => items().map( ( el ) => el.textContent.replace( '×', '' ) );
const fire = ( call ) => act( () => call() );
const wait = ( ms ) => act( () => jest.advanceTimersByTime( ms ) );

beforeEach( () => {
	jest.useFakeTimers();
} );

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		container.remove();
		root = undefined;
	}
	jest.useRealTimers();
} );

test( 'a success closes by itself, an error stays until closed', async () => {
	await mount();
	fire( () => toast.success( 'Saved.' ) );
	fire( () => toast.error( 'Could not save.' ) );

	await wait( 3999 );
	expect( texts() ).toEqual( [ 'Saved.', 'Could not save.' ] );

	await wait( 1 );
	expect( texts() ).toEqual( [ 'Could not save.' ] );

	await wait( 10 * 60 * 1000 );
	expect( texts() ).toEqual( [ 'Could not save.' ] );

	fire( () => container.querySelector( '.shaped-kit-toast-close' ).click() );
	expect( texts() ).toEqual( [] );
} );

test( 'a warning closes after 4.5 seconds, an info after 4', async () => {
	await mount();
	fire( () => toast.warning( 'Careful.' ) );
	fire( () => toast.info( 'Done.' ) );

	await wait( 4000 );
	expect( texts() ).toEqual( [ 'Careful.' ] );
	await wait( 500 );
	expect( texts() ).toEqual( [] );
} );

test( 'errors and warnings are announced at once, success and info politely', async () => {
	await mount();
	fire( () => toast.success( 's' ) );
	fire( () => toast.info( 'i' ) );
	fire( () => toast.warning( 'w' ) );
	fire( () => toast.error( 'e' ) );

	expect( items().map( ( el ) => el.getAttribute( 'role' ) ) ).toEqual( [
		'status',
		'status',
		'alert',
		'alert',
	] );
	expect(
		container
			.querySelector( '.shaped-kit-toasts' )
			.getAttribute( 'aria-label' )
	).toBe( 'Notifications' );
	expect(
		container
			.querySelector( '.shaped-kit-toast-close' )
			.getAttribute( 'aria-label' )
	).toBe( 'Dismiss' );
	expect( container.contains( document.activeElement ) ).toBe( false );
} );

test( 'server text is shown as text, and anything but a string is ignored', async () => {
	await mount();
	const hostile = '<img src=x onerror="window.pwned=1"><b>bold</b>';
	fire( () => toast.error( hostile ) );
	expect( texts() ).toEqual( [ hostile ] );
	expect( container.querySelector( 'img, b' ) ).toBeNull();

	let id;
	fire( () => {
		id = toast.error( { message: 'from an error object' } );
	} );
	fire( () => toast.success( '   ' ) );
	fire( () => toast.info( undefined ) );
	expect( id ).toBe( '' );
	expect( texts() ).toEqual( [ hostile ] );
} );

test( 'the same message again within 2 seconds refreshes it instead of stacking', async () => {
	await mount();
	fire( () => toast.success( 'Saved.' ) );
	await wait( 1500 );
	fire( () => toast.success( 'Saved.' ) );
	expect( texts() ).toEqual( [ 'Saved.' ] );

	// The refresh restarted the timer: it would have closed at 4000.
	await wait( 3999 );
	expect( texts() ).toEqual( [ 'Saved.' ] );
	await wait( 1 );
	expect( texts() ).toEqual( [] );

	fire( () => toast.error( 'Failed.' ) );
	fire( () => toast.success( 'Failed.' ) );
	await wait( DEDUPE_MS );
	fire( () => toast.error( 'Failed.' ) );
	expect( texts() ).toEqual( [ 'Failed.', 'Failed.', 'Failed.' ] );
} );

test( 'at most four stay, the oldest goes first and its timer with it', async () => {
	await mount();
	[ 'one', 'two', 'three', 'four', 'five' ].forEach( ( text ) =>
		fire( () => toast.success( text ) )
	);

	expect( MAX_TOASTS ).toBe( 4 );
	expect( texts() ).toEqual( [ 'two', 'three', 'four', 'five' ] );
	expect( jest.getTimerCount() ).toBe( 4 );
} );

test( 'hover pauses the timer and leaving resumes it with the time that was left', async () => {
	await mount();
	fire( () => toast.success( 'Saved.' ) );
	await wait( 3000 );

	const el = items()[ 0 ];
	fire( () =>
		el.dispatchEvent(
			new MouseEvent( 'mouseover', {
				bubbles: true,
				relatedTarget: document.body,
			} )
		)
	);
	expect( el.classList.contains( 'is-paused' ) ).toBe( true );
	await wait( 60 * 1000 );
	expect( texts() ).toEqual( [ 'Saved.' ] );

	fire( () =>
		el.dispatchEvent(
			new MouseEvent( 'mouseout', {
				bubbles: true,
				relatedTarget: document.body,
			} )
		)
	);
	await wait( 999 );
	expect( texts() ).toEqual( [ 'Saved.' ] );
	await wait( 1 );
	expect( texts() ).toEqual( [] );
} );

test( 'keyboard focus pauses it too, and a repeat while paused does not restart the timer', async () => {
	await mount();
	const outside = document.createElement( 'button' );
	document.body.appendChild( outside );

	fire( () => toast.info( 'Done.' ) );
	await wait( 1000 );
	fire( () => container.querySelector( '.shaped-kit-toast-close' ).focus() );
	await wait( 500 );
	// Within the 2 second window: refreshes the paused toast, leaves its timer stopped.
	fire( () => toast.info( 'Done.' ) );
	await wait( 60 * 1000 );
	expect( texts() ).toEqual( [ 'Done.' ] );

	fire( () => outside.focus() );
	await wait( 3999 );
	expect( texts() ).toEqual( [ 'Done.' ] );
	await wait( 1 );
	expect( texts() ).toEqual( [] );
	outside.remove();
} );

test( 'dismiss closes a toast by its id', async () => {
	await mount();
	let id;
	fire( () => {
		id = toast.error( 'Failed.' );
	} );
	fire( () => toast.dismiss( id ) );
	expect( texts() ).toEqual( [] );
} );

test( 'unmounting leaves no timer running', async () => {
	await mount();
	fire( () => toast.success( 'a' ) );
	fire( () => toast.warning( 'b' ) );
	expect( jest.getTimerCount() ).toBe( 2 );

	act( () => root.unmount() );
	container.remove();
	root = undefined;
	expect( jest.getTimerCount() ).toBe( 0 );
} );

test( 'outside a provider the methods do nothing', async () => {
	await mount( false );
	let id;
	fire( () => {
		id = toast.error( 'Failed.' );
	} );
	expect( id ).toBe( '' );
	expect( container.querySelector( '.shaped-kit-toast' ) ).toBeNull();
} );
