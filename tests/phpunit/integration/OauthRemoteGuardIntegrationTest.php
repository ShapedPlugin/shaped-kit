<?php
/**
 * SSRF policy for CIMD fetching: URL shape, public IPv4 resolution and pinned cURL options.
 * No test makes an outbound request.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\RemoteGuard;

/**
 * Runs inside real WordPress.
 */
final class OauthRemoteGuardIntegrationTest extends WP_UnitTestCase {

	const PUBLIC_IP = '93.184.215.14';

	/**
	 * Use distinct home and site hosts for own-host coverage.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://admin.example' );
	}

	/**
	 * URL cases refused before DNS.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public function refused_urls(): array {
		return array(
			'plain HTTP'       => array( 'http://example.com/client.json', 'https_required' ),
			'credentials'      => array( 'https://user:pass@example.com/client.json', 'credentials_in_url' ),
			'other port'       => array( 'https://example.com:8443/client.json', 'port_not_allowed' ),
			'IPv6 literal'     => array( 'https://[::1]/client.json', 'invalid_url' ),
			'non-ASCII host'   => array( 'https://exämple.com/client.json', 'invalid_url' ),
			'own home host'    => array( 'https://site.example/client.json', 'own_site' ),
			'own siteurl host' => array( 'https://admin.example/client.json', 'own_site' ),
			'trailing dot'     => array( 'https://example.com./client.json', 'invalid_url' ),
			'whitespace'       => array( "https://example.com/client\n.json", 'invalid_url' ),
			'one byte long'    => array( 'https://example.com/' . str_repeat( 'a', RemoteGuard::MAX_URL_LENGTH - 19 ), 'invalid_url' ),
			'array'            => array( array( 'https://example.com/client.json' ), 'invalid_url' ),
		);
	}

	/**
	 * URL form is checked without a DNS lookup.
	 *
	 * @dataProvider refused_urls
	 *
	 * @param mixed  $url  Candidate URL.
	 * @param string $code Expected error.
	 * @return void
	 */
	public function test_url_form_is_refused_before_resolution( $url, string $code ): void {
		$result = RemoteGuard::check_url( $url, RemoteGuard::own_hosts() );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Standard HTTPS and query strings pass, while the host is normalized for pinning.
	 *
	 * @return void
	 */
	public function test_standard_https_url_passes(): void {
		$this->assertSame(
			array(
				'url'  => 'https://Example.com/client.json?x=1',
				'host' => 'example.com',
			),
			RemoteGuard::check_url( 'https://Example.com/client.json?x=1', array( 'other.example' ) )
		);
		$this->assertSame( 'example.com', RemoteGuard::check_url( 'https://example.com:443/client.json', array() )['host'] );

		$longest = 'https://example.com/' . str_repeat( 'a', RemoteGuard::MAX_URL_LENGTH - 20 );
		$this->assertSame( RemoteGuard::MAX_URL_LENGTH, strlen( $longest ) );
		$this->assertIsArray( RemoteGuard::check_url( $longest, array() ) );
	}

	/**
	 * An own host given in another case or with a trailing dot is still the site (CIMD §10.1: never fetch the
	 * server's own issuer).
	 *
	 * @return void
	 */
	public function test_own_host_matches_in_any_case_and_with_a_trailing_dot(): void {
		foreach ( array( 'Site.Example', 'site.example.' ) as $own ) {
			$result = RemoteGuard::check_url( 'https://site.example/client.json', array( $own ) );
			$this->assertWPError( $result, $own );
			$this->assertSame( 'own_site', $result->get_error_code(), $own );
		}
	}

	/**
	 * Public IPv4 boundaries and reserved ranges are handled without filters.
	 *
	 * @return array<string,array{0:mixed,1:bool}>
	 */
	public function ipv4_addresses(): array {
		return array(
			'public'           => array( self::PUBLIC_IP, true ),
			'loopback'         => array( '127.0.0.1', false ),
			'this network'     => array( '0.0.0.0', false ),
			'private 10'       => array( '10.1.2.3', false ),
			'below 172.16/12'  => array( '172.15.255.255', true ),
			'private 172 low'  => array( '172.16.0.1', false ),
			'private 172 top'  => array( '172.31.255.255', false ),
			'above 172.16/12'  => array( '172.32.0.1', true ),
			'private 192'      => array( '192.168.1.1', false ),
			'IETF 192.0.0/24'  => array( '192.0.0.8', false ),
			'TEST-NET-1'       => array( '192.0.2.1', false ),
			'6to4 relay'       => array( '192.88.99.1', false ),
			'TEST-NET-2'       => array( '198.51.100.1', false ),
			'TEST-NET-3'       => array( '203.0.113.5', false ),
			'cloud metadata'   => array( '169.254.169.254', false ),
			'carrier NAT low'  => array( '100.64.0.1', false ),
			'carrier NAT top'  => array( '100.127.255.255', false ),
			'above 100.64/10'  => array( '100.128.0.0', true ),
			'benchmarking low' => array( '198.18.0.1', false ),
			'benchmarking top' => array( '198.19.255.255', false ),
			'above 198.18/15'  => array( '198.20.0.0', true ),
			'multicast low'    => array( '224.0.0.1', false ),
			'multicast top'    => array( '239.255.255.255', false ),
			'reserved'         => array( '240.0.0.1', false ),
			'broadcast'        => array( '255.255.255.255', false ),
			'below 224/4'      => array( '223.255.255.255', true ),
			'IPv6 loopback'    => array( '::1', false ),
			'IPv6 public'      => array( '2606:4700::1111', false ),
			'not an address'   => array( 'example.com', false ),
			'not text'         => array( 2130706433, false ),
		);
	}

	/**
	 * Every address in the public-address policy is tested.
	 *
	 * @dataProvider ipv4_addresses
	 *
	 * @param mixed $ip       Candidate address.
	 * @param bool  $expected Expected result.
	 * @return void
	 */
	public function test_only_public_ipv4_addresses_pass( $ip, bool $expected ): void {
		// Core's own check obeys this filter (http.php:635); the guard must not.
		add_filter( 'http_request_host_is_external', '__return_true' );

		$this->assertSame( $expected, RemoteGuard::is_public_ipv4( $ip ) );
	}

	/**
	 * Every DNS record must be public, and only the first safe record is pinned.
	 *
	 * @return void
	 */
	public function test_resolution_rejects_mixed_records_and_pins_public_records(): void {
		$mixed = RemoteGuard::resolve(
			'mixed.example',
			static function () {
				return array( self::PUBLIC_IP, '10.0.0.5' );
			}
		);
		$this->assertSame( 'unsafe_address', $mixed->get_error_code() );

		$this->assertSame( 'dns_failed', RemoteGuard::resolve( 'none.example', '__return_false' )->get_error_code() );
		$this->assertSame( 'unsafe_address', RemoteGuard::resolve( '127.0.0.1' )->get_error_code() );
		$this->assertSame(
			self::PUBLIC_IP,
			RemoteGuard::resolve(
				'cdn.example',
				static function () {
					return array( self::PUBLIC_IP, '93.184.215.15' );
				}
			)
		);
	}

	/**
	 * CURL options pin the host, disable proxy bypasses, enforce TLS and preserve the byte cap.
	 *
	 * @return void
	 */
	public function test_curl_options_pin_one_public_https_hop(): void {
		$this->assertTrue( RemoteGuard::can_pin() );
		$options = RemoteGuard::curl_options( 'cdn.example', self::PUBLIC_IP, RemoteGuard::MAX_BYTES, 7500 );

		$this->assertSame( array( 'cdn.example:443:' . self::PUBLIC_IP ), $options[ CURLOPT_RESOLVE ] );
		$this->assertSame( CURL_IPRESOLVE_V4, $options[ CURLOPT_IPRESOLVE ] );
		$this->assertFalse( $options[ CURLOPT_HTTP_CONTENT_DECODING ] );
		$this->assertSame( RemoteGuard::MAX_BYTES, $options[ CURLOPT_MAXFILESIZE ] );
		$this->assertSame( '', $options[ CURLOPT_PROXY ] );
		$this->assertSame( '*', $options[ CURLOPT_NOPROXY ] );
		$this->assertTrue( $options[ CURLOPT_SSL_VERIFYPEER ] );
		$this->assertSame( 2, $options[ CURLOPT_SSL_VERIFYHOST ] );
		$this->assertSame( 7500, $options[ CURLOPT_TIMEOUT_MS ] );
		$this->assertSame( 1, RemoteGuard::curl_options( 'cdn.example', self::PUBLIC_IP, 1, 0 )[ CURLOPT_TIMEOUT_MS ] );
	}
}
