<?php
/**
 * The sole boundary between private incident data and a public street map.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Public_Map_Projector {
	/**
	 * Returns real public street lines without the private address anchor.
	 *
	 * @return array<string, mixed>|WP_Error|null Null when the map is intentionally hidden.
	 */
	public function for_report( int $report_id ) {
		return $this->build( $report_id, false );
	}

	/** @return array<string, mixed>|WP_Error|null */
	public function for_editor_preview( int $report_id ) {
		return $this->build( $report_id, true );
	}

	private function build( int $report_id, bool $preview ) {
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type || ( $preview ? ( ! current_user_can( 'edit_post', $report_id ) || ! in_array( $post->post_status, array( 'draft', 'pending', 'publish' ), true ) ) : 'publish' !== $post->post_status ) ) {
			return null;
		}
		$station = ( new Station_Service() )->for_public();
		$station_error = is_wp_error( $station ) ? $station->get_error_message() : '';
		$station_payload = is_array( $station ) ? array( 'label' => $station['label'], 'center' => array( $station['lat'], $station['lng'] ) ) : null;
		$mode = get_post_meta( $report_id, '_feuer_einsatz_public_place_mode', true );
		if ( 'hidden' === $mode ) {
			if ( $station_payload ) {
				return array( 'mode' => 'station', 'label' => $station_payload['label'], 'lines' => array(), 'station' => $station_payload );
			}
			return '' !== $station_error ? new WP_Error( 'feuer_einsatz_public_station_unavailable', $station_error ) : null;
		}
		if ( ! in_array( $mode, array( 'street', 'segment', 'radius' ), true ) ) {
			return new WP_Error( 'feuer_einsatz_public_map_mode_unavailable', __( 'Der gespeicherte öffentliche Kartenmodus ist noch nicht verfügbar. Die Karte wird nicht angezeigt; ändern Sie den Modus im Editor oder vervollständigen Sie die Kartenfunktion.', 'feuer-einsatz' ) );
		}
		$place_service = new Public_Place_Service();
		$public_place = $preview ? $place_service->for_editor_preview( $report_id ) : $place_service->for_report( $report_id );
		if ( 'available' !== $public_place['status'] ) {
			return new WP_Error( 'feuer_einsatz_public_map_place_unavailable', __( 'Die öffentliche Straßenbezeichnung wurde wegen fehlender oder möglicherweise genauer Adressdaten nicht freigegeben. Prüfen Sie Straße und Ort im Editor.', 'feuer-einsatz' ) );
		}
		$private = get_post_meta( $report_id, '_feuer_einsatz_private_place', true );
		if ( 'radius' === $mode ) {
			if ( ! is_array( $private ) ) {
				return new WP_Error( 'feuer_einsatz_public_radius_place_missing', __( 'Für den öffentlichen Radius fehlen die internen Einsatzkoordinaten. Die Karte bleibt verborgen.', 'feuer-einsatz' ) );
			}
			$radius = (int) get_post_meta( $report_id, '_feuer_einsatz_map_radius_meters', true );
			if ( $radius < 100 || $radius > 5000 ) {
				return new WP_Error( 'feuer_einsatz_public_radius_invalid', __( 'Der öffentliche Radius muss zwischen 100 und 5000 Metern liegen. Ein kleinerer Kreis könnte den genauen Einsatzort verraten.', 'feuer-einsatz' ) );
			}
			$center = Public_Center_Service::approximate( $private['latitude'] ?? null, $private['longitude'] ?? null );
			if ( is_wp_error( $center ) ) {
				return $center;
			}
			$highlight = Highlight_Service::apply( array(), array( 'lat' => (float) $private['latitude'], 'lng' => (float) $private['longitude'] ), array( 'mode' => 'radius', 'radius_meters' => $radius ) );
			if ( is_wp_error( $highlight ) ) {
				return $highlight;
			}
			return array( 'mode' => 'radius', 'label' => $public_place['label'], 'lines' => array(), 'circle' => array( 'center' => array( $center['lat'], $center['lng'] ), 'radius_meters' => $highlight['radius_meters'] ), 'station' => $station_payload, 'station_error' => $station_error );
		}
		if ( ! is_array( $private ) || ! isset( $private['street'], $private['city'] ) || ! is_string( $private['street'] ) || ! is_string( $private['city'] ) ) {
			return new WP_Error( 'feuer_einsatz_public_map_address_missing', __( 'Der interne Adressbezug für die öffentliche Straßenlinie fehlt. Die Karte wird nicht angezeigt.', 'feuer-einsatz' ) );
		}
		$cached = ( new Geometry_Repository() )->get( $report_id, $private['street'], $private['city'] );
		if ( is_wp_error( $cached ) ) {
			return $cached;
		}
		$anchor = null;
		$settings = array( 'mode' => 'full', 'include_pedestrian' => 1 === (int) get_option( 'feuer_einsatz_map_include_pedestrian', 1 ) );
		if ( 'segment' === $mode ) {
			$latitude = $private['latitude'] ?? null;
			$longitude = $private['longitude'] ?? null;
			if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) || ! is_finite( (float) $latitude ) || ! is_finite( (float) $longitude ) || abs( (float) $latitude ) > 90 || abs( (float) $longitude ) > 180 ) {
				return new WP_Error( 'feuer_einsatz_public_segment_anchor_missing', __( 'Für den öffentlichen Straßenabschnitt fehlt ein gültiger interner Adressanker. Der Abschnitt wird nicht durch einen Kreis oder die ganze Straße ersetzt.', 'feuer-einsatz' ) );
			}
			$anchor = array( 'lat' => (float) $latitude, 'lng' => (float) $longitude );
			$settings['mode'] = 'length';
			$settings['length_meters'] = (int) get_post_meta( $report_id, '_feuer_einsatz_map_length_meters', true ) ?: 100;
		}
		$highlight = Highlight_Service::apply( $cached['geometry'], $anchor, $settings );
		if ( is_wp_error( $highlight ) ) {
			return $highlight;
		}
		$lines = array();
		foreach ( $highlight['geometry'] as $line ) {
			$points = array();
			foreach ( $line['points'] as $point ) {
				$points[] = array( round( (float) $point['lat'], 6 ), round( (float) $point['lng'], 6 ) );
			}
			$lines[] = array( 'kind' => $line['kind'], 'points' => $points );
		}
		return array( 'mode' => $mode, 'label' => $public_place['label'], 'lines' => $lines, 'station' => $station_payload, 'station_error' => $station_error );
	}
}
