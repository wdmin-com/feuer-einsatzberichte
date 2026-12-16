<?php
/** Administrator-selected public map renderer; Google uses a browser-restricted key. */
namespace FeuerEinsatz\Maps;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Map_Provider_Settings {
	public const OPTION = 'feuer_einsatz_map_provider';

	/** @return array{provider:string,google_key:string}|WP_Error */
	public function get() {
		$provider = get_option( self::OPTION, 'osm' );
		if ( ! is_string( $provider ) || ! in_array( $provider, array( 'osm', 'google' ), true ) ) return self::error( 'provider_invalid', 'Der gespeicherte Kartenanbieter ist ungültig. Prüfen Sie die Karteneinstellungen.' );
		$key = defined( 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY' ) ? constant( 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY' ) : '';
		if ( 'google' === $provider && ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{10,200}$/D', $key ) ) ) return self::error( 'google_key_missing', 'Für Google Maps fehlt ein gültiger Browser-API-Schlüssel in FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY. Die Karte wurde nicht geladen; prüfen Sie die WordPress-Konfiguration.' );
		return array( 'provider' => $provider, 'google_key' => 'google' === $provider ? $key : '' );
	}

	/** @return true|WP_Error */
	public function save( $provider ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen den öffentlichen Kartenanbieter nicht ändern.' );
		if ( ! is_string( $provider ) || ! in_array( $provider, array( 'osm', 'google' ), true ) ) return self::error( 'provider_invalid', 'Wählen Sie OpenStreetMap oder Google Maps als Kartenanbieter.' );
		if ( 'google' === $provider ) {
			$key = defined( 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY' ) ? constant( 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY' ) : '';
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{10,200}$/D', $key ) ) return self::error( 'google_key_missing', 'Google Maps benötigt einen gültigen Browser-API-Schlüssel in FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY. Die Einstellung wurde nicht geändert.' );
		}
		update_option( self::OPTION, $provider, false );
		return $provider === get_option( self::OPTION, 'osm' ) ? true : self::error( 'save_failed', 'Der Kartenanbieter konnte nicht gespeichert werden. Prüfen Sie die WordPress-Datenbank und das Serverprotokoll.' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_map_provider_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
