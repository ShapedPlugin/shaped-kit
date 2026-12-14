import { createRoot } from '@wordpress/element';
import { act } from 'react';
import OauthPanel from './OauthPanel';
import {
	disconnectAllOauthConnections,
	disconnectOauthConnection,
	fetchOauthConnections,
	fetchOauthPolicy,
	fetchOauthSettings,
	saveOauthPolicy,
	saveOauthSettings,
} from './api';
import {
	clearDiscoveryPass,
	discoveryPass,
	runDiscovery,
} from './discoveryTest';

global.IS_REACT_ACT_ENVIRONMENT = true;

// The discovery module's real behaviour has its own tests; here only its answers matter.
jest.mock( './discoveryTest', () => ( {
	DISCOVERY_EVENT: 'shaped-kit:browser-discovery',
	clearDiscoveryPass: jest.fn(),
	discoveryPass: jest.fn( () => '' ),
	guidance: { no_product: 'Switch on a product first.' },
	runDiscovery: jest.fn(),
} ) );

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => error?.message || 'Error' ),
	disconnectAllOauthConnections: jest.fn(),
	disconnectOauthConnection: jest.fn(),
	fetchOauthConnections: jest.fn(),
	fetchOauthPolicy: jest.fn(),
	fetchOauthSettings: jest.fn(),
	saveOauthPolicy: jest.fn(),
	saveOauthSettings: jest.fn(),
} ) );

// Action results are toasts; here only what was said, and of which kind, matters.
const mockToast = { success: jest.fn(), error: jest.fn() };
jest.mock( './Toast', () => ( { useToast: () => ( { toast: mockToast } ) } ) );

// A REST error as apiFetch rejects with it.
const restError = ( code, message, data = {} ) => ( { code, message, data } );

describe( 'OauthPanel', () => {
	let container;
	let root;

	const settings = {
		enabled: true,
		live_connections: 3,
		connect_capability: 'manage_options',
	};
	const policy = {
		policy: { mode: 'any', origins: [], cimd_urls: [] },
		affected_apps: [],
	};
	// The shape GET /oauth/connections answers with (OauthController::get_connections()).
	const connections = [
		{
			id: 4,
			client_id: 'https://client.example/meta.json',
			client_name: 'Safe App <b>text</b>',
			client_type: 'cimd',
			publisher_host: 'client.example',
			redirect_hosts: [ 'callback.example' ],
			resource: 'https://site.example/wp-json/demo/mcp',
			product_name: 'Demo',
			user_id: 1,
			user_name: 'Site Owner',
			user_exists: true,
			user_can_connect: true,
			connected_at: 1700000000,
			last_used_at: null,
		},
		{
			id: 5,
			client_id: 'skc_dcr',
			client_name: 'Registered App',
			client_type: 'dcr',
			publisher_host: 'should-not-show.example',
			redirect_hosts: [ 'claude.ai', 'other.example' ],
			resource: 'https://site.example/wp-json/gone/mcp',
			product_name: '',
			user_id: 2,
			user_name: 'Editor',
			user_exists: true,
			user_can_connect: false,
			connected_at: 1700000001,
			last_used_at: 1700000500,
		},
		{
			id: 6,
			client_id: 'skc_orphan',
			client_name: 'Orphan App',
			client_type: 'dcr',
			publisher_host: '',
			redirect_hosts: [],
			resource: 'https://site.example/wp-json/demo/mcp',
			product_name: 'Demo',
			user_id: 99,
			user_name: '',
			user_exists: false,
			user_can_connect: false,
			connected_at: 1700000002,
			last_used_at: null,
		},
	];

	const text = () => container.textContent;
	const button = ( label ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( node ) => node.textContent === label
		);
	const rowFor = ( name ) =>
		[ ...container.querySelectorAll( 'tbody tr' ) ].find( ( row ) =>
			row.textContent.includes( name )
		);
	const click = ( node ) => act( async () => node.click() );
	const submit = ( form ) =>
		act( async () => {
			form.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);
		} );
	const type = ( node, value ) =>
		act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				Object.getPrototypeOf( node ),
				'value'
			).set;
			setter.call( node, value );
			node.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	const mount = () => act( async () => root.render( <OauthPanel /> ) );

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		discoveryPass.mockReturnValue( '' );
		fetchOauthSettings.mockResolvedValue( settings );
		fetchOauthPolicy.mockResolvedValue( policy );
		fetchOauthConnections.mockResolvedValue( connections );
		saveOauthSettings.mockResolvedValue( settings );
		saveOauthPolicy.mockResolvedValue( policy );
		disconnectOauthConnection.mockResolvedValue( { disconnected: true } );
		disconnectAllOauthConnections.mockResolvedValue( {
			disconnected: true,
		} );
	} );

	afterEach( async () => {
		await act( async () => root.unmount() );
		container.remove();
		jest.clearAllMocks();
	} );

	describe( 'the connected-apps list', () => {
		beforeEach( mount );

		test( 'shows a beta switch and app names as plain text', () => {
			expect( text() ).toContain( 'Beta' );
			expect( text() ).toContain( 'Enabled' );
			expect(
				container
					.querySelector( 'input[role="switch"]' )
					.getAttribute( 'type' )
			).toBe( 'checkbox' );
			expect( text() ).toContain( 'Safe App <b>text</b>' );
			expect( container.querySelector( 'tbody b' ) ).toBeNull();
		} );

		test( 'claims a publisher only for a metadata-document app (E331)', () => {
			const cimd = rowFor( 'Safe App' ).textContent;
			expect( cimd ).toContain( 'Published by: client.example' );
			expect( cimd ).toContain( 'Returns to: callback.example' );

			const dcr = rowFor( 'Registered App' ).textContent;
			expect( dcr ).not.toContain( 'Published by' );
			expect( dcr ).not.toContain( 'should-not-show.example' );
			expect( dcr ).toContain( 'Returns to: claude.ai, other.example' );
			expect( dcr ).toContain( 'the publisher is not verified' );
		} );

		test( 'shows user, product, readable times, and grants that can no longer work (E290, E326)', () => {
			const cimd = rowFor( 'Safe App' ).textContent;
			expect( cimd ).toContain( 'Site Owner' );
			expect( cimd ).toContain( 'Demo' );
			expect( cimd ).toContain(
				new Date( 1700000000 * 1000 ).toLocaleString()
			);
			expect( cimd ).toContain( 'Never' );
			expect( cimd ).not.toContain( '1700000000' );
			expect( cimd ).not.toContain( 'Disconnect the app' );
			expect( cimd ).not.toContain( 'may no longer connect' );

			const dcr = rowFor( 'Registered App' ).textContent;
			expect( dcr ).toContain( 'gone/mcp' );
			expect( dcr ).toContain( 'may no longer connect' );

			const orphan = rowFor( 'Orphan App' ).textContent;
			expect( orphan ).toContain( 'Deleted user' );
			expect( orphan ).toContain( 'no longer exists' );
		} );

		test( 'names the app on each Disconnect button', () => {
			expect(
				rowFor( 'Registered App' )
					.querySelector( 'button' )
					.getAttribute( 'aria-label' )
			).toBe( 'Disconnect Registered App' );
		} );
	} );

	test( 'a failed load says why and can be retried, instead of loading forever', async () => {
		fetchOauthSettings.mockRejectedValueOnce(
			restError( 'rest_no_route', 'No route.' )
		);
		await mount();

		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'No route.' );
		expect( text() ).not.toContain( 'Loading' );

		await click( button( 'Retry' ) );
		expect( text() ).toContain( 'Connected apps' );
	} );

	test( 'keeps the OAuth card shell while settings are loading', async () => {
		let resolveSettings;
		const settingsPromise = new Promise( ( resolve ) => {
			resolveSettings = resolve;
		} );
		fetchOauthSettings.mockReturnValueOnce( settingsPromise );

		await act( async () => root.render( <OauthPanel /> ) );

		expect(
			container.querySelector( '.shaped-kit-oauth-panel' )
		).not.toBeNull();
		expect(
			container.querySelector( '.shaped-kit-oauth-card' )
		).not.toBeNull();
		expect( text() ).toContain( 'Loading OAuth settings…' );
		expect( text() ).not.toContain( 'No connected apps.' );

		resolveSettings( settings );
	} );

	describe( 'the switch', () => {
		beforeEach( mount );

		const toggle = () =>
			click( container.querySelector( 'input[type="checkbox"]' ) );

		test( 'sends only the switch, never an unsaved capability edit', async () => {
			await type(
				container.querySelector( '#shaped-kit-oauth-capability' ),
				''
			);
			await toggle();

			expect( saveOauthSettings ).toHaveBeenCalledWith( {
				enabled: false,
			} );
		} );

		test( 'turning off asks with the server’s count, then confirms and reloads every list', async () => {
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'confirmation_required', 'Confirm.', {
					status: 400,
					connections: 1,
				} )
			);
			await toggle();

			expect( text() ).toContain(
				'Turning OAuth off disconnects 1 active connection. Turning it on again does not bring it back.'
			);

			fetchOauthConnections.mockResolvedValue( [] );
			saveOauthSettings.mockResolvedValueOnce( {
				...settings,
				enabled: false,
				live_connections: 0,
			} );
			await click( button( 'Confirm and turn off' ) );

			expect( saveOauthSettings ).toHaveBeenLastCalledWith( {
				enabled: false,
				confirm_disable: true,
			} );
			expect( fetchOauthConnections ).toHaveBeenCalledTimes( 2 );
			expect( text() ).toContain( 'No connected apps.' );
			expect( text() ).not.toContain( 'Confirm and turn off' );
		} );

		test( 'a refused turn-on lists only the failed checks', async () => {
			fetchOauthSettings.mockResolvedValue( {
				...settings,
				enabled: false,
			} );
			await act( async () => root.render( <OauthPanel key="off" /> ) );

			saveOauthSettings.mockRejectedValueOnce(
				restError( 'self_check_failed', 'Checks failed.', {
					status: 400,
					checks: {
						home_https: { ok: true, code: 'ok' },
						pretty_urls: { ok: false, code: 'plain_permalinks' },
						loopback_token: { ok: false, code: 'request_failed' },
					},
				} )
			);
			await toggle();

			expect( saveOauthSettings ).toHaveBeenCalledWith( {
				enabled: true,
			} );
			const items = [
				...container.querySelectorAll( '.shaped-kit-oauth-checks li' ),
			].map( ( node ) => node.textContent );
			expect( items ).toEqual( [
				'Pretty permalinks are on.',
				'The site can reach its own token endpoint.',
			] );
			// A non-loopback failure can never be skipped, so the browser test is not offered.
			expect( text() ).toContain( 'Fix the other checks first' );
			expect(
				[ ...container.querySelectorAll( 'button' ) ].find(
					( node ) => node.textContent === 'Test discovery'
				)
			).toBeUndefined();
		} );

		describe( 'loopback-only failures (D-O13)', () => {
			const failLoopback = async () => {
				fetchOauthSettings.mockResolvedValue( {
					...settings,
					enabled: false,
					checks_skipped: false,
				} );
				await act( async () =>
					root.render( <OauthPanel key="off" /> )
				);
				saveOauthSettings.mockRejectedValueOnce(
					restError( 'self_check_failed', 'Checks failed.', {
						checks: {
							loopback_as: { ok: false },
							loopback_token: { ok: false },
						},
					} )
				);
				await toggle();
			};
			const announce = () =>
				act( async () =>
					window.dispatchEvent(
						new Event( 'shaped-kit:browser-discovery' )
					)
				);

			test( 'the test runs here, and only a pass offers turn on anyway', async () => {
				await failLoopback();
				expect( button( 'Turn on anyway' ) ).toBeUndefined();

				runDiscovery.mockResolvedValueOnce( {
					passed: false,
					guidanceKey: null,
					results: [
						{
							steps: [
								{ ok: false, message: 'Metadata blocked.' },
							],
						},
					],
				} );
				await click( button( 'Test discovery' ) );
				expect( text() ).toContain( 'Metadata blocked.' );
				expect( button( 'Turn on anyway' ) ).toBeUndefined();

				discoveryPass.mockReturnValue( 'skdiscover_pass' );
				runDiscovery.mockResolvedValueOnce( {
					passed: true,
					guidanceKey: null,
					results: [ { steps: [ { ok: true, message: 'ok' } ] } ],
				} );
				await click( button( 'Test discovery' ) );
				expect( text() ).toContain(
					'The browser discovery test passed.'
				);

				saveOauthSettings.mockResolvedValueOnce( {
					...settings,
					enabled: true,
					checks_skipped: true,
				} );
				await click( button( 'Turn on anyway' ) );
				expect( saveOauthSettings ).toHaveBeenLastCalledWith( {
					enabled: true,
					turn_on_anyway: true,
					browser_discovery_credential: 'skdiscover_pass',
				} );
				expect( clearDiscoveryPass ).toHaveBeenCalled();
			} );

			test( 'a pass from the connect drawer arrives by event, and an expired one goes', async () => {
				await failLoopback();

				discoveryPass.mockReturnValue( 'skdiscover_drawer' );
				await announce();
				expect( button( 'Turn on anyway' ) ).toBeDefined();

				discoveryPass.mockReturnValue( '' );
				await announce();
				expect( button( 'Turn on anyway' ) ).toBeUndefined();
			} );

			test( 'no switched-on product is explained', async () => {
				await failLoopback();
				runDiscovery.mockResolvedValueOnce( {
					passed: false,
					guidanceKey: 'no_product',
					results: [],
				} );
				await click( button( 'Test discovery' ) );
				expect( text() ).toContain( 'Switch on a product first.' );
			} );
		} );

		test( 'reports persisted skipped checks', async () => {
			fetchOauthSettings.mockResolvedValue( {
				...settings,
				checks_skipped: true,
			} );
			await act( async () =>
				root.render( <OauthPanel key="skipped" /> )
			);
			expect( text() ).toContain(
				'Self-checks skipped: loopback blocked.'
			);
		} );
	} );

	describe( 'the connection capability', () => {
		beforeEach( mount );

		test( 'saves the trimmed value and warns about a broad capability', async () => {
			const field = container.querySelector(
				'#shaped-kit-oauth-capability'
			);
			expect( text() ).not.toContain( 'every subscriber' );

			await type( field, ' read ' );
			expect( text() ).toContain( 'every subscriber' );

			saveOauthSettings.mockResolvedValueOnce( {
				...settings,
				connect_capability: 'read',
			} );
			await submit( field.closest( 'form' ) );

			expect( saveOauthSettings ).toHaveBeenCalledWith( {
				connect_capability: 'read',
			} );
		} );
	} );

	describe( 'open registration', () => {
		beforeEach( mount );

		const box = () =>
			container.querySelector( '#shaped-kit-oauth-open-registration' );

		test( 'is off by default, sends only its own field and shows the server’s answer', async () => {
			expect( box().checked ).toBe( false );
			expect( text() ).not.toContain( 'anyone can register' );

			saveOauthSettings.mockResolvedValueOnce( {
				...settings,
				open_registration: true,
			} );
			await click( box() );

			expect( saveOauthSettings ).toHaveBeenCalledWith( {
				open_registration: true,
			} );
			expect( box().checked ).toBe( true );
			expect( text() ).toContain( 'anyone can register' );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Open registration is on.'
			);
			expect( fetchOauthConnections ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'a refused save says why and leaves the box as the server has it', async () => {
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'oauth_server_error', 'Could not save.' )
			);
			await click( box() );

			expect( mockToast.error ).toHaveBeenCalledWith( 'Could not save.' );
			expect( text() ).not.toContain( 'Could not save.' );
			expect( box().checked ).toBe( false );
			expect( box().disabled ).toBe( false );
		} );

		test( 'the notice and the box follow the server’s answer, not the click', async () => {
			saveOauthSettings.mockResolvedValueOnce( {
				...settings,
				open_registration: false,
			} );
			await click( box() );

			expect( mockToast.success ).toHaveBeenCalledWith(
				'Open registration is off.'
			);
			expect( box().checked ).toBe( false );
		} );

		test( 'turning it off sends false', async () => {
			fetchOauthSettings.mockResolvedValueOnce( {
				...settings,
				open_registration: true,
			} );
			await act( async () => root.unmount() );
			root = createRoot( container );
			await mount();
			expect( box().checked ).toBe( true );

			await click( box() );
			expect( saveOauthSettings ).toHaveBeenCalledWith( {
				open_registration: false,
			} );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Open registration is off.'
			);
		} );
	} );

	test( 'says when this request reached WordPress over plain HTTP', async () => {
		await mount();
		expect( text() ).not.toContain( 'over plain HTTP' );

		await act( async () => root.unmount() );
		root = createRoot( container );
		fetchOauthSettings.mockResolvedValue( {
			...settings,
			enabled: false,
			paused_insecure_request: true,
		} );
		await mount();
		expect( text() ).toContain( 'over plain HTTP' );
		expect( text() ).toContain( 'wp-config.php' );
	} );

	describe( 'a pause for an insecure address', () => {
		const paused = {
			...settings,
			enabled: false,
			paused_insecure_address: true,
		};
		const showPaused = async () => {
			fetchOauthSettings.mockResolvedValue( paused );
			await mount();
		};

		test( 'says why OAuth is off only while paused', async () => {
			await mount();
			expect( text() ).not.toContain( 'switched on but paused' );
			expect( button( 'Turn off completely' ) ).toBeUndefined();

			await act( async () => root.unmount() );
			root = createRoot( container );
			await showPaused();
			expect( text() ).toContain( 'switched on but paused' );
			expect( text() ).toContain( 'resume on their own' );
		} );

		test( 'turning off completely goes through the usual confirmation', async () => {
			await showPaused();
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'confirmation_required', 'Confirm.', {
					status: 400,
					connections: 2,
				} )
			);
			await click( button( 'Turn off completely' ) );
			expect( saveOauthSettings ).toHaveBeenLastCalledWith( {
				enabled: false,
			} );
			expect( text() ).toContain( 'disconnects 2 active connections' );

			const off = { ...paused, paused_insecure_address: false };
			fetchOauthSettings.mockResolvedValue( off );
			saveOauthSettings.mockResolvedValueOnce( off );
			await click( button( 'Confirm and turn off' ) );
			expect( saveOauthSettings ).toHaveBeenLastCalledWith( {
				enabled: false,
				confirm_disable: true,
			} );
			expect( text() ).not.toContain( 'switched on but paused' );
			expect( mockToast.success ).toHaveBeenCalledWith( 'OAuth is off.' );
		} );

		test( 'a failed turn-off says why and keeps the notice', async () => {
			await showPaused();
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'oauth_server_error', 'Could not switch off.' )
			);
			await click( button( 'Turn off completely' ) );
			expect( mockToast.error ).toHaveBeenCalledWith(
				'Could not switch off.'
			);
			expect( text() ).toContain( 'switched on but paused' );
			expect( button( 'Turn off completely' ).disabled ).toBe( false );
		} );
	} );

	describe( 'the last refused registration', () => {
		const now = 1700000000;
		const show = async ( refused ) => {
			fetchOauthSettings.mockResolvedValue( {
				...settings,
				registration_refused: refused,
			} );
			await mount();
		};

		beforeEach( () => {
			jest.spyOn( Date, 'now' ).mockReturnValue( now * 1000 );
		} );
		afterEach( () => Date.now.mockRestore() );

		test( 'names each reason with its time, while open registration is off too', async () => {
			await show( { at: now - 60, reason: 'address_limit' } );
			expect( text() ).toContain( 'Registrations were refused on' );
			expect( text() ).toContain(
				new Date( ( now - 60 ) * 1000 ).toLocaleString()
			);
			expect( text() ).toContain( 'one address reached its limit' );
			expect( text() ).not.toContain( 'anyone can register' );

			await act( async () => root.unmount() );
			root = createRoot( container );
			await show( { at: now - 60, reason: 'pool_full' } );
			expect( text() ).toContain( '200 registered apps' );
		} );

		test( 'shows a refusal up to seven days old and no older', async () => {
			await show( { at: now - 7 * 86400, reason: 'pool_full' } );
			expect( text() ).toContain( 'Registrations were refused on' );

			await act( async () => root.unmount() );
			root = createRoot( container );
			await show( { at: now - 7 * 86400 - 1, reason: 'pool_full' } );
			expect( text() ).not.toContain( 'Registrations were refused' );
		} );

		test.each( [
			[ 'none', null ],
			[ 'missing', undefined ],
			[ 'future', { at: now + 60, reason: 'pool_full' } ],
			[ 'unknown reason', { at: now - 60, reason: 'other' } ],
			[ 'string time', { at: String( now - 60 ), reason: 'pool_full' } ],
		] )( 'shows nothing for %s', async ( _label, refused ) => {
			await show( refused );
			expect( text() ).not.toContain( 'Registrations were refused' );
		} );
	} );

	describe( 'the trust policy', () => {
		const affected = [
			{
				client_id: 'skc_dcr',
				client_name: 'Registered App',
				connections: 2,
				reason: 'The client registered a redirect outside the allowed list.',
			},
		];

		beforeEach( mount );

		const policyForm = () =>
			container
				.querySelector( '#shaped-kit-oauth-origins' )
				.closest( 'form' );

		const tighten = async () => {
			await click(
				container.querySelectorAll( 'input[type="radio"]' )[ 1 ]
			);
			await type(
				container.querySelector( '#shaped-kit-oauth-origins' ),
				' https://app.example \n\n'
			);
			await type(
				container.querySelector( '#shaped-kit-oauth-cimd' ),
				'https://client.example/meta.json'
			);
		};

		test( 'discloses the apps a save would disconnect, then sends the confirmed list', async () => {
			await tighten();
			saveOauthPolicy.mockRejectedValueOnce(
				restError( 'confirmation_required', 'Confirm.', {
					status: 400,
					affected_apps: affected,
				} )
			);
			await submit( policyForm() );

			expect( saveOauthPolicy ).toHaveBeenCalledWith( {
				mode: 'only',
				origins: [ 'https://app.example' ],
				cimd_urls: [ 'https://client.example/meta.json' ],
			} );
			const box = container.querySelector(
				'.shaped-kit-oauth-confirmation'
			);
			expect( box.textContent ).toContain( 'Registered App' );
			expect( box.textContent ).toContain( '(2 connections)' );
			expect( box.textContent ).toContain( 'outside the allowed list' );

			await click( button( 'Confirm and save policy' ) );

			expect( saveOauthPolicy ).toHaveBeenLastCalledWith( {
				mode: 'only',
				origins: [ 'https://app.example' ],
				cimd_urls: [ 'https://client.example/meta.json' ],
				confirm_tighten: true,
				affected_client_ids: [ 'skc_dcr' ],
			} );
			expect( fetchOauthConnections ).toHaveBeenCalledTimes( 2 );
		} );

		test( 'a changed list replaces the disclosure and says so', async () => {
			await tighten();
			saveOauthPolicy.mockRejectedValueOnce(
				restError( 'confirmation_required', 'Confirm.', {
					affected_apps: affected,
				} )
			);
			await submit( policyForm() );

			saveOauthPolicy.mockRejectedValueOnce(
				restError( 'affected_apps_changed', 'The list changed.', {
					status: 409,
					affected_apps: [
						...affected,
						{
							client_id: 'skc_new',
							client_name: 'New App',
							connections: 1,
							reason: 'x',
						},
					],
				} )
			);
			await click( button( 'Confirm and save policy' ) );

			expect( text() ).toContain( 'The list changed.' );
			expect( text() ).toContain( 'New App' );
		} );

		test( 'editing the policy withdraws a pending confirmation', async () => {
			await tighten();
			saveOauthPolicy.mockRejectedValueOnce(
				restError( 'confirmation_required', 'Confirm.', {
					affected_apps: affected,
				} )
			);
			await submit( policyForm() );
			expect( button( 'Confirm and save policy' ) ).toBeDefined();

			await type(
				container.querySelector( '#shaped-kit-oauth-origins' ),
				'https://other.example'
			);
			expect( button( 'Confirm and save policy' ) ).toBeUndefined();

			await submit( policyForm() );
			expect( saveOauthPolicy ).toHaveBeenLastCalledWith( {
				mode: 'only',
				origins: [ 'https://other.example' ],
				cimd_urls: [ 'https://client.example/meta.json' ],
			} );
		} );
	} );

	describe( 'disconnecting', () => {
		beforeEach( mount );

		const disconnectRow = ( name ) =>
			click( rowFor( name ).querySelector( 'button' ) );

		test( 'one app uses its grant id and reloads', async () => {
			fetchOauthConnections.mockResolvedValue( connections.slice( 1 ) );
			await disconnectRow( 'Safe App' );

			expect( disconnectOauthConnection ).toHaveBeenCalledWith( 4 );
			expect( rowFor( 'Safe App' ) ).toBeUndefined();
			expect( fetchOauthConnections ).toHaveBeenCalledTimes( 2 );
		} );

		test( 'an app already gone is removed too; another failure keeps the row', async () => {
			fetchOauthConnections.mockReturnValue( new Promise( () => {} ) );
			disconnectOauthConnection.mockRejectedValueOnce(
				restError( 'connection_not_found', 'Not found.', {
					status: 404,
				} )
			);
			await disconnectRow( 'Safe App' );
			expect( rowFor( 'Safe App' ) ).toBeUndefined();
			expect( mockToast.error ).not.toHaveBeenCalled();
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Connection disconnected.'
			);

			disconnectOauthConnection.mockRejectedValueOnce(
				restError( 'shaped_kit_server_error', 'Could not disconnect.', {
					status: 500,
				} )
			);
			await disconnectRow( 'Registered App' );
			expect( rowFor( 'Registered App' ) ).toBeDefined();
			expect( mockToast.error ).toHaveBeenCalledWith(
				'Could not disconnect.'
			);
		} );

		test( 'all apps only after a confirmation', async () => {
			await click( button( 'Disconnect all' ) );
			expect( disconnectAllOauthConnections ).not.toHaveBeenCalled();

			fetchOauthConnections.mockResolvedValue( [] );
			await click( button( 'Confirm disconnect all' ) );

			expect( disconnectAllOauthConnections ).toHaveBeenCalledWith(
				true
			);
			expect( text() ).toContain( 'No connected apps.' );
			expect( fetchOauthConnections ).toHaveBeenCalledTimes( 2 );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'All OAuth connections were disconnected.'
			);
		} );

		test( 'a failed disconnect all is an error toast', async () => {
			disconnectAllOauthConnections.mockRejectedValueOnce(
				restError(
					'shaped_kit_server_error',
					'Could not disconnect all.'
				)
			);
			await click( button( 'Disconnect all' ) );
			await click( button( 'Confirm disconnect all' ) );

			expect( mockToast.error ).toHaveBeenCalledWith(
				'Could not disconnect all.'
			);
			expect( mockToast.success ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'where a result is said (UI plan section 6a)', () => {
		beforeEach( mount );

		const capabilityInput = () =>
			container.querySelector( '#shaped-kit-oauth-capability' );
		const saveCapability = async ( value ) => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( capabilityInput(), value );
				capabilityInput().dispatchEvent(
					new Event( 'input', { bubbles: true } )
				);
			} );
			await click( button( 'Save capability' ) );
		};
		const alertUnder = ( selector ) =>
			container
				.querySelector( selector )
				.closest( 'form' )
				.querySelector( '[role="alert"]' )?.textContent;

		test( 'a capability the site does not know is said under the field, not as a toast', async () => {
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'invalid_capability', 'Not registered.', {
					status: 400,
				} )
			);
			await saveCapability( 'no_such_cap' );

			expect( alertUnder( '#shaped-kit-oauth-capability' ) ).toBe(
				'Not registered.'
			);
			expect( mockToast.error ).not.toHaveBeenCalled();

			saveOauthSettings.mockResolvedValueOnce( {
				...settings,
				connect_capability: 'edit_posts',
			} );
			await saveCapability( 'edit_posts' );
			expect( alertUnder( '#shaped-kit-oauth-capability' ) ).toBe(
				undefined
			);
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Connection capability saved.'
			);
		} );

		test( 'a capability save that fails on the server is an error toast', async () => {
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'shaped_kit_server_error', 'Could not save it.' )
			);
			await saveCapability( 'edit_posts' );

			expect( mockToast.error ).toHaveBeenCalledWith(
				'Could not save it.'
			);
			expect( alertUnder( '#shaped-kit-oauth-capability' ) ).toBe(
				undefined
			);
		} );

		test.each( [
			'invalid_policy',
			'invalid_affected_apps',
			'affected_apps_changed',
		] )(
			'a policy refused as %s is said under the policy form',
			async ( code ) => {
				saveOauthPolicy.mockRejectedValueOnce(
					restError( code, 'Refused policy.', { status: 400 } )
				);
				await click( button( 'Save trust policy' ) );

				expect(
					container
						.querySelector( '.shaped-kit-oauth-form-actions' )
						.closest( 'form' )
						.querySelector( '[role="alert"]' ).textContent
				).toBe( 'Refused policy.' );
				expect( mockToast.error ).not.toHaveBeenCalled();
			}
		);

		test( 'a saved policy is a toast; a server failure is an error toast', async () => {
			saveOauthPolicy.mockResolvedValueOnce( policy );
			await click( button( 'Save trust policy' ) );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Trust policy saved.'
			);

			saveOauthPolicy.mockRejectedValueOnce(
				restError( 'shaped_kit_server_error', 'Policy not saved.' )
			);
			await click( button( 'Save trust policy' ) );
			expect( mockToast.error ).toHaveBeenCalledWith(
				'Policy not saved.'
			);
		} );

		test( 'failed self-checks are listed in the panel with no toast', async () => {
			fetchOauthSettings.mockResolvedValue( {
				...settings,
				enabled: false,
			} );
			await act( async () => root.unmount() );
			root = createRoot( container );
			await mount();
			saveOauthSettings.mockRejectedValueOnce(
				restError( 'self_check_failed', 'Checks failed.', {
					status: 400,
					checks: { loopback_mcp: { ok: false } },
				} )
			);
			await click( container.querySelector( '[role="switch"]' ) );

			expect( text() ).toContain(
				'OAuth stays off until these checks pass'
			);
			expect( mockToast.error ).not.toHaveBeenCalled();
		} );

		test( 'a reload that fails after an action is an error toast and the panel stays', async () => {
			fetchOauthSettings.mockRejectedValueOnce(
				restError( 'rest_no_route', 'Reload failed.' )
			);
			saveOauthPolicy.mockResolvedValueOnce( policy );
			await click( button( 'Save trust policy' ) );

			expect( mockToast.error ).toHaveBeenCalledWith( 'Reload failed.' );
			expect( button( 'Retry' ) ).toBeUndefined();
			expect( text() ).toContain( 'Connected apps' );
		} );
	} );
} );
