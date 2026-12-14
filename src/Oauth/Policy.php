<?php
/**
 * OAuth client trust policy. The authorization layer calls this after it has resolved and validated a client;
 * this class only reads the current site's option and compares the already-checked redirect data.
 *
 * The option is site-local because get_option() reads the current site's options table (wp-includes/option.php:78-230).
 * Its value is an array with `mode` (`any` or `only`), `origins` (HTTPS origins) and `cimd_urls` (exact HTTPS
 * client ID URLs). The missing option is the approved open default.
 *
 * Policy sources: the OAuth plan's decisions O3-1 and D-O3 (redirect origins, loopback only through a listed
 * client ID URL) and Params::redirect_uri_ok() for the redirect shape.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

defined( 'ABSPATH' ) || exit;

/**
 * Apply the owner-selected client trust policy.
 */
final class Policy {

	/** Site option containing the trust policy. */
	public const OPTION = 'shaped_kit_oauth_client_policy';

	/** Open policy value. */
	public const MODE_ANY = 'any';

	/** Allowlist policy value. */
	public const MODE_ONLY = 'only';

	/**
	 * Whether the current site's policy trusts this client for this request. The redirect URI judged is the one
	 * the request will use: judging the client's whole list would let one listed origin vouch for another one.
	 *
	 * @param array  $client       Resolved client.
	 * @param string $redirect_uri Redirect URI chosen for this request (Clients::redirect_uri()).
	 * @return bool
	 */
	public static function allows( array $client, string $redirect_uri ): bool {
		return self::allows_under( $client, $redirect_uri, self::read() );
	}

	/**
	 * Whether the current site's policy trusts this client for this request under a supplied policy shape.
	 * This is used to preview a setting before it is saved.
	 *
	 * @param array  $client       Resolved client.
	 * @param string $redirect_uri Redirect URI chosen for this request.
	 * @param array  $policy       Candidate or normalized policy.
	 * @return bool
	 */
	public static function allows_under( array $client, string $redirect_uri, array $policy ): bool {
		$policy = self::normalize( $policy );

		if ( self::MODE_ANY === $policy['mode'] ) {
			return true;
		}

		$origin = self::redirect_origin( $redirect_uri );
		if ( null !== $origin && in_array( $origin, $policy['origins'], true ) ) {
			return true;
		}

		return Clients::TYPE_CIMD === ( $client['type'] ?? '' )
			&& isset( $client['client_id'] )
			&& is_string( $client['client_id'] )
			&& in_array( $client['client_id'], $policy['cimd_urls'], true );
	}

	/**
	 * Normalize a policy supplied by the dashboard without reading or writing the option.
	 *
	 * @param mixed $raw Candidate policy.
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	public static function candidate( $raw ): array {
		return self::normalize( $raw );
	}

	/**
	 * Whether every redirect registered by this client remains trusted under the current policy. Existing
	 * connections use the whole registration because their original redirect URI is not stored on the grant.
	 * A listed CIMD URL is the explicit exception for metadata-document clients, including loopback redirects.
	 *
	 * @param array $client Resolved client registration.
	 * @return bool
	 */
	public static function client_passes( array $client ): bool {
		return self::client_passes_under( $client, self::read() );
	}

	/**
	 * Whether every redirect registered by this client passes a supplied policy shape.
	 *
	 * @param array $client Resolved client registration.
	 * @param array $policy Candidate or normalized policy.
	 * @return bool
	 */
	public static function client_passes_under( array $client, array $policy ): bool {
		$policy = self::normalize( $policy );

		if ( self::MODE_ANY === $policy['mode'] ) {
			return true;
		}

		if (
			Clients::TYPE_CIMD === ( $client['type'] ?? '' )
			&& isset( $client['client_id'] )
			&& is_string( $client['client_id'] )
			&& in_array( $client['client_id'], $policy['cimd_urls'], true )
		) {
			return true;
		}

		$redirect_uris = $client['redirect_uris'] ?? null;
		if ( ! is_array( $redirect_uris ) || array() === $redirect_uris ) {
			return false;
		}

		foreach ( $redirect_uris as $redirect_uri ) {
			$origin = self::redirect_origin( $redirect_uri );
			if ( null === $origin || ! in_array( $origin, $policy['origins'], true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Return the normalized HTTPS origin of a redirect URI. Loopback redirects deliberately return null; their
	 * ports are dynamic and the only allowlist path for them is an exact CIMD URL.
	 *
	 * @param mixed $redirect_uri Redirect URI.
	 * @return string|null
	 */
	public static function redirect_origin( $redirect_uri ): ?string {
		if ( ! is_string( $redirect_uri ) || ! Params::redirect_uri_ok( $redirect_uri ) ) {
			return null;
		}

		$parts = wp_parse_url( $redirect_uri );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || Params::is_loopback_host( (string) ( $parts['host'] ?? '' ) ) ) {
			return null;
		}

		$host = strtolower( (string) $parts['host'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;

		return 'https://' . $host . ( 443 === $port ? '' : ':' . $port );
	}

	/**
	 * The policy in force, exactly as consent, code exchange and existing connections judge it. The dashboard
	 * reads this, so an absent option shows as the open default it is, not as an empty allowlist.
	 *
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	public static function current(): array {
		return self::read();
	}

	/**
	 * Read and constrain the option. A malformed `only` value remains restrictive; an absent value is the open
	 * default so an upgrade does not unexpectedly block existing connections.
	 *
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	private static function read(): array {
		$raw = get_option( self::OPTION, null );

		if ( null === $raw ) {
			return self::any_policy();
		}

		return self::normalize( $raw );
	}

	/**
	 * Normalize a raw policy shape without reading or writing the database.
	 *
	 * @param mixed $raw Raw policy value.
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	private static function normalize( $raw ): array {
		if ( ! is_array( $raw ) || ! isset( $raw['mode'] ) || self::MODE_ONLY !== $raw['mode'] ) {
			return self::MODE_ANY === ( $raw['mode'] ?? null ) ? self::any_policy() : self::only_policy();
		}

		$origins   = array();
		$cimd_urls = array();

		foreach ( is_array( $raw['origins'] ?? null ) ? $raw['origins'] : array() as $origin ) {
			$normalized = self::allowed_origin( $origin );
			if ( null !== $normalized && ! in_array( $normalized, $origins, true ) ) {
				$origins[] = $normalized;
			}
		}

		foreach ( is_array( $raw['cimd_urls'] ?? null ) ? $raw['cimd_urls'] : array() as $url ) {
			if ( self::cimd_url( $url ) && ! in_array( $url, $cimd_urls, true ) ) {
				$cimd_urls[] = $url;
			}
		}

		return array(
			'mode'      => self::MODE_ONLY,
			'origins'   => $origins,
			'cimd_urls' => $cimd_urls,
		);
	}

	/**
	 * Return the open policy shape.
	 *
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	private static function any_policy(): array {
		return array(
			'mode'      => self::MODE_ANY,
			'origins'   => array(),
			'cimd_urls' => array(),
		);
	}

	/**
	 * Return the restrictive policy shape.
	 *
	 * @return array{mode:string,origins:string[],cimd_urls:string[]}
	 */
	private static function only_policy(): array {
		return array(
			'mode'      => self::MODE_ONLY,
			'origins'   => array(),
			'cimd_urls' => array(),
		);
	}

	/**
	 * Normalize an allowlisted origin. Paths, queries, fragments, credentials and unsupported schemes are ignored.
	 *
	 * @param mixed $origin Origin value.
	 * @return string|null
	 */
	private static function allowed_origin( $origin ): ?string {
		if ( ! is_string( $origin ) ) {
			return null;
		}

		$parts = wp_parse_url( $origin );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| empty( $parts['host'] )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
			|| ( isset( $parts['path'] ) && '/' !== $parts['path'] )
		) {
			return null;
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if ( $port < 1 || $port > 65535 ) {
			return null;
		}

		return 'https://' . strtolower( (string) $parts['host'] ) . ( 443 === $port ? '' : ':' . $port );
	}

	/**
	 * Accept only an exact, HTTPS CIMD URL shape for the URL allowlist. The URL is not normalized because the
	 * client ID comparison itself is byte-for-byte.
	 *
	 * @param mixed $url CIMD URL.
	 * @return bool
	 */
	private static function cimd_url( $url ): bool {
		if ( ! is_string( $url ) || strlen( $url ) > Params::MAX_LENGTH['client_id'] || false !== strpos( $url, '#' ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';

		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& ! empty( $parts['host'] )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ( ! isset( $parts['port'] ) || 443 === (int) $parts['port'] )
			&& '' !== $path
			&& '/' !== $path;
	}
}
