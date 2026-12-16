<?php
/**
 * Immutable NDJSON export parts with deterministic names for job retries.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Part_Store {
	public const KINDS = array( 'reports', 'categories', 'people', 'assignments', 'organizations', 'media_records', 'settings', 'number_reservations', 'comments' );
	private const MAX_RECORD_BYTES = 67108864;

	/** @return string|WP_Error */
	public function work_directory( string $job_uuid ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $job_uuid ) ) {
			return self::error( 'job_id_invalid', 'Die Archiv-Aufgaben-ID ist ungültig. Ein Arbeitsverzeichnis wurde nicht angelegt.' );
		}
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$work = $root . DIRECTORY_SEPARATOR . 'work' . DIRECTORY_SEPARATOR . strtolower( $job_uuid );
		if ( ! is_dir( $work ) && ! wp_mkdir_p( $work ) ) {
			return self::error( 'work_create_failed', 'Das private Arbeitsverzeichnis für den Archivexport konnte nicht angelegt werden. Prüfen Sie die Dateisystemrechte.' );
		}
		$canonical = realpath( $work );
		$root_normalized = rtrim( wp_normalize_path( $root ), '/' );
		$work_normalized = false === $canonical ? '' : wp_normalize_path( $canonical );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$root_normalized = strtolower( $root_normalized );
			$work_normalized = strtolower( $work_normalized );
		}
		return false !== $canonical && str_starts_with( $work_normalized, $root_normalized . '/' ) && ! is_link( $work ) ? $canonical : self::error( 'work_unsafe', 'Das Archiv-Arbeitsverzeichnis ist nicht verfügbar oder liegt außerhalb des geschützten Ordners.' );
	}

	/**
	 * @param iterable $records Bounded batch of {source_id, uuid, data} rows.
	 * @return array<string, mixed>|WP_Error Existing immutable part is reused after interruption.
	 */
	public function write_records( string $work_directory, string $kind, int $index, iterable $records, bool $must_exist = false ) {
		if ( ! in_array( $kind, self::KINDS, true ) || $index < 1 || $index > 999999 ) {
			return self::error( 'part_identity_invalid', 'Typ oder Nummer der Archivportion ist ungültig. Die Portion wurde nicht geschrieben.' );
		}
		$work = realpath( $work_directory );
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$work_normalized = false === $work ? '' : wp_normalize_path( $work );
		$root_normalized = rtrim( wp_normalize_path( $root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$work_normalized = strtolower( $work_normalized );
			$root_normalized = strtolower( $root_normalized );
		}
		if ( false === $work || ! str_starts_with( $work_normalized, $root_normalized . '/work/' ) || is_link( $work_directory ) ) {
			return self::error( 'work_unsafe', 'Die Archivportion darf nur im privaten Arbeitsverzeichnis der Exportaufgabe geschrieben werden.' );
		}
		$directory = $work . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . $kind;
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return self::error( 'part_directory_failed', 'Der private Ordner für die Archivportion konnte nicht angelegt werden. Prüfen Sie die Dateisystemrechte.' );
		}
		$canonical_directory = realpath( $directory );
		$directory_normalized = false === $canonical_directory ? '' : wp_normalize_path( $canonical_directory );
		$canonical_work = rtrim( wp_normalize_path( $work ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$directory_normalized = strtolower( $directory_normalized );
			$canonical_work = strtolower( $canonical_work );
		}
		if ( false === $canonical_directory || ! str_starts_with( $directory_normalized, $canonical_work . '/' ) || is_link( $directory ) || is_link( dirname( $directory ) ) ) {
			return self::error( 'part_directory_unsafe', 'Der Ordner für die Archivportion ist ein symbolischer Link oder liegt außerhalb des privaten Arbeitsverzeichnisses.' );
		}
		$name = sprintf( '%06d.ndjson', $index );
		$path = $directory . DIRECTORY_SEPARATOR . $name;
		if ( is_link( $path ) ) {
			return self::error( 'part_path_unsafe', 'Eine vorhandene Archivportion ist ein symbolischer Link und darf nicht wiederverwendet werden.' );
		}
		if ( is_file( $path ) ) {
			$existing = $this->inspect_part( $path, $kind, $index );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			$hash = hash_init( 'sha256' );
			foreach ( $records as $record ) {
				$line = wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! is_string( $line ) ) {
					return self::error( 'retry_encode_failed', 'Die Quelldaten der wiederaufgenommenen Archivportion konnten nicht als JSON gelesen werden. Der Export wurde gestoppt.' );
				}
				hash_update( $hash, $line . "\n" );
			}
			if ( ! hash_equals( $existing['sha256'], hash_final( $hash ) ) ) {
				return self::error( 'retry_source_changed', 'Die Quelldaten einer bereits vorbereiteten Archivportion haben sich seit der Unterbrechung geändert. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export bei ruhiger Datenlage.' );
			}
			return $existing;
		}
		if ( $must_exist ) {
			return self::error( 'part_missing', 'Eine zuvor vorbereitete Archivportion fehlt bei der erneuten Prüfung. Der Export wurde gestoppt; prüfen Sie den privaten Archivspeicher.' );
		}
		$partial = $directory . DIRECTORY_SEPARATOR . '.' . $name . '.' . bin2hex( random_bytes( 8 ) ) . '.partial';
		$stream = fopen( $partial, 'xb' );
		if ( false === $stream ) {
			return self::error( 'part_create_failed', 'Die temporäre Archivportion konnte nicht angelegt werden. Prüfen Sie Dateirechte und freien Speicherplatz.' );
		}
		$error = null;
		$previous_id = 0;
		$count = 0;
		$uuids = array();
		try {
			foreach ( $records as $record ) {
				if ( $count >= 25 ) {
					$error = self::error( 'part_too_large', 'Eine Exportportion enthält mehr als 25 Datensätze. Die Portion wurde nicht freigegeben.' );
					break;
				}
				if ( ! is_array( $record ) || ! is_int( $record['source_id'] ?? null ) || $record['source_id'] <= $previous_id || ! is_string( $record['uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $record['uuid'] ) || ! is_array( $record['data'] ?? null ) ) {
					$error = self::error( 'record_invalid', 'Eine Exportportion enthält eine ungültige oder nicht aufsteigend sortierte Quell-ID, UUID oder Datenstruktur.' );
					break;
				}
				$uuid_key = strtolower( $record['uuid'] );
				if ( isset( $uuids[ $uuid_key ] ) ) {
					$error = self::error( 'duplicate_uuid', 'Eine Exportportion enthält dieselbe dauerhafte UUID mehrfach. Die Daten wurden nicht archiviert; prüfen Sie die betroffene Datensektion.' );
					break;
				}
				$uuids[ $uuid_key ] = true;
				$line = wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! is_string( $line ) || strlen( $line ) + 1 > self::MAX_RECORD_BYTES || ! self::write_all( $stream, $line . "\n" ) ) {
					$error = self::error( 'record_write_failed', 'Ein Exportdatensatz ist zu groß oder konnte nicht vollständig geschrieben werden. Prüfen Sie Größe, Zeichensatz und freien Speicherplatz.' );
					break;
				}
				$previous_id = $record['source_id'];
				++$count;
			}
			if ( ! fflush( $stream ) ) {
				$error = self::error( 'part_flush_failed', 'Eine Archivportion konnte nicht dauerhaft gespeichert werden. Prüfen Sie freien Speicherplatz.' );
			}
		} catch ( \Throwable $exception ) {
			$error = new WP_Error( 'feuer_einsatz_archive_part_exception', sprintf( __( 'Die Archivportion wurde bei der Datenaufbereitung unterbrochen: %s. Die unvollständige Portion wurde nicht freigegeben.', 'feuer-einsatz' ), $exception->getMessage() ) );
		} finally {
			fclose( $stream );
		}
		if ( null !== $error ) {
			unlink( $partial );
			return $error;
		}
		$expected_hash = hash_file( 'sha256', $partial );
		if ( false === $expected_hash ) {
			unlink( $partial );
			return self::error( 'part_hash_failed', 'Die vorbereitete Archivportion konnte vor der Freigabe nicht geprüft werden. Prüfen Sie den Dateispeicher.' );
		}
		if ( ! link( $partial, $path ) && ! is_file( $path ) ) {
			unlink( $partial );
			return self::error( 'part_publish_failed', 'Die geprüfte Archivportion konnte nicht atomar freigegeben werden. Prüfen Sie Dateirechte und Festplattentyp.' );
		}
		unlink( $partial );
		if ( is_link( $path ) ) {
			return self::error( 'part_path_unsafe', 'Eine vorhandene Archivportion ist ein symbolischer Link und darf nicht wiederverwendet werden.' );
		}
		$published = $this->inspect_part( $path, $kind, $index );
		if ( is_wp_error( $published ) ) {
			return $published;
		}
		if ( ! hash_equals( $expected_hash, $published['sha256'] ) ) {
			return self::error( 'part_publish_conflict', 'Eine gleichzeitig freigegebene Archivportion enthält andere Daten. Der Export wurde gestoppt; starten Sie ihn nach Prüfung der Aufgaben erneut.' );
		}
		return $published;
	}

	/** @return array<string, mixed>|WP_Error */
	public function existing_records( string $work_directory, string $kind, int $index ) {
		if ( ! in_array( $kind, self::KINDS, true ) || $index < 1 || $index > 999999 ) {
			return self::error( 'part_identity_invalid', 'Typ oder Nummer einer vorbereiteten Archivportion ist ungültig.' );
		}
		$work = realpath( $work_directory );
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$relative = 'records' . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . sprintf( '%06d.ndjson', $index );
		$path = false === $work ? false : realpath( $work . DIRECTORY_SEPARATOR . $relative );
		$work_normalized = false === $work ? '' : rtrim( wp_normalize_path( $work ), '/' );
		$root_normalized = rtrim( wp_normalize_path( $root ), '/' );
		$path_normalized = false === $path ? '' : wp_normalize_path( $path );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$work_normalized = strtolower( $work_normalized );
			$root_normalized = strtolower( $root_normalized );
			$path_normalized = strtolower( $path_normalized );
		}
		if ( false === $work || false === $path || ! str_starts_with( $work_normalized, $root_normalized . '/work/' ) || ! str_starts_with( $path_normalized, $work_normalized . '/' ) || ! is_file( $path ) || is_link( $work_directory . DIRECTORY_SEPARATOR . $relative ) ) {
			return self::error( 'part_missing', 'Eine vorbereitete Archivportion fehlt oder liegt außerhalb des privaten Arbeitsverzeichnisses. Die ZIP-Erstellung wurde gestoppt.' );
		}
		return $this->inspect_part( $path, $kind, $index );
	}

	/** @return array<string, mixed>|WP_Error */
	private function inspect_part( string $path, string $kind, int $index ) {
		$stream = fopen( $path, 'rb' );
		if ( false === $stream ) {
			return self::error( 'part_read_failed', 'Eine bereits gespeicherte Archivportion kann nicht gelesen werden. Der Export wurde gestoppt.' );
		}
		$count = 0;
		$last_id = 0;
		$uuids = array();
		$hash = hash_init( 'sha256' );
		try {
			while ( ! feof( $stream ) ) {
				$line = fgets( $stream, self::MAX_RECORD_BYTES + 1 );
				if ( false === $line ) {
					break;
				}
				if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_RECORD_BYTES ) {
					return self::error( 'part_corrupt', 'Eine vorhandene Archivportion ist unvollständig oder zu groß. Die Aufgabe darf sie nicht wiederverwenden.' );
				}
				hash_update( $hash, $line );
				$row = json_decode( $line, true );
				if ( $count >= 25 ) {
					return self::error( 'part_too_large', 'Eine vorhandene Exportportion enthält mehr als 25 Datensätze. Sie darf nicht wiederverwendet werden; starten Sie den Export erneut.' );
				}
				if ( ! is_array( $row ) || ! is_int( $row['source_id'] ?? null ) || $row['source_id'] <= $last_id || ! is_string( $row['uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $row['uuid'] ) || ! is_array( $row['data'] ?? null ) ) {
					return self::error( 'part_corrupt', 'Eine vorhandene Archivportion enthält ungültige oder nicht sortierte Datensätze. Die Aufgabe darf sie nicht wiederverwenden.' );
				}
				if ( isset( $uuids[ strtolower( $row['uuid'] ) ] ) ) {
					return self::error( 'duplicate_uuid', 'Eine vorhandene Archivportion enthält dieselbe dauerhafte UUID mehrfach. Die Aufgabe darf sie nicht wiederverwenden; prüfen Sie die Quelldaten.' );
				}
				$uuids[ strtolower( $row['uuid'] ) ] = true;
				$last_id = $row['source_id'];
				++$count;
			}
		} finally {
			fclose( $stream );
		}
		return array( 'kind' => $kind, 'path' => 'records/' . $kind . '/' . sprintf( '%06d.ndjson', $index ), 'source' => $path, 'count' => $count, 'last_source_id' => $last_id, 'sha256' => hash_final( $hash ) );
	}

	private static function write_all( $stream, string $bytes ): bool {
		$offset = 0;
		$length = strlen( $bytes );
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
		return new WP_Error( 'feuer_einsatz_archive_part_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
