<?php
/**
 * Plugin Name:       Shaped Kit
 * Description:       Connects AI agents to ShapedPlugin products through the Model Context Protocol (MCP).
 * Version:           1.0.3
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            ShapedPlugin LLC
 * Author URI:        https://shapedplugin.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shaped-kit
 * Domain Path:       /languages
 *
 * @package ShapedKit
 */

defined( 'ABSPATH' ) || exit;

define( 'SHAPED_KIT_VERSION', '1.0.3' );
define( 'SHAPED_KIT_FILE', __FILE__ );
define( 'SHAPED_KIT_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHAPED_KIT_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'ShapedKit\\';

		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$file = SHAPED_KIT_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

// At include time, not on plugins_loaded: the earliest point the Kit can supply the adapter before
// plugins that load after it. Plugins that loaded earlier keep theirs.
\ShapedKit\Mcp\AdapterBootstrap::maybe_load();

// Not behind is_admin(): a REST request is not an admin request, and the route must exist for it.
\ShapedKit\Mcp\TransportGuard::register();
\ShapedKit\Rest\McpController::register();
\ShapedKit\Rest\StoreController::register();
\ShapedKit\Store\SelfUpdater::register();

// OAuth sign-in for AI apps. Off until the owner turns it on; while off, a Bearer token is ignored and the
// discovery documents, the consent page and the token routes answer 404 or an error page.
\ShapedKit\Oauth\BearerAuth::register();
\ShapedKit\Rest\OauthController::register();
\ShapedKit\Oauth\WellKnown::register();
// How far the last hosted-client sign-in got (PRD E354); records only while OAuth is on.
\ShapedKit\Oauth\AttemptTrace::register();
// Its hooks (admin_menu, admin_enqueue_scripts) fire only in wp-admin, so no is_admin() check is needed.
\ShapedKit\Admin\AuthorizePage::register();
// Not behind the switch: a user deleted or a password changed must end connections even while it is off.
\ShapedKit\Oauth\Lifecycle::register();

// The Kit is not served from wordpress.org, so its translations live in its own languages folder. Core
// registers the Domain Path header for site-activated plugins (wp-settings.php:586-592) but not for
// network-activated ones (:524-539), so the path is set here as well. Core only records it and loads
// the file just in time (l10n.php:999-1025).
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'shaped-kit', false, dirname( plugin_basename( SHAPED_KIT_FILE ) ) . '/languages' );
	}
);

// Audit logging subsystem: table migration, event listening, and 90-day pruning.
register_activation_hook( SHAPED_KIT_FILE, array( \ShapedKit\Audit\LogTable::class, 'install' ) );
register_deactivation_hook( SHAPED_KIT_FILE, array( \ShapedKit\Audit\LogPruner::class, 'unregister' ) );
add_action( 'plugins_loaded', array( \ShapedKit\Audit\LogTable::class, 'maybe_upgrade' ) );

// OAuth tables, created the same way: on activation, and on each site's first load after activation or
// upgrade (network activation runs the activation hook on one site only).
register_activation_hook( SHAPED_KIT_FILE, array( \ShapedKit\Oauth\Schema::class, 'install' ) );
add_action( 'plugins_loaded', array( \ShapedKit\Oauth\Schema::class, 'maybe_upgrade' ) );
// Scheduled on init, not at include time: wp_schedule_event() runs every plugin's `cron_schedules` filter
// (wp-includes/cron.php:1169), and one that translates there before init triggers core's "too early"
// notice. wp-cron.php loads WordPress, init included, before it runs events (wp-cron.php:46).
register_deactivation_hook( SHAPED_KIT_FILE, array( \ShapedKit\Oauth\Cleanup::class, 'unregister' ) );
add_action( 'init', array( \ShapedKit\Oauth\Cleanup::class, 'register' ) );
// New-connection emails go out from a single cron event; deactivation drops any not sent yet.
\ShapedKit\Oauth\ConnectEmail::register();
register_deactivation_hook( SHAPED_KIT_FILE, array( \ShapedKit\Oauth\ConnectEmail::class, 'unregister' ) );
\ShapedKit\Audit\LogListener::register();
\ShapedKit\Audit\LogPruner::register();

if ( is_admin() ) {
	\ShapedKit\Admin\DashboardPage::register();
	add_action( 'admin_init', array( \ShapedKit\Audit\LogPruner::class, 'maybe_prune_opportunistically' ) );
}
