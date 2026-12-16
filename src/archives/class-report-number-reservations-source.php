<?php
/** Bounded reads of all permanent number reservations, including deleted reports. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Number_Reservations_Source {
	/** @return int|WP_Error */
	public function count() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die dauerhaften Einsatznummern nicht exportieren.' );
		return $this->count_for_job();
	}
	/** The caller must have already authorized the export job. @return int|WP_Error */
	public function count_for_job() {
		global $wpdb;
		$table = Schema::table_names()['report_numbers'];
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( '' !== $wpdb->last_error || null === $count || ! self::unsigned( (string) $count, true ) || strlen( (string) $count ) > strlen( (string) PHP_INT_MAX ) || ( strlen( (string) $count ) === strlen( (string) PHP_INT_MAX ) && strcmp( (string) $count, (string) PHP_INT_MAX ) > 0 ) ) return self::error( 'count_failed', 'Die Anzahl der reservierten Einsatznummern konnte nicht sicher ermittelt werden. Prüfen Sie die Nummerntabelle, Datenbankverbindung und das Serverprotokoll.' );
		return (int) $count;
	}
	/** @return array<int,array{number:string,source_post_id:?string,report_uuid:string,created_at:string,status:string}>|WP_Error */
	public function batch( string $after, int $limit = 25 ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die dauerhaften Einsatznummern nicht exportieren.' );
		return $this->batch_for_job( $after, $limit );
	}
	/** The caller must have already authorized the export job. @return array|WP_Error */
	public function batch_for_job( string $after, int $limit = 25 ) {
		global $wpdb;
		if ( ! self::unsigned( $after, true ) || $limit < 1 || $limit > 25 ) return self::error( 'cursor_invalid', 'Die Startnummer oder Portionsgröße für die Einsatznummern ist ungültig. Der Export wurde gestoppt.' );
		$tables = Schema::table_names();
		$sql = $wpdb->prepare( "SELECT n.number, n.post_id, n.report_uuid, n.created_at, p.ID AS live_post_id, p.post_type, r.uuid AS live_uuid FROM {$tables['report_numbers']} n LEFT JOIN {$wpdb->posts} p ON p.ID = n.post_id LEFT JOIN {$tables['reports']} r ON r.post_id = n.post_id WHERE n.number > CAST(%s AS UNSIGNED) ORDER BY n.number ASC LIMIT %d", $after, $limit );
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Die reservierten Einsatznummern konnten nicht vollständig gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		$result = array(); $previous = $after;
		foreach ( $rows as $row ) {
			$number = (string) ( $row['number'] ?? '' ); $post = null === $row['post_id'] ? null : (string) $row['post_id']; $uuid = $row['report_uuid'] ?? null; $created = $row['created_at'] ?? null;
			if ( ! self::unsigned( $number, false ) || ( null !== $post && ! self::unsigned( $post, false ) ) || self::compare( $number, $previous ) <= 0 || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! self::datetime( $created ) ) return self::error( 'record_invalid', 'Eine reservierte Einsatznummer, Bericht-ID, UUID oder ihr Erstellungsdatum ist ungültig. Der Export wurde gestoppt; prüfen Sie die Nummerntabelle.' );
			if ( null === $row['live_post_id'] ) {
				if ( null !== $row['live_uuid'] && ( ! is_string( $row['live_uuid'] ) || 0 !== strcasecmp( $uuid, $row['live_uuid'] ) ) ) return self::error( 'orphan_conflict', 'Für eine gelöschte WordPress-ID existiert eine abweichende Einsatzidentität. Prüfen Sie die widersprüchlichen Daten, bevor Sie Nummern exportieren.' );
				$status = 'deleted';
			} else {
				if ( (string) $row['live_post_id'] !== $post || Report_Type::NAME !== $row['post_type'] || ! is_string( $row['live_uuid'] ) || 0 !== strcasecmp( $uuid, $row['live_uuid'] ) ) return self::error( 'identity_conflict', 'Eine reservierte Einsatznummer stimmt nicht mit dem vorhandenen WordPress-Beitrag und seiner Einsatz-UUID überein. Der Export wurde gestoppt.' );
				$status = 'active';
			}
			$result[] = array( 'number' => $number, 'source_post_id' => $post, 'report_uuid' => strtolower( $uuid ), 'created_at' => $created, 'status' => $status );
			$previous = $number;
		}
		return $result;
	}
	private static function unsigned( string $value, bool $zero ): bool { return 1 === preg_match( $zero ? '/^(0|[1-9][0-9]{0,19})$/D' : '/^[1-9][0-9]{0,19}$/D', $value ) && ( strlen( $value ) < 20 || strcmp( $value, '18446744073709551615' ) <= 0 ); }
	private static function compare( string $a, string $b ): int { return strlen( $a ) === strlen( $b ) ? strcmp( $a, $b ) : strlen( $a ) <=> strlen( $b ); }
	private static function datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false;
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_number_source_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
