<?php
/**
 * OAuth cleanup: each rule deletes exactly the rows past its boundary and keeps the rest, above all a
 * grant or client that a live connection still needs. A failed query does not stop the others.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Cleanup;
use ShapedKit\Oauth\Schema;

/**
 * Runs against the real test database.
 */
final class OauthCleanupIntegrationTest extends WP_UnitTestCase {

	const NOW = 1700000000;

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
		Cleanup::unregister();
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Insert a row and return its auto-increment id.
	 *
	 * @param string $table Table name.
	 * @param array  $row   Column values.
	 * @return int
	 */
	private function insert( string $table, array $row ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert( $table, $row );

		return (int) $wpdb->insert_id;
	}

	/**
	 * A code expiring at a time.
	 *
	 * @param int $expires_at Expiry.
	 * @return int
	 */
	private function code( int $expires_at ): int {
		return $this->insert(
			Schema::codes_table(),
			array(
				'code_hash'      => hash( 'sha256', wp_generate_password( 20, false ) ),
				'grant_id'       => 1,
				'client_id'      => 'c',
				'redirect_uri'   => 'https://app.example/cb',
				'code_challenge' => str_repeat( 'a', 43 ),
				'resource'       => 'r',
				'created_at'     => $expires_at - 120,
				'expires_at'     => $expires_at,
			)
		);
	}

	/**
	 * A pending authorization; returns its id.
	 *
	 * @param int    $expires_at Expiry.
	 * @param string $client_id  Client.
	 * @return string
	 */
	private function pending( int $expires_at, string $client_id = 'c' ): string {
		$id = wp_generate_password( 32, false );
		$this->insert(
			Schema::pending_table(),
			array(
				'id'             => $id,
				'client_id'      => $client_id,
				'user_id'        => 1,
				'redirect_uri'   => 'https://app.example/cb',
				'resource'       => 'r',
				'code_challenge' => str_repeat( 'a', 43 ),
				'created_at'     => $expires_at - 600,
				'expires_at'     => $expires_at,
			)
		);

		return $id;
	}

	/**
	 * A token of a grant expiring at a time.
	 *
	 * @param int $grant_id   Grant.
	 * @param int $expires_at Expiry.
	 * @return int
	 */
	private function token( int $grant_id, int $expires_at ): int {
		return $this->insert(
			Schema::tokens_table(),
			array(
				'token_hash' => hash( 'sha256', wp_generate_password( 20, false ) ),
				'kind'       => 'access',
				'grant_id'   => $grant_id,
				'created_at' => $expires_at - 3600,
				'expires_at' => $expires_at,
			)
		);
	}

	/**
	 * A grant.
	 *
	 * @param int|null $created_at   Creation time.
	 * @param int|null $activated_at Activation time, or null.
	 * @param string   $client_id    Client.
	 * @return int
	 */
	private function grant( $created_at, $activated_at, string $client_id = 'c' ): int {
		return $this->insert(
			Schema::grants_table(),
			array(
				'client_id'    => $client_id,
				'user_id'      => 1,
				'pending_id'   => wp_generate_password( 32, false ),
				'created_at'   => $created_at,
				'activated_at' => $activated_at,
			)
		);
	}

	/**
	 * A client.
	 *
	 * @param string $client_id  Client id.
	 * @param array  $overrides  Column values to change.
	 * @return int
	 */
	private function client( string $client_id, array $overrides = array() ): int {
		return $this->insert(
			Schema::clients_table(),
			array_merge(
				array(
					'client_id_hash' => hash( 'sha256', $client_id ),
					'client_id'      => $client_id,
					'type'           => 'dcr',
					'redirect_uris'  => '["https://app.example/cb"]',
					'created_at'     => self::NOW - Cleanup::STALE,
				),
				$overrides
			)
		);
	}

	/**
	 * Ids left in a table.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function ids( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		$ids = $wpdb->get_col( "SELECT id FROM {$table} ORDER BY id" );
		sort( $ids );

		return $ids;
	}

	/**
	 * Codes go once expired, pending rows a day after expiry, tokens seven days after expiry; each kept
	 * one second before its boundary.
	 *
	 * @return void
	 */
	public function test_codes_pending_and_tokens_keep_their_boundary(): void {
		$this->assertSame( array( DAY_IN_SECONDS, 7 * DAY_IN_SECONDS ), array( Cleanup::STALE, Cleanup::TOKEN_KEEP ), 'plan 4.4' );

		$this->code( self::NOW );
		$code = $this->code( self::NOW + 1 );

		$this->pending( self::NOW - Cleanup::STALE );
		$pending = $this->pending( self::NOW - Cleanup::STALE + 1 );

		$grant = $this->grant( self::NOW, self::NOW );
		$this->token( $grant, self::NOW - Cleanup::TOKEN_KEEP );
		$token = $this->token( $grant, self::NOW - Cleanup::TOKEN_KEEP + 1 );

		$this->assertSame(
			array(
				'codes'   => 1,
				'pending' => 1,
				'tokens'  => 1,
				'grants'  => 0,
				'clients' => 0,
			),
			Cleanup::prune( self::NOW )
		);
		$this->assertSame( array( (string) $code ), $this->ids( Schema::codes_table() ) );
		$this->assertSame( array( $pending ), $this->ids( Schema::pending_table() ) );
		$this->assertSame( array( (string) $token ), $this->ids( Schema::tokens_table() ) );
	}

	/**
	 * A grant goes when it was never activated and is a day old, or was activated over a day ago and has
	 * no token left. A grant with any token, or activated within the day, stays.
	 *
	 * @return void
	 */
	public function test_grants_go_only_when_nothing_can_use_them(): void {
		$stale = self::NOW - Cleanup::STALE;

		$this->grant( $stale, null );
		$young_unused = $this->grant( $stale + 1, null );
		$this->grant( $stale - 100, $stale );
		$just_active = $this->grant( $stale - 100, $stale + 1 );
		$with_token  = $this->grant( 1000, 2000 );
		$this->token( $with_token, self::NOW - Cleanup::TOKEN_KEEP + 1 );

		$this->assertSame( 2, Cleanup::prune( self::NOW )['grants'] );
		$this->assertSame( array( (string) $young_unused, (string) $just_active, (string) $with_token ), $this->ids( Schema::grants_table() ) );

		// One second later the token is gone, and its grant goes in the same run with the two young ones.
		$later = Cleanup::prune( self::NOW + 1 );
		$this->assertSame( array( 1, 3 ), array( $later['tokens'], $later['grants'] ) );
		$this->assertSame( array(), $this->ids( Schema::grants_table() ) );
	}

	/**
	 * An old unused DCR client and an expired unused CIMD client go; live grants, pending rows, an unexpired
	 * metadata cache and an authorized DCR client keep their clients.
	 *
	 * @return void
	 */
	public function test_only_unused_clients_go(): void {
		$this->client( 'unused' );
		$young          = $this->client( 'young', array( 'created_at' => self::NOW - Cleanup::STALE + 1 ) );
		$authorized     = $this->client( 'authorized', array( 'last_authorized_at' => self::NOW - 5 ) );
		$document       = $this->client(
			'https://app.example/client.json',
			array(
				'type'                => 'cimd',
				'metadata_expires_at' => self::NOW,
				'last_authorized_at'  => self::NOW - 5,
			)
		);
		$fresh_document = $this->client(
			'https://app.example/fresh.json',
			array(
				'type'                => 'cimd',
				'metadata_expires_at' => self::NOW + 1,
			)
		);

		$granted = $this->client( 'granted' );
		$live    = $this->grant( 1000, 2000, 'granted' );
		$this->token( $live, self::NOW + 10 );

		$document_granted    = $this->client(
			'https://app.example/granted.json',
			array(
				'type'                => 'cimd',
				'metadata_expires_at' => self::NOW,
			)
		);
		$document_live_grant = $this->grant( 1000, 2000, 'https://app.example/granted.json' );
		$this->token( $document_live_grant, self::NOW + 10 );

		$waiting = $this->client( 'waiting' );
		$this->pending( self::NOW + 300, 'waiting' );

		$document_waiting = $this->client(
			'https://app.example/waiting.json',
			array(
				'type'                => 'cimd',
				'metadata_expires_at' => self::NOW,
			)
		);
		$this->pending( self::NOW + 300, 'https://app.example/waiting.json' );

		// Its only grant was never activated and goes in the same run, so the client goes too.
		$this->client( 'abandoned' );
		$this->grant( 1000, null, 'abandoned' );

		$this->assertSame( 3, Cleanup::prune( self::NOW )['clients'] );
		$this->assertSame(
			array(
				(string) $young,
				(string) $authorized,
				(string) $fresh_document,
				(string) $granted,
				(string) $document_granted,
				(string) $waiting,
				(string) $document_waiting,
			),
			$this->ids( Schema::clients_table() )
		);
	}

	/**
	 * A site without the tables gets no query.
	 *
	 * @return void
	 */
	public function test_a_site_without_the_tables_is_left_alone(): void {
		Schema::drop();

		$queries = 0;
		$count   = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, 'shaped_kit_oauth' ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$result = Cleanup::prune( self::NOW );
		remove_filter( 'query', $count );

		$this->assertSame( array( array(), 0 ), array( $result, $queries ) );
	}

	/**
	 * A failed query is reported and the other rules still run.
	 *
	 * @return void
	 */
	public function test_a_failed_query_does_not_stop_the_others(): void {
		global $wpdb;

		$this->code( self::NOW );
		$this->client( 'unused' );
		$tokens = Schema::tokens_table();

		$break = static function ( $query ) use ( $tokens ) {
			return 0 === strpos( $query, "DELETE FROM {$tokens}" ) ? 'DELETE FROM shaped_kit_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = Cleanup::prune( self::NOW );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame(
			array(
				'codes'   => 1,
				'pending' => 0,
				'tokens'  => false,
				'grants'  => 0,
				'clients' => 1,
			),
			$result
		);
	}

	/**
	 * Registering schedules one daily event; the event runs the cleanup at the current time; unregistering
	 * removes it.
	 *
	 * @return void
	 */
	public function test_the_daily_schedule(): void {
		Cleanup::register();
		$this->assertSame( 'daily', wp_get_schedule( Cleanup::CRON_HOOK ) );
		// wp_schedule_event() has no duplicate check (wp-includes/cron.php:252-310); a second register() in the
		// same second only overwrites the same key, so move the event away before registering again.
		wp_clear_scheduled_hook( Cleanup::CRON_HOOK );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Cleanup::CRON_HOOK );
		Cleanup::register();

		$this->assertSame( 'daily', wp_get_schedule( Cleanup::CRON_HOOK ) );
		$this->assertCount(
			1,
			array_filter(
				_get_cron_array(),
				static function ( $events ) {
					return isset( $events[ Cleanup::CRON_HOOK ] );
				}
			)
		);

		$expired = $this->code( time() );
		$live    = $this->code( time() + 120 );
		do_action( Cleanup::CRON_HOOK );
		$this->assertSame( array( (string) $live ), $this->ids( Schema::codes_table() ) );
		$this->assertNotSame( $expired, $live );

		Cleanup::unregister();
		$this->assertFalse( wp_next_scheduled( Cleanup::CRON_HOOK ) );
	}
}
