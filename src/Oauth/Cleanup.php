<?php
/**
 * Daily cleanup of the OAuth tables. Every check already compares expiry, so a stale row only
 * costs space; nothing here changes what a request is allowed to do.
 *
 * - Codes: deleted once expired.
 * - Pending authorizations: deleted a day after they expired.
 * - Tokens: deleted seven days after they expired. A used refresh token stays until its own expiry, so
 *   reuse detection lasts as long as the token could have been used.
 * - Grants: never activated and a day old; or activated more than a day ago with no token left (revoked,
 *   expired or idle). The day keeps a grant that is between activation and its first tokens.
 * - DCR clients: a day old, never authorized, and used by no grant or pending row.
 * - CIMD clients: metadata expired and used by no grant or pending row, even if authorized: the row is only a
 *   cache of a document fetched again from its URL, while a DCR row is the client's only record.
 *
 * Verified sources (C1):
 * - wp_schedule_event(): wp-includes/cron.php:252; wp_next_scheduled(): :859; wp_clear_scheduled_hook():
 *   :576.
 * - A cron event with no arguments calls its callback with no arguments (do_action_ref_array( $hook,
 *   $v['args'] ), wp-cron.php:191), so run() takes none.
 * - wpdb::query() returns the affected row count, or false on a database error
 *   (wp-includes/class-wpdb.php:2297-2304, :2310-2319); a multi-table `DELETE g FROM` matches the same
 *   `delete` branch.
 * - Table columns: src/Oauth/Schema.php.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

defined( 'ABSPATH' ) || exit;

/**
 * Class Cleanup
 */
final class Cleanup {

	/**
	 * WP-Cron hook.
	 */
	public const CRON_HOOK = 'shaped_kit_oauth_cleanup';

	/**
	 * How long a stale pending row, unused grant or unused client is kept (1 day).
	 */
	public const STALE = 86400;

	/**
	 * How long an expired token is kept (7 days).
	 */
	public const TOKEN_KEEP = 604800;

	/**
	 * Hook the cleanup and schedule it once a day.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the schedule.
	 *
	 * @return void
	 */
	public static function unregister(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function run(): void {
		self::prune( time() );
	}

	/**
	 * Delete stale rows. One failed query does not stop the others.
	 *
	 * @param int $now Current UTC Unix time.
	 * @return array<string,int|false> Rows deleted per table, or false on a database error. Empty when the
	 *                                 tables are not installed on this site.
	 */
	public static function prune( int $now ): array {
		if ( '' === (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			return array();
		}

		global $wpdb;

		$codes   = Schema::codes_table();
		$pending = Schema::pending_table();
		$tokens  = Schema::tokens_table();
		$grants  = Schema::grants_table();
		$clients = Schema::clients_table();
		$stale   = $now - self::STALE;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus a constant.
		$deleted = array(
			'codes'   => $wpdb->query( $wpdb->prepare( "DELETE FROM {$codes} WHERE expires_at <= %d", $now ) ),
			'pending' => $wpdb->query( $wpdb->prepare( "DELETE FROM {$pending} WHERE expires_at <= %d", $stale ) ),
			'tokens'  => $wpdb->query( $wpdb->prepare( "DELETE FROM {$tokens} WHERE expires_at <= %d", $now - self::TOKEN_KEEP ) ),
			'grants'  => $wpdb->query(
				$wpdb->prepare(
					"DELETE g FROM {$grants} g LEFT JOIN {$tokens} t ON t.grant_id = g.id
					WHERE t.id IS NULL AND ( ( g.activated_at IS NULL AND g.created_at <= %d ) OR g.activated_at <= %d )",
					$stale,
					$stale
				)
			),
		);

		// After grants, so a client whose only grant was just removed goes in the same run. An expired CIMD row
		// is safe to remove only when no live authorization flow or connection still points to it.
		$deleted['clients'] = $wpdb->query(
			$wpdb->prepare(
				"DELETE c FROM {$clients} c
				LEFT JOIN {$grants} g ON g.client_id = c.client_id
				LEFT JOIN {$pending} p ON p.client_id = c.client_id
				WHERE g.id IS NULL AND p.id IS NULL AND (
					( c.type = %s AND c.last_authorized_at IS NULL AND c.created_at <= %d )
					OR ( c.type = %s AND c.metadata_expires_at <= %d )
				)",
				Clients::TYPE_DCR,
				$stale,
				Clients::TYPE_CIMD,
				$now
			)
		);
		// phpcs:enable

		return $deleted;
	}
}
