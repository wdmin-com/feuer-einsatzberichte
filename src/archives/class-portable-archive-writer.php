<?php
/**
 * Packages already prepared immutable archive parts into an atomic ZIP.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Portable_Archive_Writer {
	private const RECORD_KINDS = array( 'reports', 'categories', 'people', 'assignments', 'organizations', 'media_records', 'settings', 'number_reservations', 'comments' );

	/**
	 * @param string   $work_directory Existing private directory containing prepared parts.
	 * @param string   $basename New ZIP basename, never overwriting an existing archive.
	 * @param iterable $parts Arrays with kind, path, source and count for record parts.
	 * @param array<string, int> $expected_counts Counts captured by the export job for every section.
	 * @return array<string, mixed>|WP_Error
	 */
	public function package( string $work_directory, string $basename, iterable $parts, array $expected_counts ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'forbidden', 'Sie dürfen keine Archive erstellen.' );
		}
		return $this->package_internal( $work_directory, $basename, $parts, $expected_counts );
	}

	/** A claimed background job has already passed the administrator check at queue time. */
	public function package_for_job( string $work_directory, string $basename, iterable $parts, array $expected_counts, callable $before_publish ) {
		return $this->package_internal( $work_directory, $basename, $parts, $expected_counts, $before_publish );
	}

	/** @return array<string, mixed>|WP_Error */
	private function package_internal( string $work_directory, string $basename, iterable $parts, array $expected_counts, ?callable $before_publish = null ) {
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$work = realpath( $work_directory );
		$root_normalized = rtrim( wp_normalize_path( $root ), '/' );
		$work_normalized = false === $work ? '' : wp_normalize_path( $work );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$root_normalized = strtolower( $root_normalized );
			$work_normalized = strtolower( $work_normalized );
		}
		if ( false === $work || ! is_dir( $work ) || ! str_starts_with( $work_normalized, $root_normalized . '/' ) || is_link( $work_directory ) ) {
			return self::error( 'work_directory_unsafe', 'Das Archiv-Arbeitsverzeichnis liegt nicht unter dem geschützten Archivordner oder ist ein symbolischer Link.' );
		}
		if ( strlen( $basename ) > 191 || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip$/iD', $basename ) || str_contains( $basename, '..' ) ) {
			return self::error( 'name_invalid', 'Der neue Archivname ist ungültig. Verwenden Sie einen eindeutigen ZIP-Dateinamen aus Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich.' );
		}
		$version = array_key_exists( 'comments', $expected_counts ) ? 5 : 4;
		$record_kinds = 5 === $version ? self::RECORD_KINDS : array_values( array_diff( self::RECORD_KINDS, array( 'comments' ) ) );
		$kinds = array_merge( $record_kinds, array( 'media_files' ) );
		if ( count( $expected_counts ) !== count( $kinds ) || array_diff( $kinds, array_keys( $expected_counts ) ) || array_filter( $expected_counts, static fn( $value ): bool => ! is_int( $value ) || $value < 0 ) ) {
			return self::error( 'counts_invalid', 'Der Export hat keine vollständigen, nichtnegativen Zähler für alle Daten- und Mediasektionen geliefert. Das Archiv wird nicht erstellt.' );
		}
		$destination = $root . DIRECTORY_SEPARATOR . $basename;
		if ( file_exists( $destination ) || is_link( $destination ) ) {
			return self::error( 'exists', 'Ein Archiv mit diesem Namen ist bereits vorhanden. Wählen Sie einen neuen Namen; vorhandene ZIP-Dateien werden niemals überschrieben.' );
		}
		$token = bin2hex( random_bytes( 12 ) );
		$partial = $root . DIRECTORY_SEPARATOR . '.building-' . $token . '.partial';
		$index_path = $work . DIRECTORY_SEPARATOR . 'index-' . $token . '.ndjson';
		$index = fopen( $index_path, 'xb' );
		if ( false === $index ) {
			return self::error( 'index_create_failed', 'Der private Archivindex konnte nicht angelegt werden. Prüfen Sie die Schreibrechte des Archiv-Arbeitsverzeichnisses.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $partial, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
			fclose( $index );
			unlink( $index_path );
			return self::error( 'zip_create_failed', 'Die temporäre ZIP-Datei konnte nicht angelegt werden. Prüfen Sie den freien Speicherplatz und die Dateisystemrechte.' );
		}
		$seen = array();
		$count = 0;
		$actual_counts = array_fill_keys( $kinds, 0 );
		$index_hash = hash_init( 'sha256' );
		$error = null;
		try {
			foreach ( $parts as $part ) {
				$descriptor = $this->descriptor( $work, $part );
				if ( is_wp_error( $descriptor ) ) {
					$error = $descriptor;
					break;
				}
				if ( isset( $seen[ $descriptor['path'] ] ) ) {
					$error = self::error( 'duplicate_part', 'Ein Archivpfad wurde mehrmals verwendet. Die ZIP-Erstellung wurde gestoppt.' );
					break;
				}
				$seen[ $descriptor['path'] ] = true;
				$source = $descriptor['source'];
				unset( $descriptor['source'] );
				$line = wp_json_encode( $descriptor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! is_string( $line ) || ! self::write_all( $index, $line . "\n" ) || ! $zip->addFile( $source, $descriptor['path'] ) ) {
					$error = self::error( 'part_write_failed', 'Ein Daten- oder Medienbestandteil konnte nicht vollständig in den Archivindex oder das ZIP geschrieben werden. Prüfen Sie freien Speicherplatz und Dateirechte.' );
					break;
				}
				hash_update( $index_hash, $line . "\n" );
				$counter = 'media' === $descriptor['kind'] ? 'media_files' : $descriptor['kind'];
				if ( ! array_key_exists( $counter, $actual_counts ) ) { $error = self::error( 'kind_version_mismatch', 'Ein Archivteil gehört nicht zur ausgewählten Formatversion. Das Archiv wird nicht veröffentlicht.' ); break; }
				$actual_counts[ $counter ] += 'media' === $descriptor['kind'] ? 1 : $descriptor['count'];
				++$count;
			}
			if ( null === $error && $actual_counts != $expected_counts ) {
				$error = self::error( 'counts_mismatch', 'Die erzeugten Archivteile stimmen nicht mit den gespeicherten Exportzählern überein. Das ZIP wird nicht veröffentlicht; prüfen Sie den Aufgabenstand.' );
			}
			if ( ! fflush( $index ) ) {
				$error = self::error( 'index_flush_failed', 'Der Archivindex konnte nicht dauerhaft geschrieben werden. Prüfen Sie freien Speicherplatz und Dateirechte.' );
			}
		} catch ( \Throwable $exception ) {
			$error = new WP_Error( 'feuer_einsatz_archive_write_part_exception', sprintf( __( 'Die Vorbereitung eines Archivbestandteils wurde unerwartet unterbrochen: %s. Das ZIP wurde nicht veröffentlicht.', 'feuer-einsatz' ), $exception->getMessage() ) );
		} finally {
			fclose( $index );
		}
		if ( null === $error ) {
			$manifest = wp_json_encode( array( 'format' => 'feuer-einsatz', 'format_version' => $version, 'plugin_version' => FEUER_EINSATZ_VERSION, 'counts' => $actual_counts, 'index' => array( 'path' => 'index.ndjson', 'count' => $count, 'sha256' => hash_final( $index_hash ) ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $manifest ) || ! $zip->addFile( $index_path, 'index.ndjson' ) || ! $zip->addFromString( 'manifest.json', $manifest ) ) {
				$error = self::error( 'manifest_write_failed', 'Index oder Manifest konnte nicht in das ZIP geschrieben werden. Prüfen Sie freien Speicherplatz und Dateirechte.' );
			}
		}
		$closed = $zip->close();
		unlink( $index_path );
		if ( null !== $error || ! $closed ) {
			if ( is_file( $partial ) ) {
				unlink( $partial );
			}
			return $error ?? self::error( 'zip_close_failed', 'Die ZIP-Datei konnte nicht fertiggeschrieben werden. Prüfen Sie freien Speicherplatz und Dateirechte.' );
		}
		$inspection = Portable_Archive_Inspector::inspect( $partial );
		if ( is_wp_error( $inspection ) ) {
			unlink( $partial );
			return $inspection;
		}
		if ( null !== $before_publish ) {
			try {
				$lease = $before_publish();
			} catch ( \Throwable $exception ) {
				unlink( $partial );
				return new WP_Error( 'feuer_einsatz_archive_write_publish_check_exception', sprintf( __( 'Die Bearbeitungssperre konnte vor der ZIP-Veröffentlichung nicht geprüft werden: %s. Die Datei wurde nicht veröffentlicht.', 'feuer-einsatz' ), $exception->getMessage() ) );
			}
			if ( is_wp_error( $lease ) || true !== $lease ) {
				unlink( $partial );
				return is_wp_error( $lease ) ? $lease : self::error( 'publish_lease_lost', 'Die Archivaufgabe hat vor der Veröffentlichung des ZIP ihre Bearbeitungssperre verloren. Der alte Lauf darf die Datei nicht freigeben.' );
			}
		}
		if ( file_exists( $destination ) || ! link( $partial, $destination ) ) {
			unlink( $partial );
			return self::error( 'publish_failed', 'Das geprüfte ZIP konnte nicht atomar unter dem endgültigen Namen freigegeben werden. Prüfen Sie Dateirechte, Festplattentyp und doppelte Archivnamen; vorhandene ZIP-Dateien wurden nicht überschrieben.' );
		}
		if ( ! unlink( $partial ) ) {
			return self::error( 'partial_cleanup_failed', 'Das geprüfte ZIP wurde veröffentlicht, aber sein temporärer Hardlink konnte nicht entfernt werden. Prüfen Sie den Archivordner auf eine Datei mit der Endung .partial und beheben Sie die Dateirechte.' );
		}
		$digest = hash_file( 'sha256', $destination );
		return false === $digest ? self::error( 'final_hash_failed', 'Das ZIP wurde erstellt, aber seine abschließende SHA-256-Prüfsumme konnte nicht gelesen werden. Prüfen Sie die Datei im Archivordner.' ) : array( 'file' => $destination, 'sha256' => $digest, 'parts' => $count, 'inspection' => $inspection );
	}

	/** @return array<string, mixed>|WP_Error */
	private function descriptor( string $work, $part ) {
		if ( ! is_array( $part ) || ! is_string( $part['kind'] ?? null ) || ! is_string( $part['path'] ?? null ) || ! is_string( $part['source'] ?? null ) ) {
			return self::error( 'part_invalid', 'Ein Archivbestandteil hat keinen gültigen Typ, relativen ZIP-Pfad oder Quelldateipfad.' );
		}
		$kind = $part['kind'];
		$path = $part['path'];
		if ( ( in_array( $kind, self::RECORD_KINDS, true ) && preg_match( '#^records/' . preg_quote( $kind, '#' ) . '/[0-9]{6}\.ndjson$#D', $path ) && is_int( $part['count'] ?? null ) && $part['count'] >= 0 ) || ( 'media' === $kind && preg_match( '#^media/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}/[A-Za-z0-9._-]+$#D', $path ) ) ) {
			$source = realpath( $part['source'] );
			$source_normalized = false === $source ? '' : wp_normalize_path( $source );
			$work_normalized = rtrim( wp_normalize_path( $work ), '/' );
			if ( '\\' === DIRECTORY_SEPARATOR ) {
				$source_normalized = strtolower( $source_normalized );
				$work_normalized = strtolower( $work_normalized );
			}
			if ( false === $source || ! is_file( $source ) || ! str_starts_with( $source_normalized, $work_normalized . '/' ) || is_link( $part['source'] ) ) {
				return self::error( 'part_source_unsafe', 'Eine Archivquelle fehlt oder liegt außerhalb des privaten Arbeitsverzeichnisses. Die ZIP-Erstellung wurde gestoppt.' );
			}
			$hash = hash_file( 'sha256', $source );
			$size = filesize( $source );
			if ( false === $hash || false === $size ) {
				return self::error( 'part_read_failed', 'Größe oder SHA-256-Prüfsumme eines Archivbestandteils konnte nicht gelesen werden.' );
			}
			$descriptor = array( 'kind' => $kind, 'path' => $path, 'sha256' => $hash, 'source' => $source );
			if ( 'media' === $kind ) {
				$descriptor['size'] = $size;
			} else {
				$descriptor['count'] = $part['count'];
			}
			return $descriptor;
		}
		return self::error( 'part_path_invalid', 'Typ oder ZIP-Pfad eines Archivbestandteils ist ungültig. Zulässig sind nummerierte NDJSON-Teile oder sichere Medienpfade.' );
	}

	private static function write_all( $stream, string $bytes ): bool {
		$length = strlen( $bytes );
		$offset = 0;
		while ( $offset < $length ) {
			$written = fwrite( $stream, substr( $bytes, $offset ) );
			if ( false === $written || 0 === $written ) {
				return false;
			}
			$offset += $written;
		}
		return true;
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_write_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
