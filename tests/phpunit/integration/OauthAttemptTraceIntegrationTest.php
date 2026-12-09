<?php
/**
 * The sign-in attempt trace (PRD E354, plan O4.11a): which REST answers count as a step, which user agent
 * each step needs, bounded writes from public endpoints, and the stop the dashboard is told about.
 *
 * The listener is called directly: core applies 'rest_post_dispatch' only in serve_request(), not in
 * rest_do_request() (wp-includes/rest-api/class-wp-rest-server.php:512, wp-includes/rest-api.php:631-634).
 * The `/.well-known/` answers are checked through WellKnown::answer(): its caller exits after printing, and
 * passing the real user agent from there is checked by the live probe (plan O4.11f).
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\AttemptTrace;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\WellKnown;

/**
 * Runs inside real WordPress.
 */
final class OauthAttemptTraceIntegrationTest extends WP_UnitTestCase {

	const SIGN_IN = 'python-httpx/0.28.1';
	const TOOL    = 'Claude-User';
	const NOW     = 1800000000;

	/**
	 * Writes seen per trace option.
	 *
	 * @var array<string, int>
	 */
	private $writes = array();

	/**
	 * OAuth on, `demo` on and `offp` off, no trace rows.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
		AttemptTrace::delete_all();
		$this->writes = array();
		add_action( 'added_option', array( $this, 'count_write' ) );
		add_action( 'updated_option', array( $this, 'count_write' ) );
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
	 * Count a write to a trace option.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public function count_write( $option ): void {
		if ( 0 === strpos( (string) $option, AttemptTrace::PREFIX ) ) {
			$this->writes[ $option ] = ( $this->writes[ $option ] ?? 0 ) + 1;
		}
	}

	/**
	 * Run one served answer through the listener.
	 *
	 * @param string $method     Method.
	 * @param string $route      Route.
	 * @param int    $status     Final status.
	 * @param string $user_agent User agent.
	 * @return WP_REST_Response The response the listener returned.
	 */
	private function serve( string $method, string $route, int $status, string $user_agent ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'User-Agent', $user_agent );
		$response = new WP_REST_Response( array( 'kept' => true ), $status );
		$response->header( 'X-Kept', 'yes' );

		return AttemptTrace::on_rest_post_dispatch( $response, null, $request );
	}

	/**
	 * Stored time of a step, as the database holds it.
	 *
	 * @param string $step Step.
	 * @return mixed
	 */
	private function stored( string $step ) {
		return get_option( AttemptTrace::PREFIX . $step, null );
	}

	public function test_each_sign_in_answer_records_its_step_and_leaves_the_response_alone(): void {
		$response = $this->serve( 'POST', '/demo/mcp', 401, self::SIGN_IN );
		$this->serve( 'GET', '/shaped-kit/v1/oauth/protected-resource/demo', 200, self::SIGN_IN );
		$this->serve( 'POST', '/shaped-kit/v1/oauth/token', 200, self::SIGN_IN );

		foreach ( array( 'challenge', 'resource', 'token' ) as $step ) {
			$this->assertIsInt( $this->stored( $step ), $step );
			$this->assertEqualsWithDelta( time(), $this->stored( $step ), 5, $step );
		}
		$this->assertNull( $this->stored( 'server' ) );
		$this->assertNull( $this->stored( 'tool' ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( array( 'kept' => true ), $response->get_data() );
		$this->assertSame( 'yes', $response->get_headers()['X-Kept'] );
	}

	public function test_nothing_is_recorded_for_other_agents_routes_statuses_or_products(): void {
		$this->serve( 'POST', '/demo/mcp', 401, 'Mozilla/5.0' );
		$this->serve( 'POST', '/demo/mcp', 401, 'my-python-httpx/1.0' );
		$this->serve( 'POST', '/demo/mcp', 401, self::TOOL );
		$this->serve( 'POST', '/offp/mcp', 401, self::SIGN_IN );
		$this->serve( 'POST', '/unknown/mcp', 401, self::SIGN_IN );
		$this->serve( 'POST', '/demo/mcp', 403, self::SIGN_IN );
		$this->serve( 'POST', '/demo/mcp/extra', 401, self::SIGN_IN );
		$this->serve( 'GET', '/shaped-kit/v1/oauth/protected-resource/demo', 404, self::SIGN_IN );
		$this->serve( 'GET', '/other/v1/oauth/protected-resource/demo', 200, self::SIGN_IN );
		$this->serve( 'GET', '/x/shaped-kit/v1/oauth/protected-resource/demo', 200, self::SIGN_IN );
		$this->serve( 'POST', '/shaped-kit/v1/oauth/token', 400, self::SIGN_IN );
		$this->serve( 'POST', '/shaped-kit/v1/oauth/register', 201, self::SIGN_IN );
		$this->serve( 'GET', '/wp/v2/posts', 200, self::SIGN_IN );

		$this->assertSame( array(), $this->writes );
	}

	public function test_nothing_is_recorded_while_oauth_is_off(): void {
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$this->serve( 'POST', '/demo/mcp', 401, self::SIGN_IN );
		AttemptTrace::record( 'server', self::SIGN_IN, self::NOW );

		$this->assertSame( array(), $this->writes );
	}

	public function test_an_unknown_step_is_never_written(): void {
		AttemptTrace::record( 'register', self::SIGN_IN, self::NOW );
		AttemptTrace::record( '', self::SIGN_IN, self::NOW );

		$this->assertSame( array(), $this->writes );
	}

	public function test_a_flood_writes_once_per_throttle_window(): void {
		for ( $i = 0; $i < 100; $i++ ) {
			AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW + ( $i % 10 ) );
		}
		$this->assertSame( array( AttemptTrace::PREFIX . 'resource' => 1 ), $this->writes );
		$this->assertSame( self::NOW, (int) $this->stored( 'resource' ) );

		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW + AttemptTrace::THROTTLE - 1 );
		$this->assertSame( 1, $this->writes[ AttemptTrace::PREFIX . 'resource' ] );

		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW + AttemptTrace::THROTTLE );
		$this->assertSame( 2, $this->writes[ AttemptTrace::PREFIX . 'resource' ] );
		$this->assertSame( self::NOW + AttemptTrace::THROTTLE, (int) $this->stored( 'resource' ) );
	}

	public function test_a_stored_time_in_the_future_is_overwritten(): void {
		update_option( AttemptTrace::PREFIX . 'server', self::NOW + 1000, false );

		AttemptTrace::record( 'server', self::SIGN_IN, self::NOW );

		$this->assertSame( self::NOW, (int) $this->stored( 'server' ) );
	}

	public function test_the_tool_step_is_written_only_on_the_first_call_after_a_new_token(): void {
		AttemptTrace::record( 'tool', self::TOOL, self::NOW );
		$this->assertNull( $this->stored( 'tool' ), 'no token yet' );

		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW );
		AttemptTrace::record( 'tool', self::SIGN_IN, self::NOW + 1 );
		$this->assertNull( $this->stored( 'tool' ), 'wrong agent' );

		for ( $i = 1; $i <= 50; $i++ ) {
			AttemptTrace::record( 'tool', 'Mozilla/5.0 (compatible; Claude-User/1.0)', self::NOW + $i );
		}
		$this->assertSame( 1, $this->writes[ AttemptTrace::PREFIX . 'tool' ] );
		$this->assertSame( self::NOW + 1, (int) $this->stored( 'tool' ) );

		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW + 100 );
		AttemptTrace::record( 'tool', self::TOOL, self::NOW + 101 );
		$this->assertSame( self::NOW + 101, (int) $this->stored( 'tool' ) );
	}

	public function test_a_successful_mcp_answer_counts_as_the_tool_step(): void {
		AttemptTrace::record( 'token', self::SIGN_IN, time() - 10 );

		$this->serve( 'POST', '/demo/mcp', 101, self::TOOL );
		$this->serve( 'POST', '/demo/mcp', 302, self::TOOL );
		$this->assertNull( $this->stored( 'tool' ) );

		$this->serve( 'POST', '/demo/mcp', 200, self::TOOL );

		$this->assertEqualsWithDelta( time(), $this->stored( 'tool' ), 5 );
	}

	public function test_rows_are_not_autoloaded_and_hold_only_a_time(): void {
		global $wpdb;

		foreach ( AttemptTrace::STEPS as $offset => $step ) {
			AttemptTrace::record( 'token', self::SIGN_IN, self::NOW );
			AttemptTrace::record( $step, 'tool' === $step ? self::TOOL : self::SIGN_IN, self::NOW + 1 + $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the autoload column, which no API exposes.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( AttemptTrace::PREFIX ) . '%' ),
			ARRAY_A
		);

		$this->assertCount( 5, $rows );
		foreach ( $rows as $row ) {
			$this->assertContains( $row['autoload'], array( 'off', 'no' ), $row['option_name'] );
			$this->assertMatchesRegularExpression( '/^\d{10}$/', $row['option_value'], $row['option_name'] );
		}
	}

	public function test_a_stored_value_that_is_not_a_time_counts_as_none(): void {
		update_option( AttemptTrace::PREFIX . 'token', array( 'x' => 1 ), false );

		AttemptTrace::record( 'tool', self::TOOL, self::NOW );

		$this->assertNull( $this->stored( 'tool' ), 'no real token time, so no first call to record' );
	}

	public function test_summary_names_the_missing_server_metadata(): void {
		AttemptTrace::record( 'challenge', self::SIGN_IN, self::NOW - 121 );
		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - 120 );

		$summary = AttemptTrace::summary( self::NOW );

		$this->assertSame( 'server', $summary['stop'] );
		$this->assertSame( self::NOW - 120, $summary['since'] );
		$this->assertSame( self::NOW - 121, $summary['steps']['challenge'] );
		$this->assertNull( $summary['steps']['server'] );
	}

	public function test_summary_waits_for_the_gap_before_naming_a_stop(): void {
		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - AttemptTrace::GAP + 1 );

		$this->assertSame( '', AttemptTrace::summary( self::NOW )['stop'] );
		$this->assertSame( 'server', AttemptTrace::summary( self::NOW + 1 )['stop'] );
	}

	public function test_summary_has_no_stop_when_the_next_step_followed(): void {
		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - 300 );
		AttemptTrace::record( 'server', self::SIGN_IN, self::NOW - 299 );
		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW - 280 );
		AttemptTrace::record( 'tool', self::TOOL, self::NOW - 279 );

		$summary = AttemptTrace::summary( self::NOW );

		$this->assertSame( '', $summary['stop'] );
		$this->assertNull( $summary['since'] );
	}

	public function test_a_step_from_an_earlier_attempt_does_not_hide_a_new_stop(): void {
		AttemptTrace::record( 'server', self::SIGN_IN, self::NOW - 1000 );
		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - 200 );

		$this->assertSame( 'server', AttemptTrace::summary( self::NOW )['stop'] );

		// A throttled server write can trail the resource step by less than the gap: still the same attempt.
		update_option( AttemptTrace::PREFIX . 'server', self::NOW - 200 - AttemptTrace::THROTTLE, false );
		$this->assertSame( '', AttemptTrace::summary( self::NOW )['stop'] );
	}

	public function test_summary_names_missing_tool_calls_and_prefers_the_later_attempt(): void {
		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW - 500 );
		$this->assertSame( 'tool', AttemptTrace::summary( self::NOW )['stop'] );

		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - 100 );
		$summary = AttemptTrace::summary( self::NOW );
		$this->assertSame( 'server', $summary['stop'] );
		$this->assertSame( self::NOW - 100, $summary['since'] );

		AttemptTrace::delete_all();
		AttemptTrace::record( 'resource', self::SIGN_IN, self::NOW - 500 );
		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW - 100 );
		$this->assertSame( 'tool', AttemptTrace::summary( self::NOW )['stop'] );
	}

	public function test_summary_ignores_old_and_future_entries(): void {
		update_option( AttemptTrace::PREFIX . 'resource', self::NOW - AttemptTrace::MAX_AGE - 1, false );
		update_option( AttemptTrace::PREFIX . 'token', self::NOW + 60, false );
		update_option( AttemptTrace::PREFIX . 'challenge', 'not a time', false );

		$summary = AttemptTrace::summary( self::NOW );

		$this->assertSame( array_fill_keys( AttemptTrace::STEPS, null ), $summary['steps'] );
		$this->assertSame( '', $summary['stop'] );

		update_option( AttemptTrace::PREFIX . 'resource', self::NOW - AttemptTrace::MAX_AGE, false );
		$this->assertSame( 'server', AttemptTrace::summary( self::NOW )['stop'] );
	}

	public function test_well_known_answers_record_the_server_and_resource_steps(): void {
		$plain = WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server' );

		$this->assertSame( $plain, WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server', self::SIGN_IN ) );
		$this->assertNotNull( WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/demo/mcp', self::SIGN_IN ) );

		$this->assertEqualsWithDelta( time(), $this->stored( 'server' ), 5 );
		$this->assertEqualsWithDelta( time(), $this->stored( 'resource' ), 5 );
		$this->assertNull( $this->stored( 'challenge' ) );
	}

	public function test_well_known_records_nothing_without_the_agent_or_an_answer(): void {
		WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server' );
		WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server', 'Mozilla/5.0' );
		WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/demo/mcp', self::TOOL );
		WellKnown::answer( 'POST', '/.well-known/oauth-authorization-server', self::SIGN_IN );
		WellKnown::answer( 'GET', '/.well-known/openid-configuration', self::SIGN_IN );
		WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/offp/mcp', self::SIGN_IN );
		WellKnown::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/demo/other', self::SIGN_IN );

		// No host in the stored home address: no metadata to serve, so no step.
		add_filter( 'pre_option_home', '__return_empty_string' );
		$this->assertNull( WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server', self::SIGN_IN ) );
		remove_filter( 'pre_option_home', '__return_empty_string' );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$this->assertNull( WellKnown::answer( 'GET', '/.well-known/oauth-authorization-server', self::SIGN_IN ) );

		$this->assertSame( array(), $this->writes );
	}

	public function test_delete_all_removes_every_row(): void {
		AttemptTrace::record( 'token', self::SIGN_IN, self::NOW );
		foreach ( AttemptTrace::STEPS as $step ) {
			AttemptTrace::record( $step, 'tool' === $step ? self::TOOL : self::SIGN_IN, self::NOW + 1 );
		}

		AttemptTrace::delete_all();

		foreach ( AttemptTrace::STEPS as $step ) {
			$this->assertNull( $this->stored( $step ), $step );
		}
	}
}
