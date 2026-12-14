/**
 * Tests for the password setup mounted on its own, as the connect wizard mounts it.
 *
 * Risks covered: a password that leaks into a link or survives past its time, text built for the wrong
 * app or for a product that is off, a password named after the wrong app, and a TLS switch that turns
 * off certificate checks on a real site.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import PasswordSetup, {
	AppPasswordsCard,
	useCredentials,
} from './PasswordSetup';
import { createAppPassword, revokeAppPasswords } from './api';
import {
	PASSWORD_TTL_MS,
	loadPassword,
	savePassword,
	storageKeyFor,
} from './passwordStore';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	createAppPassword: jest.fn(),
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	revokeAppPasswords: jest.fn(),
} ) );

const mockSuccess = jest.fn();
jest.mock( './Toast', () => ( {
	useToast: () => ( { toast: { success: mockSuccess } } ),
} ) );

jest.mock( './connectionTest', () => ( {
	...jest.requireActual( './connectionTest' ),
	testConnection: jest.fn(),
} ) );

let container;
let root;

const SUPPORT = { available: true, user_login: 'admin' };
const product = (
	url = 'https://shop.example/wp-json/location-weather/mcp'
) => ( {
	slug: 'location-weather',
	name: 'Location Weather',
	enabled: true,
	endpoint_url: url,
} );

const Harness = ( { client, products, support = SUPPORT } ) => {
	const credentials = useCredentials( support );
	return (
		<PasswordSetup
			client={ client }
			products={ products }
			support={ support }
			environment={ { type: 'production', is_ssl: true } }
			credentials={ credentials }
		/>
	);
};

const render = async ( props ) => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <Harness { ...props } /> );
	} );
};

const snippet = () => container.querySelector( 'pre code' )?.textContent;
const button = ( pattern ) =>
	[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		pattern.test( b.textContent )
	);
const passwordInput = () =>
	container.querySelector( '.shaped-kit-password input' );
const tlsBox = () => container.querySelector( '.shaped-kit-check input' );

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

beforeEach( () => {
	window.localStorage.clear();
	createAppPassword.mockReset();
	revokeAppPasswords.mockReset();
	mockSuccess.mockReset();
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	jest.useRealTimers();
} );

test( 'the text is built for the chosen app and products, and the typed password reaches only that text', async () => {
	await render( { client: 'cursor', products: [ product() ] } );

	await type( passwordInput(), 'abcd efgh ijkl' );

	const text = snippet();
	expect( text ).toContain( '"mcpServers"' );
	expect( text ).toContain( 'location-weather' );
	expect( text ).toContain(
		'https://shop.example/wp-json/location-weather/mcp'
	);
	expect( text ).toContain(
		/* spaces dropped, as WordPress ignores them */ btoa(
			'admin:abcdefghijkl'
		)
	);
	expect(
		[ ...container.querySelectorAll( '[href]' ) ].some( ( el ) =>
			el.getAttribute( 'href' ).includes( 'abcd' )
		)
	).toBe( false );
} );

test( 'with no product on there is nothing to paste', async () => {
	await render( { client: 'cursor', products: [] } );

	expect( snippet() ).toBeUndefined();
	expect( container.textContent ).toContain( 'Turn on a product' );
} );

test( 'Create names the password after the chosen app and fills the form from the answer', async () => {
	createAppPassword.mockResolvedValue( {
		name: 'Shaped Kit MCP - Cursor',
		username: 'editor-one',
		password: 'made once',
	} );
	await render( { client: 'cursor', products: [ product() ] } );

	await act( async () => button( /Create application password/ ).click() );

	expect( createAppPassword ).toHaveBeenCalledWith(
		'Shaped Kit MCP - Cursor'
	);
	expect( passwordInput().value ).toBe( 'made once' );
	expect( snippet() ).toContain( btoa( 'editor-one:madeonce' ) );
	expect(
		container.querySelector( '.shaped-kit-created' ).textContent
	).toContain( 'shows this password only once' );
} );

test( 'a password kept in this browser comes back, then goes from the page when its time is up', async () => {
	jest.useFakeTimers();
	savePassword( storageKeyFor( 'admin' ), 'kept one' );
	await render( { client: 'cursor', products: [ product() ] } );

	expect( passwordInput().value ).toBe( 'kept one' );

	await act( async () => jest.advanceTimersByTime( 24 * 60 * 60 * 1000 ) );
	expect( passwordInput().value ).toBe( '' );
	expect( snippet() ).not.toContain( btoa( 'admin:kept one' ) );
} );

test.each( [
	[ 'claude-desktop', 'https://shop.local/wp-json/x/mcp', true ],
	[ 'claude-desktop', 'https://shop.example/wp-json/x/mcp', false ],
	[ 'gemini-cli', 'https://shop.test/wp-json/x/mcp', true ],
] )(
	'%s on %s offers the self-signed certificate switch, ticked: %s',
	async ( client, url, ticked ) => {
		await render( { client, products: [ product( url ) ] } );

		expect( tlsBox().checked ).toBe( ticked );
	}
);

test( 'apps that cannot take the switch never get it', async () => {
	await render( {
		client: 'cursor',
		products: [ product( 'https://shop.local/wp-json/x/mcp' ) ],
	} );

	expect( tlsBox() ).toBeNull();
} );

describe( 'AppPasswordsCard', () => {
	const KEY = storageKeyFor( 'admin' );

	const CardHarness = ( { support } ) => {
		const credentials = useCredentials( support );
		return (
			<>
				<AppPasswordsCard
					support={ support }
					credentials={ credentials }
				/>
				<output data-password={ credentials.password } />
			</>
		);
	};

	const renderCard = async ( support = SUPPORT ) => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		await act( async () => {
			root.render( <CardHarness support={ support } /> );
		} );
	};

	const pagePassword = () =>
		container.querySelector( 'output' ).dataset.password;

	test( 'Create shows the new password once, keeps it in this browser and never puts it in a link', async () => {
		createAppPassword.mockResolvedValue( {
			name: 'Shaped Kit MCP',
			username: 'admin',
			password: 'abcd efgh ijkl',
		} );
		await renderCard( { ...SUPPORT, manage_url: '/wp-admin/profile.php' } );

		await act( async () =>
			button( /Create application password/ ).click()
		);

		// No name: the server's default name is used.
		expect( createAppPassword ).toHaveBeenCalledWith();
		expect( container.querySelector( 'input[readonly]' ).value ).toBe(
			'abcd efgh ijkl'
		);
		expect( loadPassword( KEY ).password ).toBe( 'abcd efgh ijkl' );
		expect(
			[ ...container.querySelectorAll( '[href]' ) ].some( ( el ) =>
				el.getAttribute( 'href' ).includes( 'abcd' )
			)
		).toBe( false );
	} );

	test( 'a password kept from earlier is never shown in the card', async () => {
		savePassword( KEY, 'kept from before' );
		await renderCard();

		expect( pagePassword() ).toBe( 'kept from before' );
		expect(
			container.querySelector( '.shaped-kit-app-passwords' ).innerHTML
		).not.toContain( 'kept from before' );
	} );

	test( 'a failed create says why and keeps nothing', async () => {
		createAppPassword.mockRejectedValue( new Error( 'no' ) );
		await renderCard();

		await act( async () =>
			button( /Create application password/ ).click()
		);

		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'described: no'
		);
		expect( container.querySelector( 'input[readonly]' ) ).toBeNull();
		expect( loadPassword( KEY ).password ).toBe( '' );
	} );

	test( 'Revoke all asks first, and Cancel revokes nothing', async () => {
		await renderCard();

		await act( async () => button( /^Revoke all/ ).click() );
		expect( revokeAppPasswords ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'Revoke every password Shaped Kit made' );

		await act( async () => button( /^Cancel$/ ).click() );
		expect( revokeAppPasswords ).not.toHaveBeenCalled();
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect( button( /^Revoke all/ ) ).toBeDefined();
	} );

	test( 'a confirmed revoke clears the password from the page and the browser, then says so in a toast', async () => {
		createAppPassword.mockResolvedValue( {
			name: 'Shaped Kit MCP',
			username: 'admin',
			password: 'abcd efgh ijkl',
		} );
		revokeAppPasswords.mockResolvedValue( {
			revoked: 2,
			message: '2 Shaped Kit application passwords revoked.',
		} );
		await renderCard();
		await act( async () =>
			button( /Create application password/ ).click()
		);

		await act( async () => button( /^Revoke all/ ).click() );
		await act( async () => button( /Confirm revoke all/ ).click() );

		expect( revokeAppPasswords ).toHaveBeenCalledTimes( 1 );
		expect( pagePassword() ).toBe( '' );
		expect( loadPassword( KEY ).password ).toBe( '' );
		expect( container.querySelector( 'input[readonly]' ) ).toBeNull();
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect( mockSuccess ).toHaveBeenCalledWith(
			'2 Shaped Kit application passwords revoked.'
		);
	} );

	test( 'a failed revoke says why inline and keeps the password', async () => {
		savePassword( KEY, 'kept from before' );
		revokeAppPasswords.mockRejectedValue( new Error( 'down' ) );
		await renderCard();

		await act( async () => button( /^Revoke all/ ).click() );
		await act( async () => button( /Confirm revoke all/ ).click() );

		expect( mockSuccess ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain( 'described: down' );
		expect( pagePassword() ).toBe( 'kept from before' );
		expect( loadPassword( KEY ).password ).toBe( 'kept from before' );
	} );

	test( 'with application passwords off, both buttons are off and the reason shows', async () => {
		await renderCard( {
			available: false,
			reason: 'user_disabled',
			user_login: 'admin',
		} );

		expect( button( /Create application password/ ).disabled ).toBe( true );
		expect( button( /^Revoke all/ ).disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Application passwords are off for your user account.'
		);
	} );
} );

describe( 'one password across the page', () => {
	// The card is one copy; `output` elements show the others, as the wizards and Tools hold them.
	const Page = () => {
		const card = useCredentials( SUPPORT );
		const wizard = useCredentials( SUPPORT );
		const otherUser = useCredentials( {
			available: true,
			user_login: 'editor',
		} );
		return (
			<>
				<AppPasswordsCard support={ SUPPORT } credentials={ card } />
				<output data-copy="wizard" data-password={ wizard.password } />
				<output
					data-copy="other-user"
					data-password={ otherUser.password }
				/>
			</>
		);
	};

	const renderPage = async () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		await act( async () => {
			root.render( <Page /> );
		} );
	};

	const copy = ( name ) =>
		container.querySelector( `[data-copy="${ name }"]` ).dataset.password;

	test( 'a password made or revoked in one place reaches the other copies of the same user only', async () => {
		savePassword( storageKeyFor( 'editor' ), 'editor pass' );
		createAppPassword.mockResolvedValue( {
			name: 'Shaped Kit MCP',
			username: 'admin',
			password: 'abcd efgh ijkl',
		} );
		revokeAppPasswords.mockResolvedValue( { message: 'revoked' } );
		await renderPage();

		await act( async () =>
			button( /Create application password/ ).click()
		);
		expect( copy( 'wizard' ) ).toBe( 'abcd efgh ijkl' );
		expect( copy( 'other-user' ) ).toBe( 'editor pass' );

		await act( async () => button( /^Revoke all/ ).click() );
		await act( async () => button( /Confirm revoke all/ ).click() );
		expect( copy( 'wizard' ) ).toBe( '' );
		expect( copy( 'other-user' ) ).toBe( 'editor pass' );
	} );

	test( 'a password passed to another copy still goes from it when its time is up', async () => {
		jest.useFakeTimers();
		createAppPassword.mockResolvedValue( {
			name: 'Shaped Kit MCP',
			username: 'admin',
			password: 'abcd efgh ijkl',
		} );
		await renderPage();
		await act( async () =>
			button( /Create application password/ ).click()
		);
		expect( copy( 'wizard' ) ).toBe( 'abcd efgh ijkl' );

		await act( async () => {
			jest.advanceTimersByTime( PASSWORD_TTL_MS + 1 );
		} );

		expect( copy( 'wizard' ) ).toBe( '' );
	} );

	test( 'with storage blocked the other copies still get the password', async () => {
		const blocked = jest
			.spyOn( window.Storage.prototype, 'setItem' )
			.mockImplementation( () => {
				throw new Error( 'blocked' );
			} );
		createAppPassword.mockResolvedValue( {
			name: 'Shaped Kit MCP',
			username: 'admin',
			password: 'abcd efgh ijkl',
		} );
		try {
			await renderPage();
			await act( async () =>
				button( /Create application password/ ).click()
			);
			expect( copy( 'wizard' ) ).toBe( 'abcd efgh ijkl' );
		} finally {
			blocked.mockRestore();
		}
	} );
} );
