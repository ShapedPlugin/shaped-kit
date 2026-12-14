<?php
/**
 * Client ID Metadata Document (CIMD) fetch, checks and cache.
 *
 * Only the authorization layer calls fetch(), after login and the capability check; the token layer never does
 * (plan §4.3). A document is checked in full before anything is written to the current site's clients table, and an
 * error is never cached (CIMD §6.2).
 *
 * Errors come in three classes, so the caller can apply plan decision O3-10:
 * - ERROR_TRANSIENT: DNS, connect, timeout, TLS, 429 and 5xx. The caller may fall back to a still-valid cached row.
 *   A TLS failure counts here: the fallback only reuses metadata fetched earlier over a verified connection, and a
 *   certificate renewal glitch should not lock out a connected app.
 * - ERROR_MISMATCH: the document's `client_id` differs from its URL. The caller also revokes the client's grants.
 * - Anything else is terminal: abort, cache nothing.
 *
 * The fetch follows the template's remote fetch (templates/product-module/Media/Remote_Fetch.php) with these
 * differences: no redirect is ever followed (CIMD §6), the body is read in memory with a 5 KB cap, and core's own URL
 * check (`reject_unsafe_urls`) is not added on top, because it would run a second DNS lookup outside the time budget
 * (PRD §19 E307) and checks nothing the guard does not.
 *
 * Verified sources (C1):
 * - CIMD draft 03: URL rules §3 (lines 194-232), `client_id` match and 200 only §4 (257-290), auth negotiation §5
 *   (463-530), type intersection and no redirects §6 (621-655), failure classes §6.1 (656-690).
 * - RFC 7591 §2: omitted `grant_types` means `authorization_code`, omitted `response_types` means `code`.
 * - `http_api_curl` is relayed from Requests' `curl.before_send` (wp-includes/class-wp-http-requests-hooks.php:52-58,
 *   Requests/src/Transport/Curl.php:174); `verify` is applied after it (Curl.php:192-203), hence enforce_tls().
 * - Requests cuts a body at `limit_response_size` (Curl.php:187-189 sets the limit).
 * - WP_HTTP_Proxy: wp-includes/class-wp-http-proxy.php:57 is_enabled(), :171 send_through_proxy().
 * - Client table columns: src/Oauth/Schema.php:147-159.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use WP_Error;
use WpOrg\Requests\Exception as Requests_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Fetch and cache one CIMD document.
 */
final class ClientMetadata {

	/** Minimum cache lifetime, in seconds (O3-2). */
	public const CACHE_MIN = 3600;

	/** Maximum cache lifetime, in seconds (O3-2). */
	public const CACHE_MAX = 86400;

	/**
	 * Lifetime of a document sent with `no-store` or `no-cache` (review R2-06; CIMD §6.2 asks the server to respect
	 * cache headers). Under Clients::REFRESH_WINDOW, so the next authorization fetches it again; over a pending
	 * request plus its code (Authorization::PENDING_TTL + CODE_TTL), so the sign-in in progress still finds the row.
	 */
	public const NO_STORE_LIFETIME = Clients::REFRESH_WINDOW - 1;

	/** Time budget for the lookup and the request together, in seconds. */
	public const TIMEOUT = 5;

	/** Error code of a failure the caller may fall back from (O3-10). */
	public const ERROR_TRANSIENT = 'metadata_transient';

	/** Error code of a document whose `client_id` is not its URL (O3-10). */
	public const ERROR_MISMATCH = 'client_id_mismatch';

	/**
	 * State of the request in flight, or null.
	 *
	 * @var array|null
	 */
	private static $active = null;

	/**
	 * Fetch a document, check it and cache it.
	 *
	 * @param string $client_id Client ID URL.
	 * @param int    $now       Current UTC Unix time.
	 * @return array|WP_Error Cached metadata, or an error in one of the classes above.
	 */
	public static function fetch( string $client_id, int $now ) {
		$deadline = microtime( true ) + self::TIMEOUT;

		$checked = self::check_client_url( $client_id );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		if ( ! RemoteGuard::can_pin() ) {
			return new WP_Error( 'transport_unsafe', 'This site cannot make a pinned request.' );
		}

		if ( self::proxy_applies( $client_id ) ) {
			return new WP_Error( 'transport_unsafe', 'This site sends requests through a proxy, which would undo the pinned connection.' );
		}

		$ip = RemoteGuard::resolve( $checked['host'] );
		if ( is_wp_error( $ip ) ) {
			// A host that does not resolve may be an outage; one that resolves to a private address is a refusal.
			return 'dns_failed' === $ip->get_error_code()
				? new WP_Error( self::ERROR_TRANSIENT, 'The app\'s host could not be found.' )
				: new WP_Error( 'invalid_client', 'The app\'s host points to a private or local network.' );
		}

		// The lookup has no timeout of its own (E307), so it spends from the same budget as the request.
		$left = $deadline - microtime( true );
		if ( $left < 1 ) {
			return new WP_Error( self::ERROR_TRANSIENT, 'The app\'s host did not answer in time.' );
		}

		self::begin( $client_id, $checked['host'], $ip, $deadline );
		self::hooks( true );
		try {
			$response = wp_remote_get(
				$client_id,
				array(
					'timeout'             => $left,
					'redirection'         => 0,
					'limit_response_size' => RemoteGuard::MAX_BYTES + 1,
					'headers'             => array(
						'Accept'          => 'application/json',
						'Accept-Encoding' => 'identity',
					),
				)
			);
		} finally {
			self::hooks( false );
			$state = self::end();
		}

		$body = self::outcome( $response, $state );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$document = json_decode( $body, true );
		$metadata = self::validate_document( $client_id, $document );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}

		$metadata['metadata_expires_at'] = $now + self::cache_lifetime( wp_remote_retrieve_header( $response, 'cache-control' ) );

		return self::cache( $metadata, $now );
	}

	/**
	 * Check a decoded document. Returns the metadata to store, with the Kit's own grant, response and auth values.
	 *
	 * @param string $client_id Client ID URL the document was fetched from.
	 * @param mixed  $document  Decoded JSON.
	 * @return array|WP_Error
	 */
	public static function validate_document( string $client_id, $document ) {
		if ( ! is_array( $document ) ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata is not a JSON object.' );
		}

		// Byte-equal, never normalised (CIMD §3, §4).
		if ( ! isset( $document['client_id'] ) || ! is_string( $document['client_id'] ) || $client_id !== $document['client_id'] ) {
			return new WP_Error( self::ERROR_MISMATCH, 'The app\'s metadata names a different client.' );
		}

		if ( ! isset( $document['client_name'] ) || ! is_string( $document['client_name'] ) ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata has no name.' );
		}

		$redirects = $document['redirect_uris'] ?? null;
		if ( ! is_array( $redirects ) || ! self::is_list( $redirects ) || count( $redirects ) < 1 || count( $redirects ) > Registration::REDIRECT_MAX ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata has no usable redirect_uris.' );
		}

		$seen = array();
		foreach ( $redirects as $redirect ) {
			if ( ! is_string( $redirect ) || strlen( $redirect ) > Params::MAX_LENGTH['redirect_uri'] || ! Params::redirect_uri_ok( $redirect ) || isset( $seen[ $redirect ] ) ) {
				return new WP_Error( 'invalid_client', 'The app\'s metadata has an unusable redirect URI.' );
			}
			$seen[ $redirect ] = true;
		}

		if ( ! self::public_client( $document ) ) {
			return new WP_Error( 'invalid_client', 'The app does not support sign-in as a public client.' );
		}

		// A document carries no shared secret (CIMD §4.1).
		if ( array_key_exists( 'client_secret', $document ) || array_key_exists( 'client_secret_expires_at', $document ) ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata contains a shared secret.' );
		}

		$grants    = self::intersection( $document, 'grant_types', array( 'authorization_code' ), array( 'authorization_code', 'refresh_token' ) );
		$responses = self::intersection( $document, 'response_types', array( 'code' ), array( 'code' ) );
		if ( null === $grants || null === $responses || ! in_array( 'authorization_code', $grants, true ) || array() === $responses ) {
			return new WP_Error( 'invalid_client', 'The app does not support the authorization code flow.' );
		}

		// Refresh is always issued (D-O14), so both grant types are registered (O3-11).
		return array(
			'client_id'                  => $client_id,
			'client_name'                => Clients::display_name( $document['client_name'], $redirects[0] ),
			'type'                       => Clients::TYPE_CIMD,
			'redirect_uris'              => $redirects,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		);
	}

	/**
	 * Store checked metadata in one atomic upsert, keeping `created_at` and `last_authorized_at`.
	 *
	 * @param array $metadata Checked metadata with `metadata_expires_at`.
	 * @param int   $now      Current UTC Unix time.
	 * @return array|WP_Error
	 */
	public static function cache( array $metadata, int $now ) {
		global $wpdb;

		if ( ! isset( $metadata['metadata_expires_at'] ) || (int) $metadata['metadata_expires_at'] <= $now ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata lifetime is invalid.' );
		}

		$table = Schema::clients_table();
		$query = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the site prefix plus a schema constant; values use placeholders.
			"INSERT INTO {$table} (client_id_hash, client_id, client_name, type, redirect_uris, metadata_expires_at, created_at) VALUES (%s, %s, %s, %s, %s, %d, %d) ON DUPLICATE KEY UPDATE client_name = VALUES(client_name), redirect_uris = VALUES(redirect_uris), metadata_expires_at = VALUES(metadata_expires_at)",
			hash( 'sha256', $metadata['client_id'] ),
			$metadata['client_id'],
			$metadata['client_name'],
			Clients::TYPE_CIMD,
			wp_json_encode( $metadata['redirect_uris'] ),
			(int) $metadata['metadata_expires_at'],
			$now
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomic upsert for two consent pages fetching one URL together; prepared above.
		if ( false === $wpdb->query( $query ) ) {
			return new WP_Error( Tokens::ERROR_SERVER, 'The site could not store the app\'s metadata.', array( 'status' => 500 ) );
		}

		return $metadata;
	}

	/**
	 * Clamp a `Cache-Control` max-age to CACHE_MIN..CACHE_MAX; no max-age means CACHE_MIN (O3-2). `no-store` or
	 * `no-cache` anywhere in the list wins over max-age: NO_STORE_LIFETIME. Directives are a comma list, names
	 * case-insensitive (RFC 9111 §5.2); a field-qualified `no-cache="..."` counts too, the stricter reading.
	 *
	 * @param mixed $header Header value or values.
	 * @return int Seconds.
	 */
	public static function cache_lifetime( $header ): int {
		$header = is_array( $header ) ? implode( ',', $header ) : (string) $header;
		if ( preg_match( '/(?:^|,)\s*no-(?:store|cache)\s*(?:=|,|$)/i', $header ) ) {
			return self::NO_STORE_LIFETIME;
		}

		$age = self::CACHE_MIN;
		if ( preg_match( '/(?:^|,)\s*max-age\s*=\s*(\d+)/i', $header, $matches ) ) {
			$age = (int) $matches[1];
		}

		return max( self::CACHE_MIN, min( self::CACHE_MAX, $age ) );
	}

	/**
	 * Whether WordPress would send this URL through its proxy. A proxy resolves the host itself, so the pin would not
	 * hold; the site is refused with that reason instead of failing as an outage.
	 *
	 * @param string              $url   URL.
	 * @param \WP_HTTP_Proxy|null $proxy Proxy settings. Default: the site's.
	 * @return bool
	 */
	public static function proxy_applies( string $url, $proxy = null ): bool {
		$proxy = $proxy instanceof \WP_HTTP_Proxy ? $proxy : new \WP_HTTP_Proxy();

		return $proxy->is_enabled() && $proxy->send_through_proxy( $url );
	}

	/**
	 * Start the state of one request.
	 *
	 * @param string $url      Client ID URL.
	 * @param string $host     Checked host.
	 * @param string $ip       Checked address.
	 * @param float  $deadline Unix time the request must finish by.
	 * @return void
	 */
	public static function begin( string $url, string $host, string $ip, float $deadline ): void {
		self::$active = array(
			'url'      => $url,
			'host'     => $host,
			'ip'       => $ip,
			'deadline' => $deadline,
			'pinned'   => false,
			'refusal'  => null,
		);
	}

	/**
	 * End the request and return its state.
	 *
	 * @return array
	 */
	public static function end(): array {
		$state        = is_array( self::$active ) ? self::$active : array(
			'pinned'  => false,
			'refusal' => null,
		);
		self::$active = null;

		return $state;
	}

	/**
	 * Add or remove the listeners of one request. Each one acts on our URL only.
	 *
	 * @param bool $on Add when true.
	 * @return void
	 */
	public static function hooks( bool $on ): void {
		if ( $on ) {
			add_filter( 'http_request_args', array( __CLASS__, 'request_args' ), PHP_INT_MAX, 2 );
			add_action( 'requests-requests.before_request', array( __CLASS__, 'enforce_tls' ), PHP_INT_MAX, 5 );
			add_action( 'http_api_curl', array( __CLASS__, 'pin_request' ), PHP_INT_MAX, 3 );
			add_action( 'requests-requests.before_redirect', array( __CLASS__, 'refuse_redirect' ), PHP_INT_MAX, 1 );
			return;
		}

		remove_filter( 'http_request_args', array( __CLASS__, 'request_args' ), PHP_INT_MAX );
		remove_action( 'requests-requests.before_request', array( __CLASS__, 'enforce_tls' ), PHP_INT_MAX );
		remove_action( 'http_api_curl', array( __CLASS__, 'pin_request' ), PHP_INT_MAX );
		remove_action( 'requests-requests.before_redirect', array( __CLASS__, 'refuse_redirect' ), PHP_INT_MAX );
	}

	/**
	 * `http_request_args`, last: no redirects, whatever another plugin set.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return array
	 */
	public static function request_args( array $args, string $url ): array {
		if ( is_array( self::$active ) && $url === self::$active['url'] ) {
			$args['redirection'] = 0;
		}

		return $args;
	}

	/**
	 * `requests-requests.before_request`: certificate checks back on for our request (E308). A site's own CA bundle
	 * (a string) is kept; "off" becomes WordPress's bundle.
	 *
	 * @param string $url     URL, by reference.
	 * @param array  $headers Headers, by reference.
	 * @param mixed  $data    Data, by reference.
	 * @param string $type    Method, by reference.
	 * @param array  $options Requests options, by reference.
	 * @return void
	 */
	public static function enforce_tls( &$url, &$headers, &$data, &$type, &$options ): void {
		unset( $headers, $data, $type );
		if ( ! is_array( self::$active ) || $url !== self::$active['url'] || ! is_array( $options ) ) {
			return;
		}

		if ( ! isset( $options['verify'] ) || ! is_string( $options['verify'] ) || '' === $options['verify'] ) {
			$options['verify'] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		}
		$options['verifyname'] = true;
	}

	/**
	 * `http_api_curl`, last: pin our request to its checked address with the time left, or stop it.
	 *
	 * @param resource|\CurlHandle $handle cURL handle.
	 * @param array                $args   Request arguments.
	 * @param string               $url    URL WordPress was asked for (the hop is read from the handle).
	 * @return void
	 * @throws Requests_Exception When the hop is unchecked or no time is left.
	 */
	public static function pin_request( $handle, $args = array(), $url = '' ): void {
		unset( $args );
		if ( ! is_array( self::$active ) || $url !== self::$active['url'] ) {
			return;
		}

		$hop    = (string) curl_getinfo( $handle, CURLINFO_EFFECTIVE_URL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- The hop must be read from the raw handle before pinning.
		$scheme = strtolower( (string) wp_parse_url( $hop, PHP_URL_SCHEME ) );
		$host   = strtolower( rtrim( (string) wp_parse_url( $hop, PHP_URL_HOST ), '.' ) );
		if ( 'https' !== $scheme || $host !== self::$active['host'] ) {
			self::refuse( 'unsafe_address', 'The request reached an unchecked address.' );
		}

		$left_ms = (int) floor( ( self::$active['deadline'] - microtime( true ) ) * 1000 );
		if ( $left_ms < 1000 ) {
			self::refuse( self::ERROR_TRANSIENT, 'The app\'s host did not answer in time.' );
		}

		foreach ( RemoteGuard::curl_options( self::$active['host'], self::$active['ip'], RemoteGuard::MAX_BYTES, $left_ms ) as $option => $value ) {
			curl_setopt( $handle, $option, $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The pin needs the raw handle.
		}

		self::$active['pinned'] = true;
	}

	/**
	 * `requests-requests.before_redirect`: a metadata document is never followed through a redirect (CIMD §6).
	 *
	 * @param string $location Redirect target.
	 * @return void
	 * @throws Requests_Exception Always.
	 */
	public static function refuse_redirect( $location ): void {
		unset( $location );
		self::refuse( 'invalid_client', 'The app\'s metadata URL redirects.' );
	}

	/**
	 * Judge a finished request: a refusal first, then a transport error, then the pin, the status and the size.
	 *
	 * @param array|WP_Error $response Response.
	 * @param array          $state    State from end().
	 * @return string|WP_Error The body, or an error in one of the classes above.
	 */
	private static function outcome( $response, array $state ) {
		if ( $state['refusal'] instanceof WP_Error ) {
			return $state['refusal'];
		}

		if ( is_wp_error( $response ) ) {
			// Raw cURL text can name resolved addresses: only the error number is read, never passed on.
			$message = (string) $response->get_error_message();
			if ( false !== strpos( $message, 'cURL error 63:' ) ) {
				return new WP_Error( 'invalid_client', 'The app\'s metadata is larger than 5 KB.' );
			}

			return new WP_Error( self::ERROR_TRANSIENT, 'The app\'s metadata could not be fetched.' );
		}

		if ( empty( $state['pinned'] ) ) {
			return new WP_Error( 'transport_unsafe', 'The request did not go through the pinned connection, so its result is not used.' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $code || $code >= 500 ) {
			return new WP_Error( self::ERROR_TRANSIENT, 'The app\'s host is busy or failing.', array( 'status' => $code ) );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata URL did not answer 200.', array( 'status' => $code ) );
		}

		// Requests cuts the body at the cap plus one byte and keeps going: the extra byte is the sign.
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > RemoteGuard::MAX_BYTES ) {
			return new WP_Error( 'invalid_client', 'The app\'s metadata is larger than 5 KB.' );
		}

		return $body;
	}

	/**
	 * Check a client ID URL before DNS or HTTP (CIMD §3, O3-12): the guard's rules, then a path other than `/` with
	 * no dot segments, and no fragment. The URL string is never normalised.
	 *
	 * @param string $url Client ID URL.
	 * @return array|WP_Error Checked URL and host.
	 */
	private static function check_client_url( string $url ) {
		if ( strlen( $url ) > Params::MAX_LENGTH['client_id'] ) {
			return new WP_Error( 'invalid_url', 'The app\'s metadata URL is too long.' );
		}

		$checked = RemoteGuard::check_url( $url, RemoteGuard::own_hosts() );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		// strpos, not parse_url(): before PHP 8.0 parse_url() drops an empty fragment.
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$segments = explode( '/', $path );
		if ( '' === $path || '/' === $path || false !== strpos( $url, '#' ) || in_array( '.', $segments, true ) || in_array( '..', $segments, true ) ) {
			return new WP_Error( 'invalid_url', 'The app\'s metadata URL needs a path other than / with no dot segments or fragment.' );
		}

		return $checked;
	}

	/**
	 * The supported values of one list, or the RFC 7591 default when the list is omitted.
	 *
	 * @param array    $document  Document.
	 * @param string   $key       Field.
	 * @param string[] $omitted   Value when the field is absent.
	 * @param string[] $supported Values the Kit supports.
	 * @return string[]|null Null when the field is present but not a list of strings.
	 */
	private static function intersection( array $document, string $key, array $omitted, array $supported ): ?array {
		if ( ! array_key_exists( $key, $document ) ) {
			return $omitted;
		}

		$list = $document[ $key ];
		if ( ! is_array( $list ) || ! self::is_list( $list ) ) {
			return null;
		}

		foreach ( $list as $value ) {
			if ( ! is_string( $value ) ) {
				return null;
			}
		}

		return array_values( array_intersect( $supported, $list ) );
	}

	/**
	 * CIMD §5: the list, when present, must contain `none`; otherwise the single method, when present, must be
	 * `none`; neither present means `none`. RFC 7591's `client_secret_basic` default never applies here.
	 *
	 * @param array $document Document.
	 * @return bool
	 */
	private static function public_client( array $document ): bool {
		if ( array_key_exists( 'token_endpoint_auth_methods_supported', $document ) ) {
			$list = $document['token_endpoint_auth_methods_supported'];

			return is_array( $list ) && self::is_list( $list ) && in_array( 'none', $list, true );
		}

		if ( array_key_exists( 'token_endpoint_auth_method', $document ) ) {
			return 'none' === $document['token_endpoint_auth_method'];
		}

		return true;
	}

	/**
	 * Whether an array is a JSON list (PHP 7.4 has no array_is_list()).
	 *
	 * @param array $value Array.
	 * @return bool
	 */
	private static function is_list( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Record a refusal and stop the request.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return void
	 * @throws Requests_Exception Always.
	 */
	private static function refuse( string $code, string $message ): void {
		if ( is_array( self::$active ) && ! ( self::$active['refusal'] instanceof WP_Error ) ) {
			self::$active['refusal'] = new WP_Error( $code, $message );
		}

		throw new Requests_Exception( 'Metadata request refused.', 'shaped_kit_cimd_refused' );
	}
}
