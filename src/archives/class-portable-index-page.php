<?php
/** Reads a bounded page of descriptors from a previously verified ZIP index. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Portable_Index_Page {
	/**
	 * The caller must supply a seekable staged index bound to the verified archive.
	 *
	 * @return array{descriptors: array<int, array<string, mixed>>, offset: int, done: bool}|WP_Error
	 */
	public function read( $stream, int $offset, int $limit = 25 ) {
		if ( $offset < 0 || $limit < 1 || $limit > 25 ) return self::error( 'cursor_invalid', 'Die Position oder Portionsgröße des Archivindex ist ungültig.' );
		if ( ! is_resource( $stream ) || empty( stream_get_meta_data( $stream )['seekable'] ) ) return self::error( 'index_unavailable', 'Der vorbereitete Archivindex ist nicht lesbar oder unterstützt keine Positionierung.' );
			if ( $offset > 0 && ( 0 !== @fseek( $stream, $offset - 1 ) || "\n" !== fread( $stream, 1 ) ) ) return self::error( 'cursor_invalid', 'Der gespeicherte Archivindex-Stand liegt nicht an einer Zeilengrenze oder der Index unterstützt keine Positionierung. Der Plan wurde gestoppt.' );
			if ( 0 !== @fseek( $stream, $offset ) ) return self::error( 'seek_failed', 'Der vorbereitete Archivindex kann nicht an der gespeicherten Position fortgesetzt werden. Prüfen Sie den Dateispeicher.' );
			$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
			$budget = $memory_limit > 0 ? max( 0, intdiv( $memory_limit - memory_get_usage( true ), 4 ) ) : 268435456;
			$used = 0;
			$items = array();
			while ( count( $items ) < $limit ) {
				$remaining = min( 67108864, $budget - $used );
				if ( $remaining < 2 ) return self::error( 'memory_limit', 'Die Archivindex-Portion benötigt mehr Arbeitsspeicher als verfügbar. Erhöhen Sie das PHP-Speicherlimit.' );
				$line = fgets( $stream, $remaining + 1 );
				if ( false === $line ) {
					if ( ! feof( $stream ) ) return self::error( 'read_failed', 'Der Archivindex konnte nicht vollständig gelesen werden. Prüfen Sie die Archivdatei.' );
					return array( 'descriptors' => $items, 'offset' => $offset, 'done' => true );
				}
				if ( ! str_ends_with( $line, "\n" ) ) return self::error( 'line_invalid', 'Eine Zeile im Archivindex ist unvollständig oder benötigt mehr Arbeitsspeicher als verfügbar.' );
				$item = json_decode( $line, true );
				if ( ! is_array( $item ) || ! is_string( $item['kind'] ?? null ) || ! is_string( $item['path'] ?? null ) || ! is_string( $item['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $item['sha256'] ) ) return self::error( 'descriptor_invalid', 'Ein Eintrag des Archivindex enthält ungültige Angaben. Der Plan wurde gestoppt.' );
				$used += strlen( $line );
				$offset += strlen( $line );
				$items[] = $item;
			}
			return array( 'descriptors' => $items, 'offset' => $offset, 'done' => false );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_index_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
