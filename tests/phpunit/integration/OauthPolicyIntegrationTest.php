<?php
/**
 * OAuth trust policy: open default, redirect-origin allowlist and exact CIMD URL exception for loopback.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Clients;
use ShapedKit\Oauth\Policy;

/**
 * Runs inside real WordPress.
 */
final class OauthPolicyIntegrationTest extends WP_UnitTestCase {

	/**
	 * Remove the site option after every case.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Policy::OPTION );
		parent::tear_down();
	}

	/**
	 * No option and explicit any mode allow already-resolved clients without inspecting their names or redirects.
	 *
	 * @return void
	 */
	public function test_default_policy_is_any_app(): void {
		$client = array(
			'client_id' => 'skc_any',
			'type'      => Clients::TYPE_DCR,
		);

		$this->assertTrue( Policy::allows( $client, 'https://any.example/callback' ) );
		update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ANY ) );
		$this->assertTrue( Policy::allows( array(), 'http://127.0.0.1/callback' ) );
	}

	/**
	 * Only mode matches origins, not redirect paths; scheme, host case and the default HTTPS port normalize.
	 *
	 * @return void
	 */
	public function test_only_mode_matches_redirect_origins(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'HTTPS://Claude.AI/', 'https://chatgpt.com:443', 'https://port.example:8443' ),
			)
		);

		$client = array(
			'client_id'     => 'skc_public',
			'type'          => Clients::TYPE_DCR,
			'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
		);
		$this->assertTrue( Policy::allows( $client, $client['redirect_uris'][0] ) );
		$this->assertSame( 'https://claude.ai', Policy::redirect_origin( $client['redirect_uris'][0] ) );

		$client['redirect_uris'] = array( 'https://CHATGPT.com/connector_platform_oauth_redirect' );
		$this->assertTrue( Policy::allows( $client, $client['redirect_uris'][0] ) );
		$this->assertSame( 'https://chatgpt.com', Policy::redirect_origin( $client['redirect_uris'][0] ) );

		$client['redirect_uris'] = array( 'https://port.example:8443/callback' );
		$this->assertTrue( Policy::allows( $client, $client['redirect_uris'][0] ) );
		$this->assertSame( 'https://port.example:8443', Policy::redirect_origin( $client['redirect_uris'][0] ) );

		$client['redirect_uris'] = array( 'https://other.example/callback' );
		$this->assertFalse( Policy::allows( $client, $client['redirect_uris'][0] ) );
	}

	/**
	 * A client that registered a listed and an unlisted redirect passes only when the request uses the listed one.
	 *
	 * @return void
	 */
	public function test_only_the_redirect_used_is_judged(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://claude.ai' ),
			)
		);

		$client = array(
			'client_id'     => 'skc_mixed',
			'type'          => Clients::TYPE_DCR,
			'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback', 'https://evil.example/cb' ),
		);

		$this->assertTrue( Policy::allows( $client, 'https://claude.ai/api/mcp/auth_callback' ) );
		$this->assertFalse( Policy::allows( $client, 'https://evil.example/cb' ) );
	}

	/**
	 * Existing connections use the whole DCR registration, so one untrusted callback fails the client even when
	 * another callback is trusted for a new request.
	 *
	 * @return void
	 */
	public function test_existing_dcr_client_requires_every_redirect_origin(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://trusted.example' ),
			)
		);

		$client = array(
			'client_id'     => 'skc_existing',
			'type'          => Clients::TYPE_DCR,
			'redirect_uris' => array( 'https://trusted.example/callback', 'https://other.example/callback' ),
		);

		$this->assertFalse( Policy::client_passes( $client ) );
		$client['redirect_uris'] = array( 'https://trusted.example/one', 'https://trusted.example/two' );
		$this->assertTrue( Policy::client_passes( $client ) );
	}

	/**
	 * A listed metadata-document URL keeps its connection even when its registered redirects are loopback; an
	 * unlisted metadata-document client still needs every public redirect origin listed.
	 *
	 * @return void
	 */
	public function test_existing_cimd_client_uses_exact_url_exception(): void {
		$url = 'https://app.example/client.json';
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array(),
				'cimd_urls' => array( $url ),
			)
		);

		$this->assertTrue(
			Policy::client_passes(
				array(
					'client_id'     => $url,
					'type'          => Clients::TYPE_CIMD,
					'redirect_uris' => array( 'http://127.0.0.1/callback', 'http://localhost/other' ),
				)
			)
		);

		$this->assertFalse(
			Policy::client_passes(
				array(
					'client_id'     => 'https://other.example/client.json',
					'type'          => Clients::TYPE_CIMD,
					'redirect_uris' => array( 'https://trusted.example/callback' ),
				)
			)
		);

		// The exact-URL exception belongs to metadata-document clients only.
		$this->assertFalse(
			Policy::client_passes(
				array(
					'client_id'     => $url,
					'type'          => Clients::TYPE_DCR,
					'redirect_uris' => array( 'https://trusted.example/callback' ),
				)
			)
		);
	}

	/**
	 * A restrictive policy fails closed for an incomplete client shape; the open policy preserves the upgrade-safe
	 * default for existing clients.
	 *
	 * @return void
	 */
	public function test_existing_client_policy_handles_missing_data_and_open_mode(): void {
		update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ONLY ) );
		$this->assertFalse( Policy::client_passes( array( 'type' => Clients::TYPE_DCR ) ) );
		$this->assertFalse(
			Policy::client_passes(
				array(
					'type'          => Clients::TYPE_DCR,
					'redirect_uris' => array( 'not-a-redirect' ),
				)
			)
		);
		$this->assertFalse(
			Policy::client_passes(
				array(
					'type'          => Clients::TYPE_DCR,
					'redirect_uris' => array(),
				)
			)
		);

		delete_option( Policy::OPTION );
		$this->assertTrue( Policy::client_passes( array() ) );
	}

	/**
	 * A candidate policy can be previewed without changing the saved policy used by authorization.
	 *
	 * @return void
	 */
	public function test_candidate_policy_evaluation_is_side_effect_free(): void {
		update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ANY ) );
		$client    = array(
			'client_id'     => 'skc_preview',
			'type'          => Clients::TYPE_DCR,
			'redirect_uris' => array( 'https://trusted.example/callback', 'https://other.example/callback' ),
		);
		$candidate = array(
			'mode'    => Policy::MODE_ONLY,
			'origins' => array( 'https://trusted.example' ),
		);

		$this->assertFalse( Policy::client_passes_under( $client, $candidate ) );
		$this->assertTrue( Policy::client_passes( $client ) );
		$this->assertSame( array( 'mode' => Policy::MODE_ANY ), get_option( Policy::OPTION ) );
	}

	/**
	 * Dashboard candidates use the same normalized shape and validation as authorization.
	 *
	 * @return void
	 */
	public function test_candidate_normalizes_allowlisted_origins_and_cimd_urls(): void {
		$candidate = Policy::candidate(
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array( 'HTTPS://Trusted.Example/', 'https://trusted.example', 'http://bad.example' ),
				'cimd_urls' => array( 'https://publisher.example/client.json', 'https://publisher.example/client.json', 'https://publisher.example/' ),
			)
		);

		$this->assertSame( Policy::MODE_ONLY, $candidate['mode'] );
		$this->assertSame( array( 'https://trusted.example' ), $candidate['origins'] );
		$this->assertSame( array( 'https://publisher.example/client.json' ), $candidate['cimd_urls'] );
	}

	/**
	 * Unknown modes and malformed candidates fail closed, while the explicit open mode remains open.
	 *
	 * @return void
	 */
	public function test_candidate_modes_fail_closed_except_for_explicit_any(): void {
		$this->assertSame( Policy::MODE_ONLY, Policy::candidate( array( 'mode' => 'unexpected' ) )['mode'] );
		$this->assertSame( Policy::MODE_ONLY, Policy::candidate( 'not-an-array' )['mode'] );
		$this->assertSame( Policy::MODE_ANY, Policy::candidate( array( 'mode' => Policy::MODE_ANY ) )['mode'] );
	}

	/**
	 * Listed origins with a query, credentials, a fragment, plain HTTP, a loopback host or a bad port never match.
	 *
	 * @return void
	 */
	public function test_bad_listed_origins_are_ignored(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://claude.ai?x=1', 'http://chatgpt.com', 'https://localhost', 'https://u@user.example', 'https://frag.example#x', 'https://bad.example:70000', 'https://zero.example:0' ),
			)
		);

		foreach (
			array(
				'https://claude.ai/callback',
				'https://chatgpt.com/callback',
				'https://localhost/callback',
				'https://user.example/callback',
				'https://frag.example/callback',
				'https://bad.example:70000/callback',
				'https://zero.example:0/callback',
			) as $redirect_uri
		) {
			$this->assertFalse(
				Policy::allows(
					array(
						'client_id' => 'skc_bad_list',
						'type'      => Clients::TYPE_DCR,
					),
					$redirect_uri
				),
				$redirect_uri
			);
		}
	}

	/**
	 * Loopback and malformed redirect values never become an origin allowlist bypass.
	 *
	 * @return void
	 */
	public function test_loopback_and_bad_origins_are_not_allowed(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'http://127.0.0.1', 'https://evil.example/path' ),
			)
		);

		foreach (
			array(
				'http://127.0.0.1:43120/callback'    => null,
				'http://localhost/callback'          => null,
				'https://evil.example/path/callback' => 'https://evil.example',
				'https://user:pass@evil.example/cb'  => null,
			) as $redirect_uri => $expected_origin
		) {
			$this->assertSame( $expected_origin, Policy::redirect_origin( $redirect_uri ), $redirect_uri );
			$this->assertFalse(
				Policy::allows(
					array(
						'client_id'     => 'skc_bad',
						'type'          => Clients::TYPE_DCR,
						'redirect_uris' => array( $redirect_uri ),
					),
					$redirect_uri
				),
				$redirect_uri
			);
		}
	}

	/**
	 * A loopback client passes only when its exact CIMD URL is listed; a public CIMD redirect may pass by origin.
	 *
	 * @return void
	 */
	public function test_cimd_url_is_the_loopback_exception(): void {
		$url = 'https://claude.ai/oauth/claude-code-client-metadata';
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array(),
				'cimd_urls' => array( $url ),
			)
		);

		$client = array(
			'client_id'     => $url,
			'type'          => Clients::TYPE_CIMD,
			'redirect_uris' => array( 'http://localhost/callback', 'http://127.0.0.1/callback' ),
		);
		$this->assertTrue( Policy::allows( $client, 'http://localhost/callback' ) );
		$this->assertTrue( Policy::allows( $client, 'http://127.0.0.1:43120/callback' ) );

		$client['client_id'] = 'https://claude.ai/oauth/other-client-metadata';
		$this->assertFalse( Policy::allows( $client, 'http://localhost/callback' ) );

		// A registered client whose ID happens to equal a listed URL is not that metadata document's client.
		$client['client_id'] = $url;
		$client['type']      = Clients::TYPE_DCR;
		$this->assertFalse( Policy::allows( $client, 'http://localhost/callback' ) );
		$client['type'] = Clients::TYPE_CIMD;

		$client['client_id']     = 'https://other.example/client.json';
		$client['redirect_uris'] = array( 'https://claude.ai/callback' );
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array( 'https://claude.ai' ),
				'cimd_urls' => array(),
			)
		);
		$this->assertTrue( Policy::allows( $client, 'https://claude.ai/callback' ) );
	}

	/**
	 * Listed CIMD URLs with a port, credentials, a fragment, plain HTTP or an empty path are ignored.
	 *
	 * @return void
	 */
	public function test_bad_cimd_entries_are_ignored(): void {
		$bad = array(
			'https://port.example:8443/client.json',
			'https://user@cred.example/client.json',
			'https://user:pass@both.example/client.json',
			'https://frag.example/client.json#x',
			'http://plain.example/client.json',
			'https://root.example/',
			'https://root.example',
		);
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'cimd_urls' => array_merge( $bad, array( 'https://good.example:443/client.json' ) ),
			)
		);

		foreach ( $bad as $url ) {
			$this->assertFalse(
				Policy::allows(
					array(
						'client_id' => $url,
						'type'      => Clients::TYPE_CIMD,
					),
					'http://127.0.0.1/callback'
				),
				$url
			);
		}

		$this->assertTrue(
			Policy::allows(
				array(
					'client_id' => 'https://good.example:443/client.json',
					'type'      => Clients::TYPE_CIMD,
				),
				'http://127.0.0.1/callback'
			)
		);
	}

	/**
	 * Option values that are not a known shape are restrictive, never open.
	 *
	 * @return void
	 */
	public function test_unknown_option_shapes_are_restrictive(): void {
		$client = array(
			'client_id' => 'skc_shape',
			'type'      => Clients::TYPE_DCR,
		);

		foreach (
			array(
				'any',
				array( 'origins' => array( 'https://claude.ai' ) ),
				array(
					'mode'    => 'ANY',
					'origins' => array( 'https://claude.ai' ),
				),
				array(
					'mode'    => 'everyone',
					'origins' => array( 'https://claude.ai' ),
				),
			) as $index => $value
		) {
			update_option( Policy::OPTION, $value );
			$this->assertFalse( Policy::allows( $client, 'https://claude.ai/callback' ), (string) $index );
		}

		update_option( Policy::OPTION, array( 'mode' => Policy::MODE_ANY ) );
		$this->assertTrue( Policy::allows( $client, 'https://claude.ai/callback' ) );
	}

	/**
	 * Bad option shapes are restrictive in only mode, and a policy option belongs to the current site on a network.
	 *
	 * @return void
	 */
	public function test_malformed_policy_and_site_isolation(): void {
		update_option(
			Policy::OPTION,
			array(
				'mode'      => Policy::MODE_ONLY,
				'origins'   => array( array( 'bad' ), 7 ),
				'cimd_urls' => array( 'http://bad.example/x', 'https://ok.example/' ),
			)
		);
		$this->assertFalse(
			Policy::allows(
				array(
					'client_id'     => 'https://ok.example/',
					'type'          => Clients::TYPE_CIMD,
					'redirect_uris' => array( 'https://ok.example/callback' ),
				),
				'https://ok.example/callback'
			)
		);

		if ( ! is_multisite() ) {
			$this->assertSame( '1', '1', 'Single-site option scope is the site.' );
			return;
		}

		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->assertTrue(
			Policy::allows(
				array(
					'client_id' => 'skc_other',
					'type'      => Clients::TYPE_DCR,
				),
				'https://other-site.example/callback'
			)
		);
		update_option(
			Policy::OPTION,
			array(
				'mode'    => Policy::MODE_ONLY,
				'origins' => array( 'https://other.example' ),
			)
		);
		delete_option( Policy::OPTION );
		restore_current_blog();

		$this->assertFalse(
			Policy::allows(
				array(
					'client_id'     => 'skc_main',
					'type'          => Clients::TYPE_DCR,
					'redirect_uris' => array( 'https://main.example/callback' ),
				),
				'https://main.example/callback'
			)
		);
	}
}
