<?php
/**
 * OAuth REST routes: the protected resource metadata document (RFC 9728), the issuer's metadata in its
 * appended forms (RFC 8414, OpenID Connect Discovery 1.0 §4.1; plan O4.12), and the consent decision.
 *
 * A product endpoint's 401 names the metadata document (TransportGuard). The client reads `resource` and
 * the authorization server from it, then signs in. That route is public by design: it is discovery, holds
 * no secret, writes nothing and calls nothing remote, because clients fetch it several times per
 * connection.
 *
 * The decision route takes Allow or Deny from the consent screen and answers with the URL to send the
 * browser to. Only a browser session may call it: core's cookie check treats a request without the
 * `wp_rest` nonce as anonymous and refuses a bad one (wp-includes/rest-api.php:1134-1176), and a request
 * signed with an Application Password is refused (rest_get_authenticated_app_password(), rest-api.php:
 * 1235), so an app holding one cannot approve its own connection. The pending row must belong to the
 * signed-in user (Authorization::decide()).
 *
 * The token and revocation routes are public by design: the code, verifier and tokens are the
 * credentials, and the app is a public client with no secret. They read only the form-encoded body
 * (core fills it from `wp_unslash( $_POST )`, wp-includes/rest-api/class-wp-rest-server.php:379), never
 * the query string, where a secret would end up in logs. Every answer is `no-store` (RFC 6749 §5.1).
 * Errors are the JSON of RFC 6749 §5.2, and a parameter sent twice is refused there (§3.1, §3.2).
 *
 * The registration route (RFC 7591) is public by design too. Its request checks run at `rest_pre_dispatch`
 * (class-wp-rest-server.php:1079-1092), because core decodes a JSON body (:1115, class-wp-rest-request.php:
 * 905) before the permission callback (:1259): checked any later, a body could be decoded past the size
 * cap, and bad JSON would get core's error instead of the RFC one, or a 400 instead of 404 while OAuth is off.
 *
 * Verified sources (C1):
 * - register_rest_route(): wp-includes/rest-api.php (permission_callback required since 5.5).
 * - The site name is stored HTML-escaped (wp-includes/formatting.php:4998) and core decodes it for plain
 *   text the same way (wp-includes/functions.php:8332).
 *
 * @package ShapedKit
 */

namespace ShapedKit\Rest;

use ShapedKit\Audit\LogListener;
use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Admin\DashboardPage;
use ShapedKit\Mcp\KillSwitch;
use ShapedKit\Mcp\ProductRegistry;
use ShapedKit\Oauth\AttemptTrace;
use ShapedKit\Oauth\Authorization;
use ShapedKit\Oauth\BrowserDiscovery;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Lifecycle;
use ShapedKit\Oauth\Params;
use ShapedKit\Oauth\Policy;
use ShapedKit\Oauth\Registration;
use ShapedKit\Oauth\Schema;
use ShapedKit\Oauth\Tokens;
use ShapedKit\Oauth\WellKnown;
use Traversable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class OauthController
 */
final class OauthController {

	/**
	 * Route of the metadata document under the Kit namespace. TransportGuard builds the same URL.
	 */
	const METADATA_ROUTE = '/oauth/protected-resource/(?P<slug>[a-z0-9][a-z0-9_-]*)';

	/**
	 * Path under the Kit namespace that the issuer gets (plan O4.12 P1). Its metadata routes follow.
	 */
	public const ISSUER_PATH = '/oauth';

	/**
	 * The issuer's metadata appended to its path, as REST routes (dots escaped: routes are regexes). The
	 * OpenID form is the one the MCP spec lists for an issuer with a path that stays under the REST prefix,
	 * so a host that blocks root `/.well-known/` cannot block it (PRD E379).
	 */
	public const SERVER_METADATA_ROUTE = '/oauth/\.well-known/oauth-authorization-server';

	/** OpenID provider configuration of the issuer (OpenID Connect Discovery 1.0 §4.1). */
	public const OPENID_ROUTE = '/oauth/\.well-known/openid-configuration';

	/** The issuer's key set: always empty, the Kit signs no ID tokens (PRD E380). */
	public const JWKS_ROUTE = '/oauth/jwks';

	/**
	 * Seconds a client may cache the document.
	 */
	const MAX_AGE = 300;

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_registration' ), 10, 3 );
		add_filter( 'shaped_kit/oauth_connect_capability', array( __CLASS__, 'configured_connect_capability' ), 5 );
		add_filter( 'shaped_kit/oauth_status', array( __CLASS__, 'oauth_status' ), 10, 2 );
	}

	/**
	 * OAuth status for a product's own settings screen, asked through the filter
	 * `apply_filters( 'shaped_kit/oauth_status', null, $slug )` (products never call Kit code, D6). Null for a
	 * slug the Kit does not know, so the product hides its card. Nothing here is secret: the canonical URL is
	 * public discovery data, and the switch can only be changed in the Kit, after its checks (D-O13).
	 *
	 * Verified sources (C1): apply_filters( $hook_name, $value, ...$args ) wp-includes/plugin.php:174;
	 * admin_url() wp-includes/link-template.php:3573.
	 *
	 * @param mixed $status Value from earlier callbacks, null by default.
	 * @param mixed $slug   Product slug.
	 * @return array{enabled:bool,canonical_url:string,settings_url:string}|null
	 */
	public static function oauth_status( $status, $slug = '' ) {
		foreach ( ProductRegistry::all() as $entry ) {
			if ( $slug === $entry['slug'] ) {
				return array(
					'enabled'       => Endpoint::enabled(),
					'canonical_url' => Endpoint::endpoint_url( $slug ),
					'settings_url'  => admin_url( 'admin.php?page=' . DashboardPage::SLUG . '&tab=oauth' ),
				);
			}
		}

		return $status;
	}

	/**
	 * Route of the token endpoint. WellKnown advertises the same URL.
	 */
	public const TOKEN_ROUTE = '/oauth/token';

	/**
	 * Route of the revocation endpoint. WellKnown advertises the same URL.
	 */
	public const REVOKE_ROUTE = '/oauth/revoke';

	/**
	 * Route of the dynamic client registration endpoint.
	 */
	public const REGISTER_ROUTE = '/oauth/register';

	/**
	 * Dashboard settings route.
	 */
	public const SETTINGS_ROUTE = '/oauth/settings';

	/** Dashboard trust-policy route. */
	public const POLICY_ROUTE = '/oauth/policy';

	/** Dashboard connected-apps route. */
	public const CONNECTIONS_ROUTE = '/oauth/connections';

	/** Site option containing the connection capability. */
	public const CONNECT_CAPABILITY_OPTION = 'shaped_kit_oauth_connect_capability';

	/**
	 * Site option for open (dynamic) client registration. Off unless it holds '1': the MCP specification
	 * deprecates it from protocol version 2026-07-28, and the hosted clients use client metadata documents
	 * (review F5).
	 */
	public const OPEN_REGISTRATION_OPTION = 'shaped_kit_oauth_open_registration';

	/** Header carrying the short-lived server self-check credential. */
	public const SELF_CHECK_HEADER = 'X-Shaped-Kit-Self-Check';

	/** Lifetime of one server self-check credential. */
	public const SELF_CHECK_TTL = 30;

	/** Browser-run discovery test route. */
	public const DISCOVERY_ROUTE = '/oauth/discovery-test';

	/** Site option noting that loopback self-checks were skipped. */
	public const CHECKS_SKIPPED_OPTION = 'shaped_kit_oauth_checks_skipped';

	/**
	 * Register the metadata, decision, token and revocation routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			McpController::REST_NAMESPACE,
			self::REGISTER_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'register_client' ),
				'permission_callback' => array( __CLASS__, 'oauth_on' ),
			)
		);

		foreach ( array(
			self::TOKEN_ROUTE  => 'token',
			self::REVOKE_ROUTE => 'revoke',
		) as $route => $callback ) {
			register_rest_route(
				McpController::REST_NAMESPACE,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $callback ),
					// Public: the request's own code or token is the credential. Answers only while OAuth is on.
					'permission_callback' => array( __CLASS__, 'oauth_on' ),
				)
			);
		}

		register_rest_route(
			McpController::REST_NAMESPACE,
			AuthorizePage::DECISION_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'decision' ),
				'permission_callback' => array( __CLASS__, 'can_decide' ),
				'args'                => array(
					'pending_id' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 64,
					),
					'allow'      => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'resource'   => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 512,
					),
				),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::METADATA_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'protected_resource' ),
				// Public: discovery must work before the client has any credential (RFC 9728 §3).
				'permission_callback' => '__return_true',
			)
		);

		foreach ( array(
			self::SERVER_METADATA_ROUTE => 'server_metadata',
			self::OPENID_ROUTE          => 'openid_configuration',
			self::JWKS_ROUTE            => 'jwks',
		) as $route => $callback ) {
			register_rest_route(
				McpController::REST_NAMESPACE,
				$route,
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, $callback ),
					// Public: discovery must work before the client has any credential (RFC 8414 §3).
					'permission_callback' => '__return_true',
				)
			);
		}

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::SETTINGS_ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_settings' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_settings' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
					'args'                => array(
						'enabled'                      => array( 'type' => 'boolean' ),
						'confirm_disable'              => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'turn_on_anyway'               => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'browser_discovery_credential' => array(
							'type'      => 'string',
							'maxLength' => 64,
						),
						'connect_capability'           => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'open_registration'            => array( 'type' => 'boolean' ),
					),
				),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::DISCOVERY_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'discovery_test' ),
				'permission_callback' => array( McpController::class, 'can_manage' ),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::POLICY_ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_policy' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_policy' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
					'args'                => array(
						'mode'                => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 8,
						),
						'origins'             => array(
							'type'     => 'array',
							'default'  => array(),
							'maxItems' => 100,
						),
						'cimd_urls'           => array(
							'type'     => 'array',
							'default'  => array(),
							'maxItems' => 100,
						),
						'confirm_tighten'     => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// No item cap: the list must equal the server's own affected list, which has no fixed size
						// (review R2-11); the route is admin-only and the body is bounded by the server's post size.
						'affected_client_ids' => array(
							'type'    => 'array',
							'default' => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::CONNECTIONS_ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_connections' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'disconnect_all_connections' ),
					'permission_callback' => array( McpController::class, 'can_manage' ),
					'args'                => array(
						'confirm' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			McpController::REST_NAMESPACE,
			self::CONNECTIONS_ROUTE . '/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'disconnect_connection' ),
				'permission_callback' => array( McpController::class, 'can_manage' ),
				'args'                => array(
					'id' => array(
						'required' => true,
						'type'     => 'integer',
						'min'      => 1,
					),
				),
			)
		);
	}

	/**
	 * Return live OAuth connections for the administrator dashboard: activated, not revoked, before the
	 * absolute end, and holding a refresh token that can still be used (a grant whose last refresh token
	 * expired can never be used again, so it is not shown as connected).
	 *
	 * Each row says whether its user still exists and may still connect, so leftovers of a failed lifecycle
	 * revoke (PRD E290) and users who lost the capability (E326) can be seen and disconnected by hand.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_connections() {
		if ( '' === (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			return rest_ensure_response( array() );
		}

		global $wpdb;
		$grants  = Schema::grants_table();
		$clients = Schema::clients_table();
		$tokens  = Schema::tokens_table();
		$now     = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus constants; values are prepared.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, g.client_id, g.client_name, g.user_id, g.resource, g.activated_at, g.last_used_at, c.type, c.redirect_uris
				FROM {$grants} g LEFT JOIN {$clients} c ON BINARY c.client_id = BINARY g.client_id
				WHERE g.activated_at IS NOT NULL AND g.revoked_at IS NULL AND ( g.absolute_expires_at IS NULL OR g.absolute_expires_at > %d )
					AND EXISTS ( SELECT 1 FROM {$tokens} t WHERE t.grant_id = g.id AND t.kind = 'refresh' AND t.used_at IS NULL AND t.revoked_at IS NULL AND t.expires_at > %d )
				ORDER BY g.activated_at DESC, g.id DESC",
				$now,
				$now
			)
		);
		// phpcs:enable
		// get_results() returns an empty array on a failed query; last_error tells the two apart (PRD E322).
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The connected apps could not be loaded.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		cache_users( array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) ) );
		$capability = AuthorizePage::capability();
		// The grant stores the product's endpoint URL; the owner reads the product's name (as ConnectEmail does).
		$products = array();
		foreach ( ProductRegistry::all() as $entry ) {
			$products[ Endpoint::endpoint_url( $entry['slug'] ) ] = trim( wp_strip_all_tags( (string) $entry['name'] ) );
		}
		$connections = array();
		foreach ( $rows as $row ) {
			$type  = (string) $row->type;
			$hosts = array();
			foreach ( (array) json_decode( (string) $row->redirect_uris, true ) as $redirect_uri ) {
				$host = is_string( $redirect_uri ) ? wp_parse_url( $redirect_uri, PHP_URL_HOST ) : null;
				if ( is_string( $host ) && '' !== $host && ! in_array( strtolower( $host ), $hosts, true ) ) {
					$hosts[] = strtolower( $host );
				}
			}
			// A metadata-document client is identified by the host of its client ID URL (plan O3-13); a
			// registered client has only its self-declared redirects, so every host is shown, not the first.
			$publisher     = Clients::TYPE_CIMD === $type ? wp_parse_url( (string) $row->client_id, PHP_URL_HOST ) : null;
			$user          = get_userdata( (int) $row->user_id );
			$connections[] = array(
				'id'               => (int) $row->id,
				'client_id'        => (string) $row->client_id,
				'client_name'      => (string) $row->client_name,
				'client_type'      => $type,
				'publisher_host'   => is_string( $publisher ) ? strtolower( $publisher ) : '',
				'redirect_hosts'   => $hosts,
				'resource'         => (string) $row->resource,
				'product_name'     => $products[ (string) $row->resource ] ?? '',
				'user_id'          => (int) $row->user_id,
				'user_name'        => $user ? (string) $user->display_name : '',
				'user_exists'      => false !== $user,
				'user_can_connect' => false !== $user && user_can( $user, $capability ),
				'connected_at'     => (int) $row->activated_at,
				'last_used_at'     => null === $row->last_used_at ? null : (int) $row->last_used_at,
			);
		}

		return rest_ensure_response( $connections );
	}

	/**
	 * Disconnect one administrator-selected OAuth connection on the current site. One conditional UPDATE:
	 * a missing or already revoked grant changes no row and answers 404, so a replay or a concurrent second
	 * request never reports a disconnect it did not make.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function disconnect_connection( WP_REST_Request $request ) {
		$grant_id = (int) $request->get_param( 'id' );
		$changed  = 0;
		$grant    = null;

		if ( $grant_id > 0 && '' !== (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			global $wpdb;
			$grants = Schema::grants_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; value is prepared.
			$grant = $wpdb->get_row( $wpdb->prepare( "SELECT client_name, user_id FROM {$grants} WHERE id = %d AND revoked_at IS NULL", $grant_id ) );
			if ( '' !== $wpdb->last_error ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connection could not be disconnected.', 'shaped-kit' ), array( 'status' => 500 ) );
			}

			if ( $grant ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; values are prepared.
				$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d WHERE id = %d AND revoked_at IS NULL", time(), $grant_id ) );
			}
		}

		if ( false === $changed ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connection could not be disconnected.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		if ( 1 !== $changed ) {
			return new WP_Error( 'connection_not_found', __( 'The OAuth connection was not found.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		// Filed under the administrator who acted; whose connection it was is the grant's own record.
		LogListener::on_oauth_event(
			array(
				'event'         => 'disconnected',
				'client_name'   => (string) $grant->client_name,
				'user_id'       => get_current_user_id(),
				'argument_keys' => array( 'grant_id', 'connection_user' ),
				'error_id'      => 'admin_disconnect',
			)
		);

		return rest_ensure_response(
			array(
				'disconnected' => true,
				'id'           => $grant_id,
			)
		);
	}

	/**
	 * Disconnect every OAuth connection on the current site. Like switching OAuth off, it needs an explicit
	 * confirmation while live connections exist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function disconnect_all_connections( WP_REST_Request $request ) {
		$count = self::live_grant_count();
		if ( is_wp_error( $count ) ) {
			return $count;
		}

		if ( $count > 0 && ! rest_sanitize_boolean( $request->get_param( 'confirm' ) ) ) {
			return new WP_Error(
				'confirmation_required',
				__( 'Confirm that every connected app will be disconnected.', 'shaped-kit' ),
				array(
					'status'      => 400,
					'connections' => $count,
				)
			);
		}

		// Lifecycle::revoke_all() writes the audit row, and only when it ended a grant.
		if ( ! Lifecycle::revoke_all() ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connections could not be disconnected.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'disconnected' => true ) );
	}

	/**
	 * Return OAuth switch state and the server-side checks required before enabling it, and how far the
	 * hosted client's last sign-in got (`claude_trace`, PRD E354).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_settings() {
		$count = self::live_grant_count();
		if ( is_wp_error( $count ) ) {
			return $count;
		}

		$products = array();
		foreach ( ProductRegistry::all() as $entry ) {
			$products[ $entry['slug'] ] = array(
				'name'          => trim( wp_strip_all_tags( (string) $entry['name'] ) ),
				'canonical_url' => Endpoint::endpoint_url( $entry['slug'] ),
			);
		}

		$locked = KillSwitch::source();

		return rest_ensure_response(
			array(
				'enabled'                 => Endpoint::enabled(),
				// The site-level lock: 'constant', 'filter' or '' (K-6).
				'locked'                  => '' !== $locked,
				'locked_source'           => $locked,
				// Switched on, but held off by an insecure stored address (review F1, E357).
				'paused_insecure_address' => Endpoint::switched_on() && ! Endpoint::secure_site(),
				// Switched on with secure addresses, but this request reached WordPress as plain http (review F1).
				'paused_insecure_request' => Endpoint::switched_on() && Endpoint::secure_site() && ! Endpoint::secure_request(),
				'live_connections'        => $count,
				'connect_capability'      => self::configured_connect_capability( 'manage_options' ),
				'open_registration'       => self::open_registration(),
				'registration_refused'    => self::registration_refused(),
				'checks'                  => array(),
				'checks_skipped'          => '1' === (string) get_option( self::CHECKS_SKIPPED_OPTION, '0' ),
				'products'                => $products,
				'claude_trace'            => AttemptTrace::summary( time() ),
			)
		);
	}

	/**
	 * Issue a short-lived browser credential and return canonical discovery targets for switched-on products.
	 *
	 * The credential is returned once, is bound to the requesting administrator, and is accepted only by the
	 * discovery endpoints in the next phase. It is never included in a URL.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function discovery_test() {
		$locked = KillSwitch::refusal();
		if ( null !== $locked ) {
			return $locked;
		}

		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not allowed to run the discovery test.', 'shaped-kit' ), array( 'status' => 403 ) );
		}

		$token = BrowserDiscovery::mint( $user_id );

		$products = array();
		foreach ( ProductRegistry::all() as $entry ) {
			if ( true !== $entry['enabled'] ) {
				continue;
			}

			$resource = Endpoint::endpoint_url( $entry['slug'] );
			$path     = wp_parse_url( $resource, PHP_URL_PATH );
			if ( '' === $resource || ! is_string( $path ) || '' === $path ) {
				continue;
			}

			$metadata      = Endpoint::rest_url( McpController::REST_NAMESPACE . '/oauth/protected-resource/' . $entry['slug'] );
			$path_metadata = Endpoint::origin() . WellKnown::PRM_PATH . $path;
			$products[]    = array(
				'slug'                       => $entry['slug'],
				'name'                       => trim( wp_strip_all_tags( (string) $entry['name'] ) ),
				'canonical_url'              => $resource,
				'protected_resource_url'     => $metadata,
				'path_inserted_resource_url' => $path_metadata,
				'authorization_server_url'   => self::openid_url(),
				'issuer'                     => Endpoint::issuer(),
				'expected_resource'          => $resource,
			);
		}

		return rest_ensure_response(
			array(
				'credential'    => $token,
				'expires_in'    => BrowserDiscovery::TTL,
				// While off, every answer must arrive uncached (no-store); the browser checks that.
				'oauth_enabled' => Endpoint::enabled(),
				'products'      => $products,
			)
		);
	}

	/**
	 * Whether this administrator's browser was served every discovery answer the switched-on products need:
	 * the authorization server metadata, and each product's MCP challenge and protected-resource document.
	 *
	 * @param string $token Browser credential.
	 * @return bool
	 */
	private static function browser_discovery_passed( string $token ): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$required = array( 'as' );
		foreach ( ProductRegistry::all() as $entry ) {
			if ( true === $entry['enabled'] ) {
				$required[] = 'mcp:' . $entry['slug'];
				$required[] = 'prm:' . $entry['slug'];
			}
		}

		return BrowserDiscovery::passed( $token, get_current_user_id(), $required );
	}

	/**
	 * Save the OAuth switch after the required confirmation or self-checks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$has_enabled    = null !== $request->get_param( 'enabled' );
		$has_capability = null !== $request->get_param( 'connect_capability' );
		$has_open       = null !== $request->get_param( 'open_registration' );

		if ( ! $has_enabled && ! $has_capability && ! $has_open ) {
			return new WP_Error( 'invalid_settings', __( 'No OAuth setting was supplied.', 'shaped-kit' ), array( 'status' => 400 ) );
		}

		// While the site-level lock is on, a request that would grant access is refused whole, before any
		// field is written; switching off and the capability still save (K-5).
		$turns_on = ( $has_enabled && rest_sanitize_boolean( $request->get_param( 'enabled' ) ) )
			|| ( $has_open && rest_sanitize_boolean( $request->get_param( 'open_registration' ) ) );
		$locked   = $turns_on ? KillSwitch::refusal() : null;
		if ( null !== $locked ) {
			return $locked;
		}

		if ( $has_capability ) {
			$capability = trim( (string) $request->get_param( 'connect_capability' ) );
			if ( '' === $capability || 1 === preg_match( '/[\x00-\x20\x7F]/', $capability ) || ! self::capability_is_registered( $capability ) ) {
				return new WP_Error( 'invalid_capability', __( 'The connection capability is not registered on this site.', 'shaped-kit' ), array( 'status' => 400 ) );
			}

			if ( ! update_option( self::CONNECT_CAPABILITY_OPTION, $capability ) && self::configured_connect_capability( 'manage_options' ) !== $capability ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The connection capability could not be saved.', 'shaped-kit' ), array( 'status' => 500 ) );
			}
		}

		if ( $has_open ) {
			// Existing open-registration clients keep working either way; only new registrations stop.
			$open = rest_sanitize_boolean( $request->get_param( 'open_registration' ) );
			if ( ! update_option( self::OPEN_REGISTRATION_OPTION, $open ? '1' : '0' ) && self::open_registration() !== $open ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The open registration setting could not be saved.', 'shaped-kit' ), array( 'status' => 500 ) );
			}
		}

		if ( ! $has_enabled ) {
			return self::get_settings();
		}

		$enabled = rest_sanitize_boolean( $request->get_param( 'enabled' ) );

		if ( ! $enabled ) {
			$count = self::live_grant_count();
			if ( is_wp_error( $count ) ) {
				return $count;
			}

			if ( $count > 0 && ! rest_sanitize_boolean( $request->get_param( 'confirm_disable' ) ) ) {
				return new WP_Error(
					'confirmation_required',
					__( 'Confirm that switching OAuth off will disconnect every connection.', 'shaped-kit' ),
					array(
						'status'      => 400,
						'connections' => $count,
					)
				);
			}

			// The stored switch, not enabled(): on an http site enabled() is false while the option still says on.
			if ( Endpoint::switched_on() && ! update_option( Endpoint::OPTION_ENABLED, '0' ) ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth switch could not be turned off.', 'shaped-kit' ), array( 'status' => 500 ) );
			}

			// The switch change itself revokes through Lifecycle::on_switch_changed(), which logs; this call
			// covers a switch that was already off and changes nothing otherwise.
			if ( ! Lifecycle::revoke_all() ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connections could not be disconnected.', 'shaped-kit' ), array( 'status' => 500 ) );
			}

			delete_option( self::CHECKS_SKIPPED_OPTION );
		} else {
			$checks = self::self_checks();
			$failed = array();
			foreach ( $checks as $key => $check ) {
				if ( ! $check['ok'] ) {
					$failed[] = $key;
				}
			}

			$anyway     = rest_sanitize_boolean( $request->get_param( 'turn_on_anyway' ) );
			$credential = (string) $request->get_param( 'browser_discovery_credential' );
			$browser    = self::browser_discovery_passed( $credential );
			// Only loopback failures may be overridden; a host that blocks self-requests fails any subset of them.
			$loopback_only = array() === array_diff( $failed, array( 'loopback_as', 'loopback_token', 'loopback_mcp', 'loopback_prm' ) );
			if ( ! empty( $failed ) && ( ! $anyway || ! $browser || ! $loopback_only ) ) {
				return new WP_Error(
					'self_check_failed',
					__( 'The OAuth self-checks did not pass.', 'shaped-kit' ),
					array(
						'status' => 400,
						'checks' => $checks,
					)
				);
			}

			// No grant can start while the switch is off, so any still live predates it: a revoke that failed at
			// switch-off would otherwise come back to life here (review R2-12). Already on: nothing to clear.
			if ( ! Endpoint::switched_on() && ! Lifecycle::revoke_all() ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'Earlier OAuth connections could not be cleared, so OAuth stays off. Try again.', 'shaped-kit' ), array( 'status' => 500 ) );
			}

			if ( ! update_option( Endpoint::OPTION_ENABLED, '1' ) && ! Endpoint::switched_on() ) {
				return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth switch could not be turned on.', 'shaped-kit' ), array( 'status' => 500 ) );
			}

			if ( ! empty( $failed ) && $anyway ) {
				update_option( self::CHECKS_SKIPPED_OPTION, '1' );
				// One credential turns OAuth on once.
				BrowserDiscovery::consume( $credential );
			} else {
				delete_option( self::CHECKS_SKIPPED_OPTION );
			}
		}

		return self::get_settings();
	}

	/**
	 * Read the configured connection capability while preserving the existing filter contract.
	 *
	 * @param mixed $fallback Filter value supplied by the caller.
	 * @return string
	 */
	public static function configured_connect_capability( $fallback ): string {
		$value = get_option( self::CONNECT_CAPABILITY_OPTION, $fallback );

		return is_string( $value ) && '' !== $value && 1 !== preg_match( '/[\x00-\x20\x7F]/', $value ) ? $value : (string) $fallback;
	}

	/**
	 * Is open (dynamic) client registration allowed on this site?
	 *
	 * @return bool
	 */
	public static function open_registration(): bool {
		$value = get_option( self::OPEN_REGISTRATION_OPTION, '' );

		return is_scalar( $value ) && '1' === (string) $value;
	}

	/**
	 * The last refused registration as the dashboard shows it, or null when none is stored or the stored
	 * value is not one Registration::note_refusal() writes.
	 *
	 * @return array{at:int,reason:string}|null
	 */
	private static function registration_refused(): ?array {
		$note = get_option( Registration::REFUSED_OPTION );

		if ( ! is_array( $note ) || ! isset( $note['at'], $note['reason'] ) || ! is_int( $note['at'] ) || $note['at'] < 1 || ! in_array( $note['reason'], array( 'address_limit', 'pool_full' ), true ) ) {
			return null;
		}

		return array(
			'at'     => $note['at'],
			'reason' => $note['reason'],
		);
	}

	/**
	 * Whether a capability name exists on at least one current site role.
	 *
	 * @param string $capability Capability name.
	 * @return bool
	 */
	private static function capability_is_registered( string $capability ): bool {
		foreach ( wp_roles()->roles as $role ) {
			if ( isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) && array_key_exists( $capability, $role['capabilities'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return the normalized trust policy and active connections it would affect.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_policy() {
		// Not candidate( get_option( ..., array() ) ): an empty array normalizes to `only`, while an absent
		// option is enforced as `any` (Policy.php read()), so the screen would show a policy no request uses.
		$policy   = Policy::current();
		$affected = self::affected_policy_clients( $policy );
		if ( is_wp_error( $affected ) ) {
			return $affected;
		}

		return rest_ensure_response(
			array(
				'policy'         => $policy,
				'affected_apps'  => $affected,
				'confirm_needed' => ! empty( $affected ),
			)
		);
	}

	/**
	 * Save a trust policy after disclosing and confirming connections that would no longer pass it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_policy( WP_REST_Request $request ) {
		$mode = (string) $request->get_param( 'mode' );
		if ( Policy::MODE_ANY !== $mode && Policy::MODE_ONLY !== $mode ) {
			return new WP_Error( 'invalid_policy', __( 'The trust policy mode is invalid.', 'shaped-kit' ), array( 'status' => 400 ) );
		}

		$candidate = Policy::candidate(
			array(
				'mode'      => $mode,
				'origins'   => $request->get_param( 'origins' ),
				'cimd_urls' => $request->get_param( 'cimd_urls' ),
			)
		);
		$affected  = self::affected_policy_clients( $candidate );
		if ( is_wp_error( $affected ) ) {
			return $affected;
		}

		if ( ! empty( $affected ) && ! rest_sanitize_boolean( $request->get_param( 'confirm_tighten' ) ) ) {
			return new WP_Error(
				'confirmation_required',
				__( 'Confirm that this policy will disconnect the listed apps.', 'shaped-kit' ),
				array(
					'status'              => 400,
					'policy'              => $candidate,
					'affected_apps'       => $affected,
					'affected_client_ids' => wp_list_pluck( $affected, 'client_id' ),
				)
			);
		}

		if ( ! empty( $affected ) ) {
			$confirmed_ids = $request->get_param( 'affected_client_ids' );
			if ( ! is_array( $confirmed_ids ) ) {
				return new WP_Error( 'invalid_affected_apps', __( 'The affected app list is invalid.', 'shaped-kit' ), array( 'status' => 400 ) );
			}

			foreach ( $confirmed_ids as $confirmed_id ) {
				if ( ! is_string( $confirmed_id ) || '' === $confirmed_id ) {
					return new WP_Error( 'invalid_affected_apps', __( 'The affected app list is invalid.', 'shaped-kit' ), array( 'status' => 400 ) );
				}
			}

			$confirmed_ids = array_values( array_unique( $confirmed_ids ) );
			$affected_ids  = wp_list_pluck( $affected, 'client_id' );
			sort( $confirmed_ids );
			sort( $affected_ids );
			if ( $confirmed_ids !== $affected_ids ) {
				return new WP_Error(
					'affected_apps_changed',
					__( 'The affected app list changed. Review it again before saving.', 'shaped-kit' ),
					array(
						'status'              => 409,
						'affected_apps'       => $affected,
						'affected_client_ids' => wp_list_pluck( $affected, 'client_id' ),
					)
				);
			}
		}

		$policy              = get_option( Policy::OPTION, array() );
		$policy              = is_array( $policy ) ? $policy : array();
		$policy['mode']      = $candidate['mode'];
		$policy['origins']   = $candidate['origins'];
		$policy['cimd_urls'] = $candidate['cimd_urls'];

		if ( ! update_option( Policy::OPTION, $policy ) && Policy::candidate( get_option( Policy::OPTION, array() ) ) !== $candidate ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The trust policy could not be saved.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		$affected = self::affected_policy_clients( $candidate );
		if ( is_wp_error( $affected ) ) {
			return $affected;
		}

		if ( ! empty( $affected ) && ! self::revoke_policy_clients( $affected ) ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The affected app connections could not be disconnected.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		foreach ( $affected as $app ) {
			LogListener::on_oauth_event(
				array(
					'event'         => 'disconnected',
					'client_name'   => (string) $app['client_name'],
					'user_id'       => get_current_user_id(),
					'argument_keys' => array( 'client_id' ),
					'error_id'      => 'policy_tightened',
				)
			);
		}

		return self::get_policy();
	}

	/**
	 * Run the checks that can be performed by the server without changing site state.
	 *
	 * @return array<string,array{ok:bool,code:string}>
	 */
	private static function self_checks(): array {
		$headers = self::self_check_headers();
		$home    = wp_parse_url( (string) get_option( 'home' ) );
		$siteurl = wp_parse_url( (string) get_option( 'siteurl' ) );
		$env     = wp_get_environment_type();
		$home_ok = Endpoint::secure_url( (string) get_option( 'home' ), $env );
		$site_ok = Endpoint::secure_url( (string) get_option( 'siteurl' ), $env );

		$checks = array(
			'home_https'    => array(
				'ok'   => $home_ok,
				'code' => $home_ok ? 'ok' : 'home_not_https',
			),
			'siteurl_https' => array(
				'ok'   => $site_ok,
				'code' => $site_ok ? 'ok' : 'siteurl_not_https',
			),
			// This admin request must be seen as https, or every OAuth request would be too: a proxy that ends
			// TLS without setting HTTPS for WordPress would leave OAuth off (review F1). Never overridable.
			'https_request' => array(
				'ok'   => Endpoint::secure_request(),
				'code' => Endpoint::secure_request() ? 'ok' : 'request_not_https',
			),
			'pretty_urls'   => array(
				'ok'   => '' !== (string) get_option( 'permalink_structure', '' ),
				'code' => '' !== (string) get_option( 'permalink_structure', '' ) ? 'ok' : 'plain_permalinks',
			),
			'host_root'     => array(
				'ok'   => self::root_url( $home ) && self::root_url( $siteurl ),
				'code' => self::root_url( $home ) && self::root_url( $siteurl ) ? 'ok' : 'subdirectory_install',
			),
		);

		$issuer                = Endpoint::issuer();
		$token_url             = Endpoint::rest_url( McpController::REST_NAMESPACE . self::TOKEN_ROUTE );
		$as                    = self::remote_json( self::openid_url(), 'GET', $headers );
		$as_status_ok          = ! is_wp_error( $as ) && 200 === $as['status'];
		$as_metadata_ok        = $as_status_ok && ( $as['body']['issuer'] ?? '' ) === $issuer && ( $as['body']['token_endpoint'] ?? '' ) === $token_url;
		$checks['loopback_as'] = array(
			'ok'   => $as_metadata_ok,
			'code' => is_wp_error( $as ) ? 'request_failed' : ( $as_metadata_ok ? 'ok' : ( $as_status_ok ? 'unexpected_metadata' : 'unexpected_status' ) ),
		);

		$token                    = self::remote_json( $token_url, 'POST', $headers );
		$checks['loopback_token'] = array(
			'ok'   => ! is_wp_error( $token ) && 400 === $token['status'] && is_array( $token['body'] ) && isset( $token['body']['error'] ),
			'code' => is_wp_error( $token ) ? 'request_failed' : ( 400 === $token['status'] && is_array( $token['body'] ) && isset( $token['body']['error'] ) ? 'ok' : 'unexpected_status' ),
		);

		$product = null;
		foreach ( ProductRegistry::all() as $entry ) {
			if ( true === $entry['enabled'] ) {
				$product = $entry;
				break;
			}
		}
		if ( null === $product ) {
			$checks['loopback_mcp'] = array(
				'ok'   => true,
				'code' => 'no_product_to_check',
			);
			$checks['loopback_prm'] = array(
				'ok'   => true,
				'code' => 'no_product_to_check',
			);
		} else {
			$mcp                    = self::remote_json( Endpoint::endpoint_url( $product['slug'] ), 'GET', $headers );
			$mcp_status_ok          = ! is_wp_error( $mcp ) && 401 === $mcp['status'];
			$mcp_challenge_ok       = $mcp_status_ok && false !== strpos( strtolower( (string) ( $mcp['headers']['www-authenticate'] ?? '' ) ), 'resource_metadata=' );
			$checks['loopback_mcp'] = array(
				'ok'   => $mcp_challenge_ok,
				'code' => is_wp_error( $mcp ) ? 'request_failed' : ( $mcp_challenge_ok ? 'ok' : ( $mcp_status_ok ? 'missing_challenge' : 'unexpected_status' ) ),
			);

			$resource = Endpoint::endpoint_url( $product['slug'] );
			$prm_url  = Endpoint::origin() . WellKnown::PRM_PATH . wp_parse_url( $resource, PHP_URL_PATH );
			$prm      = self::remote_json( $prm_url, 'GET', $headers );
			$prm_ok   = ! is_wp_error( $prm ) && 200 === $prm['status'] && ( $prm['body']['resource'] ?? '' ) === $resource;

			// Plan lesson L-2: the resource must come from the stored home, never the request Host. Name-based
			// hosting may route a foreign Host elsewhere, so only a 200 that names another resource fails.
			$spoofed   = $prm_ok ? self::remote_json( $prm_url, 'GET', array_merge( $headers, array( 'Host' => 'invalid.example' ) ) ) : null;
			$from_host = is_array( $spoofed ) && 200 === $spoofed['status'] && ( $spoofed['body']['resource'] ?? '' ) !== $resource;

			$checks['loopback_prm'] = array(
				'ok'   => $prm_ok && ! $from_host,
				'code' => is_wp_error( $prm ) ? 'request_failed' : ( $from_host ? 'resource_from_host' : ( $prm_ok ? 'ok' : 'unexpected_status' ) ),
			);
		}

		// The credential is needed only for the requests above.
		delete_transient( self::self_check_key( $headers[ self::SELF_CHECK_HEADER ] ) );

		return $checks;
	}

	/**
	 * Make one bounded JSON self-check request.
	 *
	 * @param string $url     URL.
	 * @param string $method  HTTP method.
	 * @param array  $headers Optional headers.
	 * @return array{status:int,headers:array,body:array}|WP_Error
	 */
	private static function remote_json( string $url, string $method, array $headers = array() ) {
		if ( '' === $url ) {
			return new WP_Error( 'invalid_url' );
		}

		$args     = array(
			'timeout'   => 5,
			'sslverify' => true,
			'headers'   => $headers,
		);
		$response = 'POST' === $method ? wp_remote_post( $url, $args ) : wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$raw_headers = wp_remote_retrieve_headers( $response );
		$headers     = array();
		if ( $raw_headers instanceof Traversable || is_array( $raw_headers ) ) {
			// Core wraps headers in CaseInsensitiveDictionary (protected $data), so (array) loses the keys.
			foreach ( $raw_headers as $name => $value ) {
				$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => is_array( $body ) ? $body : array(),
		);
	}

	/**
	 * Create the temporary credential used only by this request's loopback checks.
	 *
	 * @return array<string,string>
	 */
	private static function self_check_headers(): array {
		$token = 'skcheck_' . bin2hex( random_bytes( 16 ) );
		set_transient( self::self_check_key( $token ), '1', self::SELF_CHECK_TTL );

		return array( self::SELF_CHECK_HEADER => $token );
	}

	/**
	 * Whether the current request carries a valid short-lived self-check credential.
	 *
	 * @return bool
	 */
	public static function self_check_allowed(): bool {
		if ( KillSwitch::active() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Credential is compared byte-for-byte.
		$token = isset( $_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] ) && is_string( $_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] ) ? wp_unslash( $_SERVER['HTTP_X_SHAPED_KIT_SELF_CHECK'] ) : '';
		return 1 === preg_match( '/^skcheck_[a-f0-9]{32}$/D', $token ) && '1' === get_transient( self::self_check_key( $token ) );
	}

	/**
	 * Keep the temporary credential's option key within WordPress's transient key limit.
	 *
	 * @param string $token Credential.
	 * @return string
	 */
	private static function self_check_key( string $token ): string {
		return 'shaped_kit_sc_' . hash( 'sha256', $token );
	}

	/**
	 * The token route may answer the internal self-check while OAuth is still off.
	 *
	 * @param WP_REST_Request|null $request REST request.
	 * @return true|WP_Error
	 */
	public static function oauth_on( $request = null ) {
		if ( Endpoint::enabled() ) {
			return true;
		}

		if ( $request instanceof WP_REST_Request && '/' . McpController::REST_NAMESPACE . self::TOKEN_ROUTE === $request->get_route() && 'POST' === $request->get_method() && self::self_check_allowed() ) {
			return true;
		}

		if ( $request instanceof WP_REST_Request && '/' . McpController::REST_NAMESPACE . self::METADATA_ROUTE === $request->get_route() && 'GET' === $request->get_method() && BrowserDiscovery::allowed() ) {
			return true;
		}

		return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
	}

	/**
	 * List active client registrations that fail a candidate policy.
	 *
	 * @param array $policy Normalized candidate policy.
	 * @return array<int,array{client_id:string,client_name:string,connections:int,reason:string}>|WP_Error
	 */
	private static function affected_policy_clients( array $policy ) {
		if ( '' === (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			return array();
		}

		global $wpdb;
		$grants  = Schema::grants_table();
		$clients = Schema::clients_table();
		$query   = "SELECT g.client_id, MAX(g.client_name) AS client_name, COUNT(*) AS connections, c.type, c.redirect_uris
			FROM {$grants} g LEFT JOIN {$clients} c ON BINARY c.client_id = BINARY g.client_id
			WHERE g.activated_at IS NOT NULL AND g.revoked_at IS NULL
			GROUP BY g.client_id, c.type, c.redirect_uris";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names are the site prefix plus constants; the query has no values.
		$rows = $wpdb->get_results( $query );
		// get_results() returns an empty array on a failed query (wp-includes/class-wpdb.php:3213-3221); only
		// last_error, cleared by flush() at the start of every query (:2237), tells failure from "no rows".
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connections could not be checked.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		$affected = array();
		foreach ( $rows as $row ) {
			$client = array(
				'client_id'     => (string) $row->client_id,
				'client_name'   => (string) $row->client_name,
				'type'          => (string) $row->type,
				'redirect_uris' => json_decode( (string) $row->redirect_uris, true ),
			);
			if ( ! Policy::client_passes_under( $client, $policy ) ) {
				$affected[] = array(
					'client_id'   => $client['client_id'],
					'client_name' => $client['client_name'],
					'connections' => (int) $row->connections,
					'reason'      => self::policy_failure_reason( $client ),
				);
			}
		}

		return $affected;
	}

	/**
	 * Explain why a connected client fails a restrictive policy.
	 *
	 * @param array $client Client registration shape.
	 * @return string
	 */
	private static function policy_failure_reason( array $client ): string {
		if ( ! isset( $client['type'] ) || '' === $client['type'] || ! is_array( $client['redirect_uris'] ?? null ) ) {
			return __( 'The client registration is no longer available.', 'shaped-kit' );
		}

		if ( Clients::TYPE_CIMD === $client['type'] ) {
			return __( 'The client metadata URL is not in the allowed list.', 'shaped-kit' );
		}

		return __( 'The client registered a redirect outside the allowed list.', 'shaped-kit' );
	}

	/**
	 * Revoke all active grants belonging to the disclosed clients in one set-based update.
	 *
	 * @param array $affected Affected client disclosure rows.
	 * @return bool
	 */
	private static function revoke_policy_clients( array $affected ): bool {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'strval', wp_list_pluck( $affected, 'client_id' ) ) ) );
		if ( array() === $ids ) {
			return true;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
		$values       = array_merge( array( time() ), $ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The table name is the site prefix plus a constant and the placeholder list is generated from the client count.
		$query = $wpdb->prepare( 'UPDATE ' . Schema::grants_table() . " SET revoked_at = %d WHERE revoked_at IS NULL AND client_id IN ({$placeholders})", $values );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; this is a deliberate set-based revocation.
		return false !== $wpdb->query( $query );
	}

	/**
	 * Count live grants on the current site.
	 *
	 * @return int|WP_Error
	 */
	private static function live_grant_count() {
		if ( '' === (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			return 0;
		}

		global $wpdb;
		$table = Schema::grants_table();
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE activated_at IS NOT NULL AND ( absolute_expires_at IS NULL OR absolute_expires_at > %d ) AND revoked_at IS NULL", time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; the value is prepared.
		if ( null === $count ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The OAuth connections could not be counted.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		return (int) $count;
	}

	/**
	 * Whether a parsed URL has no path component.
	 *
	 * @param array|false $parts Parsed URL.
	 * @return bool
	 */
	private static function root_url( $parts ): bool {
		return is_array( $parts ) && '' === untrailingslashit( (string) ( $parts['path'] ?? '' ) );
	}

	/**
	 * Register a public client through RFC 7591's JSON endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function register_client( WP_REST_Request $request ): WP_REST_Response {
		$error = self::registration_request_error( $request );

		if ( null !== $error ) {
			return self::registration_response( $error );
		}

		return self::registration_response( Registration::register( (array) $request->get_json_params(), time() ), 201 );
	}

	/**
	 * Check a registration request before core decodes its body: 404 while OAuth or open registration is
	 * off, then the transport checks. Other requests pass through unchanged.
	 *
	 * @param mixed           $result  Earlier filter result.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function guard_registration( $result, $server, $request ) {
		$route = '/' . McpController::REST_NAMESPACE . self::REGISTER_ROUTE;

		// Core matches routes case-insensitively (class-wp-rest-server.php:1172).
		if ( null !== $result || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() || strtolower( $route ) !== strtolower( $request->get_route() ) ) {
			return $result;
		}

		$permission = self::oauth_on();

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		// Open registration off: the same answer as OAuth off, before the body is read.
		if ( ! self::open_registration() ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		$error = self::registration_request_error( $request );

		return null === $error ? null : self::registration_response( $error );
	}

	/**
	 * The transport checks of a registration request: JSON content type, body within BODY_MAX, and a JSON
	 * object. The size is checked first, so an oversize body is never decoded here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|null
	 */
	private static function registration_request_error( WP_REST_Request $request ): ?WP_Error {
		$body = (string) $request->get_body();

		if ( strlen( $body ) > Registration::BODY_MAX ) {
			return new WP_Error( 'invalid_client_metadata', 'The registration request is too large.', array( 'status' => 400 ) );
		}

		if ( ! $request->is_json_content_type() || ! is_object( json_decode( $body ) ) ) {
			return new WP_Error( 'invalid_client_metadata', 'The registration request must be a JSON object.', array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * The metadata document for one product, or 404 while OAuth is off or the product is unknown or off.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function protected_resource( WP_REST_Request $request ) {
		$slug     = (string) $request->get_param( 'slug' );
		$browser  = ! Endpoint::enabled() && BrowserDiscovery::allowed();
		$document = ( Endpoint::enabled() || $browser ) ? self::resource_document( $slug ) : null;

		if ( null === $document ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		$response = new WP_REST_Response( $document );
		if ( Endpoint::enabled() ) {
			$response->header( 'Cache-Control', 'max-age=' . self::MAX_AGE );
		} else {
			foreach ( BrowserDiscovery::no_cache_headers() as $name => $value ) {
				$response->header( $name, $value );
			}
			BrowserDiscovery::record( 'prm:' . $slug );
		}

		return $response;
	}

	/**
	 * The issuer's authorization server metadata, appended form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function server_metadata( WP_REST_Request $request ) {
		return self::issuer_document( $request, 'oauth' );
	}

	/**
	 * The issuer's OpenID provider configuration, appended form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function openid_configuration( WP_REST_Request $request ) {
		return self::issuer_document( $request, 'openid' );
	}

	/**
	 * The issuer's empty key set.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function jwks( WP_REST_Request $request ) {
		return self::issuer_document( $request, 'jwks' );
	}

	/**
	 * URL of the issuer's OpenID provider configuration under the REST prefix.
	 *
	 * @return string
	 */
	public static function openid_url(): string {
		return Endpoint::rest_url( McpController::REST_NAMESPACE . self::ISSUER_PATH . WellKnown::OIDC_PATH );
	}

	/**
	 * Answer one of the issuer's documents under the same conditions as the root `/.well-known/` answers
	 * (WellKnown::answer()): OAuth on, the server's self-check, or the browser discovery credential. 404
	 * otherwise. Metadata answers record the sign-in trace and the browser test; the key set does not.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param string          $document 'oauth', 'openid' or 'jwks'.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function issuer_document( WP_REST_Request $request, string $document ) {
		$browser = ! Endpoint::enabled() && BrowserDiscovery::allowed();
		$body    = null;

		if ( Endpoint::enabled() || self::self_check_allowed() || $browser ) {
			$body = 'jwks' === $document
				? array( 'keys' => array() )
				: WellKnown::server_metadata( Endpoint::issuer(), 'openid' === $document );
		}

		if ( null === $body ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		$response = new WP_REST_Response( $body );
		if ( Endpoint::enabled() ) {
			$response->header( 'Cache-Control', 'max-age=' . self::MAX_AGE );
		} else {
			// Answered only under a credential while off: never cached for everyone (PRD E348).
			foreach ( BrowserDiscovery::no_cache_headers() as $name => $value ) {
				$response->header( $name, $value );
			}
		}

		if ( 'jwks' !== $document ) {
			AttemptTrace::record( 'server', (string) $request->get_header( 'user_agent' ), time() );
			if ( $browser ) {
				BrowserDiscovery::record( 'as' );
			}
		}

		return $response;
	}

	/**
	 * The protected resource metadata document for a switched-on product, or null. The REST route and the
	 * `/.well-known/` path form both serve this one document, so the two can never differ.
	 *
	 * @param string $slug Product slug.
	 * @return array|null
	 */
	public static function resource_document( string $slug ): ?array {
		$product = self::live_product( $slug );
		$url     = null === $product ? '' : Endpoint::endpoint_url( $slug );
		$parts   = '' === $url ? false : wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		$issuer = Endpoint::issuer();
		$site   = wp_strip_all_tags( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );

		return array(
			'resource'                 => $url,
			'authorization_servers'    => array( $issuer ),
			'scopes_supported'         => array( 'mcp' ),
			'bearer_methods_supported' => array( 'header' ),
			/* translators: 1: product name, 2: site name. */
			'resource_name'            => sprintf( __( '%1$s on %2$s', 'shaped-kit' ), $product['name'], $site ),
		);
	}

	/**
	 * The registered, switched-on product with this slug, or null.
	 *
	 * @param string $slug Product slug.
	 * @return array|null
	 */
	private static function live_product( string $slug ) {
		foreach ( ProductRegistry::all() as $product ) {
			if ( $slug === $product['slug'] ) {
				return true === $product['enabled'] ? $product : null;
			}
		}

		return null;
	}

	/**
	 * Who may send a decision: OAuth on, a browser session (not an Application Password), and the
	 * capability of decision D-O10.
	 *
	 * @return true|WP_Error
	 */
	public static function can_decide() {
		if ( ! Endpoint::enabled() ) {
			return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'shaped-kit' ), array( 'status' => 404 ) );
		}

		if ( null !== rest_get_authenticated_app_password() || ! current_user_can( AuthorizePage::capability() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Your account cannot connect AI apps on this site.', 'shaped-kit' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Record Allow or Deny and answer with where to send the browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function decision( WP_REST_Request $request ) {
		$result = Authorization::decide(
			(string) $request->get_param( 'pending_id' ),
			get_current_user_id(),
			true === $request->get_param( 'allow' ),
			(string) $request->get_param( 'resource' ),
			time()
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = new WP_REST_Response( array( 'redirect' => $result['url'] ) );
		// The answer carries a code; core sends no-cache for signed-in users, this makes it explicit.
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Referrer-Policy', 'no-referrer' );

		return $response;
	}

	/**
	 * The token endpoint (RFC 6749 §3.2): a code exchange or a refresh.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function token( WP_REST_Request $request ): WP_REST_Response {
		$params     = $request->get_body_params();
		$grant_type = Params::read( $params, 'grant_type' );
		$scheme     = strtok( (string) $request->get_header( 'authorization' ), ' ' );
		// RFC 6749 §2.3.1: Basic is the header form of client authentication; scheme names ignore case (RFC 7235
		// §2.1). Refused here too: core answers a Basic header only once an Application Password is in use on the
		// site (wp-includes/user.php:381-383), so the header alone is not refused for us (review F6).
		$basic = is_string( $scheme ) && 0 === strcasecmp( $scheme, 'Basic' );

		if ( $basic || self::has_client_authentication( $params ) ) {
			// Every Kit client is public, so client authentication is refused before any code or token is checked (CIMD §5).
			$result = new WP_Error( 'invalid_client', 'Client authentication is not supported.', array( 'status' => 401 ) );
		} elseif ( self::repeats_a_parameter( (string) $request->get_body() ) ) {
			$result = new WP_Error( 'invalid_request', 'A parameter was sent more than once.', array( 'status' => 400 ) );
		} elseif ( 'authorization_code' === $grant_type ) {
			$result = Tokens::exchange_code( $params, time() );
		} elseif ( 'refresh_token' === $grant_type ) {
			$result = Tokens::refresh( $params, time() );
		} elseif ( null === $grant_type || '' === $grant_type ) {
			$result = new WP_Error( 'invalid_request', 'The grant_type parameter is missing or malformed.', array( 'status' => 400 ) );
		} else {
			$result = new WP_Error( 'unsupported_grant_type', 'This grant type is not supported.', array( 'status' => 400 ) );
		}

		$response = self::oauth_response( $result );

		// §5.2: a client that tried header authentication gets its 401 with a challenge for its own scheme.
		if ( is_wp_error( $result ) && 'invalid_client' === $result->get_error_code() && is_string( $scheme ) && 1 === preg_match( '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $scheme ) ) {
			$response->header( 'WWW-Authenticate', $scheme );
		}

		return $response;
	}

	/**
	 * Whether a token request carries a client-authentication field.
	 *
	 * @param array $params Form parameters.
	 * @return bool
	 */
	private static function has_client_authentication( array $params ): bool {
		foreach ( array( 'client_secret', 'client_assertion', 'client_assertion_type' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The revocation endpoint (RFC 7009 §2): 200 whether or not the token existed, 503 when the database
	 * fails so the client tries again (§2.2, §2.2.1).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_body_params();
		$token  = Params::read( $params, 'token' );

		if ( self::repeats_a_parameter( (string) $request->get_body() ) || null === $token || '' === $token ) {
			return self::oauth_response( new WP_Error( 'invalid_request', 'The token parameter is missing or malformed.', array( 'status' => 400 ) ) );
		}

		$result = Tokens::revoke( $params, time() );

		return self::oauth_response( is_wp_error( $result ) ? $result : array() );
	}

	/**
	 * Was any parameter sent more than once? PHP keeps only the last of `a=1&a=2`, so the raw body is read.
	 *
	 * @param string $body Raw request body.
	 * @return bool
	 */
	private static function repeats_a_parameter( string $body ): bool {
		$seen = array();

		foreach ( explode( '&', $body ) as $pair ) {
			$name = urldecode( explode( '=', $pair, 2 )[0] );

			if ( '' === $name ) {
				continue;
			}

			if ( isset( $seen[ $name ] ) ) {
				return true;
			}

			$seen[ $name ] = true;
		}

		return false;
	}

	/**
	 * Build a token-endpoint answer: the result as JSON, or the RFC 6749 §5.2 error object, never cached.
	 *
	 * @param array|WP_Error $result Token answer, or an error whose code is the `error` value.
	 * @return WP_REST_Response
	 */
	private static function oauth_response( $result ): WP_REST_Response {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			$error  = Tokens::ERROR_SERVER === $result->get_error_code() ? 'server_error' : $result->get_error_code();
			$body   = array( 'error' => $error );

			// §5.2 allows only these characters in error_description; a translated message may hold others.
			if ( 1 === preg_match( '/^[\x20\x21\x23-\x5B\x5D-\x7E]+$/D', $result->get_error_message() ) ) {
				$body['error_description'] = $result->get_error_message();
			}

			$response = new WP_REST_Response( $body, $status );
		} else {
			$response = new WP_REST_Response( $result, 200 );
		}

		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * Build a DCR answer with registration-specific status and cache headers.
	 *
	 * @param array|WP_Error $result Registration result or error.
	 * @param int            $success_status Success status.
	 * @return WP_REST_Response
	 */
	private static function registration_response( $result, int $success_status = 200 ): WP_REST_Response {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			$body   = array( 'error' => $result->get_error_code() );

			if ( '' !== $result->get_error_message() ) {
				$body['error_description'] = $result->get_error_message();
			}

			$response = new WP_REST_Response( $body, $status );

			if ( is_array( $data ) && isset( $data['retry_after'] ) ) {
				$response->header( 'Retry-After', (string) (int) $data['retry_after'] ); // Registration keeps it at 1 or more.
			}
		} else {
			$response = new WP_REST_Response( $result, $success_status );
		}

		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}
}
