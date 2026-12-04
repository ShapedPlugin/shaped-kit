<?php
/**
 * Tests for tools/release-deploy.sh (FTP method) against a fake curl. No network.
 *
 * Run: php tests/unit/ReleaseDeployTest.php
 *
 * Risk covered: the upload step decides what lands on the feed every site reads. A wrong folder written to, a
 * released version overwritten, a release that can never be run again after a half-finished upload, or the FTP
 * password left on disk would each go unnoticed until sites failed.
 *
 * A fake `curl` first on PATH answers listings from environment variables and records every call.
 *
 * @package ShapedKit
 */

$failures = 0;
$total    = 0;
$script   = dirname( __DIR__, 2 ) . '/tools/release-deploy.sh';
$work     = sys_get_temp_dir() . '/shaped-kit-release-deploy-' . bin2hex( random_bytes( 4 ) );

$check = function ( $label, $actual, $expected ) use ( &$failures, &$total ) {
	++$total;

	if ( $actual === $expected ) {
		echo "ok    {$label}\n";
		return;
	}

	++$failures;
	echo "FAIL  {$label}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n";
};

mkdir( $work . '/bin', 0700, true );
mkdir( $work . '/run/release-work', 0700, true );

// The fake curl: lists from FAKE_TOP / FAKE_RELEASES, logs its arguments, keeps a copy of the netrc it was given.
file_put_contents(
	$work . '/bin/curl',
	<<<'SH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$FAKE_LOG"
args=("$@")
for i in "${!args[@]}"; do
	if [[ "${args[$i]}" == "--netrc-file" ]]; then cp "${args[$((i+1))]}" "$FAKE_NETRC_COPY"; fi
done
url="${args[$((${#args[@]}-1))]}"
for a in "$@"; do [[ "$a" == ftp://* ]] && url="$a"; done
if [[ " $* " == *" --list-only "* ]]; then
	case "$url" in
		*/releases/) [[ -n "${FAKE_RELEASES_FAIL:-}" ]] && exit 9; printf '%b' "${FAKE_RELEASES:-}" ;;
		*/) [[ -n "${FAKE_TOP_FAIL:-}" ]] && exit 9; printf '%b' "${FAKE_TOP:-}" ;;
	esac
	exit 0
fi
exit 0
SH
);
chmod( $work . '/bin/curl', 0700 );

$run = function ( $action, $version, array $env = array() ) use ( $work, $script ) {
	$env = array_merge(
		array(
			'PATH'                 => $work . '/bin:' . getenv( 'PATH' ),
			'FAKE_LOG'             => $work . '/log',
			'FAKE_NETRC_COPY'      => $work . '/netrc-seen',
			'RELEASE_FTP_HOST'     => 'ftp.example.test',
			'RELEASE_FTP_USER'     => 'deploy@example.test',
			'RELEASE_FTP_PASSWORD' => 'not-a-real-password',
			'RELEASE_FTP_PATH'     => 'api/shaped-kit/v1',
			'FAKE_TOP'             => '.\n..\ncatalog.json\ncatalog.json.sig\nreleases\n',
			'FAKE_RELEASES'        => '.\n..\nshaped-kit-1.0.1.zip\n',
		),
		$env
	);
	foreach ( array( '/log', '/netrc-seen' ) as $leftover ) {
		if ( file_exists( $work . $leftover ) ) {
			unlink( $work . $leftover );
		}
	}

	$cmd = 'cd ' . escapeshellarg( $work . '/run' ) . ' && env -i';
	foreach ( $env as $key => $value ) {
		$cmd .= ' ' . $key . '=' . escapeshellarg( $value );
	}
	$cmd .= ' bash ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $action ) . ' ' . escapeshellarg( $version ) . ' 2>&1';
	exec( $cmd, $out, $code );

	return array( $code, implode( "\n", $out ), is_readable( $work . '/log' ) ? (string) file_get_contents( $work . '/log' ) : '' );
};

$previous = function ( $listed ) use ( $work ) {
	$file = $work . '/run/release-work/catalog.previous.json';
	if ( null === $listed ) {
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
		return;
	}
	$catalog = array(
		'serial'   => 5,
		'products' => array(
			array(
				'slug'           => 'shaped-kit',
				'stable_version' => $listed,
			),
		),
	);
	file_put_contents( $file, json_encode( $catalog ) );
};

// The folder must be the feed.
list( $code, $out ) = $run( 'check', '1.0.2', array( 'FAKE_TOP' => '.\n..\nwp-config.php\napi\n' ) );
$check( 'a folder without catalog.json and releases/ is refused', $code, 1 );
$check( 'the refusal lists what the folder holds', false !== strpos( $out, 'wp-config.php' ), true );

list( $code, $out ) = $run(
	'check',
	'1.0.2',
	array(
		'FAKE_TOP_FAIL' => '1',
		'FAKE_TOP'      => '',
	)
);
$check( 'a folder that cannot be opened is refused', $code, 1 );

list( $code, $out ) = $run( 'check', '1.0.2', array( 'FAKE_TOP' => 'catalog.json\r\nreleases\r\n' ) );
$check( 'a listing with CRLF line ends is read', $code, 0 );

// A new version.
$previous( '1.0.1' );
list( $code, $out ) = $run( 'check', '1.0.2' );
$check( 'a version with no zip on the feed passes', $code, 0 );

// A released version is never overwritten (E252).
list( $code, $out ) = $run( 'check', '1.0.1' );
$check( 'a zip the live catalog lists is refused', $code, 1 );

// A zip left by an unfinished run is replaced, so the release can run again (E252).
$previous( '1.0.0' );
list( $code, $out ) = $run( 'check', '1.0.1' );
$check( 'a zip no catalog lists passes', $code, 0 );
$check( 'and says it will be replaced', false !== strpos( $out, '::warning::' ), true );

$previous( null );
list( $code, $out ) = $run( 'check', '1.0.1' );
$check( 'an existing zip with no catalog to compare is refused', $code, 1 );

$previous( '1.0.1' );
list( $code, $out ) = $run( 'check', '1.0.1', array( 'FAKE_RELEASES' => 'shaped-kit-1.0.1.zip.part\nold-shaped-kit-1.0.1.zip\n' ) );
$check( 'only the exact file name counts as the zip, not a name containing it', $code, 0 );

// The dry run never fails on an existing zip.
list( $code, $out ) = $run( 'probe', '1.0.1' );
$check( 'probe does not fail on an existing zip', $code, 0 );
$check( 'probe reports the existing zip', false !== strpos( $out, 'is on the feed' ), true );

list( $code ) = $run( 'probe', '1.0.1', array( 'FAKE_TOP' => 'index.php\n' ) );
$check( 'probe still refuses a folder that is not the feed', $code, 1 );

// Upload order and names.
foreach ( array( 'shaped-kit-1.0.2.zip', 'catalog.json', 'catalog.json.sig' ) as $file ) {
	file_put_contents( $work . '/run/release-work/' . $file, 'x' );
}
list( $code, $out, $log ) = $run( 'upload', '1.0.2' );
$calls                    = array_values( array_filter( explode( "\n", $log ) ) );
$check( 'upload succeeds', $code, 0 );
$check( 'three transfers', count( $calls ), 3 );
$check( 'the zip goes first, under a .part name, renamed after', 1 === preg_match( '#-T release-work/shaped-kit-1\.0\.2\.zip ftp://ftp\.example\.test:21/api/shaped-kit/v1/releases/shaped-kit-1\.0\.2\.zip\.part -Q -RNFR shaped-kit-1\.0\.2\.zip\.part -Q -RNTO shaped-kit-1\.0\.2\.zip#', $calls[0] ?? '' ), true );
$check( 'the catalog is renamed into place last, after its signature', 1 === preg_match( '#RNTO catalog\.json\.sig .*RNTO catalog\.json$#', $calls[2] ?? '' ), true );
$check( 'every transfer requires TLS', 3 === substr_count( $log, '--ssl-reqd' ), true );
$check( 'the password is never on the command line', false === strpos( $log, 'not-a-real-password' ), true );
$check( 'curl got the password through a netrc file', false !== strpos( ( file_exists( $work . '/netrc-seen' ) ? (string) file_get_contents( $work . '/netrc-seen' ) : '' ), 'not-a-real-password' ), true );
$check( 'the netrc file is gone afterwards', file_exists( $work . '/run/release-work/ftp.netrc' ), false );

// Bad input never reaches curl.
foreach ( array(
	'a pre-release version'       => array( 'check', '1.0.3-beta.1', array() ),
	'an unknown action'           => array( 'push', '1.0.2', array() ),
	'a path with a line break'    => array( 'check', '1.0.2', array( 'RELEASE_FTP_PATH' => "api/shaped-kit/v1\n" ) ),
	'a host with a scheme'        => array( 'check', '1.0.2', array( 'RELEASE_FTP_HOST' => 'ftp://ftp.example.test' ) ),
	'a password with a space'     => array( 'check', '1.0.2', array( 'RELEASE_FTP_PASSWORD' => 'two words' ) ),
	'a missing password'          => array( 'check', '1.0.2', array( 'RELEASE_FTP_PASSWORD' => '' ) ),
	'a port that is not a number' => array( 'check', '1.0.2', array( 'RELEASE_FTP_PORT' => '21a' ) ),
) as $label => $case ) {
	list( $code, $out, $log ) = $run( $case[0], $case[1], $case[2] );
	$check( "refused: {$label}", array( $code, '' === $log ), array( 1, true ) );
}

// Clean up.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $work, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $item ) {
	$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
}
rmdir( $work );

echo "\n{$total} checks, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
