<?php
/** Checks number reservations from one verified archive part without writing data. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Number_Reservation_Plan_Batch {
	/** @return array|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		global $wpdb;
		if ( 'number_reservations' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'kind', 'Die Archivportion enthält keine Einsatznummern. Die Planung wurde gestoppt.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$decisions = array(); $seen_numbers = array(); $seen_uuids = array(); $table = Schema::table_names()['report_numbers'];
		foreach ( $records as $record ) {
			$data = $record['data']; $number = $data['number'] ?? null; $uuid = $record['uuid'];
			if ( ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || ( strlen( $number ) === 20 && strcmp( $number, '18446744073709551615' ) > 0 ) || ! is_int( $record['source_id'] ?? null ) || (string) $record['source_id'] !== $number || ! is_string( $data['report_uuid'] ?? null ) || 0 !== strcasecmp( $uuid, $data['report_uuid'] ) || ! in_array( $data['status'] ?? null, array( 'active', 'deleted' ), true ) || ! self::datetime( $data['created_at'] ?? null ) || ! array_key_exists( 'source_post_id', $data ) || ( null !== $data['source_post_id'] && ( ! is_string( $data['source_post_id'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $data['source_post_id'] ) ) ) || ( 'active' === $data['status'] && null === $data['source_post_id'] ) ) return self::error( 'record_invalid', 'Ein archivierter Einsatznummern-Datensatz enthält ungültige oder widersprüchliche Angaben. Die Planung wurde gestoppt.' );
			$key = strtolower( $uuid );
			if ( isset( $seen_numbers[$number] ) || isset( $seen_uuids[$key] ) ) return self::error( 'duplicate', 'Eine Einsatznummer oder UUID ist in derselben Archivportion mehrfach vorhanden. Die Planung wurde gestoppt.' );
			$seen_numbers[$number] = true; $seen_uuids[$key] = true;
			if ( 'deleted' === $data['status'] ) {
				$decision = ( new Deleted_Number_Plan() )->inspect_for_job( $data );
				if ( is_wp_error( $decision ) ) return $decision;
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT number, post_id, report_uuid, created_at FROM {$table} WHERE number = %s OR report_uuid = %s LIMIT 2", $number, $uuid ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Die vorhandenen Einsatznummern konnten nicht verglichen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
				$identical = 1 === count( $rows ) && (string) $rows[0]['number'] === $number && 0 === strcasecmp( (string) $rows[0]['report_uuid'], $uuid ) && $rows[0]['created_at'] === $data['created_at'];
				$decision = array( 'number' => $number, 'report_uuid' => strtolower( $uuid ), 'action' => ! $rows ? 'requires_report_mapping' : ( $identical ? 'requires_report_mapping' : 'conflict' ), 'reason' => ! $rows ? __( 'Die Nummer ist frei; ihre Zuordnung zum wiederherzustellenden Einsatz muss geprüft werden.', 'feuer-einsatz' ) : ( $identical ? __( 'Dieselbe Nummer und UUID sind vorhanden; die Zielzuordnung muss geprüft werden.', 'feuer-einsatz' ) : __( 'Die Nummer oder UUID ist auf der Zielwebsite bereits anders belegt.', 'feuer-einsatz' ) ) );
			}
			$decision['uuid'] = $key; $decision['source'] = $data; $decisions[] = $decision;
		}
		return $decisions;
	}
	private static function datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false;
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_number_reservation_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
