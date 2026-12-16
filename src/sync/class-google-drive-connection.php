<?php
/** Refreshes the administrator's Drive connection for a single operation. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Connection {
	/** @return string|WP_Error */
	public function access_token() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die Google-Drive-Verbindung nicht verwalten.' );
		$id = defined( 'FEUER_EINSATZ_GOOGLE_CLIENT_ID' ) ? constant( 'FEUER_EINSATZ_GOOGLE_CLIENT_ID' ) : null;
		$secret = defined( 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET' ) ? constant( 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET' ) : null;
		if ( ! is_string( $id ) || ! is_string( $secret ) ) return self::error( 'config_missing', 'Google-OAuth-Client-ID oder Client-Secret fehlen in wp-config.php.' );
		$store = new Google_Drive_Credential_Store(); $refresh = $store->get();
		if ( is_wp_error( $refresh ) ) return $refresh;
		if ( ! is_string( $refresh ) ) return self::error( 'not_connected', 'Google Drive ist noch nicht verbunden. Verbinden Sie zuerst das Konto.' );
		$result = ( new Google_Drive_OAuth() )->refresh( $id, $secret, $refresh );
		if ( is_wp_error( $result ) ) return $result;
		if ( isset( $result['refresh_token'] ) && $result['refresh_token'] !== $refresh ) {
			$saved = $store->save( $result['refresh_token'] );
			if ( is_wp_error( $saved ) ) return $saved;
		}
		return $result['access_token'];
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_connection_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
