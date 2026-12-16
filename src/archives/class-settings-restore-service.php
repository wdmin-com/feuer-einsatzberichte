<?php
/** Internal transactional application of explicitly reviewed plugin settings. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Settings_Restore_Service {
	/** @return array<string,array{exists:bool,value:?string}>|WP_Error */
	public function snapshot( array $record ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einstellungen nicht wiederherstellen.' );
		$validated = $this->fields( $record );
		if ( is_wp_error( $validated ) ) return $validated;
		$result = array();
		foreach ( $validated as $key => $option ) {
			$value = $this->read_raw( $option[0], false );
			if ( is_wp_error( $value ) ) return $value;
			$result[ $key ] = $value;
		}
		return $result;
	}

	/**
	 * The caller must pass a verified record and a reviewed, unchanged snapshot.
	 * This is not a complete restore workflow or a backup. The WordPress DB
	 * connection must not already own a transaction.
	 * @return true|WP_Error
	 */
	public function apply( array $record, array $expected ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einstellungen nicht wiederherstellen.' );
		$fields = $this->fields( $record );
		if ( is_wp_error( $fields ) ) return $fields;
		if ( count( $expected ) !== count( $fields ) || array_diff_key( $expected, $fields ) || array_diff_key( $fields, $expected ) ) return self::error( 'snapshot_invalid', 'Der bestätigte Einstellungsstand ist unvollständig. Prüfen Sie die Einstellungen erneut, bevor Sie fortfahren.' );
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->options ) );
		if ( '' !== $wpdb->last_error || ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) return self::error( 'engine_unsupported', 'Die WordPress-Einstellungstabelle konnte nicht als transaktionale InnoDB-Tabelle bestätigt werden. Es wurden keine Einstellungen übernommen.' );
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction_failed', 'Die Datenbanktransaktion für die Einstellungen konnte nicht gestartet werden. Es wurden keine Einstellungen übernommen.' );
		try {
			foreach ( $fields as $key => $option ) {
				$before = $this->read_raw( $option[0], true );
				if ( is_wp_error( $before ) ) return $this->rollback( $before, $fields );
				if ( ! is_array( $expected[ $key ] ) || $before !== $expected[ $key ] ) return $this->rollback( new WP_Error( 'feuer_einsatz_settings_restore_changed', sprintf( __( 'Die Einstellung %s wurde seit der Bestätigung geändert. Es wurden keine archivierten Einstellungen übernommen; prüfen Sie den Vergleich erneut.', 'feuer-einsatz' ), $key ) ), $fields );
			}
			foreach ( $fields as $key => $option ) {
				update_option( $option[0], $record['data'][ $key ], false );
				$after = $this->read_raw( $option[0], false );
				if ( is_wp_error( $after ) ) return $this->rollback( $after, $fields );
				$encoded = maybe_serialize( $record['data'][ $key ] );
				if ( ! $after['exists'] || ! is_scalar( $encoded ) || $after['value'] !== (string) $encoded ) return $this->rollback( new WP_Error( 'feuer_einsatz_settings_restore_write_failed', sprintf( __( 'Die Einstellung %s konnte nicht vollständig gespeichert oder bestätigt werden. Prüfen Sie Datenbank, Einstellungen und Serverprotokoll.', 'feuer-einsatz' ), $key ) ), $fields );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) return $this->rollback( self::error( 'commit_failed', 'Der Datenbankabschluss der Einstellungen konnte nicht bestätigt werden. Prüfen Sie den tatsächlichen Einstellungsstand und das Serverprotokoll, bevor Sie fortfahren.' ), $fields );
			$this->clear_caches( $fields );
			return true;
		} catch ( \Throwable $exception ) {
			return $this->rollback( new WP_Error( 'feuer_einsatz_settings_restore_exception', sprintf( __( 'Die Wiederherstellung der Einstellungen wurde durch einen Fehler unterbrochen: %s. Prüfen Sie Datenbankzustand und Serverprotokoll.', 'feuer-einsatz' ), $exception->getMessage() ) ), $fields );
		}
	}

	/** @return array<string,array{0:string,1:mixed}>|WP_Error */
	private function fields( array $record ) {
		$plan = ( new Settings_Plan_Batch() )->plan_record( $record );
		if ( is_wp_error( $plan ) ) return $plan;
		$map = Settings_Plan_Batch::option_map();
		$data = $record['data'];
		if ( array_diff_key( $data, $map ) ) return self::error( 'unknown_fields', 'Der archivierte Einstellungsdatensatz enthält unbekannte Felder. Sie wurden nicht stillschweigend ignoriert; prüfen Sie die Archivversion.' );
		return array_intersect_key( $map, $data );
	}

	/** @return array{exists:bool,value:?string}|WP_Error */
	private function read_raw( string $name, bool $lock ) {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s" . ( $lock ? ' FOR UPDATE' : '' ), $name );
		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) return new WP_Error( 'feuer_einsatz_settings_restore_read_failed', sprintf( __( 'Die Einstellung %s konnte nicht aus der Datenbank gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.', 'feuer-einsatz' ), $name ) );
		return is_array( $row ) ? array( 'exists' => true, 'value' => (string) $row['option_value'] ) : array( 'exists' => false, 'value' => null );
	}
	private function rollback( WP_Error $error, array $fields ): WP_Error {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) ) $error->add( 'feuer_einsatz_settings_restore_rollback_failed', __( 'Die Einstellungen konnten nicht sicher zurückgerollt werden. Prüfen Sie ihren tatsächlichen Zustand und das Serverprotokoll.', 'feuer-einsatz' ) );
		$this->clear_caches( $fields );
		return $error;
	}
	private function clear_caches( array $fields ): void {
		foreach ( $fields as $option ) wp_cache_delete( $option[0], 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_settings_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
