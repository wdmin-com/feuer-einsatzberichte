<?php
/** Bounded, read-only collection of a report's photo records from an archive. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Report_Media_Job {
	/** @return string|WP_Error */
	public static function queue( string $archive_uuid, string $report_uuid ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen keine archivierten Einsatzfotos sammeln.' );
		$pattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD';
		if ( 1 !== preg_match( $pattern, $archive_uuid ) || 1 !== preg_match( $pattern, $report_uuid ) ) return self::error( 'identity_invalid', 'Die Archiv- oder Einsatz-ID ist ungültig. Die Fotosuche wurde nicht gestartet.' );
		$table = Schema::table_names()['archives'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT file_path, status, format_version, sha256 FROM {$table} WHERE uuid = %s LIMIT 1", $archive_uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'catalog_read', 'Der Archivkatalog konnte nicht gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		if ( ! is_array( $row ) || 'verified' !== $row['status'] || '4' !== (string) $row['format_version'] || ! is_string( $row['sha256'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row['sha256'] ) ) return self::error( 'archive_unverified', 'Das Archiv ist nicht als geprüftes Format-4-Archiv verfügbar. Prüfen Sie es erneut im Archivkatalog.' );
		$path = Archive_Path_Policy::existing_zip( (string) $row['file_path'] ); if ( is_wp_error( $path ) ) return $path;
		return ( new Job_Repository() )->create( 'archive_media_collect', 0, array( 'archive_file' => (string) $row['file_path'], 'expected_sha256' => $row['sha256'], 'report_uuid' => strtolower( $report_uuid ), 'pages' => 0 ) );
	}
	/** @return true|WP_Error */
	public static function run_batch( Job_Repository $repository, string $uuid, string $token ) {
		$state = $repository->owned_checkpoint( $uuid, $token ); if ( is_wp_error( $state ) ) return $state;
		$name = $state['archive_file'] ?? null; $hash = $state['expected_sha256'] ?? null; $report = $state['report_uuid'] ?? null; $pages = $state['pages'] ?? null;
		if ( ! is_string( $name ) || ! is_string( $hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $hash ) || ! is_string( $report ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $report ) || ! is_int( $pages ) || $pages < 0 ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Fortschritt der Fotosuche ist ungültig.' );
		$path = Archive_Path_Policy::existing_zip( $name ); if ( is_wp_error( $path ) ) return $path;
		$collector = new Archive_Report_Media_Collector();
		if ( ! isset( $state['collection'] ) ) {
			$collection = $collector->start( $uuid, $path, $report ); if ( is_wp_error( $collection ) ) return $collection;
			if ( ! hash_equals( $hash, $collection['archive_sha256'] ) ) return self::error( 'archive_changed', 'Das Archiv wurde seit der Katalogprüfung geändert. Prüfen Sie es erneut.' );
			$state['collection'] = $collection;
		} else {
			$collection = $state['collection'];
			if ( ! is_array( $collection ) || ( $collection['archive_sha256'] ?? null ) !== $hash || ( $collection['report_uuid'] ?? null ) !== $report || ! is_bool( $collection['done'] ?? null ) ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Fotosuchstand gehört nicht zum geprüften Archiv oder Einsatz.' );
			if ( $collection['done'] ) {
				$actual = hash_file( 'sha256', $path ); if ( ! is_string( $actual ) || ! hash_equals( $hash, $actual ) ) return self::error( 'archive_changed', 'Das Archiv wurde vor Abschluss der Fotosuche geändert. Starten Sie eine neue Prüfung.' );
				if ( ! empty( $collection['assignments'] ) ) {
					$people = ( new Archive_Report_People_Collection() )->next( $uuid, $path, $collection, $state['people_collection'] ?? null );
					if ( is_wp_error( $people ) ) return $people;
					$state['people_collection'] = $people;
					if ( ! $people['done'] ) {
						$saved = $repository->checkpoint( $uuid, $token, 'collecting_people', 0, 0, $state );
						return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
					}
				} else $state['people_collection'] = array( 'offset' => 0, 'done' => true, 'people' => array() );
				$saved = $repository->checkpoint( $uuid, $token, 'collecting_people', 0, 0, $state ); if ( is_wp_error( $saved ) ) return $saved;
				$seal = self::seal( $uuid, $state, false ); if ( is_wp_error( $seal ) ) return $seal;
				return $repository->finish( $uuid, $token, true, 'media_collection_ready' );
			}
			$next = $collector->next( $uuid, $path, $collection ); if ( is_wp_error( $next ) ) return $next;
			$state['collection'] = $next; $state['pages'] = $pages + 1;
		}
		$saved = $repository->checkpoint( $uuid, $token, 'collecting_media', 0, 0, $state );
		return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
	}
	/** Returns only a finished collection whose independent seal, archive and index still match. @return array|WP_Error */
	public static function completed( string $uuid ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen gesammelte Archivfotos nicht anzeigen.' );
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) ) return self::error( 'job_invalid', 'Die Aufgaben-ID der Fotosuche ist ungültig.' );
		$table = Schema::table_names()['jobs'];
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT checkpoint FROM {$table} WHERE uuid = %s AND job_type = %s AND status = %s AND stage = %s LIMIT 1", $uuid, 'archive_media_collect', 'completed', 'media_collection_ready' ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Der gespeicherte Fotosuchstand konnte nicht gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		if ( ! is_string( $json ) ) return self::error( 'not_complete', 'Die Fotosuche wurde nicht gefunden oder ist noch nicht abgeschlossen.' );
		$state = json_decode( $json, true ); $collection = is_array( $state ) ? ( $state['collection'] ?? null ) : null;
		if ( ! is_array( $state ) || ! is_array( $collection ) || 3 !== ( $collection['version'] ?? null ) || true !== ( $collection['done'] ?? null ) || ! is_string( $state['archive_file'] ?? null ) || ! is_string( $state['expected_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state['expected_sha256'] ) || ( $collection['archive_sha256'] ?? null ) !== $state['expected_sha256'] || ( $collection['report_uuid'] ?? null ) !== ( $state['report_uuid'] ?? null ) || ! is_string( $collection['report_uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $collection['report_uuid'] ) || ! is_array( $collection['report'] ?? null ) || ! is_string( $collection['report']['uuid'] ?? null ) || 0 !== strcasecmp( $collection['report']['uuid'], $collection['report_uuid'] ) || ! is_int( $collection['offset'] ?? null ) || $collection['offset'] < 0 || ! is_string( $collection['index_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $collection['index_sha256'] ) || ! is_array( $collection['records'] ?? null ) || ! array_is_list( $collection['records'] ) || count( $collection['records'] ) > 100 || ! is_array( $collection['assignments'] ?? null ) || ! array_is_list( $collection['assignments'] ) || count( $collection['assignments'] ) > 1000 ) return self::error( 'checkpoint_invalid', 'Der abgeschlossene Fotosuchstand ist unvollständig, ungültig oder stammt aus einer älteren Version. Starten Sie die Suche erneut.' );
		$seal = self::seal( $uuid, $state, true ); if ( is_wp_error( $seal ) ) return $seal;
		$path = Archive_Path_Policy::existing_zip( $state['archive_file'] ); if ( is_wp_error( $path ) ) return $path;
		$actual = hash_file( 'sha256', $path ); if ( ! is_string( $actual ) || ! hash_equals( $state['expected_sha256'], $actual ) ) return self::error( 'archive_changed', 'Das Archiv hat sich seit der Fotosuche geändert. Prüfen und sammeln Sie es erneut.' );
		$index = ( new Portable_Index_Stage() )->stage( $uuid, $path, $state['expected_sha256'] ); if ( is_wp_error( $index ) ) return $index;
		$size = filesize( $index['path'] );
		if ( ! hash_equals( $collection['index_sha256'], $index['sha256'] ) || false === $size || $size !== $collection['offset'] ) return self::error( 'index_incomplete', 'Der Fotosuchstand stimmt nicht mit dem vollständigen geprüften Archivindex überein. Starten Sie die Suche erneut.' );
		$people = $state['people_collection'] ?? null;
		if ( ! is_array( $people ) || true !== ( $people['done'] ?? null ) || ! is_array( $people['people'] ?? null ) || ! array_is_list( $people['people'] ) || count( $people['people'] ) !== count( $collection['assignments'] ) ) return self::error( 'people_incomplete', 'Die Suche nach den archivierten Teilnehmerprofilen ist unvollständig. Starten Sie die Suche erneut.' );
		return array( 'archive_file' => $state['archive_file'], 'archive_sha256' => $state['expected_sha256'], 'report_uuid' => $collection['report_uuid'], 'report' => $collection['report'], 'records' => $collection['records'], 'assignments' => $collection['assignments'], 'people' => $people['people'] );
	}
	private static function seal( string $uuid, array $state, bool $must_exist ) {
		$json = wp_json_encode( $state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) return self::error( 'seal_encode', 'Der Fotosuchstand konnte nicht für die Integritätsprüfung aufbereitet werden.' );
		$name = 'feuer_einsatz_media_collect_seal_' . hash( 'sha256', strtolower( $uuid ) ); $expected = hash( 'sha256', $json );
		if ( ! $must_exist ) add_option( $name, $expected, '', false );
		$actual = get_option( $name, false );
		return is_string( $actual ) && hash_equals( $expected, $actual ) ? true : self::error( 'seal_mismatch', 'Die unabhängige Prüfsumme des Fotosuchstands fehlt oder stimmt nicht. Starten Sie die Suche erneut.' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_collect_job_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
