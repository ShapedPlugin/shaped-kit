<?php
/**
 * Bundled fallback catalog data for Shaped Kit Store Track (Phases S0–S1).
 *
 * Provides safe fallback when remote catalog is unreachable or signature verification fails.
 * Pinning public key and bundled products guarantees that fresh installs and updates can function
 * without external network access or when offline.
 *
 * Source citations:
 * - sodium_crypto_sign_verify_detached(): PHP core ext-sodium
 * - wp_parse_url(): wp-includes/http.php:549
 * - is_ssl(): wp-includes/load.php:1438
 *
 * @package ShapedKit
 */

namespace ShapedKit\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Class CatalogData
 */
class CatalogData {

	/**
	 * Base address of the release feed: the signed catalog, its signature, release zips and betas.
	 *
	 * The host must also be in `PackageVerifier::ALLOWED_HOSTS`. Moving the feed to another host: copy the live
	 * `catalog.json` there first, so its `serial` keeps counting up. Every site remembers the highest serial it has
	 * accepted (`CatalogClient::OPTION_LAST_SERIAL`) and refuses any catalog below it, so a new feed that starts
	 * from a lower serial is refused by every site that read the old one (PRD §19 E244).
	 *
	 * @var string
	 */
	const API_BASE = 'https://mahbubs.thdevs.com/api/shaped-kit/v1';

	/**
	 * Pinned production public key for catalog Ed25519 signature verification (base64).
	 *
	 * @var string
	 */
	const PUBLIC_KEY_BASE64 = 'xCN2GB/H3s8twnMZFAL8hNQG14S2iiSNg9kABXoW+xI=';

	/**
	 * Secondary transition public key for seamless key rotation (PRD §14).
	 *
	 * @var string
	 */
	const NEXT_PUBLIC_KEY_BASE64 = '';

	/**
	 * Monotonic catalog schema version.
	 *
	 * @var int
	 */
	const BUNDLED_SERIAL = 100;

	/**
	 * Returns the bundled fallback catalog definition.
	 *
	 * @return array{
	 *     serial: int,
	 *     expires_at: string,
	 *     products: array<int, array<string, mixed>>
	 * }
	 */
	public static function get_bundled_catalog() {
		return array(
			'serial'     => self::BUNDLED_SERIAL,
			'expires_at' => '2027-01-01T00:00:00Z',
			'products'   => array(
				array(
					'slug'           => 'easy-accordion-free',
					'name'           => 'Easy Accordion',
					'edition'        => 'free',
					'product_family' => 'easy-accordion-free',
					'description'    => 'AI-Powered FAQ Generator. Gutenberg FAQ & Accordion Blocks, Image Accordion, Accordion Slider, WooCommerce Product FAQ – Elementor & Shortcode Ready.',
					'settings_path'  => 'edit.php?post_type=sp_easy_accordion&page=eap_dashboard',
					'priority'       => 10,
				),
				array(
					'slug'           => 'wp-carousel-free',
					'name'           => 'WP Carousel',
					'edition'        => 'free',
					'product_family' => 'wp-carousel',
					'description'    => 'Carousel, Slider, and Photo Gallery with Lightbox plugin. Create Image Carousel, Video Slider, Post Carousel, Post Grid, Product Carousel, and more.',
					'settings_path'  => 'edit.php?post_type=sp_wp_carousel&page=wpcpf_dashboard',
					'pro_slug'       => 'wp-carousel-pro',
					'priority'       => 20,
				),
				array(
					'slug'           => 'testimonial-free',
					'name'           => 'Real Testimonials',
					'edition'        => 'free',
					'product_family' => 'real-testimonials',
					'description'    => 'Showcase customer reviews and testimonials with responsive layouts.',
					'settings_path'  => 'edit.php?post_type=spt_testimonial&page=rtp_dashboard',
					'pro_slug'       => 'testimonial-pro',
					'priority'       => 30,
				),
				array(
					'slug'           => 'logo-carousel-free',
					'name'           => 'Logo Carousel',
					'edition'        => 'free',
					'product_family' => 'logo-carousel-free',
					'description'    => 'Add, display, and manage clients, partners, sponsors, and brand logos with multiple slideshows on your site. Customizable – No coding required!',
					'settings_path'  => 'edit.php?post_type=sp_logo_carousel&page=lc_help',
					'pro_slug'       => 'logo-carousel-pro',
					'priority'       => 40,
				),
				array(
					'slug'             => 'gallery-slider-for-woocommerce',
					'name'             => 'Reno Product Gallery',
					'edition'          => 'free',
					'product_family'   => 'gallery-slider-for-woocommerce',
					'description'      => 'All-in-One WooCommerce Product Image and Video Gallery Solution to Enhance Your Customers\' Shopping Experience and Boost Sales Instantly!',
					'settings_path'    => 'admin.php?page=wpgs-settings',
					'priority'         => 50,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'             => 'woo-product-slider',
					'name'             => 'Reno Product Slider',
					'edition'          => 'free',
					'product_family'   => 'woo-product-slider',
					'description'      => 'Display your WooCommerce products in a responsive Product Slider, Product Carousel, or Product Grid Gallery with easy customization.',
					'settings_path'    => 'edit.php?post_type=sp_wps_shortcodes&page=wps_help',
					'pro_slug'         => 'woo-product-slider-pro',
					'priority'         => 60,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'           => 'post-carousel',
					'name'           => 'Smart Post Show',
					'edition'        => 'free',
					'product_family' => 'post-carousel',
					'description'    => 'Display posts in Grid, Carousel, Slider, Timeline, List & Live Filter layouts with Gutenberg Blocks & Ready Patterns - Elementor, Divi, & Shortcodes.',
					'settings_path'  => 'edit.php?post_type=sp_post_carousel&page=pcp_settings',
					'priority'       => 70,
				),
				array(
					'slug'           => 'wp-expand-tabs-free',
					'name'           => 'Smart Tabs',
					'edition'        => 'free',
					'product_family' => 'wp-expand-tabs-free',
					'description'    => 'A customizable plugin to create and manage WooCommerce product tabs and WordPress tabs to organize content.',
					'settings_path'  => 'edit.php?post_type=sp_wp_tabs&page=tabs_settings',
					'priority'       => 80,
				),
				array(
					'slug'           => 'location-weather',
					'name'           => 'Location Weather',
					'edition'        => 'free',
					'product_family' => 'location-weather',
					'description'    => 'Customizable weather forecast widgets and blocks.',
					'settings_path'  => 'edit.php?post_type=location_weather&page=splw_admin_dashboard',
					'pro_slug'       => 'location-weather-pro',
					'priority'       => 90,
				),
				array(
					'slug'             => 'woo-category-slider-grid',
					'name'             => 'Reno Product Category',
					'edition'          => 'free',
					'product_family'   => 'woo-category-slider-grid',
					'description'      => 'Display product categories in responsive sliders or grids to showcase them effectively on your WooCommerce store and improve shoppers\' navigation.',
					'settings_path'    => 'edit.php?post_type=sp_wcslider&page=wcsp_help',
					'priority'         => 100,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'           => 'latest-posts',
					'name'           => 'Latest Posts',
					'edition'        => 'free',
					'product_family' => 'latest-posts',
					'description'    => 'Latest posts widget to display recent posts from category.',
					'priority'       => 110,
				),
				array(
					'slug'           => 'team-free',
					'name'           => 'Smart Team',
					'edition'        => 'free',
					'product_family' => 'team-free',
					'description'    => 'A WordPress plugin to display team members in Carousel, Grid, or List layouts. Customizable.',
					'settings_path'  => 'edit.php?post_type=sptp_member&page=team_settings',
					'priority'       => 120,
				),
				array(
					'slug'             => 'woo-quickview',
					'name'             => 'Reno Quick View',
					'edition'          => 'free',
					'product_family'   => 'woo-quickview',
					'description'      => 'Add a quick view button in the product loop so visitors can quickly view product information in a nice modal without opening the product page.',
					'settings_path'    => 'admin.php?page=wqv_settings',
					'priority'         => 130,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'           => 'easy-lightbox-wp',
					'name'           => 'ShapedGallery',
					'edition'        => 'free',
					'product_family' => 'easy-lightbox-wp',
					'description'    => 'Create responsive image, photo and video galleries with justified, grid and masonry layouts, one-click Ready Patterns and a built-in lightbox.',
					'settings_path'  => 'admin.php?page=shaped-gallery-settings',
					'priority'       => 140,
				),
				array(
					'slug'           => 'widget-post-slider',
					'name'           => 'Widget Post Slider',
					'edition'        => 'free',
					'product_family' => 'widget-post-slider',
					'description'    => 'Widget Post Slider to display post images in a slider from one or more categories.',
					'priority'       => 150,
				),
				array(
					'slug'           => 'aitasi-coming-soon',
					'name'           => 'Aitasi Coming Soon',
					'edition'        => 'free',
					'product_family' => 'aitasi-coming-soon',
					'description'    => 'A fully responsive coming soon landing page, installed on your WordPress site quickly and easily.',
					'priority'       => 160,
				),
				array(
					'slug'             => 'smart-swatches',
					'name'             => 'Smart Swatches',
					'edition'          => 'free',
					'product_family'   => 'smart-swatches',
					'description'      => 'Create beautiful color, image & button variation swatches that boost your store\'s appeal and help customers select variations with ease.',
					'settings_path'    => 'admin.php?page=ssp_settings',
					'priority'         => 170,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'             => 'smart-brands-for-woocommerce',
					'name'             => 'Smart Brands for WooCommerce',
					'edition'          => 'free',
					'product_family'   => 'smart-brands-for-woocommerce',
					'description'      => 'Create unlimited brands to assign to your products, highlight the brands of the products you sell, and boost sales instantly!',
					'settings_path'    => 'edit.php?post_type=smart_brand_sc&page=smart-brands-settings',
					'priority'         => 180,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'             => 'reno-cart',
					'name'             => 'ShapedCart',
					'edition'          => 'free',
					'product_family'   => 'reno-cart',
					'description'      => 'A fast WooCommerce side cart plugin that makes shopping faster and easier. Side cart, mini cart, popup cart, floating cart, and menu cart, all in one.',
					'settings_path'    => 'admin.php?page=shaped-cart',
					'priority'         => 190,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'           => 'styble',
					'name'           => 'Styble',
					'edition'        => 'free',
					'product_family' => 'styble',
					'description'    => 'Styble enhances your Gutenberg editor with powerful and easy-to-use blocks that let you build innovative and engaging websites faster and easier.',
					'priority'       => 200,
				),
				array(
					'slug'             => 'shaped-recommend',
					'name'             => 'ShapedRecommend',
					'edition'          => 'free',
					'product_family'   => 'shaped-recommend',
					'description'      => 'Boost order value with related products, upsells, cross-sells and Frequently Bought Together on WooCommerce product, category, cart pages and more.',
					'settings_path'    => 'admin.php?page=shaped-recommend-settings',
					'priority'         => 210,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'             => 'shaped-recover',
					'name'             => 'ShapedRecover',
					'edition'          => 'free',
					'product_family'   => 'shaped-recover',
					'description'      => 'Turn abandoned carts into orders automatically with live cart tracking, timed recovery emails, unique coupons and recovered revenue reports.',
					'priority'         => 220,
					'requires_plugins' => array( 'woocommerce' ),
				),
				array(
					'slug'           => 'smart-product-gallery-for-fluentcart',
					'name'           => 'Smart Product Gallery for FluentCart',
					'edition'        => 'free',
					'product_family' => 'smart-product-gallery-for-fluentcart',
					'description'    => 'Upgrade your FluentCart product pages with a responsive gallery slider, flexible thumbnails, image zoom, and variation images.',
					'settings_path'  => 'admin.php?page=smart-product-gallery',
					'priority'       => 230,
				),
				array(
					'slug'           => 'shaped-kit',
					'name'           => 'Shaped Kit',
					'edition'        => 'free',
					'product_family' => 'shaped-kit',
					'description'    => 'Official ShapedPlugin companion for AI agent orchestration and MCP dashboards.',
					'settings_path'  => 'admin.php?page=shaped-kit',
					'priority'       => 900,
					'stable_version' => defined( 'SHAPED_KIT_VERSION' ) ? SHAPED_KIT_VERSION : '0.1.0',
					'stable_sha256'  => 'a1b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0',
					'package_url'    => self::API_BASE . '/releases/shaped-kit.zip',
					'beta_version'   => null,
					'beta_url'       => null,
					'beta_sha256'    => null,
					'requires_wp'    => '6.9',
					'requires_php'   => '7.4',
				),
			),
		);
	}

	/**
	 * Sanitizes and validates a catalog structure.
	 *
	 * Checks monotonic serial, timestamps, and per-product constraints.
	 *
	 * @param mixed $catalog Parsed JSON catalog data.
	 * @return array|null Validated catalog array or null on schema violation.
	 */
	public static function validate_catalog( $catalog ) {
		if ( ! is_array( $catalog ) ) {
			return null;
		}

		if ( ! isset( $catalog['serial'] ) || ! is_int( $catalog['serial'] ) || $catalog['serial'] < 1 ) {
			return null;
		}

		if ( empty( $catalog['expires_at'] ) || ! is_string( $catalog['expires_at'] ) ) {
			return null;
		}

		// Verify UTC timestamp format (ISO-8601).
		$expires_ts = strtotime( $catalog['expires_at'] );
		if ( false === $expires_ts ) {
			return null;
		}

		if ( ! isset( $catalog['products'] ) || ! is_array( $catalog['products'] ) ) {
			return null;
		}

		$valid_products = array();
		foreach ( $catalog['products'] as $product ) {
			$validated = self::validate_product_entry( $product );
			if ( null !== $validated ) {
				$valid_products[] = $validated;
			}
		}

		if ( empty( $valid_products ) ) {
			return null;
		}

		return array(
			'serial'     => $catalog['serial'],
			'expires_at' => $catalog['expires_at'],
			'products'   => $valid_products,
		);
	}

	/**
	 * A version number from the catalog (for example `5.9`, `8.1`, `3.1.0-beta1`), or null when it is not one.
	 *
	 * @param mixed $value Candidate version.
	 * @return string|null The version, or null when missing or not a version.
	 */
	public static function clean_version( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d+(\.\d+){0,3}(-[A-Za-z0-9.]+)?$/', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * The Store's plugins: the wordpress.org plugins this release ships with, then the given catalog's entries. An
	 * entry the catalog also lists is replaced by the catalog's (a signed one may add a beta); its other entries, such
	 * as the Kit's own, are added. The plugin list ships in code, so the signed feed only has to carry what needs a
	 * signature: the Kit's package and betas.
	 *
	 * @param array $catalog Catalog with `products`, as `CatalogClient::get_catalog()` returns it.
	 * @return array[] Normalised entries.
	 */
	public static function store_products( array $catalog ) {
		$by_slug = array();
		foreach ( self::get_bundled_catalog()['products'] as $entry ) {
			$entry = self::validate_product_entry( $entry );
			if ( null !== $entry && null === $entry['package_url'] ) {
				$by_slug[ $entry['slug'] ] = $entry;
			}
		}
		foreach ( isset( $catalog['products'] ) && is_array( $catalog['products'] ) ? $catalog['products'] : array() as $entry ) {
			if ( isset( $entry['slug'] ) ) {
				$by_slug[ $entry['slug'] ] = $entry;
			}
		}

		return array_values( $by_slug );
	}

	/**
	 * One plugin folder name from the catalog, for example `wp-carousel-pro`. Anything that is not a plain slug is null.
	 *
	 * @param mixed $value Candidate slug.
	 * @return string|null The slug, or null.
	 */
	public static function clean_slug( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9-]+$/', $value ) ? $value : null;
	}

	/**
	 * A list of plugin slugs the catalog says a plugin needs, for example an e-commerce plugin's slug. Anything that is not a
	 * plain slug is left out, and a value that is not a list is an empty list.
	 *
	 * @param mixed $value Candidate list.
	 * @return string[] Unique, valid slugs.
	 */
	public static function clean_slug_list( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$slugs = array();
		foreach ( $value as $slug ) {
			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9-]+$/', $slug ) ) {
				$slugs[ $slug ] = $slug;
			}
		}

		return array_values( $slugs );
	}

	/**
	 * A link the catalog offers for people to read, kept only if it is an https page on ShapedPlugin or wordpress.org.
	 *
	 * @param mixed $value Candidate address.
	 * @return string|null The address, or null when missing or not acceptable.
	 */
	public static function clean_info_url( $value ) {
		// https, then exactly one of three hosts, then only a path, query or fragment. No user info, no port, no second host.
		// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A host name inside a pattern, not text shown to anyone.
		if ( ! is_string( $value ) || 1 !== preg_match( '/^https:\/\/(?:shapedplugin\.com|www\.shapedplugin\.com|wordpress\.org)(?:[\/?#][A-Za-z0-9._~%\/#?=&+,;-]*)?$/i', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * A settings page path from the catalog, kept only if it is a plain wp-admin page.
	 *
	 * The catalog is signed, but this value becomes a link in wp-admin, so it is checked on its own: a PHP file name
	 * in the wp-admin folder plus an optional query string, with no scheme, no second slash, no directory and no `..`.
	 * Anything else is dropped (the entry stays, and the row simply has no Settings button).
	 *
	 * @param mixed $path Candidate path, for example `admin.php?page=shaped-kit`.
	 * @return string|null The path, or null when it is missing or not acceptable.
	 */
	public static function clean_admin_path( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[a-z0-9_-]+\.php(\?[A-Za-z0-9_=&%.#-]*)?$/', $path ) ) {
			return null;
		}

		if ( false !== strpos( $path, '..' ) || false !== strpos( $path, '//' ) ) {
			return null;
		}

		return $path;
	}

	/**
	 * Validates an individual product entry.
	 *
	 * Enforces slug regex, edition enums, version strings, and 64-hex SHA-256 hashes.
	 *
	 * @param mixed $entry Candidate product entry.
	 * @return array|null Validated entry or null on invalid format.
	 */
	public static function validate_product_entry( $entry ) {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		// Required string fields.
		if ( empty( $entry['slug'] ) || ! preg_match( '/^[a-z0-9-]+$/', (string) $entry['slug'] ) ) {
			return null;
		}

		if ( empty( $entry['name'] ) || ! is_string( $entry['name'] ) ) {
			return null;
		}

		// The Store offers free plugins only; a paid edition is never listed, installed or licensed here.
		if ( ! isset( $entry['edition'] ) || 'free' !== $entry['edition'] ) {
			return null;
		}

		if ( empty( $entry['product_family'] ) || ! preg_match( '/^[a-z0-9-]+$/', (string) $entry['product_family'] ) ) {
			return null;
		}

		// A wordpress.org plugin gets its version live (WpOrgVersions). Only a self-hosted package, the Kit's own, is
		// pinned here, so only an entry with `package_url` must carry a version and a 64-hex SHA-256.
		$stable_version = self::clean_version( isset( $entry['stable_version'] ) ? $entry['stable_version'] : null );
		$stable_sha256  = isset( $entry['stable_sha256'] ) && is_string( $entry['stable_sha256'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $entry['stable_sha256'] )
			? $entry['stable_sha256']
			: null;
		if ( ! empty( $entry['package_url'] ) && ( null === $stable_version || null === $stable_sha256 ) ) {
			return null;
		}

		// The plugin folder of this plugin's paid edition. Only used to recognise one the site already has, so the
		// free plugin is not offered beside it; never to install anything. Never the entry itself.
		$pro_slug = self::clean_slug( isset( $entry['pro_slug'] ) ? $entry['pro_slug'] : null );
		if ( $pro_slug === (string) $entry['slug'] ) {
			$pro_slug = null;
		}

		$beta_version = self::clean_version( ! empty( $entry['beta_version'] ) ? $entry['beta_version'] : null );
		$beta_sha256  = ! empty( $entry['beta_sha256'] ) ? strtolower( (string) $entry['beta_sha256'] ) : null;
		if ( null !== $beta_version ) {
			// A beta pin without a 64-hex hash is dropped entirely.
			if ( ! is_string( $beta_sha256 ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $beta_sha256 ) ) {
				$beta_version = null;
				$beta_sha256  = null;
			}
		} else {
			$beta_sha256 = null;
		}

		$normalized = array(
			'slug'             => (string) $entry['slug'],
			'name'             => (string) $entry['name'],
			'edition'          => (string) $entry['edition'],
			'product_family'   => (string) $entry['product_family'],
			'description'      => isset( $entry['description'] ) ? (string) $entry['description'] : '',
			'stable_version'   => $stable_version,
			'stable_sha256'    => $stable_sha256,
			'package_url'      => ! empty( $entry['package_url'] ) ? (string) $entry['package_url'] : null,
			'beta_version'     => $beta_version,
			'beta_url'         => ( null !== $beta_version && ! empty( $entry['beta_url'] ) ) ? (string) $entry['beta_url'] : null,
			'beta_sha256'      => $beta_sha256,
			// Missing means "no requirement", never a default: a default of 6.9 would mark every plugin as needing it.
			'requires_wp'      => self::clean_version( isset( $entry['requires_wp'] ) ? $entry['requires_wp'] : null ),
			'requires_php'     => self::clean_version( isset( $entry['requires_php'] ) ? $entry['requires_php'] : null ),
			'requires_plugins' => self::clean_slug_list( isset( $entry['requires_plugins'] ) ? $entry['requires_plugins'] : null ),
			'mcp_since'        => self::clean_version( isset( $entry['mcp_since'] ) ? $entry['mcp_since'] : null ),
			'priority'         => isset( $entry['priority'] ) && is_numeric( $entry['priority'] ) ? (int) $entry['priority'] : null,
			'changelog_url'    => self::clean_info_url( isset( $entry['changelog_url'] ) ? $entry['changelog_url'] : null ),
			'settings_path'    => self::clean_admin_path( isset( $entry['settings_path'] ) ? $entry['settings_path'] : null ),
			'pro_slug'         => $pro_slug,
		);

		return $normalized;
	}
}
