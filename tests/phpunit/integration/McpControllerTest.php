<?php
/**
 * The overview route behind the dashboard.
 *
 * Risk covered: a signed-out visitor or a non-admin reading it, another plugin's bad product entry
 * reaching the dashboard through it, the adapter's supplier being named wrongly, and the site-level lock
 * letting a product or a new password turn on (PRD E406).
 *
 * @package ShapedKit
 */

use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Rest\McpController;

/**
 * Real WordPress: the route is dispatched, not called directly.
 */
final class McpControllerTest extends WP_UnitTestCase {

	/**
	 * Register the route on a fresh REST server.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! has_action( 'rest_api_init', array( McpController::class, 'register_routes' ) ) ) {
			McpController::register();
		}

		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Leave no filters or server behind for the next test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_all_filters( 'shaped_kit/products' );
		remove_all_filters( 'shaped_kit/mcp_toggle_handlers' );
		remove_all_filters( KillSwitch::FILTER );
		$GLOBALS['wp_rest_server'] = null;

		parent::tear_down();
	}

	/**
	 * Dispatch a GET to the route.
	 *
	 * @return WP_REST_Response
	 */
	private function get(): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'GET', '/shaped-kit/v1/mcp' ) );
	}

	/**
	 * Sign in as a user with the given role.
	 *
	 * @param string $role Role name.
	 *
	 * @return void
	 */
	private function sign_in_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	public function test_an_administrator_reads_the_overview(): void {
		$this->sign_in_as( 'administrator' );

		$response = $this->get();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( SHAPED_KIT_VERSION, $data['kit_version'] );
		$this->assertTrue( $data['adapter']['loaded'] );
		$this->assertSame( 'shaped-kit', $data['adapter']['source']['type'], 'The isolated test install has no other adapter.' );
		$this->assertSame( array(), $data['products'], 'No product has registered.' );
		$this->assertArrayHasKey( 'environment', $data );
		$this->assertArrayHasKey( 'type', $data['environment'] );
		$this->assertArrayHasKey( 'is_ssl', $data['environment'] );
		$this->assertArrayHasKey( 'app_passwords_available', $data['environment'] );
	}

	public function test_an_editor_and_a_visitor_are_refused(): void {
		$this->sign_in_as( 'editor' );
		$this->assertSame( 403, $this->get()->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}

	public function test_products_reach_the_overview_cleaned(): void {
		add_filter(
			'shaped_kit/products',
			static function ( $products ) {
				$products[] = array(
					'slug'         => 'location-weather',
					'name'         => 'Location Weather',
					'mcp_enabled'  => true,
					'status'       => 'ready',
					'endpoint_url' => 'javascript:alert(1)',
				);
				$products[] = 'not an entry';

				return $products;
			}
		);
		$this->sign_in_as( 'administrator' );

		$products = $this->get()->get_data()['products'];

		$this->assertCount( 1, $products, 'The malformed entry is dropped.' );
		$this->assertSame( 'location-weather', $products[0]['slug'] );
		$this->assertSame( '', $products[0]['endpoint_url'], 'A script address is not passed on.' );
	}

	/**
	 * Register a product whose state lives in a plain option, as a real product's would.
	 *
	 * @return void
	 */
	private function register_switchable_product(): void {
		add_filter(
			'shaped_kit/products',
			static function ( $products ) {
				$products[] = array(
					'slug' => 'location-weather',
					'name' => 'Location Weather',
				);

				return $products;
			}
		);
		add_filter(
			'shaped_kit/mcp_toggle_handlers',
			static function ( $handlers ) {
				$handlers['location-weather'] = array(
					'get_enabled' => static function () {
						return 'yes' === get_option( 'test_kit_product_on', 'no' );
					},
					'set_enabled' => static function ( $enabled ) {
						update_option( 'test_kit_product_on', $enabled ? 'yes' : 'no' );

						return true;
					},
				);

				return $handlers;
			}
		);
	}

	/**
	 * Dispatch a product switch.
	 *
	 * @param string $slug Product slug.
	 * @param mixed  $body The `enabled` value, or null to send none.
	 *
	 * @return WP_REST_Response
	 */
	private function switch_product( string $slug, $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1/mcp/products/' . $slug );

		if ( null !== $body ) {
			$request->set_body_params( array( 'enabled' => $body ) );
		}

		return rest_do_request( $request );
	}

	public function test_an_administrator_switches_a_product_and_gets_the_new_state_back(): void {
		$this->register_switchable_product();
		$this->sign_in_as( 'administrator' );

		$response = $this->switch_product( 'location-weather', true );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['products'][0]['enabled'] );
		$this->assertSame( 'yes', get_option( 'test_kit_product_on' ) );

		$response = $this->switch_product( 'location-weather', false );

		$this->assertFalse( $response->get_data()['products'][0]['enabled'] );
		$this->assertSame( 'no', get_option( 'test_kit_product_on' ) );
	}

	public function test_switching_is_for_administrators_only(): void {
		$this->register_switchable_product();

		$this->sign_in_as( 'editor' );
		$this->assertSame( 403, $this->switch_product( 'location-weather', true )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->switch_product( 'location-weather', true )->get_status() );

		$this->assertSame( 'no', get_option( 'test_kit_product_on', 'no' ), 'Nothing was switched.' );
	}

	public function test_a_missing_or_unclear_value_is_refused_before_anything_is_called(): void {
		$this->register_switchable_product();
		$this->sign_in_as( 'administrator' );

		$this->assertSame( 400, $this->switch_product( 'location-weather', null )->get_status() );
		$this->assertSame( 400, $this->switch_product( 'location-weather', 'maybe' )->get_status() );
		$this->assertSame( 'no', get_option( 'test_kit_product_on', 'no' ) );
	}

	public function test_an_unknown_product_is_a_404_not_a_server_error(): void {
		$this->register_switchable_product();
		$this->sign_in_as( 'administrator' );

		$this->assertSame( 404, $this->switch_product( 'made-up', true )->get_status() );
	}

	/**
	 * Dispatch an app-password request.
	 *
	 * @param array $params Body parameters.
	 *
	 * @return WP_REST_Response
	 */
	private function create_password( array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1/mcp/app-password' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	public function test_an_administrator_creates_a_password_once_and_it_is_not_cacheable(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->sign_in_as( 'administrator' );

		$response = $this->create_password( array( 'name' => 'My laptop' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'My laptop', $data['name'] );
		$this->assertNotSame( '', $data['password'] );
		$this->assertSame( get_current_user_id(), get_user_by( 'login', $data['username'] )->ID, 'It is for the signed-in user.' );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		$overview = $this->get()->get_data();
		$this->assertStringNotContainsString( $data['password'], wp_json_encode( $overview ), 'The overview never carries a password.' );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_replace_previous_is_reported_and_only_revokes_this_kits_passwords(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->sign_in_as( 'administrator' );

		$first  = $this->create_password()->get_data();
		$second = $this->create_password( array( 'replace_previous' => true ) );

		$this->assertSame( 1, $second->get_data()['revoked'] );
		$this->assertNull( WP_Application_Passwords::get_user_application_password( get_current_user_id(), $first['uuid'] ) );
		$this->assertSame( 'no-store', $second->get_headers()['Cache-Control'] );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_revoking_is_for_administrators_only_and_returns_the_count(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->sign_in_as( 'administrator' );
		$this->create_password();
		$this->create_password();

		$admin = rest_do_request( new WP_REST_Request( 'DELETE', '/shaped-kit/v1/mcp/app-password' ) );
		$this->assertSame( 200, $admin->get_status() );
		$this->assertSame( 2, $admin->get_data()['revoked'] );

		$this->sign_in_as( 'editor' );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'DELETE', '/shaped-kit/v1/mcp/app-password' ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'DELETE', '/shaped-kit/v1/mcp/app-password' ) )->get_status() );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	/**
	 * While the site-level lock is on: the overview reports it, switching a product on and creating a
	 * password are refused with the source named and the product's handler never runs; switching off and
	 * revoking still work. Without the lock the overview reports nothing.
	 *
	 * @return void
	 */
	public function test_the_kill_switch_refuses_turning_on_and_allows_turning_off(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->register_switchable_product();
		$this->sign_in_as( 'administrator' );
		$this->create_password();
		$this->assertSame(
			array(
				'active' => false,
				'source' => '',
			),
			$this->get()->get_data()['kill_switch']
		);

		add_filter( KillSwitch::FILTER, '__return_true' );
		$this->assertSame(
			array(
				'active' => true,
				'source' => 'filter',
			),
			$this->get()->get_data()['kill_switch']
		);

		foreach ( array( $this->switch_product( 'location-weather', true ), $this->create_password() ) as $refused ) {
			$this->assertSame( 403, $refused->get_status() );
			$this->assertSame( 'shaped_kit_mcp_locked', $refused->get_data()['code'] );
			$this->assertSame( 'filter', $refused->get_data()['data']['source'] );
		}
		$this->assertSame( 'no', get_option( 'test_kit_product_on', 'no' ), 'the product handler never ran' );
		$this->assertCount( 1, WP_Application_Passwords::get_user_application_passwords( get_current_user_id() ), 'no new password' );

		update_option( 'test_kit_product_on', 'yes' );
		$this->assertSame( 200, $this->switch_product( 'location-weather', false )->get_status() );
		$this->assertSame( 'no', get_option( 'test_kit_product_on' ) );
		$revoked = rest_do_request( new WP_REST_Request( 'DELETE', '/shaped-kit/v1/mcp/app-password' ) );
		$this->assertSame( 1, $revoked->get_data()['revoked'] );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_a_password_request_is_for_administrators_only(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		$this->sign_in_as( 'editor' );
		$this->assertSame( 403, $this->create_password()->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->create_password()->get_status() );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_a_site_that_cannot_make_one_says_why_and_the_overview_agrees(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$this->sign_in_as( 'administrator' );

		$response = $this->create_password();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'site_disabled', $response->as_error()->get_error_data()['reason'] );

		$support = $this->get()->get_data()['app_password'];
		$this->assertFalse( $support['available'] );
		$this->assertSame( 'site_disabled', $support['reason'] );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_a_name_that_is_too_long_is_refused(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->sign_in_as( 'administrator' );

		$this->assertSame( 400, $this->create_password( array( 'name' => str_repeat( 'a', 101 ) ) )->get_status() );

		remove_all_filters( 'wp_is_application_passwords_available' );
	}

	public function test_the_overview_route_only_reads(): void {
		$this->sign_in_as( 'administrator' );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/shaped-kit/v1/mcp' ) );

		$this->assertSame( 404, $response->get_status() );
	}

	public function test_the_supplier_is_named_from_where_the_adapter_came_from(): void {
		$this->assertSame(
			array(
				'type'         => 'none',
				'name'         => '',
				'display_name' => '',
			),
			McpController::describe_source( 'none', false )
		);
		$this->assertSame( 'none', McpController::describe_source( 'shaped-kit', false )['type'], 'Nothing loaded means no supplier, whatever the source says.' );
		$this->assertSame( 'shaped-kit', McpController::describe_source( 'shaped-kit', true )['type'] );
		$this->assertSame( 'unknown', McpController::describe_source( 'unknown', true )['type'] );

		$plugin = McpController::describe_source( 'no-such-plugin-folder', true );
		$this->assertSame( 'plugin', $plugin['type'] );
		$this->assertSame( 'no-such-plugin-folder', $plugin['name'] );
		$this->assertSame( '', $plugin['display_name'], 'No header found, so the dashboard falls back to the folder name.' );
	}

	public function test_a_plugin_name_comes_from_the_header_of_that_exact_folder(): void {
		$plugins = array(
			'seo-by-rank-math/rank-math.php' => array( 'Name' => 'Rank Math SEO' ),
			'shaped-kit-extras/extras.php'   => array( 'Name' => 'Kit Extras' ),
			'blank/blank.php'                => array( 'Name' => '  ' ),
			'two/a.php'                      => array( 'Name' => '' ),
			'two/b.php'                      => array( 'Name' => ' Second ' ),
			'hello.php'                      => array( 'Name' => 'Hello Dolly' ),
		);

		$this->assertSame( 'Rank Math SEO', McpController::display_name_in( $plugins, 'seo-by-rank-math' ) );
		$this->assertSame( '', McpController::display_name_in( $plugins, 'shaped-kit' ), 'A folder that only starts the same is not a match.' );
		$this->assertSame( 'Kit Extras', McpController::display_name_in( $plugins, 'shaped-kit-extras' ) );
		$this->assertSame( '', McpController::display_name_in( $plugins, 'blank' ) );
		$this->assertSame( 'Second', McpController::display_name_in( $plugins, 'two' ), 'A blank header is skipped for the next file in the folder.' );
		$this->assertSame( '', McpController::display_name_in( $plugins, 'hello.php' ), 'A single-file plugin has no folder.' );
		$this->assertSame( '', McpController::display_name_in( $plugins, '' ) );
	}

	public function test_get_logs_requires_manage_options(): void {
		$this->sign_in_as( 'subscriber' );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/shaped-kit/v1/mcp/logs' ) );
		$this->assertSame( 403, $response->get_status() );
	}

	public function test_get_logs_returns_paginated_and_filtered_records(): void {
		\ShapedKit\Audit\LogTable::install();

		$admin_id = $this->sign_in_as( 'administrator' );

		// Seed two log records.
		\ShapedKit\Audit\LogListener::on_tool_called(
			array(
				'product'     => 'location-weather',
				'ability'     => 'location-weather/get-context',
				'outcome'     => 'ok',
				'duration_ms' => 12,
				'arguments'   => array( 'foo' => 'bar' ),
			)
		);

		\ShapedKit\Audit\LogListener::on_tool_called(
			array(
				'product'     => 'real-testimonials',
				'ability'     => 'real-testimonials/get-context',
				'outcome'     => 'error',
				'duration_ms' => 50,
				'arguments'   => array( 'id' => 99 ),
			)
		);

		// 1. Fetch all (no filter).
		$req      = new WP_REST_Request( 'GET', '/shaped-kit/v1/mcp/logs' );
		$response = rest_do_request( $req );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertCount( 2, $data['items'] );
		$this->assertSame( '2', $response->get_headers()['X-WP-Total'] );

		// 2. Filter by product.
		$req = new WP_REST_Request( 'GET', '/shaped-kit/v1/mcp/logs' );
		$req->set_param( 'product', 'location-weather' );
		$res = rest_do_request( $req );
		$this->assertSame( 1, $res->get_data()['total'] );
		$this->assertSame( 'location-weather', $res->get_data()['items'][0]['product'] );
		$this->assertSame( array( 'foo' ), $res->get_data()['items'][0]['argument_keys'] );

		// 3. Filter by outcome.
		$req = new WP_REST_Request( 'GET', '/shaped-kit/v1/mcp/logs' );
		$req->set_param( 'outcome', 'error' );
		$res = rest_do_request( $req );
		$this->assertSame( 1, $res->get_data()['total'] );
		$this->assertSame( 'error', $res->get_data()['items'][0]['outcome'] );

		\ShapedKit\Audit\LogTable::drop();
	}
}
