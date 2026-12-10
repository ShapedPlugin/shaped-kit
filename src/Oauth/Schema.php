<?php
/**
 * OAuth storage: clients, pending authorizations, grants, codes and tokens.
 *
 * A grant is one connection between an AI app and a user for one product endpoint. Tokens point to their
 * grant, so a refresh keeps the connection and one update on the grant disconnects every token at once.
 * A pending row holds a validated authorization request while the user decides; a code is the single-use
 * value the app exchanges for its first tokens.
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
 * - Indexed strings stay within 191 characters, the utf8mb4 limit core itself uses
 *   (wp-admin/includes/schema.php:53). A client_id can be a 512-character URL, so it is found through
 *   its SHA-256 hash.
 * - update_option() autoload argument: wp-includes/option.php:846.
 * - Every table is InnoDB: the token code relies on transactions (Tokens::begin()), and a MyISAM table keeps
 *   its writes through a ROLLBACK. dbDelta() runs the CREATE statement as written only for a missing table
 *   (wp-admin/includes/upgrade.php:3393-3399); an existing one only gets its fields and indexes compared
 *   (:3050-3071), so an existing table's engine is changed here with ALTER TABLE. WordPress does not strip
 *   NO_ENGINE_SUBSTITUTION (wp-includes/class-wpdb.php:660-668), but a server without it substitutes the
 *   engine silently, so the engine is read, never assumed. It is read on every token transaction, not
 *   stored: a stored answer goes stale when a table changes engine later (a site moved to another server)
 *   or when writing it fails, and either would let a pair be issued where a rollback cannot undo it.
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
	 * Clients table name without the site prefix.
	 */
	public const CLIENTS = 'shaped_kit_oauth_clients';

	/**
	 * Pending authorizations table name without the site prefix.
	 */
	public const PENDING = 'shaped_kit_oauth_pending';

	/**
	 * Authorization codes table name without the site prefix.
	 */
	public const CODES = 'shaped_kit_oauth_codes';

	/**
	 * Schema version. Change it whenever a table definition changes.
	 */
	public const VERSION = '1.3.0';

	/**
	 * Option holding the installed schema version.
	 */
	public const OPTION_VERSION = 'shaped_kit_oauth_db_version';

	/**
	 * Option schema 1.2.0 stored its engine check in. No longer read; install() and drop() delete it.
	 */
	public const OPTION_TRANSACTIONAL = 'shaped_kit_oauth_db_transactional';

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
	 * Clients table with the current site's prefix.
	 *
	 * @return string
	 */
	public static function clients_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::CLIENTS;
	}

	/**
	 * Pending authorizations table with the current site's prefix.
	 *
	 * @return string
	 */
	public static function pending_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::PENDING;
	}

	/**
	 * Authorization codes table with the current site's prefix.
	 *
	 * @return string
	 */
	public static function codes_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::CODES;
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

		$clients = self::clients_table();
		$pending = self::pending_table();
		$grants  = self::grants_table();
		$codes   = self::codes_table();
		$tokens  = self::tokens_table();
		$collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$clients} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id_hash char(64) NOT NULL,
				client_id varchar(512) NOT NULL,
				client_name varchar(100) NOT NULL DEFAULT '',
				type varchar(8) NOT NULL,
				redirect_uris text NOT NULL,
				metadata_expires_at bigint(20) unsigned DEFAULT NULL,
				created_at bigint(20) unsigned NOT NULL,
				last_authorized_at bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id_hash (client_id_hash),
				KEY type_created (type,created_at)
			) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$pending} (
				id varchar(64) NOT NULL,
				client_id varchar(512) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				redirect_uri varchar(512) NOT NULL,
				resource varchar(512) NOT NULL,
				scope varchar(256) NOT NULL DEFAULT '',
				code_challenge char(43) NOT NULL,
				state varchar(1024) NOT NULL DEFAULT '',
				status varchar(16) NOT NULL DEFAULT 'pending',
				grant_id bigint(20) unsigned DEFAULT NULL,
				created_at bigint(20) unsigned NOT NULL,
				expires_at bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (id),
				KEY expires_at (expires_at)
			) ENGINE=InnoDB {$collate};",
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
			) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$codes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code_hash char(64) NOT NULL,
				grant_id bigint(20) unsigned NOT NULL,
				client_id varchar(512) NOT NULL,
				redirect_uri varchar(512) NOT NULL,
				code_challenge char(43) NOT NULL,
				resource varchar(512) NOT NULL,
				scope varchar(256) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL,
				expires_at bigint(20) unsigned NOT NULL,
				used_at bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code_hash (code_hash),
				KEY expires_at (expires_at)
			) ENGINE=InnoDB {$collate};",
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
			) ENGINE=InnoDB {$collate};",
		);
	}

	/**
	 * Create or update every table on the current site and record the version.
	 *
	 * @return void
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		\dbDelta( self::get_schema() );

		self::convert_to_innodb();
		delete_option( self::OPTION_TRANSACTIONAL );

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
	 * Whether the tables a token transaction writes (codes, grants, tokens) are InnoDB right now. Read live
	 * on every call, never stored; a missing or unreadable table is a false answer. Token issuance refuses
	 * without it, so a pair is never written where a rollback cannot undo it.
	 *
	 * @return bool
	 */
	public static function transactional(): bool {
		foreach ( array( self::codes_table(), self::grants_table(), self::tokens_table() ) as $table ) {
			if ( 'innodb' !== self::engine( $table ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Convert every existing table that is not InnoDB. Whether it worked is read at issuance, not here.
	 *
	 * @return void
	 */
	private static function convert_to_innodb(): void {
		global $wpdb;

		foreach ( array( self::clients_table(), self::pending_table(), self::grants_table(), self::codes_table(), self::tokens_table() ) as $table ) {
			$engine = self::engine( $table );

			if ( 'innodb' !== $engine && '' !== $engine ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
				$wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" );
			}
		}
	}

	/**
	 * A table's engine in lower case, or '' when the table is missing or unreadable. Read from SHOW CREATE
	 * TABLE, which also answers for a temporary table; information_schema.TABLES does not list those.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	private static function engine( string $table ): string {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A read, though the sniff matches CREATE TABLE. Table name is the site prefix plus a constant.
		$row = $wpdb->get_row( "SHOW CREATE TABLE {$table}", ARRAY_N );
		$wpdb->suppress_errors( $suppress );

		if ( ! is_array( $row ) || ! isset( $row[1] ) || 1 !== preg_match( '/\)\s*ENGINE=(\w+)/i', (string) $row[1], $match ) ) {
			return '';
		}

		return strtolower( $match[1] );
	}

	/**
	 * Drop every table and the version option on the current site. Used by uninstall.
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;

		$tables = array( self::tokens_table(), self::codes_table(), self::grants_table(), self::pending_table(), self::clients_table() );
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a constant.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		delete_option( self::OPTION_VERSION );
		delete_option( self::OPTION_TRANSACTIONAL );
	}
}
