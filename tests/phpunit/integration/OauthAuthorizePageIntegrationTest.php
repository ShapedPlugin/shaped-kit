<?php
/**
 * The consent page's gates and what it hands the screen: switch, capability (D-O10), the request checks,
 * and data that carries no HTML encoding (plan 4.3, section 7 "Consent", D-O10).
 *
 * @package ShapedKit
 */

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\WellKnown;

/**
 * Runs inside real WordPress.
 */
final class OauthAuthorizePageIntegrationTest extends WP_UnitTestCase {

	const NOW    = 1700000000;
	const CLIENT = 'abc123';

	/**
	 * Saved query parameters.
	 *
	 * @var array
	 */
	private $saved_get = array();

	/**
	 * Tables, switch on, one product, one client.
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		$this->saved_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Saved for tear_down.
		Schema::install();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );

		foreach ( array(
			self::CLIENT => 'https://App.Example/cb',
			'local'      => 'http://127.0.0.1/cb',
		) as $id => $uri ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
			$wpdb->insert(
				Schema::clients_table(),
				array(
					'client_id_hash' => hash( 'sha256', $id ),
					'client_id'      => $id,
					'client_name'    => '<b>App</b>',
					'type'           => Clients::TYPE_DCR,
					'redirect_uris'  => wp_json_encode( array( $uri ) ),
					'created_at'     => self::NOW - 100,
				)
			);
		}
	}

	/**
	 * Restore globals and drop the tables.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_GET = $this->saved_get;
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Products for the filter: demo on, offp off.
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
		$products[] = array(
			'slug'        => 'offp',
			'name'        => 'Off',
			'mcp_enabled' => false,
		);

		return $products;
	}

	/**
	 * A valid request without a resource, with changes.
	 *
	 * @param array $changes Parameters to set.
	 * @return array
	 */
	private function get( array $changes = array() ): array {
		return array_merge(
			array(
				'page'                  => AuthorizePage::SLUG,
				'client_id'             => self::CLIENT,
				'redirect_uri'          => 'https://App.Example/cb',
				'response_type'         => 'code',
				'code_challenge'        => str_repeat( 'a', 43 ),
				'code_challenge_method' => 'S256',
				'state'                 => 's&t',
			),
			$changes
		);
	}

	/**
	 * Number of pending rows.
	 *
	 * @return int
	 */
	private function pending_count(): int {
		global $wpdb;

		$table = Schema::pending_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * The page the metadata names is this page.
	 *
	 * @return void
	 */
	public function test_the_metadata_names_this_page(): void {
		$this->assertSame( 'admin.php?page=' . AuthorizePage::SLUG, WellKnown::AUTHORIZE_PATH );
	}

	/**
	 * With OAuth off, nothing is checked or stored.
	 *
	 * @return void
	 */
	public function test_the_switch_comes_first(): void {
		update_option( Endpoint::OPTION_ENABLED, '0' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$view = AuthorizePage::prepare( $this->get(), $admin, self::NOW );

		$this->assertSame( 'error', $view['type'] );
		$this->assertSame( 'oauth_off', $view['code'] );
		$this->assertSame( 0, $this->pending_count() );
	}

	/**
	 * A user below the capability gets a plain message and no pending row; so does user 0.
	 *
	 * @return void
	 */
	public function test_a_user_without_the_capability_stores_nothing(): void {
		foreach ( array( 'editor', 'author', 'subscriber' ) as $role ) {
			$user = self::factory()->user->create( array( 'role' => $role ) );
			$view = AuthorizePage::prepare( $this->get(), $user, self::NOW );

			$this->assertSame( 'not_allowed', $view['code'], $role );
		}

		$this->assertSame( 'not_allowed', AuthorizePage::prepare( $this->get(), 0, self::NOW )['code'] );
		$this->assertSame( 0, $this->pending_count() );
	}

	/**
	 * The capability can be changed by filter; a filter value that is not a non-empty string is ignored.
	 *
	 * @return void
	 */
	public function test_the_capability_filter(): void {
		$this->assertSame( 'manage_options', AuthorizePage::capability() );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$lower = static function () {
			return 'edit_others_posts';
		};
		add_filter( 'shaped_kit/oauth_connect_capability', $lower );
		$this->assertSame( 'consent', AuthorizePage::prepare( $this->get(), $editor, self::NOW )['type'] );
		remove_filter( 'shaped_kit/oauth_connect_capability', $lower );

		foreach ( array( '', array( 'read' ), null, 0 ) as $bad ) {
			$filter = static function () use ( $bad ) {
				return $bad;
			};
			add_filter( 'shaped_kit/oauth_connect_capability', $filter );
			$this->assertSame( 'manage_options', AuthorizePage::capability() );
			$this->assertSame( 'not_allowed', AuthorizePage::prepare( $this->get(), $editor, self::NOW )['code'] );
			remove_filter( 'shaped_kit/oauth_connect_capability', $filter );
		}
	}

	/**
	 * A user with no role is refused. On multisite a super admin passes without a role on the site.
	 *
	 * @return void
	 */
	public function test_no_role_is_refused_and_a_super_admin_passes(): void {
		$user = self::factory()->user->create();
		get_userdata( $user )->set_role( '' );
		$this->assertSame( 'not_allowed', AuthorizePage::prepare( $this->get(), $user, self::NOW )['code'] );

		if ( is_multisite() ) {
			grant_super_admin( $user );
			$this->assertSame( 'consent', AuthorizePage::prepare( $this->get(), $user, self::NOW )['type'] );
		}
	}

	/**
	 * The consent data: pending id, cleaned name, host in lower case, user, live products only, and URLs
	 * without HTML encoding.
	 *
	 * @return void
	 */
	public function test_the_consent_view(): void {
		$admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ada',
			)
		);
		wp_set_current_user( $admin );

		$view = AuthorizePage::prepare( $this->get(), $admin, self::NOW );

		$this->assertSame( 'consent', $view['type'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $view['pendingId'] );
		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( '<b>App</b>', $view['clientName'], 'Plain text; the screen escapes it.' );
		$this->assertSame( Clients::TYPE_DCR, $view['clientType'] );
		$this->assertSame( '', $view['publisherHost'] );
		$this->assertSame( 'app.example', $view['redirectHost'] );
		$this->assertFalse( $view['loopback'] );
		$this->assertSame( 'https://site.example/wp-json/demo/mcp', $view['resource'] );
		$this->assertSame(
			array(
				array(
					'name'     => 'Demo',
					'resource' => 'https://site.example/wp-json/demo/mcp',
				),
			),
			$view['products']
		);
		$this->assertSame( 'Ada', $view['userName'] );
		$this->assertSame( array( 'Administrator' ), $view['userRoles'] );
		$this->assertSame( '/shaped-kit/v1/oauth/authorize/decision', $view['decisionPath'] );

		$this->assertStringNotContainsString( '&amp;', $view['switchAccountUrl'] );
		$query = array();
		parse_str( (string) wp_parse_url( $view['switchAccountUrl'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'logout', $query['action'] );
		$this->assertNotEmpty( $query['_wpnonce'] );

		$back = array();
		parse_str( (string) wp_parse_url( $query['redirect_to'], PHP_URL_QUERY ), $back );
		$this->assertSame( 0, strpos( $query['redirect_to'], 'https://site.example/wp-admin/admin.php?' ) );
		$this->assertSame( $this->get(), $back, 'Signing in again returns to the same request.' );
	}

	/**
	 * A cached metadata client carries its publisher host separately from the selected redirect host.
	 *
	 * @return void
	 */
	public function test_a_metadata_client_passes_its_publisher_host(): void {
		global $wpdb;

		$client_id = 'https://publisher.example/client.json';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture row.
		$wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash'      => hash( 'sha256', $client_id ),
				'client_id'           => $client_id,
				'client_name'         => 'Published App',
				'type'                => Clients::TYPE_CIMD,
				'redirect_uris'       => wp_json_encode( array( 'https://redirect.example/callback' ) ),
				'metadata_expires_at' => self::NOW + 3600,
				'created_at'          => self::NOW - 100,
			)
		);

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$view  = AuthorizePage::prepare(
			$this->get(
				array(
					'client_id'    => $client_id,
					'redirect_uri' => 'https://redirect.example/callback',
				)
			),
			$admin,
			self::NOW
		);

		$this->assertSame( 'consent', $view['type'] );
		$this->assertSame( Clients::TYPE_CIMD, $view['clientType'] );
		$this->assertSame( 'publisher.example', $view['publisherHost'] );
		$this->assertSame( 'redirect.example', $view['redirectHost'] );
	}

	/**
	 * A loopback redirect is flagged for the warning.
	 *
	 * @return void
	 */
	public function test_a_loopback_app_is_flagged(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$view  = AuthorizePage::prepare(
			$this->get(
				array(
					'client_id'    => 'local',
					'redirect_uri' => 'http://127.0.0.1:5000/cb',
				)
			),
			$admin,
			self::NOW
		);

		$this->assertTrue( $view['loopback'] );
		$this->assertSame( '127.0.0.1', $view['redirectHost'] );
	}

	/**
	 * Request errors pass through: page errors as an error view, later errors as a redirect.
	 *
	 * @return void
	 */
	public function test_request_errors_pass_through(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$page = AuthorizePage::prepare( $this->get( array( 'client_id' => 'unknown' ) ), $admin, self::NOW );
		$this->assertSame( 'error', $page['type'] );
		$this->assertSame( 'invalid_client', $page['code'] );
		$this->assertNotSame( '', $page['message'] );

		$redirect = AuthorizePage::prepare( $this->get( array( 'response_type' => 'token' ) ), $admin, self::NOW );
		$this->assertSame( 'redirect', $redirect['type'] );
		$this->assertSame( 0, strpos( $redirect['url'], 'https://App.Example/cb?error=unsupported_response_type&' ) );
		$this->assertSame( 0, $this->pending_count() );
	}

	/**
	 * The load hook removes core's slashes before the checks, so the stored state is the one sent.
	 *
	 * @return void
	 */
	public function test_the_load_hook_unslashes_the_query(): void {
		global $wpdb;

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$_GET = add_magic_quotes( $this->get( array( 'state' => 'a\'b"c\\d' ) ) );

		AuthorizePage::on_load();

		$table = Schema::pending_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		$this->assertSame( 'a\'b"c\\d', $wpdb->get_var( "SELECT state FROM {$table}" ) );
		$this->assertSame( 'Connect an app', $GLOBALS['title'], 'admin-header.php needs a title for a hidden page.' );
	}

	/**
	 * Other plugins' notices are cleared on the consent page, at the last hook before core prints them, and
	 * left alone on every other admin page (plan O4.13).
	 *
	 * @return void
	 */
	public function test_notices_are_hidden_on_the_consent_page_only(): void {
		$hooks  = array( 'network_admin_notices', 'user_admin_notices', 'admin_notices', 'all_admin_notices' );
		$notice = static function () {
			echo '<div class="notice">Rate us</div>';
		};
		foreach ( $hooks as $hook ) {
			add_action( $hook, $notice );
		}

		do_action( 'in_admin_header' );
		foreach ( $hooks as $hook ) {
			$this->assertSame( 10, has_action( $hook, $notice ), 'Another page keeps its notices: ' . $hook );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = add_magic_quotes( $this->get( array() ) );
		AuthorizePage::on_load();
		$this->assertSame( PHP_INT_MAX, has_action( 'in_admin_header', array( AuthorizePage::class, 'hide_notices' ) ) );

		// A notice added after the load hook is still removed.
		$late = static function () {
			echo 'late';
		};
		add_action( 'admin_notices', $late );
		do_action( 'in_admin_header' );

		ob_start();
		foreach ( $hooks as $hook ) {
			$this->assertFalse( has_action( $hook ), $hook );
			do_action( $hook );
		}
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The consent page loads the dashboard's stylesheet (its classes style the screen), with the right-to-left
	 * copy; another admin page does not get it from here, and a missing build leaves the screen unstyled.
	 *
	 * @return void
	 */
	public function test_the_consent_page_loads_the_dashboard_style(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$dir = trailingslashit( get_temp_dir() ) . 'shaped-kit-authorize-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$asset = $dir . '/index.asset.php';
		$style = $dir . '/style-index.css';
		file_put_contents( $asset, "<?php return array( 'dependencies' => array( 'wp-element' ), 'version' => 'abc' );" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $style, '.x{}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		AuthorizePage::add_page();
		$_GET = add_magic_quotes( $this->get() );
		AuthorizePage::on_load();

		AuthorizePage::enqueue( 'index.php', $asset, $style );
		$this->assertFalse( wp_style_is( AuthorizePage::SCRIPT_HANDLE, 'enqueued' ), 'Another admin page' );

		AuthorizePage::enqueue( 'admin_page_' . AuthorizePage::SLUG, $asset, $dir . '/missing.css' );
		$this->assertFalse( wp_style_is( AuthorizePage::SCRIPT_HANDLE, 'enqueued' ), 'No build' );
		$this->assertTrue( wp_script_is( AuthorizePage::SCRIPT_HANDLE, 'enqueued' ), 'The screen still loads' );

		AuthorizePage::enqueue( 'admin_page_' . AuthorizePage::SLUG, $asset, $style );
		$this->assertTrue( wp_style_is( AuthorizePage::SCRIPT_HANDLE, 'enqueued' ) );
		$registered = wp_styles()->registered[ AuthorizePage::SCRIPT_HANDLE ];
		$this->assertStringEndsWith( 'build/admin/style-index.css', $registered->src );
		$this->assertSame( 'replace', $registered->extra['rtl'] );

		wp_dequeue_style( AuthorizePage::SCRIPT_HANDLE );
		wp_deregister_style( AuthorizePage::SCRIPT_HANDLE );
		wp_dequeue_script( AuthorizePage::SCRIPT_HANDLE );
		wp_deregister_script( AuthorizePage::SCRIPT_HANDLE );
		unlink( $asset );
		unlink( $style );
		rmdir( $dir );
	}

	/**
	 * The page is hidden, registered with the connect capability, and its load hook is the one admin.php fires.
	 *
	 * @return void
	 */
	public function test_the_page_is_hidden_and_hooked(): void {
		global $_registered_pages, $submenu;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		AuthorizePage::add_page();

		$this->assertArrayHasKey( 'admin_page_shaped-kit-authorize', $_registered_pages );
		$this->assertNotFalse( has_action( 'load-admin_page_shaped-kit-authorize', array( AuthorizePage::class, 'on_load' ) ) );
		$this->assertSame( 'manage_options', $submenu[''][0][1] );
		$this->assertSame( '', $submenu[''][0][0], 'No menu title: the page is not listed.' );
	}

	/**
	 * The page gate is the configured connect capability, not `read` (review R2-10): a custom role that holds
	 * it without `read` gets the page; a user without it is left to core's refusal, which a role with only
	 * `read` now gets too.
	 *
	 * @return void
	 */
	public function test_the_page_gate_is_the_connect_capability(): void {
		add_role( 'shaped_kit_connector', 'Connector', array( 'shaped_kit_connect' => true ) );
		$custom = static function () {
			return 'shaped_kit_connect';
		};
		add_filter( 'shaped_kit/oauth_connect_capability', $custom );

		$connector = self::factory()->user->create( array( 'role' => 'shaped_kit_connector' ) );
		$this->assertFalse( user_can( $connector, 'read' ), 'The custom role has no read' );
		$this->assertTrue( $this->page_registered_for( $connector ), 'Custom role with the capability' );
		$this->assertSame( 'consent', AuthorizePage::prepare( $this->get(), $connector, self::NOW )['type'] );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertFalse( $this->page_registered_for( $subscriber ), 'Read alone is not enough' );

		remove_filter( 'shaped_kit/oauth_connect_capability', $custom );
		remove_role( 'shaped_kit_connector' );

		// Site membership still gates the page: an administrator removed from this site has no role here.
		if ( is_multisite() ) {
			$outsider = self::factory()->user->create( array( 'role' => 'administrator' ) );
			remove_user_from_blog( $outsider, get_current_blog_id() );
			$this->assertFalse( $this->page_registered_for( $outsider ), 'Non-member' );
			grant_super_admin( $outsider );
			$this->assertTrue( $this->page_registered_for( $outsider ), 'Super admin' );
		}
	}

	/**
	 * Register the page as a given user and report whether core registered it (true) or marked it as a page
	 * the user may not open (false). Every supported core sets `$_wp_submenu_nopriv` for it
	 * (wp-admin/includes/plugin.php:1518-1521); `$_wp_nopriv_pages` is newer than the test core.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	private function page_registered_for( int $user_id ): bool {
		global $_registered_pages, $_wp_submenu_nopriv;

		$_registered_pages  = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's page registry, reset for this check.
		$_wp_submenu_nopriv = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's page registry, reset for this check.
		wp_set_current_user( $user_id );
		AuthorizePage::add_page();
		$registered = isset( $_registered_pages['admin_page_shaped-kit-authorize'] );
		$this->assertSame( ! $registered, isset( $_wp_submenu_nopriv[''][ AuthorizePage::SLUG ] ) );

		return $registered;
	}
}
