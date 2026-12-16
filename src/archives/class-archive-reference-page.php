<?php
/** Checks record-to-record references against the complete staged identity set. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Reference_Page {
	/** @return true|WP_Error */
	public function check( ZipArchive $zip, array $descriptor, string $job_uuid, string $archive_sha256, bool $require_numbers = false ) {
		$kind = $descriptor['kind'] ?? null;
		if ( 'media' === $kind ) {
			$path = $descriptor['path'] ?? null;
			if ( ! is_string( $path ) ) return self::error( 'media_path_invalid', 'Ein Mediendatei-Eintrag besitzt keinen gültigen Archivpfad.' );
			$exists = ( new Archive_Plan_Identities() )->contains_media_file( $job_uuid, $archive_sha256, $path );
			if ( is_wp_error( $exists ) ) return $exists;
			return $exists ? true : new WP_Error( 'feuer_einsatz_archive_reference_media_orphan', sprintf( __( 'Die Archivdatei %s ist keinem archivierten Foto zugeordnet. Die Prüfung wurde gestoppt.', 'feuer-einsatz' ), $path ) );
		}
		if ( ! in_array( $kind, Archive_Part_Store::KINDS, true ) ) return self::error( 'section_invalid', 'Der Archivindex enthält eine unbekannte Datensektion. Die Prüfung der Zuordnungen wurde gestoppt.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$identities = new Archive_Plan_Identities();
		foreach ( $records as $record ) {
			$data = $record['data'];
			$references = array();
			if ( 'categories' === $kind ) {
				$parent = $data['parent_uuid'] ?? '';
				if ( ! is_string( $parent ) ) return self::error( 'reference_invalid', 'Eine Einsatzkategorie enthält eine ungültige übergeordnete Kategorie-ID.' );
				if ( '' !== $parent ) {
					if ( strtolower( $parent ) === strtolower( $record['uuid'] ) ) return self::error( 'category_cycle', 'Eine Einsatzkategorie verweist auf sich selbst. Korrigieren Sie das Archiv vor der Wiederherstellung.' );
					$references[] = array( 'categories', $parent );
				}
				$visited = array();
				$current = strtolower( $record['uuid'] );
				$indexed_parent = $identities->category_parent( $job_uuid, $archive_sha256, $current );
				if ( is_wp_error( $indexed_parent ) ) return $indexed_parent;
				if ( strtolower( $parent ) !== $indexed_parent ) return self::error( 'category_parent_changed', 'Die gespeicherte Kategoriehierarchie stimmt nicht mit dem geprüften Archiv überein. Erstellen Sie einen neuen Plan.' );
				while ( '' !== $current ) {
					if ( isset( $visited[ $current ] ) ) return new WP_Error( 'feuer_einsatz_archive_reference_category_cycle', sprintf( __( 'Die Kategoriehierarchie enthält einen Zyklus bei der Kategorie %s. Korrigieren Sie das Archiv vor der Wiederherstellung.', 'feuer-einsatz' ), $current ) );
					if ( count( $visited ) >= 100000 ) return self::error( 'category_depth', 'Die Kategoriehierarchie ist zu tief für eine sichere Prüfung. Prüfen Sie die Archivdaten.' );
					$visited[ $current ] = true;
					$current = $identities->category_parent( $job_uuid, $archive_sha256, $current );
					if ( is_wp_error( $current ) ) return $current;
				}
			} elseif ( 'reports' === $kind ) {
				if ( $require_numbers ) {
					$media_refs = $this->media_references( $data['wordpress_meta'] ?? null );
					if ( is_wp_error( $media_refs ) ) return $media_refs;
					foreach ( $media_refs as $attachment_id ) {
						$exists = $identities->contains_report_attachment( $job_uuid, $archive_sha256, $record['uuid'], $attachment_id );
						if ( is_wp_error( $exists ) ) return $exists;
						if ( ! $exists ) return new WP_Error( 'feuer_einsatz_archive_reference_attachment_missing', sprintf( __( 'Der Einsatz %1$s verweist auf das WordPress-Medium %2$s, das für diesen Einsatz nicht als Foto im Archiv enthalten ist. Die Prüfung wurde gestoppt; ergänzen oder prüfen Sie die Medienzuordnung.', 'feuer-einsatz' ), $record['uuid'], $attachment_id ) );
					}
					$has_reservation = $identities->contains( $job_uuid, $archive_sha256, 'number_reservations', $record['uuid'] );
					if ( is_wp_error( $has_reservation ) ) return $has_reservation;
					if ( ! array_key_exists( 'report_number', $data ) ) return self::error( 'number_missing', 'Ein archivierter Einsatz enthält kein Feld für seine dauerhafte Nummer. Die Archivprüfung wurde gestoppt.' );
					$number = $data['report_number'];
					if ( null === $number ) {
						if ( $has_reservation ) return self::error( 'number_mismatch', 'Für einen Einsatz ohne archivierte Nummer existiert eine Nummernreservierung. Die Archivprüfung wurde gestoppt.' );
					} else {
						if ( ! is_array( $number ) || ! is_string( $number['number'] ?? null ) || ! is_string( $number['report_uuid'] ?? null ) || 0 !== strcasecmp( $record['uuid'], $number['report_uuid'] ) || ! is_string( $number['created_at'] ?? null ) || ! is_int( $record['source_id'] ?? null ) || $record['source_id'] < 1 ) return self::error( 'number_invalid', 'Die archivierte Einsatznummer oder ursprüngliche Bericht-ID ist unvollständig oder ihre UUID stimmt nicht mit dem Einsatz überein.' );
						$match = $identities->contains_number_match( $job_uuid, $archive_sha256, $record['uuid'], $number['number'], $number['created_at'], (string) $record['source_id'] );
						if ( is_wp_error( $match ) ) return $match;
						if ( ! $has_reservation || ! $match ) return self::error( 'number_mismatch', 'Nummer, UUID oder Erstellungsdatum eines Einsatzes stimmen nicht mit der archivierten Nummernreservierung überein. Die Archivprüfung wurde gestoppt.' );
					}
				}
				foreach ( array( 'category_uuids' => 'categories', 'organization_uuids' => 'organizations' ) as $field => $target ) {
					$values = $data[ $field ] ?? null;
					if ( ! is_array( $values ) || ! array_is_list( $values ) ) return self::error( 'reference_invalid', 'Ein Einsatzbericht enthält eine ungültige Liste von Kategorie- oder Organisationszuordnungen.' );
					$seen = array();
					foreach ( $values as $value ) {
						if ( ! is_string( $value ) ) return self::error( 'reference_invalid', 'Ein Einsatzbericht enthält eine ungültige Kategorie- oder Organisations-ID.' );
						$key = strtolower( $value );
						if ( isset( $seen[ $key ] ) ) return new WP_Error( 'feuer_einsatz_archive_reference_duplicate', sprintf( __( 'Der Einsatz %1$s enthält die Zuordnung %2$s in der Sektion %3$s mehrfach. Die Archivprüfung wurde gestoppt.', 'feuer-einsatz' ), $record['uuid'], $value, $target ) );
						$seen[ $key ] = true;
						$references[] = array( $target, $value );
					}
				}
			} elseif ( 'assignments' === $kind ) {
				$references[] = array( 'reports', $data['report_uuid'] ?? null );
				$references[] = array( 'people', $data['person_uuid'] ?? null );
			} elseif ( 'media_records' === $kind ) {
				$references[] = array( 'reports', $data['report_uuid'] ?? null );
			} elseif ( 'number_reservations' === $kind ) {
				$status = $data['status'] ?? null;
				if ( ! in_array( $status, array( 'active', 'deleted' ), true ) || ! is_string( $data['report_uuid'] ?? null ) || 0 !== strcasecmp( $record['uuid'], $data['report_uuid'] ) ) return self::error( 'number_invalid', 'Eine archivierte Einsatznummer enthält einen ungültigen Status oder eine widersprüchliche Einsatz-UUID.' );
				$exists = $identities->contains( $job_uuid, $archive_sha256, 'reports', $record['uuid'] );
				if ( is_wp_error( $exists ) ) return $exists;
				if ( ( 'active' === $status ) !== $exists ) return self::error( 'number_report_mismatch', 'Der Status einer archivierten Einsatznummer stimmt nicht mit den archivierten Einsatzberichten überein. Die Archivprüfung wurde gestoppt.' );
			}
			foreach ( $references as $reference ) {
				list( $target, $uuid ) = $reference;
				if ( ! is_string( $uuid ) ) return self::error( 'reference_invalid', 'Eine archivierte Zuordnung enthält keine gültige dauerhafte ID.' );
				$exists = $identities->contains( $job_uuid, $archive_sha256, $target, $uuid );
				if ( is_wp_error( $exists ) ) return $exists;
				if ( ! $exists ) return new WP_Error( 'feuer_einsatz_archive_reference_missing', sprintf( __( 'Der Datensatz %1$s in der Sektion %2$s verweist auf die fehlende ID %3$s in der Sektion %4$s. Die Archivprüfung wurde gestoppt.', 'feuer-einsatz' ), $record['uuid'], $kind, $uuid, $target ) );
			}
		}
		return true;
	}
	/** @return string[]|WP_Error */
	private function media_references( $metadata ) {
		if ( ! is_array( $metadata ) || ! array_is_list( $metadata ) ) return self::error( 'metadata_invalid', 'Die WordPress-Metadaten des Einsatzes sind für die Medienprüfung ungültig.' );
		$ids = array();
		foreach ( $metadata as $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'meta_key', $row ) || ! array_key_exists( 'meta_value', $row ) ) return self::error( 'metadata_invalid', 'Eine WordPress-Metadatenzeile ist für die Medienprüfung unvollständig.' );
			$key = $row['meta_key']; $value = $row['meta_value'];
			if ( in_array( $key, array( '_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id' ), true ) ) {
				if ( null === $value || '' === $value || '0' === $value ) continue;
				if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $value ) ) return self::error( 'attachment_invalid', 'Eine archivierte Bildzuordnung enthält eine ungültige Anhangs-ID.' );
				$ids[$value] = $value;
			} elseif ( '_feu_einsatz_gallery' === $key ) {
				if ( null === $value || '' === $value ) continue;
				$list = is_string( $value ) ? @unserialize( $value, array( 'allowed_classes' => false ) ) : false;
				if ( ! is_array( $list ) || ! array_is_list( $list ) ) return self::error( 'gallery_invalid', 'Die archivierte Galerie ist keine gültige Liste von Anhangs-IDs.' );
				foreach ( $list as $id ) {
					if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', (string) $id ) ) return self::error( 'gallery_invalid', 'Die archivierte Galerie enthält eine ungültige Anhangs-ID.' );
					$ids[(string) $id] = (string) $id;
				}
			}
		}
		return array_values( $ids );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_reference_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
