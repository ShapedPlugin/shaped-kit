import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import ActivityLog from './ActivityLog';
import {
	describeError,
	fetchOauthSettings,
	fetchOverview,
	switchProduct,
} from './api';
import ConnectWizard from './ConnectWizard';
import DashboardSidebar from './DashboardSidebar';
import DiagnosticsPanel, { DiagnosticsSummary } from './DiagnosticsPanel';
import OverviewStrip from './OverviewStrip';
import OauthPanel from './OauthPanel';
import ProductCard from './ProductCard';
import ProductSelectorBar from './ProductSelectorBar';
import StorePanel from './StorePanel';
import { AppPasswordsCard, useCredentials } from './PasswordSetup';
import { ToastProvider, useToast } from './Toast';
import ToolTester from './ToolTester';

/**
 * The product a link asked to connect (`?connect=<slug>`), for example from a product's
 * Build with AI modal when no AI key is set up.
 *
 * @param {string} search `window.location.search`.
 * @return {string} Product slug, or ''.
 */
export const requestedProduct = ( search = '' ) =>
	new URLSearchParams( search ).get( 'connect' ) || '';

/**
 * Which product the dashboard shows: the one already chosen while it still exists, else the one a
 * link asked for when it exists, else the first.
 *
 * @param {string} current   Currently selected slug.
 * @param {Array}  products  Products in the overview.
 * @param {string} requested Slug from the link.
 * @return {string} Slug to select, or ''.
 */
export const pickProduct = ( current, products, requested ) => {
	const exists = ( slug ) =>
		Boolean( slug ) &&
		products.some( ( product ) => product.slug === slug );

	if ( exists( current ) ) {
		return current;
	}
	if ( exists( requested ) ) {
		return requested;
	}
	return products[ 0 ]?.slug || '';
};

const TAB_STORAGE_KEY = 'shapedKit.dashboardTab';
const TABS = [ 'dashboard', 'connections', 'tools', 'activity', 'settings' ];

/**
 * Keys of the earlier tab row. Bookmarks, the OAuth settings link the server builds, panels and the tab a
 * browser remembered from the last release still use them.
 */
export const OLD_TABS = {
	products: 'dashboard',
	oauth: 'connections',
	logs: 'activity',
	diagnostics: 'settings',
};

/**
 * A tab key as the dashboard knows it: an old key mapped, then checked against the fixed list. The Store is
 * the last tab and exists only while the Store is on.
 *
 * @param {string}  tab       Requested key.
 * @param {boolean} storeLive Whether the Store is on.
 * @return {string} Known key, or ''.
 */
export const tabKey = ( tab, storeLive = false ) => {
	const key = OLD_TABS[ tab ] || tab;
	if ( 'store' === key ) {
		return storeLive ? 'store' : '';
	}
	return TABS.includes( key ) ? key : '';
};

/**
 * The tab a dashboard link requested in its URL. A link that asks to connect a product opens Dashboard,
 * unless it also names a tab.
 *
 * @param {string}  search    `window.location.search`.
 * @param {boolean} storeLive Whether the Store is on.
 * @return {string} Requested tab, or ''.
 */
export const requestedTab = ( search = '', storeLive = false ) => {
	const params = new URLSearchParams( search );
	const tab = tabKey( params.get( 'tab' ) || '', storeLive );
	if ( tab ) {
		return tab;
	}
	return params.get( 'connect' ) ? 'dashboard' : '';
};

const storedTab = ( storeLive ) => {
	try {
		const tab = tabKey(
			window.localStorage.getItem( TAB_STORAGE_KEY ) || '',
			storeLive
		);
		if ( tab ) {
			return tab;
		}
	} catch ( error ) {
		// Storage can be disabled; the dashboard still works for this visit.
	}
	return 'dashboard';
};

const initialTab = ( storeLive, search ) =>
	requestedTab( search, storeLive ) || storedTab( storeLive );

/**
 * The address of a tab on this same admin page.
 *
 * @param {string} tab Tab key.
 * @return {string} Path and query.
 */
export const tabHref = ( tab ) => {
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	url.searchParams.delete( 'connect' );
	return url.pathname + url.search;
};

/**
 * Whether a click on a tab link is a plain left click the page may handle itself. A click with a modifier
 * key or another button is left to the browser, so "open in a new tab" keeps working.
 *
 * @param {MouseEvent} event The click.
 * @return {boolean} True to handle it in place.
 */
const plainClick = ( event ) =>
	! event.defaultPrevented &&
	0 === event.button &&
	! event.metaKey &&
	! event.ctrlKey &&
	! event.shiftKey &&
	! event.altKey;

// The Dashboard tab's own frame (main column and sidebar), so the loaded page replaces it without a jump.
const DashboardSkeleton = () => (
	<div
		className="shaped-kit-dashboard-frame shaped-kit-dashboard-skeleton"
		aria-busy="true"
	>
		<span className="screen-reader-text">
			{ __( 'Loading…', 'shaped-kit' ) }
		</span>
		<div className="shaped-kit-dashboard-main" aria-hidden="true">
			<div className="shaped-kit-skeleton-tiles">
				<span />
				<span />
				<span />
			</div>
			<span className="shaped-kit-skeleton-bar" />
			<div className="shaped-kit-card">
				<span className="shaped-kit-skeleton-line is-title" />
				<span className="shaped-kit-skeleton-line is-wide" />
				<span className="shaped-kit-skeleton-line is-medium" />
			</div>
			<div className="shaped-kit-card shaped-kit-skeleton-next">
				<span className="shaped-kit-skeleton-line is-title" />
				<span className="shaped-kit-skeleton-line is-wide" />
				<div className="shaped-kit-skeleton-chips">
					<span />
					<span />
					<span />
					<span />
				</div>
			</div>
		</div>
		<div className="shaped-kit-sidebar" aria-hidden="true">
			{ [ 1, 2 ].map( ( card ) => (
				<div
					key={ card }
					className="shaped-kit-card shaped-kit-sidebar-card"
				>
					<span className="shaped-kit-skeleton-line is-medium" />
					<span className="shaped-kit-skeleton-line is-wide" />
					<span className="shaped-kit-skeleton-line is-short" />
				</div>
			) ) }
		</div>
	</div>
);

/**
 * The header's connection count: active sign-in connections while OAuth is on, none while it is off.
 *
 * @param {Object} settings OAuth settings from the server.
 * @return {number|null} The count, or null when the answer does not say.
 */
export const connectedCount = ( settings ) => {
	if ( ! settings || 'boolean' !== typeof settings.enabled ) {
		return null;
	}
	if ( ! settings.enabled ) {
		return 0;
	}
	const count = settings.live_connections;
	return Number.isInteger( count ) && count >= 0 ? count : null;
};

/**
 * The Tools tab: the product cards with their tools drawer, then Try a tool. It is mounted on each visit,
 * so it reads the password this browser keeps (set in the connect steps) afresh every time.
 *
 * @param {Object}   props                     Props.
 * @param {Object}   props.overview            The overview.
 * @param {Element}  props.cards               The product cards.
 * @param {string}   props.selectedProductSlug Product chosen in the selector bar.
 * @return {Element} The tab.
 */
const ToolsView = ( { overview, cards, selectedProductSlug } ) => {
	const credentials = useCredentials( overview.app_password );
	const products = ( overview.products || [] ).filter(
		( product ) => product.enabled && product.endpoint_url
	);

	return (
		<>
			{ cards }
			{ ! credentials.password && (
				<p className="shaped-kit-card-note">
					{ __(
						'Try a tool needs an application password. Make or paste one in the connect steps; this browser keeps it for a few hours.',
						'shaped-kit'
					) }
				</p>
			) }
			<ToolTester
				products={ products }
				username={ credentials.username }
				password={ credentials.password }
				selectedProductSlug={ selectedProductSlug }
			/>
		</>
	);
};

/**
 * The Connections tab: the connect steps, sign-in settings, then application passwords. Its own component
 * so the password copy is read only once the overview names the user (the key is set on first render).
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.overview      The overview.
 * @param {Function} props.onNavigateTab Opens another tab.
 * @return {Element} The tab.
 */
const ConnectionsView = ( { overview, onNavigateTab } ) => {
	const credentials = useCredentials( overview.app_password );

	return (
		<>
			<ConnectWizard
				overview={ overview }
				onNavigateTab={ onNavigateTab }
			/>
			<OauthPanel />
			<AppPasswordsCard
				support={ overview.app_password }
				credentials={ credentials }
			/>
		</>
	);
};

/**
 * The "AI & MCP" dashboard: the overview strip, product cards, connect panel, and activity log.
 *
 * Two rules keep the screen true to the site:
 *
 * - Only the newest request may change what is shown. A slow older answer, whether from a refresh or a
 *   switch, is dropped, so the dashboard never goes back to a state the site has left.
 * - A switch changes the screen only by the overview the server sends back. A switch that fails shows
 *   the error, then reads the site again, so a card never claims a state nobody confirmed.
 *
 * A failed read keeps the last good overview on screen with the error above it.
 */
const Hub = () => {
	const { toast } = useToast();
	// The server sends '1' or '0' (wp_localize_script() makes every scalar a string). The Store has a tab only
	// while it is on; until then its catalog is placeholder data and its buttons would lead nowhere.
	const storeLive = window.shapedKitAdmin?.storeLive === '1';
	const [ activeTab, setActiveTab ] = useState( () => initialTab( storeLive, window.location.search ) );
	const [ visitedTabs, setVisitedTabs ] = useState(
		() => new Set( [ initialTab( storeLive, window.location.search ) ] )
	);
	const [ selectedProductSlug, setSelectedProductSlug ] = useState( '' );
	const [ overview, setOverview ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ pendingLoads, setPendingLoads ] = useState( 0 );
	const [ busy, setBusy ] = useState( {} );
	const [ connected, setConnected ] = useState( null );
	const latest = useRef( 0 );
	const latestStatus = useRef( 0 );
	const requested = useRef( requestedProduct( window.location.search ) );
	const connectRef = useRef( null );
	const scrolled = useRef( false );

	// Counted, not flagged: a read whose answer is dropped as old must still end its own "loading".
	const isLoading = pendingLoads > 0;

	const selectTab = useCallback( ( requestedKey ) => {
		const tab = tabKey( requestedKey, storeLive ) || 'dashboard';
		setActiveTab( tab );
		setVisitedTabs( ( current ) => {
			if ( current.has( tab ) ) {
				return current;
			}
			return new Set( [ ...current, tab ] );
		} );
		try {
			window.localStorage.setItem( TAB_STORAGE_KEY, tab );
		} catch ( error ) {
			// Storage can be disabled; tab selection remains in memory.
		}
	}, [ storeLive ] );

	// Every move to a tab, from the tab row or from a panel, also moves the address, so reload and Back work.
	const navigate = useCallback(
		( requestedKey ) => {
			const tab = tabKey( requestedKey, storeLive ) || 'dashboard';
			window.history.pushState( null, '', tabHref( tab ) );
			selectTab( tab );
		},
		[ selectTab, storeLive ]
	);

	useEffect( () => {
		const onPop = () =>
			selectTab(
				requestedTab( window.location.search, storeLive ) || 'dashboard'
			);
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ selectTab, storeLive ] );

	const tabLink = ( tab ) => ( {
		href: tabHref( tab ),
		onClick: ( event ) => {
			if ( plainClick( event ) ) {
				event.preventDefault();
				navigate( tab );
			}
		},
	} );

	const tabList = [
		[ 'dashboard', __( 'Dashboard', 'shaped-kit' ) ],
		[ 'connections', __( 'Connections', 'shaped-kit' ) ],
		[ 'tools', __( 'Tools', 'shaped-kit' ) ],
		[ 'activity', __( 'Activity', 'shaped-kit' ) ],
		[ 'settings', __( 'Settings', 'shaped-kit' ) ],
		// Last, after Settings: an occasional destination, kept out of the setup path.
		...( storeLive
			? [ [ 'store', __( 'Products & Store', 'shaped-kit' ) ] ]
			: [] ),
	];
	const titles = Object.fromEntries( tabList );
	const version =
		'string' === typeof window.shapedKitAdmin?.version
			? window.shapedKitAdmin.version
			: '';

	// A failure hides the count instead of claiming none, and stays quiet: no toast on every refresh.
	const loadStatus = useCallback( () => {
		const request = ++latestStatus.current;
		return fetchOauthSettings()
			.then( ( settings ) => connectedCount( settings ) )
			.catch( () => null )
			.then( ( count ) => {
				if ( request === latestStatus.current ) {
					setConnected( count );
				}
			} );
	}, [] );

	const load = useCallback( () => {
		const request = ++latest.current;

		loadStatus();

		setPendingLoads( ( count ) => count + 1 );
		setError( '' );

		return fetchOverview()
			.then( ( data ) => {
				if ( request === latest.current ) {
					setOverview( data );
					setSelectedProductSlug( ( current ) =>
						pickProduct(
							current,
							data?.products || [],
							requested.current
						)
					);
				}
			} )
			.catch( ( failure ) => {
				if ( request === latest.current ) {
					setError( describeError( failure ) );
				}
			} )
			.finally( () => setPendingLoads( ( count ) => count - 1 ) );
	}, [ loadStatus ] );

	const handleSwitch = useCallback( ( slug, enabled ) => {
		const request = ++latest.current;

		setBusy( ( current ) => ( { ...current, [ slug ]: true } ) );

		return switchProduct( slug, enabled )
			.then( ( data ) => {
				const name =
					( data?.products || [] ).find(
						( product ) => product.slug === slug
					)?.name || slug;
				toast.success(
					enabled
						? sprintf(
								/* translators: %s: product name. */
								__( '%s is now available to AI apps.', 'shaped-kit' ),
								name
						  )
						: sprintf(
								/* translators: %s: product name. */
								__( '%s is no longer available to AI apps.', 'shaped-kit' ),
								name
						  )
				);
				if ( request === latest.current ) {
					setOverview( data );
				}
			} )
			.catch( ( failure ) => {
				// The result of an action is a toast; it stays until closed because it is an error.
				toast.error( describeError( failure ) );
				if ( request !== latest.current ) {
					return undefined;
				}

				// Whatever happened, show the site as it is now, not as the card was.
				return fetchOverview()
					.then( ( data ) => {
						if ( request === latest.current ) {
							setOverview( data );
						}
					} )
					.catch( () => {} );
			} )
			.finally( () =>
				setBusy( ( current ) => {
					const { [ slug ]: finished, ...rest } = current;
					return rest;
				} )
			);
	}, [ toast ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// Opened from a link to connect one product: bring its connect panel into view, once.
	useEffect( () => {
		if (
			overview &&
			requested.current &&
			! scrolled.current &&
			connectRef.current?.scrollIntoView
		) {
			scrolled.current = true;
			connectRef.current.scrollIntoView( { block: 'start' } );
		}
	}, [ overview ] );

	const productCards = ( withTools ) => overview && (
		<>
			<ProductSelectorBar
				products={ overview.products || [] }
				selectedSlug={ selectedProductSlug }
				onSelectProduct={ setSelectedProductSlug }
				busy={ busy }
			/>

			<div className="shaped-kit-cards">
				{ ( overview.products || [] )
					.filter(
						( product ) =>
							! selectedProductSlug ||
							product.slug === selectedProductSlug
					)
					.map( ( product ) => (
						<ProductCard
							key={ product.slug }
							product={ product }
							busy={ Boolean( busy[ product.slug ] ) }
							onSwitch={ handleSwitch }
							withTools={ withTools }
						/>
					) ) }
			</div>
		</>
	);

	return (
		<div className="shaped-kit-app">
			<div className="shaped-kit-appbar">
				<span className="shaped-kit-appbar-brand">
					<svg
						width="22"
						height="22"
						viewBox="0 0 24 24"
						fill="none"
						stroke="currentColor"
						strokeWidth="2"
						aria-hidden="true"
						focusable="false"
					>
						<rect x="3" y="3" width="18" height="18" rx="4" />
						<path d="M8 12h8M12 8v8" />
					</svg>
					{ __( 'AI & MCP Hub', 'shaped-kit' ) }
				</span>
				<span className="shaped-kit-appbar-divider" aria-hidden="true" />
				<nav
					className="shaped-kit-appbar-tabs"
					aria-label={ __( 'AI & MCP Hub sections', 'shaped-kit' ) }
				>
					{ tabList.map( ( [ key, label ] ) => (
						<a
							key={ key }
							className={ `shaped-kit-appbar-tab${
								key === activeTab ? ' is-active' : ''
							}` }
							aria-current={ key === activeTab ? 'page' : undefined }
							{ ...tabLink( key ) }
						>
							{ label }
						</a>
					) ) }
				</nav>
				<div className="shaped-kit-appbar-end">
					{ null !== connected && (
						<span className="shaped-kit-appbar-status">
							<span
								className={ `shaped-kit-status-dot${
									connected > 0 ? ' is-on' : ''
								}` }
								aria-hidden="true"
							/>
							{ sprintf(
								/* translators: %d: number of AI apps signed in to this site. */
								_n(
									'%d app connected',
									'%d apps connected',
									connected,
									'shaped-kit'
								),
								connected
							) }
						</span>
					) }
					<button
						type="button"
						className="shaped-kit-iconbtn"
						onClick={ load }
						disabled={ isLoading }
						aria-label={
							isLoading
								? __( 'Refreshing…', 'shaped-kit' )
								: __( 'Refresh', 'shaped-kit' )
						}
						title={ __( 'Refresh', 'shaped-kit' ) }
					>
						<svg
							className={ isLoading ? 'is-spinning' : undefined }
							width="16"
							height="16"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							strokeWidth="2"
							strokeLinecap="round"
							strokeLinejoin="round"
							aria-hidden="true"
							focusable="false"
						>
							<path d="M3 12a9 9 0 0 1 15-6.7L21 8" />
							<path d="M21 3v5h-5" />
							<path d="M21 12a9 9 0 0 1-15 6.7L3 16" />
							<path d="M3 21v-5h5" />
						</svg>
					</button>
					{ version && (
						<span className="shaped-kit-version">v{ version }</span>
					) }
				</div>
			</div>
			<h1 className="shaped-kit-page-title">{ titles[ activeTab ] }</h1>

			{ error && (
				<div className="shaped-kit-error" role="alert">
					<span>{ error }</span>
					<button type="button" className="button" onClick={ load }>
						{ __( 'Try again', 'shaped-kit' ) }
					</button>
				</div>
			) }

			{ ! overview && ! error && <DashboardSkeleton /> }

			{ overview && (
				<div className="shaped-kit-body" data-loaded="true">
					{ /* Kept mounted, so the wizard keeps its step across tabs. */ }
					<div
						hidden={ activeTab !== 'dashboard' }
						data-tab-panel="dashboard"
					>
						<div className="shaped-kit-dashboard-frame">
							<div className="shaped-kit-dashboard-main">
								<OverviewStrip overview={ overview } />

								{ /* One set of cards at a time: their switch ids must stay unique (Tools shows them too). */ }
								{ activeTab === 'dashboard' && productCards( false ) }

								<div ref={ connectRef }>
									<ConnectWizard
										overview={ overview }
										productSlug={ requested.current }
										onNavigateTab={ navigate }
									/>
								</div>

								<DiagnosticsSummary
									overview={ overview }
									onNavigateTab={ navigate }
								/>

								{ /* After the setup path, so it never pushes setup down the page. */ }
								{ storeLive && (
									<p className="shaped-kit-store-link">
										<a { ...tabLink( 'store' ) }>
											{ __( 'Get more products', 'shaped-kit' ) }
										</a>
									</p>
								) }
							</div>
							<DashboardSidebar
								products={ overview.products || [] }
								onNavigateTab={ navigate }
							/>
						</div>
					</div>

					{ activeTab === 'tools' && (
						<ToolsView
							overview={ overview }
							cards={ productCards( true ) }
							selectedProductSlug={ selectedProductSlug }
						/>
					) }

					{ storeLive && visitedTabs.has( 'store' ) && (
						<div hidden={ activeTab !== 'store' } data-tab-panel="store">
							<StorePanel />
						</div>
					) }

					{ visitedTabs.has( 'connections' ) && (
						<div hidden={ activeTab !== 'connections' } data-tab-panel="connections">
							<ConnectionsView
								overview={ overview }
								onNavigateTab={ navigate }
							/>
						</div>
					) }

					{ visitedTabs.has( 'settings' ) && (
						<div hidden={ activeTab !== 'settings' } data-tab-panel="settings">
							<DiagnosticsPanel
								overview={ overview }
								onNavigateTab={ navigate }
							/>
						</div>
					) }

					{ visitedTabs.has( 'activity' ) && (
						<div hidden={ activeTab !== 'activity' } data-tab-panel="activity">
							<ActivityLog products={ overview.products || [] } />
						</div>
					) }
				</div>
			) }
		</div>
	);
};

/**
 * The dashboard inside the toast provider, so every panel can report an action's result.
 *
 * @return {Element} The app.
 */
const App = () => (
	<ToastProvider>
		<Hub />
	</ToastProvider>
);

export default App;
