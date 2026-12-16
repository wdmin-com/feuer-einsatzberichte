<?php
/** Restores raw postmeta, mapping archived organization UUIDs to local IDs. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Meta_Restore {
	/**
	 * Caller must verify the archive, review the metadata and mapping, and must
	 * not already have an open transaction on the WordPress DB connection.
	 * Organization and explicitly supplied verified photo IDs are translated to
	 * the target site; other rows are exact.
	 * Existing nonidentical metadata is never overwritten.
	 * @return array{action:string,count:int}|WP_Error
	 */
	public function restore( array $record, int $target_id, array $media_records = array() ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsatzmetadaten nicht wiederherstellen.' );
		$valid = ( new Report_Restore_Validator() )->validate( $record );
		if ( is_wp_error( $valid ) ) return $valid;
		if ( $target_id < 1 ) return self::error( 'target_invalid', 'Der Zielbericht für die Metadaten ist ungültig. Es wurden keine Metadaten gespeichert.' );
		$expected = ( new Report_Organization_Meta_Map() )->map( $record );
		if ( is_wp_error( $expected ) ) return $expected;
		$expected = ( new Report_Media_Meta_Map() )->map( $record, $expected, $media_records, $target_id );
		if ( is_wp_error( $expected ) ) return $expected;
		$table = $wpdb->postmeta;
		$lock = 'fe_meta_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $target_id ), 0, 40 );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $held ) return self::error( 'busy', 'Die Metadaten dieses Einsatzes werden bereits bearbeitet oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			$tables = Schema::table_names();
			$target = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s AND p.post_type = %s", $target_id, $record['uuid'], Report_Type::NAME ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'target_read', 'Die Identität des Zielberichts konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
			if ( null === $target ) return self::error( 'target_mismatch', 'Die Ziel-ID gehört nicht zu einem Einsatz mit der archivierten UUID. Es wurden keine Metadaten gespeichert.' );
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $status ) || ( $status['Name'] ?? null ) !== $table || 0 !== strcasecmp( (string) ( $status['Engine'] ?? '' ), 'InnoDB' ) ) return self::error( 'transactions_unavailable', 'Die WordPress-Metadatentabelle unterstützt keine geprüfte InnoDB-Transaktion oder ihr Status konnte nicht gelesen werden. Es wurden keine Metadaten gespeichert.' );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction_start', 'Die Datenbanktransaktion für die Einsatzmetadaten konnte nicht gestartet werden. Es wurden keine Metadaten gespeichert.' );
			$open = true;
			try {
				$mapped = ( new Report_Organization_Meta_Map() )->map( $record );
				if ( is_wp_error( $mapped ) ) return $this->rollback_error( $mapped, $open );
				$mapped = ( new Report_Media_Meta_Map() )->map( $record, $mapped, $media_records, $target_id );
				if ( is_wp_error( $mapped ) ) return $this->rollback_error( $mapped, $open );
				if ( $mapped !== $expected ) return $this->rollback_error( self::error( 'organization_changed', 'Die Zuordnung der Organisationen hat sich während der Wiederherstellung geändert. Es wurden keine Metadaten übernommen.' ), $open );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE post_id = %d ORDER BY meta_id ASC FOR UPDATE", $target_id ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return $this->rollback_error( self::error( 'read_failed', 'Die vorhandenen Metadaten konnten nicht vollständig gelesen werden.' ), $open );
				if ( $rows === $expected ) { $rolled = $wpdb->query( 'ROLLBACK' ); $open = false; return false === $rolled ? self::error( 'rollback_unconfirmed', 'Die Prüfung identischer Metadaten wurde beendet, aber der Transaktionszustand konnte nicht bestätigt werden. Prüfen Sie die Datenbankverbindung.' ) : array( 'action' => 'unchanged', 'count' => count( $rows ) ); }
				if ( $rows ) return $this->rollback_error( self::error( 'conflict', 'Der Zielbericht enthält bereits abweichende Metadaten. Es wurden keine vorhandenen Werte überschrieben; prüfen Sie die Zuordnung.' ), $open );
				foreach ( $expected as $row ) if ( 1 !== $wpdb->insert( $table, array( 'post_id' => $target_id, 'meta_key' => $row['meta_key'], 'meta_value' => $row['meta_value'] ) ) ) return $this->rollback_error( self::error( 'write_failed', 'Eine archivierte Metadatenzeile konnte nicht gespeichert werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' ), $open );
				$check = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE post_id = %d ORDER BY meta_id ASC", $target_id ), ARRAY_A );
				if ( '' !== $wpdb->last_error || $check !== $expected ) return $this->rollback_error( self::error( 'verification_failed', 'Die gespeicherten Metadaten stimmen nicht vollständig und in derselben Reihenfolge mit dem Archiv überein.' ), $open );
				$committed = $wpdb->query( 'COMMIT' ); $open = false; wp_cache_delete( $target_id, 'post_meta' );
				return false === $committed ? self::error( 'commit_unconfirmed', 'Der Abschluss der Metadatentransaktion konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie den Zielbericht vor einem erneuten Versuch.' ) : array( 'action' => 'created', 'count' => count( $expected ) );
			} finally {
				if ( $open ) { $wpdb->query( 'ROLLBACK' ); wp_cache_delete( $target_id, 'post_meta' ); }
			}
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	private function rollback_error( WP_Error $error, bool &$open ): WP_Error {
		global $wpdb;
		$rolled = $wpdb->query( 'ROLLBACK' ); $open = false;
		if ( false === $rolled ) $error->add( 'feuer_einsatz_report_meta_restore_rollback_unconfirmed', __( 'Das Zurückrollen der Metadatentransaktion konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie die Datenbank vor einem erneuten Versuch.', 'feuer-einsatz' ) );
		return $error;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_meta_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
