<?php
/**
 * The `shaped_kit/oauth_status` filter: a product's settings screen reads OAuth status through it, never through
 * Kit code (D6). Known slug: switch state, canonical URL, link to the Kit's OAuth tab. Anything else: the value
 * passes through unchanged, so a product without the Kit (or with an older one) gets null and hides its card.
 *
 * @package ShapedKit
 */

use ShapedKit\Oauth\Endpoint;

/**
 * Runs inside real WordPress, with the Kit's hooks registered by the plugin file.
 */
final class OauthStatusFilterIntegrationTest extends WP_UnitTestCase {

	/**
	 * A registered product, a site address, OAuth off.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'home', 'https://site.example' );
		update_option( 'siteurl', 'https://site.example' );
		delete_option( Endpoint::OPTION_ENABLED );
		add_filter( 'shaped_kit/products', array( $this, 'products' ) );
	}

	/**
	 * Remove the fixture product.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'shaped_kit/products', array( $this, 'products' ) );
		delete_option( Endpoint::OPTION_ENABLED );
		parent::tear_down();
	}

	/**
	 * Fixture product, switched off: the card shows OAuth status whatever the product's own MCP switch says.
	 *
	 * @param array $products Products.
	 * @return array
	 */
	public function products( $products ): array {
		$products[] = array(
			'slug'        => 'demo',
			'name'        => 'Demo',
			'mcp_enabled' => false,
		);

		return $products;
	}

	/**
	 * A known product gets the switch state, its canonical URL and the link to the Kit's OAuth tab.
	 *
	 * @return void
	 */
	public function test_a_known_product_gets_status_url_and_settings_link(): void {
		$expected = array(
			'enabled'       => false,
			'canonical_url' => 'https://site.example/wp-json/demo/mcp',
			'settings_url'  => admin_url( 'admin.php?page=shaped-kit&tab=oauth' ),
		);
		$this->assertSame( $expected, apply_filters( 'shaped_kit/oauth_status', null, 'demo' ) );

		update_option( Endpoint::OPTION_ENABLED, '1' );
		$this->assertTrue( apply_filters( 'shaped_kit/oauth_status', null, 'demo' )['enabled'] );
	}

	/**
	 * An unknown, empty or non-string slug passes the value through, so the product hides its card.
	 *
	 * @return void
	 */
	public function test_anything_else_passes_the_value_through(): void {
		$this->assertNull( apply_filters( 'shaped_kit/oauth_status', null, 'other' ) );
		$this->assertNull( apply_filters( 'shaped_kit/oauth_status', null, '' ) );
		$this->assertNull( apply_filters( 'shaped_kit/oauth_status', null, array( 'demo' ) ) );
		$this->assertNull( apply_filters( 'shaped_kit/oauth_status', null ) );
		$this->assertSame( 'kept', apply_filters( 'shaped_kit/oauth_status', 'kept', 'other' ) );
	}
}
