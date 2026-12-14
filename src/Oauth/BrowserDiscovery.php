<?php
/**
 * The browser discovery test's short-lived credential (plan D-O13, PRD E346–E348).
 *
 * An administrator mints one; the owner's browser sends it, as a header, to the MCP challenge and the two
 * metadata documents while OAuth may still be off. Each answer the server gives under it is recorded, and
 * "Turn on anyway" is accepted only when every answer the current products need was served.
 *
 * - Each answer is its own transient. A run sends several requests at once; one shared value written back by
 *   each of them loses answers (probed: 10 of 10 runs lost one).
 * - The expiry is fixed when the credential is minted. Recording never extends it, so repeated requests
 *   cannot keep a credential alive.
 * - A record shows that the request reached PHP and was answered, not that the browser received the
 *   answer intact (a proxy can still rewrite it); the browser checks the content (PRD E349).
 * - The credential opens only discovery answers, never a token, registration, revocation or tool call.
 *
 * Verified sources (C1): set_transient( $transient, $value, $expiration ) wp-includes/option.php:1509
 * (name at most 172 characters); get_transient() :1431 (false when missing or expired); delete_transient() :1380.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Mcp\KillSwitch;

defined( 'ABSPATH' ) || exit;

/**
 * Mint, recognise, record and check the browser discovery credential.
 */
final class BrowserDiscovery {

	/** Request header carrying the credential. */
	public const HEADER = 'X-Shaped-Kit-Browser-Discovery';

	/** Lifetime of one credential, in seconds. */
	public const TTL = 120;

	/** Transient name prefix (uninstall removes every row that starts with it). */
	public const PREFIX = 'shaped_kit_bd_';

	/**
	 * Issue a credential bound to one user.
	 *
	 * @param int $user_id Administrator who runs the test.
	 * @return string The credential, returned to that user once.
	 */
	public static function mint( int $user_id ): string {
		$token = 'skdiscover_' . bin2hex( random_bytes( 16 ) );
		set_transient(
			self::key( $token ),
			array(
				'user_id' => $user_id,
				'expires' => time() + self::TTL,
			),
			self::TTL
		);

		return $token;
	}

	/**
	 * Whether this request carries a live credential.
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		return null !== self::run( self::from_request() );
	}

	/**
	 * Record one answer served under the request's credential, for the rest of its fixed lifetime.
	 *
	 * @param string $answer `as`, `mcp:{slug}` or `prm:{slug}`.
	 * @return void
	 */
	public static function record( string $answer ): void {
		$token = self::from_request();
		$run   = self::run( $token );
		if ( null === $run ) {
			return;
		}

		$left = (int) $run['expires'] - time();
		if ( $left > 0 ) {
			set_transient( self::answer_key( $token, $answer ), 1, $left );
		}
	}

	/**
	 * Whether this user's credential has every required answer recorded.
	 *
	 * @param string   $token    Credential.
	 * @param int      $user_id  Current user.
	 * @param string[] $required Answers the current products need.
	 * @return bool
	 */
	public static function passed( string $token, int $user_id, array $required ): bool {
		$run = self::run( $token );
		if ( null === $run || $user_id < 1 || (int) $run['user_id'] !== $user_id ) {
			return false;
		}

		foreach ( $required as $answer ) {
			if ( false === get_transient( self::answer_key( $token, $answer ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * End a credential once it has been used to turn OAuth on. Its answer rows expire on their own and are
	 * worthless without it.
	 *
	 * @param string $token Credential.
	 * @return void
	 */
	public static function consume( string $token ): void {
		if ( self::valid_shape( $token ) ) {
			delete_transient( self::key( $token ) );
		}
	}

	/**
	 * Headers for a discovery answer given while OAuth is off, which only a credential (this one or the
	 * server's own self-check) can obtain: never stored by a page cache or CDN, which keys on the URL alone and
	 * would otherwise serve the answer to everyone, or an earlier 404 to the test.
	 *
	 * @return array<string,string>
	 */
	public static function no_cache_headers(): array {
		return array(
			'Cache-Control' => 'no-store',
			'Vary'          => self::HEADER . ', ' . \ShapedKit\Rest\OauthController::SELF_CHECK_HEADER,
		);
	}

	/**
	 * The live run for a credential, or null.
	 *
	 * @param string $token Credential.
	 * @return array{user_id:int,expires:int}|null
	 */
	private static function run( string $token ): ?array {
		if ( ! self::valid_shape( $token ) ) {
			return null;
		}

		$run = get_transient( self::key( $token ) );
		if ( ! is_array( $run ) || ! isset( $run['user_id'], $run['expires'] ) || (int) $run['expires'] <= time() ) {
			return null;
		}

		return $run;
	}

	/**
	 * The credential from the request header, or ''. Always '' while the site-level lock is on, so the
	 * credential opens nothing and no answer is recorded (PRD E404).
	 *
	 * @return string
	 */
	private static function from_request(): string {
		if ( KillSwitch::active() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked against a strict pattern before use, never printed.
		$token = isset( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] ) && is_string( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] ) ? wp_unslash( $_SERVER['HTTP_X_SHAPED_KIT_BROWSER_DISCOVERY'] ) : '';

		return self::valid_shape( $token ) ? $token : '';
	}

	/**
	 * Whether a value has the credential's exact shape.
	 *
	 * @param string $token Value.
	 * @return bool
	 */
	private static function valid_shape( string $token ): bool {
		return 1 === preg_match( '/^skdiscover_[a-f0-9]{32}$/D', $token );
	}

	/**
	 * Transient name of a run: only a hash of the credential is stored.
	 *
	 * @param string $token Credential.
	 * @return string
	 */
	private static function key( string $token ): string {
		return self::PREFIX . hash( 'sha256', $token );
	}

	/**
	 * Transient name of one recorded answer (fits the 172-character transient name limit).
	 *
	 * @param string $token  Credential.
	 * @param string $answer Answer.
	 * @return string
	 */
	private static function answer_key( string $token, string $answer ): string {
		return self::key( $token ) . '_' . md5( $answer );
	}
}
