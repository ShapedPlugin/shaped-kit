import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	activateProduct,
	describeError,
	fetchStoreCatalog,
	installBetaProduct,
	installFreeProduct,
} from './api';
import { useToast } from './Toast';

/**
 * Get two-letter initials from a product name, for a row without an icon.
 *
 * @param {string} name Product name.
 * @return {string} 2-letter uppercase initials.
 */
const getInitials = ( name ) => {
	if ( ! name || typeof name !== 'string' ) {
		return 'SP';
	}
	const words = name
		.replace( /[^a-zA-Z0-9\s]/g, '' )
		.split( /\s+/ )
		.filter( Boolean );

	// One CamelCase word gives its first two capitals: ShapedCart → SC. A one-word name with one capital (Styble) gives S.
	if ( words.length === 1 ) {
		const capitals = words[ 0 ].match( /[A-Z]/g );
		if ( capitals && capitals.length > 1 ) {
			return capitals.slice( 0, 2 ).join( '' );
		}
	}

	return (
		words
			.map( ( word ) => word[ 0 ] )
			.slice( 0, 2 )
			.join( '' )
			.toUpperCase() || 'SP'
	);
};

/**
 * A plugin icon, accepted only from the wordpress.org asset host. The server keeps no other (`WpOrgVersions`); this is
 * the second check, so an image is never loaded from anywhere else.
 *
 * @param {*} url Candidate icon URL.
 * @return {string} The URL, or an empty string.
 */
const safeIcon = ( url ) =>
	typeof url === 'string' && /^https:\/\/ps\.w\.org\/[a-z0-9-]+\//.test( url )
		? url
		: '';

/**
 * The version chip: the installed version (the paid edition's when one is installed), otherwise the version an
 * install would bring, if wordpress.org named one.
 *
 * @param {Object} item A product family as built in StorePanel.
 * @return {string} For example "v3.0.7", "Pro v3.5.0", or empty.
 */
const versionLabel = ( item ) => {
	const rep = item.representative;
	const version = item.isInstalled
		? rep.active_version || ''
		: rep.stable_version || '';

	if ( ! version ) {
		return '';
	}
	return item.isProInstalled
		? sprintf(
				/* translators: %s: installed version number of the paid edition. */
				__( 'Pro v%s', 'shaped-kit' ),
				version
		  )
		: sprintf(
				/* translators: %s: version number. */ __(
					'v%s',
					'shaped-kit'
				),
				version
		  );
};

/**
 * The text of the single "AI tools" link on a row: the live tool count, or "off" when the product's
 * MCP switch is off.
 *
 * @param {Object} item A product family as built in StorePanel.
 * @return {string} For example "AI tools · 10 ›" or "AI tools · off ›".
 */
const aiToolsLabel = ( item ) =>
	item.mcpEnabled
		? sprintf(
				/* translators: %d: number of AI tools the product offers. */
				__( 'AI tools · %d ›', 'shaped-kit' ),
				item.mcpCount
		  )
		: __( 'AI tools · off ›', 'shaped-kit' );

/**
 * A settings page path from the catalog, accepted only if it is a plain wp-admin page: a PHP file name plus an
 * optional query string. The server checks it too (`CatalogData::clean_admin_path()`); this is the second check, so
 * a link is never built from anything else.
 *
 * @param {*} path Candidate path, for example `admin.php?page=shaped-kit`.
 * @return {string} The path, or an empty string.
 */
const safeAdminPath = ( path ) =>
	typeof path === 'string' &&
	/^[a-z0-9_-]+\.php(\?[A-Za-z0-9_=&%.#-]*)?$/.test( path ) &&
	! path.includes( '..' ) &&
	! path.includes( '//' )
		? path
		: '';

/**
 * Why a plugin cannot be installed or activated here, as the status word. The site's PHP or WordPress is too old
 * (only matters before the plugin is installed), or a plugin it depends on is not active. Empty when nothing blocks it.
 *
 * @param {Object}  rep         The catalog entry the row shows.
 * @param {boolean} isInstalled Whether the plugin is installed.
 * @return {string} For example "Needs PHP 8.1", "Needs WordPress 6.8" or "Needs" and the required plugin's name.
 */
const blockerLabel = ( rep, isInstalled ) => {
	if ( ! isInstalled && rep.needs_php ) {
		return sprintf(
			/* translators: %s: required PHP version. */
			__( 'Needs PHP %s', 'shaped-kit' ),
			rep.needs_php
		);
	}
	if ( ! isInstalled && rep.needs_wp ) {
		return sprintf(
			/* translators: %s: required WordPress version. */
			__( 'Needs WordPress %s', 'shaped-kit' ),
			rep.needs_wp
		);
	}
	if ( Array.isArray( rep.unmet_plugins ) && rep.unmet_plugins.length ) {
		return sprintf(
			/* translators: %s: comma-separated names of required plugins that are not active. */
			__( 'Needs %s', 'shaped-kit' ),
			rep.unmet_plugins.join( ', ' )
		);
	}
	return '';
};

const FOCUSABLE =
	'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])';

/**
 * A dialog over the page. It moves focus in when it opens, keeps Tab inside it, closes on Escape (unless
 * `onClose` is null, for example while an install runs), and puts focus back where it was when it closes.
 *
 * @param {Object}        props
 * @param {string}        props.titleId  Id of the heading that names the dialog.
 * @param {Function|null} props.onClose  Called on Escape, or null to ignore Escape.
 * @param {*}             props.children The dialog's content, starting with the heading.
 */
const Modal = ( { titleId, onClose, children } ) => {
	const dialogRef = useRef( null );
	const onCloseRef = useRef( onClose );
	onCloseRef.current = onClose;

	useEffect( () => {
		const opener = document.activeElement;
		const dialog = dialogRef.current;

		const first = dialog ? dialog.querySelector( FOCUSABLE ) : null;
		if ( first ) {
			first.focus();
		}

		const onKeyDown = ( event ) => {
			if ( event.key === 'Escape' ) {
				if ( onCloseRef.current ) {
					event.stopPropagation();
					onCloseRef.current();
				}
				return;
			}

			if ( event.key !== 'Tab' || ! dialog ) {
				return;
			}

			const items = Array.from( dialog.querySelectorAll( FOCUSABLE ) );
			if ( ! items.length ) {
				return;
			}
			const firstItem = items[ 0 ];
			const lastItem = items[ items.length - 1 ];

			if ( event.shiftKey && document.activeElement === firstItem ) {
				event.preventDefault();
				lastItem.focus();
			} else if (
				! event.shiftKey &&
				document.activeElement === lastItem
			) {
				event.preventDefault();
				firstItem.focus();
			}
		};

		document.addEventListener( 'keydown', onKeyDown );
		return () => {
			document.removeEventListener( 'keydown', onKeyDown );
			if ( opener && document.contains( opener ) ) {
				opener.focus();
			}
		};
	}, [] );

	return (
		<div className="shaped-kit-modal-backdrop">
			<div
				ref={ dialogRef }
				className="shaped-kit-modal"
				role="dialog"
				aria-modal="true"
				aria-labelledby={ titleId }
			>
				{ children }
			</div>
		</div>
	);
};

/**
 * One product family: the free plugin, and the paid edition the server found installed beside it (`detected`).
 * The Store offers free plugins only; a paid edition is shown so the free one is not offered beside it.
 *
 * @param {Object} group `{ family, free, pro }`.
 * @return {Object} What a row needs.
 */
const toFamily = ( { family, free, pro } ) => {
	const isProInstalled = Boolean( pro && pro.installed );
	const representative = isProInstalled ? pro : free || pro;
	const isInstalled = isProInstalled || Boolean( free && free.installed );
	const isActive =
		Boolean( pro && pro.active ) || Boolean( free && free.active );

	// An update to either edition counts (a paid edition needs its free plugin current). The version named is the one
	// of the edition the row shows: the paid one's when it is installed, never the free one's then.
	const hasUpdate = Boolean(
		( isProInstalled && pro.has_update ) ||
			( free && free.installed && free.has_update )
	);
	const shown = isProInstalled ? pro : free;
	const updateVersion = ( shown?.has_update && shown.update_version ) || '';

	const hasMcp = Boolean( free?.mcp_active || pro?.mcp_active );
	const mcpEnabled = Boolean( free?.mcp_enabled || pro?.mcp_enabled );
	const mcpCount = pro?.mcp_tools_count || free?.mcp_tools_count || 0;

	// A beta only for the free plugin, and only when the server says it is newer than what is installed.
	const betaProduct =
		! isProInstalled && free && free.beta_newer ? free : null;

	// AI tools: live from the registry, promised by the catalog for a plugin not installed, or only after an update.
	let aiKind = '';
	if ( hasMcp ) {
		aiKind = 'live';
	} else if ( free?.mcp_available || pro?.mcp_available ) {
		aiKind = 'available';
	} else if ( free?.mcp_after_update || pro?.mcp_after_update ) {
		aiKind = 'after_update';
	}

	// The changelog the catalog names, else the free plugin's wordpress.org page. https only. None for a paid edition:
	// the free plugin's page is not its changelog.
	const named = free?.changelog_url || '';
	let changelogUrl = '';
	if ( ! isProInstalled && free ) {
		changelogUrl = /^https:\/\//.test( named )
			? named
			: `https://wordpress.org/plugins/${ free.slug }/#developers`;
	}

	// A paid edition has no settings page of its own here, and the free plugin's page is not its page: the free one
	// stands down while the paid one runs, and its page then answers 403.
	const settingsPath = isProInstalled
		? ''
		: safeAdminPath( free?.settings_path );

	return {
		family,
		free,
		representative,
		isInstalled,
		isActive,
		isProInstalled,
		hasUpdate,
		updateVersion,
		mcpEnabled,
		mcpCount,
		betaProduct,
		settingsPath,
		blocker: blockerLabel( representative, isInstalled ),
		priority: Number.isFinite( representative.priority )
			? representative.priority
			: 1000,
		aiKind,
		changelogUrl,
		icon: safeIcon( free?.icon ),
	};
};

/**
 * The status cell: a dot and a word.
 *
 * @param {Object} item A product family.
 * @return {{dot: string, text: string}} Dot class and label.
 */
const statusOf = ( item ) => {
	if ( item.hasUpdate ) {
		return {
			dot: 'dot-update',
			text: __( 'Update available', 'shaped-kit' ),
		};
	}
	if ( item.isActive ) {
		return { dot: 'dot-active', text: __( 'Active', 'shaped-kit' ) };
	}
	if ( item.blocker ) {
		return { dot: 'dot-needs', text: item.blocker };
	}
	if ( item.isInstalled ) {
		return { dot: 'dot-inactive', text: __( 'Inactive', 'shaped-kit' ) };
	}
	return {
		dot: 'dot-not-installed',
		text: __( 'Not installed', 'shaped-kit' ),
	};
};

/**
 * Products & Store: ShapedPlugin's free plugins from WordPress.org, in one table of plugin, status and action.
 * Installs come from wordpress.org; updates are WordPress's own (Dashboard → Updates).
 */
const StorePanel = () => {
	const [ catalog, setCatalog ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const { toast } = useToast();
	// A list that never loaded is said in the panel; later results are toasts (UI plan section 6a).
	const [ error, setError ] = useState( '' );
	// A failed beta install is said in the dialog: the backdrop covers the panel and the toasts.
	const [ modalError, setModalError ] = useState( '' );
	const hasCatalog = useRef( false );
	const [ busySlug, setBusySlug ] = useState( '' );
	const [ betaModalProduct, setBetaModalProduct ] = useState( null );

	const loadCatalog = useCallback(
		( refresh = false ) => {
			setLoading( true );
			setError( '' );
			return fetchStoreCatalog( refresh )
				.then( ( data ) => {
					hasCatalog.current = true;
					setCatalog( data );
				} )
				.catch( ( err ) => {
					if ( hasCatalog.current ) {
						toast.error( describeError( err ) );
						return;
					}
					setError( describeError( err ) );
				} )
				.finally( () => setLoading( false ) );
		},
		[ toast ]
	);

	useEffect( () => {
		loadCatalog();
	}, [ loadCatalog ] );

	const closeBetaModal = () => {
		setBetaModalProduct( null );
		setModalError( '' );
	};

	const handleInstall = ( slug ) => {
		setBusySlug( slug );

		installFreeProduct( slug )
			.then( ( res ) => {
				toast.success(
					sprintf(
						/* translators: %s: product slug */
						__(
							'Successfully installed and activated %s.',
							'shaped-kit'
						),
						res.slug || slug
					)
				);
				return loadCatalog( true );
			} )
			.catch( ( err ) => toast.error( describeError( err ) ) )
			.finally( () => setBusySlug( '' ) );
	};

	const handleActivate = ( slug ) => {
		setBusySlug( slug );

		activateProduct( slug )
			.then( () => {
				toast.success(
					__( 'Product activated successfully.', 'shaped-kit' )
				);
				return loadCatalog( true );
			} )
			.catch( ( err ) => toast.error( describeError( err ) ) )
			.finally( () => setBusySlug( '' ) );
	};

	const handleConfirmBetaInstall = () => {
		if ( ! betaModalProduct ) {
			return;
		}

		const slug = betaModalProduct.slug;
		setBusySlug( slug );
		setModalError( '' );

		installBetaProduct( slug )
			.then( ( res ) => {
				toast.success(
					sprintf(
						/* translators: %s: beta version */
						__(
							'Successfully installed %s beta build.',
							'shaped-kit'
						),
						res.beta_version || ''
					)
				);
				setBetaModalProduct( null );
				return loadCatalog( true );
			} )
			.catch( ( err ) => setModalError( describeError( err ) ) )
			.finally( () => setBusySlug( '' ) );
	};

	if ( loading && ! catalog ) {
		return (
			// The real panel's frame, header and rows, so the list replaces it without a jump.
			<div
				className="shaped-kit-plugins-hub shaped-kit-store-skeleton"
				aria-busy="true"
			>
				<span className="screen-reader-text">
					{ __( 'Loading catalog…', 'shaped-kit' ) }
				</span>
				<div className="shaped-kit-plugins-header" aria-hidden="true">
					<div className="shaped-kit-store-skeleton-heading">
						<span className="is-eyebrow" />
						<span className="is-title" />
						<span className="is-subtitle" />
					</div>
					<div className="shaped-kit-store-skeleton-pills">
						<span />
						<span />
						<span />
					</div>
				</div>
				<div
					className="shaped-kit-store-skeleton-rows"
					aria-hidden="true"
				>
					<span className="is-head" />
					{ [ 1, 2, 3, 4 ].map( ( row ) => (
						<div
							key={ row }
							className="shaped-kit-store-skeleton-row"
						>
							<span className="is-icon" />
							<div className="is-text">
								<span className="is-name" />
								<span className="is-desc" />
							</div>
							<span className="is-status" />
							<span className="is-action" />
						</div>
					) ) }
				</div>
			</div>
		);
	}

	// One row per product family: the free plugin, with a paid edition found installed beside it.
	const groups = {};
	( catalog?.products || [] ).forEach( ( p ) => {
		const key = p.product_family || p.slug;
		groups[ key ] = groups[ key ] || { family: key, free: null, pro: null };
		groups[ key ][ p.edition === 'pro' ? 'pro' : 'free' ] = p;
	} );

	// Plugins with AI tools first, then the catalog's priority, then the name.
	const rows = Object.values( groups )
		.map( toFamily )
		.sort(
			( a, b ) =>
				( a.aiKind ? 0 : 1 ) - ( b.aiKind ? 0 : 1 ) ||
				a.priority - b.priority ||
				( a.representative.name || '' ).localeCompare(
					b.representative.name || ''
				)
		);

	const installedCount = rows.filter( ( f ) => f.isInstalled ).length;
	const updatesCount = rows.filter( ( f ) => f.hasUpdate ).length;

	return (
		<div className="shaped-kit-plugins-hub">
			<div className="shaped-kit-plugins-header">
				<div>
					<p className="shaped-kit-plugins-eyebrow">
						{ __( 'ShapedPlugin', 'shaped-kit' ) }
					</p>
					<h2 className="shaped-kit-plugins-title">
						{ __( 'Free plugins', 'shaped-kit' ) }
					</h2>
					<p className="shaped-kit-plugins-subtitle">
						{ __(
							'Installed from WordPress.org and updated by WordPress, like any plugin.',
							'shaped-kit'
						) }
					</p>
				</div>
				<div className="shaped-kit-plugins-sync">
					{ /* The same button and icon as the page header's refresh. */ }
					<button
						type="button"
						className="shaped-kit-iconbtn"
						onClick={ () => loadCatalog( true ) }
						disabled={ loading }
						aria-label={
							loading
								? __( 'Refreshing…', 'shaped-kit' )
								: __( 'Refresh the list', 'shaped-kit' )
						}
						title={ __( 'Refresh', 'shaped-kit' ) }
					>
						<svg
							className={ loading ? 'is-spinning' : undefined }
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
					<span className="shaped-kit-store-count">
						{ sprintf(
							/* translators: %d: number of plugins in the list. */
							_n(
								'%d available',
								'%d available',
								rows.length,
								'shaped-kit'
							),
							rows.length
						) }
					</span>
					<span className="shaped-kit-store-count">
						{ sprintf(
							/* translators: %d: number of plugins installed on this site. */
							_n(
								'%d installed',
								'%d installed',
								installedCount,
								'shaped-kit'
							),
							installedCount
						) }
					</span>
					<span
						className={ `shaped-kit-store-count ${
							updatesCount ? 'is-update' : ''
						}` }
					>
						{ sprintf(
							/* translators: %d: number of plugins with an update. */
							_n(
								'%d update',
								'%d updates',
								updatesCount,
								'shaped-kit'
							),
							updatesCount
						) }
					</span>
				</div>
			</div>

			{ error && (
				<div role="alert" className="notice notice-error inline">
					<p>{ error }</p>
				</div>
			) }

			{ catalog && catalog.versions_live === false && (
				<p className="shaped-kit-store-note">
					{ __(
						'WordPress.org did not answer, so versions are not shown. Refresh to try again.',
						'shaped-kit'
					) }
				</p>
			) }

			{ catalog && (
				<table className="shaped-kit-store-table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Plugin', 'shaped-kit' ) }
							</th>
							<th scope="col">
								{ __( 'Status', 'shaped-kit' ) }
							</th>
							<th scope="col" className="column-action">
								{ __( 'Action', 'shaped-kit' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( item ) => {
							const rep = item.representative;
							const slug = item.free?.slug || rep.slug;
							const isBusy = busySlug === slug;
							const status = statusOf( item );
							const version = versionLabel( item );

							return (
								<tr
									key={ item.family }
									className={ `shaped-kit-hub-row ${
										item.blocker && ! item.isActive
											? 'is-blocked'
											: ''
									}` }
								>
									<td className="column-plugin">
										<div className="shaped-kit-row-left">
											{ item.icon ? (
												<img
													className="shaped-kit-row-icon"
													src={ item.icon }
													alt=""
													width="44"
													height="44"
													loading="lazy"
												/>
											) : (
												<div
													className="shaped-kit-row-icon"
													aria-hidden="true"
												>
													{ getInitials( rep.name ) }
												</div>
											) }
											<div className="shaped-kit-row-content">
												<span className="shaped-kit-row-name">
													{ rep.name }
												</span>
												<p
													className="shaped-kit-row-desc"
													title={ rep.description }
												>
													{ rep.description }
												</p>
												<div className="shaped-kit-row-facts">
													{ item.isInstalled && (
														<span>
															{ __(
																'Installed',
																'shaped-kit'
															) }
														</span>
													) }
													{ version && (
														<span className="shaped-kit-fact-version">
															{ version }
														</span>
													) }
													{ item.changelogUrl && (
														<a
															href={
																item.changelogUrl
															}
															target="_blank"
															rel="noopener noreferrer"
															className="shaped-kit-fact-link"
														>
															{ __(
																'Changelog',
																'shaped-kit'
															) }{ ' ' }
															↗
														</a>
													) }
													{ item.isActive &&
														item.settingsPath && (
															<a
																href={
																	item.settingsPath
																}
																className="shaped-kit-fact-link"
																aria-label={ sprintf(
																	/* translators: %s: product name. */
																	__(
																		'Settings for %s',
																		'shaped-kit'
																	),
																	rep.name
																) }
															>
																{ __(
																	'Settings',
																	'shaped-kit'
																) }
															</a>
														) }
													{ item.betaProduct && (
														<button
															type="button"
															className="shaped-kit-fact-action-link"
															aria-label={ sprintf(
																/* translators: %s: product name. */
																__(
																	'Try the beta of %s',
																	'shaped-kit'
																),
																rep.name
															) }
															onClick={ () =>
																setBetaModalProduct(
																	item.betaProduct
																)
															}
														>
															{ __(
																'Try beta',
																'shaped-kit'
															) }
														</button>
													) }
													{ item.aiKind ===
														'live' && (
														<a
															className="shaped-kit-fact-ai"
															href={ `admin.php?page=shaped-kit&connect=${ encodeURIComponent(
																item.family
															) }` }
															aria-label={ sprintf(
																/* translators: %s: product name. */
																__(
																	'Set up AI tools for %s',
																	'shaped-kit'
																),
																rep.name
															) }
														>
															{ aiToolsLabel(
																item
															) }
														</a>
													) }
													{ item.aiKind ===
														'available' && (
														<span className="shaped-kit-fact-ai-note">
															{ __(
																'AI tools included',
																'shaped-kit'
															) }
														</span>
													) }
													{ item.aiKind ===
														'after_update' && (
														<span className="shaped-kit-fact-ai-note">
															{ __(
																'AI tools after update',
																'shaped-kit'
															) }
														</span>
													) }
												</div>
											</div>
										</div>
									</td>
									<td className="column-status">
										<span
											className={ `shaped-kit-status-dot ${ status.dot }` }
											aria-hidden="true"
										/>
										<span className="shaped-kit-status-label">
											{ status.text }
										</span>
									</td>
									<td className="column-action">
										{ item.hasUpdate && (
											<a
												href="update-core.php"
												className="button is-update"
												aria-label={ sprintf(
													/* translators: 1: product name, 2: version number. */
													__(
														'Update %1$s to %2$s',
														'shaped-kit'
													),
													rep.name,
													item.updateVersion
												) }
											>
												{ item.updateVersion
													? sprintf(
															/* translators: %s: version number of the update. */
															__(
																'Update to %s',
																'shaped-kit'
															),
															item.updateVersion
													  )
													: __(
															'Update',
															'shaped-kit'
													  ) }
											</a>
										) }

										{ ! item.hasUpdate &&
											! item.isInstalled &&
											! item.blocker && (
												<button
													type="button"
													className="button button-primary"
													aria-label={ sprintf(
														/* translators: %s: product name. */
														__(
															'Install %s',
															'shaped-kit'
														),
														rep.name
													) }
													onClick={ () =>
														handleInstall( slug )
													}
													disabled={
														isBusy ||
														! rep.can_install
													}
												>
													{ isBusy
														? __(
																'Installing…',
																'shaped-kit'
														  )
														: __(
																'Install',
																'shaped-kit'
														  ) }
												</button>
											) }

										{ ! item.hasUpdate &&
											item.isInstalled &&
											! item.isActive &&
											! item.blocker &&
											! item.isProInstalled && (
												<button
													type="button"
													className="button"
													aria-label={ sprintf(
														/* translators: %s: product name. */
														__(
															'Activate %s',
															'shaped-kit'
														),
														rep.name
													) }
													onClick={ () =>
														handleActivate( slug )
													}
													disabled={ isBusy }
												>
													{ isBusy
														? __(
																'Activating…',
																'shaped-kit'
														  )
														: __(
																'Activate',
																'shaped-kit'
														  ) }
												</button>
											) }

										{ ! item.hasUpdate &&
											item.isProInstalled &&
											! item.isActive && (
												<a
													href="plugins.php"
													className="button"
													aria-label={ sprintf(
														/* translators: %s: product name. */
														__(
															'Manage %s on the Plugins screen',
															'shaped-kit'
														),
														rep.name
													) }
												>
													{ __(
														'Plugins',
														'shaped-kit'
													) }
												</a>
											) }
									</td>
								</tr>
							);
						} ) }
					</tbody>
				</table>
			) }

			{ betaModalProduct && (
				<Modal
					titleId="shaped-kit-beta-modal-title"
					onClose={
						busySlug === betaModalProduct.slug
							? null
							: closeBetaModal
					}
				>
					<h3 id="shaped-kit-beta-modal-title">
						{ sprintf(
							/* translators: %s: beta version number. */
							__( 'Install Beta: %s', 'shaped-kit' ),
							betaModalProduct.beta_version
						) }
					</h3>
					<p>
						{ __(
							'Beta versions contain early preview features. They are strictly excluded from automated WordPress background updates. Note: database downgrades to older versions are not supported.',
							'shaped-kit'
						) }
					</p>

					{ modalError && (
						<div
							role="alert"
							className="notice notice-error inline"
						>
							<p>{ modalError }</p>
						</div>
					) }

					<div className="shaped-kit-modal-actions">
						<button
							type="button"
							className="button"
							onClick={ closeBetaModal }
						>
							{ __( 'Cancel', 'shaped-kit' ) }
						</button>
						<button
							type="button"
							className="button button-primary"
							onClick={ handleConfirmBetaInstall }
							disabled={ busySlug === betaModalProduct.slug }
						>
							{ busySlug === betaModalProduct.slug
								? __( 'Installing Beta…', 'shaped-kit' )
								: __(
										'I Understand, Install Beta',
										'shaped-kit'
								  ) }
						</button>
					</div>
				</Modal>
			) }
		</div>
	);
};

export default StorePanel;
