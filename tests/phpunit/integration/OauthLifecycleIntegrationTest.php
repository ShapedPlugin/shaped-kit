<?php
/**
 * OAuth lifecycle: what loading, activating and uninstalling the plugin do for OAuth, and the exact list of
 * OAuth routes (so a change cannot add one quietly).
 *
 * @package ShapedKit
 */

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Oauth\BearerAuth;
use ShapedKit\Oauth\Cleanup;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Lifecycle;
use ShapedKit\Oauth\Policy;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\WellKnown;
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
	 * Loading the plugin registers the Bearer filters where core's Application Password ones sit, the
	 * table upgrade on every request, discovery, the consent page, the events that end connections and the
	 * daily cleanup.
	 *
	 * @return void
	 */
	public function test_loading_the_plugin_wires_oauth(): void {
		$this->assertSame( 20, has_filter( 'determine_current_user', array( BearerAuth::class, 'authenticate' ) ) );
		$this->assertSame( 90, has_filter( 'rest_authentication_errors', array( BearerAuth::class, 'check_errors' ) ) );
		$this->assertSame( 10, has_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) ) );
		$this->assertSame( 10, has_filter( 'do_parse_request', array( WellKnown::class, 'on_parse_request' ) ) );
		$this->assertSame( 10, has_action( 'admin_menu', array( AuthorizePage::class, 'add_page' ) ) );
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', array( AuthorizePage::class, 'enqueue' ) ) );
		$this->assertSame( 10, has_action( 'deleted_user', array( Lifecycle::class, 'revoke_user' ) ) );
		$this->assertSame( 10, has_action( 'wp_set_password', array( Lifecycle::class, 'on_password_set' ) ) );
		$this->assertSame( 10, has_action( 'update_option_' . Endpoint::OPTION_ENABLED, array( Lifecycle::class, 'on_switch_changed' ) ) );
		$this->assertSame( 10, has_action( 'init', array( Cleanup::class, 'register' ) ) );
		$this->assertSame( 10, has_action( Cleanup::CRON_HOOK, array( Cleanup::class, 'run' ) ) );
		$this->assertFalse( Endpoint::enabled(), 'OAuth is off on a fresh site (FR-S1).' );
	}

	/**
	 * Deactivating the plugin removes the cleanup schedule; the tables and connections stay (plan 4.7).
	 *
	 * @return void
	 */
	public function test_deactivation_removes_the_cleanup_schedule(): void {
		Schema::install();
		Cleanup::register();
		$this->assertNotFalse( wp_next_scheduled( Cleanup::CRON_HOOK ) );

		do_action( 'deactivate_' . plugin_basename( SHAPED_KIT_FILE ), false );

		$this->assertFalse( wp_next_scheduled( Cleanup::CRON_HOOK ) );
		$this->assertTrue( $this->exists( Schema::grants_table() ) );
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
			update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ONLY ) );
			Cleanup::register();
			$this->assertTrue( $this->exists( Schema::tokens_table() ), "Site {$site} has the tables before uninstall." );
			$this->assertNotFalse( wp_next_scheduled( Cleanup::CRON_HOOK ), "Site {$site} has the cleanup before uninstall." );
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
				'clients' => $this->exists( Schema::clients_table() ),
				'pending' => $this->exists( Schema::pending_table() ),
				'grants'  => $this->exists( Schema::grants_table() ),
				'codes'   => $this->exists( Schema::codes_table() ),
				'tokens'  => $this->exists( Schema::tokens_table() ),
				'version' => get_option( Schema::OPTION_VERSION ),
				'switch'  => get_option( Endpoint::OPTION_ENABLED ),
				'policy'  => get_option( Policy::OPTION ),
				'cleanup' => wp_next_scheduled( Cleanup::CRON_HOOK ),
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}

			$this->assertSame(
				array(
					'clients' => false,
					'pending' => false,
					'grants'  => false,
					'codes'   => false,
					'tokens'  => false,
					'version' => false,
					'switch'  => false,
					'policy'  => false,
					'cleanup' => false,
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
				'/shaped-kit/v1' . OauthController::REGISTER_ROUTE => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::TOKEN_ROUTE    => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::REVOKE_ROUTE   => array( array( 'POST' ) ),
				'/shaped-kit/v1' . AuthorizePage::DECISION_ROUTE   => array( array( 'POST' ) ),
				'/shaped-kit/v1' . OauthController::METADATA_ROUTE => array( array( 'GET' ) ),
			),
			$oauth
		);
	}
}
