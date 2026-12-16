<?php
/** Read-only pages from the original plugin's archive formats. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Record_Reader {
	private const SECTIONS = array( 'reports', 'options', 'transients', 'comments', 'terms', 'keyword_terms', 'attachments', 'participants', 'stats', 'statistics_cache', 'organizations', 'logs' );

	/**
	 * Returns rows as key/value pairs, retaining numeric and string keys.
	 * The caller must bind the open ZIP and manifest to the same inspected
	 * archive digest. Results are provisional and must not mutate site data.
	 * Version 2 is scanned fully on every page to verify the section digest;
	 * a staged, seekable index is required before using this for large restores.
	 * @return array{records:array,offset:int,done:bool}|WP_Error
	 */
	public function read_page( ZipArchive $zip, array $manifest, string $section, int $offset, int $limit = 25 ) {
		if ( ! in_array( $section, self::SECTIONS, true ) || $offset < 0 || $limit < 1 || $limit > 25 ) return self::error( 'arguments', 'Archivsektion, Startposition oder Portionsgröße ist ungültig.' );
		$version = $manifest['manifest_version'] ?? 1;
		if ( 1 === $version ) {
			$source = $manifest[ $section ] ?? ( $manifest['tables'][ $section ] ?? array() );
			if ( ! is_array( $source ) ) return self::error( 'section_invalid', 'Die angeforderte Datensektion im alten Manifest ist ungültig.' );
			$count = count( $source );
			if ( $offset > $count ) return self::error( 'offset', 'Die Startposition liegt hinter dem Ende der Archivsektion.' );
			$records = array(); $index = 0;
			foreach ( $source as $key => $value ) {
				if ( $index >= $offset && count( $records ) < $limit ) $records[] = array( 'key' => $key, 'value' => $value );
				++$index;
			}
			$next = $offset + count( $records );
			return array( 'records' => $records, 'offset' => $next, 'done' => $next === $count );
		}
		if ( 2 !== $version ) return self::error( 'version', 'Das alte Archivformat wird für die Datenausgabe nicht unterstützt.' );
		$descriptor = $manifest['records'][ $section ] ?? null;
		$path = 'records/' . $section . '.ndjson';
		if ( ! is_array( $descriptor ) || $path !== ( $descriptor['path'] ?? null ) || ! is_int( $descriptor['count'] ?? null ) || $descriptor['count'] < 0 || ! is_string( $descriptor['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $descriptor['sha256'] ) ) return self::error( 'descriptor', 'Die Beschreibung der angeforderten Archivsektion ist ungültig.' );
		if ( $offset > $descriptor['count'] ) return self::error( 'offset', 'Die Startposition liegt hinter dem Ende der Archivsektion.' );
		$stream = $zip->getStream( $path );
		if ( false === $stream ) return self::error( 'missing', 'Die angeforderte Archivsektion kann nicht geöffnet werden.' );
		$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$budget = $memory_limit > 0 ? min( 67108864, max( 0, intdiv( $memory_limit - memory_get_usage( true ), 8 ) ) ) : 67108864;
		$bytes = 0; $count = 0; $records = array(); $hash = hash_init( 'sha256' );
		try {
			while ( ! feof( $stream ) ) {
				$remaining = $budget - $bytes;
				if ( $remaining < 2 ) return self::error( 'memory', 'Für die angeforderte Archivportion ist nicht genügend PHP-Arbeitsspeicher verfügbar. Reduzieren Sie die Portionsgröße oder erhöhen Sie das Speicherlimit.' );
				$line = fgets( $stream, $remaining + 1 );
				if ( false === $line ) {
					if ( ! feof( $stream ) ) return self::error( 'read', 'Die Archivsektion konnte nicht vollständig gelesen werden.' );
					break;
				}
				if ( ! str_ends_with( $line, "\n" ) ) return self::error( 'record_size', 'Ein Datensatz ist unvollständig oder für das verfügbare PHP-Speicherlimit zu groß.' );
				hash_update( $hash, $line );
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || ! isset( $row['key'] ) || ( ! is_string( $row['key'] ) && ! is_int( $row['key'] ) ) || ! array_key_exists( 'value', $row ) ) return self::error( 'record', 'Ein Datensatz der angeforderten Archivsektion besitzt keinen gültigen Schlüssel oder Wert.' );
				if ( $count >= $offset && count( $records ) < $limit ) { $records[] = array( 'key' => $row['key'], 'value' => $row['value'] ); $bytes += strlen( $line ); }
				++$count;
			}
		} finally { fclose( $stream ); }
		if ( $count !== $descriptor['count'] || ! hash_equals( $descriptor['sha256'], hash_final( $hash ) ) ) return self::error( 'checksum', 'Die Anzahl oder SHA-256-Prüfsumme der Archivsektion stimmt nicht mit dem Manifest überein. Es wurden keine Datensätze freigegeben.' );
		$next = $offset + count( $records );
		return array( 'records' => $records, 'offset' => $next, 'done' => $next === $count );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_reader_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
