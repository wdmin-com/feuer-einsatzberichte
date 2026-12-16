<?php
/** Protected, durable state for one Google Drive report transfer. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Transfer_Store {
	private const MAX_CONTENT = 2097152;

	/** @return array|null|WP_Error */
	public function load( string $uuid ) {
		$ready = $this->ready( $uuid );
		if ( is_wp_error( $ready ) ) return $ready;
		$value = get_option( $this->option( $uuid ), null );
		if ( null === $value ) return null;
		if ( ! is_array( $value ) || count( $value ) !== 3 || 1 !== ( $value['version'] ?? null ) || ! is_string( $value['nonce'] ?? null ) || ! is_string( $value['ciphertext'] ?? null ) || strlen( $value['ciphertext'] ) > 4000000 ) return self::error( 'record_invalid', 'Der gespeicherte Google-Drive-Übertragungsstand ist beschädigt. Es wurde keine neue Datei angelegt.' );
		$nonce = base64_decode( $value['nonce'], true );
		$cipher = base64_decode( $value['ciphertext'], true );
		if ( ! is_string( $nonce ) || strlen( $nonce ) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES || ! is_string( $cipher ) || strlen( $cipher ) < SODIUM_CRYPTO_SECRETBOX_MACBYTES ) return self::error( 'record_invalid', 'Der verschlüsselte Google-Drive-Übertragungsstand ist beschädigt. Es wurde keine neue Datei angelegt.' );
		try { $plain = sodium_crypto_secretbox_open( $cipher, $nonce, $ready ); } catch ( \Throwable $exception ) { $plain = false; }
		if ( ! is_string( $plain ) ) return self::error( 'decrypt_failed', 'Der Google-Drive-Übertragungsstand konnte nicht entschlüsselt werden. Prüfen Sie den unveränderten Schlüssel in wp-config.php; starten Sie keine neue Übertragung, bevor der vorhandene Stand geklärt ist.' );
		$data = json_decode( $plain, true );
		if ( ! is_array( $data ) || ( $data['blog_id'] ?? null ) !== get_current_blog_id() || ( $data['uuid'] ?? null ) !== $uuid || ! $this->valid_state( $data['state'] ?? null ) ) return self::error( 'payload_invalid', 'Der Google-Drive-Übertragungsstand gehört zu einer anderen Website oder einem anderen Einsatz oder ist unvollständig. Es wurde keine neue Datei angelegt.' );
		return $data['state'];
	}

	/** Caller must hold a per-report database lock across load, save and remote operations. @return true|WP_Error */
	public function save( string $uuid, array $state ) {
		$ready = $this->ready( $uuid );
		if ( is_wp_error( $ready ) ) return $ready;
		if ( ! $this->valid_state( $state ) ) return self::error( 'state_invalid', 'Der Google-Drive-Übertragungsstand ist ungültig und wurde nicht gespeichert.' );
		$payload = wp_json_encode( array( 'blog_id' => get_current_blog_id(), 'uuid' => $uuid, 'state' => $state ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) return self::error( 'encode_failed', 'Der Google-Drive-Übertragungsstand konnte nicht vollständig als UTF-8 gespeichert werden.' );
		try { $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ); $cipher = sodium_crypto_secretbox( $payload, $nonce, $ready ); } catch ( \Throwable $exception ) { return self::error( 'encrypt_failed', 'Der Google-Drive-Übertragungsstand konnte nicht verschlüsselt werden. Prüfen Sie die Sodium-Erweiterung und die Serverkonfiguration.' ); }
		$value = array( 'version' => 1, 'nonce' => base64_encode( $nonce ), 'ciphertext' => base64_encode( $cipher ) );
		update_option( $this->option( $uuid ), $value, false );
		if ( get_option( $this->option( $uuid ), null ) !== $value ) return self::error( 'save_failed', 'Der verschlüsselte Google-Drive-Übertragungsstand konnte nicht bestätigt werden. Prüfen Sie die Datenbankverbindung, bevor Sie fortfahren.' );
		return true;
	}

	private function valid_state( $state ): bool {
		if ( ! is_array( $state ) || count( $state ) !== 9 || 1 !== ( $state['version'] ?? null ) || ! in_array( $state['phase'] ?? null, array( 'reserved', 'uploading', 'complete' ), true ) || ! is_string( $state['file_id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $state['file_id'] ) || ! is_string( $state['folder_id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $state['folder_id'] ) || ! is_string( $state['filename'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D', $state['filename'] ) || str_contains( $state['filename'], '..' ) || ! is_int( $state['size'] ?? null ) || $state['size'] < 1 || $state['size'] > self::MAX_CONTENT || ! is_string( $state['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state['sha256'] ) ) return false;
		if ( 'complete' === $state['phase'] ) return null === ( $state['content'] ?? null ) && array_key_exists( 'content', $state ) && null === ( $state['session'] ?? null ) && array_key_exists( 'session', $state );
		if ( ! is_string( $state['content'] ?? null ) || strlen( $state['content'] ) !== $state['size'] || ! hash_equals( $state['sha256'], hash( 'sha256', $state['content'] ) ) ) return false;
		return 'reserved' === $state['phase'] ? array_key_exists( 'session', $state ) && null === $state['session'] : is_string( $state['session'] ?? null ) && strlen( $state['session'] ) <= 4096 && '' !== $state['session'];
	}
	private function ready( string $uuid ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen Google-Drive-Übertragungsstände nicht verwalten.' );
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $uuid ) ) return self::error( 'uuid_invalid', 'Die dauerhafte Einsatzkennung ist ungültig. Es wurde keine Übertragung begonnen.' );
		if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) return self::error( 'sodium_missing', 'Für den geschützten Übertragungsstand fehlt die PHP-Sodium-Erweiterung. Aktivieren Sie sie in der Serverkonfiguration.' );
		$encoded = defined( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) ? constant( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) : null;
		$key = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
		return is_string( $key ) && strlen( $key ) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $key : self::error( 'key_missing', 'In wp-config.php fehlt FEUER_EINSATZ_CREDENTIAL_KEY als Base64-kodierter 32-Byte-Schlüssel. Der Übertragungsstand wurde nicht gespeichert.' );
	}
	private function option( string $uuid ): string { return 'feuer_einsatz_drive_transfer_' . hash( 'sha256', $uuid ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_transfer_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
