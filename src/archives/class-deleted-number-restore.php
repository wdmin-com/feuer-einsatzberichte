<?php
/** Restores a deleted report's reserved number without reusing its old post ID. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Deleted_Number_Restore {
	/** Caller must verify the archive, confirm the record is deleted and exclude concurrent restores. @return array{number:string,action:string}|WP_Error */
	public function restore( array $record ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen reservierte Einsatznummern nicht wiederherstellen.' );
		return $this->restore_for_job( $record );
	}
	/** The caller must own an explicitly authorized restore job. @return array|WP_Error */
	public function restore_for_job( array $record ) {
		global $wpdb;
		$number = $record['number'] ?? null; $uuid = $record['report_uuid'] ?? null; $created = $record['created_at'] ?? null;
		if ( 'deleted' !== ( $record['status'] ?? null ) || ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || ( strlen( $number ) === 20 && strcmp( $number, '18446744073709551615' ) > 0 ) || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! self::datetime( $created ) ) return self::error( 'record_invalid', 'Die archivierte Reservierung eines gelöschten Einsatzes ist ungültig. Es wurde keine Nummer gespeichert.' );
		$tables = Schema::table_names(); $table = $tables['report_numbers'];
		$live = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s LIMIT 1", $uuid ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read_failed', 'Die vorhandenen Einsatzidentitäten konnten nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( null !== $live ) return self::error( 'report_exists', 'Die UUID des gelöschten Einsatzes wird auf der Zielwebsite bereits von einem vorhandenen Beitrag verwendet. Es wurde keine Reservierung angelegt.' );
		$existing = $this->existing( $table, $number, $uuid, $created );
		if ( is_wp_error( $existing ) || is_array( $existing ) ) return $existing;
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (number, post_id, report_uuid, created_at) VALUES (%s, NULL, %s, %s)", $number, strtolower( $uuid ), $created ) );
		$confirmed = $this->existing( $table, $number, $uuid, $created );
		if ( is_wp_error( $confirmed ) ) return $confirmed;
		if ( is_array( $confirmed ) ) return array( 'number' => $number, 'action' => 1 === $inserted ? 'created' : 'unchanged' );
		return self::error( 'write_unconfirmed', 'Die Reservierung konnte nicht gespeichert oder bestätigt werden. Prüfen Sie die Nummerntabelle und das Serverprotokoll, bevor Sie den Vorgang wiederholen.' );
	}
	private function existing( string $table, string $number, string $uuid, string $created ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT number, post_id, report_uuid, created_at FROM {$table} WHERE number = %s OR report_uuid = %s LIMIT 2", $number, $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Vorhandene Einsatznummern konnten nicht verglichen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( ! $rows ) return null;
		if ( 1 === count( $rows ) && (string) $rows[0]['number'] === $number && null === $rows[0]['post_id'] && 0 === strcasecmp( (string) $rows[0]['report_uuid'], $uuid ) && $rows[0]['created_at'] === $created ) return array( 'number' => $number, 'action' => 'unchanged' );
		return new WP_Error( 'feuer_einsatz_deleted_number_conflict', sprintf( __( 'Die archivierte Einsatznummer %s oder UUID ist auf der Zielwebsite bereits anders belegt. Es wurde keine bestehende Reservierung geändert.', 'feuer-einsatz' ), $number ) );
	}
	private static function datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false;
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_deleted_number_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
