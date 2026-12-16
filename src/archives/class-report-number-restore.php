<?php
/** Internal, conflict-aware restoration of an archived permanent report number. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Number_Restore {
	/**
	 * The caller must provide a verified record and a reviewed report mapping.
	 * This does not restore the report, deleted-number reservations or a backup.
	 * @return array{number:string,action:string}|WP_Error
	 */
	public function restore( array $record, int $target_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsatznummern nicht wiederherstellen.' );
		$valid = ( new Report_Restore_Validator() )->validate( $record );
		if ( is_wp_error( $valid ) ) return $valid;
		$number = $record['data']['report_number'];
		if ( $target_id < 1 || ! is_array( $number ) ) return self::error( 'mapping_missing', 'Der Einsatz oder seine archivierte dauerhafte Nummer fehlt. Es wurde keine Nummer gespeichert.' );
		$n = $number['number'];
		if ( strlen( $n ) === 20 && strcmp( $n, '18446744073709551615' ) > 0 ) return self::error( 'number_range', 'Die archivierte Einsatznummer überschreitet den Wertebereich der Datenbank. Es wurde keine Nummer gespeichert.' );
		$tables = Schema::table_names();
		$report = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s AND p.post_type = %s", $target_id, $record['uuid'], Report_Type::NAME ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read', 'Der Zielbericht konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( null === $report ) return self::error( 'mapping_mismatch', 'Die bestätigte Ziel-ID gehört nicht zu einem Einsatz mit der archivierten UUID. Es wurde keine Nummer gespeichert.' );
		$existing = $this->existing( $tables['report_numbers'], $target_id, $number );
		if ( is_wp_error( $existing ) ) return $existing;
		if ( is_array( $existing ) && 'reserved' !== $existing['action'] ) return $existing;
		if ( is_array( $existing ) ) {
			$query = $wpdb->prepare( "UPDATE {$tables['report_numbers']} n INNER JOIN {$tables['reports']} r ON r.uuid = n.report_uuid INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id SET n.post_id = r.post_id WHERE n.number = %s AND n.report_uuid = %s AND n.created_at = %s AND n.post_id IS NULL AND r.post_id = %d AND p.post_type = %s", $n, $number['report_uuid'], $number['created_at'], $target_id, Report_Type::NAME );
			$updated = $wpdb->query( $query );
			$confirmed = $this->existing( $tables['report_numbers'], $target_id, $number );
			if ( is_wp_error( $confirmed ) ) return $confirmed;
			if ( is_array( $confirmed ) && 'unchanged' === $confirmed['action'] ) return array( 'number' => $n, 'action' => 1 === $updated ? 'reattached' : 'unchanged' );
			return self::error( 'reattach_unconfirmed', 'Die reservierte Einsatznummer konnte dem wiederhergestellten Bericht nicht zugeordnet oder die Zuordnung nicht bestätigt werden. Prüfen Sie die Nummerntabelle und das Serverprotokoll vor einem erneuten Versuch.' );
		}
		$query = $wpdb->prepare( "INSERT INTO {$tables['report_numbers']} (number, post_id, report_uuid, created_at) SELECT %s, r.post_id, r.uuid, %s FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s AND p.post_type = %s", $n, $number['created_at'], $target_id, $record['uuid'], Report_Type::NAME );
		$inserted = $wpdb->query( $query );
		$confirmed = $this->existing( $tables['report_numbers'], $target_id, $number );
		if ( is_wp_error( $confirmed ) ) return $confirmed;
		if ( is_array( $confirmed ) && 'unchanged' === $confirmed['action'] ) return array( 'number' => $n, 'action' => 1 === $inserted ? 'created' : 'unchanged' );
		return self::error( 'write_unconfirmed', 'Die archivierte Einsatznummer konnte nicht gespeichert oder bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie die Nummerntabelle und das Serverprotokoll vor einem erneuten Versuch.' );
	}
	/** @return array{number:string,action:string}|WP_Error|null */
	private function existing( string $table, int $target_id, array $number ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT number, post_id, report_uuid, created_at FROM {$table} WHERE number = %s OR post_id = %d OR report_uuid = %s LIMIT 3", $number['number'], $target_id, $number['report_uuid'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Vorhandene Einsatznummern konnten nicht verglichen werden. Prüfen Sie die Datenbank und das Serverprotokoll.' );
		if ( ! $rows ) return null;
		if ( count( $rows ) === 1 && (string) $rows[0]['number'] === $number['number'] && (int) $rows[0]['post_id'] === $target_id && 0 === strcasecmp( $rows[0]['report_uuid'], $number['report_uuid'] ) && $rows[0]['created_at'] === $number['created_at'] ) return array( 'number' => $number['number'], 'action' => 'unchanged' );
		if ( count( $rows ) === 1 && (string) $rows[0]['number'] === $number['number'] && null === $rows[0]['post_id'] && 0 === strcasecmp( $rows[0]['report_uuid'], $number['report_uuid'] ) && $rows[0]['created_at'] === $number['created_at'] ) return array( 'number' => $number['number'], 'action' => 'reserved' );
		return new WP_Error( 'feuer_einsatz_number_restore_conflict', sprintf( __( 'Die archivierte Einsatznummer %s oder die zugehörige Bericht-UUID ist auf der Zielwebsite bereits anders belegt. Es wurde keine vorhandene Nummer überschrieben; prüfen Sie die Zuordnung.', 'feuer-einsatz' ), $number['number'] ) );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_number_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
