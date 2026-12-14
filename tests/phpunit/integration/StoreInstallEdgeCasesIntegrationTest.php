<?php
/**
 * Integration tests for the Store's install and catalog edge cases that the main Store test does not reach.
 *
 * Verifies, with real zips unpacked by core's `Plugin_Upgrader` into the test library's plugins folder:
 * - A free install takes the version and the download wordpress.org names, and nothing when wordpress.org does not answer.
 * - E48: an install never replaces a folder that is already there; a beta replaces only the product it belongs to.
 * - E49: a beta waits for the install lock.
 * - E50: a filesystem that wants credentials gives a clear refusal and writes nothing.
 * - E56: no beta reaches WordPress's update list.
 * - E58b: a beta is refused when the product moved ahead while it waited for the lock.
 * - E45 / E60: a catalog that expired is refused beyond the 24 h skew window, and not remembered.
 *
 * Nothing leaves the machine: downloads and the store are answered on `pre_http_request`.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Tests\Integration;

use ShapedKit\Store\BetaInstaller;
use ShapedKit\Store\CatalogClient;
use ShapedKit\Store\CatalogData;
use ShapedKit\Store\Installer;
use ShapedKit\Store\WpOrgVersions;
use WP_UnitTestCase;
use WP_Upgrader;

require_once dirname( __DIR__, 3 ) . '/tools/sign-catalog.php';

/**
 * Class StoreInstallEdgeCasesIntegrationTest
 */
class StoreInstallEdgeCasesIntegrationTest extends WP_UnitTestCase {

	/**
	 * Plugin folders and zips a test created, removed in tearDown.
	 *
	 * @var string[]
	 */
	private $paths = array();

	/**
	 * Package downloads the stand-in served (requests that asked for a file).
	 *
	 * @var int
	 */
	private $downloads = 0;

	/**
	 * Addresses the stand-in served downloads for.
	 *
	 * @var string[]
	 */
	private $download_urls = array();

	/**
	 * Versions the stand-in wordpress.org names, by slug.
	 *
	 * @var array<string,string>
	 */
	private $wporg = array();

	/**
	 * Set up: an administrator, the Store on, the audit table present.
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}
		wp_set_current_user( $admin_id );

		\ShapedKit\Audit\LogTable::install();
		add_filter( 'shaped_kit/store_live', '__return_true' );

		$this->downloads = 0;

		/*
		 * The installer creates these folders itself, so a test cannot list them as it makes them. They are cleared
		 * before the test (a crashed run leaves them) and after it (a test that failed to refuse installs one).
		 */
		foreach ( array( 'location-weather', 'location-weather-pro' ) as $slug ) {
			$this->delete_tree( WP_PLUGIN_DIR . '/' . $slug );
			$this->paths[] = WP_PLUGIN_DIR . '/' . $slug;
		}
		wp_clean_plugins_cache( false );
	}

	/**
	 * Tear down: remove every folder and zip, every filter, and the lock.
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'pre_transient_shaped_kit_catalog_cache' );
		remove_all_filters( 'pre_update_option_' . Installer::LOCK_NAME . '.lock' );
		remove_all_filters( 'filesystem_method' );
		delete_transient( WpOrgVersions::TRANSIENT );
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; // A test that stops before any install never loads it.
		WP_Upgrader::release_lock( Installer::LOCK_NAME );

		foreach ( $this->paths as $path ) {
			$this->delete_tree( $path );
		}

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Delete a file or a folder with everything in it.
	 *
	 * @param string $path File or folder.
	 */
	private function delete_tree( $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $path );
	}

	/**
	 * A plugin folder in the test library's plugins folder, removed in tearDown.
	 *
	 * @param string $slug  Folder name.
	 * @param array  $files File name => contents.
	 * @return string The folder.
	 */
	private function make_plugin_dir( $slug, array $files ) {
		$dir = WP_PLUGIN_DIR . '/' . $slug;
		wp_mkdir_p( $dir );
		foreach ( $files as $name => $body ) {
			file_put_contents( $dir . '/' . $name, $body );
		}
		$this->paths[] = $dir;
		wp_clean_plugins_cache( false );

		return $dir;
	}

	/**
	 * A main plugin file with a name and a version.
	 *
	 * @param string $name    Plugin name.
	 * @param string $version Version.
	 * @return string
	 */
	private function plugin_file( $name, $version ) {
		return "<?php\n/**\n * Plugin Name: {$name}\n * Version: {$version}\n */\n";
	}

	/**
	 * A zip holding one plugin folder, removed in tearDown.
	 *
	 * @param string $slug  Folder (and main file) name inside the zip.
	 * @param string $name  Plugin name.
	 * @param string $version Version.
	 * @return array{path: string, sha: string}
	 */
	private function make_zip( $slug, $name, $version ) {
		$path = get_temp_dir() . 'shaped_kit_edge_' . uniqid( '', true ) . '.zip';
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE );
		$zip->addFromString( $slug . '/' . $slug . '.php', $this->plugin_file( $name, $version ) );
		$zip->addFromString( $slug . '/from-the-package.txt', $version );
		$zip->close();
		$this->paths[] = $path;

		return array(
			'path' => $path,
			'sha'  => hash_file( 'sha256', $path ),
		);
	}

	/**
	 * Answer downloads with `$zip` and the store with `$store_answer`; count the downloads.
	 *
	 * @param string|null $zip          Path of the zip to serve, or null to serve none.
	 * @param array|null  $store_answer JSON document the store returns to a POST, or null.
	 */
	private function serve( $zip, $store_answer = null ) {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $zip, $store_answer ) {
				$ok = array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'headers'  => array(),
				);

				/*
				 * Core's upgrader fires `upgrader_process_complete` after every run, failed or not, and that runs the
				 * core, plugin and theme update checks against api.wordpress.org. A real site answers them; so does this.
				 */
				if ( 'api.wordpress.org' === wp_parse_url( $url, PHP_URL_HOST ) ) {
					$plugins = array();
					foreach ( $this->wporg as $slug => $version ) {
						$plugins[ $slug . '/' . $slug . '.php' ] = array(
							'slug'        => $slug,
							'new_version' => $version,
							'package'     => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $version . '.zip',
						);
					}
					return $ok + array(
						'body' => (string) wp_json_encode(
							array(
								'offers'       => array(),
								'plugins'      => $plugins,
								'themes'       => array(),
								'translations' => array(),
								'no_update'    => array(),
							)
						),
					);
				}

				if ( ! empty( $args['filename'] ) ) {
					++$this->downloads;
					$this->download_urls[] = $url;
					if ( $zip ) {
						copy( $zip, $args['filename'] );
					}
					return $ok + array( 'body' => '' );
				}

				if ( null !== $store_answer ) {
					return $ok + array( 'body' => (string) wp_json_encode( $store_answer ) );
				}

				return new \WP_Error( 'unexpected_request', 'The test did not expect this request.' );
			},
			10,
			3
		);
	}

	/**
	 * Make `$products` the catalog the Store reads.
	 *
	 * @param array $products Catalog entries.
	 */
	private function catalog( array $products ) {
		add_filter(
			'pre_transient_shaped_kit_catalog_cache',
			function () use ( $products ) {
				return array( 'products' => $products );
			}
		);
	}

	/**
	 * A free catalog entry for Location Weather.
	 *
	 * @param array $over Fields to change.
	 * @return array
	 */
	private function free_entry( array $over = array() ) {
		return $over + array(
			'slug'           => 'location-weather',
			'name'           => 'Location Weather',
			'edition'        => 'free',
			'stable_version' => '3.0.7',
			'stable_sha256'  => str_repeat( '0', 64 ),
			'beta_version'   => '3.1.0-beta1',
			'beta_url'       => CatalogData::API_BASE . '/betas/location-weather/3.1.0-beta1.zip',
			'beta_sha256'    => str_repeat( '0', 64 ),
		);
	}

	/**
	 * E48: a free install never replaces a folder that is already there. The folder and its files survive, the
	 * answer is a 409 that names no server path, and the install lock is free again.
	 */
	public function test_a_free_install_never_replaces_a_folder_that_is_already_there() {
		$dir = $this->make_plugin_dir( 'location-weather', array( 'keep-me.txt' => 'not ours to delete' ) );
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.0.7' );
		$this->catalog( array( $this->free_entry() ) );
		$this->wporg = array( 'location-weather' => '3.0.7' );
		$this->serve( $zip['path'] );

		$result = Installer::install_free_plugin( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'destination_exists', $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertStringNotContainsString( WP_PLUGIN_DIR, (string) wp_json_encode( $result->get_error_data() ), 'No server path in the answer.' );
		$this->assertFileExists( $dir . '/keep-me.txt' );
		$this->assertFileDoesNotExist( $dir . '/from-the-package.txt' );
		$this->assertTrue( WP_Upgrader::create_lock( Installer::LOCK_NAME, 60 ), 'The lock was released.' );
	}

	/**
	 * E48: a beta of a product that is not installed does not clear a folder that merely has the same name.
	 */
	public function test_a_beta_never_clears_a_folder_that_is_not_this_product() {
		$dir = $this->make_plugin_dir( 'location-weather', array( 'keep-me.txt' => 'another vendor, same folder name' ) );
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.0-beta1' );
		$this->catalog( array( $this->free_entry( array( 'beta_sha256' => $zip['sha'] ) ) ) );
		$this->serve( $zip['path'] );

		$result = BetaInstaller::install_beta( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'destination_exists', $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertFileExists( $dir . '/keep-me.txt', 'The folder was left alone.' );
		$this->assertFileDoesNotExist( $dir . '/from-the-package.txt' );
	}

	/**
	 * E48: the other half. A beta of the installed product does replace it; the guard must not break the upgrade.
	 */
	public function test_a_beta_replaces_the_product_that_is_installed() {
		$dir = $this->make_plugin_dir(
			'location-weather',
			array(
				'location-weather.php' => $this->plugin_file( 'Location Weather', '3.0.0' ),
				'old-release.txt'      => 'from 3.0.0',
			)
		);
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.0-beta1' );
		$this->catalog( array( $this->free_entry( array( 'beta_sha256' => $zip['sha'] ) ) ) );
		$this->serve( $zip['path'] );

		$result = BetaInstaller::install_beta( 'location-weather', false );

		$this->assertIsArray( $result );
		$this->assertSame( 'installed_beta', $result['status'] );
		$this->assertStringContainsString( '3.1.0-beta1', (string) file_get_contents( $dir . '/location-weather.php' ) );
		$this->assertFileDoesNotExist( $dir . '/old-release.txt', 'The old release was replaced, not merged.' );
		$this->assertFileExists( $dir . '/from-the-package.txt' );
	}

	/**
	 * E58b: the product moves ahead between the first version check and the lock (another admin's install finished).
	 * Under the lock the version is read again; the beta is refused and nothing is downloaded.
	 */
	public function test_a_beta_is_refused_when_the_product_moved_ahead_while_it_waited_for_the_lock() {
		$dir = $this->make_plugin_dir( 'location-weather', array( 'location-weather.php' => $this->plugin_file( 'Location Weather', '3.0.0' ) ) );
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.0-beta1' );
		$this->catalog( array( $this->free_entry( array( 'beta_sha256' => $zip['sha'] ) ) ) );
		$this->serve( $zip['path'] );

		// The lock is taken with an INSERT, then stamped with update_option(). That stamp is the first thing that runs
		// after the lock is ours, so the other admin's install "finishes" there.
		add_filter(
			'pre_update_option_' . Installer::LOCK_NAME . '.lock',
			function ( $value ) use ( $dir ) {
				file_put_contents( $dir . '/location-weather.php', $this->plugin_file( 'Location Weather', '3.1.0-beta1' ) );
				return $value;
			}
		);

		$result = BetaInstaller::install_beta( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'downgrade_not_allowed', $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->downloads, 'Nothing was downloaded.' );
		$this->assertStringContainsString( '3.1.0-beta1', (string) file_get_contents( $dir . '/location-weather.php' ) );
		remove_all_filters( 'pre_update_option_' . Installer::LOCK_NAME . '.lock' );
		$this->assertTrue( WP_Upgrader::create_lock( Installer::LOCK_NAME, 60 ), 'The lock was released.' );
	}

	/**
	 * E49: a beta waits for a running install and downloads nothing.
	 */
	public function test_a_beta_waits_for_the_install_lock() {
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.0-beta1' );
		$this->catalog( array( $this->free_entry( array( 'beta_sha256' => $zip['sha'] ) ) ) );
		$this->serve( $zip['path'] );
		$this->assertTrue( WP_Upgrader::create_lock( Installer::LOCK_NAME, 300 ) );

		$result = BetaInstaller::install_beta( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'install_in_progress', $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->downloads );
	}

	/**
	 * E50: a host whose filesystem wants FTP credentials. The install stops with an error, writes nothing, and
	 * leaves the lock free.
	 */
	public function test_a_filesystem_that_needs_credentials_stops_the_install_cleanly() {
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.0.7' );
		$this->catalog( array( $this->free_entry() ) );
		$this->wporg = array( 'location-weather' => '3.0.7' );
		$this->serve( $zip['path'] );
		add_filter(
			'filesystem_method',
			function () {
				return 'ftpext';
			}
		);

		$result = Installer::install_free_plugin( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'install_failed', $result->get_error_code(), $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/location-weather' );
		$this->assertTrue( WP_Upgrader::create_lock( Installer::LOCK_NAME, 60 ), 'The lock was released.' );
	}

	/**
	 * E56: a beta in the catalog never becomes an update. The Kit's own entry offers its stable version, and no other
	 * product gets an entry at all, however many betas the catalog lists.
	 */
	public function test_no_beta_ever_reaches_the_update_list() {
		$catalog = CatalogData::get_bundled_catalog();
		foreach ( $catalog['products'] as &$item ) {
			if ( 'shaped-kit' === $item['slug'] ) {
				$item['stable_version'] = '9.9.9';
				$item['package_url']    = CatalogData::API_BASE . '/releases/shaped-kit-9.9.9.zip';
				$item['beta_version']   = '10.0.0-beta1';
				$item['beta_sha256']    = str_repeat( 'b', 64 );
			}
			if ( in_array( $item['slug'], array( 'location-weather', 'testimonial-free' ), true ) ) {
				$item['beta_version'] = '9.0.0-beta1';
				$item['beta_url']     = CatalogData::API_BASE . '/betas/' . $item['slug'] . '/9.0.0-beta1.zip';
				$item['beta_sha256']  = str_repeat( 'c', 64 );
			}
		}
		unset( $item );

		$betas = array_filter( array_column( $catalog['products'], 'beta_version', 'slug' ) );
		$this->assertGreaterThan( 1, count( $betas ), 'The catalog lists betas for several products.' );

		$this->catalog( $catalog['products'] );

		$kit_file = defined( 'SHAPED_KIT_FILE' ) ? plugin_basename( SHAPED_KIT_FILE ) : 'shaped-kit/shaped-kit.php';
		$list     = apply_filters( 'pre_set_site_transient_update_plugins', (object) array( 'response' => array() ) );

		$this->assertSame( array( $kit_file ), array_keys( $list->response ), 'Only the Kit itself is offered.' );
		$this->assertSame( '9.9.9', $list->response[ $kit_file ]->new_version, 'Its stable version, not the beta.' );
		$this->assertStringNotContainsString( 'beta', (string) wp_json_encode( $list ), 'No beta version or beta link anywhere in the list.' );
	}

	/**
	 * A signed catalog that expires `$offset` seconds from now.
	 *
	 * @param int $offset Seconds from now (negative: already expired).
	 * @return string JSON.
	 */
	private function signed_catalog_expiring( $offset ) {
		$catalog               = CatalogData::get_bundled_catalog();
		$catalog['serial']     = CatalogData::BUNDLED_SERIAL + 1;
		$catalog['expires_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + $offset );

		return (string) wp_json_encode( $catalog );
	}

	/**
	 * Serve a catalog and its signature to `fetch_remote_catalog()`.
	 *
	 * @param string $json    Catalog body.
	 * @param string $secret_key Base64 secret key to sign with.
	 */
	private function serve_signed_catalog( $json, $secret_key ) {
		$signature = shaped_kit_sign_catalog( $json, $secret_key );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $json, $signature ) {
				return array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'body'     => CatalogClient::REMOTE_SIGNATURE_URL === $url ? $signature : $json,
					'headers'  => array(),
				);
			},
			10,
			3
		);
	}

	/**
	 * E60: a server clock an hour ahead of the catalog's expiry does not lock the site out.
	 */
	public function test_a_catalog_that_expired_within_the_skew_window_is_accepted() {
		$keypair = shaped_kit_generate_keypair();
		$this->serve_signed_catalog( $this->signed_catalog_expiring( -HOUR_IN_SECONDS ), $keypair['private'] );

		$result = CatalogClient::fetch_remote_catalog( array( $keypair['public'] ) );

		$this->assertIsArray( $result );
		$this->assertSame( CatalogData::BUNDLED_SERIAL + 1, $result['serial'] );
	}

	/**
	 * E45 / E60: a catalog that expired more than a day ago is refused, and its serial is not remembered, so it
	 * cannot lock out a later, valid catalog.
	 */
	public function test_a_catalog_expired_beyond_the_skew_window_is_refused_and_not_remembered() {
		$keypair = shaped_kit_generate_keypair();
		delete_option( CatalogClient::OPTION_LAST_SERIAL );
		$this->serve_signed_catalog( $this->signed_catalog_expiring( -( DAY_IN_SECONDS + HOUR_IN_SECONDS ) ), $keypair['private'] );

		$result = CatalogClient::fetch_remote_catalog( array( $keypair['public'] ) );

		$this->assertNull( $result );
		$this->assertFalse( get_option( CatalogClient::OPTION_LAST_SERIAL, false ), 'A refused catalog leaves no trace.' );
	}

	/**
	 * The Kit never installs a beta of itself (it would replace the code that is running); nothing is fetched.
	 */
	public function test_a_beta_of_the_kit_itself_is_refused() {
		$this->catalog( array( $this->free_entry( array( 'slug' => 'shaped-kit' ) ) ) );
		$this->serve( null );

		$result = BetaInstaller::install_beta( 'shaped-kit', false );

		$this->assertWPError( $result );
		$this->assertSame( 'kit_beta_forbidden', $result->get_error_code() );
		$this->assertSame( 0, $this->downloads );
	}

	/**
	 * When the remote catalog cannot be had, no beta installs from the bundled list: a beta's hash lives only in the signed
	 * catalog. A free plugin still installs, because the bundled list only names it and wordpress.org gives the package.
	 */
	public function test_the_bundled_catalog_installs_free_plugins_but_never_a_beta() {
		delete_transient( CatalogClient::TRANSIENT_CATALOG_CACHE );
		delete_transient( CatalogClient::TRANSIENT_THROTTLE );
		$zip         = $this->make_zip( 'location-weather', 'Location Weather', '3.1.2' );
		$this->wporg = array( 'location-weather' => '3.1.2' );
		$this->serve( $zip['path'] );

		CatalogClient::get_catalog();
		$this->assertSame( 'builtin', CatalogClient::sync_state()['source'] );

		$beta = BetaInstaller::install_beta( 'location-weather', false );
		$this->assertWPError( $beta );
		$this->assertSame( 'catalog_not_live', $beta->get_error_code(), $beta->get_error_message() );
		$this->assertSame( 503, $beta->get_error_data()['status'] );
		$this->assertSame( 0, $this->downloads );

		$free = Installer::install_free_plugin( 'location-weather', false );
		$this->assertNotWPError( $free );
		$this->assertSame( '3.1.2', $free['version'] );
	}

	/**
	 * A free install downloads exactly the version wordpress.org names, from wordpress.org, and says which version it put in.
	 */
	public function test_a_free_install_takes_the_version_wordpress_org_names() {
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.2' );
		$this->catalog( array( $this->free_entry() ) );
		$this->wporg = array( 'location-weather' => '3.1.2' );
		$this->serve( $zip['path'] );

		$result = Installer::install_free_plugin( 'location-weather', false );

		$this->assertNotWPError( $result );
		$this->assertSame( '3.1.2', $result['version'] );
		$this->assertSame( array( 'https://downloads.wordpress.org/plugin/location-weather.3.1.2.zip' ), $this->download_urls );
		$this->assertFileExists( WP_PLUGIN_DIR . '/location-weather/from-the-package.txt' );
		$this->assertTrue( WP_Upgrader::create_lock( Installer::LOCK_NAME, 60 ), 'The lock was released.' );
	}

	/**
	 * The plugin list ships with the Kit: a signed feed catalog that lists only the Kit still lets the Store install
	 * a plugin of that list.
	 */
	public function test_a_shipped_plugin_installs_while_the_feed_lists_only_the_kit() {
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.2' );
		$this->catalog(
			array(
				array(
					'slug'           => 'shaped-kit',
					'name'           => 'Shaped Kit',
					'edition'        => 'free',
					'product_family' => 'shaped-kit',
					'stable_version' => '1.0.3',
					'stable_sha256'  => str_repeat( 'a', 64 ),
					'package_url'    => CatalogData::API_BASE . '/releases/shaped-kit-1.0.3.zip',
				),
			)
		);
		$this->wporg = array( 'location-weather' => '3.1.2' );
		$this->serve( $zip['path'] );

		$result = Installer::install_free_plugin( 'location-weather', false );

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'https://downloads.wordpress.org/plugin/location-weather.3.1.2.zip' ), $this->download_urls );

		$refused = Installer::install_free_plugin( 'not-a-shipped-plugin', false );
		$this->assertSame( 'product_not_in_catalog', $refused->get_error_code(), 'A plugin outside both lists is still refused.' );
	}

	/**
	 * When wordpress.org does not name a version, nothing is downloaded and the answer says to try again.
	 */
	public function test_no_version_from_wordpress_org_means_no_install() {
		$zip = $this->make_zip( 'location-weather', 'Location Weather', '3.1.2' );
		$this->catalog( array( $this->free_entry() ) );
		$this->serve( $zip['path'] );

		$result = Installer::install_free_plugin( 'location-weather', false );

		$this->assertWPError( $result );
		$this->assertSame( 'wporg_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->downloads );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/location-weather' );
	}

	/**
	 * A beta is installed only for a free entry: a paid entry with a beta in the catalog gets nothing and downloads nothing.
	 */
	public function test_a_beta_of_a_paid_entry_is_never_installed() {
		$zip = $this->make_zip( 'location-weather-pro', 'Location Weather Pro', '3.1.0-beta1' );
		$this->catalog(
			array(
				$this->free_entry(
					array(
						'slug'        => 'location-weather-pro',
						'edition'     => 'pro',
						'beta_url'    => CatalogData::API_BASE . '/betas/location-weather-pro/3.1.0-beta1.zip',
						'beta_sha256' => $zip['sha'],
					)
				),
			)
		);
		$this->serve( $zip['path'] );

		$result = BetaInstaller::install_beta( 'location-weather-pro', false );

		$this->assertWPError( $result );
		$this->assertSame( 'no_beta_available', $result->get_error_code() );
		$this->assertSame( 0, $this->downloads );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/location-weather-pro' );
	}

	/**
	 * A paid entry that reached the catalog is not the Store's to install, even when wordpress.org knows the slug.
	 */
	public function test_a_paid_entry_is_never_installed() {
		$zip = $this->make_zip( 'location-weather-pro', 'Location Weather Pro', '3.1.2' );
		$this->catalog(
			array(
				$this->free_entry(
					array(
						'slug'    => 'location-weather-pro',
						'edition' => 'pro',
					)
				),
			)
		);
		$this->wporg = array( 'location-weather-pro' => '3.1.2' );
		$this->serve( $zip['path'] );

		$result = Installer::install_free_plugin( 'location-weather-pro', false );

		$this->assertWPError( $result );
		$this->assertSame( 'product_not_in_catalog', $result->get_error_code() );
		$this->assertSame( 0, $this->downloads );
	}

	/**
	 * The Store activates only products of its catalog, never another installed plugin.
	 */
	public function test_activation_is_refused_for_a_plugin_outside_the_catalog() {
		$this->catalog( array( $this->free_entry() ) );
		$this->make_plugin_dir( 'some-other-plugin', array( 'some-other-plugin.php' => $this->plugin_file( 'Some Other Plugin', '1.0.0' ) ) );

		$result = Installer::activate( 'some-other-plugin' );

		$this->assertWPError( $result );
		$this->assertSame( 'product_not_in_catalog', $result->get_error_code() );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->assertFalse( is_plugin_active( 'some-other-plugin/some-other-plugin.php' ) );
	}
}
