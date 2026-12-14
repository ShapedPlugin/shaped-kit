/**
 * Pure checks on a site address and the host message for a blocked hosted sign-in.
 *
 * No React and no REST calls, so the connect panel and the connect wizard can share them.
 */
import { __, sprintf } from '@wordpress/i18n';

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
