/**
 * Tests for the site-address checks and the host message, moved here from the connect panel tests.
 *
 * Risks covered: a public site treated as private (hosted sign-in hidden) or a private one treated
 * as public (the owner chases a firewall that cannot help), a self-signed-certificate hint on a real
 * site, and a wrong time in the message sent to a host.
 */
import { isLocalSite, isPrivateHost, utcText } from './hostCheck';

describe( 'isPrivateHost', () => {
	test.each( [
		[ 'https://smart-store.local/wp-json/x', true ],
		[ 'http://localhost:10003/x', true ],
		[ 'https://app.localhost/x', true ],
		[ 'https://site.test/x', true ],
		[ 'https://site.example/x', true ],
		[ 'https://site.invalid/x', true ],
		[ 'https://wp.internal/x', true ],
		[ 'https://nas.home.arpa/x', true ],
		[ 'https://intranet/x', true ],
		[ 'https://site.local./x', true ],
		[ 'http://127.0.0.1/x', true ],
		[ 'http://0x7f.1/x', true ],
		[ 'http://0.0.0.0/x', true ],
		[ 'http://10.1.2.3/x', true ],
		[ 'http://100.64.0.1/x', true ],
		[ 'http://100.127.255.255/x', true ],
		[ 'http://169.254.1.1/x', true ],
		[ 'http://172.16.0.1/x', true ],
		[ 'http://172.31.255.255/x', true ],
		[ 'http://192.168.1.10/x', true ],
		[ 'http://[::1]/x', true ],
		[ 'http://[::]/x', true ],
		[ 'http://[fd12:3456::1]/x', true ],
		[ 'http://[fc00::1]/x', true ],
		[ 'http://[fe80::1]/x', true ],
		[ 'https://example.com/x', false ],
		[ 'https://mahbubs.example.com/x', false ],
		[ 'https://local.example.com/x', false ],
		[ 'https://test.example.com/x', false ],
		[ 'https://notlocalhost.com/x', false ],
		[ 'https://mylocal/x', true ],
		[ 'http://8.8.8.8/x', false ],
		[ 'http://100.63.255.255/x', false ],
		[ 'http://100.128.0.1/x', false ],
		[ 'http://172.15.255.255/x', false ],
		[ 'http://172.32.0.1/x', false ],
		[ 'http://169.253.1.1/x', false ],
		[ 'http://192.169.1.1/x', false ],
		[ 'http://11.0.0.1/x', false ],
		[ 'http://[2001:db8::1]/x', false ],
		[ 'http://[fe00::1]/x', false ],
		[ 'not a url', false ],
	] )( '%s → %s', ( url, expected ) => {
		expect( isPrivateHost( url ) ).toBe( expected );
	} );
} );

describe( 'isLocalSite', () => {
	test.each( [
		[ 'http://localhost:10003/wp-json/x', false ],
		[ 'https://localhost:10003/wp-json/x', true ],
		[ 'https://127.0.0.1/x', true ],
		[ 'http://127.0.0.1/x', false ],
		[ 'https://mysite.test/x', true ],
		[ 'http://mysite.test/x', false ],
		[ 'https://shop.local/x', true ],
		[ 'http://shop.local/x', false ],
		[ 'https://example.com/x', false ],
		[ 'https://notlocalhost.com/x', false ],
		[ 'https://test.example.com/x', false ],
		[ 'not a url', false ],
		[ '', false ],
	] )( '%s is local: %s', ( url, expected ) => {
		expect( isLocalSite( url ) ).toBe( expected );
	} );
} );

test( 'write the time of the stop in UTC', () => {
	expect( utcText( 1796787877 ) ).toBe( '2026-12-09 03:44:37 UTC' );
} );
