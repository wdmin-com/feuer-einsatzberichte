<?php
/** Prepares a report and photos only from a completed, digest-bound collection. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_Collected {
	/** Caller must verify the archive plan and explicitly review mappings. @return array|WP_Error */
	public function prepare( string $collection_job_uuid, int $author_id, array $person_mappings = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsätze nicht wiederherstellen.' );
		$collection = Archive_Report_Media_Job::completed( $collection_job_uuid ); if ( is_wp_error( $collection ) ) return $collection;
		$valid = ( new Report_Restore_Validator() )->validate( $collection['report'] ); if ( is_wp_error( $valid ) ) return $valid;
		$path = Archive_Path_Policy::existing_zip( $collection['archive_file'] ); if ( is_wp_error( $path ) ) return $path;
		$before = hash_file( 'sha256', $path );
		if ( ! is_string( $before ) || ! hash_equals( $collection['archive_sha256'], $before ) ) return self::error( 'archive_changed', 'Das Archiv stimmt nicht mehr mit der abgeschlossenen Fotosuche überein. Es wurde keine Wiederherstellung begonnen.' );
		$external = array(); $local = array();
		foreach ( $collection['people'] as $person ) {
			$id = strtolower( $person['uuid'] );
			if ( 'mannschaft' === ( $person['data']['source_plugin'] ?? null ) ) $external[$id] = true;
			else $local[$id] = true;
		}
		$mapped = array(); $targets = array(); $pattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD';
		foreach ( $person_mappings as $source => $target ) {
			if ( ! is_string( $source ) || 1 !== preg_match( $pattern, $source ) || ! isset( $external[strtolower( $source )] ) || ! is_string( $target ) || 1 !== preg_match( $pattern, $target ) || isset( $mapped[strtolower( $source )] ) || isset( $targets[strtolower( $target )] ) || isset( $local[strtolower( $target )] ) ) return self::error( 'person_mapping_invalid', 'Die ausdrücklich geprüfte Teilnehmerzuordnung ist ungültig, doppelt oder belegt bereits ein anderes archiviertes Teilnehmerprofil. Es wurde nichts gespeichert.' );
			$mapped[strtolower( $source )] = strtolower( $target ); $targets[strtolower( $target )] = true;
		}
		if ( count( $mapped ) !== count( $external ) ) return self::error( 'person_mapping_missing', 'Für mindestens ein archiviertes Feuer-Mannschaft-Profil fehlt die ausdrücklich geprüfte Zuordnung zu einem Teilnehmer der Zielwebsite. Es wurde nichts gespeichert.' );
		$person_service = new Person_Restore_Service();
		foreach ( $collection['people'] as $person ) { if ( isset( $external[strtolower( $person['uuid'] )] ) ) continue; $checked = $person_service->preview( $person ); if ( is_wp_error( $checked ) ) return $checked; }
		$people = array();
		foreach ( $collection['people'] as $person ) {
			if ( isset( $external[strtolower( $person['uuid'] )] ) ) continue;
			$restored = $person_service->create( $person );
			if ( is_wp_error( $restored ) ) { $restored->add( 'feuer_einsatz_collected_restore_people_partial', sprintf( __( 'Die Wiederherstellung der Teilnehmerprofile wurde nach %d erfolgreich geprüften Profilen gestoppt. Bereits gespeicherte Profile bleiben erhalten; prüfen Sie den vollständigen Fehler vor einem erneuten Versuch.', 'feuer-einsatz' ), count( $people ) ) ); return $restored; }
			$people[] = $restored;
		}
		$service = new Assignment_Restore_Service();
		$assignments = array();
		foreach ( $collection['assignments'] as $assignment ) { $source = strtolower( $assignment['data']['person_uuid'] ); $is_mapped = isset( $mapped[$source] ); if ( $is_mapped ) $assignment['data']['person_uuid'] = $mapped[$source]; $checked = $service->preview( $assignment, $collection['report']['uuid'], $is_mapped ); if ( is_wp_error( $checked ) ) { $checked->add( 'feuer_einsatz_collected_restore_people_prepared', __( 'Bereits vorbereitete Teilnehmerprofile bleiben erhalten. Es wurde noch kein Einsatzentwurf in diesem Lauf vorbereitet.', 'feuer-einsatz' ) ); return $checked; } $assignments[] = array( 'record' => $assignment, 'mapped' => $is_mapped ); }
		$zip = new ZipArchive(); if ( true !== $zip->open( $path, ZipArchive::CHECKCONS ) ) return self::error( 'archive_open', 'Das geprüfte Archiv konnte für die Einsatzvorbereitung nicht geöffnet werden. Bereits vorbereitete Teilnehmerprofile bleiben erhalten.' );
		try { $result = ( new Report_Restore_With_Media() )->prepare( $zip, $collection_job_uuid, $collection['report'], $author_id, $collection['records'] ); }
		finally { $zip->close(); }
		if ( is_wp_error( $result ) ) { $result->add( 'feuer_einsatz_collected_restore_people_prepared', __( 'Bereits vorbereitete Teilnehmerprofile bleiben erhalten. Prüfen Sie den vollständigen Fehler vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $result; }
		$after = is_link( $path ) ? false : hash_file( 'sha256', $path );
		if ( ! is_string( $after ) || ! hash_equals( $collection['archive_sha256'], $after ) ) return new WP_Error( 'feuer_einsatz_collected_restore_archive_changed', sprintf( __( 'Das Archiv wurde während der Einsatzvorbereitung geändert. Der unveröffentlichte Entwurf mit der WordPress-ID %d und bereits gespeicherte Teilschritte bleiben erhalten; prüfen Sie Archiv und Entwurf vor einem erneuten Versuch.', 'feuer-einsatz' ), $result['report']['id'] ) );
		$result['people'] = $people; $result['assignments'] = array();
		foreach ( $assignments as $assignment ) {
			$restored = $service->create( $assignment['record'], $assignment['mapped'] );
			if ( is_wp_error( $restored ) ) {
				$restored->add( 'feuer_einsatz_collected_restore_assignments_partial', sprintf( __( 'Die Wiederherstellung der Teilnehmerzuordnungen wurde beim Einsatzentwurf mit der WordPress-ID %1$d nach %2$d erfolgreich geprüften Zuordnungen gestoppt. Der Entwurf, Fotos und bereits gespeicherte Zuordnungen bleiben erhalten. Prüfen Sie die vollständige Fehlermeldung und die Teilnehmerzuordnung vor einem erneuten Versuch.', 'feuer-einsatz' ), $result['report']['id'], count( $result['assignments'] ) ) );
				return $restored;
			}
			$result['assignments'][] = $restored;
		}
		return $result;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_collected_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
