<?php
/** Maps archived attachment IDs to verified restored photos of the same report. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Path_Policy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Media_Meta_Map {
	/** Caller must provide validated report and media records from the same verified archive. @return array|WP_Error */
	public function map( array $record, array $metadata, array $media_records, int $report_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Medienzuordnungen nicht wiederherstellen.' );
		if ( $report_id < 1 || ! is_string( $record['uuid'] ?? null ) || count( $media_records ) > 100 || ! array_is_list( $metadata ) ) return self::error( 'input', 'Die Einsatzidentität oder Liste der archivierten Medienzuordnungen ist ungültig.' );
		$sources = array();
		foreach ( $media_records as $media ) {
			$data = is_array( $media ) ? ( $media['data'] ?? null ) : null; $attachment = is_array( $data ) ? ( $data['attachment'] ?? null ) : null; $uuid = is_array( $media ) ? ( $media['uuid'] ?? null ) : null;
			if ( ! is_array( $data ) || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! is_string( $data['report_uuid'] ?? null ) || 0 !== strcasecmp( $data['report_uuid'], $record['uuid'] ) || ! is_array( $attachment ) || ! is_int( $attachment['source_id'] ?? null ) || $attachment['source_id'] < 1 || 'photo' !== ( $data['role'] ?? null ) ) return self::error( 'source_invalid', 'Ein archiviertes Foto oder seine ursprüngliche Anhangs-ID gehört nicht eindeutig zu diesem Einsatz. Die Metadaten wurden nicht übernommen.' );
			$id = (string) $attachment['source_id']; if ( isset( $sources[$id] ) ) return self::error( 'source_duplicate', 'Eine ursprüngliche Anhangs-ID kommt in den archivierten Fotos mehrfach vor. Die Metadaten wurden nicht übernommen.' );
			$sources[$id] = $media;
		}
		$mapped = array();
		foreach ( $metadata as &$row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'meta_key', $row ) || ! array_key_exists( 'meta_value', $row ) ) return self::error( 'metadata_invalid', 'Eine archivierte Metadatenzeile ist unvollständig.' );
			$key = $row['meta_key']; $value = $row['meta_value'];
			if ( in_array( $key, array( '_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id' ), true ) ) {
				if ( null === $value || '' === $value || '0' === $value ) continue;
				if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $value ) ) return self::error( 'reference_invalid', 'Eine archivierte Bildzuordnung enthält eine ungültige Anhangs-ID.' );
				$local = $this->resolve( $value, $sources, $mapped, $report_id ); if ( is_wp_error( $local ) ) return $local;
				$row['meta_value'] = (string) $local;
			} elseif ( '_feu_einsatz_gallery' === $key && null !== $value && '' !== $value ) {
				$list = is_string( $value ) ? @unserialize( $value, array( 'allowed_classes' => false ) ) : false;
				if ( ! is_array( $list ) || ! array_is_list( $list ) ) return self::error( 'gallery_invalid', 'Die archivierte Galerie ist keine gültige Liste von Anhangs-IDs.' );
				$local_ids = array(); foreach ( $list as $id ) { if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', (string) $id ) ) return self::error( 'gallery_invalid', 'Die archivierte Galerie enthält eine ungültige Anhangs-ID.' ); $local = $this->resolve( (string) $id, $sources, $mapped, $report_id ); if ( is_wp_error( $local ) ) return $local; $local_ids[] = $local; }
				$row['meta_value'] = serialize( $local_ids );
			}
		}
		unset( $row ); return $metadata;
	}
	private function resolve( string $source_id, array $sources, array &$mapped, int $report_id ) {
		global $wpdb;
		if ( isset( $mapped[$source_id] ) ) return $mapped[$source_id];
		if ( ! isset( $sources[$source_id] ) ) return self::error( 'source_missing', 'Ein referenzierter archivierter Anhang fehlt oder hat keine eindeutige Fotozuordnung. Die Metadaten wurden nicht übernommen.' );
		$source = $sources[$source_id]; $data = $source['data'];
		foreach ( array( 'original', 'public' ) as $kind ) if ( ! is_string( $data[$kind . '_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $data[$kind . '_sha256'] ) || ! is_int( $data[$kind . '_size'] ?? null ) || $data[$kind . '_size'] < 1 ) return self::error( 'source_invalid', 'Die archivierten Dateigrößen oder Prüfsummen eines Fotos sind ungültig.' );
		$table = Schema::table_names()['media'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT m.*, p.post_type, p.post_parent FROM {$table} m INNER JOIN {$wpdb->posts} p ON p.ID = m.attachment_id WHERE m.uuid = %s AND m.report_id = %d", $source['uuid'], $report_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Das wiederhergestellte Foto konnte nicht geprüft werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		if ( ! is_array( $row ) || 'photo' !== $row['media_role'] || 'ready' !== $row['status'] || 'attachment' !== $row['post_type'] || (int) $row['post_parent'] !== $report_id || (int) $row['attachment_id'] < 1 ) return self::error( 'target_missing', 'Das referenzierte Foto ist für diesen Einsatz nicht vollständig wiederhergestellt. Die Metadaten wurden nicht übernommen.' );
		$private = Path_Policy::private_root(); $public = Path_Policy::public_root(); if ( is_wp_error( $private ) ) return $private; if ( is_wp_error( $public ) ) return $public;
		foreach ( array( 'original' => $private, 'public' => $public ) as $kind => $root ) {
			if ( (string) $row[$kind . '_sha256'] !== $data[$kind . '_sha256'] || (string) $row[$kind . '_size'] !== (string) $data[$kind . '_size'] ) return self::error( 'target_conflict', 'Das wiederhergestellte Foto stimmt in Größe oder Prüfsumme nicht mit dem Archiv überein.' );
			$file = Path_Policy::resolve_existing( $root, (string) $row[$kind . '_path'] );
			if ( is_wp_error( $file ) || filesize( $file ) !== $data[$kind . '_size'] || ! hash_equals( $data[$kind . '_sha256'], hash_file( 'sha256', $file ) ?: '' ) ) return self::error( 'file_conflict', 'Eine wiederhergestellte Fotodatei fehlt oder ihre Größe beziehungsweise SHA-256-Prüfsumme stimmt nicht mit dem Archiv überein.' );
		}
		$mapped[$source_id] = (int) $row['attachment_id']; return $mapped[$source_id];
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_meta_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
