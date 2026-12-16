<?php
/** Internal insertion of local participant snapshots from a verified archive. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Person_Restore_Service {
	/**
	 * External Mannschaft IDs need explicit site-specific mapping and are not
	 * automatically created. This does not restore assignments or make a backup.
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record ) {
		global $wpdb;
		$decision = $this->preview( $record ); if ( is_wp_error( $decision ) ) return $decision;
		$data = $record['data'];
		$fields = array( 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status', 'source_hash', 'last_synced_at', 'created_at', 'updated_at' );
		$planner = new Person_Match_Planner();
		if ( 'skip_identical' === $decision['action'] ) return array( 'id' => (int) $decision['local_id'], 'action' => 'unchanged' );
		$values = array_intersect_key( $data, array_flip( $fields ) );
		$values['uuid'] = strtolower( $record['uuid'] );
		$inserted = $wpdb->insert( Schema::table_names()['people'], $values );
		if ( 1 !== $inserted ) {
			$retry = $planner->plan_record( $record );
			if ( is_wp_error( $retry ) ) return $retry;
			if ( 'skip_identical' === $retry['action'] ) return array( 'id' => (int) $retry['local_id'], 'action' => 'unchanged' );
			if ( 'create' !== $retry['action'] ) return self::conflict( $retry );
			return self::error( 'write_failed', 'Der Teilnehmer konnte nicht gespeichert werden. Prüfen Sie Datenbankverbindung, eindeutige Indizes und Serverprotokoll.' );
		}
		$id = (int) $wpdb->insert_id;
		$confirmed = $planner->plan_record( $record );
		if ( is_wp_error( $confirmed ) ) { $confirmed->add( 'feuer_einsatz_person_restore_partial', sprintf( __( 'Der Teilnehmer mit der lokalen ID %d wurde bereits geschrieben. Prüfen Sie den Datenbankzustand, bevor Sie fortfahren.', 'feuer-einsatz' ), $id ) ); return $confirmed; }
		if ( $id < 1 || 'skip_identical' !== $confirmed['action'] || (int) $confirmed['local_id'] !== $id ) return new WP_Error( 'feuer_einsatz_person_restore_partial', sprintf( __( 'Der Teilnehmer mit der lokalen ID %d wurde geschrieben, stimmt aber nicht vollständig mit dem Archiv überein. Prüfen Sie ihn und das Serverprotokoll.', 'feuer-einsatz' ), $id ) );
		return array( 'id' => $id, 'action' => 'created' );
	}

	/** Read-only validation and conflict check. @return array|WP_Error */
	public function preview( array $record ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Teilnehmer nicht wiederherstellen.' );
		$fields = array( 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status', 'source_hash', 'last_synced_at', 'created_at', 'updated_at' );
		if ( is_array( $record['data'] ?? null ) && ( $unknown = array_diff( array_keys( $record['data'] ), $fields ) ) ) return new WP_Error( 'feuer_einsatz_person_restore_unknown_fields', sprintf( __( 'Der archivierte Teilnehmer enthält unbekannte Felder: %s. Sie wurden nicht stillschweigend verworfen; es wurde nichts gespeichert.', 'feuer-einsatz' ), implode( ', ', array_map( 'strval', $unknown ) ) ) );
		$planner = new Person_Match_Planner();
		$decision = $planner->plan_record( $record );
		if ( is_wp_error( $decision ) ) return $decision;
		$data = $record['data'];
		$valid = $this->validate_data( $data );
		if ( is_wp_error( $valid ) ) return $valid;
		if ( 'mannschaft' === $data['source_plugin'] ) return self::error( 'source_mapping_required', 'Der Teilnehmer stammt aus Feuer-Mannschaft. Seine Herkunfts-ID gehört zur Quellwebsite und muss vor einer Wiederherstellung ausdrücklich einem Profil der Zielwebsite zugeordnet werden. Es wurde kein Teilnehmer angelegt.' );
		if ( ! in_array( $decision['action'], array( 'skip_identical', 'create' ), true ) ) return self::conflict( $decision );
		return $decision;
	}

	/** @return true|WP_Error */
	private function validate_data( array $data ) {
		if ( ! array_key_exists( 'source_id', $data ) ) return self::error( 'source_invalid', 'Die Herkunfts-ID des archivierten Teilnehmers fehlt. Es wurde nichts übernommen.' );
		foreach ( array( 'first_name' => 150, 'last_name' => 150, 'job_title' => 191, 'rank_title' => 191 ) as $field => $limit ) {
			$value = $data[ $field ] ?? null;
			if ( ! is_string( $value ) || 1 !== preg_match( '/^.{0,' . $limit . '}$/us', $value ) ) return self::error( 'field_invalid', sprintf( __( 'Das archivierte Teilnehmerfeld %s fehlt oder überschreitet die zulässige Länge. Es wurde nichts übernommen.', 'feuer-einsatz' ), $field ) );
		}
		if ( '' === trim( $data['first_name'] . $data['last_name'] ) || ! in_array( $data['profile_status'] ?? null, array( 'active', 'inactive', 'archived', 'missing' ), true ) ) return self::error( 'profile_invalid', 'Das archivierte Teilnehmerprofil enthält keinen Namen oder einen ungültigen Status. Es wurde nichts übernommen.' );
		foreach ( array( 'function_values', 'education_values', 'lehrgang_values' ) as $field ) {
			$value = $data[ $field ] ?? null;
			$list = is_string( $value ) ? json_decode( $value, true ) : null;
			if ( ! is_array( $list ) || ! array_is_list( $list ) ) return self::error( 'choices_invalid', sprintf( __( 'Die archivierte Teilnehmerliste %s ist kein gültiges JSON-Array. Es wurde nichts übernommen.', 'feuer-einsatz' ), $field ) );
			foreach ( $list as $item ) if ( ! is_string( $item ) || 1 !== preg_match( '/^.{1,191}$/us', $item ) ) return self::error( 'choice_invalid', sprintf( __( 'Die archivierte Teilnehmerliste %s enthält einen ungültigen oder zu langen Eintrag. Es wurde nichts übernommen.', 'feuer-einsatz' ), $field ) );
		}
		if ( ! is_string( $data['source_hash'] ?? null ) || ( '' !== $data['source_hash'] && 1 !== preg_match( '/^[a-f0-9]{64}$/D', $data['source_hash'] ) ) || ! self::valid_datetime( $data['created_at'] ?? null ) || ! self::valid_datetime( $data['updated_at'] ?? null ) || ! array_key_exists( 'last_synced_at', $data ) || ( null !== $data['last_synced_at'] && ! self::valid_datetime( $data['last_synced_at'] ) ) ) return self::error( 'metadata_invalid', 'Der archivierte Teilnehmer enthält einen ungültigen Prüfwert oder ungültige Zeitangaben. Es wurde nichts übernommen.' );
		return true;
	}
	private static function valid_datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts ) ) return false;
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) && (int) $parts[4] < 24 && (int) $parts[5] < 60 && (int) $parts[6] < 60;
	}
	private static function conflict( array $decision ): WP_Error { return new WP_Error( 'feuer_einsatz_person_restore_conflict', sprintf( __( 'Der Teilnehmer mit der UUID %1$s kann wegen des Konflikts %2$s nicht automatisch erstellt werden. Ein vorhandenes Profil wurde nicht überschrieben.', 'feuer-einsatz' ), $decision['uuid'] ?? '', $decision['action'] ?? 'unknown' ) ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_person_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
