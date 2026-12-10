<?php
/**
 * DashboardPage: loading the React app, and only where and for whom it belongs.
 *
 * Risk covered: the dashboard script loading on every admin page or
 * for a user who may not use it, and a missing build being hidden behind a script that 404s.
 *
 * @package ShapedKit
 */

use ShapedKit\Admin\DashboardPage;
use ShapedKit\Store\StoreGate;

/**
 * Real WordPress: the menu is registered and the script queue is read back.
 */
final class DashboardPageTest extends WP_UnitTestCase {

	/**
	 * A stand-in for the build's asset file, so the test needs no `npm run build`.
	 *
	 * @var string
	 */
	private $asset_file;

	/**
	 * The folder that holds the stand-in build.
	 *
	 * @var string
	 */
	private $build_dir;

	/**
	 * Register the menu as an administrator and write a stand-in asset file.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		DashboardPage::add_menu();

		// A folder of its own, so a stylesheet written next to the asset file is found only by the test that wants it.
		$this->build_dir = trailingslashit( get_temp_dir() ) . 'shaped-kit-build-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->build_dir );
		$this->asset_file = $this->build_dir . '/index.asset.php';
		file_put_contents( $this->asset_file, "<?php return array( 'dependencies' => array( 'wp-element' ), 'version' => 'abc123' );" );
	}

	/**
	 * Remove the script and the temp file.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_dequeue_script( DashboardPage::SCRIPT_HANDLE );
		wp_deregister_script( DashboardPage::SCRIPT_HANDLE );
		wp_dequeue_style( DashboardPage::SCRIPT_HANDLE );
		wp_deregister_style( DashboardPage::SCRIPT_HANDLE );

		foreach ( glob( $this->build_dir . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->build_dir );

		parent::tear_down();
	}

	public function test_the_stylesheet_loads_with_the_script_when_the_build_has_one(): void {
		file_put_contents( $this->build_dir . '/style-index.css', '.x{}' );

		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );

		$this->assertTrue( wp_style_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
		$style = wp_styles()->registered[ DashboardPage::SCRIPT_HANDLE ];
		$this->assertStringEndsWith( 'build/admin/style-index.css', $style->src );
		$this->assertSame( 'abc123', $style->ver );
		$this->assertSame( 'replace', $style->extra['rtl'], 'Right-to-left sites get the -rtl file.' );
	}

	public function test_a_build_without_styles_loads_the_script_and_no_stylesheet(): void {
		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );

		$this->assertTrue( wp_script_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_style_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ), 'No link to a file that is not there.' );
	}

	public function test_the_stylesheet_follows_the_same_page_and_user_rules_as_the_script(): void {
		file_put_contents( $this->build_dir . '/style-index.css', '.x{}' );

		DashboardPage::enqueue( 'index.php', $this->asset_file );
		$this->assertFalse( wp_style_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );
		$this->assertFalse( wp_style_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
	}

	/**
	 * The hook name WordPress reports for this page.
	 *
	 * @return string
	 */
	private function page_hook(): string {
		return get_plugin_page_hookname( DashboardPage::SLUG, '' );
	}

	public function test_the_app_loads_on_its_own_page_with_the_rest_address(): void {
		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );

		$this->assertTrue( wp_script_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );

		$data = wp_scripts()->get_data( DashboardPage::SCRIPT_HANDLE, 'data' );

		$this->assertStringContainsString( 'shapedKitAdmin', $data );
		$this->assertMatchesRegularExpression( '#"restUrl":"[^"]*shaped-kit(\\\\/|/)v1(\\\\/|/)mcp"#', $data, 'Pretty or plain permalinks, the address ends in the route.' );
		$this->assertMatchesRegularExpression( '#"storeRestUrl":"[^"]*shaped-kit(\\\\/|/)v1(\\\\/|/)store"#', $data, 'The address ends in /store.' );
		$this->assertMatchesRegularExpression( '#"oauthRestUrl":"[^"]*shaped-kit(\\\\/|/)v1(\\\\/|/)oauth"#', $data, 'The OAuth routes sit at the namespace root, not under /mcp.' );
		// The build's own dependencies, plus wp-i18n, which core adds for a script with translations (class-wp-scripts.php:726-727).
		$this->assertSame( array( 'wp-element', 'wp-i18n' ), wp_scripts()->registered[ DashboardPage::SCRIPT_HANDLE ]->deps );
		$this->assertSame( 'abc123', wp_scripts()->registered[ DashboardPage::SCRIPT_HANDLE ]->ver );

		// The dashboard's strings are translated from the Kit's own languages folder: the Kit is not served from
		// wordpress.org, so no language pack would ever arrive for it.
		$this->assertSame( 'shaped-kit', wp_scripts()->registered[ DashboardPage::SCRIPT_HANDLE ]->textdomain );
		$this->assertSame( SHAPED_KIT_DIR . 'languages', wp_scripts()->registered[ DashboardPage::SCRIPT_HANDLE ]->translations_path );
	}

	public function test_nothing_loads_on_any_other_admin_page(): void {
		foreach ( array( 'index.php', 'plugins.php', 'toplevel_page_somebody-else', '' ) as $hook ) {
			DashboardPage::enqueue( $hook, $this->asset_file );
		}

		$this->assertFalse( wp_script_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
	}

	public function test_a_user_who_cannot_manage_options_gets_no_script(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );

		$this->assertFalse( wp_script_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
	}

	public function test_a_missing_build_loads_nothing_instead_of_a_script_that_404s(): void {
		DashboardPage::enqueue( $this->page_hook(), '/no/such/index.asset.php' );

		$this->assertFalse( wp_script_is( DashboardPage::SCRIPT_HANDLE, 'enqueued' ) );
	}

	public function test_the_page_holds_no_credential_of_its_own(): void {
		DashboardPage::enqueue( $this->page_hook(), $this->asset_file );

		$data = wp_scripts()->get_data( DashboardPage::SCRIPT_HANDLE, 'data' );

		$this->assertSame( 1, preg_match( '/=\s*(\{.*\});/s', $data, $match ) );
		$this->assertSame( array( 'restUrl', 'storeRestUrl', 'oauthRestUrl', 'storeLive', 'version' ), array_keys( json_decode( $match[1], true ) ), 'No nonce: wp-api-fetch carries and refreshes it.' );
		$this->assertStringNotContainsString( wp_create_nonce( 'wp_rest' ), $data );
	}

	public function test_the_page_is_told_whether_the_store_is_on(): void {
		$flag = function () {
			DashboardPage::enqueue( $this->page_hook(), $this->asset_file );
			$data = wp_scripts()->get_data( DashboardPage::SCRIPT_HANDLE, 'data' );
			preg_match( '/=\s*(\{.*\});/s', $data, $match );
			wp_dequeue_script( DashboardPage::SCRIPT_HANDLE );
			wp_deregister_script( DashboardPage::SCRIPT_HANDLE );

			return json_decode( $match[1], true )['storeLive'];
		};

		$this->assertSame( StoreGate::LIVE ? '1' : '0', $flag(), 'With no filter the page follows the default.' );

		add_filter( 'shaped_kit/store_live', '__return_false' );
		$this->assertSame( '0', $flag(), 'A site that turns the Store off: the page hides the Store tab.' );
		remove_all_filters( 'shaped_kit/store_live' );

		add_filter( 'shaped_kit/store_live', '__return_true' );
		$this->assertSame( '1', $flag() );
		remove_all_filters( 'shaped_kit/store_live' );
	}

	/**
	 * What the page prints, for the signed-in user.
	 *
	 * @param string|null $asset_file Build asset file to check, or null for the plugin's own.
	 * @return string
	 */
	private function rendered( $asset_file ): string {
		ob_start();
		DashboardPage::render( $asset_file );

		return (string) ob_get_clean();
	}

	public function test_a_missing_build_says_why_instead_of_leaving_a_bare_heading(): void {
		$html = $this->rendered( '/no/such/index.asset.php' );

		$this->assertStringContainsString( '<div id="shaped-kit-dashboard"><h1>AI &amp; MCP Hub</h1>', $html );
		$this->assertStringContainsString( 'class="notice notice-error inline"', $html );
		$this->assertStringContainsString( 'Source code', $html, 'It names the likely cause.' );
		$this->assertStringContainsString( 'href="' . DashboardPage::RELEASES_URL . '"', $html, 'It links to the right zip.' );
		$this->assertStringContainsString( '<code>npm ci &amp;&amp; npm run build</code>', $html, 'It gives the command for a source checkout.' );
	}

	public function test_a_present_build_prints_the_bare_mount_point_only(): void {
		$html = $this->rendered( $this->asset_file );

		$this->assertSame( '<div class="wrap"><div id="shaped-kit-dashboard"><h1>AI &amp; MCP Hub</h1></div></div>', $html );
	}

	/**
	 * What WordPress prints for the page: it fires the page's hook with no arguments, the plugin's own asset file is checked,
	 * and no test path is passed. A checkout with no build (CI) gets a stand-in asset file for the length of the call; a file
	 * this test did not make is never touched or removed, so a developer's real build stays as it is.
	 *
	 * @param string $hook The page's hook name.
	 * @return string
	 */
	private function page_as_wordpress_runs_it( string $hook ): string {
		$asset      = SHAPED_KIT_DIR . DashboardPage::BUILD_ASSET;
		$made_file  = ! file_exists( $asset );
		$made_admin = ! is_dir( dirname( $asset ) );
		$made_build = ! is_dir( dirname( $asset, 2 ) );

		if ( $made_file ) {
			wp_mkdir_p( dirname( $asset ) );
			file_put_contents( $asset, '<?php return array();' );
		}

		try {
			ob_start();
			do_action( $hook );
			$html = (string) ob_get_clean();
		} finally {
			if ( $made_file ) {
				unlink( $asset );
				if ( $made_admin ) {
					rmdir( dirname( $asset ) );
				}
				if ( $made_build ) {
					rmdir( dirname( $asset, 2 ) );
				}
			}
		}

		return $html;
	}

	public function test_the_page_wordpress_runs_prints_no_notice_when_the_build_is_there(): void {
		// WordPress hands every callback an empty string when a hook has no arguments. It must not be taken for a path.
		$hooks = array(
			$this->page_hook(),
			get_plugin_page_hookname( DashboardPage::SLUG, DashboardPage::SLUG ),
		);

		foreach ( $hooks as $hook ) {
			$html = $this->page_as_wordpress_runs_it( $hook );

			$this->assertSame( '<div class="wrap"><div id="shaped-kit-dashboard"><h1>AI &amp; MCP Hub</h1></div></div>', $html, $hook );
		}
	}

	public function test_the_page_prints_nothing_to_someone_who_may_not_open_it(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->rendered( '/no/such/index.asset.php' ) );
	}

	/**
	 * Other plugins' notices are removed on the dashboard's own page, including one added after its load hook,
	 * and stay on every other admin page, among them another page under the same menu.
	 *
	 * @return void
	 */
	public function test_notices_are_hidden_on_the_dashboard_page_only(): void {
		$hooks  = array( 'network_admin_notices', 'user_admin_notices', 'admin_notices', 'all_admin_notices' );
		$notice = static function () {
			echo '<div class="notice">Rate us</div>';
		};
		foreach ( $hooks as $hook ) {
			add_action( $hook, $notice );
		}

		// Another page under the ShapedPlugin menu, as a sibling product adds one.
		$sibling = add_submenu_page( DashboardPage::SLUG, 'Other', 'Other', 'manage_options', 'other-product', '__return_null' );
		do_action( 'load-' . $sibling ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's own hook name (wp-admin/admin.php:246).
		do_action( 'in_admin_header' );
		foreach ( $hooks as $hook ) {
			$this->assertSame( 10, has_action( $hook, $notice ), 'Another page keeps its notices: ' . $hook );
		}

		do_action( 'load-' . get_plugin_page_hookname( DashboardPage::SLUG, '' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's own hook name (wp-admin/admin.php:246).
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
}
