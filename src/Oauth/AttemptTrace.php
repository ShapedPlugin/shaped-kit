<?php
/**
 * How far one hosted client's last sign-in got on this site (PRD E354, plan O4.11).
 *
 * Some host firewalls drop that client's requests by user agent before PHP runs, so the site never sees the
 * failure. Recording the steps that did arrive lets the dashboard name the first one that never came.
 *
 * - One option per step, holding only a Unix time: parallel requests never lose a write (lesson from E346),
 *   and nothing personal is stored (no IP, user agent string, token or client id).
 * - The endpoints are public, so writes are bounded: five rows per site, overwritten, at most one write per
 *   step every THROTTLE seconds; the tool step is written only on the first call after a new token.
 * - A user agent can be spoofed. The worst outcome is a wrong hint on the owner's dashboard.
 *
 * Verified sources (C1): get_option( $option, $default_value ) wp-includes/option.php:78;
 * update_option( $option, $value, $autoload ) :846, which adds a missing option with that autoload (:929);
 * delete_option() :1203; 'rest_post_dispatch' wp-includes/rest-api/class-wp-rest-server.php:512 (served
 * requests only, not rest_do_request()); WP_REST_Request::get_header() class-wp-rest-request.php:273.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Rest\McpController;
use ShapedKit\Rest\OauthController;

defined( 'ABSPATH' ) || exit;

/**
 * Record and summarise the steps of the last sign-in attempt.
 */
final class AttemptTrace {

	/** Option name prefix; one option per step. */
	public const PREFIX = 'shaped_kit_oauth_trace_';

	/** Steps in the order the client takes them. */
	public const STEPS = array( 'challenge', 'resource', 'server', 'token', 'tool' );

	/** Seconds before the same step is written again. */
	public const THROTTLE = 30;

	/** A following step this much older than the step before it belongs to an earlier attempt. */
	public const GAP = 60;

	/** Entries older than this are ignored. */
	public const MAX_AGE = DAY_IN_SECONDS;

	/** Sign-in steps come from the client's backend; tool calls carry its own agent (spike O0, PRD E354). */
	private const SIGN_IN_AGENT = '#^python-httpx/#i';

	private const TOOL_AGENT = '#claude-user#i';

	/**
	 * Hook the REST listener after the transport guard (priority 10) has set the final status.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'on_rest_post_dispatch' ), 20, 3 );
	}

	/**
	 * Sort a served REST answer into a step. Never changes the response.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   REST server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function on_rest_post_dispatch( $response, $server, $request ) {
		unset( $server );

		if ( ! ( $response instanceof \WP_HTTP_Response ) || ! ( $request instanceof \WP_REST_Request ) ) {
			return $response;
		}

		$step = self::step_for( (string) $request->get_route(), (int) $response->get_status() );
		if ( '' !== $step ) {
			self::record( $step, (string) $request->get_header( 'user_agent' ), time() );
		}

		return $response;
	}

	/**
	 * Record one step if OAuth is on and the user agent is the one that step uses.
	 *
	 * @param string $step       One of STEPS.
	 * @param string $user_agent Request user agent.
	 * @param int    $now        Current Unix time.
	 * @return void
	 */
	public static function record( string $step, string $user_agent, int $now ): void {
		if ( ! in_array( $step, self::STEPS, true ) || ! Endpoint::enabled() ) {
			return;
		}

		$agent = 'tool' === $step ? self::TOOL_AGENT : self::SIGN_IN_AGENT;
		if ( 1 !== preg_match( $agent, $user_agent ) ) {
			return;
		}

		$stored = self::stored( $step );

		if ( 'tool' === $step ) {
			// Only the first tool call after a new token: a busy connection writes nothing more.
			if ( $stored >= self::stored( 'token' ) ) {
				return;
			}
		} elseif ( $stored <= $now && $now - $stored < self::THROTTLE ) {
			return;
		}

		update_option( self::PREFIX . $step, $now, false );
	}

	/**
	 * The recent steps and the first one that probably never arrived.
	 *
	 * `stop` is `server` when the resource document was served but the server metadata never followed, and
	 * `tool` when a token was issued but no tool call followed; '' otherwise. When both match, the later
	 * attempt wins. `since` is the time of the last step that did arrive.
	 *
	 * @param int $now Current Unix time.
	 * @return array{steps: array<string, int|null>, stop: string, since: int|null}
	 */
	public static function summary( int $now ): array {
		$steps = array();
		foreach ( self::STEPS as $step ) {
			$time           = self::stored( $step );
			$steps[ $step ] = ( $time > 0 && $time <= $now && $now - $time <= self::MAX_AGE ) ? $time : null;
		}

		$stop  = '';
		$since = null;
		$pairs = array(
			'server' => 'resource',
			'tool'   => 'token',
		);
		foreach ( $pairs as $missing => $before ) {
			$anchor = $steps[ $before ];
			if ( null === $anchor || $now - $anchor < self::GAP ) {
				continue;
			}

			$after = $steps[ $missing ];
			if ( ( null === $after || $after < $anchor - self::GAP ) && ( null === $since || $anchor > $since ) ) {
				$stop  = $missing;
				$since = $anchor;
			}
		}

		return array(
			'steps' => $steps,
			'stop'  => $stop,
			'since' => $since,
		);
	}

	/**
	 * Remove every step (uninstall).
	 *
	 * @return void
	 */
	public static function delete_all(): void {
		foreach ( self::STEPS as $step ) {
			delete_option( self::PREFIX . $step );
		}
	}

	/**
	 * The step a REST answer stands for, or ''.
	 *
	 * @param string $route  Dispatched route.
	 * @param int    $status Final status.
	 * @return string
	 */
	private static function step_for( string $route, int $status ): string {
		$oauth = '/' . McpController::REST_NAMESPACE;

		if ( 1 === preg_match( '#^/([a-z0-9][a-z0-9_-]*)/mcp\z#', $route, $match ) ) {
			if ( ! Endpoint::is_live_product( $match[1] ) ) {
				return '';
			}
			if ( 401 === $status ) {
				return 'challenge';
			}

			return ( $status >= 200 && $status < 300 ) ? 'tool' : '';
		}

		if ( 200 === $status && 1 === preg_match( '#^' . preg_quote( $oauth, '#' ) . '/oauth/protected-resource/[a-z0-9][a-z0-9_-]*\z#', $route ) ) {
			return 'resource';
		}

		if ( 200 === $status && $oauth . OauthController::TOKEN_ROUTE === $route ) {
			return 'token';
		}

		return '';
	}

	/**
	 * The stored time of a step, 0 when none.
	 *
	 * @param string $step Step.
	 * @return int
	 */
	private static function stored( string $step ): int {
		$value = get_option( self::PREFIX . $step, 0 );

		return is_numeric( $value ) ? (int) $value : 0;
	}
}
