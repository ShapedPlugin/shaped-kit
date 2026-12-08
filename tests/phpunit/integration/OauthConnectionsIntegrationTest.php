<?php
/**
 * Connected apps (plan O4.4): the administrator's list, single disconnect and disconnect-all routes.
 *
 * @package ShapedKit
 */

use ShapedKit\Audit\LogListener;
use ShapedKit\Audit\LogTable;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Lifecycle;
use ShapedKit\Oauth\Policy;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress with the plugin's routes registered.
 */
final class OauthConnectionsIntegrationTest extends WP_UnitTestCase {

	/**
	 * Create the OAuth tables for each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		LogTable::install();
		LogListener::reset_state();
	}

	/**
	 * Drop the tables and forget the signed-in user and REST state.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$GLOBALS['wp_rest_auth_cookie'] = false;
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		Schema::drop();
		LogTable::drop();
		LogListener::reset_state();
		parent::tear_down();
	}

	/**
	 * Insert a grant.
	 *
	 * @param array $fields Columns to set over an activated, live default.
	 * @return int Grant id.
	 */
	private function grant( array $fields ): int {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::grants_table(),
			array_merge(
				array(
					'client_id'           => 'skc_one',
					'client_name'         => 'One',
					'user_id'             => 1,
					'resource'            => 'https://site.example/wp-json/demo/mcp',
					'scope'               => 'mcp',
					'pending_id'          => wp_generate_uuid4(),
					'created_at'          => $now - 20,
					'activated_at'        => $now - 10,
					'absolute_expires_at' => $now + 3600,
				),
				$fields
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert a refresh token for a grant.
	 *
	 * @param int   $grant_id Grant id.
	 * @param array $fields   Columns to set over a live default.
	 * @return void
	 */
	private function refresh( int $grant_id, array $fields = array() ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::tokens_table(),
			array_merge(
				array(
					'token_hash' => hash( 'sha256', wp_generate_uuid4() ),
					'kind'       => 'refresh',
					'grant_id'   => $grant_id,
					'created_at' => time() - 10,
					'expires_at' => time() + 3600,
				),
				$fields
			)
		);
	}

	/**
	 * Insert a client registration.
	 *
	 * @param string $client_id Client id.
	 * @param string $type      Client type.
	 * @param array  $redirects Registered redirect URIs.
	 * @return void
	 */
	private function client( string $client_id, string $type, array $redirects ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', $client_id ),
				'client_id'      => $client_id,
				'client_name'    => 'Client',
				'type'           => $type,
				'redirect_uris'  => wp_json_encode( $redirects ),
				'created_at'     => time() - 30,
			)
		);
	}

	/**
	 * Is the grant still not revoked?
	 *
	 * @param int $grant_id Grant id.
	 * @return bool
	 */
	private function live( int $grant_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads its own fixture table.
		return null === $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_at FROM ' . Schema::grants_table() . ' WHERE id = %d', $grant_id ) );
	}

	/**
	 * Sign in an administrator with a valid REST cookie nonce.
	 *
	 * @return int User id.
	 */
	private function admin(): int {
		$admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Site Owner',
			)
		);
		wp_set_current_user( $admin );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );

		return $admin;
	}

	/**
	 * Run a request through core's cookie check (as a browser request is) and then the route.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path below the OAuth connections route.
	 * @param array  $params Body parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path = '', array $params = array() ): WP_REST_Response {
		$auth = apply_filters( 'rest_authentication_errors', null );
		if ( is_wp_error( $auth ) ) {
			return rest_convert_error_to_response( $auth );
		}

		$request = new WP_REST_Request( $method, '/shaped-kit/v1' . OauthController::CONNECTIONS_ROUTE . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Only usable connections are listed; each row says who the app is and whether its user may still connect.
	 *
	 * @return void
	 */
	public function test_the_list_shows_only_usable_connections_with_their_state(): void {
		$admin  = $this->admin();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		// A failed lifecycle revoke (PRD E290) can leave a grant whose user no longer exists.
		$gone = PHP_INT_MAX;
		$cimd = 'https://Publisher.example/client.json';
		$this->client( $cimd, Clients::TYPE_CIMD, array( 'https://callback.example/cb' ) );
		$this->client( 'skc_dcr', Clients::TYPE_DCR, array( 'https://claude.ai/cb', 'https://other.example/cb', 'https://CLAUDE.ai/cb2' ) );

		$products = static function ( $products ) {
			$products[] = array(
				'slug' => 'demo',
				'name' => '<b>Demo</b>',
			);
			return $products;
		};
		add_filter( 'shaped_kit/products', $products );

		$listed = $this->grant(
			array(
				'client_id'    => $cimd,
				'user_id'      => $admin,
				'resource'     => Endpoint::endpoint_url( 'demo' ),
				'activated_at' => time() - 5,
			)
		);
		$this->refresh( $listed );
		$dcr = $this->grant(
			array(
				'client_id'    => 'skc_dcr',
				'user_id'      => $editor,
				'activated_at' => time() - 6,
			)
		);
		$this->refresh( $dcr );
		$orphan = $this->grant(
			array(
				'user_id'      => $gone,
				'activated_at' => time() - 7,
			)
		);
		$this->refresh( $orphan );

		$dead = $this->grant( array() );
		$this->refresh( $dead, array( 'expires_at' => time() - 1 ) );
		$used = $this->grant( array() );
		$this->refresh( $used, array( 'used_at' => time() - 1 ) );
		$this->refresh( $this->grant( array( 'activated_at' => null ) ) );
		$this->refresh( $this->grant( array( 'absolute_expires_at' => time() - 1 ) ) );
		$this->refresh( $this->grant( array( 'revoked_at' => time() - 1 ) ) );

		$response = $this->call( 'GET' );
		remove_filter( 'shaped_kit/products', $products );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( $listed, $dcr, $orphan ), wp_list_pluck( $data, 'id' ) );
		$this->assertSame( 'Demo', $data[0]['product_name'], 'The endpoint URL is shown as the product name, without markup.' );
		$this->assertSame( '', $data[1]['product_name'], 'An endpoint no product announces has no name.' );

		$this->assertSame( Clients::TYPE_CIMD, $data[0]['client_type'] );
		$this->assertSame( 'publisher.example', $data[0]['publisher_host'] );
		$this->assertSame( array( 'callback.example' ), $data[0]['redirect_hosts'] );
		$this->assertSame( 'Site Owner', $data[0]['user_name'] );
		$this->assertTrue( $data[0]['user_exists'] );
		$this->assertTrue( $data[0]['user_can_connect'] );

		$this->assertSame( '', $data[1]['publisher_host'] );
		$this->assertSame( array( 'claude.ai', 'other.example' ), $data[1]['redirect_hosts'] );
		$this->assertTrue( $data[1]['user_exists'] );
		$this->assertFalse( $data[1]['user_can_connect'], 'An editor lacks the default manage_options capability.' );

		$this->assertSame( '', $data[2]['user_name'] );
		$this->assertFalse( $data[2]['user_exists'] );
		$this->assertFalse( $data[2]['user_can_connect'] );
	}

	/**
	 * Every connections route refuses a signed-out visitor, a non-administrator and a cookie without a nonce,
	 * and none of those requests revokes anything.
	 *
	 * @return void
	 */
	public function test_every_route_is_admin_only_and_needs_the_rest_nonce(): void {
		$grant = $this->grant( array() );
		$this->refresh( $grant );
		$routes = array(
			array( 'GET', '' ),
			array( 'DELETE', '', array( 'confirm' => true ) ),
			array( 'DELETE', '/' . $grant ),
		);

		foreach ( $routes as $route ) {
			list( $method, $path ) = $route;
			$params                = $route[2] ?? array();

			wp_set_current_user( 0 );
			$GLOBALS['wp_rest_auth_cookie'] = false;
			unset( $_SERVER['HTTP_X_WP_NONCE'] );
			$this->assertSame( 401, $this->call( $method, $path, $params )->get_status(), "Signed out: {$method} {$path}" );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$GLOBALS['wp_rest_auth_cookie'] = true;
			$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
			$this->assertSame( 403, $this->call( $method, $path, $params )->get_status(), "Editor: {$method} {$path}" );

			$this->admin();
			unset( $_SERVER['HTTP_X_WP_NONCE'] );
			$this->assertSame( 401, $this->call( $method, $path, $params )->get_status(), "No nonce: {$method} {$path}" );

			$this->admin();
			$_SERVER['HTTP_X_WP_NONCE'] = 'bad-nonce';
			$this->assertSame( 403, $this->call( $method, $path, $params )->get_status(), "Bad nonce: {$method} {$path}" );
		}

		$this->assertTrue( $this->live( $grant ) );
	}

	/**
	 * One disconnect revokes exactly the chosen grant; a replay or an unknown id answers 404.
	 *
	 * @return void
	 */
	public function test_disconnecting_one_app_leaves_the_others(): void {
		$this->admin();
		$target = $this->grant( array() );
		$other  = $this->grant( array() );

		$response = $this->call( 'DELETE', '/' . $target );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'disconnected' => true,
				'id'           => $target,
			),
			$response->get_data()
		);
		$this->assertFalse( $this->live( $target ) );
		$this->assertTrue( $this->live( $other ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$event = $wpdb->get_row( 'SELECT * FROM ' . LogTable::table_name() . ' ORDER BY id DESC LIMIT 1' );
		$this->assertSame( 'oauth/disconnected', $event->ability );
		$this->assertSame( 'OAuth: One', $event->app_password_name );
		$this->assertSame( wp_json_encode( array( 'grant_id', 'connection_user' ) ), $event->argument_keys );
		$this->assertSame( get_current_user_id(), (int) $event->user_id, 'Filed under the administrator who acted.' );
		$this->assertSame( 'admin_disconnect', $event->error_id );

		$this->assertSame( 404, $this->call( 'DELETE', '/' . $target )->get_status() );
		$this->assertSame( 404, $this->call( 'DELETE', '/' . ( $other + 100 ) )->get_status() );
		$this->assertTrue( $this->live( $other ) );
	}

	/**
	 * Disconnect-all needs confirmation while connections are live, then revokes every grant.
	 *
	 * @return void
	 */
	public function test_disconnect_all_needs_confirmation(): void {
		$this->admin();
		$one = $this->grant( array() );
		$two = $this->grant( array() );

		$response = $this->call( 'DELETE' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'confirmation_required', $response->get_data()['code'] );
		$this->assertSame( 2, $response->get_data()['data']['connections'] );
		$this->assertTrue( $this->live( $one ) );
		$this->assertTrue( $this->live( $two ) );

		$response = $this->call( 'DELETE', '', array( 'confirm' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $this->live( $one ) );
		$this->assertFalse( $this->live( $two ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$event = $wpdb->get_row( 'SELECT * FROM ' . LogTable::table_name() . ' ORDER BY id DESC LIMIT 1' );
		$this->assertSame( 'oauth/disconnected', $event->ability );
		$this->assertSame( 'OAuth: All apps (2 connections)', $event->app_password_name );
		$this->assertSame( '[]', $event->argument_keys );
		$this->assertSame( 'disconnect_all', $event->error_id );
		$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LogTable::table_name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.

		$response = $this->call( 'DELETE', '', array( 'confirm' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $rows, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LogTable::table_name() ), 'Nothing left to disconnect writes no row.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
	}

	/**
	 * Switch-off and trust-policy tightening also audit the connections they revoke.
	 *
	 * @return void
	 */
	public function test_other_revocation_paths_audit_disconnected_connections(): void {
		$this->admin();
		$grant = $this->grant( array() );

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$off = new WP_REST_Request( 'POST' );
		$off->set_param( 'enabled', false );
		$off->set_param( 'confirm_disable', true );
		$this->assertFalse( OauthController::save_settings( $off ) instanceof WP_Error );
		$this->assertFalse( $this->live( $grant ) );

		$policy_grant = $this->grant( array() );
		$policy       = new WP_REST_Request( 'POST' );
		$policy->set_param( 'mode', Policy::MODE_ONLY );
		$policy->set_param( 'origins', array() );
		$policy->set_param( 'cimd_urls', array() );
		$policy->set_param( 'confirm_tighten', true );
		$policy->set_param( 'affected_client_ids', array( 'skc_one' ) );
		$this->assertFalse( OauthController::save_policy( $policy ) instanceof WP_Error );
		$this->assertFalse( $this->live( $policy_grant ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$events = $wpdb->get_results( 'SELECT ability, app_password_name, argument_keys, error_id FROM ' . LogTable::table_name() . ' ORDER BY id ASC', ARRAY_A );
		$this->assertCount( 2, $events, 'The switch-off writes one row, not one per revoke call.' );
		$this->assertSame( 'OAuth: All apps (1 connection)', $events[0]['app_password_name'] );
		$this->assertSame( 'disconnect_all', $events[0]['error_id'] );
		$this->assertSame( 'OAuth: One', $events[1]['app_password_name'] );
		$this->assertSame( wp_json_encode( array( 'client_id' ) ), $events[1]['argument_keys'] );
		$this->assertSame( 'policy_tightened', $events[1]['error_id'] );
	}

	/**
	 * Account events end a user's connections and log it once, under that user; a revoke that ends nothing,
	 * and a switch turned off outside the dashboard, behave the same way (plan 4.5).
	 *
	 * @return void
	 */
	public function test_account_and_switch_revokes_are_logged_once(): void {
		global $wpdb;

		$admin = $this->admin();
		$user  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->grant( array( 'user_id' => $user ) );
		$this->grant( array( 'user_id' => $user ) );

		Lifecycle::revoke_user( $user );
		Lifecycle::revoke_user( $user );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$events = $wpdb->get_results( 'SELECT user_id, app_password_name, error_id FROM ' . LogTable::table_name() . ' ORDER BY id ASC', ARRAY_A );
		$this->assertCount( 1, $events );
		$this->assertSame( $user, (int) $events[0]['user_id'] );
		$this->assertSame( 'OAuth: All apps (2 connections)', $events[0]['app_password_name'] );
		$this->assertSame( 'account_changed', $events[0]['error_id'] );

		$this->grant( array( 'user_id' => $admin ) );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$events = $wpdb->get_results( 'SELECT user_id, error_id FROM ' . LogTable::table_name() . ' ORDER BY id ASC', ARRAY_A );
		$this->assertCount( 2, $events );
		$this->assertSame( $admin, (int) $events[1]['user_id'] );
		$this->assertSame( 'disconnect_all', $events[1]['error_id'] );
	}

	/**
	 * A database failure on any route answers a generic 500 that names no table, and changes nothing
	 * (PRD E290: the owner sees the failure instead of a false success).
	 *
	 * @return void
	 */
	public function test_a_database_failure_is_reported(): void {
		global $wpdb;

		$this->admin();
		$grant = $this->grant( array() );
		$this->refresh( $grant );
		$table = Schema::grants_table();
		$break = static function ( $query ) use ( $table ) {
			return str_replace( $table, 'shaped_kit_missing_table', $query );
		};

		$cases = array(
			array( 'GET', '', array() ),
			array( 'DELETE', '/' . $grant, array() ),
			array( 'DELETE', '', array( 'confirm' => true ) ),
		);
		foreach ( $cases as $case ) {
			add_filter( 'query', $break );
			$suppress = $wpdb->suppress_errors();
			$response = $this->call( $case[0], $case[1], $case[2] );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertSame( 500, $response->get_status(), "{$case[0]} {$case[1]}" );
			$this->assertSame( Tokens::ERROR_SERVER, $response->get_data()['code'] );
			$this->assertStringNotContainsString( 'shaped_kit', $response->get_data()['message'] );
		}

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$off = new WP_REST_Request( 'POST' );
		$off->set_param( 'enabled', false );
		$off->set_param( 'confirm_disable', true );
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$response = OauthController::save_settings( $off );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertTrue( is_wp_error( $response ) );
		$this->assertSame( Tokens::ERROR_SERVER, $response->get_error_code() );

		$policy = new WP_REST_Request( 'POST' );
		$policy->set_param( 'mode', Policy::MODE_ONLY );
		$policy->set_param( 'origins', array() );
		$policy->set_param( 'cimd_urls', array() );
		$policy->set_param( 'confirm_tighten', true );
		$policy->set_param( 'affected_client_ids', array( 'skc_one' ) );
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$response = OauthController::save_policy( $policy );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertTrue( is_wp_error( $response ) );
		$this->assertSame( Tokens::ERROR_SERVER, $response->get_error_code() );

		$this->assertTrue( $this->live( $grant ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the local audit fixture table.
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LogTable::table_name() ) );
	}
}
