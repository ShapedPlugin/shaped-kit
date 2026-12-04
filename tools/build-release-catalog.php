<?php
/**
 * Updates the Shaped Kit entry in a signed release catalog.
 *
 * Usage:
 * php tools/build-release-catalog.php <catalog.json> <version> <sha256> <package-url> <output.json> [ttl-days]
 *
 * The input catalog is preserved except for the serial number, the expiry and the Shaped Kit entry.
 * - `version` must be a stable release (`1.0.2`): a pre-release is never offered to every site as an update.
 * - `package-url` must be HTTPS on a host in `PackageVerifier::ALLOWED_HOSTS`, or installed sites refuse it.
 * - `expires_at` is renewed to now + `ttl-days` (default 180), so a release never republishes an old expiry.
 * - The result must pass the plugin's own `CatalogData::validate_catalog()` with the Kit entry intact.
 * The signing key is deliberately not handled here. The caller verifies the input catalog's signature first.
 *
 * @package ShapedKit
 */

require_once __DIR__ . '/release-lib.php';

if ( $argc < 6 ) {
	shaped_kit_release_fail( 'Usage: php tools/build-release-catalog.php <catalog.json> <version> <sha256> <package-url> <output.json> [ttl-days]' );
}

$input       = $argv[1];
$version     = $argv[2];
$sha256      = strtolower( $argv[3] );
$package_url = $argv[4];
$output      = $argv[5];
$ttl_days    = isset( $argv[6] ) ? filter_var( $argv[6], FILTER_VALIDATE_INT ) : SHAPED_KIT_RELEASE_CATALOG_TTL_DAYS;

if ( ! is_readable( $input ) ) {
	shaped_kit_release_fail( "Catalog file not found or unreadable: {$input}" );
}

if ( ! shaped_kit_release_is_stable_version( $version ) ) {
	shaped_kit_release_fail( "Not a stable release version (expected 1.2.3): {$version}" );
}

if ( ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
	shaped_kit_release_fail( 'Invalid SHA-256 value.' );
}

if ( ! shaped_kit_release_url_allowed( $package_url ) ) {
	shaped_kit_release_fail( "Package URL must be HTTPS on an allowlisted host (PackageVerifier::ALLOWED_HOSTS), with no port or credentials: {$package_url}" );
}

if ( false === $ttl_days || $ttl_days < SHAPED_KIT_RELEASE_MIN_VALID_DAYS || $ttl_days > 366 ) {
	shaped_kit_release_fail( 'ttl-days must be an integer from ' . SHAPED_KIT_RELEASE_MIN_VALID_DAYS . ' to 366.' );
}

$catalog = json_decode( (string) file_get_contents( $input ), true );
if ( ! is_array( $catalog ) || ! isset( $catalog['products'] ) || ! is_array( $catalog['products'] ) ) {
	shaped_kit_release_fail( 'Catalog must contain a products array.' );
}

if ( ! isset( $catalog['serial'] ) || ! is_int( $catalog['serial'] ) || $catalog['serial'] < 0 ) {
	shaped_kit_release_fail( 'Catalog serial must be a non-negative integer.' );
}

$found = false;
foreach ( $catalog['products'] as &$product ) {
	if ( ! is_array( $product ) ) {
		shaped_kit_release_fail( 'Catalog contains an invalid product entry.' );
	}

	if ( ( $product['slug'] ?? '' ) !== 'shaped-kit' ) {
		continue;
	}

	$product['name']           = 'Shaped Kit';
	$product['edition']        = 'free';
	$product['product_family'] = 'shaped-kit';
	$product['stable_version'] = $version;
	$product['stable_sha256']  = $sha256;
	$product['package_url']    = $package_url;
	$found                     = true;
	break;
}
unset( $product );

if ( ! $found ) {
	$catalog['products'][] = array(
		'slug'           => 'shaped-kit',
		'name'           => 'Shaped Kit',
		'edition'        => 'free',
		'product_family' => 'shaped-kit',
		'stable_version' => $version,
		'stable_sha256'  => $sha256,
		'package_url'    => $package_url,
	);
}

$catalog['serial']     = $catalog['serial'] + 1;
$catalog['expires_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + $ttl_days * DAY_IN_SECONDS );

// The catalog installed sites will see: it must pass their validator with the Kit entry as written.
$kit = shaped_kit_release_kit_entry( shaped_kit_release_validate_catalog( $catalog ) );
if ( null === $kit || $kit['stable_version'] !== $version || $kit['stable_sha256'] !== $sha256 || $kit['package_url'] !== $package_url ) {
	shaped_kit_release_fail( 'The Shaped Kit entry does not survive the plugin\'s validator unchanged.' );
}

$json = json_encode( $catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
if ( false === $json ) {
	shaped_kit_release_fail( 'Unable to encode catalog JSON.' );
}

if ( false === file_put_contents( $output, $json . "\n" ) ) {
	shaped_kit_release_fail( "Unable to write catalog: {$output}" );
}

echo "Release catalog written: {$output}\n";
echo "Serial: {$catalog['serial']}\n";
echo "Expires: {$catalog['expires_at']}\n";
