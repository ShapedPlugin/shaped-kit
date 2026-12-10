<?php
/**
 * OAuth storage: every table is created, keeps its unique keys, upgrades from a release without it, and
 * is dropped again.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Schema;

/**
 * Runs against the real test database.
 */
final class OauthSchemaIntegrationTest extends WP_UnitTestCase {

	/**
	 * ALTER statements seen by pretend_engines().
	 *
	 * @var int
	 */
	private $alters = 0;

	/**
	 * Drop the tables after each test. The test case creates them as temporary tables and turns DROP TABLE
	 * into DROP TEMPORARY TABLE through the `query` filter. The filter must stay: a plain DROP TABLE
	 * commits the open transaction in MySQL, so options a test changed would leak into later tests.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Column names of a table, or an empty list when it does not exist.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function columns( $table ): array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the schema.
		$columns = $wpdb->get_col( "DESCRIBE {$table}", 0 );
		$wpdb->suppress_errors( $suppress );

		return is_array( $columns ) ? $columns : array();
	}

	/**
	 * Insert a row, returning false on failure without printing the database error.
	 *
	 * @param string $table Table name.
	 * @param array  $row   Column values.
	 * @return int|false
	 */
	private function insert( $table, array $row ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test writes a fixture row.
		$result = $wpdb->insert( $table, $row );
		$wpdb->suppress_errors( $suppress );

		return $result;
	}

	/**
	 * A grant row with only the required values.
	 *
	 * @param string $pending_id Pending authorization id.
	 * @return array
	 */
	private function grant_row( $pending_id ): array {
		return array(
			'client_id'  => 'https://client.example/meta.json',
			'user_id'    => 1,
			'resource'   => 'https://site.example/wp-json/demo/mcp',
			'scope'      => 'mcp',
			'pending_id' => $pending_id,
			'created_at' => 1700000000,
		);
	}

	/**
	 * A token row with only the required values.
	 *
	 * @param string $hash Token hash.
	 * @return array
	 */
	private function token_row( $hash ): array {
		return array(
			'token_hash' => $hash,
			'kind'       => 'access',
			'grant_id'   => 1,
			'created_at' => 1700000000,
			'expires_at' => 1700003600,
		);
	}

	/**
	 * Every OAuth table on the current site.
	 *
	 * @return string[]
	 */
	private function all_tables(): array {
		return array( Schema::clients_table(), Schema::pending_table(), Schema::grants_table(), Schema::codes_table(), Schema::tokens_table() );
	}

	/**
	 * A table's engine as SHOW CREATE TABLE reports it, lower case, or '' when missing.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	private function engine( $table ): string {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the schema; the sniff matches CREATE TABLE.
		$row = $wpdb->get_row( "SHOW CREATE TABLE {$table}", ARRAY_N );
		$wpdb->suppress_errors( $suppress );

		return is_array( $row ) && 1 === preg_match( '/\)\s*ENGINE=(\w+)/i', (string) $row[1], $match ) ? strtolower( $match[1] ) : '';
	}

	/**
	 * Make the listed tables answer SHOW CREATE TABLE with another engine, without any DDL: an ALTER on a
	 * temporary table commits the test's open transaction (probed 2026-12-10), so later tests would see this
	 * one's writes. An ALTER to InnoDB becomes a no-op that moves the table to InnoDB, unless it is listed in
	 * $stuck (a server that substitutes the engine). Counts the ALTERs in $this->alters.
	 *
	 * @param array<string,string> $engines Table => engine to report.
	 * @param string[]             $stuck   Tables an ALTER cannot convert.
	 * @return callable The `query` filter, already added; the caller removes it.
	 */
	private function pretend_engines( array $engines, array $stuck = array() ): callable {
		$this->alters = 0;
		$filter       = function ( $query ) use ( &$engines, $stuck ) {
			foreach ( $engines as $table => $engine ) {
				if ( "ALTER TABLE {$table} ENGINE=InnoDB" === $query ) {
					++$this->alters;
					if ( ! in_array( $table, $stuck, true ) ) {
						$engines[ $table ] = 'InnoDB';
					}
					return 'SELECT 1';
				}
				if ( "SHOW CREATE TABLE {$table}" === $query ) {
					return "SELECT '{$table}', 'CREATE TEMPORARY TABLE `{$table}` (\n  `id` int\n) ENGINE={$engine} DEFAULT CHARSET=utf8mb4'";
				}
			}

			return $query;
		};
		add_filter( 'query', $filter );

		return $filter;
	}

	/**
	 * A client row with only the required values.
	 *
	 * @param string $client_id Client id.
	 * @return array
	 */
	private function client_row( $client_id ): array {
		return array(
			'client_id_hash' => hash( 'sha256', $client_id ),
			'client_id'      => $client_id,
			'type'           => 'cimd',
			'redirect_uris'  => '["https://client.example/cb"]',
			'created_at'     => 1700000000,
		);
	}

	/**
	 * A pending row with only the required values.
	 *
	 * @param string $id Pending id.
	 * @return array
	 */
	private function pending_row( $id ): array {
		return array(
			'id'             => $id,
			'client_id'      => 'https://client.example/meta.json',
			'user_id'        => 1,
			'redirect_uri'   => 'https://client.example/cb',
			'resource'       => 'https://site.example/wp-json/demo/mcp',
			'code_challenge' => str_repeat( 'c', 43 ),
			'created_at'     => 1700000000,
			'expires_at'     => 1700000600,
		);
	}

	/**
	 * A code row with only the required values.
	 *
	 * @param string $hash Code hash.
	 * @return array
	 */
	private function code_row( $hash ): array {
		return array(
			'code_hash'      => $hash,
			'grant_id'       => 1,
			'client_id'      => 'https://client.example/meta.json',
			'redirect_uri'   => 'https://client.example/cb',
			'code_challenge' => str_repeat( 'c', 43 ),
			'resource'       => 'https://site.example/wp-json/demo/mcp',
			'created_at'     => 1700000000,
			'expires_at'     => 1700000120,
		);
	}

	/**
	 * Install creates both tables with the columns later code queries, and records the version.
	 *
	 * @return void
	 */
	public function test_install_creates_both_tables_and_records_the_version(): void {
		Schema::install();

		$grants = $this->columns( Schema::grants_table() );
		foreach ( array( 'id', 'client_id', 'client_name', 'user_id', 'resource', 'scope', 'pending_id', 'created_at', 'activated_at', 'absolute_expires_at', 'last_used_at', 'revoked_at' ) as $column ) {
			$this->assertContains( $column, $grants, "grants.{$column}" );
		}

		$tokens = $this->columns( Schema::tokens_table() );
		foreach ( array( 'id', 'token_hash', 'kind', 'grant_id', 'parent_id', 'resource', 'scope', 'created_at', 'expires_at', 'used_at', 'revoked_at' ) as $column ) {
			$this->assertContains( $column, $tokens, "tokens.{$column}" );
		}

		$clients = $this->columns( Schema::clients_table() );
		foreach ( array( 'id', 'client_id_hash', 'client_id', 'client_name', 'type', 'redirect_uris', 'metadata_expires_at', 'created_at', 'last_authorized_at' ) as $column ) {
			$this->assertContains( $column, $clients, "clients.{$column}" );
		}

		$pending = $this->columns( Schema::pending_table() );
		foreach ( array( 'id', 'client_id', 'user_id', 'redirect_uri', 'resource', 'scope', 'code_challenge', 'state', 'status', 'grant_id', 'created_at', 'expires_at' ) as $column ) {
			$this->assertContains( $column, $pending, "pending.{$column}" );
		}

		$codes = $this->columns( Schema::codes_table() );
		foreach ( array( 'id', 'code_hash', 'grant_id', 'client_id', 'redirect_uri', 'code_challenge', 'resource', 'scope', 'created_at', 'expires_at', 'used_at' ) as $column ) {
			$this->assertContains( $column, $codes, "codes.{$column}" );
		}

		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
	}

	/**
	 * Every table is created InnoDB, whatever the server default, so a fresh install needs no ALTER and the
	 * storage is transactional. The option schema 1.2.0 stored is deleted.
	 *
	 * @return void
	 */
	public function test_install_creates_every_table_innodb(): void {
		foreach ( Schema::get_schema() as $statement ) {
			$this->assertMatchesRegularExpression( '/\)\s*ENGINE=InnoDB\s/', $statement );
		}
		update_option( Schema::OPTION_TRANSACTIONAL, '1' );

		$altered = 0;
		$count   = static function ( $query ) use ( &$altered ) {
			$altered += 0 === strpos( $query, 'ALTER TABLE' ) ? 1 : 0;
			return $query;
		};
		add_filter( 'query', $count );

		Schema::install();

		remove_filter( 'query', $count );
		$this->assertSame( 0, $altered, 'A fresh install converts nothing.' );
		foreach ( $this->all_tables() as $table ) {
			$this->assertSame( 'innodb', $this->engine( $table ), $table );
		}
		$this->assertTrue( Schema::transactional() );
		$this->assertFalse( get_option( Schema::OPTION_TRANSACTIONAL ), 'The stored flag of 1.2.0 is gone.' );
	}

	/**
	 * A real conversion: an upgrade turns a MyISAM table into InnoDB and keeps its rows. The ALTER commits
	 * the open transaction, so this test writes nothing before it that a later test could see, and removes
	 * and commits what it wrote itself.
	 *
	 * @return void
	 */
	public function test_upgrade_converts_a_real_myisam_table_and_keeps_rows(): void {
		global $wpdb;

		$before = get_option( Schema::OPTION_VERSION );
		Schema::install();
		$grants = Schema::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test rebuilds an old server's state.
		$wpdb->query( "ALTER TABLE {$grants} ENGINE=MyISAM" );
		$this->assertSame( 'myisam', $this->engine( $grants ), 'Precondition: MyISAM.' );
		$this->insert( $grants, $this->grant_row( 'pending-myisam' ) );
		$this->assertFalse( Schema::transactional(), 'A MyISAM grants table is not transactional.' );
		update_option( Schema::OPTION_VERSION, '1.2.0' );

		Schema::maybe_upgrade();

		$engine = $this->engine( $grants );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts its fixture rows.
		$rows    = $wpdb->get_var( "SELECT COUNT(*) FROM {$grants}" );
		$current = get_option( Schema::OPTION_VERSION );

		// The ALTERs committed; put the option back as it was and commit that too.
		if ( false === $before ) {
			delete_option( Schema::OPTION_VERSION );
		} else {
			update_option( Schema::OPTION_VERSION, $before, true );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commits the cleanup of a committed write.
		$wpdb->query( 'COMMIT' );

		$this->assertSame( 'innodb', $engine );
		$this->assertSame( '1', $rows );
		$this->assertSame( Schema::VERSION, $current );
	}

	/**
	 * Every table that is not InnoDB is converted, even after one that cannot be (a server that substitutes
	 * the engine), and the stuck one keeps the storage non-transactional.
	 *
	 * @return void
	 */
	public function test_a_table_that_stays_myisam_is_not_trusted_and_others_still_convert(): void {
		Schema::install();
		$grants = Schema::grants_table();
		$tokens = Schema::tokens_table();
		$filter = $this->pretend_engines(
			array(
				$grants => 'MyISAM',
				$tokens => 'MyISAM',
			),
			array( $grants )
		);

		Schema::install();
		$grants_engine = $this->engine( $grants );
		$tokens_engine = $this->engine( $tokens );
		$transactional = Schema::transactional();

		remove_filter( 'query', $filter );
		$this->assertSame( 2, $this->alters, 'Both tables were tried.' );
		$this->assertSame( 'myisam', $grants_engine );
		$this->assertSame( 'innodb', $tokens_engine, 'A later table is still converted.' );
		$this->assertFalse( $transactional );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ), 'Recorded, so the ALTER is not retried on every request.' );
	}

	/**
	 * The check is live: a table that changes engine after the install (a site moved to another server),
	 * with no new schema version and a stale '1' left from 1.2.0, is caught at once; it passes again when
	 * the table is back on InnoDB (review 3, second reading).
	 *
	 * @return void
	 */
	public function test_a_table_changed_after_install_is_caught_whatever_was_stored(): void {
		Schema::install();
		update_option( Schema::OPTION_TRANSACTIONAL, '1' );

		foreach ( array( Schema::codes_table(), Schema::grants_table(), Schema::tokens_table() ) as $table ) {
			$filter = $this->pretend_engines( array( $table => 'MyISAM' ) );
			$moved  = Schema::transactional();
			remove_filter( 'query', $filter );

			$this->assertFalse( $moved, $table );
			$this->assertTrue( Schema::transactional(), "{$table} back on InnoDB" );
		}
	}

	/**
	 * A table that is missing or cannot be read is not transactional storage.
	 *
	 * @return void
	 */
	public function test_a_missing_or_unreadable_table_is_not_trusted(): void {
		global $wpdb;

		$tokens = Schema::tokens_table();
		$skip   = static function ( $queries ) use ( $tokens ) {
			unset( $queries[ $tokens ] );
			return $queries;
		};
		add_filter( 'dbdelta_create_queries', $skip );
		Schema::install();
		remove_filter( 'dbdelta_create_queries', $skip );

		$this->assertSame( '', $this->engine( $tokens ), 'Precondition: the tokens table is missing.' );
		$this->assertFalse( Schema::transactional(), 'Missing' );

		Schema::install();
		$this->assertTrue( Schema::transactional(), 'Precondition: all three tables exist.' );
		$grants = Schema::grants_table();
		$break  = static function ( $query ) use ( $grants ) {
			return "SHOW CREATE TABLE {$grants}" === $query ? 'SHOW CREATE TABLE shaped_kit_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$read     = Schema::transactional();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertFalse( $read, 'Unreadable' );
	}

	/**
	 * Two codes with the same hash would let one exchange answer for another grant.
	 *
	 * @return void
	 */
	public function test_a_code_hash_is_unique(): void {
		Schema::install();
		$hash = str_repeat( 'd', 64 );

		$this->assertSame( 1, $this->insert( Schema::codes_table(), $this->code_row( $hash ) ) );
		$this->assertFalse( $this->insert( Schema::codes_table(), $this->code_row( $hash ) ) );
	}

	/**
	 * One client id is one row, so a lookup never has to choose between two registrations.
	 *
	 * @return void
	 */
	public function test_a_client_id_is_unique(): void {
		Schema::install();

		$this->assertSame( 1, $this->insert( Schema::clients_table(), $this->client_row( 'https://client.example/meta.json' ) ) );
		$this->assertFalse( $this->insert( Schema::clients_table(), $this->client_row( 'https://client.example/meta.json' ) ) );
	}

	/**
	 * A pending id names one request only.
	 *
	 * @return void
	 */
	public function test_a_pending_id_is_unique(): void {
		Schema::install();

		$this->assertSame( 1, $this->insert( Schema::pending_table(), $this->pending_row( 'pending-a' ) ) );
		$this->assertFalse( $this->insert( Schema::pending_table(), $this->pending_row( 'pending-a' ) ) );
	}

	/**
	 * Values at the request length caps (plan 4.3) are stored whole, not cut or refused by the column.
	 *
	 * @return void
	 */
	public function test_values_at_the_length_caps_are_stored_whole(): void {
		global $wpdb;

		Schema::install();
		$client_id = 'https://client.example/' . str_repeat( 'x', 512 - 23 );
		$state     = str_repeat( 's', 1024 );
		$row       = array_merge(
			$this->pending_row( str_repeat( 'p', 64 ) ),
			array(
				'client_id'    => $client_id,
				'redirect_uri' => $client_id,
				'resource'     => $client_id,
				'scope'        => str_repeat( 'm', 256 ),
				'state'        => $state,
			)
		);

		$this->assertSame( 1, $this->insert( Schema::pending_table(), $row ) );
		$this->assertSame( 1, $this->insert( Schema::clients_table(), $this->client_row( $client_id ) ) );

		$pending = Schema::pending_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$stored = $wpdb->get_row( "SELECT client_id, state FROM {$pending}", ARRAY_A );
		$this->assertSame(
			array(
				'client_id' => $client_id,
				'state'     => $state,
			),
			$stored
		);
	}

	/**
	 * Two tokens with the same hash would make a lookup answer for the wrong grant.
	 *
	 * @return void
	 */
	public function test_a_token_hash_is_unique(): void {
		Schema::install();
		$hash = str_repeat( 'a', 64 );

		$this->assertSame( 1, $this->insert( Schema::tokens_table(), $this->token_row( $hash ) ) );
		$this->assertFalse( $this->insert( Schema::tokens_table(), $this->token_row( $hash ) ) );
	}

	/**
	 * One pending authorization can create one grant only, so two racing approvals cannot both connect.
	 *
	 * @return void
	 */
	public function test_a_pending_authorization_yields_one_grant(): void {
		Schema::install();

		$this->assertSame( 1, $this->insert( Schema::grants_table(), $this->grant_row( 'pending-1' ) ) );
		$this->assertFalse( $this->insert( Schema::grants_table(), $this->grant_row( 'pending-1' ) ) );
		$this->assertSame( 1, $this->insert( Schema::grants_table(), $this->grant_row( 'pending-2' ) ) );
	}

	/**
	 * Unset times stay NULL, not 0: later checks read "not activated" and "not revoked" as IS NULL.
	 *
	 * @return void
	 */
	public function test_unset_times_are_null(): void {
		global $wpdb;

		Schema::install();
		$this->insert( Schema::grants_table(), $this->grant_row( 'pending-null' ) );
		$this->insert( Schema::tokens_table(), $this->token_row( str_repeat( 'b', 64 ) ) );

		$grants = Schema::grants_table();
		$tokens = Schema::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$grant = $wpdb->get_row( "SELECT activated_at, absolute_expires_at, last_used_at, revoked_at FROM {$grants}", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$token = $wpdb->get_row( "SELECT parent_id, used_at, revoked_at FROM {$tokens}", ARRAY_A );

		$this->assertSame( array_fill_keys( array( 'activated_at', 'absolute_expires_at', 'last_used_at', 'revoked_at' ), null ), $grant );
		$this->assertSame( array_fill_keys( array( 'parent_id', 'used_at', 'revoked_at' ), null ), $token );

		$this->insert( Schema::clients_table(), $this->client_row( 'https://client.example/null.json' ) );
		$this->insert( Schema::pending_table(), $this->pending_row( 'pending-null' ) );
		$this->insert( Schema::codes_table(), $this->code_row( str_repeat( 'e', 64 ) ) );
		$clients = Schema::clients_table();
		$pending = Schema::pending_table();
		$codes   = Schema::codes_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$client = $wpdb->get_row( "SELECT metadata_expires_at, last_authorized_at FROM {$clients}", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$request = $wpdb->get_row( "SELECT grant_id, status FROM {$pending}", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its fixture row.
		$code = $wpdb->get_var( "SELECT used_at FROM {$codes}" );

		$this->assertSame( array_fill_keys( array( 'metadata_expires_at', 'last_authorized_at' ), null ), $client );
		$this->assertSame(
			array(
				'grant_id' => null,
				'status'   => 'pending',
			),
			$request,
			'A new request starts pending.'
		);
		$this->assertNull( $code );
	}

	/**
	 * A site on schema 1.0.0 (O1) gets the new tables on upgrade and keeps its grants and tokens.
	 *
	 * @return void
	 */
	public function test_upgrade_from_1_0_0_adds_tables_and_keeps_rows(): void {
		global $wpdb;

		Schema::install();
		foreach ( array( Schema::clients_table(), Schema::pending_table(), Schema::codes_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test rebuilds the 1.0.0 state.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
		update_option( Schema::OPTION_VERSION, '1.0.0' );
		$this->insert( Schema::grants_table(), $this->grant_row( 'pending-old' ) );
		$this->insert( Schema::tokens_table(), $this->token_row( str_repeat( 'f', 64 ) ) );
		$this->assertSame( array(), $this->columns( Schema::codes_table() ), 'Precondition: 1.0.0 has no codes table.' );

		Schema::maybe_upgrade();

		foreach ( $this->all_tables() as $table ) {
			$this->assertNotEmpty( $this->columns( $table ), $table );
		}
		$grants = Schema::grants_table();
		$tokens = Schema::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts its fixture rows.
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$grants}" ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts its fixture rows.
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$tokens}" ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
	}

	/**
	 * A site upgraded from a release without OAuth has no version option: the tables are created.
	 *
	 * @return void
	 */
	public function test_maybe_upgrade_creates_the_tables_on_a_site_without_them(): void {
		delete_option( Schema::OPTION_VERSION );
		$this->assertSame( array(), $this->columns( Schema::grants_table() ) );

		Schema::maybe_upgrade();

		foreach ( $this->all_tables() as $table ) {
			$this->assertNotEmpty( $this->columns( $table ), $table );
		}
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
	}

	/**
	 * With the current version stored, maybe_upgrade() runs no schema work on the request.
	 *
	 * @return void
	 */
	public function test_maybe_upgrade_does_nothing_when_current(): void {
		Schema::install();
		$runs  = 0;
		$count = static function ( $queries ) use ( &$runs ) {
			++$runs;
			return $queries;
		};
		add_filter( 'dbdelta_queries', $count );

		Schema::maybe_upgrade();

		remove_filter( 'dbdelta_queries', $count );
		$this->assertSame( 0, $runs );
	}

	/**
	 * Running install again keeps the rows: an upgrade must never lose connections.
	 *
	 * @return void
	 */
	public function test_install_again_keeps_rows(): void {
		global $wpdb;

		Schema::install();
		$this->insert( Schema::grants_table(), $this->grant_row( 'pending-keep' ) );

		Schema::install();

		$grants = Schema::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts its fixture rows.
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$grants}" ) );
	}

	/**
	 * Drop removes every table and the version option.
	 *
	 * @return void
	 */
	public function test_drop_removes_tables_and_option(): void {
		Schema::install();
		update_option( Schema::OPTION_TRANSACTIONAL, '1' );

		Schema::drop();

		foreach ( $this->all_tables() as $table ) {
			$this->assertSame( array(), $this->columns( $table ), $table );
		}
		$this->assertFalse( get_option( Schema::OPTION_VERSION ) );
		$this->assertFalse( get_option( Schema::OPTION_TRANSACTIONAL ), 'A flag left by 1.2.0 goes too.' );
	}

	/**
	 * On multisite each site has its own tables: a grant on one site is not visible on another.
	 *
	 * @return void
	 */
	public function test_each_site_has_its_own_tables(): void {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->assertSame( $wpdb->prefix . Schema::GRANTS, Schema::grants_table(), 'Single site: the site prefix.' );
			return;
		}

		Schema::install();
		$this->insert( Schema::grants_table(), $this->grant_row( 'pending-main' ) );
		$this->insert( Schema::pending_table(), $this->pending_row( 'pending-main' ) );
		$main = $this->all_tables();

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$other  = $this->all_tables();
		$counts = array();
		foreach ( $other as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts rows on the other site.
			$counts[] = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		Schema::drop();
		restore_current_blog();

		$this->assertSame( array(), array_intersect( $main, $other ) );
		$this->assertSame( array_fill( 0, 5, '0' ), $counts );
	}
}
