<?php
/**
 * OAuth resource side: the on/off setting, each product endpoint's canonical URL, and which endpoint a
 * request is for.
 *
 * The canonical URL is the token audience (RFC 8707): a token is accepted only on the endpoint it was
 * issued for. It is built from the stored `home` option, never from the request, so a forged Host header
 * or an http/https switch cannot change it.
 *
 * Verified sources (C1):
 * - get_home_url() picks https whenever the current request is https (wp-includes/link-template.php:
 *   3471-3479), and rest_url() does the same (wp-includes/rest-api.php:561-566). Both depend on the
 *   request, so neither is used here. Products report their endpoint through rest_url().
 * - admin_url() is get_site_url( null, 'wp-admin/', 'admin' ) (wp-includes/link-template.php:3590), and
 *   the 'admin' scheme follows is_ssl() and force_ssl_admin() (link-template.php:3935-3936). So the
 *   wp-admin URL is built from the stored `siteurl` option instead, like the others from `home`.
 * - REST URL shapes: `{home}/{prefix}/…` and `{home}/index.php/{prefix}/…` (rewrite rules,
 *   wp-includes/rest-api.php:226-229), or `?rest_route=` on any URL. rest_get_url_prefix():
 *   rest-api.php:513 (`rest_url_prefix` filter).
 * - Which `rest_route` wins (wp-includes/class-wp.php:319-335): a POST value beats the query string,
 *   which beats the pretty path. So a request whose body carries `rest_route` can be dispatched to a route
 *   its URL does not show; such a request is never treated as an MCP endpoint.
 * - Core strips trailing slashes from the route (wp-includes/rest-api.php:488).
 * - is_ssl() reads only `$_SERVER['HTTPS']` and SERVER_PORT 443 (wp-includes/load.php:1699-1713). Behind a
 *   proxy that ends TLS, the site owner sets HTTPS in wp-config; a forwarded-protocol header is never read
 *   here, since any client can send one.
 * - Product MCP routes are `/{slug}/mcp` (templates/product-module/Server.php:39 and :334).
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Rest\McpController;
use ShapedKit\Rest\OauthController;

defined( 'ABSPATH' ) || exit;

/**
 * Class Endpoint
 */
final class Endpoint {

	/**
	 * Option holding the OAuth switch. Off unless it holds '1' (FR-S1).
	 */
	public const OPTION_ENABLED = 'shaped_kit_oauth_enabled';

	/**
	 * Is OAuth sign-in on for this request: switched on, both stored site addresses secure, and the request
	 * itself secure? An address changed to http after switching on stops every OAuth answer at once, so no
	 * http token endpoint is advertised and no token is accepted over http (review F1, PRD E267). A plain
	 * http request to an https site gets the same "off" answers, so no code, token or credential travels
	 * in the clear (RFC 6749 §3.2, §10.9).
	 *
	 * The site-level lock (KillSwitch) also turns every answer off. It never touches the switch option, so
	 * no grant is revoked and removing the lock brings back the earlier state (K-4).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return ! KillSwitch::active() && self::switched_on() && self::secure_site() && self::secure_request();
	}

	/**
	 * Did this request arrive over TLS, as far as WordPress can tell? Only required when a stored address
	 * is https: a site allowed on a loopback or local host over http has no TLS to require.
	 *
	 * @return bool
	 */
	public static function secure_request(): bool {
		if ( is_ssl() ) {
			return true;
		}

		foreach ( array( 'home', 'siteurl' ) as $option ) {
			if ( 'https' === strtolower( (string) wp_parse_url( (string) get_option( $option ), PHP_URL_SCHEME ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Does the switch option hold "on"? Read on its own only to change the switch itself.
	 *
	 * @return bool
	 */
	public static function switched_on(): bool {
		$value = get_option( self::OPTION_ENABLED, '' );

		return is_scalar( $value ) && '1' === (string) $value;
	}

	/**
	 * Are both stored addresses (`home` for the issuer and REST URLs, `siteurl` for the consent page)
	 * secure?
	 *
	 * @return bool
	 */
	public static function secure_site(): bool {
		$env = wp_get_environment_type();

		return self::secure_url( (string) get_option( 'home' ), $env ) && self::secure_url( (string) get_option( 'siteurl' ), $env );
	}

	/**
	 * Is this address https, a loopback host, or (only when the environment type is `local`) a host
	 * ending in `.local` or `.test`? Those two names are reserved for local networks and testing (RFC 6762,
	 * RFC 2606), so a public host can never be one.
	 *
	 * @param string $url Address.
	 * @param string $env Environment type, from wp_get_environment_type(), which caches its first answer
	 *                    (wp-includes/load.php:251-254).
	 * @return bool
	 */
	public static function secure_url( string $url, string $env ): bool {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );

		if ( 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) || Params::is_loopback_host( $host ) ) {
			return true;
		}

		return 'local' === $env && 1 === preg_match( '/\.(local|test)\z/', $host );
	}

	/**
	 * Canonical URL of a product's MCP endpoint: lower-case scheme and host from the stored home URL, the
	 * home path, the REST prefix, then `/{slug}/mcp`, with no trailing slash. Empty when the home URL has
	 * no scheme or host.
	 *
	 * @param string $slug Product slug.
	 * @return string
	 */
	public static function endpoint_url( string $slug ): string {
		return self::rest_url( $slug . '/mcp' );
	}

	/**
	 * The OAuth issuer: the Kit's OAuth path under the REST prefix, such as
	 * `https://example.com/wp-json/shaped-kit/v1/oauth`. With a path, the MCP spec ("Authorization Server
	 * Metadata Discovery") lets clients find the metadata at `{issuer}/.well-known/openid-configuration`,
	 * under the REST prefix, which a host that blocks root `/.well-known/` still passes (plan O4.12 P1,
	 * PRD E379). Empty when the home URL has no scheme or host.
	 *
	 * @return string
	 */
	public static function issuer(): string {
		return self::rest_url( McpController::REST_NAMESPACE . OauthController::ISSUER_PATH );
	}

	/**
	 * The stored home URL's origin (lower-case scheme and host, and the port), with no path. Root
	 * `/.well-known/` addresses are built from it: RFC 8414 §3.1 and RFC 9728 §3.1 insert the well-known
	 * segment between host and path. Empty when the home URL has no scheme or host.
	 *
	 * @return string
	 */
	public static function origin(): string {
		return self::parsed( 'home' )['origin'];
	}

	/**
	 * Pretty REST URL of a route, built like endpoint_url(). Empty when the home URL has no scheme or host.
	 *
	 * @param string $route Route without the REST prefix, such as `shaped-kit/v1/oauth/token`.
	 * @return string
	 */
	public static function rest_url( string $route ): string {
		$home = self::parsed( 'home' );

		if ( '' === $home['origin'] ) {
			return '';
		}

		return $home['origin'] . $home['path'] . '/' . self::prefix() . '/' . ltrim( $route, '/' );
	}

	/**
	 * URL of a wp-admin path from the stored site URL, which can differ from the home URL when WordPress
	 * lives in its own folder. Empty when the site URL has no scheme or host.
	 *
	 * @param string $path Path under wp-admin, such as `admin.php?page=shaped-kit-authorize`.
	 * @return string
	 */
	public static function admin_url( string $path ): string {
		$site = self::parsed( 'siteurl' );

		if ( '' === $site['origin'] ) {
			return '';
		}

		return $site['origin'] . $site['path'] . '/wp-admin/' . ltrim( $path, '/' );
	}

	/**
	 * Slug of the switched-on product whose MCP endpoint this request targets, or '' for any other
	 * request.
	 *
	 * Only core's own REST URL shapes count, and only the exact route `/{slug}/mcp`, so Kit routes
	 * (`/shaped-kit/…`), deeper routes and front-end pages never do. A route spelled in another letter case
	 * is refused: core would still serve it (it matches routes case-insensitively), but refusing only means
	 * the token is not used.
	 *
	 * @param string $uri  Request URI (path and query string).
	 * @param array  $post The request's POST fields.
	 * @return string
	 */
	public static function slug_from_request( string $uri, array $post ): string {
		if ( array_key_exists( 'rest_route', $post ) ) {
			return '';
		}

		$route = self::route_from_uri( $uri );

		// `\z`, not `$`: `$` also matches before a trailing newline (`%0A` in the URL).
		if ( 1 !== preg_match( '#^/([a-z0-9][a-z0-9_-]*)/mcp\z#', $route, $match ) ) {
			return '';
		}

		return self::is_live_product( $match[1] ) ? $match[1] : '';
	}

	/**
	 * Is a product with this slug registered and switched on?
	 *
	 * @param string $slug Product slug.
	 * @return bool
	 */
	public static function is_live_product( string $slug ): bool {
		foreach ( ProductRegistry::all() as $product ) {
			if ( $slug === $product['slug'] ) {
				return true === $product['enabled'];
			}
		}

		return false;
	}

	/**
	 * The REST route a URI is dispatched to, following core's precedence, or '' when it is not a REST URL.
	 *
	 * @param string $uri Request URI.
	 * @return string
	 */
	private static function route_from_uri( string $uri ): string {
		$parts = wp_parse_url( $uri );

		if ( ! is_array( $parts ) ) {
			return '';
		}

		// The query string beats the pretty path.
		if ( isset( $parts['query'] ) ) {
			$query = array();
			wp_parse_str( (string) $parts['query'], $query );

			if ( array_key_exists( 'rest_route', $query ) ) {
				return is_string( $query['rest_route'] ) ? untrailingslashit( $query['rest_route'] ) : '';
			}
		}

		// Not decoded: core matches the raw path first (wp-includes/class-wp.php:238), so `demo%2Fmcp` is
		// dispatched as that literal route, not as `/demo/mcp`.
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$home = self::parsed( 'home' )['path'];

		foreach ( array( $home . '/' . self::prefix() . '/', $home . '/index.php/' . self::prefix() . '/' ) as $base ) {
			if ( 0 === strpos( $path, $base ) ) {
				return untrailingslashit( '/' . substr( $path, strlen( $base ) ) );
			}
		}

		return '';
	}

	/**
	 * A stored URL option (`home` or `siteurl`) as an origin (`https://host[:port]`, lower case) and a path
	 * with no trailing slash.
	 *
	 * @param string $option Option name.
	 * @return array{origin:string,path:string}
	 */
	private static function parsed( string $option ): array {
		$parts = wp_parse_url( (string) get_option( $option ) );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return array(
				'origin' => '',
				'path'   => '',
			);
		}

		$origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return array(
			'origin' => $origin,
			'path'   => isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '',
		);
	}

	/**
	 * The REST URL prefix without slashes.
	 *
	 * @return string
	 */
	private static function prefix(): string {
		return trim( rest_get_url_prefix(), '/' );
	}
}
