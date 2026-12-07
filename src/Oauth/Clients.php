<?php
/**
 * OAuth clients: look one up, resolve a metadata-document client for authorization, pick the redirect URI a
 * request may use, and clean the name the consent page shows. Registration (O3) writes the table.
 *
 * Verified sources (C1):
 * - Clients table columns: src/Oauth/Schema.php (client_id_hash, client_id, type, redirect_uris JSON,
 *   metadata_expires_at).
 * - wpdb::query() returns false on a database error (wp-includes/class-wpdb.php:2297-2304) and the rows of
 *   a SELECT are in wpdb::$last_result (:138); get_row() would hide the error (see Tokens).
 * - mb_substr() has a core fallback when mbstring is missing (wp-includes/compat.php:272).
 * - RFC 8252 §7.3: the server must accept any port on a loopback redirect URI.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Clients
 */
final class Clients {

	/**
	 * Longest client name shown or stored.
	 */
	public const NAME_MAX = 100;

	/**
	 * Client registered through dynamic client registration.
	 */
	public const TYPE_DCR = 'dcr';

	/**
	 * Client identified by a metadata document URL.
	 */
	public const TYPE_CIMD = 'cimd';

	/** Seconds before expiry at which authorization must try the metadata URL again. */
	public const REFRESH_WINDOW = 900;

	/** Minimum remaining lifetime for a transient CIMD fallback. */
	public const FALLBACK_WINDOW = 720;

	/**
	 * Find a client.
	 *
	 * Returns null for an unknown client, one whose metadata cache has expired (O3 fetches it again), or
	 * one with no usable redirect URI. A database failure is a WP_Error with status 500, so a broken site
	 * never looks like an unknown client.
	 *
	 * @param string $client_id Client id from the request.
	 * @param int    $now       Current UTC Unix time.
	 * @return array{client_id:string,client_name:string,type:string,redirect_uris:string[]}|null|WP_Error
	 */
	public static function find( string $client_id, int $now ) {
		$row = self::read( $client_id );
		if ( is_wp_error( $row ) || null === $row ) {
			return $row;
		}

		return self::normalise( $row, $client_id, $now );
	}

	/**
	 * Resolve a client for the authorization endpoint. DCR rows never cause a network request; an HTTPS client ID
	 * may fetch CIMD only here. The token endpoint uses find(), which remains cache/database-only.
	 *
	 * @param string $client_id Client id from the authorization request.
	 * @param int    $now       Current UTC Unix time.
	 * @return array|null|WP_Error
	 */
	public static function resolve( string $client_id, int $now ) {
		if ( '' === $client_id ) {
			return null;
		}

		$row = self::read( $client_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$cached = null;
		if ( null !== $row ) {
			$cached = self::normalise( $row, $client_id, $now );

			if ( null !== $cached && self::TYPE_DCR === $cached['type'] ) {
				return $cached;
			}

			if ( null !== $cached && (int) $row->metadata_expires_at - $now >= self::REFRESH_WINDOW ) {
				return $cached;
			}
		}

		$scheme = wp_parse_url( $client_id, PHP_URL_SCHEME );
		if ( 'https' !== strtolower( (string) $scheme ) ) {
			return $cached;
		}

		$fetched = ClientMetadata::fetch( $client_id, $now );
		if ( ! is_wp_error( $fetched ) ) {
			return self::metadata_client( $fetched );
		}

		$remaining = null !== $row ? (int) $row->metadata_expires_at - $now : 0;
		if ( ClientMetadata::ERROR_TRANSIENT === $fetched->get_error_code() && null !== $cached && $remaining > self::FALLBACK_WINDOW ) {
			return $cached;
		}

		if ( ClientMetadata::ERROR_MISMATCH === $fetched->get_error_code() ) {
			$revoked = self::distrust( $client_id, $now );
			if ( is_wp_error( $revoked ) ) {
				return $revoked;
			}
		}

		return $fetched;
	}

	/**
	 * Record a successful Allow without changing the cached metadata or the client identity.
	 *
	 * @param string $client_id Client id.
	 * @param int    $now       Current UTC Unix time.
	 * @return true|WP_Error
	 */
	public static function mark_authorized( string $client_id, int $now ) {
		global $wpdb;

		if ( '' === $client_id ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not mark the app as authorized.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		$table = Schema::clients_table();
		$query = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; values use placeholders.
			"UPDATE {$table} SET last_authorized_at = %d WHERE client_id_hash = %s AND BINARY client_id = BINARY %s",
			$now,
			hash( 'sha256', $client_id ),
			$client_id
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Authorization state is deliberately written atomically.
		if ( false === $wpdb->query( $query ) ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not mark the app as authorized.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Read one row by its hash, then compare the complete client ID in PHP.
	 *
	 * @param string $client_id Client id.
	 * @return object|null|WP_Error
	 */
	private static function read( string $client_id ) {
		global $wpdb;

		if ( '' === $client_id ) {
			return null;
		}

		$table = Schema::clients_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; no cache on purpose.
		$found = $wpdb->query( $wpdb->prepare( "SELECT client_id, client_name, type, redirect_uris, metadata_expires_at FROM {$table} WHERE client_id_hash = %s LIMIT 1", hash( 'sha256', $client_id ) ) );

		if ( false === $found ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not look up the app. Try again later.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		$row = 1 === $found && isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;

		// Compared in PHP: the hash index finds the row, and the column's collation must not decide equality.
		return null !== $row && $client_id === (string) $row->client_id ? $row : null;
	}

	/**
	 * Turn a database row into the public client shape, or null when it cannot be used at this time.
	 *
	 * @param object $row       Database row.
	 * @param string $client_id Presented client id.
	 * @param int    $now       Current UTC Unix time.
	 * @return array|null
	 */
	private static function normalise( $row, string $client_id, int $now ): ?array {
		$type = (string) $row->type;

		if ( self::TYPE_DCR !== $type && self::TYPE_CIMD !== $type ) {
			return null;
		}

		// A NULL expiry reads as 0, so metadata never cached counts as expired.
		if ( self::TYPE_CIMD === $type && (int) $row->metadata_expires_at <= $now ) {
			return null;
		}

		$stored = json_decode( (string) $row->redirect_uris, true );
		$uris   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $uri ) {
			if ( is_string( $uri ) && Params::redirect_uri_ok( $uri ) ) {
				$uris[] = $uri;
			}
		}

		if ( array() === $uris ) {
			return null;
		}

		return array(
			'client_id'     => $client_id,
			'client_name'   => (string) $row->client_name,
			'type'          => $type,
			'redirect_uris' => $uris,
		);
	}

	/**
	 * Reduce freshly validated CIMD to the same shape as a database lookup.
	 *
	 * @param array $metadata Validated metadata.
	 * @return array
	 */
	private static function metadata_client( array $metadata ): array {
		return array(
			'client_id'     => (string) $metadata['client_id'],
			'client_name'   => (string) $metadata['client_name'],
			'type'          => (string) $metadata['type'],
			'redirect_uris' => $metadata['redirect_uris'],
		);
	}

	/**
	 * Stop trusting a client whose metadata document names another client (CIMD §6.1, O3-10): expire its cached row,
	 * so find() refuses it at Allow and at the code exchange, then revoke its live grants. The row goes first, so no
	 * Allow can create a grant between the two updates. An earlier revoked_at is kept.
	 *
	 * @param string $client_id Client id.
	 * @param int    $now       Current UTC Unix time.
	 * @return true|WP_Error
	 */
	private static function distrust( string $client_id, int $now ) {
		global $wpdb;

		$clients = Schema::clients_table();
		$expire  = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; values use placeholders.
			"UPDATE {$clients} SET metadata_expires_at = %d WHERE client_id_hash = %s AND BINARY client_id = BINARY %s AND type = %s",
			$now,
			hash( 'sha256', $client_id ),
			$client_id,
			self::TYPE_CIMD
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( false === $wpdb->query( $expire ) ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not revoke the app grants.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		$table = Schema::grants_table();
		$query = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant; values use placeholders.
			"UPDATE {$table} SET revoked_at = %d WHERE BINARY client_id = BINARY %s AND revoked_at IS NULL",
			$now,
			$client_id
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A mismatched metadata document revokes all grants for that client atomically.
		if ( false === $wpdb->query( $query ) ) {
			return new WP_Error( Tokens::ERROR_SERVER, __( 'The site could not revoke the app grants.', 'shaped-kit' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Redirect URI a request may use, or null when it may not redirect at all.
	 *
	 * Without a presented URI, the client's only registered one is used; with several, none is. A presented
	 * URI must match a registered one and is returned as presented, so a loopback client gets its own port.
	 *
	 * @param array  $client    Client from find().
	 * @param string $presented redirect_uri from the request; '' when absent.
	 * @return string|null
	 */
	public static function redirect_uri( array $client, string $presented ): ?string {
		$registered = $client['redirect_uris'];

		if ( '' === $presented ) {
			return 1 === count( $registered ) ? $registered[0] : null;
		}

		$key = self::match_key( $presented );

		if ( null === $key ) {
			return null;
		}

		foreach ( $registered as $uri ) {
			if ( self::match_key( $uri ) === $key ) {
				return $presented;
			}
		}

		return null;
	}

	/**
	 * Name to show for a client: control and format characters removed (no bidi or zero-width tricks),
	 * trimmed, cut to NAME_MAX characters. When nothing is left, the redirect URI's host. The result is
	 * plain text; the caller escapes it for output.
	 *
	 * @param string $name         Name the client asserted.
	 * @param string $redirect_uri Verified redirect URI.
	 * @return string
	 */
	public static function display_name( string $name, string $redirect_uri ): string {
		// preg_replace() returns null on invalid UTF-8.
		$clean = (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', '', $name );
		$clean = (string) preg_replace( '/^\p{Z}+|\p{Z}+$/u', '', $clean );
		$clean = mb_substr( $clean, 0, self::NAME_MAX, 'UTF-8' );

		if ( '' !== $clean ) {
			return $clean;
		}

		$host = parse_url( $redirect_uri, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Same parser Params uses for the URI's checks.

		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Comparison form of a redirect URI: scheme and host in lower case, the port (dropped for loopback
	 * hosts), then the rest of the URI exactly as written. Null for a URI Params refuses.
	 *
	 * @param string $uri Redirect URI.
	 * @return string|null
	 */
	private static function match_key( string $uri ): ?string {
		if ( ! Params::redirect_uri_ok( $uri ) ) {
			return null;
		}

		$parts = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Same parser Params uses for the URI's checks.
		$host  = strtolower( $parts['host'] );
		$port  = isset( $parts['port'] ) && ! Params::is_loopback_host( $host ) ? ':' . $parts['port'] : '';

		// Params refuses user information and '#', so the authority ends at the first '/' or '?'.
		$start = strpos( $uri, '://' ) + 3;
		$rest  = (string) substr( $uri, $start + strcspn( $uri, '/?', $start ) );

		return strtolower( $parts['scheme'] ) . '://' . $host . $port . $rest;
	}
}
