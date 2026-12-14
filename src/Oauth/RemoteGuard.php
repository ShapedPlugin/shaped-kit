<?php
/**
 * SSRF policy and cURL pinning for client metadata documents (CIMD).
 *
 * Nothing in this class makes a request. The caller checks the URL, resolves the host here, and makes exactly one
 * request pinned with curl_options(). A metadata document is never fetched through a redirect (CIMD §6), so the
 * caller follows none.
 *
 * Core's own check (wp_http_validate_url()) is not enough on its own: any plugin can relax it for the whole site
 * (`http_request_host_is_external`, http.php:635; `http_allowed_safe_ports`, :660), it skips the site's own host
 * (:583-587), and it judges only the first IPv4 record. These checks take no filter.
 *
 * The caller must restore TLS verification itself: the transport applies the request's `verify` option after the
 * cURL hook these options are set in (Requests/src/Transport/Curl.php:174 hook, :192-203 verify), so another
 * plugin's `verify => false` would otherwise switch verification off again.
 *
 * Verified sources (C1):
 * - wp_parse_url(): wp-includes/http.php:761.
 * - Core's private IPv4 ranges: wp-includes/http.php:609-621.
 * - The guard this copies (the Kit never loads template code, D6): templates/product-module/Media/Remote_Guard.php.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Pure checks for a remote HTTPS document.
 */
final class RemoteGuard {

	/** Maximum document size in bytes. */
	public const MAX_BYTES = 5120;

	/** Maximum URL length in bytes. */
	public const MAX_URL_LENGTH = 2048;

	/** The only accepted port. */
	public const PORT = 443;

	/**
	 * Check URL syntax before DNS resolution.
	 *
	 * @param mixed    $url        Candidate URL.
	 * @param string[] $own_hosts Site hosts that must not be fetched.
	 * @return array{url:string,host:string}|WP_Error
	 */
	public static function check_url( $url, array $own_hosts ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || preg_match( '/[\s\x00-\x1f\x7f]/', $url ) ) {
			return new WP_Error( 'invalid_url', 'That is not a usable metadata URL.' );
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'invalid_url', 'That is not a usable metadata URL.' );
		}

		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return new WP_Error( 'https_required', 'Only HTTPS metadata URLs are supported.' );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new WP_Error( 'credentials_in_url', 'A metadata URL must not contain credentials.' );
		}

		// ASCII names and IPv4 only: IPv6 literals and non-punycode names are refused (IPv6 deferred, O3-5). A trailing
		// dot is refused because the pin is keyed by the plain name, and whether cURL matches `host.` to it depends on
		// its version.
		$host = strtolower( $parts['host'] );

		if ( '' === $host || '.' === substr( $host, -1 ) || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return new WP_Error( 'invalid_url', 'That is not a usable metadata URL.' );
		}

		if ( isset( $parts['port'] ) && self::PORT !== (int) $parts['port'] ) {
			return new WP_Error( 'port_not_allowed', 'Only the standard HTTPS port is supported.' );
		}

		foreach ( $own_hosts as $own_host ) {
			if ( is_string( $own_host ) && '' !== $own_host && strtolower( rtrim( $own_host, '.' ) ) === $host ) {
				return new WP_Error( 'own_site', 'The site host cannot be used as a metadata host.' );
			}
		}

		return array(
			'url'  => $url,
			'host' => $host,
		);
	}

	/**
	 * Return the site's home and site hosts.
	 *
	 * @return string[]
	 */
	public static function own_hosts(): array {
		$hosts = array();

		foreach ( array( home_url(), site_url() ) as $address ) {
			$host = wp_parse_url( $address, PHP_URL_HOST );

			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether an address is a public IPv4 address. The ranges are core's (http.php:609-621), without its filter.
	 *
	 * @param mixed $ip Candidate address.
	 * @return bool
	 */
	public static function is_public_ipv4( $ip ): bool {
		if ( ! is_string( $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return false;
		}

		$parts = array_map( 'intval', explode( '.', $ip ) );

		return ! (
			127 === $parts[0] || 10 === $parts[0] || 0 === $parts[0]
			|| ( 172 === $parts[0] && 16 <= $parts[1] && 31 >= $parts[1] )
			|| ( 192 === $parts[0] && 168 === $parts[1] )
			|| ( 192 === $parts[0] && 0 === $parts[1] && 0 === $parts[2] )
			|| ( 192 === $parts[0] && 0 === $parts[1] && 2 === $parts[2] )
			|| ( 192 === $parts[0] && 88 === $parts[1] && 99 === $parts[2] )
			|| ( 198 === $parts[0] && 51 === $parts[1] && 100 === $parts[2] )
			|| ( 203 === $parts[0] && 0 === $parts[1] && 113 === $parts[2] )
			|| ( 169 === $parts[0] && 254 === $parts[1] )
			|| ( 100 === $parts[0] && 64 <= $parts[1] && 127 >= $parts[1] )
			|| ( 198 === $parts[0] && 18 <= $parts[1] && 19 >= $parts[1] )
			|| ( 224 <= $parts[0] && 239 >= $parts[0] )
			|| 240 <= $parts[0]
		);
	}

	/**
	 * Resolve and validate every A record, returning the first one to pin. A host with one public and one private
	 * record is refused, because a later lookup could return the private one (DNS rebinding). The resolved address
	 * is judged, never the host text, so forms like `0x7f.1` are refused once they resolve to loopback.
	 *
	 * The lookup (gethostbynamel()) has no timeout of its own, so the fetch timeout does not bound it (PRD §19 E307).
	 *
	 * @param string        $host     Host name or IPv4 literal.
	 * @param callable|null $resolver Resolver returning IPv4 addresses or false.
	 * @return string|WP_Error
	 */
	public static function resolve( string $host, $resolver = null ) {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ips = array( $host );
		} else {
			$ips = null === $resolver ? gethostbynamel( $host ) : call_user_func( $resolver, $host );
		}

		if ( ! is_array( $ips ) || array() === $ips ) {
			return new WP_Error( 'dns_failed', 'The metadata host could not be resolved.' );
		}

		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ipv4( $ip ) ) {
				return new WP_Error( 'unsafe_address', 'The metadata host resolves to a private or local address.' );
			}
		}

		return (string) reset( $ips );
	}

	/**
	 * Whether the PHP cURL transport supports all required pinning options.
	 *
	 * @return bool
	 */
	public static function can_pin(): bool {
		foreach ( array( 'CURLOPT_RESOLVE', 'CURLOPT_IPRESOLVE', 'CURL_IPRESOLVE_V4', 'CURLOPT_MAXFILESIZE', 'CURLOPT_HTTP_CONTENT_DECODING', 'CURLOPT_PROXY', 'CURLOPT_NOPROXY', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLOPT_TIMEOUT_MS' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				return false;
			}
		}

		return function_exists( 'curl_setopt' );
	}

	/**
	 * Build options that pin one HTTPS request to one already-validated IPv4 address.
	 *
	 * @param string $host       Host.
	 * @param string $ip         Validated IPv4 address.
	 * @param int    $max_bytes  Body limit.
	 * @param int    $timeout_ms Remaining timeout.
	 * @return array<int,mixed>
	 */
	public static function curl_options( string $host, string $ip, int $max_bytes, int $timeout_ms ): array {
		return array(
			// Connect to the checked address only, over IPv4 (a dual-stack host otherwise goes over IPv6).
			CURLOPT_RESOLVE               => array( $host . ':' . self::PORT . ':' . $ip ),
			CURLOPT_IPRESOLVE             => CURL_IPRESOLVE_V4,
			// The transport asks for any encoding (Curl.php:107-110), and the size cap counts compressed bytes.
			CURLOPT_HTTP_CONTENT_DECODING => false,
			CURLOPT_MAXFILESIZE           => $max_bytes,
			// No proxy from WordPress or the environment: a proxy resolves the host itself and undoes the pin.
			CURLOPT_PROXY                 => '',
			CURLOPT_NOPROXY               => '*',
			// Against another plugin's cURL options; the transport's own `verify` is restored by the caller (see above).
			CURLOPT_SSL_VERIFYPEER        => true,
			CURLOPT_SSL_VERIFYHOST        => 2,
			CURLOPT_TIMEOUT_MS            => max( 1, $timeout_ms ),
		);
	}
}
