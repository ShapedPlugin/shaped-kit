import { createRoot } from '@wordpress/element';
import { act } from 'react';
import StorePanel from './StorePanel';
import {
	activateProduct,
	fetchStoreCatalog,
	installBetaProduct,
	installFreeProduct,
} from './api';

global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( './api', () => ( {
	describeError: jest.fn( ( error ) =>
		error && error.message ? error.message : 'Error occurred'
	),
	fetchStoreCatalog: jest.fn(),
	installFreeProduct: jest.fn(),
	activateProduct: jest.fn(),
	installBetaProduct: jest.fn(),
} ) );

// Action results are toasts; here only what was said, and of which kind, matters.
const mockToast = { success: jest.fn(), error: jest.fn() };
jest.mock( './Toast', () => ( { useToast: () => ( { toast: mockToast } ) } ) );

let container;
let root;

const mount = async () => {
	if ( root ) {
		await act( async () => root.unmount() );
		container.remove();
	}
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <StorePanel /> );
	} );
};

/**
 * A free catalog entry as the server sends it, not installed.
 *
 * @param {string} slug Plugin slug.
 * @param {Object} over Fields to change.
 * @return {Object} The entry.
 */
const plugin = ( slug, over = {} ) => ( {
	slug,
	name: slug,
	edition: 'free',
	product_family: slug,
	description: `${ slug } description.`,
	stable_version: '1.0.0',
	icon: '',
	installed: false,
	active: false,
	active_version: null,
	can_install: true,
	beta_version: null,
	has_update: false,
	priority: 100,
	requires_plugins: [],
	unmet_plugins: [],
	needs_php: null,
	needs_wp: null,
	...over,
} );

/**
 * A paid edition the server found installed beside a free plugin (`detected`).
 *
 * @param {string} family The free plugin's family.
 * @param {Object} over   Fields to change.
 * @return {Object} The entry.
 */
const detectedPro = ( family, over = {} ) =>
	plugin( `${ family }-pro`, {
		name: 'WPC Pro',
		edition: 'pro',
		product_family: family,
		detected: true,
		installed: true,
		active: true,
		active_version: '5.0.1',
		stable_version: '5.0.1',
		can_install: false,
		...over,
	} );

const catalogOf = ( ...products ) => ( { versions_live: true, products } );

const rowFor = ( name ) =>
	Array.from( container.querySelectorAll( '.shaped-kit-hub-row' ) ).find(
		( r ) => r.querySelector( '.shaped-kit-row-name' ).textContent === name
	);
const firstRow = () => container.querySelector( '.shaped-kit-hub-row' );
const actionOf = ( row ) => row.querySelector( '.column-action .button' );
const statusOf = ( row ) =>
	row.querySelector( '.shaped-kit-status-label' ).textContent;
const versionOf = ( row ) =>
	row.querySelector( '.shaped-kit-fact-version' )?.textContent ?? null;
const names = () =>
	Array.from( container.querySelectorAll( '.shaped-kit-row-name' ) ).map(
		( n ) => n.textContent
	);
const button = ( text, scope = container ) =>
	Array.from( scope.querySelectorAll( 'button' ) ).find(
		( b ) => b.textContent.trim() === text
	);

beforeEach( () => {
	fetchStoreCatalog.mockReset();
	installFreeProduct.mockReset();
	activateProduct.mockReset();
	installBetaProduct.mockReset();
	mockToast.success.mockReset();
	mockToast.error.mockReset();
} );

afterEach( () => {
	if ( root ) {
		act( () => {
			root.unmount();
		} );
		root = null;
	}
	if ( container && container.parentNode ) {
		container.parentNode.removeChild( container );
	}
} );

describe( 'StorePanel', () => {
	test( 'lists every plugin in one table of plugin, status and action, with the counts above it', async () => {
		fetchStoreCatalog.mockResolvedValueOnce(
			catalogOf(
				plugin( 'a', { name: 'A' } ),
				plugin( 'b', {
					name: 'B',
					installed: true,
					active: true,
					active_version: '1.0.0',
				} ),
				plugin( 'c', {
					name: 'C',
					installed: true,
					active_version: '1.0.0',
					has_update: true,
					update_version: '1.1.0',
				} )
			)
		);
		await mount();

		expect( fetchStoreCatalog ).toHaveBeenCalledWith( false );
		const heads = Array.from(
			container.querySelectorAll( 'thead th' )
		).map( ( th ) => th.textContent );
		expect( heads ).toEqual( [ 'Plugin', 'Status', 'Action' ] );
		expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 3 );

		const counts = Array.from(
			container.querySelectorAll( '.shaped-kit-store-count' )
		).map( ( c ) => c.textContent );
		expect( counts ).toEqual( [
			'3 available',
			'2 installed',
			'1 update',
		] );
	} );

	test( 'offers no paid install and never shows a license, even if the server sends license fields', async () => {
		fetchStoreCatalog.mockResolvedValueOnce(
			catalogOf(
				plugin( 'wpc', {
					name: 'WPC',
					pro_slug: 'wpc-pro',
					has_license: true,
					license_status: 'valid',
					license_key: 'KEY-1234-SECRET',
				} )
			)
		);
		await mount();

		expect( container.textContent ).not.toMatch( /License|Pro|KEY-1234/ );
		expect( container.querySelector( 'input' ) ).toBeNull();
	} );

	describe( 'the version chip', () => {
		test( 'shows the installed version, else the version an install would bring, else nothing', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'in', {
						name: 'In',
						installed: true,
						active_version: '3.0.7',
						stable_version: '3.1.2',
					} ),
					plugin( 'out', { name: 'Out', stable_version: '3.1.2' } ),
					plugin( 'unknown', {
						name: 'Unknown',
						stable_version: null,
					} )
				)
			);
			await mount();

			expect( versionOf( rowFor( 'In' ) ) ).toBe( 'v3.0.7' );
			expect( rowFor( 'In' ).textContent ).toContain( 'Installed' );
			expect( versionOf( rowFor( 'Out' ) ) ).toBe( 'v3.1.2' );
			expect( rowFor( 'Out' ).textContent ).not.toContain( 'Installed' );
			expect( versionOf( rowFor( 'Unknown' ) ) ).toBeNull();
			expect( rowFor( 'Unknown' ).textContent ).not.toContain( 'vnull' );
		} );

		test( 'says when wordpress.org did not answer, and only then', async () => {
			fetchStoreCatalog.mockResolvedValueOnce( {
				...catalogOf( plugin( 'a', { stable_version: null } ) ),
				versions_live: false,
			} );
			await mount();
			expect(
				container.querySelector( '.shaped-kit-store-note' ).textContent
			).toContain( 'WordPress.org did not answer' );

			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf( plugin( 'a' ) )
			);
			await mount();
			expect(
				container.querySelector( '.shaped-kit-store-note' )
			).toBeNull();
		} );
	} );

	test( "an update says so and links to WordPress's own update screen with its version", async () => {
		fetchStoreCatalog.mockResolvedValueOnce(
			catalogOf(
				plugin( 'x', {
					name: 'X',
					installed: true,
					active: true,
					active_version: '3.0.7',
					has_update: true,
					update_version: '3.1.2',
				} )
			)
		);
		await mount();

		const row = rowFor( 'X' );
		expect( statusOf( row ) ).toBe( 'Update available' );
		expect( actionOf( row ).textContent ).toBe( 'Update to 3.1.2' );
		expect( actionOf( row ).getAttribute( 'href' ) ).toBe(
			'update-core.php'
		);
		expect( actionOf( row ).getAttribute( 'aria-label' ) ).toBe(
			'Update X to 3.1.2'
		);
	} );

	describe( 'the icon', () => {
		test( 'is the wordpress.org icon, and initials for any other address or none', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'good', {
						name: 'Good',
						icon: 'https://ps.w.org/good/assets/icon-128x128.png',
					} ),
					plugin( 'evil', {
						name: 'Evil One',
						icon: 'https://evil.example/good/icon.png',
					} ),
					plugin( 'lookalike', {
						name: 'Look Alike',
						icon: 'https://ps.w.org.evil.example/x/icon.png',
					} ),
					plugin( 'none', { name: 'No Icon' } )
				)
			);
			await mount();

			expect(
				rowFor( 'Good' ).querySelector( 'img' ).getAttribute( 'src' )
			).toBe( 'https://ps.w.org/good/assets/icon-128x128.png' );
			expect( container.querySelectorAll( 'img' ) ).toHaveLength( 1 );
			expect(
				rowFor( 'Evil One' ).querySelector( '.shaped-kit-row-icon' )
					.textContent
			).toBe( 'EO' );
			expect(
				rowFor( 'No Icon' ).querySelector( '.shaped-kit-row-icon' )
					.textContent
			).toBe( 'NI' );
		} );

		test( 'initials: a CamelCase one-word name gives its first two capitals, other names their first two words', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'a', { name: 'ShapedCart' } ),
					plugin( 'c', { name: 'Styble' } ),
					plugin( 'e', { name: 'WP Carousel' } )
				)
			);
			await mount();

			const initials = names().map(
				( n ) =>
					rowFor( n ).querySelector( '.shaped-kit-row-icon' )
						.textContent
			);
			expect( initials ).toEqual( [ 'SC', 'S', 'WC' ] );
		} );
	} );

	describe( 'install and activate', () => {
		test( 'install sends the slug; an error is an error toast and a success a success toast', async () => {
			fetchStoreCatalog.mockResolvedValue(
				catalogOf( plugin( 'location-weather', { name: 'LW' } ) )
			);
			installFreeProduct.mockRejectedValueOnce(
				new Error( 'WordPress.org did not say which version.' )
			);
			await mount();

			await act( async () => button( 'Install' ).click() );
			expect( installFreeProduct ).toHaveBeenCalledWith(
				'location-weather'
			);
			expect( mockToast.error ).toHaveBeenCalledWith(
				'WordPress.org did not say which version.'
			);
			expect( container.querySelector( '[role="alert"]' ) ).toBeNull();

			installFreeProduct.mockResolvedValueOnce( {
				slug: 'location-weather',
			} );
			await act( async () => button( 'Install' ).click() );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Successfully installed and activated location-weather.'
			);
			expect( fetchStoreCatalog ).toHaveBeenLastCalledWith( true );
		} );

		test( 'Install waits while the user cannot install plugins', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf( plugin( 'a', { name: 'A', can_install: false } ) )
			);
			await mount();
			expect( button( 'Install' ).disabled ).toBe( true );
		} );

		test( 'activate sends the slug, and its results are toasts', async () => {
			fetchStoreCatalog.mockResolvedValue(
				catalogOf(
					plugin( 'x', {
						name: 'X',
						installed: true,
						active_version: '1.0.0',
					} )
				)
			);
			await mount();

			activateProduct.mockRejectedValueOnce(
				new Error( 'Could not activate.' )
			);
			await act( async () => button( 'Activate' ).click() );
			expect( activateProduct ).toHaveBeenCalledWith( 'x' );
			expect( mockToast.error ).toHaveBeenCalledWith(
				'Could not activate.'
			);

			activateProduct.mockResolvedValueOnce( {} );
			await act( async () => button( 'Activate' ).click() );
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Product activated successfully.'
			);
		} );

		test( 'every row action names its plugin for screen readers', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'a', {
						name: 'Alpha',
						beta_newer: true,
						beta_version: '2.0.0-beta1',
					} ),
					plugin( 'b', {
						name: 'Bravo',
						installed: true,
						active: true,
						active_version: '1.0.0',
						settings_path: 'admin.php?page=b',
					} )
				)
			);
			await mount();

			const labels = Array.from(
				container.querySelectorAll( '.shaped-kit-hub-row [aria-label]' )
			).map( ( el ) => el.getAttribute( 'aria-label' ) );
			expect( labels ).toEqual(
				expect.arrayContaining( [
					'Install Alpha',
					'Try the beta of Alpha',
					'Settings for Bravo',
				] )
			);
		} );
	} );

	test( 'a list that never loaded is said in the panel; a later failed refresh is a toast and the list stays', async () => {
		fetchStoreCatalog.mockRejectedValueOnce(
			new Error( 'Catalog unreachable.' )
		);
		await mount();
		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'Catalog unreachable.' );
		expect( mockToast.error ).not.toHaveBeenCalled();

		const refresh = () =>
			container.querySelector( 'button[aria-label="Refresh the list"]' );
		fetchStoreCatalog.mockResolvedValueOnce( catalogOf( plugin( 'a' ) ) );
		await act( async () => refresh().click() );
		expect( fetchStoreCatalog ).toHaveBeenLastCalledWith( true );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect(
			container.querySelectorAll( '.shaped-kit-hub-row' )
		).toHaveLength( 1 );

		fetchStoreCatalog.mockRejectedValueOnce(
			new Error( 'Still unreachable.' )
		);
		await act( async () => refresh().click() );
		expect( mockToast.error ).toHaveBeenCalledWith( 'Still unreachable.' );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect(
			container.querySelectorAll( '.shaped-kit-hub-row' )
		).toHaveLength( 1 );
	} );

	describe( 'the Settings link', () => {
		const active = ( over ) =>
			plugin( 'x', {
				name: 'X',
				installed: true,
				active: true,
				active_version: '1.0.0',
				...over,
			} );
		const settings = () =>
			Array.from( container.querySelectorAll( 'a' ) ).find(
				( a ) => a.textContent === 'Settings'
			);

		test( 'goes to the settings page the catalog names, while the plugin is active', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf( active( { settings_path: 'admin.php?page=x' } ) )
			);
			await mount();
			expect( settings().getAttribute( 'href' ) ).toBe(
				'admin.php?page=x'
			);

			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					active( {
						active: false,
						settings_path: 'admin.php?page=x',
					} )
				)
			);
			await mount();
			expect( settings() ).toBeUndefined();
		} );

		test( 'is not shown for a path that is not a plain admin page', async () => {
			for ( const bad of [
				'https://evil.example/wp-admin/',
				'//evil.example',
				'javascript:alert(1)',
				'../admin.php',
			] ) {
				fetchStoreCatalog.mockResolvedValueOnce(
					catalogOf( active( { settings_path: bad } ) )
				);
				await mount();
				expect( settings() ).toBeUndefined();
			}
		} );
	} );

	describe( 'Try beta', () => {
		test( 'shows only when the server says the beta is newer than what is installed', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'a', {
						name: 'A',
						beta_version: '2.0.0-beta1',
						beta_newer: true,
					} ),
					plugin( 'b', {
						name: 'B',
						beta_version: '2.0.0-beta1',
						beta_newer: false,
					} )
				)
			);
			await mount();
			expect( button( 'Try beta', rowFor( 'A' ) ) ).toBeTruthy();
			expect( button( 'Try beta', rowFor( 'B' ) ) ).toBeUndefined();
		} );

		test( 'installs the beta by slug alone; a failure is said inside the dialog', async () => {
			fetchStoreCatalog.mockResolvedValue(
				catalogOf(
					plugin( 'a', {
						name: 'A',
						beta_version: '2.0.0-beta1',
						beta_newer: true,
					} )
				)
			);
			await mount();
			await act( async () => button( 'Try beta' ).click() );

			const dialog = container.querySelector( '[role="dialog"]' );
			expect(
				container.querySelector(
					'#' + dialog.getAttribute( 'aria-labelledby' )
				).textContent
			).toBe( 'Install Beta: 2.0.0-beta1' );
			expect( dialog.querySelector( 'input' ) ).toBeNull();

			installBetaProduct.mockRejectedValueOnce(
				new Error( 'Beta refused.' )
			);
			await act( async () =>
				button( 'I Understand, Install Beta', dialog ).click()
			);
			expect( installBetaProduct ).toHaveBeenCalledWith( 'a' );
			expect( dialog.querySelector( '[role="alert"]' ).textContent ).toBe(
				'Beta refused.'
			);
			expect( mockToast.error ).not.toHaveBeenCalled();

			installBetaProduct.mockResolvedValueOnce( {
				beta_version: '2.0.0-beta1',
			} );
			await act( async () =>
				button( 'I Understand, Install Beta', dialog ).click()
			);
			expect( mockToast.success ).toHaveBeenCalledWith(
				'Successfully installed 2.0.0-beta1 beta build.'
			);
			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		} );

		test( 'is never offered while a paid edition is installed', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'wpc', {
						name: 'WPC',
						beta_version: '9.0.0-beta1',
						beta_newer: true,
					} ),
					detectedPro( 'wpc' )
				)
			);
			await mount();
			expect( button( 'Try beta' ) ).toBeUndefined();
		} );
	} );

	describe( 'the beta dialog', () => {
		const press = ( key, extra = {} ) =>
			act( async () => {
				document.dispatchEvent(
					new KeyboardEvent( 'keydown', {
						key,
						bubbles: true,
						...extra,
					} )
				);
			} );

		const openDialog = async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'a', {
						name: 'A',
						beta_version: '2.0.0-beta1',
						beta_newer: true,
					} )
				)
			);
			await mount();
			const opener = button( 'Try beta' );
			opener.focus();
			await act( async () => opener.click() );
			return opener;
		};
		const dialogButton = ( text ) =>
			button( text, container.querySelector( '.shaped-kit-modal' ) );

		test( 'Escape closes it and focus returns to the button that opened it', async () => {
			const opener = await openDialog();
			expect( container.querySelector( '[role="dialog"]' ) ).toBeTruthy();

			await press( 'Escape' );

			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
			expect( document.activeElement ).toBe( opener );
		} );

		test( 'focus moves in when it opens, and Tab stays inside from either end', async () => {
			await openDialog();
			const cancel = dialogButton( 'Cancel' );
			const confirm = dialogButton( 'I Understand, Install Beta' );

			expect( document.activeElement ).toBe( cancel );
			await press( 'Tab', { shiftKey: true } );
			expect( document.activeElement ).toBe( confirm );
			await press( 'Tab' );
			expect( document.activeElement ).toBe( cancel );
		} );

		test( 'Escape does nothing while the install is running', async () => {
			await openDialog();
			installBetaProduct.mockReturnValueOnce( new Promise( () => {} ) );
			await act( async () =>
				dialogButton( 'I Understand, Install Beta' ).click()
			);

			await press( 'Escape' );

			expect( container.querySelector( '[role="dialog"]' ) ).toBeTruthy();
			expect( container.textContent ).toContain( 'Installing Beta' );
		} );
	} );

	describe( '"Needs …" states', () => {
		test( 'a plugin that needs WooCommerce says so and offers no Install', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'woo-one', {
						name: 'Woo One',
						requires_plugins: [ 'woocommerce' ],
						unmet_plugins: [ 'WooCommerce' ],
					} )
				)
			);
			await mount();

			const row = rowFor( 'Woo One' );
			expect( statusOf( row ) ).toBe( 'Needs WooCommerce' );
			expect( actionOf( row ) ).toBeNull();
			expect( row.classList.contains( 'is-blocked' ) ).toBe( true );
		} );

		test( 'a plugin installed but inactive, with its dependency missing, offers no Activate', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'woo-one', {
						name: 'Woo One',
						installed: true,
						active_version: '1.0.0',
						unmet_plugins: [ 'WooCommerce' ],
					} )
				)
			);
			await mount();

			expect( statusOf( rowFor( 'Woo One' ) ) ).toBe(
				'Needs WooCommerce'
			);
			expect( actionOf( rowFor( 'Woo One' ) ) ).toBeNull();
		} );

		test( 'a site too old says what it needs, PHP before WordPress before a plugin, and offers no Install', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'p', {
						name: 'P',
						needs_php: '8.1',
						needs_wp: '6.8',
						unmet_plugins: [ 'WooCommerce' ],
					} ),
					plugin( 'w', {
						name: 'W',
						needs_wp: '6.8',
						unmet_plugins: [ 'WooCommerce' ],
					} )
				)
			);
			await mount();

			expect( statusOf( rowFor( 'P' ) ) ).toBe( 'Needs PHP 8.1' );
			expect( actionOf( rowFor( 'P' ) ) ).toBeNull();
			expect( statusOf( rowFor( 'W' ) ) ).toBe( 'Needs WordPress 6.8' );
		} );

		test( 'an installed plugin is not held back by the PHP or WordPress it was already installed on', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'on', {
						name: 'On',
						installed: true,
						active: true,
						active_version: '1.0.0',
						needs_php: '8.1',
					} ),
					plugin( 'off', {
						name: 'Off',
						installed: true,
						active_version: '1.0.0',
						needs_php: '8.1',
						needs_wp: '6.8',
					} )
				)
			);
			await mount();

			expect( statusOf( rowFor( 'On' ) ) ).toBe( 'Active' );
			expect( statusOf( rowFor( 'Off' ) ) ).toBe( 'Inactive' );
			expect( actionOf( rowFor( 'Off' ) ).textContent ).toBe(
				'Activate'
			);
		} );
	} );

	describe( 'order and AI tools kinds', () => {
		test( 'sorts by the catalog priority, then by name, with AI tools plugins first', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'c', { name: 'Charlie', priority: 10 } ),
					plugin( 'b2', { name: 'Bravo Two', priority: 20 } ),
					plugin( 'b1', { name: 'Bravo One', priority: 20 } ),
					plugin( 'z', {
						name: 'Zulu',
						priority: 90,
						mcp_active: true,
						mcp_enabled: true,
						mcp_tools_count: 5,
					} ),
					plugin( 'a', { name: 'Alpha', priority: 30 } )
				)
			);
			await mount();

			// Priority beats the name (Charlie 10 before Alpha 30); the name breaks a tie (the two Bravos at 20).
			expect( names() ).toEqual( [
				'Zulu',
				'Charlie',
				'Bravo One',
				'Bravo Two',
				'Alpha',
			] );
		} );

		test( 'live AI tools are one link with the count, or "off" while the switch is off', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'real-testimonials', {
						name: 'RT',
						installed: true,
						active: true,
						active_version: '3.0.0',
						mcp_active: true,
						mcp_enabled: true,
						mcp_tools_count: 18,
					} ),
					plugin( 'lw', {
						name: 'LW',
						installed: true,
						active: true,
						active_version: '3.0.0',
						mcp_active: true,
						mcp_enabled: false,
					} )
				)
			);
			await mount();

			const link = rowFor( 'RT' ).querySelector( 'a.shaped-kit-fact-ai' );
			expect( link.textContent ).toBe( 'AI tools · 18 ›' );
			expect( link.getAttribute( 'href' ) ).toBe(
				'admin.php?page=shaped-kit&connect=real-testimonials'
			);
			expect(
				rowFor( 'LW' ).querySelector( 'a.shaped-kit-fact-ai' )
					.textContent
			).toBe( 'AI tools · off ›' );
		} );

		test( 'not installed says "included", too old says "after update", neither a link', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'x', { name: 'X', mcp_available: true } ),
					plugin( 'y', {
						name: 'Y',
						installed: true,
						active: true,
						active_version: '1.0.0',
						mcp_after_update: true,
					} )
				)
			);
			await mount();

			expect(
				rowFor( 'X' ).querySelector( '.shaped-kit-fact-ai-note' )
					.textContent
			).toBe( 'AI tools included' );
			expect(
				rowFor( 'Y' ).querySelector( '.shaped-kit-fact-ai-note' )
					.textContent
			).toBe( 'AI tools after update' );
			expect(
				container.querySelector( 'a.shaped-kit-fact-ai' )
			).toBeNull();
		} );
	} );

	describe( 'a paid edition found installed', () => {
		const free = ( over = {} ) =>
			plugin( 'wpc-free', {
				name: 'WPC',
				product_family: 'wpc',
				...over,
			} );

		test( 'takes the row: installed, with no changelog, no Install and the Plugins screen only while inactive', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf( free(), detectedPro( 'wpc' ) )
			);
			await mount();

			expect(
				container.querySelectorAll( '.shaped-kit-hub-row' )
			).toHaveLength( 1 );
			expect( names() ).toEqual( [ 'WPC Pro' ] );
			expect( statusOf( firstRow() ) ).toBe( 'Active' );
			expect( versionOf( firstRow() ) ).toBe( 'Pro v5.0.1' );
			expect( firstRow().textContent ).not.toMatch( /Changelog|License/ );
			expect( actionOf( firstRow() ) ).toBeNull();

			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf( free(), detectedPro( 'wpc', { active: false } ) )
			);
			await mount();
			expect( statusOf( firstRow() ) ).toBe( 'Inactive' );
			expect( button( 'Activate' ) ).toBeUndefined();
			expect( actionOf( firstRow() ).getAttribute( 'href' ) ).toBe(
				'plugins.php'
			);
		} );

		test( "the free plugin's Settings page is never offered for it, even with the free plugin active", async () => {
			// The free plugin stands down while the paid one runs, and its page then answers 403 (seen on a real site).
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					free( {
						installed: true,
						active: true,
						active_version: '4.0.0',
						settings_path: 'admin.php?page=wpc',
					} ),
					detectedPro( 'wpc' )
				)
			);
			await mount();

			expect(
				firstRow().querySelector( 'a[href="admin.php?page=wpc"]' )
			).toBeNull();
		} );

		test( "an update to either edition shows, and only the paid edition's version is ever named", async () => {
			// The free plugin alone has an update: the paid one needs it current, so the row says so, with no version.
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					free( {
						installed: true,
						active_version: '4.0.0',
						has_update: true,
						update_version: '4.0.1',
					} ),
					detectedPro( 'wpc' )
				)
			);
			await mount();
			expect( statusOf( firstRow() ) ).toBe( 'Update available' );
			expect( actionOf( firstRow() ).textContent ).toBe( 'Update' );

			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					free( { installed: true, active_version: '4.0.0' } ),
					detectedPro( 'wpc', {
						has_update: true,
						update_version: '5.0.2',
					} )
				)
			);
			await mount();
			expect( actionOf( firstRow() ).textContent ).toBe(
				'Update to 5.0.2'
			);
			expect( versionOf( firstRow() ) ).toBe( 'Pro v5.0.1' );
		} );
	} );

	describe( 'the changelog link', () => {
		const link = () =>
			Array.from(
				container.querySelectorAll( '.shaped-kit-row-facts a' )
			).find( ( a ) => a.textContent.startsWith( 'Changelog' ) );

		test( 'uses the https address the catalog names, else the wordpress.org page', async () => {
			fetchStoreCatalog.mockResolvedValueOnce(
				catalogOf(
					plugin( 'x', {
						changelog_url: 'https://shapedplugin.com/x/changelog/',
					} )
				)
			);
			await mount();
			expect( link().getAttribute( 'href' ) ).toBe(
				'https://shapedplugin.com/x/changelog/'
			);

			for ( const named of [
				undefined,
				'http://shapedplugin.com/x',
				'javascript:alert(1)',
			] ) {
				fetchStoreCatalog.mockResolvedValueOnce(
					catalogOf( plugin( 'x', { changelog_url: named } ) )
				);
				await mount();
				expect( link().getAttribute( 'href' ) ).toBe(
					'https://wordpress.org/plugins/x/#developers'
				);
			}
		} );
	} );
} );
