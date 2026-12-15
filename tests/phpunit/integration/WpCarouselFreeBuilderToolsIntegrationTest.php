<?php
/**
 * Builder tools integration tests for WP Carousel Free (Phase 8.2).
 *
 * The test body lives in WpCarouselBuilderToolsTestCase so both editions
 * run the same checks (PRD §20 rule 6). This class supplies Free's data only.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Tests\Integration;

require_once __DIR__ . '/WpCarouselBuilderToolsTestCase.php';

/**
 * Class WpCarouselFreeBuilderToolsIntegrationTest
 */
class WpCarouselFreeBuilderToolsIntegrationTest extends WpCarouselBuilderToolsTestCase {

	/**
	 * Free edition data.
	 *
	 * @return array{plugin: string, namespace: string, path_constant: string, unavailable_block: string, pro_patterns: bool}
	 */
	protected static function edition() {
		return array(
			'plugin'            => 'wp-carousel-free',
			'namespace'         => 'ShapedPlugin\\WPCarouselFree',
			'path_constant'     => 'WPCAROUSELF_PATH',
			'unavailable_block' => 'slider',
			'pro_patterns'      => false,
		);
	}

	/**
	 * Blocks Free added in 5.0 that Build with AI can also build.
	 */
	const NEW_BLOCKS = array(
		'carousel-3d' => 'Carousel3DSchema',
		'grid'        => 'GridSchema',
	);

	/**
	 * Register the new blocks with their real schema, as AbstractBlock does for an active block.
	 */
	private function register_new_blocks() {
		foreach ( self::NEW_BLOCKS as $slug => $schema ) {
			$class = static::edition_class( 'Blocks\\Schema\\' . $schema );
			$this->unregister_new_block( $slug );
			register_block_type( 'wp-carousel-pro/' . $slug, array( 'attributes' => ( new $class() )->get_attributes() ) );
		}
	}

	/**
	 * Unregister one new block if present.
	 *
	 * @param string $slug Bare block slug.
	 */
	private function unregister_new_block( $slug ) {
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'wp-carousel-pro/' . $slug ) ) {
			unregister_block_type( 'wp-carousel-pro/' . $slug );
		}
	}

	/**
	 * Remove the new blocks too.
	 */
	public function tearDown(): void {
		foreach ( array_keys( self::NEW_BLOCKS ) as $slug ) {
			$this->unregister_new_block( $slug );
		}
		parent::tearDown();
	}

	/**
	 * Reason a key was dropped, or null.
	 *
	 * @param array  $result Tool result.
	 * @param string $key    Dotted key.
	 * @return string|null
	 */
	private function dropped_reason( $result, $key ) {
		foreach ( (array) $result['dropped'] as $entry ) {
			if ( $key === $entry['key'] ) {
				return $entry['reason'];
			}
		}
		return null;
	}

	/**
	 * The 3D carousel and the grid are offered, each with its own system prompt and layout defaults.
	 */
	public function test_new_blocks_are_offered_with_their_own_catalog() {
		$this->register_new_blocks();

		$enum = $this->tools()::block_schema()['enum'];
		foreach ( array_keys( self::NEW_BLOCKS ) as $slug ) {
			$this->assertContains( $slug, $enum );

			$catalog = $this->tools()::get_block_catalog( array( 'block' => $slug ) );
			$this->assertFalse( is_wp_error( $catalog ), $slug );
			$this->assertSame( 'wp-carousel-pro/' . $slug, $catalog['block_name'] );
			$this->assertStringContainsString( '"wp-carousel-pro/' . $slug . '"', $catalog['instructions'] );
			$this->assertSame( 'image', $catalog['layout_defaults']->sourceType );
		}

		$grid = $this->tools()::get_block_catalog( array( 'block' => 'grid' ) );
		$this->assertStringContainsString( 'uniform-column grid', $grid['instructions'] );
		$three_d = $this->tools()::get_block_catalog( array( 'block' => 'carousel-3d' ) );
		$this->assertStringContainsString( 'sideItems', $three_d['instructions'] );
	}

	/**
	 * A fresh grid is an image grid; a single gap is not a grid setting and is dropped.
	 */
	public function test_a_fresh_grid_gets_its_layout_and_refuses_a_single_gap() {
		$this->register_new_blocks();

		$result = $this->tools()::validate_block_attributes(
			array(
				'block'      => 'grid',
				'attributes' => array(
					'layoutOptions' => array(
						'gap'           => 30,
						'gapHorizontal' => 24,
					),
				),
			)
		);

		$this->assertTrue( $result['is_fresh'] );
		$clean = (array) $result['attributes'];
		$this->assertSame( 'image', $clean['sourceType'] );
		$this->assertSame( 24, $clean['layoutOptions']['gapHorizontal'] );
		$this->assertArrayNotHasKey( 'gap', $clean['layoutOptions'] );
		$this->assertSame( 'unknown_key', $this->dropped_reason( $result, 'layoutOptions.gap' ) );
	}

	/**
	 * Side items on the 3D carousel take only the listed values.
	 */
	public function test_carousel_3d_side_items_take_only_allowed_values() {
		$this->register_new_blocks();

		$good = $this->tools()::validate_block_attributes(
			array(
				'block'      => 'carousel-3d',
				'attributes' => array( 'layoutOptions' => array( 'sideItems' => 'all' ) ),
			)
		);
		$this->assertSame( 'all', ( (array) $good['attributes'] )['layoutOptions']['sideItems'] );
		$this->assertNull( $this->dropped_reason( $good, 'layoutOptions.sideItems' ) );

		$bad = $this->tools()::validate_block_attributes(
			array(
				'block'      => 'carousel-3d',
				'attributes' => array( 'layoutOptions' => array( 'sideItems' => 9 ) ),
			)
		);
		$this->assertSame( 'invalid_value', $this->dropped_reason( $bad, 'layoutOptions.sideItems' ) );
		$this->assertArrayNotHasKey( 'sideItems', (array) ( ( (array) $bad['attributes'] )['layoutOptions'] ?? array() ) );
	}

	/**
	 * A new block the site owner switched off is refused, not built.
	 */
	public function test_new_block_switched_off_is_refused() {
		$this->register_new_blocks();
		$this->unregister_new_block( 'carousel-3d' );

		$result = $this->tools()::get_block_catalog( array( 'block' => 'carousel-3d' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'block_unavailable', $result->get_error_code() );
		$this->assertContains( 'grid', $result->get_error_data()['available'] );
		$this->assertNotContains( 'carousel-3d', $result->get_error_data()['available'] );
	}

	/**
	 * The insert-block tool saves a 3D carousel into a new draft page.
	 */
	public function test_insert_block_saves_a_3d_carousel_into_a_new_draft() {
		$this->register_new_blocks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->tools()::insert_block(
			array(
				'block'      => 'carousel-3d',
				'attributes' => array( 'sliderOptions' => array( 'autoplay' => true ) ),
				'target'     => array( 'new_draft' => '3D Showcase' ),
			)
		);

		$this->assertSame( 'saved', $result['status'] );
		$this->assertSame( 'draft', get_post_status( $result['post_id'] ) );
		$blocks = array_values(
			array_filter(
				parse_blocks( get_post( $result['post_id'] )->post_content ),
				static function ( $block ) {
					return ! empty( $block['blockName'] );
				}
			)
		);
		$this->assertSame( 'wp-carousel-pro/carousel-3d', $blocks[0]['blockName'] );
		$this->assertSame( $result['unique_id'], $blocks[0]['attrs']['uniqueId'] );
		// Values equal to the schema default are left out of the markup (BlockInserter), so the image source shows
		// as the demo items a fresh image block receives.
		$this->assertTrue( $blocks[0]['attrs']['patternDemo'] );
		$this->assertNotEmpty( $blocks[0]['attrs']['items'] );
	}
}
