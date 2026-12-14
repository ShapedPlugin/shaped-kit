<?php
/**
 * OAuth Bearer sign-in through core's real REST serving path: a token signs in only on its own live
 * endpoint, every failure is reported, and nothing else about authentication changes.
 *
 * Requests run through Spy_REST_Server::serve_request(), so core's cookie and nonce check, the cleared
 * "no user" cache and the route permission callbacks all run as on a live site.
 *
 * REST_REQUEST is defined by this class and stays defined for the rest of the process. Nothing in the Kit,
 * the adapter or the template reads it, and the CI suite passes with it defined from the start (run with an
 * auto_prepend_file, single site and multisite, 2026-12-04), so test order does not matter.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Audit\LogListener;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress.
 */
final class OauthBearerIntegrationTest extends WP_UnitTestCase {

	/**
	 * Saved globals.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * Administrator id.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * Fresh tables, OAuth on, products `demo` and `beta` on and `offp` off, and three routes.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		$this->saved = array(
			'server' => $_SERVER,
			'post'   => $_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore after the test.
		);

		Schema::install();
		LogListener::reset_state();
		delete_option( OauthController::CONNECT_CAPABILITY_OPTION );
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
		BearerAuth::register();

		add_action( 'rest_api_init', array( $this, 'routes' ) );
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Restore globals and drop the tables.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rest_server;

		$_SERVER        = $this->saved['server'];
		$_POST          = $this->saved['post'];
		$wp_rest_server = null;
		unset( $GLOBALS['wp']->query_vars['rest_route'], $GLOBALS['wp_rest_auth_cookie'] );
		delete_option( OauthController::CONNECT_CAPABILITY_OPTION );
		LogListener::reset_state();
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
		foreach ( array(
			'demo' => true,
			'beta' => true,
			'offp' => false,
		) as $slug => $on ) {
			$products[] = array(
				'slug'        => $slug,
				'name'        => $slug,
				'mcp_enabled' => $on,
			);
		}

		return $products;
	}

	/**
	 * A product MCP route per product and a Kit admin route, each needing the connection capability for this fixture.
	 *
	 * @return void
	 */
	public function routes(): void {
		$route = array(
			'methods'             => array( 'GET', 'POST', 'DELETE' ),
			'permission_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
			'callback'            => static function () {
				return array( 'user' => get_current_user_id() );
			},
		);

		foreach ( array( 'demo', 'beta', 'offp' ) as $slug ) {
			register_rest_route( $slug, '/mcp', $route );
		}
		register_rest_route( 'shaped-kit/v1', '/probe', $route );
	}

	/**
	 * A live token for a fresh, completed grant.
	 *
	 * @param int    $user_id User.
	 * @param string $slug    Product the token is for.
	 * @param string $scope   Granted scope.
	 * @return string
	 */
	private function token( int $user_id, string $slug = 'demo', string $scope = 'mcp' ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'    => 'https://client.example/meta.json',
				'client_name'  => 'Client',
				'user_id'      => $user_id,
				'resource'     => Endpoint::endpoint_url( $slug ),
				'scope'        => $scope,
				'pending_id'   => wp_generate_password( 20, false ),
				'created_at'   => time() - 100,
				'activated_at' => time() - 90,
			)
		);
		$token = Tokens::issue_access( (int) $wpdb->insert_id, Endpoint::endpoint_url( $slug ), $scope, time() );
		$this->assertIsString( $token );

		return $token;
	}

	/**
	 * Serve one REST request the way a live site does after WP::init() cached "no user".
	 *
	 * @param string      $route Route core dispatches.
	 * @param string|null $auth  Authorization header, or null for none.
	 * @param string|null $uri   Request URI; defaults to the pretty URL of the route.
	 * @param array       $post  POST fields.
	 * @param string      $key   Server key the header arrives under.
	 * @return array{status:int,code:string,user:int}
	 */
	private function serve( string $route, $auth, $uri = null, array $post = array(), string $key = 'HTTP_AUTHORIZATION' ): array {
		global $wp_rest_server;

		if ( ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = null === $uri ? '/wp-json' . $route : $uri;
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		if ( null !== $auth ) {
			$_SERVER[ $key ] = $auth;
		}
		$_POST = $post;
		// Core keeps these per request; an earlier test in the same process may have left them set.
		$GLOBALS['wp_rest_application_password_status'] = null;
		$GLOBALS['wp_rest_auth_cookie']                 = false;
		$GLOBALS['wp']->query_vars['rest_route']        = $route;
		wp_set_current_user( 0 );

		$wp_rest_server->serve_request( $route );
		$body = json_decode( (string) $wp_rest_server->sent_body, true );

		return array(
			'status' => (int) $wp_rest_server->status,
			'code'   => is_array( $body ) && isset( $body['code'] ) ? (string) $body['code'] : '',
			'user'   => is_array( $body ) && isset( $body['user'] ) ? (int) $body['user'] : get_current_user_id(),
		);
	}

	/**
	 * Outside a REST request a token is never read, as core does for Application Passwords. Runs first in
	 * this class, before serve() defines REST_REQUEST.
	 *
	 * @return void
	 */
	public function test_a_token_is_ignored_outside_a_rest_request(): void {
		$this->assertFalse( defined( 'REST_REQUEST' ), 'This test must run before REST_REQUEST is defined.' );

		$_SERVER['REQUEST_URI']        = '/wp-json/demo/mcp';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->token( $this->admin );

		$this->assertFalse( BearerAuth::authenticate( false ) );
		$this->assertNull( BearerAuth::error() );
	}

	/**
	 * A live token signs its user in on its endpoint, with no nonce, in every accepted header form.
	 *
	 * @return void
	 */
	public function test_a_live_token_signs_in_on_its_endpoint(): void {
		$token = $this->token( $this->admin );

		// A failed request before it leaves nothing behind for the next one.
		$this->assertSame( 'invalid_token', $this->serve( '/demo/mcp', 'Bearer skat_bad' )['code'] );
		$this->assertSame( '', LogListener::get_current_app_password_name() );
		$this->assertSame( array( 200, '', $this->admin ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $token ) ) );
		$this->assertSame( 'OAuth: Client', LogListener::get_current_app_password_name() );
		$this->assertSame( 200, $this->serve( '/demo/mcp', 'bearer  ' . $token . ' ' )['status'], 'Scheme is case-insensitive.' );

		$result = $this->serve( '/demo/mcp', 'Bearer ' . $token, null, array(), 'REDIRECT_HTTP_AUTHORIZATION' );
		$this->assertSame( 200, $result['status'], 'The header a CGI host moves is read too.' );
	}

	/**
	 * Changing the connection capability also stops an existing token on its next request.
	 *
	 * @return void
	 */
	public function test_existing_token_rechecks_the_connection_capability(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$token  = $this->token( $author );
		update_option( OauthController::CONNECT_CAPABILITY_OPTION, 'edit_posts' );

		$this->assertSame( 200, $this->serve( '/demo/mcp', 'Bearer ' . $token )['status'] );

		update_option( OauthController::CONNECT_CAPABILITY_OPTION, 'manage_options' );
		LogListener::reset_state();
		$result = $this->serve( '/demo/mcp', 'Bearer ' . $token );
		$this->assertSame( 403, $result['status'] );
		$this->assertSame( 'rest_forbidden', $result['code'] );
		$this->assertSame( '', LogListener::get_current_app_password_name(), 'A refused token is not attributed.' );
	}

	/**
	 * Token failures are reported as such: unknown or malformed tokens and a revoked grant give 401
	 * invalid_token, not a quiet anonymous request.
	 *
	 * @return void
	 */
	public function test_a_bad_token_is_an_invalid_token_error(): void {
		global $wpdb;

		foreach ( array( 'Bearer skat_' . str_repeat( 'a', 43 ), 'Bearer skat_short' ) as $header ) {
			$this->assertSame( array( 401, 'invalid_token', 0 ), array_values( $this->serve( '/demo/mcp', $header ) ), $header );
		}

		$token  = $this->token( $this->admin );
		$grants = Schema::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Disconnect the fixture grant.
		$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d", time() ) );
		$this->assertSame( 'invalid_token', $this->serve( '/demo/mcp', 'Bearer ' . $token )['code'] );
	}

	/**
	 * A token for one product is refused on another live product (audience).
	 *
	 * @return void
	 */
	public function test_a_token_is_refused_on_another_product(): void {
		$token = $this->token( $this->admin, 'demo' );

		$this->assertSame( array( 401, 'invalid_token', 0 ), array_values( $this->serve( '/beta/mcp', 'Bearer ' . $token ) ) );
	}

	/**
	 * On any route that is not a live product endpoint the token is not read at all: the request is
	 * anonymous. This covers the Kit's own admin routes and a switched-off product.
	 *
	 * @return void
	 */
	public function test_a_token_does_nothing_outside_live_endpoints(): void {
		$token = $this->token( $this->admin );

		foreach ( array( '/shaped-kit/v1/probe', '/offp/mcp' ) as $route ) {
			$this->assertSame( array( 401, 'rest_forbidden', 0 ), array_values( $this->serve( $route, 'Bearer ' . $token ) ), $route );
		}
	}

	/**
	 * A request whose URL shows the endpoint but which core dispatches elsewhere (a POST or query
	 * `rest_route`) never runs as the token's user.
	 *
	 * @return void
	 */
	public function test_a_token_cannot_be_steered_to_another_route(): void {
		$token = $this->token( $this->admin );

		// Query string beats the path, so the dispatched route differs from the one the URL maps to.
		$this->assertSame( array( 401, 'invalid_token', 0 ), array_values( $this->serve( '/shaped-kit/v1/probe', 'Bearer ' . $token, '/wp-json/demo/mcp' ) ) );

		// A POST rest_route beats the URL in core; such a request is never treated as an endpoint.
		$result = $this->serve( '/shaped-kit/v1/probe', 'Bearer ' . $token, '/wp-json/demo/mcp', array( 'rest_route' => '/shaped-kit/v1/probe' ) );
		$this->assertSame( array( 401, 'rest_forbidden', 0 ), array_values( $result ) );
	}

	/**
	 * A database failure while checking is a 500, so the app does not ask the user to sign in again.
	 *
	 * @return void
	 */
	public function test_a_database_failure_is_a_server_error(): void {
		global $wpdb;

		$token  = $this->token( $this->admin );
		$tokens = Schema::tokens_table();
		$break  = static function ( $query ) use ( $tokens ) {
			return str_replace( "FROM {$tokens}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$result = $this->serve( '/demo/mcp', 'Bearer ' . $token );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertSame( array( 500, 'oauth_server_error', 0 ), array_values( $result ) );
	}

	/**
	 * A token whose user was deleted, or who is no longer a member of this site, is invalid; a super
	 * admin who is not a member is accepted, as for connecting (D-O10).
	 *
	 * @return void
	 */
	public function test_the_tokens_user_must_still_belong_to_the_site(): void {
		$gone  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$token = $this->token( $gone );
		wp_delete_user( $gone );
		if ( is_multisite() ) {
			wpmu_delete_user( $gone );
		}
		$this->assertSame( array( 401, 'invalid_token', 0 ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $token ) ) );

		if ( ! is_multisite() ) {
			return;
		}

		$member = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$token  = $this->token( $member );
		remove_user_from_blog( $member, get_current_blog_id() );
		$this->assertSame( 'invalid_token', $this->serve( '/demo/mcp', 'Bearer ' . $token )['code'] );

		$super = self::factory()->user->create();
		grant_super_admin( $super );
		remove_user_from_blog( $super, get_current_blog_id() );
		$this->assertSame( array( 200, '', $super ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $super ) ) ) );
	}

	/**
	 * A token without the `mcp` scope is a 403 insufficient_scope.
	 *
	 * @return void
	 */
	public function test_a_token_without_the_mcp_scope_is_forbidden(): void {
		$token = $this->token( $this->admin, 'demo', 'mcp:read' );

		LogListener::reset_state();
		$this->assertSame( array( 403, 'insufficient_scope', 0 ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $token ) ) );
		$this->assertSame( '', LogListener::get_current_app_password_name(), 'A refused token is not attributed.' );
	}

	/**
	 * The user's role still decides: a subscriber's token is refused before the route runs.
	 *
	 * @return void
	 */
	public function test_the_users_role_still_applies(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( array( 403, 'rest_forbidden', 0 ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $subscriber ) ) ) );
	}

	/**
	 * Other authentication handlers keep their say: a site that blocks the REST API in an earlier handler
	 * stays blocked for a valid token, and a later handler sees the request as claimed (core's contract:
	 * a handler returns true when its method signed the request in).
	 *
	 * @return void
	 */
	public function test_other_authentication_handlers_keep_their_say(): void {
		$token = $this->token( $this->admin );
		$block = static function () {
			return new WP_Error( 'site_blocks_rest', 'Blocked.', array( 'status' => 403 ) );
		};
		add_filter( 'rest_authentication_errors', $block, 50 );
		$this->assertSame( 'site_blocks_rest', $this->serve( '/demo/mcp', 'Bearer ' . $token )['code'] );
		remove_filter( 'rest_authentication_errors', $block, 50 );

		$seen  = 'unset';
		$later = static function ( $result ) use ( &$seen ) {
			$seen = $result;
			return $result;
		};
		add_filter( 'rest_authentication_errors', $later, 95 );
		$this->serve( '/demo/mcp', 'Bearer ' . $token );
		remove_filter( 'rest_authentication_errors', $later, 95 );
		$this->assertTrue( $seen );
	}

	/**
	 * With OAuth off a token is ignored completely.
	 *
	 * @return void
	 */
	public function test_a_token_is_ignored_while_oauth_is_off(): void {
		$token = $this->token( $this->admin );
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$this->assertSame( array( 401, 'rest_forbidden', 0 ), array_values( $this->serve( '/demo/mcp', 'Bearer ' . $token ) ) );
	}

	/**
	 * Another plugin's Bearer sign-in keeps working, whether its filter runs before or after ours.
	 *
	 * @return void
	 */
	public function test_another_plugins_bearer_token_passes_through(): void {
		$admin   = $this->admin;
		$foreign = static function ( $user_id ) use ( $admin ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only, as a sign-in plugin would.
			$header = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) : '';
			return ( empty( $user_id ) && 'Bearer eyJ.foreign.jwt' === $header ) ? $admin : $user_id;
		};

		foreach ( array( 10, 30 ) as $priority ) {
			add_filter( 'determine_current_user', $foreign, $priority );
			$this->assertSame( array( 200, '', $admin ), array_values( $this->serve( '/demo/mcp', 'Bearer eyJ.foreign.jwt' ) ), "Priority {$priority}" );
			remove_filter( 'determine_current_user', $foreign, $priority );
		}
	}

	/**
	 * A user already signed in by cookie is left alone, as core does; without a nonce core then treats the
	 * request as anonymous, and the token is not used in its place.
	 *
	 * @return void
	 */
	public function test_a_cookie_user_is_not_replaced_by_the_token(): void {
		$cookie_user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cookie      = static function ( $user_id ) use ( $cookie_user ) {
			unset( $user_id );
			$GLOBALS['wp_rest_auth_cookie'] = true;
			return $cookie_user;
		};
		add_filter( 'determine_current_user', $cookie, 10 );

		$result = $this->serve( '/demo/mcp', 'Bearer ' . $this->token( $this->admin ) );

		remove_filter( 'determine_current_user', $cookie, 10 );
		$this->assertNotSame( $this->admin, $result['user'] );
		$this->assertSame( 401, $result['status'] );
	}
}
