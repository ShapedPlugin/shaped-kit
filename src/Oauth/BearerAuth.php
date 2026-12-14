<?php
/**
 * OAuth resource side: sign a request in from an `Authorization: Bearer skat_…` header.
 *
 * OAuth changes only how the user is identified. Once the user is set, every existing gate runs as for an
 * Application Password: the product's permission gate, ability permissions, input schemas and WriteGuard.
 *
 * A token is read only on a REST request to a switched-on product's exact MCP endpoint, while OAuth is on.
 * A Bearer value without our prefix is left alone, so another plugin's Bearer sign-in keeps working.
 *
 * Verified sources (C1):
 * - determine_current_user callbacks: wp-includes/default-filters.php:520-522. Core's Application
 *   Password callback leaves an identified user alone (wp-includes/user.php:521-525), and accepts a
 *   password only on an API request, a check that "may happen too early for the constant to be
 *   available" (user.php:386-387). The REST server therefore clears a cached "no user" before it serves
 *   (wp-includes/rest-api/class-wp-rest-server.php:295-307), and the user is determined again once
 *   REST_REQUEST is defined (wp-includes/rest-api.php:482).
 * - Error path: rest_application_password_check_errors() (wp-includes/rest-api.php:1252-1275) on
 *   `rest_authentication_errors` at priority 90 (default-filters.php:345). Returning true there makes
 *   rest_cookie_check_errors() (priority 100) pass the result on, so no nonce is asked for
 *   (rest-api.php:1146-1148).
 * - The route core dispatches is untrailingslashit( $wp->query_vars['rest_route'] ) (rest-api.php:488).
 * - is_user_member_of_blog(): wp-includes/user.php:1163 (false for a missing user, and for an archived,
 *   spam or deleted site). is_super_admin(): wp-includes/capabilities.php:1177.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Audit\LogListener;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class BearerAuth
 */
final class BearerAuth {

	/**
	 * The failure from this request's token, if any.
	 *
	 * @var WP_Error|null
	 */
	private static $error = null;

	/**
	 * The REST route the token was accepted for, or '' when no token signed this request in.
	 *
	 * @var string
	 */
	private static $route = '';

	/**
	 * Register the two core filters.
	 *
	 * @return void
	 */
	public static function register(): void {
		// After core's cookie (10) and Application Password (20, added earlier) callbacks.
		add_filter( 'determine_current_user', array( __CLASS__, 'authenticate' ), 20 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'check_errors' ), 90 );
	}

	/**
	 * The failure from this request's token, for the 401 and 403 headers. Null when there is none.
	 *
	 * @return WP_Error|null
	 */
	public static function error() {
		return self::$error;
	}

	/**
	 * `determine_current_user`: the token's user, or the input unchanged.
	 *
	 * @param int|false $user_id User already identified, or false.
	 * @return int|false
	 */
	public static function authenticate( $user_id ) {
		self::$error = null;
		self::$route = '';

		if ( ! empty( $user_id ) || ! wp_is_serving_rest_request() || ! Endpoint::enabled() ) {
			return $user_id;
		}

		$token = self::bearer_token();
		if ( null === $token ) {
			return $user_id;
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Matched against core's routing only; no nonce for a token request.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$slug = Endpoint::slug_from_request( $uri, $_POST );
		// phpcs:enable

		if ( '' === $slug ) {
			return $user_id;
		}

		$grant = Tokens::validate( $token, Endpoint::endpoint_url( $slug ), time() );

		if ( is_wp_error( $grant ) ) {
			self::$error = $grant;
			return $user_id;
		}

		$id = $grant['user_id'];
		if ( ! get_userdata( $id ) || ! ( is_user_member_of_blog( $id ) || is_super_admin( $id ) ) ) {
			self::$error = new WP_Error( Tokens::ERROR_INVALID, __( 'The access token is invalid or has expired.', 'shaped-kit' ), array( 'status' => 401 ) );
			return $user_id;
		}

		if ( ! user_can( $id, AuthorizePage::capability() ) ) {
			self::$error = new WP_Error( 'rest_forbidden', __( 'Your account can no longer connect AI apps on this site.', 'shaped-kit' ), array( 'status' => 403 ) );
			return $user_id;
		}

		if ( ! in_array( 'mcp', explode( ' ', $grant['scope'] ), true ) ) {
			self::$error = new WP_Error( 'insufficient_scope', __( 'The access token does not allow this request.', 'shaped-kit' ), array( 'status' => 403 ) );
			return $user_id;
		}

		LogListener::on_oauth_authenticated( (string) $grant['client_name'] );
		self::$route = '/' . $slug . '/mcp';

		return $id;
	}

	/**
	 * `rest_authentication_errors`: report a token failure, or confirm a token sign-in.
	 *
	 * A token is also refused when core dispatches the request to a route other than the endpoint the
	 * token was checked for, so no request shape can carry a token to another route.
	 *
	 * @param WP_Error|true|null $result Result from an earlier handler.
	 * @return WP_Error|true|null
	 */
	public static function check_errors( $result ) {
		if ( ! empty( $result ) ) {
			return $result;
		}

		// The REST server clears the cached "no user" before serving (class-wp-rest-server.php:295-307)
		// and nothing in core determines it again before this filter (:438); core's own cookie check does it
		// only at priority 100. Determine it now, so the token is read before its result is reported here.
		wp_get_current_user();

		if ( null !== self::$error ) {
			return self::$error;
		}

		if ( '' === self::$route ) {
			return $result;
		}

		$wp         = isset( $GLOBALS['wp'] ) ? $GLOBALS['wp'] : null;
		$dispatched = isset( $wp->query_vars['rest_route'] ) && is_string( $wp->query_vars['rest_route'] ) ? untrailingslashit( $wp->query_vars['rest_route'] ) : '';

		if ( self::$route !== $dispatched ) {
			wp_set_current_user( 0 );
			self::$route = '';
			self::$error = new WP_Error( Tokens::ERROR_INVALID, __( 'The access token is invalid or has expired.', 'shaped-kit' ), array( 'status' => 401 ) );
			return self::$error;
		}

		return true;
	}

	/**
	 * Our token from the Authorization header, or null when the header holds no `Bearer skat_` value. The
	 * scheme is case-insensitive (RFC 6750 §2.1, RFC 9110 §11.1). A value with our prefix is returned even
	 * when malformed, so it is refused rather than ignored.
	 *
	 * @return string|null
	 */
	private static function bearer_token() {
		// Recovered from other header names by TransportGuard at priority 1 (E25). Core reads the same two keys
		// (wp-includes/load.php:118).
		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A credential: sanitising could change it. Only matched against a pattern.
				$header = wp_unslash( $_SERVER[ $key ] );
				break;
			}
		}

		if ( 1 !== preg_match( '/^Bearer +(skat_\S*)\z/i', trim( $header ), $match ) ) {
			return null;
		}

		return $match[1];
	}
}
