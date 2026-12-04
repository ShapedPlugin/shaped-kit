<?php
/**
 * Shared checks for the release tools (build-release-catalog.php, verify-release.php).
 *
 * The rules come from the plugin's own source, so the release pipeline can never publish a catalog that
 * installed sites would refuse:
 * - the trusted public keys: `CatalogData::PUBLIC_KEY_BASE64` and `NEXT_PUBLIC_KEY_BASE64`;
 * - the download hosts: `PackageVerifier::ALLOWED_HOSTS`;
 * - the catalog shape: `CatalogData::validate_catalog()`.
 *
 * CLI only. Loads the two classes without WordPress: neither touches WordPress when its file is loaded.
 *
 * @package ShapedKit
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "CLI only.\n" );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

require_once dirname( __DIR__ ) . '/src/Store/CatalogData.php';
require_once dirname( __DIR__ ) . '/src/Store/PackageVerifier.php';

/** Days a newly built catalog stays valid when the caller gives no other value. */
const SHAPED_KIT_RELEASE_CATALOG_TTL_DAYS = 180;

/** Fewest days a catalog must still be valid for the release checks to pass. */
const SHAPED_KIT_RELEASE_MIN_VALID_DAYS = 7;

/**
 * Stops the script with a message on STDERR.
 *
 * @param string $message Reason.
 * @return void
 */
function shaped_kit_release_fail( $message ) {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

/**
 * Whether a version is a plain stable release number (`1.0.2`). Pre-releases are never written as stable.
 *
 * @param string $version Candidate version.
 * @return bool
 */
function shaped_kit_release_is_stable_version( $version ) {
	return is_string( $version ) && 1 === preg_match( '/^\d+\.\d+\.\d+$/', $version );
}

/**
 * The public keys installed sites trust, read from the plugin source.
 *
 * @return string[]
 */
function shaped_kit_release_pinned_keys() {
	return array_values(
		array_filter(
			array( \ShapedKit\Store\CatalogData::PUBLIC_KEY_BASE64, \ShapedKit\Store\CatalogData::NEXT_PUBLIC_KEY_BASE64 ),
			function ( $key ) {
				return is_string( $key ) && '' !== $key;
			}
		)
	);
}

/**
 * Whether a download URL is HTTPS on a host installed sites accept, with no credentials and no port.
 *
 * Mirrors `PackageVerifier::is_allowed_host()`, which needs WordPress, against the same host list.
 *
 * @param string $url Candidate URL.
 * @return bool
 */
function shaped_kit_release_url_allowed( $url ) {
	$parts = is_string( $url ) ? parse_url( $url ) : false;
	if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) ) {
		return false;
	}

	if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
		return false;
	}

	return in_array( strtolower( $parts['host'] ), \ShapedKit\Store\PackageVerifier::ALLOWED_HOSTS, true );
}

/**
 * Whether a detached Ed25519 signature is valid under any pinned key.
 *
 * @param string $payload   Catalog bytes, exactly as published.
 * @param string $signature Base64 signature.
 * @return bool
 */
function shaped_kit_release_signature_trusted( $payload, $signature ) {
	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		shaped_kit_release_fail( 'ext-sodium is required.' );
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 signature bytes.
	$sig = base64_decode( trim( (string) $signature ), true );
	if ( false === $sig || strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
		return false;
	}

	foreach ( shaped_kit_release_pinned_keys() as $key ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 public key bytes.
		$pk = base64_decode( trim( $key ), true );
		if ( false !== $pk && strlen( $pk ) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached( $sig, (string) $payload, $pk ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Runs a decoded catalog through the plugin's own validator and the release rules.
 *
 * @param mixed $catalog      Decoded catalog.
 * @param bool  $check_expiry Whether it must stay valid for at least SHAPED_KIT_RELEASE_MIN_VALID_DAYS. Off only for
 *                            the previous catalog a release builds on, which the release renews.
 * @return array The validated catalog.
 */
function shaped_kit_release_validate_catalog( $catalog, $check_expiry = true ) {
	$validated = \ShapedKit\Store\CatalogData::validate_catalog( $catalog );
	if ( null === $validated ) {
		shaped_kit_release_fail( 'The catalog fails the plugin\'s own validator (CatalogData::validate_catalog).' );
	}

	$expires = strtotime( $validated['expires_at'] );
	if ( false === $expires ) {
		shaped_kit_release_fail( "The catalog expiry is not a date: {$validated['expires_at']}." );
	}

	if ( $check_expiry && $expires < time() + SHAPED_KIT_RELEASE_MIN_VALID_DAYS * DAY_IN_SECONDS ) {
		shaped_kit_release_fail( "The catalog expires too soon: {$validated['expires_at']}." );
	}

	return $validated;
}

/**
 * The Shaped Kit entry of a validated catalog, or null.
 *
 * @param array $validated Validated catalog.
 * @return array|null
 */
function shaped_kit_release_kit_entry( array $validated ) {
	foreach ( $validated['products'] as $product ) {
		if ( 'shaped-kit' === $product['slug'] ) {
			return $product;
		}
	}

	return null;
}
