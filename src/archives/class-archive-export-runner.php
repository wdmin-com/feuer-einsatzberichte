<?php
/**
 * Resume-safe export job over bounded record and media batches.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Export_Runner {
	/** @return string|WP_Error */
	public static function queue() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'forbidden', 'Sie dürfen keinen Archivexport starten.' );
		}
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$jobs = Schema::table_names()['jobs'];
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$jobs} WHERE job_type = %s AND status IN (%s,%s,%s) LIMIT 1", 'archive_export', 'queued', 'running', 'interrupted' ) );
		if ( '' !== $wpdb->last_error ) {
			return self::error( 'duplicate_check_failed', 'Vor dem Archivexport konnte nicht geprüft werden, ob bereits ein Export läuft. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		}
		if ( is_string( $active ) && '' !== $active ) {
			return new WP_Error( 'feuer_einsatz_archive_export_already_active', sprintf( __( 'Ein Archivexport ist bereits aktiv: %s. Öffnen Sie die Aufgabenliste und prüfen Sie seinen Fortschritt.', 'feuer-einsatz' ), $active ) );
		}
		$source = new Archive_Export_Source();
		$expected = array();
		$total = 0;
		foreach ( Archive_Export_Source::KINDS as $kind ) {
			$count = $source->count( $kind );
			if ( is_wp_error( $count ) ) {
				return $count;
			}
			$expected[ $kind ] = $count;
			$total += $count;
		}
		$expected['media_files'] = 2 * $expected['media_records'];
		$total += $expected['media_files'];
		$checkpoint = array( 'kind_index' => 0, 'cursor' => 0, 'part_index' => 0, 'media_cursor' => 0, 'done' => 0, 'counts' => array_fill_keys( array_keys( $expected ), 0 ), 'expected' => $expected );
		return ( new Job_Repository() )->create( 'archive_export', $total, $checkpoint );
	}

	/** @return true|WP_Error */
	public static function run_batch( Job_Repository $repository, string $uuid, string $token ) {
		$checkpoint = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		$kinds = Archive_Export_Source::KINDS;
		$expected = $checkpoint['expected'] ?? null;
		$counts = $checkpoint['counts'] ?? null;
		$kind_index = $checkpoint['kind_index'] ?? null;
		$cursor = $checkpoint['cursor'] ?? null;
		$part_index = $checkpoint['part_index'] ?? null;
		$media_cursor = $checkpoint['media_cursor'] ?? null;
		$done = $checkpoint['done'] ?? null;
		$expected_keys = array_merge( $kinds, array( 'media_files' ) );
		if ( ! is_array( $expected ) || ! is_array( $counts ) || count( $expected ) !== count( $expected_keys ) || count( $counts ) !== count( $expected_keys ) || array_diff( $expected_keys, array_keys( $expected ) ) || array_diff( $expected_keys, array_keys( $counts ) ) || ! is_int( $kind_index ) || $kind_index < 0 || $kind_index > count( $kinds ) + 1 || ! is_int( $cursor ) || $cursor < 0 || ! is_int( $part_index ) || $part_index < 0 || ! is_int( $media_cursor ) || $media_cursor < 0 || ! is_int( $done ) || $done < 0 ) {
			return self::error( 'checkpoint_invalid', 'Der gespeicherte Archivexport-Stand ist unvollständig oder ungültig. Die Aufgabe wurde gestoppt; prüfen Sie den Aufgabenstatus und das Serverprotokoll.' );
		}
		foreach ( $expected_keys as $key ) {
			if ( ! is_int( $expected[ $key ] ) || $expected[ $key ] < 0 || ! is_int( $counts[ $key ] ) || $counts[ $key ] < 0 ) {
				return self::error( 'checkpoint_counts_invalid', 'Der Archivexport enthält ungültige Sektionszähler. Die Aufgabe wurde gestoppt.' );
			}
		}
		$status = $repository->status( $uuid );
		if ( is_wp_error( $status ) || ! is_array( $status ) ) {
			return is_wp_error( $status ) ? $status : self::error( 'job_missing', 'Die Archivexport-Aufgabe wurde nach der Übernahme nicht gefunden. Der Lauf wurde gestoppt.' );
		}
		$total = (int) $status['progress_total'];
		$store = new Archive_Part_Store();
		$work = $store->work_directory( $uuid );
		if ( is_wp_error( $work ) ) {
			return $work;
		}
		if ( $kind_index < count( $kinds ) ) {
			$kind = $kinds[ $kind_index ];
			$records = ( new Archive_Export_Source() )->batch( $kind, $cursor, 25 );
			if ( is_wp_error( $records ) ) {
				return $records;
			}
			if ( ! $records ) {
				if ( $counts[ $kind ] !== $expected[ $kind ] ) {
					return self::error( 'source_changed', 'Die Anzahl einer Datensektion hat sich seit dem Start des Archivexports geändert. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export bei ruhiger Datenlage.' );
				}
				$checkpoint['kind_index'] = $kind_index + 1;
				$checkpoint['cursor'] = 0;
				$checkpoint['part_index'] = 0;
				$saved = $repository->checkpoint( $uuid, $token, 'export_next_section', $done, $total, $checkpoint );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$part = $store->write_records( $work, $kind, $part_index + 1, $records );
			if ( is_wp_error( $part ) ) {
				return $part;
			}
			if ( $part['count'] < 1 || $part['count'] > 25 || $part['last_source_id'] <= $cursor ) {
				return self::error( 'part_cursor_invalid', 'Eine wiederaufgenommene Archivportion hat keinen gültigen Fortschritt. Der Export wurde gestoppt, damit keine Daten doppelt gespeichert werden.' );
			}
			$counts[ $kind ] += $part['count'];
			$done += $part['count'];
			if ( $counts[ $kind ] > $expected[ $kind ] || $done > $total ) {
				return self::error( 'source_grew', 'Während des Archivexports kamen weitere Datensätze hinzu. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export bei ruhiger Datenlage.' );
			}
			$checkpoint['counts'] = $counts;
			$checkpoint['cursor'] = $part['last_source_id'];
			$checkpoint['part_index'] = $part_index + 1;
			$checkpoint['done'] = $done;
			$saved = $repository->checkpoint( $uuid, $token, 'export_' . $kind, $done, $total, $checkpoint );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		if ( $kind_index === count( $kinds ) ) {
			$media = ( new Archive_Export_Media() )->next( $uuid, $media_cursor );
			if ( is_wp_error( $media ) ) {
				return $media;
			}
			if ( null === $media ) {
				if ( $counts['media_files'] !== $expected['media_files'] ) {
					return self::error( 'media_count_changed', 'Die Anzahl der Medienobjekte hat sich seit dem Start des Archivexports geändert. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export.' );
				}
				$checkpoint['kind_index'] = $kind_index + 1;
				$saved = $repository->checkpoint( $uuid, $token, 'export_verify_source', $done, $total, $checkpoint );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$counts['media_files'] += count( $media['files'] );
			$done += count( $media['files'] );
			if ( $counts['media_files'] > $expected['media_files'] || $done > $total ) {
				return self::error( 'media_count_grew', 'Während des Archivexports kamen weitere Mediendateien hinzu. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export.' );
			}
			$checkpoint['counts'] = $counts;
			$checkpoint['media_cursor'] = $media['last_source_id'];
			$checkpoint['done'] = $done;
			$saved = $repository->checkpoint( $uuid, $token, 'export_media', $done, $total, $checkpoint );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		if ( $counts != $expected || $done !== $total ) {
			return self::error( 'final_counts_mismatch', 'Die abschließenden Exportzähler stimmen nicht mit der ursprünglichen Bestandsaufnahme überein. Das ZIP wurde nicht erstellt.' );
		}
		$verify_kind = $checkpoint['verify_kind'] ?? 0;
		$verify_cursor = $checkpoint['verify_cursor'] ?? 0;
		$verify_part = $checkpoint['verify_part'] ?? 0;
		$verify_count = $checkpoint['verify_count'] ?? 0;
		if ( ! is_int( $verify_kind ) || $verify_kind < 0 || $verify_kind > count( $kinds ) || ! is_int( $verify_cursor ) || $verify_cursor < 0 || ! is_int( $verify_part ) || $verify_part < 0 || ! is_int( $verify_count ) || $verify_count < 0 ) {
			return self::error( 'verification_checkpoint_invalid', 'Der gespeicherte Prüfstand des Archivexports ist ungültig. Der Export wurde gestoppt.' );
		}
		if ( ( 0 === $verify_part && ( 0 !== $verify_cursor || 0 !== $verify_count ) ) || ( $verify_part > 0 && ( 0 === $verify_cursor || 0 === $verify_count ) ) || ( $verify_kind < count( $kinds ) && $verify_count > $expected[ $kinds[ $verify_kind ] ] ) || ( $verify_kind === count( $kinds ) && ( 0 !== $verify_cursor || 0 !== $verify_part || 0 !== $verify_count ) ) || ( isset( $checkpoint['packaging_started'] ) && true !== $checkpoint['packaging_started'] ) ) {
			return self::error( 'verification_checkpoint_invalid', 'Der gespeicherte Prüfstand des Archivexports enthält widersprüchliche Fortschrittswerte. Der Export wurde gestoppt; starten Sie eine neue Aufgabe.' );
		}
		if ( $verify_kind < count( $kinds ) ) {
			$kind = $kinds[ $verify_kind ];
			$records = ( new Archive_Export_Source() )->batch( $kind, $verify_cursor, 25 );
			if ( is_wp_error( $records ) ) return $records;
			if ( ! $records ) {
				if ( $verify_count !== $expected[ $kind ] ) return self::error( 'verification_count_changed', 'Die Quelldaten haben sich während des Archivexports geändert. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export.' );
				$checkpoint['verify_kind'] = $verify_kind + 1;
				$checkpoint['verify_cursor'] = 0;
				$checkpoint['verify_part'] = 0;
				$checkpoint['verify_count'] = 0;
			} else {
				$part = $store->write_records( $work, $kind, $verify_part + 1, $records, true );
				if ( is_wp_error( $part ) ) return $part;
				$checkpoint['verify_kind'] = $verify_kind;
				$checkpoint['verify_cursor'] = $part['last_source_id'];
				$checkpoint['verify_part'] = $verify_part + 1;
				$checkpoint['verify_count'] = $verify_count + $part['count'];
			}
			$saved = $repository->checkpoint( $uuid, $token, 'export_verify_source', $done, $total, $checkpoint );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		if ( empty( $checkpoint['packaging_started'] ) ) {
			$checkpoint['packaging_started'] = true;
			$saved = $repository->checkpoint( $uuid, $token, 'export_packaging', $done, $total, $checkpoint );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		$source = new Archive_Export_Source();
		foreach ( $kinds as $kind ) {
			$current_count = $source->count( $kind );
			if ( is_wp_error( $current_count ) ) {
				return $current_count;
			}
			if ( $current_count !== $expected[ $kind ] ) {
				return self::error( 'source_changed_before_package', 'Die Anzahl der Quelldaten hat sich nach der Vorbereitung des Archivexports verändert. Das ZIP wurde nicht erstellt; starten Sie einen neuen Export bei ruhiger Datenlage.' );
			}
		}
		$basename = 'feuer-einsatz-' . strtolower( $uuid ) . '.zip';
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$destination = $root . DIRECTORY_SEPARATOR . $basename;
		if ( is_file( $destination ) ) {
			$inspection = Archive_Inspector::inspect( $destination );
			if ( is_wp_error( $inspection ) || 4 !== $inspection['format_version'] || $inspection['counts'] != self::format_counts( $counts ) ) {
				return self::error( 'existing_archive_invalid', 'Ein ZIP mit dieser Aufgaben-ID existiert bereits, ist aber beschädigt oder besitzt andere Zähler. Es wurde nicht überschrieben; prüfen Sie den Archivordner.' );
			}
			$verified = ( new Archive_Export_Resume_Verifier() )->verify( $destination, ( new Archive_Export_Parts() )->all( $work ) );
			if ( is_wp_error( $verified ) ) return $verified;
		} else {
			$result = ( new Portable_Archive_Writer() )->package_for_job( $work, $basename, ( new Archive_Export_Parts() )->all( $work ), self::format_counts( $counts ), static function () use ( $repository, $uuid, $token ) {
				$owned = $repository->owned_checkpoint( $uuid, $token );
				return is_wp_error( $owned ) ? $owned : true;
			} );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return $repository->finish( $uuid, $token, true, 'archive_ready' );
	}

	/** @param array<string, int> $counts */
	private static function format_counts( array $counts ): array {
		return array( 'reports' => $counts['reports'], 'categories' => $counts['categories'], 'people' => $counts['people'], 'assignments' => $counts['assignments'], 'organizations' => $counts['organizations'], 'media_records' => $counts['media_records'], 'settings' => $counts['settings'], 'number_reservations' => $counts['number_reservations'], 'media_files' => $counts['media_files'] );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_export_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
