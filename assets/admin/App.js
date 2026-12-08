import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ActivityLog from './ActivityLog';
import { describeError, fetchOverview, switchProduct } from './api';
import ConnectPanel from './ConnectPanel';
import DiagnosticsPanel from './DiagnosticsPanel';
import OverviewStrip from './OverviewStrip';
import OauthPanel from './OauthPanel';
import ProductCard from './ProductCard';
import ProductSelectorBar from './ProductSelectorBar';
import StorePanel from './StorePanel';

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
const TABS = [ 'products', 'store', 'oauth', 'diagnostics', 'logs' ];

/**
 * The tab a dashboard link requested in its URL, accepted only from the known tab list.
 *
 * @param {string}  search    `window.location.search`.
 * @param {boolean} storeLive Whether the Store tab is available on this site.
 * @return {string} Requested tab, or ''.
 */
export const requestedTab = ( search = '', storeLive = false ) => {
	const tab = new URLSearchParams( search ).get( 'tab' ) || '';
	return TABS.includes( tab ) && ( 'store' !== tab || storeLive ) ? tab : '';
};

const storedTab = ( storeLive ) => {
	try {
		const tab = window.localStorage.getItem( TAB_STORAGE_KEY );
		if ( TABS.includes( tab ) && ( 'store' !== tab || storeLive ) ) {
			return tab;
		}
	} catch ( error ) {
		// Storage can be disabled; the dashboard still works for this visit.
	}
	return 'products';
};

const initialTab = ( storeLive, search ) =>
	requestedTab( search, storeLive ) || storedTab( storeLive );

const DashboardSkeleton = () => (
	<div className="shaped-kit-dashboard-skeleton" aria-busy="true">
		<span className="screen-reader-text">{ __( 'Loading…', 'shaped-kit' ) }</span>
		<div className="shaped-kit-skeleton-tabs" aria-hidden="true">
			<span />
			<span />
			<span />
			<span />
		</div>
		<div className="shaped-kit-skeleton-card">
			<span className="shaped-kit-skeleton-line is-title" />
			<span className="shaped-kit-skeleton-line is-wide" />
			<span className="shaped-kit-skeleton-line is-medium" />
			<div className="shaped-kit-skeleton-grid">
				<span />
				<span />
				<span />
			</div>
		</div>
	</div>
);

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
const App = () => {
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
	const latest = useRef( 0 );
	const requested = useRef( requestedProduct( window.location.search ) );
	const connectRef = useRef( null );
	const scrolled = useRef( false );

	// Counted, not flagged: a read whose answer is dropped as old must still end its own "loading".
	const isLoading = pendingLoads > 0;

	const selectTab = useCallback( ( tab ) => {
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
	}, [] );

	const load = useCallback( () => {
		const request = ++latest.current;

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
	}, [] );

	const handleSwitch = useCallback( ( slug, enabled ) => {
		const request = ++latest.current;

		setError( '' );
		setBusy( ( current ) => ( { ...current, [ slug ]: true } ) );

		return switchProduct( slug, enabled )
			.then( ( data ) => {
				if ( request === latest.current ) {
					setOverview( data );
				}
			} )
			.catch( ( failure ) => {
				if ( request !== latest.current ) {
					return undefined;
				}

				setError( describeError( failure ) );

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
	}, [] );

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

	return (
		<div className="shaped-kit-app">
			<div className="shaped-kit-header">
				<h1>{ __( 'AI & MCP Hub', 'shaped-kit' ) }</h1>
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
			</div>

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
					<nav
						className="nav-tab-wrapper shaped-kit-nav-tabs"
						role="tablist"
						aria-label={ __(
							'Dashboard navigation',
							'shaped-kit'
						) }
					>
						<button
							type="button"
							role="tab"
							aria-selected={ activeTab === 'products' }
							onKeyDown={ ( event ) => {
								if ( ! [ 'ArrowRight', 'ArrowLeft', 'Home', 'End' ].includes( event.key ) ) return;
								event.preventDefault();
								const tabs = [ ...event.currentTarget.parentElement.querySelectorAll( '[role="tab"]' ) ];
								const index = tabs.indexOf( event.currentTarget );
								const next = 'Home' === event.key ? 0 : 'End' === event.key ? tabs.length - 1 : ( index + ( 'ArrowRight' === event.key ? 1 : -1 ) + tabs.length ) % tabs.length;
								tabs[ next ].focus(); tabs[ next ].click();
							} }
							className={ `nav-tab ${
								activeTab === 'products' ? 'nav-tab-active' : ''
							}` }
							onClick={ () => selectTab( 'products' ) }
						>
							{ __( 'AI & MCP', 'shaped-kit' ) }
						</button>
						{ storeLive && (
							<button
								type="button"
								role="tab"
								aria-selected={ activeTab === 'store' }
								className={ `nav-tab ${
									activeTab === 'store'
										? 'nav-tab-active'
										: ''
								}` }
								onClick={ () => selectTab( 'store' ) }
							>
								{ __( 'Products & Store', 'shaped-kit' ) }
							</button>
						) }
						<button
							type="button"
							role="tab"
							aria-selected={ activeTab === 'oauth' }
							className={ `nav-tab ${
								activeTab === 'oauth' ? 'nav-tab-active' : ''
							}` }
							onClick={ () => selectTab( 'oauth' ) }
						>
							{ __( 'OAuth', 'shaped-kit' ) }
						</button>
						<button
							type="button"
							role="tab"
							aria-selected={ activeTab === 'diagnostics' }
							className={ `nav-tab ${
								activeTab === 'diagnostics'
									? 'nav-tab-active'
									: ''
							}` }
							onClick={ () => selectTab( 'diagnostics' ) }
						>
							{ __( 'Diagnostics', 'shaped-kit' ) }
						</button>
						<button
							type="button"
							role="tab"
							aria-selected={ activeTab === 'logs' }
							className={ `nav-tab ${
								activeTab === 'logs' ? 'nav-tab-active' : ''
							}` }
							onClick={ () => selectTab( 'logs' ) }
						>
							{ __( 'Activity Log', 'shaped-kit' ) }
						</button>
					</nav>

					{ activeTab === 'products' && (
						<>
							<OverviewStrip overview={ overview } />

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
											busy={ Boolean(
												busy[ product.slug ]
											) }
											onSwitch={ handleSwitch }
										/>
									) ) }
							</div>

							<div ref={ connectRef }>
								<ConnectPanel
									overview={ overview }
									selectedProductSlug={ selectedProductSlug }
								onNavigateTab={ selectTab }
								/>
							</div>
						</>
					) }

					{ storeLive && visitedTabs.has( 'store' ) && (
						<div hidden={ activeTab !== 'store' } data-tab-panel="store">
							<StorePanel />
						</div>
					) }

					{ visitedTabs.has( 'oauth' ) && (
						<div hidden={ activeTab !== 'oauth' } data-tab-panel="oauth">
							<OauthPanel />
						</div>
					) }

					{ visitedTabs.has( 'diagnostics' ) && (
						<div hidden={ activeTab !== 'diagnostics' } data-tab-panel="diagnostics">
							<DiagnosticsPanel
								overview={ overview }
								onNavigateTab={ selectTab }
							/>
						</div>
					) }

					{ visitedTabs.has( 'logs' ) && (
						<div hidden={ activeTab !== 'logs' } data-tab-panel="logs">
							<ActivityLog products={ overview.products || [] } />
						</div>
					) }
				</div>
			) }
		</div>
	);
};

export default App;
