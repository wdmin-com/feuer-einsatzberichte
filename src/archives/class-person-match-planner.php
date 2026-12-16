<?php
/** Read-only participant identity and source collision planning. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Person_Match_Planner {
	/** @return array<string, mixed>|WP_Error */
	public function plan_record( array $record ) {
		global $wpdb;
		$uuid = $record['uuid'] ?? null;
		$data = $record['data'] ?? null;
		if ( is_array( $data ) ) {
			$fields = array( 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status', 'source_hash', 'last_synced_at', 'created_at', 'updated_at' );
			$missing = array_diff( $fields, array_keys( $data ) );
			$unknown = array_diff( array_keys( $data ), $fields );
			if ( $missing || $unknown ) return new WP_Error( 'feuer_einsatz_archive_person_fields_incomplete', sprintf( __( 'Die archivierte Teilnehmerkarte kann nicht vollständig verglichen werden. Fehlende Felder: %1$s. Unbekannte Felder: %2$s. Der Importplan wurde gestoppt.', 'feuer-einsatz' ), $missing ? implode( ', ', $missing ) : '–', $unknown ? implode( ', ', array_map( 'strval', $unknown ) ) : '–' ) );
		}
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! is_array( $data ) || ! in_array( $data['source_plugin'] ?? null, array( 'local', 'mannschaft' ), true ) || ! is_string( $data['first_name'] ?? null ) || ! is_string( $data['last_name'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_archive_person_invalid', __( 'Ein archivierter Teilnehmer enthält eine ungültige UUID, Herkunft oder Namensstruktur. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$source_id = $data['source_id'] ?? null;
		foreach ( array( 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status' ) as $field ) {
			if ( isset( $data[ $field ] ) && ! is_string( $data[ $field ] ) ) return new WP_Error( 'feuer_einsatz_archive_person_field_invalid', __( 'Ein archivierter Teilnehmer enthält ein ungültiges Profilfeld. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
		}
		if ( ( 'local' === $data['source_plugin'] && null !== $source_id ) || ( 'mannschaft' === $data['source_plugin'] && ( ! is_scalar( $source_id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $source_id ) ) ) ) {
			return new WP_Error( 'feuer_einsatz_archive_person_source_invalid', __( 'Die Herkunfts-ID eines archivierten Teilnehmers ist ungültig. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['people'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return new WP_Error( 'feuer_einsatz_archive_person_read_failed', __( 'Ein Teilnehmer konnte nicht anhand seiner UUID verglichen werden. Prüfen Sie die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		if ( is_array( $row ) ) {
			$fields = array( 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status' );
			$same = true;
			foreach ( $fields as $field ) if ( (string) ( $row[ $field ] ?? '' ) !== (string) ( $data[ $field ] ?? '' ) ) $same = false;
			foreach ( array( 'source_hash', 'last_synced_at', 'created_at', 'updated_at' ) as $field ) if ( array_key_exists( $field, $data ) && ( $row[ $field ] ?? null ) !== $data[ $field ] ) $same = false;
			return array( 'action' => $same ? 'skip_identical' : 'conflict_local_change', 'uuid' => $uuid, 'local_id' => (int) $row['id'], 'local' => $row, 'source' => $data );
		}
		if ( 'mannschaft' === $data['source_plugin'] ) {
			$collision = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, first_name, last_name FROM {$table} WHERE source_plugin = %s AND source_id = %d LIMIT 1", 'mannschaft', (int) $source_id ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) return new WP_Error( 'feuer_einsatz_archive_person_source_read_failed', __( 'Die Herkunftszuordnung eines Teilnehmers konnte nicht geprüft werden. Prüfen Sie die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
			if ( is_array( $collision ) ) return array( 'action' => 'conflict_source_identity', 'uuid' => $uuid, 'source' => $data, 'local' => $collision );
		}
		return array( 'action' => 'create', 'uuid' => $uuid, 'source' => $data );
	}
}
