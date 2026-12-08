<?php
/**
 * Event listener for recording MCP tool executions into the audit log.
 *
 * Implements FR-S3 and listens to `shaped_kit/mcp_tool_called` actions fired by product modules.
 * Also tracks the authenticated Application Password name via core's `application_password_did_authenticate`.
 *
 * @package ShapedKit\Audit
 */

namespace ShapedKit\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Ingests tool execution telemetry into {$wpdb->prefix}shaped_kit_mcp_log.
 */
final class LogListener {

	/**
	 * Name of the currently authenticated Application Password for this request.
	 *
	 * @var string
	 */
	private static $current_app_password_name = '';

	/**
	 * Column width for product (LogTable schema varchar(64)).
	 */
	const MAX_PRODUCT = 64;

	/**
	 * Column width for ability (varchar(128)).
	 */
	const MAX_ABILITY = 128;

	/**
	 * Column width for app_password_name (varchar(255)).
	 */
	const MAX_APP_PASSWORD_NAME = 255;

	/**
	 * Max argument keys stored per row.
	 */
	const MAX_ARGUMENT_KEYS = 50;

	/**
	 * Max characters per argument key name.
	 */
	const MAX_ARGUMENT_KEY_LEN = 64;

	/**
	 * Registers event hooks for audit logging.
	 *
	 * Verified source:
	 * - application_password_did_authenticate in wp-includes/user.php:497.
	 * - shaped_kit/mcp_tool_called per PRD FR-S3.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'on_app_password_authenticated' ), 10, 2 );
		add_action( 'shaped_kit/mcp_tool_called', array( __CLASS__, 'on_tool_called' ), 10, 1 );
	}

	/**
	 * Captures the Application Password name upon successful authentication.
	 *
	 * @param \WP_User $user Authenticated user.
	 * @param array    $item Application password details array containing 'name' and 'uuid'.
	 *
	 * @return void
	 */
	public static function on_app_password_authenticated( $user, array $item ): void {
		if ( ! empty( $item['name'] ) && is_string( $item['name'] ) ) {
			$name = sanitize_text_field( $item['name'] );
			// "OAuth: …" is reserved for OAuth connections (on_oauth_authenticated()), so an Application
			// Password cannot be named to pass for one. Spaces, control and format characters are ignored
			// when matching, so "O\u{200B}Auth :" is caught too (PRD E334).
			$probe = strtolower( (string) preg_replace( '/[\p{Cc}\p{Cf}\p{Z}]+/u', '', $name ) );
			if ( 0 === strpos( $probe, 'oauth' ) ) {
				$name = __( 'App password:', 'shaped-kit' ) . ' ' . $name;
			}

			self::$current_app_password_name = self::clip( $name, self::MAX_APP_PASSWORD_NAME );
		}
	}

	/**
	 * Captures the OAuth client label after a bearer token validates.
	 *
	 * @param string $client_name Client name stored with the grant.
	 * @return void
	 */
	public static function on_oauth_authenticated( string $client_name ): void {
		self::$current_app_password_name = self::oauth_label( $client_name );
	}

	/**
	 * The "OAuth: {client name}" label; an empty or unreadable name becomes "Unknown app".
	 *
	 * @param mixed $client_name Client name.
	 * @return string
	 */
	private static function oauth_label( $client_name ): string {
		$client_name = is_string( $client_name ) ? sanitize_text_field( $client_name ) : '';
		if ( '' === $client_name ) {
			$client_name = __( 'Unknown app', 'shaped-kit' );
		}

		return self::clip( 'OAuth: ' . $client_name, self::MAX_APP_PASSWORD_NAME );
	}

	/**
	 * Records a security-relevant OAuth event without storing credential or identifier values.
	 *
	 * @param array $event Event name, outcome, client name and safe identifier keys.
	 * @return bool True when the event was inserted.
	 */
	public static function on_oauth_event( array $event ): bool {
		$allowed_events = array(
			'connection_approved',
			'connection_refused',
			'code_reused',
			'refresh_token_reused',
			'disconnected',
		);
		$name           = isset( $event['event'] ) && is_string( $event['event'] ) ? sanitize_key( $event['event'] ) : '';
		if ( ! in_array( $name, $allowed_events, true ) ) {
			return false;
		}

		$outcome = 'connection_refused' === $name ? 'denied' : 'ok';
		return self::on_tool_called(
			array(
				'product'           => 'oauth',
				'ability'           => 'oauth/' . $name,
				'outcome'           => $outcome,
				'user_id'           => isset( $event['user_id'] ) ? absint( $event['user_id'] ) : get_current_user_id(),
				'app_password_name' => self::oauth_label( $event['client_name'] ?? '' ),
				'argument_keys'     => isset( $event['argument_keys'] ) && is_array( $event['argument_keys'] ) ? $event['argument_keys'] : array(),
				'error_id'          => isset( $event['error_id'] ) && is_string( $event['error_id'] ) ? $event['error_id'] : null,
			)
		);
	}

	/**
	 * Returns the currently captured application password name (or empty string).
	 *
	 * @return string
	 */
	public static function get_current_app_password_name(): string {
		return self::$current_app_password_name;
	}

	/**
	 * Resets in-memory request state (useful for tests and sub-requests).
	 *
	 * @return void
	 */
	public static function reset_state(): void {
		self::$current_app_password_name = '';
	}

	/**
	 * Handles the `shaped_kit/mcp_tool_called` action and inserts an audit log row.
	 *
	 * Payload expected from products:
	 * array(
	 *     'product'           => (string) Product slug, e.g. 'location-weather',
	 *     'ability'           => (string) Fully-qualified ability name, e.g. 'location-weather/get-context',
	 *     'outcome'           => (string) 'ok' | 'error' | 'denied' | 'confirmation_required' | 'confirmed',
	 *     'user_id'           => (int, optional) Defaults to get_current_user_id(),
	 *     'app_password_name' => (string, optional) Defaults to self::$current_app_password_name,
	 *     'error_id'          => (string|null, optional) Nullable error identifier,
	 *     'duration_ms'       => (int, optional) Duration in milliseconds,
	 *     'arguments'         => (array, optional) Raw arguments passed to the tool. ONLY KEYS ARE STORED.
	 *     'argument_keys'     => (array, optional) Pre-extracted keys.
	 * )
	 *
	 * Safe guard: All execution wrapped in try / catch(\Throwable) so database errors never disrupt
	 * the caller or crash the tool execution (PRD §19 E32).
	 *
	 * @param mixed $payload Tool call metadata.
	 *
	 * @return bool True if logged successfully, false otherwise.
	 */
	public static function on_tool_called( $payload ): bool {
		if ( ! is_array( $payload ) ) {
			return false;
		}

		try {
			return self::insert_log( $payload );
		} catch ( \Throwable $e ) {
			// Fail silently: logging must never crash the tool response (PRD E32).
			return false;
		}
	}

	/**
	 * Cap and truncate argument key names so the JSON fits the text column.
	 *
	 * @param array $keys Raw key names.
	 * @return array
	 */
	public static function bound_argument_keys( array $keys ): array {
		$truncated = false;
		$out       = array();

		foreach ( $keys as $key ) {
			if ( count( $out ) >= self::MAX_ARGUMENT_KEYS ) {
				$truncated = true;
				break;
			}
			$key     = sanitize_text_field( (string) $key );
			$clipped = self::clip( $key, self::MAX_ARGUMENT_KEY_LEN );
			if ( $clipped !== $key ) {
				$key       = $clipped;
				$truncated = true;
			}
			if ( '' === $key ) {
				continue;
			}
			$out[] = $key;
		}

		if ( $truncated ) {
			$out[] = '__truncated';
		}

		return $out;
	}

	/**
	 * Shorten a value to a column width counted in characters, never splitting a multibyte character.
	 *
	 * The columns are varchar(N), which MySQL counts in characters. A byte cut can end inside a UTF-8
	 * sequence, and wpdb then refuses the whole row: process_fields() compares the value with
	 * strip_invalid_text() and returns false on any change (wp-includes/class-wpdb.php). mb_substr()
	 * is always defined under WordPress (wp-includes/compat.php:272).
	 *
	 * @param string $value Value.
	 * @param int    $width Column width in characters.
	 * @return string
	 */
	public static function clip( string $value, int $width ): string {
		return mb_strlen( $value, 'UTF-8' ) > $width ? mb_substr( $value, 0, $width, 'UTF-8' ) : $value;
	}

	/**
	 * Prepares and inserts a log row into the table.
	 *
	 * @param array $payload Validated tool telemetry payload.
	 *
	 * @return bool True on success, false on failure.
	 */
	private static function insert_log( array $payload ): bool {
		global $wpdb;

		$product = isset( $payload['product'] ) ? sanitize_key( (string) $payload['product'] ) : '';
		$ability = isset( $payload['ability'] ) ? sanitize_text_field( (string) $payload['ability'] ) : '';

		if ( '' === $product || '' === $ability ) {
			return false;
		}

		$product = self::clip( $product, self::MAX_PRODUCT );
		$ability = self::clip( $ability, self::MAX_ABILITY );

		$allowed_outcomes = array( 'ok', 'error', 'denied', 'confirmation_required', 'confirmed', 'unknown' );
		$outcome          = isset( $payload['outcome'] ) && in_array( $payload['outcome'], $allowed_outcomes, true )
			? $payload['outcome']
			: 'unknown';

		$user_id = isset( $payload['user_id'] ) ? absint( $payload['user_id'] ) : get_current_user_id();

		$app_password_name = ! empty( $payload['app_password_name'] ) && is_string( $payload['app_password_name'] )
			? sanitize_text_field( $payload['app_password_name'] )
			: self::$current_app_password_name;
		$app_password_name = self::clip( (string) $app_password_name, self::MAX_APP_PASSWORD_NAME );

		$error_id = isset( $payload['error_id'] ) && is_string( $payload['error_id'] )
			? self::clip( sanitize_text_field( $payload['error_id'] ), 64 )
			: null;

		$duration_ms = isset( $payload['duration_ms'] ) ? absint( $payload['duration_ms'] ) : 0;

		// Extract argument keys ONLY — NEVER store argument values to prevent PII leaks (PRD FR-S3, §19 E36).
		$argument_keys = array();
		if ( isset( $payload['argument_keys'] ) && is_array( $payload['argument_keys'] ) ) {
			$argument_keys = array_values( array_map( 'strval', $payload['argument_keys'] ) );
		} elseif ( isset( $payload['arguments'] ) && is_array( $payload['arguments'] ) ) {
			$argument_keys = array_values( array_map( 'strval', array_keys( $payload['arguments'] ) ) );
		}

		$argument_keys = self::bound_argument_keys( $argument_keys );

		$created_at = current_time( 'mysql', true ); // UTC datetime per PRD FR-S3.

		$table_name = LogTable::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into custom audit log table.
		$result = $wpdb->insert(
			$table_name,
			array(
				'created_at'        => $created_at,
				'user_id'           => $user_id,
				'app_password_name' => $app_password_name,
				'product'           => $product,
				'ability'           => $ability,
				'outcome'           => $outcome,
				'error_id'          => $error_id,
				'duration_ms'       => $duration_ms,
				'argument_keys'     => (string) wp_json_encode( $argument_keys ),
			),
			array(
				'%s',
				'%d',
				'%s',
				'%s',
				'%s',
				'%s',
				null === $error_id ? '%s' : '%s',
				'%d',
				'%s',
			)
		);

		return false !== $result;
	}
}
