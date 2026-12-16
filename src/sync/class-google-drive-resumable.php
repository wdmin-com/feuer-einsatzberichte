<?php
/** Low-level Google Drive resumable upload protocol; caller owns protected state. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Resumable {
	private const BASE = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id%2Cname%2Csize%2Csha256Checksum';

	/** Confirms the server result against the expected file identity and local digest. @return true|WP_Error */
	public function verify_complete( array $result, string $expected_id, int $size, string $sha256 ) {
		$file = $result['file'] ?? null;
		if ( 'complete' !== ( $result['state'] ?? null ) || ! self::id( $expected_id ) || $size < 1 || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $sha256 ) || ! is_array( $file ) || ( $file['id'] ?? null ) !== $expected_id || ( $file['size'] ?? null ) !== (string) $size || ! is_string( $file['sha256Checksum'] ?? null ) || ! hash_equals( $sha256, $file['sha256Checksum'] ) ) return self::error( 'verification_failed', 'Die entfernte Google-Drive-Datei stimmt nicht vollständig mit der erwarteten Datei-ID, Größe und SHA-256-Prüfsumme überein. Markieren Sie den Upload nicht als gesichert; prüfen Sie die Datei.' );
		return true;
	}

	/** @return string|WP_Error Sensitive session URL; never display or log it. */
	public function begin( string $token, string $file_id, string $folder_id, string $name, int $size ) {
		if ( ! self::token( $token ) || ! self::id( $file_id ) || ! self::id( $folder_id ) || ! self::name( $name ) || $size < 1 ) return self::error( 'input', 'Die Google-Drive-Anfrage enthält eine ungültige Dateikennung, Ordnerkennung, Dateigröße, Dateinamen oder Zugangsdaten.' );
		$body = wp_json_encode( array( 'id' => $file_id, 'name' => $name, 'parents' => array( $folder_id ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $body ) ) return self::error( 'encode', 'Die Google-Drive-Dateibeschreibung konnte nicht als JSON erstellt werden.' );
		$response = $this->request( self::BASE, 'POST', $token, array( 'Content-Type' => 'application/json; charset=UTF-8', 'X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => (string) $size ), $body );
		if ( is_wp_error( $response ) ) return $response;
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) return $this->http_error( 'begin', $response, $token, '' );
		$session = wp_remote_retrieve_header( $response, 'location' );
		return is_string( $session ) && self::session( $session ) ? $session : self::error( 'session_invalid', 'Google Drive hat keine gültige Upload-Sitzung zurückgegeben. Der Upload wurde nicht begonnen.' );
	}

	/** @return array{state:string,offset?:int,file?:array}|WP_Error */
	public function status( string $token, string $session, int $size ) {
		if ( ! self::token( $token ) || ! self::session( $session ) || $size < 1 ) return self::error( 'input', 'Die Google-Drive-Sitzung, Dateigröße oder Zugangsdaten sind ungültig.' );
		$response = $this->request( $session, 'PUT', $token, array( 'Content-Length' => '0', 'Content-Range' => 'bytes */' . $size ), '' );
		return is_wp_error( $response ) ? $response : $this->interpret( $response, $size, $token, $session );
	}

	/** Uploads one bounded chunk. Caller must query status after uncertain failures. @return array{state:string,offset?:int,file?:array}|WP_Error */
	public function send( string $token, string $session, int $size, int $offset, string $chunk ) {
		$length = strlen( $chunk );
		if ( ! self::token( $token ) || ! self::session( $session ) || $size < 1 || $offset < 0 || $offset >= $size || $length < 1 || $length > 8388608 || $length > $size - $offset || ( $offset + $length < $size && 0 !== $length % 262144 ) ) return self::error( 'chunk_invalid', 'Der Google-Drive-Datenblock, seine Position oder die Upload-Sitzung ist ungültig. Prüfen Sie den gespeicherten Aufgabenstand.' );
		$end = $offset + $length - 1;
		$response = $this->request( $session, 'PUT', $token, array( 'Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $length, 'Content-Range' => "bytes {$offset}-{$end}/{$size}" ), $chunk );
		return is_wp_error( $response ) ? $response : $this->interpret( $response, $size, $token, $session );
	}

	private function interpret( array $response, int $size, string $token, string $session ) {
		$status = wp_remote_retrieve_response_code( $response );
		if ( 308 === $status ) {
			$range = wp_remote_retrieve_header( $response, 'range' );
			if ( '' === $range || null === $range ) return array( 'state' => 'uploading', 'offset' => 0 );
			if ( ! is_string( $range ) || 1 !== preg_match( '/^bytes=0-([0-9]{1,18})$/D', $range, $matches ) || (int) $matches[1] >= $size ) return self::error( 'range_invalid', 'Google Drive hat einen ungültigen Upload-Fortschritt geliefert. Prüfen Sie den Sitzungsstatus erneut.' );
			return array( 'state' => 'uploading', 'offset' => (int) $matches[1] + 1 );
		}
		if ( 200 === $status || 201 === $status ) {
			$file = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $file ) || ! self::id( $file['id'] ?? null ) || ! is_string( $file['size'] ?? null ) || (string) $size !== $file['size'] || ! is_string( $file['sha256Checksum'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $file['sha256Checksum'] ) ) return self::error( 'result_invalid', 'Google Drive meldet einen Abschluss, aber Dateikennung, Größe oder SHA-256-Prüfsumme fehlen oder sind ungültig. Prüfen Sie die entfernte Datei, bevor Sie fortfahren.' );
			return array( 'state' => 'complete', 'file' => $file );
		}
		if ( 404 === $status || 410 === $status ) return self::error( 'session_expired', 'Die Google-Drive-Upload-Sitzung ist abgelaufen. Prüfen Sie zuerst anhand der festen Datei-ID, ob die Datei bereits erstellt wurde, bevor Sie eine neue Sitzung starten.' );
		return $this->http_error( 'upload', $response, $token, $session );
	}
	private function request( string $url, string $method, string $token, array $headers, string $body ) {
		$headers['Authorization'] = 'Bearer ' . $token;
		$response = wp_safe_remote_request( $url, array( 'method' => $method, 'headers' => $headers, 'body' => $body, 'timeout' => 60, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048577 ) );
		if ( is_wp_error( $response ) ) {
			$detail = implode( ' ', $response->get_error_messages() );
			$detail = str_replace( self::protected_values( $token, $url ), '[geschützter Wert]', $detail );
			return new WP_Error( 'feuer_einsatz_drive_connection', sprintf( __( 'Die Verbindung zu Google Drive wurde unterbrochen: %s. Der Upload kann teilweise angekommen sein; fragen Sie den Sitzungsstatus ab.', 'feuer-einsatz' ), $detail ) );
		}
		if ( strlen( wp_remote_retrieve_body( $response ) ) > 1048576 ) return self::error( 'response_size', 'Die Antwort von Google Drive überschreitet 1 MiB. Prüfen Sie den Sitzungsstatus, bevor Sie fortfahren.' );
		return $response;
	}
	private function http_error( string $stage, array $response, string $token, string $session ): WP_Error {
		$status = wp_remote_retrieve_response_code( $response ); $body = wp_remote_retrieve_body( $response ); $json = json_decode( $body, true );
		$detail = is_string( $json['error']['message'] ?? null ) ? $json['error']['message'] : trim( wp_strip_all_tags( $body ) );
		if ( '' === $detail ) $detail = __( 'Keine weitere Fehlerbeschreibung vom Dienst.', 'feuer-einsatz' );
		$detail = str_replace( self::protected_values( $token, $session ), '[geschützter Wert]', $detail );
		return new WP_Error( 'feuer_einsatz_drive_' . $stage . '_http', sprintf( __( 'Google Drive meldet HTTP %1$d: %2$s. Prüfen Sie den Uploadstatus vor einem erneuten Versuch.', 'feuer-einsatz' ), $status, $detail ) );
	}
	private static function token( $token ): bool { return is_string( $token ) && 1 === preg_match( '/^[\x21-\x7e]{1,4096}$/D', $token ); }
	private static function protected_values( string $token, string $url ): array {
		$values = array( $token, rawurlencode( $token ) );
		if ( '' !== $url ) {
			$values[] = $url; $values[] = rawurlencode( $url );
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			if ( is_string( $query ) && 1 === preg_match( '/(?:^|&)upload_id=([A-Za-z0-9_-]+)(?:&|$)/D', $query, $matches ) ) $values[] = $matches[1];
		}
		return $values;
	}
	private static function id( $id ): bool { return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $id ); }
	private static function name( $name ): bool { return is_string( $name ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D', $name ) && ! str_contains( $name, '..' ); }
	private static function session( $url ): bool {
		if ( ! is_string( $url ) || strlen( $url ) > 4096 || preg_match( '/[\x00-\x20\x7f]/', $url ) ) return false;
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? null ) && 'www.googleapis.com' === ( $parts['host'] ?? null ) && '/upload/drive/v3/files' === ( $parts['path'] ?? null ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] ) && ! isset( $parts['fragment'] ) && isset( $parts['query'] ) && 1 === preg_match( '/(?:^|&)upload_id=[A-Za-z0-9_-]+(?:&|$)/D', $parts['query'] );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
