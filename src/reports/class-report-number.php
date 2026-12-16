<?php
/** Assigns an immutable site-wide number once; deleted reports keep their reservation. */
namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Number {
	/** @return string|WP_Error */
	public function ensure( int $report_id ) {
		global $wpdb;
		if ( $report_id < 1 || ! current_user_can( 'edit_post', $report_id ) ) return self::error( 'forbidden', 'Sie dürfen für diesen Einsatz keine dauerhafte Nummer vergeben.' );
		$uuid = ( new Report_Identity() )->ensure( $report_id );
		if ( is_wp_error( $uuid ) ) return $uuid;
		$existing = $this->lookup( $report_id, $uuid );
		if ( is_wp_error( $existing ) || null !== $existing ) return $existing;
		$table = Schema::table_names()['report_numbers'];
		$inserted = $wpdb->insert( $table, array( 'post_id' => $report_id, 'report_uuid' => strtolower( $uuid ), 'created_at' => current_time( 'mysql', true ) ) );
		$read = $this->lookup( $report_id, $uuid );
		if ( is_wp_error( $read ) ) return $read;
		if ( null !== $read ) return $read;
		return false === $inserted ? self::error( 'write_failed', 'Die dauerhafte Einsatznummer konnte nicht gespeichert werden. Prüfen Sie die Nummerntabelle, Datenbankverbindung und das Serverprotokoll; der Einsatzbericht kann bereits gespeichert sein.' ) : self::error( 'verification_failed', 'Die dauerhafte Einsatznummer wurde geschrieben, konnte aber nicht bestätigt werden. Prüfen Sie den Datenbankzustand vor einem erneuten Versuch.' );
	}

	/** @return string|null|WP_Error */
	public function get( int $report_id ) {
		if ( $report_id < 1 || ! current_user_can( 'edit_post', $report_id ) ) return self::error( 'forbidden', 'Sie dürfen die dauerhafte Einsatznummer nicht anzeigen.' );
		global $wpdb;
		$table = Schema::table_names()['reports'];
		$uuid = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE post_id = %d", $report_id ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Die Identität des Einsatzes konnte nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) ) return self::error( 'identity_missing', 'Der Einsatz besitzt keine gültige dauerhafte Identität. Prüfen Sie den Bericht vor der Synchronisierung.' );
		return $this->lookup( $report_id, $uuid );
	}

	/** @return string|null|WP_Error */
	private function lookup( int $report_id, string $uuid ) {
		global $wpdb;
		$table = Schema::table_names()['report_numbers'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT number, post_id, report_uuid FROM {$table} WHERE post_id = %d OR report_uuid = %s LIMIT 2", $report_id, $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Die dauerhafte Einsatznummer konnte nicht gelesen werden. Prüfen Sie die Nummerntabelle, Datenbankverbindung und das Serverprotokoll.' );
		if ( ! $rows ) return null;
		if ( count( $rows ) !== 1 || (int) $rows[0]['post_id'] !== $report_id || 0 !== strcasecmp( (string) $rows[0]['report_uuid'], $uuid ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', (string) $rows[0]['number'] ) ) return self::error( 'identity_conflict', 'Die gespeicherte Einsatznummer widerspricht der Bericht-ID oder UUID. Es wurde keine Nummer überschrieben; prüfen Sie die Nummerntabelle.' );
		return (string) $rows[0]['number'];
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_number_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
