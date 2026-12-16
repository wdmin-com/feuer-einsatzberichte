<?php
/** Read-only planning for historical report and participant assignments. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Assignment_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		global $wpdb;
		if ( 'assignments' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'part_invalid', 'Für den Zuordnungsplan wurde keine Teilnehmerzuordnungsportion angegeben.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$tables = Schema::table_names();
		$seen = array();
		$results = array();
		foreach ( $records as $record ) {
			$uuid = strtolower( $record['uuid'] );
			$data = $record['data'];
			$unknown = array_diff( array_keys( $data ), array( 'report_uuid', 'person_uuid', 'function_label', 'person_name_snapshot', 'created_at' ) );
			if ( $unknown ) return new WP_Error( 'feuer_einsatz_archive_assignment_plan_unknown_fields', sprintf( __( 'Die archivierte Teilnehmerzuordnung enthält unbekannte Felder: %s. Ein vollständiger Vergleich ist nicht möglich; der Importplan wurde gestoppt.', 'feuer-einsatz' ), implode( ', ', array_map( 'strval', $unknown ) ) ) );
			if ( isset( $seen[ $uuid ] ) ) return self::error( 'duplicate_uuid', 'Eine Teilnehmerzuordnungsportion enthält dieselbe dauerhafte ID mehrfach.' );
			$seen[ $uuid ] = true;
			if ( ! self::valid_uuid( $data['report_uuid'] ?? null ) || ! self::valid_uuid( $data['person_uuid'] ?? null ) || ! is_string( $data['function_label'] ?? null ) || ! is_string( $data['person_name_snapshot'] ?? null ) || ! is_string( $data['created_at'] ?? null ) ) return self::error( 'record_invalid', 'Eine Teilnehmerzuordnung enthält eine ungültige Einsatz-ID, Teilnehmer-ID oder historische Angabe.' );
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, report_id, person_id, function_label, person_name_snapshot, created_at FROM {$tables['assignments']} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Die vorhandene Teilnehmerzuordnung konnte nicht geprüft werden. Prüfen Sie die Datenbank und das Serverprotokoll.' );
			$report_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$tables['reports']} WHERE uuid = %s LIMIT 1", $data['report_uuid'] ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'report_read_failed', 'Die Einsatz-ID der Teilnehmerzuordnung konnte nicht geprüft werden. Prüfen Sie die Datenbank.' );
			$person_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tables['people']} WHERE uuid = %s LIMIT 1", $data['person_uuid'] ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'person_read_failed', 'Die Teilnehmer-ID der Zuordnung konnte nicht geprüft werden. Prüfen Sie die Datenbank.' );
			$decision = array( 'uuid' => $uuid, 'source' => $data, 'action' => 'needs_mapping' );
			if ( is_array( $existing ) ) {
				$matches = null !== $report_id && null !== $person_id && (int) $existing['report_id'] === (int) $report_id && (int) $existing['person_id'] === (int) $person_id && $existing['function_label'] === $data['function_label'] && $existing['person_name_snapshot'] === $data['person_name_snapshot'] && $existing['created_at'] === $data['created_at'];
				$decision['action'] = $matches ? 'skip_identical' : 'conflict_existing';
				$decision['local'] = $existing;
			} elseif ( null !== $report_id && null !== $person_id ) {
				$pair = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, report_id, person_id, function_label, person_name_snapshot FROM {$tables['assignments']} WHERE report_id = %d AND person_id = %d LIMIT 1", (int) $report_id, (int) $person_id ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) return self::error( 'pair_read_failed', 'Eine bestehende Einsatz-Teilnehmer-Zuordnung konnte nicht geprüft werden. Prüfen Sie die Datenbank.' );
				$decision['action'] = is_array( $pair ) ? 'conflict_pair' : 'create';
				if ( is_array( $pair ) ) $decision['local'] = $pair;
			}
			$results[] = $decision;
		}
		return $results;
	}

	private static function valid_uuid( $uuid ): bool {
		return is_string( $uuid ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_assignment_plan_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
