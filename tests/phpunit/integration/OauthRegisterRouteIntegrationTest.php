<?php
/**
 * The public dynamic client registration route: JSON-only RFC 7591 responses, body limits, no-store
 * headers and no route while OAuth or open registration is off.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Endpoint;
use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Registration;
use ShapedKit\Oauth\Schema;
use ShapedKit\Rest\OauthController;

/**
 * Runs inside real WordPress through the REST dispatcher.
 */
final class OauthRegisterRouteIntegrationTest extends WP_UnitTestCase {

	const ROUTE = '/shaped-kit/v1' . OauthController::REGISTER_ROUTE;

	/**
	 * Install tables, enable OAuth and open registration, and register the real route.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::install();
		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		update_option( Endpoint::OPTION_ENABLED, '1' );
		update_option( OauthController::OPEN_REGISTRATION_OPTION, '1' );
		OauthController::register();
		do_action( 'rest_api_init' );
	}

	/**
	 * Drop the site-local OAuth tables.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Schema::drop();
		parent::tear_down();
	}

	/**
	 * Dispatch a JSON request.
	 *
	 * @param string $body         Raw body.
	 * @param string $content_type Content type.
	 * @return WP_REST_Response
	 */
	private function post( string $body, string $content_type = 'application/json' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', $content_type );
		$request->set_body( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A valid JSON registration returns 201 and never-cache headers.
	 *
	 * @return void
	 */
	public function test_valid_json_registration_returns_created(): void {
		$response = $this->post( wp_json_encode( $this->metadata() ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertMatchesRegularExpression( '/^skc_[a-f0-9]{64}$/D', $response->get_data()['client_id'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-cache', $response->get_headers()['Pragma'] );
		$this->assertSame( 1, $this->client_count() );
	}

	/**
	 * Anything but a JSON object gets the RFC 7591 error, never core's `rest_invalid_json`, and writes nothing.
	 *
	 * @return void
	 */
	public function test_json_transport_and_shape_are_required(): void {
		$cases = array(
			'form'   => array( 'client_name=App', 'application/x-www-form-urlencoded' ),
			'broken' => array( '{bad', 'application/json' ),
			'string' => array( wp_json_encode( 'string' ), 'application/json' ),
			'list'   => array( '[1]', 'application/json' ),
			'empty'  => array( '', 'application/json' ),
			'text'   => array( wp_json_encode( $this->metadata() ), 'text/plain' ),
		);

		foreach ( $cases as $label => $case ) {
			$response = $this->post( $case[0], $case[1] );
			$this->assertSame( 400, $response->get_status(), $label );
			$this->assertSame( 'invalid_client_metadata', $response->get_data()['error'], $label );
			$this->assertSame( 'The registration request must be a JSON object.', $response->get_data()['error_description'], $label );
			$this->assertNoStore( $response );
		}

		// Only POST is guarded; another method gets core's own answer for a route it does not serve.
		$get = new WP_REST_Request( 'GET', self::ROUTE );
		$get->set_header( 'Content-Type', 'application/json' );
		$get->set_body( '{bad' );
		$this->assertSame( 404, rest_get_server()->dispatch( $get )->get_status() );

		$this->assertSame( 0, $this->client_count() );
	}

	/**
	 * A body of exactly BODY_MAX bytes registers; one byte more is refused, and an oversize body is refused
	 * for its size before its JSON is looked at.
	 *
	 * @return void
	 */
	public function test_body_limit_is_enforced_before_decoding(): void {
		$at_limit = $this->padded( Registration::BODY_MAX );
		$this->assertSame( Registration::BODY_MAX, strlen( $at_limit ) );
		$this->assertSame( 201, $this->post( $at_limit )->get_status() );

		$over     = $this->padded( Registration::BODY_MAX + 1 );
		$response = $this->post( $over );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_client_metadata', $response->get_data()['error'] );
		$this->assertSame( 'The registration request is too large.', $response->get_data()['error_description'] );
		$this->assertNoStore( $response );

		$broken = $this->post( '{' . str_repeat( 'x', Registration::BODY_MAX ) );
		$this->assertSame( 'The registration request is too large.', $broken->get_data()['error_description'] );

		$this->assertSame( 1, $this->client_count() );
	}

	/**
	 * Valid metadata padded with an unknown member (ignored, RFC 7591 §2) to an exact byte length.
	 *
	 * @param int $length Body length in bytes.
	 * @return string
	 */
	private function padded( int $length ): string {
		$base = strlen( wp_json_encode( $this->metadata() + array( 'x_pad' => '' ) ) );

		return wp_json_encode( $this->metadata() + array( 'x_pad' => str_repeat( 'a', $length - $base ) ) );
	}

	/**
	 * Registration errors preserve their RFC code and Retry-After metadata.
	 *
	 * @return void
	 */
	public function test_registration_error_and_retry_after_are_json(): void {
		global $wpdb;

		for ( $i = 0; $i < Registration::UNUSED_MAX; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Controlled flood fixture.
			$wpdb->insert(
				Schema::clients_table(),
				array(
					'client_id_hash' => hash( 'sha256', 'young-' . $i ),
					'client_id'      => 'young-' . $i,
					'client_name'    => 'Young',
					'type'           => Clients::TYPE_DCR,
					'redirect_uris'  => wp_json_encode( array( 'https://app.example/callback' ) ),
					'created_at'     => time() - 1,
				)
			);
		}

		$response = $this->post( wp_json_encode( $this->metadata() ) );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'temporarily_unavailable', $response->get_data()['error'] );
		$this->assertGreaterThanOrEqual( 1, (int) $response->get_headers()['Retry-After'] );
		$this->assertNoStore( $response );
		$this->assertSame( Registration::UNUSED_MAX, $this->client_count() );
	}

	/**
	 * OAuth off makes registration indistinguishable from a missing route.
	 *
	 * @return void
	 */
	public function test_registration_is_not_available_when_oauth_is_off(): void {
		update_option( Endpoint::OPTION_ENABLED, '0' );

		$bodies = array(
			'valid'    => wp_json_encode( $this->metadata() ),
			'broken'   => '{bad',
			'oversize' => '{' . str_repeat( 'x', Registration::BODY_MAX ),
		);

		foreach ( $bodies as $label => $body ) {
			$response = $this->post( $body );
			$this->assertSame( 404, $response->get_status(), $label );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $label );
		}

		// Core matches routes case-insensitively, so the guard must too.
		$request = new WP_REST_Request( 'POST', strtoupper( self::ROUTE ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{bad' );
		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );

		$this->assertSame( 0, $this->client_count() );
	}

	/**
	 * Open registration off (unset, '0' or any other value) answers exactly like a missing route, before
	 * the body is read, and stores nothing (review F5).
	 *
	 * @return void
	 */
	public function test_registration_is_not_available_while_open_registration_is_off(): void {
		$bodies = array(
			'valid'    => wp_json_encode( $this->metadata() ),
			'broken'   => '{bad',
			'oversize' => '{' . str_repeat( 'x', Registration::BODY_MAX ),
		);

		foreach ( array( null, '0', 'yes', '' ) as $value ) {
			if ( null === $value ) {
				delete_option( OauthController::OPEN_REGISTRATION_OPTION );
			} else {
				update_option( OauthController::OPEN_REGISTRATION_OPTION, $value );
			}

			foreach ( $bodies as $label => $body ) {
				$response = $this->post( $body );
				$this->assertSame( 404, $response->get_status(), wp_json_encode( $value ) . ' ' . $label );
				$this->assertSame( 'rest_no_route', $response->get_data()['code'], $label );
			}
		}

		$this->assertSame( 0, $this->client_count() );

		update_option( OauthController::OPEN_REGISTRATION_OPTION, '1' );
		$this->assertSame( 201, $this->post( wp_json_encode( $this->metadata() ) )->get_status() );
	}

	/**
	 * The settings route reports open registration (off by default) and saves it on its own, leaving the
	 * switch and the connection capability alone.
	 *
	 * @return void
	 */
	public function test_settings_report_and_save_open_registration(): void {
		delete_option( OauthController::OPEN_REGISTRATION_OPTION );
		$this->assertFalse( OauthController::get_settings()->get_data()['open_registration'] );

		$request = new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE );
		$request->set_param( 'open_registration', true );
		$this->assertTrue( OauthController::save_settings( $request )->get_data()['open_registration'] );
		$this->assertSame( '1', get_option( OauthController::OPEN_REGISTRATION_OPTION ) );
		$this->assertSame( '1', get_option( Endpoint::OPTION_ENABLED ) );
		$this->assertFalse( get_option( OauthController::CONNECT_CAPABILITY_OPTION ) );

		$this->assertTrue( OauthController::save_settings( $request )->get_data()['open_registration'], 'Saving the same value is not an error.' );

		$request->set_param( 'open_registration', false );
		$this->assertFalse( OauthController::save_settings( $request )->get_data()['open_registration'] );
		$this->assertSame( '0', get_option( OauthController::OPEN_REGISTRATION_OPTION ) );
		$this->assertSame( '1', get_option( Endpoint::OPTION_ENABLED ) );

		$empty = OauthController::save_settings( new WP_REST_Request( 'POST', '/shaped-kit/v1' . OauthController::SETTINGS_ROUTE ) );
		$this->assertSame( 'invalid_settings', $empty->get_error_code() );

		// Returning the old value makes update_option() report no change while the stored value stays off.
		$fail = static function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . OauthController::OPEN_REGISTRATION_OPTION, $fail, 10, 2 );
		$request->set_param( 'open_registration', true );
		$error = OauthController::save_settings( $request );
		remove_filter( 'pre_update_option_' . OauthController::OPEN_REGISTRATION_OPTION, $fail );
		$this->assertSame( 500, $error->get_error_data()['status'], 'A write that did not stick is reported.' );
	}

	/**
	 * The settings route reports the last refused registration only in the shape the registration code
	 * writes it, and never passes on anything else stored there (review F5).
	 *
	 * @return void
	 */
	public function test_settings_report_the_last_refused_registration(): void {
		$read = static function () {
			return OauthController::get_settings()->get_data()['registration_refused'];
		};

		delete_option( Registration::REFUSED_OPTION );
		$this->assertNull( $read() );

		foreach ( array( 'address_limit', 'pool_full' ) as $reason ) {
			update_option(
				Registration::REFUSED_OPTION,
				array(
					'at'     => 1700000000,
					'reason' => $reason,
					'extra'  => '203.0.113.7',
				)
			);
			$this->assertSame(
				array(
					'at'     => 1700000000,
					'reason' => $reason,
				),
				$read(),
				$reason
			);
		}

		$bad = array(
			'junk',
			array( 'reason' => 'pool_full' ),
			array(
				'at'     => '1700000000',
				'reason' => 'pool_full',
			),
			array(
				'at'     => 0,
				'reason' => 'pool_full',
			),
			array(
				'at'     => 1700000000,
				'reason' => 'other',
			),
			array(
				'at'     => 1700000000,
				'reason' => array( 'pool_full' ),
			),
			array(
				'at'     => 1700000000,
				'reason' => true,
			),
			array(
				'at'     => 1700000000,
				'reason' => 0,
			),
		);
		foreach ( $bad as $value ) {
			update_option( Registration::REFUSED_OPTION, $value );
			$this->assertNull( $read(), wp_json_encode( $value ) );
		}
	}

	/**
	 * End to end: a registration refused through the route shows up in the settings.
	 *
	 * @return void
	 */
	public function test_a_refusal_through_the_route_reaches_the_settings(): void {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		update_option(
			Registration::RATE_OPTION,
			array(
				substr( hash_hmac( 'sha256', $address, wp_salt( 'nonce' ) ), 0, 40 ) => array(
					'count' => Registration::RATE_MAX,
					'start' => time(),
				),
			),
			false
		);

		$this->assertSame( 429, $this->post( wp_json_encode( $this->metadata() ) )->get_status() );
		$refused = OauthController::get_settings()->get_data()['registration_refused'];
		$this->assertSame( 'address_limit', $refused['reason'] );
		$this->assertEqualsWithDelta( time(), $refused['at'], 2 );
	}

	/**
	 * Valid metadata fixture.
	 *
	 * @return array
	 */
	private function metadata(): array {
		return array(
			'client_name'                => 'Example App',
			'redirect_uris'              => array( 'https://app.example/callback' ),
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code' ),
			'response_types'             => array( 'code' ),
		);
	}

	/**
	 * Assert registration responses cannot be cached.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return void
	 */
	private function assertNoStore( WP_REST_Response $response ): void {
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-cache', $response->get_headers()['Pragma'] );
	}

	/**
	 * Count rows in the current site's client table.
	 *
	 * @return int
	 */
	private function client_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test count against a constant table helper.
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients_table() );
	}
}
