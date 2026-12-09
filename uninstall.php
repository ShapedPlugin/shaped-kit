<?php
/**
 * Fired when Shaped Kit is deleted via the WordPress admin.
 *
 * Implements PRD FR-K8 & §19 E37 (multisite clean uninstall):
 * - Drops {$wpdb->prefix}shaped_kit_mcp_log across all network sites on multisite installations.
 * - Drops the five OAuth tables ({$wpdb->prefix}shaped_kit_oauth_clients, _pending, _grants, _codes, _tokens),
 *   their schema version, the OAuth switch and the OAuth cleanup cron on every site, so no connection or
 *   token outlives the plugin, and the sign-in attempt trace (AttemptTrace, five options per site), the
 *   open-registration setting, its per-address counters (Registration::RATE_OPTION, and the
 *   Registration::RATE_PREFIX transients earlier builds wrote) and the
 *   last refused registration note (Registration::REFUSED_OPTION).
 * - Deletes Shaped Kit internal options and schema version records.
 * - Clears scheduled cron events.
 * - Revokes application passwords minted by the Kit (AppPasswords::APP_ID) so MCP Basic auth
 *   does not outlive the plugin.
 * - NEVER deletes or alters product-owned options or third-party settings (C5, FR-K8).
 *
 * Verified sources:
 * - WP_UNINSTALL_PLUGIN in wp-admin/includes/plugin.php:1330
 * - is_multisite() in wp-includes/load.php:1448
 * - get_sites() in wp-includes/ms-site.php:445; its `number` defaults to 100 (wp-includes/class-wp-site-query.php:194)
 *   and 0 builds no LIMIT (:486-494)
 * - switch_to_blog() / restore_current_blog() in wp-includes/ms-blogs.php:500 and :563
 * - LogTable::drop() in src/Audit/LogTable.php:148
 * - LogPruner::unregister() in src/Audit/LogPruner.php:70
 * - Schema::drop() in src/Oauth/Schema.php:263; Endpoint::OPTION_ENABLED in src/Oauth/Endpoint.php:43
 * - AttemptTrace::delete_all() in src/Oauth/AttemptTrace.php (delete_option(), wp-includes/option.php:1203)
 * - Cleanup::unregister() in src/Oauth/Cleanup.php:69 (wp_clear_scheduled_hook(), wp-includes/cron.php:576)
 * - WP_Application_Passwords::delete_application_password in wp-includes/class-wp-application-passwords.php:374
 *
 * @package ShapedKit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Load only the classes needed for cleanup. Full plugin boot would load the adapter and REST hooks during uninstall.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'ShapedKit\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

if ( ! function_exists( 'shaped_kit_uninstall_site' ) ) {
	/**
	 * Per-site cleanup shared by single-site and multisite uninstall loops.
	 *
	 * @return void
	 */
	function shaped_kit_uninstall_site() {
		\ShapedKit\Audit\LogTable::drop();
		delete_option( 'shaped_kit_mcp_log_db_version' );
		delete_transient( 'shaped_kit_mcp_log_prune_throttle' );
		delete_option( \ShapedKit\Store\CatalogClient::OPTION_LAST_SERIAL );
		delete_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_CATALOG_CACHE );
		delete_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_THROTTLE );
		delete_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_FETCHED_AT );
		global $wpdb;
		$like         = $wpdb->esc_like( '_transient_sk_mcp_' ) . '%';
		$timeout_like = $wpdb->esc_like( '_transient_timeout_sk_mcp_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only Kit-owned transient rows during uninstall.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like, $timeout_like ) );
		// Clear prune cron on this blog (each site in the loop).
		\ShapedKit\Audit\LogPruner::unregister();
		// OAuth: every table (every connection and token), their schema version, the switch, policy, capability and cron.
		\ShapedKit\Oauth\Schema::drop();
		delete_option( \ShapedKit\Oauth\Endpoint::OPTION_ENABLED );
		delete_option( \ShapedKit\Oauth\Policy::OPTION );
		delete_option( \ShapedKit\Rest\OauthController::CONNECT_CAPABILITY_OPTION );
		delete_option( \ShapedKit\Rest\OauthController::CHECKS_SKIPPED_OPTION );
		delete_option( \ShapedKit\Rest\OauthController::OPEN_REGISTRATION_OPTION );
		delete_option( \ShapedKit\Oauth\Registration::REFUSED_OPTION );
		delete_option( \ShapedKit\Oauth\Registration::RATE_OPTION );
		\ShapedKit\Oauth\AttemptTrace::delete_all();
		// Per-address registration counters earlier builds kept as transients (each expired within ten minutes).
		$dcr_like         = $wpdb->esc_like( '_transient_' . \ShapedKit\Oauth\Registration::RATE_PREFIX ) . '%';
		$dcr_timeout_like = $wpdb->esc_like( '_transient_timeout_' . \ShapedKit\Oauth\Registration::RATE_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only Kit-owned transient rows during uninstall.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $dcr_like, $dcr_timeout_like ) );
		// Browser discovery credentials and their recorded answers (each expires within two minutes anyway).
		$bd_like         = $wpdb->esc_like( '_transient_' . \ShapedKit\Oauth\BrowserDiscovery::PREFIX ) . '%';
		$bd_timeout_like = $wpdb->esc_like( '_transient_timeout_' . \ShapedKit\Oauth\BrowserDiscovery::PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only Kit-owned transient rows during uninstall.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $bd_like, $bd_timeout_like ) );
		\ShapedKit\Oauth\Cleanup::unregister();
		\ShapedKit\Oauth\ConnectEmail::unregister();
	}
}

// 1. Unschedule cron on the current blog first (single-site path also covers this via the helper).
\ShapedKit\Audit\LogPruner::unregister();

// 2. Multisite vs Single-Site clean removal.
if ( is_multisite() ) {
	// `number` 0 lifts the default cap of 100 sites, so every site on a large network is cleaned (E232).
	$shaped_kit_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	if ( is_array( $shaped_kit_site_ids ) ) {
		foreach ( $shaped_kit_site_ids as $shaped_kit_site_id ) {
			switch_to_blog( (int) $shaped_kit_site_id );
			shaped_kit_uninstall_site();
			restore_current_blog();
		}
	}
	delete_site_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_CATALOG_CACHE );
	delete_site_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_THROTTLE );
	delete_site_transient( \ShapedKit\Store\CatalogClient::TRANSIENT_FETCHED_AT );
} else {
	shaped_kit_uninstall_site();
}

// 3. Revoke Kit-minted application passwords. They are user meta shared by every site, so one pass covers the network.
\ShapedKit\Mcp\AppPasswords::revoke_all_kit_passwords();
