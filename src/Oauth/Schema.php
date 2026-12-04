<?php
/**
 * OAuth storage: the grants and tokens tables.
 *
 * A grant is one connection between an AI app and a user for one product endpoint. Tokens point to their
 * grant, so a refresh keeps the connection and one update on the grant disconnects every token at once.
 *
 * Rules for every column:
 * - Times are UTC Unix seconds. An unset time is NULL, never 0, so `IS NULL` means "not yet".
 * - Only a SHA-256 hash of a token is stored, as 64 lower-case hex characters.
 * - Values are scalars or JSON. Nothing is PHP-serialized.
 *
 * Verified sources (C1):
 * - dbDelta(): wp-admin/includes/upgrade.php:2936. It reads the table with DESCRIBE, errors suppressed
 *   (:3026-3028), creates it when missing and otherwise adds missing columns and indexes, so install()
 *   is safe to run again.
 * - $wpdb->prefix: wp-includes/class-wpdb.php:245, the current site's prefix on multisite.
 * - $wpdb->get_charset_collate(): wp-includes/class-wpdb.php:4110.
 * - update_option() autoload argument: wp-includes/option.php:846.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

defined( 'ABSPATH' ) || exit;

/**
 * Class Schema
 */
final class Schema {

	/**
	 * Grants table name without the site prefix.
	 */
	public const GRANTS = 'shaped_kit_oauth_grants';

	/**
	 * Tokens table name without the site prefix.
	 */
	public const TOKENS = 'shaped_kit_oauth_tokens';

	/**
	 * Schema version. Change it whenever a table definition changes.
	 */
	public const VERSION = '1.0.0';

	/**
	 * Option holding the installed schema version.
	 */
	public const OPTION_VERSION = 'shaped_kit_oauth_db_version';

	/**
	 * Grants table with the current site's prefix.
	 *
	 * @return string
	 */
	public static function grants_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::GRANTS;
	}

	/**
	 * Tokens table with the current site's prefix.
	 *
	 * @return string
	 */
	public static function tokens_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TOKENS;
	}

	/**
	 * CREATE TABLE statements in the form dbDelta parses: one definition per line and two spaces after
	 * PRIMARY KEY.
	 *
	 * `grant_id`, not `grant`: GRANT is a reserved word in MySQL.
	 *
	 * @return string[]
	 */
	public static function get_schema(): array {
		global $wpdb;

		$grants  = self::grants_table();
		$tokens  = self::tokens_table();
		$collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$grants} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(512) NOT NULL DEFAULT '',
				client_name varchar(100) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				resource varchar(512) NOT NULL DEFAULT '',
				scope varchar(256) NOT NULL DEFAULT '',
				pending_id varchar(64) NOT NULL,
				created_at bigint(20) unsigned NOT NULL,
				activated_at bigint(20) unsigned DEFAULT NULL,
				absolute_expires_at bigint(20) unsigned DEFAULT NULL,
				last_used_at bigint(20) unsigned DEFAULT NULL,
				revoked_at bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY pending_id (pending_id),
				KEY user_revoked (user_id,revoked_at),
				KEY created_at (created_at)
			) {$collate};",
			"CREATE TABLE {$tokens} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_hash char(64) NOT NULL,
				kind varchar(16) NOT NULL,
				grant_id bigint(20) unsigned NOT NULL,
				parent_id bigint(20) unsigned DEFAULT NULL,
				resource varchar(512) NOT NULL DEFAULT '',
				scope varchar(256) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL,
				expires_at bigint(20) unsigned NOT NULL,
				used_at bigint(20) unsigned DEFAULT NULL,
				revoked_at bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY grant_kind (grant_id,kind),
				KEY expires_at (expires_at)
			) {$collate};",
		);
	}

	/**
	 * Create or update both tables on the current site and record the version.
	 *
	 * @return void
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		\dbDelta( self::get_schema() );

		// Autoloaded: maybe_upgrade() reads it on every request, and a non-autoloaded option would cost a
		// query each time.
		update_option( self::OPTION_VERSION, self::VERSION, true );
	}

	/**
	 * Install when the stored version differs, which covers a fresh site and an upgrade from a release
	 * that had no OAuth tables.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( self::VERSION !== get_option( self::OPTION_VERSION, '' ) ) {
			self::install();
		}
	}

	/**
	 * Drop both tables and the version option on the current site. Used by uninstall.
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;

		foreach ( array( self::tokens_table(), self::grants_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		delete_option( self::OPTION_VERSION );
	}
}
