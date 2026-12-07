<?php
/**
 * Dynamic client registration: public-client metadata validation, opaque identifiers and the bounded
 * unused-client pool.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Registration;
use ShapedKit\Oauth\Schema;

/**
 * Runs inside real WordPress.
 */
final class OauthRegistrationIntegrationTest extends WP_UnitTestCase {

	const NOW = 1700000000;

	/**
	 * Install the site-local OAuth tables.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		$this->release_lock();
	}

	/**
	 * Remove test rows and the registration mutex.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->release_lock();
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Release the mutex if a test was interrupted after registration acquired it.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		if ( class_exists( '\WP_Upgrader', false ) ) {
			\WP_Upgrader::release_lock( Registration::LOCK_NAME );
		}
	}

	/**
	 * Register valid metadata.
	 *
	 * @param array $overrides Metadata overrides.
	 * @param array $remove    Metadata keys to omit.
	 * @return array|WP_Error
	 */
	private function register( array $overrides = array(), array $remove = array() ) {
		$metadata = array_merge(
			array(
				'client_name'                => 'Example App',
				'redirect_uris'              => array( 'https://app.example/callback' ),
				'token_endpoint_auth_method' => 'none',
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
			),
			$overrides
		);

		foreach ( $remove as $key ) {
			unset( $metadata[ $key ] );
		}

		return Registration::register(
			$metadata,
			self::NOW
		);
	}

	/**
	 * Count rows in the current site's client table.
	 *
	 * @return int
	 */
	private function client_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test count against a constant table helper.
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients_table() );
	}

	/**
	 * Insert a controlled DCR fixture.
	 *
	 * @param string $id      Client id.
	 * @param int    $created Created time.
	 * @param array  $extra   Column overrides.
	 * @return void
	 */
	private function fixture( string $id, int $created, array $extra = array() ): void {
		global $wpdb;

		$row = array_merge(
			array(
				'client_id_hash' => hash( 'sha256', $id ),
				'client_id'      => $id,
				'client_name'    => 'Fixture',
				'type'           => Clients::TYPE_DCR,
				'redirect_uris'  => wp_json_encode( array( 'https://fixture.example/callback' ) ),
				'created_at'     => $created,
			),
			$extra
		);

		$wpdb->insert( Schema::clients_table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Controlled fixture.
	}

	/**
	 * A valid registration returns an opaque id and the server's substituted public-client metadata.
	 *
	 * @return void
	 */
	public function test_valid_registration_returns_opaque_id_and_refresh_support(): void {
		$result = $this->register( array( 'grant_types' => array( 'authorization_code' ) ) );

		$this->assertIsArray( $result );
		$this->assertMatchesRegularExpression( '/^skc_[a-f0-9]{64}$/D', $result['client_id'] );
		$this->assertSame( self::NOW, $result['client_id_issued_at'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $result['grant_types'] );
		$this->assertSame( array( 'code' ), $result['response_types'] );
		$this->assertSame( 'none', $result['token_endpoint_auth_method'] );
		$this->assertSame( 1, $this->client_count() );
	}

	/**
	 * RFC defaults are accepted, while unsupported requested values are dropped and authorization code remains required.
	 *
	 * @return void
	 */
	public function test_grant_and_response_defaults_and_unsupported_values(): void {
		$result = $this->register(
			array(
				'grant_types'    => array( 'authorization_code', 'urn:example:unsupported' ),
				'response_types' => array( 'code', 'token' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $result['grant_types'] );
		$this->assertSame( array( 'code' ), $result['response_types'] );

		$defaults = $this->register( array(), array( 'grant_types', 'response_types' ) );
		$this->assertIsArray( $defaults );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $defaults['grant_types'] );
		$this->assertSame( array( 'code' ), $defaults['response_types'] );

		$response_token = $this->register( array( 'response_types' => array( 'token' ) ) );
		$this->assertWPError( $response_token );
		$this->assertSame( 'invalid_client_metadata', $response_token->get_error_code() );

		$refresh_only = $this->register( array( 'grant_types' => array( 'refresh_token' ) ) );
		$this->assertWPError( $refresh_only );
		$this->assertSame( 'invalid_client_metadata', $refresh_only->get_error_code() );
	}

	/**
	 * Auth method is required and only public clients are accepted.
	 *
	 * @return void
	 */
	public function test_auth_method_is_required_and_must_be_none(): void {
		$missing = $this->register( array(), array( 'token_endpoint_auth_method' ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'invalid_client_metadata', $missing->get_error_code() );

		$secret = $this->register( array( 'token_endpoint_auth_method' => 'client_secret_basic' ) );
		$this->assertWPError( $secret );
		$this->assertSame( 'invalid_client_metadata', $secret->get_error_code() );
		$this->assertSame( 0, $this->client_count() );
	}

	/**
	 * An explicit null is a present field of the wrong type, not an omitted one (E304): RFC 7591 defaults
	 * apply only to absent members.
	 *
	 * @return void
	 */
	public function test_explicit_null_fields_are_refused(): void {
		foreach ( array( 'token_endpoint_auth_method', 'grant_types', 'response_types' ) as $key ) {
			$result = $this->register( array( $key => null ) );
			$this->assertWPError( $result, $key );
			$this->assertSame( 'invalid_client_metadata', $result->get_error_code(), $key );
		}

		$this->assertSame( 0, $this->client_count() );
	}

	/**
	 * Redirect fields must be bounded, scalar, valid and unique, with no writes on refusal.
	 *
	 * @return void
	 */
	public function test_redirect_validation_refuses_arrays_oversize_and_duplicates(): void {
		$cases = array(
			array( 'redirect_uris' => array( array( 'https://app.example/callback' ) ) ),
			array( 'redirect_uris' => array( 'https://' . str_repeat( 'a', 505 ) . '.example/callback' ) ),
			array( 'redirect_uris' => array( 'https://app.example/callback', 'https://app.example/callback' ) ),
			array( 'redirect_uris' => array( 'https://app.example/callback#fragment' ) ),
		);

		$ten = array();
		for ( $i = 0; $i < Registration::REDIRECT_MAX; $i++ ) {
			$ten[] = 'https://app' . $i . '.example/callback';
		}
		$this->assertIsArray( $this->register( array( 'redirect_uris' => $ten ) ) );

		$eleven   = $ten;
		$eleven[] = 'https://app10.example/callback';
		$too_many = $this->register( array( 'redirect_uris' => $eleven ) );
		$this->assertWPError( $too_many );
		$this->assertSame( 'invalid_client_metadata', $too_many->get_error_code() );
		$this->assertSame( 1, $this->client_count() );
		$this->tear_down_rows();

		foreach ( $cases as $case ) {
			$result = $this->register( $case );
			$this->assertWPError( $result );
			$this->assertContains( $result->get_error_code(), array( 'invalid_redirect_uri', 'invalid_client_metadata' ) );
			$this->assertSame( 0, $this->client_count() );
		}
	}

	/**
	 * Remove rows created by a subcase without dropping the installed schema.
	 *
	 * @return void
	 */
	private function tear_down_rows(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test cleanup in the site-local tables.
		$wpdb->query( 'DELETE FROM ' . Schema::clients_table() );
	}

	/**
	 * Control and format characters are removed before the name is stored and an empty name falls back to the host.
	 *
	 * @return void
	 */
	public function test_client_name_is_cleaned_and_has_a_host_fallback(): void {
		$result = $this->register( array( 'client_name' => "Safe\u{202e}\u{200b} App" ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'Safe App', $result['client_name'] );

		$fallback = $this->register( array( 'client_name' => "\u{202e}\u{200b}" ) );
		$this->assertIsArray( $fallback );
		$this->assertSame( 'app.example', $fallback['client_name'] );
	}

	/**
	 * A full pool evicts the oldest unused client only after the ten-minute age barrier.
	 *
	 * @return void
	 */
	public function test_full_pool_evicts_oldest_unused_client(): void {
		$this->fixture( 'oldest', self::NOW - Registration::EVICT_AFTER - 1 );

		for ( $i = 1; $i < Registration::UNUSED_MAX; $i++ ) {
			$this->fixture( 'client-' . $i, self::NOW - 1 );
		}

		$result = $this->register();

		$this->assertIsArray( $result );
		$this->assertSame( Registration::UNUSED_MAX, $this->client_count() );
		$this->assertSame( 0, $this->row_count( 'oldest' ) );
	}

	/**
	 * A full pool with no evictable client is a live flood and returns a retry delay.
	 *
	 * @return void
	 */
	public function test_full_young_pool_returns_429_with_retry_after(): void {
		for ( $i = 0; $i < Registration::UNUSED_MAX; $i++ ) {
			$this->fixture( 'young-' . $i, self::NOW - 1 );
		}

		$result = $this->register();

		$this->assertWPError( $result );
		$this->assertSame( 'temporarily_unavailable', $result->get_error_code() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
		$this->assertSame( Registration::EVICT_AFTER - 1, $result->get_error_data()['retry_after'] );
		$this->assertSame( Registration::UNUSED_MAX, $this->client_count() );
	}

	/**
	 * Authorized or pending clients never count as evictable unused registrations.
	 *
	 * @return void
	 */
	public function test_clients_used_by_a_grant_are_not_evicted(): void {
		global $wpdb;

		$this->fixture( 'protected', self::NOW - Registration::EVICT_AFTER - 100 );
		$this->fixture( 'pending-client', self::NOW - Registration::EVICT_AFTER - 100 );
		$this->fixture(
			'authorized-client',
			self::NOW - Registration::EVICT_AFTER - 100,
			array( 'last_authorized_at' => self::NOW - 50 )
		);

		for ( $i = 1; $i <= Registration::UNUSED_MAX; $i++ ) {
			$this->fixture( 'unused-' . $i, self::NOW - Registration::EVICT_AFTER - 10 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled fixture.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'  => 'protected',
				'pending_id' => 'pending-protected',
				'created_at' => self::NOW - 20,
			),
			array( '%s', '%s', '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled fixture.
		$wpdb->insert(
			Schema::pending_table(),
			array(
				'id'             => 'pending-protected',
				'client_id'      => 'pending-client',
				'user_id'        => 7,
				'redirect_uri'   => 'https://fixture.example/callback',
				'resource'       => 'https://site.example/wp-json/demo/mcp',
				'code_challenge' => str_repeat( 'a', 43 ),
				'status'         => 'pending',
				'created_at'     => self::NOW - 20,
				'expires_at'     => self::NOW + 580,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d' )
		);

		$result = $this->register();

		$this->assertIsArray( $result );
		$this->assertSame( 1, $this->row_count( 'protected' ) );
		$this->assertSame( 1, $this->row_count( 'pending-client' ) );
		$this->assertSame( 1, $this->row_count( 'authorized-client' ) );
		$this->assertSame( 0, $this->row_count( 'unused-1' ) );
	}

	/**
	 * A grant or pending row does not consume the unused-client cap.
	 *
	 * @return void
	 */
	public function test_used_clients_do_not_fill_unused_cap(): void {
		global $wpdb;

		for ( $i = 1; $i <= Registration::UNUSED_MAX - 1; $i++ ) {
			$this->fixture( 'available-' . $i, self::NOW - Registration::EVICT_AFTER - 10 );
		}
		$this->fixture( 'grant-client', self::NOW - Registration::EVICT_AFTER - 20 );
		$this->fixture( 'pending-client', self::NOW - Registration::EVICT_AFTER - 20 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled fixture.
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'  => 'grant-client',
				'created_at' => self::NOW - 20,
			),
			array( '%s', '%d' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled fixture.
		$wpdb->insert(
			Schema::pending_table(),
			array(
				'id'             => 'pending-used',
				'client_id'      => 'pending-client',
				'user_id'        => 7,
				'redirect_uri'   => 'https://fixture.example/callback',
				'resource'       => 'https://site.example/wp-json/demo/mcp',
				'code_challenge' => str_repeat( 'a', 43 ),
				'status'         => 'pending',
				'created_at'     => self::NOW - 20,
				'expires_at'     => self::NOW + 580,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d' )
		);

		$result = $this->register();

		$this->assertIsArray( $result );
		$this->assertSame( 1, $this->row_count( 'available-1' ) );
	}

	/**
	 * The exact ten-minute boundary is evictable.
	 *
	 * @return void
	 */
	public function test_exact_eviction_cutoff_is_included(): void {
		$this->fixture( 'exact-cutoff', self::NOW - Registration::EVICT_AFTER );
		for ( $i = 1; $i < Registration::UNUSED_MAX; $i++ ) {
			$this->fixture( 'cutoff-' . $i, self::NOW - 1 );
		}

		$this->assertIsArray( $this->register() );
		$this->assertSame( 0, $this->row_count( 'exact-cutoff' ) );
	}

	/**
	 * A concurrent registration is refused while the registration mutex is held.
	 *
	 * @return void
	 */
	public function test_registration_mutex_returns_429(): void {
		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$this->assertTrue( \WP_Upgrader::create_lock( Registration::LOCK_NAME, Registration::LOCK_TIMEOUT ) );

		try {
			$result = $this->register();
			$this->assertWPError( $result );
			$this->assertSame( 429, $result->get_error_data()['status'] );
			$this->assertNotFalse( get_option( Registration::LOCK_NAME . '.lock', false ) );
			$this->assertSame( 0, $this->client_count() );
		} finally {
			\WP_Upgrader::release_lock( Registration::LOCK_NAME );
		}
	}

	/**
	 * A lock released by the other request during the wait is acquired on a later attempt.
	 *
	 * The first failed attempt reads the lock through get_option() (class-wp-upgrader.php:1088-1110);
	 * the filter (option.php:256) deletes the row there, as a finished concurrent registration would.
	 *
	 * @return void
	 */
	public function test_registration_waits_for_a_released_lock(): void {
		global $wpdb;

		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$lock_option = Registration::LOCK_NAME . '.lock';
		$this->assertTrue( \WP_Upgrader::create_lock( Registration::LOCK_NAME, Registration::LOCK_TIMEOUT ) );

		$released = 0;
		$release  = static function ( $value ) use ( $wpdb, $lock_option, &$released ) {
			if ( 0 === $released ) {
				++$released;
				$wpdb->delete( $wpdb->options, array( 'option_name' => $lock_option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates the other request's release.
				wp_cache_delete( $lock_option, 'options' );
			}

			return $value;
		};
		add_filter( 'option_' . $lock_option, $release );

		try {
			$result = $this->register();
		} finally {
			remove_filter( 'option_' . $lock_option, $release );
		}

		$this->assertSame( 1, $released );
		$this->assertIsArray( $result );
		$this->assertSame( 1, $this->client_count() );
		$this->assertFalse( get_option( $lock_option, false ) );
	}

	/**
	 * Count a client id without exposing values through a query helper.
	 *
	 * @param string $id Client id.
	 * @return int
	 */
	private function row_count( string $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant table helper and prepared value.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . ' WHERE client_id = %s', $id ) );
	}
}
