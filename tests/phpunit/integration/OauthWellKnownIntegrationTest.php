<?php
/**
 * OAuth discovery under `/.well-known/`: exact paths only, only while OAuth is on, built from stored
 * options, advertising only what is built, and writing nothing (plan 5.3).
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\BrowserDiscovery;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\WellKnown;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress.
 */
final class OauthWellKnownIntegrationTest extends WP_UnitTestCase {

	const AS_URI  = '/.well-known/oauth-authorization-server';
	const PRM_URI = '/.well-known/oauth-protected-resource/wp-json/demo/mcp';

	/**
	 * Saved server values.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * OAuth on, `demo` on and `offp` off.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->saved = $_SERVER;

		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'blogname', 'Shop' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
	}

	/**
	 * Restore server values.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_SERVER = $this->saved;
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
	 * The full server metadata, from stored options even when the request claims another host and scheme.
	 * Registration is advertised while open registration is on; metadata-document support always.
	 *
	 * @return void
	 */
	public function test_server_metadata_is_built_from_stored_options(): void {
		update_option( OauthController::OPEN_REGISTRATION_OPTION, '1' );
		update_option( 'siteurl', 'https://site.example/wp' );
		$_SERVER['HTTP_HOST'] = 'evil.example';

		$this->assertSame(
			array(
				'issuer'                                => 'https://site.example',
				'authorization_endpoint'                => 'https://site.example/wp/wp-admin/admin.php?page=shaped-kit-authorize',
				'token_endpoint'                        => 'https://site.example/wp-json/shaped-kit/v1/oauth/token',
				'revocation_endpoint'                   => 'https://site.example/wp-json/shaped-kit/v1/oauth/revoke',
				'registration_endpoint'                 => 'https://site.example/wp-json/shaped-kit/v1/oauth/register',
				'response_types_supported'              => array( 'code' ),
				'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
				'code_challenge_methods_supported'      => array( 'S256' ),
				'token_endpoint_auth_methods_supported' => array( 'none' ),
				'revocation_endpoint_auth_methods_supported' => array( 'none' ),
				'scopes_supported'                      => array( 'mcp', 'offline_access' ),
				'authorization_response_iss_parameter_supported' => true,
				'client_id_metadata_document_supported' => true,
			),
			WellKnown::answer( 'GET', self::AS_URI )
		);
	}

	/**
	 * The root path always names the origin, whatever the home path, and never carries the OpenID fields
	 * (RFC 8414 §3.3: the issuer is the one the URL was built from; plan O4.12 P4).
	 *
	 * @return void
	 */
	public function test_root_metadata_names_the_origin(): void {
		update_option( 'home', 'https://site.example/blog' );

		$root = WellKnown::answer( 'GET', self::AS_URI );

		$this->assertSame( 'https://site.example', $root['issuer'] );
		$this->assertSame( Endpoint::origin(), $root['issuer'] );
		$this->assertArrayNotHasKey( 'jwks_uri', $root );
	}

	/**
	 * Served end to end: both path-insertion forms name the issuer (the OpenID one with its fields), the root
	 * path still names the origin, and the REST OpenID form is the issuer with the OpenID Discovery 1.0 §4.1
	 * suffix appended (plan O4.12).
	 *
	 * @return void
	 */
	public function test_issuer_forms_are_served_with_the_issuer(): void {
		$issuer = 'https://site.example/wp-json/shaped-kit/v1/oauth';
		$this->assertSame( $issuer, Endpoint::issuer() );

		$oauth  = WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1/oauth' );
		$openid = WellKnown::answer( 'GET', '/.well-known/openid-configuration/wp-json/shaped-kit/v1/oauth' );

		$this->assertSame( WellKnown::server_metadata( $issuer, false ), $oauth );
		$this->assertSame( WellKnown::server_metadata( $issuer, true ), $openid );
		$this->assertSame( 'https://site.example', WellKnown::answer( 'GET', self::AS_URI )['issuer'] );
		$this->assertSame( $issuer . WellKnown::OIDC_PATH, OauthController::openid_url() );
	}

	/**
	 * The OpenID form is the OAuth document plus the three OpenID Discovery 1.0 §3 REQUIRED fields it lacks,
	 * names the issuer it is given, and never offers the `openid` scope (PRD E380).
	 *
	 * @return void
	 */
	public function test_openid_form_adds_only_the_required_fields(): void {
		$issuer = 'https://site.example/wp-json/shaped-kit/v1/oauth';
		$oauth  = WellKnown::server_metadata( $issuer, false );
		$openid = WellKnown::server_metadata( $issuer, true );

		$this->assertSame( $issuer, $oauth['issuer'] );
		$this->assertSame( $issuer, $openid['issuer'] );
		$this->assertArrayNotHasKey( 'jwks_uri', $oauth );
		$this->assertSame(
			$oauth + array(
				'jwks_uri'                              => 'https://site.example/wp-json/shaped-kit/v1/oauth/jwks',
				'subject_types_supported'               => array( 'public' ),
				'id_token_signing_alg_values_supported' => array( 'RS256' ),
			),
			$openid
		);
		$this->assertNotContains( 'openid', $openid['scopes_supported'] );
		$this->assertNull( WellKnown::server_metadata( '', true ), 'No issuer, no document.' );
	}

	/**
	 * The path-insertion forms are matched exactly for an issuer with a path, and an issuer without a path
	 * has none (MCP spec, "Authorization Server Metadata Discovery").
	 *
	 * @return void
	 */
	public function test_issuer_forms_are_matched_exactly(): void {
		$issuer = 'https://site.example/wp-json/shaped-kit/v1/oauth';

		$this->assertSame( 'oauth', WellKnown::issuer_form( '/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1/oauth', $issuer ) );
		$this->assertSame( 'openid', WellKnown::issuer_form( '/.well-known/openid-configuration/wp-json/shaped-kit/v1/oauth', $issuer ) );

		$others = array(
			'/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1/oauth/',
			'/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1/OAUTH',
			'/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1%2Foauth',
			'/.well-known/oauth-authorization-server/wp-json/shaped-kit/v1',
			'/.well-known/openid-configuration/wp-json/shaped-kit/v1/oauthx',
			'/wp-json/shaped-kit/v1/oauth/.well-known/openid-configuration',
			'/.well-known/oauth-authorization-server',
			'/.well-known/openid-configuration',
			'',
		);
		foreach ( $others as $path ) {
			$this->assertNull( WellKnown::issuer_form( $path, $issuer ), $path );
		}

		foreach ( array( 'https://site.example', 'https://site.example/', 'not a url' ) as $no_path ) {
			$this->assertNull( WellKnown::issuer_form( '/.well-known/oauth-authorization-server', $no_path ), $no_path );
			$this->assertNull( WellKnown::issuer_form( '/.well-known/openid-configuration', $no_path ), $no_path );
			$this->assertNull( WellKnown::issuer_form( '/.well-known/openid-configuration/', $no_path ), $no_path );
		}
	}

	/**
	 * Open registration off (the default) leaves `registration_endpoint` out and changes nothing else, so
	 * clients use client metadata documents (review F5, RFC 8414 §2).
	 *
	 * @return void
	 */
	public function test_registration_is_advertised_only_while_open_registration_is_on(): void {
		update_option( OauthController::OPEN_REGISTRATION_OPTION, '1' );
		$open = WellKnown::answer( 'GET', self::AS_URI );
		$this->assertSame( 'https://site.example/wp-json/shaped-kit/v1/oauth/register', $open['registration_endpoint'] );

		foreach ( array( null, '0', 'yes' ) as $value ) {
			if ( null === $value ) {
				delete_option( OauthController::OPEN_REGISTRATION_OPTION );
			} else {
				update_option( OauthController::OPEN_REGISTRATION_OPTION, $value );
			}

			$closed = WellKnown::answer( 'GET', self::AS_URI );
			$this->assertArrayNotHasKey( 'registration_endpoint', $closed, wp_json_encode( $value ) );
			unset( $open['registration_endpoint'] );
			$this->assertSame( $open, $closed, 'Everything else, order included, is unchanged.' );
			$this->assertTrue( $closed['client_id_metadata_document_supported'] );
		}
	}

	/**
	 * HEAD gets the same answer; a query string does not matter; other methods pass through.
	 *
	 * @return void
	 */
	public function test_methods(): void {
		$document = WellKnown::answer( 'GET', self::AS_URI );

		$this->assertIsArray( $document );
		$this->assertSame( $document, WellKnown::answer( 'HEAD', self::AS_URI ) );
		$this->assertSame( $document, WellKnown::answer( 'GET', self::AS_URI . '?x=1' ) );

		foreach ( array( 'POST', 'PUT', 'DELETE', 'OPTIONS', 'get', '' ) as $method ) {
			$this->assertNull( WellKnown::answer( $method, self::AS_URI ), $method );
			$this->assertNull( WellKnown::answer( $method, self::PRM_URI ), $method );
		}
	}

	/**
	 * Only the exact server metadata path is answered.
	 *
	 * @return void
	 */
	public function test_only_the_exact_server_path_is_answered(): void {
		$others = array(
			self::AS_URI . '/',
			self::AS_URI . '/blog',
			self::AS_URI . 'x',
			'/.well-known/OAUTH-authorization-server',
			'/.well-known/oauth-authorization-server%2F',
			'/%2Ewell-known/oauth-authorization-server',
			'/blog/.well-known/oauth-authorization-server',
			'/.well-known/openid-configuration',
			'/.well-known/openid-configuration/blog',
			'/.well-known/oauth-protected-resource',
			'/?rest_route=' . self::AS_URI,
			'',
		);

		foreach ( $others as $uri ) {
			$this->assertNull( WellKnown::answer( 'GET', $uri ), $uri );
		}
	}

	/**
	 * The path form of the protected resource document is the REST route's document, for the exact
	 * canonical endpoint path of a switched-on product only.
	 *
	 * @return void
	 */
	public function test_resource_metadata_matches_the_rest_route(): void {
		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'slug', 'demo' );
		$expected = OauthController::protected_resource( $request )->get_data();

		$this->assertSame( 'https://site.example/wp-json/demo/mcp', $expected['resource'] );
		$this->assertSame( $expected, WellKnown::answer( 'GET', self::PRM_URI ) );

		$others = array(
			'/.well-known/oauth-protected-resource/wp-json/offp/mcp',
			'/.well-known/oauth-protected-resource/wp-json/unknown/mcp',
			'/.well-known/oauth-protected-resource/index.php/wp-json/demo/mcp',
			'/.well-known/oauth-protected-resource/wp-json/demo/mcp/',
			'/.well-known/oauth-protected-resource/wp-json/demo/mcp/x',
			'/.well-known/oauth-protected-resource/wp-json/DEMO/mcp',
			'/.well-known/oauth-protected-resource/wp-json/demo%2Fmcp',
			'/.well-known/oauth-protected-resource/?rest_route=/demo/mcp',
			'/.well-known/oauth-protected-resource/',
			'/.well-known/oauth-protected-resource/wp-json//mcp',
		);

		foreach ( $others as $uri ) {
			$this->assertNull( WellKnown::answer( 'GET', $uri ), $uri );
		}
	}

	/**
	 * A changed REST prefix moves the resource path with it.
	 *
	 * @return void
	 */
	public function test_resource_path_follows_the_rest_prefix(): void {
		$prefix = static function () {
			return 'api';
		};
		add_filter( 'rest_url_prefix', $prefix );

		$document = WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/api/demo/mcp' );
		$old      = WellKnown::answer( 'GET', self::PRM_URI );

		remove_filter( 'rest_url_prefix', $prefix );

		$this->assertSame( 'https://site.example/api/demo/mcp', $document['resource'] );
		$this->assertNull( $old );
	}

	/**
	 * With OAuth off nothing is answered, so the site's own 404 handling applies.
	 *
	 * @return void
	 */
	public function test_nothing_is_answered_while_oauth_is_off(): void {
		foreach ( array( '0', '' ) as $value ) {
			update_option( Endpoint::OPTION_ENABLED, $value );
			$this->assertNull( WellKnown::answer( 'GET', self::AS_URI ) );
			$this->assertNull( WellKnown::answer( 'GET', self::PRM_URI ) );
		}
	}

	/**
	 * The browser credential opens both discovery forms while OAuth is off and records only answers served.
	 *
	 * @return void
	 */
	public function test_browser_discovery_credential_answers_and_records_the_discovery_chain(): void {
		$token = BrowserDiscovery::mint( 23 );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$this->assertTrue( BrowserDiscovery::passed( $token, 23, array() ) );
		$this->assertFalse( BrowserDiscovery::passed( $token, 23, array( 'as' ) ), 'Nothing is recorded before an answer.' );
		$this->assertIsArray( WellKnown::answer( 'GET', self::AS_URI ) );
		$this->assertIsArray( WellKnown::answer( 'GET', self::PRM_URI ) );
		$this->assertTrue( BrowserDiscovery::passed( $token, 23, array( 'as', 'prm:demo' ) ) );
		$this->assertFalse( BrowserDiscovery::passed( $token, 24, array( 'as' ) ), 'Bound to the user it was issued to.' );
		$this->assertNull( WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/other/mcp' ) );
		$this->assertFalse( BrowserDiscovery::passed( $token, 23, array( 'prm:other' ) ), 'An unanswered path records nothing.' );

		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = 'skdiscover_' . str_repeat( 'd', 32 );
		$this->assertNull( WellKnown::answer( 'GET', self::AS_URI ), 'Unknown credential.' );
		BrowserDiscovery::consume( $token );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		$this->assertNull( WellKnown::answer( 'GET', self::AS_URI ), 'Ended credential.' );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
	}

	/**
	 * A home or site URL without a host gives no server metadata rather than one with empty URLs.
	 *
	 * @return void
	 */
	public function test_a_broken_site_address_gives_no_metadata(): void {
		$broken = static function () {
			return 'not a url';
		};

		add_filter( 'pre_option_home', $broken );
		$this->assertNull( WellKnown::answer( 'GET', self::AS_URI ) );
		remove_filter( 'pre_option_home', $broken );

		add_filter( 'pre_option_siteurl', $broken );
		$this->assertNull( WellKnown::answer( 'GET', self::AS_URI ) );
		remove_filter( 'pre_option_siteurl', $broken );

		$this->assertIsArray( WellKnown::answer( 'GET', self::AS_URI ) );
	}

	/**
	 * Discovery runs no write query.
	 *
	 * @return void
	 */
	public function test_discovery_writes_nothing(): void {
		$writes = array();
		$spy    = static function ( $query ) use ( &$writes ) {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );

		WellKnown::answer( 'GET', self::AS_URI );
		WellKnown::answer( 'GET', self::PRM_URI );
		WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/unknown/mcp' );

		remove_filter( 'query', $spy );

		$this->assertSame( array(), $writes );
	}

	/**
	 * A request the Kit does not answer leaves the filter value as it was.
	 *
	 * @return void
	 */
	public function test_other_requests_pass_through_the_hook(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/.well-known/openid-configuration';

		$this->assertTrue( WellKnown::on_parse_request( true ) );
		$this->assertFalse( WellKnown::on_parse_request( false ) );

		$_SERVER['REQUEST_URI'] = array( self::AS_URI );
		$this->assertTrue( WellKnown::on_parse_request( true ) );

		$_SERVER['REQUEST_URI']    = self::AS_URI;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertTrue( WellKnown::on_parse_request( true ) );
	}
}
