<?php
/**
 * OAuth tokens: the code exchange, refresh with rotation, revocation, and the Bearer check.
 *
 * A token is a prefix plus 32 random bytes in base64url. Only its SHA-256 hash is stored, so a copy of
 * the database yields no usable token; a fast hash is enough for a 256-bit random value. The prefix lets
 * secret scanners spot a leaked token and lets the Kit ignore Bearer tokens that belong to other plugins.
 *
 * Every check reads the database on each call, with no cache, so a disconnect takes effect on the next
 * request. Every single use (a code, a refresh token, a grant's activation) is one conditional UPDATE,
 * and only the request that changed the row continues. Each use and the pair it issues are one
 * transaction (review F3): a failure part-way rolls back, so the code or refresh token stays usable and no
 * half of a pair is left. A use that lost to a parallel request is rolled back before the reuse revokes.
 *
 * Protocol rules (RFC text, plan 4.3):
 * - Code exchange: `client_id` is required from a public client (RFC 6749 §3.2.1); `redirect_uri` must
 *   be identical when the authorization request carried it (§4.1.3); a wrong verifier is `invalid_grant`
 *   (RFC 7636 §4.6); a code is single use, and a repeat revokes what it issued (RFC 6749 §10.5).
 * - Refresh: `client_id` is required and the token stays bound to that client (§10.4; required by choice,
 *   since §6 lets a public client leave it out: review F7), and keeps the grant's scope (§6). Rotation with
 *   reuse detection (§10.4): a used refresh token presented again revokes the grant, except one retry
 *   within RETRY_GRACE seconds whose answer was never used (decision D-O9).
 * - Revocation: `client_id` is required, as a public client's request must carry it (RFC 7009 §5, review
 *   F7); only a token issued to that client is revoked, and an unknown token or another client's is not an
 *   error (§2.1, §2.2). Revoking a refresh token revokes its grant.
 *
 * Verified sources (C1):
 * - wpdb::query() returns false on a database error (wp-includes/class-wpdb.php:2297-2304), when the
 *   connection is not ready (:2215-2218) or when the `query` filter empties the query (:2232-2235), and
 *   the number of rows for a SELECT otherwise (:2319-2331). The rows are in the public
 *   wpdb::$last_result (:138). get_row() returns null in both cases, so it cannot tell a missing token
 *   from a broken database.
 * - wpdb::prepare(): wp-includes/class-wpdb.php:1458.
 * - Refresh re-checks the grant's user (PRD E326): user_can() wp-includes/capabilities.php:1010. For a user
 *   that is gone it checks an anonymous user (:1015-1019), and on multisite has_cap() then asks
 *   is_super_admin( 0 ) (wp-includes/class-wp-user.php:796), which falls back to the current user
 *   (capabilities.php:1178-1179); hence get_userdata() first (wp-includes/pluggable.php:83). A user
 *   removed from a site has no role there, so user_can() is false without a membership check.
 * - Every pair is issued inside one transaction, and only on InnoDB tables (Schema::transactional()).
 * - The trust policy is read again inside that transaction, straight from the options table with a shared
 *   lock (review 3, finding C). get_option() answers from the autoloaded cache filled when the request
 *   started (wp-includes/option.php:163-172), so it would never see a save made by another request. The
 *   lock makes a concurrent save wait for the commit; that save's scan then finds and revokes the grant.
 *   The value is stored serialized, read back with maybe_unserialize() (wp-includes/functions.php:676).
 *   A resource request is not locked: one that has passed its check finishes, and the next is refused.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Admin\AuthorizePage;
use ShapedKit\Audit\LogListener;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Tokens
 */
final class Tokens {

	/**
	 * Prefix of every access token the Kit issues.
	 */
	public const ACCESS_PREFIX = 'skat_';

	/**
	 * Prefix of every refresh token the Kit issues.
	 */
	public const REFRESH_PREFIX = 'skrt_';

	/**
	 * Access token lifetime in seconds (decision D-O5).
	 */
	public const ACCESS_TTL = 3600;

	/**
	 * Refresh token idle lifetime: each rotation starts a new one (decision D-O5).
	 */
	public const REFRESH_TTL = 2592000;

	/**
	 * A grant's absolute lifetime from its first token; no token reaches past it and none is accepted past it
	 * (decision D-O5). A NULL limit means no limit, as the connections list reads it.
	 */
	public const ABSOLUTE_TTL = 31536000;

	/**
	 * Seconds in which a used refresh token may be presented once more (decision D-O9).
	 */
	public const RETRY_GRACE = 30;

	/**
	 * Minimum seconds between two writes of a grant's last_used_at, so a busy agent does not write on
	 * every call.
	 */
	public const LAST_USED_INTERVAL = 300;

	/**
	 * Error code for a token that is malformed, unknown, expired, revoked or for another endpoint.
	 */
	public const ERROR_INVALID = 'invalid_token';

	/**
	 * Error code for a database failure while checking a token.
	 */
	public const ERROR_SERVER = 'oauth_server_error';

	/**
	 * Is this value shaped like one of our access tokens? Checked before any query.
	 *
	 * @param mixed $token Presented value.
	 * @return bool
	 */
	public static function is_well_formed( $token ): bool {
		// `D`: without it `$` also matches before a final newline (PRD E264).
		return is_string( $token ) && 1 === preg_match( '/^skat_[A-Za-z0-9_-]{43}$/D', $token );
	}

	/**
	 * Hash stored for a token: 64 lower-case hex characters.
	 *
	 * @param string $token Raw token.
	 * @return string
	 */
	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Store a new access token for a grant and return the raw token. The raw value exists only in this
	 * return value; it is never stored or logged.
	 *
	 * @param int    $grant_id Grant the token belongs to.
	 * @param string $endpoint Canonical endpoint URL the token is valid for.
	 * @param string $scope    Granted scope.
	 * @param int    $now      Current UTC Unix time.
	 * @return string|WP_Error
	 */
	public static function issue_access( int $grant_id, string $endpoint, string $scope, int $now ) {
		return self::store( 'access', $grant_id, null, $endpoint, $scope, $now, $now + self::ACCESS_TTL );
	}

	/**
	 * Check a presented access token for an endpoint.
	 *
	 * Every failure that is about the token gives the same `invalid_token` answer, so a caller learns
	 * nothing about which tokens exist. A database failure gives `oauth_server_error` (500) instead, so an
	 * AI app does not ask the user to reconnect when the site is only down.
	 *
	 * @param mixed  $token    Presented value.
	 * @param string $endpoint Canonical URL of the endpoint being called.
	 * @param int    $now      Current UTC Unix time.
	 * @return array{grant_id:int,user_id:int,scope:string,client_name:string}|WP_Error
	 */
	public static function validate( $token, string $endpoint, int $now ) {
		global $wpdb;

		if ( ! self::is_well_formed( $token ) ) {
			return self::invalid();
		}

		$tokens = Schema::tokens_table();
		$grants = Schema::grants_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus constants; no cache on purpose.
		$found = $wpdb->query(
			$wpdb->prepare(
				"SELECT t.id, t.used_at, t.grant_id, t.resource, t.scope, g.client_id, g.user_id, g.client_name, g.last_used_at
				FROM {$tokens} t
				INNER JOIN {$grants} g ON g.id = t.grant_id
				WHERE t.token_hash = %s
					AND t.kind = 'access'
					AND t.revoked_at IS NULL
					AND t.expires_at > %d
					AND g.activated_at IS NOT NULL
					AND g.revoked_at IS NULL
					AND ( g.absolute_expires_at IS NULL OR g.absolute_expires_at > %d )
				LIMIT 1",
				self::hash( $token ),
				$now,
				$now
			)
		);
		// phpcs:enable

		if ( false === $found ) {
			return self::server_error();
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		// Compared in PHP: a case-insensitive collation would match `/Demo/mcp` to `/demo/mcp`, and its
		// padding rule would match a trailing space.
		if ( null === $row || $endpoint !== (string) $row->resource ) {
			return self::invalid();
		}

		$trusted = self::client_trusted( (string) $row->client_id, Policy::current() );
		if ( is_wp_error( $trusted ) ) {
			return $trusted;
		}

		if ( ! $trusted ) {
			$revoked = self::revoke_untrusted( (int) $row->grant_id, $now );
			return is_wp_error( $revoked ) ? $revoked : self::invalid();
		}

		$grant_id = (int) $row->grant_id;

		// First use of this access token, so a retried refresh can tell whether its answer arrived (D-O9).
		if ( null === $row->used_at ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
			$wpdb->query( $wpdb->prepare( "UPDATE {$tokens} SET used_at = %d WHERE id = %d AND used_at IS NULL", $now, $row->id ) );
		}

		if ( null === $row->last_used_at || (int) $row->last_used_at <= $now - self::LAST_USED_INTERVAL ) {
			self::touch( $grant_id, $now );
		}

		return array(
			'grant_id'    => $grant_id,
			'user_id'     => (int) $row->user_id,
			'scope'       => (string) $row->scope,
			'client_name' => (string) $row->client_name,
		);
	}

	/**
	 * Exchange an authorization code for an access and a refresh token.
	 *
	 * Every binding is checked before the code is used, then the code is used and the grant activated, each
	 * in one conditional UPDATE. A code seen a second time revokes its grant (RFC 6749 §10.5). A refresh
	 * token is issued whether or not `offline_access` was asked for (decision D-O14).
	 *
	 * @param array $params Token request parameters, unslashed.
	 * @param int   $now    Current UTC Unix time.
	 * @return array|WP_Error The token answer, or an OAuth error whose code is the RFC 6749 §5.2 `error`.
	 */
	public static function exchange_code( array $params, int $now ) {
		global $wpdb;

		$code      = Params::read( $params, 'code' );
		$verifier  = Params::read( $params, 'code_verifier' );
		$client_id = Params::read( $params, 'client_id' );
		$redirect  = Params::read( $params, 'redirect_uri' );
		$target    = Params::read( $params, 'resource' );

		if ( in_array( null, array( $code, $verifier, $client_id, $redirect, $target ), true ) || '' === $code || '' === $verifier || '' === $client_id ) {
			return self::oauth_error( 'invalid_request', __( 'The request is missing a parameter or has a malformed one.', 'shaped-kit' ) );
		}

		$client = Clients::find( $client_id, $now );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		if ( null === $client ) {
			return self::oauth_error( 'invalid_client', __( 'The app is not registered on this site.', 'shaped-kit' ), 401 );
		}

		// Same shape as the code Authorization issues: 32 random bytes in base64url.
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $code ) ) {
			return self::invalid_grant();
		}

		$codes = Schema::codes_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; codes are never cached.
		$found = $wpdb->query( $wpdb->prepare( "SELECT id, grant_id, client_id, redirect_uri, code_challenge, resource, scope, expires_at, used_at FROM {$codes} WHERE code_hash = %s LIMIT 1", self::hash( $code ) ) );

		if ( false === $found ) {
			return self::server_error();
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		if ( null === $row ) {
			return self::invalid_grant();
		}

		if ( null !== $row->used_at ) {
			return self::refuse_reuse( (int) $row->grant_id, $now, 'code_reused' );
		}

		// Answered alike, so the reply never says whether a code exists for another client (plan 4.3).
		if ( ! hash_equals( (string) $row->client_id, $client_id ) || (int) $row->expires_at <= $now || ! self::redirect_matches( $client, (string) $row->redirect_uri, $redirect ) || ! self::verifier_matches( $verifier, (string) $row->code_challenge ) ) {
			return self::invalid_grant();
		}

		if ( '' !== $target && $target !== (string) $row->resource ) {
			return self::oauth_error( 'invalid_target', __( 'The resource does not match the one this code was issued for.', 'shaped-kit' ) );
		}

		// A code can outlive a trust-policy change; re-check the current registration before activating its grant.
		if ( ! Policy::client_passes( $client ) ) {
			return self::invalid_grant();
		}

		$mode = self::begin();
		if ( '' === $mode ) {
			return self::server_error();
		}

		// Again under the lock: a save since the check above would miss this grant, which is not yet active.
		$refused = self::policy_refusal( $mode, $client_id, $client, (int) $row->grant_id, $now );
		if ( null !== $refused ) {
			return $refused;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$used = $wpdb->query( $wpdb->prepare( "UPDATE {$codes} SET used_at = %d WHERE id = %d AND used_at IS NULL AND expires_at > %d", $now, $row->id, $now ) );

		if ( false === $used ) {
			return self::abort( $mode, self::server_error() );
		}

		// A parallel exchange of the same code got there first: that is a second use.
		if ( 1 !== $used ) {
			self::abort( $mode, null );
			return self::refuse_reuse( (int) $row->grant_id, $now, 'code_reused' );
		}

		$grants = Schema::grants_table();

		// Only the first code of a grant activates it; a second live code for the same grant stops here (PRD E272).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$activated = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET activated_at = %d, absolute_expires_at = %d WHERE id = %d AND activated_at IS NULL AND revoked_at IS NULL", $now, $now + self::ABSOLUTE_TTL, $row->grant_id ) );

		if ( false === $activated ) {
			return self::abort( $mode, self::server_error() );
		}

		// Kept, not rolled back: the code is used up on a grant that can no longer activate.
		if ( 1 !== $activated ) {
			return self::commit( $mode, self::invalid_grant() );
		}

		$answer = self::commit( $mode, self::issue_pair( (int) $row->grant_id, null, (string) $row->resource, (string) $row->scope, $now, $now + self::ABSOLUTE_TTL ) );

		// Queued only once the tokens are committed, and sent outside this request (D-O11, PRD E337).
		if ( ! is_wp_error( $answer ) ) {
			ConnectEmail::schedule( (int) $row->grant_id, (string) $row->redirect_uri );
		}

		return $answer;
	}

	/**
	 * Exchange a refresh token for a new pair, retiring the old one.
	 *
	 * @param array $params Token request parameters, unslashed.
	 * @param int   $now    Current UTC Unix time.
	 * @return array|WP_Error The token answer, or an OAuth error whose code is the RFC 6749 §5.2 `error`.
	 */
	public static function refresh( array $params, int $now ) {
		global $wpdb;

		$token     = Params::read( $params, 'refresh_token' );
		$client_id = Params::read( $params, 'client_id' );
		$target    = Params::read( $params, 'resource' );

		// client_id is required: every Kit client is public, so the identifier is the only binding it presents
		// (review F7; probed: both hosted clients send it on refresh).
		if ( in_array( null, array( $token, $client_id, $target ), true ) || '' === $token || '' === $client_id ) {
			return self::oauth_error( 'invalid_request', __( 'The request is missing a parameter or has a malformed one.', 'shaped-kit' ) );
		}

		if ( 1 !== preg_match( '/^skrt_[A-Za-z0-9_-]{43}$/D', $token ) ) {
			return self::invalid_grant();
		}

		$tokens = Schema::tokens_table();
		$grants = Schema::grants_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus constants; no cache on purpose.
		$found = $wpdb->query(
			$wpdb->prepare(
				"SELECT t.id, t.grant_id, t.resource, t.scope, t.expires_at, t.used_at, t.revoked_at,
					g.client_id, g.user_id, g.activated_at, g.absolute_expires_at, g.revoked_at AS grant_revoked_at
				FROM {$tokens} t
				INNER JOIN {$grants} g ON g.id = t.grant_id
				WHERE t.token_hash = %s AND t.kind = 'refresh'
				LIMIT 1",
				self::hash( $token )
			)
		);
		// phpcs:enable

		if ( false === $found ) {
			return self::server_error();
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		// The token must belong to the client that presents it (RFC 6749 §10.4).
		if ( null === $row || null === $row->activated_at || null !== $row->grant_revoked_at || null !== $row->revoked_at || ! hash_equals( (string) $row->client_id, $client_id ) ) {
			return self::invalid_grant();
		}

		if ( '' !== $target && $target !== (string) $row->resource ) {
			return self::oauth_error( 'invalid_target', __( 'The resource does not match the one this token was issued for.', 'shaped-kit' ) );
		}

		// The same user rule as every MCP call (BearerAuth). Checked before the retry path, which issues a
		// pair, and before the atomic use, so the token works again if the capability comes back.
		if ( ! self::user_can_connect( (int) $row->user_id ) ) {
			return self::invalid_grant();
		}

		// The trust policy: refused without using the token, and the grant revoked (review R2-01).
		$trusted = self::client_trusted( (string) $row->client_id, Policy::current() );
		if ( is_wp_error( $trusted ) ) {
			return $trusted;
		}

		if ( ! $trusted ) {
			$revoked = self::revoke_untrusted( (int) $row->grant_id, $now );
			return is_wp_error( $revoked ) ? $revoked : self::invalid_grant();
		}

		if ( null !== $row->used_at ) {
			return self::retry_or_revoke( $row, $now );
		}

		// A refresh token never expires after its grant's absolute limit (issue_pair()), so this covers both.
		if ( (int) $row->expires_at <= $now ) {
			return self::invalid_grant();
		}

		$mode = self::begin();
		if ( '' === $mode ) {
			return self::server_error();
		}

		$refused = self::policy_refusal( $mode, (string) $row->client_id, null, (int) $row->grant_id, $now );
		if ( null !== $refused ) {
			return $refused;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$used = $wpdb->query( $wpdb->prepare( "UPDATE {$tokens} SET used_at = %d WHERE id = %d AND used_at IS NULL AND revoked_at IS NULL", $now, $row->id ) );

		if ( false === $used ) {
			return self::abort( $mode, self::server_error() );
		}

		// A parallel refresh with the same token got there first: that is reuse.
		if ( 1 !== $used ) {
			self::abort( $mode, null );
			return self::refuse_reuse( (int) $row->grant_id, $now, 'refresh_token_reused' );
		}

		return self::commit( $mode, self::issue_pair( (int) $row->grant_id, (int) $row->id, (string) $row->resource, (string) $row->scope, $now, (int) $row->absolute_expires_at ) );
	}

	/**
	 * Revoke a token (RFC 7009). A refresh token takes its grant with it; an access token goes alone. A token
	 * that is unknown, malformed or issued to another client is left alone and is not an error.
	 *
	 * @param array $params Revocation request parameters, unslashed.
	 * @param int   $now    Current UTC Unix time.
	 * @return true|WP_Error 400 `invalid_request` for a missing or malformed `client_id`, before any database
	 *                       read; 503 when the database fails, so the client retries (§2.2.1).
	 */
	public static function revoke( array $params, int $now ) {
		global $wpdb;

		$token     = Params::read( $params, 'token' );
		$client_id = Params::read( $params, 'client_id' );

		if ( null === $client_id || '' === $client_id ) {
			return self::oauth_error( 'invalid_request', __( 'The request is missing a parameter or has a malformed one.', 'shaped-kit' ) );
		}

		if ( null === $token ) {
			return true;
		}

		$refresh = 1 === preg_match( '/^skrt_[A-Za-z0-9_-]{43}$/D', $token );

		if ( ! $refresh && ! self::is_well_formed( $token ) ) {
			return true;
		}

		$tokens = Schema::tokens_table();
		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus constants.
		$found = $wpdb->query( $wpdb->prepare( "SELECT t.id, t.grant_id, g.client_id FROM {$tokens} t INNER JOIN {$grants} g ON g.id = t.grant_id WHERE t.token_hash = %s AND t.kind = %s LIMIT 1", self::hash( $token ), $refresh ? 'refresh' : 'access' ) );

		if ( false === $found ) {
			return self::unavailable();
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		if ( null === $row || ! hash_equals( (string) $row->client_id, $client_id ) ) {
			return true;
		}

		if ( $refresh ) {
			$revoked = self::revoke_grant( (int) $row->grant_id, $now );
			if ( is_wp_error( $revoked ) ) {
				return self::unavailable();
			}

			// Logged only when this call ended the grant, so a repeated revoke writes nothing (PRD E333).
			if ( 1 === $revoked ) {
				self::log_grant_event( (int) $row->grant_id, 'disconnected', array( 'grant_id' ), 'client_revoked' );
			}

			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$revoked = $wpdb->query( $wpdb->prepare( "UPDATE {$tokens} SET revoked_at = %d WHERE id = %d AND revoked_at IS NULL", $now, $row->id ) );

		return false === $revoked ? self::unavailable() : true;
	}

	/**
	 * Revoke a grant. Its tokens and unused codes die with it: every check joins the grant and refuses a
	 * revoked one, and activation needs a grant that is not revoked.
	 *
	 * @param int $grant_id Grant id.
	 * @param int $now      Current UTC Unix time.
	 * @return int|WP_Error Rows changed: 1 when this call revoked the grant, 0 when it was already revoked.
	 */
	public static function revoke_grant( int $grant_id, int $now ) {
		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$revoked = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d WHERE id = %d AND revoked_at IS NULL", $now, $grant_id ) );

		return false === $revoked ? self::server_error() : (int) $revoked;
	}

	/**
	 * A used refresh token came back. Inside the grace window, once, and only when the pair it produced was
	 * never used, that pair is revoked and a new one issued (D-O9). Anything else revokes the grant.
	 *
	 * @param object $row Refresh token row joined with its grant.
	 * @param int    $now Current UTC Unix time.
	 * @return array|WP_Error
	 */
	private static function retry_or_revoke( $row, int $now ) {
		global $wpdb;

		$tokens   = Schema::tokens_table();
		$absolute = (int) $row->absolute_expires_at;

		if ( $now - (int) $row->used_at > self::RETRY_GRACE || $absolute <= $now ) {
			return self::refuse_reuse( (int) $row->grant_id, $now, 'refresh_token_reused' );
		}

		$mode = self::begin();
		if ( '' === $mode ) {
			return self::server_error();
		}

		$refused = self::policy_refusal( $mode, (string) $row->client_id, null, (int) $row->grant_id, $now );
		if ( null !== $refused ) {
			return $refused;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$issued = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tokens} WHERE parent_id = %d", $row->id ) );

		// Only one pair issued so far (this is the first retry), and both halves still untouched: the
		// conditional UPDATE then changes exactly two rows.
		$revoked = null !== $issued && 2 === (int) $issued ? $wpdb->query( $wpdb->prepare( "UPDATE {$tokens} SET revoked_at = %d WHERE parent_id = %d AND used_at IS NULL AND revoked_at IS NULL", $now, $row->id ) ) : 0;
		// phpcs:enable

		// COUNT(*) always gives a row, so null here means the query failed.
		if ( null === $issued || false === $revoked ) {
			return self::abort( $mode, self::server_error() );
		}

		if ( 2 !== $revoked ) {
			self::abort( $mode, null );
			return self::refuse_reuse( (int) $row->grant_id, $now, 'refresh_token_reused' );
		}

		return self::commit( $mode, self::issue_pair( (int) $row->grant_id, (int) $row->id, (string) $row->resource, (string) $row->scope, $now, $absolute ) );
	}

	/**
	 * A code or refresh token was used twice: revoke the grant and answer `invalid_grant`.
	 *
	 * @param int    $grant_id Grant id.
	 * @param int    $now      Current UTC Unix time.
	 * @param string $event    Security event name.
	 * @return WP_Error
	 */
	private static function refuse_reuse( int $grant_id, int $now, string $event ): WP_Error {
		$revoked = self::revoke_grant( $grant_id, $now );
		if ( is_wp_error( $revoked ) ) {
			return $revoked;
		}

		// The token endpoint is public: a replay of a grant this or an earlier call already ended writes no
		// row, so one leaked code or refresh token cannot flood the capped audit log (PRD E333).
		if ( 1 === $revoked ) {
			self::log_grant_event( $grant_id, $event, array( 'grant_id' ), 'invalid_grant' );
		}

		return self::invalid_grant();
	}

	/**
	 * Write a security event for one grant, named by the grant's app and user. The audit write never
	 * changes the OAuth answer.
	 *
	 * @param int      $grant_id Grant id.
	 * @param string   $event    Event name.
	 * @param string[] $keys     Argument key names.
	 * @param string   $error_id Error or reason label.
	 * @return void
	 */
	private static function log_grant_event( int $grant_id, string $event, array $keys, string $error_id ): void {
		global $wpdb;

		$grants = Schema::grants_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; the id is prepared.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT client_name, user_id FROM {$grants} WHERE id = %d LIMIT 1", $grant_id ) );

		LogListener::on_oauth_event(
			array(
				'event'         => $event,
				'client_name'   => $row ? (string) $row->client_name : '',
				'user_id'       => $row ? (int) $row->user_id : 0,
				'argument_keys' => $keys,
				'error_id'      => $error_id,
			)
		);
	}

	/**
	 * Issue an access and a refresh token for a grant and build the token answer (RFC 6749 §5.1).
	 *
	 * @param int      $grant_id Grant id.
	 * @param int|null $parent_id Refresh token these replace, or null for the first pair.
	 * @param string   $endpoint Canonical endpoint URL.
	 * @param string   $scope    Granted scope.
	 * @param int      $now      Current UTC Unix time.
	 * @param int      $absolute The grant's absolute expiry; neither token outlives it (D-O5).
	 * @return array|WP_Error
	 */
	private static function issue_pair( int $grant_id, ?int $parent_id, string $endpoint, string $scope, int $now, int $absolute ) {
		$access_expires = min( $now + self::ACCESS_TTL, $absolute );
		$access         = self::store( 'access', $grant_id, $parent_id, $endpoint, $scope, $now, $access_expires );
		$refresh        = is_wp_error( $access ) ? $access : self::store( 'refresh', $grant_id, $parent_id, $endpoint, $scope, $now, min( $now + self::REFRESH_TTL, $absolute ) );

		if ( is_wp_error( $refresh ) ) {
			return $refresh;
		}

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => $access_expires - $now,
			'refresh_token' => $refresh,
			'scope'         => $scope,
		);
	}

	/**
	 * Store a new token and return the raw value, which exists only in this return value.
	 *
	 * @param string   $kind       `access` or `refresh`.
	 * @param int      $grant_id   Grant id.
	 * @param int|null $parent_id  Refresh token this one replaces.
	 * @param string   $endpoint   Canonical endpoint URL.
	 * @param string   $scope      Granted scope.
	 * @param int      $now        Current UTC Unix time.
	 * @param int      $expires_at Expiry.
	 * @return string|WP_Error
	 */
	private static function store( string $kind, int $grant_id, ?int $parent_id, string $endpoint, string $scope, int $now, int $expires_at ) {
		global $wpdb;

		$prefix = 'refresh' === $kind ? self::REFRESH_PREFIX : self::ACCESS_PREFIX;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url text form of random bytes.
		$token = $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; tokens are never cached.
		$stored = $wpdb->insert(
			Schema::tokens_table(),
			array(
				'token_hash' => self::hash( $token ),
				'kind'       => $kind,
				'grant_id'   => $grant_id,
				'parent_id'  => $parent_id,
				'resource'   => $endpoint,
				'scope'      => $scope,
				'created_at' => $now,
				'expires_at' => $expires_at,
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%d' )
		);

		return 1 === $stored ? $token : self::server_error();
	}

	/**
	 * Does the presented redirect URI satisfy RFC 6749 §4.1.3? When sent, it must be identical to the
	 * code's. When left out, the authorization request must have left it out too, which Authorization
	 * allows only for a client with exactly one registered URI; that URI is then the code's.
	 *
	 * @param array  $client    Client from Clients::find().
	 * @param string $stored    The code's redirect URI.
	 * @param string $presented Presented value, '' when absent.
	 * @return bool
	 */
	private static function redirect_matches( array $client, string $stored, string $presented ): bool {
		if ( '' !== $presented ) {
			return hash_equals( $stored, $presented );
		}

		return Clients::redirect_uri( $client, '' ) === $stored;
	}

	/**
	 * PKCE S256: BASE64URL(SHA256(verifier)) equals the stored challenge (RFC 7636 §4.6).
	 *
	 * @param string $verifier  Presented verifier.
	 * @param string $challenge Stored challenge.
	 * @return bool
	 */
	private static function verifier_matches( string $verifier, string $challenge ): bool {
		if ( ! Params::verifier_ok( $verifier ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url form of the hash (RFC 7636 §4.6).
		$computed = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

		return hash_equals( $challenge, $computed );
	}

	/**
	 * Record when a grant was last used. The WHERE clause repeats the interval check, so two parallel
	 * calls write once. A failed write is ignored: it must never refuse a valid token.
	 *
	 * @param int $grant_id Grant id.
	 * @param int $now      Current UTC Unix time.
	 * @return void
	 */
	private static function touch( int $grant_id, int $now ): void {
		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET last_used_at = %d WHERE id = %d AND ( last_used_at IS NULL OR last_used_at <= %d )", $now, $grant_id, $now - self::LAST_USED_INTERVAL ) );
	}

	/**
	 * The answer for any token that cannot be used.
	 *
	 * @return WP_Error
	 */
	private static function invalid(): WP_Error {
		return new WP_Error( self::ERROR_INVALID, __( 'The access token is invalid or has expired.', 'shaped-kit' ), array( 'status' => 401 ) );
	}

	/**
	 * An OAuth error for the token endpoint (RFC 6749 §5.2): its code is the `error` value.
	 *
	 * @param string $error       `error` value.
	 * @param string $description Human-readable text.
	 * @param int    $status      HTTP status.
	 * @return WP_Error
	 */
	private static function oauth_error( string $error, string $description, int $status = 400 ): WP_Error {
		return new WP_Error( $error, $description, array( 'status' => $status ) );
	}

	/**
	 * The answer for a code or refresh token that cannot be used, whatever the reason.
	 *
	 * @return WP_Error
	 */
	private static function invalid_grant(): WP_Error {
		return self::oauth_error( 'invalid_grant', __( 'The code or refresh token is invalid, expired or revoked.', 'shaped-kit' ) );
	}

	/**
	 * Whether a grant's user still exists and holds the connect capability on this site.
	 *
	 * @param int $user_id Grant's user.
	 * @return bool
	 */
	private static function user_can_connect( int $user_id ): bool {
		return false !== get_userdata( $user_id ) && user_can( $user_id, AuthorizePage::capability() );
	}

	/**
	 * Start the transaction of one use and the pair it issues. When a transaction is already open (autocommit
	 * off, as the WordPress test suite runs), a savepoint keeps it: START TRANSACTION would commit it. A table
	 * engine without transactions keeps every write through a ROLLBACK, so no pair is issued unless every
	 * table was read back as InnoDB.
	 *
	 * @return string `transaction`, `savepoint`, or '' when the storage is not transactional or the database failed.
	 */
	private static function begin(): string {
		global $wpdb;

		if ( ! Schema::transactional() ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting, not data.
		$autocommit = $wpdb->get_var( 'SELECT @@autocommit' );
		if ( null === $autocommit ) {
			return '';
		}

		$mode = '0' === (string) $autocommit ? 'savepoint' : 'transaction';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Transaction control: one of two fixed statements, no values.
		$started = $wpdb->query( 'savepoint' === $mode ? 'SAVEPOINT shaped_kit_oauth' : 'START TRANSACTION' );

		return false === $started ? '' : $mode;
	}

	/**
	 * Keep the transaction's writes when the result is an answer, roll them back when it is an error. A
	 * failed commit is a server error: nothing it carried may reach the client.
	 *
	 * @param string         $mode   From begin().
	 * @param array|WP_Error $result Result of the writes.
	 * @return array|WP_Error
	 */
	private static function commit( string $mode, $result ) {
		global $wpdb;

		if ( is_wp_error( $result ) && self::ERROR_SERVER === $result->get_error_code() ) {
			return self::abort( $mode, $result );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Transaction control: one of two fixed statements, no values.
		$done = $wpdb->query( 'savepoint' === $mode ? 'RELEASE SAVEPOINT shaped_kit_oauth' : 'COMMIT' );

		return false === $done ? self::abort( $mode, self::server_error() ) : $result;
	}

	/**
	 * Roll back the transaction and pass the result on.
	 *
	 * @param string        $mode   From begin().
	 * @param WP_Error|null $result Result to return.
	 * @return WP_Error|null
	 */
	private static function abort( string $mode, ?WP_Error $result ): ?WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Transaction control: one of two fixed statements, no values.
		$wpdb->query( 'savepoint' === $mode ? 'ROLLBACK TO SAVEPOINT shaped_kit_oauth' : 'ROLLBACK' );

		return $result;
	}

	/**
	 * Revoke a grant the current trust policy refuses, as the policy save would have (review R2-01): a
	 * grant missed by the save's scan, or left by a failed revoke, must not come back when the policy is
	 * loosened later. Logged only by the call that revoked it (PRD E333).
	 *
	 * @param int $grant_id Grant id.
	 * @param int $now      Current UTC Unix time.
	 * @return true|WP_Error
	 */
	private static function revoke_untrusted( int $grant_id, int $now ) {
		$revoked = self::revoke_grant( $grant_id, $now );
		if ( is_wp_error( $revoked ) ) {
			return $revoked;
		}

		if ( 1 === $revoked ) {
			self::log_grant_event( $grant_id, 'disconnected', array( 'grant_id' ), 'policy_tightened' );
		}

		return true;
	}

	/**
	 * Whether the current trust policy still trusts a grant's client. Checked on every use, so a grant that
	 * activated after a policy change's scan, or survived a failed revoke, is refused anyway (review R2-01).
	 * Reads the raw registration row, as the policy scan does (OauthController::affected_policy_clients()):
	 * Clients::find() drops an expired metadata cache, which would refuse a listed metadata-URL client between
	 * fetches. A missing row has no redirect list, so a restrictive policy refuses it, as the scan does.
	 *
	 * @param string $client_id Grant's client id.
	 * @param array  $policy    Normalized policy to judge by: Policy::current(), or locked_policy() inside a
	 *                          token transaction.
	 * @return bool|WP_Error
	 */
	private static function client_trusted( string $client_id, array $policy ) {
		if ( Policy::MODE_ANY === $policy['mode'] ) {
			return true;
		}

		global $wpdb;

		$table = Schema::clients_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; no cache on purpose.
		$found = $wpdb->query( $wpdb->prepare( "SELECT client_id, type, redirect_uris FROM {$table} WHERE client_id_hash = %s LIMIT 1", hash( 'sha256', $client_id ) ) );

		if ( false === $found ) {
			return self::server_error();
		}

		$row    = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;
		$client = array( 'client_id' => $client_id );

		// Compared in PHP: the hash finds the row, and the column's collation must not decide equality.
		if ( null !== $row && $client_id === (string) $row->client_id ) {
			$client['type']          = (string) $row->type;
			$client['redirect_uris'] = json_decode( (string) $row->redirect_uris, true );
		}

		return Policy::client_passes_under( $client, $policy );
	}

	/**
	 * Re-check the trust policy inside a token transaction, before anything is written (review 3, finding C).
	 * A refused exchange leaves its code unused and its grant inactive; a refused refresh revokes the grant,
	 * as the check before the transaction does.
	 *
	 * @param string     $mode      From begin().
	 * @param string     $client_id Client id of the grant.
	 * @param array|null $client    The resolved client of an exchange, or null to read the registration row.
	 * @param int        $grant_id  Grant to revoke on a refused refresh; an exchange's grant is not active yet and is
	 *                              left alone, as the check before the transaction leaves it.
	 * @param int        $now       Current UTC Unix time.
	 * @return WP_Error|null Null when trusted; otherwise the answer, the transaction already rolled back.
	 */
	private static function policy_refusal( string $mode, string $client_id, ?array $client, int $grant_id, int $now ): ?WP_Error {
		$policy = self::locked_policy();
		if ( is_wp_error( $policy ) ) {
			return self::abort( $mode, $policy );
		}

		$trusted = null === $client ? self::client_trusted( $client_id, $policy ) : Policy::client_passes_under( $client, $policy );
		if ( is_wp_error( $trusted ) ) {
			return self::abort( $mode, $trusted );
		}

		if ( $trusted ) {
			return null;
		}

		self::abort( $mode, null );

		if ( null !== $client ) {
			return self::invalid_grant();
		}

		$revoked = self::revoke_untrusted( $grant_id, $now );
		return is_wp_error( $revoked ) ? $revoked : self::invalid_grant();
	}

	/**
	 * The stored trust policy, read from the options table with a shared lock held to the end of the
	 * transaction. A missing row is the open default, as Policy::current() reads it.
	 *
	 * @return array|WP_Error Normalized policy.
	 */
	private static function locked_policy() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A locking read; a cached value is exactly what must not be used.
		$found = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1 LOCK IN SHARE MODE", Policy::OPTION ) );

		if ( false === $found ) {
			return self::server_error();
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		return Policy::candidate( null === $row ? array( 'mode' => Policy::MODE_ANY ) : maybe_unserialize( $row->option_value ) );
	}

	/**
	 * The revocation answer when the database fails: 503 tells the client to try again (RFC 7009 §2.2.1).
	 *
	 * @return WP_Error
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( self::ERROR_SERVER, __( 'The site could not revoke the token. Try again later.', 'shaped-kit' ), array( 'status' => 503 ) );
	}

	/**
	 * The answer when the database fails.
	 *
	 * @return WP_Error
	 */
	private static function server_error(): WP_Error {
		return new WP_Error( self::ERROR_SERVER, __( 'The site could not check the access token. Try again later.', 'shaped-kit' ), array( 'status' => 500 ) );
	}
}
