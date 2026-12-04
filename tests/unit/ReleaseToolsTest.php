<?php
/**
 * Tests for the release tools (build-release-catalog.php, verify-release.php). No WordPress, no network.
 *
 * Run: php tests/unit/ReleaseToolsTest.php
 *
 * Risk covered: the release pipeline signs and publishes what every site installs. A catalog edited on the feed
 * host and re-signed, a pre-release published as stable, a package host or version the sites refuse, an expiry
 * carried over from an old catalog, or a key that is not the pinned one would each reach every site silently.
 *
 * The tools run on a temporary copy of themselves and the two Store classes, with a throwaway key pinned in
 * the copy's CatalogData, so a real signature can be made and checked. Each case runs in a fresh PHP process.
 *
 * @package ShapedKit
 */

if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	echo "SKIP  ext-sodium is not available.\n";
	exit( 0 );
}

$failures = 0;
$total    = 0;
$root     = dirname( __DIR__, 2 );
$work     = sys_get_temp_dir() . '/shaped-kit-release-tools-' . bin2hex( random_bytes( 4 ) );

$check = function ( $label, $actual, $expected ) use ( &$failures, &$total ) {
	++$total;

	if ( $actual === $expected ) {
		echo "ok    {$label}\n";
		return;
	}

	++$failures;
	echo "FAIL  {$label}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n";
};

// A copy of the tools with a throwaway pinned key.
mkdir( $work . '/kit/src/Store', 0700, true );
mkdir( $work . '/kit/tools', 0700, true );
foreach ( array( 'src/Store/CatalogData.php', 'src/Store/PackageVerifier.php', 'tools/release-lib.php', 'tools/build-release-catalog.php', 'tools/verify-release.php' ) as $file ) {
	copy( $root . '/' . $file, $work . '/kit/' . $file );
}

$pair   = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
$public = base64_encode( sodium_crypto_sign_publickey( $pair ) );
$data   = $work . '/kit/src/Store/CatalogData.php';
$source = preg_replace( "/const PUBLIC_KEY_BASE64 = '[^']*'/", "const PUBLIC_KEY_BASE64 = '{$public}'", file_get_contents( $data ), 1, $replaced );
$check( 'the copy pins the throwaway key', $replaced, 1 );
file_put_contents( $data, $source );

$run   = function ( $tool, array $args ) use ( $work ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $work . '/kit/tools/' . $tool );
	foreach ( $args as $arg ) {
		$cmd .= ' ' . escapeshellarg( $arg );
	}
	exec( $cmd . ' 2>&1', $out, $code );

	return array( $code, implode( "\n", $out ) );
};
$sign  = function ( $file, $key = null ) use ( $secret ) {
	file_put_contents( $file . '.sig', base64_encode( sodium_crypto_sign_detached( file_get_contents( $file ), null === $key ? $secret : $key ) ) );
};
$write = function ( $name, array $catalog ) use ( $work ) {
	file_put_contents( $work . '/' . $name, json_encode( $catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

	return $work . '/' . $name;
};

define( 'ABSPATH', $work . '/' ); // The Store class files exit without it.
require_once $work . '/kit/src/Store/CatalogData.php';
$base    = \ShapedKit\Store\CatalogData::API_BASE . '/releases';
$package = $work . '/shaped-kit-1.0.3.zip';
file_put_contents( $package, 'release bytes' );
$hash = hash_file( 'sha256', $package );

// The previous catalog: expired long ago, so a release must renew the expiry.
$previous = $write(
	'previous.json',
	array(
		'serial'     => 103,
		'expires_at' => '2025-01-01T00:00:00Z',
		'products'   => array(
			array(
				'slug'           => 'location-weather',
				'name'           => 'Location Weather',
				'edition'        => 'free',
				'product_family' => 'location-weather',
				'stable_version' => '3.0.7',
				'stable_sha256'  => str_repeat( 'b', 64 ),
			),
		),
	)
);

// The catalog a release builds on must carry a pinned signature (E245).
list( $code ) = $run( 'verify-release.php', array( $previous, $package ) );
$check( 'previous catalog without a valid signature is refused', $code, 1 );

$sign( $previous );
list( $code ) = $run( 'verify-release.php', array( $previous, $previous . '.sig' ) );
$check( 'previous catalog signed by the pinned key passes, even though expired', $code, 0 );

$tampered = $write( 'tampered.json', json_decode( str_replace( '3.0.7', '3.0.8', file_get_contents( $previous ) ), true ) );
copy( $previous . '.sig', $tampered . '.sig' );
list( $code ) = $run( 'verify-release.php', array( $tampered, $tampered . '.sig' ) );
$check( 'previous catalog edited after signing is refused', $code, 1 );

$other = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
$sign( $tampered, $other );
list( $code ) = $run( 'verify-release.php', array( $tampered, $tampered . '.sig' ) );
$check( 'previous catalog re-signed by a key that is not pinned is refused', $code, 1 );

// Building the next catalog.
$next = $work . '/next.json';
foreach ( array(
	'pre-release with a dot (E248)'     => array( '1.0.3-beta.1', $hash, $base . '/a.zip' ),
	'pre-release with a hyphen (E248)'  => array( '1.0.3-beta-1', $hash, $base . '/a.zip' ),
	'host not on the allowlist (E249)'  => array( '1.0.3', $hash, 'https://evil.example.com/a.zip' ),
	'the future production host (E249)' => array( '1.0.3', $hash, 'https://api.shapedplugin.com/a.zip' ),
	'a port on the feed host (E249)'    => array( '1.0.3', $hash, 'https://' . parse_url( $base, PHP_URL_HOST ) . ':8443/a.zip' ),
	'plain http (E249)'                 => array( '1.0.3', $hash, 'http://' . parse_url( $base, PHP_URL_HOST ) . '/a.zip' ),
	'a short hash'                      => array( '1.0.3', 'abc', $base . '/a.zip' ),
) as $label => $args ) {
	list( $code ) = $run( 'build-release-catalog.php', array( $previous, $args[0], $args[1], $args[2], $next ) );
	$check( "build refuses {$label}", $code, 1 );
	$check( "build refusing {$label} writes nothing", file_exists( $next ), false );
}

list( $code ) = $run( 'build-release-catalog.php', array( $previous, '1.0.3', $hash, $base . '/shaped-kit-1.0.3.zip', $next, '3' ) );
$check( 'build refuses a lifetime shorter than the release check allows', $code, 1 );

list( $code, $out ) = $run( 'build-release-catalog.php', array( $previous, '1.0.3', $hash, $base . '/shaped-kit-1.0.3.zip', $next ) );
$check( 'build accepts a stable release on the feed host', $code, 0 );
$built = json_decode( file_exists( $next ) ? (string) file_get_contents( $next ) : '', true );
$check( 'serial counts up from the previous catalog', $built['serial'] ?? null, 104 );
$check( 'expiry is renewed to about 180 days ahead (E246)', abs( strtotime( $built['expires_at'] ?? '' ) - ( time() + 180 * 86400 ) ) < 120, true );
$check( 'other products are kept as they were', $built['products'][0]['stable_version'] ?? null, '3.0.7' );

// Verifying the release.
$sign( $next );
list( $code ) = $run( 'verify-release.php', array( $next, $next . '.sig', $package, '1.0.3' ) );
$check( 'the signed release verifies', $code, 0 );

list( $code ) = $run( 'verify-release.php', array( $next, $next . '.sig', $package, '1.0.4' ) );
$check( 'another version is refused', $code, 1 );

$wrong = $work . '/wrong.zip';
file_put_contents( $wrong, 'other bytes' );
list( $code ) = $run( 'verify-release.php', array( $next, $next . '.sig', $wrong, '1.0.3' ) );
$check( 'another package is refused', $code, 1 );

// The same valid release, but expired or about to expire: everything else in it passes.
foreach ( array(
	'an expired catalog'             => '2025-01-01T00:00:00Z',
	'one that expires in three days' => gmdate( 'Y-m-d\\TH:i:s\\Z', time() + 3 * 86400 ),
) as $label => $expires ) {
	$stale               = $built;
	$stale['expires_at'] = $expires;
	$stale_file          = $write( 'stale.json', $stale );
	$sign( $stale_file );
	list( $code ) = $run( 'verify-release.php', array( $stale_file, $stale_file . '.sig', $package, '1.0.3' ) );
	$check( "{$label} is refused as a release (E246)", $code, 1 );
}

$sign( $next, $other );
list( $code ) = $run( 'verify-release.php', array( $next, $next . '.sig', $package, '1.0.3' ) );
$check( 'a release signed by a key that is not pinned is refused (E247)', $code, 1 );

$bad_url                               = $built;
$bad_url['products'][1]['package_url'] = 'https://evil.example.com/shaped-kit-1.0.3.zip';
$bad                                   = $write( 'bad-url.json', $bad_url );
$sign( $bad );
list( $code ) = $run( 'verify-release.php', array( $bad, $bad . '.sig', $package, '1.0.3' ) );
$check( 'a signed catalog whose package host is not allowlisted is refused (E249)', $code, 1 );

// Clean up the temporary copy.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $work, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $item ) {
	$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
}
rmdir( $work );

echo "\n{$total} checks, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
