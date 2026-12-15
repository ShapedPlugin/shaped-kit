/**
 * The text an owner pastes into an AI client to connect it: one builder per client.
 *
 * Pure functions, so every client's format is tested on its own. The shapes follow what each client
 * documents for adding an MCP server.
 *
 * Nothing here stores or sends the password: it goes into the text the owner copies, and nowhere else.
 */
import { __ } from '@wordpress/i18n';

/**
 * The clients the panel offers, in tab order, with the line shown above each snippet.
 *
 * `kind` is how a client connects first, as probed on a live site:
 * - `signin`: paste the URL into the app and approve on this site. The app's own servers do the
 *   sign-in, so the site must be reachable from the internet.
 * - `command`: paste a command into a terminal on this computer, then approve in the browser.
 * - `config`: paste a configuration file entry.
 *
 * `signIn` says when the client can sign in, as seen in a live run: `yes`, or `open-registration` for a
 * client that registers itself and so needs open registration switched on. A client without it connects
 * with an Application Password only.
 *
 * `signInNote` is set on a client that signs in but also keeps a password setup (its `note`) as a
 * fallback.
 *
 * @return {Array<{key: string, kind: string, signIn?: string, label: string, note: string, signInNote?: string, tip?: string}>} The clients.
 */
export const clients = () => [
	{
		key: 'claude-code',
		kind: 'command',
		signIn: 'yes',
		label: __( 'Claude Code', 'shaped-kit' ),
		note: __(
			'Paste into your terminal, then run `claude` and the tools appear under MCP servers.',
			'shaped-kit'
		),
		signInNote: __(
			'Paste into your terminal, run `claude`, type `/mcp`, choose the server and pick Authenticate. Your browser opens this site’s approval page; no password is needed.',
			'shaped-kit'
		),
		tip: __(
			'Updating an existing server? Claude Code ignores `claude mcp add` if the server name already exists. Run `claude mcp remove <slug>` first before adding it with a new password.',
			'shaped-kit'
		),
	},
	{
		key: 'claude-web',
		kind: 'signin',
		signIn: 'yes',
		label: __( 'Claude (web and mobile)', 'shaped-kit' ),
		note: __(
			'In Claude, open Customize → Connectors → Add custom connector, paste the URL below, and complete the sign-in approval. This connection uses OAuth; do not add an Application Password header.',
			'shaped-kit'
		),
	},
	{
		key: 'chatgpt',
		kind: 'signin',
		signIn: 'yes',
		label: __( 'ChatGPT', 'shaped-kit' ),
		note: __(
			'In ChatGPT developer mode, add a custom MCP server, paste the URL below, and complete the OAuth sign-in approval. This connection uses OAuth; do not add an Application Password header.',
			'shaped-kit'
		),
	},
	{
		key: 'codex',
		kind: 'config',
		label: __( 'Codex', 'shaped-kit' ),
		note: __(
			'Open Settings → Connect to a custom MCP, choose the Streamable HTTP tab, and fill in these fields.',
			'shaped-kit'
		),
	},
	{
		key: 'copilot',
		kind: 'config',
		signIn: 'yes',
		label: __( 'GitHub Copilot', 'shaped-kit' ),
		note: __(
			'Paste this JSON into your VS Code MCP configuration (.vscode/mcp.json or User settings).',
			'shaped-kit'
		),
		signInNote: __(
			'Paste this JSON into your VS Code MCP configuration (.vscode/mcp.json or User settings), start the server, and approve the sign-in in your browser. No password is needed.',
			'shaped-kit'
		),
		tip: __(
			'Restart required: Reload the VS Code window after saving settings.',
			'shaped-kit'
		),
	},
	{
		key: 'cursor',
		kind: 'config',
		signIn: 'open-registration',
		label: __( 'Cursor', 'shaped-kit' ),
		note: __(
			'Paste this JSON into Cursor → Settings → MCP, then restart Cursor.',
			'shaped-kit'
		),
		signInNote: __(
			'Paste this JSON into Cursor → Settings → MCP, click Connect next to the server, and approve the sign-in in your browser. No password is needed.',
			'shaped-kit'
		),
		tip: __(
			'Restart required: After pasting into Cursor settings, reload the Cursor window or restart Cursor.',
			'shaped-kit'
		),
	},
	{
		key: 'claude-desktop',
		kind: 'signin',
		signIn: 'yes',
		label: __( 'Claude Desktop', 'shaped-kit' ),
		note: __(
			'Add these entries inside the "mcpServers" object of claude_desktop_config.json. If connecting to a local HTTPS dev site with a self-signed certificate, add NODE_TLS_REJECT_UNAUTHORIZED: 0 (note: disables certificate checks). If the file already has one, merge them into it rather than pasting a second object, and check there is no comma after the last entry. Then restart Claude Desktop. If it cannot find npx, replace "npx" with its full path (run `which npx`).',
			'shaped-kit'
		),
		signInNote: __(
			'In Claude Desktop, open Customize → Connectors → Add custom connector, paste the URL below, and complete the sign-in approval. No password or configuration file is needed.',
			'shaped-kit'
		),
		tip: __(
			'Restart required: Claude Desktop reads configuration only on startup. After saving the file, quit Claude Desktop completely (Quit ⌘Q / Alt+F4) and reopen it.',
			'shaped-kit'
		),
	},
	{
		key: 'gemini-cli',
		kind: 'config',
		label: __( 'Gemini CLI', 'shaped-kit' ),
		note: __(
			'Paste this JSON into your Gemini CLI settings file (~/.gemini/settings.json).',
			'shaped-kit'
		),
		tip: __(
			'Restart required: Reload your terminal or restart Gemini CLI after saving settings.',
			'shaped-kit'
		),
	},
	{
		key: 'n8n',
		kind: 'config',
		label: __( 'n8n', 'shaped-kit' ),
		note: __(
			'Add an MCP Client Tool node to your AI Agent (or an MCP Client node as a workflow step) and fill in these fields. For the credential, create a Header Auth credential with the Name and Value below.',
			'shaped-kit'
		),
		tip: __(
			'Workflows run with nobody watching: use a separate WordPress user with its own application password, and keep the Destructive toolset off. Choose HTTP Streamable; Server Sent Events does not connect.',
			'shaped-kit'
		),
	},
	{
		key: 'generic',
		kind: 'config',
		label: __( 'Other', 'shaped-kit' ),
		note: __(
			'Use the address and the Basic header with any HTTP MCP client. The curl line is a quick test.',
			'shaped-kit'
		),
	},
];

const PLACEHOLDER_USER = '<your-username>';
const PLACEHOLDER_PASSWORD = '<your-application-password>';

/**
 * Base64 of text that may hold any character (`btoa` alone throws on a name such as "José").
 *
 * @param {string} text Text to encode.
 * @return {string} Base64.
 */
const toBase64 = ( text ) =>
	window.btoa(
		encodeURIComponent( text ).replace( /%([0-9A-F]{2})/g, ( match, hex ) =>
			String.fromCharCode( parseInt( hex, 16 ) )
		)
	);

/**
 * A value made safe inside single quotes in a shell command.
 *
 * @param {string} value Any text.
 * @return {string} The text with every single quote closed, escaped and reopened.
 */
export const shellQuote = ( value ) => String( value ).replace( /'/g, "'\\''" );

/**
 * The credentials as the snippets use them. WordPress ignores the spaces in an application password
 * (the profile page shows it in groups of four), so they are dropped. A missing value stays a
 * placeholder, and the encoded header is only built when both are real.
 *
 * @param {string} username Username.
 * @param {string} password Application password.
 * @return {{user: string, password: string, header: string, ready: boolean}} The credentials.
 */
export const credentials = ( username, password ) => {
	const user = String( username || '' ).trim();
	const secret = String( password || '' ).replace( /\s+/g, '' );
	const ready = user !== '' && secret !== '';

	return {
		user: user || PLACEHOLDER_USER,
		password: secret || PLACEHOLDER_PASSWORD,
		header: ready
			? toBase64( `${ user }:${ secret }` )
			: '<base64(your-username:your-application-password)>',
		ready,
	};
};

const entries = ( products ) =>
	( Array.isArray( products ) ? products : [] ).filter(
		( product ) => product?.slug && product?.endpoint_url
	);

const byKey = ( list, build ) =>
	Object.fromEntries(
		list.map( ( product ) => [ product.slug, build( product ) ] )
	);

const json = ( value ) => JSON.stringify( value, null, 2 );

const signInSteps = ( list ) =>
	list
		.map( ( product ) =>
			[
				`URL: ${ product.endpoint_url }`,
				__(
					'Sign-in: the client opens this site’s sign-in and approval page.',
					'shaped-kit'
				),
			].join( '\n' )
		)
		.join( '\n\n' );

/**
 * Build the sign-in text for one client: never a username, password or header.
 *
 * A token is bound to the exact endpoint URL built from the site's home address, so the products must
 * carry that canonical URL as `endpoint_url` (the panel reads it from the sign-in settings).
 *
 * @param {string}  client                   A key from `clients()`.
 * @param {Object}  options                  What to build from.
 * @param {Array}   options.products         Products with `slug` and the canonical `endpoint_url`.
 * @param {boolean} options.openRegistration Whether open registration is switched on.
 * @return {string} The text, or an empty string for a client that cannot sign in here.
 */
export const buildSignIn = (
	client,
	{ products, openRegistration = false }
) => {
	const list = entries( products );
	const item = clients().find( ( entry ) => entry.key === client );
	const allowed =
		'yes' === item?.signIn ||
		( 'open-registration' === item?.signIn && true === openRegistration );

	if ( ! allowed || ! list.length ) {
		return '';
	}

	// The entries a live run installed: no header, so the app signs in by itself.
	if ( 'copilot' === client ) {
		return json( {
			servers: byKey( list, ( product ) => ( {
				type: 'http',
				url: product.endpoint_url,
			} ) ),
		} );
	}

	if ( 'cursor' === client ) {
		return json( {
			mcpServers: byKey( list, ( product ) => ( {
				url: product.endpoint_url,
			} ) ),
		} );
	}

	if ( 'signin' === item.kind ) {
		return signInSteps( list );
	}

	if ( 'command' === item.kind ) {
		// User scope, so the server works from any folder, not only the one the command ran in.
		return list
			.map(
				( product ) =>
					`claude mcp add --scope user --transport http '${ shellQuote(
						product.slug
					) }' '${ shellQuote( product.endpoint_url ) }'`
			)
			.join( '\n\n' );
	}

	return '';
};

/**
 * A link that opens the client with this product's server filled in, for the clients whose link was
 * proven in a live run (one_click_connect_plan §7): Claude.ai, Cursor and VS Code.
 *
 * The link holds only the name and the canonical URL, never a credential: the client signs in itself.
 * It follows the same rule as the sign-in setup (ClientPicker `signInReady()`), so a link never installs
 * a server that cannot sign in.
 *
 * @param {string}  client                   A key from `clients()`.
 * @param {Object}  product                  Product with `name`, `slug` and the canonical `endpoint_url`.
 * @param {Object}  options                  Sign-in state.
 * @param {boolean} options.enabled          Whether OAuth is on.
 * @param {boolean} options.openRegistration Whether open registration is on.
 * @return {string|null} The link, or null when this client has none here.
 */
export const deepLink = ( client, product, { enabled, openRegistration } ) => {
	const item = clients().find( ( entry ) => entry.key === client );
	const allowed =
		true === enabled &&
		( 'yes' === item?.signIn ||
			( 'open-registration' === item?.signIn &&
				true === openRegistration ) );
	const url = product?.endpoint_url || '';

	if ( ! allowed || ! /^https?:\/\//i.test( url ) ) {
		return null;
	}

	const name = product.name || product.slug;
	const encode = encodeURIComponent;

	if ( 'claude-web' === client ) {
		return `https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=${ encode(
			name
		) }&connectorUrl=${ encode( url ) }`;
	}

	if ( 'cursor' === client ) {
		return `cursor://anysphere.cursor-deeplink/mcp/install?name=${ encode(
			name
		) }&config=${ encode( toBase64( JSON.stringify( { url } ) ) ) }`;
	}

	if ( 'copilot' === client ) {
		const install = `vscode:mcp/install?${ encode(
			JSON.stringify( { name, type: 'http', url } )
		) }`;
		return `https://insiders.vscode.dev/redirect?url=${ encode(
			install
		) }`;
	}

	return null;
};

/**
 * Build the text for one client.
 *
 * @param {string}  client                  A key from `clients()`.
 * @param {Object}  options                 What to build from.
 * @param {Array}   options.products        Products with `slug` and `endpoint_url`. One with no endpoint is left out.
 * @param {string}  options.username        Username.
 * @param {string}  options.password        Application password.
 * @param {boolean} options.localDev        Whether the site has a self-signed certificate: the desktop config switches TLS checks off, the Claude Code command says how.
 * @return {string} The snippet, or an empty string when there is nothing to connect.
 */
export const buildSnippet = (
	client,
	{ products, username, password, localDev = false }
) => {
	const list = entries( products );

	if ( ! list.length ) {
		return '';
	}

	const {
		user,
		password: secret,
		header,
		ready,
	} = credentials( username, password );
	const basic = `Basic ${ header }`;
	// In a form-field list the placeholder reads like a real value and was pasted as one (PRD E417).
	const fieldValue = ready
		? basic
		: __( '(create an application password above first)', 'shaped-kit' );

	switch ( client ) {
		case 'claude-web':
		case 'chatgpt':
			return signInSteps( list );

		case 'claude-code':
			// Straight to the endpoint over HTTP with the header, as the sign-in command does: no bridge
			// package, no Node. The TLS check belongs to the `claude` process itself, so a local site with a
			// self-signed certificate gets a note on how to start it, not a flag on the server.
			return list
				.map( ( product ) => {
					const tlsNote =
						localDev && /^https:/i.test( product.endpoint_url )
							? '# Local site with a self-signed certificate: start Claude Code as NODE_TLS_REJECT_UNAUTHORIZED=0 claude (this disables TLS certificate checks for that session).\n'
							: '';

					return `${ tlsNote }claude mcp add --scope user --transport http '${ shellQuote(
						product.slug
					) }' '${ shellQuote(
						product.endpoint_url
					) }' \\\n  --header 'Authorization: ${ shellQuote(
						basic
					) }'`;
				} )
				.join( '\n\n' );

		case 'codex':
			return list
				.map( ( product ) =>
					[
						`Name:         ${ product.slug }`,
						'Transport:    Streamable HTTP',
						`URL:          ${ product.endpoint_url }`,
						'Header key:   Authorization',
						`Header value: ${ fieldValue }`,
					].join( '\n' )
				)
				.join( '\n\n' );

		case 'copilot':
			return json( {
				servers: byKey( list, ( product ) => ( {
					type: 'http',
					url: product.endpoint_url,
					headers: { Authorization: basic },
				} ) ),
			} );

		case 'cursor':
			return json( {
				mcpServers: byKey( list, ( product ) => ( {
					url: product.endpoint_url,
					type: 'http',
					headers: { Authorization: basic },
				} ) ),
			} );

		case 'claude-desktop':
		case 'gemini-cli':
			return json( {
				mcpServers: byKey( list, ( product ) => ( {
					command: 'npx',
					args: [ '-y', '@automattic/mcp-wordpress-remote@latest' ],
					env: {
						WP_API_URL: product.endpoint_url,
						WP_API_USERNAME: user,
						WP_API_PASSWORD: secret,
						OAUTH_ENABLED: 'false',
						...( localDev && /^https:/i.test( product.endpoint_url )
							? { NODE_TLS_REJECT_UNAUTHORIZED: '0' }
							: {} ),
					},
				} ) ),
			} );

		case 'n8n':
			// Field names as the node and credential forms label them (probe: PRD E415).
			return list
				.map( ( product ) =>
					[
						`# ${ product.name || product.slug }`,
						'Server Transport: HTTP Streamable',
						`Endpoint:         ${ product.endpoint_url }`,
						'Authentication:   Header Auth',
						'Name:             Authorization',
						`Value:            ${ fieldValue }`,
					].join( '\n' )
				)
				.join( '\n\n' );

		case 'generic':
			return list
				.map( ( product ) =>
					[
						`# ${ product.name || product.slug }`,
						`URL:  ${ product.endpoint_url }`,
						`Auth: Authorization: ${ basic }`,
						'',
						'# Quick test',
						`curl -s -u '${ shellQuote( user ) }:${ shellQuote(
							secret
						) }' \\`,
						`  -X POST ${ product.endpoint_url } \\`,
						"  -H 'Content-Type: application/json' \\",
						`  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'`,
					].join( '\n' )
				)
				.join( '\n\n' );

		default:
			return '';
	}
};

/**
 * The download name for a client whose setup is a JSON configuration file, and the file it belongs in.
 *
 * The download is named after the Kit, never after the client's own file: the snippet holds only these
 * servers, so saving it over a real configuration would delete the user's other servers and settings.
 *
 * @param {string} client A client key from `clients()`.
 * @return {{download: string, target: string}|null} Null when the client is set up by command or UI.
 */
export const clientConfigFile = ( client ) => {
	const targets = {
		'claude-desktop': 'claude_desktop_config.json',
		cursor: '~/.cursor/mcp.json',
		copilot: '.vscode/mcp.json',
		'gemini-cli': '~/.gemini/settings.json',
	};

	return targets[ client ]
		? { download: `shaped-kit-${ client }-mcp.json`, target: targets[ client ] }
		: null;
};
