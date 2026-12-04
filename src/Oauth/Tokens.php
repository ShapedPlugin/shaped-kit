<?php
/**
 * OAuth access tokens: create one, and check one presented as a Bearer token.
 *
 * A token is a prefix plus 32 random bytes in base64url. Only its SHA-256 hash is stored, so a copy of
 * the database yields no usable token; a fast hash is enough for a 256-bit random value. The prefix lets
 * secret scanners spot a leaked token and lets the Kit ignore Bearer tokens that belong to other plugins.
 *
 * Every check reads the database on each call, with no cache, so a disconnect takes effect on the next
 * request.
 *
 * Verified sources (C1):
 * - wpdb::query() returns false on a database error (wp-includes/class-wpdb.php:2297-2304), when the
 *   connection is not ready (:2215-2218) or when the `query` filter empties the query (:2232-2235), and
 *   the number of rows for a SELECT otherwise (:2319-2331). The rows are in the public
 *   wpdb::$last_result (:138). get_row() returns null in both cases, so it cannot tell a missing token
 *   from a broken database.
 * - wpdb::prepare(): wp-includes/class-wpdb.php:1458.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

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
	 * Access token lifetime in seconds (decision D-O5).
	 */
	public const ACCESS_TTL = 3600;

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
		return is_string( $token ) && 1 === preg_match( '/^skat_[A-Za-z0-9_-]{43}$/', $token );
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
		global $wpdb;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url text form of random bytes.
		$token = self::ACCESS_PREFIX . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; tokens are never cached.
		$stored = $wpdb->insert(
			Schema::tokens_table(),
			array(
				'token_hash' => self::hash( $token ),
				'kind'       => 'access',
				'grant_id'   => $grant_id,
				'resource'   => $endpoint,
				'scope'      => $scope,
				'created_at' => $now,
				'expires_at' => $now + self::ACCESS_TTL,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%d', '%d' )
		);

		return 1 === $stored ? $token : self::server_error();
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
				"SELECT t.grant_id, t.resource, t.scope, g.user_id, g.client_name, g.last_used_at
				FROM {$tokens} t
				INNER JOIN {$grants} g ON g.id = t.grant_id
				WHERE t.token_hash = %s
					AND t.kind = 'access'
					AND t.revoked_at IS NULL
					AND t.expires_at > %d
					AND g.activated_at IS NOT NULL
					AND g.revoked_at IS NULL
				LIMIT 1",
				self::hash( $token ),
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

		$grant_id = (int) $row->grant_id;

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
	 * The answer when the database fails.
	 *
	 * @return WP_Error
	 */
	private static function server_error(): WP_Error {
		return new WP_Error( self::ERROR_SERVER, __( 'The site could not check the access token. Try again later.', 'shaped-kit' ), array( 'status' => 500 ) );
	}
}
