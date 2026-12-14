<?php
/**
 * OAuth discovery: the protected resource metadata document names exactly the URL tokens are checked
 * against, exists only for switched-on products while OAuth is on, never follows the request and writes
 * nothing.
 *
 * See OauthBearerIntegrationTest for why defining REST_REQUEST here is safe.
 *
 * @package ShapedKit
 */

use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Oauth\BrowserDiscovery;
use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress.
 */
final class OauthProtectedResourceIntegrationTest extends WP_UnitTestCase {

	/**
	 * Saved server values.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * OAuth on, `demo` on and `offp` off, and the routes registered on a spy server.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		$this->saved = $_SERVER;

		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'blogname', 'Shop' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
		BearerAuth::register();
		OauthController::register();
		add_action( 'rest_api_init', array( $this, 'routes' ) );

		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Restore globals.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rest_server;

		$_SERVER        = $this->saved;
		$wp_rest_server = null;
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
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
			'name'        => 'Demo <b>Tool</b>',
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
	 * The product's MCP route, which answers 401 to anonymous calls.
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			'demo',
			'/mcp',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => '__return_true',
			)
		);
	}

	/**
	 * GET the metadata document for a slug, as an anonymous client.
	 *
	 * @param string $slug Product slug.
	 * @return WP_REST_Response
	 */
	private function get( string $slug ): WP_REST_Response {
		wp_set_current_user( 0 );

		return rest_do_request( new WP_REST_Request( 'GET', '/shaped-kit/v1/oauth/protected-resource/' . $slug ) );
	}

	/**
	 * The document for a live product, readable without signing in.
	 *
	 * @return void
	 */
	public function test_the_document_for_a_live_product(): void {
		$response = $this->get( 'demo' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'resource'                 => 'https://site.example/wp-json/demo/mcp',
				'authorization_servers'    => array( 'https://site.example/wp-json/shaped-kit/v1/oauth' ),
				'scopes_supported'         => array( 'mcp' ),
				'bearer_methods_supported' => array( 'header' ),
				'resource_name'            => 'Demo Tool on Shop',
			),
			$response->get_data()
		);
		$this->assertSame( Endpoint::endpoint_url( 'demo' ), $response->get_data()['resource'], 'The same string tokens are checked against.' );
		$this->assertSame( 'max-age=300', $response->get_headers()['Cache-Control'] );
	}

	/**
	 * The URL a product endpoint's 401 names really serves this document.
	 *
	 * @return void
	 */
	public function test_the_challenge_points_to_this_document(): void {
		global $wp_rest_server;

		if ( ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		$_SERVER['REQUEST_METHOD']               = 'POST';
		$_SERVER['REQUEST_URI']                  = '/wp-json/demo/mcp';
		$GLOBALS['wp']->query_vars['rest_route'] = '/demo/mcp';
		$GLOBALS['wp_rest_auth_cookie']          = false;
		wp_set_current_user( 0 );

		$wp_rest_server->serve_request( '/demo/mcp' );
		$this->assertSame( 1, preg_match( '/resource_metadata="https:\/\/site\.example\/wp-json(\/[^"]+)"/', $wp_rest_server->sent_headers['WWW-Authenticate'], $match ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', $match[1] ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Endpoint::endpoint_url( 'demo' ), $response->get_data()['resource'] );
	}

	/**
	 * Unknown, switched-off and wrongly spelled products get 404, and so does everything while OAuth is
	 * off.
	 *
	 * @return void
	 */
	public function test_404_where_there_is_no_live_endpoint(): void {
		foreach ( array( 'offp', 'unknown', 'DEMO' ) as $slug ) {
			$this->assertSame( 404, $this->get( $slug )->get_status(), $slug );
		}

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$this->assertSame( 404, $this->get( 'demo' )->get_status(), 'OAuth off.' );
	}

	/**
	 * A valid browser discovery credential opens only the metadata route while OAuth is off and records it.
	 *
	 * @return void
	 */
	public function test_browser_discovery_credential_opens_and_records_the_metadata_route(): void {
		$token = BrowserDiscovery::mint( 29 );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$response = $this->get( 'demo' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Endpoint::endpoint_url( 'demo' ), $response->get_data()['resource'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'], 'An answer given while OAuth is off is never cached.' );
		$this->assertStringContainsString( BrowserDiscovery::HEADER, $response->get_headers()['Vary'] );
		$this->assertTrue( BrowserDiscovery::passed( $token, 29, array( 'prm:demo' ) ) );

		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = 'skdiscover_' . str_repeat( 'f', 32 );
		$this->assertSame( 404, $this->get( 'demo' )->get_status(), 'Unknown credential.' );
		BrowserDiscovery::consume( $token );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
	}

	/**
	 * While the site-level lock is on a live discovery credential opens nothing and records nothing; once
	 * the lock is removed the same credential works (PRD E404).
	 *
	 * @return void
	 */
	public function test_the_kill_switch_closes_browser_discovery(): void {
		$token = BrowserDiscovery::mint( 29 );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );

		add_filter( KillSwitch::FILTER, '__return_true' );
		$this->assertFalse( BrowserDiscovery::allowed() );
		$this->assertSame( 404, $this->get( 'demo' )->get_status() );
		BrowserDiscovery::record( 'prm:demo' );
		$this->assertFalse( BrowserDiscovery::passed( $token, 29, array( 'prm:demo' ) ), 'nothing recorded while locked' );

		remove_all_filters( KillSwitch::FILTER );
		$this->assertSame( 200, $this->get( 'demo' )->get_status(), 'the credential was left alone' );
		BrowserDiscovery::consume( $token );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
	}

	/**
	 * The document follows the stored home URL, not the request: a forged Host or port changes nothing,
	 * and a port is kept in both URLs. (An http home or a plain-http request turns OAuth off, review F1.)
	 *
	 * @return void
	 */
	public function test_the_document_ignores_the_request(): void {
		$_SERVER['HTTP_HOST']   = 'evil.example';
		$_SERVER['SERVER_NAME'] = 'evil.example';
		$_SERVER['SERVER_PORT'] = '80';
		update_option( 'home', 'https://site.example:8443' );

		$data = $this->get( 'demo' )->get_data();

		$this->assertSame( 'https://site.example:8443/wp-json/demo/mcp', $data['resource'] );
		$this->assertSame( array( 'https://site.example:8443/wp-json/shaped-kit/v1/oauth' ), $data['authorization_servers'] );
	}

	/**
	 * The site name is plain text: entities decoded, tags and script contents removed.
	 *
	 * @return void
	 */
	public function test_the_name_is_plain_text(): void {
		update_option( 'blogname', 'A & B <script>x</script>' );

		$this->assertSame( 'Demo Tool on A & B', $this->get( 'demo' )->get_data()['resource_name'] );
	}

	/**
	 * Discovery writes nothing: clients fetch it several times per connection.
	 *
	 * @return void
	 */
	public function test_discovery_writes_nothing(): void {
		$writes = array();
		$watch  = static function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $watch );

		$this->get( 'demo' );
		$this->get( 'unknown' );

		remove_filter( 'query', $watch );
		$this->assertSame( array(), $writes );
	}
}
