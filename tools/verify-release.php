<?php
/**
 * Verifies a signed release catalog, and optionally a release package against it.
 *
 * Usage:
 * php tools/verify-release.php <catalog.json> <catalog.json.sig>
 *     The catalog a release builds on: signed by a pinned key and accepted by the plugin's validator.
 *     Its expiry is not checked, because the release renews it.
 * php tools/verify-release.php <catalog.json> <catalog.json.sig> <package.zip> <version>
 *     A catalog about to be (or just) published: all of the above, valid for at least
 *     SHAPED_KIT_RELEASE_MIN_VALID_DAYS more days, and its Shaped Kit entry names this version, this
 *     package's SHA-256 and an allowlisted HTTPS download URL.
 *
 * The trusted keys are the ones pinned in `CatalogData`, never a key passed in, so a release cannot pass here
 * while installed sites refuse its signature.
 *
 * @package ShapedKit
 */

require_once __DIR__ . '/release-lib.php';

if ( 3 !== $argc && 5 !== $argc ) {
	shaped_kit_release_fail( "Usage: php tools/verify-release.php <catalog.json> <catalog.json.sig> [<package.zip> <version>]" );
}

$catalog_file = $argv[1];
$signature    = $argv[2];
$package      = $argv[3] ?? null;
$version      = $argv[4] ?? null;

foreach ( array_filter( array( $catalog_file, $signature, $package ) ) as $file ) {
	if ( ! is_readable( $file ) ) {
		shaped_kit_release_fail( "Unreadable release file: {$file}" );
	}
}

if ( array() === shaped_kit_release_pinned_keys() ) {
	shaped_kit_release_fail( 'No public key is pinned in CatalogData.' );
}

$payload = (string) file_get_contents( $catalog_file );
if ( ! shaped_kit_release_signature_trusted( $payload, (string) file_get_contents( $signature ) ) ) {
	shaped_kit_release_fail( 'Catalog signature is not valid under any key pinned in CatalogData.' );
}

$validated = shaped_kit_release_validate_catalog( json_decode( $payload, true ), null !== $package );

if ( null === $package ) {
	echo "Catalog signature is valid (serial {$validated['serial']}).\n";
	exit( 0 );
}

if ( ! shaped_kit_release_is_stable_version( $version ) ) {
	shaped_kit_release_fail( "Not a stable release version: {$version}" );
}

$entry = shaped_kit_release_kit_entry( $validated );
if ( null === $entry ) {
	shaped_kit_release_fail( 'Catalog has no valid Shaped Kit entry.' );
}

if ( $entry['stable_version'] !== $version ) {
	shaped_kit_release_fail( "Catalog version does not match release: {$entry['stable_version']} != {$version}" );
}

if ( ! shaped_kit_release_url_allowed( (string) $entry['package_url'] ) ) {
	shaped_kit_release_fail( "Catalog package URL is not on an allowlisted HTTPS host: {$entry['package_url']}" );
}

$actual_hash = hash_file( 'sha256', $package );
if ( false === $actual_hash || ! hash_equals( $entry['stable_sha256'], $actual_hash ) ) {
	shaped_kit_release_fail( 'Catalog SHA-256 does not match package.' );
}

echo "Release signature is valid (serial {$validated['serial']}, expires {$validated['expires_at']}).\n";
echo "Release package hash is valid: {$actual_hash}\n";
