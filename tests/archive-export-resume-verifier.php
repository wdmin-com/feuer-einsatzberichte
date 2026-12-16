<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
require dirname( __DIR__ ) . '/src/archives/class-archive-export-resume-verifier.php';

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_resume_' . bin2hex( random_bytes( 6 ) );
mkdir( $base );
$source = $base . DIRECTORY_SEPARATOR . 'part.ndjson';
$archive = $base . DIRECTORY_SEPARATOR . 'archive.zip';
$path = 'records/reports/000001.ndjson';
file_put_contents( $source, "first record\n" );
$zip = new ZipArchive();
if ( true !== $zip->open( $archive, ZipArchive::CREATE ) ) throw new RuntimeException( 'Cannot create ZIP fixture.' );
$zip->addFromString( 'manifest.json', '{}' ); $zip->addFromString( 'index.ndjson', '' ); $zip->addFromString( $path, "first record\n" ); $zip->close();
$verifier = new \FeuerEinsatz\Archives\Archive_Export_Resume_Verifier();
$parts = array( array( 'path' => $path, 'source' => $source ) );
try {
	if ( true !== $verifier->verify( $archive, $parts ) ) throw new RuntimeException( 'Matching archive was rejected.' );
	file_put_contents( $source, "other record\n" );
	$error = $verifier->verify( $archive, $parts );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, $path ) ) throw new RuntimeException( 'Different data with identical record counts was accepted.' );
	file_put_contents( $source, "first record\n" );
	if ( ! is_wp_error( $verifier->verify( $archive, array() ) ) ) throw new RuntimeException( 'Unaccounted archive part was accepted.' );
	if ( ! is_wp_error( $verifier->verify( $archive, array( $parts[0], $parts[0] ) ) ) ) throw new RuntimeException( 'Duplicate part was accepted.' );
	$parts[0]['path'] = 'records/reports/000002.ndjson';
	if ( ! is_wp_error( $verifier->verify( $archive, $parts ) ) ) throw new RuntimeException( 'Missing ZIP entry was accepted.' );
} finally { unlink( $archive ); unlink( $source ); rmdir( $base ); }
echo "Existing archive content matching OK\n";
