/**
 * Setup for an AI app that signs in with OAuth: a one-click button where the app takes one, numbered
 * steps with the URL, and the troubleshooting tools folded under "Connection failing?".
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { describeError } from './api';
import { guidance, runDiscovery } from './discoveryTest';
import { hostMessage, isPrivateHost } from './hostCheck';
import { buildSignIn, clients, deepLink } from './snippets';

const CHATGPT_PLUGINS = 'https://chatgpt.com/plugins';
const CLAUDE_CONNECTORS = 'https://claude.ai/new#customize/connectors';

/**
 * The one-click button's label per app.
 *
 * @return {Object<string, string>} Labels by client key.
 */
const buttonLabels = () => ( {
	'claude-web': __( 'Connect to Claude (1-click)', 'shaped-kit' ),
	cursor: __( 'Add to Cursor (1-click)', 'shaped-kit' ),
	copilot: __( 'Install in VS Code (1-click)', 'shaped-kit' ),
} );

/**
 * Numbered steps per app; `url` marks the step that shows the URLs to copy, `command` the one with the command.
 *
 * @param {string} client Client key.
 * @param {string} name   Suggested server name: the product's, as the one-click links use (snippets.js deepLink).
 * @return {Array<{text: string, url?: boolean, command?: boolean}>} Steps, empty for an app the button adds by itself.
 */
const stepsFor = ( client, name ) => {
	const approve = __(
		'Click Continue (if shown), then Add. This site’s approval page opens: click Approve. No password needed.',
		'shaped-kit'
	);
	const paste = __(
		'Paste the MCP endpoint URL (below) as the server URL',
		'shaped-kit'
	);

	if ( 'claude-web' === client ) {
		return [
			{ text: __( 'Go to Customize > Connectors', 'shaped-kit' ) },
			{
				text: __(
					'Click + Add, then Add custom connector',
					'shaped-kit'
				),
			},
			{ text: paste, url: true },
			{ text: approve },
		];
	}

	if ( 'claude-desktop' === client ) {
		return [
			{
				text: __(
					'In Claude Desktop, go to Customize > Connectors',
					'shaped-kit'
				),
			},
			{
				text: __(
					'Click + Add, then Add custom connector',
					'shaped-kit'
				),
			},
			{ text: paste, url: true },
			{ text: approve },
		];
	}

	if ( 'chatgpt' === client ) {
		return [
			{ text: __( 'Click Connect to ChatGPT above', 'shaped-kit' ) },
			{
				text: __(
					'On the Plugins page, click Add (top right), then Add custom MCP server',
					'shaped-kit'
				),
			},
			{
				text: sprintf(
					/* translators: %s: suggested server name, the product's name. */
					__(
						'Enter a name (e.g. "%s") and paste the MCP endpoint URL (below) as the Server URL',
						'shaped-kit'
					),
					name
				),
				url: true,
			},
			{
				text: __( 'Leave Authentication set to OAuth', 'shaped-kit' ),
			},
			{
				text: __(
					'Tick "I understand and want to continue", then click Create as a plugin',
					'shaped-kit'
				),
			},
			{
				text: __(
					'This site’s approval page opens: click Approve, and you are returned to ChatGPT. No password needed.',
					'shaped-kit'
				),
			},
			{
				text: __(
					'If the tools are not listed yet, open the plugin from the Plugins page and click Refresh',
					'shaped-kit'
				),
			},
		];
	}

	if ( 'claude-code' === client ) {
		return [
			{
				text: __(
					'Run the command below in a terminal. It adds the server with no password.',
					'shaped-kit'
				),
				command: true,
			},
			{
				text: __(
					'In Claude Code, run /mcp, select the server, and choose Authenticate',
					'shaped-kit'
				),
			},
			{
				text: __(
					'Approve the sign-in on this site’s page in your browser. No password needed.',
					'shaped-kit'
				),
			},
		];
	}

	return [];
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
 * Copy text to the clipboard; true when it worked.
 *
 * @param {string} text Text.
 * @return {Promise<boolean>} Whether the copy worked.
 */
const copyText = async ( text ) => {
	try {
		await window.navigator.clipboard.writeText( text );
		return true;
	} catch ( failure ) {
		return false;
	}
};

/**
 * Setup for a client that signs in with OAuth.
 *
 * The URL is only the server's canonical one (OAuth settings route): a token is bound to that exact address,
 * so the product's own URL, which can differ (site vs home address, plain permalinks), is never offered.
 *
 * @param {Object}   props                 Props.
 * @param {string}   props.client          Client key.
 * @param {Object[]} props.products        Products in scope.
 * @param {Object}   [props.oauth]         OAuth settings from the server, null while loading.
 * @param {string}   [props.loadError]     Why the settings could not be read.
 * @param {Function} props.onCheckAgain    Reads the settings again; returns a promise.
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
	const [ copied, setCopied ] = useState( '' );
	const [ testing, setTesting ] = useState( false );
	const [ outcome, setOutcome ] = useState( null );
	const [ testError, setTestError ] = useState( '' );
	const [ checking, setChecking ] = useState( false );
	const [ helpOpen, setHelpOpen ] = useState( false );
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
	const state = {
		enabled: true === oauth?.enabled,
		openRegistration: true === oauth?.open_registration,
	};
	const links = unreachable
		? []
		: canonical
				.map( ( product ) => ( {
					product,
					href: deepLink( client, product, state ),
				} ) )
				.filter( ( item ) => item.href );
	const steps = stepsFor(
		client,
		canonical[ 0 ]?.name || canonical[ 0 ]?.slug || 'Shaped Kit'
	);
	const command =
		'claude-code' === client
			? buildSignIn( client, {
					products: canonical,
					openRegistration: state.openRegistration,
			  } )
			: '';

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

	// A failure the server saw opens the troubleshooting by itself; nothing else does.
	useEffect( () => {
		if ( stop ) {
			setHelpOpen( true );
		}
	}, [ stop ] );

	const copy = async ( key, text ) => {
		if ( await copyText( text ) ) {
			setCopied( key );
			setTimeout( () => setCopied( '' ), 2000 );
		}
	};

	const checkAgain = () => {
		setChecking( true );
		onCheckAgain().finally( () => setChecking( false ) );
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

	const many = canonical.length > 1;

	const urlRows = (
		<div className="shaped-kit-hosted-urls">
			{ canonical.map( ( product ) => (
				<div key={ product.slug } className="shaped-kit-snippet">
					{ many && <strong>{ product.name }</strong> }
					<pre>
						<code>{ product.endpoint_url }</code>
					</pre>
					<button
						type="button"
						className="button"
						onClick={ () =>
							copy( product.slug, product.endpoint_url )
						}
					>
						{ copied === product.slug
							? __( 'Copied', 'shaped-kit' )
							: __( 'Copy URL', 'shaped-kit' ) }
					</button>
				</div>
			) ) }
		</div>
	);

	const commandBlock = command && (
		<div className="shaped-kit-snippet">
			<pre>
				<code>{ command }</code>
			</pre>
			<button
				type="button"
				className="button"
				onClick={ () => copy( 'command', command ) }
			>
				{ 'command' === copied
					? __( 'Copied', 'shaped-kit' )
					: __( 'Copy', 'shaped-kit' ) }
			</button>
		</div>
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
							'Sign-in is off on this site. Turn it on before you connect.',
							'shaped-kit'
						) }
					</span>
					{ onNavigateTab && (
						<button
							type="button"
							className="button"
							onClick={ () => onNavigateTab( 'oauth' ) }
						>
							{ __( 'Open sign-in settings', 'shaped-kit' ) }
						</button>
					) }
				</div>
			) }

			{ links.length > 0 && (
				<div className="shaped-kit-one-click">
					{ links.map( ( { product, href } ) => {
						// A custom-scheme link opens the desktop app; only a web link needs a new tab.
						const web = /^https:/.test( href );
						return (
							<a
								key={ product.slug }
								href={ href }
								className="button button-primary"
								target={ web ? '_blank' : undefined }
								rel={ web ? 'noopener noreferrer' : undefined }
							>
								{ many
									? sprintf(
											/* translators: 1: button label, 2: product name. */
											__( '%1$s: %2$s', 'shaped-kit' ),
											buttonLabels()[ client ],
											product.name
									  )
									: buttonLabels()[ client ] }
							</a>
						);
					} ) }
					<p className="shaped-kit-card-note">
						{ __(
							'Opens the app with this site filled in. Confirm to add it, then approve the sign-in on this site. No password needed.',
							'shaped-kit'
						) }
					</p>
				</div>
			) }

			{ 'chatgpt' === client && ! unreachable && (
				<div className="shaped-kit-one-click">
					<a
						href={ CHATGPT_PLUGINS }
						className="button button-primary"
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Connect to ChatGPT', 'shaped-kit' ) }
					</a>
					<p className="shaped-kit-card-note">
						{ __(
							'Opens ChatGPT’s Plugins page. ChatGPT does not accept a filled-in server, so add it with the steps below.',
							'shaped-kit'
						) }
					</p>
					{ canonical.length > 1 && (
						<p className="shaped-kit-card-note">
							{ __(
								'Each product has its own MCP endpoint. Repeat the steps once per product and name each entry after its product.',
								'shaped-kit'
							) }
						</p>
					) }
				</div>
			) }

			{ steps.length > 0 && (
				<ol className="shaped-kit-connect-steps">
					{ steps.map( ( step, index ) => (
						<li key={ step.text }>
							<span>{ step.text }</span>
							{ step.url && urlRows }
							{ step.command && commandBlock }
							{ 'claude-web' === client &&
								index === steps.length - 1 &&
								! unreachable && (
									<a
										href={ CLAUDE_CONNECTORS }
										className="button"
										target="_blank"
										rel="noopener noreferrer"
									>
										{ __( 'Open Settings', 'shaped-kit' ) }
									</a>
								) }
						</li>
					) ) }
				</ol>
			) }

			<button
				type="button"
				className="button-link shaped-kit-mode-switch"
				aria-expanded={ helpOpen }
				onClick={ () => setHelpOpen( ! helpOpen ) }
			>
				{ __( 'Connection failing?', 'shaped-kit' ) }
			</button>

			{ helpOpen && (
				<div className="shaped-kit-connect-help">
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
								<ul
									className="shaped-kit-results"
									role="status"
								>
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
										{ __(
											'Message for your host',
											'shaped-kit'
										) }
									</strong>
									<pre>
										<code>{ message }</code>
									</pre>
									<div className="shaped-kit-snippet-actions">
										<button
											type="button"
											className="button"
											onClick={ () =>
												copy( 'message', message )
											}
										>
											{ 'message' === copied
												? __( 'Copied', 'shaped-kit' )
												: __(
														'Copy message',
														'shaped-kit'
												  ) }
										</button>
									</div>
								</div>
							) }
						</div>
					) }

					<div className="shaped-kit-snippet-actions">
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
					</div>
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
									<ul
										className="shaped-kit-results"
										role="status"
									>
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

					<ul className="shaped-kit-connect-help-notes">
						{ client === 'claude-web' && (
							<li>
								{ __(
									'Claude connects from the address range 160.79.104.0/21 with the user agents “python-httpx” (sign-in) and “Claude-User” (tools). A firewall, security plugin or CDN must allow both for /wp-json/.',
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
						<li>{ guidance.ai_bot_limitation }</li>
					</ul>

					{ client === 'claude-web' && onPickClient && (
						<div
							className="shaped-kit-notice shaped-kit-hosted-notice"
							role="note"
						>
							<span>
								<strong>
									{ __(
										'Claude can’t connect?',
										'shaped-kit'
									) }
								</strong>{ ' ' }
								{ __(
									'Claude Desktop connects from your own computer with an Application Password, so a host that blocks Claude’s servers does not stop it.',
									'shaped-kit'
								) }
							</span>
							<button
								type="button"
								className="button"
								onClick={ () =>
									onPickClient( 'claude-desktop' )
								}
							>
								{ __( 'Set up Claude Desktop', 'shaped-kit' ) }
							</button>
						</div>
					) }
				</div>
			) }
		</div>
	);
};
