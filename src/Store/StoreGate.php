<?php
/**
 * Whether the Shaped Kit Store is switched on.
 *
 * The Store needs things that live outside this plugin: a signed catalog on the release feed
 * (`CatalogData::API_BASE`), release zips with their hashes, and the signing key. The release pipeline
 * (`.github/workflows/release.yml`) publishes them, so the Store is on by default. A site can turn it off,
 * or a developer turn it on, with the `shaped_kit/store_live` filter.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Class StoreGate
 */
class StoreGate {

	/**
	 * Default for every site. On since the release pipeline publishes a signed catalog.
	 *
	 * @var bool
	 */
	const LIVE = true;

	/**
	 * Whether the Store is on for this site.
	 *
	 * Verified source:
	 * - wp_get_environment_type(): wp-includes/load.php:250
	 *
	 * @return bool
	 */
	public static function is_live() {
		$default = self::LIVE;
		if ( ! defined( 'WP_RUN_CORE_TESTS' ) && ! defined( 'WP_TESTS_DOMAIN' ) && function_exists( 'wp_get_environment_type' ) ) {
			$default = self::LIVE || 'local' === wp_get_environment_type();
		}

		return (bool) apply_filters( 'shaped_kit/store_live', $default );
	}

	/**
	 * The answer a Store route gives while the Store is off.
	 *
	 * @return \WP_Error
	 */
	public static function not_live_error() {
		return new \WP_Error(
			'shaped_kit_store_not_live',
			__( 'The Shaped Kit Store is not live yet.', 'shaped-kit' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Let a permission through only when the Store is on. A refusal that is already there (wrong role,
	 * not signed in) is passed on unchanged, so a stranger learns nothing about the Store's state.
	 *
	 * @param bool|\WP_Error $permission The result of the route's own permission check.
	 * @return bool|\WP_Error
	 */
	public static function allow( $permission ) {
		if ( true !== $permission ) {
			return $permission;
		}

		return self::is_live() ? true : self::not_live_error();
	}
}
