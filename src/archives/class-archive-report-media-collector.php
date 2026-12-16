<?php
/** Digest-bound incremental collection of all archive photos for one report. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Report_Media_Collector {
	/** Caller must own an authorized job and persist the returned checkpoint unmodified. @return array|WP_Error */
	public function start( string $job_uuid, string $archive_path, string $report_uuid ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $report_uuid ) || is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'input', 'Das Archiv oder die dauerhafte Einsatz-ID für die Fotosuche ist ungültig.' );
		$before = hash_file( 'sha256', $archive_path ); if ( ! is_string( $before ) ) return self::error( 'hash_failed', 'Die SHA-256-Prüfsumme des Archivs konnte nicht gelesen werden.' );
		$inspection = Archive_Inspector::inspect( $archive_path ); if ( is_wp_error( $inspection ) ) return $inspection;
		if ( 4 !== ( $inspection['format_version'] ?? null ) ) return self::error( 'format', 'Die vollständige Zuordnung archivierter Fotos wird für dieses Archivformat noch nicht unterstützt.' );
		$after = hash_file( 'sha256', $archive_path ); if ( ! is_string( $after ) || ! hash_equals( $before, $after ) ) return self::error( 'archive_changed', 'Das Archiv wurde während der Prüfung geändert. Starten Sie die Fotosuche erneut.' );
		$index = ( new Portable_Index_Stage() )->stage( $job_uuid, $archive_path, $before ); if ( is_wp_error( $index ) ) return $index;
		return array( 'version' => 3, 'archive_sha256' => $before, 'index_sha256' => $index['sha256'], 'report_uuid' => strtolower( $report_uuid ), 'offset' => 0, 'done' => false, 'records' => array(), 'report' => null, 'assignments' => array() );
	}
	/** @return array|WP_Error */
	public function next( string $job_uuid, string $archive_path, array $checkpoint ) {
		$archive = $checkpoint['archive_sha256'] ?? null; $index_hash = $checkpoint['index_sha256'] ?? null; $uuid = $checkpoint['report_uuid'] ?? null; $offset = $checkpoint['offset'] ?? null; $records = $checkpoint['records'] ?? null;
		if ( count( $checkpoint ) !== 9 || 3 !== ( $checkpoint['version'] ?? null ) || ! is_string( $archive ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive ) || ! is_string( $index_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $index_hash ) || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) || ! is_int( $offset ) || $offset < 0 || ! is_bool( $checkpoint['done'] ?? null ) || ! is_array( $records ) || ! array_is_list( $records ) || count( $records ) > 100 || ! is_array( $checkpoint['assignments'] ?? null ) || ! array_is_list( $checkpoint['assignments'] ) || count( $checkpoint['assignments'] ) > 1000 || ! array_key_exists( 'report', $checkpoint ) || ( null !== $checkpoint['report'] && ( ! is_array( $checkpoint['report'] ) || ! is_string( $checkpoint['report']['uuid'] ?? null ) || 0 !== strcasecmp( $uuid, $checkpoint['report']['uuid'] ) ) ) || ( 0 === $offset && ( $records || $checkpoint['assignments'] || null !== $checkpoint['report'] ) ) ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Fortschritt der Archivsuche ist ungültig oder stammt aus einer älteren Version. Starten Sie die Suche erneut.' );
		if ( $checkpoint['done'] ) return self::error( 'already_done', 'Die Fotosuche ist bereits abgeschlossen. Verwenden Sie ihren gespeicherten vollständigen Stand.' );
		$index = ( new Portable_Index_Stage() )->stage( $job_uuid, $archive_path, $archive ); if ( is_wp_error( $index ) ) return $index;
		if ( ! hash_equals( $index_hash, $index['sha256'] ) ) return self::error( 'index_changed', 'Der geprüfte Archivindex stimmt nicht mit dem gespeicherten Fortschritt überein.' );
		$stream = fopen( $index['path'], 'rb' ); if ( false === $stream ) return self::error( 'index_open', 'Der geprüfte Archivindex konnte nicht geöffnet werden.' );
		$zip = new ZipArchive(); if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) { fclose( $stream ); return self::error( 'archive_open', 'Das geprüfte Archiv konnte nicht geöffnet werden.' ); }
		try { $page = ( new Archive_Report_Media_Scan() )->next( $zip, $stream, $offset, $uuid ); } finally { $zip->close(); fclose( $stream ); }
		if ( is_wp_error( $page ) ) return $page;
		$after = is_link( $archive_path ) ? false : hash_file( 'sha256', $archive_path ); $index_after = is_link( $index['path'] ) ? false : hash_file( 'sha256', $index['path'] );
		if ( ! is_string( $after ) || ! hash_equals( $archive, $after ) || ! is_string( $index_after ) || ! hash_equals( $index_hash, $index_after ) ) return self::error( 'archive_changed', 'Das Archiv oder sein Index wurde während der Fotosuche geändert. Starten Sie die Suche erneut.' );
		if ( count( $page['reports'] ) > 1 || ( $page['reports'] && null !== $checkpoint['report'] ) ) return self::error( 'report_duplicate', 'Der Einsatz kommt im Archiv mehrfach mit derselben UUID vor. Die Suche wurde gestoppt.' );
		if ( $page['reports'] ) $checkpoint['report'] = $page['reports'][0];
		if ( $page['done'] && null === $checkpoint['report'] ) return self::error( 'report_missing', 'Der Einsatz wurde im geprüften Archiv nicht gefunden. Es wurde keine Wiederherstellung begonnen.' );
		$all = array_merge( $records, $page['records'] ); if ( count( $all ) > 100 ) return self::error( 'too_many', 'Der Einsatz enthält mehr als 100 archivierte Fotos. Die Vorbereitung wurde ohne Auslassen von Fotos gestoppt.' );
		$seen = array(); foreach ( $all as $row ) { $id = is_array( $row ) ? ( $row['uuid'] ?? null ) : null; $report = is_array( $row ) && is_array( $row['data'] ?? null ) ? ( $row['data']['report_uuid'] ?? null ) : null; if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $id ) || ! is_string( $report ) || 0 !== strcasecmp( $uuid, $report ) || isset( $seen[strtolower( $id )] ) ) return self::error( 'duplicate_or_invalid', 'Die Fotosuche enthält eine doppelte oder widersprüchliche Fotoidentität. Es wurde kein Foto ausgelassen.' ); $seen[strtolower( $id )] = true; }
		$assignments = array_merge( $checkpoint['assignments'], $page['assignments'] );
		if ( count( $assignments ) > 1000 ) return self::error( 'assignments_too_many', 'Der Einsatz enthält mehr als 1000 Teilnehmerzuordnungen. Die Suche wurde ohne Auslassen von Zuordnungen gestoppt.' );
		$seen = array(); $people = array();
		foreach ( $assignments as $row ) {
			$id = $row['uuid'] ?? null; $data = $row['data'] ?? null; $person = is_array( $data ) ? ( $data['person_uuid'] ?? null ) : null; $report = is_array( $data ) ? ( $data['report_uuid'] ?? null ) : null;
			$pattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD';
			if ( ! is_string( $id ) || 1 !== preg_match( $pattern, $id ) || ! is_string( $person ) || 1 !== preg_match( $pattern, $person ) || ! is_string( $report ) || 0 !== strcasecmp( $uuid, $report ) || isset( $seen[strtolower( $id )] ) || isset( $people[strtolower( $person )] ) ) return self::error( 'assignments_invalid', 'Der Einsatz enthält doppelte oder ungültige Teilnehmerzuordnungen. Die Suche wurde gestoppt.' );
			$seen[strtolower( $id )] = true; $people[strtolower( $person )] = true;
		}
		$json = wp_json_encode( array( $all, $checkpoint['report'], $assignments ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); if ( ! is_string( $json ) || strlen( $json ) > 8388608 ) return self::error( 'checkpoint_too_large', 'Der gespeicherte Fortschritt der Archivsuche überschreitet 8 MiB oder enthält ungültiges UTF-8. Die Suche wurde gestoppt.' );
		$checkpoint['offset'] = $page['offset']; $checkpoint['done'] = $page['done']; $checkpoint['records'] = $all; $checkpoint['assignments'] = $assignments; return $checkpoint;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_collect_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
