<?php
/**
 * Independent, explicitly public fire station location.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Station_Service {
	private const OPTION = 'feuer_einsatz_public_station';

	/** @return true|WP_Error */
	public function save( array $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_station_forbidden', __( 'Sie dürfen die öffentliche Feuerwehr-Kartenmarkierung nicht ändern.', 'feuer-einsatz' ) );
		}
		$settings = self::normalize( $input );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		update_option( self::OPTION, $settings, false );
		return $settings === get_option( self::OPTION ) ? true : new WP_Error( 'feuer_einsatz_station_save_failed', __( 'Die öffentliche Feuerwehr-Kartenmarkierung konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
	}

	/** @return array{show: bool, label: string, lat: float, lng: float}|null|WP_Error */
	public function for_public() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['show'] ) ) {
			return null;
		}
		$station = self::normalize( $stored );
		return is_wp_error( $station ) ? new WP_Error( 'feuer_einsatz_station_corrupt', __( 'Die öffentliche Feuerwehr-Kartenmarkierung enthält unvollständige oder ungültige Daten. Sie wurde ausgeblendet; prüfen Sie Name und Koordinaten in den Karteneinstellungen.', 'feuer-einsatz' ) ) : $station;
	}

	/** @return array{show: bool, label: string, lat: float, lng: float}|WP_Error */
	private static function normalize( array $input ) {
		$show = ! empty( $input['show'] );
		$label = isset( $input['label'] ) && is_scalar( $input['label'] ) ? trim( sanitize_text_field( (string) $input['label'] ) ) : '';
		$lat_raw = $input['lat'] ?? '';
		$lng_raw = $input['lng'] ?? '';
		if ( ! $show ) {
			$lat = is_scalar( $lat_raw ) && is_numeric( $lat_raw ) && abs( (float) $lat_raw ) <= 90 ? round( (float) $lat_raw, 6 ) : 0.0;
			$lng = is_scalar( $lng_raw ) && is_numeric( $lng_raw ) && abs( (float) $lng_raw ) <= 180 ? round( (float) $lng_raw, 6 ) : 0.0;
			return array( 'show' => false, 'label' => $label, 'lat' => $lat, 'lng' => $lng );
		}
		if ( '' === $label || strlen( $label ) > 150 || ! is_scalar( $lat_raw ) || ! is_scalar( $lng_raw ) || ! is_numeric( $lat_raw ) || ! is_numeric( $lng_raw ) ) {
			return new WP_Error( 'feuer_einsatz_station_incomplete', __( 'Zum Anzeigen der Feuerwehr auf der Karte müssen ein Name sowie gültige Breiten- und Längengrade angegeben sein.', 'feuer-einsatz' ) );
		}
		$lat = (float) $lat_raw;
		$lng = (float) $lng_raw;
		if ( ! is_finite( $lat ) || ! is_finite( $lng ) || abs( $lat ) > 90 || abs( $lng ) > 180 ) {
			return new WP_Error( 'feuer_einsatz_station_coordinates_invalid', __( 'Die Feuerwehr-Koordinaten liegen außerhalb gültiger Breiten- oder Längengrade.', 'feuer-einsatz' ) );
		}
		return array( 'show' => true, 'label' => $label, 'lat' => round( $lat, 6 ), 'lng' => round( $lng, 6 ) );
	}
}
