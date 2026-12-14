<?php
/**
 * Events that end OAuth connections (plan 4.7): a user deleted or removed from a site, a password changed
 * or reset (D-O4), and OAuth switched off (D-O12). Each one revokes grants. A revoked grant's tokens and
 * unused codes stop working because every check reads the grant's `revoked_at` (Tokens::validate(),
 * refresh(), exchange_code()).
 *
 * Verified sources (C1):
 * - `deleted_user` ($id, $reassign, $user): wp-admin/includes/user.php:469, wp-admin/includes/ms.php:211.
 * - `remove_user_from_blog` ($user_id, $blog_id, $reassign) fires after switch_to_blog( $blog_id )
 *   (wp-includes/ms-functions.php:246-258), so `$wpdb->prefix` is already that site's. A network delete
 *   calls it for every site of the user (wp-admin/includes/ms.php:180-181); super admins cannot be
 *   deleted there (:160-163).
 * - `wp_set_password` ($password, $user_id, $user before the change): wp-includes/pluggable.php:3134.
 *   Core also fires it for a new user (user.php:2582, $user is the new user) and when a login upgrades
 *   the stored hash with the same password (user.php:224-226, :307-309). Only a password that differs
 *   from the old hash is a change (wp_check_password(), pluggable.php:2843); the check is slow on
 *   purpose, so it runs only when the user has a live grant.
 * - `after_password_reset` ($user, $new_pass): wp-includes/user.php:3537. reset_password() also calls
 *   wp_set_password() (:3526), but a replaced pluggable may not fire that action.
 * - `update_option_{$option}` ($old_value, $value, $option): wp-includes/option.php:1019, only when the
 *   value changed. `delete_option_{$option}` fires after the row is gone (:1264).
 * - wpdb::query() returns false on a database error and wpdb::print_error() already logs it
 *   (wp-includes/class-wpdb.php:2297-2304).
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Audit\LogListener;

defined( 'ABSPATH' ) || exit;

/**
 * Class Lifecycle
 */
final class Lifecycle {

	/**
	 * Hook the events.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'deleted_user', array( __CLASS__, 'revoke_user' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( __CLASS__, 'revoke_user' ), 10, 1 );
		add_action( 'wp_set_password', array( __CLASS__, 'on_password_set' ), 10, 3 );
		add_action( 'after_password_reset', array( __CLASS__, 'on_password_reset' ), 10, 1 );
		add_action( 'update_option_' . Endpoint::OPTION_ENABLED, array( __CLASS__, 'on_switch_changed' ), 10, 2 );
		add_action( 'delete_option_' . Endpoint::OPTION_ENABLED, array( __CLASS__, 'revoke_all' ), 10, 0 );
	}

	/**
	 * A password was set. The plaintext is only compared with the old hash, never kept or logged. Without
	 * the old user (a replaced pluggable that passes two arguments) it counts as a change.
	 *
	 * @param mixed $password Plaintext password.
	 * @param mixed $user_id  User id.
	 * @param mixed $old_user User before the change.
	 * @return void
	 */
	public static function on_password_set( $password, $user_id, $old_user = null ): void {
		$user_id = (int) $user_id;
		if ( ! self::has_live_grant( $user_id ) ) {
			return;
		}

		if ( $old_user instanceof \WP_User && is_string( $password ) && wp_check_password( $password, (string) $old_user->user_pass, $user_id ) ) {
			return;
		}

		self::revoke_user( $user_id );
	}

	/**
	 * A password was reset.
	 *
	 * @param mixed $user User whose password was reset.
	 * @return void
	 */
	public static function on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::revoke_user( $user->ID );
		}
	}

	/**
	 * The switch changed. Any value that does not mean "on" (Endpoint::enabled()) revokes every grant;
	 * switching on again restores nothing.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 * @return void
	 */
	public static function on_switch_changed( $old_value, $value ): void {
		if ( ! ( is_scalar( $value ) && '1' === (string) $value ) ) {
			self::revoke_all();
		}
	}

	/**
	 * Revoke every live grant of one user on the current site.
	 *
	 * @param mixed $user_id User id.
	 * @return bool False on a database error.
	 */
	public static function revoke_user( $user_id ): bool {
		if ( ! self::installed() ) {
			return true;
		}

		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$revoked = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d WHERE user_id = %d AND revoked_at IS NULL", time(), (int) $user_id ) );

		self::log_revoked( $revoked, (int) $user_id, 'account_changed' );

		return false !== $revoked;
	}

	/**
	 * Revoke every live grant on the current site.
	 *
	 * @return bool False on a database error.
	 */
	public static function revoke_all(): bool {
		if ( ! self::installed() ) {
			return true;
		}

		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		$revoked = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d WHERE revoked_at IS NULL", time() ) );

		self::log_revoked( $revoked, get_current_user_id(), 'disconnect_all' );

		return false !== $revoked;
	}

	/**
	 * Record a revoke that ended at least one grant. Every path that ends all of a user's or a site's grants
	 * passes here (dashboard, switch, account events), so each is logged once and a revoke that changed
	 * nothing writes no row (plan 4.5).
	 *
	 * @param int|false $revoked Rows changed, or false on a database error.
	 * @param int       $user_id User the row is filed under: the account changed, or the acting user.
	 * @param string    $reason  Reason label.
	 * @return void
	 */
	private static function log_revoked( $revoked, int $user_id, string $reason ): void {
		if ( ! is_int( $revoked ) || $revoked < 1 ) {
			return;
		}

		LogListener::on_oauth_event(
			array(
				'event'       => 'disconnected',
				/* translators: %d: number of connections. */
				'client_name' => sprintf( _n( 'All apps (%d connection)', 'All apps (%d connections)', $revoked, 'shaped-kit' ), $revoked ),
				'user_id'     => $user_id,
				'error_id'    => $reason,
			)
		);
	}

	/**
	 * Does the user have a live grant on the current site? A database error counts as yes, so the revoke
	 * is still tried.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private static function has_live_grant( int $user_id ): bool {
		if ( ! self::installed() ) {
			return false;
		}

		global $wpdb;

		$grants = Schema::grants_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
		return '0' !== $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$grants} WHERE user_id = %d AND revoked_at IS NULL", $user_id ) );
	}

	/**
	 * Are the OAuth tables on this site? These events fire on every site, including ones where OAuth was
	 * never installed, and an update on a missing table would print a database error.
	 *
	 * @return bool
	 */
	private static function installed(): bool {
		return '' !== (string) get_option( Schema::OPTION_VERSION, '' );
	}
}
