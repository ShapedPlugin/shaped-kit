<?php
/**
 * The OAuth consent page: `wp-admin/admin.php?page=shaped-kit-authorize`, the authorization endpoint the
 * metadata names. Hidden from the menu. Everything is decided before any output; the page itself is a
 * React mount point fed with the result.
 *
 * Gates, in order:
 * - Login: wp-admin/admin.php calls auth_redirect() for every request (admin.php:104), which sends a
 *   signed-out user to the login page and back with the query intact.
 * - Capability: the page is registered with the connect capability of decision D-O10 (default
 *   `manage_options`, or the one set in the dashboard), not `read`, so a custom role holding it without
 *   `read` gets in (review R2-10). Core refuses everyone else before any Kit code runs, including a
 *   non-member on multisite, who has no role there (a super admin has every capability):
 *   add_submenu_page() marks the page nopriv (wp-admin/includes/plugin.php:1518-1521), then
 *   user_can_access_admin_page() fails and admin.php answers 403 (wp-admin/includes/menu.php:389-398).
 * - The OAuth switch, then the same capability again (prepare(), which tests and the decision share),
 *   with a plain message and nothing stored.
 * - The request checks in Authorization, which either stores a pending row or answers with a redirect.
 *
 * Verified sources (C1):
 * - Hidden page: a parent of '' gives the hook name `admin_page_{slug}` (wp-admin/includes/plugin.php:
 *   2146-2164); `load-{$page_hook}` runs before admin-header.php prints anything (wp-admin/admin.php).
 * - admin.php sends nocache_headers() first (admin.php:37), which includes `no-store`
 *   (wp-includes/functions.php:1509).
 * - $_GET carries slashes added by wp_magic_quotes() (wp-includes/load.php:1285), removed here before the
 *   checks so `state` is passed back exactly.
 * - wp_redirect(), not wp_safe_redirect(): the target is the client's verified redirect URI on another
 *   host (wp-includes/pluggable.php:1489).
 * - translate_user_role(): wp-includes/l10n.php:1532. wp_logout_url(): general-template.php:646.
 * - Notices: admin-header.php fires `in_admin_header` (:322), then `network_admin_notices`,
 *   `user_admin_notices` or `admin_notices` (:344-358), then `all_admin_notices` (:366).
 *   remove_all_actions(): wp-includes/plugin.php:651.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Admin;

use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Params;
use ShapedKit\Rest\McpController;

defined( 'ABSPATH' ) || exit;

/**
 * Class AuthorizePage
 */
final class AuthorizePage {

	/**
	 * Page slug. WellKnown::AUTHORIZE_PATH names the same page.
	 */
	public const SLUG = 'shaped-kit-authorize';

	/**
	 * Capability a user needs to connect an app, unless filtered (decision D-O10).
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Handle of the consent screen's script.
	 */
	public const SCRIPT_HANDLE = 'shaped-kit-authorize';

	/**
	 * Where the build's asset file is, relative to the plugin folder.
	 */
	public const BUILD_ASSET = 'build/authorize/index.asset.php';

	/**
	 * The dashboard's stylesheet. The consent screen uses its classes, so both pages look the same; it styles
	 * only what sits inside `.shaped-kit-app`.
	 */
	public const DASHBOARD_STYLE = 'build/admin/style-index.css';

	/**
	 * Route of the decision, under the Kit namespace (OauthController).
	 */
	public const DECISION_ROUTE = '/oauth/authorize/decision';

	/**
	 * The page's hook name once registered.
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * What the screen shows, set on load.
	 *
	 * @var array
	 */
	private static $view = array();

	/**
	 * Hook the page.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Register the hidden page and its load hook.
	 *
	 * @return void
	 */
	public static function add_page(): void {
		self::$hook_suffix = (string) add_submenu_page( '', __( 'Connect an app', 'shaped-kit' ), '', self::capability(), self::SLUG, array( __CLASS__, 'render_page' ) );

		if ( '' !== self::$hook_suffix ) {
			add_action( 'load-' . self::$hook_suffix, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * Capability needed to connect an app (decision D-O10). A filter that returns anything but a
	 * non-empty string falls back to the default.
	 *
	 * @return string
	 */
	public static function capability(): string {
		$capability = apply_filters( 'shaped_kit/oauth_connect_capability', self::CAPABILITY );

		return is_string( $capability ) && '' !== $capability ? $capability : self::CAPABILITY;
	}

	/**
	 * Decide what the page does, before any output: an error to show, the consent screen, or a redirect.
	 *
	 * @param array $get     Unslashed query parameters.
	 * @param int   $user_id Signed-in user.
	 * @param int   $now     Current UTC Unix time.
	 * @return array
	 */
	public static function prepare( array $get, int $user_id, int $now ): array {
		if ( ! Endpoint::enabled() ) {
			return self::error_view( 'oauth_off', __( 'Signing in AI apps is switched off on this site.', 'shaped-kit' ) );
		}

		if ( ! user_can( $user_id, self::capability() ) ) {
			return self::error_view( 'not_allowed', __( 'Your account cannot connect AI apps on this site.', 'shaped-kit' ) );
		}

		$result = Authorization::request( $get, $user_id, $now );

		if ( is_wp_error( $result ) ) {
			return self::error_view( $result->get_error_code(), $result->get_error_message() );
		}

		if ( 'redirect' === $result['type'] ) {
			return $result;
		}

		$user  = get_userdata( $user_id );
		$roles = array();

		foreach ( $user ? $user->roles : array() as $role ) {
			$names   = wp_roles()->get_names();
			$roles[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
		}

		return array(
			'type'             => 'consent',
			'pendingId'        => $result['pending_id'],
			'clientName'       => $result['client_name'],
			'clientType'       => $result['client_type'],
			'publisherHost'    => $result['publisher_host'],
			// Params accepts only ASCII hosts, so an internationalised name arrives in its xn-- form.
			'redirectHost'     => strtolower( (string) wp_parse_url( $result['redirect_uri'], PHP_URL_HOST ) ),
			'loopback'         => Params::is_loopback_host( (string) wp_parse_url( $result['redirect_uri'], PHP_URL_HOST ) ),
			'resource'         => $result['resource'],
			'products'         => self::live_products(),
			'userName'         => $user ? $user->display_name : '',
			'userRoles'        => $roles,
			// wp_logout_url() returns HTML-encoded text (wp_nonce_url(), functions.php:1877); React encodes again.
			'switchAccountUrl' => wp_specialchars_decode( wp_logout_url( Authorization::redirect_url( Endpoint::admin_url( 'admin.php' ), self::string_params( $get ) ) ) ),
			'decisionPath'     => '/' . McpController::REST_NAMESPACE . self::DECISION_ROUTE,
		);
	}

	/**
	 * Load hook: decide, then either redirect and stop or keep the view for the page.
	 *
	 * @return void
	 */
	public static function on_load(): void {
		// admin.php has already sent no-store. The page and its redirects carry codes in URLs. headers_sent():
		// output started early by another plugin would otherwise turn this into a PHP warning.
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- An OAuth request from another site: checked by Authorization, no nonce exists yet.
		$get  = wp_unslash( $_GET );
		$view = self::prepare( is_array( $get ) ? $get : array(), get_current_user_id(), time() );

		if ( 'redirect' === $view['type'] ) {
			wp_redirect( $view['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The client's verified redirect URI, on another host by design.
			exit;
		}

		self::$view = $view;

		// The page asks for a security decision: other plugins' notices (offers, review requests) must not sit
		// next to Allow. Cleared at the last hook before core prints them, on this page only (plan O4.13).
		add_action( 'in_admin_header', array( __CLASS__, 'hide_notices' ), PHP_INT_MAX );

		// A hidden page has no menu entry to take its title from, so admin-header.php would pass null to
		// strip_tags() (wp-admin/admin-header.php:40-41). get_admin_page_title() keeps a title already set
		// (wp-admin/includes/plugin.php:2043-2048).
		$GLOBALS['title'] = __( 'Connect an app', 'shaped-kit' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's own page title global, unset for hidden pages.
	}

	/**
	 * Remove every notice callback, so nothing but the decision is shown. No argument: do_action() would
	 * pass '' (PRD E143).
	 *
	 * @return void
	 */
	public static function hide_notices(): void {
		foreach ( array( 'network_admin_notices', 'user_admin_notices', 'admin_notices', 'all_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}
	}

	/**
	 * Load the consent screen's script and the dashboard's stylesheet, and hand the script the view, on this
	 * page only. The file arguments are for tests: admin_enqueue_scripts passes only the hook.
	 *
	 * @param string      $hook       The admin page being loaded.
	 * @param string|null $asset_file Script asset file; the build's when null.
	 * @param string|null $style_file Stylesheet; the dashboard build's when null.
	 * @return void
	 */
	public static function enqueue( $hook, $asset_file = null, $style_file = null ): void {
		if ( '' === self::$hook_suffix || $hook !== self::$hook_suffix || array() === self::$view ) {
			return;
		}

		$asset_file = null === $asset_file ? SHAPED_KIT_DIR . self::BUILD_ASSET : $asset_file;
		$style_file = null === $style_file ? SHAPED_KIT_DIR . self::DASHBOARD_STYLE : $style_file;

		// Optional, as on the dashboard: without it the screen still works, unstyled. WordPress swaps in the
		// -rtl copy on right-to-left sites (wp-includes/class-wp-styles.php).
		if ( is_readable( $style_file ) ) {
			wp_enqueue_style( self::SCRIPT_HANDLE, SHAPED_KIT_URL . self::DASHBOARD_STYLE, array(), (string) filemtime( $style_file ) );
			wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
		}

		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			SHAPED_KIT_URL . 'build/authorize/index.js',
			isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : array(),
			isset( $asset['version'] ) ? (string) $asset['version'] : SHAPED_KIT_VERSION,
			true
		);
		wp_set_script_translations( self::SCRIPT_HANDLE, 'shaped-kit', SHAPED_KIT_DIR . 'languages' );

		// JSON_HEX_TAG: an app name holding `</script>` cannot close the script element.
		wp_add_inline_script( self::SCRIPT_HANDLE, 'var shapedKitAuthorize = ' . wp_json_encode( self::$view, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * What WordPress runs for the page. No argument: do_action() would pass '' (wp-includes/plugin.php:516-517, PRD E143).
	 *
	 * @return void
	 */
	public static function render_page(): void {
		printf( '<div class="wrap"><div id="shaped-kit-authorize"><h1>%s</h1></div></div>', esc_html__( 'Connect an app', 'shaped-kit' ) );
	}

	/**
	 * Switched-on products for the screen: name and canonical endpoint URL.
	 *
	 * @return array[]
	 */
	private static function live_products(): array {
		$products = array();

		foreach ( ProductRegistry::all() as $product ) {
			$url = true === $product['enabled'] ? Endpoint::endpoint_url( $product['slug'] ) : '';

			if ( '' !== $url ) {
				$products[] = array(
					'name'     => $product['name'],
					'resource' => $url,
				);
			}
		}

		return $products;
	}

	/**
	 * The string parameters of the request, for rebuilding its URL after a switch of account.
	 *
	 * @param array $get Unslashed query parameters.
	 * @return array
	 */
	private static function string_params( array $get ): array {
		return array_filter( $get, 'is_string' );
	}

	/**
	 * An error to show on the page.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the user.
	 * @return array
	 */
	private static function error_view( string $code, string $message ): array {
		return array(
			'type'    => 'error',
			'code'    => $code,
			'message' => $message,
		);
	}
}
