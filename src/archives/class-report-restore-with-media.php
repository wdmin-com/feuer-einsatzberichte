<?php
/** Prepares one archived report and its verified photos as an unpublished draft. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_With_Media {
	/** Caller must verify the archive, its plan and provide the complete verified media list for this report. @return array|WP_Error */
	public function prepare( ZipArchive $zip, string $job_uuid, array $record, int $author_id, array $media_records ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsätze und Fotos nicht wiederherstellen.' );
		$mapping = ( new Report_Restore_Mapping() )->resolve( $record, $author_id ); if ( is_wp_error( $mapping ) ) return $mapping;
		$metadata = ( new Report_Organization_Meta_Map() )->map( $record ); if ( is_wp_error( $metadata ) ) return $metadata;
		if ( ! array_is_list( $media_records ) || count( $media_records ) > 100 ) return self::error( 'media_invalid', 'Die Liste archivierter Fotos ist ungültig oder zu groß. Es wurde kein Einsatz vorbereitet.' );
		$seen = array(); $source_ids = array();
		foreach ( $media_records as $media ) {
			$data = is_array( $media ) ? ( $media['data'] ?? null ) : null; $uuid = is_array( $media ) ? ( $media['uuid'] ?? null ) : null; $attachment = is_array( $data ) ? ( $data['attachment'] ?? null ) : null;
			if ( ! is_array( $data ) || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) || ! is_string( $data['report_uuid'] ?? null ) || 0 !== strcasecmp( $data['report_uuid'], $record['uuid'] ) || 'photo' !== ( $data['role'] ?? null ) || ! is_array( $attachment ) || ! is_int( $attachment['source_id'] ?? null ) || $attachment['source_id'] < 1 || isset( $seen[$uuid] ) || isset( $source_ids[$attachment['source_id']] ) ) return self::error( 'media_invalid', 'Ein archiviertes Foto oder seine ursprüngliche Anhangs-ID ist ungültig, doppelt oder gehört zu einem anderen Einsatz. Es wurde kein Einsatz vorbereitet.' );
			foreach ( array( 'title', 'caption', 'description', 'alt_text' ) as $key ) if ( ! is_string( $attachment[$key] ?? null ) ) return self::error( 'media_invalid', 'Die archivierten Angaben zu einem Fotoanhang sind unvollständig. Es wurde kein Einsatz vorbereitet.' );
			$seen[$uuid] = true; $source_ids[$attachment['source_id']] = true;
		}
		// Check every source file before creating a report or publishing any copy.
		foreach ( $media_records as $media ) {
			$checked = ( new Archive_Media_Stage() )->stage( $zip, $job_uuid, $media );
			if ( is_wp_error( $checked ) ) return $checked;
		}
		$stage = ( new Report_Restore_Stage() )->create( $record, $author_id ); if ( is_wp_error( $stage ) ) return $stage;
		$id = $stage['id']; $photos = array();
		foreach ( $media_records as $media ) {
			$photo = ( new Archive_Media_Restore() )->restore_for_job( $zip, $job_uuid, $media, $id );
			if ( is_wp_error( $photo ) ) return $this->partial( $photo, $id, 'Fotos' );
			$photos[] = $photo;
		}
		$prepared = ( new Report_Restore_Preparation() )->prepare( $record, $author_id, $media_records );
		if ( is_wp_error( $prepared ) ) return $this->partial( $prepared, $id, 'Einsatzdaten' );
		return array( 'report' => $prepared, 'photos' => $photos );
	}
	private function partial( WP_Error $error, int $id, string $step ): WP_Error {
		$error->add( 'feuer_einsatz_report_media_preparation_partial', sprintf( __( 'Die Vorbereitung wurde beim Schritt %1$s gestoppt. Der unveröffentlichte Entwurf mit der WordPress-ID %2$d und bereits gespeicherte Dateien oder Teilschritte bleiben erhalten. Prüfen Sie den vollständigen Fehler vor einem erneuten Versuch.', 'feuer-einsatz' ), $step, $id ) ); return $error;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_media_preparation_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
