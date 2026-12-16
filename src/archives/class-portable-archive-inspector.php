<?php
/**
 * Streaming integrity inspection for the new portable archive format.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Portable_Archive_Inspector {
	private const MAX_ENTRIES = 100000;
	private const MAX_TOTAL_BYTES = 21474836480;
	private const MAX_LINE_BYTES = 67108864;
	private const RECORD_KINDS = array( 'reports', 'categories', 'people', 'assignments', 'organizations', 'media_records', 'settings' );

	/** @return array<string, mixed>|WP_Error */
	public static function inspect( string $file ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::CHECKCONS ) ) {
			return self::error( 'invalid_zip', 'Das neue ZIP-Archiv kann nicht geöffnet werden. Prüfen Sie die Datei und laden Sie sie erneut hoch.' );
		}
		try {
			$entries = self::entries( $zip );
			if ( is_wp_error( $entries ) ) {
				return $entries;
			}
			$manifest_stat = $entries['files']['manifest.json'] ?? null;
			if ( ! is_array( $manifest_stat ) || $manifest_stat['size'] < 2 || $manifest_stat['size'] > self::memory_budget() ) {
				return self::error( 'manifest_unavailable', 'Das Manifest fehlt oder benötigt mehr Arbeitsspeicher, als PHP für eine sichere Prüfung bereitstellen kann.' );
			}
			$raw = $zip->getFromName( 'manifest.json' );
			$manifest = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$index = is_array( $manifest ) ? ( $manifest['index'] ?? null ) : null;
			$expected_counts = $manifest['counts'] ?? null;
			$version = $manifest['format_version'] ?? null;
			$record_kinds = in_array( $version, array( 4, 5 ), true ) ? array_merge( self::RECORD_KINDS, array( 'number_reservations' ) ) : self::RECORD_KINDS;
			if ( 5 === $version ) $record_kinds[] = 'comments';
			$kinds = array_merge( $record_kinds, array( 'media_files' ) );
			if ( ! is_array( $manifest ) || ! in_array( $version, array( 3, 4, 5 ), true ) || 'feuer-einsatz' !== ( $manifest['format'] ?? null ) || ! is_array( $index ) || 'index.ndjson' !== ( $index['path'] ?? null ) || ! self::checksum( $index['sha256'] ?? null ) || ! is_int( $index['count'] ?? null ) || $index['count'] < 0 || ! isset( $entries['files']['index.ndjson'] ) || ! is_array( $expected_counts ) || count( $expected_counts ) !== count( $kinds ) || array_diff( $kinds, array_keys( $expected_counts ) ) || array_filter( $expected_counts, static fn( $value ): bool => ! is_int( $value ) || $value < 0 ) ) {
				return self::error( 'manifest_invalid', 'Das Manifest des neuen Archivs enthält keine gültige Formatversion oder keinen gültigen Datenindex.' );
			}
			$stream = $zip->getStream( 'index.ndjson' );
			if ( false === $stream ) {
				return self::error( 'index_unavailable', 'Der Datenindex des Archivs kann nicht gelesen werden.' );
			}
			$hash = hash_init( 'sha256' );
			$referenced = array( 'manifest.json' => true, 'index.ndjson' => true );
			$counts = array_fill_keys( $kinds, 0 );
			$line_count = 0;
			try {
				while ( ! feof( $stream ) ) {
					$line = fgets( $stream, self::MAX_LINE_BYTES + 1 );
					if ( false === $line ) {
						if ( ! feof( $stream ) ) return self::error( 'index_read_failed', 'Der Archivindex konnte nicht vollständig gelesen werden. Prüfen Sie die Archivdatei und den Dateispeicher.' );
						break;
					}
					if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_LINE_BYTES ) {
						return self::error( 'index_line_invalid', 'Eine Zeile im Archivindex ist unvollständig oder zu groß.' );
					}
					hash_update( $hash, $line );
					$descriptor = json_decode( $line, true );
					if ( ! is_array( $descriptor ) || ! self::checksum( $descriptor['sha256'] ?? null ) || ! is_string( $descriptor['path'] ?? null ) || ! isset( $entries['files'][ $descriptor['path'] ] ) || isset( $referenced[ $descriptor['path'] ] ) ) {
						return self::error( 'index_entry_invalid', 'Ein Indexeintrag hat einen ungültigen oder doppelt verwendeten Dateipfad beziehungsweise eine ungültige SHA-256-Prüfsumme.' );
					}
					$path = $descriptor['path'];
					$kind = $descriptor['kind'] ?? null;
					if ( in_array( $kind, $record_kinds, true ) && preg_match( '#^records/[a-z_]+/[0-9]{6}\.ndjson$#D', $path ) ) {
						if ( ! str_starts_with( $path, 'records/' . $kind . '/' ) || ! is_int( $descriptor['count'] ?? null ) || $descriptor['count'] < 0 ) {
							return self::error( 'record_descriptor_invalid', 'Eine Datensektion hat einen ungültigen Typ, Pfad oder Datensatzzähler.' );
						}
						$result = self::check_record_part( $zip, $path, $descriptor );
						$counts[ $kind ] = ( $counts[ $kind ] ?? 0 ) + ( is_int( $result ) ? $result : 0 );
					} elseif ( 'media' === $kind && preg_match( '#^media/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}/[A-Za-z0-9._-]+$#D', $path ) && is_int( $descriptor['size'] ?? null ) && $descriptor['size'] >= 0 ) {
						$result = self::check_media( $zip, $path, $descriptor );
						$counts['media_files'] = ( $counts['media_files'] ?? 0 ) + ( true === $result ? 1 : 0 );
					} else {
						return self::error( 'index_kind_invalid', 'Ein Indexeintrag hat einen unbekannten Typ oder einen unzulässigen Archivpfad.' );
					}
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$referenced[ $path ] = true;
					++$line_count;
				}
			} finally {
				fclose( $stream );
			}
			if ( $line_count !== $index['count'] || ! hash_equals( $index['sha256'], hash_final( $hash ) ) ) {
				return self::error( 'index_checksum', 'Anzahl oder SHA-256-Prüfsumme der Archivindexeinträge stimmt nicht.' );
			}
			if ( count( $referenced ) !== count( $entries['files'] ) ) {
				return self::error( 'unlisted_file', 'Das ZIP enthält Dateien, die im geprüften Archivindex nicht aufgeführt sind.' );
			}
			if ( $counts != $expected_counts ) {
				return self::error( 'counts_mismatch', 'Die geprüften Datensätze und Mediendateien stimmen nicht mit den vollständigen Zählern im Archivmanifest überein.' );
			}
			return array( 'format_version' => $version, 'source_plugin_version' => is_string( $manifest['plugin_version'] ?? null ) ? $manifest['plugin_version'] : '', 'counts' => $counts, 'entry_count' => $entries['entry_count'], 'uncompressed_bytes' => $entries['uncompressed_bytes'] );
		} finally {
			$zip->close();
		}
	}

	/** @return array<string, mixed>|WP_Error */
	private static function entries( ZipArchive $zip ) {
		if ( $zip->numFiles < 2 || $zip->numFiles > self::MAX_ENTRIES ) {
			return self::error( 'entry_count', 'Die Anzahl der Archivdateien ist ungültig oder überschreitet die sichere Obergrenze.' );
		}
		$files = array();
		$seen_paths = array();
		$total = 0;
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$stat = $zip->statIndex( $i );
			$name = is_array( $stat ) ? ( $stat['name'] ?? null ) : null;
			$canonical = is_string( $name ) ? rtrim( $name, '/' ) : '';
			$components = explode( '/', $canonical );
			if ( ! is_string( $name ) || '' === $canonical || str_starts_with( $name, '/' ) || str_contains( $name, '\\' ) || str_contains( $name, ':' ) || str_contains( $name, "\0" ) || in_array( '', $components, true ) || in_array( '.', $components, true ) || in_array( '..', $components, true ) || isset( $seen_paths[ $canonical ] ) ) {
				return self::error( 'entry_path', 'Ein Archivpfad ist unsicher oder doppelt vorhanden.' );
			}
			$seen_paths[ $canonical ] = true;
			$size = (int) ( $stat['size'] ?? -1 );
			$compressed = (int) ( $stat['comp_size'] ?? -1 );
			if ( $size < 0 || $compressed < 0 || $size > self::MAX_TOTAL_BYTES - $total || ( $size > 104857600 && $compressed * 1000 < $size ) ) {
				return self::error( 'entry_size', 'Das Archiv überschreitet die sicheren Größen- oder Kompressionsgrenzen.' );
			}
			$total += $size;
			$opsys = 0;
			$attributes = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attributes ) && 3 === $opsys && 0xa000 === ( ( $attributes >> 16 ) & 0xf000 ) ) {
				return self::error( 'entry_symlink', 'Symbolische Links sind im Archiv nicht erlaubt.' );
			}
			if ( ! str_ends_with( $name, '/' ) ) {
				$files[ $name ] = $stat;
			}
		}
		return array( 'files' => $files, 'entry_count' => $zip->numFiles, 'uncompressed_bytes' => $total );
	}

	/** @return int|WP_Error */
	private static function check_record_part( ZipArchive $zip, string $path, array $descriptor ) {
		$stream = $zip->getStream( $path );
		if ( false === $stream ) {
			return self::path_error( 'part_unavailable', 'Die Archivportion %s kann nicht geöffnet werden.', $path );
		}
		$hash = hash_init( 'sha256' );
		$count = 0;
		try {
			while ( ! feof( $stream ) ) {
				$line = fgets( $stream, self::MAX_LINE_BYTES + 1 );
				if ( false === $line ) {
					if ( ! feof( $stream ) ) return self::path_error( 'record_read_failed', 'Die Archivportion %s konnte nicht vollständig gelesen werden. Prüfen Sie die Archivdatei und den Dateispeicher.', $path );
					break;
				}
				if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_LINE_BYTES ) {
					return self::path_error( 'record_line_invalid', 'Ein Datensatz in der Archivportion %s ist unvollständig oder zu groß.', $path );
				}
				hash_update( $hash, $line );
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || ! is_string( $row['uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $row['uuid'] ) || ! is_array( $row['data'] ?? null ) ) {
					return self::path_error( 'record_invalid', 'Die Archivportion %s enthält einen Datensatz ohne gültige UUID oder Datenobjekt.', $path );
				}
				++$count;
			}
		} finally {
			fclose( $stream );
		}
		return $count === $descriptor['count'] && hash_equals( $descriptor['sha256'], hash_final( $hash ) ) ? $count : self::path_error( 'record_checksum', 'Anzahl oder SHA-256-Prüfsumme der Archivportion %s stimmt nicht.', $path );
	}

	/** @return true|WP_Error */
	private static function check_media( ZipArchive $zip, string $path, array $descriptor ) {
		$stream = $zip->getStream( $path );
		if ( false === $stream ) {
			return self::path_error( 'media_unavailable', 'Die Mediendatei %s im Archiv kann nicht geöffnet werden.', $path );
		}
		$hash = hash_init( 'sha256' );
		$bytes = 0;
		try {
			while ( ! feof( $stream ) ) {
				$chunk = fread( $stream, 65536 );
				if ( false === $chunk || ( '' === $chunk && ! feof( $stream ) ) ) {
					return self::path_error( 'media_read', 'Die Mediendatei %s im Archiv konnte nicht vollständig gelesen werden.', $path );
				}
				$bytes += strlen( $chunk );
				hash_update( $hash, $chunk );
			}
		} finally {
			fclose( $stream );
		}
		return $bytes === $descriptor['size'] && hash_equals( $descriptor['sha256'], hash_final( $hash ) ) ? true : self::path_error( 'media_checksum', 'Größe oder SHA-256-Prüfsumme der Mediendatei %s stimmt nicht.', $path );
	}

	private static function path_error( string $code, string $message, string $path ): WP_Error {
		return new WP_Error( 'feuer_einsatz_portable_archive_' . $code, sprintf( __( $message, 'feuer-einsatz' ), $path ) );
	}

	private static function checksum( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $value );
	}

	private static function memory_budget(): int {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		$unit = strtolower( substr( $limit, -1 ) );
		$value = (int) $limit;
		if ( 'g' === $unit ) {
			$value *= 1073741824;
		} elseif ( 'm' === $unit ) {
			$value *= 1048576;
		} elseif ( 'k' === $unit ) {
			$value *= 1024;
		}
		return $value < 0 ? 536870912 : max( 1048576, intdiv( max( 0, $value - memory_get_usage( true ) ), 4 ) );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_portable_archive_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
