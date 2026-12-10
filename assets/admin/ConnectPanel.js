import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	createAppPassword,
	describeError,
	fetchOauthSettings,
	revokeAppPasswords,
} from './api';
import { resultTone, summariseHeader, testConnection } from './connectionTest';
import { guidance, runDiscovery } from './discoveryTest';
import { testPrompt, watchFirstCall } from './firstCall';
import {
	PASSWORD_TTL_MS,
	clearPassword,
	loadPassword,
	savePassword,
	storageKeyFor,
} from './passwordStore';
import {
	buildSignIn,
	buildSnippet,
	clientConfigFile,
	clients,
} from './snippets';
import ToolTester from './ToolTester';

/**
 * Whether an address is on a development machine using HTTPS, where a self-signed certificate is normal.
 *
 * @param {string} url An endpoint address.
 * @return {boolean} True for HTTPS with localhost, a loopback address, or a .test, .local or .localhost name.
 */
export const isLocalSite = ( url ) => {
	try {
		const parsed = new URL( url );
		if ( parsed.protocol !== 'https:' ) {
			return false;
		}

		const host = parsed.hostname.toLowerCase();

		return (
			[ 'localhost', '127.0.0.1', '[::1]' ].includes( host ) ||
			/\.(test|local|localhost)$/.test( host )
		);
	} catch ( failure ) {
		return false;
	}
};

/**
 * Whether an address can never be reached from the public internet, where a hosted client's servers fetch it.
 * Reserved names: localhost, test, invalid, example (RFC 6761 §6), local (RFC 6762), home.arpa (RFC 8375),
 * internal (reserved for private use by ICANN), and single-label names. Ranges: loopback, private (RFC 1918),
 * shared (RFC 6598), link-local, unspecified, and IPv6 unique-local and link-local (RFC 4193, RFC 4291).
 *
 * @param {string} url An endpoint address.
 * @return {boolean} True when the host is local or private.
 */
export const isPrivateHost = ( url ) => {
	let host;
	try {
		host = new URL( url ).hostname.toLowerCase().replace( /\.$/, '' );
	} catch ( failure ) {
		return false;
	}

	// The URL parser keeps the brackets of an IPv6 host and has already normalised IPv4 forms.
	if ( host.startsWith( '[' ) ) {
		const ip = host.slice( 1, -1 );
		return (
			'::1' === ip ||
			'::' === ip ||
			/^f[cd][0-9a-f]{0,2}:/.test( ip ) ||
			/^fe[89ab][0-9a-f]?:/.test( ip )
		);
	}

	const ipv4 = host.match( /^(\d+)\.(\d+)\.\d+\.\d+$/ );
	if ( ipv4 ) {
		const [ a, b ] = [ Number( ipv4[ 1 ] ), Number( ipv4[ 2 ] ) ];
		return (
			0 === a ||
			10 === a ||
			127 === a ||
			( 100 === a && b >= 64 && b <= 127 ) ||
			( 169 === a && 254 === b ) ||
			( 172 === a && b >= 16 && b <= 31 ) ||
			( 192 === a && 168 === b )
		);
	}

	return (
		! host.includes( '.' ) ||
		/(^|\.)(localhost|local|test|invalid|example|internal|home\.arpa)$/.test(
			host
		)
	);
};

/**
 * Why WordPress will not make an application password, in a sentence.
 *
 * @param {string} reason Reason code from the overview.
 * @return {string} The sentence.
 */
const unavailableText = ( reason ) => {
	switch ( reason ) {
		case 'site_disabled':
			return __(
				'Application passwords are off on this site. WordPress needs HTTPS for them, or on a dev machine set WP_ENVIRONMENT_TYPE=local in wp-config.php or environment variables. If behind a reverse proxy terminating SSL, forward X-Forwarded-Proto and configure wp-config.php.',
				'shaped-kit'
			);
		case 'user_disabled':
			return __(
				'Application passwords are off for your user account.',
				'shaped-kit'
			);
		case 'unsupported':
			return __(
				'This WordPress version does not support application passwords.',
				'shaped-kit'
			);
		default:
			return __(
				'Application passwords are not available right now.',
				'shaped-kit'
			);
	}
};

/**
 * The steps of a hosted sign-in, in order, as the server's attempt trace names them (PRD E354).
 *
 * @return {Array<{key: string, label: string}>} The steps.
 */
const traceSteps = () => [
	{
		key: 'challenge',
		label: __( 'MCP endpoint asked Claude to sign in', 'shaped-kit' ),
	},
	{
		key: 'resource',
		label: __( 'Claude read the resource settings', 'shaped-kit' ),
	},
	{
		key: 'server',
		label: __( 'Claude read the sign-in settings', 'shaped-kit' ),
	},
	{ key: 'token', label: __( 'Claude signed in', 'shaped-kit' ) },
	{ key: 'tool', label: __( 'Claude called a tool', 'shaped-kit' ) },
];

/**
 * A stored Unix time as UTC text, for the host message.
 *
 * @param {number} seconds Unix time.
 * @return {string} Such as "2026-12-09 04:05:46 UTC".
 */
export const utcText = ( seconds ) =>
	new Date( seconds * 1000 )
		.toISOString()
		.slice( 0, 19 )
		.replace( 'T', ' ' ) + ' UTC';

/**
 * The message an owner sends the host when its firewall stops a hosted sign-in.
 *
 * @param {string} host  Site host name.
 * @param {string} stop  `server` or `tool`.
 * @param {number} since Unix time of the last request that arrived.
 * @return {string} Plain text, ready to paste.
 */
export const hostMessage = ( host, stop, since ) =>
	sprintf(
		/* translators: 1: site host name, 2: blocked user agent, 3: time in UTC. */
		__(
			'Hello,\n\nClaude (claude.ai) cannot connect to my site %1$s. Its requests are blocked before they reach WordPress.\n\nBlocked user agent: %2$s\nLast request that reached the site: %3$s\nPath to allow: /wp-json/*\nClaude connects from the address range 160.79.104.0/21.\n\nPlease allow this user agent and address range for this path, or tell me which firewall rule blocks them.\n\nThank you.',
			'shaped-kit'
		),
		host,
		'tool' === stop ? 'Claude-User' : 'python-httpx',
		utcText( since )
	);

/**
 * "Did it work?" after a sign-in setup: on request, waits for the product's first tool call in the activity
 * log and offers a read-only prompt that makes one. Nothing is polled until the owner asks, and the watch
 * stops when this unmounts or the product changes.
 *
 * @param {Object} props         Props.
 * @param {Object} props.product The product to watch (`slug`, `name`).
 * @return {Element} The check.
 */
export const FirstCallCheck = ( { product } ) => {
	const [ state, setState ] = useState( 'idle' );
	const [ error, setError ] = useState( '' );
	const stop = useRef( null );

	useEffect( () => {
		setState( 'idle' );
		setError( '' );

		return () => {
			stop.current?.();
			stop.current = null;
		};
	}, [ product.slug ] );

	const start = () => {
		stop.current?.();
		setError( '' );
		setState( 'waiting' );
		stop.current = watchFirstCall( product.slug, ( change ) => {
			if ( 'error' === change.state ) {
				setError( change.message );
				return;
			}
			setState( change.state );
		} );
	};

	const prompt = testPrompt( product );

	return (
		<div className="shaped-kit-first-call">
			{ 'connected' === state ? (
				<div
					className="shaped-kit-notice shaped-kit-notice-good"
					role="status"
				>
					{ sprintf(
						/* translators: %s: product name. */
						__(
							'Connected: %s received its first call from the app.',
							'shaped-kit'
						),
						product.name || product.slug
					) }
				</div>
			) : (
				<button
					type="button"
					className="button"
					onClick={ start }
					disabled={ 'waiting' === state }
				>
					{ 'waiting' === state
						? __( 'Waiting for the first call…', 'shaped-kit' )
						: __(
								'I’ve added it: wait for the first call',
								'shaped-kit'
						  ) }
				</button>
			) }
			{ 'waiting' === state && prompt && (
				<div className="shaped-kit-snippet">
					<strong>
						{ __(
							'Ask the app this to make its first call:',
							'shaped-kit'
						) }
					</strong>
					<pre>
						<code>{ prompt }</code>
					</pre>
				</div>
			) }
			{ 'timeout' === state && (
				<div
					className="shaped-kit-notice shaped-kit-notice-warn"
					role="status"
				>
					{ __(
						'No call arrived in 10 minutes. Check that the app shows the server as connected, then wait again.',
						'shaped-kit'
					) }
				</div>
			) }
			{ error && (
				<div
					className="shaped-kit-notice shaped-kit-notice-bad"
					role="alert"
				>
					{ error }
				</div>
			) }
		</div>
	);
};

/**
 * Setup for a client that signs in with OAuth: the text to paste, the browser discovery test, the first-call
 * check, and what the test cannot see.
 *
 * The URL is only the server's canonical one (OAuth settings route): a token is bound to that exact address,
 * so the product's own URL, which can differ (site vs home address, plain permalinks), is never offered.
 *
 * @param {Object}   props                Props.
 * @param {string}   props.client         Client key.
 * @param {Object[]} props.products       Products in scope.
 * @param {Object}   [props.oauth]        OAuth settings from the server, null while loading.
 * @param {string}   [props.loadError]    Why the settings could not be read.
 * @param {Function} props.onCheckAgain   Reads the settings again; returns a promise.
 * @param {Function} [props.onNavigateTab] Tab navigation callback.
 * @param {Function} [props.onPickClient]  Selects another client tab by key: the fallback when a host blocks the hosted client's servers.
 * @return {Element} The sign-in setup.
 */
export const HostedSetup = ( {
	client,
	products,
	oauth,
	loadError,
	onCheckAgain,
	onNavigateTab,
	onPickClient,
} ) => {
	const [ copied, setCopied ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ outcome, setOutcome ] = useState( null );
	const [ testError, setTestError ] = useState( '' );
	const [ hostCopied, setHostCopied ] = useState( false );
	const [ checking, setChecking ] = useState( false );
	const hosted =
		'signin' === clients().find( ( item ) => item.key === client )?.kind;

	const canonical = products
		.map( ( product ) => ( {
			...product,
			endpoint_url:
				oauth?.products?.[ product.slug ]?.canonical_url || '',
		} ) )
		.filter( ( product ) => product.endpoint_url );
	// Only an app whose own servers sign in needs a public address; the others run on this computer.
	const unreachable =
		hosted &&
		canonical.some( ( product ) => isPrivateHost( product.endpoint_url ) );
	const snippet = buildSignIn( client, {
		products: canonical,
		openRegistration: true === oauth?.open_registration,
	} );

	const copy = async () => {
		try {
			await navigator.clipboard.writeText( snippet );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	const trace =
		'claude-web' === client && oauth?.enabled ? oauth.claude_trace : null;
	const seen = trace
		? traceSteps().filter( ( step ) => trace.steps?.[ step.key ] )
		: [];
	// The server sets `since` whenever it sets `stop` (AttemptTrace::summary()).
	const stop = trace?.stop || '';
	let siteHost = '';
	try {
		siteHost = canonical[ 0 ]
			? new URL( canonical[ 0 ].endpoint_url ).host
			: '';
	} catch ( failure ) {
		siteHost = '';
	}
	const message = stop ? hostMessage( siteHost, stop, trace.since ) : '';

	const checkAgain = () => {
		setChecking( true );
		onCheckAgain().finally( () => setChecking( false ) );
	};

	const copyMessage = async () => {
		try {
			await navigator.clipboard.writeText( message );
			setHostCopied( true );
			setTimeout( () => setHostCopied( false ), 2000 );
		} catch ( failure ) {
			setHostCopied( false );
		}
	};

	const test = () => {
		setTesting( true );
		setTestError( '' );
		setOutcome( null );
		runDiscovery()
			.then( setOutcome )
			.catch( ( failure ) => setTestError( describeError( failure ) ) )
			.finally( () => setTesting( false ) );
	};

	const discoveryButton = (
		<button
			type="button"
			className="button"
			onClick={ test }
			disabled={ testing }
		>
			{ testing
				? __( 'Testing discovery…', 'shaped-kit' )
				: __( 'Test discovery', 'shaped-kit' ) }
		</button>
	);

	return (
		<div className="shaped-kit-hosted-setup">
			{ loadError && (
				<div className="shaped-kit-connect-error" role="alert">
					{ loadError }
				</div>
			) }
			{ unreachable && (
				<div
					className="shaped-kit-notice shaped-kit-notice-bad"
					role="alert"
				>
					{ __(
						'This site’s address is local or private. Hosted apps connect from their own servers on the internet, so they can never reach it, even when the discovery test passes in your browser. Connect from a site with a public HTTPS address.',
						'shaped-kit'
					) }
				</div>
			) }
			{ oauth && ! oauth.enabled && (
				<div
					className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-hosted-notice"
					role="status"
				>
					<span>
						{ __(
							'OAuth is off. Turn it on in the OAuth tab before you connect. You can run the discovery test first.',
							'shaped-kit'
						) }
					</span>
					{ onNavigateTab && (
						<button
							type="button"
							className="button"
							onClick={ () => onNavigateTab( 'oauth' ) }
						>
							{ __( 'Open OAuth settings', 'shaped-kit' ) }
						</button>
					) }
				</div>
			) }
			{ snippet ? (
				<div className="shaped-kit-snippet">
					<pre>
						<code>{ snippet }</code>
					</pre>
					<div className="shaped-kit-snippet-actions">
						<button
							type="button"
							className="button"
							onClick={ copy }
						>
							{ copied && __( 'Copied', 'shaped-kit' ) }
							{ ! copied &&
								( hosted
									? __( 'Copy URL', 'shaped-kit' )
									: __( 'Copy', 'shaped-kit' ) ) }
						</button>
						{ discoveryButton }
					</div>
					{ oauth?.enabled && canonical[ 0 ] && (
						<FirstCallCheck product={ canonical[ 0 ] } />
					) }
				</div>
			) : (
				<div className="shaped-kit-snippet-actions">
					{ discoveryButton }
				</div>
			) }
			{ testError && (
				<div
					className="shaped-kit-notice shaped-kit-notice-bad"
					role="alert"
				>
					{ testError }
				</div>
			) }
			{ outcome?.guidanceKey && (
				<div
					className="shaped-kit-notice shaped-kit-notice-warn"
					role="alert"
				>
					{ guidance[ outcome.guidanceKey ] }
				</div>
			) }
			{ outcome?.results?.length > 0 && (
				<div className="shaped-kit-hosted-results">
					{ outcome.results.map( ( result ) => (
						<div key={ result.slug }>
							<strong>{ result.name }</strong>
							<ul className="shaped-kit-results" role="status">
								{ result.steps.map( ( item ) => (
									<li
										key={ item.key }
										className={ `shaped-kit-result shaped-kit-result-${
											item.ok ? 'good' : 'bad'
										}` }
									>
										{ item.message }
									</li>
								) ) }
							</ul>
						</div>
					) ) }
				</div>
			) }
			{ outcome?.passed && (
				<div
					className="shaped-kit-notice shaped-kit-notice-good"
					role="status"
				>
					{ __(
						'Discovery passed. If the OAuth tab is waiting for this test, return to it within two minutes.',
						'shaped-kit'
					) }
				</div>
			) }
			{ trace && (
				<div className="shaped-kit-hosted-results">
					<div className="shaped-kit-hosted-notice">
						<strong>
							{ __(
								'Last Claude sign-in attempt',
								'shaped-kit'
							) }
						</strong>
						<button
							type="button"
							className="button"
							onClick={ checkAgain }
							disabled={ checking }
						>
							{ checking
								? __( 'Checking…', 'shaped-kit' )
								: __( 'Check again', 'shaped-kit' ) }
						</button>
					</div>
					{ seen.length === 0 ? (
						<p className="shaped-kit-card-note">
							{ __(
								'No Claude sign-in reached this site in the last 24 hours. Add the URL in Claude, then check again.',
								'shaped-kit'
							) }
						</p>
					) : (
						<ul className="shaped-kit-results" role="status">
							{ traceSteps().map( ( step ) => {
								const time = trace.steps?.[ step.key ];
								let tone = 'off';
								if ( time ) {
									tone = 'good';
								} else if ( step.key === stop ) {
									tone = 'bad';
								}
								return (
									<li
										key={ step.key }
										className={ `shaped-kit-result shaped-kit-result-${ tone }` }
									>
										<div className="shaped-kit-result-header">
											<span className="shaped-kit-result-message">
												{ step.label }
											</span>
											<span className="shaped-kit-result-badge">
												{ time
													? new Date(
															time * 1000
													  ).toLocaleTimeString()
													: __(
															'Not seen',
															'shaped-kit'
													  ) }
											</span>
										</div>
									</li>
								);
							} ) }
						</ul>
					) }
					{ stop && (
						<div
							className="shaped-kit-notice shaped-kit-notice-warn"
							role="alert"
						>
							{ 'server' === stop
								? __(
										'Claude stopped before reading the sign-in settings. This site serves them under /wp-json/, so your host is probably blocking Claude’s sign-in requests (user agent “python-httpx”) on /wp-json/ before they reach WordPress. Send your host the message below.',
										'shaped-kit'
								  )
								: __(
										'Claude signed in, but its tool calls never reached WordPress. Your host is probably blocking Claude’s tool calls (user agent “Claude-User”). Send your host the message below.',
										'shaped-kit'
								  ) }
						</div>
					) }
					{ message && (
						<div className="shaped-kit-snippet">
							<strong>
								{ __( 'Message for your host', 'shaped-kit' ) }
							</strong>
							<pre>
								<code>{ message }</code>
							</pre>
							<div className="shaped-kit-snippet-actions">
								<button
									type="button"
									className="button"
									onClick={ copyMessage }
								>
									{ hostCopied
										? __( 'Copied', 'shaped-kit' )
										: __( 'Copy message', 'shaped-kit' ) }
								</button>
							</div>
						</div>
					) }
				</div>
			) }
			<div className="shaped-kit-discovery-guidance" role="note">
				<span className="dashicons dashicons-info" aria-hidden="true" />
				<div className="shaped-kit-discovery-guidance-body">
					<strong>
						{ __( 'Proxy & firewall requirements', 'shaped-kit' ) }
					</strong>
					<ul>
						{ client === 'claude-web' && (
							<li>
								{ __(
									'Claude connects from the address range 160.79.104.0/21. A firewall or security plugin must allow it.',
									'shaped-kit'
								) }
							</li>
						) }
						{ client === 'claude-web' && (
							<li>
								{ __(
									'Claude signs in from its servers with the user agent “python-httpx” and calls tools with “Claude-User”. If your host or CDN blocks either one, Claude shows “Couldn’t register with … sign-in service” or “Couldn’t connect”, even though ChatGPT connects. Only your host can lift this: ask them to allow both user agents for /wp-json/.',
									'shaped-kit'
								) }
							</li>
						) }
						<li>
							{ __(
								'A reverse proxy must pass the Authorization header to WordPress, must not replace 401 responses or remove their WWW-Authenticate header, and must not cache /wp-json/ or /.well-known/ answers.',
								'shaped-kit'
							) }
						</li>
						{ client !== 'claude-web' && (
							<li>
								{ __(
									'If your CDN blocks AI bots, allow the client’s user agent or turn the blocking off for /wp-json/. Sign-in can then succeed while every later call fails before WordPress runs.',
									'shaped-kit'
								) }
							</li>
						) }
						<li>{ guidance.ai_bot_limitation }</li>
					</ul>
				</div>
			</div>
			{ client === 'claude-web' && onPickClient && (
				<div
					className="shaped-kit-notice shaped-kit-hosted-notice"
					role="note"
				>
					<span>
						<strong>
							{ __( 'Claude can’t connect?', 'shaped-kit' ) }
						</strong>{ ' ' }
						{ __(
							'Claude Desktop connects from your own computer with an Application Password, so a host that blocks Claude’s servers does not stop it.',
							'shaped-kit'
						) }
					</span>
					<button
						type="button"
						className="button"
						onClick={ () => onPickClient( 'claude-desktop' ) }
					>
						{ __( 'Set up Claude Desktop', 'shaped-kit' ) }
					</button>
				</div>
			) }
		</div>
	);
};

/**
 * "Connect a client": the credentials, the client tabs, and the text to paste.
 *
 * Only products that are on go into the text, because the route of a product that is off does not
 * exist and pasting it would only fail. The password lives in this component's memory for as long as the
 * page is open; it is never stored, and it goes nowhere except into the text the owner copies.
 *
 * @param {Object} props                     Component props.
 * @param {Object} props.overview            The overview from the server.
 * @param {string} [props.selectedProductSlug] Currently active product slug from selector.
 */
const ConnectPanel = ( { overview, selectedProductSlug, onNavigateTab } ) => {
	const support = overview?.app_password || {};
	const allEnabledProducts = useMemo(
		() =>
			( overview?.products || [] ).filter(
				( product ) => product.enabled && product.endpoint_url
			),
		[ overview ]
	);
	const list = clients();

	const storageKey = storageKeyFor( support.user_login );

	const [ scope, setScope ] = useState( 'selected' ); // 'selected' | 'all'
	const [ username, setUsername ] = useState( support.user_login || '' );
	// The password a refresh would lose, kept for a while by `passwordStore`.
	const [ kept ] = useState( () => loadPassword( storageKey ) );
	const [ password, setPassword ] = useState( kept.password );
	const [ expiresAt, setExpiresAt ] = useState( kept.expiresAt );
	const [ showPassword, setShowPassword ] = useState( false );
	const [ client, setClient ] = useState( list[ 0 ].key );
	const [ localDev, setLocalDev ] = useState( () =>
		allEnabledProducts.some( ( product ) =>
			isLocalSite( product.endpoint_url )
		)
	);
	const [ isCreating, setIsCreating ] = useState( false );
	const [ isRevoking, setIsRevoking ] = useState( false );
	const [ created, setCreated ] = useState( null );
	const [ revokedNotice, setRevokedNotice ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( false );
	const [ results, setResults ] = useState( null );
	const [ pendingTests, setPendingTests ] = useState( 0 );
	const latestTest = useRef( 0 );
	const isTesting = pendingTests > 0;
	const isHostedClient = client === 'claude-web' || client === 'chatgpt';
	const [ oauth, setOauth ] = useState( null );
	const [ oauthError, setOauthError ] = useState( '' );
	const [ usePassword, setUsePassword ] = useState( false );

	// One read for the panel; the sign-in view gets it as props. If it fails, password setups still work.
	const loadOauth = () =>
		fetchOauthSettings()
			.then( ( settings ) => {
				setOauth( settings );
				setOauthError( '' );
			} )
			.catch( ( failure ) => setOauthError( describeError( failure ) ) );

	useEffect( () => {
		loadOauth();
	}, [] );

	const env = overview?.environment || {};
	const envType = env.type || 'production';
	const isSsl = Boolean( env.is_ssl );
	const appPasswordsAvailable = Boolean(
		env.app_passwords_available ?? support?.available
	);

	const headerState = summariseHeader( results );
	const authHeaderPassed = headerState === 'passed';
	const authHeaderBlocked = headerState === 'blocked';
	const authHeaderIntercepted = headerState === 'intercepted';

	const updatePassword = ( val ) => {
		setPassword( val );
		setExpiresAt( savePassword( storageKey, val ) );
	};

	// When the time is up the password goes from the page as well as from storage.
	useEffect( () => {
		if ( ! expiresAt ) {
			return undefined;
		}

		const timer = setTimeout(
			() => {
				clearPassword( storageKey );
				setPassword( '' );
				setExpiresAt( 0 );
			},
			Math.max( expiresAt - Date.now(), 0 )
		);

		return () => clearTimeout( timer );
	}, [ expiresAt, storageKey ] );

	// Determine active products for the snippet based on scope:
	const selectedProduct = useMemo(
		() =>
			( overview?.products || [] ).find(
				( p ) =>
					p.slug === selectedProductSlug &&
					p.enabled &&
					p.endpoint_url
			),
		[ overview, selectedProductSlug ]
	);

	const products = useMemo( () => {
		if ( scope === 'selected' && selectedProduct ) {
			return [ selectedProduct ];
		}
		return allEnabledProducts;
	}, [ scope, selectedProduct, allEnabledProducts ] );

	const snippet = buildSnippet( client, {
		products,
		username,
		password,
		localDev,
	} );
	const current = list.find( ( item ) => item.key === client );
	const signInReady =
		true === oauth?.enabled &&
		( 'yes' === current.signIn ||
			( 'open-registration' === current.signIn &&
				true === oauth.open_registration ) );
	const showSignIn = isHostedClient || ( signInReady && ! usePassword );
	const pickClient = ( key, password = false ) => {
		setClient( key );
		setUsePassword( password );
		setCopied( false );
	};

	const create = () => {
		setIsCreating( true );
		setError( '' );
		setCreated( null );
		setRevokedNotice( '' );

		// One password per client, and making another never revokes the ones already in use: a client that
		// is set up keeps working. Revoking is its own button.
		createAppPassword(
			sprintf(
				/* translators: %s: the name of the AI client the password is for. */
				__( 'Shaped Kit MCP - %s', 'shaped-kit' ),
				current?.label || ''
			)
		)
			.then( ( made ) => {
				setUsername( made.username );
				updatePassword( made.password );
				setCreated( made );
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setIsCreating( false ) );
	};

	const handleRevoke = () => {
		setIsRevoking( true );
		setError( '' );
		setRevokedNotice( '' );

		revokeAppPasswords()
			.then( ( result ) => {
				updatePassword( '' );
				setCreated( null );
				setRevokedNotice(
					result?.message ||
						__(
							'Shaped Kit application passwords revoked.',
							'shaped-kit'
						)
				);
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setIsRevoking( false ) );
	};

	// What was typed or switched on is what a result was about. When either changes, the result is
	// no longer true of the screen, so it goes, and an answer still on its way is dropped.
	useEffect( () => {
		latestTest.current += 1;
		setResults( null );
	}, [ username, password, products ] );

	const runTest = () => {
		const run = ++latestTest.current;

		setPendingTests( ( count ) => count + 1 );
		setResults( null );

		Promise.all(
			products.map( ( product ) =>
				testConnection( product, { username, password } )
			)
		)
			.then( ( answers ) => {
				if ( run === latestTest.current ) {
					setResults( answers );
				}
			} )
			.finally( () => setPendingTests( ( count ) => count - 1 ) );
	};

	const copy = async () => {
		try {
			await navigator.clipboard.writeText( snippet );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	const configFile = clientConfigFile( client );

	const downloadConfig = () => {
		if ( ! snippet || ! configFile ) {
			return;
		}
		try {
			if (
				typeof window.Blob !== 'function' ||
				! window.URL ||
				typeof window.URL.createObjectURL !== 'function'
			) {
				return;
			}
			const blob = new window.Blob( [ snippet ], {
				type: 'application/json',
			} );
			const url = window.URL.createObjectURL( blob );
			const anchor = document.createElement( 'a' );
			anchor.href = url;
			anchor.download = configFile.download;
			document.body.appendChild( anchor );
			anchor.click();
			document.body.removeChild( anchor );
			// Revoked a moment later: revoking during the click can cancel the download in some browsers.
			setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
		} catch ( failure ) {
			// Environment without download support.
		}
	};

	return (
		<>
			<section className="shaped-kit-card shaped-kit-connect">
				<header className="shaped-kit-connect-head">
					<div className="shaped-kit-connect-intro">
						<h2>{ __( 'Connect a client', 'shaped-kit' ) }</h2>
						<p className="shaped-kit-card-note">
							{ showSignIn
								? __(
										'Each product runs its own MCP server, so an AI client needs one entry per product. This app signs in: paste the text below, then approve the connection on this site. No password is needed, and you can disconnect it any time in the OAuth tab.',
										'shaped-kit'
								  )
								: __(
										'Each product runs its own MCP server, so an AI client needs one entry per product. One application password works for all of them. Create one here, or paste one you made on your profile page, and the text below fills itself in. Each password you create stays valid until you revoke it, so clients you already set up keep working. Make one per client.',
										'shaped-kit'
								  ) }
						</p>
					</div>

					{ ! showSignIn && (
						<div className="shaped-kit-create">
							<button
								type="button"
								className="button button-primary"
								onClick={ create }
								disabled={ ! support.available || isCreating }
							>
								{ isCreating
									? __( 'Creating…', 'shaped-kit' )
									: __(
											'Create application password',
											'shaped-kit'
									  ) }
							</button>
							<button
								type="button"
								className="button"
								onClick={ handleRevoke }
								disabled={ ! support.available || isRevoking }
								title={ __(
									'Delete every password Shaped Kit made for your user, including the one saved in this browser. Passwords you made yourself are not touched.',
									'shaped-kit'
								) }
							>
								{ isRevoking
									? __( 'Revoking…', 'shaped-kit' )
									: __(
											'Revoke all Shaped Kit passwords',
											'shaped-kit'
									  ) }
							</button>
							{ support.manage_url && (
								<a
									href={ support.manage_url }
									className="button"
									target="_blank"
									rel="noopener noreferrer"
								>
									{ __( 'Manage passwords', 'shaped-kit' ) }
								</a>
							) }
						</div>
					) }
				</header>

				{ ! showSignIn && ! support.available && (
					<p className="shaped-kit-card-note">
						{ unavailableText( support.reason ) }
					</p>
				) }

				{ ! showSignIn && created && (
					<p className="shaped-kit-created" role="status">
						{ sprintf(
							/* translators: %s: the name the password was given. */
							__(
								'Created "%s". WordPress shows this password only once, so copy the text below now.',
								'shaped-kit'
							),
							created.name
						) }
					</p>
				) }

				{ ! showSignIn && revokedNotice && (
					<p className="shaped-kit-created" role="status">
						{ revokedNotice }
					</p>
				) }

				{ error && (
					<p className="shaped-kit-connect-error" role="alert">
						{ error }
					</p>
				) }

				{ ! showSignIn && (
					<div className="shaped-kit-credentials">
						<label>
							<span>{ __( 'Username', 'shaped-kit' ) }</span>
							<input
								type="text"
								value={ username }
								autoComplete="off"
								onChange={ ( event ) =>
									setUsername( event.target.value )
								}
							/>
						</label>
						<label>
							<span>
								{ __( 'Application password', 'shaped-kit' ) }
							</span>
							<span className="shaped-kit-password">
								<input
									type={ showPassword ? 'text' : 'password' }
									value={ password }
									// "off" is ignored by password managers. "new-password" is not: it stops
									// a saved login being dropped into the field without React hearing of it,
									// which left the field and the text below it disagreeing.
									autoComplete="new-password"
									onChange={ ( event ) =>
										updatePassword( event.target.value )
									}
								/>
								<button
									type="button"
									className="button"
									aria-pressed={ showPassword }
									onClick={ () =>
										setShowPassword( ! showPassword )
									}
								>
									{ showPassword
										? __( 'Hide', 'shaped-kit' )
										: __( 'Show', 'shaped-kit' ) }
								</button>
								{ password && (
									<button
										type="button"
										className="button"
										title={ __(
											'Remove the password from this page and this browser',
											'shaped-kit'
										) }
										onClick={ () => updatePassword( '' ) }
									>
										{ __( 'Clear', 'shaped-kit' ) }
									</button>
								) }
							</span>
						</label>
					</div>
				) }

				{ ! showSignIn && expiresAt > 0 && (
					<p className="shaped-kit-card-note shaped-kit-password-note">
						{ sprintf(
							/* translators: %d: hours the password stays in this browser. */
							_n(
								'Saved in this browser for up to %d hour, so a refresh keeps it. Clear removes it now.',
								'Saved in this browser for up to %d hours, so a refresh keeps it. Clear removes it now.',
								PASSWORD_TTL_MS / 3600000,
								'shaped-kit'
							),
							PASSWORD_TTL_MS / 3600000
						) }
					</p>
				) }

				<div className="shaped-kit-connect-subnav">
					<div className="shaped-kit-tabs" role="tablist">
						{ list.map( ( item ) => (
							<button
								key={ item.key }
								type="button"
								role="tab"
								aria-selected={ client === item.key }
								className="shaped-kit-tab"
								onClick={ () => pickClient( item.key ) }
							>
								{ item.label }
							</button>
						) ) }
					</div>

					{ selectedProduct && allEnabledProducts.length > 1 && (
						<div
							className="shaped-kit-scope-selector"
							role="group"
							aria-label={ __(
								'Snippet configuration scope',
								'shaped-kit'
							) }
						>
							<button
								type="button"
								className={ `shaped-kit-scope-btn ${
									scope === 'selected' ? 'is-active' : ''
								}` }
								onClick={ () => setScope( 'selected' ) }
							>
								{ sprintf(
									/* translators: %s: product name */
									__( '%s only', 'shaped-kit' ),
									selectedProduct.name
								) }
							</button>
							<button
								type="button"
								className={ `shaped-kit-scope-btn ${
									scope === 'all' ? 'is-active' : ''
								}` }
								onClick={ () => setScope( 'all' ) }
							>
								{ sprintf(
									/* translators: %d: count of enabled products */
									__( 'All enabled (%d)', 'shaped-kit' ),
									allEnabledProducts.length
								) }
							</button>
						</div>
					) }
				</div>

				{ ! showSignIn &&
					( client === 'claude-desktop' ||
						client === 'gemini-cli' ) && (
						<label className="shaped-kit-check">
							<input
								type="checkbox"
								checked={ localDev }
								onChange={ ( event ) =>
									setLocalDev( event.target.checked )
								}
							/>
							<span>
								{ __(
									'Local site with a self-signed certificate (turns off TLS checks for this client)',
									'shaped-kit'
								) }
							</span>
						</label>
					) }

				<p className="shaped-kit-card-note">
					{ showSignIn && current.signInNote
						? current.signInNote
						: current.note }
				</p>

				{ signInReady && ! isHostedClient && (
					<button
						type="button"
						className="button-link shaped-kit-mode-switch"
						onClick={ () => pickClient( client, ! usePassword ) }
					>
						{ usePassword
							? __( 'Use sign-in instead', 'shaped-kit' )
							: __(
									'Use an application password instead',
									'shaped-kit'
							  ) }
					</button>
				) }

				{ true === oauth?.enabled &&
					'open-registration' === current.signIn &&
					true !== oauth.open_registration && (
						<div
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-hosted-notice"
							role="status"
						>
							<span>
								{ sprintf(
									/* translators: %s: AI client name. */
									__(
										'Sign-in for %s needs open registration. Turn it on in the OAuth tab, or use the application password below.',
										'shaped-kit'
									),
									current.label
								) }
							</span>
							{ onNavigateTab && (
								<button
									type="button"
									className="button"
									onClick={ () => onNavigateTab( 'oauth' ) }
								>
									{ __(
										'Open OAuth settings',
										'shaped-kit'
									) }
								</button>
							) }
						</div>
					) }

				{ true === oauth?.enabled && ! current.signIn && (
					<p className="shaped-kit-card-note">
						{ __(
							'Sign-in for this app is not supported yet, so it connects with an application password.',
							'shaped-kit'
						) }
					</p>
				) }

				{ ! showSignIn && current.tip && (
					<div className="shaped-kit-client-tip" role="note">
						<span
							className="dashicons dashicons-info"
							aria-hidden="true"
						/>
						<span>{ current.tip }</span>
					</div>
				) }

				{ showSignIn ? (
					<HostedSetup
						client={ client }
						products={ products }
						oauth={ oauth }
						loadError={ oauthError }
						onCheckAgain={ loadOauth }
						onNavigateTab={ onNavigateTab }
						// A host that blocks the hosted app's servers blocks its desktop sign-in too (same
						// servers), so the fallback is the desktop app's password setup.
						onPickClient={ ( key ) => pickClient( key, true ) }
					/>
				) : snippet ? (
					<div className="shaped-kit-snippet">
						<pre>
							<code>{ snippet }</code>
						</pre>
						<div className="shaped-kit-snippet-actions">
							<button
								type="button"
								className="button"
								onClick={ copy }
							>
								{ copied
									? __( 'Copied', 'shaped-kit' )
									: __( 'Copy snippet', 'shaped-kit' ) }
							</button>
							{ configFile && (
								<button
									type="button"
									className="button"
									onClick={ downloadConfig }
								>
									{ __( 'Download as file', 'shaped-kit' ) }
								</button>
							) }
							<button
								type="button"
								className="button"
								onClick={ runTest }
								disabled={ isTesting }
							>
								{ isTesting
									? __( 'Testing…', 'shaped-kit' )
									: __( 'Test connection', 'shaped-kit' ) }
							</button>
						</div>
						{ configFile && (
							<p className="description shaped-kit-download-note">
								{ sprintf(
									/* translators: 1: downloaded file name, 2: the client's own configuration file */
									__(
										'The file %1$s holds only these servers. Merge them into %2$s; do not replace that file, or its other servers and settings are lost. It contains your application password: delete it once merged.',
										'shaped-kit'
									),
									configFile.download,
									configFile.target
								) }
							</p>
						) }

						{ results && (
							<ul className="shaped-kit-results" role="status">
								{ results.map( ( result ) => (
									<li
										key={ result.slug }
										className={ `shaped-kit-result shaped-kit-result-${ resultTone(
											result.state
										) }` }
									>
										<div className="shaped-kit-result-header">
											<strong>{ result.name }</strong>
											{ result.title && (
												<span className="shaped-kit-result-badge">
													{ result.title }
												</span>
											) }
										</div>
										<span className="shaped-kit-result-message">
											{ result.message }
										</span>
										{ result.actionHint && (
											<div className="shaped-kit-result-action">
												<strong>
													{ __(
														'Fix:',
														'shaped-kit'
													) }
												</strong>{ ' ' }
												<span>
													{ result.actionHint }
												</span>
											</div>
										) }
									</li>
								) ) }
							</ul>
						) }
					</div>
				) : (
					<p className="shaped-kit-card-note">
						{ __(
							'Turn on a product above to get something to paste.',
							'shaped-kit'
						) }
					</p>
				) }

				<div className="shaped-kit-environment-check">
					<div className="shaped-kit-environment-header">
						<h4>
							<span
								className="dashicons dashicons-admin-generic"
								aria-hidden="true"
							/>
							<span>
								{ __(
									'Environment & Server Diagnostics',
									'shaped-kit'
								) }
							</span>
						</h4>
						<span className="shaped-kit-environment-subtitle">
							{ __(
								'Checks whether your host environment meets core MCP requirements',
								'shaped-kit'
							) }
						</span>
					</div>

					<div className="shaped-kit-environment-grid">
						<div className="shaped-kit-env-item">
							<span className="shaped-kit-env-label">
								{ __( 'Environment Type', 'shaped-kit' ) }
							</span>
							<span
								className={ `shaped-kit-env-badge ${
									envType === 'local'
										? 'shaped-kit-env-badge-local'
										: 'shaped-kit-env-badge-neutral'
								}` }
							>
								{ envType }
							</span>
							<span className="shaped-kit-env-desc">
								{ envType === 'local'
									? __(
											'Local environment active (WP_ENVIRONMENT_TYPE=local).',
											'shaped-kit'
									  )
									: __(
											'Non-local environment. Plain HTTP disables app passwords.',
											'shaped-kit'
									  ) }
							</span>
						</div>

						<div className="shaped-kit-env-item">
							<span className="shaped-kit-env-label">
								{ __( 'SSL / HTTPS', 'shaped-kit' ) }
							</span>
							<span
								className={ `shaped-kit-env-badge ${
									isSsl
										? 'shaped-kit-env-badge-good'
										: 'shaped-kit-env-badge-warn'
								}` }
							>
								{ isSsl
									? __( 'Active (HTTPS)', 'shaped-kit' )
									: __( 'Inactive (HTTP)', 'shaped-kit' ) }
							</span>
							<span className="shaped-kit-env-desc">
								{ isSsl
									? __(
											'HTTPS is enabled for secure communication.',
											'shaped-kit'
									  )
									: __(
											'Plain HTTP. If behind an SSL proxy, forward X-Forwarded-Proto and configure wp-config.php.',
											'shaped-kit'
									  ) }
							</span>
						</div>

						<div className="shaped-kit-env-item">
							<span className="shaped-kit-env-label">
								{ __( 'Application Passwords', 'shaped-kit' ) }
							</span>
							<span
								className={ `shaped-kit-env-badge ${
									appPasswordsAvailable
										? 'shaped-kit-env-badge-good'
										: 'shaped-kit-env-badge-bad'
								}` }
							>
								{ appPasswordsAvailable
									? __( 'Available', 'shaped-kit' )
									: __( 'Disabled', 'shaped-kit' ) }
							</span>
							<span className="shaped-kit-env-desc">
								{ appPasswordsAvailable
									? __(
											'Core application passwords are ready.',
											'shaped-kit'
									  )
									: __(
											'Disabled by WordPress. Requires HTTPS or WP_ENVIRONMENT_TYPE=local.',
											'shaped-kit'
									  ) }
							</span>
						</div>

						<div className="shaped-kit-env-item">
							<span className="shaped-kit-env-label">
								{ __( 'Authorization Header', 'shaped-kit' ) }
							</span>
							<span
								className={ `shaped-kit-env-badge ${
									authHeaderPassed
										? 'shaped-kit-env-badge-good'
										: authHeaderBlocked
										? 'shaped-kit-env-badge-bad'
										: authHeaderIntercepted
										? 'shaped-kit-env-badge-warn'
										: 'shaped-kit-env-badge-neutral'
								}` }
							>
								{ authHeaderPassed
									? __( 'Passed to PHP', 'shaped-kit' )
									: authHeaderBlocked
									? __( 'Blocked by Host', 'shaped-kit' )
									: authHeaderIntercepted
									? __( 'Blocked Upstream', 'shaped-kit' )
									: __( 'Probe via Doctor', 'shaped-kit' ) }
							</span>
							<span className="shaped-kit-env-desc">
								{ authHeaderPassed
									? __(
											'Web server forwarded credentials to PHP successfully.',
											'shaped-kit'
									  )
									: authHeaderBlocked
									? __(
											'Host stripped the header. Fix via .htaccess or nginx config.',
											'shaped-kit'
									  )
									: authHeaderIntercepted
									? __(
											'Blocked before reaching WordPress (e.g. firewall or site-wide basic auth).',
											'shaped-kit'
									  )
									: __(
											'Click "Test connection" to probe live header transmission.',
											'shaped-kit'
									  ) }
							</span>
						</div>
					</div>
				</div>

				<div className="shaped-kit-diagnostics-banner">
					<div className="shaped-kit-diagnostics-banner-text">
						<span
							className="dashicons dashicons-sos"
							aria-hidden="true"
						/>
						<div>
							<strong>
								{ __(
									'Trouble connecting or got a 401 Unauthorized error?',
									'shaped-kit'
								) }
							</strong>
							<p>
								{ __(
									'Review web server configuration recipes, client quirks, and reverse proxy setup in the Diagnostics tab.',
									'shaped-kit'
								) }
							</p>
						</div>
					</div>
					{ onNavigateTab && (
						<button
							type="button"
							className="button"
							onClick={ () => onNavigateTab( 'diagnostics' ) }
						>
							{ __(
								'View Diagnostics & Troubleshooting',
								'shaped-kit'
							) }
						</button>
					) }
				</div>
			</section>

			<ToolTester
				products={ products }
				username={ username }
				password={ password }
				selectedProductSlug={ selectedProductSlug }
			/>
		</>
	);
};

export default ConnectPanel;
