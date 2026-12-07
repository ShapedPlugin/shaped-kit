<?php
/**
 * OAuth REST routes: the protected resource metadata document (RFC 9728) and the consent decision.
 *
 * A product endpoint's 401 names the metadata document (TransportGuard). The client reads `resource` and
 * the authorization server from it, then signs in. That route is public by design: it is discovery, holds
 * no secret, writes nothing and calls nothing remote, because clients fetch it several times per
 * connection.
 *
 * The decision route takes Allow or Deny from the consent screen and answers with the URL to send the
 * browser to. Only a browser session may call it: core's cookie check treats a request without the
 * `wp_rest` nonce as anonymous and refuses a bad one (wp-includes/rest-api.php:1134-1176), and a request
 * signed with an Application Password is refused (rest_get_authenticated_app_password(), rest-api.php:
 * 1235), so an app holding one cannot approve its own connection. The pending row must belong to the
 * signed-in user (Authorization::decide()).
 *
 * The token and revocation routes are public by design: the code, verifier and tokens are the
 * credentials, and the app is a public client with no secret. They read only the form-encoded body
 * (core fills it from `wp_unslash( $_POST )`, wp-includes/rest-api/class-wp-rest-server.php:379), never
 * the query string, where a secret would end up in logs. Every answer is `no-store` (RFC 6749 §5.1).
 * Errors are the JSON of RFC 6749 §5.2, and a parameter sent twice is refused there (§3.1, §3.2).
 *
 * The registration route (RFC 7591) is public by design too. Its request checks run at `rest_pre_dispatch`
 * (class-wp-rest-server.php:1079-1092), because core decodes a JSON body (:1115, class-wp-rest-request.php:
 * 905) before the permission callback (:1259): checked any later, a body could be decoded past the size
 * cap, and bad JSON would get core's error instead of the RFC one, or a 400 instead of 404 while OAuth is off.
 *
 * Verified sources (C1):
 * - register_rest_route(): wp-includes/rest-api.php (permission_callback required since 5.5).
 * - The site name is stored HTML-escaped (wp-includes/formatting.php:4998) and core decodes it for plain
 *   text the same way (wp-includes/functions.php:8332).
 *
 * @package ShapedKit
 */

namespace ShapedKit\Rest;

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Params;
use ShapedKit\Oauth\Registration;
use ShapedKit\Oauth\Tokens;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class OauthController
 */
final class OauthController {

	/**
	 * Route of the metadata document under the Kit namespace. TransportGuard builds the same URL.
	 */
	const METADATA_ROUTE = '/oauth/protected-resource/(?P<slug>[a-z0-9][a-z0-9_-]*)';

	/**
	 * Seconds a client may cache the document.
	 */
	const MAX_AGE = 300;

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_registration' ), 10, 3 );
	}

	/**
	 * Route of the token endpoint. WellKnown advertises the same URL.
	 */
	public const TOKEN_ROUTE = '/oauth/token';

	/**
	 * Route of the revocation endpoint. WellKnown advertises the same URL.
	 */
	public const REVOKE_ROUTE = '/oauth/revoke';

	/**
	 * Route of the dynamic client registration endpoint.
	 */
	public const REGISTER_ROUTE = '/oauth/register';

	/**
	 * Register the metadata, decision, token and revocation routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			McpController::REST_NAMESPACE,
			self::REGISTER_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'register_client' ),
				'permission_callback' => array( __CLASS__, 'oauth_on' ),
			)
		);

		foreach ( array(
			self::TOKEN_ROUTE  => 'token',
			self::REVOKE_ROUTE => 'revoke',
		) as $route => $callback ) {
			register_rest_route(
				McpController::REST_NAMESPACE,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $callback ),
					// Public: the request's own code or token is the credential. Answers only while OAuth is on.
					'permission_callback' => array( __CLASS__, 'oauth_on' ),
				)
			);
		}

		register_rest_route(
			McpController::REST_NAMESPACE,
			AuthorizePage::DECISION_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'decision' ),
				'permission_callback' => array( __CLASS__, 'can_decide' ),
				'args'                => array(
					'pending_id' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 64,
					),
					'allow'      => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'resource'   => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 512,
					),
				),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::METADATA_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'protected_resource' ),
				// Public: discovery must work before the client has any credential (RFC 9728 §3).
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Register a public client through RFC 7591's JSON endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function register_client( WP_REST_Request $request ): WP_REST_Response {
		$error = self::registration_request_error( $request );

		if ( null !== $error ) {
			return self::registration_response( $error );
		}

		return self::registration_response( Registration::register( (array) $request->get_json_params(), time() ), 201 );
	}

	/**
	 * Check a registration request before core decodes its body: 404 while OAuth is off, then the
	 * transport checks. Other requests pass through unchanged.
	 *
	 * @param mixed           $result  Earlier filter result.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function guard_registration( $result, $server, $request ) {
		$route = '/' . McpController::REST_NAMESPACE . self::REGISTER_ROUTE;

		// Core matches routes case-insensitively (class-wp-rest-server.php:1172).
		if ( null !== $result || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() || strtolower( $route ) !== strtolower( $request->get_route() ) ) {
			return $result;
		}

		$permission = self::oauth_on();

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$error = self::registration_request_error( $request );

		return null === $error ? null : self::registration_response( $error );
	}

	/**
	 * The transport checks of a registration request: JSON content type, body within BODY_MAX, and a JSON
	 * object. The size is checked first, so an oversize body is never decoded here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|null
	 */
	private static function registration_request_error( WP_REST_Request $request ): ?WP_Error {
		$body = (string) $request->get_body();

		if ( strlen( $body ) > Registration::BODY_MAX ) {
			return new WP_Error( 'invalid_client_metadata', 'The registration request is too large.', array( 'status' => 400 ) );
		}

		if ( ! $request->is_json_content_type() || ! is_object( json_decode( $body ) ) ) {
			return new WP_Error( 'invalid_client_metadata', 'The registration request must be a JSON object.', array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * The metadata document for one product, or 404 while OAuth is off or the product is unknown or off.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function protected_resource( WP_REST_Request $request ) {
		$slug    = (string) $request->get_param( 'slug' );
		$product = Endpoint::enabled() ? self::live_product( $slug ) : null;
		$url     = null === $product ? '' : Endpoint::endpoint_url( $slug );
		$parts   = '' === $url ? false : wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		// The issuer is the site origin (D-O6: sites in a subfolder are not supported in v1).
		$issuer = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$site   = wp_strip_all_tags( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );

		$response = new WP_REST_Response(
			array(
				'resource'                 => $url,
				'authorization_servers'    => array( $issuer ),
				'scopes_supported'         => array( 'mcp' ),
				'bearer_methods_supported' => array( 'header' ),
				/* translators: 1: product name, 2: site name. */
				'resource_name'            => sprintf( __( '%1$s on %2$s', 'shaped-kit' ), $product['name'], $site ),
			)
		);
		$response->header( 'Cache-Control', 'max-age=' . self::MAX_AGE );

		return $response;
	}

	/**
	 * The registered, switched-on product with this slug, or null.
	 *
	 * @param string $slug Product slug.
	 * @return array|null
	 */
	private static function live_product( string $slug ) {
		foreach ( ProductRegistry::all() as $product ) {
			if ( $slug === $product['slug'] ) {
				return true === $product['enabled'] ? $product : null;
			}
		}

		return null;
	}

	/**
	 * Who may send a decision: OAuth on, a browser session (not an Application Password), and the
	 * capability of decision D-O10.
	 *
	 * @return true|WP_Error
	 */
	public static function can_decide() {
		if ( ! Endpoint::enabled() ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		if ( null !== rest_get_authenticated_app_password() || ! current_user_can( AuthorizePage::capability() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Your account cannot connect AI apps on this site.', 'shaped-kit' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Record Allow or Deny and answer with where to send the browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function decision( WP_REST_Request $request ) {
		$result = Authorization::decide(
			(string) $request->get_param( 'pending_id' ),
			get_current_user_id(),
			true === $request->get_param( 'allow' ),
			(string) $request->get_param( 'resource' ),
			time()
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = new WP_REST_Response( array( 'redirect' => $result['url'] ) );
		// The answer carries a code; core sends no-cache for signed-in users, this makes it explicit.
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Referrer-Policy', 'no-referrer' );

		return $response;
	}

	/**
	 * The token and revocation routes exist only while OAuth is on.
	 *
	 * @return true|WP_Error
	 */
	public static function oauth_on() {
		return Endpoint::enabled() ? true : new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
	}

	/**
	 * The token endpoint (RFC 6749 §3.2): a code exchange or a refresh.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function token( WP_REST_Request $request ): WP_REST_Response {
		$params     = $request->get_body_params();
		$grant_type = Params::read( $params, 'grant_type' );

		if ( self::has_client_authentication( $params ) ) {
			// Every Kit client is public, so client authentication is refused before any code or token is checked (CIMD §5).
			$result = new WP_Error( 'invalid_client', 'Client authentication is not supported.', array( 'status' => 401 ) );
		} elseif ( self::repeats_a_parameter( (string) $request->get_body() ) ) {
			$result = new WP_Error( 'invalid_request', 'A parameter was sent more than once.', array( 'status' => 400 ) );
		} elseif ( 'authorization_code' === $grant_type ) {
			$result = Tokens::exchange_code( $params, time() );
		} elseif ( 'refresh_token' === $grant_type ) {
			$result = Tokens::refresh( $params, time() );
		} elseif ( null === $grant_type || '' === $grant_type ) {
			$result = new WP_Error( 'invalid_request', 'The grant_type parameter is missing or malformed.', array( 'status' => 400 ) );
		} else {
			$result = new WP_Error( 'unsupported_grant_type', 'This grant type is not supported.', array( 'status' => 400 ) );
		}

		$response = self::oauth_response( $result );
		$scheme   = strtok( (string) $request->get_header( 'authorization' ), ' ' );

		// §5.2: a client that tried header authentication gets its 401 with a challenge for its own scheme.
		if ( is_wp_error( $result ) && 'invalid_client' === $result->get_error_code() && is_string( $scheme ) && 1 === preg_match( '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $scheme ) ) {
			$response->header( 'WWW-Authenticate', $scheme );
		}

		return $response;
	}

	/**
	 * Whether a token request carries a client-authentication field.
	 *
	 * @param array $params Form parameters.
	 * @return bool
	 */
	private static function has_client_authentication( array $params ): bool {
		foreach ( array( 'client_secret', 'client_assertion', 'client_assertion_type' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The revocation endpoint (RFC 7009 §2): 200 whether or not the token existed, 503 when the database
	 * fails so the client tries again (§2.2, §2.2.1).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_body_params();
		$token  = Params::read( $params, 'token' );

		if ( self::repeats_a_parameter( (string) $request->get_body() ) || null === $token || '' === $token ) {
			return self::oauth_response( new WP_Error( 'invalid_request', 'The token parameter is missing or malformed.', array( 'status' => 400 ) ) );
		}

		$result = Tokens::revoke( $params, time() );

		return self::oauth_response( is_wp_error( $result ) ? $result : array() );
	}

	/**
	 * Was any parameter sent more than once? PHP keeps only the last of `a=1&a=2`, so the raw body is read.
	 *
	 * @param string $body Raw request body.
	 * @return bool
	 */
	private static function repeats_a_parameter( string $body ): bool {
		$seen = array();

		foreach ( explode( '&', $body ) as $pair ) {
			$name = urldecode( explode( '=', $pair, 2 )[0] );

			if ( '' === $name ) {
				continue;
			}

			if ( isset( $seen[ $name ] ) ) {
				return true;
			}

			$seen[ $name ] = true;
		}

		return false;
	}

	/**
	 * Build a token-endpoint answer: the result as JSON, or the RFC 6749 §5.2 error object, never cached.
	 *
	 * @param array|WP_Error $result Token answer, or an error whose code is the `error` value.
	 * @return WP_REST_Response
	 */
	private static function oauth_response( $result ): WP_REST_Response {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			$error  = Tokens::ERROR_SERVER === $result->get_error_code() ? 'server_error' : $result->get_error_code();
			$body   = array( 'error' => $error );

			// §5.2 allows only these characters in error_description; a translated message may hold others.
			if ( 1 === preg_match( '/^[\x20\x21\x23-\x5B\x5D-\x7E]+$/D', $result->get_error_message() ) ) {
				$body['error_description'] = $result->get_error_message();
			}

			$response = new WP_REST_Response( $body, $status );
		} else {
			$response = new WP_REST_Response( $result, 200 );
		}

		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * Build a DCR answer with registration-specific status and cache headers.
	 *
	 * @param array|WP_Error $result Registration result or error.
	 * @param int            $success_status Success status.
	 * @return WP_REST_Response
	 */
	private static function registration_response( $result, int $success_status = 200 ): WP_REST_Response {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			$body   = array( 'error' => $result->get_error_code() );

			if ( '' !== $result->get_error_message() ) {
				$body['error_description'] = $result->get_error_message();
			}

			$response = new WP_REST_Response( $body, $status );

			if ( is_array( $data ) && isset( $data['retry_after'] ) ) {
				$response->header( 'Retry-After', (string) (int) $data['retry_after'] ); // Registration keeps it at 1 or more.
			}
		} else {
			$response = new WP_REST_Response( $result, $success_status );
		}

		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}
}
