<?php
/**
 * Encrypted storage of remote credentials (FTP password, OAuth refresh tokens).
 * Uses the same key as the Google Drive connection: FEUER_EINSATZ_CREDENTIAL_KEY in wp-config.php.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Secret_Box {
	/** @return string|WP_Error */
	private static function key() {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return new WP_Error( 'feuer_einsatz_secret_sodium', __( 'Für die geschützte Speicherung von Zugangsdaten fehlt die PHP-Sodium-Erweiterung.', 'feuer-einsatz' ) );
		}
		$encoded = defined( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) ? constant( 'FEUER_EINSATZ_CREDENTIAL_KEY' ) : null;
		$key = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
		return is_string( $key ) && SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen( $key ) ? $key : new WP_Error( 'feuer_einsatz_secret_key', __( 'In wp-config.php fehlt FEUER_EINSATZ_CREDENTIAL_KEY (Base64 von 32 zufälligen Bytes). Ohne diesen Schlüssel werden keine Zugangsdaten gespeichert.', 'feuer-einsatz' ) );
	}

	public static function available(): bool {
		return ! is_wp_error( self::key() );
	}

	/**
	 * @param array<string, mixed> $data
	 * @return true|WP_Error
	 */
	public static function put( string $option, string $provider, array $data ) {
		$key = self::key();
		if ( is_wp_error( $key ) ) return $key;
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = wp_json_encode( array( 'provider' => $provider, 'blog_id' => get_current_blog_id(), 'data' => $data ) );
		$record = array( 'version' => 1, 'nonce' => base64_encode( $nonce ), 'ciphertext' => base64_encode( sodium_crypto_secretbox( (string) $plain, $nonce, $key ) ) );
		update_option( $option, $record, false );
		return get_option( $option ) === $record ? true : new WP_Error( 'feuer_einsatz_secret_save', __( 'Die Zugangsdaten konnten nicht gespeichert werden. Prüfen Sie die Datenbankverbindung.', 'feuer-einsatz' ) );
	}

	/** @return array<string, mixed>|null|WP_Error Null when nothing is stored. */
	public static function get( string $option, string $provider ) {
		$record = get_option( $option, null );
		if ( null === $record || false === $record ) return null;
		$key = self::key();
		if ( is_wp_error( $key ) ) return $key;
		$nonce  = is_array( $record ) ? base64_decode( (string) ( $record['nonce'] ?? '' ), true ) : false;
		$cipher = is_array( $record ) ? base64_decode( (string) ( $record['ciphertext'] ?? '' ), true ) : false;
		$plain  = is_string( $nonce ) && is_string( $cipher ) && SODIUM_CRYPTO_SECRETBOX_NONCEBYTES === strlen( $nonce ) ? sodium_crypto_secretbox_open( $cipher, $nonce, $key ) : false;
		$payload = is_string( $plain ) ? json_decode( $plain, true ) : null;
		if ( ! is_array( $payload ) || $provider !== ( $payload['provider'] ?? null ) || get_current_blog_id() !== ( $payload['blog_id'] ?? null ) || ! is_array( $payload['data'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_secret_invalid', __( 'Die gespeicherten Zugangsdaten konnten nicht entschlüsselt werden. Wurde FEUER_EINSATZ_CREDENTIAL_KEY geändert? Verbinden Sie das Konto erneut.', 'feuer-einsatz' ) );
		}
		return $payload['data'];
	}

	public static function remove( string $option ): void {
		delete_option( $option );
	}
}
