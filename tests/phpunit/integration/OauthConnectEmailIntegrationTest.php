<?php
/**
 * The new-connection email sender (D-O11, PRD E337): content, recipient rules, opt-out, failure handling.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\ConnectEmail;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;

/**
 * Runs inside real WordPress; wp_mail() is caught on `pre_wp_mail`, so nothing is sent.
 */
final class OauthConnectEmailIntegrationTest extends WP_UnitTestCase {

	/**
	 * Messages wp_mail() was asked to send.
	 *
	 * @var array[]
	 */
	private $mail = array();

	/**
	 * Locale active while each message was built.
	 *
	 * @var string[]
	 */
	private $locales = array();

	/**
	 * Tables, a product named Demo, and a mail catcher.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		update_option( 'home', 'https://site.example' );
		update_option( 'blogname', 'Example Site' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	/**
	 * Remove the filters and tables.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'shaped_kit/products', array( $this, 'products' ) );
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * One switched-on product.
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
	 * Record a message instead of sending it.
	 *
	 * @param mixed $result Short-circuit value.
	 * @param array $atts   wp_mail() arguments.
	 * @return bool
	 */
	public function catch_mail( $result, $atts ): bool {
		$this->mail[]    = $atts;
		$this->locales[] = determine_locale();

		return true;
	}

	/**
	 * Insert an activated grant, and its client row.
	 *
	 * @param int    $user_id   User.
	 * @param string $client_id Client id.
	 * @param string $type      Client type.
	 * @param string $name      Client name stored on the grant.
	 * @return int Grant id.
	 */
	private function grant( int $user_id, string $client_id = 'skc_one', string $type = Clients::TYPE_DCR, string $name = 'Helper' ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture rows.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', $client_id ),
				'client_id'      => $client_id,
				'client_name'    => $name,
				'type'           => $type,
				'redirect_uris'  => wp_json_encode( array( 'https://app.example/cb' ) ),
				'created_at'     => time() - 30,
			)
		);
		$wpdb->insert(
			Schema::grants_table(),
			array(
				'client_id'           => $client_id,
				'client_name'         => $name,
				'user_id'             => $user_id,
				'resource'            => Endpoint::endpoint_url( 'demo' ),
				'scope'               => 'mcp',
				'pending_id'          => wp_generate_uuid4(),
				'created_at'          => 1700000000,
				'activated_at'        => 1700000000,
				'absolute_expires_at' => time() + 3600,
			)
		);
		// phpcs:enable

		return (int) $wpdb->insert_id;
	}

	/**
	 * A user with a real address.
	 *
	 * @param string $role Role.
	 * @return int
	 */
	private function user( string $role = 'administrator' ): int {
		return self::factory()->user->create(
			array(
				'role'       => $role,
				'user_email' => $role . '-' . wp_generate_password( 6, false ) . '@example.test',
			)
		);
	}

	/**
	 * The message for an administrator: quoted app name, return host, product, time, dashboard link; no
	 * token or client id.
	 *
	 * @return void
	 */
	public function test_an_administrator_gets_the_full_message(): void {
		$user  = $this->user();
		$grant = $this->grant( $user );

		$this->assertTrue( ConnectEmail::send( $grant, 'app.example' ) );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( get_userdata( $user )->user_email, $this->mail[0]['to'] );
		$this->assertSame( 'An app calling itself “Helper” was connected to Example Site', $this->mail[0]['subject'] );

		$body = $this->mail[0]['message'];
		$this->assertStringContainsString( 'Returns to: app.example', $body );
		$this->assertStringContainsString( 'Product: Demo', $body );
		$this->assertStringContainsString( 'Connected: ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1700000000 ), $body );
		$this->assertStringContainsString( 'Manage connected apps: ' . Endpoint::admin_url( 'admin.php?page=shaped-kit' ), $body );
		$this->assertStringContainsString( 'disconnect it there', $body );
		$this->assertStringNotContainsString( 'Published by', $body );
		$this->assertStringNotContainsString( 'skc_one', $body );
	}

	/**
	 * A user who cannot reach the connected-apps screen is told to ask an administrator, with no link.
	 *
	 * @return void
	 */
	public function test_a_non_administrator_is_sent_to_the_site_administrator(): void {
		$grant = $this->grant( $this->user( 'editor' ) );

		$this->assertTrue( ConnectEmail::send( $grant, 'app.example' ) );
		$body = $this->mail[0]['message'];
		$this->assertStringContainsString( 'ask your site administrator to disconnect it', $body );
		$this->assertStringNotContainsString( 'admin.php', $body );
	}

	/**
	 * A metadata-document client also shows the host of its client ID URL.
	 *
	 * @return void
	 */
	public function test_a_metadata_document_client_shows_its_publisher(): void {
		$grant = $this->grant( $this->user(), 'https://Publisher.example/client.json', Clients::TYPE_CIMD );

		$this->assertTrue( ConnectEmail::send( $grant, 'callback.example' ) );
		$this->assertStringContainsString( 'Published by: publisher.example', $this->mail[0]['message'] );
	}

	/**
	 * The filter sees who and which app, and can turn the email off.
	 *
	 * @return void
	 */
	public function test_the_filter_can_turn_the_email_off(): void {
		$user  = $this->user();
		$grant = $this->grant( $user );
		$seen  = array();
		$off   = static function ( $send, $user_id, $client_name ) use ( &$seen ) {
			$seen = array( $send, $user_id, $client_name );
			return false;
		};
		add_filter( 'shaped_kit/oauth_send_connect_email', $off, 10, 3 );
		$sent = ConnectEmail::send( $grant, 'app.example' );
		remove_filter( 'shaped_kit/oauth_send_connect_email', $off, 10 );

		$this->assertFalse( $sent );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( array( true, $user, 'Helper' ), $seen );
	}

	/**
	 * Nothing is sent for a user without a valid address, a missing or unactivated grant, or a database error.
	 *
	 * @return void
	 */
	public function test_nothing_is_sent_without_a_valid_recipient_or_grant(): void {
		global $wpdb;

		$no_mail = $this->user();
		$wpdb->update( $wpdb->users, array( 'user_email' => 'not-an-address' ), array( 'ID' => $no_mail ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture: core refuses to save an invalid address.
		clean_user_cache( $no_mail );
		$this->assertFalse( ConnectEmail::send( $this->grant( $no_mail ), 'app.example' ) );

		$this->assertFalse( ConnectEmail::send( 999999, 'app.example' ) );

		$pending = $this->grant( $this->user(), 'skc_two' );
		$wpdb->update( Schema::grants_table(), array( 'activated_at' => null ), array( 'id' => $pending ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture change.
		$this->assertFalse( ConnectEmail::send( $pending, 'app.example' ) );

		$grant = $this->grant( $this->user(), 'skc_three' );
		$table = Schema::grants_table();
		$break = static function ( $query ) use ( $table ) {
			return str_replace( "FROM {$table}", 'FROM shaped_kit_missing_table', $query );
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$sent     = ConnectEmail::send( $grant, 'app.example' );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertFalse( $sent );

		$this->assertSame( array(), $this->mail );
	}

	/**
	 * A mail transport that throws is contained: the cron callback returns false and nothing escapes.
	 *
	 * @return void
	 */
	public function test_a_throwing_mail_transport_is_contained(): void {
		$grant = $this->grant( $this->user() );
		$throw = static function () {
			throw new RuntimeException( 'Mail transport down.' );
		};
		add_filter( 'pre_wp_mail', $throw, 5 );
		$sent = ConnectEmail::send( $grant, 'app.example' );
		remove_filter( 'pre_wp_mail', $throw, 5 );

		$this->assertFalse( $sent );
		$this->assertSame( 'en_US', determine_locale(), 'The locale is restored even when the send throws.' );
	}

	/**
	 * The message is built in the recipient's language, and the previous locale comes back afterwards.
	 *
	 * @return void
	 */
	public function test_the_message_uses_the_recipients_locale(): void {
		global $wp_locale_switcher;

		// The switcher only switches to installed languages; the test site has none, so one is declared here.
		$property = new ReflectionProperty( WP_Locale_Switcher::class, 'available_languages' );
		$property->setAccessible( true );
		$languages = $property->getValue( $wp_locale_switcher );
		$property->setValue( $wp_locale_switcher, array_merge( $languages, array( 'de_DE' ) ) );

		$user = $this->user();
		update_user_meta( $user, 'locale', 'de_DE' );
		$sent = ConnectEmail::send( $this->grant( $user ), 'app.example' );
		$property->setValue( $wp_locale_switcher, $languages );

		$this->assertTrue( $sent );
		$this->assertSame( array( 'de_DE' ), $this->locales );
		$this->assertSame( 'en_US', determine_locale() );
	}
}
