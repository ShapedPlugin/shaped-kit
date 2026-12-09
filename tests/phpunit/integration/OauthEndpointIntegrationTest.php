<?php
/**
 * OAuth resource side: the switch is off unless set and while a stored address is not secure, the canonical
 * endpoint URL never follows the request, and only an exact product MCP route of a switched-on product
 * counts as an endpoint.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Endpoint;

/**
 * Runs inside real WordPress.
 */
final class OauthEndpointIntegrationTest extends WP_UnitTestCase {

	/**
	 * Server values changed by a test.
	 *
	 * @var array
	 */
	private $server = array();

	/**
	 * Register a switched-on product `demo` and a switched-off product `offp`.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->server = $_SERVER;
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
	}

	/**
	 * Restore the server values.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_SERVER = $this->server;
		parent::tear_down();
	}

	/**
	 * Products for the filter.
	 *
	 * @param array $products Entries so far.
	 * @return array
	 */
	public function products( $products ): array {
		$products[] = array(
			'slug'        => 'demo',
			'name'        => 'Demo',
			'mcp_enabled' => true,
		);
		$products[] = array(
			'slug'        => 'offp',
			'name'        => 'Off',
			'mcp_enabled' => false,
		);

		return $products;
	}

	/**
	 * The switch is on only for a stored '1' (or true, which is stored as '1').
	 *
	 * @return void
	 */
	public function test_the_switch_is_off_unless_set(): void {
		$this->assertFalse( Endpoint::enabled(), 'Off by default.' );

		foreach ( array( '0', '', 'yes', 'true', array( '1' ) ) as $value ) {
			update_option( Endpoint::OPTION_ENABLED, $value );
			$this->assertFalse( Endpoint::enabled(), wp_json_encode( $value ) );
		}

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$this->assertTrue( Endpoint::enabled() );

		update_option( Endpoint::OPTION_ENABLED, true );
		$this->assertTrue( Endpoint::enabled() );
	}

	/**
	 * A switched-on site whose `home` or `siteurl` turns http is off at once, and on again when both are
	 * secure; the switch option itself is left alone (review F1).
	 *
	 * @return void
	 */
	public function test_an_insecure_address_turns_oauth_off_without_touching_the_switch(): void {
		update_option( Endpoint::OPTION_ENABLED, '1' );

		foreach ( array( 'home', 'siteurl' ) as $option ) {
			update_option( $option, 'http://site.example' );
			$this->assertFalse( Endpoint::enabled(), $option );
			$this->assertTrue( Endpoint::switched_on(), $option );
			$this->assertFalse( Endpoint::secure_site(), $option );

			update_option( $option, 'https://site.example' );
			$this->assertTrue( Endpoint::enabled(), $option );
		}

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$this->assertTrue( Endpoint::secure_site() );
		$this->assertFalse( Endpoint::enabled(), 'A secure site alone is not on.' );
		$this->assertFalse( Endpoint::switched_on() );
	}

	/**
	 * Secure means https, a loopback host, or a `.local` / `.test` name, and the last only when the
	 * environment type is `local`; the name must end there, not merely contain it.
	 *
	 * @return void
	 */
	public function test_which_addresses_count_as_secure(): void {
		$secure = array( 'https://site.example', 'HTTPS://Site.Example:8443/blog', 'http://localhost:10003', 'http://127.0.0.1', 'http://[::1]:8080/' );
		foreach ( $secure as $url ) {
			$this->assertTrue( Endpoint::secure_url( $url, 'production' ), $url );
		}

		$local = array( 'http://smart-store.local', 'http://Smart-Store.LOCAL.', 'http://site.test' );
		foreach ( $local as $url ) {
			$this->assertTrue( Endpoint::secure_url( $url, 'local' ), $url );
			$this->assertFalse( Endpoint::secure_url( $url, 'development' ), $url );
		}

		$insecure = array( 'http://site.example', 'http://x.local.example.com', 'http://x.test.example', 'http://evil.example/.local', 'http://site.localhost', 'ftp://site.example', '//site.example', 'https://', '', 'not a url' );
		foreach ( $insecure as $url ) {
			$this->assertFalse( Endpoint::secure_url( $url, 'local' ), $url );
		}
	}

	/**
	 * The URL comes from the stored home URL in lower case, whatever host or scheme the request uses.
	 *
	 * @return void
	 */
	public function test_the_endpoint_url_ignores_the_request(): void {
		update_option( 'home', 'HTTPS://Site.Example/' );
		$_SERVER['HTTP_HOST']   = 'evil.example';
		$_SERVER['SERVER_NAME'] = 'evil.example';
		$_SERVER['HTTPS']       = 'off';

		$this->assertSame( 'https://site.example/wp-json/demo/mcp', Endpoint::endpoint_url( 'demo' ) );

		update_option( 'home', 'http://site.example' );
		$_SERVER['HTTPS'] = 'on';
		$this->assertSame( 'http://site.example/wp-json/demo/mcp', Endpoint::endpoint_url( 'demo' ), 'An https request does not change the stored scheme.' );

		// A filter or WP_HOME constant bypasses core's sanitising, so case is normalised here.
		$upper = static function () {
			return 'HTTPS://Site.Example';
		};
		add_filter( 'pre_option_home', $upper );
		$this->assertSame( 'https://site.example/wp-json/demo/mcp', Endpoint::endpoint_url( 'demo' ) );
		remove_filter( 'pre_option_home', $upper );
	}

	/**
	 * Port, home path and REST prefix are part of the URL; a home URL without a host gives no URL.
	 *
	 * @return void
	 */
	public function test_the_endpoint_url_keeps_port_path_and_prefix(): void {
		update_option( 'home', 'https://site.example:8443/blog/' );
		$this->assertSame( 'https://site.example:8443/blog/wp-json/demo/mcp', Endpoint::endpoint_url( 'demo' ) );

		$prefix = static function () {
			return 'api';
		};
		add_filter( 'rest_url_prefix', $prefix );
		$this->assertSame( 'https://site.example:8443/blog/api/demo/mcp', Endpoint::endpoint_url( 'demo' ) );
		remove_filter( 'rest_url_prefix', $prefix );

		// Core's sanitising refuses to store such a value, but a filter or constant can still supply it.
		$broken = static function () {
			return 'not a url';
		};
		add_filter( 'pre_option_home', $broken );
		$this->assertSame( '', Endpoint::endpoint_url( 'demo' ) );
		remove_filter( 'pre_option_home', $broken );
	}

	/**
	 * Every core URL shape for the demo endpoint maps to `demo`.
	 *
	 * @return void
	 */
	public function test_core_url_shapes_of_a_live_endpoint_are_recognised(): void {
		foreach ( array(
			'/wp-json/demo/mcp',
			'/wp-json/demo/mcp/',
			'/wp-json/demo/mcp?session=1',
			'/index.php/wp-json/demo/mcp',
			'/?rest_route=/demo/mcp',
			'/index.php?rest_route=%2Fdemo%2Fmcp',
			'/any/page/?rest_route=/demo/mcp/',
		) as $uri ) {
			$this->assertSame( 'demo', Endpoint::slug_from_request( $uri, array() ), $uri );
		}
	}

	/**
	 * Anything that is not exactly a live product's MCP route is not an endpoint: Kit routes, other
	 * routes, front-end pages, near-miss spellings and routes the request would really dispatch elsewhere.
	 *
	 * @return void
	 */
	public function test_other_requests_are_not_endpoints(): void {
		foreach ( array(
			'/wp-json/shaped-kit/v1/mcp/app-password',
			'/?rest_route=/shaped-kit/v1/mcp/app-password',
			'/wp-json/demo/mcp/extra',
			'/wp-json/demo/mcpx',
			'/wp-json/demo/mcp%0A',
			'/?rest_route=/demo/mcp%0A',
			'/wp-json/DEMO/mcp',
			'/wp-json/demo/MCP',
			'/wp-json/x/demo/mcp',
			'/?rest_route=x/demo/mcp',
			'/wp-json/demo%2Fmcp',
			'/wp-json/offp/mcp',
			'/wp-json/unknown/mcp',
			'/x/wp-json/demo/mcp',
			'/demo/mcp',
			'/',
			'',
			'/?rest_route=demo/mcp',
			'/?rest_route[]=/demo/mcp',
			// The query string beats the path, so this is served as the Kit route.
			'/wp-json/demo/mcp?rest_route=/shaped-kit/v1/mcp/app-password',
		) as $uri ) {
			$this->assertSame( '', Endpoint::slug_from_request( $uri, array() ), $uri );
		}
	}

	/**
	 * A POST `rest_route` beats the URL in core, so a request carrying one is never an endpoint, even
	 * when it names the same route.
	 *
	 * @return void
	 */
	public function test_a_post_rest_route_is_never_an_endpoint(): void {
		$this->assertSame( '', Endpoint::slug_from_request( '/wp-json/demo/mcp', array( 'rest_route' => '/shaped-kit/v1/mcp/app-password' ) ) );
		$this->assertSame( '', Endpoint::slug_from_request( '/wp-json/demo/mcp', array( 'rest_route' => '/demo/mcp' ) ) );
	}

	/**
	 * On a site in a subfolder, or with another REST prefix, only that site's real paths count.
	 *
	 * @return void
	 */
	public function test_home_path_and_prefix_are_respected(): void {
		update_option( 'home', 'https://site.example/blog' );
		$this->assertSame( 'demo', Endpoint::slug_from_request( '/blog/wp-json/demo/mcp', array() ) );
		$this->assertSame( '', Endpoint::slug_from_request( '/wp-json/demo/mcp', array() ) );

		update_option( 'home', 'https://site.example' );
		$prefix = static function () {
			return 'api';
		};
		add_filter( 'rest_url_prefix', $prefix );
		$this->assertSame( 'demo', Endpoint::slug_from_request( '/api/demo/mcp', array() ) );
		$this->assertSame( '', Endpoint::slug_from_request( '/wp-json/demo/mcp', array() ) );
		remove_filter( 'rest_url_prefix', $prefix );
	}

	/**
	 * The product's own switch decides, and a handler that fails counts as off.
	 *
	 * @return void
	 */
	public function test_the_products_own_switch_decides(): void {
		$this->assertTrue( Endpoint::is_live_product( 'demo' ) );
		$this->assertFalse( Endpoint::is_live_product( 'offp' ) );
		$this->assertFalse( Endpoint::is_live_product( 'unknown' ) );

		$handlers = static function ( $handlers ) {
			$handlers['demo'] = array(
				'get_enabled' => static function () {
					throw new RuntimeException( 'broken' );
				},
			);
			return $handlers;
		};
		add_filter( 'shaped_kit/mcp_toggle_handlers', $handlers );

		$this->assertFalse( Endpoint::is_live_product( 'demo' ) );
		$this->assertSame( '', Endpoint::slug_from_request( '/wp-json/demo/mcp', array() ) );
	}

	/**
	 * Issuer, origin and Kit REST URLs come from the stored home URL, never the request. The origin has no
	 * path even when home has one, since root well-known addresses are built from it; the issuer is the
	 * Kit's OAuth path under the REST prefix (plan O4.12 P1).
	 *
	 * @return void
	 */
	public function test_issuer_and_rest_urls_ignore_the_request(): void {
		update_option( 'home', 'HTTPS://Site.Example:8443/blog/' );
		$_SERVER['HTTP_HOST']   = 'evil.example';
		$_SERVER['SERVER_NAME'] = 'evil.example';
		$_SERVER['HTTPS']       = 'off';

		$this->assertSame( 'https://site.example:8443', Endpoint::origin() );
		$this->assertSame( 'https://site.example:8443/blog/wp-json/shaped-kit/v1/oauth', Endpoint::issuer() );
		$this->assertSame( 'https://site.example:8443/blog/wp-json/shaped-kit/v1/oauth/token', Endpoint::rest_url( 'shaped-kit/v1/oauth/token' ) );
		$this->assertSame( 'https://site.example:8443/blog/wp-json/shaped-kit/v1/oauth/token', Endpoint::rest_url( '/shaped-kit/v1/oauth/token' ) );

		$prefix = static function () {
			return 'api';
		};
		add_filter( 'rest_url_prefix', $prefix );
		$this->assertSame( 'https://site.example:8443/blog/api/shaped-kit/v1/oauth/token', Endpoint::rest_url( 'shaped-kit/v1/oauth/token' ) );
		$this->assertSame( 'https://site.example:8443/blog/api/shaped-kit/v1/oauth', Endpoint::issuer() );
		remove_filter( 'rest_url_prefix', $prefix );

		$broken = static function () {
			return 'not a url';
		};
		add_filter( 'pre_option_home', $broken );
		$this->assertSame( '', Endpoint::origin() );
		$this->assertSame( '', Endpoint::issuer() );
		$this->assertSame( '', Endpoint::rest_url( 'shaped-kit/v1/oauth/token' ) );
		remove_filter( 'pre_option_home', $broken );
	}

	/**
	 * The wp-admin URL follows the stored site URL, which may differ from home, and not the request: core's
	 * admin_url() would switch to https on an https request or under FORCE_SSL_ADMIN.
	 *
	 * @return void
	 */
	public function test_admin_url_uses_the_stored_site_url(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'HTTP://Site.Example/wp/' );
		$_SERVER['HTTP_HOST'] = 'evil.example';
		$_SERVER['HTTPS']     = 'on';

		$this->assertSame( 'http://site.example/wp/wp-admin/admin.php?page=shaped-kit-authorize', Endpoint::admin_url( 'admin.php?page=shaped-kit-authorize' ) );
		$this->assertSame( 'http://site.example/wp/wp-admin/admin.php?page=x', Endpoint::admin_url( '/admin.php?page=x' ) );

		$broken = static function () {
			return '';
		};
		add_filter( 'pre_option_siteurl', $broken );
		$this->assertSame( '', Endpoint::admin_url( 'admin.php?page=shaped-kit-authorize' ) );
		remove_filter( 'pre_option_siteurl', $broken );
	}
}
