<?php
/** Reads one checked archive-index page to find a report's photo records. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Report_Media_Scan {
	/**
	 * The job owner must bind the seekable index and open ZIP to the same
	 * verified archive digest, retain each page and run until done is true.
	 * @return array{offset:int,done:bool,records:array,reports:array}|WP_Error
	 */
	public function next( ZipArchive $zip, $index_stream, int $offset, string $report_uuid ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $report_uuid ) ) return self::error( 'report_invalid', 'Die dauerhafte Einsatz-ID für die Suche nach Archivfotos ist ungültig.' );
		$page = ( new Portable_Index_Page() )->read( $index_stream, $offset, 1 );
		if ( is_wp_error( $page ) ) return $page;
		$matches = array(); $reports = array(); $assignments = array();
		foreach ( $page['descriptors'] as $descriptor ) {
			if ( ! in_array( $descriptor['kind'], array( 'media_records', 'reports', 'assignments' ), true ) ) continue;
			$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
			if ( is_wp_error( $records ) ) return $records;
			if ( count( $records ) > 25 ) return self::error( 'part_too_large', 'Eine Fotoportion enthält mehr als 25 Datensätze. Die Suche wurde gestoppt.' );
			foreach ( $records as $record ) {
				if ( 'reports' === $descriptor['kind'] ) { if ( 0 === strcasecmp( $report_uuid, $record['uuid'] ) ) $reports[] = $record; continue; }
				$source = $record['data']['report_uuid'] ?? null;
				if ( ! is_string( $source ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $source ) ) return self::error( 'record_invalid', 'Ein archiviertes Foto oder eine Teilnehmerzuordnung enthält keine gültige Einsatz-UUID. Die Suche wurde gestoppt.' );
				if ( 0 === strcasecmp( $report_uuid, $source ) ) {
					if ( 'assignments' === $descriptor['kind'] ) $assignments[] = $record;
					else $matches[] = $record;
				}
			}
		}
		return array( 'offset' => $page['offset'], 'done' => $page['done'], 'records' => $matches, 'reports' => $reports, 'assignments' => $assignments );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_report_media_scan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
