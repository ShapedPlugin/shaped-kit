<?php
/**
 * The token and revocation routes: form body only, RFC 6749 §5.2 errors, `no-store` on every answer,
 * nothing while OAuth is off or the site-level lock is on, and the URLs the server metadata advertises (plan 4.3, RFC 7009).
 *
 * @package ShapedKit
 */

use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\WellKnown;
use ShapedKit\Rest\McpController;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress, through the REST server.
 */
final class OauthTokenRouteIntegrationTest extends WP_UnitTestCase {

	const CLIENT   = 'abc123';
	const REDIRECT = 'https://app.example/cb';
	const RESOURCE = 'https://site.example/wp-json/demo/mcp';
	const VERIFIER = 'verifier-0123456789-0123456789-0123456789-abc';
	const TOKEN    = '/shaped-kit/v1' . OauthController::TOKEN_ROUTE;
	const REVOKE   = '/shaped-kit/v1' . OauthController::REVOKE_ROUTE;

	/**
	 * Administrator who connects the app (refresh re-checks the user, PRD E326).
	 *
	 * @var int
	 */
	private $user = 0;

	/**
	 * Tables, site address, OAuth on, one client, `demo` switched on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		Schema::install();
		$this->user = self::factory()->user->create( array( 'role' => 'administrator' ) );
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

		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Drop the tables.
	 *
	 * @return void
	 */
	public function tear_down(): void {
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
	 * Run the real authorization and return a code.
	 *
	 * @return string
	 */
	private function code(): string {
		$pending = Authorization::request(
			array(
				'client_id'             => self::CLIENT,
				'redirect_uri'          => self::REDIRECT,
				'response_type'         => 'code',
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE fixture.
				'code_challenge_method' => 'S256',
				'resource'              => self::RESOURCE,
			),
			$this->user,
			time()
		);
		$result  = Authorization::decide( $pending['pending_id'], $this->user, true, '', time() );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );

		return $query['code'];
	}

	/**
	 * POST a form body to a route, as core builds it: parsed body params plus the raw body.
	 *
	 * @param string      $route   Route.
	 * @param array       $params  Body parameters.
	 * @param string|null $raw     Raw body, when it differs from the encoded parameters.
	 * @param array       $headers Request headers.
	 * @return WP_REST_Response
	 */
	private function post( string $route, array $params, ?string $raw = null, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( $params );
		$request->set_body( null === $raw ? http_build_query( $params ) : $raw );

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The parameters of a code exchange.
	 *
	 * @param string $code Code.
	 * @return array
	 */
	private function exchange( string $code ): array {
		return array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'code_verifier' => self::VERIFIER,
			'client_id'     => self::CLIENT,
			'redirect_uri'  => self::REDIRECT,
			'resource'      => self::RESOURCE,
		);
	}

	/**
	 * Assert an RFC 6749 §5.2 error answer, never cached.
	 *
	 * @param WP_REST_Response $response Answer.
	 * @param int              $status   Expected status.
	 * @param string           $error    Expected `error`.
	 * @param string           $label    Message.
	 * @return void
	 */
	private function assertOauthError( WP_REST_Response $response, int $status, string $error, string $label = '' ): void {
		$this->assertSame( $status, $response->get_status(), $label );
		$this->assertSame( $error, $response->get_data()['error'], $label );
		$this->assertSame( array( 'error', 'error_description' ), array_keys( $response->get_data() ), $label );
		$this->assertNoStore( $response );
	}

	/**
	 * Assert the cache headers of RFC 6749 §5.1.
	 *
	 * @param WP_REST_Response $response Answer.
	 * @return void
	 */
	private function assertNoStore( WP_REST_Response $response ): void {
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-cache', $response->get_headers()['Pragma'] );
	}

	/**
	 * The whole round trip through the routes: exchange, refresh, revoke, then the refresh token is dead.
	 *
	 * @return void
	 */
	public function test_exchange_refresh_and_revoke_through_the_routes(): void {
		$pair = $this->post( self::TOKEN, $this->exchange( $this->code() ) );

		$this->assertSame( 200, $pair->get_status() );
		$this->assertSame( array( 'access_token', 'token_type', 'expires_in', 'refresh_token', 'scope' ), array_keys( $pair->get_data() ) );
		$this->assertNoStore( $pair );

		$next = $this->post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $pair->get_data()['refresh_token'],
				'client_id'     => self::CLIENT,
			)
		);
		$this->assertSame( 200, $next->get_status() );
		$this->assertNoStore( $next );

		$revoked = $this->post(
			self::REVOKE,
			array(
				'token'     => $next->get_data()['refresh_token'],
				'client_id' => self::CLIENT,
			)
		);
		$this->assertSame( 200, $revoked->get_status() );
		$this->assertSame( array(), $revoked->get_data() );
		$this->assertNoStore( $revoked );

		$dead = $this->post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $next->get_data()['refresh_token'],
				'client_id'     => self::CLIENT,
			)
		);
		$this->assertOauthError( $dead, 400, 'invalid_grant' );
	}

	/**
	 * The metadata advertises exactly these routes.
	 *
	 * @return void
	 */
	public function test_the_advertised_urls_are_the_routes(): void {
		$metadata = WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server' );

		$this->assertSame( Endpoint::rest_url( McpController::REST_NAMESPACE . OauthController::TOKEN_ROUTE ), $metadata['token_endpoint'] );
		$this->assertSame( Endpoint::rest_url( McpController::REST_NAMESPACE . OauthController::REVOKE_ROUTE ), $metadata['revocation_endpoint'] );
	}

	/**
	 * Malformed requests get the §5.2 error they name.
	 *
	 * @return void
	 */
	public function test_malformed_requests(): void {
		$code = $this->code();
		$good = $this->exchange( $code );

		$this->assertOauthError( $this->post( self::TOKEN, array() ), 400, 'invalid_request', 'No grant type' );
		$this->assertOauthError( $this->post( self::TOKEN, array( 'grant_type' => array( 'refresh_token' ) ) ), 400, 'invalid_request', 'Array grant type' );
		$this->assertOauthError( $this->post( self::TOKEN, array( 'grant_type' => 'password' ) ), 400, 'unsupported_grant_type', 'Other grant type' );
		$this->assertOauthError( $this->post( self::TOKEN, array( 'grant_type' => 'client_credentials' ) ), 400, 'unsupported_grant_type', 'Client credentials' );
		$this->assertOauthError( $this->post( self::TOKEN, $good, http_build_query( $good ) . '&code=' . rawurlencode( $code ) ), 400, 'invalid_request', 'Repeated parameter' );
		$this->assertOauthError( $this->post( self::TOKEN, $good, http_build_query( $good ) . '&co%64e=x' ), 400, 'invalid_request', 'Repeated, encoded name' );
		$this->assertOauthError( $this->post( self::TOKEN, array_merge( $good, array( 'client_id' => 'nobody' ) ) ), 401, 'invalid_client', 'Unknown client' );

		// The code survived every refusal, and stray ampersands are not repeated parameters.
		$this->assertSame( 200, $this->post( self::TOKEN, $good, '&' . str_replace( '&', '&&', http_build_query( $good ) ) . '&' )->get_status() );
	}

	/**
	 * Parameters in the query string are not read: the body is the only source.
	 *
	 * @return void
	 */
	public function test_the_query_string_is_ignored(): void {
		$request = new WP_REST_Request( 'POST', self::TOKEN );
		$request->set_query_params( $this->exchange( $this->code() ) );

		$this->assertOauthError( rest_get_server()->dispatch( $request ), 400, 'invalid_request' );
		$this->assertSame( array(), $this->tokens() );
	}

	/**
	 * A client that tried header authentication gets 401 with a challenge for its scheme (§5.2).
	 *
	 * @return void
	 */
	public function test_header_authentication_gets_a_challenge(): void {
		$params   = array_merge( $this->exchange( $this->code() ), array( 'client_id' => 'nobody' ) );
		$response = $this->post( self::TOKEN, $params, null, array( 'Authorization' => 'Basic Zm9vOmJhcg==' ) );

		$this->assertOauthError( $response, 401, 'invalid_client' );
		$this->assertSame( 'Basic', $response->get_headers()['WWW-Authenticate'] );

		$plain = $this->post( self::TOKEN, $params );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $plain->get_headers() );

		$other = $this->post( self::TOKEN, array_merge( $params, array( 'client_id' => self::CLIENT, 'code' => str_repeat( 'A', 43 ) ) ), null, array( 'Authorization' => 'Bearer x' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertOauthError( $other, 400, 'invalid_grant', 'Only invalid_client gets the challenge' );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $other->get_headers() );

		$odd = $this->post( self::TOKEN, $params, null, array( 'Authorization' => 'Bad"Scheme x' ) );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $odd->get_headers() );
	}

	/**
	 * A Basic header alone is client authentication too (RFC 6749 §2.3.1), refused before the code is read, in
	 * any letter case, so the code still exchanges afterwards (review F6). Another scheme is not client
	 * authentication and is ignored.
	 *
	 * @return void
	 */
	public function test_a_basic_header_alone_is_refused_without_using_the_code(): void {
		$code = $this->code();

		foreach ( array( 'Basic ', 'basic ', 'BASIC ' ) as $scheme ) {
			$response = $this->post( self::TOKEN, $this->exchange( $code ), null, array( 'Authorization' => $scheme . base64_encode( self::CLIENT . ':' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic header fixture.
			$this->assertOauthError( $response, 401, 'invalid_client', $scheme );
			$this->assertSame( trim( $scheme ), $response->get_headers()['WWW-Authenticate'], $scheme );
		}
		$this->assertSame( array(), $this->tokens(), 'Nothing issued' );

		$pair = $this->post( self::TOKEN, $this->exchange( $code ), null, array( 'Authorization' => 'Bearer something' ) );
		$this->assertSame( 200, $pair->get_status(), 'The code was not used; another scheme is ignored' );

		$refresh = $this->post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $pair->get_data()['refresh_token'],
				'client_id'     => self::CLIENT,
			),
			null,
			array( 'Authorization' => 'Basic ' . base64_encode( self::CLIENT . ':' ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic header fixture.
		);
		$this->assertOauthError( $refresh, 401, 'invalid_client', 'Refresh' );
	}

	/**
	 * CIMD client-authentication fields are refused on exchange and refresh without consuming credentials.
	 *
	 * @return void
	 */
	public function test_client_authentication_fields_are_refused_on_token_requests(): void {
		$code = $this->code();

		foreach ( array( 'client_secret', 'client_assertion', 'client_assertion_type' ) as $field ) {
			$response = $this->post(
				self::TOKEN,
				array_merge( $this->exchange( $code ), array( $field => 'credential' ) )
			);

			$this->assertOauthError( $response, 401, 'invalid_client', $field );
			$this->assertArrayNotHasKey( 'WWW-Authenticate', $response->get_headers(), $field );
		}

		// A client that also tried header authentication gets the challenge for its scheme (RFC 6749 §5.2).
		$basic = $this->post(
			self::TOKEN,
			array_merge( $this->exchange( $code ), array( 'client_secret' => 'credential' ) ),
			null,
			array( 'Authorization' => 'Basic ' . base64_encode( 'client:secret' ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic header fixture.
		);
		$this->assertOauthError( $basic, 401, 'invalid_client' );
		$this->assertSame( 'Basic', $basic->get_headers()['WWW-Authenticate'] );

		// The refused requests left the code unused.
		$pair = $this->post( self::TOKEN, $this->exchange( $code ) );
		$this->assertSame( 200, $pair->get_status() );

		foreach ( array( 'client_secret', 'client_assertion', 'client_assertion_type' ) as $field ) {
			$response = $this->post(
				self::TOKEN,
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $pair->get_data()['refresh_token'],
					'client_id'     => self::CLIENT,
					$field          => array( 'credential' ),
				)
			);

			$this->assertOauthError( $response, 401, 'invalid_client', $field );
		}

		$valid = $this->post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $pair->get_data()['refresh_token'],
				'client_id'     => self::CLIENT,
			)
		);
		$this->assertSame( 200, $valid->get_status() );
		$this->assertNoStore( $valid );
	}

	/**
	 * Revocation stays tolerant of client-authentication fields: CIMD §5 covers token requests only, and
	 * RFC 7009 answers 200 whatever the token.
	 *
	 * @return void
	 */
	public function test_revocation_accepts_client_authentication_fields(): void {
		$pair = $this->post( self::TOKEN, $this->exchange( $this->code() ) );
		$this->assertSame( 200, $pair->get_status() );

		$revoked = $this->post(
			self::REVOKE,
			array(
				'token'                 => $pair->get_data()['refresh_token'],
				'client_id'             => self::CLIENT,
				'client_secret'         => 'credential',
				'client_assertion'      => 'credential',
				'client_assertion_type' => 'credential',
			)
		);
		$this->assertSame( 200, $revoked->get_status() );

		$refresh = $this->post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $pair->get_data()['refresh_token'],
				'client_id'     => self::CLIENT,
			)
		);
		$this->assertOauthError( $refresh, 400, 'invalid_grant' );
	}

	/**
	 * A database failure is 500 `server_error` at the token endpoint and 503 at revocation.
	 *
	 * @return void
	 */
	public function test_database_failures(): void {
		global $wpdb;

		$code  = $this->code();
		$table = Schema::tokens_table();
		$codes = Schema::codes_table();
		$break = static function ( $query ) use ( $table, $codes ) {
			return false !== strpos( $query, "FROM {$codes}" ) || false !== strpos( $query, "FROM {$table} t" ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$token  = $this->post( self::TOKEN, $this->exchange( $code ) );
		$revoke = $this->post(
			self::REVOKE,
			array(
				'token'     => 'skrt_' . str_repeat( 'A', 43 ),
				'client_id' => self::CLIENT,
			)
		);

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertOauthError( $token, 500, 'server_error' );
		$this->assertOauthError( $revoke, 503, 'server_error' );
	}

	/**
	 * A translated description holding characters §5.2 forbids is left out; the `error` stays.
	 *
	 * @return void
	 */
	public function test_a_description_outside_the_allowed_characters_is_left_out(): void {
		$translate = static function ( $translation, $text, $domain ) {
			return 'shaped-kit' === $domain ? 'Ungültig: "' . $text . '"' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		$response = $this->post( self::TOKEN, array_merge( $this->exchange( $this->code() ), array( 'code' => str_repeat( 'A', 43 ) ) ) );

		remove_filter( 'gettext', $translate, 10 );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( 'error' => 'invalid_grant' ), $response->get_data() );
	}

	/**
	 * Revocation: a missing or repeated token, or a missing client_id (RFC 7009 §5, review F7), is a bad
	 * request; an unknown token is 200.
	 *
	 * @return void
	 */
	public function test_revocation_answers(): void {
		$this->assertOauthError( $this->post( self::REVOKE, array() ), 400, 'invalid_request' );
		$this->assertOauthError( $this->post( self::REVOKE, array( 'token' => array( 'x' ) ) ), 400, 'invalid_request' );
		$this->assertOauthError( $this->post( self::REVOKE, array( 'token' => 'a' ), 'token=a&token=b' ), 400, 'invalid_request' );
		$this->assertOauthError( $this->post( self::REVOKE, array( 'token' => 'skrt_' . str_repeat( 'A', 43 ) ) ), 400, 'invalid_request', 'No client_id' );

		$unknown = $this->post(
			self::REVOKE,
			array(
				'token'           => 'skat_' . str_repeat( 'A', 43 ),
				'client_id'       => self::CLIENT,
				'token_type_hint' => 'nonsense',
			)
		);
		$this->assertSame( 200, $unknown->get_status() );
		$this->assertNoStore( $unknown );
	}

	/**
	 * With OAuth off both routes answer as if they did not exist and nothing is issued. Switching off
	 * revoked the code's grant, so switching on again does not bring it back (D-O12).
	 *
	 * @return void
	 */
	public function test_nothing_answers_while_oauth_is_off(): void {
		$code = $this->code();
		update_option( Endpoint::OPTION_ENABLED, '0' );

		foreach ( array( self::TOKEN, self::REVOKE ) as $route ) {
			$response = $this->post( $route, array_merge( $this->exchange( $code ), array( 'token' => 'x' ) ) );
			$this->assertSame( 404, $response->get_status(), $route );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $route );
		}

		$this->assertSame( array(), $this->tokens() );

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$again = $this->post( self::TOKEN, $this->exchange( $code ) );
		$this->assertSame( array( 400, 'invalid_grant' ), array( $again->get_status(), $again->get_data()['error'] ) );
	}

	/**
	 * The site-level lock (PRD E403, E405): while it is on the switch still reads on but OAuth is off, the
	 * token and revocation routes answer as if they did not exist, and nothing is issued, revoked or
	 * written. Removing it brings back the connection made before: its refresh token works again (K-4).
	 *
	 * @return void
	 */
	public function test_the_kill_switch_leaves_connections_dormant(): void {
		$pair    = $this->post( self::TOKEN, $this->exchange( $this->code() ) );
		$refresh = array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $pair->get_data()['refresh_token'],
			'client_id'     => self::CLIENT,
		);
		$this->assertSame( 200, $pair->get_status() );
		$tokens = $this->tokens();

		add_filter( KillSwitch::FILTER, '__return_true' );
		$this->assertTrue( Endpoint::switched_on() );
		$this->assertFalse( Endpoint::enabled() );

		foreach ( array( self::TOKEN, self::REVOKE ) as $route ) {
			$response = $this->post( $route, array_merge( $refresh, array( 'token' => $pair->get_data()['refresh_token'] ) ) );
			$this->assertSame( 404, $response->get_status(), $route );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $route );
		}

		$this->assertEquals( $tokens, $this->tokens(), 'nothing issued or deleted while locked' );
		$this->assertSame( '1', get_option( Endpoint::OPTION_ENABLED ), 'the switch option is never written' );

		remove_all_filters( KillSwitch::FILTER );
		$this->assertTrue( Endpoint::enabled() );
		$this->assertSame( 200, $this->post( self::TOKEN, $refresh )->get_status(), 'the connection made before the lock still works' );
	}

	/**
	 * Token rows.
	 *
	 * @return array
	 */
	private function tokens(): array {
		global $wpdb;

		$table = Schema::tokens_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return $wpdb->get_results( "SELECT id FROM {$table}" );
	}
}
