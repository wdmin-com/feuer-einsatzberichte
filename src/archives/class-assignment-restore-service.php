<?php
/** Internal insertion of archived historical participant assignments. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Assignment_Restore_Service {
	/**
	 * Accepts a verified archival record only. External participant mapping,
	 * conflict resolution, backup and complete restore orchestration are separate.
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record, bool $allow_mapped_external = false ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen historische Teilnehmerzuordnungen nicht wiederherstellen.' );
		$valid = $this->validate( $record ); if ( is_wp_error( $valid ) ) return $valid;
		$data = $record['data'] ?? null;
		$tables = Schema::table_names();
		$report = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s AND p.post_type = %s LIMIT 1", $data['report_uuid'], Report_Type::NAME ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read_failed', 'Der zugehörige Einsatz konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		$person = $wpdb->get_row( $wpdb->prepare( "SELECT id, source_plugin FROM {$tables['people']} WHERE uuid = %s LIMIT 1", $data['person_uuid'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'person_read_failed', 'Der zugehörige Teilnehmer konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( null === $report || ! is_array( $person ) ) return self::error( 'mapping_missing', 'Der Einsatz oder Teilnehmer der archivierten Zuordnung fehlt auf der Zielwebsite. Stellen Sie beide zuerst wieder her und prüfen Sie die Zuordnung.' );
		if ( 'local' !== $person['source_plugin'] && ! ( $allow_mapped_external && 'mannschaft' === $person['source_plugin'] ) ) return self::error( 'source_mapping_required', 'Der zugehörige Teilnehmer stammt aus Feuer-Mannschaft. Sein Profil muss vor der Wiederherstellung ausdrücklich für die Zielwebsite zugeordnet werden.' );
		$report_id = (int) $report; $person_id = (int) $person['id'];
		$existing = $this->existing( $tables['assignments'], $record, $report_id, $person_id );
		if ( is_wp_error( $existing ) || is_array( $existing ) ) return $existing;
		// Bind the insertion to the exact rows reviewed above, not just their mutable UUIDs.
		$sql = $wpdb->prepare( "INSERT INTO {$tables['assignments']} (uuid, report_id, person_id, function_label, person_name_snapshot, created_at) SELECT %s, r.post_id, pe.id, %s, %s, %s FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} po ON po.ID = r.post_id INNER JOIN {$tables['people']} pe ON pe.uuid = %s WHERE r.uuid = %s AND po.post_type = %s AND pe.source_plugin = %s AND r.post_id = %d AND pe.id = %d", strtolower( $record['uuid'] ), $data['function_label'], $data['person_name_snapshot'], $data['created_at'], $data['person_uuid'], $data['report_uuid'], Report_Type::NAME, $person['source_plugin'], $report_id, $person_id );
		$inserted = $wpdb->query( $sql );
		if ( 1 !== $inserted ) {
			$retry = $this->existing( $tables['assignments'], $record, $report_id, $person_id );
			if ( is_wp_error( $retry ) || is_array( $retry ) ) return $retry;
			return self::error( 'write_failed', 'Die historische Teilnehmerzuordnung konnte nicht gespeichert werden oder ihre Zuordnung hat sich geändert. Prüfen Sie die Datenbank und das Serverprotokoll.' );
		}
		$id = (int) $wpdb->insert_id;
		$confirmed = $this->existing( $tables['assignments'], $record, $report_id, $person_id );
		if ( is_wp_error( $confirmed ) ) { $confirmed->add( 'feuer_einsatz_assignment_restore_partial', sprintf( __( 'Die Zuordnung mit der lokalen ID %d wurde bereits geschrieben. Prüfen Sie sie vor einem weiteren Lauf.', 'feuer-einsatz' ), $id ) ); return $confirmed; }
		if ( ! is_array( $confirmed ) || $id < 1 || $confirmed['id'] !== $id ) return new WP_Error( 'feuer_einsatz_assignment_restore_partial', sprintf( __( 'Die Zuordnung mit der lokalen ID %d wurde geschrieben, konnte aber nicht vollständig bestätigt werden. Prüfen Sie die Datenbank vor einem weiteren Lauf.', 'feuer-einsatz' ), $id ) );
		return array( 'id' => $id, 'action' => 'created' );
	}

	/** Validate archive fields without writing. @return true|WP_Error */
	private function validate( array $record ) {
		$data = $record['data'] ?? null;
		$fields = array( 'report_uuid', 'person_uuid', 'function_label', 'person_name_snapshot', 'created_at' );
		if ( is_array( $data ) && ( $unknown = array_diff( array_keys( $data ), $fields ) ) ) return new WP_Error( 'feuer_einsatz_assignment_restore_unknown_fields', sprintf( __( 'Die archivierte Teilnehmerzuordnung enthält unbekannte Felder: %s. Sie wurden nicht stillschweigend verworfen; es wurde nichts gespeichert.', 'feuer-einsatz' ), implode( ', ', array_map( 'strval', $unknown ) ) ) );
		if ( ! self::valid_uuid( $record['uuid'] ?? null ) || ! is_array( $data ) || ! self::valid_uuid( $data['report_uuid'] ?? null ) || ! self::valid_uuid( $data['person_uuid'] ?? null ) || ! is_string( $data['function_label'] ?? null ) || 1 !== preg_match( '/^.{1,191}$/us', $data['function_label'] ) || ! is_string( $data['person_name_snapshot'] ?? null ) || 1 !== preg_match( '/^.{1,301}$/us', $data['person_name_snapshot'] ) || ! self::valid_datetime( $data['created_at'] ?? null ) ) return self::error( 'record_invalid', 'Die archivierte Teilnehmerzuordnung enthält eine ungültige ID, Funktion, historischen Namen oder ungültiges Erstellungsdatum. Es wurde nichts übernommen.' );
		return true;
	}

	/** Read-only check; concurrent edits can still cause create() to fail later. @return true|WP_Error */
	public function preview( array $record, string $report_uuid, bool $allow_mapped_external = false ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen historische Teilnehmerzuordnungen nicht prüfen.' );
		$valid = $this->validate( $record ); if ( is_wp_error( $valid ) ) return $valid;
		if ( ! self::valid_uuid( $report_uuid ) || 0 !== strcasecmp( $report_uuid, $record['data']['report_uuid'] ) ) return self::error( 'report_mismatch', 'Die Teilnehmerzuordnung gehört nicht zum ausgewählten archivierten Einsatz. Es wurde nichts gespeichert.' );
		$tables = Schema::table_names(); $person = $wpdb->get_row( $wpdb->prepare( "SELECT id, source_plugin FROM {$tables['people']} WHERE uuid = %s LIMIT 1", $record['data']['person_uuid'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'person_read_failed', 'Der zugehörige Teilnehmer konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( ! is_array( $person ) ) return self::error( 'mapping_missing', 'Ein Teilnehmer der archivierten Zuordnung fehlt auf der Zielwebsite. Stellen Sie ihn zuerst wieder her und prüfen Sie die Zuordnung. Es wurde kein Einsatz vorbereitet.' );
		if ( 'local' !== $person['source_plugin'] && ! ( $allow_mapped_external && 'mannschaft' === $person['source_plugin'] ) ) return self::error( 'source_mapping_required', 'Der zugehörige Teilnehmer stammt aus Feuer-Mannschaft. Sein Profil muss vor der Wiederherstellung ausdrücklich für die Zielwebsite zugeordnet werden. Es wurde kein Einsatz vorbereitet.' );
		$report = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$tables['reports']} WHERE uuid = %s LIMIT 1", $report_uuid ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read_failed', 'Der zugehörige Einsatz konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( null === $report ) {
			$collision = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tables['assignments']} WHERE uuid = %s LIMIT 1", $record['uuid'] ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Die vorhandene Teilnehmerzuordnung konnte nicht geprüft werden. Prüfen Sie Datenbank und Serverprotokoll.' );
			return null === $collision ? true : self::error( 'identity_conflict', 'Eine vorhandene Teilnehmerzuordnung mit derselben UUID gehört nicht zum vorbereiteten Einsatz. Sie wurde nicht überschrieben.' );
		}
		$existing = $this->existing( $tables['assignments'], $record, (int) $report, (int) $person['id'] );
		return is_wp_error( $existing ) ? $existing : true;
	}

	/** @return array{id:int,action:string}|WP_Error|null */
	private function existing( string $table, array $record, int $report_id, int $person_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, report_id, person_id, function_label, person_name_snapshot, created_at FROM {$table} WHERE uuid = %s LIMIT 1", $record['uuid'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Die vorhandene Teilnehmerzuordnung konnte nicht geprüft werden. Prüfen Sie Datenbank und Serverprotokoll.' );
		if ( is_array( $row ) ) {
			$data = $record['data'];
			if ( (int) $row['report_id'] === $report_id && (int) $row['person_id'] === $person_id && $row['function_label'] === $data['function_label'] && $row['person_name_snapshot'] === $data['person_name_snapshot'] && $row['created_at'] === $data['created_at'] ) return array( 'id' => (int) $row['id'], 'action' => 'unchanged' );
			return self::error( 'identity_conflict', 'Eine vorhandene Teilnehmerzuordnung mit derselben UUID enthält andere Daten. Sie wurde nicht überschrieben.' );
		}
		$pair = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE report_id = %d AND person_id = %d LIMIT 1", $report_id, $person_id ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'pair_read_failed', 'Die bestehende Einsatz-Teilnehmer-Zuordnung konnte nicht geprüft werden. Prüfen Sie Datenbank und Serverprotokoll.' );
		return null !== $pair ? self::error( 'pair_conflict', 'Für diesen Einsatz und Teilnehmer existiert bereits eine andere historische Zuordnung. Sie wurde nicht überschrieben.' ) : null;
	}
	private static function valid_uuid( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value ); }
	private static function valid_datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts ) ) return false;
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) && (int) $parts[4] < 24 && (int) $parts[5] < 60 && (int) $parts[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_assignment_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
