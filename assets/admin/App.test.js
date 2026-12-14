/**
 * Tests for the dashboard shell, mounted for real with the REST client mocked.
 *
 * Risks covered: a slow old answer overwriting a newer one, a failed refresh blanking a working
 * dashboard, a failure with no way to retry, and state set after the page has gone.
 */
import { createRoot } from '@wordpress/element';
import { act } from 'react';
import { savePassword, storageKeyFor } from './passwordStore';
import App, {
	connectedCount,
	pickProduct,
	requestedProduct,
	requestedTab,
	tabHref,
} from './App';
import { fetchOauthSettings, fetchOverview, switchProduct } from './api';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) => `described: ${ error.message }` ),
	fetchOauthConnections: jest.fn( () => Promise.resolve( [] ) ),
	fetchOauthPolicy: jest.fn( () => Promise.resolve( { policy: { mode: 'any', origins: [], cimd_urls: [] } } ) ),
	fetchOauthSettings: jest.fn( () => Promise.resolve( { enabled: false, live_connections: 0, connect_capability: 'manage_options' } ) ),
	fetchLogs: jest.fn( () => Promise.resolve( { items: [], total: 0, total_pages: 1 } ) ),
	fetchOverview: jest.fn(),
	fetchStoreCatalog: jest.fn( () => new Promise( () => {} ) ),
	switchProduct: jest.fn(),
} ) );

// The wizard and the tool tester have their own tests; here they only have to get the right things.
jest.mock( './ConnectWizard', () => {
	const { createElement } = require( 'react' );

	return {
		__esModule: true,
		default: ( props ) =>
			createElement(
				'div',
				{
					'data-testid': 'wizard',
					'data-products': ( props.overview.products || [] )
						.filter( ( p ) => p.enabled )
						.map( ( p ) => p.slug )
						.join( ',' ),
					'data-product-slug': props.productSlug || '',
				},
				createElement( 'input', { 'aria-label': 'wizard state' } ),
				createElement(
					'button',
					{
						type: 'button',
						onClick: () => props.onNavigateTab( 'diagnostics' ),
					},
					'wizard asks for an old tab'
				)
			),
	};
} );

// The card has its own tests; the real `useCredentials` stays, so the kept password is read for real.
jest.mock( './PasswordSetup', () => {
	const { createElement } = require( 'react' );

	return {
		...jest.requireActual( './PasswordSetup' ),
		AppPasswordsCard: ( props ) =>
			createElement( 'div', {
				'data-testid': 'app-passwords',
				'data-available': String( Boolean( props.support?.available ) ),
				'data-password': props.credentials.password,
			} ),
	};
} );

jest.mock( './ToolTester', () => {
	const { createElement } = require( 'react' );

	return {
		__esModule: true,
		default: ( props ) =>
			createElement( 'div', {
				'data-testid': 'tool-tester',
				'data-products': props.products
					.map( ( p ) => p.slug )
					.join( ',' ),
				'data-username': props.username,
				'data-password': props.password,
			} ),
	};
} );

let container;
let root;

/** A promise settled from outside. */
const deferred = () => {
	const handle = {};
	handle.promise = new Promise( ( resolve, reject ) => {
		handle.resolve = resolve;
		handle.reject = reject;
	} );
	return handle;
};

const mount = async () => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <App /> );
	} );
};

const settle = async () => act( async () => {} );
// An icon button has no text; it is found, as a screen reader finds it, by its label.
const refreshButton = () =>
	container.querySelector( 'button[aria-label^="Refresh"]' );
const refreshLabel = () => refreshButton().getAttribute( 'aria-label' );
const loaded = () => container.querySelector( '[data-loaded="true"]' );

beforeEach( () => {
	fetchOverview.mockReset();
	switchProduct.mockReset();
	window.localStorage.clear();
	delete window.shapedKitAdmin;
	window.history.replaceState( {}, '', '/' );
} );

/** An overview with one product that is on or off, as the server would report it. */
const site = ( on ) => ( {
	wordpress_supported: true,
	abilities_api: true,
	adapter: {
		loaded: true,
		compatible: true,
		version: '0.7.0',
		source: { type: 'shaped-kit' },
	},
	products: [
		{
			slug: 'location-weather',
			name: 'Location Weather',
			enabled: on,
			toggleable: true,
			status: on ? 'ready' : 'disabled',
			tools_count: 5,
			endpoint_url: 'https://site.test/mcp',
		},
	],
} );

const switchInput = () => container.querySelector( 'input[role="switch"]' );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

test( 'it reads the overview on load and shows it', async () => {
	fetchOverview.mockResolvedValueOnce( { products: [] } );

	await mount();
	await settle();

	expect( fetchOverview ).toHaveBeenCalledTimes( 1 );
	expect( loaded() ).not.toBeNull();
	expect( container.textContent ).not.toContain( 'Loading…' );
	expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
} );

test( 'what the server reported reaches the screen, and a refresh replaces it', async () => {
	const overview = ( on ) => ( {
		wordpress_supported: true,
		abilities_api: true,
		adapter: {
			loaded: true,
			compatible: true,
			version: '0.7.0',
			source: { type: 'shaped-kit' },
		},
		products: [
			{
				slug: 'a',
				enabled: on,
				status: on ? 'ready' : 'disabled',
				tools_count: 5,
			},
		],
	} );
	fetchOverview
		.mockResolvedValueOnce( overview( true ) )
		.mockResolvedValueOnce( overview( false ) );

	await mount();
	await settle();
	expect( container.textContent ).toContain( '1 of 1' );

	await act( async () => refreshButton().click() );
	await settle();
	expect( container.textContent ).toContain( '0 of 1' );
} );

test( 'while the first read is pending it says so, and refresh is locked', async () => {
	const pending = deferred();
	fetchOverview.mockReturnValueOnce( pending.promise );

	await mount();

	expect( container.textContent ).toContain( 'Loading…' );
	expect( refreshButton().disabled ).toBe( true );
	expect( loaded() ).toBeNull();

	await act( async () => pending.resolve( { products: [] } ) );
} );

test( 'a first read that fails shows the sentence and a way to try again', async () => {
	fetchOverview
		.mockRejectedValueOnce( new Error( 'offline' ) )
		.mockResolvedValueOnce( { products: [] } );

	await mount();
	await settle();

	expect( container.querySelector( '[role="alert"]' ).textContent ).toContain(
		'described: offline'
	);
	expect( loaded() ).toBeNull();

	const retry = [ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
		/Try again/.test( b.textContent )
	);
	await act( async () => retry.click() );
	await settle();

	expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
	expect( loaded() ).not.toBeNull();
} );

test( 'a refresh that fails keeps the last good dashboard and shows the error above it', async () => {
	fetchOverview
		.mockResolvedValueOnce( { products: [] } )
		.mockRejectedValueOnce( new Error( 'timeout' ) );

	await mount();
	await settle();
	await act( async () => refreshButton().click() );
	await settle();

	expect( loaded() ).not.toBeNull();
	expect( container.querySelector( '[role="alert"]' ).textContent ).toContain(
		'described: timeout'
	);
} );

test( 'there is a card for each product', async () => {
	fetchOverview.mockResolvedValueOnce( site( true ) );

	await mount();
	await settle();

	expect(
		container.querySelectorAll( '.shaped-kit-cards .shaped-kit-card' )
	).toHaveLength( 1 );
	expect( container.querySelector( 'h2' ).textContent ).toBe(
		'Location Weather'
	);
} );

test( 'clicking a product tab focuses on that product and updates the active card', async () => {
	const multiProductSite = {
		...site( true ),
		products: [
			site( true ).products[ 0 ],
			{
				slug: 'real-testimonials',
				name: 'Real Testimonials',
				edition: 'pro',
				enabled: true,
				status: 'ready',
				endpoint_url: 'https://site.test/testimonials/mcp',
				tools_count: 8,
				toggleable: true,
				message: '',
			},
		],
	};

	fetchOverview.mockResolvedValueOnce( multiProductSite );
	await mount();
	await settle();

	// Initially displays first product
	expect( container.querySelector( 'h2' ).textContent ).toBe(
		'Location Weather'
	);
	const tabs = container.querySelectorAll( '.shaped-kit-product-tab' );
	expect( tabs ).toHaveLength( 2 );

	// Click the second product tab
	await act( async () => {
		tabs[ 1 ].click();
	} );
	await settle();

	// Should now display Real Testimonials card
	expect( container.querySelector( 'h2' ).textContent ).toBe(
		'Real Testimonials'
	);
} );

test( 'a switch asks for the opposite state, is locked meanwhile, and ends on the answer the server sent', async () => {
	const pending = deferred();
	fetchOverview.mockResolvedValueOnce( site( true ) );
	switchProduct.mockReturnValueOnce( pending.promise );

	await mount();
	await settle();
	await act( async () => switchInput().click() );

	expect( switchProduct ).toHaveBeenCalledWith( 'location-weather', false );
	expect( switchInput().disabled ).toBe( true );
	expect( switchInput().checked ).toBe( true );

	await act( async () => {
		pending.resolve( site( false ) );
	} );
	await settle();

	expect( switchInput().disabled ).toBe( false );
	expect( switchInput().checked ).toBe( false );
	expect( container.textContent ).toContain( '0 of 1' );
} );

test( 'a switch that fails shows the error and reads the site again instead of trusting the card', async () => {
	fetchOverview
		.mockResolvedValueOnce( site( true ) )
		.mockResolvedValueOnce( site( true ) );
	switchProduct.mockRejectedValueOnce( new Error( 'refused' ) );

	await mount();
	await settle();
	await act( async () => switchInput().click() );
	await settle();

	const toast = container.querySelector( '.shaped-kit-toast-error' );
	expect( toast.getAttribute( 'role' ) ).toBe( 'alert' );
	expect( toast.textContent ).toContain( 'described: refused' );
	// An action's failure is a toast, not the page's load error with its "Try again".
	expect( container.querySelector( '.shaped-kit-error' ) ).toBeNull();
	expect( fetchOverview ).toHaveBeenCalledTimes( 2 );
	expect( switchInput().checked ).toBe( true );
	expect( switchInput().disabled ).toBe( false );
} );

test( 'a refresh that answers after a newer switch is dropped, and Refresh does not stay stuck', async () => {
	const slowRefresh = deferred();
	fetchOverview
		.mockResolvedValueOnce( site( true ) )
		.mockReturnValueOnce( slowRefresh.promise );
	switchProduct.mockResolvedValueOnce( site( false ) );

	await mount();
	await settle();

	await act( async () => refreshButton().click() );
	expect( refreshLabel() ).toBe( 'Refreshing…' );

	// The switch starts while the refresh is still out, and finishes first.
	await act( async () => switchInput().click() );
	await settle();
	expect( switchInput().checked ).toBe( false );

	// The old refresh answers last, with the state from before the switch.
	await act( async () => {
		slowRefresh.resolve( site( true ) );
	} );
	await settle();

	expect( switchInput().checked ).toBe( false );
	expect( refreshLabel() ).toBe( 'Refresh' );
	expect( refreshButton().disabled ).toBe( false );
} );

test( 'a switch that answers after a newer refresh is dropped', async () => {
	const slowSwitch = deferred();
	fetchOverview
		.mockResolvedValueOnce( site( true ) )
		.mockResolvedValueOnce( site( false ) );
	switchProduct.mockReturnValueOnce( slowSwitch.promise );

	await mount();
	await settle();

	await act( async () => switchInput().click() );
	await act( async () => refreshButton().click() );
	await settle();
	expect( switchInput().checked ).toBe( false );

	// The switch's own, older answer arrives last and must not undo what the refresh found.
	await act( async () => {
		slowSwitch.resolve( site( true ) );
	} );
	await settle();

	expect( switchInput().checked ).toBe( false );
	expect( switchInput().disabled ).toBe( false );
} );

const wizards = () => [
	...container.querySelectorAll( '[data-testid="wizard"]' ),
];
const dashboardPanel = () =>
	container.querySelector( '[data-tab-panel="dashboard"]' );

test( 'Dashboard holds the cards, then the wizard and the diagnostics card, with the sidebar beside them', async () => {
	fetchOverview.mockResolvedValueOnce( site( true ) );

	await mount();
	await settle();

	const panel = dashboardPanel();
	const wizard = panel.querySelector( '[data-testid="wizard"]' );
	const after = ( a, b ) =>
		a.compareDocumentPosition( b ) & Node.DOCUMENT_POSITION_FOLLOWING;

	expect( wizard.getAttribute( 'data-products' ) ).toBe( 'location-weather' );
	expect(
		after( panel.querySelector( '.shaped-kit-cards' ), wizard )
	).toBeTruthy();
	expect(
		after(
			wizard,
			panel.querySelector( '.shaped-kit-diagnostics-summary' )
		)
	).toBeTruthy();
	expect( panel.querySelector( '.shaped-kit-sidebar' ) ).not.toBeNull();
	// The old connect panel is gone from the Dashboard.
	expect( container.querySelector( '.shaped-kit-connect' ) ).toBeNull();
} );

test( 'switching the last product off reaches the wizard', async () => {
	fetchOverview.mockResolvedValueOnce( site( true ) );
	switchProduct.mockResolvedValueOnce( site( false ) );

	await mount();
	await settle();
	expect( wizards()[ 0 ].getAttribute( 'data-products' ) ).toBe(
		'location-weather'
	);

	await act( async () => switchInput().click() );
	await settle();

	expect( wizards()[ 0 ].getAttribute( 'data-products' ) ).toBe( '' );
} );

test( 'a link asking to connect a product hands it to the Dashboard wizard', async () => {
	window.history.replaceState(
		{},
		'',
		'/?page=shaped-kit&connect=location-weather'
	);
	fetchOverview.mockResolvedValueOnce( site( true ) );

	await mount();
	await settle();

	expect( wizards()[ 0 ].getAttribute( 'data-product-slug' ) ).toBe(
		'location-weather'
	);
} );

test( 'a link asking to connect a product selects it on the first read, if the product exists', () => {
	const products = [
		{ slug: 'location-weather' },
		{ slug: 'real-testimonials' },
	];

	expect(
		requestedProduct( '?page=shaped-kit&connect=real-testimonials' )
	).toBe( 'real-testimonials' );
	expect( requestedProduct( '?page=shaped-kit' ) ).toBe( '' );
	expect( pickProduct( '', products, 'real-testimonials' ) ).toBe(
		'real-testimonials'
	);
	expect( pickProduct( '', products, 'no-such-product' ) ).toBe(
		'location-weather'
	);
	expect(
		pickProduct( 'location-weather', products, 'real-testimonials' )
	).toBe( 'location-weather' );
	expect( pickProduct( 'gone', [], 'real-testimonials' ) ).toBe( '' );
} );

describe( 'the header bar and its tabs', () => {
	const tabs = () =>
		[ ...container.querySelectorAll( '.shaped-kit-appbar-tab' ) ].map(
			( tab ) => tab.textContent
		);
	const tab = ( label ) =>
		[ ...container.querySelectorAll( '.shaped-kit-appbar-tab' ) ].find(
			( link ) => link.textContent === label
		);
	const current = () =>
		[ ...container.querySelectorAll( '[aria-current="page"]' ) ].map(
			( link ) => link.textContent
		);
	const title = () =>
		container.querySelector( 'h1.shaped-kit-page-title' ).textContent;
	const storeLink = () =>
		[ ...container.querySelectorAll( 'a' ) ].find(
			( link ) => link.textContent === 'Get more products'
		);
	// jsdom cannot navigate; record whether the page handled the click, then stop the browser default.
	const clicks = [];
	const record = ( event ) => {
		clicks.push( event.defaultPrevented );
		event.preventDefault();
	};

	beforeEach( () => {
		clicks.length = 0;
		window.addEventListener( 'click', record );
	} );

	afterEach( () => {
		window.removeEventListener( 'click', record );
	} );

	test( 'shows five tabs as links, one marked current, and the page title of that tab', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		expect( tabs() ).toEqual( [
			'Dashboard',
			'Connections',
			'Tools',
			'Activity',
			'Settings',
		] );
		expect( current() ).toEqual( [ 'Dashboard' ] );
		expect( title() ).toBe( 'Dashboard' );
		expect( tab( 'Connections' ).getAttribute( 'href' ) ).toBe(
			'/?tab=connections'
		);
	} );

	test( 'a plain click opens the tab in place and moves the address', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		await act( async () => tab( 'Connections' ).click() );
		await settle();

		expect( clicks ).toEqual( [ true ] );
		expect( window.location.search ).toBe( '?tab=connections' );
		expect( current() ).toEqual( [ 'Connections' ] );
		expect( title() ).toBe( 'Connections' );
		expect(
			container.querySelector( '.shaped-kit-oauth-panel' )
		).not.toBeNull();
	} );

	test.each( [
		[ 'Cmd', { metaKey: true } ],
		[ 'Ctrl', { ctrlKey: true } ],
		[ 'Shift', { shiftKey: true } ],
		[ 'Alt', { altKey: true } ],
		[ 'the middle button', { button: 1 } ],
	] )( 'a click with %s is left to the browser', async ( label, init ) => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		await act( async () =>
			tab( 'Activity' ).dispatchEvent(
				new MouseEvent( 'click', {
					bubbles: true,
					cancelable: true,
					...init,
				} )
			)
		);

		expect( clicks ).toEqual( [ false ] );
		expect( current() ).toEqual( [ 'Dashboard' ] );
		expect( window.location.search ).toBe( '' );
	} );

	test( 'Back follows the address', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();
		await act( async () => tab( 'Settings' ).click() );

		window.history.replaceState( null, '', '/?tab=activity' );
		await act( async () =>
			window.dispatchEvent( new PopStateEvent( 'popstate' ) )
		);
		await settle();

		expect( current() ).toEqual( [ 'Activity' ] );
		expect(
			container.querySelector( '[data-tab-panel="activity"]' ).hidden
		).toBe( false );
	} );

	test( 'keeps visited tab panels mounted and restores the active tab after a reload', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		await act( async () => tab( 'Activity' ).click() );
		await settle();
		await act( async () => tab( 'Connections' ).click() );
		expect(
			container.querySelector( '[data-tab-panel="activity"]' ).hidden
		).toBe( true );
		expect(
			container.querySelector( '[data-tab-panel="connections"]' ).hidden
		).toBe( false );

		act( () => root.unmount() );
		container.remove();
		window.history.replaceState( null, '', '/' );
		await mount();
		expect( current() ).toEqual( [ 'Connections' ] );
	} );

	test( 'the tab remembered by the last release opens under its new name', async () => {
		window.localStorage.setItem( 'shapedKit.dashboardTab', 'logs' );
		fetchOverview.mockResolvedValue( site( true ) );

		await mount();

		expect( current() ).toEqual( [ 'Activity' ] );
	} );

	test( 'the address wins over the remembered tab', async () => {
		window.localStorage.setItem( 'shapedKit.dashboardTab', 'logs' );
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=shaped-kit&tab=oauth' );
		fetchOverview.mockResolvedValue( site( true ) );

		await mount();

		expect( current() ).toEqual( [ 'Connections' ] );
	} );

	test( 'Settings holds the diagnostics', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		await act( async () => tab( 'Settings' ).click() );

		expect(
			container.querySelector( '.shaped-kit-diagnostics-tab' )
		).not.toBeNull();
	} );

	test( 'the version chip shows the version the page was given, as text', async () => {
		window.shapedKitAdmin = { version: '1.0.3<b>' };
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		expect(
			container.querySelector( '.shaped-kit-version' ).textContent
		).toBe( 'v1.0.3<b>' );
		expect( container.querySelector( '.shaped-kit-appbar b' ) ).toBeNull();

		act( () => root.unmount() );
		container.remove();
		delete window.shapedKitAdmin;
		await mount();
		expect( container.querySelector( '.shaped-kit-version' ) ).toBeNull();
	} );

	test.each( [
		[ 'is told the Store is off', { storeLive: '0' } ],
		[ 'is told nothing', undefined ],
		[ 'gets a truthy-looking but not-on value', { storeLive: 'false' } ],
	] )(
		'the Store is not offered when the page %s, and its address opens Dashboard',
		async ( label, config ) => {
			window.shapedKitAdmin = config;
			window.history.replaceState( {}, '', '/?tab=store' );
			fetchOverview.mockResolvedValue( site( true ) );

			await mount();

			expect( storeLink() ).toBeUndefined();
			expect( tabs() ).not.toContain( 'Products & Store' );
			expect( current() ).toEqual( [ 'Dashboard' ] );
			expect( title() ).toBe( 'Dashboard' );
			expect(
				container.querySelector( '[data-tab-panel="store"]' )
			).toBeNull();
		}
	);

	test( 'while the Store is on it is the last tab, after Settings, and the Dashboard link opens it', async () => {
		window.shapedKitAdmin = { storeLive: '1' };
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		expect( tabs() ).toEqual( [
			'Dashboard',
			'Connections',
			'Tools',
			'Activity',
			'Settings',
			'Products & Store',
		] );
		await act( async () => storeLink().click() );
		await settle();

		expect( window.location.search ).toBe( '?tab=store' );
		expect( current() ).toEqual( [ 'Products & Store' ] );
		expect( title() ).toBe( 'Products & Store' );
		expect(
			container.querySelector( '[data-tab-panel="store"]' ).hidden
		).toBe( false );
		expect(
			[ ...container.querySelectorAll( 'a' ) ].some( ( link ) =>
				link.textContent.includes( 'Back to Dashboard' )
			)
		).toBe( false );

		await act( async () => tab( 'Dashboard' ).click() );
		expect( current() ).toEqual( [ 'Dashboard' ] );
		expect(
			container.querySelector( '[data-tab-panel="store"]' ).hidden
		).toBe( true );
	} );

	test( 'a panel asking for an old tab name lands on its new tab and moves the address', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();

		const diagnostics = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => button.textContent === 'wizard asks for an old tab'
		);
		await act( async () => diagnostics.click() );

		expect( current() ).toEqual( [ 'Settings' ] );
		expect( window.location.search ).toBe( '?tab=settings' );
	} );
} );

describe( 'old and new tab addresses', () => {
	test.each( [
		[ '?tab=products', false, 'dashboard' ],
		[ '?tab=oauth', false, 'connections' ],
		[ '?tab=logs', false, 'activity' ],
		[ '?tab=diagnostics', false, 'settings' ],
		[ '?tab=store', true, 'store' ],
		[ '?tab=store', false, '' ],
		[ '?tab=dashboard', false, 'dashboard' ],
		[ '?tab=connections', false, 'connections' ],
		[ '?tab=tools', false, 'tools' ],
		[ '?tab=activity', false, 'activity' ],
		[ '?tab=settings', false, 'settings' ],
		[ '?tab=unknown', true, '' ],
		[ '?tab=constructor', false, '' ],
		[ '?tab=toString', false, '' ],
		[ '', false, '' ],
		[ '?connect=real-testimonials', false, 'dashboard' ],
		[ '?connect=real-testimonials&tab=logs', false, 'activity' ],
		[ '?connect=real-testimonials&tab=unknown', false, 'dashboard' ],
	] )( '%s (Store on: %s) opens %s', ( search, storeLive, expected ) => {
		expect( requestedTab( search, storeLive ) ).toBe( expected );
	} );

	test( 'a tab address drops the connect request and keeps the page', () => {
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=shaped-kit&connect=real-testimonials'
		);
		expect( tabHref( 'activity' ) ).toBe(
			'/wp-admin/admin.php?page=shaped-kit&tab=activity'
		);
	} );
} );

describe( 'action results as toasts', () => {
	test.each( [
		[ true, 'Location Weather is now available to AI apps.' ],
		[ false, 'Location Weather is no longer available to AI apps.' ],
	] )(
		'a switch to %s that the server confirms says so',
		async ( to, text ) => {
			fetchOverview.mockResolvedValue( site( ! to ) );
			switchProduct.mockResolvedValueOnce( site( to ) );

			await mount();
			await act( async () => switchInput().click() );
			await settle();

			const toast = container.querySelector(
				'.shaped-kit-toast-success'
			);
			expect( toast.getAttribute( 'role' ) ).toBe( 'status' );
			expect( toast.textContent ).toContain( text );
			expect( switchProduct ).toHaveBeenCalledWith(
				'location-weather',
				to
			);
		}
	);
} );

describe( 'the connection count in the header', () => {
	const status = () => container.querySelector( '.shaped-kit-appbar-status' );
	const dotOn = () =>
		status()
			.querySelector( '.shaped-kit-status-dot' )
			.classList.contains( 'is-on' );

	beforeEach( () => {
		fetchOauthSettings.mockReset();
		fetchOverview.mockResolvedValue( site( true ) );
	} );

	test.each( [
		[ { enabled: true, live_connections: 2 }, '2 apps connected', true ],
		[ { enabled: true, live_connections: 1 }, '1 app connected', true ],
		[ { enabled: true, live_connections: 0 }, '0 apps connected', false ],
		[ { enabled: false, live_connections: 3 }, '0 apps connected', false ],
	] )( '%j shows "%s"', async ( settings, text, on ) => {
		fetchOauthSettings.mockResolvedValue( settings );
		await mount();
		await settle();

		expect( status().textContent ).toBe( text );
		expect( dotOn() ).toBe( on );
	} );

	test( 'a failed read hides the count instead of claiming none, and raises no toast', async () => {
		fetchOauthSettings.mockRejectedValue( new Error( 'down' ) );
		await mount();
		await settle();

		expect( status() ).toBeNull();
		expect( container.querySelector( '.shaped-kit-toast' ) ).toBeNull();
	} );

	test( 'Refresh reads it again, and an older answer arriving last is dropped', async () => {
		// The connect panel reads the same route; every call gets its own answer, settled by hand.
		const calls = [];
		fetchOauthSettings.mockImplementation( () => {
			const call = deferred();
			calls.push( call );
			return call.promise;
		} );
		await mount();
		await settle();
		const panelCalls = calls.length - 1;

		await act( async () => refreshButton().click() );
		const header = calls.slice( 1 + panelCalls );
		expect( header.length ).toBeGreaterThan( 0 );
		await act( async () =>
			header[ 0 ].resolve( { enabled: true, live_connections: 4 } )
		);
		await act( async () =>
			calls[ 0 ].resolve( { enabled: true, live_connections: 1 } )
		);
		await settle();

		expect( status().textContent ).toBe( '4 apps connected' );
	} );

	test.each( [
		[ null, null ],
		[ {}, null ],
		[ { enabled: 'yes', live_connections: 2 }, null ],
		[ { enabled: true, live_connections: '2' }, null ],
		[ { enabled: true, live_connections: -1 }, null ],
		[ { enabled: true, live_connections: 1.5 }, null ],
		[ { enabled: true }, null ],
		[ { enabled: false }, 0 ],
		[ { enabled: true, live_connections: 7 }, 7 ],
	] )( 'connectedCount( %j ) is %s', ( settings, expected ) => {
		expect( connectedCount( settings ) ).toBe( expected );
	} );
} );

describe( 'Connections and Tools', () => {
	// An earlier group resets this mock; these tests need the plain answer back.
	beforeEach( () => {
		fetchOauthSettings.mockResolvedValue( {
			enabled: false,
			live_connections: 0,
			connect_capability: 'manage_options',
		} );
	} );

	const tab = ( name ) =>
		[ ...container.querySelectorAll( '.shaped-kit-appbar-tab' ) ].find(
			( link ) => link.textContent === name
		);

	test( 'Dashboard keeps its wizard, and what was typed in it, across a tab switch', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();
		await settle();

		const input = dashboardPanel().querySelector(
			'input[aria-label="wizard state"]'
		);
		input.value = 'step two';

		await act( async () => tab( 'Activity' ).click() );
		expect( dashboardPanel().hidden ).toBe( true );
		await act( async () => tab( 'Dashboard' ).click() );

		expect( dashboardPanel().hidden ).toBe( false );
		expect(
			dashboardPanel().querySelector( 'input[aria-label="wizard state"]' )
		).toBe( input );
		expect( input.value ).toBe( 'step two' );
	} );

	test( 'Connections holds the wizard before the sign-in settings', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();
		await settle();

		await act( async () => tab( 'Connections' ).click() );
		await settle();

		const panel = container.querySelector(
			'[data-tab-panel="connections"]'
		);
		const wizard = panel.querySelector( '[data-testid="wizard"]' );
		expect( wizard ).not.toBeNull();
		expect( wizard.getAttribute( 'data-product-slug' ) ).toBe( '' );
		expect( panel.children[ 0 ] ).toBe( wizard );
		expect( panel.children.length ).toBeGreaterThan( 1 );
	} );

	test( 'Connections ends with the application passwords card, given the kept password', async () => {
		// Kept for this user only: a copy read before the overview names the user would come from the wrong key.
		savePassword( storageKeyFor( 'admin' ), 'kept pass' );
		fetchOverview.mockResolvedValue( {
			...site( true ),
			app_password: { available: true, user_login: 'admin' },
		} );
		await mount();
		await settle();

		await act( async () => tab( 'Connections' ).click() );
		await settle();

		const panel = container.querySelector(
			'[data-tab-panel="connections"]'
		);
		const card = panel.querySelector( '[data-testid="app-passwords"]' );
		expect( panel.lastElementChild ).toBe( card );
		expect( card.getAttribute( 'data-available' ) ).toBe( 'true' );
		expect( card.getAttribute( 'data-password' ) ).toBe( 'kept pass' );
	} );

	test( 'Tools holds the one set of cards and Try a tool with the password this browser keeps', async () => {
		savePassword( storageKeyFor( 'admin' ), 'kept pass' );
		fetchOverview.mockResolvedValue( {
			...site( true ),
			app_password: { available: true, user_login: 'admin' },
		} );
		await mount();
		await settle();

		await act( async () => tab( 'Tools' ).click() );

		const tester = container.querySelector( '[data-testid="tool-tester"]' );
		expect( tester.getAttribute( 'data-products' ) ).toBe(
			'location-weather'
		);
		expect( tester.getAttribute( 'data-username' ) ).toBe( 'admin' );
		expect( tester.getAttribute( 'data-password' ) ).toBe( 'kept pass' );
		expect(
			container.querySelectorAll( 'input[role="switch"]' )
		).toHaveLength( 1 );
		expect( container.textContent ).not.toContain(
			'Try a tool needs an application password'
		);
	} );

	test( 'Tools says where to get a password when this browser keeps none', async () => {
		fetchOverview.mockResolvedValue( site( true ) );
		await mount();
		await settle();

		await act( async () => tab( 'Tools' ).click() );

		expect(
			container
				.querySelector( '[data-testid="tool-tester"]' )
				.getAttribute( 'data-password' )
		).toBe( '' );
		expect( container.textContent ).toContain(
			'Try a tool needs an application password'
		);
	} );

	test( 'a product that is off never reaches Try a tool', async () => {
		fetchOverview.mockResolvedValue( {
			...site( true ),
			products: [
				...site( true ).products,
				{ ...site( false ).products[ 0 ], slug: 'off-product' },
			],
		} );
		await mount();
		await settle();

		await act( async () => tab( 'Tools' ).click() );

		expect(
			container
				.querySelector( '[data-testid="tool-tester"]' )
				.getAttribute( 'data-products' )
		).toBe( 'location-weather' );
	} );
} );
