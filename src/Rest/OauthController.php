<?php
/**
 * OAuth discovery for product endpoints: the protected resource metadata document (RFC 9728).
 *
 * A product endpoint's 401 names this document (TransportGuard). The client reads `resource` and the
 * authorization server from it, then signs in. The route is public by design: it is discovery, holds no
 * secret, writes nothing and calls nothing remote, because clients fetch it several times per connection.
 *
 * Verified sources (C1):
 * - register_rest_route(): wp-includes/rest-api.php (permission_callback required since 5.5).
 * - The site name is stored HTML-escaped (wp-includes/formatting.php:4998) and core decodes it for plain
 *   text the same way (wp-includes/functions.php:8332).
 *
 * @package ShapedKit
 */

namespace ShapedKit\Rest;

use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Oauth\Endpoint;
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
	}

	/**
	 * Register the metadata route.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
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
}
