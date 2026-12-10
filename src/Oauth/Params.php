<?php
/**
 * OAuth request parameters: read one safely, normalise the scope, check the PKCE values and the shape of
 * a redirect URI. Pure functions, no WordPress calls, so every endpoint reads its input the same way.
 *
 * Callers pass unslashed input. Core adds slashes to $_GET and $_POST (wp_magic_quotes(),
 * wp-includes/load.php:1285, called at wp-settings.php:636); the REST server removes them
 * (wp-includes/rest-api/class-wp-rest-server.php:378-379), an admin page must call wp_unslash() itself.
 * Values are returned unchanged, so a `state` goes back to the client byte for byte.
 *
 * Protocol sources:
 * - RFC 6749 Appendix A: client_id, state, code and refresh_token are VSCHAR (%x20-7E); the other
 *   parameters are narrower ASCII sets. So one printable-ASCII rule fits every parameter.
 * - RFC 6749 §3.1 and §3.2: a parameter sent without a value is treated as omitted.
 * - RFC 6749 §3.1.2: a redirect URI has no fragment.
 * - RFC 7636 §4.1: code_verifier = 43*128 unreserved (ALPHA / DIGIT / "-" / "." / "_" / "~").
 *   §4.2: an S256 challenge is base64url of a SHA-256 digest without padding, so exactly 43 characters.
 *   §4.3: a missing method means "plain", which is refused.
 * - RFC 8252 §7.3: loopback redirects use http with any port.
 * - RFC 8252 §8.4: a private-use scheme without a "." SHOULD be rejected. One exact URI is accepted as a
 *   recorded exception (PRD E388), see PRIVATE_USE_REDIRECTS.
 *
 * Every pattern ends in `$/D`: without D, `$` also matches before a final newline, so "value\n" passed.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

defined( 'ABSPATH' ) || exit;

/**
 * Class Params
 */
final class Params {

	/**
	 * Longest accepted value per parameter. A parameter not listed here is never read.
	 */
	public const MAX_LENGTH = array(
		'client_id'             => 512,
		'redirect_uri'          => 512,
		'state'                 => 1024,
		'scope'                 => 256,
		'resource'              => 512,
		'response_type'         => 32,
		'code_challenge'        => 43,
		'code_challenge_method' => 16,
		'code_verifier'         => 128,
		'grant_type'            => 64,
		'code'                  => 128,
		'refresh_token'         => 128,
		'token'                 => 128,
		'token_type_hint'       => 32,
	);

	/**
	 * The scope every grant carries. The resource side requires it (BearerAuth).
	 */
	public const SCOPE_MCP = 'mcp';

	/**
	 * Optional scope, echoed back only when asked for (decision D-O14).
	 */
	public const SCOPE_OFFLINE = 'offline_access';

	/**
	 * Hosts accepted with plain http.
	 */
	public const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '[::1]' );

	/**
	 * Private-use scheme redirects accepted, each only as this exact, complete string.
	 *
	 * A desktop editor client registers only this callback, and its scheme has no "." (RFC 8252 §8.4 says
	 * SHOULD reject; exception recorded in PRD E388). Exact match, not the scheme, keeps every other
	 * private-use URI refused. Another local app that claims the scheme cannot use an intercepted code
	 * without the PKCE verifier (§8.1), and consent is shown on every request (§8.6).
	 */
	public const PRIVATE_USE_REDIRECTS = array( 'cursor://anysphere.cursor-mcp/oauth/callback' );

	/**
	 * Read one parameter.
	 *
	 * Returns the value unchanged; '' when it is absent or empty; null when it is not a string (for
	 * example `state[]=x`), is longer than its cap, holds a byte outside printable ASCII, or the name has
	 * no cap.
	 *
	 * @param array  $source Unslashed request parameters.
	 * @param string $name   Parameter name.
	 * @return string|null
	 */
	public static function read( array $source, string $name ): ?string {
		if ( ! isset( self::MAX_LENGTH[ $name ] ) ) {
			return null;
		}

		if ( ! array_key_exists( $name, $source ) || null === $source[ $name ] || '' === $source[ $name ] ) {
			return '';
		}

		$value = $source[ $name ];

		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_LENGTH[ $name ] ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[\x20-\x7E]+$/D', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Scope to grant for a requested scope: always `mcp`, plus `offline_access` when asked for. Unknown
	 * scopes (`openid`, `profile`) are dropped, not refused.
	 *
	 * `mcp` is granted even when not requested: it is the only scope that lets a token reach a product, and
	 * a grant without it would issue tokens the resource side refuses.
	 *
	 * @param string $requested Space-separated scope from the request.
	 * @return string
	 */
	public static function scope( string $requested ): string {
		$asked = explode( ' ', $requested );

		return in_array( self::SCOPE_OFFLINE, $asked, true )
			? self::SCOPE_MCP . ' ' . self::SCOPE_OFFLINE
			: self::SCOPE_MCP;
	}

	/**
	 * Is this a usable PKCE challenge? The method must be exactly `S256` and the challenge 43 base64url
	 * characters.
	 *
	 * @param string $challenge code_challenge.
	 * @param string $method    code_challenge_method; '' when absent.
	 * @return bool
	 */
	public static function challenge_ok( string $challenge, string $method ): bool {
		return 'S256' === $method && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $challenge );
	}

	/**
	 * Is this a well-formed PKCE verifier?
	 *
	 * @param string $verifier code_verifier.
	 * @return bool
	 */
	public static function verifier_ok( string $verifier ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier );
	}

	/**
	 * Is this redirect URI acceptable at all? Matching it against a client's registered list is a separate
	 * step (Clients).
	 *
	 * Accepted: https with a host, http with a loopback host, or an exact PRIVATE_USE_REDIRECTS entry
	 * (compared byte for byte, so a changed case, path or query is refused). Refused: any other scheme, user
	 * information, a fragment (even empty), a wildcard, and any character outside RFC 3986. A backslash is
	 * the reason for the last rule: `https://a.example\.b.example/` parses with the host
	 * `a.example\.b.example`, but a browser treats the backslash as a slash and goes to `a.example`.
	 *
	 * @param string $uri Redirect URI.
	 * @return bool
	 */
	public static function redirect_uri_ok( string $uri ): bool {
		if ( in_array( $uri, self::PRIVATE_USE_REDIRECTS, true ) ) {
			return true;
		}

		if ( 1 !== preg_match( '#^[A-Za-z0-9\-._~:/?\[\]@!$&\'()+,;=%]+$#D', $uri ) ) {
			return false;
		}

		$parts = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress in this class; PHP 7.4+ parse_url has no quirk wp_parse_url() works around for absolute URLs.

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		if ( 'http' === $scheme ) {
			return self::is_loopback_host( $host );
		}

		if ( 'https' !== $scheme ) {
			return false;
		}

		return self::is_loopback_host( $host )
			|| 1 === preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D', $host );
	}

	/**
	 * Is this host a loopback host? Expects the host as parse_url() returns it, so IPv6 keeps its brackets.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_loopback_host( string $host ): bool {
		return in_array( strtolower( $host ), self::LOOPBACK_HOSTS, true );
	}
}
