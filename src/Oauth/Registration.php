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
			$capacity = self::make_room( $now );

			if ( is_wp_error( $capacity ) ) {
				return $capacity;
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
