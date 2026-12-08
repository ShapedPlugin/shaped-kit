<?php
/**
 * New-connection email (plan 4.5, decision D-O11): "{app} was connected to {site} as you", once per grant,
 * when its first code is exchanged. It is the only signal a phished user gets.
 *
 * Sent from a single cron event, never inside the token request: a mail transport that is slow (the default
 * SMTP timeout is minutes) or throws (a replaced wp_mail() or a phpmailer_init hook) would otherwise hold or
 * break the token answer, and the client's retry of a used code revokes the grant (PRD E337). The event
 * carries the grant id and the redirect host only; everything else is read when it runs.
 *
 * Verified sources (C1):
 * - wp_schedule_single_event( $timestamp, $hook, $args ): wp-includes/cron.php:48; an identical event within
 *   ten minutes is dropped (:118-128), and the grant id makes each event unique.
 * - wp_unschedule_hook( $hook ): wp-includes/cron.php:681.
 * - switch_to_user_locale( $user_id ): wp-includes/l10n.php:1920 (6.2+), restore_previous_locale(): :1940.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Oauth;

use ShapedKit\Admin\DashboardPage;
use ShapedKit\Mcp\ProductRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Schedule and send the new-connection email.
 */
final class ConnectEmail {

	/** Cron hook that sends one email. */
	public const CRON_HOOK = 'shaped_kit_oauth_connect_email';

	/**
	 * Hook the sender.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'send' ), 10, 2 );
	}

	/**
	 * Drop every email not sent yet (deactivation and uninstall).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Queue the email for a grant that has just been activated and issued its first tokens.
	 *
	 * @param int    $grant_id     Grant id.
	 * @param string $redirect_uri Redirect URI the code was issued for.
	 * @return void
	 */
	public static function schedule( int $grant_id, string $redirect_uri ): void {
		$host = wp_parse_url( $redirect_uri, PHP_URL_HOST );

		wp_schedule_single_event( time(), self::CRON_HOOK, array( $grant_id, is_string( $host ) ? strtolower( $host ) : '' ) );
	}

	/**
	 * Cron callback. Nothing may escape it: a mail failure is the site's mail problem, not a broken event.
	 *
	 * @param mixed $grant_id      Grant id.
	 * @param mixed $redirect_host Redirect host the app returned to.
	 * @return bool True when wp_mail() accepted the message.
	 */
	public static function send( $grant_id, $redirect_host ): bool {
		try {
			return self::deliver( (int) $grant_id, is_string( $redirect_host ) ? $redirect_host : '' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Build and send the email for one activated grant.
	 *
	 * @param int    $grant_id      Grant id.
	 * @param string $redirect_host Redirect host.
	 * @return bool
	 */
	private static function deliver( int $grant_id, string $redirect_host ): bool {
		if ( $grant_id < 1 || '' === (string) get_option( Schema::OPTION_VERSION, '' ) ) {
			return false;
		}

		global $wpdb;
		$grants  = Schema::grants_table();
		$clients = Schema::clients_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are the site prefix plus constants; the id is prepared.
		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT g.user_id, g.client_id, g.client_name, g.resource, g.activated_at, c.type FROM {$grants} g LEFT JOIN {$clients} c ON BINARY c.client_id = BINARY g.client_id WHERE g.id = %d AND g.activated_at IS NOT NULL LIMIT 1", $grant_id ) );

		// A failed query leaves no result, so get_row() answers null for it too (wp-includes/class-wpdb.php:3106-3107).
		if ( null === $grant ) {
			return false;
		}

		$user = get_userdata( (int) $grant->user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}

		/**
		 * Whether to send the new-connection email (D-O11).
		 *
		 * @param bool   $send        Send it. Default true.
		 * @param int    $user_id     User the app was connected as.
		 * @param string $client_name Name the app gave itself.
		 */
		if ( ! apply_filters( 'shaped_kit/oauth_send_connect_email', true, (int) $user->ID, (string) $grant->client_name ) ) {
			return false;
		}

		$switched = switch_to_user_locale( (int) $user->ID );
		try {
			$message = self::message( $grant, $user, $redirect_host );

			return (bool) wp_mail( $user->user_email, $message['subject'], $message['body'] );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * The subject and plain-text body, in the recipient's language. The app name is the app's own claim,
	 * so it is quoted as such; a metadata-document client also shows the host of its client ID URL, the
	 * part no one else can claim (plan O3-13).
	 *
	 * @param object   $grant         Grant row joined with its client type.
	 * @param \WP_User $user          Recipient.
	 * @param string   $redirect_host Redirect host.
	 * @return array{subject:string,body:string}
	 */
	private static function message( $grant, \WP_User $user, string $redirect_host ): array {
		$app  = trim( wp_strip_all_tags( (string) $grant->client_name ) );
		$app  = '' === $app ? __( 'Unknown app', 'shaped-kit' ) : $app;
		$site = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );

		$product = __( 'AI tools', 'shaped-kit' );
		foreach ( ProductRegistry::all() as $entry ) {
			if ( Endpoint::endpoint_url( $entry['slug'] ) === (string) $grant->resource ) {
				$product = trim( wp_strip_all_tags( (string) $entry['name'] ) );
				break;
			}
		}

		/* translators: 1: name the app gave itself, 2: site name. */
		$subject = sprintf( __( 'An app calling itself “%1$s” was connected to %2$s', 'shaped-kit' ), $app, $site );

		/* translators: 1: name the app gave itself, 2: site name. */
		$lines = array( sprintf( __( 'An app calling itself “%1$s” was connected to %2$s as you.', 'shaped-kit' ), $app, $site ), '' );

		$publisher = Clients::TYPE_CIMD === (string) $grant->type ? wp_parse_url( (string) $grant->client_id, PHP_URL_HOST ) : null;
		if ( is_string( $publisher ) && '' !== $publisher ) {
			/* translators: %s: host of the app's client ID URL. */
			$lines[] = sprintf( __( 'Published by: %s', 'shaped-kit' ), strtolower( $publisher ) );
		}

		/* translators: %s: host the app returned to after sign-in. */
		$lines[] = sprintf( __( 'Returns to: %s', 'shaped-kit' ), '' === $redirect_host ? '-' : $redirect_host );
		/* translators: %s: product name. */
		$lines[] = sprintf( __( 'Product: %s', 'shaped-kit' ), $product );
		/* translators: %s: date and time of the connection. */
		$lines[] = sprintf( __( 'Connected: %s', 'shaped-kit' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $grant->activated_at ) );
		$lines[] = '';

		// The connected-apps list and its Disconnect buttons are for administrators only.
		if ( user_can( $user, 'manage_options' ) ) {
			/* translators: %s: URL of the connected-apps screen. */
			$lines[] = sprintf( __( 'Manage connected apps: %s', 'shaped-kit' ), Endpoint::admin_url( 'admin.php?page=' . DashboardPage::SLUG ) );
			$lines[] = '';
			$lines[] = __( 'If this was not you, disconnect it there and change your password.', 'shaped-kit' );
		} else {
			$lines[] = __( 'If this was not you, ask your site administrator to disconnect it, and change your password.', 'shaped-kit' );
		}

		return array(
			'subject' => $subject,
			'body'    => implode( "\n", $lines ),
		);
	}
}
