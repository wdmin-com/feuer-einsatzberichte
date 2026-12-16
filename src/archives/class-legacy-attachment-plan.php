<?php
/** Read-only inventory of legacy WordPress attachments and archived files. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Attachment_Plan {
	/** @return array<int,array<string,mixed>>|WP_Error */
	public function plan_for_job( array $records, Job_Repository $repository, string $uuid, string $token, string $archive_path ) {
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( ! is_array( $state ) || 2 !== ( $state['format_version'] ?? null ) || count( $records ) > 25 ) return self::error( 'job', 'Die Archivaufgabe oder die Medienportion ist ungültig.' );
		if ( is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'archive', 'Das alte Archiv ist nicht verfügbar oder ist ein symbolischer Link.' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) return self::error( 'archive', 'Das alte Archiv kann zur Prüfung der Medien nicht geöffnet werden.' );
		try {
			$seen = array(); $decisions = array();
			foreach ( $records as $record ) {
				$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
				$id = is_array( $data ) ? ( $data['id'] ?? null ) : null;
				if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ! is_string( $data['post_title'] ?? null ) || ! is_string( $data['post_mime_type'] ?? null ) || ! is_string( $data['attached_file'] ?? null ) || ! is_array( $data['files'] ?? null ) || ! array_is_list( $data['files'] ) ) return self::error( 'record', 'Ein altes Medienobjekt enthält eine ungültige ID, Beschreibung oder Dateiliste.' );
				$id = (string) $id;
				if ( isset( $seen[$id] ) ) return self::error( 'duplicate', 'Eine Medienportion enthält dieselbe Quell-ID mehrfach.' );
				$seen[$id] = true; $missing = array(); $paths = array();
				foreach ( $data['files'] as $file ) {
					if ( ! self::safe_path( $file ) || isset( $paths[$file] ) ) return new WP_Error( 'feuer_einsatz_legacy_media_path_invalid', sprintf( __( 'Das alte Medienobjekt %s enthält einen unsicheren oder doppelten Dateipfad. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), $id ) );
					$paths[$file] = true;
					$stat = $zip->statName( 'uploads/' . $file );
					if ( ! is_array( $stat ) ) $missing[] = $file;
				}
				$original = $data['attached_file'];
				if ( '' !== $original && ( ! self::safe_path( $original ) || ! isset( $paths[$original] ) ) ) return new WP_Error( 'feuer_einsatz_legacy_media_original_invalid', sprintf( __( 'Das alte Medienobjekt %s enthält keinen sicheren Originalpfad in seiner Dateiliste. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), $id ) );
				$decisions[] = array( 'source_id' => $id, 'title' => $data['post_title'], 'mime_type' => $data['post_mime_type'], 'file_count' => count( $paths ), 'missing_files' => $missing, 'action' => $missing ? 'conflict_missing_files' : 'requires_review', 'review' => array( 'source_identity', 'attachment_mapping', 'image_privacy', 'metadata' ) );
			}
			return $decisions;
		} finally { $zip->close(); }
	}
	private static function safe_path( $path ): bool {
		if ( ! is_string( $path ) || '' === $path || str_starts_with( $path, '/' ) || str_ends_with( $path, '/' ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || str_contains( $path, "\0" ) ) return false;
		foreach ( explode( '/', $path ) as $segment ) if ( '' === $segment || '.' === $segment || '..' === $segment ) return false;
		return true;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_media_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
