<?php
/**
 * OAuth lifecycle: what loading, activating and uninstalling the plugin do for OAuth, and the exact list of
 * OAuth routes (so a change cannot add one quietly).
 *
 * @package ShapedKit
 */

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Oauth\AttemptTrace;
use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Oauth\BrowserDiscovery;
use ShapedKit\Oauth\Cleanup;
use ShapedKit\Oauth\ConnectEmail;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Lifecycle;
use ShapedKit\Oauth\Policy;
use ShapedKit\Oauth\Registration;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\WellKnown;
use ShapedKit\Rest\McpController;
use ShapedKit\Rest\OauthController;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

/**
 * Runs inside real WordPress with the plugin loaded as on a live site.
 */
final class OauthLifecycleIntegrationTest extends WP_UnitTestCase {

	/**
	 * Options changed by the settings fixture.
	 *
	 * @var array<string,mixed>
	 */
	private $site_options = array();

	/**
	 * Answer for a self-check request sent with the foreign Host header.
	 *
	 * @var array
	 */
	private $spoofed = array();

	/**
	 * Save site URL options before the settings tests alter them.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'home', 'siteurl', 'permalink_structure' ) as $option ) {
			$this->site_options[ $option ] = get_option( $option, '__shaped_kit_missing__' );
		}
	}

	/**
	 * Reset the REST server so routes are registered from the plugin's own hooks.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$GLOBALS['wp_rest_auth_cookie'] = false;
		wp_set_current_user( 0 );
		foreach ( $this->site_options as $option => $value ) {
			if ( '__shaped_kit_missing__' === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		delete_option( Policy::OPTION );
		delete_option( OauthController::CONNECT_CAPABILITY_OPTION );
		$GLOBALS['wp_rest_server'] = null;
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Does a table exist on the current site?
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function exists( string $table ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the schema.
		$columns = $wpdb->get_col( "DESCRIBE {$table}", 0 );
		$wpdb->suppress_errors( $suppress );

		return ! empty( $columns );
	}

	/**
	 * Loading the plugin registers the Bearer filters where core's Application Password ones sit, the
	 * table upgrade on every request, discovery, the consent page, the events that end connections and the
	 * daily cleanup.
	 *
	 * @return void
	 */
	public function test_loading_the_plugin_wires_oauth(): void {
		$this->assertSame( 20, has_filter( 'determine_current_user', array( BearerAuth::class, 'authenticate' ) ) );
		$this->assertSame( 90, has_filter( 'rest_authentication_errors', array( BearerAuth::class, 'check_errors' ) ) );
		$this->assertSame( 10, has_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) ) );
		$this->assertSame( 10, has_filter( 'do_parse_request', array( WellKnown::class, 'on_parse_request' ) ) );
		$this->assertSame( 20, has_filter( 'rest_post_dispatch', array( AttemptTrace::class, 'on_rest_post_dispatch' ) ) );
		$this->assertSame( 10, has_action( 'admin_menu', array( AuthorizePage::class, 'add_page' ) ) );
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', array( AuthorizePage::class, 'enqueue' ) ) );
		$this->assertSame( 10, has_action( 'deleted_user', array( Lifecycle::class, 'revoke_user' ) ) );
		$this->assertSame( 10, has_action( 'wp_set_password', array( Lifecycle::class, 'on_password_set' ) ) );
		$this->assertSame( 10, has_action( 'update_option_' . Endpoint::OPTION_ENABLED, array( Lifecycle::class, 'on_switch_changed' ) ) );
		$this->assertSame( 10, has_action( 'init', array( Cleanup::class, 'register' ) ) );
		$this->assertSame( 10, has_action( Cleanup::CRON_HOOK, array( Cleanup::class, 'run' ) ) );
		$this->assertSame( 10, has_action( ConnectEmail::CRON_HOOK, array( ConnectEmail::class, 'send' ) ) );
		$this->assertSame( 10, has_action( 'rest_api_init', array( OauthController::class, 'register_routes' ) ) );
		$this->assertFalse( Endpoint::enabled(), 'OAuth is off on a fresh site (FR-S1).' );
	}

	/**
	 * Deactivating the plugin removes the cleanup schedule; the tables and connections stay (plan 4.7).
	 *
	 * @return void
	 */
	public function test_deactivation_removes_the_cleanup_schedule(): void {
		Schema::install();
		Cleanup::register();
		ConnectEmail::schedule( 1, 'https://app.example/cb' );
		$this->assertNotFalse( wp_next_scheduled( Cleanup::CRON_HOOK ) );

		do_action( 'deactivate_' . plugin_basename( SHAPED_KIT_FILE ), false );

		$this->assertFalse( wp_next_scheduled( Cleanup::CRON_HOOK ) );
		$this->assertFalse( wp_next_scheduled( ConnectEmail::CRON_HOOK, array( 1, 'app.example' ) ), 'Unsent emails are dropped.' );
		$this->assertTrue( $this->exists( Schema::grants_table() ) );
	}

	/**
	 * Activating the plugin creates both tables.
	 *
	 * @return void
	 */
	public function test_activation_creates_the_tables(): void {
		$this->assertFalse( $this->exists( Schema::grants_table() ) );

		do_action( 'activate_' . plugin_basename( SHAPED_KIT_FILE ), false );

		$this->assertTrue( $this->exists( Schema::grants_table() ) );
		$this->assertTrue( $this->exists( Schema::tokens_table() ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
	}

	/**
	 * Uninstall removes every OAuth table and option on every site, so no connection or token outlives the
	 * plugin.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_oauth_from_every_site(): void {
		$sites = array( get_current_blog_id() );
		if ( is_multisite() ) {
			$sites[] = self::factory()->blog->create();
		}

		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			Schema::install();
			update_option( Endpoint::OPTION_ENABLED, '1' );
			update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ONLY ) );
			update_option( OauthController::CONNECT_CAPABILITY_OPTION, 'edit_posts' );
			update_option( OauthController::CHECKS_SKIPPED_OPTION, '1' );
			update_option( OauthController::OPEN_REGISTRATION_OPTION, '1' );
			update_option( Registration::REFUSED_OPTION, array( 'at' => time(), 'reason' => 'pool_full' ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			update_option( Registration::RATE_OPTION, array( 'abc' => array( 'count' => 1, 'start' => time() ) ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			set_transient( Registration::RATE_PREFIX . 'abc', array( 'count' => 1, 'start' => time() ), 600 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			BrowserDiscovery::mint( 1 );
			Cleanup::register();
			ConnectEmail::schedule( 1, 'https://app.example/cb' );
			foreach ( AttemptTrace::STEPS as $step ) {
				update_option( AttemptTrace::PREFIX . $step, time(), false );
			}
			$this->assertTrue( $this->exists( Schema::tokens_table() ), "Site {$site} has the tables before uninstall." );
			$this->assertNotFalse( wp_next_scheduled( Cleanup::CRON_HOOK ), "Site {$site} has the cleanup before uninstall." );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		require SHAPED_KIT_DIR . 'uninstall.php';

		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			$left = array(
				'clients' => $this->exists( Schema::clients_table() ),
				'pending' => $this->exists( Schema::pending_table() ),
				'grants'  => $this->exists( Schema::grants_table() ),
				'codes'   => $this->exists( Schema::codes_table() ),
				'tokens'  => $this->exists( Schema::tokens_table() ),
				'version' => get_option( Schema::OPTION_VERSION ),
				'switch'  => get_option( Endpoint::OPTION_ENABLED ),
				'policy'  => get_option( Policy::OPTION ),
				'cap'     => get_option( OauthController::CONNECT_CAPABILITY_OPTION ),
				'skipped' => get_option( OauthController::CHECKS_SKIPPED_OPTION ),
				'open'    => get_option( OauthController::OPEN_REGISTRATION_OPTION ),
				'refused' => get_option( Registration::REFUSED_OPTION ),
				'rate'    => get_option( Registration::RATE_OPTION ),
				'dcr'     => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", '%' . $GLOBALS['wpdb']->esc_like( Registration::RATE_PREFIX ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the rows the uninstall removes.
				// Read from the table: the uninstall deletes these rows with SQL, past the option cache.
				'browser' => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", '%' . $GLOBALS['wpdb']->esc_like( BrowserDiscovery::PREFIX ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the rows the uninstall removes.
				'cleanup' => wp_next_scheduled( Cleanup::CRON_HOOK ),
				'email'   => wp_next_scheduled( ConnectEmail::CRON_HOOK, array( 1, 'app.example' ) ),
				'trace'   => AttemptTrace::summary( time() )['steps'],
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}

			$this->assertSame(
				array(
					'clients' => false,
					'pending' => false,
					'grants'  => false,
					'codes'   => false,
					'tokens'  => false,
					'version' => false,
					'switch'  => false,
					'policy'  => false,
					'cap'     => false,
					'skipped' => false,
					'open'    => false,
					'refused' => false,
					'rate'    => false,
					'dcr'     => 0,
					'browser' => 0,
					'cleanup' => false,
					'email'   => false,
					'trace'   => array_fill_keys( AttemptTrace::STEPS, null ),
				),
				$left,
				"Site {$site}."
			);
		}
	}

	/**
	 * The exact OAuth routes and methods (lesson L-18). A new route must change this list on purpose.
	 *
	 * @return void
	 */
	public function test_the_oauth_routes_are_pinned(): void {
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes();

		$oauth = array();
		foreach ( $routes as $route => $handlers ) {
			if ( false !== strpos( $route, '/oauth' ) ) {
				foreach ( $handlers as $handler ) {
					$oauth[ $route ][] = array_keys( $handler['methods'] );
				}
			}
		}

		$this->assertSame(
			array(
				'/shaped-kit/v1' . OauthController::REGISTER_ROUTE => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::TOKEN_ROUTE    => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::REVOKE_ROUTE   => array( array( 'POST' ) ),
				'/shaped-kit/v1' . AuthorizePage::DECISION_ROUTE   => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::METADATA_ROUTE => array( array( 'GET' ) ),
				'/shaped-kit/v1' . OauthController::SERVER_METADATA_ROUTE => array( array( 'GET' ) ),
				'/shaped-kit/v1' . OauthController::OPENID_ROUTE   => array( array( 'GET' ) ),
				'/shaped-kit/v1' . OauthController::JWKS_ROUTE     => array( array( 'GET' ) ),
				'/shaped-kit/v1' . OauthController::SETTINGS_ROUTE => array( array( 'GET' ), array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::DISCOVERY_ROUTE => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::POLICY_ROUTE   => array( array( 'GET' ), array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::CONNECTIONS_ROUTE => array( array( 'GET' ), array( 'DELETE' ) ),
				'/shaped-kit/v1' . OauthController::CONNECTIONS_ROUTE . '/(?P<id>\\d+)' => array( array( 'DELETE' ) ),
			),
			$oauth
		);
	}

	/**
	 * The issuer's appended metadata routes answer anonymous clients only while OAuth is on or under a
	 * discovery credential, carry the same document as the root form, record the sign-in trace (not for the
	 * key set), and match only their exact paths (plan O4.12, PRD E379, E380).
	 *
	 * @return void
	 */
	public function test_issuer_metadata_routes(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		wp_set_current_user( 0 );
		$get    = static function ( string $route, string $agent = 'probe' ) {
			$request = new WP_REST_Request( 'GET', '/shaped-kit/v1' . $route );
			$request->set_header( 'User-Agent', $agent );
			return rest_do_request( $request );
		};
		$oauth  = '/oauth/.well-known/oauth-authorization-server';
		$openid = '/oauth/.well-known/openid-configuration';

		$this->assertSame( 'https://site.example/wp-json/shaped-kit/v1/oauth/.well-known/openid-configuration', OauthController::openid_url() );
		$this->assertSame( WellKnown::server_metadata( Endpoint::issuer(), false ), $get( $oauth )->get_data() );
		$this->assertSame( WellKnown::server_metadata( Endpoint::issuer(), true ), $get( $openid )->get_data() );
		$this->assertSame( array( 'keys' => array() ), $get( '/oauth/jwks' )->get_data() );
		$this->assertSame( 'max-age=300', $get( $openid )->get_headers()['Cache-Control'] );

		foreach ( array( '/oauth/.well-known/x', '/oauth/xwell-known/openid-configuration', '/oauth/xwell-known/oauth-authorization-server', '/oauth/.well-known/openid-configuration/', '/oauth/jwksx' ) as $other ) {
			$this->assertSame( 404, $get( $other )->get_status(), $other );
		}

		delete_option( AttemptTrace::PREFIX . 'server' );
		$get( '/oauth/jwks', 'python-httpx/0.28.1' );
		$this->assertFalse( get_option( AttemptTrace::PREFIX . 'server' ), 'The key set is not the sign-in step.' );
		$get( $openid, 'python-httpx/0.28.1' );
		$this->assertIsInt( get_option( AttemptTrace::PREFIX . 'server' ) );
		delete_option( AttemptTrace::PREFIX . 'server' );
		$get( $oauth, 'python-httpx/0.28.1' );
		$this->assertIsInt( get_option( AttemptTrace::PREFIX . 'server' ) );
		delete_option( AttemptTrace::PREFIX . 'server' );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		foreach ( array( $oauth, $openid, '/oauth/jwks' ) as $route ) {
			$this->assertSame( 404, $get( $route )->get_status(), 'Off: ' . $route );
		}

		$token = BrowserDiscovery::mint( 31 );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		$this->assertSame( 200, $get( '/oauth/jwks' )->get_status() );
		$this->assertFalse( BrowserDiscovery::passed( $token, 31, array( 'as' ) ), 'The key set records nothing.' );
		$answer = $get( $openid );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( 'no-store', $answer->get_headers()['Cache-Control'], 'Never cached while off.' );
		$this->assertTrue( BrowserDiscovery::passed( $token, 31, array( 'as' ) ) );
		BrowserDiscovery::consume( $token );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );

		$check = 'skcheck_' . str_repeat( 'e', 32 );
		set_transient( 'shaped_kit_sc_' . hash( 'sha256', $check ), '1', 30 );
		$_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] = $check;
		$this->assertSame( 200, $get( $openid )->get_status(), 'The server self-check reads it while off.' );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] );
		delete_transient( 'shaped_kit_sc_' . hash( 'sha256', $check ) );
	}

	/**
	 * The discovery-test route requires an administrator's REST cookie nonce and returns only live products.
	 *
	 * @return void
	 */
	public function test_discovery_test_issues_a_bound_short_lived_credential(): void {
		$request  = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::DISCOVERY_ROUTE );
		$response = rest_do_request( $request );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );

		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		add_filter(
			'shaped_kit/products',
			function () {
				return array(
					array(
						'slug'        => 'demo',
						'name'        => 'Demo',
						'mcp_enabled' => true,
					),
					array(
						'slug'        => 'offp',
						'name'        => 'Off',
						'mcp_enabled' => false,
					),
				);
			}
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertMatchesRegularExpression( '/^skdiscover_[a-f0-9]{32}$/D', $data['credential'] );
		$this->assertSame( 120, $data['expires_in'] );
		$this->assertSame( Endpoint::enabled(), $data['oauth_enabled'] );
		$this->assertCount( 1, $data['products'] );
		$this->assertSame( 'https://site.example/wp-json/demo/mcp', $data['products'][0]['canonical_url'] );
		$this->assertSame( 'https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/demo', $data['products'][0]['protected_resource_url'] );
		$this->assertSame( 'https://site.example/.well-known/oauth-protected-resource/wp-json/demo/mcp', $data['products'][0]['path_inserted_resource_url'] );
		$this->assertSame( 'https://site.example/wp-json/shaped-kit/v1/oauth/.well-known/openid-configuration', $data['products'][0]['authorization_server_url'] );
		$this->assertTrue( BrowserDiscovery::passed( $data['credential'], $user, array() ), 'The credential is live and bound to this administrator.' );
		$this->assertFalse( BrowserDiscovery::passed( $data['credential'], $user + 1, array() ) );
		remove_all_filters( 'shaped_kit/products' );
	}

	/**
	 * Recording an answer never extends the credential (PRD E347): each answer lives only for what is left of
	 * the lifetime fixed at mint time, and the run itself is not rewritten.
	 *
	 * @return void
	 */
	public function test_recording_never_extends_the_browser_credential(): void {
		global $wpdb;
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$token = BrowserDiscovery::mint( 5 );
		$run   = BrowserDiscovery::PREFIX . hash( 'sha256', $token );
		// The credential was minted 115 seconds ago: five seconds are left.
		set_transient(
			$run,
			array(
				'user_id' => 5,
				'expires' => time() + 5,
			),
			5
		);
		$timeout = static function ( $name ) use ( $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored expiry itself.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_timeout_' . $name ) );
		};

		$before = $timeout( $run );

		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $token;
		$this->assertIsArray( WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server' ) );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );

		$this->assertSame( $before, $timeout( $run ), 'The run keeps its expiry.' );
		$this->assertLessThanOrEqual( time() + 5, $timeout( $run . '_' . md5( 'as' ) ), 'The answer ends with the run.' );
		$this->assertTrue( BrowserDiscovery::passed( $token, 5, array( 'as' ) ) );
		BrowserDiscovery::consume( $token );
	}

	/**
	 * The settings route is administrator-only and the REST cookie nonce remains the browser credential.
	 *
	 * @return void
	 */
	public function test_settings_route_requires_manage_options_and_rest_nonce(): void {
		$request  = new WP_REST_Request( 'GET', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$response = rest_do_request( $request );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );

		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		$response                       = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'checks', $response->get_data() );
		$this->assertSame( 'manage_options', $response->get_data()['connect_capability'] );
	}

	/**
	 * The settings answer carries the sign-in attempt trace, with the stop it concludes (PRD E354).
	 *
	 * @return void
	 */
	public function test_settings_route_reports_the_sign_in_attempt_trace(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		$request                        = new WP_REST_Request( 'GET', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );

		$empty = rest_do_request( $request )->get_data()['claude_trace'];
		$this->assertSame(
			array(
				'steps' => array_fill_keys( AttemptTrace::STEPS, null ),
				'stop'  => '',
				'since' => null,
			),
			$empty
		);

		$resource = time() - 120;
		update_option( AttemptTrace::PREFIX . 'challenge', $resource - 1, false );
		update_option( AttemptTrace::PREFIX . 'resource', $resource, false );

		$trace = rest_do_request( $request )->get_data()['claude_trace'];
		$this->assertSame( 'server', $trace['stop'] );
		$this->assertSame( $resource, $trace['since'] );
		$this->assertSame( $resource - 1, $trace['steps']['challenge'] );
		$this->assertNull( $trace['steps']['server'] );
	}

	/**
	 * The loopback credential opens only discovery and the token POST while OAuth is off.
	 *
	 * @return void
	 */
	public function test_off_state_self_check_credential_is_scoped_to_loopback_routes(): void {
		$token = 'skcheck_' . str_repeat( 'b', 32 );
		$key   = 'shaped_kit_sc_' . hash( 'sha256', $token );
		set_transient( $key, '1', 30 );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] = $token;

		$this->assertIsArray( WellKnown::answer( 'GET', WellKnown::AS_PATH ) );
		$this->assertTrue(
			OauthController::oauth_on(
				new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::TOKEN_ROUTE )
			)
		);
		$this->assertWPError(
			OauthController::oauth_on(
				new WP_REST_Request( 'GET', '/shaped-kit/v1' . OauthController::TOKEN_ROUTE )
			)
		);

		$_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] = 'skcheck_' . str_repeat( 'c', 32 );
		$this->assertNull( WellKnown::answer( 'GET', WellKnown::AS_PATH ) );
		$this->assertWPError( OauthController::oauth_on( new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::TOKEN_ROUTE ) ) );

		delete_transient( $key );
	}

	/**
	 * The site-level lock (PRD E404, E406, E407): the self-check credential opens nothing; switching OAuth or
	 * open registration on and the discovery test are refused with the source named, and a refused request
	 * writes none of its fields; the capability and switching off still save; settings report the lock.
	 *
	 * @return void
	 */
	public function test_the_kill_switch_refuses_turning_on_and_allows_turning_off(): void {
		Schema::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$token = 'skcheck_' . str_repeat( 'd', 32 );
		$key   = 'shaped_kit_sc_' . hash( 'sha256', $token );
		set_transient( $key, '1', 30 );
		$_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] = $token;
		update_option( Endpoint::OPTION_ENABLED, '0' );
		add_filter( KillSwitch::FILTER, '__return_true' );

		$this->assertFalse( OauthController::self_check_allowed() );
		$this->assertNull( WellKnown::answer( 'GET', WellKnown::AS_PATH ) );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] );
		delete_transient( $key );

		$on = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$on->set_param( 'enabled', true );
		$open = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$open->set_param( 'open_registration', true );
		$open->set_param( 'connect_capability', 'edit_posts' );
		foreach ( array( $on, $open, null ) as $request ) {
			$error = null === $request ? OauthController::discovery_test() : OauthController::save_settings( $request );
			$this->assertWPError( $error );
			$this->assertSame( 'shaped_kit_mcp_locked', $error->get_error_code() );
			$this->assertSame( 403, $error->get_error_data()['status'] );
			$this->assertSame( 'filter', $error->get_error_data()['source'] );
		}
		$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ) );
		$this->assertFalse( OauthController::open_registration() );
		$this->assertFalse( get_option( OauthController::CONNECT_CAPABILITY_OPTION ), 'a refused request saves none of its fields' );

		$capability = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$capability->set_param( 'connect_capability', 'edit_posts' );
		$capability->set_param( 'open_registration', false );
		$saved = OauthController::save_settings( $capability )->get_data();
		$this->assertSame( 'edit_posts', $saved['connect_capability'] );
		$this->assertTrue( $saved['locked'] );
		$this->assertSame( 'filter', $saved['locked_source'] );

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$off = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$off->set_param( 'enabled', false );
		$this->assertSame( 200, OauthController::save_settings( $off )->get_status() );
		$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ) );

		remove_all_filters( KillSwitch::FILTER );
		$unlocked = OauthController::get_settings()->get_data();
		$this->assertFalse( $unlocked['locked'] );
		$this->assertSame( '', $unlocked['locked_source'] );
	}

	/**
	 * The administrator may choose a valid capability, and the consent gate reads the saved value through its filter.
	 *
	 * @return void
	 */
	public function test_settings_route_saves_the_connection_capability(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'connect_capability', 'edit_posts' );
		add_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10, 3 );
		$response = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'edit_posts', $response->get_data()['connect_capability'] );
		$this->assertSame( 'edit_posts', AuthorizePage::capability() );
		$this->assertNull( get_option( Policy::OPTION, null ) );
		$this->assertTrue( Policy::allows( array(), 'https://trusted.example/callback' ) );
		$this->assertSame( 'edit_posts', get_option( OauthController::CONNECT_CAPABILITY_OPTION ) );

		$request->set_param( 'connect_capability', 'not_a_capability' );
		$error = OauthController::save_settings( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_capability', $error->get_error_code() );
	}

	/**
	 * Turning OAuth off requires confirmation when a live grant exists and then revokes it permanently.
	 *
	 * @return void
	 */
	public function test_settings_switch_off_requires_confirmation_and_revokes(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		Schema::install();
		update_option( Endpoint::OPTION_ENABLED, '1' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture insertion.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'           => 'skc-settings',
				'client_name'         => 'Settings test',
				'user_id'             => 1,
				'pending_id'          => 'settings-pending',
				'created_at'          => 1700000000,
				'activated_at'        => 1700000000,
				'absolute_expires_at' => time() + 3600,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%d' )
		);

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', false );
		$error = OauthController::save_settings( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'confirmation_required', $error->get_error_code() );
		$this->assertTrue( Endpoint::enabled() );

		$request->set_param( 'confirm_disable', true );
		$response = OauthController::save_settings( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( Endpoint::enabled() );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::grants_table() . ' WHERE revoked_at IS NULL' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test count from a fixed table.

		$request->set_param( 'enabled', true );
		$request->set_param( 'confirm_disable', false );
		$request->set_param( 'turn_on_anyway', true );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$credential = BrowserDiscovery::mint( $admin );
		$request->set_param( 'browser_discovery_credential', $credential );
		add_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10, 3 );
		$response = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10 );
		$this->assertNotWPError( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( Endpoint::enabled() );
		$this->assertFalse( $response->get_data()['checks_skipped'] );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::grants_table() . ' WHERE revoked_at IS NULL' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test count from a fixed table.
	}

	/**
	 * A grant left live by a switch-off whose revoke failed never comes back when OAuth is turned on again
	 * (review R2-12): turning on revokes it first, and a failed revoke keeps OAuth off. Saving "on" while
	 * already on clears nothing.
	 *
	 * @return void
	 */
	public function test_turning_on_clears_grants_left_from_before_and_fails_closed(): void {
		global $wpdb;
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		Schema::install();
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$grants = Schema::grants_table();
		$live   = static function () use ( $wpdb, $grants ): int {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$grants} WHERE revoked_at IS NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed test table read.
		};
		$grant  = static function ( string $pending ) use ( $wpdb, $grants ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture insertion.
			$wpdb->insert(
				$grants,
				array(
					'client_id'           => 'skc-left',
					'client_name'         => 'Left over',
					'user_id'             => 1,
					'pending_id'          => $pending,
					'created_at'          => time(),
					'activated_at'        => time(),
					'absolute_expires_at' => time() + 3600,
				)
			);
		};
		$grant( 'left-1' );

		$products = static function ( $products ) {
			$products[] = array(
				'slug'        => 'demo',
				'name'        => 'Demo',
				'mcp_enabled' => true,
			);
			return $products;
		};
		$break    = static function ( $query ) use ( $grants ) {
			return str_replace( "UPDATE {$grants} SET revoked_at", 'UPDATE shaped_kit_missing_table SET revoked_at', $query );
		};
		$request  = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );
		add_filter( 'shaped_kit/products', $products );
		add_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10, 3 );

		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$failed   = OauthController::save_settings( $request );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertWPError( $failed );
		$this->assertSame( 500, $failed->get_error_data()['status'] );
		$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ), 'A failed clear keeps OAuth off' );
		$this->assertSame( 1, $live() );

		$response = OauthController::save_settings( $request );
		$this->assertNotWPError( $response );
		$this->assertTrue( Endpoint::enabled() );
		$this->assertSame( 0, $live(), 'The grant from before is revoked' );

		$grant( 'while-on' );
		$again = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10 );
		remove_filter( 'shaped_kit/products', $products );
		$this->assertNotWPError( $again );
		$this->assertSame( 1, $live(), 'Saving on while on keeps live connections' );
	}

	/**
	 * The settings say when OAuth is switched on but held off by an insecure stored address, read from the
	 * stored options only, never the request (E357).
	 *
	 * @return void
	 */
	public function test_settings_report_a_pause_for_an_insecure_address(): void {
		$paused = static function () {
			return OauthController::get_settings()->get_data()['paused_insecure_address'];
		};
		Schema::install();

		$cases = array(
			array( 'https://site.example', 'https://site.example', '1', false ),
			array( 'http://site.example', 'https://site.example', '1', true ),
			array( 'https://site.example', 'http://site.example', '1', true ),
			array( 'http://site.example', 'http://site.example', '0', false ),
			array( 'http://localhost', 'http://localhost', '1', false ),
		);
		foreach ( $cases as $case ) {
			list( $home, $siteurl, $switch, $expected ) = $case;
			update_option( 'home', $home );
			update_option( 'siteurl', $siteurl );
			update_option( Endpoint::OPTION_ENABLED, $switch );
			$this->assertSame( $expected, $paused(), wp_json_encode( $case ) );
		}

		// A forwarded scheme does not lift the pause.
		update_option( 'home', 'http://site.example' );
		update_option( 'siteurl', 'http://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		$_SERVER['HTTPS']                  = 'on';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		try {
			$this->assertTrue( $paused() );
			$this->assertFalse( OauthController::get_settings()->get_data()['enabled'] );
		} finally {
			unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] );
		}
	}

	/**
	 * Review F1: on a site whose stored addresses are https, a request that reached WordPress as plain http
	 * gets the "off" answers, the settings say why, and OAuth cannot be turned on from such a request, even
	 * with every loopback check passing. Only core's is_ssl() counts, never a forwarded header; a site
	 * allowed on a loopback host over http has no TLS to require.
	 *
	 * @return void
	 */
	public function test_a_plain_http_request_gets_the_off_answers(): void {
		$server = $_SERVER;
		Schema::install();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		$settings = static function () {
			return OauthController::get_settings()->get_data();
		};

		try {
			$this->assertTrue( Endpoint::enabled() );
			$this->assertFalse( $settings()['paused_insecure_request'] );

			unset( $_SERVER['HTTPS'] );
			$_SERVER['SERVER_PORT']            = '80';
			$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
			$this->assertFalse( Endpoint::enabled(), 'A forwarded header does not count' );
			$this->assertTrue( $settings()['paused_insecure_request'] );
			$this->assertFalse( $settings()['paused_insecure_address'] );
			$token = rest_do_request( new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::TOKEN_ROUTE ) );
			$this->assertSame( 404, $token->get_status(), 'The token route answers as if absent' );

			$_SERVER['SERVER_PORT'] = '443';
			$this->assertTrue( Endpoint::enabled(), 'Port 443 is TLS to core' );
			$_SERVER['SERVER_PORT'] = '80';

			update_option( 'siteurl', 'http://localhost' );
			$this->assertFalse( Endpoint::enabled(), 'An https home requires TLS' );
			update_option( 'home', 'http://localhost' );
			update_option( 'siteurl', 'https://site.example' );
			$this->assertFalse( Endpoint::enabled(), 'An https WordPress address requires TLS' );
			update_option( 'home', 'http://site.example' );
			$this->assertFalse( $settings()['paused_insecure_request'], 'An insecure address is its own pause' );
			$this->assertTrue( $settings()['paused_insecure_address'] );
			update_option( 'home', 'http://localhost' );
			update_option( 'siteurl', 'http://localhost' );
			$this->assertTrue( Endpoint::enabled(), 'No https address, no TLS to require' );
			$this->assertFalse( $settings()['paused_insecure_request'] );

			update_option( 'home', 'https://site.example' );
			update_option( 'siteurl', 'https://site.example' );
			update_option( Endpoint::OPTION_ENABLED, '0' );
			$products = static function ( $products ) {
				$products[] = array(
					'slug'        => 'demo',
					'name'        => 'Demo',
					'mcp_enabled' => true,
				);
				return $products;
			};
			add_filter( 'shaped_kit/products', $products );
			add_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10, 3 );
			$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
			$request->set_param( 'enabled', true );
			$request->set_param( 'turn_on_anyway', true );
			$refused = OauthController::save_settings( $request );
			remove_filter( 'pre_http_request', array( $this, 'self_check_success' ), 10 );
			remove_filter( 'shaped_kit/products', $products );

			$this->assertWPError( $refused );
			$this->assertSame( 'self_check_failed', $refused->get_error_code() );
			$checks = $refused->get_error_data()['checks'];
			$this->assertSame( 'request_not_https', $checks['https_request']['code'] );
			$this->assertSame(
				array( 'https_request' ),
				array_keys(
					array_filter(
						$checks,
						static function ( $check ) {
							return ! $check['ok'];
						}
					)
				),
				'Only the request check fails'
			);
			$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ) );
		} finally {
			$_SERVER = $server;
		}
	}

	/**
	 * On a site whose address turned http, OAuth is already off at runtime, but switching it off must still
	 * store '0' and revoke, or OAuth would come back by itself once https returns (review F1).
	 *
	 * @return void
	 */
	public function test_switching_off_an_http_site_clears_the_stored_switch(): void {
		global $wpdb;

		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		Schema::install();
		update_option( Endpoint::OPTION_ENABLED, '1' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture insertion.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'           => 'skc-http',
				'client_name'         => 'Http test',
				'user_id'             => 1,
				'pending_id'          => 'http-pending',
				'created_at'          => 1700000000,
				'activated_at'        => 1700000000,
				'absolute_expires_at' => time() + 3600,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%d' )
		);

		update_option( 'home', 'http://site.example' );
		$this->assertFalse( Endpoint::enabled() );

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', false );
		$request->set_param( 'confirm_disable', true );
		$this->assertSame( 200, OauthController::save_settings( $request )->get_status() );
		$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ) );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::grants_table() . ' WHERE revoked_at IS NULL' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test count from a fixed table.

		update_option( 'home', 'https://site.example' );
		$this->assertFalse( Endpoint::enabled(), 'https coming back does not turn OAuth on again.' );
	}

	/**
	 * The address self-checks use the same rule as the runtime gate (Endpoint::secure_url()): an IPv6
	 * loopback address passes, and a host that only contains `.local` fails.
	 *
	 * @return void
	 */
	public function test_address_self_checks_share_the_runtime_rule(): void {
		$blocked = static function () {
			return new WP_Error( 'http_request_failed', 'Loopback blocked.' );
		};
		add_filter( 'pre_http_request', $blocked );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );

		update_option( 'home', 'http://[::1]:8080' );
		update_option( 'siteurl', 'http://[::1]:8080' );
		$checks = OauthController::save_settings( $request )->get_error_data()['checks'];
		$this->assertTrue( $checks['home_https']['ok'] );
		$this->assertTrue( $checks['siteurl_https']['ok'] );

		update_option( 'home', 'http://x.local.example.com' );
		update_option( 'siteurl', 'https://site.example' );
		$checks = OauthController::save_settings( $request )->get_error_data()['checks'];
		remove_filter( 'pre_http_request', $blocked );
		$this->assertSame( 'home_not_https', $checks['home_https']['code'] );
		$this->assertTrue( $checks['siteurl_https']['ok'] );
		$this->assertSame( '0', get_option( Endpoint::OPTION_ENABLED ) );
	}

	/**
	 * Tightening discloses a mixed-origin connection and requires confirmation before revoking it.
	 *
	 * @return void
	 */
	public function test_policy_tightening_discloses_and_revokes_affected_apps(): void {
		Schema::install();
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture insertion.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', 'skc-mixed' ),
				'client_id'      => 'skc-mixed',
				'client_name'    => 'Mixed app',
				'type'           => 'dcr',
				'redirect_uris'  => wp_json_encode( array( 'https://trusted.example/callback', 'https://other.example/callback' ) ),
				'created_at'     => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture insertion.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'    => 'skc-mixed',
				'client_name'  => 'Mixed app',
				'user_id'      => 1,
				'resource'     => 'https://site.example/wp-json/demo/mcp',
				'pending_id'   => 'policy-pending',
				'created_at'   => $now,
				'activated_at' => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%d', '%d' )
		);

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::POLICY_ROUTE );
		$request->set_param( 'mode', Policy::MODE_ONLY );
		$request->set_param( 'origins', array( 'https://trusted.example' ) );
		$request->set_param( 'cimd_urls', array() );
		$error = OauthController::save_policy( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'confirmation_required', $error->get_error_code() );
		$this->assertCount( 1, $error->get_error_data()['affected_apps'] );
		$this->assertSame( array( 'skc-mixed' ), $error->get_error_data()['affected_client_ids'] );
		$this->assertSame( 'The client registered a redirect outside the allowed list.', $error->get_error_data()['affected_apps'][0]['reason'] );
		$this->assertNull( $wpdb->get_var( 'SELECT revoked_at FROM ' . Schema::grants_table() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test table read.

		$request->set_param( 'confirm_tighten', true );
		$request->set_param( 'affected_client_ids', array( 'skc-other' ) );
		$error = OauthController::save_policy( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'affected_apps_changed', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( array( 'skc-mixed' ), $error->get_error_data()['affected_client_ids'] );
		$this->assertNull( $wpdb->get_var( 'SELECT revoked_at FROM ' . Schema::grants_table() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test table read.

		$request->set_param( 'affected_client_ids', array( 'skc-mixed' ) );
		$response = OauthController::save_policy( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Policy::MODE_ONLY, get_option( Policy::OPTION )['mode'] );
		$this->assertNotNull( $wpdb->get_var( 'SELECT revoked_at FROM ' . Schema::grants_table() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test table read.
	}

	/**
	 * A policy change that affects more than a hundred apps can still be confirmed through the real route
	 * (review R2-11: the confirmation list had a 100-item cap the affected list does not have).
	 *
	 * @return void
	 */
	public function test_a_policy_change_affecting_many_apps_can_be_confirmed(): void {
		global $wpdb;
		Schema::install();
		$now     = time();
		$ids     = array();
		$clients = array();
		$grants  = array();
		for ( $i = 0; $i < 150; $i++ ) {
			$id        = 'skc-many-' . $i;
			$ids[]     = $id;
			$clients[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %d)', hash( 'sha256', $id ), $id, 'App ' . $i, 'dcr', wp_json_encode( array( 'https://other.example/cb' ) ), $now );
			$grants[]  = $wpdb->prepare( '(%s, %s, %d, %s, %s, %d, %d)', $id, 'App ' . $i, 1, 'https://site.example/wp-json/demo/mcp', 'many-' . $i, $now, $now );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture rows, each prepared above.
		$wpdb->query( 'INSERT INTO ' . Schema::clients_table() . ' (client_id_hash, client_id, client_name, type, redirect_uris, created_at) VALUES ' . implode( ',', $clients ) );
		$wpdb->query( 'INSERT INTO ' . Schema::grants_table() . ' (client_id, client_name, user_id, resource, pending_id, created_at, activated_at) VALUES ' . implode( ',', $grants ) );
		// phpcs:enable

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::POLICY_ROUTE );
		$request->set_param( 'mode', Policy::MODE_ONLY );
		$request->set_param( 'origins', array( 'https://trusted.example' ) );

		$asked = rest_do_request( $request );
		$this->assertSame( 'confirmation_required', $asked->get_data()['code'] );
		$this->assertCount( 150, $asked->get_data()['data']['affected_client_ids'] );

		$request->set_param( 'confirm_tighten', true );
		$request->set_param( 'affected_client_ids', array_reverse( $ids ) );
		$saved = rest_do_request( $request );
		$this->assertSame( 200, $saved->get_status(), wp_json_encode( $saved->get_data() ) );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::grants_table() . ' WHERE revoked_at IS NULL' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test table read.
	}

	/**
	 * The policy route shows the policy requests are judged by (PRD E345): an absent option is the open default
	 * with nothing affected, not an empty allowlist that a save "as shown" would enforce; a stored policy reads
	 * back as stored.
	 *
	 * @return void
	 */
	public function test_policy_route_shows_the_policy_in_force(): void {
		Schema::install();
		delete_option( Policy::OPTION );
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture insertion.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', 'skc-live' ),
				'client_id'      => 'skc-live',
				'client_name'    => 'Live app',
				'type'           => 'dcr',
				'redirect_uris'  => wp_json_encode( array( 'https://app.example/callback' ) ),
				'created_at'     => $now,
			)
		);
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'           => 'skc-live',
				'client_name'         => 'Live app',
				'user_id'             => 1,
				'resource'            => 'https://site.example/wp-json/demo/mcp',
				'pending_id'          => 'policy-shown',
				'created_at'          => $now,
				'activated_at'        => $now,
				'absolute_expires_at' => $now + 3600,
			)
		);
		// phpcs:enable

		$data = OauthController::get_policy()->get_data();
		$this->assertSame( Policy::MODE_ANY, $data['policy']['mode'] );
		$this->assertSame( array(), $data['affected_apps'] );
		$this->assertFalse( $data['confirm_needed'] );
		$this->assertFalse( get_option( Policy::OPTION ), 'Reading the policy stores nothing.' );

		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array( 'https://app.example' ),
				'cimd_urls' => array(),
			)
		);
		$data = OauthController::get_policy()->get_data();
		$this->assertSame( Policy::MODE_ONLY, $data['policy']['mode'] );
		$this->assertSame( array( 'https://app.example' ), $data['policy']['origins'] );
		$this->assertSame( array(), $data['affected_apps'] );
	}

	/**
	 * A database error while listing affected apps refuses the save: it must never read as "no affected apps",
	 * which would save a tighter policy with no confirmation and no revocation.
	 *
	 * @return void
	 */
	public function test_policy_save_refuses_on_a_database_error(): void {
		global $wpdb;
		Schema::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture insertion.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'    => 'skc-gone',
				'client_name'  => 'Gone app',
				'user_id'      => 1,
				'pending_id'   => 'db-error-pending',
				'created_at'   => time(),
				'activated_at' => time(),
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d' )
		);

		$grants  = Schema::grants_table();
		$break   = static function ( $query ) use ( $grants ) {
			return str_replace( "FROM {$grants} g", 'FROM shaped_kit_missing_table g', $query );
		};
		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::POLICY_ROUTE );
		$request->set_param( 'mode', Policy::MODE_ONLY );
		$request->set_param( 'origins', array() );
		$request->set_param( 'cimd_urls', array() );

		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = OauthController::save_policy( $request );
		$read     = OauthController::get_policy();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertWPError( $read );
		$this->assertNull( get_option( Policy::OPTION, null ) );
		$this->assertNull( $wpdb->get_var( 'SELECT revoked_at FROM ' . Schema::grants_table() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test table read.
	}

	/**
	 * With a product switched on, "turn on anyway" needs every answer the browser chain gets: the metadata,
	 * and that product's challenge and protected-resource document. Any one missing refuses it.
	 *
	 * @return void
	 */
	public function test_turn_on_anyway_needs_every_product_answer(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$products = static function ( $products ) {
			$products[] = array(
				'slug'        => 'demo',
				'name'        => 'Demo',
				'mcp_enabled' => true,
			);
			return $products;
		};
		$blocked  = static function () {
			return new WP_Error( 'http_request_failed', 'Loopback blocked.' );
		};
		add_filter( 'shaped_kit/products', $products );
		add_filter( 'pre_http_request', $blocked );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );
		$request->set_param( 'turn_on_anyway', true );
		$results = array();
		foreach ( array( 'as', 'prm:demo', 'mcp:demo' ) as $missing ) {
			$credential = BrowserDiscovery::mint( $admin );
			$request->set_param( 'browser_discovery_credential', $credential );
			$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $credential;
			foreach ( array_diff( array( 'as', 'prm:demo', 'mcp:demo' ), array( $missing ) ) as $answer ) {
				BrowserDiscovery::record( $answer );
			}
			unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
			$results[ $missing ] = is_wp_error( OauthController::save_settings( $request ) );
		}

		$credential = BrowserDiscovery::mint( $admin );
		$request->set_param( 'browser_discovery_credential', $credential );
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $credential;
		foreach ( array( 'as', 'prm:demo', 'mcp:demo' ) as $answer ) {
			BrowserDiscovery::record( $answer );
		}
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );
		$response = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', $blocked );
		remove_filter( 'shaped_kit/products', $products );

		$this->assertSame(
			array(
				'as'       => true,
				'prm:demo' => true,
				'mcp:demo' => true,
			),
			$results,
			'Each missing answer refuses the turn-on.'
		);
		$this->assertNotWPError( $response );
		$this->assertTrue( Endpoint::enabled() );
	}

	/**
	 * A host that blocks self-requests fails only some loopback checks when no product is on; "turn on anyway"
	 * with a passed browser test still works. A failed non-loopback check is never overridden, and no self-check
	 * credential outlives the checks.
	 *
	 * @return void
	 */
	public function test_turn_on_anyway_accepts_any_subset_of_loopback_failures(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$blocked = static function () {
			return new WP_Error( 'http_request_failed', 'Loopback blocked.' );
		};

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );
		add_filter( 'pre_http_request', $blocked );
		$error = OauthController::save_settings( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'self_check_failed', $error->get_error_code() );
		$this->assertSame( 'no_product_to_check', $error->get_error_data()['checks']['loopback_mcp']['code'] );
		$this->assertSame( 0, $this->self_check_rows() );

		$request->set_param( 'turn_on_anyway', true );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$credential = BrowserDiscovery::mint( $admin );
		$request->set_param( 'browser_discovery_credential', $credential );
		$this->assertWPError( OauthController::save_settings( $request ), 'A credential whose browser was served nothing passes nothing.' );
		$this->assertFalse( Endpoint::enabled() );

		// The browser fetches the metadata through the real handler, which records the answer.
		$_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] = $credential;
		$this->assertIsArray( WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server' ) );
		unset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] );

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $other );
		$this->assertWPError( OauthController::save_settings( $request ), 'Another administrator cannot use this credential.' );
		wp_set_current_user( $admin );

		$response = OauthController::save_settings( $request );
		$this->assertNotWPError( $response );
		$this->assertTrue( Endpoint::enabled() );
		$this->assertTrue( $response->get_data()['checks_skipped'] );
		$this->assertSame( 0, $this->self_check_rows() );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$this->assertWPError( OauthController::save_settings( $request ), 'One credential turns OAuth on once.' );
		$this->assertFalse( Endpoint::enabled() );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		update_option( 'home', 'http://site.example' );
		$error = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', $blocked );
		$this->assertWPError( $error );
		$this->assertSame( 'self_check_failed', $error->get_error_code() );
		$this->assertFalse( Endpoint::enabled() );
	}

	/**
	 * Plan lesson L-2: the protected-resource check fails when the document follows the request Host, and a
	 * foreign Host that the web server routes elsewhere is not counted against the site.
	 *
	 * @return void
	 */
	public function test_resource_check_catches_a_host_derived_resource(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$products = static function ( $products ) {
			$products[] = array(
				'slug'        => 'demo',
				'name'        => 'Demo',
				'mcp_enabled' => true,
			);
			return $products;
		};
		add_filter( 'shaped_kit/products', $products );

		$this->spoofed = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'resource' => 'https://invalid.example/wp-json/demo/mcp' ) ),
			'headers'  => array(),
		);
		$request       = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );
		add_filter( 'pre_http_request', array( $this, 'self_check_with_spoofed_host' ), 10, 3 );
		$error = OauthController::save_settings( $request );
		$this->assertWPError( $error );
		$this->assertSame( 'resource_from_host', $error->get_error_data()['checks']['loopback_prm']['code'] );
		$this->assertFalse( Endpoint::enabled() );

		$this->spoofed = array(
			'response' => array( 'code' => 404 ),
			'body'     => '',
			'headers'  => array(),
		);
		$response      = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', array( $this, 'self_check_with_spoofed_host' ), 10 );
		remove_filter( 'shaped_kit/products', $products );
		$this->assertNotWPError( $response );
		$this->assertTrue( Endpoint::enabled() );
	}

	/**
	 * Real WordPress HTTP responses wrap headers in CaseInsensitiveDictionary (and may repeat a header as an
	 * array), and loopback_as rejects another handler's metadata even when it answers 200.
	 *
	 * @return void
	 */
	public function test_self_checks_read_dictionary_headers_and_verify_as_metadata(): void {
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$products = static function ( $products ) {
			$products[] = array(
				'slug'        => 'demo',
				'name'        => 'Demo',
				'mcp_enabled' => true,
			);
			return $products;
		};
		add_filter( 'shaped_kit/products', $products );

		$override = array();
		$stub     = function ( $preempt, $args, $url ) use ( &$override ) {
			if ( isset( $override['as'] ) && false !== strpos( $url, WellKnown::OIDC_PATH ) ) {
				return $override['as'];
			}
			if ( isset( $override['mcp'] ) && false === strpos( $url, WellKnown::PRM_PATH ) && false === strpos( $url, WellKnown::OIDC_PATH ) && false === strpos( $url, OauthController::TOKEN_ROUTE ) ) {
				return $override['mcp'];
			}

			return $this->self_check_success( $preempt, $args, $url );
		};

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'enabled', true );
		add_filter( 'pre_http_request', $stub, 10, 3 );

		$override['mcp'] = array(
			'response' => array( 'code' => 401 ),
			'body'     => '{}',
			'headers'  => new CaseInsensitiveDictionary(
				array(
					'WWW-Authenticate' => array( 'Basic realm="x"', 'Bearer resource_metadata="https://site.example/wp-json/shaped-kit/v1/oauth/protected-resource/demo"' ),
				)
			),
		);
		$response        = OauthController::save_settings( $request );
		$this->assertNotWPError( $response );
		$this->assertTrue( Endpoint::enabled() );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$override['mcp'] = array(
			'response' => array( 'code' => 401 ),
			'body'     => '{}',
			'headers'  => new CaseInsensitiveDictionary( array( 'WWW-Authenticate' => 'Bearer realm="other"' ) ),
		);
		$missing         = OauthController::save_settings( $request );
		$this->assertWPError( $missing );
		$this->assertSame( 'missing_challenge', $missing->get_error_data()['checks']['loopback_mcp']['code'] );
		$this->assertFalse( $missing->get_error_data()['checks']['loopback_mcp']['ok'] );

		$override['mcp'] = null;
		$override['as']  = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'issuer'         => 'https://site.example',
					'token_endpoint' => 'https://site.example/wp-json/shaped-spike/token',
				)
			),
			'headers'  => new CaseInsensitiveDictionary(),
		);
		$wrong_as        = OauthController::save_settings( $request );
		remove_filter( 'pre_http_request', $stub, 10 );
		remove_filter( 'shaped_kit/products', $products );
		$this->assertWPError( $wrong_as );
		$this->assertSame( 'unexpected_metadata', $wrong_as->get_error_data()['checks']['loopback_as']['code'] );
		$this->assertFalse( $wrong_as->get_error_data()['checks']['loopback_as']['ok'] );
		$this->assertFalse( Endpoint::enabled() );
	}

	/**
	 * The normal self-check answers, except a request carrying the foreign Host gets $this->spoofed.
	 *
	 * @param mixed  $preempt Preempted response.
	 * @param array  $args    HTTP arguments.
	 * @param string $url     Request URL.
	 * @return array
	 */
	public function self_check_with_spoofed_host( $preempt, $args, $url ): array {
		if ( 'invalid.example' === ( $args['headers']['Host'] ?? '' ) ) {
			return $this->spoofed;
		}

		return $this->self_check_success( $preempt, $args, $url );
	}

	/**
	 * Count stored self-check credentials.
	 *
	 * @return int
	 */
	private function self_check_rows(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the options table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_shaped_kit_sc_' ) . '%' ) );
	}

	/**
	 * Return harmless discovery answers for the server self-check without making network requests.
	 *
	 * @param mixed  $preempt Preempted response.
	 * @param array  $args    HTTP arguments.
	 * @param string $url     Request URL.
	 * @return array
	 */
	public function self_check_success( $preempt, $args, $url ): array {
		if ( false !== strpos( $url, OauthController::TOKEN_ROUTE ) ) {
			return array(
				'response' => array( 'code' => 400 ),
				'body'     => wp_json_encode( array( 'error' => 'invalid_request' ) ),
				'headers'  => array(),
			);
		}

		// The self-check reads the issuer's OpenID form under the REST prefix (plan O4.12), never root paths.
		if ( OauthController::openid_url() === $url ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'issuer'         => Endpoint::issuer(),
						'token_endpoint' => Endpoint::rest_url( McpController::REST_NAMESPACE . OauthController::TOKEN_ROUTE ),
					)
				),
				'headers'  => new CaseInsensitiveDictionary(),
			);
		}

		// Root well-known addresses hang off the origin, never the issuer's path (RFC 9728 §3.1).
		if ( 0 === strpos( $url, Endpoint::origin() . WellKnown::PRM_PATH . '/' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'resource' => Endpoint::endpoint_url( 'demo' ) ) ),
				'headers'  => new CaseInsensitiveDictionary(),
			);
		}

		return array(
			'response' => array( 'code' => 401 ),
			'body'     => '{}',
			'headers'  => new CaseInsensitiveDictionary( array( 'WWW-Authenticate' => 'Bearer resource_metadata="x"' ) ),
		);
	}
}
