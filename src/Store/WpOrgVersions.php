<?php
/**
 * Current wordpress.org versions of the Store's free plugins, read in one request.
 *
 * Asks the same endpoint WordPress core asks for plugin updates (wp-includes/update.php:426-472), with every
 * plugin sent as version 0.0.1 so each answer carries the latest release. wordpress.org matches on the folder
 * slug only, so `{slug}/{slug}.php` works whatever the plugin's main file is (probe 2026-12-11).
 *
 * Only what the answer may safely change is kept: the version, the download (rebuilt and compared, never taken
 * as given), the requirements and an icon on wordpress.org's own asset host.
 *
 * Source citations:
 * - wp_safe_remote_post(): wp-includes/http.php:110
 * - wp_remote_retrieve_response_code(): wp-includes/http.php:282
 * - wp_remote_retrieve_body(): wp-includes/http.php:316
 * - wp_json_encode(): wp-includes/functions.php:4531
 * - get_transient(): wp-includes/option.php:1433
 * - set_transient(): wp-includes/option.php:1509
 *
 * @package ShapedKit
 */

namespace ShapedKit\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Class WpOrgVersions
 */
class WpOrgVersions {

	/**
	 * The plugin update-check endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = 'https://api.wordpress.org/plugins/update-check/1.1/';

	/**
	 * Transient holding the last answer and the slug list it was for.
	 *
	 * @var string
	 */
	const TRANSIENT = 'shaped_kit_wporg_versions';

	/**
	 * How long a good answer is kept, in seconds.
	 *
	 * @var int
	 */
	const CACHE_TTL = 600;

	/**
	 * How long a failed read is kept, so a slow wordpress.org does not slow every page load.
	 *
	 * @var int
	 */
	const FAILURE_TTL = 60;

	/**
	 * Largest answer read. The real answer for 23 plugins is about 25 KB.
	 *
	 * @var int
	 */
	const MAX_RESPONSE_BYTES = 1048576;

	/**
	 * Latest wordpress.org release of each plugin.
	 *
	 * @param string[] $slugs Plugin folder slugs.
	 * @param bool     $force Skip the cache (the Store's Refresh button).
	 * @return array<string,array> Slug => `version`, `package`, `requires_wp`, `requires_php`, `icon`. A plugin
	 *                             wordpress.org does not know, or answered badly, is left out.
	 */
	public static function get( array $slugs, $force = false ) {
		$slugs = array_values( array_unique( array_filter( array_map( array( CatalogData::class, 'clean_slug' ), $slugs ) ) ) );
		sort( $slugs );
		if ( ! $slugs ) {
			return array();
		}

		// The cache is for one slug list: a catalog that adds a plugin asks again.
		$list_key = md5( implode( ',', $slugs ) );
		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['list'], $cached['versions'] ) && $cached['list'] === $list_key && is_array( $cached['versions'] ) ) {
				return $cached['versions'];
			}
		}

		$versions = self::fetch( $slugs );
		set_transient(
			self::TRANSIENT,
			array(
				'list'     => $list_key,
				'versions' => is_array( $versions ) ? $versions : array(),
			),
			is_array( $versions ) ? self::CACHE_TTL : self::FAILURE_TTL
		);

		return is_array( $versions ) ? $versions : array();
	}

	/**
	 * Versions for every wordpress.org plugin of a catalog: each free entry without a self-hosted `package_url` (the Kit
	 * is the one that has one). The Store screen and the installer both ask through here, so they share one cache entry.
	 *
	 * @param array $catalog Catalog with `products`.
	 * @param bool  $force   Skip the cache.
	 * @return array<string,array> As `get()`.
	 */
	public static function for_catalog( array $catalog, $force = false ) {
		$slugs = array();
		foreach ( isset( $catalog['products'] ) && is_array( $catalog['products'] ) ? $catalog['products'] : array() as $product ) {
			if ( isset( $product['slug'], $product['edition'] ) && 'free' === $product['edition'] && empty( $product['package_url'] ) ) {
				$slugs[] = $product['slug'];
			}
		}

		return self::get( $slugs, $force );
	}

	/**
	 * One request for every slug.
	 *
	 * @param string[] $slugs Clean slugs.
	 * @return array|null Clean versions, or null when the read failed.
	 */
	private static function fetch( array $slugs ) {
		$plugins = array();
		foreach ( $slugs as $slug ) {
			$plugins[ $slug . '/' . $slug . '.php' ] = array(
				'Name'    => $slug,
				'Version' => '0.0.1',
			);
		}

		$response = wp_safe_remote_post(
			self::ENDPOINT,
			array(
				// Core's timeout: three seconds plus one for every ten plugins (wp-includes/update.php:445-446).
				'timeout'     => 3 + (int) ( count( $slugs ) / 10 ),
				'redirection' => 0,
				'body'        => array(
					'plugins' => wp_json_encode(
						array(
							'plugins' => $plugins,
							'active'  => array(),
						)
					),
					'all'     => wp_json_encode( true ),
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $body || strlen( $body ) > self::MAX_RESPONSE_BYTES ) {
			return null;
		}

		$answer = json_decode( $body, true );
		if ( ! is_array( $answer ) ) {
			return null;
		}

		$entries = array();
		foreach ( array( 'no_update', 'plugins' ) as $group ) {
			if ( isset( $answer[ $group ] ) && is_array( $answer[ $group ] ) ) {
				$entries = array_merge( $entries, $answer[ $group ] );
			}
		}

		$versions = array();
		foreach ( $slugs as $slug ) {
			$file = $slug . '/' . $slug . '.php';
			if ( isset( $entries[ $file ] ) ) {
				$clean = self::clean_entry( $slug, $entries[ $file ] );
				if ( null !== $clean ) {
					$versions[ $slug ] = $clean;
				}
			}
		}

		return $versions;
	}

	/**
	 * One plugin's answer, or null when it cannot be trusted.
	 *
	 * @param string $slug  The slug asked for.
	 * @param mixed  $entry The answer for it.
	 * @return array|null Clean entry.
	 */
	private static function clean_entry( $slug, $entry ) {
		if ( ! is_array( $entry ) || ( isset( $entry['slug'] ) && $entry['slug'] !== $slug ) ) {
			return null;
		}

		$version = CatalogData::clean_version( isset( $entry['new_version'] ) ? $entry['new_version'] : null );
		if ( null === $version ) {
			return null;
		}

		// The download is rebuilt from the slug and version and must match: an answer cannot point anywhere else.
		$package = sprintf( 'https://downloads.wordpress.org/plugin/%s.%s.zip', $slug, $version );
		if ( ! isset( $entry['package'] ) || $entry['package'] !== $package ) {
			return null;
		}

		$icon  = '';
		$icons = isset( $entry['icons'] ) && is_array( $entry['icons'] ) ? $entry['icons'] : array();
		foreach ( array( '1x', '2x', 'svg', 'default' ) as $size ) {
			if ( isset( $icons[ $size ] ) && is_string( $icons[ $size ] ) && 0 === strpos( $icons[ $size ], 'https://ps.w.org/' . $slug . '/' ) ) {
				$icon = $icons[ $size ];
				break;
			}
		}

		return array(
			'version'      => $version,
			'package'      => $package,
			'requires_wp'  => CatalogData::clean_version( isset( $entry['requires'] ) ? $entry['requires'] : null ),
			'requires_php' => CatalogData::clean_version( isset( $entry['requires_php'] ) ? $entry['requires_php'] : null ),
			'icon'         => $icon,
		);
	}
}
