<?php
/** Copies an archive index into private, seekable job storage. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Portable_Index_Stage {
	/**
	 * The caller must fully inspect the archive and bind $archive_sha256 to that
	 * inspection. The digest is rechecked before and after staging.
	 *
	 * @return array{path:string,sha256:string}|WP_Error
	 */
	public function stage( string $job_uuid, string $archive_path, string $archive_sha256 ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'archive_invalid', 'Das geprüfte Archiv oder seine SHA-256-Prüfsumme ist ungültig. Der Wiederherstellungsplan wurde nicht vorbereitet.' );
		$before = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $before ) || ! hash_equals( $archive_sha256, $before ) ) return self::error( 'archive_changed', 'Das Archiv stimmt nicht mehr mit der geprüften SHA-256-Prüfsumme überein. Prüfen Sie es erneut.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$path = $work . DIRECTORY_SEPARATOR . 'verified-index.ndjson';
		if ( is_link( $path ) ) return self::error( 'path_unsafe', 'Der vorbereitete Archivindex ist ein symbolischer Link und darf nicht verwendet werden.' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) return self::error( 'archive_open', 'Das geprüfte Archiv konnte zur Vorbereitung des Index nicht geöffnet werden.' );
		$partial = $path . '.' . bin2hex( random_bytes( 8 ) ) . '.partial';
		try {
			$stat = $zip->statName( 'manifest.json' );
			if ( ! is_array( $stat ) || (int) $stat['size'] < 2 || (int) $stat['size'] > 1048576 ) return self::error( 'manifest_invalid', 'Das Archivmanifest fehlt oder ist für die Indexvorbereitung zu groß.' );
			$manifest = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
			$index = is_array( $manifest ) ? ( $manifest['index'] ?? null ) : null;
			if ( ! is_array( $index ) || 'index.ndjson' !== ( $index['path'] ?? null ) || ! is_string( $index['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $index['sha256'] ) ) return self::error( 'manifest_invalid', 'Das Archivmanifest enthält keine gültige SHA-256-Prüfsumme des Index.' );
			$source = $zip->getStream( 'index.ndjson' );
			if ( false === $source ) return self::error( 'index_open', 'Der Archivindex konnte nicht geöffnet werden.' );
			$target = fopen( $partial, 'xb' );
			if ( false === $target ) { fclose( $source ); return self::error( 'index_write', 'Der private Archivindex konnte nicht angelegt werden. Prüfen Sie Dateirechte und Speicherplatz.' ); }
			$hash = hash_init( 'sha256' );
			$failed = false;
			try {
				while ( ! feof( $source ) ) {
					$chunk = fread( $source, 65536 );
					if ( false === $chunk || ( '' === $chunk && ! feof( $source ) ) ) { $failed = true; break; }
					hash_update( $hash, $chunk );
					$offset = 0;
					while ( $offset < strlen( $chunk ) ) {
						$written = fwrite( $target, substr( $chunk, $offset ) );
						if ( false === $written || 0 === $written ) { $failed = true; break 2; }
						$offset += $written;
					}
				}
				if ( ! fflush( $target ) ) $failed = true;
			} finally { fclose( $source ); fclose( $target ); }
			if ( $failed ) return self::error( 'index_copy', 'Der Archivindex konnte nicht vollständig kopiert werden. Prüfen Sie den Dateispeicher.' );
			$digest = hash_final( $hash );
			if ( ! hash_equals( $index['sha256'], $digest ) ) return self::error( 'index_checksum', 'Die SHA-256-Prüfsumme des vorbereiteten Archivindex stimmt nicht mit dem Manifest überein.' );
			$after = hash_file( 'sha256', $archive_path );
			if ( ! is_string( $after ) || ! hash_equals( $archive_sha256, $after ) ) return self::error( 'archive_changed', 'Das Archiv wurde während der Indexvorbereitung geändert. Prüfen Sie es erneut.' );
			if ( is_link( $path ) ) return self::error( 'path_unsafe', 'Der vorbereitete Archivindex ist ein symbolischer Link und darf nicht verwendet werden.' );
			if ( ! is_file( $path ) && ! link( $partial, $path ) && ! is_file( $path ) ) return self::error( 'index_publish', 'Der geprüfte Archivindex konnte nicht atomar freigegeben werden. Prüfen Sie Dateirechte und Dateisystem.' );
			$actual = is_link( $path ) ? false : hash_file( 'sha256', $path );
			if ( ! is_string( $actual ) || ! hash_equals( $digest, $actual ) ) return self::error( 'index_conflict', 'Ein vorhandener Archivindex enthält andere Daten. Erstellen Sie einen neuen Wiederherstellungsplan.' );
			return array( 'path' => $path, 'sha256' => $actual );
		} finally {
			$zip->close();
			if ( is_file( $partial ) ) unlink( $partial );
		}
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_index_stage_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
