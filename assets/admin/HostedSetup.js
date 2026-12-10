/**
 * Setup for an AI app that signs in with OAuth, with the sign-in trace and the host message.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { describeError } from './api';
import { guidance, runDiscovery } from './discoveryTest';
import { FirstCallCheck } from './FirstCallCheck';
import { hostMessage, isPrivateHost } from './hostCheck';
import { buildSignIn, clients } from './snippets';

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
