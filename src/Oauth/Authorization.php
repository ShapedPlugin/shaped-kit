<?php
/**
 * OAuth authorization: check an authorization request, keep it as a pending row while the user decides,
 * and turn the decision into a redirect: a single-use code on Allow, `access_denied` on Deny.
 *
 * The consent page (AuthorizePage) and the decision route (OauthController) call this class after their
 * own login, capability and nonce checks. It returns a URL or an error; the caller sends the redirect.
 *
 * Order of the request checks (plan 4.3). Errors before the redirect URI is verified are shown on the page
 * and never redirected, so the page cannot be used as an open redirect; later errors go back to the
 * verified URI with `state` and `iss` (RFC 6749 §4.1.2.1, RFC 9207 §2).
 *
 * The decision is atomic: one `UPDATE … WHERE status = 'pending'` decides, and the grant is inserted with
 * INSERT IGNORE on its unique pending_id, so two parallel Allows still make one grant (lesson L-4).
 * Repeating the same decision gives the same result (lesson L-5). A code is stored only as a hash, so a
 * repeated Allow cannot resend the first code: it issues a fresh one for the same grant and expires the
 * unused earlier ones, which then fail as plain unknown codes instead of looking like reuse.
 *
 * Verified sources (C1):
 * - wpdb::query() returns false on error and the affected row count for UPDATE and INSERT
 *   (wp-includes/class-wpdb.php:2297-2331); rows of a SELECT are in wpdb::$last_result (:138).
 * - wp_sanitize_redirect() keeps only `[a-z0-9-~+_.?#=&;,/:%!*\[\]()@]` and removes `%0d`/`%0a`
 *   (wp-includes/pluggable.php:1557-1580), so every added value is passed through rawurlencode().
 * - RFC 6749 §4.1.2.1: error codes; error_description holds only %x20-21 / %x23-5B / %x5D-7E, so it is
 *   fixed English text. RFC 8707 §2: `invalid_target`.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Audit\LogListener;
use ShapedKit\Mcp\ProductRegistry;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Authorization
 */
final class Authorization {

	/**
	 * Seconds a pending authorization stays open (decision D-O5).
	 */
	public const PENDING_TTL = 600;

	/**
	 * Seconds an authorization code stays valid (decision D-O5).
	 */
	public const CODE_TTL = 120;

	/**
	 * Undecided authorization requests kept per user (review R2-13). Every consent-page load stores one, and
	 * another site can make a signed-in user's browser load that page, so the newest ones win and the oldest
	 * go: a new request is never refused and the rows one user can hold stay bounded. The cost: such loads can
	 * push out a request the user still has open, whose Allow then says to start again (nothing is granted).
	 */
	public const PENDING_MAX = 10;

	/**
	 * Check an authorization request and store it as a pending row.
	 *
	 * Returns a WP_Error to show on the page; `array( 'type' => 'redirect', 'url' => … )` for an error the
	 * client receives; or `array( 'type' => 'consent', … )` with what the consent screen shows. An empty
	 * `resource` there means the user must pick the product.
	 *
	 * @param array $params  Unslashed query parameters.
	 * @param int   $user_id Signed-in user, already checked for the capability.
	 * @param int   $now     Current UTC Unix time.
	 * @return array|WP_Error
	 */
	public static function request( array $params, int $user_id, int $now ) {
		global $wpdb;

		$client_id = Params::read( $params, 'client_id' );
		$client    = null === $client_id ? null : Clients::resolve( $client_id, $now );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		if ( null === $client ) {
			return self::page_error( 'invalid_client', __( 'This app is not registered with this site. Start the connection again from the app.', 'shaped-kit' ) );
		}

		$presented    = Params::read( $params, 'redirect_uri' );
		$redirect_uri = null === $presented ? null : Clients::redirect_uri( $client, $presented );

		if ( null === $redirect_uri ) {
			return self::page_error( 'invalid_redirect_uri', __( 'The app sent a return address it did not register. Nothing was connected.', 'shaped-kit' ) );
		}

		// The whole registration is judged too, as code exchange and existing connections are (PRD E317): a client
		// with one listed and one unlisted origin would otherwise pass consent and then fail every exchange.
		if ( ! Policy::allows( $client, $redirect_uri ) || ! Policy::client_passes( $client ) ) {
			LogListener::on_oauth_event(
				array(
					'event'       => 'connection_refused',
					'client_name' => Clients::display_name( $client['client_name'], $redirect_uri ),
					'user_id'     => $user_id,
					'error_id'    => 'unauthorized_client',
				)
			);
			return self::page_error( 'unauthorized_client', __( 'This app is not allowed to connect to this site.', 'shaped-kit' ) );
		}

		// From here on errors go back to the app. A state that cannot be echoed is left out of the answer.
		$state = Params::read( $params, 'state' );

		if ( null === $state ) {
			return self::error_redirect( $redirect_uri, 'invalid_request', 'Invalid state parameter.', '' );
		}

		$response_type = Params::read( $params, 'response_type' );

		if ( '' === $response_type || null === $response_type ) {
			return self::error_redirect( $redirect_uri, 'invalid_request', 'Missing response_type.', $state );
		}

		if ( 'code' !== $response_type ) {
			return self::error_redirect( $redirect_uri, 'unsupported_response_type', 'Only response_type=code is supported.', $state );
		}

		$challenge = Params::read( $params, 'code_challenge' );
		$method    = Params::read( $params, 'code_challenge_method' );

		if ( null === $challenge || null === $method || ! Params::challenge_ok( $challenge, $method ) ) {
			return self::error_redirect( $redirect_uri, 'invalid_request', 'A PKCE code_challenge with method S256 is required.', $state );
		}

		$scope = Params::read( $params, 'scope' );

		if ( null === $scope ) {
			return self::error_redirect( $redirect_uri, 'invalid_scope', 'Invalid scope parameter.', $state );
		}

		$resource = Params::read( $params, 'resource' );
		$live     = self::live_resources();

		if ( null === $resource || ( '' !== $resource && ! in_array( $resource, $live, true ) ) ) {
			return self::error_redirect( $redirect_uri, 'invalid_target', 'The resource is not an MCP endpoint of this site that is switched on.', $state );
		}

		// Decision D-O8: a missing resource means the only product that is on, or the user's pick.
		if ( '' === $resource ) {
			if ( array() === $live ) {
				return self::page_error( 'no_product', __( 'No product on this site has its AI connection switched on.', 'shaped-kit' ) );
			}

			$resource = 1 === count( $live ) ? $live[0] : '';
		}

		$table = Schema::pending_table();

		// Keep this user's newest PENDING_MAX - 1 undecided requests, expired ones included; the new one makes
		// PENDING_MAX. Decided rows stay: a grant points at its row, and a repeated decision reads it. Two
		// statements, not a self-referencing subquery, which the database refuses on a temporary table.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; no cache on purpose.
		$found = $wpdb->query( $wpdb->prepare( "SELECT created_at, id FROM {$table} WHERE user_id = %d AND status = 'pending' ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d", $user_id, self::PENDING_MAX - 2 ) );
		$keep  = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		if ( null !== $keep ) {
			$found = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d AND status = 'pending' AND ( created_at < %d OR ( created_at = %d AND id < %s ) )", $user_id, $keep->created_at, $keep->created_at, $keep->id ) );
		}
		// phpcs:enable

		if ( false === $found ) {
			return self::server_error();
		}

		$pending_id = bin2hex( random_bytes( 16 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; nothing to cache.
		$stored = $wpdb->insert(
			$table,
			array(
				'id'             => $pending_id,
				'client_id'      => $client['client_id'],
				'user_id'        => $user_id,
				'redirect_uri'   => $redirect_uri,
				'resource'       => $resource,
				'scope'          => Params::scope( $scope ),
				'code_challenge' => $challenge,
				'state'          => $state,
				'status'         => 'pending',
				'created_at'     => $now,
				'expires_at'     => $now + self::PENDING_TTL,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d' )
		);

		if ( 1 !== $stored ) {
			return self::server_error();
		}

		return array(
			'type'           => 'consent',
			'pending_id'     => $pending_id,
			'client_name'    => Clients::display_name( $client['client_name'], $redirect_uri ),
			'client_type'    => $client['type'],
			'publisher_host' => Clients::TYPE_CIMD === $client['type']
				? strtolower( (string) wp_parse_url( $client['client_id'], PHP_URL_HOST ) )
				: '',
			'redirect_uri'   => $redirect_uri,
			'resource'       => $resource,
		);
	}

	/**
	 * Record the user's decision and return where to send the browser.
	 *
	 * @param string $pending_id Pending authorization id from the consent page.
	 * @param int    $user_id    Signed-in user; must be the one who opened the request.
	 * @param bool   $allow      True for Allow, false for Deny.
	 * @param string $picked     Endpoint URL picked on the consent page; used only when the request named none.
	 * @param int    $now        Current UTC Unix time.
	 * @return array{type:string,url:string}|WP_Error
	 */
	public static function decide( string $pending_id, int $user_id, bool $allow, string $picked, int $now ) {
		$pending = self::pending( $pending_id, $user_id );

		if ( is_wp_error( $pending ) ) {
			return $pending;
		}

		$status = $allow ? 'approved' : 'denied';

		if ( (int) $pending->expires_at <= $now ) {
			return self::page_error( 'expired', __( 'This request has expired. Start the connection again from the app.', 'shaped-kit' ) );
		}

		if ( 'pending' !== $pending->status && $status !== $pending->status ) {
			return self::page_error( 'already_decided', __( 'This request was already answered. Start the connection again from the app.', 'shaped-kit' ) );
		}

		if ( ! $allow ) {
			$first   = 'pending' === $pending->status;
			$claimed = $first ? self::claim( $pending, 'denied', (string) $pending->resource, $now ) : true;

			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}

			// Logged once, by the request that answered; a repeated Deny writes nothing. A client that cannot be
			// read is "Unknown app", never its id (the audit log stores no identifier values).
			if ( $first ) {
				$client = Clients::find( (string) $pending->client_id, $now );
				LogListener::on_oauth_event(
					array(
						'event'         => 'connection_refused',
						'client_name'   => is_array( $client ) ? Clients::display_name( $client['client_name'], (string) $pending->redirect_uri ) : '',
						'user_id'       => (int) $pending->user_id,
						'argument_keys' => array( 'client_id' ),
						'error_id'      => 'access_denied',
					)
				);
			}

			return self::error_redirect( (string) $pending->redirect_uri, 'access_denied', 'The user denied the request.', (string) $pending->state );
		}

		if ( '' === (string) $pending->resource ) {
			$pending->resource = $picked;
		}

		if ( ! in_array( (string) $pending->resource, self::live_resources(), true ) ) {
			return self::page_error( 'invalid_target', __( 'This product is not available for AI connections. Choose another product or switch it on first.', 'shaped-kit' ) );
		}

		$client = Clients::find( (string) $pending->client_id, $now );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		if ( null === $client ) {
			return self::page_error( 'invalid_client', __( 'This app is no longer registered with this site. Start the connection again from the app.', 'shaped-kit' ) );
		}

		// Checked again here: the owner may have tightened the policy while the consent page was open.
		if ( ! Policy::allows( $client, (string) $pending->redirect_uri ) || ! Policy::client_passes( $client ) ) {
			return self::page_error( 'unauthorized_client', __( 'This app is not allowed to connect to this site.', 'shaped-kit' ) );
		}

		// Marked before anything is written, so a failure leaves no grant or code behind.
		$marked = Clients::mark_authorized( (string) $pending->client_id, $now );

		if ( is_wp_error( $marked ) ) {
			return $marked;
		}

		$first   = 'pending' === $pending->status;
		$claimed = $first ? self::claim( $pending, 'approved', (string) $pending->resource, $now ) : true;

		if ( is_wp_error( $claimed ) ) {
			return $claimed;
		}

		$grant = self::grant( $pending, Clients::display_name( $client['client_name'], (string) $pending->redirect_uri ), $now );

		if ( is_wp_error( $grant ) ) {
			return $grant;
		}

		$code = self::issue_code( $grant, $pending, $now );

		if ( null === $code ) {
			return self::server_error();
		}

		// A repeated Allow (PRD E271) issues a fresh code but is not a second approval.
		if ( $first ) {
			LogListener::on_oauth_event(
				array(
					'event'         => 'connection_approved',
					'client_name'   => Clients::display_name( $client['client_name'], (string) $pending->redirect_uri ),
					'user_id'       => (int) $pending->user_id,
					'argument_keys' => array( 'client_id', 'grant_id' ),
				)
			);
		}

		return array(
			'type' => 'redirect',
			'url'  => self::redirect_url(
				(string) $pending->redirect_uri,
				array(
					'code'  => $code,
					'state' => (string) $pending->state,
					'iss'   => Endpoint::issuer(),
				)
			),
		);
	}

	/**
	 * Append parameters to a redirect URI. Each name and value is percent-encoded, so the URL survives
	 * wp_sanitize_redirect() unchanged; empty values are left out.
	 *
	 * @param string $uri    Verified redirect URI.
	 * @param array  $params Parameter names and values.
	 * @return string
	 */
	public static function redirect_url( string $uri, array $params ): string {
		$pairs = array();

		foreach ( $params as $name => $value ) {
			if ( '' !== $value ) {
				$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
			}
		}

		return $uri . ( false === strpos( $uri, '?' ) ? '?' : '&' ) . implode( '&', $pairs );
	}

	/**
	 * Canonical endpoint URLs of the switched-on products.
	 *
	 * @return string[]
	 */
	private static function live_resources(): array {
		$urls = array();

		foreach ( ProductRegistry::all() as $product ) {
			if ( true === $product['enabled'] ) {
				$url = Endpoint::endpoint_url( $product['slug'] );

				if ( '' !== $url ) {
					$urls[] = $url;
				}
			}
		}

		return $urls;
	}

	/**
	 * The pending row with this id opened by this user, or an error. Another user's row reads as unknown.
	 *
	 * @param string $pending_id Pending id.
	 * @param int    $user_id    Signed-in user.
	 * @return object|WP_Error
	 */
	private static function pending( string $pending_id, int $user_id ) {
		global $wpdb;

		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $pending_id ) ) {
			return self::not_found();
		}

		$table = Schema::pending_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; no cache on purpose.
		$found = $wpdb->query( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s AND user_id = %d LIMIT 1", $pending_id, $user_id ) );

		if ( false === $found ) {
			return self::server_error();
		}

		return 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : self::not_found();
	}

	/**
	 * Move a pending row from `pending` to a decision. True when this call or a parallel identical one
	 * decided it; an error when a parallel call decided otherwise, the row expired meanwhile, or the
	 * database failed.
	 *
	 * @param object $pending  Pending row; its status and resource are updated.
	 * @param string $status   `approved` or `denied`.
	 * @param string $target   Endpoint URL to record (the user's pick when the request named none).
	 * @param int    $now      Current UTC Unix time.
	 * @return true|WP_Error
	 */
	private static function claim( $pending, string $status, string $target, int $now ) {
		global $wpdb;

		$table = Schema::pending_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, resource = %s WHERE id = %s AND user_id = %d AND status = 'pending' AND expires_at > %d", $status, $target, $pending->id, $pending->user_id, $now ) );

		if ( false === $changed ) {
			return self::server_error();
		}

		if ( 1 === $changed ) {
			$pending->status = $status;
			return true;
		}

		// Lost a race: continue only if the winner made the same decision.
		$again = self::pending( (string) $pending->id, (int) $pending->user_id );

		if ( is_wp_error( $again ) ) {
			return $again;
		}

		if ( $status !== $again->status ) {
			return self::page_error( 'already_decided', __( 'This request was already answered. Start the connection again from the app.', 'shaped-kit' ) );
		}

		$pending->status   = $status;
		$pending->resource = $again->resource;

		return true;
	}

	/**
	 * The grant for an approved pending row, created on first use. Refused once its first token was issued
	 * or it was revoked: the connection is complete, and a new code would mint a second set of tokens.
	 *
	 * @param object $pending     Approved pending row.
	 * @param string $client_name Cleaned client name.
	 * @param int    $now         Current UTC Unix time.
	 * @return int|WP_Error Grant id.
	 */
	private static function grant( $pending, string $client_name, int $now ) {
		global $wpdb;

		$table = Schema::grants_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (client_id, client_name, user_id, resource, scope, pending_id, created_at) VALUES (%s, %s, %d, %s, %s, %s, %d)",
				$pending->client_id,
				$client_name,
				$pending->user_id,
				$pending->resource,
				$pending->scope,
				$pending->id,
				$now
			)
		);
		$found    = false === $inserted ? false : $wpdb->query( $wpdb->prepare( "SELECT id, activated_at, revoked_at FROM {$table} WHERE pending_id = %s LIMIT 1", $pending->id ) );
		// phpcs:enable

		if ( 1 !== $found || ! isset( $wpdb->last_result[0] ) ) {
			return self::server_error();
		}

		$row = $wpdb->last_result[0];

		if ( null !== $row->activated_at || null !== $row->revoked_at ) {
			return self::page_error( 'already_decided', __( 'This connection is already complete. Go back to the app.', 'shaped-kit' ) );
		}

		$pending_table = Schema::pending_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$wpdb->query( $wpdb->prepare( "UPDATE {$pending_table} SET grant_id = %d WHERE id = %s", $row->id, $pending->id ) );

		return (int) $row->id;
	}

	/**
	 * Store a new code for the grant, after expiring its unused earlier codes. Returns the raw code once,
	 * or null when it could not be stored.
	 *
	 * @param int    $grant_id Grant id.
	 * @param object $pending  Approved pending row.
	 * @param int    $now      Current UTC Unix time.
	 * @return string|null
	 */
	private static function issue_code( int $grant_id, $pending, int $now ): ?string {
		global $wpdb;

		$table = Schema::codes_table();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url text form of random bytes.
		$code = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$expired = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET expires_at = %d WHERE grant_id = %d AND used_at IS NULL AND expires_at > %d", $now, $grant_id, $now ) );
		// phpcs:enable

		if ( false === $expired ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; nothing to cache.
		$stored = $wpdb->insert(
			$table,
			array(
				'code_hash'      => hash( 'sha256', $code ),
				'grant_id'       => $grant_id,
				'client_id'      => $pending->client_id,
				'redirect_uri'   => $pending->redirect_uri,
				'code_challenge' => $pending->code_challenge,
				'resource'       => $pending->resource,
				'scope'          => $pending->scope,
				'created_at'     => $now,
				'expires_at'     => $now + self::CODE_TTL,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d' )
		);

		return 1 === $stored ? $code : null;
	}

	/**
	 * An error redirect to a verified URI, with `state` when there is one and always `iss`.
	 *
	 * @param string $uri         Verified redirect URI.
	 * @param string $error       RFC 6749 or RFC 8707 error code.
	 * @param string $description Fixed ASCII description.
	 * @param string $state       State to echo, or ''.
	 * @return array{type:string,url:string}
	 */
	private static function error_redirect( string $uri, string $error, string $description, string $state ): array {
		return array(
			'type' => 'redirect',
			'url'  => self::redirect_url(
				$uri,
				array(
					'error'             => $error,
					'error_description' => $description,
					'state'             => $state,
					'iss'               => Endpoint::issuer(),
				)
			),
		);
	}

	/**
	 * An error shown on the page, never redirected.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the user.
	 * @return WP_Error
	 */
	private static function page_error( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}

	/**
	 * Unknown pending id, or one opened by another user.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'not_found', __( 'This request was not found. Start the connection again from the app.', 'shaped-kit' ), array( 'status' => 404 ) );
	}

	/**
	 * A database failure.
	 *
	 * @return WP_Error
	 */
	private static function server_error(): WP_Error {
		return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not save the connection. Try again later.', 'shaped-kit' ), array( 'status' => 500 ) );
	}
}
