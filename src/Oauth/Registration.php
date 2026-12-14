<?php
/**
 * Dynamic client registration for public OAuth clients.
 *
 * The registration endpoint is open by design, so registrations are validated before they are stored and
 * the unused-client cap is protected by the same WordPress mutex used by other capped operations.
 *
 * Verified sources (C1):
 * - WP_Upgrader::create_lock(): wp-admin/includes/class-wp-upgrader.php:1076-1120.
 * - WP_Upgrader::release_lock(): wp-admin/includes/class-wp-upgrader.php:1122-1138.
 * - wpdb::query() starts at wp-includes/class-wpdb.php:2214; it returns affected rows or false on database failure at :2297-2333.
 * - Client columns: src/Oauth/Schema.php:147-159.
 * - Redirect validation and client-name cleanup: src/Oauth/Params.php:155-190 and src/Oauth/Clients.php:150-169.
 * - RFC 7591 §2 and §3.2.1: DCR metadata defaults and server-substituted response metadata.
 * - RFC 7591 §3: open registration "MAY be rate-limited or otherwise limited to prevent a denial-of-service
 *   attack". The per-address limit below counts successful registrations per REMOTE_ADDR only; forwarded
 *   headers can be forged, so they are never read. Behind a proxy every visitor shares one address.
 * - The counters live in one option, not transients: with a persistent object cache set_transient() writes
 *   only to the cache (wp-includes/option.php:1541-1542), which may evict a counter and reset the limit
 *   early (review F5). Every read and write happens under the registration mutex, and finished windows are
 *   dropped on each write, so the option holds at most one entry per address that registered in the last
 *   RATE_WINDOW (each needs a stored client, and the unused pool is capped).
 * - The counter is written before the client is stored, and a failed write refuses the registration (review
 *   3, finding A): a registration answered without its count would let the next request read the old one.
 *   update_option() returns false both on a failed write and on an unchanged value (wp-includes/option.php:
 *   923-925, 963-966); the new counter always differs from the stored one, so false means not written. A
 *   client insert that fails after the write leaves the address one count high, which refuses early, never late.
 * - The mutex expires after LOCK_TIMEOUT: create_lock() takes over an older lock (class-wp-upgrader.php:1107).
 *   The locked section is database work only, with no outbound request, so it can outlive the lock only
 *   when the database stalls; a shorter timeout would only shorten a lock left by a fatal error.
 * - wp_salt(): wp-includes/pluggable.php:2585.
 * - update_option( $option, $value, $autoload ): wp-includes/option.php:846; false keeps the refusal note
 *   out of autoload.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Registration
 */
final class Registration {

	/** Maximum request body size in bytes. */
	public const BODY_MAX = 8192;

	/** Maximum number of redirect URIs. */
	public const REDIRECT_MAX = 10;

	/** Maximum unused DCR clients. */
	public const UNUSED_MAX = 200;

	/** Age after which an unused client may be evicted. */
	public const EVICT_AFTER = 600;

	/** Successful registrations allowed from one address within RATE_WINDOW. */
	public const RATE_MAX = 10;

	/** Fixed window of the per-address limit, in seconds; the same as the eviction age. */
	public const RATE_WINDOW = 600;

	/** Prefix of the per-address counter transients of earlier builds; uninstall still clears them. */
	public const RATE_PREFIX = 'shaped_kit_dcr_';

	/** Option holding the per-address counters, keyed by a keyed hash of the address, never the address. */
	public const RATE_OPTION = 'shaped_kit_oauth_registration_rate';

	/**
	 * Site option noting the last refused registration for the dashboard: `at` and `reason` only
	 * (`address_limit` or `pool_full`), never anything from the request (review F5).
	 */
	public const REFUSED_OPTION = 'shaped_kit_oauth_registration_refused';

	/** Registration mutex name. */
	public const LOCK_NAME = 'shaped_kit_oauth_registration';

	/** Registration mutex lifetime. */
	public const LOCK_TIMEOUT = 30;

	/** Lock attempts before a concurrent registration is refused. */
	public const LOCK_TRIES = 10;

	/** Wait between lock attempts, in microseconds. */
	public const LOCK_WAIT = 100000;

	/**
	 * Register a public client.
	 *
	 * The route validates that the request is JSON and within BODY_MAX. This method validates the decoded
	 * metadata and performs the database mutation under the registration mutex.
	 *
	 * @param array $metadata Decoded JSON object.
	 * @param int   $now      Current UTC Unix time.
	 * @return array|WP_Error Registration response or an RFC error.
	 */
	public static function register( array $metadata, int $now ) {
		$validated = self::validate( $metadata );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		if ( ! self::acquire_lock() ) {
			return self::error( 'temporarily_unavailable', 'Another registration is already running.', 429, 1 );
		}

		try {
			// Checked under the mutex, before eviction, so one address can neither pass the limit in a race
			// nor make the pool evict for it.
			$counters = self::counters( $now );
			$rate_key = self::rate_key();
			$rate     = $counters[ $rate_key ] ?? array(
				'count' => 0,
				'start' => $now,
			);

			if ( $rate['count'] >= self::RATE_MAX ) {
				self::note_refusal( 'address_limit', $now );
				return self::error( 'temporarily_unavailable', 'Too many registrations from this address. Try again later.', 429, $rate['start'] + self::RATE_WINDOW - $now );
			}

			$capacity = self::make_room( $now );

			if ( is_wp_error( $capacity ) ) {
				// A full pool, not a database error.
				if ( 'temporarily_unavailable' === $capacity->get_error_code() ) {
					self::note_refusal( 'pool_full', $now );
				}
				return $capacity;
			}

			$counters[ $rate_key ] = array(
				'count' => $rate['count'] + 1,
				'start' => $rate['start'],
			);

			if ( ! update_option( self::RATE_OPTION, $counters, false ) ) {
				return self::server_error();
			}

			$client_id = self::client_id();
			$result    = self::insert( $client_id, $validated, $now );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return array(
				'client_id'                  => $client_id,
				'client_id_issued_at'        => $now,
				'client_name'                => $validated['client_name'],
				'redirect_uris'              => $validated['redirect_uris'],
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'token_endpoint_auth_method' => 'none',
			);
		} finally {
			\WP_Upgrader::release_lock( self::LOCK_NAME );
		}
	}

	/**
	 * Note a refused registration for the dashboard, at most once per RATE_WINDOW, so a flood writes one
	 * row per window. A note dated in the future counts as stale. A failed write changes no answer.
	 *
	 * @param string $reason `address_limit` or `pool_full`.
	 * @param int    $now    Current UTC Unix time.
	 * @return void
	 */
	private static function note_refusal( string $reason, int $now ): void {
		$last = get_option( self::REFUSED_OPTION );

		if ( is_array( $last ) && isset( $last['at'] ) && (int) $last['at'] <= $now && $now - (int) $last['at'] < self::RATE_WINDOW ) {
			return;
		}

		update_option(
			self::REFUSED_OPTION,
			array(
				'at'     => $now,
				'reason' => $reason,
			),
			false
		);
	}

	/**
	 * Counter key for the request's address: a keyed hash, so the database never holds the address.
	 *
	 * @return string
	 */
	private static function rate_key(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return substr( hash_hmac( 'sha256', $address, wp_salt( 'nonce' ) ), 0, 40 );
	}

	/**
	 * The counters whose window is still running. A malformed entry, a finished window and one that starts in
	 * the future are dropped, so that address starts a new window at $now.
	 *
	 * @param int $now Current UTC Unix time.
	 * @return array<string,array{count:int,start:int}>
	 */
	private static function counters( int $now ): array {
		$stored   = get_option( self::RATE_OPTION, array() );
		$counters = array();

		foreach ( is_array( $stored ) ? $stored : array() as $key => $value ) {
			if ( is_array( $value ) && isset( $value['count'], $value['start'] ) && (int) $value['start'] <= $now && (int) $value['start'] + self::RATE_WINDOW > $now ) {
				$counters[ (string) $key ] = array(
					'count' => max( 0, (int) $value['count'] ),
					'start' => (int) $value['start'],
				);
			}
		}

		return $counters;
	}

	/**
	 * Acquire the mutex with a short bounded wait for a concurrent registration.
	 *
	 * @return bool
	 */
	private static function acquire_lock(): bool {
		for ( $attempt = 1; $attempt <= self::LOCK_TRIES; $attempt++ ) {
			if ( \WP_Upgrader::create_lock( self::LOCK_NAME, self::LOCK_TIMEOUT ) ) {
				return true;
			}

			if ( $attempt < self::LOCK_TRIES ) {
				usleep( self::LOCK_WAIT );
			}
		}

		return false;
	}

	/**
	 * Validate and normalise DCR metadata.
	 *
	 * @param array $metadata Decoded JSON object.
	 * @return array|WP_Error
	 */
	private static function validate( array $metadata ) {
		if ( ! array_key_exists( 'token_endpoint_auth_method', $metadata ) || 'none' !== $metadata['token_endpoint_auth_method'] ) {
			return self::error( 'invalid_client_metadata', 'Only token_endpoint_auth_method=none is supported.', 400 );
		}

		if ( ! array_key_exists( 'redirect_uris', $metadata ) || ! is_array( $metadata['redirect_uris'] ) || count( $metadata['redirect_uris'] ) < 1 || count( $metadata['redirect_uris'] ) > self::REDIRECT_MAX ) {
			return self::error( 'invalid_client_metadata', 'redirect_uris must contain between 1 and 10 URIs.', 400 );
		}

		$redirect_uris = array();

		foreach ( $metadata['redirect_uris'] as $uri ) {
			if ( ! is_string( $uri ) || strlen( $uri ) > 512 || ! Params::redirect_uri_ok( $uri ) || in_array( $uri, $redirect_uris, true ) ) {
				return self::error( 'invalid_redirect_uri', 'A redirect URI is invalid or repeated.', 400 );
			}

			$redirect_uris[] = $uri;
		}

		$client_name = '';

		if ( array_key_exists( 'client_name', $metadata ) ) {
			if ( ! is_string( $metadata['client_name'] ) ) {
				return self::error( 'invalid_client_metadata', 'client_name must be a string.', 400 );
			}

			$client_name = Clients::display_name( $metadata['client_name'], $redirect_uris[0] );
		} else {
			$client_name = Clients::display_name( '', $redirect_uris[0] );
		}

		$grant_types    = self::list_value( $metadata, 'grant_types', array( 'authorization_code' ), array( 'authorization_code', 'refresh_token' ) );
		$response_types = self::list_value( $metadata, 'response_types', array( 'code' ), array( 'code' ) );

		if ( is_wp_error( $grant_types ) ) {
			return $grant_types;
		}

		if ( is_wp_error( $response_types ) ) {
			return $response_types;
		}

		if ( ! in_array( 'authorization_code', $grant_types, true ) || ! in_array( 'code', $response_types, true ) ) {
			return self::error( 'invalid_client_metadata', 'authorization_code and code are required.', 400 );
		}

		return array(
			'client_name'   => $client_name,
			'redirect_uris' => $redirect_uris,
		);
	}

	/**
	 * Read a metadata array and drop values the Kit does not support.
	 *
	 * @param array    $metadata Metadata.
	 * @param string   $key      Field name.
	 * @param string[] $defaults RFC default.
	 * @param string[] $allowed  Supported values.
	 * @return string[]|WP_Error
	 */
	private static function list_value( array $metadata, string $key, array $defaults, array $allowed ) {
		if ( ! array_key_exists( $key, $metadata ) ) {
			return $defaults;
		}

		if ( ! is_array( $metadata[ $key ] ) || array() === $metadata[ $key ] ) {
			return self::error( 'invalid_client_metadata', $key . ' must be a non-empty array.', 400 );
		}

		$values = array();

		foreach ( $metadata[ $key ] as $value ) {
			if ( ! is_string( $value ) ) {
				return self::error( 'invalid_client_metadata', $key . ' must contain strings.', 400 );
			}

			if ( in_array( $value, $allowed, true ) && ! in_array( $value, $values, true ) ) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * Evict an old unused DCR client or refuse during a live flood.
	 *
	 * @param int $now Current UTC Unix time.
	 * @return true|WP_Error
	 */
	private static function make_room( int $now ) {
		global $wpdb;

		$clients = Schema::clients_table();
		$grants  = Schema::grants_table();
		$pending = Schema::pending_table();
		$cutoff  = $now - self::EVICT_AFTER;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names are prefixed constants.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$clients} c WHERE c.type = %s AND c.last_authorized_at IS NULL
				AND NOT EXISTS (SELECT 1 FROM {$grants} g WHERE g.client_id = c.client_id)
				AND NOT EXISTS (SELECT 1 FROM {$pending} p WHERE p.client_id = c.client_id)",
				Clients::TYPE_DCR
			)
		);

		if ( null === $count || '' !== (string) $wpdb->last_error ) {
			return self::server_error();
		}

		if ( (int) $count < self::UNUSED_MAX ) {
			return true;
		}

		$oldest_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT c.id FROM {$clients} c
				WHERE c.type = %s AND c.last_authorized_at IS NULL AND c.created_at <= %d
				AND NOT EXISTS (SELECT 1 FROM {$grants} g WHERE g.client_id = c.client_id)
				AND NOT EXISTS (SELECT 1 FROM {$pending} p WHERE p.client_id = c.client_id)
				ORDER BY c.created_at ASC, c.id ASC LIMIT 1",
				Clients::TYPE_DCR,
				$cutoff
			)
		);

		if ( '' !== (string) $wpdb->last_error ) {
			return self::server_error();
		}

		$deleted = null === $oldest_id ? 0 : $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$clients} WHERE id = %d", (int) $oldest_id )
		);

		if ( false === $deleted ) {
			return self::server_error();
		}

		if ( 1 === (int) $deleted ) {
			return true;
		}

		$oldest = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(c.created_at) FROM {$clients} c
				WHERE c.type = %s AND c.last_authorized_at IS NULL
				AND NOT EXISTS (SELECT 1 FROM {$grants} g WHERE g.client_id = c.client_id)
				AND NOT EXISTS (SELECT 1 FROM {$pending} p WHERE p.client_id = c.client_id)",
				Clients::TYPE_DCR
			)
		);

		if ( null === $oldest || '' !== (string) $wpdb->last_error ) {
			return self::server_error();
		}

		$retry_after = max( 1, (int) $oldest + self::EVICT_AFTER - $now );

		return self::error( 'temporarily_unavailable', 'Registration is temporarily limited. Try again later.', 429, $retry_after );
		// phpcs:enable
	}

	/**
	 * Insert the client row.
	 *
	 * @param string $client_id Client id.
	 * @param array  $client    Validated client.
	 * @param int    $now       Current UTC Unix time.
	 * @return true|WP_Error
	 */
	private static function insert( string $client_id, array $client, int $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; registration is protected by the mutex above.
		$inserted = $wpdb->insert(
			Schema::clients_table(),
			array(
				'client_id_hash' => hash( 'sha256', $client_id ),
				'client_id'      => $client_id,
				'client_name'    => $client['client_name'],
				'type'           => Clients::TYPE_DCR,
				'redirect_uris'  => wp_json_encode( $client['redirect_uris'] ),
				'created_at'     => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d' )
		);

		return 1 === $inserted ? true : self::server_error();
	}

	/**
	 * Generate an opaque random client id.
	 *
	 * @return string
	 */
	private static function client_id(): string {
		return 'skc_' . bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Build an OAuth error.
	 *
	 * @param string   $code        Error code.
	 * @param string   $message     Safe description.
	 * @param int      $status      HTTP status.
	 * @param int|null $retry_after Retry delay.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status, ?int $retry_after = null ): WP_Error {
		$data = array( 'status' => $status );

		if ( null !== $retry_after ) {
			$data['retry_after'] = $retry_after;
		}

		return new WP_Error( $code, $message, $data );
	}

	/**
	 * Database failure response.
	 *
	 * @return WP_Error
	 */
	private static function server_error(): WP_Error {
		return self::error( 'oauth_server_error', 'The site could not register the app. Try again later.', 500 );
	}
}
