<?php
/**
 * WriteGuard safety rails for mutating and destructive MCP tools.
 *
 * Implements FR-S2 (Level 1 server-side confirmation round-trip):
 * 1. Dry-run preview + cryptographically secure 32-byte confirmation token (300s TTL).
 * 2. Strict three-way binding: User ID + Canonical Argument Hash + Entity State Fingerprint.
 * 3. Atomic single-use token consumption via delete_option/delete_transient row check.
 * 4. Idempotency key replay protection (24h TTL).
 *
 * Safety properties: full argument hash verification and atomic deletion row-count checks.
 *
 * Source citations:
 * - delete_transient(): wp-includes/option.php:1380
 * - delete_option(): wp-includes/option.php:1229
 * - get_transient(): wp-includes/option.php:1431
 * - set_transient(): wp-includes/option.php:1509
 * - get_current_user_id(): wp-includes/user.php:3698
 * - wp_json_encode(): wp-includes/functions.php:4460
 * - get_post(): wp-includes/post.php:830
 *
 * @package ShapedKit
 */

namespace ShapedKit\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Class WriteGuard
 */
class WriteGuard {

	/**
	 * Confirmation token time-to-live in seconds (5 minutes).
	 *
	 * @var int
	 */
	const CONFIRM_TTL = 300;

	/**
	 * Idempotency record time-to-live in seconds (24 hours).
	 *
	 * @var int
	 */
	const IDEM_TTL = 86400;

	/**
	 * Build a confirmation preview response with a token bound to entity state and arguments.
	 *
	 * @param string $ability     Ability/tool name (e.g. "real-testimonials/delete-testimonial").
	 * @param string $entity_key  Stable identifier of the target entity (e.g. "testimonial:42").
	 * @param string $fingerprint String capturing the entity's current mutable state.
	 * @param array  $preview     Human and agent-readable preview payload.
	 * @param array  $arguments   Tool arguments to bind canonically to the token.
	 * @param int    $user_id     Optional user ID. Defaults to get_current_user_id().
	 * @return array|\WP_Error Confirmation required response payload, or an error when the arguments cannot be encoded.
	 */
	public static function preview( $ability, $entity_key, $fingerprint, array $preview, array $arguments = array(), $user_id = 0 ) {
		$uid = $user_id ? (int) $user_id : (int) get_current_user_id();

		$arg_hash = self::canonical_arg_hash( $arguments );
		if ( '' === $arg_hash ) {
			return self::unencodable_arguments();
		}

		// Generate 32-character cryptographically secure token.
		$token = bin2hex( random_bytes( 16 ) );

		$payload = array(
			'token'       => $token,
			'fingerprint' => (string) $fingerprint,
			'arg_hash'    => $arg_hash,
			'user_id'     => $uid,
			'created_at'  => time(),
		);

		set_transient( self::confirm_key( $uid, $ability, $entity_key ), $payload, self::CONFIRM_TTL );

		return array(
			'status'             => 'confirmation_required',
			'preview'            => $preview,
			'confirmation_token' => $token,
			'expires_in'         => self::CONFIRM_TTL,
			'next_step'          => 'Call this tool again with the same parameters plus confirmation_token to execute.',
		);
	}

	/**
	 * Validate and atomically consume a confirmation token.
	 *
	 * @param string $ability             Ability name.
	 * @param string $entity_key          Target entity key.
	 * @param string $current_fingerprint Current mutable state fingerprint of the target entity.
	 * @param string $token               Confirmation token supplied by caller.
	 * @param array  $arguments           Current tool arguments to verify against preview.
	 * @param int    $user_id             Optional user ID. Defaults to get_current_user_id().
	 * @return true|\WP_Error True if confirmation succeeds, or WP_Error on rejection.
	 */
	public static function confirm( $ability, $entity_key, $current_fingerprint, $token, array $arguments = array(), $user_id = 0 ) {
		if ( empty( $token ) ) {
			return new \WP_Error(
				'confirmation_required',
				__( 'This action makes permanent changes. Call again without confirmation_token to preview, then supply the returned confirmation_token to execute.', 'shaped-kit' ),
				array(
					'status'    => 400,
					'next_step' => 'preview first without confirmation_token',
				)
			);
		}

		$uid       = $user_id ? (int) $user_id : (int) get_current_user_id();
		$trans_key = self::confirm_key( $uid, $ability, $entity_key );
		$stored    = get_transient( $trans_key );

		if ( ! is_array( $stored ) || empty( $stored['token'] ) ) {
			return new \WP_Error(
				'confirmation_expired',
				__( 'Your confirmation token has expired or was already used. Run a fresh call to preview and obtain a new confirmation_token.', 'shaped-kit' ),
				array(
					'status'    => 410,
					'next_step' => 'preview again',
				)
			);
		}

		// Token string check (timing-safe).
		if ( ! hash_equals( (string) $stored['token'], (string) $token ) ) {
			return new \WP_Error(
				'confirmation_invalid',
				__( 'The confirmation_token does not match. Run a fresh call to preview.', 'shaped-kit' ),
				array(
					'status'    => 403,
					'next_step' => 'preview again',
				)
			);
		}

		// Canonical argument hash check.
		if ( isset( $stored['arg_hash'] ) ) {
			$current_arg_hash = self::canonical_arg_hash( $arguments );
			if ( '' === $current_arg_hash ) {
				return self::unencodable_arguments();
			}
			if ( ! hash_equals( (string) $stored['arg_hash'], (string) $current_arg_hash ) ) {
				return new \WP_Error(
					'confirmation_invalid',
					__( 'The arguments provided do not match the previewed action. Run a fresh call to preview.', 'shaped-kit' ),
					array(
						'status'    => 400,
						'next_step' => 'preview again',
					)
				);
			}
		}

		// State fingerprint check (guard against stale numbers or concurrent admin edits).
		if ( (string) $stored['fingerprint'] !== (string) $current_fingerprint ) {
			delete_transient( $trans_key );
			return new \WP_Error(
				'state_changed',
				__( 'The record changed since you previewed it. Run a fresh call to inspect current state before executing.', 'shaped-kit' ),
				array(
					'status'    => 409,
					'next_step' => 'preview again',
				)
			);
		}

		// Atomic consumption: execution only proceeds if delete removes the transient record.
		$consumed = delete_transient( $trans_key );
		if ( ! $consumed ) {
			return new \WP_Error(
				'confirmation_already_consumed',
				__( 'This confirmation token has already been consumed by another concurrent request.', 'shaped-kit' ),
				array(
					'status'    => 409,
					'next_step' => 'preview again',
				)
			);
		}

		return true;
	}

	/**
	 * Idempotency lock TTL in seconds.
	 *
	 * @var int
	 */
	const IDEM_LOCK_TTL = 30;

	/**
	 * Run a mutation at most once per idempotency key (per user + ability + entity + arg hash).
	 *
	 * Records wrap the result so a boolean false can replay. A reused key with different
	 * canonical arguments returns `idempotency_key_reused`. Concurrent callers take a short
	 * WP_Upgrader lock (create_lock / release_lock — wp-admin/includes/class-wp-upgrader.php).
	 *
	 * @param string   $ability         Ability name.
	 * @param string   $entity_key      Target entity key.
	 * @param string   $idempotency_key Optional idempotency key from caller.
	 * @param callable $callback        Mutating callable to execute.
	 * @param int      $user_id         Optional user ID. Defaults to get_current_user_id().
	 * @param array    $arguments       Arguments bound into the cache record (control keys stripped).
	 * @return mixed Cached or executed result, or WP_Error on key reuse / lock failure.
	 */
	public static function idempotent( $ability, $entity_key, $idempotency_key, callable $callback, $user_id = 0, array $arguments = array() ) {
		if ( empty( $idempotency_key ) ) {
			return $callback();
		}

		$uid       = $user_id ? (int) $user_id : (int) get_current_user_id();
		$cache_key = self::idem_key( $uid, $ability, $entity_key, $idempotency_key );
		$arg_hash  = self::canonical_arg_hash( $arguments );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return self::replay_idempotent_record( $cached, $arg_hash );
		}

		$lock_name = 'sk_mcp_idlk_' . md5( $cache_key );
		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		if ( ! \WP_Upgrader::create_lock( $lock_name, self::IDEM_LOCK_TTL ) ) {
			// Another request holds the lock — re-read cache; if still empty, refuse rather than double-run.
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return self::replay_idempotent_record( $cached, $arg_hash );
			}

			return new \WP_Error(
				'idempotency_in_progress',
				__( 'This change is already running. Retry with the same idempotency key in a moment.', 'shaped-kit' ),
				array( 'status' => 409 )
			);
		}

		try {
			// Re-check under the lock in case the winner finished between the first get and the lock.
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return self::replay_idempotent_record( $cached, $arg_hash );
			}

			$result = $callback();

			// Only cache successful results; do not cache errors.
			if ( ! is_wp_error( $result ) ) {
				set_transient(
					$cache_key,
					array(
						'arg_hash' => $arg_hash,
						'result'   => $result,
					),
					self::IDEM_TTL
				);
			}

			return $result;
		} finally {
			\WP_Upgrader::release_lock( $lock_name );
		}
	}

	/**
	 * Replay a stored idempotency record, or refuse when the argument hash does not match.
	 *
	 * @param mixed  $cached   Transient value.
	 * @param string $arg_hash Canonical argument hash for this call.
	 * @return mixed
	 */
	private static function replay_idempotent_record( $cached, $arg_hash ) {
		// Legacy flat cache: treat as a result with no argument binding.
		if ( ! is_array( $cached ) || ! array_key_exists( 'result', $cached ) ) {
			if ( is_array( $cached ) ) {
				$cached['idempotent_replay'] = true;
			}
			return $cached;
		}

		$stored_hash = isset( $cached['arg_hash'] ) ? (string) $cached['arg_hash'] : '';
		if ( '' !== $stored_hash && ! hash_equals( $stored_hash, (string) $arg_hash ) ) {
			return new \WP_Error(
				'idempotency_key_reused',
				__( 'This idempotency key was already used with different arguments.', 'shaped-kit' ),
				array( 'status' => 409 )
			);
		}

		$result = $cached['result'];
		if ( is_array( $result ) ) {
			$result['idempotent_replay'] = true;
		}

		return $result;
	}

	/**
	 * Computes a deterministic SHA-256 hash of canonical arguments.
	 *
	 * Strips control tokens ('confirmation_token', 'confirm_token', 'idempotency_key', 'dry_run'),
	 * recursively sorts keys, and encodes with fixed JSON flags.
	 *
	 * @param array $arguments Input arguments.
	 * @return string SHA-256 hash.
	 */
	public static function canonical_arg_hash( array $arguments ) {
		$stripped = self::strip_control_keys( $arguments );
		$sorted   = self::ksort_recursive( $stripped );

		$json = wp_json_encode( $sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		// Hashing false would give every unencodable argument set the same hash (PRD E190); '' is refused instead.
		return false === $json ? '' : hash( 'sha256', $json );
	}

	/**
	 * Computes a fingerprint string for a WordPress post.
	 *
	 * @param \WP_Post|int $post         Post object or ID.
	 * @param array        $extra_fields Optional additional fields (e.g. meta/tax values).
	 * @return string Fingerprint string.
	 */
	public static function fingerprint_post( $post, array $extra_fields = array() ) {
		$post_obj = is_numeric( $post ) ? get_post( (int) $post ) : $post;

		if ( ! ( $post_obj instanceof \WP_Post ) ) {
			return 'post:0';
		}

		$data = array(
			'id'       => (int) $post_obj->ID,
			'modified' => (string) $post_obj->post_modified_gmt,
			'status'   => (string) $post_obj->post_status,
		);

		if ( ! empty( $extra_fields ) ) {
			$data['extra'] = self::ksort_recursive( $extra_fields );
		}

		$json = wp_json_encode( $data );

		// Unencodable extra fields never match a stored fingerprint, so the confirmation fails closed (E190).
		return false === $json ? 'unencodable:' . bin2hex( random_bytes( 8 ) ) : hash( 'sha256', $json );
	}

	/**
	 * Transient key for confirmation tokens.
	 *
	 * Keeps transient key length <= 55 characters (well below 172 character ceiling).
	 *
	 * @param int    $user_id    User ID.
	 * @param string $ability    Ability name.
	 * @param string $entity_key Entity identifier.
	 * @return string Transient key.
	 */
	public static function confirm_key( $user_id, $ability, $entity_key ) {
		return 'sk_mcp_cf_' . (int) $user_id . '_' . md5( $ability . '|' . $entity_key );
	}

	/**
	 * Transient key for idempotency caches.
	 *
	 * @param int    $user_id         User ID.
	 * @param string $ability         Ability name.
	 * @param string $entity_key      Entity identifier.
	 * @param string $idempotency_key Caller-supplied idempotency key.
	 * @return string Transient key.
	 */
	public static function idem_key( $user_id, $ability, $entity_key, $idempotency_key ) {
		return 'sk_mcp_id_' . (int) $user_id . '_' . md5( $ability . '|' . $entity_key . '|' . $idempotency_key );
	}

	/**
	 * The refusal for arguments that cannot be encoded.
	 *
	 * @return \WP_Error
	 */
	private static function unencodable_arguments() {
		return new \WP_Error(
			'invalid_arguments',
			__( 'These arguments cannot be confirmed safely (a value is not a finite number, or the data is nested too deeply). Send plain values and try again.', 'shaped-kit' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Remove top-level WriteGuard control parameters only.
	 *
	 * Nested keys named dry_run / confirmation_token stay in the hash so a preview and
	 * confirm cannot disagree on nested payload meaning.
	 *
	 * @param array $data Input array.
	 * @return array Cleaned array.
	 */
	private static function strip_control_keys( array $data ) {
		unset( $data['confirmation_token'], $data['confirm_token'], $data['idempotency_key'], $data['dry_run'] );

		return $data;
	}

	/**
	 * Recursively sort associative arrays by key.
	 *
	 * @param mixed $data Input array or scalar.
	 * @return mixed Sorted data.
	 */
	private static function ksort_recursive( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		// Check if sequential array.
		$is_assoc = array_keys( $data ) !== range( 0, count( $data ) - 1 );
		if ( $is_assoc ) {
			ksort( $data );
		}

		foreach ( $data as $k => $v ) {
			if ( is_array( $v ) ) {
				$data[ $k ] = self::ksort_recursive( $v );
			}
		}

		return $data;
	}
}
