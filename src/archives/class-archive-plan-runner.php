<?php
/** Queues and advances a read-only archive preflight plan. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Runner {
	/** @return string|WP_Error */
	public static function queue( string $archive_uuid ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen keinen Wiederherstellungsplan erstellen.' );
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $archive_uuid ) ) return self::error( 'archive_id_invalid', 'Die Archiv-ID ist ungültig. Laden Sie den Archivkatalog neu.' );
		$table = Schema::table_names()['archives'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT file_path, status, format_version, sha256 FROM {$table} WHERE uuid = %s LIMIT 1", $archive_uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'catalog_read', 'Der Archivkatalog konnte nicht gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		if ( ! is_array( $row ) || 'verified' !== $row['status'] || ! in_array( (string) $row['format_version'], array( '2', '3', '4' ), true ) || ! is_string( $row['sha256'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row['sha256'] ) ) return self::error( 'archive_unverified', 'Das Archiv ist nicht als geprüftes Archivformat 2, 3 oder 4 verfügbar. Prüfen Sie es erneut im Archivkatalog.' );
		$path = Archive_Path_Policy::existing_zip( (string) $row['file_path'] );
		if ( is_wp_error( $path ) ) return $path;
		$state = array( 'archive_file' => (string) $row['file_path'], 'expected_sha256' => $row['sha256'], 'format_version' => (int) $row['format_version'], 'pages' => 0 );
		if ( 2 === $state['format_version'] ) { $state['legacy_sections'] = array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats', 'organizations' ); $state['legacy_check_references'] = true; $state['legacy_check_hierarchy'] = true; $state['legacy_check_standard_categories'] = true; $state['legacy_check_media'] = true; $state['legacy_check_people'] = true; $state['legacy_check_organizations'] = true; }
		return ( new Job_Repository() )->create( 'archive_plan', 0, $state );
	}

	/** @return true|WP_Error */
	public static function run_batch( Job_Repository $repository, string $uuid, string $token ) {
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( 2 === ( $state['format_version'] ?? null ) ) return Legacy_Archive_Plan_Runner::run_batch( $repository, $uuid, $token, $state );
		$name = $state['archive_file'] ?? null;
		$expected = $state['expected_sha256'] ?? null;
		$pages = $state['pages'] ?? null;
		if ( ! is_string( $name ) || ! is_string( $expected ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $expected ) || ! is_int( $pages ) || $pages < 0 ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Archivplan enthält ungültige Angaben. Die Aufgabe wurde gestoppt.' );
		$path = Archive_Path_Policy::existing_zip( $name );
		if ( is_wp_error( $path ) ) return $path;
		$coordinator = new Archive_Plan_Coordinator();
		if ( ! isset( $state['plan'] ) ) {
			$plan = $coordinator->prepare( $uuid, $path );
			if ( is_wp_error( $plan ) ) return $plan;
			if ( ! hash_equals( $expected, $plan['archive_sha256'] ) ) return self::error( 'archive_changed', 'Das Archiv wurde seit der Prüfung im Katalog geändert. Prüfen Sie es erneut und starten Sie einen neuen Plan.' );
			$state['plan'] = $plan;
			$saved = $repository->checkpoint( $uuid, $token, 'plan_prepared', 0, 0, $state );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		if ( ! is_array( $state['plan'] ) || ( $state['plan']['archive_sha256'] ?? null ) !== $expected ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Archivplan gehört nicht zum geprüften Archiv. Die Aufgabe wurde gestoppt.' );
		if ( isset( $state['verification_offset'] ) ) {
			$offset = $state['verification_offset'];
			$end = $state['plan']['offset'] ?? null;
			if ( ! is_int( $offset ) || ! is_int( $end ) || $offset < 0 || $offset > $end ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Prüfstand des Archivplans ist ungültig.' );
			$checkpoint = $state['plan']; $checkpoint['offset'] = $offset;
			$verified = $coordinator->next( $uuid, $path, $checkpoint, true );
			if ( is_wp_error( $verified ) ) return $verified;
			if ( $verified['done'] ) {
				if ( $offset !== $end ) return self::error( 'verification_incomplete', 'Die erneute Prüfung erreichte nicht das gespeicherte Ende des Archivplans. Erstellen Sie einen neuen Plan.' );
				return $repository->finish( $uuid, $token, true, 'plan_ready' );
			}
			if ( $verified['offset'] <= $offset || $verified['offset'] > $end ) return self::error( 'verification_invalid', 'Die erneute Prüfung des Archivplans liefert einen ungültigen Fortschritt. Erstellen Sie einen neuen Plan.' );
			$state['verification_offset'] = $verified['offset'];
			$saved = $repository->checkpoint( $uuid, $token, 'verifying_plan', 0, 0, $state );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		if ( isset( $state['reference_offset'] ) ) {
			if ( ! is_int( $state['reference_offset'] ) || $state['reference_offset'] < 0 ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Prüfstand der Archivzuordnungen ist ungültig.' );
			$references = $coordinator->check_references( $uuid, $path, $state['plan'], $state['reference_offset'] );
			if ( is_wp_error( $references ) ) return $references;
			if ( $references['done'] ) {
				$state['verification_offset'] = 0;
				$saved = $repository->checkpoint( $uuid, $token, 'verifying_plan', 0, 0, $state );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$state['reference_offset'] = $references['offset'];
			$saved = $repository->checkpoint( $uuid, $token, 'checking_references', 0, 0, $state );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		$next = $coordinator->next( $uuid, $path, $state['plan'] );
		if ( is_wp_error( $next ) ) return $next;
		if ( $next['done'] ) {
			$state['reference_offset'] = 0;
			$saved = $repository->checkpoint( $uuid, $token, 'checking_references', 0, 0, $state );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		$state['plan'] = $next;
		$state['pages'] = $pages + 1;
		$saved = $repository->checkpoint( $uuid, $token, 'planning_archive', 0, 0, $state );
		return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_plan_job_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
