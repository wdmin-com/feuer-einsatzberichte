<?php
/** Applies deleted-number reservations from a verified archive part, retryably. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Deleted_Number_Restore_Batch {
	/**
	 * Caller must own an authorized restore job, verify its archive and plan,
	 * and recheck all conflicts. Earlier rows may already be applied on error;
	 * rerunning the same verified part is idempotent.
	 * @return array{created:int,unchanged:int,active_skipped:int}|WP_Error
	 */
	public function restore_for_job( ZipArchive $zip, array $descriptor ) {
		if ( 'number_reservations' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'kind_invalid', 'Die Archivportion enthält keine Einsatznummern. Es wurden keine Reservierungen dieser Portion wiederhergestellt.' );
		$rows = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $rows ) ) return $rows;
		$created = 0; $unchanged = 0; $active = 0; $seen = array();
		// Validate the whole bounded portion before applying the first reservation.
		foreach ( $rows as $record ) {
			$data = $record['data']; $uuid = $record['uuid'];
			$number = $data['number'] ?? null;
			if ( ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || ( strlen( $number ) === 20 && strcmp( $number, '18446744073709551615' ) > 0 ) || ! is_int( $record['source_id'] ?? null ) || (string) $record['source_id'] !== $number || ! is_string( $data['report_uuid'] ?? null ) || 0 !== strcasecmp( $uuid, $data['report_uuid'] ) || ! in_array( $data['status'] ?? null, array( 'active', 'deleted' ), true ) || ! self::datetime( $data['created_at'] ?? null ) || ! array_key_exists( 'source_post_id', $data ) || ( null !== $data['source_post_id'] && ( ! is_string( $data['source_post_id'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $data['source_post_id'] ) ) ) || ( 'active' === $data['status'] && null === $data['source_post_id'] ) || isset( $seen[ $number ] ) || isset( $seen[ strtolower( $uuid ) ] ) ) return self::error( 'record_invalid', 'Eine Einsatznummern-Portion enthält widersprüchliche, doppelte oder ungültige Einträge. Es wurde keine Reservierung dieser Portion geändert; prüfen Sie das Archiv.' );
			$seen[ $number ] = true; $seen[ strtolower( $uuid ) ] = true;
		}
		foreach ( $rows as $record ) {
			$data = $record['data']; $number = $data['number'];
			if ( 'active' === $data['status'] ) { ++$active; continue; }
			$result = ( new Deleted_Number_Restore() )->restore_for_job( $data );
			if ( is_wp_error( $result ) ) {
				$messages = $result->get_error_messages();
				return new WP_Error( 'feuer_einsatz_deleted_number_batch_restore_failed', sprintf( __( 'Die Reservierung der archivierten Einsatznummer %1$s konnte nicht wiederhergestellt werden: %2$s. Bereits wiederhergestellte Reservierungen dieser Portion bleiben erhalten; prüfen Sie den Aufgabenstatus vor einem erneuten Versuch.', 'feuer-einsatz' ), $number, implode( ' ', $messages ) ) );
			}
			if ( 'created' === $result['action'] ) ++$created;
			elseif ( 'unchanged' === $result['action'] ) ++$unchanged;
			else return self::error( 'result_invalid', 'Der Zustand einer wiederhergestellten Einsatznummer konnte nicht bestätigt werden. Bereits wiederhergestellte Reservierungen dieser Portion bleiben erhalten; prüfen Sie die Nummerntabelle.' );
		}
		return array( 'created' => $created, 'unchanged' => $unchanged, 'active_skipped' => $active );
	}
	private static function datetime( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false;
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_deleted_number_batch_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
