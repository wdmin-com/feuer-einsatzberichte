<?php
/** Narrow Google Drive file identity operations for resumable uploads. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Files {
	/** @return string|WP_Error A pre-generated ID must be durably saved before use. */
	public function generate_id( string $token ) {
		$response = $this->get( 'https://www.googleapis.com/drive/v3/files/generateIds?count=1&space=drive&type=files', $token );
		if ( is_wp_error( $response ) ) return $response;
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) return $this->http_error( $response, $token );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$ids = is_array( $data ) ? ( $data['ids'] ?? null ) : null;
		return is_array( $ids ) && count( $ids ) === 1 && self::valid_id( $ids[0] ?? null ) ? $ids[0] : self::error( 'id_invalid', 'Google Drive hat keine gültige neue Datei-ID geliefert. Es wurde keine Upload-Sitzung gestartet.' );
	}

	/** @return array{state:string,file?:array}|WP_Error A 404 may also indicate missing access. */
	public function inspect( string $token, string $file_id ) {
		if ( ! self::valid_id( $file_id ) ) return self::error( 'id_invalid', 'Die Google-Drive-Datei-ID ist ungültig. Die Datei wurde nicht abgefragt.' );
		$url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file_id ) . '?fields=id%2Cname%2Csize%2Csha256Checksum%2Ctrashed';
		$response = $this->get( $url, $token );
		if ( is_wp_error( $response ) ) return $response;
		$status = wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) return array( 'state' => 'not_found_or_inaccessible' );
		if ( 200 !== $status ) return $this->http_error( $response, $token );
		$file = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $file ) || ( $file['id'] ?? null ) !== $file_id || ! is_string( $file['name'] ?? null ) || ! is_bool( $file['trashed'] ?? null ) || ! is_string( $file['size'] ?? null ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,19})$/D', $file['size'] ) || ! is_string( $file['sha256Checksum'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $file['sha256Checksum'] ) ) return self::error( 'metadata_invalid', 'Die Google-Drive-Datei wurde gefunden, aber ihre Identität, Größe, Prüfsumme oder ihr Status ist unvollständig. Prüfen Sie die entfernte Datei.' );
		return array( 'state' => $file['trashed'] ? 'trashed' : 'found', 'file' => $file );
	}
	private function get( string $url, string $token ) {
		if ( 1 !== preg_match( '/^[\x21-\x7e]{1,4096}$/D', $token ) ) return self::error( 'token_invalid', 'Die Google-Drive-Zugangsdaten sind ungültig. Verbinden Sie das Konto erneut.' );
		$response = wp_safe_remote_request( $url, array( 'method' => 'GET', 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ), 'timeout' => 60, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048577 ) );
		if ( is_wp_error( $response ) ) {
			$detail = str_replace( array( $token, rawurlencode( $token ) ), '[geschützter Wert]', implode( ' ', $response->get_error_messages() ) );
			return new WP_Error( 'feuer_einsatz_drive_files_connection', sprintf( __( 'Google Drive konnte nicht erreicht werden: %s. Prüfen Sie Verbindung und Aufgabenstatus.', 'feuer-einsatz' ), $detail ) );
		}
		if ( strlen( wp_remote_retrieve_body( $response ) ) > 1048576 ) return self::error( 'response_size', 'Die Antwort von Google Drive überschreitet 1 MiB. Prüfen Sie den Dienst und den Aufgabenstatus.' );
		return $response;
	}
	private function http_error( array $response, string $token ): WP_Error {
		$status = wp_remote_retrieve_response_code( $response ); $body = wp_remote_retrieve_body( $response ); $json = json_decode( $body, true );
		$detail = is_string( $json['error']['message'] ?? null ) ? $json['error']['message'] : trim( wp_strip_all_tags( $body ) );
		if ( '' === $detail ) $detail = __( 'Keine weitere Fehlerbeschreibung vom Dienst.', 'feuer-einsatz' );
		$detail = str_replace( array( $token, rawurlencode( $token ) ), '[geschützter Wert]', $detail );
		return new WP_Error( 'feuer_einsatz_drive_files_http', sprintf( __( 'Google Drive meldet HTTP %1$d: %2$s', 'feuer-einsatz' ), $status, $detail ) );
	}
	private static function valid_id( $id ): bool { return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $id ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_files_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
