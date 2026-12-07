<?php
/**
 * OAuth authorization: request checks in order (page errors before the redirect is verified, redirect
 * errors after), the pending row, the atomic decision, the grant and the single-use code (plan 4.3,
 * section 7 "Redirects", "Consent", "Codes", D-O8).
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Schema;

/**
 * Runs against the real test database.
 */
final class OauthAuthorizationIntegrationTest extends WP_UnitTestCase {

	const NOW      = 1700000000;
	const USER     = 7;
	const CLIENT   = 'abc123';
	const REDIRECT = 'https://app.example/cb';
	const DEMO     = 'https://site.example/wp-json/demo/mcp';
	const TWO      = 'https://site.example/wp-json/two/mcp';
	const ISS      = 'https%3A%2F%2Fsite.example';

	/**
	 * Products switched on, by slug.
	 *
	 * @var string[]
	 */
	private $on = array( 'demo' );

	/**
	 * Tables, site address, one client and the products filter.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		Schema::install();
		update_option( 'home', 'https://site.example' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', self::CLIENT ),
				'client_id'      => self::CLIENT,
				'client_name'    => "Evil\u{202E}App",
				'type'           => Clients::TYPE_DCR,
				'redirect_uris'  => wp_json_encode( array( self::REDIRECT, 'http://127.0.0.1/cb' ) ),
				'created_at'     => self::NOW - 100,
			)
		);
	}

	/**
	 * Drop the tables (temporary in tests; see OauthSchemaIntegrationTest::tear_down()).
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Products for the filter: demo, two and offp; those in $this->on are switched on.
	 *
	 * @param array $products Entries so far.
	 * @return array
	 */
	public function products( $products ): array {
		foreach ( array( 'demo', 'two', 'offp' ) as $slug ) {
			$products[] = array(
				'slug'        => $slug,
				'name'        => ucfirst( $slug ),
				'mcp_enabled' => in_array( $slug, $this->on, true ),
			);
		}

		return $products;
	}

	/**
	 * A valid request, with changes.
	 *
	 * @param array $changes Parameters to set; a null value removes the parameter.
	 * @return array
	 */
	private function params( array $changes = array() ): array {
		$params = array_merge(
			array(
				'client_id'             => self::CLIENT,
				'redirect_uri'          => self::REDIRECT,
				'response_type'         => 'code',
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', 'verifier', true ) ), '+/', '-_' ), '=' ),
				'code_challenge_method' => 'S256',
				'state'                 => 'st-1',
				'scope'                 => 'openid mcp offline_access',
				'resource'              => self::DEMO,
			),
			$changes
		);

		return array_filter(
			$params,
			static function ( $value ) {
				return null !== $value;
			}
		);
	}

	/**
	 * Open a pending authorization and return its id.
	 *
	 * @param array $changes Parameter changes.
	 * @return string
	 */
	private function open( array $changes = array() ): string {
		$result = Authorization::request( $this->params( $changes ), self::USER, self::NOW );
		$this->assertIsArray( $result );
		$this->assertSame( 'consent', $result['type'] );

		return $result['pending_id'];
	}

	/**
	 * Rows of a table.
	 *
	 * @param string $table Table name.
	 * @return array
	 */
	private function rows( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at, 1", ARRAY_A );
	}

	/**
	 * Query parameters of a redirect URL, decoded.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private function query( string $url ): array {
		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}

	/**
	 * Assert a page error with this code and no stored row.
	 *
	 * @param mixed  $result Result.
	 * @param string $code   Expected code.
	 * @return void
	 */
	private function assertPageError( $result, string $code ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * A valid request stores exactly what was checked and shows the cleaned name.
	 *
	 * @return void
	 */
	public function test_a_valid_request_stores_a_pending_row(): void {
		$result = Authorization::request( $this->params(), self::USER, self::NOW );

		$this->assertSame( 'consent', $result['type'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $result['pending_id'] );
		$this->assertSame( 'EvilApp', $result['client_name'] );
		$this->assertSame( self::REDIRECT, $result['redirect_uri'] );
		$this->assertSame( self::DEMO, $result['resource'] );

		$rows = $this->rows( Schema::pending_table() );
		$this->assertCount( 1, $rows );
		$this->assertSame( $result['pending_id'], $rows[0]['id'] );
		$this->assertSame( (string) self::USER, $rows[0]['user_id'] );
		$this->assertSame( 'mcp offline_access', $rows[0]['scope'] );
		$this->assertSame( 'st-1', $rows[0]['state'] );
		$this->assertSame( 'pending', $rows[0]['status'] );
		$this->assertNull( $rows[0]['grant_id'] );
		$this->assertSame( (string) ( self::NOW + 600 ), $rows[0]['expires_at'] );
		$this->assertSame( 600, Authorization::PENDING_TTL );
		$this->assertSame( 120, Authorization::CODE_TTL );
	}

	/**
	 * Client and redirect URI errors are shown on the page, never redirected, and store nothing.
	 *
	 * @return void
	 */
	public function test_errors_before_the_redirect_is_verified_stay_on_the_page(): void {
		$cases = array(
			'invalid_client'       => array(
				array( 'client_id' => null ),
				array( 'client_id' => 'unknown' ),
				array( 'client_id' => array( self::CLIENT ) ),
				array( 'client_id' => self::CLIENT . "\n" ),
			),
			'invalid_redirect_uri' => array(
				array( 'redirect_uri' => 'https://evil.example/cb' ),
				array( 'redirect_uri' => array( self::REDIRECT ) ),
				array( 'redirect_uri' => self::REDIRECT . '#x' ),
				array( 'redirect_uri' => null ),
			),
		);

		foreach ( $cases as $code => $list ) {
			foreach ( $list as $changes ) {
				$this->assertPageError( Authorization::request( $this->params( $changes ), self::USER, self::NOW ), $code );
			}
		}

		$this->assertSame( array(), $this->rows( Schema::pending_table() ) );
	}

	/**
	 * Later errors go back to the verified redirect URI with the error, state and iss, and store nothing.
	 *
	 * @return void
	 */
	public function test_errors_after_the_redirect_is_verified_go_back_to_the_app(): void {
		$cases = array(
			array( array( 'response_type' => null ), 'invalid_request' ),
			array( array( 'response_type' => 'token' ), 'unsupported_response_type' ),
			array( array( 'response_type' => array( 'code' ) ), 'invalid_request' ),
			array( array( 'code_challenge' => null ), 'invalid_request' ),
			array( array( 'code_challenge_method' => null ), 'invalid_request' ),
			array( array( 'code_challenge_method' => 'plain' ), 'invalid_request' ),
			array( array( 'code_challenge' => 'short' ), 'invalid_request' ),
			array( array( 'scope' => str_repeat( 'a', 257 ) ), 'invalid_scope' ),
			array( array( 'resource' => 'https://site.example/wp-json/offp/mcp' ), 'invalid_target' ),
			array( array( 'resource' => 'https://site.example/wp-json/unknown/mcp' ), 'invalid_target' ),
			array( array( 'resource' => self::DEMO . '/' ), 'invalid_target' ),
			array( array( 'resource' => array( self::DEMO ) ), 'invalid_target' ),
		);

		foreach ( $cases as $case ) {
			$result = Authorization::request( $this->params( $case[0] ), self::USER, self::NOW );
			$label  = wp_json_encode( $case[0] );

			$this->assertSame( 'redirect', $result['type'], $label );
			$this->assertSame( 0, strpos( $result['url'], self::REDIRECT . '?error=' . $case[1] . '&' ), $label );
			$query = $this->query( $result['url'] );
			$this->assertSame( 'st-1', $query['state'], $label );
			$this->assertSame( 'https://site.example', $query['iss'], $label );
			$this->assertNotEmpty( $query['error_description'], $label );
		}

		$this->assertSame( array(), $this->rows( Schema::pending_table() ) );
	}

	/**
	 * A state that cannot be echoed gives invalid_request without a state.
	 *
	 * @return void
	 */
	public function test_an_unusable_state_is_not_echoed(): void {
		foreach ( array( array( 'a' ), str_repeat( 's', 1025 ), "a\nb" ) as $state ) {
			$result = Authorization::request( $this->params( array( 'state' => $state ) ), self::USER, self::NOW );
			$query  = $this->query( $result['url'] );

			$this->assertSame( 'invalid_request', $query['error'] );
			$this->assertArrayNotHasKey( 'state', $query );
			$this->assertSame( 'https://site.example', $query['iss'] );
		}
	}

	/**
	 * Every redirect survives wp_sanitize_redirect() unchanged, so a state with characters core strips
	 * comes back byte for byte.
	 *
	 * @return void
	 */
	public function test_state_survives_the_redirect_byte_for_byte(): void {
		$state = ' a"b\'c\\d<e>{f}|g^h`i~j%0Ak%0dl#m?n&o=p+q ';

		$denied = Authorization::request(
			$this->params(
				array(
					'response_type' => 'x',
					'state'         => $state,
				)
			),
			self::USER,
			self::NOW
		);
		$this->assertSame( $denied['url'], wp_sanitize_redirect( $denied['url'] ) );
		$this->assertSame( $state, $this->query( $denied['url'] )['state'] );

		$id      = $this->open( array( 'state' => $state ) );
		$allowed = Authorization::decide( $id, self::USER, true, '', self::NOW );
		$this->assertSame( $allowed['url'], wp_sanitize_redirect( $allowed['url'] ) );
		$this->assertSame( $state, $this->query( $allowed['url'] )['state'] );
	}

	/**
	 * A redirect URI with its own query gets the parameters appended with &.
	 *
	 * @return void
	 */
	public function test_parameters_are_appended_to_an_existing_query(): void {
		$this->assertSame(
			'https://a.example/cb?x=1&code=c&iss=i',
			Authorization::redirect_url(
				'https://a.example/cb?x=1',
				array(
					'code'  => 'c',
					'state' => '',
					'iss'   => 'i',
				)
			)
		);
		$this->assertSame( 'https://a.example/cb?a%20b=c%2Fd', Authorization::redirect_url( 'https://a.example/cb', array( 'a b' => 'c/d' ) ) );
	}

	/**
	 * Decision D-O8: without resource, one product on is used; several mean a pick; none is a page error.
	 *
	 * @return void
	 */
	public function test_a_missing_resource(): void {
		$one = Authorization::request( $this->params( array( 'resource' => null ) ), self::USER, self::NOW );
		$this->assertSame( self::DEMO, $one['resource'] );

		$this->on = array( 'demo', 'two' );
		$several  = Authorization::request( $this->params( array( 'resource' => null ) ), self::USER, self::NOW );
		$this->assertSame( '', $several['resource'] );

		$this->on = array();
		$this->assertPageError( Authorization::request( $this->params( array( 'resource' => null ) ), self::USER, self::NOW ), 'no_product' );
	}

	/**
	 * Allow: a redirect with code, state and iss; a code row bound to the request; a grant that is not yet
	 * active, with the cleaned name.
	 *
	 * @return void
	 */
	public function test_allow_issues_a_bound_code_and_an_inactive_grant(): void {
		$id     = $this->open();
		$result = Authorization::decide( $id, self::USER, true, '', self::NOW );
		$query  = $this->query( $result['url'] );

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertSame( 0, strpos( $result['url'], self::REDIRECT . '?code=' ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $query['code'] );
		$this->assertSame( 'st-1', $query['state'] );
		$this->assertSame( 'https://site.example', $query['iss'] );
		$this->assertStringEndsWith( '&iss=' . self::ISS, $result['url'] );

		$grants = $this->rows( Schema::grants_table() );
		$this->assertCount( 1, $grants );
		$this->assertSame( 'EvilApp', $grants[0]['client_name'] );
		$this->assertSame( (string) self::USER, $grants[0]['user_id'] );
		$this->assertSame( self::DEMO, $grants[0]['resource'] );
		$this->assertSame( 'mcp offline_access', $grants[0]['scope'] );
		$this->assertSame( $id, $grants[0]['pending_id'] );
		$this->assertNull( $grants[0]['activated_at'] );

		$codes = $this->rows( Schema::codes_table() );
		$this->assertCount( 1, $codes );
		$this->assertSame( hash( 'sha256', $query['code'] ), $codes[0]['code_hash'] );
		$this->assertSame( $grants[0]['id'], $codes[0]['grant_id'] );
		$this->assertSame( self::CLIENT, $codes[0]['client_id'] );
		$this->assertSame( self::REDIRECT, $codes[0]['redirect_uri'] );
		$this->assertSame( $this->params()['code_challenge'], $codes[0]['code_challenge'] );
		$this->assertSame( self::DEMO, $codes[0]['resource'] );
		$this->assertSame( (string) ( self::NOW + 120 ), $codes[0]['expires_at'] );
		$this->assertNull( $codes[0]['used_at'] );

		$pending = $this->rows( Schema::pending_table() );
		$this->assertSame( 'approved', $pending[0]['status'] );
		$this->assertSame( $grants[0]['id'], $pending[0]['grant_id'] );
	}

	/**
	 * A double Allow keeps one grant and gives a fresh code; the earlier unused code expires at once.
	 *
	 * @return void
	 */
	public function test_a_double_allow_keeps_one_grant(): void {
		$id     = $this->open();
		$first  = $this->query( Authorization::decide( $id, self::USER, true, '', self::NOW )['url'] );
		$second = $this->query( Authorization::decide( $id, self::USER, true, '', self::NOW + 5 )['url'] );

		$this->assertNotSame( $first['code'], $second['code'] );
		$this->assertCount( 1, $this->rows( Schema::grants_table() ) );

		$codes = $this->rows( Schema::codes_table() );
		$this->assertCount( 2, $codes );
		$this->assertSame( hash( 'sha256', $first['code'] ), $codes[0]['code_hash'] );
		$this->assertSame( (string) ( self::NOW + 5 ), $codes[0]['expires_at'] );
		$this->assertNull( $codes[0]['used_at'] );
		$this->assertSame( (string) ( self::NOW + 125 ), $codes[1]['expires_at'] );
	}

	/**
	 * Once the grant is active or revoked, another Allow is refused and issues nothing.
	 *
	 * @return void
	 */
	public function test_allow_after_the_connection_completed_is_refused(): void {
		global $wpdb;

		foreach ( array( 'activated_at', 'revoked_at' ) as $column ) {
			$id = $this->open();
			Authorization::decide( $id, self::USER, true, '', self::NOW );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture change.
			$wpdb->update( Schema::grants_table(), array( $column => self::NOW + 1 ), array( 'pending_id' => $id ) );
			$before = count( $this->rows( Schema::codes_table() ) );

			$this->assertPageError( Authorization::decide( $id, self::USER, true, '', self::NOW + 2 ), 'already_decided' );
			$this->assertCount( $before, $this->rows( Schema::codes_table() ) );
		}
	}

	/**
	 * Deny: access_denied with state and iss, nothing issued; a repeat gives the same answer; the
	 * opposite decision either way is refused.
	 *
	 * @return void
	 */
	public function test_deny_and_conflicting_decisions(): void {
		$id     = $this->open();
		$denied = Authorization::decide( $id, self::USER, false, '', self::NOW );

		$this->assertSame( self::REDIRECT . '?error=access_denied&error_description=The%20user%20denied%20the%20request.&state=st-1&iss=' . self::ISS, $denied['url'] );
		$this->assertSame( $denied, Authorization::decide( $id, self::USER, false, '', self::NOW + 1 ) );
		$this->assertPageError( Authorization::decide( $id, self::USER, true, '', self::NOW + 2 ), 'already_decided' );
		$this->assertSame( array(), $this->rows( Schema::grants_table() ) );
		$this->assertSame( array(), $this->rows( Schema::codes_table() ) );
		$this->assertSame( 'denied', $this->rows( Schema::pending_table() )[0]['status'] );

		$id = $this->open();
		Authorization::decide( $id, self::USER, true, '', self::NOW );
		$this->assertPageError( Authorization::decide( $id, self::USER, false, '', self::NOW + 1 ), 'already_decided' );
	}

	/**
	 * A decision at the expiry second is refused; one second before is accepted.
	 *
	 * @return void
	 */
	public function test_expiry_boundary_is_exact(): void {
		$id = $this->open();
		$this->assertPageError( Authorization::decide( $id, self::USER, true, '', self::NOW + 600 ), 'expired' );
		$this->assertPageError( Authorization::decide( $id, self::USER, false, '', self::NOW + 600 ), 'expired' );
		$this->assertSame( 'redirect', Authorization::decide( $id, self::USER, true, '', self::NOW + 599 )['type'] );
	}

	/**
	 * Another user's pending row reads as unknown, and a malformed id runs no query.
	 *
	 * @return void
	 */
	public function test_only_the_requesting_user_can_decide(): void {
		global $wpdb;

		$id = $this->open();
		$this->assertPageError( Authorization::decide( $id, self::USER + 1, true, '', self::NOW ), 'not_found' );
		$this->assertPageError( Authorization::decide( $id, 0, false, '', self::NOW ), 'not_found' );
		$this->assertSame( 'pending', $this->rows( Schema::pending_table() )[0]['status'] );

		$before = $wpdb->num_queries;
		foreach ( array( '', 'x', strtoupper( $id ), $id . "\n", $id . 'a' ) as $bad ) {
			$this->assertPageError( Authorization::decide( $bad, self::USER, true, '', self::NOW ), 'not_found' );
		}
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * With several products on, the pick must be a switched-on endpoint and is recorded everywhere.
	 *
	 * @return void
	 */
	public function test_the_product_pick(): void {
		$this->on = array( 'demo', 'two' );
		$id       = $this->open( array( 'resource' => null ) );

		foreach ( array( '', 'https://site.example/wp-json/offp/mcp', self::TWO . '/' ) as $pick ) {
			$this->assertPageError( Authorization::decide( $id, self::USER, true, $pick, self::NOW ), 'invalid_target' );
		}

		$this->assertSame( 'redirect', Authorization::decide( $id, self::USER, true, self::TWO, self::NOW )['type'] );
		$this->assertSame( self::TWO, $this->rows( Schema::pending_table() )[0]['resource'] );
		$this->assertSame( self::TWO, $this->rows( Schema::grants_table() )[0]['resource'] );
		$this->assertSame( self::TWO, $this->rows( Schema::codes_table() )[0]['resource'] );

		// A pick cannot change a request that named its resource.
		$named = $this->open( array( 'resource' => self::DEMO ) );
		Authorization::decide( $named, self::USER, true, self::TWO, self::NOW );
		$this->assertSame( self::DEMO, $this->rows( Schema::grants_table() )[1]['resource'] );
	}

	/**
	 * A product switched off, or a client removed, after the request was opened stops the Allow.
	 *
	 * @return void
	 */
	public function test_state_is_checked_again_at_decision_time(): void {
		global $wpdb;

		$id       = $this->open();
		$this->on = array();
		$this->assertPageError( Authorization::decide( $id, self::USER, true, '', self::NOW ), 'invalid_target' );

		$this->on = array( 'demo' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture change.
		$wpdb->delete( Schema::clients_table(), array( 'client_id' => self::CLIENT ) );
		$this->assertPageError( Authorization::decide( $id, self::USER, true, '', self::NOW ), 'invalid_client' );

		$this->assertSame( array(), $this->rows( Schema::grants_table() ) );
		$this->assertSame( 'pending', $this->rows( Schema::pending_table() )[0]['status'] );
	}

	/**
	 * A parallel request that decided first: the same decision continues on the one grant, the opposite
	 * one is refused.
	 *
	 * @return void
	 */
	public function test_a_parallel_decision_wins_the_race(): void {
		global $wpdb;

		$table = Schema::pending_table();
		foreach ( array(
			'approved' => 'redirect',
			'denied'   => 'already_decided',
		) as $winner => $expected ) {
			$id   = $this->open();
			$race = static function ( $query ) use ( $wpdb, $table, $id, $winner, &$race ) {
				if ( 0 === strpos( $query, "UPDATE {$table} SET status" ) ) {
					remove_filter( 'query', $race );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulated parallel request.
					$wpdb->update( $table, array( 'status' => $winner ), array( 'id' => $id ) );
				}
				return $query;
			};
			add_filter( 'query', $race );

			$result = Authorization::decide( $id, self::USER, true, '', self::NOW );
			remove_filter( 'query', $race );

			if ( 'redirect' === $expected ) {
				$this->assertSame( 'redirect', $result['type'] );
			} else {
				$this->assertPageError( $result, $expected );
			}
		}

		$this->assertCount( 1, $this->rows( Schema::grants_table() ) );
	}

	/**
	 * Two Allows reaching the grant insert for one pending row make one grant (unique pending_id).
	 *
	 * @return void
	 */
	public function test_the_grant_insert_is_idempotent(): void {
		global $wpdb;

		$id     = $this->open();
		$grants = Schema::grants_table();
		$twice  = static function ( $query ) use ( $wpdb, $grants, &$twice ) {
			if ( 0 === strpos( $query, "INSERT IGNORE INTO {$grants}" ) ) {
				remove_filter( 'query', $twice );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Simulated parallel insert of the same row.
				$wpdb->query( $query );
			}
			return $query;
		};
		add_filter( 'query', $twice );

		$result = Authorization::decide( $id, self::USER, true, '', self::NOW );
		remove_filter( 'query', $twice );

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertCount( 1, $this->rows( $grants ) );
	}

	/**
	 * A database failure is a server error and never a redirect with a code.
	 *
	 * @return void
	 */
	public function test_database_failures_are_server_errors(): void {
		global $wpdb;

		$id = $this->open();
		foreach ( array( Schema::pending_table(), Schema::grants_table(), Schema::codes_table() ) as $table ) {
			$break = static function ( $query ) use ( $table ) {
				return str_replace( $table, 'shaped_kit_missing_table', $query );
			};
			add_filter( 'query', $break );
			$suppress = $wpdb->suppress_errors();

			$decided = Authorization::decide( $id, self::USER, true, '', self::NOW );
			$opened  = Authorization::request( $this->params(), self::USER, self::NOW );

			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertPageError( $decided, 'oauth_server_error' );
			$this->assertSame( array( 'status' => 500 ), $decided->get_error_data() );

			if ( Schema::pending_table() === $table ) {
				$this->assertPageError( $opened, 'oauth_server_error' );
			}
		}
	}

	/**
	 * A failed client lookup while opening, or a failed decision write, is a server error: never "unknown
	 * app" and never "already decided".
	 *
	 * @return void
	 */
	public function test_a_failed_lookup_or_decision_write_is_a_server_error(): void {
		global $wpdb;

		$clients = Schema::clients_table();
		$pending = Schema::pending_table();
		$id      = $this->open();
		$cases   = array(
			array( "FROM {$clients}", 'FROM shaped_kit_missing_table' ),
			array( "UPDATE {$pending} SET status", 'UPDATE shaped_kit_missing_table SET status' ),
		);

		foreach ( $cases as $case ) {
			$break = static function ( $query ) use ( $case ) {
				return str_replace( $case[0], $case[1], $query );
			};
			add_filter( 'query', $break );
			$suppress = $wpdb->suppress_errors();

			$result = 0 === strpos( $case[0], 'FROM' )
				? Authorization::request( $this->params(), self::USER, self::NOW )
				: Authorization::decide( $id, self::USER, true, '', self::NOW );

			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertPageError( $result, 'oauth_server_error' );
			$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		}

		$this->assertSame( 'pending', $this->rows( $pending )[0]['status'] );
	}
}
