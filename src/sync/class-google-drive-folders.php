<?php
/** Creates and verifies one application-owned Drive folder using a reserved ID. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Folders {
	private const FIELDS = 'id%2Cname%2CmimeType%2Ctrashed%2CappProperties%2Ccapabilities(canAddChildren)';

	/** @return array{state:string,name?:string}|WP_Error */
	public function inspect( string $token, string $id, string $marker ) {
		if ( ! self::valid( $token, $id, $marker ) ) return self::error( 'input', 'Die Google-Drive-Ordnerkennung oder Zugangsdaten sind ungültig.' );
		$url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $id ) . '?fields=' . self::FIELDS;
		$response = $this->request( $url, 'GET', $token, '' );
		if ( is_wp_error( $response ) ) return $response;
		$status = wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) return array( 'state' => 'not_found_or_inaccessible' );
		if ( 200 !== $status ) return $this->http_error( $response, $token );
		$file = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $file ) || ( $file['id'] ?? null ) !== $id || ( $file['mimeType'] ?? null ) !== 'application/vnd.google-apps.folder' || ! is_string( $file['name'] ?? null ) || ! is_bool( $file['trashed'] ?? null ) || ( $file['appProperties']['feuer_einsatz_source'] ?? null ) !== $marker || ! is_bool( $file['capabilities']['canAddChildren'] ?? null ) ) return self::error( 'identity_mismatch', 'Der Google-Drive-Ordner stimmt nicht mit der gespeicherten Ordner-ID und Website-Markierung überein oder seine Rechte sind unklar. Es wurden keine Einsatzdateien übertragen.' );
		if ( $file['trashed'] ) return array( 'state' => 'trashed', 'name' => $file['name'] );
		if ( ! $file['capabilities']['canAddChildren'] ) return array( 'state' => 'not_writable', 'name' => $file['name'] );
		return array( 'state' => 'ready', 'name' => $file['name'] );
	}

	/** 409 is checked by the caller with inspect; no alternate ID is generated. @return true|WP_Error */
	public function create( string $token, string $id, string $marker ) {
		if ( ! self::valid( $token, $id, $marker ) ) return self::error( 'input', 'Die Google-Drive-Ordnerkennung oder Zugangsdaten sind ungültig.' );
		$body = wp_json_encode( array( 'id' => $id, 'name' => 'Feuer Einsatzberichte', 'mimeType' => 'application/vnd.google-apps.folder', 'appProperties' => array( 'feuer_einsatz_source' => $marker ) ) );
		if ( ! is_string( $body ) ) return self::error( 'encode', 'Die Google-Drive-Ordnerdaten konnten nicht als JSON erstellt werden.' );
		$response = $this->request( 'https://www.googleapis.com/drive/v3/files?fields=' . self::FIELDS, 'POST', $token, $body );
		if ( is_wp_error( $response ) ) return $response;
		$status = wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, array( 200, 201, 409 ), true ) ) return true;
		return $this->http_error( $response, $token );
	}
	private function request( string $url, string $method, string $token, string $body ) {
		$response = wp_safe_remote_request( $url, array( 'method' => $method, 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json' ), 'body' => $body, 'timeout' => 60, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048577 ) );
		if ( is_wp_error( $response ) ) {
			$detail = str_replace( array( $token, rawurlencode( $token ) ), '[geschützter Wert]', implode( ' ', $response->get_error_messages() ) );
			return new WP_Error( 'feuer_einsatz_drive_folder_connection', sprintf( __( 'Google Drive konnte nicht erreicht werden: %s. Prüfen Sie beim nächsten Versuch dieselbe Ordner-ID; möglicherweise wurde der Ordner bereits erstellt.', 'feuer-einsatz' ), $detail ) );
		}
		if ( strlen( wp_remote_retrieve_body( $response ) ) > 1048576 ) return self::error( 'response_size', 'Die Google-Drive-Antwort überschreitet 1 MiB. Prüfen Sie den Ordnerstatus vor einem erneuten Versuch.' );
		return $response;
	}
	private function http_error( array $response, string $token ): WP_Error {
		$body = wp_remote_retrieve_body( $response ); $json = json_decode( $body, true );
		$detail = is_string( $json['error']['message'] ?? null ) ? $json['error']['message'] : trim( wp_strip_all_tags( $body ) );
		if ( '' === $detail ) $detail = __( 'Keine weitere Fehlerbeschreibung vom Dienst.', 'feuer-einsatz' );
		$detail = str_replace( array( $token, rawurlencode( $token ) ), '[geschützter Wert]', $detail );
		return new WP_Error( 'feuer_einsatz_drive_folder_http', sprintf( __( 'Google Drive meldet HTTP %1$d: %2$s', 'feuer-einsatz' ), wp_remote_retrieve_response_code( $response ), $detail ) );
	}
	private static function valid( string $token, string $id, string $marker ): bool { return 1 === preg_match( '/^[\x21-\x7e]{1,4096}$/D', $token ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $id ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $marker ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_folder_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
