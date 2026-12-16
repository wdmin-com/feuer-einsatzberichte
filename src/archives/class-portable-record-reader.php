<?php
/** Reads and verifies one bounded record part for an import plan. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Portable_Record_Reader {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function read_part( ZipArchive $zip, array $descriptor ) {
		$kind = $descriptor['kind'] ?? null;
		$path = $descriptor['path'] ?? null;
		$count = $descriptor['count'] ?? null;
		$hash = $descriptor['sha256'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, Archive_Part_Store::KINDS, true ) || ! is_string( $path ) || ! preg_match( '#^records/' . preg_quote( $kind, '#' ) . '/[0-9]{6}\.ndjson$#D', $path ) || ! is_int( $count ) || $count < 0 || ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) {
			return self::error( 'descriptor_invalid', 'Der Archivindex enthält eine ungültige oder zu große Datenportion. Der Importplan wurde gestoppt.' );
		}
		$stream = $zip->getStream( $path );
		if ( false === $stream ) return self::error( 'part_missing', 'Eine Datenportion des Archivs kann nicht geöffnet werden. Prüfen Sie die Archivdatei.' );
		$rows = array();
		$context = hash_init( 'sha256' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$initial_memory = memory_get_usage( true );
		$budget = $limit > 0 ? max( 0, intdiv( $limit - memory_get_usage( true ), 4 ) ) : 268435456;
		$bytes = 0;
		try {
			while ( ! feof( $stream ) ) {
				if ( memory_get_usage( true ) - $initial_memory > $budget ) return self::error( 'memory_limit', 'Die Archivportion benötigt mehr Arbeitsspeicher als für die sichere Prüfung verfügbar ist. Erhöhen Sie das PHP-Speicherlimit oder verwenden Sie kleinere Archivportionen.' );
				$remaining = min( 67108864, $budget - $bytes );
				if ( $remaining < 2 ) {
					if ( false === fgetc( $stream ) && feof( $stream ) ) break;
					return self::error( 'memory_limit', 'Die Archivportion benötigt mehr Arbeitsspeicher als für die sichere Prüfung verfügbar ist. Erhöhen Sie das PHP-Speicherlimit oder verwenden Sie kleinere Archivportionen.' );
				}
				$line = fgets( $stream, $remaining + 1 );
				if ( false === $line ) {
					if ( ! feof( $stream ) ) return self::error( 'part_read_failed', 'Die Archivportion konnte nicht vollständig gelesen werden. Prüfen Sie die Archivdatei und den Dateispeicher.' );
					break;
				}
				if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > 67108864 || count( $rows ) >= $count ) return self::error( 'part_invalid', 'Eine Archivportion ist unvollständig oder enthält mehr Datensätze als im Archivindex angegeben.' );
				$bytes += strlen( $line );
				hash_update( $context, $line );
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || ! is_string( $row['uuid'] ?? null ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $row['uuid'] ) || ! is_array( $row['data'] ?? null ) ) return self::error( 'record_invalid', 'Ein archivierter Datensatz besitzt keine gültige UUID oder Datenstruktur.' );
				$rows[] = $row;
			}
		} finally {
			fclose( $stream );
		}
		return count( $rows ) === $count && hash_equals( $hash, hash_final( $context ) ) ? $rows : self::error( 'checksum_mismatch', 'Anzahl oder SHA-256-Prüfsumme einer Archivportion stimmt nicht. Der Importplan wurde gestoppt.' );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_reader_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
