<?php
/**
 * Events that end OAuth connections, run through the real core functions: deleting a user, removing one
 * from a site, a password change or reset, and switching OAuth off. Each must revoke exactly the right
 * grants and nothing else; a login that only upgrades the stored hash must revoke nothing.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Lifecycle;
use ShapedKit\Oauth\Schema;

/**
 * Runs against the real test database.
 */
final class OauthRevocationEventsIntegrationTest extends WP_UnitTestCase {

	const PASSWORD = 'old-pass-0123456789';

	/**
	 * Fresh tables and hooks for each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		Lifecycle::register();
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
	 * Insert a grant for a user and return its id.
	 *
	 * @param int   $user_id   User id.
	 * @param array $overrides Column values to change.
	 * @return int
	 */
	private function grant( int $user_id, array $overrides = array() ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::grants_table(),
			array_merge(
				array(
					'client_id'    => 'https://client.example/meta.json',
					'client_name'  => 'Client',
					'user_id'      => $user_id,
					'resource'     => 'https://site.example/wp-json/demo/mcp',
					'scope'        => 'mcp',
					'pending_id'   => wp_generate_password( 20, false ),
					'created_at'   => 1700000000,
					'activated_at' => 1700000010,
				),
				$overrides
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * A grant's revoked_at, as stored.
	 *
	 * @param int $grant_id Grant id.
	 * @return string|null
	 */
	private function revoked_at( int $grant_id ) {
		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return $wpdb->get_var( $wpdb->prepare( "SELECT revoked_at FROM {$grants} WHERE id = %d", $grant_id ) );
	}

	/**
	 * Which of these grants are still live?
	 *
	 * @param int[] $grant_ids Grant ids.
	 * @return bool[]
	 */
	private function live( array $grant_ids ): array {
		return array_map(
			function ( $id ) {
				return null === $this->revoked_at( $id );
			},
			$grant_ids
		);
	}

	/**
	 * A user with a known password.
	 *
	 * @return int
	 */
	private function user(): int {
		return self::factory()->user->create(
			array(
				'role'      => 'administrator',
				'user_pass' => self::PASSWORD,
			)
		);
	}

	/**
	 * Deleting a user revokes all of that user's grants, activated or not, and no one else's. A grant
	 * already revoked keeps its time.
	 *
	 * @return void
	 */
	public function test_deleting_a_user_revokes_only_their_grants(): void {
		$gone  = $this->user();
		$other = $this->user();

		$active  = $this->grant( $gone );
		$waiting = $this->grant( $gone, array( 'activated_at' => null ) );
		$earlier = $this->grant( $gone, array( 'revoked_at' => 5 ) );
		$kept    = $this->grant( $other );

		wp_delete_user( $gone );

		$this->assertSame( array( false, false, true ), $this->live( array( $active, $waiting, $kept ) ) );
		$this->assertSame( '5', $this->revoked_at( $earlier ) );
	}

	/**
	 * On a network, removing a user from one site revokes the grants on that site only, and a network
	 * delete reaches every site of the user.
	 *
	 * @return void
	 */
	public function test_removing_a_user_from_a_site_revokes_that_site_only(): void {
		if ( ! is_multisite() ) {
			$this->assertFalse( function_exists( 'remove_user_from_blog' ), 'removing from a site exists only on a network' );
			return;
		}

		$user  = $this->user();
		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $user, 'administrator' );
		$here = $this->grant( $user );

		switch_to_blog( $other );
		Schema::install();
		$there = $this->grant( $user );
		restore_current_blog();

		remove_user_from_blog( $user, $other );

		$this->assertSame( array( true ), $this->live( array( $here ) ) );
		switch_to_blog( $other );
		$this->assertSame( array( false ), $this->live( array( $there ) ) );
		$again = $this->grant( $user );
		restore_current_blog();

		add_user_to_blog( $other, $user, 'administrator' );
		wpmu_delete_user( $user );

		$this->assertSame( array( false ), $this->live( array( $here ) ) );
		switch_to_blog( $other );
		$this->assertSame( array( false ), $this->live( array( $again ) ) );
		Schema::drop();
		restore_current_blog();
	}

	/**
	 * A real password change revokes the user's grants, from the profile path and from
	 * wp_set_password(), and leaves other users' grants alone.
	 *
	 * @return void
	 */
	public function test_a_password_change_revokes_the_users_grants(): void {
		$user  = $this->user();
		$other = $this->user();
		$kept  = $this->grant( $other );

		$first = $this->grant( $user );
		wp_update_user(
			array(
				'ID'        => $user,
				'user_pass' => 'new-pass-0123456789',
			)
		);
		$this->assertSame( array( false, true ), $this->live( array( $first, $kept ) ) );

		$second = $this->grant( $user );
		wp_set_password( 'third-pass-0123456789', $user );
		$this->assertSame( array( false, true ), $this->live( array( $second, $kept ) ) );
	}

	/**
	 * Setting the same password again is not a change: not from the profile, not from wp_set_password(),
	 * and not when a login upgrades the stored hash. Creating a user revokes nothing.
	 *
	 * @return void
	 */
	public function test_the_same_password_keeps_the_grants(): void {
		global $wpdb;

		$user  = $this->user();
		$grant = $this->grant( $user );

		wp_update_user(
			array(
				'ID'        => $user,
				'user_pass' => self::PASSWORD,
			)
		);
		wp_set_password( self::PASSWORD, $user );

		// An old portable hash makes the next login rehash the password (wp-includes/user.php:224-226).
		require_once ABSPATH . WPINC . '/class-phpass.php';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture: store an old hash as a site upgraded from before 6.8 would have.
		$wpdb->update( $wpdb->users, array( 'user_pass' => ( new PasswordHash( 8, true ) )->HashPassword( self::PASSWORD ) ), array( 'ID' => $user ) );
		clean_user_cache( $user );
		$login = get_userdata( $user )->user_login;

		$this->assertInstanceOf( WP_User::class, wp_authenticate( $login, self::PASSWORD ) );
		$this->assertStringStartsNotWith( '$P$', get_userdata( $user )->user_pass, 'the login must have rehashed' );

		$this->user();

		$this->assertSame( array( true ), $this->live( array( $grant ) ) );

		// The slow hash check runs only for a user with a live grant (a bulk import stays fast).
		$checks = 0;
		$count  = static function ( $check ) use ( &$checks ) {
			++$checks;
			return $check;
		};
		add_filter( 'check_password', $count );
		wp_set_password( 'new-pass-0123456789', $this->user() );
		$with_grant = $checks;
		wp_set_password( self::PASSWORD, $user );
		remove_filter( 'check_password', $count );

		$this->assertSame( array( 0, 1 ), array( $with_grant, $checks ) );
	}

	/**
	 * A reset revokes. So does the reset action alone and a password action without the old user (a
	 * replaced wp_set_password() that passes two arguments), because neither can be checked.
	 *
	 * @return void
	 */
	public function test_a_reset_revokes_the_users_grants(): void {
		$user = $this->user();

		$first = $this->grant( $user );
		reset_password( get_userdata( $user ), 'reset-pass-0123456789' );
		$this->assertSame( array( false ), $this->live( array( $first ) ) );

		$second = $this->grant( $user );
		do_action( 'after_password_reset', get_userdata( $user ), 'x' );
		Lifecycle::on_password_reset( 'not a user' );
		$this->assertSame( array( false ), $this->live( array( $second ) ) );

		$third = $this->grant( $user );
		do_action( 'wp_set_password', 'reset-pass-0123456789', $user );
		$this->assertSame( array( false ), $this->live( array( $third ) ) );

		$fourth = $this->grant( $user );
		do_action( 'wp_set_password', array( 'reset-pass-0123456789' ), $user, get_userdata( $user ) );
		$this->assertSame( array( false ), $this->live( array( $fourth ) ) );
	}

	/**
	 * Switching OAuth off revokes every grant on the site (D-O12); switching on again restores nothing
	 * and revokes nothing. Any value other than "1" is off, and so is deleting the option.
	 *
	 * @return void
	 */
	public function test_switching_off_revokes_every_grant(): void {
		$a = $this->user();
		$b = $this->user();

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$first   = array( $this->grant( $a ), $this->grant( $b ) );
		$earlier = $this->grant( $a, array( 'revoked_at' => 5 ) );

		update_option( Endpoint::OPTION_ENABLED, '0' );
		$this->assertSame( array( false, false ), $this->live( $first ) );
		$this->assertSame( '5', $this->revoked_at( $earlier ) );

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$this->assertSame( array( false, false ), $this->live( $first ) );
		$second = $this->grant( $a );
		update_option( Endpoint::OPTION_ENABLED, 1 );
		$this->assertSame( array( true ), $this->live( array( $second ) ) );

		update_option( Endpoint::OPTION_ENABLED, 'yes' );
		$this->assertSame( array( false ), $this->live( array( $second ) ) );

		$third = $this->grant( $b );
		update_option( Endpoint::OPTION_ENABLED, 1 );
		$this->assertSame( array( true ), $this->live( array( $third ) ) );
		delete_option( Endpoint::OPTION_ENABLED );
		$this->assertSame( array( false ), $this->live( array( $third ) ) );
	}

	/**
	 * On a site without the OAuth tables every event passes quietly: no query on a missing table.
	 *
	 * @return void
	 */
	public function test_a_site_without_the_tables_is_left_alone(): void {
		global $wpdb;

		$user = $this->user();
		$this->grant( $user );
		Schema::drop();

		$queries = array();
		$count   = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, Schema::grants_table() ) ) {
				$queries[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $count );

		wp_set_password( 'new-pass-0123456789', $user );
		update_option( Endpoint::OPTION_ENABLED, '0' );
		wp_delete_user( $user );

		remove_filter( 'query', $count );

		$this->assertSame( array(), $queries );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertTrue( Lifecycle::revoke_user( $user ) );
		$this->assertTrue( Lifecycle::revoke_all() );
	}

	/**
	 * A database failure is reported, and a failed "any live grant?" check still tries the revoke.
	 *
	 * @return void
	 */
	public function test_a_database_failure(): void {
		global $wpdb;

		$user   = $this->user();
		$grant  = $this->grant( $user );
		$grants = Schema::grants_table();

		$break = static function ( $query ) use ( $grants ) {
			return str_replace( "UPDATE {$grants}", 'UPDATE shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$results  = array( Lifecycle::revoke_user( $user ), Lifecycle::revoke_all() );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( array( false, false ), $results );
		$this->assertSame( array( true ), $this->live( array( $grant ) ) );

		$break = static function ( $query ) use ( $grants ) {
			return str_replace( "FROM {$grants}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		wp_set_password( 'new-pass-0123456789', $user );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( array( false ), $this->live( array( $grant ) ) );
		$this->assertTrue( Lifecycle::revoke_user( $user ) );
	}
}
