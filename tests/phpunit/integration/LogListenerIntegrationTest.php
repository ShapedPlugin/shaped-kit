<?php
/**
 * LogListener integration tests: logging tool calls, argument privacy, and Application Password capture.
 *
 * @package ShapedKit
 */

use ShapedKit\Audit\LogListener;
use ShapedKit\Audit\LogTable;

/**
 * Real WordPress integration tests for MCP audit log ingestion.
 */
final class LogListenerIntegrationTest extends WP_UnitTestCase {

	/**
	 * Clean up table, options, and in-memory listener state.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		LogTable::drop();
		LogListener::reset_state();
		parent::tear_down();
	}

	/**
	 * Ensure table exists before each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		LogTable::install();
		LogListener::reset_state();
	}

	/**
	 * Verify that valid tool telemetry is inserted with argument keys only (values stripped).
	 *
	 * @return void
	 */
	public function test_logs_tool_call_with_argument_keys_only(): void {
		global $wpdb;

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$logged = LogListener::on_tool_called(
			array(
				'product'     => 'location-weather',
				'ability'     => 'location-weather/get-weather-template',
				'outcome'     => 'ok',
				'duration_ms' => 42,
				'arguments'   => array(
					'id'            => 123,
					'secret_key'    => 'my_secret_token_never_log_this',
					'customer_name' => 'Alice',
				),
			)
		);

		$this->assertTrue( $logged );

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertNotNull( $row );
		$this->assertSame( 'location-weather', $row->product );
		$this->assertSame( 'location-weather/get-weather-template', $row->ability );
		$this->assertSame( 'ok', $row->outcome );
		$this->assertSame( (string) $user_id, (string) $row->user_id );
		$this->assertSame( '42', (string) $row->duration_ms );

		// Critical Privacy Guard: Verify argument keys ONLY.
		$keys = json_decode( $row->argument_keys, true );
		$this->assertSame( array( 'id', 'secret_key', 'customer_name' ), $keys );
		$this->assertStringNotContainsString( 'my_secret_token_never_log_this', $row->argument_keys );
		$this->assertStringNotContainsString( 'Alice', $row->argument_keys );
	}

	/**
	 * Overlong ability / many argument keys are clamped so the insert still succeeds.
	 */
	public function test_bounds_overlong_fields_and_argument_keys(): void {
		global $wpdb;

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$many_keys = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$many_keys[ 'key_' . $i . '_' . str_repeat( 'x', 80 ) ] = 'value';
		}

		$logged = LogListener::on_tool_called(
			array(
				'product'     => str_repeat( 'p', 80 ),
				'ability'     => str_repeat( 'a', 200 ),
				'outcome'     => 'ok',
				'duration_ms' => 1,
				'arguments'   => $many_keys,
			)
		);

		$this->assertTrue( $logged );

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertSame( 64, strlen( $row->product ) );
		$this->assertSame( 128, strlen( $row->ability ) );
		$keys = json_decode( $row->argument_keys, true );
		$this->assertIsArray( $keys );
		$this->assertLessThanOrEqual( LogListener::MAX_ARGUMENT_KEYS + 1, count( $keys ) );
		$this->assertContains( '__truncated', $keys );
	}

	/**
	 * Verify that application_password_did_authenticate populates the app_password_name attribution.
	 *
	 * @return void
	 */
	public function test_captures_application_password_attribution(): void {
		global $wpdb;

		$user = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user->ID );

		// Simulate core's application_password_did_authenticate hook.
		do_action(
			'application_password_did_authenticate',
			$user,
			array(
				'name' => 'Claude Code on MacBook',
				'uuid' => 'abcd-1234-efgh',
			)
		);

		$this->assertSame( 'App password: Claude Code on MacBook', LogListener::get_current_app_password_name() );

		// Now trigger tool call action.
		do_action(
			'shaped_kit/mcp_tool_called',
			array(
				'product'     => 'real-testimonials',
				'ability'     => 'real-testimonials/get-context',
				'outcome'     => 'ok',
				'duration_ms' => 15,
			)
		);

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertNotNull( $row );
		$this->assertSame( 'real-testimonials', $row->product );
		$this->assertSame( 'App password: Claude Code on MacBook', $row->app_password_name );
	}

	/**
	 * PRD E334: an Application Password cannot be named to pass for an OAuth connection. Every name gets the
	 * prefix, so a look-alike letter from another script (Cyrillic "О") or a hidden character cannot get past
	 * a pattern, and a name too long for the column is clipped after the prefix.
	 *
	 * @return void
	 */
	public function test_an_app_password_cannot_pass_for_oauth(): void {
		$user  = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		$cases = array(
			'OAuth: Claude'          => 'App password: OAuth: Claude',
			'oauth claude'           => 'App password: oauth claude',
			"O\u{200B}Auth : Claude" => "App password: O\u{200B}Auth : Claude",
			' O Auth: Claude'        => 'App password: O Auth: Claude',
			"\u{041E}Auth: Claude"   => "App password: \u{041E}Auth: Claude",
			'Claude OAuth: helper'   => 'App password: Claude OAuth: helper',
			'Claude Desktop'         => 'App password: Claude Desktop',
			str_repeat( 'x', 300 )   => 'App password: ' . str_repeat( 'x', 255 - strlen( 'App password: ' ) ),
		);

		foreach ( $cases as $name => $stored ) {
			LogListener::reset_state();
			do_action( 'application_password_did_authenticate', $user, array( 'name' => $name ) );
			$this->assertSame( $stored, LogListener::get_current_app_password_name(), $name );
		}
	}

	/**
	 * Verify that OAuth attribution uses the client name and stores no credential material.
	 *
	 * @return void
	 */
	public function test_captures_oauth_attribution_with_the_required_label(): void {
		global $wpdb;

		LogListener::on_oauth_authenticated( "Example App\nBearer secret" );
		$this->assertSame( 'OAuth: Example App Bearer secret', LogListener::get_current_app_password_name() );

		$this->assertTrue(
			LogListener::on_tool_called(
				array(
					'product' => 'location-weather',
					'ability' => 'location-weather/get-context',
					'outcome' => 'ok',
				)
			)
		);

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the latest audit row.
		$row = $wpdb->get_row( "SELECT app_password_name FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertSame( 'OAuth: Example App Bearer secret', $row->app_password_name );
		$this->assertStringNotContainsString( 'skat_', $row->app_password_name );
	}

	/**
	 * Verify OAuth security events use the existing audit shape and do not store identifier values.
	 *
	 * @return void
	 */
	public function test_logs_an_oauth_security_event_with_safe_fields_only(): void {
		global $wpdb;

		$this->assertTrue(
			LogListener::on_oauth_event(
				array(
					'event'         => 'connection_approved',
					'client_name'   => 'Example App',
					'user_id'       => 42,
					'argument_keys' => array( 'client_id', 'grant_id', 'access_token' ),
					'error_id'      => 'none',
				)
			)
		);

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the latest audit row.
		$row = $wpdb->get_row( "SELECT product, ability, outcome, user_id, app_password_name, argument_keys, error_id FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertSame( 'oauth', $row->product );
		$this->assertSame( 'oauth/connection_approved', $row->ability );
		$this->assertSame( 'ok', $row->outcome );
		$this->assertSame( '42', (string) $row->user_id );
		$this->assertSame( 'OAuth: Example App', $row->app_password_name );
		$this->assertSame( '["client_id","grant_id","access_token"]', $row->argument_keys );
		$this->assertSame( 'none', $row->error_id );
		$this->assertFalse( LogListener::on_oauth_event( array( 'event' => 'unknown_event' ) ) );
	}

	/**
	 * Verify that missing required fields fail closed without inserting bad rows.
	 *
	 * @return void
	 */
	public function test_rejects_malformed_payload(): void {
		global $wpdb;

		$this->assertFalse( LogListener::on_tool_called( 'not an array' ) );
		$this->assertFalse( LogListener::on_tool_called( array() ) );
		$this->assertFalse( LogListener::on_tool_called( array( 'product' => 'location-weather' ) ) ); // Missing ability.
		$this->assertFalse( LogListener::on_tool_called( array( 'ability' => 'location-weather/test' ) ) ); // Missing product.

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$this->assertSame( '0', (string) $count );
	}

	/**
	 * A cut never ends inside a multibyte character. A byte cut makes wpdb refuse the whole row
	 * (process_fields() / strip_invalid_text()), so the call would be lost from the log without a word.
	 */
	public function test_a_multibyte_name_longer_than_its_column_is_cut_on_a_character_and_still_logged(): void {
		global $wpdb;

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$name   = 'a' . str_repeat( "\u{0995}", 300 );
		$logged = LogListener::on_tool_called(
			array(
				'product'           => 'probe',
				'ability'           => 'xy/' . str_repeat( "\u{00e9}", 200 ),
				'outcome'           => 'ok',
				'duration_ms'       => 1,
				'app_password_name' => $name,
				'arguments'         => array( 'a' . str_repeat( "\u{00e9}", 80 ) => 1 ),
			)
		);

		$this->assertTrue( $logged );

		$table = LogTable::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertSame( mb_substr( $name, 0, 255 ), $row->app_password_name );
		$this->assertSame( 128, mb_strlen( $row->ability ) );
		$keys = json_decode( $row->argument_keys, true );
		$this->assertSame( 64, mb_strlen( $keys[0] ) );
		$this->assertTrue( mb_check_encoding( $keys[0], 'UTF-8' ) );
		$this->assertContains( '__truncated', $keys );
	}
}
