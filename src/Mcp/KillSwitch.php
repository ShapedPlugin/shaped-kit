<?php
/**
 * The KillSwitch file.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Mcp;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A site-level lock that keeps every MCP surface off, set outside the dashboard.
 *
 * - `define( 'SHAPED_MCP_DISABLED', true );` in wp-config.php locks the site, or the whole network.
 * - The `shaped_mcp/disabled` filter can add a lock but never lift the constant's (K-2): a host's
 *   policy must not be undone by another plugin's code. Core's own lock lets its filter override
 *   the constant (`wp-includes/load.php:1880`); this one deliberately does not.
 *
 * The lock only reads. It never writes an option, so it never revokes a grant or changes a switch
 * (K-4): removing the line brings back exactly the earlier state.
 */
final class KillSwitch {

	/**
	 * The wp-config constant. Shared by name with every ShapedPlugin product, which read it on their own (D6).
	 */
	public const CONSTANT = 'SHAPED_MCP_DISABLED';

	/**
	 * The filter. Shared by name with every product, like the constant.
	 */
	public const FILTER = 'shaped_mcp/disabled';

	/**
	 * Constant values that mean "not locked" (K-3). Any other defined value locks.
	 */
	private const UNLOCKED_VALUES = array( '', '0', 'false', 'no', 'off' );

	/**
	 * Is MCP locked off on this site right now?
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return '' !== self::source();
	}

	/**
	 * What locks MCP: 'constant', 'filter', or '' when nothing does. The filter is not asked while the
	 * constant locks (K-2), and only an exact `true` from it locks.
	 *
	 * @return string
	 */
	public static function source(): string {
		if ( defined( self::CONSTANT ) && self::constant_locks( constant( self::CONSTANT ) ) ) {
			return 'constant';
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- One name shared by every ShapedPlugin product (K-1).
		if ( true === apply_filters( 'shaped_mcp/disabled', false ) ) {
			return 'filter';
		}

		return '';
	}

	/**
	 * Does this constant value lock? Fails closed: any value but an explicit "no" locks (K-3).
	 *
	 * @param mixed $value The constant's value.
	 * @return bool
	 */
	public static function constant_locks( $value ): bool {
		if ( false === $value || null === $value ) {
			return false;
		}

		if ( ! is_scalar( $value ) ) {
			return true;
		}

		return ! in_array( strtolower( trim( (string) $value ) ), self::UNLOCKED_VALUES, true );
	}

	/**
	 * The refusal for an action that would grant access while locked (K-5), naming the source (K-6).
	 * Null when nothing locks.
	 *
	 * @return WP_Error|null
	 */
	public static function refusal() {
		$source = self::source();

		if ( '' === $source ) {
			return null;
		}

		$message = 'constant' === $source
			/* translators: %s: the constant's name. */
			? sprintf( __( 'MCP is turned off for this site in wp-config.php (%s). Remove that line to turn it on.', 'shaped-kit' ), self::CONSTANT )
			/* translators: %s: the filter's name. */
			: sprintf( __( 'MCP is turned off for this site by a plugin (the %s filter).', 'shaped-kit' ), self::FILTER );

		return new WP_Error(
			'shaped_kit_mcp_locked',
			$message,
			array(
				'status' => 403,
				'source' => $source,
			)
		);
	}
}
