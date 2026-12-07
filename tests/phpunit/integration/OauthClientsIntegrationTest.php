<?php
/**
 * OAuth clients: lookup, redirect URI matching and the name the consent page shows (plan section 7,
 * "Redirects" and "Client name").
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;

/**
 * Runs against the real test database.
 */
final class OauthClientsIntegrationTest extends WP_UnitTestCase {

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
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Insert a client row.
	 *
	 * @param string $client_id Client id.
	 * @param array  $uris      Redirect URIs, stored as JSON.
	 * @param array  $overrides Column values to change.
	 * @return void
	 */
	private function client( string $client_id, array $uris, array $overrides = array() ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array_merge(
				array(
					'client_id_hash' => hash( 'sha256', $client_id ),
					'client_id'      => $client_id,
					'client_name'    => 'Client',
					'type'           => Clients::TYPE_DCR,
					'redirect_uris'  => wp_json_encode( $uris ),
					'created_at'     => self::NOW - 100,
				),
				$overrides
			)
		);
	}

	/**
	 * A registered client is found with its redirect URIs.
	 *
	 * @return void
	 */
	public function test_a_registered_client_is_found(): void {
		$this->client( 'abc123', array( 'https://app.example/cb' ), array( 'client_name' => 'App' ) );

		$this->assertSame(
			array(
				'client_id'     => 'abc123',
				'client_name'   => 'App',
				'type'          => 'dcr',
				'redirect_uris' => array( 'https://app.example/cb' ),
			),
			Clients::find( 'abc123', self::NOW )
		);
	}

	/**
	 * Unknown, empty and differently cased ids find nothing; an empty id runs no query.
	 *
	 * @return void
	 */
	public function test_unknown_ids_find_nothing(): void {
		global $wpdb;

		$this->client( 'abc123', array( 'https://app.example/cb' ) );

		$this->assertNull( Clients::find( 'nope', self::NOW ) );
		$this->assertNull( Clients::find( 'ABC123', self::NOW ) );

		$before = $wpdb->num_queries;
		$this->assertNull( Clients::find( '', self::NOW ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * The hash finds the row, but the stored id must equal the presented one exactly. A row whose hash
	 * collides with another id (planted here) is not returned for it.
	 *
	 * @return void
	 */
	public function test_the_stored_id_must_equal_the_presented_one(): void {
		$this->client( 'other-id', array( 'https://app.example/cb' ), array( 'client_id_hash' => hash( 'sha256', 'abc123' ) ) );

		$this->assertNull( Clients::find( 'abc123', self::NOW ) );
	}

	/**
	 * A metadata-document client counts only while its cached metadata is fresh; the boundary is exact.
	 *
	 * @return void
	 */
	public function test_a_metadata_client_needs_fresh_metadata(): void {
		$id = 'https://client.example/meta.json';
		$this->client(
			$id,
			array( 'https://client.example/cb' ),
			array(
				'type'                => Clients::TYPE_CIMD,
				'metadata_expires_at' => self::NOW + 1,
			)
		);

		$this->assertIsArray( Clients::find( $id, self::NOW ) );
		$this->assertNull( Clients::find( $id, self::NOW + 1 ) );

		$id = 'https://client.example/never.json';
		$this->client( $id, array( 'https://client.example/cb' ), array( 'type' => Clients::TYPE_CIMD ) );
		$this->assertNull( Clients::find( $id, self::NOW ) );
	}

	/**
	 * An unknown type, broken JSON or a list of only unusable URIs gives no client; unusable entries are
	 * dropped from a list that still has a good one.
	 *
	 * @return void
	 */
	public function test_bad_rows_give_no_client(): void {
		$this->client( 'type', array( 'https://app.example/cb' ), array( 'type' => 'other' ) );
		$this->client( 'json', array(), array( 'redirect_uris' => '{bad' ) );
		$this->client( 'empty', array() );
		$this->client( 'unusable', array( 'http://app.example/cb', 'https://a.example/#x', 7 ) );
		$this->client( 'mixed', array( 'myapp://cb', 'https://app.example/cb', array( 'x' ) ) );

		foreach ( array( 'type', 'json', 'empty', 'unusable' ) as $id ) {
			$this->assertNull( Clients::find( $id, self::NOW ), $id );
		}

		$this->assertSame( array( 'https://app.example/cb' ), Clients::find( 'mixed', self::NOW )['redirect_uris'] );
	}

	/**
	 * A database failure is a server error, never "unknown client".
	 *
	 * @return void
	 */
	public function test_a_database_failure_is_a_server_error(): void {
		global $wpdb;

		$this->client( 'abc123', array( 'https://app.example/cb' ) );
		$table = Schema::clients_table();
		$break = static function ( $query ) use ( $table ) {
			return str_replace( "FROM {$table}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();

		$result = Clients::find( 'abc123', self::NOW );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( Tokens::ERROR_SERVER, $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
	}

	/**
	 * Matching: exact, with scheme and host case ignored; any difference elsewhere is refused.
	 *
	 * @return void
	 */
	public function test_redirect_uri_must_match_exactly(): void {
		$client = array( 'redirect_uris' => array( 'https://app.example/cb?x=1' ) );

		$this->assertSame( 'https://app.example/cb?x=1', Clients::redirect_uri( $client, 'https://app.example/cb?x=1' ) );
		$this->assertSame( 'HTTPS://App.Example/cb?x=1', Clients::redirect_uri( $client, 'HTTPS://App.Example/cb?x=1' ) );

		$refused = array(
			'https://app.example/cb',
			'https://app.example/cb?x=1&y=2',
			'https://app.example/cb?x=2',
			'https://app.example/cb/?x=1',
			'https://app.example/CB?x=1',
			'https://app.example:8443/cb?x=1',
			'https://evil.example/cb?x=1',
			'https://app.example.evil.example/cb?x=1',
			'https://app.example/cb?x=1#',
			'http://app.example/cb?x=1',
		);

		foreach ( $refused as $uri ) {
			$this->assertNull( Clients::redirect_uri( $client, $uri ), $uri );
		}
	}

	/**
	 * A path with no slash and one with a slash are different URIs.
	 *
	 * @return void
	 */
	public function test_trailing_slash_matters(): void {
		$this->assertNull( Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example' ) ), 'https://app.example/' ) );
		$this->assertNull( Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example/' ) ), 'https://app.example' ) );
		$this->assertSame( 'https://app.example', Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example' ) ), 'https://app.example' ) );
	}

	/**
	 * Loopback: any port, but the same host, scheme and path. A public host's port is never ignored.
	 *
	 * @return void
	 */
	public function test_loopback_port_is_ignored_and_nothing_else(): void {
		$client = array( 'redirect_uris' => array( 'http://127.0.0.1/callback', 'http://[::1]:1/cb' ) );

		$this->assertSame( 'http://127.0.0.1:51004/callback', Clients::redirect_uri( $client, 'http://127.0.0.1:51004/callback' ) );
		$this->assertSame( 'http://[::1]:61023/cb', Clients::redirect_uri( $client, 'http://[::1]:61023/cb' ) );

		foreach ( array( 'http://127.0.0.1:51004/other', 'http://localhost:51004/callback', 'https://127.0.0.1:51004/callback', 'http://127.0.0.1:51004/callback?x=1' ) as $uri ) {
			$this->assertNull( Clients::redirect_uri( $client, $uri ), $uri );
		}
	}

	/**
	 * A missing redirect_uri is allowed only when the client registered exactly one; a presented URI
	 * that Params refuses never matches, even if the same string was stored.
	 *
	 * @return void
	 */
	public function test_missing_or_refused_redirect_uri(): void {
		$this->assertSame( 'https://app.example/cb', Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example/cb' ) ), '' ) );
		$this->assertNull( Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example/a', 'https://app.example/b' ) ), '' ) );
		$this->assertNull( Clients::redirect_uri( array( 'redirect_uris' => array( 'https://app.example/a\\b' ) ), 'https://app.example/a\\b' ) );
	}

	/**
	 * Name: control, format and bidi characters removed; spaces trimmed; 100 characters; host fallback.
	 *
	 * @return void
	 */
	public function test_display_name_is_cleaned(): void {
		$uri = 'https://App.Example/cb';

		$this->assertSame( 'Claude', Clients::display_name( 'Claude', $uri ) );
		$this->assertSame( 'evilClaude', Clients::display_name( "evil\u{202E}Claude", $uri ) );
		$this->assertSame( 'ab', Clients::display_name( "a\u{200B}b", $uri ) );
		$this->assertSame( 'ab', Clients::display_name( "a\u{2066}\u{2069}b", $uri ) );
		$this->assertSame( 'ab', Clients::display_name( "a\x00\n\r\tb\x7F", $uri ) );
		$this->assertSame( 'My App', Clients::display_name( " \u{00A0}My App\u{3000} ", $uri ) );
		$this->assertSame( 'Café 日本', Clients::display_name( 'Café 日本', $uri ) );

		$long = str_repeat( 'é', 150 );
		$this->assertSame( str_repeat( 'é', 100 ), Clients::display_name( $long, $uri ) );

		$this->assertSame( 'app.example', Clients::display_name( '', $uri ) );
		$this->assertSame( 'app.example', Clients::display_name( "\u{202E}\u{200B} ", $uri ) );
		$this->assertSame( 'app.example', Clients::display_name( "bad\xFFutf8", $uri ) );
		$this->assertSame( '[::1]', Clients::display_name( '', 'http://[::1]:5000/cb' ) );
	}
}
