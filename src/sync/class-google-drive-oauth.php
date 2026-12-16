<?php
/** Google OAuth authorization code and refresh exchanges; no token persistence. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_OAuth {
	private const SCOPE = 'https://www.googleapis.com/auth/drive.file';

	/** Caller must store the state and verifier securely and verify state once on callback. @return string|WP_Error */
	public function authorization_url( string $client_id, string $redirect, string $state, string $verifier ) {
		if ( ! self::client_id( $client_id ) || ! self::redirect( $redirect ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state ) || ! self::verifier( $verifier ) ) return self::error( 'input_invalid', 'Die Google-OAuth-Konfiguration, Rücksprungadresse oder Sicherheitswerte sind ungültig. Die Verbindung wurde nicht gestartet.' );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$query = http_build_query( array( 'client_id' => $client_id, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256' ), '', '&', PHP_QUERY_RFC3986 );
		return 'https://accounts.google.com/o/oauth2/v2/auth?' . $query;
	}

	/** @return array{access_token:string,refresh_token:string,expires_in:int}|WP_Error */
	public function exchange( string $client_id, string $client_secret, string $redirect, string $code, string $verifier ) {
		if ( ! self::client_id( $client_id ) || ! self::secret( $client_secret ) || ! self::redirect( $redirect ) || ! self::secret( $code ) || ! self::verifier( $verifier ) ) return self::error( 'input_invalid', 'Die Google-OAuth-Konfiguration, Rücksprungadresse oder der Autorisierungscode ist ungültig. Es wurden keine Zugangsdaten gespeichert.' );
		return $this->request( array( 'client_id' => $client_id, 'client_secret' => $client_secret, 'redirect_uri' => $redirect, 'code' => $code, 'code_verifier' => $verifier, 'grant_type' => 'authorization_code' ), true, array( $client_secret, $code, $verifier ) );
	}

	/** @return array{access_token:string,expires_in:int,refresh_token?:string}|WP_Error */
	public function refresh( string $client_id, string $client_secret, string $refresh_token ) {
		if ( ! self::client_id( $client_id ) || ! self::secret( $client_secret ) || ! self::secret( $refresh_token ) ) return self::error( 'input_invalid', 'Die Google-OAuth-Zugangsdaten sind ungültig. Verbinden Sie das Konto erneut.' );
		return $this->request( array( 'client_id' => $client_id, 'client_secret' => $client_secret, 'refresh_token' => $refresh_token, 'grant_type' => 'refresh_token' ), false, array( $client_secret, $refresh_token ) );
	}
	private function request( array $body, bool $require_refresh, array $sensitive ) {
		$response = wp_safe_remote_request( 'https://oauth2.googleapis.com/token', array( 'method' => 'POST', 'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json' ), 'body' => http_build_query( $body, '', '&', PHP_QUERY_RFC3986 ), 'timeout' => 60, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048577 ) );
		if ( is_wp_error( $response ) ) return new WP_Error( 'feuer_einsatz_drive_oauth_connection', sprintf( __( 'Google OAuth konnte nicht erreicht werden: %s', 'feuer-einsatz' ), self::redact( implode( ' ', $response->get_error_messages() ), $sensitive ) ) );
		$raw = wp_remote_retrieve_body( $response );
		if ( strlen( $raw ) > 1048576 ) return self::error( 'response_size', 'Die Google-OAuth-Antwort überschreitet 1 MiB. Es wurden keine Zugangsdaten gespeichert.' );
		$data = json_decode( $raw, true ); $status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			$detail = is_array( $data ) ? trim( ( is_string( $data['error'] ?? null ) ? $data['error'] : '' ) . ' ' . ( is_string( $data['error_description'] ?? null ) ? $data['error_description'] : '' ) ) : trim( wp_strip_all_tags( $raw ) );
			if ( '' === $detail ) $detail = __( 'Keine weitere Fehlerbeschreibung vom Dienst.', 'feuer-einsatz' );
			return new WP_Error( 'feuer_einsatz_drive_oauth_http', sprintf( __( 'Google OAuth meldet HTTP %1$d: %2$s', 'feuer-einsatz' ), $status, self::redact( $detail, $sensitive ) ) );
		}
		if ( ! is_array( $data ) || ! self::secret( $data['access_token'] ?? null ) || ! is_string( $data['token_type'] ?? null ) || 'bearer' !== strtolower( $data['token_type'] ) || ! is_int( $data['expires_in'] ?? null ) || $data['expires_in'] < 1 || $data['expires_in'] > 86400 || ( $require_refresh && ! self::secret( $data['refresh_token'] ?? null ) ) || ( isset( $data['refresh_token'] ) && ! self::secret( $data['refresh_token'] ) ) ) return self::error( 'response_invalid', 'Google OAuth hat unvollständige oder ungültige Zugangsdaten geliefert. Die Verbindung wurde nicht gespeichert; prüfen Sie die Offline-Freigabe.' );
		if ( ( $require_refresh || isset( $data['scope'] ) ) && ( ! is_string( $data['scope'] ?? null ) || ! in_array( self::SCOPE, preg_split( '/\s+/', trim( $data['scope'] ) ), true ) ) ) return self::error( 'scope_missing', 'Google hat den benötigten Zugriff auf die vom Plugin erstellten Drive-Dateien nicht freigegeben. Verbinden Sie das Konto erneut.' );
		$result = array( 'access_token' => $data['access_token'], 'expires_in' => $data['expires_in'] );
		if ( isset( $data['refresh_token'] ) ) $result['refresh_token'] = $data['refresh_token'];
		return $result;
	}
	private static function client_id( $value ): bool { return is_string( $value ) && strlen( $value ) <= 255 && 1 === preg_match( '/^[A-Za-z0-9_-]+\.apps\.googleusercontent\.com$/D', $value ); }
	private static function secret( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[\x21-\x7e]{1,4096}$/D', $value ); }
	private static function verifier( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $value ); }
	private static function redirect( string $value ): bool {
		$parts = wp_parse_url( $value );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? null ) && is_string( $parts['host'] ?? null ) && '' !== $parts['host'] && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['fragment'] ) && ! preg_match( '/[\x00-\x20\x7f]/', $value );
	}
	private static function redact( string $message, array $secrets ): string {
		foreach ( $secrets as $secret ) if ( is_string( $secret ) && '' !== $secret ) $message = str_replace( array( $secret, rawurlencode( $secret ) ), '[geschützter Wert]', $message );
		return $message;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_oauth_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
