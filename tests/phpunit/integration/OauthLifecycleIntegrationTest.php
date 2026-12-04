<?php
/**
 * OAuth lifecycle: what loading, activating and uninstalling the plugin do for OAuth, and the exact list of
 * OAuth routes (so a change cannot add one quietly).
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Schema;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress with the plugin loaded as on a live site.
 */
final class OauthLifecycleIntegrationTest extends WP_UnitTestCase {

	/**
	 * Reset the REST server so routes are registered from the plugin's own hooks.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Does a table exist on the current site?
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function exists( string $table ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the schema.
		$columns = $wpdb->get_col( "DESCRIBE {$table}", 0 );
		$wpdb->suppress_errors( $suppress );

		return ! empty( $columns );
	}

	/**
	 * Loading the plugin registers the Bearer filters where core's Application Password ones sit, and the
	 * table upgrade on every request.
	 *
	 * @return void
	 */
	public function test_loading_the_plugin_wires_oauth(): void {
		$this->assertSame( 20, has_filter( 'determine_current_user', array( BearerAuth::class, 'authenticate' ) ) );
		$this->assertSame( 90, has_filter( 'rest_authentication_errors', array( BearerAuth::class, 'check_errors' ) ) );
		$this->assertSame( 10, has_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) ) );
		$this->assertFalse( Endpoint::enabled(), 'OAuth is off on a fresh site (FR-S1).' );
	}

	/**
	 * Activating the plugin creates both tables.
	 *
	 * @return void
	 */
	public function test_activation_creates_the_tables(): void {
		$this->assertFalse( $this->exists( Schema::grants_table() ) );

		do_action( 'activate_' . plugin_basename( SHAPED_KIT_FILE ), false );

		$this->assertTrue( $this->exists( Schema::grants_table() ) );
		$this->assertTrue( $this->exists( Schema::tokens_table() ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION_VERSION ) );
	}

	/**
	 * Uninstall removes every OAuth table and option on every site, so no connection or token outlives the
	 * plugin.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_oauth_from_every_site(): void {
		$sites = array( get_current_blog_id() );
		if ( is_multisite() ) {
			$sites[] = self::factory()->blog->create();
		}

		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			Schema::install();
			update_option( Endpoint::OPTION_ENABLED, '1' );
			$this->assertTrue( $this->exists( Schema::tokens_table() ), "Site {$site} has the tables before uninstall." );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		require SHAPED_KIT_DIR . 'uninstall.php';

		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			$left = array(
				'grants'  => $this->exists( Schema::grants_table() ),
				'tokens'  => $this->exists( Schema::tokens_table() ),
				'version' => get_option( Schema::OPTION_VERSION ),
				'switch'  => get_option( Endpoint::OPTION_ENABLED ),
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}

			$this->assertSame(
				array(
					'grants'  => false,
					'tokens'  => false,
					'version' => false,
					'switch'  => false,
				),
				$left,
				"Site {$site}."
			);
		}
	}

	/**
	 * The exact OAuth routes and methods (lesson L-18). A new route must change this list on purpose.
	 *
	 * @return void
	 */
	public function test_the_oauth_routes_are_pinned(): void {
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes();

		$oauth = array();
		foreach ( $routes as $route => $handlers ) {
			if ( false !== strpos( $route, '/oauth' ) ) {
				foreach ( $handlers as $handler ) {
					$oauth[ $route ][] = array_keys( $handler['methods'] );
				}
			}
		}

		$this->assertSame(
			array(
				'/shaped-kit/v1' . OauthController::METADATA_ROUTE => array( array( 'GET' ) ),
			),
			$oauth
		);
	}
}
