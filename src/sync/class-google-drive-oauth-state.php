<?php
/** One-time, user-bound OAuth state and PKCE verifier. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_OAuth_State {
	/** @return array{state:string,verifier:string}|WP_Error */
	public function issue() {
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() < 1 ) return self::error( 'forbidden', 'Sie dürfen Google Drive nicht verbinden.' );
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) return self::error( 'sodium_missing', 'Für die sichere Google-Anmeldung fehlt die PHP-Sodium-Erweiterung.' );
		try {
			$state = bin2hex( random_bytes( 32 ) );
			$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$key = hash( 'sha256', 'feuer-einsatz-drive-oauth:' . $state, true );
			$cipher = sodium_crypto_secretbox( $verifier, $nonce, $key );
		} catch ( \Throwable $exception ) { return self::error( 'random_failed', 'Die Sicherheitswerte für die Google-Anmeldung konnten nicht erzeugt werden. Die Anmeldung wurde nicht gestartet.' ); }
		$payload = wp_json_encode( array( 'version' => 1, 'state_hash' => hash( 'sha256', $state ), 'expires' => time() + 600, 'nonce' => base64_encode( $nonce ), 'ciphertext' => base64_encode( $cipher ) ) );
		if ( ! is_string( $payload ) ) return self::error( 'encode_failed', 'Der Sicherheitsstand der Google-Anmeldung konnte nicht vorbereitet werden.' );
		$name = self::name();
		update_option( $name, $payload, false );
		if ( get_option( $name, null ) !== $payload ) return self::error( 'save_failed', 'Der Sicherheitsstand der Google-Anmeldung konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung.' );
		return array( 'state' => $state, 'verifier' => $verifier );
	}

	/** Atomically consumes a matching unexpired state once. @return string|WP_Error */
	public function consume( string $state ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() < 1 ) return self::error( 'forbidden', 'Sie dürfen Google Drive nicht verbinden.' );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) return self::error( 'invalid', 'Der Sicherheitswert der Google-Anmeldung ist ungültig. Starten Sie die Verbindung erneut.' );
		$name = self::name();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( '' !== $wpdb->last_error ) return self::error( 'read_failed', 'Der Sicherheitsstand der Google-Anmeldung konnte nicht gelesen werden. Prüfen Sie die Datenbankverbindung.' );
		$data = is_string( $raw ) && strlen( $raw ) < 4096 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || count( $data ) !== 5 || 1 !== ( $data['version'] ?? null ) || ! is_string( $data['state_hash'] ?? null ) || ! hash_equals( hash( 'sha256', $state ), $data['state_hash'] ) || ! is_int( $data['expires'] ?? null ) || $data['expires'] < time() || ! is_string( $data['nonce'] ?? null ) || ! is_string( $data['ciphertext'] ?? null ) ) return self::error( 'invalid', 'Die Google-Anmeldung ist abgelaufen, wurde bereits verwendet oder gehört zu einer anderen Sitzung. Starten Sie die Verbindung erneut.' );
		$nonce = base64_decode( $data['nonce'], true ); $cipher = base64_decode( $data['ciphertext'], true );
		if ( ! is_string( $nonce ) || strlen( $nonce ) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES || ! is_string( $cipher ) || strlen( $cipher ) < SODIUM_CRYPTO_SECRETBOX_MACBYTES ) return self::error( 'invalid', 'Der Sicherheitsstand der Google-Anmeldung ist beschädigt. Starten Sie die Verbindung erneut.' );
		try { $verifier = sodium_crypto_secretbox_open( $cipher, $nonce, hash( 'sha256', 'feuer-einsatz-drive-oauth:' . $state, true ) ); }
		catch ( \Throwable $exception ) { $verifier = false; }
		if ( ! is_string( $verifier ) || 1 !== preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier ) ) return self::error( 'invalid', 'Der Sicherheitsstand der Google-Anmeldung konnte nicht bestätigt werden. Starten Sie die Verbindung erneut.' );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s", $name, $raw ) );
		if ( false === $deleted ) return self::error( 'consume_failed', 'Der Sicherheitsstand der Google-Anmeldung konnte wegen eines Datenbankfehlers nicht verbraucht werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		if ( 1 !== $deleted ) return self::error( 'already_used', 'Der Sicherheitsstand der Google-Anmeldung wurde bereits verwendet oder zwischenzeitlich geändert. Starten Sie die Verbindung erneut.' );
		wp_cache_delete( $name, 'options' ); wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'notoptions', 'options' );
		return $verifier;
	}
	private static function name(): string { return 'feuer_einsatz_drive_oauth_state_' . get_current_user_id(); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_state_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
