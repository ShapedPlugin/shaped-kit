<?php
/**
 * Unit tests for the OAuth parameter gate (plan section 7, "Parameters", "PKCE", "Redirects").
 *
 * @package ShapedKit
 */

namespace ShapedKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ShapedKit\Oauth\Params;

require_once dirname( __DIR__, 3 ) . '/src/Oauth/Params.php';

/**
 * Class OauthParamsTest
 */
class OauthParamsTest extends TestCase {

	/**
	 * A valid S256 challenge: base64url of a SHA-256 digest, no padding.
	 *
	 * @return string
	 */
	private static function challenge(): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', 'verifier', true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * A non-string value is refused for every parameter, without a PHP warning (lesson L-6).
	 */
	public function test_non_string_values_are_refused_for_every_parameter() {
		foreach ( array_keys( Params::MAX_LENGTH ) as $name ) {
			foreach ( array( array( 'x' ), array(), 12, 1.5, true ) as $value ) {
				$this->assertNull( Params::read( array( $name => $value ), $name ), $name );
			}
		}
	}

	/**
	 * Each cap is exact: the cap passes, one more byte is refused.
	 */
	public function test_length_caps_are_exact() {
		$this->assertSame( 512, Params::MAX_LENGTH['client_id'] );
		$this->assertSame( 512, Params::MAX_LENGTH['redirect_uri'] );
		$this->assertSame( 1024, Params::MAX_LENGTH['state'] );
		$this->assertSame( 256, Params::MAX_LENGTH['scope'] );
		$this->assertSame( 512, Params::MAX_LENGTH['resource'] );
		$this->assertSame( 43, Params::MAX_LENGTH['code_challenge'] );
		$this->assertSame( 128, Params::MAX_LENGTH['code_verifier'] );

		foreach ( Params::MAX_LENGTH as $name => $max ) {
			$this->assertSame( str_repeat( 'a', $max ), Params::read( array( $name => str_repeat( 'a', $max ) ), $name ), $name );
			$this->assertNull( Params::read( array( $name => str_repeat( 'a', $max + 1 ) ), $name ), $name );
		}
	}

	/**
	 * Absent, null and empty all read as '' (RFC 6749 §3.1: no value means omitted).
	 */
	public function test_absent_and_empty_read_as_empty_string() {
		$this->assertSame( '', Params::read( array(), 'state' ) );
		$this->assertSame( '', Params::read( array( 'state' => null ), 'state' ) );
		$this->assertSame( '', Params::read( array( 'state' => '' ), 'state' ) );
	}

	/**
	 * A name with no cap is never read, even when present.
	 */
	public function test_unknown_parameter_is_refused() {
		$this->assertNull( Params::read( array( 'client_secret' => 'x' ), 'client_secret' ) );
	}

	/**
	 * Bytes outside printable ASCII are refused: NUL, CR and LF (header injection), tab, DEL and UTF-8.
	 */
	public function test_non_printable_bytes_are_refused() {
		foreach ( array( "a\0b", "a\rb", "a\nb", "ab\n", "a\tb", "a\x7Fb", "caf\xC3\xA9", "\xFF" ) as $value ) {
			$this->assertNull( Params::read( array( 'state' => $value ), 'state' ), bin2hex( $value ) );
		}
	}

	/**
	 * A state holding characters wp_sanitize_redirect() strips, or that slashing changes, comes back
	 * byte for byte.
	 */
	public function test_state_is_returned_unchanged() {
		$state = ' a"b\'c\\d<e>f{g}h|i^j`k ~!@#$%&*()+=[];:,./?';
		$this->assertSame( $state, Params::read( array( 'state' => $state ), 'state' ) );
	}

	/**
	 * Scope: mcp is always granted; offline_access only when asked; unknown scopes dropped.
	 */
	public function test_scope_normalisation() {
		$this->assertSame( 'mcp', Params::scope( '' ) );
		$this->assertSame( 'mcp', Params::scope( 'mcp' ) );
		$this->assertSame( 'mcp', Params::scope( 'openid profile' ) );
		$this->assertSame( 'mcp offline_access', Params::scope( 'offline_access' ) );
		$this->assertSame( 'mcp offline_access', Params::scope( 'openid offline_access mcp' ) );
		$this->assertSame( 'mcp offline_access', Params::scope( 'offline_access  offline_access' ) );
		$this->assertSame( 'mcp', Params::scope( 'OFFLINE_ACCESS mcp:read offline_accessx' ) );
	}

	/**
	 * PKCE challenge: only S256, exactly 43 base64url characters; a missing method means plain.
	 */
	public function test_challenge_rules() {
		$challenge = self::challenge();
		$this->assertSame( 43, strlen( $challenge ) );

		$this->assertTrue( Params::challenge_ok( $challenge, 'S256' ) );
		$this->assertFalse( Params::challenge_ok( $challenge, '' ) );
		$this->assertFalse( Params::challenge_ok( $challenge, 'plain' ) );
		$this->assertFalse( Params::challenge_ok( $challenge, 's256' ) );
		$this->assertFalse( Params::challenge_ok( '', 'S256' ) );
		$this->assertFalse( Params::challenge_ok( substr( $challenge, 0, 42 ), 'S256' ) );
		$this->assertFalse( Params::challenge_ok( $challenge . 'a', 'S256' ) );
		$this->assertFalse( Params::challenge_ok( substr( $challenge, 0, 42 ) . '=', 'S256' ) );
		$this->assertFalse( Params::challenge_ok( substr( $challenge, 0, 42 ) . '+', 'S256' ) );
		$this->assertFalse( Params::challenge_ok( substr( $challenge, 0, 42 ) . "\n", 'S256' ) );
		$this->assertFalse( Params::challenge_ok( $challenge . "\n", 'S256' ) );
	}

	/**
	 * PKCE verifier: 43 to 128 characters from the unreserved set.
	 */
	public function test_verifier_rules() {
		$this->assertTrue( Params::verifier_ok( str_repeat( 'a', 43 ) ) );
		$this->assertTrue( Params::verifier_ok( str_repeat( 'a', 128 ) ) );
		$this->assertTrue( Params::verifier_ok( 'Az09-._~' . str_repeat( 'b', 35 ) ) );
		$this->assertFalse( Params::verifier_ok( str_repeat( 'a', 42 ) ) );
		$this->assertFalse( Params::verifier_ok( str_repeat( 'a', 129 ) ) );
		$this->assertFalse( Params::verifier_ok( str_repeat( 'a', 42 ) . '+' ) );
		$this->assertFalse( Params::verifier_ok( str_repeat( 'a', 42 ) . '=' ) );
		$this->assertFalse( Params::verifier_ok( str_repeat( 'a', 43 ) . "\n" ) );
	}

	/**
	 * Redirect URIs that are accepted.
	 */
	public function test_redirect_uris_accepted() {
		$ok = array(
			'https://claude.ai/api/mcp/auth_callback',
			'HTTPS://Claude.AI/cb?a=1&b=2',
			'https://chatgpt.com/connector_platform_oauth_redirect',
			'https://app.example:8443/cb',
			'https://app.example',
			'http://localhost:3000/callback',
			'http://127.0.0.1:51004/oauth2redirect/example-provider',
			'http://[::1]:61023/cb',
			'https://localhost/cb',
			'cursor://anysphere.cursor-mcp/oauth/callback',
		);

		foreach ( $ok as $uri ) {
			$this->assertTrue( Params::redirect_uri_ok( $uri ), $uri );
		}
	}

	/**
	 * Redirect URIs that are refused.
	 */
	public function test_redirect_uris_refused() {
		$refused = array(
			''                                             => 'empty',
			'http://app.example/cb'                        => 'http on a public host',
			'http://localhost.evil.example/cb'             => 'loopback look-alike',
			'http://127.0.0.1.evil.example/cb'             => 'loopback look-alike',
			'https://claude.ai@evil.example/'              => 'user information',
			'https://user:pass@app.example/'               => 'user and password',
			'https://app.example/cb#x'                     => 'fragment',
			'https://app.example/cb#'                      => 'empty fragment',
			'https://*.app.example/cb'                     => 'wildcard',
			'https://app.example/*'                        => 'wildcard path',
			'https://claude.ai\\.evil.example/'            => 'backslash',
			'https://app.example/c b'                      => 'space',
			'myapp://callback'                             => 'private-use scheme',
			'cursor://anysphere.cursor-mcp/oauth/callback?x=1' => 'listed private-use URI with a query',
			'cursor://anysphere.cursor-mcp/oauth/callback/' => 'listed private-use URI with a trailing slash',
			'cursor://anysphere.cursor-mcp/oauth/other'    => 'listed scheme and host, other path',
			'cursor://evil.example/oauth/callback'         => 'listed scheme, other host',
			'cursor://anysphere.cursor-mcp/oauth/callback#' => 'listed private-use URI with a fragment',
			'CURSOR://anysphere.cursor-mcp/oauth/callback' => 'listed private-use URI in another case',
			' cursor://anysphere.cursor-mcp/oauth/callback' => 'listed private-use URI with a leading space',
			"cursor://anysphere.cursor-mcp/oauth/callback\n" => 'listed private-use URI with a trailing newline',
			'vscode://vscode.github-authentication/did-authenticate' => 'unlisted private-use scheme',
			'javascript:alert(1)'                          => 'script scheme',
			'//app.example/cb'                             => 'no scheme',
			'https:app.example/cb'                         => 'no host',
			'https:///cb'                                  => 'empty host',
			'https://app.example./cb'                      => 'trailing dot',
			'https://app_x.example/cb'                     => 'underscore host',
			'https://app.example_/cb'                      => 'underscore at label end',
			'https://%61pp.example/cb'                     => 'encoded host',
			'https://app.example:99999/'                   => 'bad port',
			"https://app.example/cb\r\nX: y"               => 'CRLF',
			"https://app.example/cb\n"                     => 'trailing newline',
			'https://café.example/cb'                      => 'non-ASCII host',
		);

		foreach ( $refused as $uri => $why ) {
			$this->assertFalse( Params::redirect_uri_ok( $uri ), $why );
		}
	}

	/**
	 * Loopback hosts are exact, any case; IPv6 keeps its brackets.
	 */
	public function test_loopback_hosts() {
		foreach ( array( 'localhost', 'LOCALHOST', '127.0.0.1', '[::1]' ) as $host ) {
			$this->assertTrue( Params::is_loopback_host( $host ), $host );
		}

		foreach ( array( '::1', '127.0.0.2', 'localhost.', 'local', '0.0.0.0', '[::ffff:127.0.0.1]' ) as $host ) {
			$this->assertFalse( Params::is_loopback_host( $host ), $host );
		}
	}
}
