<?php
/** Explicit, resumable transfer of a single private report text. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Report_Upload {
	/** @return array{filename:string,file_id:string}|WP_Error */
	public function upload( int $report_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Einsatzdaten nicht an Google Drive übertragen.' );
		$exporter = new Report_Text_Export();
		$document = $exporter->prepare( $report_id );
		if ( is_wp_error( $document ) ) return $document;
		$uuid = $document['report_uuid'];
		$lock_name = 'fe_drive_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $uuid ), 0, 40 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $locked ) return self::error( 'busy', 'Dieser Einsatz wird bereits übertragen oder die Datenbanksperre ist nicht verfügbar. Versuchen Sie es erneut.' );
		try {
			$document = $exporter->prepare( $report_id );
			if ( is_wp_error( $document ) ) return $document;
			if ( $uuid !== $document['report_uuid'] ) return self::error( 'identity_changed', 'Die Einsatzkennung hat sich während der Vorbereitung geändert. Es wurde keine Übertragung gestartet.' );
			$size = strlen( $document['content'] );
			if ( $size < 1 || $size > 2097152 ) return self::error( 'size', 'Die Textdatei ist leer oder größer als 2 MiB. Sie wurde nicht übertragen.' );
			$sha256 = hash( 'sha256', $document['content'] );
			$store = new Google_Drive_Transfer_Store();
			$state = $store->load( $uuid );
			if ( is_wp_error( $state ) ) return $state;
			if ( null !== $state && ( ! hash_equals( $state['sha256'], $sha256 ) || $state['filename'] !== $document['filename'] ) ) return self::error( 'report_changed', 'Der Einsatz wurde seit Beginn der Google-Drive-Übertragung geändert. Der vorhandene Übertragungsstand bleibt erhalten; eine neue oder überschreibende Übertragung wurde nicht gestartet.' );
			$folder = ( new Google_Drive_Folder_Manager() )->ensure();
			if ( is_wp_error( $folder ) ) return $folder;
			if ( null !== $state && $folder['id'] !== $state['folder_id'] ) return self::error( 'folder_changed', 'Der gespeicherte Google-Drive-Ordner stimmt nicht mit dem Übertragungsstand überein. Es wurde keine neue Datei angelegt.' );
			$token = ( new Google_Drive_Connection() )->access_token();
			if ( is_wp_error( $token ) ) return $token;
			$files = new Google_Drive_Files();
			$upload = new Google_Drive_Resumable();
			if ( null === $state ) {
				$id = $files->generate_id( $token );
				if ( is_wp_error( $id ) ) return $id;
				$state = array( 'version' => 1, 'phase' => 'reserved', 'file_id' => $id, 'folder_id' => $folder['id'], 'filename' => $document['filename'], 'size' => $size, 'sha256' => $sha256, 'content' => $document['content'], 'session' => null );
				$saved = $store->save( $uuid, $state );
				if ( is_wp_error( $saved ) ) return $saved;
			}
			if ( 'complete' === $state['phase'] ) {
				$checked = $this->inspect_complete( $files, $upload, $token, $state );
				if ( is_wp_error( $checked ) ) return $checked;
				$current = $exporter->prepare( $report_id );
				if ( is_wp_error( $current ) || $current['report_uuid'] !== $uuid || $current['filename'] !== $state['filename'] || ! hash_equals( $state['sha256'], hash( 'sha256', $current['content'] ) ) ) return self::error( 'changed_during_check', 'Die gespeicherte Textdatei auf Google Drive wurde geprüft, aber der Einsatz hat sich während der Prüfung geändert oder konnte nicht erneut gelesen werden. Die aktuelle Fassung ist nicht bestätigt.' );
				return $checked;
			}
			if ( 'reserved' === $state['phase'] ) {
				$session = $upload->begin( $token, $state['file_id'], $state['folder_id'], $state['filename'], $state['size'] );
				if ( is_wp_error( $session ) ) return $session;
				$state['phase'] = 'uploading'; $state['session'] = $session;
				$saved = $store->save( $uuid, $state );
				if ( is_wp_error( $saved ) ) return $saved;
				$result = array( 'state' => 'uploading', 'offset' => 0 );
			} else {
				$result = $upload->status( $token, $state['session'], $state['size'] );
				if ( is_wp_error( $result ) && 'feuer_einsatz_drive_session_expired' === $result->get_error_code() ) {
					$result = $this->inspect_complete( $files, $upload, $token, $state );
					if ( is_wp_error( $result ) ) return $result;
					$result = array( 'state' => 'complete', 'file' => array( 'id' => $state['file_id'], 'name' => $state['filename'], 'size' => (string) $state['size'], 'sha256Checksum' => $state['sha256'] ) );
				}
				if ( is_wp_error( $result ) ) return $result;
			}
			if ( 'uploading' === $result['state'] ) {
				$result = $upload->send( $token, $state['session'], $state['size'], $result['offset'], substr( $state['content'], $result['offset'] ) );
				if ( is_wp_error( $result ) ) return $result;
			}
			if ( 'complete' !== ( $result['state'] ?? null ) ) return self::error( 'incomplete', 'Google Drive meldet eine unvollständige Übertragung. Der Stand wurde gespeichert; wiederholen Sie die Übertragung, um den Status erneut abzufragen.' );
			if ( $state['filename'] !== ( $result['file']['name'] ?? null ) ) return self::error( 'name_mismatch', 'Die übertragene Google-Drive-Datei hat nicht den erwarteten Namen. Die Übertragung wurde nicht als abgeschlossen markiert; prüfen Sie die Datei.' );
			$verified = $upload->verify_complete( $result, $state['file_id'], $state['size'], $state['sha256'] );
			if ( is_wp_error( $verified ) ) return $verified;
			$state['phase'] = 'complete'; $state['content'] = null; $state['session'] = null;
			$saved = $store->save( $uuid, $state );
			if ( is_wp_error( $saved ) ) return $saved;
			$current = $exporter->prepare( $report_id );
			if ( is_wp_error( $current ) || $current['report_uuid'] !== $uuid || $current['filename'] !== $state['filename'] || ! hash_equals( $state['sha256'], hash( 'sha256', $current['content'] ) ) ) return self::error( 'changed_during_upload', 'Die ursprüngliche Textdatei wurde auf Google Drive geprüft, aber der Einsatz hat sich während der Übertragung geändert oder konnte nicht erneut gelesen werden. Die aktuelle Fassung ist nicht übertragen.' );
			return array( 'filename' => $state['filename'], 'file_id' => $state['file_id'] );
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); }
	}
	private function inspect_complete( Google_Drive_Files $files, Google_Drive_Resumable $upload, string $token, array $state ) {
		$checked = $files->inspect( $token, $state['file_id'] );
		if ( is_wp_error( $checked ) ) return $checked;
		if ( 'found' !== $checked['state'] || $state['filename'] !== ( $checked['file']['name'] ?? null ) ) return self::error( 'remote_unavailable', 'Die erwartete Datei ist in Google Drive nicht auffindbar, nicht zugänglich, im Papierkorb oder hat einen anderen Namen. Prüfen Sie Konto und Datei; es wurde keine neue Datei angelegt.' );
		$verified = $upload->verify_complete( array( 'state' => 'complete', 'file' => $checked['file'] ), $state['file_id'], $state['size'], $state['sha256'] );
		return is_wp_error( $verified ) ? $verified : array( 'filename' => $state['filename'], 'file_id' => $state['file_id'] );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_report_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
