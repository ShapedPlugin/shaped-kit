<?php
/**
 * The consent decision route: only a browser session of a user with the connect capability, only while
 * OAuth is on, only for the user's own pending request, answered with the URL to go to (plan 4.3, E273).
 *
 * @package ShapedKit
 */

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;

/**
 * Runs inside real WordPress, through the REST server.
 */
final class OauthDecisionIntegrationTest extends WP_UnitTestCase {

	const CLIENT   = 'abc123';
	const REDIRECT = 'https://app.example/cb';
	const DEMO     = 'https://site.example/wp-json/demo/mcp';
	const ROUTE    = '/shaped-kit/v1' . AuthorizePage::DECISION_ROUTE;

	/**
	 * Administrator who opens the requests.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * Tables, site address, OAuth on, one client, `demo` switched on, a signed-in administrator, no other
	 * authentication left over.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		Schema::install();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', self::CLIENT ),
				'client_id'      => self::CLIENT,
				'client_name'    => 'App',
				'type'           => Clients::TYPE_DCR,
				'redirect_uris'  => wp_json_encode( array( self::REDIRECT ) ),
				'created_at'     => time() - 100,
			)
		);

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		// Core keeps the uuid of the last Application Password sign-in in a global it never clears
		// (rest_application_password_collect_status(), rest-api.php:1215-1222); an earlier test may set it.
		unset( $GLOBALS['wp_rest_application_password_uuid'], $GLOBALS['wp_rest_auth_cookie'] );
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Drop the tables and clear the authentication globals.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['wp_rest_application_password_uuid'], $_SERVER['HTTP_X_WP_NONCE'] );
		$GLOBALS['wp_rest_server'] = null;
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * One switched-on product.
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

		return $products;
	}

	/**
	 * Open a pending request for a user and return its id.
	 *
	 * @param int $user_id User.
	 * @return string
	 */
	private function open( int $user_id ): string {
		$result = Authorization::request(
			array(
				'client_id'             => self::CLIENT,
				'redirect_uri'          => self::REDIRECT,
				'response_type'         => 'code',
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', 'verifier', true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE fixture.
				'code_challenge_method' => 'S256',
				'state'                 => 'st-1',
				'resource'              => self::DEMO,
			),
			$user_id,
			time()
		);

		$this->assertSame( 'consent', $result['type'] );

		return $result['pending_id'];
	}

	/**
	 * Send a decision through the REST server.
	 *
	 * @param array $body Body parameters.
	 * @return WP_REST_Response
	 */
	private function send( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The query of the redirect the answer names.
	 *
	 * @param WP_REST_Response $response Answer.
	 * @return array
	 */
	private function redirect_query( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status() );
		$url = $response->get_data()['redirect'];
		$this->assertStringStartsWith( self::REDIRECT . '?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}

	/**
	 * Allow answers with the app's redirect, carrying a code, the state and the issuer, never cached.
	 *
	 * @return void
	 */
	public function test_allow_answers_with_a_code_redirect(): void {
		$response = $this->send(
			array(
				'pending_id' => $this->open( $this->admin ),
				'allow'      => true,
			)
		);
		$query    = $this->redirect_query( $response );

		$this->assertSame( array( 'code', 'state', 'iss' ), array_keys( $query ) );
		$this->assertSame( 'st-1', $query['state'] );
		$this->assertSame( 'https://site.example/wp-json/shaped-kit/v1/oauth', $query['iss'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-referrer', $response->get_headers()['Referrer-Policy'] );
	}

	/**
	 * Deny, sent as a form value, answers with access_denied and no code.
	 *
	 * @return void
	 */
	public function test_deny_answers_with_access_denied(): void {
		$query = $this->redirect_query(
			$this->send(
				array(
					'pending_id' => $this->open( $this->admin ),
					'allow'      => 'false',
				)
			)
		);

		$this->assertSame( 'access_denied', $query['error'] );
		$this->assertArrayNotHasKey( 'code', $query );
	}

	/**
	 * A double click on Allow gets a code redirect both times; Deny after Allow is refused.
	 *
	 * @return void
	 */
	public function test_a_double_allow_gets_a_redirect_again(): void {
		$id    = $this->open( $this->admin );
		$first = $this->redirect_query( $this->send( array( 'pending_id' => $id, 'allow' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$again = $this->redirect_query( $this->send( array( 'pending_id' => $id, 'allow' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		$this->assertNotSame( $first['code'], $again['code'] );

		$deny = $this->send( array( 'pending_id' => $id, 'allow' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertSame( 400, $deny->get_status() );
		$this->assertSame( 'already_decided', $deny->get_data()['code'] );
	}

	/**
	 * Another administrator cannot decide a request someone else opened, and an unknown id is not found.
	 *
	 * @return void
	 */
	public function test_another_users_request_is_not_found(): void {
		$id = $this->open( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( $id, str_repeat( 'a', 32 ), 'not-an-id' ) as $pending_id ) {
			$response = $this->send( array( 'pending_id' => $pending_id, 'allow' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			$this->assertSame( 404, $response->get_status(), $pending_id );
			$this->assertSame( 'not_found', $response->get_data()['code'] );
		}

		$this->assertSame( 'pending', $this->status( $id ) );
	}

	/**
	 * With OAuth off the route answers as if it did not exist, and the row is left alone.
	 *
	 * @return void
	 */
	public function test_nothing_is_decided_while_oauth_is_off(): void {
		$id = $this->open( $this->admin );
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$response = $this->send( array( 'pending_id' => $id, 'allow' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		$this->assertSame( 'pending', $this->status( $id ) );
	}

	/**
	 * Signed out gets 401; a signed-in user without the capability gets 403; the filtered capability counts.
	 *
	 * @return void
	 */
	public function test_the_capability_is_required(): void {
		$id     = $this->open( $this->admin );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->send( array( 'pending_id' => $id, 'allow' => true ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->send( array( 'pending_id' => $id, 'allow' => true ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		wp_set_current_user( $this->admin );
		$strict = static function () {
			return 'no_one_has_this';
		};
		add_filter( 'shaped_kit/oauth_connect_capability', $strict );
		$this->assertSame( 403, $this->send( array( 'pending_id' => $id, 'allow' => true ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		remove_filter( 'shaped_kit/oauth_connect_capability', $strict );

		$this->assertSame( 'pending', $this->status( $id ) );
	}

	/**
	 * A request signed with an Application Password cannot decide, even an administrator's.
	 *
	 * @return void
	 */
	public function test_an_application_password_cannot_decide(): void {
		$id = $this->open( $this->admin );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();

		$response = $this->send( array( 'pending_id' => $id, 'allow' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pending', $this->status( $id ) );
	}

	/**
	 * Core's cookie check: no nonce is a signed-out request (401), a bad nonce is refused before the route
	 * runs, a valid one decides.
	 *
	 * @return void
	 */
	public function test_a_cookie_session_needs_the_rest_nonce(): void {
		$id                             = $this->open( $this->admin );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$body                           = array(
			'pending_id' => $id,
			'allow'      => true,
		);

		$this->assertTrue( rest_get_server()->check_authentication() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( 401, $this->send( $body )->get_status() );

		wp_set_current_user( $this->admin );
		$_SERVER['HTTP_X_WP_NONCE'] = 'bad';
		$error                      = rest_get_server()->check_authentication();
		$this->assertWPError( $error );
		$this->assertSame( 'rest_cookie_invalid_nonce', $error->get_error_code() );
		$this->assertSame( 'pending', $this->status( $id ) );

		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
		$this->assertTrue( rest_get_server()->check_authentication() );
		$this->assertArrayHasKey( 'code', $this->redirect_query( $this->send( $body ) ) );
	}

	/**
	 * Missing or malformed fields are refused by the route's schema before anything is read.
	 *
	 * @return void
	 */
	public function test_the_body_is_validated(): void {
		$id = $this->open( $this->admin );

		$bad = array(
			array( 'allow' => true ),
			array( 'pending_id' => $id ),
			array( 'pending_id' => $id, 'allow' => 'maybe' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			array( 'pending_id' => array( $id ), 'allow' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			array( 'pending_id' => str_repeat( 'a', 65 ), 'allow' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			array( 'pending_id' => $id, 'allow' => true, 'resource' => str_repeat( 'a', 513 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		);

		foreach ( $bad as $index => $body ) {
			$this->assertSame( 400, $this->send( $body )->get_status(), (string) $index );
		}

		$this->assertSame( 'pending', $this->status( $id ) );
	}

	/**
	 * Status of a pending row.
	 *
	 * @param string $id Pending id.
	 * @return string
	 */
	private function status( string $id ): string {
		global $wpdb;

		$table = Schema::pending_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read of the Kit's own table.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %s", $id ) );
	}
}
