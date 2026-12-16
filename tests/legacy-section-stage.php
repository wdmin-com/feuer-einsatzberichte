<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Archives {
	class Archive_Part_Store { public function work_directory( string $uuid ) { return $GLOBALS['work']; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-legacy-section-stage.php';
	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'legacy-stage-' . bin2hex( random_bytes( 8 ) );
	if ( ! mkdir( $work ) ) throw new \RuntimeException( 'Cannot create test directory.' );
	$archive = $work . DIRECTORY_SEPARATOR . 'archive.zip';
	try {
		$lines = '';
		for ( $i = 0; $i < 53; ++$i ) $lines .= json_encode( array( 'key' => $i, 'value' => array( 'id' => $i + 1 ) ) ) . "\n";
		$manifest = array( 'manifest_version' => 2, 'records' => array( 'reports' => array( 'path' => 'records/reports.ndjson', 'count' => 53, 'sha256' => hash( 'sha256', $lines ) ) ) );
		$zip = new \ZipArchive(); $zip->open( $archive, \ZipArchive::CREATE ); $zip->addFromString( 'manifest.json', json_encode( $manifest ) ); $zip->addFromString( 'records/reports.ndjson', $lines ); $zip->close();
		$digest = hash_file( 'sha256', $archive );
		$stage = new \FeuerEinsatz\Archives\Legacy_Section_Stage();
		$result = $stage->stage( 'job', $archive, $digest, 'reports' );
		if ( is_wp_error( $result ) ) throw new \RuntimeException( $result->message );
		if ( 3 !== count( $result['parts'] ) ) throw new \RuntimeException( 'Incorrect part count.' );
		$retry = $stage->stage( 'job', $archive, $digest, 'reports' );
		if ( $retry !== $result ) throw new \RuntimeException( 'Retry did not reuse identical parts.' );
		$offset = 0; $parts = array();
		do {
			$step = $stage->stage_page( 'job', $archive, $digest, 'reports', $offset, count( $parts ) );
			if ( is_wp_error( $step ) ) throw new \RuntimeException( $step->message );
			if ( ! $step['done'] ) { $offset = $step['offset']; $parts[] = $step['part']; }
		} while ( ! $step['done'] );
		if ( $parts !== $result['parts'] || true !== $stage->verify_parts( 'job', $archive, $digest, 'reports', $parts ) ) throw new \RuntimeException( 'Resumable pages did not verify.' );
		$missing = $parts; array_pop( $missing );
		if ( ! is_wp_error( $stage->verify_parts( 'job', $archive, $digest, 'reports', $missing ) ) ) throw new \RuntimeException( 'Incomplete section was accepted.' );
		$ids = array();
		foreach ( $result['parts'] as $part ) {
			$rows = $stage->read_part( 'job', $digest, 'reports', $part );
			if ( is_wp_error( $rows ) ) throw new \RuntimeException( $rows->message );
			foreach ( $rows as $row ) $ids[] = $row['value']['id'];
		}
		if ( $ids !== range( 1, 53 ) ) throw new \RuntimeException( 'Missing or duplicated records.' );
		$part_path = $work . DIRECTORY_SEPARATOR . 'legacy-' . $digest . '-reports-0.ndjson';
		file_put_contents( $part_path, 'tampered' );
		if ( ! is_wp_error( $stage->read_part( 'job', $digest, 'reports', $result['parts'][0] ) ) || ! is_wp_error( $stage->stage( 'job', $archive, $digest, 'reports' ) ) ) throw new \RuntimeException( 'Changed part was accepted.' );
		if ( ! is_wp_error( $stage->verify_parts( 'job', $archive, $digest, 'reports', $parts ) ) ) throw new \RuntimeException( 'Changed section was released.' );
		if ( ! is_wp_error( $stage->stage( 'job', $archive, str_repeat( '0', 64 ), 'reports' ) ) ) throw new \RuntimeException( 'Wrong archive hash was accepted.' );
		$manifest['records']['reports']['count'] = 54;
		$zip->open( $archive, \ZipArchive::OVERWRITE ); $zip->addFromString( 'manifest.json', json_encode( $manifest ) ); $zip->addFromString( 'records/reports.ndjson', $lines ); $zip->close();
		$invalid = $stage->stage( 'job', $archive, hash_file( 'sha256', $archive ), 'reports' );
		if ( ! is_wp_error( $invalid ) || 'feuer_einsatz_legacy_stage_checksum' !== $invalid->code ) throw new \RuntimeException( 'A section with an incorrect count was released.' );
		echo "Legacy section staging OK\n";
	} finally {
		foreach ( glob( $work . DIRECTORY_SEPARATOR . '*' ) as $file ) if ( is_file( $file ) ) unlink( $file );
		rmdir( $work );
	}
}
