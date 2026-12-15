/**
 * Tests for the connect snippets.
 *
 * Risks covered: a snippet that does not authenticate (a wrong header, a name that breaks the encoding,
 * spaces left in the password), a shell line broken or made to run something by a quote in a value, the
 * TLS check switched off when nobody asked, and a snippet written for a product that has no endpoint.
 * Sign-in text: a password or header leaking into it, a hostile slug or URL breaking out of the
 * command, and a client offered sign-in that it has not been proven to complete.
 */
import {
	buildSignIn,
	buildSnippet,
	clientConfigFile,
	clients,
	credentials,
	deepLink,
} from './snippets';

const weather = {
	slug: 'location-weather',
	name: 'Location Weather',
	endpoint_url: 'https://site.test/wp-json/location-weather/mcp',
};
const testimonials = {
	slug: 'real-testimonials',
	name: 'Real Testimonials',
	endpoint_url: 'https://site.test/wp-json/real-testimonials/mcp',
};

const login = { username: 'admin', password: 'abcd efgh ijkl mnop qrst uvwx' };
// base64 of "admin:abcdefghijklmnopqrstuvwx"
const expected = 'YWRtaW46YWJjZGVmZ2hpamtsbW5vcHFyc3R1dnd4';

describe( 'credentials', () => {
	test( 'the header is base64 of user:password with the password spaces removed', () => {
		const result = credentials( 'admin', 'abcd efgh ijkl mnop qrst uvwx' );

		expect( result.header ).toBe( expected );
		expect( result.password ).toBe( 'abcdefghijklmnopqrstuvwx' );
		expect( result.ready ).toBe( true );
	} );

	test( 'a name with accents or other scripts is encoded as UTF-8, not rejected', () => {
		const result = credentials( 'José', 'abcdefgh' );

		expect( result.ready ).toBe( true );
		expect( window.atob( result.header ) ).toBe( 'JosÃ©:abcdefgh' );
	} );

	test.each( [
		[ '', 'abcd' ],
		[ 'admin', '' ],
		[ '  ', 'abcd' ],
		[ 'admin', '   ' ],
		[ undefined, undefined ],
	] )(
		'user %j and password %j is not ready and shows placeholders',
		( user, password ) => {
			const result = credentials( user, password );

			expect( result.ready ).toBe( false );
			expect( result.header ).toMatch( /^<base64\(/ );
		}
	);
} );

describe( 'buildSnippet', () => {
	const options = ( overrides = {} ) => ( {
		products: [ weather ],
		...login,
		...overrides,
	} );

	test( 'Claude Code is one claude mcp add command straight to the endpoint, with the Basic header', () => {
		const text = buildSnippet( 'claude-code', options() );

		expect( text ).toBe(
			`claude mcp add --scope user --transport http 'location-weather' '${
				weather.endpoint_url
			}' \\\n  --header 'Authorization: Basic ${ window.btoa(
				'admin:abcdefghijklmnopqrstuvwx'
			) }'`
		);
		expect( text ).not.toContain( 'npx' );
		expect( text ).not.toContain( 'WP_API_PASSWORD' );
	} );

	test( 'hosted Claude and ChatGPT snippets carry only the URL they are given, no credentials', () => {
		// The drawer passes the server's canonical URL as endpoint_url (HostedSetup).
		const hosted = options( { products: [ weather ] } );

		[ 'claude-web', 'chatgpt' ].forEach( ( client ) => {
			const text = buildSnippet( client, hosted );

			expect( text ).toContain( `URL: ${ weather.endpoint_url }` );
			expect( text ).toContain( 'sign-in and approval page' );
			expect( text ).not.toContain( 'Authorization' );
			expect( text ).not.toContain( expected );
		} );
	} );

	test( 'password clients keep the product URL even when a canonical one is present', () => {
		const product = {
			...weather,
			canonical_url: 'https://home.test/wp-json/location-weather/mcp',
		};
		const text = buildSnippet(
			'codex',
			options( { products: [ product ] } )
		);

		expect( text ).toContain( `URL:          ${ weather.endpoint_url }` );
		expect( text ).not.toContain( product.canonical_url );
	} );

	test( 'Codex lists the fields to fill in', () => {
		const text = buildSnippet( 'codex', options() );

		expect( text ).toContain( 'Name:         location-weather' );
		expect( text ).toContain( 'Transport:    Streamable HTTP' );
		expect( text ).toContain( `URL:          ${ weather.endpoint_url }` );
		expect( text ).toContain( `Header value: Basic ${ expected }` );
	} );

	test( 'n8n lists the node fields: HTTP Streamable, the endpoint and the Basic header as a Header Auth credential', () => {
		const text = buildSnippet( 'n8n', options() );

		expect( text ).toBe(
			[
				'# Location Weather',
				'Server Transport: HTTP Streamable',
				`Endpoint:         ${ weather.endpoint_url }`,
				'Authentication:   Header Auth',
				'Name:             Authorization',
				`Value:            Basic ${ expected }`,
			].join( '\n' )
		);
		// Server Sent Events failed in the probe (PRD E415).
		expect( text ).not.toMatch( /SSE|Server Sent Events/ );
	} );

	test.each( [
		[ 'n8n', /^Value: +(.*)$/m ],
		[ 'codex', /^Header value: +(.*)$/m ],
	] )(
		'%s shows an instruction, not a pasteable placeholder, until a password exists',
		( client, line ) => {
			const empty = buildSnippet(
				client,
				options( { password: '' } )
			).match( line )[ 1 ];
			const real = buildSnippet( client, options() ).match( line )[ 1 ];

			expect( empty ).toBe(
				'(create an application password above first)'
			);
			expect( empty ).not.toMatch( /Basic|<base64/ );
			expect( real ).toBe( `Basic ${ expected }` );
		}
	);

	test( 'Copilot and Cursor are JSON keyed by product, each with the endpoint and the header', () => {
		const copilot = JSON.parse( buildSnippet( 'copilot', options() ) );
		const cursor = JSON.parse( buildSnippet( 'cursor', options() ) );

		expect( copilot.servers[ 'location-weather' ] ).toEqual( {
			type: 'http',
			url: weather.endpoint_url,
			headers: { Authorization: `Basic ${ expected }` },
		} );
		expect( cursor.mcpServers[ 'location-weather' ] ).toEqual( {
			url: weather.endpoint_url,
			type: 'http',
			headers: { Authorization: `Basic ${ expected }` },
		} );
	} );

	test( 'Claude Desktop runs the remote proxy with the credentials in its environment', () => {
		const server = JSON.parse( buildSnippet( 'claude-desktop', options() ) )
			.mcpServers[ 'location-weather' ];

		expect( server.command ).toBe( 'npx' );
		expect( server.args ).toEqual( [
			'-y',
			'@automattic/mcp-wordpress-remote@latest',
		] );
		expect( server.env ).toEqual( {
			WP_API_URL: weather.endpoint_url,
			WP_API_USERNAME: 'admin',
			WP_API_PASSWORD: 'abcdefghijklmnopqrstuvwx',
			OAUTH_ENABLED: 'false',
		} );
	} );

	test( 'Gemini CLI runs the remote proxy with the credentials in its environment', () => {
		const server = JSON.parse( buildSnippet( 'gemini-cli', options() ) )
			.mcpServers[ 'location-weather' ];

		expect( server.command ).toBe( 'npx' );
		expect( server.args ).toEqual( [
			'-y',
			'@automattic/mcp-wordpress-remote@latest',
		] );
		expect( server.env ).toEqual( {
			WP_API_URL: weather.endpoint_url,
			WP_API_USERNAME: 'admin',
			WP_API_PASSWORD: 'abcdefghijklmnopqrstuvwx',
			OAUTH_ENABLED: 'false',
		} );
	} );

	test( 'TLS checks are switched off only when the owner asked for a local site', () => {
		const off = JSON.parse(
			buildSnippet( 'claude-desktop', options( { localDev: true } ) )
		).mcpServers[ 'location-weather' ].env;
		const normal = JSON.parse( buildSnippet( 'claude-desktop', options() ) )
			.mcpServers[ 'location-weather' ].env;

		expect( off.NODE_TLS_REJECT_UNAUTHORIZED ).toBe( '0' );
		expect( normal ).not.toHaveProperty( 'NODE_TLS_REJECT_UNAUTHORIZED' );
		expect(
			buildSnippet( 'cursor', options( { localDev: true } ) )
		).not.toContain( 'TLS' );

		const claudeCode = buildSnippet(
			'claude-code',
			options( { localDev: true } )
		);
		expect( claudeCode ).toContain( 'NODE_TLS_REJECT_UNAUTHORIZED=0' );
		expect( claudeCode ).toContain( 'disables TLS certificate checks' );
	} );

	test( 'TLS checks are omitted for plain HTTP endpoints even when localDev is true', () => {
		const httpProduct = {
			slug: 'location-weather',
			name: 'Location Weather',
			endpoint_url: 'http://localhost:10003/wp-json/location-weather/mcp',
		};
		const desktop = JSON.parse(
			buildSnippet(
				'claude-desktop',
				options( { products: [ httpProduct ], localDev: true } )
			)
		).mcpServers[ 'location-weather' ].env;
		expect( desktop ).not.toHaveProperty( 'NODE_TLS_REJECT_UNAUTHORIZED' );

		const claudeCode = buildSnippet(
			'claude-code',
			options( { products: [ httpProduct ], localDev: true } )
		);
		expect( claudeCode ).not.toContain( 'NODE_TLS_REJECT_UNAUTHORIZED' );
		expect( claudeCode ).not.toContain( 'disables TLS certificate checks' );
	} );

	test( 'the generic snippet carries the header and a curl test', () => {
		const text = buildSnippet( 'generic', options() );

		expect( text ).toContain( `Auth: Authorization: Basic ${ expected }` );
		expect( text ).toContain(
			"curl -s -u 'admin:abcdefghijklmnopqrstuvwx'"
		);
		expect( text ).toContain( `-X POST ${ weather.endpoint_url }` );
		expect( text ).toContain( '"method":"tools/list"' );
	} );

	test( 'a quote in a value cannot break out of the curl line', () => {
		const text = buildSnippet(
			'generic',
			options( { username: "o'neil", password: "ab'cd" } )
		);

		expect( text ).toContain( "-u 'o'\\''neil:ab'\\''cd'" );
	} );

	test( 'a quote in a value stays valid JSON for the JSON clients', () => {
		const text = buildSnippet(
			'claude-desktop',
			options( { username: 'a"b', password: 'c\\d' } )
		);

		expect(
			JSON.parse( text ).mcpServers[ 'location-weather' ].env
				.WP_API_USERNAME
		).toBe( 'a"b' );
	} );

	test( 'several products give one entry each in the JSON, and one block each in the text', () => {
		const both = options( { products: [ weather, testimonials ] } );

		expect(
			Object.keys(
				JSON.parse( buildSnippet( 'cursor', both ) ).mcpServers
			)
		).toEqual( [ 'location-weather', 'real-testimonials' ] );
		expect(
			buildSnippet( 'claude-code', both ).match( /claude mcp add/g )
		).toHaveLength( 2 );
		expect( buildSnippet( 'codex', both ).match( /Name:/g ) ).toHaveLength(
			2
		);
		expect(
			buildSnippet( 'n8n', both ).match( /^Endpoint: /gm )
		).toHaveLength( 2 );
		expect( buildSnippet( 'n8n', both ) ).toContain(
			testimonials.endpoint_url
		);
		expect(
			buildSnippet( 'generic', both ).match( /curl -s/g )
		).toHaveLength( 2 );
	} );

	test( 'a product with no endpoint is left out, and nothing to connect gives an empty snippet', () => {
		const text = buildSnippet(
			'cursor',
			options( {
				products: [
					weather,
					{ slug: 'x', name: 'X', endpoint_url: '' },
				],
			} )
		);

		expect( Object.keys( JSON.parse( text ).mcpServers ) ).toEqual( [
			'location-weather',
		] );
		expect( buildSnippet( 'cursor', options( { products: [] } ) ) ).toBe(
			''
		);
		expect(
			buildSnippet( 'cursor', options( { products: undefined } ) )
		).toBe( '' );
	} );

	test( 'before the credentials are typed, placeholders show and no half-made header does', () => {
		const text = buildSnippet( 'cursor', {
			products: [ weather ],
			username: 'admin',
			password: '',
		} );

		expect( text ).toContain( '<base64(' );
		expect( text ).not.toContain( 'YWRtaW4' );
	} );

	test( 'an unknown client gives nothing', () => {
		expect( buildSnippet( 'nope', options() ) ).toBe( '' );
	} );

	test( 'every client in the tab list has a builder', () => {
		clients().forEach( ( { key } ) => {
			expect( buildSnippet( key, options() ) ).not.toBe( '' );
		} );
	} );

	test( 'clients with known setup traps provide a proactive tip', () => {
		const map = Object.fromEntries(
			clients().map( ( item ) => [ item.key, item ] )
		);

		expect( map[ 'claude-code' ].tip ).toMatch( /claude mcp remove/ );
		expect( map[ 'claude-desktop' ].tip ).toMatch( /Restart required/ );
		expect( map.cursor.tip ).toMatch( /Restart required/ );
		expect( map.copilot.tip ).toMatch( /Restart required/ );
	} );

	test( 'hosted client tabs have distinct labels and setup instructions', () => {
		const map = Object.fromEntries(
			clients().map( ( item ) => [ item.key, item ] )
		);

		expect( map[ 'claude-web' ].label ).toMatch( /Claude/ );
		expect( map[ 'claude-web' ].note ).toMatch( /Connectors/ );
		expect( map.chatgpt.label ).toBe( 'ChatGPT' );
		expect( map.chatgpt.note ).toMatch( /custom MCP server/ );
	} );
} );

describe( 'clientConfigFile', () => {
	test.each( [
		[ 'claude-desktop', 'claude_desktop_config.json' ],
		[ 'cursor', '~/.cursor/mcp.json' ],
		[ 'copilot', '.vscode/mcp.json' ],
		[ 'gemini-cli', '~/.gemini/settings.json' ],
	] )(
		'%s downloads under a Kit name, never its own file %s',
		( client, target ) => {
			const file = clientConfigFile( client );

			expect( file.target ).toBe( target );
			expect( file.download ).toBe( `shaped-kit-${ client }-mcp.json` );
			expect( file.download ).not.toBe( target.split( '/' ).pop() );
		}
	);

	test.each( [ 'claude-code', 'codex', 'n8n', 'generic', 'unknown' ] )(
		'%s has no file to download',
		( client ) => {
			expect( clientConfigFile( client ) ).toBeNull();
		}
	);
} );

describe( 'buildSignIn', () => {
	const KINDS = [ 'signin', 'command', 'config' ];
	const keys = ( filter ) =>
		clients()
			.filter( filter )
			.map( ( item ) => item.key )
			.sort();
	const signsIn = keys( ( item ) => item.signIn );
	const open = { openRegistration: true };

	test( 'every client has a known kind, and only clients seen signing in live can sign in', () => {
		clients().forEach( ( { kind } ) => expect( KINDS ).toContain( kind ) );
		expect( keys( ( item ) => item.kind === 'signin' ) ).toEqual( [
			'chatgpt',
			'claude-desktop',
			'claude-web',
		] );
		expect( keys( ( item ) => item.kind === 'command' ) ).toEqual( [
			'claude-code',
		] );
		expect( keys( ( item ) => item.signIn === 'yes' ) ).toEqual( [
			'chatgpt',
			'claude-code',
			'claude-desktop',
			'claude-web',
			'copilot',
		] );
		expect(
			keys( ( item ) => item.signIn === 'open-registration' )
		).toEqual( [ 'cursor' ] );
		clients().forEach( ( { signIn } ) =>
			expect( [ undefined, 'yes', 'open-registration' ] ).toContain(
				signIn
			)
		);
	} );

	test( 'no sign-in text carries a username, password, header or placeholder', () => {
		signsIn.forEach( ( client ) => {
			// Credentials passed by mistake must still be ignored.
			const text = buildSignIn( client, {
				products: [ weather, testimonials ],
				...login,
				...open,
			} );

			expect( text ).not.toBe( '' );
			expect( text ).not.toMatch(
				/Authorization|Basic|headers|WP_API|admin|abcd|<your-|<base64/
			);
		} );
	} );

	test( 'Claude Code signs in over HTTP in user scope, one command per product', () => {
		const text = buildSignIn( 'claude-code', {
			products: [ weather, testimonials ],
		} );

		expect( text.split( '\n\n' ) ).toEqual( [
			`claude mcp add --scope user --transport http 'location-weather' '${ weather.endpoint_url }'`,
			`claude mcp add --scope user --transport http 'real-testimonials' '${ testimonials.endpoint_url }'`,
		] );
	} );

	test( 'a hostile slug or URL stays inside its quotes', () => {
		const text = buildSignIn( 'claude-code', {
			products: [
				{
					slug: "x'; rm -rf ~; '",
					endpoint_url: "https://a.test/mcp?a=1&b=$(id)'`id`",
				},
			],
		} );

		expect( text ).toBe(
			"claude mcp add --scope user --transport http 'x'\\''; rm -rf ~; '\\''' 'https://a.test/mcp?a=1&b=$(id)'\\''`id`'"
		);
	} );

	test( 'the hosted sign-in steps carry the URL only', () => {
		keys( ( item ) => item.kind === 'signin' ).forEach( ( client ) => {
			expect( buildSignIn( client, { products: [ weather ] } ) ).toBe(
				`URL: ${ weather.endpoint_url }\nSign-in: the client opens this site’s sign-in and approval page.`
			);
		} );
	} );

	test( 'Copilot signs in with the URL-only entry the live run installed, open registration or not', () => {
		[ {}, open ].forEach( ( extra ) => {
			expect(
				JSON.parse(
					buildSignIn( 'copilot', {
						products: [ weather, testimonials ],
						...extra,
					} )
				)
			).toEqual( {
				servers: {
					'location-weather': {
						type: 'http',
						url: weather.endpoint_url,
					},
					'real-testimonials': {
						type: 'http',
						url: testimonials.endpoint_url,
					},
				},
			} );
		} );
	} );

	test( 'Cursor signs in only while open registration is on', () => {
		expect( buildSignIn( 'cursor', { products: [ weather ] } ) ).toBe( '' );
		expect(
			buildSignIn( 'cursor', {
				products: [ weather ],
				openRegistration: 'yes',
			} )
		).toBe( '' );
		expect(
			JSON.parse(
				buildSignIn( 'cursor', { products: [ weather ], ...open } )
			)
		).toEqual( {
			mcpServers: {
				'location-weather': { url: weather.endpoint_url },
			},
		} );
	} );

	test( 'a hostile slug or URL stays valid JSON in the sign-in entries', () => {
		const product = {
			slug: 'a"b\\c',
			endpoint_url: 'https://a.test/mcp?x="}{"y',
		};

		[ 'copilot', 'cursor' ].forEach( ( client ) => {
			const parsed = JSON.parse(
				buildSignIn( client, { products: [ product ], ...open } )
			);
			const entry = ( parsed.servers || parsed.mcpServers )[
				product.slug
			];

			expect( entry.url ).toBe( product.endpoint_url );
		} );
	} );

	test( 'a password-only client, an unknown client or nothing to connect gives nothing', () => {
		keys( ( item ) => ! item.signIn ).forEach( ( client ) => {
			expect(
				buildSignIn( client, { products: [ weather ], ...open } )
			).toBe( '' );
		} );
		// The automation client's own sign-in is not probed yet (PRD E416).
		expect( keys( ( item ) => ! item.signIn ) ).toEqual( [
			'codex',
			'gemini-cli',
			'generic',
			'n8n',
		] );
		expect( buildSignIn( 'nope', { products: [ weather ] } ) ).toBe( '' );
		[ 'claude-code', 'copilot', 'cursor', 'claude-web' ].forEach(
			( client ) => {
				expect( buildSignIn( client, { products: [], ...open } ) ).toBe(
					''
				);
				expect(
					buildSignIn( client, {
						products: [ { slug: 'x', endpoint_url: '' } ],
						...open,
					} )
				).toBe( '' );
			}
		);
	} );

	test( 'a client with a sign-in note keeps its password setup as the fallback', () => {
		const withNote = keys( ( item ) => item.signInNote );

		expect( withNote ).toEqual( [
			'claude-code',
			'claude-desktop',
			'copilot',
			'cursor',
		] );
		withNote.forEach( ( key ) => {
			expect(
				buildSnippet( key, { products: [ weather ], ...login } )
			).toMatch( new RegExp( `${ expected }|abcdefghijklmnopqrstuvwx` ) );
		} );
	} );
} );

describe( 'deepLink', () => {
	const on = { enabled: true, openRegistration: true };
	const hostile = {
		slug: 'real-testimonials',
		name: `A&B #"José'<x>`,
		endpoint_url:
			'https://site.test/?rest_route=/real-testimonials/mcp&x=1#frag',
	};

	// Reads the server back out of a link the way each client would.
	const readBack = ( client, link ) => {
		const query = new URL( link ).searchParams;
		if ( 'claude-web' === client ) {
			return {
				name: query.get( 'connectorName' ),
				url: query.get( 'connectorUrl' ),
			};
		}
		if ( 'cursor' === client ) {
			const config = JSON.parse(
				decodeURIComponent(
					Array.from(
						window.atob( query.get( 'config' ) ),
						( c ) =>
							`%${ c
								.charCodeAt( 0 )
								.toString( 16 )
								.padStart( 2, '0' ) }`
					).join( '' )
				)
			);
			return { name: query.get( 'name' ), config };
		}
		const install = query.get( 'url' );
		expect( install.startsWith( 'vscode:mcp/install?' ) ).toBe( true );
		return JSON.parse(
			decodeURIComponent( install.slice( 'vscode:mcp/install?'.length ) )
		);
	};

	test( 'Claude.ai opens the add-connector form with the name and URL', () => {
		const link = deepLink( 'claude-web', testimonials, on );

		expect(
			link.startsWith( 'https://claude.ai/customize/connectors?' )
		).toBe( true );
		expect( new URL( link ).searchParams.get( 'modal' ) ).toBe(
			'add-custom-connector'
		);
		expect( readBack( 'claude-web', link ) ).toEqual( {
			name: 'Real Testimonials',
			url: testimonials.endpoint_url,
		} );
	} );

	test( 'Cursor gets an install link whose config holds only the URL', () => {
		const link = deepLink( 'cursor', testimonials, on );

		expect(
			link.startsWith( 'cursor://anysphere.cursor-deeplink/mcp/install?' )
		).toBe( true );
		expect( readBack( 'cursor', link ) ).toEqual( {
			name: 'Real Testimonials',
			config: { url: testimonials.endpoint_url },
		} );
	} );

	test( 'VS Code gets the redirect to its install link with an http server', () => {
		const link = deepLink( 'copilot', testimonials, on );

		// Encoded twice, as in the link proven in the live run: the redirect page decodes once.
		expect(
			link.startsWith(
				'https://insiders.vscode.dev/redirect?url=vscode%3Amcp%2Finstall%3F%257B%2522name%2522'
			)
		).toBe( true );
		expect( readBack( 'copilot', link ) ).toEqual( {
			name: 'Real Testimonials',
			type: 'http',
			url: testimonials.endpoint_url,
		} );
	} );

	test.each( [ 'claude-web', 'cursor', 'copilot' ] )(
		'%s: a hostile name or URL comes back exactly, in one parameter',
		( client ) => {
			const back = readBack( client, deepLink( client, hostile, on ) );

			expect( back.name ).toBe( hostile.name );
			expect( back.url || back.config.url ).toBe( hostile.endpoint_url );
		}
	);

	test( 'Cursor has no link while open registration is off: it could not sign in', () => {
		expect(
			deepLink( 'cursor', testimonials, {
				enabled: true,
				openRegistration: false,
			} )
		).toBeNull();
		expect(
			deepLink( 'claude-web', testimonials, {
				enabled: true,
				openRegistration: false,
			} )
		).not.toBeNull();
	} );

	test.each( [ 'claude-web', 'cursor', 'copilot' ] )(
		'%s: no link while OAuth is off or its state is unknown',
		( client ) => {
			expect(
				deepLink( client, testimonials, {
					enabled: false,
					openRegistration: true,
				} )
			).toBeNull();
			expect( deepLink( client, testimonials, {} ) ).toBeNull();
		}
	);

	test( 'clients without a proven link get none', () => {
		clients()
			.map( ( item ) => item.key )
			.filter(
				( key ) =>
					! [ 'claude-web', 'cursor', 'copilot' ].includes( key )
			)
			.forEach( ( key ) => {
				expect( deepLink( key, testimonials, on ) ).toBeNull();
			} );
	} );

	test.each( [
		[ 'no URL', { slug: 'x', name: 'X' } ],
		[
			'a script URL',
			{ ...testimonials, endpoint_url: 'javascript:alert(1)' },
		],
		[ 'a data URL', { ...testimonials, endpoint_url: 'data:text/html,x' } ],
		[ 'no product', null ],
	] )( 'no link for %s', ( label, product ) => {
		[ 'claude-web', 'cursor', 'copilot' ].forEach( ( client ) => {
			expect( deepLink( client, product, on ) ).toBeNull();
		} );
	} );

	test( 'a link never carries a credential', () => {
		[ 'claude-web', 'cursor', 'copilot' ].forEach( ( client ) => {
			const back = JSON.stringify(
				readBack( client, deepLink( client, testimonials, on ) )
			);

			expect( back ).not.toMatch(
				/Authorization|Basic|headers|password|WP_API/i
			);
		} );
	} );
} );
