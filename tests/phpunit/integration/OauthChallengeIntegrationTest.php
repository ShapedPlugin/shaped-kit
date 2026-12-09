<?php
/**
 * OAuth challenge: a product MCP endpoint's 401 tells the client where to sign in, only while OAuth is on
 * and only on a switched-on product's endpoint, with a metadata URL that never follows the request.
 *
 * Requests run through Spy_REST_Server::serve_request(), which records the headers core would send.
 * See OauthBearerIntegrationTest for why defining REST_REQUEST here is safe.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\BrowserDiscovery;
use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;

/**
 * Runs inside real WordPress.
 */
final class OauthChallengeIntegrationTest extends WP_UnitTestCase {

	const METADATA = 'https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/demo';

	/**
	 * Saved globals.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * Fresh tables, OAuth on, `demo` on and `offp` off, and the routes.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		$this->saved = $_SERVER;

		Schema::install();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
		BearerAuth::register();

		add_action( 'rest_api_init', array( $this, 'routes' ) );
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Restore globals and drop the tables (temporary in tests).
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rest_server;

		$_SERVER        = $this->saved;
		$wp_rest_server = null;
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		Schema::drop();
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
	 * Product MCP routes and a Kit route, each needing an administrator.
	 *
	 * @return void
	 */
	public function routes(): void {
		$route = array(
			'methods'             => array( 'GET', 'POST', 'DELETE' ),
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => static function () {
				return array( 'ok' => true );
			},
		);

		register_rest_route( 'demo', '/mcp', $route );
		register_rest_route( 'offp', '/mcp', $route );
		register_rest_route( 'shaped-kit/v1', '/probe', $route );
	}

	/**
	 * A live token for a fresh, completed grant.
	 *
	 * @param int    $user_id User.
	 * @param string $scope   Granted scope.
	 * @return string
	 */
	private function token( int $user_id, string $scope = 'mcp' ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'    => 'https://client.example/meta.json',
				'user_id'      => $user_id,
				'resource'     => Endpoint::endpoint_url( 'demo' ),
				'scope'        => $scope,
				'pending_id'   => wp_generate_password( 20, false ),
				'created_at'   => time() - 100,
				'activated_at' => time() - 90,
			)
		);

		return Tokens::issue_access( (int) $wpdb->insert_id, Endpoint::endpoint_url( 'demo' ), $scope, time() );
	}

	/**
	 * Serve one request and return its status and the headers core would send.
	 *
	 * @param string      $route  Route.
	 * @param string|null $auth   Authorization header, or null.
	 * @param string      $method HTTP method.
	 * @return array{status:int,headers:array}
	 */
	private function serve( string $route, $auth = null, string $method = 'POST' ): array {
		global $wp_rest_server;

		if ( ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}

		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/wp-json' . $route;
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		if ( null !== $auth ) {
			$_SERVER['HTTP_AUTHORIZATION'] = $auth;
		}
		$GLOBALS['wp_rest_application_password_status'] = null;
		$GLOBALS['wp_rest_auth_cookie']                 = false;
		$GLOBALS['wp']->query_vars['rest_route']        = $route;
		wp_set_current_user( 0 );

		$wp_rest_server->sent_headers = array();
		$wp_rest_server->serve_request( $route );

		return array(
			'status'  => (int) $wp_rest_server->status,
			'headers' => $wp_rest_server->sent_headers,
			'body'    => json_decode( (string) $wp_rest_server->sent_body, true ),
		);
	}

	/**
	 * An unauthenticated call gets 401 with the metadata URL and scope, never cached, for each method a
	 * client uses on the endpoint.
	 *
	 * @return void
	 */
	public function test_a_401_names_the_metadata_document(): void {
		foreach ( array( 'POST', 'GET', 'DELETE' ) as $method ) {
			$result = $this->serve( '/demo/mcp', null, $method );

			$this->assertSame( 401, $result['status'], $method );
			$this->assertSame( 'Bearer scope="mcp", resource_metadata="' . self::METADATA . '"', $result['headers']['WWW-Authenticate'], $method );
			$this->assertSame( 'no-store', $result['headers']['Cache-Control'], $method );
		}
	}

	/**
	 * A failed token adds invalid_token, so the client knows to sign in again.
	 *
	 * @return void
	 */
	public function test_a_bad_token_adds_invalid_token(): void {
		$result = $this->serve( '/demo/mcp', 'Bearer skat_' . str_repeat( 'a', 43 ) );

		$this->assertSame( 401, $result['status'] );
		$this->assertSame( 'Bearer error="invalid_token", scope="mcp", resource_metadata="' . self::METADATA . '"', $result['headers']['WWW-Authenticate'] );
	}

	/**
	 * A token without the scope gets 403 insufficient_scope; a 403 from the user's role gets no challenge,
	 * because signing in again would not help.
	 *
	 * @return void
	 */
	public function test_a_scope_403_is_challenged_and_a_role_403_is_not(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$result = $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $admin, 'mcp:read' ) );
		$this->assertSame( 403, $result['status'] );
		$this->assertSame( 'Bearer error="insufficient_scope", scope="mcp", resource_metadata="' . self::METADATA . '"', $result['headers']['WWW-Authenticate'] );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$result     = $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $subscriber ) );
		$this->assertSame( 403, $result['status'] );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'] );
	}

	/**
	 * No challenge on success, on a server error, on a preflight, on a Kit route, on a switched-off
	 * product, or while OAuth is off; the existing E25 hint is unchanged.
	 *
	 * @return void
	 */
	public function test_no_challenge_where_it_does_not_belong(): void {
		global $wpdb;

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $admin ) )['headers'], 'Success.' );

		$tokens = Schema::tokens_table();
		$break  = static function ( $query ) use ( $tokens ) {
			return str_replace( "FROM {$tokens}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $this->serve( '/demo/mcp', 'Bearer skat_' . str_repeat( 'b', 43 ) );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertSame( 500, $result['status'] );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'], 'Server error.' );

		$this->assertArrayNotHasKey( 'WWW-Authenticate', $this->serve( '/demo/mcp', null, 'OPTIONS' )['headers'], 'Preflight.' );

		foreach ( array( '/shaped-kit/v1/probe', '/offp/mcp' ) as $route ) {
			$result = $this->serve( $route );
			$this->assertSame( 401, $result['status'], $route );
			$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'], $route );
		}

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$result = $this->serve( '/demo/mcp' );
		$this->assertSame( 401, $result['status'] );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'], 'OAuth off.' );
		$this->assertArrayHasKey( 'host_config_hint', $result['body'], 'E25 hint unchanged.' );
	}

	/**
	 * A valid server self-check still receives the challenge while OAuth is off.
	 *
	 * @return void
	 */
	public function test_self_check_gets_a_challenge_while_oauth_is_off(): void {
		$token = 'skcheck_' . str_repeat( 'a', 32 );
		set_transient( 'shaped_kit_sc_' . hash( 'sha256', $token ), '1', 30 );
		$_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$result = $this->serve( '/demo/mcp' );

		$this->assertSame( 401, $result['status'] );
		$this->assertSame( 'Bearer scope="mcp", resource_metadata="' . self::METADATA . '"', $result['headers']['WWW-Authenticate'] );
		$this->assertSame( 'no-store', $result['headers']['Cache-Control'] );
		delete_transient( 'shaped_kit_sc_' . hash( 'sha256', $token ) );
	}

	/**
	 * The browser discovery credential gets only the challenge while OAuth is off; malformed or expired values do not.
	 *
	 * @return void
	 */
	public function test_browser_discovery_credential_gets_only_a_challenge_while_oauth_is_off(): void {
		$token = BrowserDiscovery::mint( 17 );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$result = $this->serve( '/demo/mcp' );
		$this->assertSame( 401, $result['status'] );
		$this->assertSame( 'Bearer scope="mcp", resource_metadata="' . self::METADATA . '"', $result['headers']['WWW-Authenticate'] );
		$this->assertSame( 'no-store', $result['headers']['Cache-Control'] );
		$this->assertStringContainsString( BrowserDiscovery::HEADER, $result['headers']['Vary'], 'A cache must not serve this answer to anyone else.' );
		$this->assertTrue( BrowserDiscovery::passed( $token, 17, array( 'mcp:demo' ) ) );
		$this->assertFalse( BrowserDiscovery::passed( $token, 17, array( 'mcp:demo', 'prm:demo' ) ), 'Only the answer served is recorded.' );

		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = 'skdiscover_' . str_repeat( 'b', 32 );
		$result = $this->serve( '/demo/mcp' );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'], 'Unknown credential.' );

		BrowserDiscovery::consume( $token );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		$result = $this->serve( '/demo/mcp' );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $result['headers'], 'Ended credential.' );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
	}

	/**
	 * The metadata URL comes from the stored home URL: a forged Host header or a plain-http request does
	 * not change it, and characters that could break the quoted header value are removed. (An http home
	 * turns OAuth off, review F1.)
	 *
	 * @return void
	 */
	public function test_the_metadata_url_ignores_the_request(): void {
		$_SERVER['HTTP_HOST']   = 'evil.example';
		$_SERVER['SERVER_NAME'] = 'evil.example';
		unset( $_SERVER['HTTPS'] );
		$_SERVER['SERVER_PORT'] = '80';

		$this->assertStringContainsString( 'resource_metadata="https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/demo"', $this->serve( '/demo/mcp' )['headers']['WWW-Authenticate'] );

		$quoted = static function () {
			return 'https://site.example/a"b\\c';
		};
		add_filter( 'pre_option_home', $quoted );
		$header = $this->serve( '/demo/mcp' )['headers']['WWW-Authenticate'];
		remove_filter( 'pre_option_home', $quoted );
		$this->assertSame( 'Bearer scope="mcp", resource_metadata="https://site.example/abc/wp-json/shaped-kit/v1/oauth/protected-resource/demo"', $header );
	}
}
