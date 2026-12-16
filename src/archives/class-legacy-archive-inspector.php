<?php
/**
 * Read-only structural inspection of legacy Einsatzberichte archives.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks the old archive envelope without writing site data or extracting files.
 */
final class Legacy_Archive_Inspector {
	private const MAX_ENTRIES = 100000;
	private const MAX_TOTAL_BYTES = 21474836480;
	private const MAX_RECORD_BYTES = 67108864;

	private const SECTIONS = array(
		'reports',
		'options',
		'transients',
		'comments',
		'terms',
		'keyword_terms',
		'attachments',
		'participants',
		'stats',
		'statistics_cache',
		'organizations',
		'logs',
	);

	/**
	 * Inspects a local archive without extracting it.
	 *
	 * @param string $file Absolute path to a ZIP file.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function inspect( string $file ) {
		$path = realpath( $file );

		if ( false === $path || ! is_file( $path ) || ! class_exists( ZipArchive::class ) ) {
			return self::error( 'unavailable', 'Das Archiv oder die ZIP-Erweiterung ist nicht verfügbar.' );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $path, ZipArchive::CHECKCONS ) ) {
			return self::error( 'invalid_zip', 'Das ZIP-Archiv kann nicht geöffnet werden.' );
		}

		try {
			$entry_check = self::check_entries( $zip );

			if ( is_wp_error( $entry_check ) ) {
				return $entry_check;
			}

			$manifest_entry = $zip->statName( 'manifest.json' );

			if ( ! $manifest_entry ) {
				return self::error( 'manifest_missing', 'manifest.json fehlt im Archiv.' );
			}

			$memory_budget = self::manifest_memory_budget();

			if ( (int) $manifest_entry['size'] < 2 || (int) $manifest_entry['size'] > $memory_budget ) {
				return self::error( 'manifest_memory', 'manifest.json ist für das aktuelle PHP-Speicherlimit zu groß.' );
			}

			$raw      = $zip->getFromName( 'manifest.json' );
			$manifest = is_string( $raw ) ? json_decode( $raw, true ) : null;

			if ( ! is_array( $manifest ) ) {
				return self::error( 'manifest_invalid', 'manifest.json ist ungültig.' );
			}

			$version = $manifest['manifest_version'] ?? 1;

			if ( 1 === $version ) {
				if ( ! isset( $manifest['reports'], $manifest['options'] ) || ! is_array( $manifest['reports'] ) || ! is_array( $manifest['options'] ) ) {
					return self::error( 'manifest_invalid', 'Das alte Manifest enthält keine gültigen Berichte oder Einstellungen.' );
				}

				$counts = array( 'reports' => count( $manifest['reports'] ) );
			} elseif ( 2 === $version ) {
				$counts = self::check_records( $zip, $manifest );

				if ( is_wp_error( $counts ) ) {
					return $counts;
				}
			} else {
				return self::error( 'format_unsupported', 'Die Archivformat-Version wird nicht unterstützt.' );
			}

			return array(
				'format_version'       => $version,
				'source_plugin_version' => is_string( $manifest['plugin']['version'] ?? null ) ? $manifest['plugin']['version'] : '',
				'counts'               => $counts,
				'entry_count'          => $entry_check['entry_count'],
				'uncompressed_bytes'   => $entry_check['uncompressed_bytes'],
			);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Rejects paths, duplicates, links and excessive expansion before parsing.
	 *
	 * @param ZipArchive $zip Open ZIP archive.
	 * @return array<string, int>|WP_Error
	 */
	private static function check_entries( ZipArchive $zip ) {
		if ( $zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES ) {
			return self::error( 'entry_count', 'Die Anzahl der Archivdateien ist ungültig.' );
		}

		$seen  = array();
		$total = 0;

		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$entry = $zip->statIndex( $index );
			$name  = is_array( $entry ) ? ( $entry['name'] ?? '' ) : '';

			if ( ! is_string( $name ) || '' === $name || isset( $seen[ $name ] ) || self::unsafe_name( $name ) ) {
				return self::error( 'entry_path', 'Ein Archivpfad ist unsicher oder doppelt vorhanden.' );
			}

			$seen[ $name ] = true;
			$size          = (int) ( $entry['size'] ?? -1 );
			$compressed    = (int) ( $entry['comp_size'] ?? -1 );

			if ( $size < 0 || $compressed < 0 || $size > self::MAX_TOTAL_BYTES - $total || ( $size > 104857600 && $compressed * 1000 < $size ) ) {
				return self::error( 'entry_size', 'Das Archiv überschreitet die sicheren Größen- oder Kompressionsgrenzen.' );
			}

			$total += $size;

			$opsys = 0;
			$attributes = 0;

			if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes ) && 3 === $opsys && 0xa000 === ( ( $attributes >> 16 ) & 0xf000 ) ) {
				return self::error( 'entry_symlink', 'Symbolische Links sind im Archiv nicht erlaubt.' );
			}
			if ( str_ends_with( $name, '/' ) ) {
				continue;
			}
			$stream = $zip->getStream( $name );
			if ( false === $stream ) {
				return self::error( 'entry_read', 'Eine Archivdatei konnte nicht zum Prüfen geöffnet werden.' );
			}
			$crc = hash_init( 'crc32b' );
			$read_bytes = 0;
			try {
				while ( ! feof( $stream ) ) {
					$chunk = fread( $stream, 65536 );
					if ( false === $chunk || ( '' === $chunk && ! feof( $stream ) ) ) {
						return self::error( 'entry_read', 'Eine Archivdatei konnte nicht vollständig gelesen werden.' );
					}
					$read_bytes += strlen( $chunk );
					hash_update( $crc, $chunk );
				}
			} finally {
				fclose( $stream );
			}
			if ( $read_bytes !== $size || ! hash_equals( sprintf( '%08x', (int) ( $entry['crc'] ?? -1 ) ), hash_final( $crc ) ) ) {
				return self::error( 'entry_checksum', 'Größe oder CRC-Prüfsumme einer Archivdatei stimmt nicht. Das ZIP ist beschädigt.' );
			}
		}

		return array(
			'entry_count'        => $zip->numFiles,
			'uncompressed_bytes' => $total,
		);
	}

	/**
	 * Checks the complete set of version 2 record sections.
	 *
	 * @param ZipArchive           $zip Open ZIP archive.
	 * @param array<string, mixed> $manifest Parsed manifest.
	 * @return array<string, int>|WP_Error
	 */
	private static function check_records( ZipArchive $zip, array $manifest ) {
		if ( ! isset( $manifest['records'] ) || ! is_array( $manifest['records'] ) ) {
			return self::error( 'records_missing', 'Die Datensektionen fehlen.' );
		}

		$counts = array();

		foreach ( self::SECTIONS as $section ) {
			$descriptor = $manifest['records'][ $section ] ?? null;
			$expected   = 'records/' . $section . '.ndjson';

			if ( ! is_array( $descriptor ) || $expected !== ( $descriptor['path'] ?? null ) || ! is_int( $descriptor['count'] ?? null ) || $descriptor['count'] < 0 || ! is_string( $descriptor['sha256'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $descriptor['sha256'] ) ) {
				return new WP_Error( 'feuer_einsatz_archive_records_invalid', sprintf( __( 'Die Beschreibung der Archivsektion %s ist ungültig. Pfad, Anzahl oder SHA-256-Prüfsumme fehlen oder haben ein falsches Format.', 'feuer-einsatz' ), $section ) );
			}

			$stream = $zip->getStream( $expected );

			if ( false === $stream ) {
				return new WP_Error( 'feuer_einsatz_archive_records_missing', sprintf( __( 'Die Archivsektion %s fehlt im ZIP oder kann nicht geöffnet werden.', 'feuer-einsatz' ), $section ) );
			}

			$hash  = hash_init( 'sha256' );
			$count = 0;

			try {
				while ( ! feof( $stream ) ) {
					$line = fgets( $stream, self::MAX_RECORD_BYTES + 1 );

					if ( false === $line ) {
						break;
					}

					hash_update( $hash, $line );

					if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_RECORD_BYTES ) {
						return new WP_Error( 'feuer_einsatz_archive_record_size', sprintf( __( 'Datensatz %1$d in der Archivsektion %2$s ist unvollständig oder überschreitet die zulässige Größe. Die Prüfung wurde gestoppt.', 'feuer-einsatz' ), $count + 1, $section ) );
					}

					$row = json_decode( $line, true );

					if ( ! is_array( $row ) || ! isset( $row['key'] ) || ( ! is_string( $row['key'] ) && ! is_int( $row['key'] ) ) || ! array_key_exists( 'value', $row ) ) {
						return new WP_Error( 'feuer_einsatz_archive_record_invalid', sprintf( __( 'Datensatz %1$d in der Archivsektion %2$s besitzt keinen gültigen Schlüssel oder Wert. Der Archivinhalt wurde nicht zur Wiederherstellung freigegeben.', 'feuer-einsatz' ), $count + 1, $section ) );
					}

					++$count;
				}
			} finally {
				fclose( $stream );
			}

			if ( $count !== $descriptor['count'] || ! hash_equals( $descriptor['sha256'], hash_final( $hash ) ) ) {
				return new WP_Error( 'feuer_einsatz_archive_record_checksum', sprintf( __( 'Anzahl oder SHA-256-Prüfsumme der Archivsektion %1$s stimmt nicht mit dem Manifest überein (gelesen: %2$d, erwartet: %3$d). Das Archiv darf nicht wiederhergestellt werden.', 'feuer-einsatz' ), $section, $count, $descriptor['count'] ) );
			}

			$counts[ $section ] = $count;
		}

		return $counts;
	}

	/**
	 * Rejects absolute and parent paths independent of the host OS.
	 *
	 * @param string $name ZIP entry name.
	 * @return bool
	 */
	private static function unsafe_name( string $name ): bool {
		return str_starts_with( $name, '/' ) || str_contains( $name, '\\' ) || str_contains( $name, ':' ) || str_contains( $name, "\0" ) || in_array( '..', explode( '/', $name ), true );
	}

	/**
	 * Derives a manifest limit from available PHP memory.
	 *
	 * @return int
	 */
	private static function manifest_memory_budget(): int {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		$unit  = strtolower( substr( $limit, -1 ) );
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

	/**
	 * Creates a safe, non-sensitive error.
	 *
	 * @param string $code Error suffix.
	 * @param string $message German user message.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
