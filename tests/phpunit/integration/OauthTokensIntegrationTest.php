<?php
/**
 * OAuth tokens: only a hash is stored, and a token is accepted only while it and its grant are live and
 * only for its own endpoint. A broken database is a server error, never "invalid token". The code exchange
 * checks every binding before it uses the code, and every single use (code, refresh token, activation) is
 * atomic. Reuse revokes the grant, except one unanswered refresh retry inside the grace window (D-O9).
 *
 * @package ShapedKit
 */

use ShapedKit\Audit\LogListener;
use ShapedKit\Audit\LogTable;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\ConnectEmail;
use ShapedKit\Oauth\Policy;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;

/**
 * Runs against the real test database.
 */
final class OauthTokensIntegrationTest extends WP_UnitTestCase {

	const NOW      = 1700000000;
	const RESOURCE = 'https://site.example/wp-json/demo/mcp';
	const CLIENT   = 'abc123';
	const OTHER    = 'other-app';
	const REDIRECT = 'https://app.example/cb';
	const VERIFIER = 'verifier-0123456789-0123456789-0123456789-abc';

	/**
	 * Administrator who connects the app (refresh re-checks the user, PRD E326).
	 *
	 * @var int
	 */
	private $user = 0;

	/**
	 * Rollbacks seen by tighten_in_transaction().
	 *
	 * @var int
	 */
	private $rollbacks = 0;

	/**
	 * Fresh tables for each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		LogTable::install();
		LogListener::reset_state();
		$this->user = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Drop the tables (temporary in tests; see OauthSchemaIntegrationTest::tear_down()).
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Policy::OPTION );
		LogTable::drop();
		LogListener::reset_state();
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
	 * Audit rows written after consent, oldest first (each fixture code passes consent, which logs its approval).
	 *
	 * @return array[]
	 */
	private function events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Test reads the audit fixture table.
		return $wpdb->get_results( 'SELECT ability, app_password_name, argument_keys, error_id FROM ' . LogTable::table_name() . " WHERE ability <> 'oauth/connection_approved' ORDER BY id ASC", ARRAY_A );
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

	/**
	 * Products filter: `demo` is switched on.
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
	 * Register a client.
	 *
	 * @param string   $client_id Client id.
	 * @param string[] $uris      Redirect URIs.
	 * @return void
	 */
	private function client( string $client_id, array $uris ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', $client_id ),
				'client_id'      => $client_id,
				'client_name'    => 'App',
				'type'           => Clients::TYPE_DCR,
				'redirect_uris'  => wp_json_encode( $uris ),
				'created_at'     => self::NOW - 1000,
			)
		);
	}

	/**
	 * Run the real authorization (request, Allow) and return the code.
	 *
	 * @param array $changes Authorization request changes; a null value removes the parameter.
	 * @return string
	 */
	private function code( array $changes = array() ): string {
		if ( ! has_filter( 'shaped_kit/products', array( $this, 'products' ) ) ) {
			update_option( 'home', 'https://site.example' );
			add_filter( 'shaped_kit/products', array( $this, 'products' ) );
			$this->client( self::CLIENT, array( self::REDIRECT, 'https://app.example/other' ) );
			$this->client( self::OTHER, array( 'https://other.example/cb' ) );
		}

		$params = array_filter(
			array_merge(
				array(
					'client_id'             => self::CLIENT,
					'redirect_uri'          => self::REDIRECT,
					'response_type'         => 'code',
					'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE fixture.
					'code_challenge_method' => 'S256',
					'state'                 => 's',
					'scope'                 => 'mcp offline_access',
					'resource'              => self::RESOURCE,
				),
				$changes
			),
			static function ( $value ) {
				return null !== $value;
			}
		);

		$pending = Authorization::request( $params, $this->user, self::NOW );
		$this->assertSame( 'consent', $pending['type'] );
		$result = Authorization::decide( $pending['pending_id'], $this->user, true, '', self::NOW );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );

		return $query['code'];
	}

	/**
	 * A valid exchange request for a code, with changes.
	 *
	 * @param string $code    Code.
	 * @param array  $changes Parameter changes; a null value removes the parameter.
	 * @return array
	 */
	private function exchange( string $code, array $changes = array() ): array {
		return array_filter(
			array_merge(
				array(
					'code'          => $code,
					'code_verifier' => self::VERIFIER,
					'client_id'     => self::CLIENT,
					'redirect_uri'  => self::REDIRECT,
					'resource'      => self::RESOURCE,
				),
				$changes
			),
			static function ( $value ) {
				return null !== $value;
			}
		);
	}

	/**
	 * Exchange a fresh code and return the token answer.
	 *
	 * @return array
	 */
	private function pair(): array {
		$answer = Tokens::exchange_code( $this->exchange( $this->code() ), self::NOW );
		$this->assertIsArray( $answer );

		return $answer;
	}

	/**
	 * Assert an OAuth error.
	 *
	 * @param mixed  $result Result.
	 * @param string $error  Expected `error` code.
	 * @param int    $status Expected status.
	 * @param string $label  Message.
	 * @return void
	 */
	private function assertOauthError( $result, string $error, int $status = 400, string $label = '' ): void {
		$this->assertWPError( $result, $label );
		$this->assertSame( $error, $result->get_error_code(), $label );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data(), $label );
	}

	/**
	 * Rows of a table.
	 *
	 * @param string $table Table.
	 * @return array
	 */
	private function rows( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A );
	}

	/**
	 * A token's row.
	 *
	 * @param string $token Raw token.
	 * @return array
	 */
	private function token_row( string $token ): array {
		global $wpdb;

		$table = Schema::tokens_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s", Tokens::hash( $token ) ), ARRAY_A );
	}

	/**
	 * Refresh as a real client does: with its client_id (required since review F7).
	 *
	 * @param mixed $token Refresh token as sent.
	 * @param int   $now   Time.
	 * @param array $extra Other parameters, or ones that replace these.
	 * @return array|WP_Error
	 */
	private function refresh( $token, int $now, array $extra = array() ) {
		return Tokens::refresh(
			array_merge(
				array(
					'refresh_token' => $token,
					'client_id'     => self::CLIENT,
				),
				$extra
			),
			$now
		);
	}

	/**
	 * Lifetimes are constants pinned here (D-O5, D-O9, lesson L-1).
	 *
	 * @return void
	 */
	public function test_lifetimes_are_pinned(): void {
		$this->assertSame( 3600, Tokens::ACCESS_TTL );
		$this->assertSame( 30 * DAY_IN_SECONDS, Tokens::REFRESH_TTL );
		$this->assertSame( 365 * DAY_IN_SECONDS, Tokens::ABSOLUTE_TTL );
		$this->assertSame( 30, Tokens::RETRY_GRACE );
		$this->assertFalse( Tokens::is_well_formed( 'skat_' . str_repeat( 'A', 43 ) . "\n" ), 'PRD E264' );
	}

	/**
	 * The exchange answers a bound pair, stores only hashes, uses the code and activates the grant with its
	 * absolute limit. A refresh token comes even without `offline_access` (D-O14).
	 *
	 * @return void
	 */
	public function test_a_code_exchange_issues_a_bound_pair(): void {
		$code   = $this->code( array( 'scope' => 'mcp' ) );
		$answer = Tokens::exchange_code( $this->exchange( $code ), self::NOW );

		$this->assertSame( array( 'access_token', 'token_type', 'expires_in', 'refresh_token', 'scope' ), array_keys( $answer ) );
		$this->assertTrue( Tokens::is_well_formed( $answer['access_token'] ) );
		$this->assertMatchesRegularExpression( '/^skrt_[A-Za-z0-9_-]{43}$/D', $answer['refresh_token'] );
		$this->assertSame( 'Bearer', $answer['token_type'] );
		$this->assertSame( 3600, $answer['expires_in'] );
		$this->assertSame( 'mcp', $answer['scope'] );

		$grant = $this->rows( Schema::grants_table() )[0];
		$this->assertSame( (string) self::NOW, $grant['activated_at'] );
		$this->assertSame( (string) ( self::NOW + Tokens::ABSOLUTE_TTL ), $grant['absolute_expires_at'] );
		$this->assertSame( (string) self::NOW, $this->rows( Schema::codes_table() )[0]['used_at'] );

		$refresh = $this->token_row( $answer['refresh_token'] );
		$this->assertSame( 'refresh', $refresh['kind'] );
		$this->assertSame( $grant['id'], $refresh['grant_id'] );
		$this->assertNull( $refresh['parent_id'] );
		$this->assertSame( self::RESOURCE, $refresh['resource'] );
		$this->assertSame( (string) ( self::NOW + Tokens::REFRESH_TTL ), $refresh['expires_at'] );

		$stored = wp_json_encode( $this->rows( Schema::tokens_table() ) ) . wp_json_encode( $this->rows( Schema::codes_table() ) );
		$this->assertStringNotContainsString( $answer['access_token'], $stored );
		$this->assertStringNotContainsString( $answer['refresh_token'], $stored );
		$this->assertStringNotContainsString( $code, $stored );

		$this->assertSame( $this->user, Tokens::validate( $answer['access_token'], self::RESOURCE, self::NOW )['user_id'] );
	}

	/**
	 * The new-connection email (D-O11) is queued as one cron event once the first tokens exist, never sent
	 * inside the token request, never for a refresh, and not when issuing the tokens failed (PRD E337).
	 *
	 * @return void
	 */
	public function test_a_first_exchange_queues_one_connect_email(): void {
		global $wpdb;

		wp_unschedule_hook( ConnectEmail::CRON_HOOK );
		$sent = 0;
		$mail = static function () use ( &$sent ) {
			++$sent;
			return true;
		};
		add_filter( 'pre_wp_mail', $mail );

		$code  = $this->code();
		$grant = (int) $this->rows( Schema::grants_table() )[0]['id'];
		$first = Tokens::exchange_code( $this->exchange( $code ), self::NOW );
		$this->assertIsArray( $first );
		$this->assertSame( 0, $sent, 'No mail inside the token request.' );
		$this->assertNotFalse( wp_next_scheduled( ConnectEmail::CRON_HOOK, array( $grant, 'app.example' ) ) );
		$this->assertSame( 1, $this->queued_emails() );

		$this->assertIsArray( $this->refresh( $first['refresh_token'], self::NOW + 1 ) );
		$this->assertSame( 1, $this->queued_emails(), 'A refresh queues nothing.' );

		$tokens = Schema::tokens_table();
		$break  = static function ( $query ) use ( $tokens ) {
			return 0 === strpos( $query, "INSERT INTO `{$tokens}`" ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
		};
		$code   = $this->code();
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$failed   = Tokens::exchange_code( $this->exchange( $code ), self::NOW + 2 );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		remove_filter( 'pre_wp_mail', $mail );

		$this->assertWPError( $failed );
		$this->assertSame( 1, $this->queued_emails(), 'No email for a connection whose tokens were never issued.' );
		wp_unschedule_hook( ConnectEmail::CRON_HOOK );
	}

	/**
	 * Count queued new-connection emails.
	 *
	 * @return int
	 */
	private function queued_emails(): int {
		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ ConnectEmail::CRON_HOOK ] ) ? count( $hooks[ ConnectEmail::CRON_HOOK ] ) : 0;
		}

		return $count;
	}

	/**
	 * Every failed binding answers the same, uses nothing, and leaves the code good for the real client.
	 *
	 * @return void
	 */
	public function test_a_failed_exchange_leaves_the_code_unused(): void {
		$code  = $this->code();
		$cases = array(
			'no code'           => array( array( 'code' => null ), 'invalid_request', 400 ),
			'no verifier'       => array( array( 'code_verifier' => null ), 'invalid_request', 400 ),
			'no client'         => array( array( 'client_id' => null ), 'invalid_request', 400 ),
			'array code'        => array( array( 'code' => array( $code ) ), 'invalid_request', 400 ),
			'array resource'    => array( array( 'resource' => array( self::RESOURCE ) ), 'invalid_request', 400 ),
			'unknown client'    => array( array( 'client_id' => 'nobody' ), 'invalid_client', 401 ),
			'other client'      => array( array( 'client_id' => self::OTHER ), 'invalid_grant', 400 ),
			'newline in code'   => array( array( 'code' => $code . "\n" ), 'invalid_request', 400 ),
			'malformed code'    => array( array( 'code' => substr( $code, 1 ) ), 'invalid_grant', 400 ),
			'unknown code'      => array( array( 'code' => str_repeat( 'A', 43 ) ), 'invalid_grant', 400 ),
			'wrong verifier'    => array( array( 'code_verifier' => str_repeat( 'v', 43 ) ), 'invalid_grant', 400 ),
			'short verifier'    => array( array( 'code_verifier' => 'short' ), 'invalid_grant', 400 ),
			'other redirect'    => array( array( 'redirect_uri' => 'https://app.example/other' ), 'invalid_grant', 400 ),
			'redirect left out' => array( array( 'redirect_uri' => null ), 'invalid_grant', 400 ),
			'other resource'    => array( array( 'resource' => 'https://site.example/wp-json/two/mcp' ), 'invalid_target', 400 ),
		);

		foreach ( $cases as $label => $case ) {
			$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code, $case[0] ), self::NOW ), $case[1], $case[2], $label );
		}

		$this->assertNull( $this->rows( Schema::codes_table() )[0]['used_at'] );
		$this->assertSame( array(), $this->rows( Schema::tokens_table() ) );
		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code, array( 'resource' => null ) ), self::NOW ) );
	}

	/**
	 * Tightening trust after consent prevents an unexchanged code from activating a grant.
	 *
	 * @return void
	 */
	public function test_code_exchange_rechecks_the_current_trust_policy(): void {
		$code = $this->code();
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://trusted.example' ),
			)
		);

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code ), self::NOW ), 'invalid_grant' );
		$this->assertNull( $this->rows( Schema::codes_table() )[0]['used_at'] );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['activated_at'] );
	}

	/**
	 * The code's two-minute life ends exactly at its expiry.
	 *
	 * @return void
	 */
	public function test_an_expired_code_is_refused(): void {
		$code = $this->code();

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code ), self::NOW + 120 ), 'invalid_grant' );
		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code ), self::NOW + 119 ) );
	}

	/**
	 * `redirect_uri` may be left out only when the authorization request left it out, which a client may do
	 * only with a single registered URI (RFC 6749 §4.1.3).
	 *
	 * @return void
	 */
	public function test_redirect_uri_may_be_left_out_only_for_a_single_registered_uri(): void {
		$this->code();
		$code = $this->code(
			array(
				'client_id'    => self::OTHER,
				'redirect_uri' => null,
			)
		);

		$answer = Tokens::exchange_code(
			$this->exchange(
				$code,
				array(
					'client_id'    => self::OTHER,
					'redirect_uri' => null,
				)
			),
			self::NOW
		);

		$this->assertIsArray( $answer );
	}

	/**
	 * A code exchanged twice revokes its grant and everything issued from it (RFC 6749 §10.5).
	 *
	 * @return void
	 */
	public function test_a_reused_code_revokes_the_grant(): void {
		global $wpdb;

		$code   = $this->code();
		$answer = Tokens::exchange_code( $this->exchange( $code ), self::NOW );

		// The second attempt need not pass the other checks: anyone holding a used code is a warning.
		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code, array( 'code_verifier' => str_repeat( 'w', 43 ) ) ), self::NOW + 5 ), 'invalid_grant' );
		$this->assertSame( (string) ( self::NOW + 5 ), $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertWPError( Tokens::validate( $answer['access_token'], self::RESOURCE, self::NOW + 6 ) );
		$this->assertOauthError( $this->refresh( $answer['refresh_token'], self::NOW + 6 ), 'invalid_grant' );
		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the reuse event.
		$event = $wpdb->get_row( "SELECT ability, app_password_name, argument_keys, error_id FROM {$table} ORDER BY id DESC LIMIT 1", ARRAY_A );
		$this->assertSame( 'oauth/code_reused', $event['ability'] );
		$this->assertSame( 'OAuth: App', $event['app_password_name'] );
		$this->assertSame( '["grant_id"]', $event['argument_keys'] );
		$this->assertSame( 'invalid_grant', $event['error_id'] );
	}

	/**
	 * Two exchanges of one code in parallel: the one that loses the atomic use counts as a second use.
	 *
	 * @return void
	 */
	public function test_a_parallel_exchange_loses_and_revokes(): void {
		global $wpdb;

		$code  = $this->code();
		$codes = Schema::codes_table();
		$race  = static function ( $query ) use ( $wpdb, $codes, &$race ) {
			if ( 0 === strpos( $query, "UPDATE {$codes} SET used_at" ) ) {
				remove_filter( 'query', $race );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The other request wins.
				$wpdb->query( "UPDATE {$codes} SET used_at = 1" );
			}
			return $query;
		};
		add_filter( 'query', $race );

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code ), self::NOW ), 'invalid_grant' );
		$this->assertNotNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertSame( array(), $this->rows( Schema::tokens_table() ) );
	}

	/**
	 * A second live code for an already active grant (two racing Allows) is refused without hurting the
	 * connection the first code made (PRD E272).
	 *
	 * @return void
	 */
	public function test_a_second_code_for_an_active_grant_is_refused(): void {
		global $wpdb;

		$first = $this->code();
		$row   = $this->rows( Schema::codes_table() )[0];
		$twin  = str_repeat( 'T', 43 );
		unset( $row['id'] );
		$row['code_hash'] = hash( 'sha256', $twin );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture: the code a racing Allow left.
		$wpdb->insert( Schema::codes_table(), $row );

		$answer = Tokens::exchange_code( $this->exchange( $first ), self::NOW );

		// A second later, so a repeated activation would change the row (MySQL counts only changed rows).
		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $twin ), self::NOW + 1 ), 'invalid_grant' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertIsArray( Tokens::validate( $answer['access_token'], self::RESOURCE, self::NOW ) );
		$this->assertCount( 2, $this->rows( Schema::tokens_table() ) );
	}

	/**
	 * A refresh rotates the pair under the same grant (lesson L-3); the new pair works and the old refresh
	 * token is marked used. `client_id` may be left out; when sent it must match.
	 *
	 * @return void
	 */
	public function test_a_refresh_rotates_under_the_same_grant(): void {
		$first = $this->pair();

		$this->assertOauthError( $this->refresh( $first['refresh_token'], self::NOW + 100, array( 'client_id' => self::OTHER ) ), 'invalid_grant' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertOauthError( $this->refresh( $first['refresh_token'], self::NOW + 100, array( 'resource' => 'https://site.example/wp-json/two/mcp' ) ), 'invalid_target' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		$second = $this->refresh( $first['refresh_token'], self::NOW + 100 );

		$this->assertIsArray( $second );
		$this->assertSame( 'mcp offline_access', $second['scope'] );
		$this->assertNotSame( $first['refresh_token'], $second['refresh_token'] );
		$this->assertSame( (string) ( self::NOW + 100 ), $this->token_row( $first['refresh_token'] )['used_at'] );

		$new = $this->token_row( $second['refresh_token'] );
		$this->assertSame( $this->token_row( $first['refresh_token'] )['id'], $new['parent_id'] );
		$this->assertSame( (string) ( self::NOW + 100 + Tokens::REFRESH_TTL ), $new['expires_at'] );
		$this->assertCount( 1, $this->rows( Schema::grants_table() ) );
		$this->assertIsArray( Tokens::validate( $second['access_token'], self::RESOURCE, self::NOW + 101 ) );

		$third = Tokens::refresh(
			array(
				'refresh_token' => $second['refresh_token'],
				'client_id'     => self::CLIENT,
				'resource'      => self::RESOURCE,
			),
			self::NOW + 200
		);
		$this->assertIsArray( $third );
	}

	/**
	 * A refresh must name its client: missing, empty or malformed `client_id` is a bad request that uses
	 * nothing up, and another client's id is `invalid_grant` (review F7, RFC 6749 §10.4).
	 *
	 * @return void
	 */
	public function test_refresh_requires_its_own_client_id(): void {
		$pair = $this->pair();

		$this->assertOauthError( Tokens::refresh( array( 'refresh_token' => $pair['refresh_token'] ), self::NOW + 1 ), 'invalid_request', 400, 'Missing' );
		foreach ( array( '', null, array( self::CLIENT ), self::CLIENT . "\n" ) as $bad ) {
			$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1, array( 'client_id' => $bad ) ), 'invalid_request', 400, wp_json_encode( $bad ) );
		}

		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'], 'Nothing was used up.' );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1, array( 'client_id' => self::OTHER ) ), 'invalid_grant' );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'] );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );

		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 2 ) );
	}

	/**
	 * Malformed and dead refresh tokens get `invalid_grant`; a missing one or an array is a bad request.
	 *
	 * @return void
	 */
	public function test_unusable_refresh_tokens(): void {
		$pair = $this->pair();

		$this->assertOauthError( Tokens::refresh( array(), self::NOW ), 'invalid_request' );
		$this->assertOauthError( $this->refresh( array( $pair['refresh_token'] ), self::NOW ), 'invalid_request' );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'] . "\n", self::NOW ), 'invalid_request' );
		$this->assertOauthError( $this->refresh( substr( $pair['refresh_token'], 0, -1 ), self::NOW ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( 'skrt_' . str_repeat( 'A', 43 ), self::NOW ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( $pair['access_token'], self::NOW ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + Tokens::REFRESH_TTL ), 'invalid_grant', 400, 'Idle limit' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + Tokens::REFRESH_TTL - 1 ) );
	}

	/**
	 * No refresh token outlives the grant's absolute limit, and none works past it (D-O5).
	 *
	 * @return void
	 */
	public function test_the_absolute_limit(): void {
		$pair     = $this->pair();
		$absolute = self::NOW + 1000;
		$this->sql( "UPDATE {grants} SET absolute_expires_at = {$absolute}" );

		$next = $this->refresh( $pair['refresh_token'], self::NOW + 10 );
		$this->assertSame( (string) $absolute, $this->token_row( $next['refresh_token'] )['expires_at'] );

		$this->assertOauthError( $this->refresh( $next['refresh_token'], $absolute ), 'invalid_grant' );
		$this->assertIsArray( $this->refresh( $next['refresh_token'], $absolute - 1 ) );
	}

	/**
	 * An access token gets the normal lifetime while the grant has more than that left, and ends with the
	 * grant otherwise, on a refresh and on its retry alike; `expires_in` says so (review F2, D-O5).
	 *
	 * @return void
	 */
	public function test_an_access_token_never_outlives_its_grant(): void {
		$pair     = $this->pair();
		$absolute = self::NOW + 10 + Tokens::ACCESS_TTL;
		$this->sql( "UPDATE {grants} SET absolute_expires_at = {$absolute}" );

		$full = $this->refresh( $pair['refresh_token'], self::NOW + 10 );
		$this->assertSame( Tokens::ACCESS_TTL, $full['expires_in'], 'Exactly one access lifetime left: not capped.' );
		$this->assertSame( (string) $absolute, $this->token_row( $full['access_token'] )['expires_at'] );

		$capped = $this->refresh( $full['refresh_token'], self::NOW + 11 );
		$this->assertSame( Tokens::ACCESS_TTL - 1, $capped['expires_in'] );
		$this->assertSame( (string) $absolute, $this->token_row( $capped['access_token'] )['expires_at'] );

		$retry = $this->refresh( $full['refresh_token'], self::NOW + 12 );
		$this->assertSame( Tokens::ACCESS_TTL - 2, $retry['expires_in'], 'The D-O9 retry is capped too.' );
		$this->assertSame( (string) $absolute, $this->token_row( $retry['access_token'] )['expires_at'] );
	}

	/**
	 * A token whose own expiry is still ahead is refused once its grant passed the absolute limit. A grant
	 * with no limit recorded keeps the connections list's reading: no limit (review F2).
	 *
	 * @return void
	 */
	public function test_validation_refuses_a_grant_past_its_absolute_limit(): void {
		$token = $this->token( array( 'absolute_expires_at' => self::NOW + 100 ) );

		$this->assertIsArray( Tokens::validate( $token, self::RESOURCE, self::NOW + 99 ) );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW + 100 ) );
		$this->assertSame( (string) ( self::NOW + Tokens::ACCESS_TTL ), $this->token_row( $token )['expires_at'], 'The token itself had not expired.' );

		$this->assertIsArray( Tokens::validate( $this->token( array( 'absolute_expires_at' => null ) ), self::RESOURCE, self::NOW + 100 ) );
	}

	/**
	 * Set a restrictive trust policy.
	 *
	 * @param string[] $origins   Allowed redirect origins.
	 * @param string[] $cimd_urls Allowed metadata URLs.
	 * @return void
	 */
	private function only( array $origins, array $cimd_urls = array() ): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => $origins,
				'cimd_urls' => $cimd_urls,
			)
		);
	}

	/**
	 * Every use of a connection re-checks the trust policy in force (review R2-01): a tighter policy refuses
	 * the access and the refresh token without using either, and revokes the grant once, with one
	 * `disconnected` row, so loosening the policy later does not bring the connection back.
	 *
	 * @return void
	 */
	public function test_validation_and_refresh_follow_the_current_trust_policy(): void {
		global $wpdb;

		$tightened  = function (): int {
			return count(
				array_filter(
					$this->events(),
					static function ( $event ) {
						return 'policy_tightened' === $event['error_id'];
					}
				)
			);
		};
		$revoked_at = function ( int $grant ) {
			foreach ( $this->rows( Schema::grants_table() ) as $row ) {
				if ( $grant === (int) $row['id'] ) {
					return $row['revoked_at'];
				}
			}
			return 'missing';
		};

		foreach ( array( 'validate', 'refresh' ) as $path ) {
			$pair  = $this->pair();
			$grant = (int) $this->token_row( $pair['access_token'] )['grant_id'];
			$this->only( array( 'https://trusted.example' ) );
			$logged = $tightened();

			if ( 'validate' === $path ) {
				$this->assertInvalid( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 1 ) );
			} else {
				$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'Refresh under a tighter policy' );
			}

			$this->assertNull( $this->token_row( $pair['access_token'] )['used_at'], "{$path}: access token not marked used" );
			$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'], "{$path}: refresh token not used up" );
			$this->assertSame( (string) ( self::NOW + 1 ), (string) $revoked_at( $grant ), "{$path}: grant revoked" );
			$this->assertSame( $logged + 1, $tightened(), "{$path}: one disconnected row" );

			// A repeat writes no second row (PRD E333).
			$this->assertInvalid( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 2 ) );
			$this->assertSame( $logged + 1, $tightened(), "{$path}: no second row" );

			$this->only( array( 'https://app.example' ) );
			$this->assertInvalid( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 3 ) );
			$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 3 ), 'invalid_grant', 400, "{$path}: loosening does not revive" );
			update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ANY ) );
		}

		// A parallel request revoked it first: still refused, and only that request wrote the row.
		$pair   = $this->pair();
		$grants = Schema::grants_table();
		$this->only( array( 'https://trusted.example' ) );
		$logged = $tightened();
		$first  = function ( $query ) use ( $grants, &$first, $wpdb ) {
			if ( 0 === strpos( $query, "UPDATE {$grants} SET revoked_at" ) ) {
				remove_filter( 'query', $first );
				$wpdb->query( "UPDATE {$grants} SET revoked_at = 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test simulates the other request.
			}
			return $query;
		};
		add_filter( 'query', $first );
		$this->assertInvalid( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 1 ) );
		remove_filter( 'query', $first );
		$this->assertSame( $logged, $tightened(), 'The losing request logs nothing' );
		update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ANY ) );

		// A failed revoke is a server error, never a plain refusal that leaves the grant live.
		$pair = $this->pair();
		$this->only( array( 'https://trusted.example' ) );
		$break = static function ( $query ) use ( $grants ) {
			return str_replace( "UPDATE {$grants} SET revoked_at", 'UPDATE shaped_kit_missing_table SET revoked_at', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 1 );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Failed revoke' );
	}

	/**
	 * The race the policy scan cannot see (review R2-01): a change that lands after the exchange's locked
	 * policy read activates the grant anyway. Across processes the shared lock makes such a save wait for the
	 * commit (review 3, finding C); in one process nothing waits, so this is the fallback: the tokens are
	 * still refused on first use.
	 *
	 * @return void
	 */
	public function test_a_grant_activated_after_a_policy_change_cannot_be_used(): void {
		$code   = $this->code();
		$grants = Schema::grants_table();
		$change = function ( $query ) use ( $grants, &$change ) {
			if ( 0 === strpos( $query, "UPDATE {$grants} SET activated_at" ) ) {
				remove_filter( 'query', $change );
				$this->only( array( 'https://trusted.example' ) );
			}

			return $query;
		};
		add_filter( 'query', $change );

		$pair = Tokens::exchange_code( $this->exchange( $code ), self::NOW );

		remove_filter( 'query', $change );
		$this->assertIsArray( $pair, 'The exchange checked the policy before the change' );
		$this->assertSame( Policy::MODE_ONLY, Policy::current()['mode'], 'The change happened mid-exchange' );
		$this->assertInvalid( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 1 ) );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant' );
	}

	/**
	 * Save a policy as another request would: straight to the options table. This request's option cache
	 * still holds the old value, as it would in a real race.
	 *
	 * @param array $policy Policy value.
	 * @return void
	 */
	private function save_elsewhere( array $policy ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test simulates another request's save.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'on') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", Policy::OPTION, maybe_serialize( $policy ) ) );
	}

	/**
	 * Save a tighter policy elsewhere once the token transaction has started, after every check before it,
	 * and count the rollbacks that follow in $this->rollbacks.
	 *
	 * @return callable The `query` filter, already added; the caller removes it.
	 */
	private function tighten_in_transaction(): callable {
		$this->rollbacks = 0;
		$save            = function ( $query ) use ( &$save ) {
			$this->rollbacks += 'ROLLBACK TO SAVEPOINT shaped_kit_oauth' === $query ? 1 : 0;

			if ( 0 === strpos( $query, 'SAVEPOINT shaped_kit_oauth' ) && 0 === $this->rollbacks ) {
				$this->save_elsewhere(
					array(
						'mode'    => Policy::MODE_ONLY,
						'origins' => array( 'https://trusted.example' ),
					)
				);
			}

			return $query;
		};
		add_filter( 'query', $save );

		return $save;
	}

	/**
	 * A policy saved by another request after the checks before the transaction is caught inside it, from the
	 * database, not from this request's stale option cache (review 3, finding C). An exchange leaves the code
	 * unused and the grant inactive; a refresh and a retry leave the token unused and revoke the grant.
	 *
	 * @return void
	 */
	public function test_a_policy_saved_during_issuance_is_seen_inside_the_transaction(): void {
		$code = $this->code();
		$save = $this->tighten_in_transaction();

		$result = Tokens::exchange_code( $this->exchange( $code ), self::NOW );

		remove_filter( 'query', $save );
		$this->assertSame( Policy::MODE_ANY, Policy::current()['mode'], 'Precondition: the cache still reads the open policy.' );
		$this->assertOauthError( $result, 'invalid_grant', 400, 'Exchange' );
		$this->assertNull( $this->rows( Schema::codes_table() )[0]['used_at'], 'The code is left unused.' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['activated_at'], 'The grant stays inactive.' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'], 'An exchange revokes nothing.' );
		$this->assertSame( array(), $this->rows( Schema::tokens_table() ) );
		$this->assertSame( 1, $this->rollbacks, 'Exchange: the transaction is closed.' );

		foreach ( array( 'refresh', 'retry' ) as $path ) {
			$this->sql( 'DELETE FROM {grants}' );
			$this->sql( 'DELETE FROM {tokens}' );
			$this->save_elsewhere( array( 'mode' => Policy::MODE_ANY ) );
			$pair    = $this->pair();
			$grant   = (int) $this->token_row( $pair['refresh_token'] )['grant_id'];
			$present = $pair['refresh_token'];
			$at      = self::NOW + 10;

			if ( 'retry' === $path ) {
				$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 5 ), 'The answer that was lost' );
			}

			$save   = $this->tighten_in_transaction();
			$result = $this->refresh( $present, $at );
			remove_filter( 'query', $save );

			$this->assertOauthError( $result, 'invalid_grant', 400, $path );
			$this->assertSame( 1, $this->rollbacks, "{$path}: the transaction is closed before the revoke" );
			$this->assertSame( (string) $at, (string) $this->rows( Schema::grants_table() )[0]['revoked_at'], "{$path}: grant revoked" );
			$this->assertCount( 'retry' === $path ? 4 : 2, $this->rows( Schema::tokens_table() ), "{$path}: no pair issued" );
			if ( 'refresh' === $path ) {
				$this->assertNull( $this->token_row( $present )['used_at'], 'refresh: the token is left unused' );
			}
			$this->assertSame( $grant, (int) $this->token_row( $present )['grant_id'] );
		}
	}

	/**
	 * The policy is read with a shared lock, inside the transaction and before its first write, so a
	 * concurrent save waits for the commit. One process cannot show the wait (a live probe does); this pins
	 * the statement and its place.
	 *
	 * @return void
	 */
	public function test_the_policy_is_read_with_a_shared_lock_before_any_write(): void {
		global $wpdb;

		$code   = $this->code();
		$events = array();
		$log    = static function ( $query ) use ( &$events, $wpdb ) {
			if ( 0 === strpos( $query, 'SAVEPOINT shaped_kit_oauth' ) ) {
				$events[] = 'begin';
			} elseif ( false !== strpos( $query, "FROM {$wpdb->options}" ) && false !== strpos( $query, Policy::OPTION ) ) {
				$events[] = 1 === preg_match( '/\sLOCK IN SHARE MODE$/', $query ) ? 'locked read' : 'plain read';
			} elseif ( 0 === strpos( $query, 'UPDATE ' ) || 0 === strpos( $query, 'INSERT ' ) ) {
				$events[] = 'write';
			}

			return $query;
		};
		add_filter( 'query', $log );

		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code ), self::NOW ) );

		remove_filter( 'query', $log );
		$this->assertSame( array( 'begin', 'locked read', 'write' ), array_slice( $events, 0, 3 ) );
	}

	/**
	 * A failed locked read is a server error, and the code or refresh token stays usable.
	 *
	 * @return void
	 */
	public function test_a_failed_policy_read_issues_nothing(): void {
		global $wpdb;

		$pair  = $this->pair();
		$code  = $this->code();
		$break = static function ( $query ) {
			return false !== strpos( $query, 'LOCK IN SHARE MODE' ) ? str_replace( 'SELECT option_value', 'SELECT no_such_column', $query ) : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$exchanged = Tokens::exchange_code( $this->exchange( $code ), self::NOW );
		$refreshed = $this->refresh( $pair['refresh_token'], self::NOW + 1 );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertOauthError( $exchanged, Tokens::ERROR_SERVER, 500, 'Exchange' );
		$this->assertOauthError( $refreshed, Tokens::ERROR_SERVER, 500, 'Refresh' );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'] );
		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code ), self::NOW ), 'The code is still good.' );
		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 2 ), 'The refresh token is still good.' );

		// The registration read inside the transaction fails, after the one before it passed.
		$this->save_elsewhere(
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://app.example' ),
			)
		);
		$this->only( array( 'https://app.example' ) );
		$next    = $this->refresh( $pair['refresh_token'], self::NOW + 2 );
		$clients = Schema::clients_table();
		$started = false;
		$late    = static function ( $query ) use ( $clients, &$started ) {
			$started = $started || 0 === strpos( $query, 'SAVEPOINT shaped_kit_oauth' );
			return $started ? str_replace( "FROM {$clients}", 'FROM shaped_kit_missing_table', $query ) : $query;
		};
		add_filter( 'query', $late );
		$suppress = $wpdb->suppress_errors();

		$failed = $this->refresh( $next['refresh_token'], self::NOW + 3 );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $late );
		$this->assertTrue( $started, 'Precondition: the transaction started.' );
		$this->assertOauthError( $failed, Tokens::ERROR_SERVER, 500, 'Registration read inside the transaction' );
		$this->assertNull( $this->token_row( $next['refresh_token'] )['used_at'] );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'], 'A database error revokes nothing.' );
	}

	/**
	 * No pair is issued unless the tables are InnoDB at that moment: a rollback on another engine keeps its
	 * writes (review 3, finding B). The engine is read live, so a stale '1' stored by schema 1.2.0 does not
	 * help (second reading). The code and the refresh token stay unused. The engine is faked through the
	 * `query` filter: a real ALTER would commit the test's open transaction.
	 *
	 * @return void
	 */
	public function test_no_pair_without_transactional_storage(): void {
		$pair = $this->pair();
		$code = $this->code();
		update_option( Schema::OPTION_TRANSACTIONAL, '1' );
		$tokens = Schema::tokens_table();
		$myisam = static function ( $query ) use ( $tokens ) {
			return "SHOW CREATE TABLE {$tokens}" === $query ? "SELECT '{$tokens}', 'CREATE TABLE `{$tokens}` (\n  `id` int\n) ENGINE=MyISAM'" : $query;
		};
		$count  = count( $this->rows( $tokens ) );
		add_filter( 'query', $myisam );

		$exchanged = Tokens::exchange_code( $this->exchange( $code ), self::NOW );
		$refreshed = $this->refresh( $pair['refresh_token'], self::NOW + 1 );

		remove_filter( 'query', $myisam );
		$this->assertOauthError( $exchanged, Tokens::ERROR_SERVER, 500, 'Exchange' );
		$this->assertOauthError( $refreshed, Tokens::ERROR_SERVER, 500, 'Refresh' );
		$this->assertSame( $count, count( $this->rows( $tokens ) ) );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'] );
		$this->assertNull( $this->rows( Schema::codes_table() )[1]['used_at'] );

		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code ), self::NOW ), 'Usable once the table is InnoDB again.' );
	}

	/**
	 * The registration is read raw, as the policy scan reads it: a listed metadata-URL client passes while
	 * its metadata cache has expired, and a client with no registration row fails a restrictive policy.
	 *
	 * @return void
	 */
	public function test_the_policy_check_reads_the_raw_registration(): void {
		global $wpdb;

		$client = 'https://client.example/meta.json';
		$token  = $this->token( array( 'client_id' => $client ) );

		$this->only( array( 'https://client.example' ), array( $client ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash'      => hash( 'sha256', $client ),
				'client_id'           => $client,
				'client_name'         => 'Metadata app',
				'type'                => Clients::TYPE_CIMD,
				'redirect_uris'       => wp_json_encode( array( 'http://127.0.0.1/cb' ) ),
				'metadata_expires_at' => self::NOW - 1,
				'created_at'          => self::NOW - 1000,
			)
		);
		$this->assertIsArray( Tokens::validate( $token, self::RESOURCE, self::NOW ), 'Listed URL, expired cache' );

		$this->only( array( 'https://client.example' ) );
		$this->assertInvalid( Tokens::validate( $token, self::RESOURCE, self::NOW ) );

		$unregistered = $this->token( array( 'client_id' => 'https://other.example/meta.json' ) );
		$this->only( array( 'https://other.example' ), array( 'https://other.example/meta.json' ) );
		$this->assertInvalid( Tokens::validate( $unregistered, self::RESOURCE, self::NOW ), 'No registration row' );
	}

	/**
	 * Under the open default the check reads nothing more; under a restrictive policy a failed registration
	 * read is a server error, never "invalid", and the refresh token is not used up.
	 *
	 * @return void
	 */
	public function test_the_policy_check_costs_nothing_when_open_and_fails_closed_on_a_database_error(): void {
		global $wpdb;

		$pair    = $this->pair();
		$clients = Schema::clients_table();
		$reads   = 0;
		$count   = static function ( $query ) use ( $clients, &$reads ) {
			$reads += false !== strpos( $query, "FROM {$clients}" ) ? 1 : 0;

			return $query;
		};
		add_filter( 'query', $count );
		$this->assertIsArray( Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 1 ) );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $reads, 'No registration read under the open policy' );

		$this->only( array( 'https://app.example' ) );
		$break = static function ( $query ) use ( $clients ) {
			return str_replace( "FROM {$clients}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$validated = Tokens::validate( $pair['access_token'], self::RESOURCE, self::NOW + 2 );
		$refreshed = $this->refresh( $pair['refresh_token'], self::NOW + 2 );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertOauthError( $validated, Tokens::ERROR_SERVER, 500, 'Validate' );
		$this->assertOauthError( $refreshed, Tokens::ERROR_SERVER, 500, 'Refresh' );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'] );
	}

	/**
	 * Reuse of a rotated refresh token revokes the grant when its answer was used, or after the window.
	 *
	 * @return void
	 */
	public function test_refresh_reuse_revokes_the_grant(): void {
		foreach ( array( 'answer used', 'after window', 'child refreshed' ) as $case ) {
			$this->sql( 'DELETE FROM {grants}' );
			$this->sql( 'DELETE FROM {tokens}' );
			$first = $this->pair();
			$next  = $this->refresh( $first['refresh_token'], self::NOW + 10 );
			$at    = self::NOW + 20;

			if ( 'answer used' === $case ) {
				Tokens::validate( $next['access_token'], self::RESOURCE, self::NOW + 15 );
			} elseif ( 'after window' === $case ) {
				$at = self::NOW + 10 + Tokens::RETRY_GRACE + 1;
			} else {
				$this->refresh( $next['refresh_token'], self::NOW + 15 );
			}

			$this->assertOauthError( $this->refresh( $first['refresh_token'], $at ), 'invalid_grant', 400, $case );
			$this->assertSame( (string) $at, $this->rows( Schema::grants_table() )[0]['revoked_at'], $case );
			$this->assertWPError( Tokens::validate( $next['access_token'], self::RESOURCE, $at ), $case );
		}
	}

	/**
	 * A retry of a refresh whose answer never arrived, inside the window: the unused pair is revoked and a
	 * new one issued, once. A second retry revokes the grant (D-O9).
	 *
	 * @return void
	 */
	public function test_one_retry_inside_the_grace_window(): void {
		$first = $this->pair();
		$lost  = $this->refresh( $first['refresh_token'], self::NOW + 10 );

		$retry = $this->refresh( $first['refresh_token'], self::NOW + 10 + Tokens::RETRY_GRACE );

		$this->assertIsArray( $retry );
		$this->assertNotNull( $this->token_row( $lost['access_token'] )['revoked_at'] );
		$this->assertNotNull( $this->token_row( $lost['refresh_token'] )['revoked_at'] );
		$this->assertSame( $this->token_row( $first['refresh_token'] )['id'], $this->token_row( $retry['refresh_token'] )['parent_id'] );
		$this->assertIsArray( Tokens::validate( $retry['access_token'], self::RESOURCE, self::NOW + 41 ) );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertOauthError( $this->refresh( $lost['refresh_token'], self::NOW + 41 ), 'invalid_grant', 400, 'The revoked pair is dead' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );

		$this->assertOauthError( $this->refresh( $first['refresh_token'], self::NOW + 10 + Tokens::RETRY_GRACE ), 'invalid_grant', 400, 'Second retry, still inside the window' );
		$this->assertNotNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertWPError( Tokens::validate( $retry['access_token'], self::RESOURCE, self::NOW + 50 ) );
	}

	/**
	 * Two refreshes with the same token in parallel: the loser of the atomic use counts as reuse.
	 *
	 * @return void
	 */
	public function test_a_parallel_refresh_loses_and_revokes(): void {
		global $wpdb;

		$pair   = $this->pair();
		$tokens = Schema::tokens_table();
		$race   = static function ( $query ) use ( $wpdb, $tokens, &$race ) {
			if ( 0 === strpos( $query, "UPDATE {$tokens} SET used_at" ) ) {
				remove_filter( 'query', $race );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The other request wins.
				$wpdb->query( "UPDATE {$tokens} SET used_at = 1 WHERE kind = 'refresh'" );
			}
			return $query;
		};
		add_filter( 'query', $race );

		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 10 ), 'invalid_grant' );
		$this->assertNotNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
	}

	/**
	 * Revocation (RFC 7009): a refresh token takes its grant; an access token goes alone; another client's
	 * token, an unknown or a malformed value changes nothing and is not an error.
	 *
	 * @return void
	 */
	public function test_revocation(): void {
		$one = $this->pair();
		$two = $this->pair();

		foreach ( array( array(), array( 'token' => array( 'x' ) ), array( 'token' => 'nope' ), array( 'token' => 'skrt_' . str_repeat( 'A', 43 ) ) ) as $params ) {
			$this->assertTrue( Tokens::revoke( array_merge( $params, array( 'client_id' => self::CLIENT ) ), self::NOW ) );
		}

		// RFC 7009 §5: a public client's request carries its client_id (review F7). Refused before any lookup,
		// so the token stays live.
		foreach ( array( array(), array( 'client_id' => '' ), array( 'client_id' => array( self::CLIENT ) ) ) as $missing ) {
			$this->assertOauthError( Tokens::revoke( array_merge( array( 'token' => $one['refresh_token'] ), $missing ), self::NOW ), 'invalid_request', 400, wp_json_encode( $missing ) );
		}
		$this->assertSame( array( null, null ), array_column( $this->rows( Schema::grants_table() ), 'revoked_at' ), 'Nothing revoked without a client_id' );

		$this->assertTrue( Tokens::revoke( array( 'token' => $one['refresh_token'], 'client_id' => self::OTHER ), self::NOW ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertTrue( Tokens::revoke( array( 'token' => $one['access_token'], 'client_id' => self::OTHER ), self::NOW ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertIsArray( Tokens::validate( $one['access_token'], self::RESOURCE, self::NOW ) );
		$this->assertSame( array( null, null ), array_column( $this->rows( Schema::grants_table() ), 'revoked_at' ) );

		$this->assertTrue( Tokens::revoke( array( 'token' => $one['access_token'], 'client_id' => self::CLIENT ), self::NOW ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertWPError( Tokens::validate( $one['access_token'], self::RESOURCE, self::NOW ) );
		$this->assertIsArray( $this->refresh( $one['refresh_token'], self::NOW + 1 ), 'An access token goes alone' );

		$this->assertTrue( Tokens::revoke( array( 'token' => $two['refresh_token'], 'client_id' => self::CLIENT ), self::NOW + 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertSame( (string) ( self::NOW + 2 ), $this->rows( Schema::grants_table() )[1]['revoked_at'] );
		$this->assertWPError( Tokens::validate( $two['access_token'], self::RESOURCE, self::NOW + 2 ) );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
	}

	/**
	 * A database failure is a server error, never a token answer or `invalid_grant`; for revocation it is
	 * 503 so the client tries again.
	 *
	 * @return void
	 */
	public function test_database_failures(): void {
		global $wpdb;

		$pair = $this->pair();

		$cases = array(
			'code lookup'  => array( 'FROM ' . Schema::codes_table(), 'exchange', 500 ),
			'code use'     => array( 'UPDATE ' . Schema::codes_table(), 'exchange', 500 ),
			'activation'   => array( 'UPDATE ' . Schema::grants_table() . ' SET activated_at', 'exchange', 500 ),
			'token insert' => array( 'INSERT INTO `' . Schema::tokens_table(), 'exchange', 500 ),
			'refresh read' => array( 'FROM ' . Schema::tokens_table() . ' t', 'refresh', 500 ),
			'refresh use'  => array( 'UPDATE ' . Schema::tokens_table() . ' SET used_at', 'refresh', 500 ),
			'revoke read'  => array( 'FROM ' . Schema::tokens_table() . ' t', 'revoke', 503 ),
		);

		foreach ( $cases as $label => $case ) {
			$needle = $case[0];
			$break  = static function ( $query ) use ( $needle ) {
				return false !== strpos( $query, $needle ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
			};
			// A fresh code each time: a failure after the code was used leaves it used (PRD E280).
			$code = 'exchange' === $case[1] ? $this->code() : '';
			add_filter( 'query', $break );
			$suppress = $wpdb->suppress_errors();

			if ( 'exchange' === $case[1] ) {
				$result = Tokens::exchange_code( $this->exchange( $code ), self::NOW );
			} elseif ( 'refresh' === $case[1] ) {
				$result = $this->refresh( $pair['refresh_token'], self::NOW + 1 );
			} else {
				$result = Tokens::revoke( array( 'token' => $pair['refresh_token'], 'client_id' => self::CLIENT ), self::NOW + 1 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			}

			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertOauthError( $result, Tokens::ERROR_SERVER, $case[2], $label );
		}
	}

	/**
	 * A malformed code or refresh token is refused before any query, so garbage costs the site nothing.
	 *
	 * @return void
	 */
	public function test_malformed_values_send_no_query(): void {
		$code    = $this->code();
		$queries = 0;
		$count   = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, Schema::codes_table() ) || false !== strpos( $query, Schema::tokens_table() ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( substr( $code, 1 ) ), self::NOW ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( 'skrt_short', self::NOW ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( 'skat_' . str_repeat( 'A', 43 ), self::NOW ), 'invalid_grant' );

		remove_filter( 'query', $count );
		$this->assertSame( 0, $queries );
	}

	/**
	 * A verifier outside RFC 7636 §4.1 (43 to 128 characters) is refused even when its hash matches.
	 *
	 * @return void
	 */
	public function test_a_short_verifier_is_refused_even_when_it_matches(): void {
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', 'short', true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE fixture.
		$code      = $this->code( array( 'code_challenge' => $challenge ) );

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code, array( 'code_verifier' => 'short' ) ), self::NOW ), 'invalid_grant' );
	}

	/**
	 * A refresh token is refused when its grant is revoked or not active, whatever the token row says.
	 *
	 * @return void
	 */
	public function test_the_grant_decides_on_refresh(): void {
		$pair = $this->pair();

		$this->sql( 'UPDATE {grants} SET activated_at = NULL' );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'Not active' );

		$this->sql( 'UPDATE {grants} SET activated_at = ' . self::NOW . ', revoked_at = ' . self::NOW );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'Revoked' );

		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'] );
	}

	/**
	 * A user who can no longer connect cannot refresh either, the same rule as every MCP call (PRD E326):
	 * refused without using the token, so it works again once the capability is back.
	 *
	 * @return void
	 */
	public function test_refresh_needs_a_user_who_can_still_connect(): void {
		$pair = $this->pair();
		$user = get_userdata( $this->user );

		$user->remove_role( 'administrator' );
		$user->add_role( 'editor' );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'Capability lost' );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'], 'The refused refresh leaves the token unused' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'], 'Refused, not revoked' );

		$user->remove_role( 'editor' );
		$user->add_role( 'administrator' );
		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 2 ), 'Capability back' );
	}

	/**
	 * A user who is gone, or no longer on this site, cannot refresh (PRD E326). A gone user is refused even
	 * while the request runs as a super admin: core checks an anonymous user against the current one.
	 *
	 * @return void
	 */
	public function test_refresh_refuses_a_missing_or_removed_user(): void {
		$pair  = $this->pair();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		$this->sql( 'UPDATE {grants} SET user_id = ' . ( $this->user + 1000 ) );
		$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'User gone' );
		wp_set_current_user( 0 );

		$this->sql( 'UPDATE {grants} SET user_id = ' . $this->user );
		if ( is_multisite() ) {
			global $wpdb;

			// Membership ends without the removal hook, which would revoke the grant first (Lifecycle).
			delete_user_meta( $this->user, $wpdb->get_blog_prefix() . 'capabilities' );
			$this->assertOauthError( $this->refresh( $pair['refresh_token'], self::NOW + 1 ), 'invalid_grant', 400, 'Removed from the site' );

			grant_super_admin( $this->user );
			$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 2 ), 'Super admin without membership' );
			revoke_super_admin( $this->user );
			return;
		}

		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 2 ), 'User back' );
	}

	/**
	 * The retry grace issues a pair, so it too needs a user who can still connect (PRD E326).
	 *
	 * @return void
	 */
	public function test_no_retry_for_a_user_who_lost_the_capability(): void {
		$first = $this->pair();
		$this->assertIsArray( $this->refresh( $first['refresh_token'], self::NOW + 10 ) );

		get_userdata( $this->user )->set_role( 'editor' );
		$this->assertOauthError( $this->refresh( $first['refresh_token'], self::NOW + 11 ), 'invalid_grant', 400, 'Retry refused' );
		$this->assertCount( 4, $this->rows( Schema::tokens_table() ), 'No new pair' );
	}

	/**
	 * A retry inside the window but at the grant's absolute limit revokes instead of issuing a dead pair.
	 *
	 * @return void
	 */
	public function test_no_retry_past_the_absolute_limit(): void {
		$first    = $this->pair();
		$absolute = self::NOW + 20;
		$this->sql( "UPDATE {grants} SET absolute_expires_at = {$absolute}" );
		$this->refresh( $first['refresh_token'], self::NOW + 10 );

		$this->assertOauthError( $this->refresh( $first['refresh_token'], $absolute ), 'invalid_grant' );
		$this->assertNotNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
	}

	/**
	 * When revoking after a reuse fails, the answer is a server error, not `invalid_grant`.
	 *
	 * @return void
	 */
	public function test_a_failed_revoke_on_reuse_is_a_server_error(): void {
		global $wpdb;

		$code = $this->code();
		Tokens::exchange_code( $this->exchange( $code ), self::NOW );

		$grants = Schema::grants_table();
		$break  = static function ( $query ) use ( $grants ) {
			return 0 === strpos( $query, "UPDATE {$grants} SET revoked_at" ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = Tokens::exchange_code( $this->exchange( $code ), self::NOW + 1 );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500 );
	}

	/**
	 * A grant revoked between Allow and the exchange (a disconnect, a password change) is not activated.
	 *
	 * @return void
	 */
	public function test_a_revoked_grant_is_not_activated(): void {
		$code = $this->code();
		$this->sql( 'UPDATE {grants} SET revoked_at = ' . self::NOW );

		$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code ), self::NOW + 1 ), 'invalid_grant' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['activated_at'] );
		$this->assertSame( array(), $this->rows( Schema::tokens_table() ) );
	}

	/**
	 * Only one retry: a second one revokes the grant even when the pair of the first retry is still unused.
	 *
	 * @return void
	 */
	public function test_a_second_retry_revokes_even_when_unused(): void {
		$first = $this->pair();
		$this->refresh( $first['refresh_token'], self::NOW + 10 );
		$retry = $this->refresh( $first['refresh_token'], self::NOW + 11 );
		$this->assertIsArray( $retry );

		$this->assertOauthError( $this->refresh( $first['refresh_token'], self::NOW + 12 ), 'invalid_grant' );
		$this->assertNotNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
	}

	/**
	 * Run a call while every insert of a refresh token fails: the second half of a pair (review F3).
	 *
	 * @param callable $call Call.
	 * @return mixed
	 */
	private function with_refresh_insert_failing( callable $call ) {
		global $wpdb;

		$tokens = Schema::tokens_table();
		$break  = static function ( $query ) use ( $tokens ) {
			return 0 === strpos( $query, "INSERT INTO `{$tokens}`" ) && false !== strpos( $query, "'refresh'" ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $call();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		return $result;
	}

	/**
	 * Review F3: a use and the pair it issues are one transaction. When the second token insert fails, the
	 * code use, the grant activation and the access row all roll back, so the same code works on retry; the
	 * same holds for a refresh and for the one retry inside the grace window (D-O9).
	 *
	 * @return void
	 */
	public function test_a_failed_second_insert_leaves_nothing_behind(): void {
		$code   = $this->code();
		$result = $this->with_refresh_insert_failing(
			function () use ( $code ) {
				return Tokens::exchange_code( $this->exchange( $code ), self::NOW );
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Exchange' );
		$this->assertNull( $this->rows( Schema::codes_table() )[0]['used_at'], 'Code not used' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['activated_at'], 'Grant not activated' );
		$this->assertSame( array(), $this->rows( Schema::tokens_table() ), 'No access half left' );
		$this->assertSame( 0, $this->queued_emails(), 'No email for tokens never committed' );

		$pair = Tokens::exchange_code( $this->exchange( $code ), self::NOW + 1 );
		$this->assertIsArray( $pair, 'The same code works on retry' );
		$this->assertCount( 2, $this->rows( Schema::tokens_table() ) );

		$result = $this->with_refresh_insert_failing(
			function () use ( $pair ) {
				return $this->refresh( $pair['refresh_token'], self::NOW + 2 );
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Refresh' );
		$this->assertNull( $this->token_row( $pair['refresh_token'] )['used_at'], 'Refresh token not used' );
		$this->assertCount( 2, $this->rows( Schema::tokens_table() ), 'No access half left' );

		$next = $this->refresh( $pair['refresh_token'], self::NOW + 3 );
		$this->assertIsArray( $next, 'The same refresh token works on retry' );

		// The answer to that refresh was lost: one retry inside the grace window revokes the unused pair and
		// issues a new one. A failure there keeps the unused pair live.
		$result = $this->with_refresh_insert_failing(
			function () use ( $pair ) {
				return $this->refresh( $pair['refresh_token'], self::NOW + 4 );
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Retry' );
		$this->assertNull( $this->token_row( $next['refresh_token'] )['revoked_at'], 'Unused pair still live' );
		$this->assertCount( 4, $this->rows( Schema::tokens_table() ) );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'] );
		$this->assertIsArray( $this->refresh( $pair['refresh_token'], self::NOW + 5 ), 'The retry still works' );
	}

	/**
	 * Database failures on the less common paths: counting a retried token's children, revoking an access
	 * token, and storing the access half of a pair.
	 *
	 * @return void
	 */
	public function test_database_failures_on_the_rarer_paths(): void {
		global $wpdb;

		$tokens = Schema::tokens_table();
		$run    = function ( callable $matches, callable $call ) use ( $wpdb ) {
			$filter = static function ( $query ) use ( $matches ) {
				return $matches( $query ) ? 'SELECT * FROM shaped_kit_missing_table' : $query;
			};
			add_filter( 'query', $filter );
			$suppress = $wpdb->suppress_errors();
			$result   = $call();
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $filter );

			return $result;
		};

		$first = $this->pair();
		$this->refresh( $first['refresh_token'], self::NOW + 10 );
		$result = $run(
			static function ( $query ) use ( $tokens ) {
				return 0 === strpos( $query, "SELECT COUNT(*) FROM {$tokens}" );
			},
			function () use ( $first ) {
				return $this->refresh( $first['refresh_token'], self::NOW + 11 );
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Child count' );
		$this->assertNull( $this->rows( Schema::grants_table() )[0]['revoked_at'], 'Not mistaken for reuse' );

		$pair   = $this->pair();
		$result = $run(
			static function ( $query ) use ( $tokens ) {
				return 0 === strpos( $query, "UPDATE {$tokens} SET revoked_at" );
			},
			static function () use ( $pair ) {
				return Tokens::revoke( array( 'token' => $pair['access_token'], 'client_id' => self::CLIENT ), self::NOW ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 503, 'Access revoke' );

		$code   = $this->code();
		$before = count( $this->rows( Schema::tokens_table() ) );
		$result = $run(
			static function ( $query ) {
				return 0 === strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, "'access'" );
			},
			function () use ( $code ) {
				return Tokens::exchange_code( $this->exchange( $code ), self::NOW );
			}
		);
		$this->assertOauthError( $result, Tokens::ERROR_SERVER, 500, 'Access insert' );
		$this->assertCount( $before, $this->rows( Schema::tokens_table() ), 'No refresh token stored without its access token' );
	}

	/**
	 * PRD E333: the token endpoint is public, so replays of a used code write one audit row, by the call
	 * that ended the grant, and none after it.
	 *
	 * @return void
	 */
	public function test_replayed_codes_log_once(): void {
		$code = $this->code();
		$this->assertIsArray( Tokens::exchange_code( $this->exchange( $code ), self::NOW ) );

		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertOauthError( Tokens::exchange_code( $this->exchange( $code ), self::NOW + $i ), 'invalid_grant' );
		}

		$this->assertSame( array( 'oauth/code_reused' ), array_column( $this->events(), 'ability' ) );
	}

	/**
	 * Refresh-token reuse after the grace window logs `refresh_token_reused` once; a retry inside the window
	 * logs nothing; further replays log nothing.
	 *
	 * @return void
	 */
	public function test_refresh_reuse_is_logged_once(): void {
		$first = $this->pair();
		$next  = $this->refresh( $first['refresh_token'], self::NOW + 10 );
		$this->assertIsArray( $next );
		$this->assertIsArray( $this->refresh( $first['refresh_token'], self::NOW + 11 ), 'One retry inside the window.' );
		$this->assertSame( array(), $this->events() );

		$late = self::NOW + 10 + Tokens::RETRY_GRACE + 1;
		$this->assertOauthError( $this->refresh( $first['refresh_token'], $late ), 'invalid_grant' );
		$this->assertOauthError( $this->refresh( $first['refresh_token'], $late + 1 ), 'invalid_grant' );

		$events = $this->events();
		$this->assertSame( array( 'oauth/refresh_token_reused' ), array_column( $events, 'ability' ) );
		$this->assertSame( 'OAuth: App', $events[0]['app_password_name'] );
		$this->assertSame( '["grant_id"]', $events[0]['argument_keys'] );
	}

	/**
	 * A client revoking its refresh token (RFC 7009) is a disconnect, logged once; revoking an access token
	 * alone ends no connection and is not logged.
	 *
	 * @return void
	 */
	public function test_client_revocation_is_logged_once(): void {
		$pair = $this->pair();
		$this->assertTrue( Tokens::revoke( array( 'token' => $pair['access_token'], 'client_id' => self::CLIENT ), self::NOW ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertSame( array(), $this->events() );

		$this->assertTrue( Tokens::revoke( array( 'token' => $pair['refresh_token'], 'client_id' => self::CLIENT ), self::NOW + 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertTrue( Tokens::revoke( array( 'token' => $pair['refresh_token'], 'client_id' => self::CLIENT ), self::NOW + 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.

		$events = $this->events();
		$this->assertSame( array( 'oauth/disconnected' ), array_column( $events, 'ability' ) );
		$this->assertSame( 'OAuth: App', $events[0]['app_password_name'] );
		$this->assertSame( 'client_revoked', $events[0]['error_id'] );
	}
}
