<?php
/**
 * Integration tests for reading the free plugins' versions from wordpress.org.
 *
 * Risks covered: an answer that points a download at another host or another version, an answer for a plugin
 * that was not asked about, a failed or broken read that looks like "no plugins" for every page load, and a
 * cache that keeps serving an old slug list. Nothing leaves the machine: requests are answered on
 * `pre_http_request`.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Tests\Integration;

use ShapedKit\Store\WpOrgVersions;
use WP_Error;
use WP_UnitTestCase;

/**
 * Class WpOrgVersionsIntegrationTest
 */
class WpOrgVersionsIntegrationTest extends WP_UnitTestCase {

	/**
	 * Requests seen: url and args.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Tear down: no stub, no cache.
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		delete_transient( WpOrgVersions::TRANSIENT );
		parent::tearDown();
	}

	/**
	 * One wordpress.org answer entry, shaped like the real one (probe 2026-12-11).
	 *
	 * @param string $slug      Slug.
	 * @param string $version   Version.
	 * @param array  $overrides Fields to change.
	 * @return array Entry.
	 */
	private function entry( $slug, $version, array $overrides = array() ) {
		return array_merge(
			array(
				'id'           => 'w.org/plugins/' . $slug,
				'slug'         => $slug,
				'plugin'       => $slug . '/' . $slug . '.php',
				'new_version'  => $version,
				'url'          => 'https://wordpress.org/plugins/' . $slug . '/',
				'package'      => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $version . '.zip',
				'icons'        => array(
					'2x' => 'https://ps.w.org/' . $slug . '/assets/icon-256x256.png?rev=1',
					'1x' => 'https://ps.w.org/' . $slug . '/assets/icon-128x128.png?rev=1',
				),
				'requires'     => '5.9.0',
				'tested'       => '7.2',
				'requires_php' => '7.4',
			),
			$overrides
		);
	}

	/**
	 * Answers every request with the given response and records it.
	 *
	 * @param array|WP_Error $response Response to give.
	 */
	private function answer( $response ) {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $response ) {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return $response;
			},
			10,
			3
		);
	}

	/**
	 * A 200 response carrying the given `plugins` entries.
	 *
	 * @param array $entries Entries keyed by plugin file.
	 * @return array Response.
	 */
	private function ok( array $entries ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'plugins'      => $entries,
					'translations' => array(),
					'no_update'    => array(),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * One POST to the exact endpoint, every slug sent as an out-of-date `{slug}/{slug}.php`, and clean versions back.
	 */
	public function test_one_request_for_every_plugin_and_clean_versions() {
		$this->answer(
			$this->ok(
				array(
					'styble/styble.php' => $this->entry( 'styble', '1.4.0' ),
					'location-weather/location-weather.php' => $this->entry( 'location-weather', '3.1.2', array( 'requires_php' => null ) ),
				)
			)
		);

		$versions = WpOrgVersions::get( array( 'styble', 'location-weather', 'styble', '../bad' ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://api.wordpress.org/plugins/update-check/1.1/', $this->requests[0]['url'] );
		$this->assertSame( 'POST', $this->requests[0]['args']['method'] );
		$this->assertSame( 0, $this->requests[0]['args']['redirection'] );
		$this->assertSame( 3, $this->requests[0]['args']['timeout'] );

		$sent = json_decode( $this->requests[0]['args']['body']['plugins'], true );
		$this->assertSame(
			array(
				'location-weather/location-weather.php' => array(
					'Name'    => 'location-weather',
					'Version' => '0.0.1',
				),
				'styble/styble.php'                     => array(
					'Name'    => 'styble',
					'Version' => '0.0.1',
				),
			),
			$sent['plugins']
		);

		$this->assertSame(
			array(
				'location-weather' => array(
					'version'      => '3.1.2',
					'package'      => 'https://downloads.wordpress.org/plugin/location-weather.3.1.2.zip',
					'requires_wp'  => '5.9.0',
					'requires_php' => null,
					'icon'         => 'https://ps.w.org/location-weather/assets/icon-128x128.png?rev=1',
				),
				'styble'           => array(
					'version'      => '1.4.0',
					'package'      => 'https://downloads.wordpress.org/plugin/styble.1.4.0.zip',
					'requires_wp'  => '5.9.0',
					'requires_php' => '7.4',
					'icon'         => 'https://ps.w.org/styble/assets/icon-128x128.png?rev=1',
				),
			),
			$versions
		);
	}

	/**
	 * An answer can never send a download elsewhere, claim another plugin, or slip in a broken version.
	 */
	public function test_untrusted_answers_are_dropped() {
		$this->answer(
			$this->ok(
				array(
					'a/a.php'                 => $this->entry( 'a', '1.0.0', array( 'package' => 'https://evil.test/a.1.0.0.zip' ) ),
					'b/b.php'                 => $this->entry( 'b', '1.0.0', array( 'package' => 'https://downloads.wordpress.org/plugin/b.0.9.zip' ) ),
					'c/c.php'                 => $this->entry( 'c', '1.0.0', array( 'slug' => 'other' ) ),
					'd/d.php'                 => $this->entry( 'd', '1.0.0<script>' ),
					'e/e.php'                 => $this->entry( 'e', '1.0.0', array( 'icons' => array( '1x' => 'https://evil.test/e.png' ) ) ),
					'not-asked/not-asked.php' => $this->entry( 'not-asked', '1.0.0' ),
					'f/f.php'                 => 'not an entry',
				)
			)
		);

		$versions = WpOrgVersions::get( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) );

		$this->assertSame( array( 'e' ), array_keys( $versions ) );
		$this->assertSame( '', $versions['e']['icon'] );
	}

	/**
	 * A failed read gives nothing, and is kept briefly so the next page load does not wait again.
	 *
	 * @dataProvider failures
	 *
	 * @param array|WP_Error $response The failure.
	 */
	public function test_a_failed_read_gives_nothing_and_is_not_retried_at_once( $response ) {
		$this->answer( $response );

		$this->assertSame( array(), WpOrgVersions::get( array( 'styble' ) ) );
		$this->assertSame( array(), WpOrgVersions::get( array( 'styble' ) ) );
		$this->assertCount( 1, $this->requests );

		$timeout = (int) get_option( '_transient_timeout_' . WpOrgVersions::TRANSIENT );
		if ( $timeout ) {
			$this->assertLessThanOrEqual( time() + WpOrgVersions::FAILURE_TTL, $timeout );
		}
	}

	/**
	 * Failures.
	 *
	 * @return array[] Cases.
	 */
	public function failures() {
		$ok = array(
			'headers'  => array(),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);

		return array(
			'network error' => array( new WP_Error( 'http_request_failed', 'timeout' ) ),
			'server error'  => array(
				array_merge(
					$ok,
					array(
						'response' => array(
							'code'    => 500,
							'message' => 'Error',
						),
						'body'     => '{}',
					)
				),
			),
			'not JSON'      => array( array_merge( $ok, array( 'body' => '<html>' ) ) ),
			// A valid answer, padded with JSON whitespace past the cap.
			'too large'     => array(
				array_merge(
					$ok,
					array( 'body' => wp_json_encode( array( 'plugins' => array( 'styble/styble.php' => $this->entry( 'styble', '1.4.0' ) ) ) ) . str_repeat( ' ', WpOrgVersions::MAX_RESPONSE_BYTES ) )
				),
			),
		);
	}

	/**
	 * A good answer is kept for its list, asked again for another list, and Refresh always asks again.
	 */
	public function test_cache_is_per_slug_list_and_refresh_skips_it() {
		$this->answer( $this->ok( array( 'styble/styble.php' => $this->entry( 'styble', '1.4.0' ) ) ) );

		WpOrgVersions::get( array( 'styble' ) );
		$this->assertSame( '1.4.0', WpOrgVersions::get( array( 'styble' ) )['styble']['version'] );
		$this->assertCount( 1, $this->requests );

		WpOrgVersions::get( array( 'styble', 'team-free' ) );
		$this->assertCount( 2, $this->requests );

		WpOrgVersions::get( array( 'styble', 'team-free' ), true );
		$this->assertCount( 3, $this->requests );
	}

	/**
	 * No slug means no request.
	 */
	public function test_no_slugs_no_request() {
		$this->answer( $this->ok( array() ) );

		$this->assertSame( array(), WpOrgVersions::get( array( '', 'Bad Slug' ) ) );
		$this->assertCount( 0, $this->requests );
	}

	/**
	 * A catalog's wordpress.org plugins are its free entries without a self-hosted package: the Kit and a paid entry are
	 * never asked about.
	 */
	public function test_for_catalog_asks_only_for_free_wordpress_org_plugins() {
		$this->answer( $this->ok( array() ) );

		WpOrgVersions::for_catalog(
			array(
				'products' => array(
					array(
						'slug'    => 'styble',
						'edition' => 'free',
					),
					array(
						'slug'        => 'shaped-kit',
						'edition'     => 'free',
						'package_url' => 'https://mahbubs.thdevs.com/api/shaped-kit/v1/releases/shaped-kit.zip',
					),
					array(
						'slug'    => 'location-weather-pro',
						'edition' => 'pro',
					),
				),
			)
		);

		$sent = json_decode( $this->requests[0]['args']['body']['plugins'], true );
		$this->assertSame( array( 'styble/styble.php' ), array_keys( $sent['plugins'] ) );
	}
}
