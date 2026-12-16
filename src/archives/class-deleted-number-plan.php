<?php
/** Read-only conflict analysis before restoring a deleted report's reserved number. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Deleted_Number_Plan {
	/** @return array{number:string,report_uuid:string,action:string,reason:string}|WP_Error */
	public function inspect( array $record ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsatznummern nicht prüfen.' );
		return $this->inspect_for_job( $record );
	}
	/** The caller must have authorized the archive-planning job. @return array|WP_Error */
	public function inspect_for_job( array $record ) {
		global $wpdb;
		$number = $record['number'] ?? null; $uuid = $record['report_uuid'] ?? null; $created = $record['created_at'] ?? null;
		if ( 'deleted' !== ( $record['status'] ?? null ) || ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || ( strlen( $number ) === 20 && strcmp( $number, '18446744073709551615' ) > 0 ) || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! self::datetime( $created ) ) return self::error( 'invalid', 'Die archivierte Reservierung eines gelöschten Einsatzes ist ungültig. Eine Wiederherstellung wurde nicht geplant.' );
		$tables = Schema::table_names();
		$live = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s LIMIT 1", $uuid ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read', 'Die vorhandenen Einsatzidentitäten konnten nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT number, post_id, report_uuid, created_at FROM {$tables['report_numbers']} WHERE number = %s OR report_uuid = %s LIMIT 2", $number, $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'number_read', 'Vorhandene Einsatznummern konnten nicht verglichen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		$action = 'conflict'; $reason = 'Die Nummer oder UUID ist auf der Zielwebsite bereits anders belegt.';
		if ( null !== $live ) $reason = 'Die UUID wird bereits von einem vorhandenen WordPress-Beitrag verwendet.';
		elseif ( ! $rows ) { $action = 'create'; $reason = 'Die Nummer und UUID sind auf der Zielwebsite frei.'; }
		elseif ( 1 === count( $rows ) && (string) $rows[0]['number'] === $number && null === $rows[0]['post_id'] && 0 === strcasecmp( (string) $rows[0]['report_uuid'], $uuid ) && $rows[0]['created_at'] === $created ) { $action = 'unchanged'; $reason = 'Dieselbe Reservierung ist bereits vorhanden.'; }
		return array( 'number' => $number, 'report_uuid' => strtolower( $uuid ), 'action' => $action, 'reason' => __( $reason, 'feuer-einsatz' ) );
	}
	private static function datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false;
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_deleted_number_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
