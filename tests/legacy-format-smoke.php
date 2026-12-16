<?php
/**
 * Checks both accepted legacy formats and rejects a bad checksum.
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}

function __( string $message, string $domain ): string {
	unset( $domain );
	return $message;
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

require dirname( __DIR__ ) . '/src/archives/class-legacy-archive-inspector.php';

$path = tempnam( sys_get_temp_dir(), 'feu-einsatz-archive-' );

if ( false === $path ) {
	throw new RuntimeException( 'Temporary file unavailable.' );
}

try {
	$zip = new ZipArchive();
	$zip->open( $path, ZipArchive::OVERWRITE );
	$zip->addFromString( 'manifest.json', json_encode( array( 'manifest_version' => 1, 'reports' => array(), 'options' => array() ) ) );
	$zip->close();

	$version_one = \FeuerEinsatz\Archives\Legacy_Archive_Inspector::inspect( $path );

	if ( is_wp_error( $version_one ) || 1 !== $version_one['format_version'] ) {
		throw new RuntimeException( 'Valid version 1 archive rejected.' );
	}

	$sections = array( 'reports', 'options', 'transients', 'comments', 'terms', 'keyword_terms', 'attachments', 'participants', 'stats', 'statistics_cache', 'organizations', 'logs' );
	$records  = array();
	$zip      = new ZipArchive();
	$zip->open( $path, ZipArchive::OVERWRITE );

	foreach ( $sections as $section ) {
		$name = 'records/' . $section . '.ndjson';
		$zip->addFromString( $name, '' );
		$records[ $section ] = array(
			'path'   => $name,
			'count'  => 0,
			'sha256' => hash( 'sha256', '' ),
		);
	}

	$records['reports']['sha256'] = str_repeat( '0', 64 );
	$zip->addFromString( 'manifest.json', json_encode( array( 'manifest_version' => 2, 'records' => $records ) ) );
	$zip->close();

	$invalid = \FeuerEinsatz\Archives\Legacy_Archive_Inspector::inspect( $path );

	if ( ! is_wp_error( $invalid ) || 'feuer_einsatz_archive_record_checksum' !== $invalid->code ) {
		throw new RuntimeException( 'Invalid section checksum was not rejected.' );
	}

	$zip = new ZipArchive();
	$zip->open( $path, ZipArchive::OVERWRITE );
	$line = json_encode( array( 'key' => null, 'value' => array( 'id' => 1 ) ) ) . "\n";
	foreach ( $sections as $section ) {
		$content = 'reports' === $section ? $line : '';
		$zip->addFromString( 'records/' . $section . '.ndjson', $content );
		$records[$section]['count'] = 'reports' === $section ? 1 : 0;
		$records[$section]['sha256'] = hash( 'sha256', $content );
	}
	$zip->addFromString( 'manifest.json', json_encode( array( 'manifest_version' => 2, 'records' => $records ) ) );
	$zip->close();
	$invalid = \FeuerEinsatz\Archives\Legacy_Archive_Inspector::inspect( $path );
	if ( ! is_wp_error( $invalid ) || 'feuer_einsatz_archive_record_invalid' !== $invalid->code || ! str_contains( $invalid->message, 'reports' ) || ! str_contains( $invalid->message, '1' ) ) throw new RuntimeException( 'Invalid null record key was accepted or not identified.' );

	echo "Legacy format checks passed.\n";
} finally {
	unlink( $path );
}
