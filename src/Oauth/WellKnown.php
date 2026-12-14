<?php
/**
 * OAuth discovery under `/.well-known/`: the authorization server metadata (RFC 8414) and the path form of
 * each product's protected resource metadata (RFC 9728).
 *
 * Answered from `do_parse_request`, which runs before core parses rewrite rules
 * (wp-includes/class-wp.php:148), so a site with pretty permalinks answers these paths instead of its 404
 * page. Every other request, and every request while OAuth is off, passes through untouched. Discovery
 * calls nothing remote, and writes only the bounded sign-in attempt trace (AttemptTrace: one overwritten
 * time per step, at most every 30 s): clients repeat it several times per connection (lesson L-15).
 *
 * Protocol sources:
 * - RFC 8414 §3.1: the metadata is at the issuer with `/.well-known/oauth-authorization-server` inserted
 *   between host and path, answered 200 with application/json. §3.3 and the MCP spec ("Authorization
 *   Server Metadata Discovery"): `issuer` must equal the issuer the URL was built from. So the root path
 *   names the origin, and the path-insertion forms name the issuer (plan O4.12 P3, P4).
 * - MCP spec, same section: for an issuer with a path, clients try path insertion for OAuth, then for
 *   OpenID, then OpenID path appending. The appended form is a REST route (OauthController), the one a
 *   host firewall on root `/.well-known/` cannot block (PRD E379).
 * - RFC 9728 §3.1: a resource's metadata is at its URL with `/.well-known/oauth-protected-resource`
 *   inserted between host and path. §3.3: `resource` must equal the URL the client started from, so only
 *   the exact canonical endpoint path is answered.
 * - RFC 8414 §2: `registration_endpoint` is OPTIONAL, so it is advertised only while open registration is on
 *   (OauthController::open_registration()); clients then use client metadata documents.
 * - OpenID Connect Discovery 1.0 §3 makes `jwks_uri`, `subject_types_supported` and
 *   `id_token_signing_alg_values_supported` (RS256 included) REQUIRED, so the OpenID form carries them.
 *   The Kit issues no ID tokens: the key set is empty and `openid` is never offered (PRD E380). Root
 *   `/.well-known/openid-configuration` stays unanswered: only an issuer without a path would use it.
 *
 * Verified sources (C1):
 * - status_header(): wp-includes/functions.php:1463.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Rest\McpController;
use ShapedKit\Rest\OauthController;

defined( 'ABSPATH' ) || exit;

/**
 * Class WellKnown
 */
final class WellKnown {

	/**
	 * Path of the authorization server metadata.
	 */
	public const AS_PATH = '/.well-known/oauth-authorization-server';

	/**
	 * Path prefix of the protected resource metadata.
	 */
	public const PRM_PATH = '/.well-known/oauth-protected-resource';

	/**
	 * Path of the OpenID provider configuration.
	 */
	public const OIDC_PATH = '/.well-known/openid-configuration';

	/**
	 * The consent page under wp-admin (AuthorizePage registers it).
	 */
	public const AUTHORIZE_PATH = 'admin.php?page=shaped-kit-authorize';

	/**
	 * Seconds a client may cache a discovery answer.
	 */
	public const MAX_AGE = 300;

	/**
	 * Hook the handler.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'do_parse_request', array( __CLASS__, 'on_parse_request' ) );
	}

	/**
	 * Answer a discovery request and stop, or pass the filter value on unchanged.
	 *
	 * @param mixed $do_parse Whether core should parse the request.
	 * @return mixed
	 */
	public static function on_parse_request( $do_parse ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with fixed strings only and never printed; sanitising could change the path being matched.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? wp_unslash( $_SERVER['REQUEST_METHOD'] ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		// phpcs:enable
		$answer = self::answer( $method, $uri, $agent );

		if ( null === $answer ) {
			return $do_parse;
		}

		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		if ( Endpoint::enabled() ) {
			header( 'Cache-Control: max-age=' . self::MAX_AGE );
		} else {
			// Answered only under a credential while off: never cached for everyone (PRD E348).
			foreach ( BrowserDiscovery::no_cache_headers() as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		header( 'X-Content-Type-Options: nosniff' );

		if ( 'HEAD' !== $method ) {
			echo wp_json_encode( $answer ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document, not HTML.
		}

		exit;
	}

	/**
	 * The discovery document for a request, or null when the Kit does not answer it.
	 *
	 * @param string $method     HTTP method.
	 * @param string $uri        Request URI (path and query string).
	 * @param string $user_agent Request user agent, for the attempt trace only; '' records nothing.
	 * @return array|null
	 */
	public static function answer( string $method, string $uri, string $user_agent = '' ): ?array {
		$browser_discovery = ! Endpoint::enabled() && BrowserDiscovery::allowed();
		if ( ( ! Endpoint::enabled() && ! OauthController::self_check_allowed() && ! $browser_discovery ) || ( 'GET' !== $method && 'HEAD' !== $method ) ) {
			return null;
		}

		// Not decoded: an encoded path is not the path a client builds from the metadata.
		$path = wp_parse_url( $uri, PHP_URL_PATH );

		if ( ! is_string( $path ) ) {
			return null;
		}

		// The root path always names the origin, its own issuer (RFC 8414 §3.3); the issuer's forms name the issuer.
		$form = self::AS_PATH === $path ? 'root' : self::issuer_form( $path, Endpoint::issuer() );

		if ( null !== $form ) {
			$answer = 'root' === $form
				? self::server_metadata( Endpoint::origin(), false )
				: self::server_metadata( Endpoint::issuer(), 'openid' === $form );
			if ( null !== $answer && $browser_discovery ) {
				BrowserDiscovery::record( 'as' );
			}
			if ( null !== $answer ) {
				AttemptTrace::record( 'server', $user_agent, time() );
			}

			return $answer;
		}

		if ( 0 === strpos( $path, self::PRM_PATH . '/' ) ) {
			$resource_path = substr( $path, strlen( self::PRM_PATH ) );
			$answer        = self::resource_metadata( $resource_path );
			$slug          = Endpoint::slug_from_request( $resource_path, array() );
			if ( null !== $answer && $browser_discovery && '' !== $slug ) {
				BrowserDiscovery::record( 'prm:' . $slug );
			}
			if ( null !== $answer ) {
				AttemptTrace::record( 'resource', $user_agent, time() );
			}

			return $answer;
		}

		return null;
	}

	/**
	 * Which path-insertion form of the issuer's metadata a path is: 'oauth', 'openid', or null. An issuer
	 * without a path has no such form. Compared exactly, never decoded.
	 *
	 * @param string $path   Request path.
	 * @param string $issuer Issuer.
	 * @return string|null
	 */
	public static function issuer_form( string $path, string $issuer ): ?string {
		$issuer_path = wp_parse_url( $issuer, PHP_URL_PATH );

		// wp_parse_url() gives null, not '', for a URL without a path.
		if ( ! is_string( $issuer_path ) || '/' === $issuer_path ) {
			return null;
		}

		if ( self::AS_PATH . $issuer_path === $path ) {
			return 'oauth';
		}

		return self::OIDC_PATH . $issuer_path === $path ? 'openid' : null;
	}

	/**
	 * Authorization server metadata (RFC 8414 §2) naming this issuer, with the OpenID Discovery REQUIRED
	 * fields when `$openid`. Metadata-document clients use that method only while `none` stays in
	 * `token_endpoint_auth_methods_supported`. Null when an address cannot be built.
	 *
	 * @param string $issuer Issuer the document's URL was built from.
	 * @param bool   $openid Whether this is the OpenID provider configuration.
	 * @return array|null
	 */
	public static function server_metadata( string $issuer, bool $openid ): ?array {
		$authorize = Endpoint::admin_url( self::AUTHORIZE_PATH );

		if ( '' === $issuer || '' === $authorize ) {
			return null;
		}

		$metadata = array(
			'issuer'                 => $issuer,
			'authorization_endpoint' => $authorize,
			'token_endpoint'         => Endpoint::rest_url( McpController::REST_NAMESPACE . '/oauth/token' ),
			'revocation_endpoint'    => Endpoint::rest_url( McpController::REST_NAMESPACE . '/oauth/revoke' ),
		);

		if ( OauthController::open_registration() ) {
			$metadata['registration_endpoint'] = Endpoint::rest_url( McpController::REST_NAMESPACE . OauthController::REGISTER_ROUTE );
		}

		$metadata += array(
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                           => array( Params::SCOPE_MCP, Params::SCOPE_OFFLINE ),
			'authorization_response_iss_parameter_supported' => true,
			'client_id_metadata_document_supported'      => true,
		);

		if ( $openid ) {
			$metadata += array(
				'jwks_uri'                              => Endpoint::rest_url( McpController::REST_NAMESPACE . '/oauth/jwks' ),
				'subject_types_supported'               => array( 'public' ),
				'id_token_signing_alg_values_supported' => array( 'RS256' ),
			);
		}

		return $metadata;
	}

	/**
	 * Protected resource metadata for the product whose canonical endpoint path is exactly this path. The
	 * document is the one the REST route serves (OauthController), so the two can never differ.
	 *
	 * @param string $resource_path Path after the well-known prefix, such as `/wp-json/demo/mcp`.
	 * @return array|null
	 */
	private static function resource_metadata( string $resource_path ): ?array {
		$slug = Endpoint::slug_from_request( $resource_path, array() );

		if ( '' === $slug || wp_parse_url( Endpoint::endpoint_url( $slug ), PHP_URL_PATH ) !== $resource_path ) {
			return null;
		}

		return OauthController::resource_document( $slug );
	}
}
