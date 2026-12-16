<?php
/** Confirms that a previously published export matches this job's prepared files. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Export_Resume_Verifier {
	/** The archive must first pass Portable_Archive_Inspector. @return true|WP_Error */
	public function verify( string $archive, iterable $parts ) {
		if ( is_link( $archive ) || ! is_file( $archive ) ) return self::error( 'archive_unsafe', 'Das vorhandene ZIP fehlt oder ist ein symbolischer Link. Die Exportaufgabe wurde nicht abgeschlossen.' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive, ZipArchive::CHECKCONS ) ) return self::error( 'archive_open', 'Das vorhandene ZIP kann für den Abgleich mit den Exportdaten nicht geöffnet werden. Die Exportaufgabe wurde nicht abgeschlossen.' );
		$seen = array();
		try {
			foreach ( $parts as $part ) {
				$path = is_array( $part ) ? ( $part['path'] ?? null ) : null;
				$source = is_array( $part ) ? ( $part['source'] ?? null ) : null;
				if ( ! is_string( $path ) || '' === $path || isset( $seen[$path] ) || ! is_string( $source ) || is_link( $source ) || ! is_file( $source ) ) return self::error( 'part_invalid', 'Ein vorbereiteter Archivbestandteil fehlt, ist doppelt oder ist ein symbolischer Link. Die Exportaufgabe wurde nicht abgeschlossen.' );
				$seen[$path] = true;
				$source_hash = hash_file( 'sha256', $source );
				if ( false === $source_hash ) return new WP_Error( 'feuer_einsatz_archive_export_resume_part_missing', sprintf( __( 'Der vorbereitete Archivbestandteil %s konnte nicht gelesen werden. Die Exportaufgabe wurde nicht abgeschlossen.', 'feuer-einsatz' ), $path ) );
				$stream = $zip->getStream( $path );
				if ( false === $stream ) return new WP_Error( 'feuer_einsatz_archive_export_resume_part_missing', sprintf( __( 'Der ZIP-Eintrag %s konnte nicht gelesen werden. Die Exportaufgabe wurde nicht abgeschlossen.', 'feuer-einsatz' ), $path ) );
				try { $hash = hash_init( 'sha256' ); $read = hash_update_stream( $hash, $stream ); $zip_hash = hash_final( $hash ); }
				finally { fclose( $stream ); }
				if ( false === $read || ! hash_equals( $source_hash, $zip_hash ) ) return new WP_Error( 'feuer_einsatz_archive_export_resume_part_changed', sprintf( __( 'Der Inhalt von %s im vorhandenen ZIP stimmt nicht mit dem vorbereiteten Export überein. Das ZIP wurde nicht überschrieben; prüfen Sie den Archivordner.', 'feuer-einsatz' ), $path ) );
			}
			if ( $zip->numFiles !== count( $seen ) + 2 ) return self::error( 'parts_mismatch', 'Das vorhandene ZIP enthält nicht genau die vorbereiteten Exportbestandteile. Es wurde nicht überschrieben; prüfen Sie den Archivordner.' );
			return true;
		} catch ( \Throwable $exception ) {
			return new WP_Error( 'feuer_einsatz_archive_export_resume_exception', sprintf( __( 'Der Abgleich des vorhandenen ZIP mit den vorbereiteten Exportdaten wurde unterbrochen: %s. Die Exportaufgabe wurde nicht abgeschlossen.', 'feuer-einsatz' ), $exception->getMessage() ) );
		} finally { $zip->close(); }
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_export_resume_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
