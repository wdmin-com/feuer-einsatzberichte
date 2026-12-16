<?php
/** Internal insertion of archived participating organizations. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Organization_Restore_Service {
	/**
	 * The caller must provide a verified archive record. This method is not a
	 * complete restore workflow and does not resolve conflicts or make backups.
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Organisationen nicht wiederherstellen.' );
		$fields = array( 'name', 'color', 'post_link', 'is_archived', 'sort_order', 'created_at', 'updated_at' );
		if ( is_array( $record['data'] ?? null ) && ( $unknown = array_diff( array_keys( $record['data'] ), $fields ) ) ) return new WP_Error( 'feuer_einsatz_organization_restore_unknown_fields', sprintf( __( 'Die archivierte Organisation enthält unbekannte Felder: %s. Sie wurden nicht stillschweigend verworfen; es wurde nichts gespeichert.', 'feuer-einsatz' ), implode( ', ', array_map( 'strval', $unknown ) ) ) );
		$planner = new Organization_Match_Planner();
		$decision = $planner->plan_record( $record );
		if ( is_wp_error( $decision ) ) return $decision;
		$data = $record['data'];
		if ( ! self::valid_datetime( $data['created_at'] ?? null ) || ! self::valid_datetime( $data['updated_at'] ?? null ) ) return self::error( 'dates_invalid', 'Die archivierte Organisation enthält kein gültiges Erstellungs- oder Änderungsdatum. Sie wurde nicht übernommen.' );
		if ( 'skip_identical' === $decision['action'] ) return array( 'id' => (int) $decision['local_id'], 'action' => 'unchanged' );
		if ( 'create' !== $decision['action'] ) return self::conflict( $decision );
		$table = Schema::table_names()['organizations'];
		$values = array( 'uuid' => strtolower( $record['uuid'] ), 'name' => $data['name'], 'color' => $data['color'], 'post_link' => $data['post_link'], 'is_archived' => (int) $data['is_archived'], 'sort_order' => (int) $data['sort_order'], 'created_at' => $data['created_at'], 'updated_at' => $data['updated_at'] );
		$inserted = $wpdb->insert( $table, $values );
		if ( 1 !== $inserted ) {
			// An independent writer may have inserted the same UUID after planning.
			$retry = $planner->plan_record( $record );
			if ( is_wp_error( $retry ) ) return $retry;
			if ( 'skip_identical' === $retry['action'] ) return array( 'id' => (int) $retry['local_id'], 'action' => 'unchanged' );
			if ( 'create' !== $retry['action'] ) return self::conflict( $retry );
			return self::error( 'write_failed', 'Die Organisation konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung, eindeutige Indizes und das Serverprotokoll.' );
		}
		$id = (int) $wpdb->insert_id;
		$confirmed = $planner->plan_record( $record );
		if ( is_wp_error( $confirmed ) ) return $confirmed;
		if ( $id < 1 || 'skip_identical' !== $confirmed['action'] || (int) $confirmed['local_id'] !== $id ) return new WP_Error( 'feuer_einsatz_organization_restore_partial', sprintf( __( 'Die Organisation mit der lokalen ID %d wurde geschrieben, stimmt aber nicht vollständig mit dem Archiv überein. Prüfen Sie diese Organisation und das Serverprotokoll, bevor Sie fortfahren.', 'feuer-einsatz' ), $id ) );
		return array( 'id' => $id, 'action' => 'created' );
	}

	private static function valid_datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts ) ) return false;
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) && (int) $parts[4] < 24 && (int) $parts[5] < 60 && (int) $parts[6] < 60;
	}
	private static function conflict( array $decision ): WP_Error { return new WP_Error( 'feuer_einsatz_organization_restore_conflict', sprintf( __( 'Die Organisation mit der UUID %1$s kann wegen des Konflikts %2$s nicht automatisch erstellt werden. Die vorhandene Organisation wurde nicht überschrieben.', 'feuer-einsatz' ), $decision['uuid'] ?? '', $decision['action'] ?? 'unknown' ) ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_organization_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
