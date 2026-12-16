<?php
/**
 * Discovers FTP uploads without reading or restoring archive contents.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Catalog {
	/**
	 * Reconciles ordinary ZIP files in the configured private archive folder.
	 * A file modified within the last minute remains incomplete.
	 *
	 * @return int|WP_Error Number of files inspected.
	 */
	public function discover() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_archives_forbidden', __( 'Sie dürfen den geschützten Archivordner nicht durchsuchen.', 'feuer-einsatz' ) );
		}
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$table = Schema::table_names()['archives'];
		$count = 0;
		$seen = array();
		try {
			$iterator = new \DirectoryIterator( $root );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() || $entry->isDir() || $entry->isLink() ) {
					continue;
				}
				$name = $entry->getFilename();
				if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip$/iD', $name ) || strlen( $name ) > 191 || str_contains( $name, '..' ) ) {
					continue;
				}
				$resolved = Archive_Path_Policy::existing_zip( $name );
				if ( is_wp_error( $resolved ) ) {
					return $resolved;
				}
				$size = filesize( $resolved );
				$mtime = filemtime( $resolved );
				if ( false === $size || false === $mtime ) {
					return new WP_Error( 'feuer_einsatz_archive_stat_failed', sprintf( __( 'Größe oder Änderungszeit der Archivdatei %s konnte nicht gelesen werden. Prüfen Sie Dateirechte und FTP-Übertragung.', 'feuer-einsatz' ), $name ) );
				}
				$status = $size > 0 && time() - $mtime >= 60 ? 'discovered' : 'incomplete';
				$file_key = hash( 'sha256', strtolower( $name ) );
				if ( isset( $seen[ $file_key ] ) ) {
					return new WP_Error( 'feuer_einsatz_archive_name_collision', sprintf( __( 'Im FTP-Ordner haben mindestens zwei ZIP-Dateien denselben Namen mit unterschiedlicher Groß- und Kleinschreibung, zum Beispiel %s. Benennen Sie eine Datei eindeutig um und aktualisieren Sie den Katalog.', 'feuer-einsatz' ), $name ) );
				}
				$seen[ $file_key ] = true;
				$mtime_utc = gmdate( 'Y-m-d H:i:s', $mtime );
				$existing = $wpdb->get_row( $wpdb->prepare( "SELECT uuid, file_size, file_mtime, status FROM {$table} WHERE file_key = %s LIMIT 1", $file_key ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) {
					return new WP_Error( 'feuer_einsatz_archive_catalog_read_failed', __( 'Der Archivkatalog konnte wegen eines Datenbankfehlers nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
				}
				$now = current_time( 'mysql', true );
				if ( is_array( $existing ) ) {
					$changed = (int) $existing['file_size'] !== $size || $existing['file_mtime'] !== $mtime_utc;
					$upload_state_changed = ( 'incomplete' === $status && 'incomplete' !== $existing['status'] ) || in_array( $existing['status'], array( 'incomplete', 'missing' ), true );
					if ( $changed || $upload_state_changed ) {
						$updated = $wpdb->update( $table, array( 'file_path' => $name, 'file_size' => $size, 'file_mtime' => $mtime_utc, 'status' => $status, 'sha256' => '', 'format_version' => '', 'error_message' => null, 'updated_at' => $now ), array( 'uuid' => $existing['uuid'] ) );
						if ( false === $updated ) {
							return new WP_Error( 'feuer_einsatz_archive_catalog_update_failed', sprintf( __( 'Die Archivdatei %s wurde gefunden, ihr Katalogstatus konnte aber nicht gespeichert werden. Prüfen Sie die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ), $name ) );
						}
					}
				} else {
					$inserted = $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'file_key' => $file_key, 'file_path' => $name, 'sha256' => '', 'format_version' => '', 'status' => $status, 'error_message' => null, 'file_size' => $size, 'file_mtime' => $mtime_utc, 'created_at' => $now, 'updated_at' => $now ) );
					if ( false === $inserted ) {
						return new WP_Error( 'feuer_einsatz_archive_catalog_insert_failed', sprintf( __( 'Die Archivdatei %s wurde gefunden, konnte aber nicht im Katalog registriert werden. Prüfen Sie eindeutige Indizes und das Serverprotokoll.', 'feuer-einsatz' ), $name ) );
					}
				}
				++$count;
			}
		} catch ( \UnexpectedValueException $exception ) {
			return new WP_Error( 'feuer_einsatz_archive_scan_failed', sprintf( __( 'Der geschützte Archivordner konnte nicht vollständig durchsucht werden: %s', 'feuer-einsatz' ), $exception->getMessage() ) );
		}
		$registered = $wpdb->get_results( "SELECT uuid, file_key, status FROM {$table}", ARRAY_A );
		if ( ! is_array( $registered ) || '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_archive_reconcile_failed', __( 'Der Archivkatalog konnte nach dem Ordnerscan nicht abgeglichen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		foreach ( $registered as $row ) {
			if ( ! isset( $seen[ $row['file_key'] ] ) && 'missing' !== $row['status'] ) {
				$updated = $wpdb->update( $table, array( 'status' => 'missing', 'error_message' => __( 'Die Archivdatei ist im geschützten FTP-Ordner nicht mehr vorhanden. Laden Sie sie vollständig erneut hoch oder prüfen Sie den Dateinamen.', 'feuer-einsatz' ), 'sha256' => '', 'format_version' => '', 'updated_at' => current_time( 'mysql', true ) ), array( 'uuid' => $row['uuid'] ) );
				if ( false === $updated ) {
					return new WP_Error( 'feuer_einsatz_archive_missing_save_failed', __( 'Ein nicht mehr vorhandenes Archiv konnte im Katalog nicht als fehlend markiert werden. Prüfen Sie die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
				}
			}
		}
		return $count;
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	public function recent() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_archives_forbidden', __( 'Sie dürfen den Archivkatalog nicht anzeigen.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['archives'];
		$rows = $wpdb->get_results( "SELECT uuid, file_path, status, error_message, file_size, file_mtime, sha256, format_version, created_at, updated_at FROM {$table} ORDER BY created_at DESC LIMIT 100", ARRAY_A );
		return '' !== $wpdb->last_error || ! is_array( $rows ) ? new WP_Error( 'feuer_einsatz_archives_list_failed', __( 'Der Archivkatalog konnte wegen eines Datenbankfehlers nicht geladen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.', 'feuer-einsatz' ) ) : $rows;
	}

	/** @return array<string, mixed>|WP_Error */
	public function verify( string $uuid ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_archives_forbidden', __( 'Sie dürfen Archive nicht prüfen.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['archives'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT uuid, file_path, status, file_size, file_mtime FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_archive_verify_read_failed', __( 'Der Archiveintrag konnte wegen eines Datenbankfehlers nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( ! is_array( $row ) || in_array( $row['status'], array( 'incomplete', 'missing' ), true ) ) {
			return new WP_Error( 'feuer_einsatz_archive_verify_unavailable', __( 'Das Archiv ist nicht registriert oder wird noch übertragen. Laden Sie die Archivliste nach Abschluss der FTP-Übertragung neu.', 'feuer-einsatz' ) );
		}
		$path = Archive_Path_Policy::existing_zip( (string) $row['file_path'] );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		clearstatcache( true, $path );
		$size = filesize( $path );
		$mtime = filemtime( $path );
		if ( false === $size || false === $mtime || (int) $row['file_size'] !== $size || $row['file_mtime'] !== gmdate( 'Y-m-d H:i:s', $mtime ) || time() - $mtime < 60 ) {
			return new WP_Error( 'feuer_einsatz_archive_verify_changed', __( 'Die Archivdatei wurde seit der Erkennung geändert oder wird noch übertragen. Aktualisieren Sie den Katalog und prüfen Sie erst die vollständige Datei.', 'feuer-einsatz' ) );
		}
		// A failed or interrupted reinspection must not leave the old verified verdict usable.
		if ( 'verified' === $row['status'] ) {
			$cleared = $wpdb->update( $table, array( 'status' => 'discovered', 'sha256' => '', 'format_version' => '', 'error_message' => null, 'updated_at' => current_time( 'mysql', true ) ), array( 'uuid' => $uuid, 'status' => 'verified', 'file_size' => $size, 'file_mtime' => $row['file_mtime'] ) );
			if ( 1 !== $cleared ) return new WP_Error( 'feuer_einsatz_archive_verify_reset_failed', __( 'Der vorherige Prüfstatus konnte nicht sicher zurückgesetzt werden. Aktualisieren Sie den Archivkatalog und prüfen Sie Datenbankverbindung und Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$before_digest = hash_file( 'sha256', $path );
		if ( ! is_string( $before_digest ) ) {
			return new WP_Error( 'feuer_einsatz_archive_hash_failed', __( 'Die SHA-256-Prüfsumme der Archivdatei konnte vor der Prüfung nicht berechnet werden. Prüfen Sie Dateirechte und Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$inspection = Archive_Inspector::inspect( $path );
		$digest = hash_file( 'sha256', $path );
		clearstatcache( true, $path );
		if ( filesize( $path ) !== $size || filemtime( $path ) !== $mtime ) {
			return new WP_Error( 'feuer_einsatz_archive_verify_changed', __( 'Die Archivdatei wurde während der Prüfung geändert. Aktualisieren Sie den Katalog und wiederholen Sie die Prüfung.', 'feuer-einsatz' ) );
		}
		if ( ! is_string( $digest ) ) return new WP_Error( 'feuer_einsatz_archive_hash_failed', __( 'Die SHA-256-Prüfsumme der Archivdatei konnte nach der Prüfung nicht berechnet werden. Prüfen Sie Dateirechte und Serverprotokoll.', 'feuer-einsatz' ) );
		if ( ! hash_equals( $before_digest, $digest ) ) return new WP_Error( 'feuer_einsatz_archive_verify_changed', __( 'Der Inhalt der Archivdatei wurde während der Prüfung geändert, obwohl Dateigröße und Änderungszeit unverändert sein können. Aktualisieren Sie den Katalog und prüfen Sie das Archiv erneut.', 'feuer-einsatz' ) );
		$verified = ! is_wp_error( $inspection );
		$updated = $wpdb->update( $table, array( 'status' => $verified ? 'verified' : 'invalid', 'error_message' => $verified ? null : implode( "\n", $inspection->get_error_messages() ), 'sha256' => $verified ? $digest : '', 'format_version' => $verified ? (string) $inspection['format_version'] : '', 'updated_at' => current_time( 'mysql', true ) ), array( 'uuid' => $uuid, 'file_size' => $size, 'file_mtime' => $row['file_mtime'] ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_archive_verify_save_failed', __( 'Das Prüfergebnis konnte nicht gespeichert werden. Die Archivdatei oder der Datenbankeintrag wurde möglicherweise geändert; aktualisieren Sie die Liste und prüfen Sie das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( 0 === $updated ) {
			$current = $wpdb->get_row( $wpdb->prepare( "SELECT status, sha256, file_size, file_mtime FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
			if ( ! is_array( $current ) || $current['status'] !== ( $verified ? 'verified' : 'invalid' ) || $current['file_size'] != $size || $current['file_mtime'] !== $row['file_mtime'] || ( $verified && $current['sha256'] !== $digest ) ) {
				return new WP_Error( 'feuer_einsatz_archive_verify_save_failed', __( 'Das Prüfergebnis konnte nicht gespeichert werden, weil der Katalogeintrag während der Prüfung geändert wurde. Aktualisieren Sie die Liste und wiederholen Sie die Prüfung.', 'feuer-einsatz' ) );
			}
		}
		return $inspection;
	}
}
