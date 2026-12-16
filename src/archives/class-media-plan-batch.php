<?php
/** Read-only identity and reference planning for archived media records. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Media_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		global $wpdb;
		if ( 'media_records' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'part_invalid', 'Für den Medienplan wurde keine Medien-Datenportion angegeben.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$tables = Schema::table_names();
		$results = array();
		$seen = array();
		foreach ( $records as $record ) {
			$uuid = strtolower( $record['uuid'] );
			$data = $record['data'];
			if ( isset( $seen[ $uuid ] ) ) return self::error( 'duplicate_uuid', 'Eine Medienportion enthält dieselbe dauerhafte ID mehrfach.' );
			$seen[ $uuid ] = true;
			$prefix = 'media/' . $uuid . '/';
			if ( ! self::valid_uuid( $data['report_uuid'] ?? null ) || 'photo' !== ( $data['role'] ?? null ) || ! is_string( $data['original_file'] ?? null ) || ! preg_match( '#^' . preg_quote( $prefix, '#' ) . 'original\.(jpg|jpeg|png|webp)$#D', $data['original_file'] ) || ( $data['public_file'] ?? null ) !== $prefix . 'public.jpg' || ! self::valid_hash( $data['original_sha256'] ?? null ) || ! self::valid_hash( $data['public_sha256'] ?? null ) || ! is_int( $data['original_size'] ?? null ) || $data['original_size'] < 1 || ! is_int( $data['public_size'] ?? null ) || $data['public_size'] < 1 ) return self::error( 'record_invalid', 'Ein archiviertes Foto enthält ungültige Zuordnungen, Dateinamen, Größen oder Prüfsummen.' );
			if ( array_key_exists( 'attachment', $data ) && null !== $data['attachment'] ) {
				$attachment = $data['attachment'];
				$required = array( 'title', 'caption', 'description', 'alt_text' );
				if ( ! is_array( $attachment ) || array_diff( $required, array_keys( $attachment ) ) || array_diff( array_keys( $attachment ), array_merge( $required, array( 'source_id' ) ) ) || ( array_key_exists( 'source_id', $attachment ) && ( ! is_int( $attachment['source_id'] ) || $attachment['source_id'] < 1 ) ) ) return self::error( 'attachment_invalid', 'Die archivierten Angaben zum WordPress-Anhang sind unvollständig, enthalten unbekannte Felder oder eine ungültige ursprüngliche Anhangs-ID. Die Medienplanung wurde gestoppt.' );
				foreach ( $required as $field ) if ( ! is_string( $attachment[$field] ) ) return self::error( 'attachment_invalid', 'Titel, Bildunterschrift, Beschreibung oder Alternativtext des archivierten Anhangs sind ungültig. Die Medienplanung wurde gestoppt.' );
			}
			foreach ( array( 'original_file' => array( 'original_size', 'original_sha256' ), 'public_file' => array( 'public_size', 'public_sha256' ) ) as $file_key => $keys ) {
				list( $size_key, $hash_key ) = $keys;
				$stat = $zip->statName( $data[ $file_key ] );
				if ( ! is_array( $stat ) || (int) $stat['size'] !== $data[ $size_key ] ) return self::error( 'file_missing', 'Eine archivierte Fotodatei fehlt oder ihre Größe stimmt nicht mit dem Medienobjekt überein. Prüfen Sie das Archiv.' );
				$stream = $zip->getStream( $data[ $file_key ] );
				if ( false === $stream ) return self::error( 'file_read_failed', 'Eine archivierte Fotodatei kann nicht geöffnet werden. Prüfen Sie die Archivdatei.' );
				$context = hash_init( 'sha256' );
				$bytes = hash_update_stream( $context, $stream );
				fclose( $stream );
				if ( $bytes !== $data[ $size_key ] || ! hash_equals( $data[ $hash_key ], hash_final( $context ) ) ) return self::error( 'file_checksum', 'Die Prüfsumme einer archivierten Fotodatei stimmt nicht mit dem Medienobjekt überein. Der Importplan wurde gestoppt.' );
			}
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, report_id, media_role, original_sha256, public_sha256, status FROM {$tables['media']} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) return self::error( 'media_read_failed', 'Das vorhandene Medienobjekt konnte nicht verglichen werden. Prüfen Sie die Datenbank.' );
			$report_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$tables['reports']} WHERE uuid = %s LIMIT 1", $data['report_uuid'] ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'report_read_failed', 'Die Einsatz-ID des Fotos konnte nicht geprüft werden. Prüfen Sie die Datenbank.' );
			$decision = array( 'uuid' => $uuid, 'source' => $data, 'action' => null === $report_id ? 'needs_mapping' : 'create' );
			if ( is_array( $existing ) ) {
				$decision['action'] = 'conflict_existing';
				$decision['local'] = $existing;
			}
			$results[] = $decision;
		}
		return $results;
	}

	private static function valid_uuid( $uuid ): bool { return is_string( $uuid ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ); }
	private static function valid_hash( $hash ): bool { return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $hash ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_media_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
