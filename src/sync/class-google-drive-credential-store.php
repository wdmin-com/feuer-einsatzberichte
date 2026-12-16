<?php
/** Encrypts the Drive refresh token using a key held outside the database. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Credential_Store {
	private const OPTION = 'feuer_einsatz_google_drive_credentials';

	/** @return true|WP_Error */
	public function ready() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Google-Drive-Zugangsdaten nicht verwalten.' );
		$key = $this->key();
		return is_wp_error( $key ) ? $key : true;
	}

	/** @return true|WP_Error */
	public function save( string $refresh_token ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Google-Drive-Zugangsdaten nicht verwalten.' );
		$key = $this->key();
		if ( is_wp_error( $key ) ) return $key;
		if ( ! self::valid_token( $refresh_token ) ) return self::error( 'token_invalid', 'Das Google-Drive-Aktualisierungstoken ist leer oder ungültig. Es wurde nicht gespeichert.' );
		$payload = wp_json_encode( array( 'version' => 1, 'provider' => 'google_drive', 'blog_id' => get_current_blog_id(), 'refresh_token' => $refresh_token ) );
		if ( ! is_string( $payload ) ) return self::error( 'encode_failed', 'Die Google-Drive-Zugangsdaten konnten nicht für die Verschlüsselung vorbereitet werden.' );
		try { $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ); $cipher = sodium_crypto_secretbox( $payload, $nonce, $key ); }
		catch ( \Throwable $exception ) { return self::error( 'encrypt_failed', 'Die Google-Drive-Zugangsdaten konnten nicht sicher verschlüsselt werden. Prüfen Sie die Sodium-Erweiterung und die Serverkonfiguration.' ); }
		$value = array( 'version' => 1, 'nonce' => base64_encode( $nonce ), 'ciphertext' => base64_encode( $cipher ) );
		update_option( self::OPTION, $value, false );
		if ( get_option( self::OPTION, null ) !== $value ) return self::error( 'save_failed', 'Die verschlüsselten Google-Drive-Zugangsdaten konnten nicht bestätigt werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		return true;
	}

	/** @return string|null|WP_Error */
	public function get() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Google-Drive-Zugangsdaten nicht verwenden.' );
		$value = get_option( self::OPTION, null );
		if ( null === $value ) return null;
		$key = $this->key();
		if ( is_wp_error( $key ) ) return $key;
		if ( ! is_array( $value ) || count( $value ) !== 3 || 1 !== ( $value['version'] ?? null ) || ! is_string( $value['nonce'] ?? null ) || ! is_string( $value['ciphertext'] ?? null ) || strlen( $value['ciphertext'] ) > 10000 ) return self::error( 'record_invalid', 'Die gespeicherten Google-Drive-Zugangsdaten sind beschädigt. Verbinden Sie das Konto erneut.' );
		$nonce = base64_decode( $value['nonce'], true ); $cipher = base64_decode( $value['ciphertext'], true );
		if ( ! is_string( $nonce ) || strlen( $nonce ) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES || ! is_string( $cipher ) || strlen( $cipher ) < SODIUM_CRYPTO_SECRETBOX_MACBYTES ) return self::error( 'record_invalid', 'Die verschlüsselten Google-Drive-Zugangsdaten sind beschädigt. Verbinden Sie das Konto erneut.' );
		try { $plain = sodium_crypto_secretbox_open( $cipher, $nonce, $key ); }
		catch ( \Throwable $exception ) { $plain = false; }
		if ( ! is_string( $plain ) ) return self::error( 'decrypt_failed', 'Die Google-Drive-Zugangsdaten konnten nicht entschlüsselt werden. Prüfen Sie den unveränderten Schlüssel in wp-config.php oder verbinden Sie das Konto erneut.' );
		$payload = json_decode( $plain, true );
		if ( ! is_array( $payload ) || count( $payload ) !== 4 || 1 !== ( $payload['version'] ?? null ) || 'google_drive' !== ( $payload['provider'] ?? null ) || get_current_blog_id() !== ( $payload['blog_id'] ?? null ) || ! self::valid_token( $payload['refresh_token'] ?? null ) ) return self::error( 'payload_invalid', 'Die entschlüsselten Google-Drive-Zugangsdaten gehören nicht zu dieser Website oder sind unvollständig. Verbinden Sie das Konto erneut.' );
		return $payload['refresh_token'];
	}

	/** @return true|WP_Error */
	public function remove() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Google-Drive-Zugangsdaten nicht entfernen.' );
		delete_option( self::OPTION );
		return null === get_option( self::OPTION, null ) ? true : self::error( 'delete_failed', 'Die Google-Drive-Zugangsdaten konnten nicht entfernt werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
	}
	private function key() {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) return self::error( 'sodium_missing', 'Für die geschützte Speicherung der Google-Drive-Zugangsdaten fehlt die PHP-Sodium-Erweiterung. Aktivieren Sie sie in der Serverkonfiguration.' );
		$encoded = defined( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) ? constant( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) : null;
		$key = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
		return is_string( $key ) && strlen( $key ) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $key : self::error( 'key_missing', 'In wp-config.php fehlt FEUER_EINSATZ_CREDENTIAL_KEY als Base64-kodierter 32-Byte-Schlüssel. Zugangsdaten wurden nicht gespeichert. Bewahren Sie den Schlüssel getrennt von der Datenbank sicher auf.' );
	}
	private static function valid_token( $token ): bool { return is_string( $token ) && 1 === preg_match( '/^[\x21-\x7e]{1,4096}$/D', $token ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_credentials_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
