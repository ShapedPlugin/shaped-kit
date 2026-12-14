<?php
/**
 * The McpController file.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Rest;

use ShapedKit\Mcp\AdapterBootstrap;
use ShapedKit\Mcp\AppPasswords;
use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Mcp\ProductSwitch;

defined( 'ABSPATH' ) || exit;

/**
 * The REST route behind the "AI & MCP" dashboard: what is connected, and what each product reports.
 *
 * `GET /wp-json/shaped-kit/v1/mcp` needs `manage_options`. For a browser, WordPress itself checks the
 * REST nonce on cookie authentication and treats a request without one as signed out, so the one
 * permission check here covers both. Switching a product is a second route on the same permission.
 */
class McpController {

	/**
	 * REST namespace for every Kit route.
	 */
	const REST_NAMESPACE = 'shaped-kit/v1';

	/**
	 * Route, under the namespace.
	 */
	const ROUTE = '/mcp';

	/**
	 * Attach the route. Called once from `shaped-kit.php`.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register the route. Hooked to `rest_api_init`.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_overview' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE . '/products/(?P<slug>[a-z0-9][a-z0-9_-]*)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_product' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE . '/app-password',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_app_password' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'name'             => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'replace_previous' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'revoke_app_passwords' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE . '/logs',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_logs' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
					'product'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'outcome'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'user_id'  => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * `GET`: query audit logs with pagination and filters.
	 *
	 * Verified source: PRD FR-S3.
	 *
	 * @param \WP_REST_Request $request The request containing pagination and filter args.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_logs( $request ) {
		global $wpdb;

		$table_name = \ShapedKit\Audit\LogTable::table_name();
		if ( ! \ShapedKit\Audit\LogTable::exists() ) {
			return rest_ensure_response(
				array(
					'items'       => array(),
					'total'       => 0,
					'page'        => 1,
					'per_page'    => 20,
					'total_pages' => 0,
				)
			);
		}

		$page     = max( 1, (int) $request['page'] );
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_clauses = array( '1=1' );
		$query_params  = array();

		if ( ! empty( $request['product'] ) ) {
			$where_clauses[] = 'product = %s';
			$query_params[]  = sanitize_key( (string) $request['product'] );
		}

		if ( ! empty( $request['outcome'] ) ) {
			$where_clauses[] = 'outcome = %s';
			$query_params[]  = sanitize_text_field( (string) $request['outcome'] );
		}

		if ( ! empty( $request['user_id'] ) ) {
			$where_clauses[] = 'user_id = %d';
			$query_params[]  = absint( $request['user_id'] );
		}

		$where_sql = implode( ' AND ', $where_clauses );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! empty( $query_params ) ) {
			$count_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$table_name} WHERE {$where_sql}", ...$query_params );
			$total     = (int) $wpdb->get_var( $count_sql );

			$query_params_paged = array_merge( $query_params, array( $per_page, $offset ) );
			$items_sql          = $wpdb->prepare( "SELECT * FROM {$table_name} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", ...$query_params_paged );
			$rows               = $wpdb->get_results( $items_sql, ARRAY_A );
		} else {
			$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
			$items_sql = $wpdb->prepare( "SELECT * FROM {$table_name} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset );
			$rows      = $wpdb->get_results( $items_sql, ARRAY_A );
		}
		// phpcs:enable

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$decoded_keys = json_decode( (string) $row['argument_keys'], true );
				$items[]      = array(
					'id'                => (int) $row['id'],
					'created_at'        => (string) $row['created_at'],
					'user_id'           => (int) $row['user_id'],
					'app_password_name' => (string) $row['app_password_name'],
					'product'           => (string) $row['product'],
					'ability'           => (string) $row['ability'],
					'outcome'           => (string) $row['outcome'],
					'error_id'          => $row['error_id'],
					'duration_ms'       => (int) $row['duration_ms'],
					'argument_keys'     => is_array( $decoded_keys ) ? $decoded_keys : array(),
				);
			}
		}

		$total_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;

		$response = rest_ensure_response(
			array(
				'items'       => $items,
				'total'       => $total,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => $total_pages,
			)
		);

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $total_pages );

		return $response;
	}

	/**
	 * `POST`: create an Application Password for the signed-in user, and return it once.
	 *
	 * The reply carries a secret, so it is marked not to be stored by any cache on the way. The user is
	 * always the one signed in; nothing in the request can name another.
	 *
	 * @param \WP_REST_Request $request The request, optionally holding `name` and `replace_previous`.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_app_password( $request ) {
		// A new password grants access, so the site-level lock refuses it; revoking stays open (K-5).
		$locked = KillSwitch::refusal();
		if ( null !== $locked ) {
			return $locked;
		}

		$name             = isset( $request['name'] ) ? (string) $request['name'] : '';
		$replace_previous = ! empty( $request['replace_previous'] );

		$created = AppPasswords::create( $name, $replace_previous );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$response = rest_ensure_response( $created );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * `DELETE`: revoke any previously created Shaped Kit MCP application passwords for the signed-in user.
	 *
	 * @return \WP_REST_Response
	 */
	public static function revoke_app_passwords() {
		$revoked = AppPasswords::revoke_previous_passwords();

		return rest_ensure_response(
			array(
				'revoked' => $revoked,
				'message' => sprintf(
					/* translators: %d: number of application passwords revoked. */
					_n(
						'%d Shaped Kit application password revoked.',
						'%d Shaped Kit application passwords revoked.',
						$revoked,
						'shaped-kit'
					),
					$revoked
				),
			)
		);
	}

	/**
	 * `POST`: switch one product on or off, and return the new overview.
	 *
	 * The product's own handler does the switching (the Kit never writes its option). The reply is the
	 * whole overview, read again after the switch, so the dashboard shows what is true, not what it asked for.
	 *
	 * @param \WP_REST_Request $request The request, holding `slug` and `enabled`.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function set_product( $request ) {
		$enabled = rest_sanitize_boolean( $request['enabled'] );

		// Switching on while the site-level lock is on is refused before the product's handler runs;
		// switching off still goes through (K-5).
		$locked = $enabled ? KillSwitch::refusal() : null;
		if ( null !== $locked ) {
			return $locked;
		}

		$result = ProductSwitch::apply( (string) $request['slug'], $enabled );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( self::overview() );
	}

	/**
	 * Who may use the route. A plain boolean: WordPress turns `false` into a 401 or 403.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * `GET`: the overview.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_overview() {
		return rest_ensure_response( self::overview() );
	}

	/**
	 * Everything the dashboard shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function overview() {
		global $wp_version;

		$adapter = AdapterBootstrap::status();
		$source  = self::describe_source( $adapter['source'], $adapter['loaded'] );
		$bundled = AdapterBootstrap::bundled_version();

		return array(
			'kit_version'         => SHAPED_KIT_VERSION,
			'wordpress_supported' => AdapterBootstrap::wordpress_supported( (string) $wp_version ),
			'adapter'             => array(
				'loaded'          => $adapter['loaded'],
				'compatible'      => $adapter['compatible'],
				'version'         => $adapter['version'],
				'source'          => $source,
				'bundled_version' => $bundled,
				'outdated'        => AdapterBootstrap::is_outdated( $source['type'], $source['name'], $adapter['version'], $bundled ),
			),
			'abilities_api'       => $adapter['abilities_api'],
			'products'            => ProductRegistry::all(),
			'app_password'        => AppPasswords::support(),
			'environment'         => self::environment_status(),
			'kill_switch'         => array(
				'active' => KillSwitch::active(),
				'source' => KillSwitch::source(),
			),
		);
	}

	/**
	 * Say who supplies the adapter, in a shape the dashboard can word: a type, the folder, and for another
	 * plugin the name from its own header.
	 *
	 * @param string $source Value from `AdapterBootstrap::status()`: 'shaped-kit', 'none', 'unknown' or a plugin folder.
	 * @param bool   $loaded Whether an adapter is loaded at all.
	 *
	 * @return array{type: string, name: string, display_name: string}
	 */
	public static function describe_source( $source, $loaded ) {
		if ( ! $loaded || AdapterBootstrap::SOURCE_NONE === $source ) {
			return self::source( 'none', '' );
		}

		if ( AdapterBootstrap::SOURCE_KIT === $source ) {
			return self::source( 'shaped-kit', 'shaped-kit' );
		}

		if ( AdapterBootstrap::SOURCE_UNKNOWN === $source || '' === $source ) {
			return self::source( 'unknown', '' );
		}

		return self::source( 'plugin', $source, self::plugin_display_name( $source ) );
	}

	/**
	 * The name a plugin gives itself in its header.
	 *
	 * @param string $folder Plugin folder name.
	 *
	 * @return string The name, or an empty string if it cannot be found.
	 */
	public static function plugin_display_name( $folder ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return self::display_name_in( get_plugins(), (string) $folder );
	}

	/**
	 * Find a plugin's header name in a list shaped like `get_plugins()`. The match is on the whole
	 * folder name, so `shaped-kit` does not pick up `shaped-kit-extras`.
	 *
	 * @param array<string, array<string, mixed>> $plugins Plugin headers keyed by `folder/file.php`.
	 * @param string                              $folder  Plugin folder name.
	 *
	 * @return string
	 */
	public static function display_name_in( $plugins, $folder ) {
		if ( '' === $folder || ! is_array( $plugins ) ) {
			return '';
		}

		foreach ( $plugins as $file => $header ) {
			if ( 0 !== strpos( (string) $file, $folder . '/' ) ) {
				continue;
			}

			$name = is_array( $header ) && isset( $header['Name'] ) && is_string( $header['Name'] ) ? trim( $header['Name'] ) : '';

			if ( '' !== $name ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * Environment diagnostics for the dashboard.
	 *
	 * Verified source:
	 * - wp_get_environment_type(): wp-includes/load.php:250
	 * - is_ssl(): wp-includes/load.php:1659
	 * - wp_is_application_passwords_available(): wp-includes/user.php:5169
	 *
	 * Note: Authorization header presence cannot be checked on this request because
	 * the dashboard calls this endpoint via cookie/nonce authentication. The live
	 * connection test probes header reachability using HTTP Basic auth requests.
	 *
	 * @return array{type: string, is_ssl: bool, app_passwords_available: bool}
	 */
	public static function environment_status() {
		return array(
			'type'                    => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'is_ssl'                  => is_ssl(),
			'app_passwords_available' => function_exists( 'wp_is_application_passwords_available' ) ? wp_is_application_passwords_available() : false,
		);
	}

	/**
	 * Build the source block.
	 *
	 * @param string $type         One of 'none', 'shaped-kit', 'plugin', 'unknown'.
	 * @param string $name         Folder name, or an empty string.
	 * @param string $display_name Header name of the plugin, or an empty string.
	 *
	 * @return array{type: string, name: string, display_name: string}
	 */
	private static function source( $type, $name, $display_name = '' ) {
		return array(
			'type'         => $type,
			'name'         => $name,
			'display_name' => $display_name,
		);
	}
}
