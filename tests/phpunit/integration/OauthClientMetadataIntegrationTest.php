<?php
/**
 * Client ID Metadata Document: URL rules, document checks, failure classes (O3-10), the pinned request's hooks and
 * the site-local cache. No test sends a request: the transport is answered before cURL, and each hook is called
 * directly with real cURL handles, as the template's media tests do.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\ClientMetadata;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\RemoteGuard;
use ShapedKit\Oauth\Schema;

/**
 * Runs inside real WordPress.
 */
final class OauthClientMetadataIntegrationTest extends WP_UnitTestCase {

	const NOW       = 1700000000;
	const CLIENT_ID = 'https://client.example/metadata.json';
	const PUBLIC_IP = '93.184.215.14';

	/**
	 * Requests seen by the transport stub.
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * Site-local tables and a site host that is not the metadata host.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		update_option( 'home', 'https://kit.example' );
		update_option( 'siteurl', 'https://kit.example' );
		$this->requests = array();
	}

	/**
	 * Drop the tables and any state left by a failed test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		ClientMetadata::hooks( false );
		ClientMetadata::end();
		remove_all_filters( 'pre_http_request' );
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * A document shaped like a real one that offers both a public and a key-based method.
	 *
	 * @param array $overrides Values to replace.
	 * @return array
	 */
	private function document( array $overrides = array() ): array {
		return array_merge(
			array(
				'client_id'                             => self::CLIENT_ID,
				'client_name'                           => "Example\u{202e} App",
				'redirect_uris'                         => array( 'https://app.example/callback' ),
				'token_endpoint_auth_methods_supported' => array( 'none', 'private_key_jwt' ),
				'token_endpoint_auth_method'            => 'private_key_jwt',
				'grant_types'                           => array( 'authorization_code', 'refresh_token', 'urn:example:jwt-bearer' ),
				'response_types'                        => array( 'code', 'token' ),
			),
			$overrides
		);
	}

	/**
	 * Call a private static method.
	 *
	 * @param string $method Method.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private function call_private( string $method, array $args ) {
		$reflection = new ReflectionMethod( ClientMetadata::class, $method );
		// Private members need setAccessible() before PHP 8.1; from 8.1 it does nothing.
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}

		return $reflection->invokeArgs( null, $args );
	}

	/**
	 * Answer every request before the transport, and record it.
	 *
	 * @param array|WP_Error $answer Answer.
	 * @return void
	 */
	private function answer_requests_with( $answer ): void {
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answer ) {
				unset( $pre );
				$this->requests[] = array(
					'args' => $args,
					'url'  => $url,
				);
				return $answer;
			},
			10,
			3
		);
	}

	/**
	 * Count client rows.
	 *
	 * @return int
	 */
	private function client_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test count against a constant table helper.
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients_table() );
	}

	/**
	 * Assert a document is refused with a code.
	 *
	 * @param array  $document Document.
	 * @param string $label    Label.
	 * @param string $code     Expected code.
	 * @return void
	 */
	private function assertRefused( array $document, string $label, string $code = 'invalid_client' ): void {
		$result = ClientMetadata::validate_document( self::CLIENT_ID, $document );
		$this->assertWPError( $result, $label );
		$this->assertSame( $code, $result->get_error_code(), $label );
	}

	/**
	 * CIMD §5: the list wins when present and must hold `none`; otherwise the single method must be `none`; neither
	 * present means `none`. A document like ChatGPT's (single private_key_jwt, list with none) is accepted.
	 *
	 * @return void
	 */
	public function test_auth_method_negotiation(): void {
		$result = ClientMetadata::validate_document( self::CLIENT_ID, $this->document() );
		$this->assertIsArray( $result );
		$this->assertSame( 'none', $result['token_endpoint_auth_method'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $result['grant_types'] );
		$this->assertSame( array( 'code' ), $result['response_types'] );
		$this->assertSame( 'Example App', $result['client_name'] );

		$list_wins = $this->document(
			array(
				'token_endpoint_auth_methods_supported' => array( 'none' ),
				'token_endpoint_auth_method'            => 'client_secret_basic',
			)
		);
		$this->assertIsArray( ClientMetadata::validate_document( self::CLIENT_ID, $list_wins ), 'The single method is read only without a list.' );

		$single_none = $this->document( array( 'token_endpoint_auth_method' => 'none' ) );
		unset( $single_none['token_endpoint_auth_methods_supported'] );
		$this->assertIsArray( ClientMetadata::validate_document( self::CLIENT_ID, $single_none ) );

		$neither = $this->document();
		unset( $neither['token_endpoint_auth_method'], $neither['token_endpoint_auth_methods_supported'] );
		$this->assertIsArray( ClientMetadata::validate_document( self::CLIENT_ID, $neither ) );

		$single_wrong = $this->document( array( 'token_endpoint_auth_method' => 'client_secret_basic' ) );
		unset( $single_wrong['token_endpoint_auth_methods_supported'] );
		$this->assertRefused( $single_wrong, 'single not none' );

		$single_array = $this->document( array( 'token_endpoint_auth_method' => array( 'none' ) ) );
		unset( $single_array['token_endpoint_auth_methods_supported'] );
		$this->assertRefused( $single_array, 'single as array' );

		$this->assertRefused( $this->document( array( 'token_endpoint_auth_methods_supported' => array( 'private_key_jwt' ) ) ), 'list without none' );
		$this->assertRefused( $this->document( array( 'token_endpoint_auth_methods_supported' => 'none' ) ), 'list as string' );
		$this->assertRefused( $this->document( array( 'token_endpoint_auth_methods_supported' => array( 'a' => 'none' ) ) ), 'list as object' );
	}

	/**
	 * O3-12: only client_id, client_name and redirect_uris are required. Omitted grant and response types take
	 * RFC 7591 §2's defaults; present ones are intersected with what the Kit supports.
	 *
	 * @return void
	 */
	public function test_a_minimal_document_takes_the_rfc_defaults(): void {
		$minimal = array(
			'client_id'     => self::CLIENT_ID,
			'client_name'   => 'Minimal',
			'redirect_uris' => array( 'https://app.example/callback' ),
		);

		$result = ClientMetadata::validate_document( self::CLIENT_ID, $minimal );
		$this->assertIsArray( $result );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $result['grant_types'] );
		$this->assertSame( array( 'code' ), $result['response_types'] );
		$this->assertSame( 'none', $result['token_endpoint_auth_method'] );
	}

	/**
	 * Required fields, list shapes and type intersections. A missing or different client_id is its own class, so
	 * the caller can revoke the client's grants (O3-10).
	 *
	 * @return void
	 */
	public function test_document_checks_and_the_mismatch_class(): void {
		$missing_id = $this->document();
		unset( $missing_id['client_id'] );
		$this->assertRefused( $missing_id, 'no client_id', ClientMetadata::ERROR_MISMATCH );
		$this->assertRefused( $this->document( array( 'client_id' => self::CLIENT_ID . '?x=1' ) ), 'other client_id', ClientMetadata::ERROR_MISMATCH );
		$this->assertRefused( $this->document( array( 'client_id' => 'https://Client.example/metadata.json' ) ), 'not byte-equal', ClientMetadata::ERROR_MISMATCH );

		foreach ( array( 'client_name', 'redirect_uris' ) as $key ) {
			$case = $this->document();
			unset( $case[ $key ] );
			$this->assertRefused( $case, "no {$key}" );
		}

		$this->assertRefused( $this->document( array( 'client_name' => array( 'x' ) ) ), 'name not text' );
		$this->assertRefused( $this->document( array( 'redirect_uris' => array() ) ), 'no redirect' );
		$this->assertRefused( $this->document( array( 'redirect_uris' => array( 'a' => 'https://app.example/callback' ) ) ), 'redirects as object' );
		$this->assertRefused( $this->document( array( 'redirect_uris' => array( 'https://app.example/callback', 'https://app.example/callback' ) ) ), 'duplicate' );
		$this->assertRefused( $this->document( array( 'redirect_uris' => array( array( 'https://app.example/callback' ) ) ) ), 'redirect not text' );
		$this->assertRefused( $this->document( array( 'redirect_uris' => array( 'http://app.example/callback' ) ) ), 'redirect over http' );
		$this->assertRefused(
			$this->document(
				array(
					'redirect_uris' => array_map(
						static function ( $i ) {
							return 'https://app' . $i . '.example/cb';
						},
						range( 0, 10 )
					),
				)
			),
			'eleven redirects'
		); // phpcs:ignore Generic.Functions.FunctionCallArgumentSpacing,Squiz.Functions.MultiLineFunctionDeclaration -- Short fixture.
		$this->assertIsArray(
			ClientMetadata::validate_document(
				self::CLIENT_ID,
				$this->document(
					array(
						'redirect_uris' => array_map(
							static function ( $i ) {
								return 'https://app' . $i . '.example/cb';
							},
							range( 1, 10 )
						),
					)
				)
			),
			'ten redirects'
		); // phpcs:ignore Generic.Functions.FunctionCallArgumentSpacing,Squiz.Functions.MultiLineFunctionDeclaration -- Short fixture.

		$this->assertRefused( $this->document( array( 'grant_types' => array( 'refresh_token' ) ) ), 'refresh only' );
		$this->assertRefused( $this->document( array( 'grant_types' => array( 'urn:example:other' ) ) ), 'nothing supported' );
		$this->assertRefused( $this->document( array( 'grant_types' => 'authorization_code' ) ), 'grants as string' );
		$this->assertRefused( $this->document( array( 'grant_types' => array( 'authorization_code', 7 ) ) ), 'grant not text' );
		$this->assertRefused( $this->document( array( 'response_types' => array( 'token' ) ) ), 'token response only' );
		$this->assertRefused( $this->document( array( 'client_secret' => 'never' ) ), 'shared secret' );
		$this->assertRefused( $this->document( array( 'client_secret_expires_at' => 0 ) ), 'secret expiry' );
		$this->assertWPError( ClientMetadata::validate_document( self::CLIENT_ID, 'text' ) );
	}

	/**
	 * CIMD §3 and O3-12: the URL is checked before DNS or HTTP; the string is never normalised.
	 *
	 * @return void
	 */
	public function test_client_url_rules(): void {
		$this->answer_requests_with( new WP_Error( 'http_request_failed', 'unused' ) );

		$refused = array(
			'root'            => array( 'https://client.example/', 'invalid_url' ),
			'no path'         => array( 'https://client.example', 'invalid_url' ),
			'dot segment'     => array( 'https://client.example/./metadata.json', 'invalid_url' ),
			'parent segment'  => array( 'https://client.example/a/../metadata.json', 'invalid_url' ),
			'ends in /.'      => array( 'https://client.example/a/.', 'invalid_url' ),
			'ends in /..'     => array( 'https://client.example/a/..', 'invalid_url' ),
			'fragment'        => array( 'https://client.example/metadata.json#x', 'invalid_url' ),
			'empty fragment'  => array( 'https://client.example/metadata.json#', 'invalid_url' ),
			'other port'      => array( 'https://client.example:8443/metadata.json', 'port_not_allowed' ),
			'over http'       => array( 'http://client.example/metadata.json', 'https_required' ),
			'own host'        => array( 'https://kit.example/metadata.json', 'own_site' ),
			'longer than 512' => array( 'https://client.example/' . str_repeat( 'a', 512 - 22 ), 'invalid_url' ),
		);

		foreach ( $refused as $label => $case ) {
			$result = ClientMetadata::fetch( $case[0], self::NOW );
			$this->assertWPError( $result, $label );
			$this->assertSame( $case[1], $result->get_error_code(), $label );
		}

		$this->assertSame( array(), $this->requests, 'Nothing was requested.' );

		$accepted = array(
			'query'             => 'https://client.example/metadata.json?version=1',
			'dot inside a name' => 'https://client.example/a./b..json',
			'exactly 512'       => 'https://client.example/' . str_repeat( 'a', 512 - 23 ),
		);
		$this->assertSame( 512, strlen( $accepted['exactly 512'] ) );
		foreach ( $accepted as $label => $url ) {
			$this->assertSame( $url, $this->call_private( 'check_client_url', array( $url ) )['url'], $label );
		}
	}

	/**
	 * A host that resolves to a private address is a refusal (terminal), not an outage; nothing is requested.
	 *
	 * @return void
	 */
	public function test_a_private_address_is_terminal_before_any_request(): void {
		$this->answer_requests_with( new WP_Error( 'http_request_failed', 'unused' ) );

		foreach ( array( 'https://10.0.0.5/metadata.json', 'https://127.0.0.1/metadata.json' ) as $url ) {
			$result = ClientMetadata::fetch( $url, self::NOW );
			$this->assertSame( 'invalid_client', $result->get_error_code(), $url );
		}

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * A site whose proxy would carry the request is refused with that reason.
	 *
	 * @return void
	 */
	public function test_a_proxy_that_would_carry_the_request_is_refused(): void {
		$proxy = new class() extends WP_HTTP_Proxy {
			/**
			 * A proxy is configured.
			 *
			 * @return bool
			 */
			public function is_enabled() {
				return true;
			}
		};

		$this->assertTrue( ClientMetadata::proxy_applies( self::CLIENT_ID, $proxy ) );
		$this->assertFalse( ClientMetadata::proxy_applies( self::CLIENT_ID ), 'This test site has none.' );

		add_filter( 'pre_http_send_through_proxy', '__return_false' );
		$this->assertFalse( ClientMetadata::proxy_applies( self::CLIENT_ID, $proxy ), 'A host the proxy is bypassed for is fine.' );
	}

	/**
	 * A response that never went through the pinned connection is thrown away, the request carries the CIMD limits,
	 * nothing is cached, and no listener stays behind.
	 *
	 * @return void
	 */
	public function test_an_unpinned_response_is_thrown_away(): void {
		$this->answer_requests_with(
			array(
				'headers'  => array( 'cache-control' => 'max-age=86400' ),
				'body'     => wp_json_encode( $this->document( array( 'client_id' => 'https://' . self::PUBLIC_IP . '/metadata.json' ) ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			)
		);
		add_filter(
			'http_request_args',
			static function ( $args ) {
				$args['redirection'] = 5;
				return $args;
			}
		);

		$result = ClientMetadata::fetch( 'https://' . self::PUBLIC_IP . '/metadata.json', self::NOW );

		$this->assertSame( 'transport_unsafe', $result->get_error_code() );
		$this->assertCount( 1, $this->requests );
		$args = $this->requests[0]['args'];
		$this->assertSame( 0, $args['redirection'], 'Another plugin cannot turn redirects back on.' );
		$this->assertGreaterThan( 0, $args['timeout'] );
		$this->assertLessThanOrEqual( ClientMetadata::TIMEOUT, $args['timeout'] );
		$this->assertSame( RemoteGuard::MAX_BYTES + 1, $args['limit_response_size'] );
		$this->assertSame( 'application/json', $args['headers']['Accept'] );
		$this->assertSame( 'identity', $args['headers']['Accept-Encoding'] );
		$this->assertSame( 0, $this->client_count() );
		$this->assertFalse( has_filter( 'http_request_args', array( ClientMetadata::class, 'request_args' ) ) );
		$this->assertFalse( has_action( 'http_api_curl', array( ClientMetadata::class, 'pin_request' ) ) );
		$this->assertFalse( has_action( 'requests-requests.before_request', array( ClientMetadata::class, 'enforce_tls' ) ) );
		$this->assertFalse( has_action( 'requests-requests.before_redirect', array( ClientMetadata::class, 'refuse_redirect' ) ) );
	}

	/**
	 * O3-10 classes from a finished request: a refusal wins, transport errors by cURL number and never with raw cURL
	 * text, then the pin, the status and the size.
	 *
	 * @return void
	 */
	public function test_failure_classes(): void {
		$pinned = array(
			'pinned'  => true,
			'refusal' => null,
		);
		$ok     = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{}',
		);

		$transport = array(
			'cURL error 63: Exceeded the maximum allowed file size (5120) from 10.0.0.5' => 'invalid_client',
			'cURL error 28: Operation timed out after 5001 milliseconds'                => ClientMetadata::ERROR_TRANSIENT,
			'cURL error 60: SSL certificate problem: certificate has expired'           => ClientMetadata::ERROR_TRANSIENT,
			'cURL error 7: Failed to connect to 10.0.0.5 port 443'                      => ClientMetadata::ERROR_TRANSIENT,
		);
		foreach ( $transport as $message => $code ) {
			$result = $this->call_private( 'outcome', array( new WP_Error( 'http_request_failed', $message ), $pinned ) );
			$this->assertSame( $code, $result->get_error_code(), $message );
			$this->assertStringNotContainsString( 'cURL', $result->get_error_message() );
			$this->assertStringNotContainsString( '10.0.0.5', $result->get_error_message() );
		}

		$statuses = array(
			429 => ClientMetadata::ERROR_TRANSIENT,
			500 => ClientMetadata::ERROR_TRANSIENT,
			503 => ClientMetadata::ERROR_TRANSIENT,
			301 => 'invalid_client',
			404 => 'invalid_client',
			410 => 'invalid_client',
			204 => 'invalid_client',
		);
		foreach ( $statuses as $status => $code ) {
			$response = array(
				'response' => array( 'code' => $status ),
				'body'     => '{}',
			);
			$this->assertSame( $code, $this->call_private( 'outcome', array( $response, $pinned ) )->get_error_code(), (string) $status );
		}

		$this->assertSame( 'transport_unsafe', $this->call_private( 'outcome', array( $ok, array( 'pinned' => false, 'refusal' => null ) ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short state.

		$at_cap = array(
			'response' => array( 'code' => 200 ),
			'body'     => str_repeat( 'a', RemoteGuard::MAX_BYTES ),
		);
		$this->assertSame( $at_cap['body'], $this->call_private( 'outcome', array( $at_cap, $pinned ) ) );
		$at_cap['body'] .= 'a';
		$this->assertSame( 'invalid_client', $this->call_private( 'outcome', array( $at_cap, $pinned ) )->get_error_code() );

		$refused            = $pinned;
		$refused['refusal'] = new WP_Error( 'unsafe_address', 'x' );
		$this->assertSame( 'unsafe_address', $this->call_private( 'outcome', array( $ok, $refused ) )->get_error_code(), 'A refusal wins over a 200.' );
		$this->assertSame( 'unsafe_address', $this->call_private( 'outcome', array( new WP_Error( 'http_request_failed', 'cURL error 7: x' ), $refused ) )->get_error_code(), 'A refusal wins over the exception it caused.' );
	}

	/**
	 * E308: Requests applies `verify` after the cURL hook (Curl.php:192-203), so certificate checks are restored at
	 * `requests.before_request`, through WordPress's own relay so the options change by reference.
	 *
	 * @return void
	 */
	public function test_certificate_checks_are_restored_for_our_request_only(): void {
		$relay = static function ( string $url, array $options ) {
			$headers = array();
			$data    = array();
			$type    = 'GET';
			$hooks   = new WP_HTTP_Requests_Hooks( $url, array() );
			$hooks->dispatch( 'requests.before_request', array( &$url, &$headers, &$data, &$type, &$options ) );

			return $options;
		};

		ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + 5 );
		ClientMetadata::hooks( true );
		try {
			$off = $relay(
				self::CLIENT_ID,
				array(
					'verify'     => false,
					'verifyname' => false,
				)
			);
			$own = $relay( self::CLIENT_ID, array( 'verify' => '/etc/site-ca.pem' ) );
			$not = $relay( 'https://other.example/x', array( 'verify' => false ) );
		} finally {
			ClientMetadata::hooks( false );
			ClientMetadata::end();
		}

		$this->assertSame( ABSPATH . WPINC . '/certificates/ca-bundle.crt', $off['verify'] );
		$this->assertTrue( $off['verifyname'] );
		$this->assertSame( '/etc/site-ca.pem', $own['verify'], 'A site\'s own CA bundle is kept.' );
		$this->assertTrue( $own['verifyname'] );
		$this->assertFalse( $not['verify'], 'Another request is left alone.' );
	}

	/**
	 * The cURL hook pins only our request, stops a hop to an unchecked host or over http, and stops a request with
	 * less than a second of the budget left (E307: the lookup spends from the same budget).
	 *
	 * @return void
	 */
	public function test_the_curl_hook_pins_our_request_and_stops_the_rest(): void {
		ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + 5 );
		ClientMetadata::pin_request( curl_init( self::CLIENT_ID ), array(), self::CLIENT_ID );
		$this->assertTrue( ClientMetadata::end()['pinned'] );

		ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + 5 );
		ClientMetadata::pin_request( curl_init( 'https://other.example/' ), array(), 'https://other.example/' );
		$this->assertFalse( ClientMetadata::end()['pinned'], 'Someone else\'s request is left alone.' );

		$stopped = array(
			'another host' => array( 'https://evil.example/metadata.json', 5, 'unsafe_address' ),
			'over http'    => array( 'http://client.example/metadata.json', 5, 'unsafe_address' ),
			'no time left' => array( self::CLIENT_ID, 0.5, ClientMetadata::ERROR_TRANSIENT ),
		);
		foreach ( $stopped as $label => $case ) {
			ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + $case[1] );
			try {
				ClientMetadata::pin_request( curl_init( $case[0] ), array(), self::CLIENT_ID );
				$this->fail( "{$label}: the request must be stopped." );
			} catch ( \WpOrg\Requests\Exception $e ) {
				$state = ClientMetadata::end();
				$this->assertFalse( $state['pinned'], $label );
				$this->assertSame( $case[2], $state['refusal']->get_error_code(), $label );
			}
		}
	}

	/**
	 * CIMD §6: a redirect is a terminal refusal; only our request has its redirects forced off.
	 *
	 * @return void
	 */
	public function test_redirects_are_refused(): void {
		ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + 5 );
		try {
			ClientMetadata::refuse_redirect( 'https://client.example/elsewhere.json' );
			$this->fail( 'A redirect must be refused.' );
		} catch ( \WpOrg\Requests\Exception $e ) {
			$this->assertSame( 'invalid_client', ClientMetadata::end()['refusal']->get_error_code() );
		}

		ClientMetadata::begin( self::CLIENT_ID, 'client.example', self::PUBLIC_IP, microtime( true ) + 5 );
		$this->assertSame( 0, ClientMetadata::request_args( array( 'redirection' => 5 ), self::CLIENT_ID )['redirection'] );
		$this->assertSame( 5, ClientMetadata::request_args( array( 'redirection' => 5 ), 'https://other.example/' )['redirection'] );
		ClientMetadata::end();
	}

	/**
	 * O3-2: max-age clamped to one hour..one day; no max-age means one hour.
	 *
	 * @return void
	 */
	public function test_cache_lifetime_boundaries(): void {
		$this->assertSame( ClientMetadata::CACHE_MIN, ClientMetadata::cache_lifetime( 'public, max-age=3599' ) );
		$this->assertSame( ClientMetadata::CACHE_MIN, ClientMetadata::cache_lifetime( 'max-age=3600' ) );
		$this->assertSame( 7200, ClientMetadata::cache_lifetime( 'max-age=7200' ) );
		$this->assertSame( ClientMetadata::CACHE_MAX, ClientMetadata::cache_lifetime( 'max-age=86400' ) );
		$this->assertSame( ClientMetadata::CACHE_MAX, ClientMetadata::cache_lifetime( 'max-age=86401' ) );
		$this->assertSame( ClientMetadata::CACHE_MIN, ClientMetadata::cache_lifetime( '' ) );
		$this->assertSame( ClientMetadata::CACHE_MIN, ClientMetadata::cache_lifetime( 'private, s-maxage=90000' ) );
		$this->assertSame( 7200, ClientMetadata::cache_lifetime( array( 'public', 'max-age=7200' ) ) );
	}

	/**
	 * Review R2-06: `no-store` and `no-cache` are kept only for the sign-in in progress, whatever max-age says,
	 * so the next authorization fetches the document again. Only whole directive names count.
	 *
	 * @return void
	 */
	public function test_no_store_and_no_cache_keep_the_document_for_one_sign_in(): void {
		$short = ClientMetadata::NO_STORE_LIFETIME;
		foreach ( array( 'no-store', 'no-cache', 'NO-STORE', 'public, max-age=7200, no-store', 'no-cache , max-age=86400', 'no-cache="set-cookie", max-age=7200' ) as $header ) {
			$this->assertSame( $short, ClientMetadata::cache_lifetime( $header ), $header );
		}
		$this->assertSame( $short, ClientMetadata::cache_lifetime( array( 'max-age=7200', 'no-store' ) ), 'Split header' );

		foreach ( array( 'x-no-store, max-age=7200', 'max-age=7200, no-storex', 'max-age=7200, no-transform' ) as $header ) {
			$this->assertSame( 7200, ClientMetadata::cache_lifetime( $header ), $header );
		}

		// Short enough that the next authorization fetches again (Clients::resolve() reuses a row only with
		// REFRESH_WINDOW left), long enough for a pending request and its code to reach the token endpoint.
		$this->assertLessThan( Clients::REFRESH_WINDOW, $short );
		$this->assertGreaterThan( Authorization::PENDING_TTL + Authorization::CODE_TTL, $short );
	}

	/**
	 * The upsert changes only the metadata columns and keeps authorization state; an expired lifetime stores
	 * nothing.
	 *
	 * @return void
	 */
	public function test_cache_upsert_keeps_authorization_state(): void {
		global $wpdb;

		$metadata                        = ClientMetadata::validate_document( self::CLIENT_ID, $this->document() );
		$metadata['metadata_expires_at'] = self::NOW;
		$this->assertWPError( ClientMetadata::cache( $metadata, self::NOW ) );
		$this->assertSame( 0, $this->client_count() );

		$metadata['metadata_expires_at'] = self::NOW + ClientMetadata::CACHE_MIN;
		$this->assertIsArray( ClientMetadata::cache( $metadata, self::NOW ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled fixture update.
		$wpdb->update( Schema::clients_table(), array( 'last_authorized_at' => self::NOW + 10 ), array( 'client_id' => self::CLIENT_ID ) );
		$updated                        = $metadata;
		$updated['client_name']         = 'Updated App';
		$updated['redirect_uris']       = array( 'https://app.example/new' );
		$updated['metadata_expires_at'] = self::NOW + ClientMetadata::CACHE_MAX;
		$this->assertIsArray( ClientMetadata::cache( $updated, self::NOW + 20 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Constant table helper; the value uses a placeholder.
		$query = $wpdb->prepare( 'SELECT client_name, type, redirect_uris, metadata_expires_at, last_authorized_at, created_at FROM ' . Schema::clients_table() . ' WHERE client_id = %s', self::CLIENT_ID );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$row = $wpdb->get_row( $query, ARRAY_A );
		$this->assertSame( 'Updated App', $row['client_name'] );
		$this->assertSame( Clients::TYPE_CIMD, $row['type'] );
		$this->assertSame( '["https:\/\/app.example\/new"]', $row['redirect_uris'] );
		$this->assertSame( (string) ( self::NOW + ClientMetadata::CACHE_MAX ), $row['metadata_expires_at'] );
		$this->assertSame( (string) ( self::NOW + 10 ), $row['last_authorized_at'] );
		$this->assertSame( (string) self::NOW, $row['created_at'] );
		$this->assertSame( 1, $this->client_count() );
	}
}
