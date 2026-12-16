<?php
/** Reads a bounded index page and selects participant profiles by UUID. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_People_Scan {
	/**
	 * The caller must bind the ZIP and index to the same verified archive digest,
	 * persist every result and scan to the end before checking for missing UUIDs.
	 * @return array{offset:int,done:bool,people:array}|WP_Error
	 */
	public function next( ZipArchive $zip, $index_stream, int $offset, array $person_uuids ) {
		if ( ! array_is_list( $person_uuids ) || count( $person_uuids ) > 1000 ) return self::error( 'input', 'Die Teilnehmerliste für die Archivsuche ist ungültig oder enthält mehr als 1000 Personen.' );
		$wanted = array();
		foreach ( $person_uuids as $uuid ) {
			if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || isset( $wanted[strtolower( $uuid )] ) ) return self::error( 'input', 'Die Teilnehmerliste für die Archivsuche enthält eine ungültige oder doppelte dauerhafte ID.' );
			$wanted[strtolower( $uuid )] = true;
		}
		$page = ( new Portable_Index_Page() )->read( $index_stream, $offset, 1 ); if ( is_wp_error( $page ) ) return $page;
		$matches = array();
		foreach ( $page['descriptors'] as $descriptor ) {
			if ( 'people' !== $descriptor['kind'] ) continue;
			$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor ); if ( is_wp_error( $records ) ) return $records;
			if ( count( $records ) > 25 ) return self::error( 'part_too_large', 'Eine Teilnehmerportion enthält mehr als 25 Datensätze. Die Archivsuche wurde gestoppt.' );
			foreach ( $records as $record ) if ( isset( $wanted[strtolower( $record['uuid'] )] ) ) $matches[] = $record;
		}
		return array( 'offset' => $page['offset'], 'done' => $page['done'], 'people' => $matches );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_people_scan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
