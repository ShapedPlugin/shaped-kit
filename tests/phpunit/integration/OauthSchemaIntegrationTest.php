<?php
/**
 * OAuth storage: both tables are created, keep their unique keys, upgrade from a release without them,
 * and are dropped again.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Schema;

/**
 * Runs against the real test database.
 */
final class OauthSchemaIntegrationTest extends WP_UnitTestCase {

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

		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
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

		$this->assertNotEmpty( $this->columns( Schema::grants_table() ) );
		$this->assertNotEmpty( $this->columns( Schema::tokens_table() ) );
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
	 * Drop removes both tables and the version option.
	 *
	 * @return void
	 */
	public function test_drop_removes_tables_and_option(): void {
		Schema::install();

		Schema::drop();

		$this->assertSame( array(), $this->columns( Schema::grants_table() ) );
		$this->assertSame( array(), $this->columns( Schema::tokens_table() ) );
		$this->assertFalse( get_option( Schema::OPTION_VERSION ) );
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
		$main = Schema::grants_table();

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$other = Schema::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test counts rows on the other site.
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$other}" );
		Schema::drop();
		restore_current_blog();

		$this->assertNotSame( $main, $other );
		$this->assertSame( '0', $count );
	}
}
