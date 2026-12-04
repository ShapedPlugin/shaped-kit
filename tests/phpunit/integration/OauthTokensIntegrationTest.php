<?php
/**
 * OAuth access tokens: only a hash is stored, and a token is accepted only while it and its grant are
 * live and only for its own endpoint. A broken database is a server error, never "invalid token".
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;

/**
 * Runs against the real test database.
 */
final class OauthTokensIntegrationTest extends WP_UnitTestCase {

	const NOW      = 1700000000;
	const RESOURCE = 'https://site.example/wp-json/demo/mcp';

	/**
	 * Fresh tables for each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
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
	 * Insert a grant and return its id.
	 *
	 * @param array $overrides Column values to change.
	 * @return int
	 */
	private function grant( array $overrides = array() ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::grants_table(),
			array_merge(
				array(
					'client_id'    => 'https://client.example/meta.json',
					'client_name'  => 'Client',
					'user_id'      => 7,
					'resource'     => self::RESOURCE,
					'scope'        => 'mcp',
					'pending_id'   => wp_generate_password( 20, false ),
					'created_at'   => self::NOW - 100,
					'activated_at' => self::NOW - 90,
				),
				$overrides
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Issue a token for a fresh active grant.
	 *
	 * @param array $grant Grant column overrides.
	 * @return string
	 */
	private function token( array $grant = array() ): string {
		$token = Tokens::issue_access( $this->grant( $grant ), self::RESOURCE, 'mcp', self::NOW );
		$this->assertIsString( $token );

		return $token;
	}

	/**
	 * Run one SQL statement against a fixture table.
	 *
	 * @param string $sql SQL with {grants} and {tokens} placeholders.
	 * @return void
	 */
	private function sql( string $sql ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test fixture change.
		$wpdb->query( str_replace( array( '{grants}', '{tokens}' ), array( Schema::grants_table(), Schema::tokens_table() ), $sql ) );
	}

	/**
	 * Assert the one answer every unusable token gets.
	 *
	 * @param mixed $result Validation result.
	 * @return void
	 */
	private function assertInvalid( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( Tokens::ERROR_INVALID, $result->get_error_code() );
		$this->assertSame( array( 'status' => 401 ), $result->get_error_data() );
	}

	/**
	 * A token has the prefix and 43 base64url characters; the database holds only its hash.
	 *
	 * @return void
	 */
	public function test_an_issued_token_is_stored_only_as_a_hash(): void {
		global $wpdb;

		$token = $this->token();

		$this->assertMatchesRegularExpression( '/^skat_[A-Za-z0-9_-]{43}$/', $token );
		$this->assertNotSame( $token, $this->token(), 'Each token is new.' );

		$tokens = Schema::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its rows.
		$rows = $wpdb->get_results( "SELECT * FROM {$tokens}", ARRAY_A );
		$dump = wp_json_encode( $rows );

		$this->assertStringNotContainsString( substr( $token, 5 ), $dump, 'The raw token is not stored.' );
		$this->assertSame( hash( 'sha256', $token ), $rows[0]['token_hash'] );
		$this->assertSame( (string) ( self::NOW + 3600 ), $rows[0]['expires_at'] );
	}

	/**
	 * A live token returns its grant's user, grant and scope.
	 *
	 * @return void
	 */
	public function test_a_live_token_identifies_its_user(): void {
		$token  = $this->token( array( 'user_id' => 42 ) );
		$result = Tokens::validate( $token, self::RESOURCE, self::NOW );

		$this->assertIsArray( $result );
		$this->assertSame( 42, $result['user_id'] );
		$this->assertSame( 'mcp', $result['scope'] );
		$this->assertSame( 'Client', $result['client_name'] );
		$this->assertGreaterThan( 0, $result['grant_id'] );
	}

	/**
	 * A value that is not shaped like our token is refused before any query runs.
	 *
	 * @return void
	 */
	public function test_a_malformed_value_is_refused_without_a_query(): void {
		// Only queries on the OAuth tables count: translating the error message may read options.
		$queries = 0;
		$count   = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, 'shaped_kit_oauth_' ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$values = array(
			'skrt_' . str_repeat( 'a', 43 ),
			'skat_' . str_repeat( 'a', 42 ),
			'skat_' . str_repeat( 'a', 44 ),
			'skat_' . str_repeat( 'a', 42 ) . '=',
			'skat_' . str_repeat( 'a', 42 ) . "\n",
			'SKAT_' . str_repeat( 'a', 43 ),
			array( 'skat_' . str_repeat( 'a', 43 ) ),
			null,
			'',
		);
		foreach ( $values as $value ) {
			$this->assertInvalid( Tokens::validate( $value, self::RESOURCE, self::NOW ) );
		}

		remove_filter( 'query', $count );
		$this->assertSame( 0, $queries );
	}

	/**
	 * A well-formed token that was never issued gets the same answer as any other bad token.
	 *
	 * @return void
	 */
	public function test_an_unknown_token_is_invalid(): void {
		$this->token();

		$this->assertInvalid( Tokens::validate( 'skat_' . str_repeat( 'A', 43 ), self::RESOURCE, self::NOW ) );
	}

	/**
	 * The token is valid until the second before expires_at and refused at expires_at.
	 *
	 * @return void
	 */
	public function test_expiry_boundary_is_exact(): void {
		$token = $this->token();

		$this->assertIsArray( Tokens::validate( $token, self::RESOURCE, self::NOW + 3599 ) );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW + 3600 ) );
	}

	/**
	 * A revoked token, a revoked grant and a grant that never completed sign-in all refuse the token.
	 *
	 * @return void
	 */
	public function test_revoked_or_unfinished_connections_refuse_the_token(): void {
		$token = $this->token();
		$this->sql( 'UPDATE {tokens} SET revoked_at = ' . self::NOW );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW ) );

		$token = $this->token();
		$this->sql( 'UPDATE {grants} SET revoked_at = ' . self::NOW );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW ), 'One grant update kills its tokens.' );

		$token = $this->token( array( 'activated_at' => null ) );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW ) );
	}

	/**
	 * A refresh token row is never accepted as an access token, even with an access-shaped value.
	 *
	 * @return void
	 */
	public function test_a_refresh_row_is_not_an_access_token(): void {
		$token = $this->token();
		$this->sql( "UPDATE {tokens} SET kind = 'refresh'" );

		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW ) );
	}

	/**
	 * A token for one endpoint fails on another, including near-miss spellings that a case-insensitive
	 * or space-padding SQL comparison would accept.
	 *
	 * @return void
	 */
	public function test_a_token_works_only_on_its_own_endpoint(): void {
		$token = $this->token();

		foreach ( array(
			'https://site.example/wp-json/other/mcp',
			'https://site.example/wp-json/Demo/mcp',
			self::RESOURCE . ' ',
			self::RESOURCE . '/',
			'',
		) as $resource ) {
			$this->assertInvalid( Tokens::validate( $token, $resource, self::NOW ), $resource );
		}
	}

	/**
	 * A database failure while checking is a 500, not "invalid token", so the app does not ask the user to
	 * sign in again.
	 *
	 * @return void
	 */
	public function test_a_database_failure_is_a_server_error(): void {
		global $wpdb;

		$token  = $this->token();
		$tokens = Schema::tokens_table();
		$break  = static function ( $query ) use ( $tokens ) {
			return str_replace( "FROM {$tokens}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$result = Tokens::validate( $token, self::RESOURCE, self::NOW );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( Tokens::ERROR_SERVER, $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
	}

	/**
	 * A failed write while issuing returns an error, never a token that was not stored.
	 *
	 * @return void
	 */
	public function test_a_failed_issue_returns_no_token(): void {
		global $wpdb;

		$this->sql( 'DROP TEMPORARY TABLE {tokens}' );
		$suppress = $wpdb->suppress_errors();
		$result   = Tokens::issue_access( $this->grant(), self::RESOURCE, 'mcp', self::NOW );
		$wpdb->suppress_errors( $suppress );

		$this->assertWPError( $result );
		$this->assertSame( Tokens::ERROR_SERVER, $result->get_error_code() );
	}

	/**
	 * The grant's last_used_at is written on first use and then at most once per interval.
	 *
	 * @return void
	 */
	public function test_last_used_is_written_at_most_every_five_minutes(): void {
		global $wpdb;

		$token  = $this->token();
		$grants = Schema::grants_table();
		$read   = static function () use ( $wpdb, $grants ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its row.
			return $wpdb->get_var( "SELECT last_used_at FROM {$grants}" );
		};

		Tokens::validate( $token, self::RESOURCE, self::NOW );
		$this->assertSame( (string) self::NOW, $read() );

		// Inside the interval no write query is sent at all, not just a write that changes nothing.
		$writes = 0;
		$count  = static function ( $query ) use ( &$writes, $grants ) {
			if ( 0 === strpos( ltrim( $query ), "UPDATE {$grants}" ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		Tokens::validate( $token, self::RESOURCE, self::NOW + 299 );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $writes );
		$this->assertSame( (string) self::NOW, $read() );

		Tokens::validate( $token, self::RESOURCE, self::NOW + 300 );
		$this->assertSame( (string) ( self::NOW + 300 ), $read() );
	}
}
